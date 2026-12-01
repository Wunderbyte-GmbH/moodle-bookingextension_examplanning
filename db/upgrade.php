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

/**
 * Upgrade steps of the exam planning by the trainer.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades the plugin.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_bookingextension_examplanning_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026102802) {
        // Where the clerks of a planned option come from: pools or single entities.
        $table = new xmldb_table('bookingextension_examplanning_source');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('optionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sourcetype', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sourceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('optionid_fk', XMLDB_KEY_FOREIGN, ['optionid'], 'booking_options', ['id']);
        $table->add_index('option_source_uix', XMLDB_INDEX_UNIQUE, ['optionid', 'sourcetype', 'sourceid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026102802, 'bookingextension', 'examplanning');
    }

    if ($oldversion < 2026102803) {
        // The clerk assigned to a participant, without a date.
        $table = new xmldb_table('bookingextension_examplanning_assign');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('optionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('clerkentityid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('optionid_fk', XMLDB_KEY_FOREIGN, ['optionid'], 'booking_options', ['id']);
        $table->add_key('userid_fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('option_user_uix', XMLDB_INDEX_UNIQUE, ['optionid', 'userid']);
        $table->add_index('clerk_ix', XMLDB_INDEX_NOTUNIQUE, ['clerkentityid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026102803, 'bookingextension', 'examplanning');
    }

    if ($oldversion < 2026102804) {
        // Who is examiner and who is clerk at a booked exam.
        $table = new xmldb_table('bookingextension_examplanning_staff');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('optionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('answerid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('entityid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('role', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('slotstart', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('slotend', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('runid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('optionid_fk', XMLDB_KEY_FOREIGN, ['optionid'], 'booking_options', ['id']);
        $table->add_key('userid_fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('entity_time_ix', XMLDB_INDEX_NOTUNIQUE, ['entityid', 'slotstart']);
        $table->add_index('answer_ix', XMLDB_INDEX_NOTUNIQUE, ['answerid']);
        $table->add_index('run_ix', XMLDB_INDEX_NOTUNIQUE, ['runid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026102804, 'bookingextension', 'examplanning');
    }

    if ($oldversion < 2026110300) {
        // A run of the distribution of an option, before it is booked.
        $table = new xmldb_table('bookingextension_examplanning_plan');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('optionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('seed', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('error', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('optionid_fk', XMLDB_KEY_FOREIGN, ['optionid'], 'booking_options', ['id']);
        $table->add_index('option_status_ix', XMLDB_INDEX_NOTUNIQUE, ['optionid', 'status']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // A participant in a run: the slot, or why there is none.
        $table = new xmldb_table('bookingextension_examplanning_plan_item');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('planid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('examinerentityid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('clerkentityid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('slotstart', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('slotend', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('reasons', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('planid_fk', XMLDB_KEY_FOREIGN, ['planid'], 'bookingextension_examplanning_plan', ['id']);
        $table->add_key('userid_fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('plan_user_uix', XMLDB_INDEX_UNIQUE, ['planid', 'userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026110300, 'bookingextension', 'examplanning');
    }

    if ($oldversion < 2026110303) {
        // When the booking of an exam was cancelled. The row stays, so a rule on the cancellation finds the clerk.
        $table = new xmldb_table('bookingextension_examplanning_staff');
        $field = new xmldb_field('timecancelled', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'runid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026110303, 'bookingextension', 'examplanning');
    }

    if ($oldversion < 2026110400) {
        // Whether the extension enrolled the clerk in the course, so a cancellation only unenrols whom it enrolled.
        $table = new xmldb_table('bookingextension_examplanning_staff');
        $field = new xmldb_field('enrolled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'timecancelled');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026110400, 'bookingextension', 'examplanning');
    }

    if ($oldversion < 2026111101) {
        // The runs of the admin page over all planned options, with their report.
        $table = new xmldb_table('bookingextension_examplanning_batch');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('mode', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('complete', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('report', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('error', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('usermodified_fk', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        $table->add_index('mode_status_ix', XMLDB_INDEX_NOTUNIQUE, ['mode', 'status']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // A draft plan made by such a run knows its run, so booking takes exactly the plans of the last distribution.
        $table = new xmldb_table('bookingextension_examplanning_plan');
        $field = new xmldb_field('batchid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'optionid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $key = new xmldb_key('batchid_fk', XMLDB_KEY_FOREIGN, ['batchid'], 'bookingextension_examplanning_batch', ['id']);
        $dbman->add_key($table, $key);

        upgrade_plugin_savepoint(true, 2026111101, 'bookingextension', 'examplanning');
    }

    if ($oldversion < 2026111102) {
        // Whether a distribution of the admin page enrols the clerks of its draft plans.
        $table = new xmldb_table('bookingextension_examplanning_batch');
        $field = new xmldb_field('enrolclerks', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'complete');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // The clerks the extension enrolled in a course, so only they are unenrolled again.
        $table = new xmldb_table('bookingextension_examplanning_enrol');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid_fk', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_key('userid_fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('course_user_ix', XMLDB_INDEX_UNIQUE, ['courseid', 'userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Who was enrolled for a booked exam so far is taken over: the course of the option, else of the booking.
        $sql = "SELECT DISTINCT CASE WHEN bo.courseid > 0 THEN bo.courseid ELSE b.course END AS courseid, e.userid
                  FROM {bookingextension_examplanning_staff} s
                  JOIN {booking_options} bo ON bo.id = s.optionid
                  JOIN {booking} b ON b.id = bo.bookingid
                  JOIN {local_entities} e ON e.id = s.entityid
                 WHERE s.role = 'clerk' AND s.enrolled = 1 AND s.timecancelled IS NULL AND e.userid > 0";
        $now = time();
        foreach ($DB->get_recordset_sql($sql) as $row) {
            $conditions = ['courseid' => (int)$row->courseid, 'userid' => (int)$row->userid];
            if (!$DB->record_exists('bookingextension_examplanning_enrol', $conditions)) {
                $DB->insert_record('bookingextension_examplanning_enrol', (object)($conditions + ['timecreated' => $now]));
            }
        }

        // Who changed an entry of a draft plan by hand after the distribution, and when.
        $table = new xmldb_table('bookingextension_examplanning_plan_item');
        $field = new xmldb_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'reasons');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'usermodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026111102, 'bookingextension', 'examplanning');
    }

    return true;
}
