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
 * The exams of an option a clerk writes the protocol of: the booked ones, and the draft ones of the current
 * distribution of the admin page if it enrols the clerks in the courses.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class my_protocols {
    /**
     * The exams of the user as clerk in an option, the earliest first.
     *
     * @param int $optionid
     * @param int $userid the clerk
     * @return \stdClass[] userid (the participant), examinerentityid, slotstart, slotend, booked (bool)
     */
    public static function for_user(int $optionid, int $userid): array {
        global $DB;
        if ($userid <= 0) {
            return [];
        }
        $exams = [];

        $booked = $DB->get_records_sql(
            "SELECT s.id, s.userid, s.slotstart, s.slotend, x.entityid AS examinerentityid
               FROM {" . occupations::TABLE . "} s
               JOIN {local_entities} e ON e.id = s.entityid
          LEFT JOIN {" . occupations::TABLE . "} x ON x.optionid = s.optionid AND x.userid = s.userid
                    AND x.slotstart = s.slotstart AND x.role = 'examiner' AND x.timecancelled IS NULL
              WHERE s.optionid = :optionid AND s.role = 'clerk' AND s.timecancelled IS NULL AND e.userid = :userid",
            ['optionid' => $optionid, 'userid' => $userid]
        );
        foreach ($booked as $row) {
            $exams[(int)$row->userid] = self::exam($row, true);
        }

        $distribution = batch_workflow::current_distribution();
        if ($distribution !== null && !empty($distribution->enrolclerks)) {
            $drafts = $DB->get_records_sql(
                "SELECT i.id, i.userid, i.slotstart, i.slotend, i.examinerentityid
                   FROM {" . plan_store::TABLE_ITEM . "} i
                   JOIN {" . plan_store::TABLE_PLAN . "} p ON p.id = i.planid
                   JOIN {local_entities} e ON e.id = i.clerkentityid
                  WHERE p.optionid = :optionid AND p.batchid = :batchid AND p.status = :ready
                        AND i.slotstart IS NOT NULL AND e.userid = :userid",
                ['optionid' => $optionid, 'batchid' => (int)$distribution->id, 'ready' => plan_store::READY, 'userid' => $userid]
            );
            foreach ($drafts as $row) {
                // A booked exam counts more than a draft of the same participant.
                $exams[(int)$row->userid] ??= self::exam($row, false);
            }
        }

        usort($exams, fn(\stdClass $a, \stdClass $b) => [$a->slotstart, $a->userid] <=> [$b->slotstart, $b->userid]);
        return $exams;
    }

    /**
     * One exam of the list.
     *
     * @param \stdClass $row
     * @param bool $booked
     * @return \stdClass
     */
    private static function exam(\stdClass $row, bool $booked): \stdClass {
        return (object)[
            'userid' => (int)$row->userid,
            'examinerentityid' => (int)($row->examinerentityid ?? 0),
            'slotstart' => (int)$row->slotstart,
            'slotend' => (int)$row->slotend,
            'booked' => $booked,
        ];
    }
}
