<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace bookingextension_examplanning\local;

/**
 * Changes a draft plan: moves a participant, swaps two, changes a clerk. Every change is checked again before it is
 * stored, whatever the page offered. A change of a clerk brings the enrolments of the clerks in the course up to date.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class plan_editor {
    /**
     * A run that can be changed.
     *
     * @param int $planid
     * @return \stdClass
     * @throws \moodle_exception if the run is not ready
     */
    public static function ready_plan(int $planid): \stdClass {
        $plan = plan_store::get($planid);
        if ($plan === null || $plan->status !== plan_store::READY) {
            throw new \moodle_exception('change_notready', 'bookingextension_examplanning');
        }
        return $plan;
    }

    /**
     * The validator of a run, with the availability of its persons loaded from the database.
     *
     * @param \stdClass $plan
     * @param int[] $extraentityids persons who are not in the run yet, e.g. possible clerks
     * @return plan_validator
     */
    public static function validator(\stdClass $plan, array $extraentityids = []): plan_validator {
        $items = [];
        $entityids = $extraentityids;
        foreach (plan_store::items((int)$plan->id) as $userid => $item) {
            $items[(int)$userid] = [
                'examiner' => (int)$item->examinerentityid,
                'clerk' => (int)$item->clerkentityid,
                'start' => $item->slotstart === null ? null : (int)$item->slotstart,
                'end' => $item->slotend === null ? null : (int)$item->slotend,
            ];
            $entityids[] = (int)$item->examinerentityid;
            $entityids[] = (int)$item->clerkentityid;
        }
        [$from, $until] = option_slots::range();
        $optionid = (int)$plan->optionid;
        $availability = availability_loader::load(array_filter($entityids), $from, max($from, $until), $optionid);
        // The draft plans of the other options of the same distribution count as busy, so no person is planned twice.
        foreach (self::other_drafts_of_batch($plan) as $item) {
            $availability->reserve((int)$item->examinerentityid, (int)$item->slotstart, (int)$item->slotend);
            $availability->reserve((int)$item->clerkentityid, (int)$item->slotstart, (int)$item->slotend);
        }
        return new plan_validator(new exam_calendar($availability, option_slots::gap($optionid)), $items);
    }

    /**
     * The planned exams of the other draft plans of the same distribution of the admin page.
     *
     * A plan that is booked already is left out: its exams are in the database and loaded as occupations.
     *
     * @param \stdClass $plan
     * @return \stdClass[] examinerentityid, clerkentityid, slotstart, slotend
     */
    private static function other_drafts_of_batch(\stdClass $plan): array {
        global $DB;
        if (empty($plan->batchid)) {
            return [];
        }
        $sql = "SELECT i.id, i.examinerentityid, i.clerkentityid, i.slotstart, i.slotend
                  FROM {" . plan_store::TABLE_ITEM . "} i
                  JOIN {" . plan_store::TABLE_PLAN . "} p ON p.id = i.planid
                 WHERE p.batchid = :batchid AND p.id <> :planid AND p.status = :ready AND i.slotstart IS NOT NULL";
        return $DB->get_records_sql($sql, [
            'batchid' => (int)$plan->batchid,
            'planid' => (int)$plan->id,
            'ready' => plan_store::READY,
        ]);
    }

    /**
     * Moves a participant to another slot of the option.
     *
     * @param int $planid
     * @param int $userid
     * @param int $start start of the slot
     * @return void
     */
    public static function move(int $planid, int $userid, int $start): void {
        $plan = self::ready_plan($planid);
        $slot = null;
        foreach (option_slots::slots((int)$plan->optionid) as $candidate) {
            if ($candidate[0] === $start) {
                $slot = $candidate;
                break;
            }
        }
        if ($slot === null) {
            throw new \moodle_exception('change_noslot', 'bookingextension_examplanning');
        }
        self::require_no_problem(self::validator($plan)->check_move($userid, $slot[0], $slot[1]));
        self::set_slot($planid, $userid, $slot[0], $slot[1]);
    }

    /**
     * Swaps the slots of two participants.
     *
     * @param int $planid
     * @param int $userid
     * @param int $otheruserid
     * @return void
     */
    public static function swap(int $planid, int $userid, int $otheruserid): void {
        global $DB;

        $plan = self::ready_plan($planid);
        self::require_no_problem(self::validator($plan)->check_swap($userid, $otheruserid));
        $items = plan_store::items($planid);
        $transaction = $DB->start_delegated_transaction();
        self::set_slot($planid, $userid, (int)$items[$otheruserid]->slotstart, (int)$items[$otheruserid]->slotend);
        self::set_slot($planid, $otheruserid, (int)$items[$userid]->slotstart, (int)$items[$userid]->slotend);
        $transaction->allow_commit();
    }

    /**
     * Gives a participant another clerk, in the draft plan and in the assignment.
     *
     * A draft plan whose times no longer fit the slots of the option is discarded, as in save_assignments(): the clerk is
     * only stored in the assignment.
     *
     * @param int $planid
     * @param int $userid
     * @param int $clerkentityid
     * @param int $usermodified
     * @return \stdClass|null the draft plan that was discarded, null if it was not
     */
    public static function change_clerk(int $planid, int $userid, int $clerkentityid, int $usermodified): ?\stdClass {
        global $DB;

        $plan = self::ready_plan($planid);
        $discarded = self::is_outdated($plan) ? $plan : null;
        $transaction = $DB->start_delegated_transaction();
        if ($discarded !== null) {
            self::require_candidate((int)$plan->optionid, $clerkentityid);
            plan_store::set_status($planid, plan_store::SUPERSEDED);
            assignments::save((int)$plan->optionid, [$userid => $clerkentityid], $usermodified);
        } else {
            self::apply_clerk($planid, $userid, $clerkentityid, $usermodified);
        }
        $transaction->allow_commit();
        clerk_enrolment::sync_options([(int)$plan->optionid]);
        return $discarded;
    }

    /**
     * Stops a change to a person who can not be a clerk of the option.
     *
     * @param int $optionid
     * @param int $clerkentityid
     * @return void
     * @throws \moodle_exception
     */
    private static function require_candidate(int $optionid, int $clerkentityid): void {
        if (!in_array($clerkentityid, clerk_candidates::for_option($optionid), true)) {
            throw new \moodle_exception('change_noclerk', 'bookingextension_examplanning');
        }
    }

    /**
     * Tells that the clerks were saved and the draft plan was discarded, and where to distribute again.
     *
     * @param \stdClass $plan the discarded plan
     * @return string HTML
     */
    public static function discarded_message(\stdClass $plan): string {
        if (empty($plan->batchid)) {
            return get_string('assign_saved_discarded', 'bookingextension_examplanning');
        }
        // A plan of the distribution of all exams is distributed again on the admin page.
        $url = new \moodle_url('/mod/booking/bookingextension/examplanning/batch.php');
        return get_string('assign_saved_discarded_batch', 'bookingextension_examplanning', $url->out(false));
    }

    /**
     * Checks and stores another clerk of a participant, without a transaction of its own.
     *
     * @param int $planid
     * @param int $userid
     * @param int $clerkentityid
     * @param int $usermodified
     * @return \stdClass the plan
     * @throws \moodle_exception with the reason, when the clerk can not take the slot
     */
    private static function apply_clerk(int $planid, int $userid, int $clerkentityid, int $usermodified): \stdClass {
        $plan = self::ready_plan($planid);
        self::require_candidate((int)$plan->optionid, $clerkentityid);
        self::require_no_problem(self::validator($plan, [$clerkentityid])->check_clerk($userid, $clerkentityid));
        self::update_item($planid, $userid, ['clerkentityid' => $clerkentityid]);
        assignments::save((int)$plan->optionid, [$userid => $clerkentityid], $usermodified);
        return $plan;
    }

    /**
     * Do the times of a draft plan no longer fit the slots of the option, so that it can not be booked as it is?
     *
     * That is so when a slot does not exist any more, or when two exams are closer than the buffer allows now. All exams
     * of a plan have the same examiner, so the examiner would be occupied whoever is the clerk.
     *
     * @param \stdClass $plan
     * @return bool
     */
    public static function is_outdated(\stdClass $plan): bool {
        $slots = option_slots::lookup((int)$plan->optionid);
        $gap = option_slots::gap((int)$plan->optionid);
        $free = 0;
        // The planned participants come first, ordered by time.
        foreach (plan_store::items((int)$plan->id) as $item) {
            if ($item->slotstart === null) {
                break;
            }
            if (!isset($slots[$item->slotstart . ':' . $item->slotend]) || (int)$item->slotstart < $free) {
                return true;
            }
            $free = (int)$item->slotend + $gap;
        }
        return false;
    }

    /**
     * Saves the clerks of the assignment form. If the option has a draft plan, it changes with them: a planned
     * participant gets the new clerk only if the clerk is free in the slot. All or nothing: if one change does not work,
     * nothing is saved.
     *
     * A draft plan whose times no longer fit the slots of the option is discarded instead. Its times say nothing about
     * the new clerks, and it must not block the assignment the next distribution needs.
     *
     * @param int $optionid
     * @param array $clerks user id => clerk entity id, 0 for none
     * @param int $usermodified
     * @return \stdClass|null the draft plan that was discarded, null if none was
     * @throws \moodle_exception with the reason, when nothing is saved
     */
    public static function save_assignments(int $optionid, array $clerks, int $usermodified): ?\stdClass {
        global $DB;

        $plan = plan_store::latest($optionid);
        $isdraft = $plan !== null && $plan->status === plan_store::READY;
        $discarded = $isdraft && self::is_outdated($plan) ? $plan : null;
        $items = $isdraft && $discarded === null ? plan_store::items((int)$plan->id) : [];

        $transaction = $DB->start_delegated_transaction();
        try {
            if ($discarded !== null) {
                plan_store::set_status((int)$discarded->id, plan_store::SUPERSEDED);
            }
            foreach ($items as $userid => $item) {
                $clerk = (int)($clerks[$userid] ?? 0);
                if ($clerk === (int)$item->clerkentityid) {
                    continue;
                }
                if ($item->slotstart === null) {
                    // Not planned: there is no slot to check, the plan only notes the new clerk.
                    self::update_item((int)$plan->id, (int)$userid, ['clerkentityid' => $clerk ?: null]);
                } else if ($clerk <= 0) {
                    throw new \moodle_exception('change_noclerk', 'bookingextension_examplanning');
                } else {
                    self::apply_clerk((int)$plan->id, (int)$userid, $clerk, $usermodified);
                }
            }
            assignments::save($optionid, $clerks, $usermodified);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        // A new clerk of a distribution that enrols the clerks is enrolled, the old one unenrolled.
        clerk_enrolment::sync_options([$optionid]);
        return $discarded;
    }

    /**
     * Stops a change that does not work, with the reason.
     *
     * @param array|null $problem
     * @return void
     * @throws \moodle_exception
     */
    private static function require_no_problem(?array $problem): void {
        if ($problem !== null) {
            throw new \moodle_exception('change_invalid', 'bookingextension_examplanning', '', problem_text::describe($problem));
        }
    }

    /**
     * Stores the slot of a participant in the run.
     *
     * @param int $planid
     * @param int $userid
     * @param int $start
     * @param int $end
     * @return void
     */
    private static function set_slot(int $planid, int $userid, int $start, int $end): void {
        self::update_item($planid, $userid, ['slotstart' => $start, 'slotend' => $end]);
    }

    /**
     * Changes an entry of a draft plan by hand and notes who did it and when.
     *
     * @param int $planid
     * @param int $userid the participant
     * @param array $fields field => value
     * @return void
     */
    private static function update_item(int $planid, int $userid, array $fields): void {
        global $DB, $USER;
        $id = $DB->get_field(plan_store::TABLE_ITEM, 'id', ['planid' => $planid, 'userid' => $userid], MUST_EXIST);
        $DB->update_record(plan_store::TABLE_ITEM, (object)($fields + [
            'id' => $id,
            'usermodified' => (int)$USER->id,
            'timemodified' => time(),
        ]));
    }
}
