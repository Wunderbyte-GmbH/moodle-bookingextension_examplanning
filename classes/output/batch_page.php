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

namespace bookingextension_examplanning\output;

use bookingextension_examplanning\local\clerks_without_calendar;
use bookingextension_examplanning\local\batch_store;
use bookingextension_examplanning\local\batch_workflow;
use bookingextension_examplanning\local\plan_confirmer;
use bookingextension_examplanning\local\plan_store;
use local_entities\entities;

/**
 * The admin page that distributes and books all planned exams: the three buttons and the report of the newest run.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class batch_page implements \renderable, \templatable {
    /** @var array<int, string> entity id => name, read once per request */
    private array $entitynames = [];

    /**
     * Constructor.
     *
     * @param \moodle_url $actionurl where the buttons send to
     */
    public function __construct(
        /** @var \moodle_url Where the buttons send to. */
        private \moodle_url $actionurl
    ) {
    }

    /**
     * Exports the context for the template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        global $DB;

        $distribution = batch_workflow::current_distribution();
        $runs = $DB->get_records(batch_store::TABLE, null, 'id DESC', 'id', 0, 1);
        $run = $runs ? batch_store::get((int)reset($runs)->id) : null;
        $status = $run->status ?? null;

        $current = $this->current($distribution);
        return [
            'actionurl' => $this->actionurl->out(false),
            'sesskey' => sesskey(),
            'busy' => in_array($status, [batch_store::QUEUED, batch_store::RUNNING], true),
            'hasdistribution' => $distribution !== null,
            'distributiontime' => $distribution ? userdate((int)$distribution->timemodified) : '',
            'enrolclerks' => !empty($distribution->enrolclerks),
            'current' => $current,
            'changedcount' => array_sum(array_column($current, 'changed')),
            'hasrun' => $run !== null,
            'run' => $run ? $this->run($run) : null,
            'clerkswithoutcalendar' => $this->clerks_without_calendar(),
        ];
    }

    /**
     * The newest run with its report.
     *
     * @param \stdClass $run
     * @return array
     */
    private function run(\stdClass $run): array {
        $done = $run->status === batch_store::DONE;
        $report = $run->report ?? [];
        $data = [
            'mode' => get_string('batch_mode_' . $run->mode, 'bookingextension_examplanning'),
            'time' => userdate((int)$run->timemodified),
            'by' => fullname(\core_user::get_user((int)$run->usermodified) ?: (object)['firstname' => '', 'lastname' => '']),
            'queued' => $run->status === batch_store::QUEUED,
            'running' => $run->status === batch_store::RUNNING,
            'failed' => $run->status === batch_store::FAILED,
            'error' => (string)($run->error ?? ''),
            'done' => $done,
            'complete' => $done && (int)$run->complete === 1,
            'incomplete' => $done && (int)$run->complete !== 1,
            'isbook' => $run->mode === batch_workflow::MODE_BOOK,
            'isrecheck' => $run->mode === batch_workflow::MODE_RECHECK,
            'nodistribution' => ($report['error'] ?? null) === 'nodistribution',
            'options' => [],
            'hasoptions' => false,
        ];
        if (!$done) {
            return $data;
        }
        foreach ($report['options'] ?? [] as $optionid => $option) {
            if ($data['isbook']) {
                $data['options'][] = $this->booked_option((int)$optionid, $option);
            } else if ($data['isrecheck']) {
                $data['options'][] = $this->rechecked_option((int)$optionid, $option);
            } else {
                $data['options'][] = $this->checked_option((int)$optionid, $option);
            }
        }
        $data['hasoptions'] = (bool)$data['options'];
        return $data;
    }

    /**
     * An option of a run that tried or distributed: how many are planned, booked already, not planned and why.
     *
     * @param int $optionid
     * @param array $option as batch_workflow::check() made it
     * @return array
     */
    private function checked_option(int $optionid, array $option): array {
        $users = \user_get_users_by_id(array_keys($option['unplanned']));
        $unplanned = [];
        foreach ($option['unplanned'] as $userid => $reasons) {
            $names = [
                'examiner' => $this->entity_name((int)($option['examiner'] ?? 0)),
                'clerk' => $this->entity_name((int)($option['clerks'][$userid] ?? 0)),
            ];
            $unplanned[] = [
                'participant' => isset($users[$userid]) ? fullname($users[$userid]) : (string)$userid,
                'reasons' => array_map(static fn(array $r): string => plan_section::reason_text($r, $names), $reasons),
            ];
        }
        return $this->option_head($optionid) + [
            'planned' => count($option['planned']),
            'booked' => (int)$option['booked'],
            'unplannedcount' => count($unplanned),
            'unplanned' => $unplanned,
            'ok' => !$unplanned,
            'problem' => '',
        ];
    }

    /**
     * An option of a run that booked: how many were booked, or why nothing was booked.
     *
     * @param int $optionid
     * @param array $option as batch_workflow made it for booking
     * @return array
     */
    private function booked_option(int $optionid, array $option): array {
        return $this->option_head($optionid) + [
            'planned' => 0,
            'booked' => (int)$option['booked'],
            'unplannedcount' => 0,
            'unplanned' => [],
            'ok' => empty($option['problem']),
            'problem' => (string)($option['problem'] ?? ''),
        ];
    }

    /**
     * An option of a run that checked the current distribution: how many stay, were added, left, and why not.
     *
     * @param int $optionid
     * @param array $option as batch_workflow made it for the check of the current distribution
     * @return array
     */
    private function rechecked_option(int $optionid, array $option): array {
        $row = $this->checked_option($optionid, $option + ['planned' => [], 'booked' => 0]);
        return array_merge($row, [
            'kept' => (int)$option['kept'],
            'added' => (int)$option['added'],
            'removed' => (int)$option['removed'],
            'ok' => $row['ok'] && empty($option['problem']),
            'problem' => (string)($option['problem'] ?? ''),
        ]);
    }

    /**
     * The current distribution as it is now, with the changes of the trainers: per option the participants, how many
     * were changed by hand, and whether it can be booked.
     *
     * @param \stdClass|null $distribution
     * @return array[] name, url, participants, changed, ok, problem
     */
    private function current(?\stdClass $distribution): array {
        if ($distribution === null) {
            return [];
        }
        $linked = array_flip(batch_workflow::option_ids());
        $rows = [];
        foreach (plan_store::of_batch((int)$distribution->id) as $plan) {
            // A discarded plan stays in the list, so that nobody misses that the option has to be distributed again.
            $discarded = $plan->status === plan_store::SUPERSEDED;
            if (!$discarded && $plan->status !== plan_store::READY) {
                continue;
            }
            $items = plan_store::items((int)$plan->id);
            $problem = '';
            if ($discarded) {
                $problem = get_string('batch_discarded', 'bookingextension_examplanning');
            } else if (!isset($linked[(int)$plan->optionid])) {
                $problem = get_string('batch_notplanned', 'bookingextension_examplanning');
            } else {
                try {
                    plan_confirmer::check((int)$plan->id);
                } catch (\moodle_exception $e) {
                    $problem = $e->getMessage();
                }
            }
            $rows[] = $this->option_head((int)$plan->optionid) + [
                'participants' => count($items),
                // The changes in a discarded plan are lost already, so a new distribution does not have to ask about them.
                'changed' => $discarded
                    ? 0
                    : count(array_filter($items, static fn($item): bool => (int)$item->usermodified > 0)),
                'ok' => $problem === '',
                'problem' => $problem,
            ];
        }
        return $rows;
    }

    /**
     * The clerks who may not have looked at their calendar, with their exams and a link to their calendar.
     *
     * @return array[] name, calendarurl, options: [{name, url}]
     */
    private function clerks_without_calendar(): array {
        $rows = [];
        foreach (clerks_without_calendar::find() as $entityid => $optionids) {
            $url = new \moodle_url('/local/entities/unavailability.php', ['entityid' => $entityid]);
            $rows[] = [
                'name' => $this->entity_name((int)$entityid),
                'calendarurl' => $url->out(false),
                'options' => array_map(fn(int $optionid): array => $this->option_head($optionid), $optionids),
            ];
        }
        \core_collator::asort_array_of_arrays_by_key($rows, 'name');
        return array_values($rows);
    }

    /**
     * Name of the option and the link to its planning page; an option deleted since shows its id only.
     *
     * @param int $optionid
     * @return array name, url
     */
    private function option_head(int $optionid): array {
        global $DB;
        if (!$DB->record_exists('booking_options', ['id' => $optionid])) {
            return ['name' => '#' . $optionid, 'url' => ''];
        }
        $settings = \mod_booking\singleton_service::get_instance_of_booking_option_settings($optionid);
        $url = new \moodle_url('/mod/booking/bookingextension/examplanning/assign.php', [
            'id' => (int)$settings->cmid,
            'optionid' => $optionid,
        ]);
        return ['name' => format_string($settings->get_title_with_prefix()), 'url' => $url->out(false)];
    }

    /**
     * The name of an entity, empty for none.
     *
     * @param int $entityid
     * @return string
     */
    private function entity_name(int $entityid): string {
        global $DB;
        if ($entityid <= 0) {
            return '';
        }
        if (!isset($this->entitynames[$entityid])) {
            $entity = $DB->get_record('local_entities', ['id' => $entityid]);
            $this->entitynames[$entityid] = $entity ? entities::get_display_name($entity) : '';
        }
        return $this->entitynames[$entityid];
    }
}
