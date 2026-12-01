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

use mod_booking\singleton_service;

/**
 * Gives the clerks access to the course of their exams, so they can attend the online exam, and takes it back.
 *
 * It works by comparing per course: the clerks of the booked exams, and those of the current distribution if it was
 * made with "enrol the clerks", should be in the course. Who is missing is enrolled as non-editing teacher; whom the
 * extension enrolled and who is no longer needed is unenrolled. Who was in the course before stays as they are.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class clerk_enrolment {
    /** @var string Table of the clerks the extension enrolled. */
    public const TABLE = 'bookingextension_examplanning_enrol';

    /**
     * The course of the exams of an option.
     *
     * @param int $optionid
     * @return int course id, 0 for none
     */
    public static function course_of_option(int $optionid): int {
        global $DB;
        $settings = singleton_service::get_instance_of_booking_option_settings($optionid);
        if (!empty($settings->courseid)) {
            return (int)$settings->courseid;
        }
        return (int)$DB->get_field('booking', 'course', ['id' => (int)$settings->bookingid]);
    }

    /**
     * After the booking of an exam: brings the course of it up to date.
     *
     * @param int $staffid the row of the clerk in the table of the booked exams
     * @return void
     */
    public static function enrol(int $staffid): void {
        global $DB;
        $optionid = (int)$DB->get_field(occupations::TABLE, 'optionid', ['id' => $staffid]);
        if ($optionid > 0) {
            self::sync_course(self::course_of_option($optionid));
        }
    }

    /**
     * After a cancellation: brings the course of the option up to date.
     *
     * @param int $optionid
     * @param int $participantid
     * @return void
     */
    public static function release(int $optionid, int $participantid): void {
        self::sync_course(self::course_of_option($optionid));
    }

    /**
     * Brings the courses of several options up to date, each course once.
     *
     * @param int[] $optionids
     * @return void
     */
    public static function sync_options(array $optionids): void {
        $courseids = [];
        foreach (array_unique(array_map('intval', $optionids)) as $optionid) {
            $courseids[self::course_of_option($optionid)] = true;
        }
        foreach (array_keys($courseids) as $courseid) {
            self::sync_course((int)$courseid);
        }
    }

    /**
     * Enrols the clerks a course needs and unenrols those the extension enrolled and the course no longer needs.
     *
     * @param int $courseid
     * @return void
     */
    public static function sync_course(int $courseid): void {
        global $DB;
        if ($courseid <= 0) {
            return;
        }
        [$plugin, $instance] = self::manual_enrolment($courseid);
        $wanted = array_flip(self::wanted($courseid));
        $recorded = $DB->get_records_menu(self::TABLE, ['courseid' => $courseid], '', 'userid, id');

        if ($instance !== null) {
            $context = \context_course::instance($courseid);
            $roles = get_archetype_roles('teacher');
            $roleid = $roles ? (int)reset($roles)->id : null;
            foreach (array_keys($wanted) as $userid) {
                if (isset($recorded[$userid]) || is_enrolled($context, $userid)) {
                    // Enrolled by us before, or in the course anyway: keep it as it is.
                    continue;
                }
                $plugin->enrol_user($instance, $userid, $roleid);
                $DB->insert_record(self::TABLE, (object)['courseid' => $courseid, 'userid' => $userid, 'timecreated' => time()]);
            }
        }
        foreach ($recorded as $userid => $id) {
            if (isset($wanted[(int)$userid])) {
                continue;
            }
            if ($instance !== null) {
                $plugin->unenrol_user($instance, (int)$userid);
            }
            $DB->delete_records(self::TABLE, ['id' => $id]);
        }
    }

    /**
     * The users who should be in the course as clerks: of the booked exams, and of the current distribution if it
     * enrols the clerks.
     *
     * @param int $courseid
     * @return int[] user ids
     */
    private static function wanted(int $courseid): array {
        global $DB;
        $options = "SELECT bo.id
                      FROM {booking_options} bo
                      JOIN {booking} b ON b.id = bo.bookingid
                     WHERE bo.courseid = :course1 OR ((bo.courseid IS NULL OR bo.courseid = 0) AND b.course = :course2)";
        $params = ['course1' => $courseid, 'course2' => $courseid];

        $booked = $DB->get_fieldset_sql(
            "SELECT DISTINCT e.userid
               FROM {" . occupations::TABLE . "} s
               JOIN {local_entities} e ON e.id = s.entityid
              WHERE s.role = 'clerk' AND s.timecancelled IS NULL AND e.userid > 0 AND s.optionid IN ($options)",
            $params
        );

        $drafts = [];
        $distribution = batch_workflow::current_distribution();
        if ($distribution !== null && !empty($distribution->enrolclerks)) {
            $drafts = $DB->get_fieldset_sql(
                "SELECT DISTINCT e.userid
                   FROM {" . plan_store::TABLE_ITEM . "} i
                   JOIN {" . plan_store::TABLE_PLAN . "} p ON p.id = i.planid
                   JOIN {local_entities} e ON e.id = i.clerkentityid
                  WHERE p.batchid = :batchid AND p.status = :ready AND e.userid > 0 AND p.optionid IN ($options)",
                $params + ['batchid' => (int)$distribution->id, 'ready' => plan_store::READY]
            );
        }
        return array_values(array_unique(array_map('intval', array_merge($booked, $drafts))));
    }

    /**
     * The manual enrolment of a course.
     *
     * @param int $courseid
     * @return array [plugin, instance], instance null if there is none
     */
    private static function manual_enrolment(int $courseid): array {
        global $DB;
        $plugin = enrol_get_plugin('manual');
        if ($courseid <= 0 || !$plugin || !enrol_is_enabled('manual')) {
            return [$plugin, null];
        }
        $instances = $DB->get_records(
            'enrol',
            ['enrol' => 'manual', 'courseid' => $courseid, 'status' => ENROL_INSTANCE_ENABLED],
            'sortorder, id'
        );
        return [$plugin, $instances ? reset($instances) : null];
    }
}
