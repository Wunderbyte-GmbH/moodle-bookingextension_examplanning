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

use local_entities\always_free;
use local_entities\planning_period;

/**
 * The clerks who may not have looked at their calendar: assigned to a participant without booking, but with no
 * absence in the planning period and without the confirmation to be available the whole period.
 *
 * It is a hint only; it does not stop the distribution.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class clerks_without_calendar {
    /**
     * The clerks on the list, with the options in which they are assigned.
     *
     * @return array<int, int[]> clerk entity id => option ids; empty when there is no planning period
     */
    public static function find(): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/booking/lib.php');

        $period = planning_period::get();
        if ($period === null) {
            return [];
        }

        // The clerks assigned to a participant of a planned option who has no booking there yet.
        $clerks = [];
        foreach (batch_workflow::option_ids() as $optionid) {
            $booked = array_flip(array_map('intval', $DB->get_fieldset_select(
                'booking_answers',
                'userid',
                'optionid = :optionid AND waitinglist = :booked',
                ['optionid' => $optionid, 'booked' => MOD_BOOKING_STATUSPARAM_BOOKED]
            )));
            $participants = participants::for_option($optionid);
            foreach (assignments::get($optionid) as $userid => $clerk) {
                if ($clerk > 0 && isset($participants[$userid]) && !isset($booked[$userid])) {
                    $clerks[$clerk][$optionid] = $optionid;
                }
            }
        }
        if (!$clerks) {
            return [];
        }

        // Who has an absence in the period, or confirmed to be free, has looked at the calendar.
        [$insql, $params] = $DB->get_in_or_equal(array_keys($clerks), SQL_PARAMS_NAMED);
        $params += ['periodstart' => $period->starttime, 'periodend' => $period->endtime];
        $withabsence = $DB->get_fieldset_select(
            'local_entities_unavailability',
            'DISTINCT entityid',
            "entityid $insql AND starttime < :periodend AND endtime > :periodstart",
            $params
        );
        $looked = array_merge(array_map('intval', $withabsence), always_free::confirmed(array_keys($clerks)));

        $list = array_diff_key($clerks, array_flip($looked));
        ksort($list);
        return array_map('array_values', $list);
    }
}
