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

use bookingextension_examplanning\examplanning;
use bookingextension_examplanning\local\distribution\distribution_result;
use bookingextension_examplanning\local\distribution\compact_strategy;
use bookingextension_examplanning\local\distribution\distribution_strategy;

/**
 * The distribution of all planned exams at once: the check that try, distribute and book share.
 *
 * The options are distributed one after the other in one calendar: what an option got is reserved for the next ones,
 * so an examiner or a clerk is never planned twice at the same time. The check stores nothing.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class batch_workflow {
    /** @var string Only check and report. */
    public const MODE_TRY = 'try';

    /** @var string Check and store the draft plans. */
    public const MODE_DISTRIBUTE = 'distribute';

    /** @var string Check and book the stored draft plans. */
    public const MODE_BOOK = 'book';

    /** @var string Check the current distribution as it is, with the changes of the trainers, and add new participants. */
    public const MODE_RECHECK = 'recheck';

    /**
     * The options planned by the trainer that still exist, ordered by id; none while the exam planning is switched off.
     *
     * @return int[]
     */
    public static function option_ids(): array {
        global $DB;
        if (!examplanning::is_globally_enabled()) {
            return [];
        }
        $sql = "SELECT po.optionid
                  FROM {" . planned_options::TABLE . "} po
                  JOIN {booking_options} bo ON bo.id = po.optionid
                 WHERE po.enabled = 1
              ORDER BY po.optionid";
        return array_map('intval', $DB->get_fieldset_sql($sql));
    }

    /**
     * The distribution that counts: the newest one, if it is done and complete. If the newest distribution failed or
     * was not complete, there is none, also if an older one was complete.
     *
     * @return \stdClass|null the run
     */
    public static function current_distribution(): ?\stdClass {
        $distribution = batch_store::latest(self::MODE_DISTRIBUTE);
        if ($distribution === null || $distribution->status !== batch_store::DONE || (int)$distribution->complete !== 1) {
            return null;
        }
        return $distribution;
    }

    /**
     * Distributes the participants without a booking of all planned options in one calendar. Nothing is stored.
     *
     * @param distribution_strategy|null $strategy null for the compact one
     * @param int|null $seed
     * @return array ['complete' => bool, 'options' => [optionid => [
     *     'optionid' => int, 'examiner' => ?int, 'booked' => int,
     *     'clerks' => [userid => clerk entity id], 'planned' => [userid => [start, end]], 'unplanned' => [userid => reasons]
     * ]]]
     */
    public static function check(?distribution_strategy $strategy = null, ?int $seed = null): array {
        $strategy = $strategy ?? new compact_strategy();
        $reserved = [];
        $options = [];
        $complete = true;

        foreach (self::option_ids() as $optionid) {
            [$examinerid, $clerks, $result] = plan_runner::distribute($optionid, $strategy, $seed, $reserved);
            $planned = $result->get_planned();
            $unplanned = $result->get_unplanned();
            foreach ($planned as $userid => [$start, $end]) {
                $reserved[] = [(int)$examinerid, $start, $end];
                $reserved[] = [(int)$clerks[$userid], $start, $end];
            }
            $complete = $complete && !$unplanned;
            $options[$optionid] = [
                'optionid' => $optionid,
                'examiner' => $examinerid,
                'booked' => count(participants::for_option($optionid)) - count($clerks),
                'clerks' => $clerks,
                'planned' => $planned,
                'unplanned' => $unplanned,
            ];
        }
        return ['complete' => $complete, 'options' => $options];
    }

    /**
     * Does a run of the admin page: checks everything, then reports, stores the draft plans or books them.
     *
     * @param int $batchid
     * @param distribution_strategy|null $strategy null for the compact one
     * @return void
     * @throws \Throwable after the run was marked as failed
     */
    public static function run(int $batchid, ?distribution_strategy $strategy = null): void {
        $batch = batch_store::get($batchid);
        if ($batch === null) {
            return;
        }
        batch_store::set_status($batchid, batch_store::RUNNING);
        try {
            $report = match ($batch->mode) {
                self::MODE_TRY => self::check($strategy),
                self::MODE_DISTRIBUTE => self::distribute($batchid, (int)$batch->usermodified, $strategy),
                self::MODE_BOOK => self::book((int)$batch->usermodified),
                self::MODE_RECHECK => self::recheck((int)$batch->usermodified, $strategy),
                default => throw new \coding_exception('Unknown mode ' . $batch->mode),
            };
            batch_store::finish($batchid, $report);
        } catch (\Throwable $e) {
            batch_store::set_status($batchid, batch_store::FAILED, $e->getMessage());
            throw $e;
        }
        if (in_array($batch->mode, [self::MODE_DISTRIBUTE, self::MODE_RECHECK], true)) {
            self::sync_enrolments($batch);
        }
    }

    /**
     * After a distribution or a check of it: a check takes its switch over into the distribution, then the clerks are
     * enrolled or unenrolled in every course with a planned option or with a clerk the extension enrolled.
     *
     * @param \stdClass $batch the run
     * @return void
     */
    private static function sync_enrolments(\stdClass $batch): void {
        global $DB;
        $distribution = self::current_distribution();
        if ($batch->mode === self::MODE_RECHECK && $distribution !== null) {
            $DB->set_field(batch_store::TABLE, 'enrolclerks', empty($batch->enrolclerks) ? 0 : 1, ['id' => $distribution->id]);
        }
        $courseids = $DB->get_fieldset_sql('SELECT DISTINCT courseid FROM {' . clerk_enrolment::TABLE . '}');
        foreach (self::option_ids() as $optionid) {
            $courseids[] = clerk_enrolment::course_of_option($optionid);
        }
        foreach (array_unique(array_map('intval', $courseids)) as $courseid) {
            clerk_enrolment::sync_course($courseid);
        }
    }

    /**
     * Checks and, only if every participant of every option can be planned, stores a draft plan per option.
     *
     * @param int $batchid
     * @param int $userid who started the run
     * @param distribution_strategy|null $strategy
     * @return array the report of check(), each option with something to plan gets 'planid'
     */
    private static function distribute(int $batchid, int $userid, ?distribution_strategy $strategy): array {
        global $DB;

        $report = self::check($strategy);
        if (!$report['complete']) {
            return $report;
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($report['options'] as $optionid => $option) {
                if (!$option['clerks']) {
                    continue;
                }
                $result = new distribution_result();
                foreach ($option['planned'] as $participant => [$start, $end]) {
                    $result->plan((int)$participant, $start, $end);
                }
                $planid = plan_store::create($optionid, null, $userid, $batchid);
                plan_store::save_result($planid, $option['examiner'], $option['clerks'], $result);
                $report['options'][$optionid]['planid'] = $planid;
            }
            // The new distribution is the only one: the draft plans it replaces can no longer be changed or booked.
            plan_store::supersede($batchid, array_keys($report['options']));
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        return $report;
    }

    /**
     * Books the draft plans of the newest complete distribution: first all are checked, then all are booked in one
     * transaction. If one check or one booking fails, nothing is booked.
     *
     * @param int $userid who started the run
     * @return array ['complete' => bool, 'error' => ?string, 'distribution' => ?int,
     *     'options' => [optionid => ['optionid' => int, 'planid' => int, 'problem' => ?string, 'booked' => int]]]
     */
    private static function book(int $userid): array {
        global $DB;

        $distribution = self::current_distribution();
        if ($distribution === null) {
            return ['complete' => false, 'error' => 'nodistribution', 'distribution' => null, 'options' => []];
        }
        $report = ['complete' => true, 'error' => null, 'distribution' => (int)$distribution->id, 'options' => []];
        $linked = array_flip(self::option_ids());
        foreach (plan_store::of_batch((int)$distribution->id) as $optionid => $plan) {
            $planid = (int)$plan->id;
            $problem = null;
            if ($plan->status === plan_store::SUPERSEDED) {
                $problem = get_string('batch_discarded', 'bookingextension_examplanning');
                $report['complete'] = false;
            } else if (!isset($linked[(int)$optionid])) {
                // The option is no longer planned by the trainer, or the planning is switched off: nothing is booked.
                $problem = get_string('batch_notplanned', 'bookingextension_examplanning');
                $report['complete'] = false;
            } else {
                try {
                    plan_confirmer::check((int)$planid);
                } catch (\moodle_exception $e) {
                    $problem = $e->getMessage();
                    $report['complete'] = false;
                }
            }
            $report['options'][(int)$optionid] = [
                'optionid' => (int)$optionid,
                'planid' => (int)$planid,
                'problem' => $problem,
                'booked' => 0,
            ];
        }
        if (!$report['complete']) {
            return $report;
        }

        $transaction = $DB->start_delegated_transaction();
        $current = null;
        try {
            foreach ($report['options'] as $optionid => $option) {
                $current = $optionid;
                $report['options'][$optionid]['booked'] = plan_confirmer::confirm($option['planid'], $userid);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rolledback) {
                // The rollback throws the error again; it is reported instead.
                unset($rolledback);
            }
            $report['complete'] = false;
            foreach (array_keys($report['options']) as $optionid) {
                $report['options'][$optionid]['booked'] = 0;
            }
            $report['options'][$current]['problem'] = $e->getMessage();
        }
        return $report;
    }

    /**
     * Checks the current distribution as it is, with the changes of the trainers, without distributing it again.
     *
     * Who is no longer a participant leaves the plan; new participants are added into free slots, the exams that stay
     * count as busy. Then every plan is checked like before booking. All or nothing: if a new participant does not fit
     * or a plan does not work any more, nothing is changed.
     *
     * @param int $userid who started the run
     * @param distribution_strategy|null $strategy
     * @return array ['complete' => bool, 'error' => ?string, 'distribution' => ?int, 'options' => [optionid => [
     *     'optionid', 'planid', 'kept', 'added', 'removed', 'examiner', 'clerks', 'unplanned', 'problem']]]
     */
    private static function recheck(int $userid, ?distribution_strategy $strategy): array {
        global $DB;

        $distribution = self::current_distribution();
        if ($distribution === null) {
            return ['complete' => false, 'error' => 'nodistribution', 'distribution' => null, 'options' => []];
        }
        $strategy = $strategy ?? new compact_strategy();
        $report = ['complete' => true, 'error' => null, 'distribution' => (int)$distribution->id, 'options' => []];
        $plans = $DB->get_records_menu(
            plan_store::TABLE_PLAN,
            ['batchid' => $distribution->id, 'status' => plan_store::READY],
            '',
            'optionid, id'
        );

        // Per option: who stays, who left, who is new. The exams that stay are busy for the new participants.
        $options = [];
        $reserved = [];
        foreach (self::option_ids() as $optionid) {
            $planid = (int)($plans[$optionid] ?? 0);
            $open = plan_runner::open_participants($optionid);
            $items = $planid ? plan_store::items($planid) : [];
            $kept = array_intersect_key($items, $open);
            $options[$optionid] = [
                'planid' => $planid,
                'kept' => count($kept),
                'gone' => array_keys(array_diff_key($items, $open)),
                'new' => array_keys(array_diff_key($open, $items)),
            ];
            foreach ($kept as $item) {
                $reserved[] = [(int)$item->examinerentityid, (int)$item->slotstart, (int)$item->slotend];
                $reserved[] = [(int)$item->clerkentityid, (int)$item->slotstart, (int)$item->slotend];
            }
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($options as $optionid => $option) {
                $planid = $option['planid'];
                if ($option['gone']) {
                    [$insql, $params] = $DB->get_in_or_equal($option['gone'], SQL_PARAMS_NAMED);
                    $DB->delete_records_select(plan_store::TABLE_ITEM, "planid = :planid AND userid $insql", $params + [
                        'planid' => $planid,
                    ]);
                }
                $examinerid = null;
                $clerks = [];
                $unplanned = [];
                $added = 0;
                if ($option['new']) {
                    [$examinerid, $clerks, $result] = plan_runner::distribute(
                        $optionid,
                        $strategy,
                        null,
                        $reserved,
                        $option['new']
                    );
                    $unplanned = $result->get_unplanned();
                    if (!$planid) {
                        $planid = plan_store::create($optionid, null, $userid, (int)$distribution->id);
                        plan_store::set_status($planid, plan_store::READY);
                    }
                    foreach ($result->get_planned() as $participant => [$start, $end]) {
                        $DB->insert_record(plan_store::TABLE_ITEM, (object)[
                            'planid' => $planid,
                            'userid' => $participant,
                            'examinerentityid' => $examinerid,
                            'clerkentityid' => $clerks[$participant] ?: null,
                            'slotstart' => $start,
                            'slotend' => $end,
                        ]);
                        $reserved[] = [(int)$examinerid, $start, $end];
                        $reserved[] = [(int)$clerks[$participant], $start, $end];
                        $added++;
                    }
                }

                $problem = null;
                if ($unplanned) {
                    $report['complete'] = false;
                } else if ($planid && !$DB->record_exists(plan_store::TABLE_ITEM, ['planid' => $planid])) {
                    // Nobody is left to plan: the empty plan is no longer part of the distribution.
                    plan_store::set_status($planid, plan_store::SUPERSEDED);
                } else if ($planid) {
                    try {
                        plan_confirmer::check($planid);
                    } catch (\moodle_exception $e) {
                        $problem = $e->getMessage();
                        $report['complete'] = false;
                    }
                }
                $report['options'][$optionid] = [
                    'optionid' => $optionid,
                    'planid' => $planid,
                    'kept' => $option['kept'],
                    'added' => $added,
                    'removed' => count($option['gone']),
                    'examiner' => $examinerid,
                    'clerks' => $clerks,
                    'unplanned' => $unplanned,
                    'problem' => $problem,
                ];
            }

            // A plan of an option that is no longer planned by the trainer can not be booked.
            foreach ($plans as $optionid => $planid) {
                if (!isset($options[$optionid])) {
                    $report['complete'] = false;
                    $report['options'][(int)$optionid] = [
                        'optionid' => (int)$optionid, 'planid' => (int)$planid, 'kept' => 0, 'added' => 0, 'removed' => 0,
                        'examiner' => null, 'clerks' => [], 'unplanned' => [],
                        'problem' => get_string('batch_notplanned', 'bookingextension_examplanning'),
                    ];
                }
            }

            if (!$report['complete']) {
                throw new \moodle_exception('batch_incomplete_plan', 'bookingextension_examplanning');
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rolledback) {
                unset($rolledback);
            }
            if ($report['complete']) {
                // Not a reason in the report but an error: the run is marked as failed.
                throw $e;
            }
        }
        return $report;
    }
}
