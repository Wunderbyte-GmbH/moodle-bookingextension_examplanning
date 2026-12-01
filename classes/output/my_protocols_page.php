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

use bookingextension_examplanning\local\my_protocols;
use local_entities\entities;

/**
 * The read only view of a clerk on the assignment page: the own exams of the option, without form and buttons.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class my_protocols_page implements \renderable, \templatable {
    /**
     * Constructor.
     *
     * @param int $optionid
     * @param int $userid the clerk
     */
    public function __construct(
        /** @var int The option. */
        private int $optionid,
        /** @var int The clerk. */
        private int $userid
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

        $exams = my_protocols::for_user($this->optionid, $this->userid);
        $users = $exams ? $DB->get_records_list('user', 'id', array_column($exams, 'userid')) : [];
        $examiners = [];
        $rows = [];
        foreach ($exams as $exam) {
            $examinerid = $exam->examinerentityid;
            if ($examinerid > 0 && !array_key_exists($examinerid, $examiners)) {
                $entity = $DB->get_record('local_entities', ['id' => $examinerid]);
                $examiners[$examinerid] = $entity ? entities::get_display_name($entity) : '';
            }
            $rows[] = [
                'time' => userdate($exam->slotstart, get_string('strftimedatetimeshort', 'langconfig')) . '–'
                    . userdate($exam->slotend, get_string('strftimetime', 'langconfig')),
                'participant' => isset($users[$exam->userid]) ? fullname($users[$exam->userid]) : '',
                'examiner' => $examiners[$examinerid] ?? '',
                'booked' => $exam->booked,
            ];
        }
        return [
            'hasexams' => !empty($rows),
            'exams' => $rows,
        ];
    }
}
