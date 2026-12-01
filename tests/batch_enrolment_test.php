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

namespace bookingextension_examplanning;

use bookingextension_examplanning\local\assignments;
use bookingextension_examplanning\local\batch_store;
use bookingextension_examplanning\local\batch_workflow;
use bookingextension_examplanning\local\clerk_enrolment;
use bookingextension_examplanning\local\clerk_sources;
use bookingextension_examplanning\local\my_protocols;
use bookingextension_examplanning\local\plan_editor;
use bookingextension_examplanning\local\plan_store;
use bookingextension_examplanning\local\planned_options;
use bookingextension_examplanning\output\my_protocols_page;
use local_entities\daily_limit;
use local_entities\persons;
use local_entities\planning_period;
use mod_booking\singleton_service;
use mod_booking\teachers_handler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/booking/lib.php');

/**
 * Tests the switch of the admin page that enrols the clerks of the draft plans in the courses.
 *
 * Two slot booking options, each in its own course with its own trainer and one participant: Anna in the first,
 * Ben in the second. Both share one clerk. Each option has slots of an hour from 09:00 to 12:00 on 10 January 2050.
 *
 * @package     bookingextension_examplanning
 * @category    test
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \bookingextension_examplanning\local\batch_workflow
 * @covers      \bookingextension_examplanning\local\clerk_enrolment
 * @covers      \bookingextension_examplanning\local\plan_editor
 * @covers      \bookingextension_examplanning\local\my_protocols
 * @covers      \bookingextension_examplanning\output\my_protocols_page
 */
final class batch_enrolment_test extends \advanced_testcase {
    /** @var int[] The two options. */
    private array $options = [];

    /** @var int[] The courses of the two options. */
    private array $courses = [];

    /** @var array<string, int> User ids of the participants. */
    private array $users = [];

    /** @var int User id of the clerk both options share. */
    private int $clerkuser = 0;

    /** @var int Entity id of the clerk both options share. */
    private int $clerk = 0;

    /**
     * Creates the two options with their participants.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setTimezone('Europe/Vienna', 'Europe/Vienna');

        set_config(examplanning::CONFIG_ENABLED, 1, 'bookingextension_examplanning');
        set_config(planning_period::CONFIG_START, '2050-01-01', 'local_entities');
        set_config(planning_period::CONFIG_END, '2050-01-31', 'local_entities');
        set_config(daily_limit::CONFIG_DEFAULT, 0, 'local_entities');

        $this->clerkuser = (int)self::getDataGenerator()->create_user(['firstname' => 'Clerk', 'lastname' => 'Shared'])->id;
        $this->clerk = persons::get_or_create_for_user($this->clerkuser);
        foreach (['anna', 'ben'] as $name) {
            $this->options[$name] = $this->option($name);
        }
    }

    /**
     * A slot booking option in its own course with a trainer and one participant who has the shared clerk.
     *
     * @param string $participant name of the participant
     * @return int option id
     */
    private function option(string $participant): int {
        $course = self::getDataGenerator()->create_course();
        $this->courses[$participant] = (int)$course->id;
        /** @var \mod_booking_generator $generator */
        $generator = self::getDataGenerator()->get_plugin_generator('mod_booking');
        $booking = $generator->create_instance(['course' => $course->id]);
        $record = [
            'bookingid' => $booking->id,
            'text' => 'Exam ' . $participant,
            'course' => $course->id,
            'optiontype' => MOD_BOOKING_OPTIONTYPE_SLOTBOOKING,
            'maxanswers' => 20,
            'slot_enabled' => 1,
            'slot_type' => 'fixed',
            'slot_duration_minutes' => 60,
            'slot_interval_minutes' => 60,
            'slot_opening_time' => '09:00',
            'slot_closing_time' => '12:00',
            'slot_valid_from' => make_timestamp(2050, 1, 10),
            'slot_valid_until' => make_timestamp(2050, 1, 10),
            'slot_max_participants_per_slot' => 1,
            'slot_max_slots_per_user' => 1,
            'slot_booking_view_mode' => 'list',
            'slot_teachers_required' => 0,
        ];
        for ($day = 1; $day <= 7; $day++) {
            $record['slot_day_' . $day] = 1;
        }
        $optionid = (int)$generator->create_option((object)$record)->id;
        singleton_service::destroy_instance();
        $cmid = (int)singleton_service::get_instance_of_booking_option_settings($optionid)->cmid;
        planned_options::set_planned($optionid, true);

        $trainer = (int)self::getDataGenerator()->create_user()->id;
        (new teachers_handler($optionid))->subscribe_teacher_to_booking_option($trainer, $optionid, $cmid);
        $this->users[$participant] = (int)self::getDataGenerator()->create_user(['firstname' => ucfirst($participant)])->id;
        self::getDataGenerator()->enrol_user($this->users[$participant], $course->id, 'student');
        clerk_sources::set($optionid, clerk_sources::ENTITY, [$this->clerk]);
        assignments::save($optionid, [$this->users[$participant] => $this->clerk], 2);
        return $optionid;
    }

    /**
     * Starts and does a run.
     *
     * @param string $mode
     * @param bool $enrolclerks
     * @return \stdClass the run with its report
     */
    private static function do_run(string $mode, bool $enrolclerks): \stdClass {
        $batchid = batch_store::create($mode, 2, $enrolclerks);
        batch_workflow::run($batchid);
        return batch_store::get($batchid);
    }

    /**
     * Whether a user is in the course of an option.
     *
     * @param int $userid
     * @param string $option name of the participant whose option it is
     * @return bool
     */
    private function enrolled(int $userid, string $option): bool {
        return is_enrolled(\context_course::instance($this->courses[$option]), $userid);
    }

    /**
     * Without the switch, distributing enrols nobody; with it, the clerk is enrolled in both courses and noted.
     *
     * @return void
     */
    public function test_distribute_enrols_only_with_the_switch(): void {
        global $DB;

        self::do_run(batch_workflow::MODE_DISTRIBUTE, false);
        $this->assertFalse($this->enrolled($this->clerkuser, 'anna'));
        $this->assertSame(0, $DB->count_records(clerk_enrolment::TABLE));

        self::do_run(batch_workflow::MODE_DISTRIBUTE, true);
        $this->assertTrue($this->enrolled($this->clerkuser, 'anna'));
        $this->assertTrue($this->enrolled($this->clerkuser, 'ben'));
        $this->assertSame(2, $DB->count_records(clerk_enrolment::TABLE, ['userid' => $this->clerkuser]));
    }

    /**
     * Checking the current distribution takes its switch over: on enrols the clerk later, off unenrols the clerk again.
     *
     * @return void
     */
    public function test_recheck_switches_the_enrolment(): void {
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE, false);

        self::do_run(batch_workflow::MODE_RECHECK, true);
        $this->assertSame(1, (int)batch_store::get((int)$distribute->id)->enrolclerks);
        $this->assertTrue($this->enrolled($this->clerkuser, 'anna'));
        $this->assertTrue($this->enrolled($this->clerkuser, 'ben'));
        $this->assertSame((int)$distribute->id, (int)batch_workflow::current_distribution()->id, 'Still the same distribution.');

        self::do_run(batch_workflow::MODE_RECHECK, false);
        $this->assertSame(0, (int)batch_store::get((int)$distribute->id)->enrolclerks);
        $this->assertFalse($this->enrolled($this->clerkuser, 'anna'));
        $this->assertFalse($this->enrolled($this->clerkuser, 'ben'));
    }

    /**
     * A new distribution without the switch unenrols the clerks the old one enrolled.
     *
     * @return void
     */
    public function test_new_distribution_without_switch_unenrols(): void {
        global $DB;
        self::do_run(batch_workflow::MODE_DISTRIBUTE, true);
        $this->assertTrue($this->enrolled($this->clerkuser, 'anna'));

        self::do_run(batch_workflow::MODE_DISTRIBUTE, false);
        $this->assertFalse($this->enrolled($this->clerkuser, 'anna'));
        $this->assertSame(0, $DB->count_records(clerk_enrolment::TABLE));
    }

    /**
     * A clerk who is in the course anyway stays there and is not noted, so no run takes the clerk out.
     *
     * @return void
     */
    public function test_clerk_in_the_course_anyway_stays(): void {
        global $DB;
        self::getDataGenerator()->enrol_user($this->clerkuser, $this->courses['anna'], 'editingteacher');

        self::do_run(batch_workflow::MODE_DISTRIBUTE, true);
        $this->assertSame(0, $DB->count_records(clerk_enrolment::TABLE, ['courseid' => $this->courses['anna']]));

        self::do_run(batch_workflow::MODE_RECHECK, false);
        $this->assertTrue($this->enrolled($this->clerkuser, 'anna'));
    }

    /**
     * A new clerk set by the trainer is enrolled in that course; the old one leaves it, but stays in the other course,
     * where it is still the clerk.
     *
     * The change runs in real transactions, as on the page.
     *
     * @return void
     */
    public function test_change_of_clerk_follows(): void {
        $this->preventResetByRollback();
        $newuser = (int)self::getDataGenerator()->create_user()->id;
        $new = persons::get_or_create_for_user($newuser);
        clerk_sources::set($this->options['anna'], clerk_sources::ENTITY, [$this->clerk, $new]);
        self::do_run(batch_workflow::MODE_DISTRIBUTE, true);

        plan_editor::save_assignments($this->options['anna'], [$this->users['anna'] => $new], 2);

        $this->assertTrue($this->enrolled($newuser, 'anna'));
        $this->assertFalse($this->enrolled($this->clerkuser, 'anna'));
        $this->assertTrue($this->enrolled($this->clerkuser, 'ben'));
    }

    /**
     * A change of the clerk in a distribution without the switch enrols nobody.
     *
     * @return void
     */
    public function test_change_without_switch_enrols_nobody(): void {
        global $DB;
        $newuser = (int)self::getDataGenerator()->create_user()->id;
        $new = persons::get_or_create_for_user($newuser);
        clerk_sources::set($this->options['anna'], clerk_sources::ENTITY, [$this->clerk, $new]);
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE, false);
        $planid = (int)$DB->get_field(plan_store::TABLE_PLAN, 'id', [
            'batchid' => $distribute->id,
            'optionid' => $this->options['anna'],
        ]);

        plan_editor::change_clerk($planid, $this->users['anna'], $new, 2);

        $this->assertFalse($this->enrolled($newuser, 'anna'));
        $this->assertSame(0, $DB->count_records(clerk_enrolment::TABLE));
    }

    /**
     * The clerk sees the draft exams only if the distribution enrols the clerks, and the booked ones always.
     *
     * @return void
     */
    public function test_my_protocols_drafts_and_booked(): void {
        $this->assertSame([], my_protocols::for_user($this->options['anna'], $this->clerkuser));

        self::do_run(batch_workflow::MODE_DISTRIBUTE, false);
        $this->assertSame([], my_protocols::for_user($this->options['anna'], $this->clerkuser), 'No drafts without the switch.');

        self::do_run(batch_workflow::MODE_RECHECK, true);
        $exams = my_protocols::for_user($this->options['anna'], $this->clerkuser);
        $this->assertCount(1, $exams);
        $this->assertSame($this->users['anna'], $exams[0]->userid);
        $this->assertFalse($exams[0]->booked);
        $this->assertGreaterThan(0, $exams[0]->examinerentityid);

        self::do_run(batch_workflow::MODE_BOOK, false);
        $exams = my_protocols::for_user($this->options['anna'], $this->clerkuser);
        $this->assertCount(1, $exams);
        $this->assertTrue($exams[0]->booked);
        $this->assertGreaterThan(0, $exams[0]->examinerentityid);
        $this->assertTrue($this->enrolled($this->clerkuser, 'anna'), 'The clerk of a booked exam stays in the course.');

        $page = (new my_protocols_page($this->options['anna'], $this->clerkuser))->export_for_template(
            $GLOBALS['PAGE']->get_renderer('core')
        );
        $this->assertTrue($page['hasexams']);
        $this->assertStringContainsString('Anna', $page['exams'][0]['participant']);
        $this->assertNotSame('', $page['exams'][0]['examiner']);
    }

    /**
     * The menu of the option shows the clerk the link to the own protocols, and nothing to anybody else who may not plan.
     *
     * @return void
     */
    public function test_menu_link_for_the_clerk(): void {
        self::do_run(batch_workflow::MODE_DISTRIBUTE, true);
        $settings = singleton_service::get_instance_of_booking_option_settings($this->options['anna']);

        $this->setUser($this->clerkuser);
        $link = examplanning::add_options_to_col_actions($settings, null);
        $this->assertStringContainsString(get_string('myprotocols', 'bookingextension_examplanning'), $link);
        $this->assertStringContainsString('assign.php', $link);

        $this->setUser(self::getDataGenerator()->create_user());
        $this->assertSame('', examplanning::add_options_to_col_actions($settings, null));
    }
}
