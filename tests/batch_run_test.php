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
use bookingextension_examplanning\local\option_slots;
use bookingextension_examplanning\local\plan_editor;
use bookingextension_examplanning\local\plan_store;
use bookingextension_examplanning\local\planned_options;
use bookingextension_examplanning\output\batch_page;
use local_entities\daily_limit;
use local_entities\persons;
use local_entities\planning_period;
use local_entities\unavailability;
use mod_booking\booking_option;
use mod_booking\singleton_service;
use mod_booking\teachers_handler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/booking/lib.php');

/**
 * Tests the runs of the admin page: try, distribute and book, all or nothing over all options.
 *
 * Two slot booking options, each in its own course with its own trainer and one participant: Anna in the first,
 * Ben in the second. Both share one clerk. Each option has slots of an hour from 09:00 to 12:00 on 10 January 2050.
 *
 * @package     bookingextension_examplanning
 * @category    test
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \bookingextension_examplanning\local\batch_workflow
 * @covers      \bookingextension_examplanning\local\batch_store
 */
final class batch_run_test extends \advanced_testcase {
    /** @var int[] The two options. */
    private array $options = [];

    /** @var array<string, int> User ids of the participants. */
    private array $users = [];

    /** @var int Entity id of the clerk both options share. */
    private int $clerk = 0;

    /** @var int User whose booking breaks, 0 for none. */
    private static int $refused = 0;

    /**
     * Observer of a booking that breaks it for one user, like an error in the middle of the booking.
     *
     * Moodle catches exceptions of observers, but not errors.
     *
     * @param \core\event\base $event
     * @return void
     */
    public static function refuse(\core\event\base $event): void {
        if (self::$refused && (int)$event->relateduserid === self::$refused) {
            throw new \Error('The booking breaks.');
        }
    }

    /**
     * Creates the two options with their participants.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setTimezone('Europe/Vienna', 'Europe/Vienna');
        self::$refused = 0;

        set_config(examplanning::CONFIG_ENABLED, 1, 'bookingextension_examplanning');
        set_config(planning_period::CONFIG_START, '2050-01-01', 'local_entities');
        set_config(planning_period::CONFIG_END, '2050-01-31', 'local_entities');
        set_config(daily_limit::CONFIG_DEFAULT, 0, 'local_entities');

        $user = self::getDataGenerator()->create_user(['firstname' => 'Clerk', 'lastname' => 'Shared']);
        $this->clerk = persons::get_or_create_for_user((int)$user->id);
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
     * @return \stdClass the run with its report
     */
    private static function do_run(string $mode): \stdClass {
        $batchid = batch_store::create($mode, 2);
        batch_workflow::run($batchid);
        return batch_store::get($batchid);
    }

    /**
     * Number of booked answers of both options.
     *
     * @return int
     */
    private function bookings(): int {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(array_values($this->options), SQL_PARAMS_NAMED);
        $params['booked'] = MOD_BOOKING_STATUSPARAM_BOOKED;
        return $DB->count_records_select('booking_answers', "optionid $insql AND waitinglist = :booked", $params);
    }

    /**
     * Try reports and stores no plan; distribute stores one plan per option with the run; book books both.
     *
     * @return void
     */
    public function test_try_distribute_book(): void {
        global $DB;

        $try = self::do_run(batch_workflow::MODE_TRY);
        $this->assertSame(batch_store::DONE, $try->status);
        $this->assertSame(1, (int)$try->complete);
        $this->assertSame(0, $DB->count_records(plan_store::TABLE_PLAN));

        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $this->assertSame(1, (int)$distribute->complete);
        $plans = $DB->get_records(plan_store::TABLE_PLAN, ['batchid' => $distribute->id]);
        $this->assertCount(2, $plans);
        foreach ($plans as $plan) {
            $this->assertSame(plan_store::READY, $plan->status);
        }
        $slots = [];
        foreach ($this->options as $name => $optionid) {
            $slots[] = (int)$distribute->report['options'][$optionid]['planned'][$this->users[$name]][0];
        }
        $this->assertNotSame($slots[0], $slots[1], 'The shared clerk is not planned twice at the same time.');
        $this->assertSame(0, $this->bookings());

        $book = self::do_run(batch_workflow::MODE_BOOK);
        $this->assertSame(1, (int)$book->complete);
        $this->assertSame(2, $this->bookings());
        foreach ($plans as $plan) {
            $this->assertSame(plan_store::BOOKED, plan_store::get((int)$plan->id)->status);
        }
    }

    /**
     * If one participant can not be planned, distribute stores nothing at all.
     *
     * @return void
     */
    public function test_distribute_stores_nothing_when_incomplete(): void {
        global $DB;
        assignments::save($this->options['ben'], [$this->users['ben'] => 0], 2);

        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);

        $this->assertSame(batch_store::DONE, $distribute->status);
        $this->assertSame(0, (int)$distribute->complete);
        $this->assertSame(0, $DB->count_records(plan_store::TABLE_PLAN));
    }

    /**
     * Book without a complete distribution books nothing and says why.
     *
     * @return void
     */
    public function test_book_without_distribution(): void {
        $book = self::do_run(batch_workflow::MODE_BOOK);

        $this->assertSame(0, (int)$book->complete);
        $this->assertSame('nodistribution', $book->report['error']);
        $this->assertSame(0, $this->bookings());
    }

    /**
     * If a plan does not work any more, nothing is booked and the option is named.
     *
     * @return void
     */
    public function test_book_checks_all_first(): void {
        self::do_run(batch_workflow::MODE_DISTRIBUTE);
        // The clerk is absent the whole day now.
        unavailability::replace_in_window(
            $this->clerk,
            make_timestamp(2050, 1, 10),
            make_timestamp(2050, 1, 11),
            [],
            [['starttime' => make_timestamp(2050, 1, 10), 'endtime' => make_timestamp(2050, 1, 11)]]
        );

        $book = self::do_run(batch_workflow::MODE_BOOK);

        $this->assertSame(0, (int)$book->complete);
        $this->assertNotNull($book->report['options'][$this->options['anna']]['problem']);
        $this->assertNotNull($book->report['options'][$this->options['ben']]['problem']);
        $this->assertSame(0, $this->bookings());
    }

    /**
     * The trainer of Ben can not move Ben into the slot of Anna: the shared clerk is busy there in the draft plan of
     * the other option of the same distribution.
     *
     * @return void
     */
    public function test_change_sees_the_drafts_of_the_other_options(): void {
        global $DB;
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $plans = $DB->get_records_menu(plan_store::TABLE_PLAN, ['batchid' => $distribute->id], '', 'optionid, id');
        $anna = plan_store::items((int)$plans[$this->options['anna']])[$this->users['anna']];

        $this->expectException(\moodle_exception::class);
        plan_editor::move((int)$plans[$this->options['ben']], $this->users['ben'], (int)$anna->slotstart);
    }

    /**
     * A conflict between the draft plans of two options is found before anything is booked, in both options.
     *
     * @return void
     */
    public function test_book_finds_conflicts_between_drafts_first(): void {
        global $DB;
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $plans = $DB->get_records_menu(plan_store::TABLE_PLAN, ['batchid' => $distribute->id], '', 'optionid, id');
        $anna = plan_store::items((int)$plans[$this->options['anna']])[$this->users['anna']];
        $DB->set_field(plan_store::TABLE_ITEM, 'slotstart', $anna->slotstart, ['planid' => $plans[$this->options['ben']]]);
        $DB->set_field(plan_store::TABLE_ITEM, 'slotend', $anna->slotend, ['planid' => $plans[$this->options['ben']]]);

        $book = self::do_run(batch_workflow::MODE_BOOK);

        $this->assertSame(0, (int)$book->complete);
        $this->assertNotNull($book->report['options'][$this->options['anna']]['problem']);
        $this->assertNotNull($book->report['options'][$this->options['ben']]['problem']);
        $this->assertSame(0, $this->bookings());
    }

    /**
     * A new distribution replaces the old one: its draft plans and a draft plan of the option page are superseded and
     * can no longer be changed; booking books the new one.
     *
     * @return void
     */
    public function test_new_distribution_supersedes_the_old_one(): void {
        global $DB;
        $own = plan_store::create($this->options['anna'], null, 2);
        plan_store::set_status($own, plan_store::READY);
        $first = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $second = self::do_run(batch_workflow::MODE_DISTRIBUTE);

        $old = $DB->get_records(plan_store::TABLE_PLAN, ['batchid' => $first->id]);
        $this->assertCount(2, $old);
        foreach ($old as $plan) {
            $this->assertSame(plan_store::SUPERSEDED, $plan->status);
        }
        $this->assertSame(plan_store::SUPERSEDED, plan_store::get($own)->status);
        foreach ($DB->get_records(plan_store::TABLE_PLAN, ['batchid' => $second->id]) as $plan) {
            $this->assertSame(plan_store::READY, $plan->status);
        }
        $this->assertSame((int)$second->id, (int)batch_workflow::current_distribution()->id);

        $oldplanid = (int)reset($old)->id;
        $this->expectException(\moodle_exception::class);
        plan_editor::move($oldplanid, $this->users['anna'], (int)plan_store::items($oldplanid)[$this->users['anna']]->slotstart);
    }

    /**
     * If the newest distribution is not complete, booking books nothing, also if an older one was complete; the older
     * draft plans stay as they are.
     *
     * @return void
     */
    public function test_book_only_the_newest_distribution(): void {
        global $DB;
        $first = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        assignments::save($this->options['ben'], [$this->users['ben'] => 0], 2);
        $second = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $this->assertSame(0, (int)$second->complete);

        $this->assertNull(batch_workflow::current_distribution());
        $book = self::do_run(batch_workflow::MODE_BOOK);
        $this->assertSame('nodistribution', $book->report['error']);
        $this->assertSame(0, $this->bookings());
        foreach ($DB->get_records(plan_store::TABLE_PLAN, ['batchid' => $first->id]) as $plan) {
            $this->assertSame(plan_store::READY, $plan->status);
        }
    }

    /**
     * A change by hand notes who did it and when.
     *
     * @return void
     */
    public function test_change_by_hand_is_noted(): void {
        global $DB;
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $planid = (int)$DB->get_field(plan_store::TABLE_PLAN, 'id', [
            'batchid' => $distribute->id,
            'optionid' => $this->options['anna'],
        ]);
        $this->assertSame(0, (int)plan_store::items($planid)[$this->users['anna']]->usermodified);

        $free = option_slots::slots($this->options['anna'])[2];
        plan_editor::move($planid, $this->users['anna'], $free[0]);

        $item = plan_store::items($planid)[$this->users['anna']];
        $this->assertSame($free[0], (int)$item->slotstart);
        $this->assertSame(2, (int)$item->usermodified);
        $this->assertGreaterThan(0, (int)$item->timemodified);
    }

    /**
     * The assignment form changes the draft plan with it: a free clerk is taken over, a clerk who is absent in the slot
     * is refused and nothing is saved.
     *
     * The refused change rolls back; inside the transaction of PHPUnit that rollback would block the next change, so the
     * test runs with real transactions.
     *
     * @return void
     */
    public function test_assignment_form_changes_the_draft_plan(): void {
        global $DB;
        $this->preventResetByRollback();
        $free = persons::get_or_create_for_user((int)self::getDataGenerator()->create_user()->id);
        $absent = persons::get_or_create_for_user((int)self::getDataGenerator()->create_user()->id);
        clerk_sources::set($this->options['anna'], clerk_sources::ENTITY, [$this->clerk, $free, $absent]);
        unavailability::replace_in_window(
            $absent,
            make_timestamp(2050, 1, 10),
            make_timestamp(2050, 1, 11),
            [],
            [['starttime' => make_timestamp(2050, 1, 10), 'endtime' => make_timestamp(2050, 1, 11)]]
        );
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $planid = (int)$DB->get_field(plan_store::TABLE_PLAN, 'id', [
            'batchid' => $distribute->id,
            'optionid' => $this->options['anna'],
        ]);

        try {
            plan_editor::save_assignments($this->options['anna'], [$this->users['anna'] => $absent], 2);
            $this->fail('The absent clerk must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame($this->clerk, (int)plan_store::items($planid)[$this->users['anna']]->clerkentityid);
            $this->assertSame($this->clerk, assignments::get($this->options['anna'])[$this->users['anna']]);
        }

        plan_editor::save_assignments($this->options['anna'], [$this->users['anna'] => $free], 2);
        $this->assertSame($free, (int)plan_store::items($planid)[$this->users['anna']]->clerkentityid);
        $this->assertSame($free, assignments::get($this->options['anna'])[$this->users['anna']]);
    }

    /**
     * A draft plan discarded by the assignment form is not forgotten: the admin page names it, booking books nothing, and
     * after a new distribution all exams can be booked.
     *
     * @return void
     */
    public function test_discarded_plan_blocks_booking_until_distributed_again(): void {
        global $DB, $PAGE;
        self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $anna = $this->options['anna'];
        $DB->set_field('booking_slot_config', 'slot_duration_minutes', 30, ['optionid' => $anna]);
        booking_option::purge_cache_for_option($anna);
        singleton_service::destroy_instance();
        $this->assertNotNull(plan_editor::save_assignments($anna, [$this->users['anna'] => $this->clerk], 2));
        $discarded = get_string('batch_discarded', 'bookingextension_examplanning');

        $page = new batch_page(new \moodle_url('/'));
        $current = $page->export_for_template($PAGE->get_renderer('core'))['current'];
        $this->assertCount(2, $current);
        $this->assertContains($discarded, array_column($current, 'problem'));

        $book = self::do_run(batch_workflow::MODE_BOOK);
        $this->assertSame(0, (int)$book->complete);
        $this->assertSame($discarded, $book->report['options'][$anna]['problem']);
        $this->assertNull($book->report['options'][$this->options['ben']]['problem']);
        $this->assertSame(0, $this->bookings());

        $this->assertSame(1, (int)self::do_run(batch_workflow::MODE_DISTRIBUTE)->complete);
        $this->assertSame(1, (int)self::do_run(batch_workflow::MODE_BOOK)->complete);
        $this->assertSame(2, $this->bookings());
    }

    /**
     * A new participant of the course of an option, with the shared clerk.
     *
     * @param string $option name of the participant whose option it is
     * @param bool $withclerk
     * @return int user id
     */
    private function new_participant(string $option, bool $withclerk = true): int {
        $optionid = $this->options[$option];
        $userid = (int)self::getDataGenerator()->create_user()->id;
        self::getDataGenerator()->enrol_user($userid, clerk_enrolment::course_of_option($optionid), 'student');
        if ($withclerk) {
            assignments::save($optionid, [$userid => $this->clerk], 2);
        }
        return $userid;
    }

    /**
     * Checking the current distribution keeps the change of the trainer and adds a new participant into a free slot.
     *
     * @return void
     */
    public function test_recheck_keeps_changes_and_adds_new_participants(): void {
        global $DB;
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $planid = (int)$DB->get_field(plan_store::TABLE_PLAN, 'id', [
            'batchid' => $distribute->id,
            'optionid' => $this->options['anna'],
        ]);
        $moved = option_slots::slots($this->options['anna'])[2];
        plan_editor::move($planid, $this->users['anna'], $moved[0]);
        $carl = $this->new_participant('anna');

        $recheck = self::do_run(batch_workflow::MODE_RECHECK);

        $this->assertSame(1, (int)$recheck->complete);
        $this->assertSame(1, $recheck->report['options'][$this->options['anna']]['added']);
        $this->assertSame(1, $recheck->report['options'][$this->options['anna']]['kept']);
        $items = plan_store::items($planid);
        $this->assertSame($moved[0], (int)$items[$this->users['anna']]->slotstart, 'The change of the trainer stays.');
        $this->assertNotNull($items[$carl]->slotstart);
        $busy = [];
        foreach ($DB->get_records_select(plan_store::TABLE_ITEM, 'clerkentityid = ?', [$this->clerk]) as $item) {
            $this->assertArrayNotHasKey((int)$item->slotstart, $busy, 'The shared clerk is not planned twice.');
            $busy[(int)$item->slotstart] = true;
        }
        $this->assertSame((int)$distribute->id, (int)batch_workflow::current_distribution()->id, 'No new distribution.');
    }

    /**
     * Who is no longer open (here: booked in another way) leaves the plan; an empty plan is no longer part of it.
     *
     * @return void
     */
    public function test_recheck_removes_who_left(): void {
        global $DB;
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $planid = (int)$DB->get_field(plan_store::TABLE_PLAN, 'id', [
            'batchid' => $distribute->id,
            'optionid' => $this->options['ben'],
        ]);
        $DB->insert_record('booking_answers', (object)[
            'bookingid' => singleton_service::get_instance_of_booking_option_settings($this->options['ben'])->bookingid,
            'optionid' => $this->options['ben'],
            'userid' => $this->users['ben'],
            'waitinglist' => MOD_BOOKING_STATUSPARAM_BOOKED,
            'timemodified' => time(),
            'timecreated' => time(),
        ]);

        $recheck = self::do_run(batch_workflow::MODE_RECHECK);

        $this->assertSame(1, (int)$recheck->complete);
        $this->assertSame(1, $recheck->report['options'][$this->options['ben']]['removed']);
        $this->assertSame([], plan_store::items($planid));
        $this->assertSame(plan_store::SUPERSEDED, plan_store::get($planid)->status);

        // The empty plan does not keep the others from being booked.
        $book = self::do_run(batch_workflow::MODE_BOOK);
        $this->assertSame(1, (int)$book->complete);
        $this->assertSame(1, $book->report['options'][$this->options['anna']]['booked']);
    }

    /**
     * If a new participant does not fit, nothing is changed, also not the participants who left.
     *
     * PHPUnit runs each test in a transaction, in which the rollback would only be nested; without it, it is real.
     *
     * @return void
     */
    public function test_recheck_changes_nothing_when_a_new_participant_does_not_fit(): void {
        global $DB;
        $this->preventResetByRollback();
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $items = $DB->count_records(plan_store::TABLE_ITEM);
        $nobody = $this->new_participant('ben', false);

        $recheck = self::do_run(batch_workflow::MODE_RECHECK);

        $this->assertSame(0, (int)$recheck->complete);
        $this->assertArrayHasKey($nobody, $recheck->report['options'][$this->options['ben']]['unplanned']);
        $this->assertSame($items, $DB->count_records(plan_store::TABLE_ITEM));
        $this->assertSame((int)$distribute->id, (int)batch_workflow::current_distribution()->id);
    }

    /**
     * Without a distribution there is nothing to check.
     *
     * @return void
     */
    public function test_recheck_without_distribution(): void {
        $recheck = self::do_run(batch_workflow::MODE_RECHECK);
        $this->assertSame('nodistribution', $recheck->report['error']);
    }

    /**
     * An option that is no longer planned by the trainer after the distribution makes booking fail, all or nothing.
     *
     * @return void
     */
    public function test_book_refuses_an_option_that_is_no_longer_linked(): void {
        self::do_run(batch_workflow::MODE_DISTRIBUTE);
        planned_options::set_planned($this->options['ben'], false);

        $book = self::do_run(batch_workflow::MODE_BOOK);

        $this->assertSame(0, (int)$book->complete);
        $this->assertSame(
            get_string('batch_notplanned', 'bookingextension_examplanning'),
            $book->report['options'][$this->options['ben']]['problem']
        );
        $this->assertNull($book->report['options'][$this->options['anna']]['problem']);
        $this->assertSame(0, $this->bookings());
    }

    /**
     * While the exam planning is switched off, there are no exams to distribute and nothing is booked.
     *
     * @return void
     */
    public function test_switched_off_planning_does_nothing(): void {
        global $DB;
        self::do_run(batch_workflow::MODE_DISTRIBUTE);
        set_config(examplanning::CONFIG_ENABLED, 0, 'bookingextension_examplanning');

        $this->assertSame([], batch_workflow::option_ids());
        $book = self::do_run(batch_workflow::MODE_BOOK);
        $this->assertSame(0, (int)$book->complete);
        $this->assertSame(0, $this->bookings());

        $plans = $DB->count_records(plan_store::TABLE_PLAN);
        self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $this->assertSame($plans, $DB->count_records(plan_store::TABLE_PLAN), 'No new draft plans.');
    }

    /**
     * An exam at a time for which the option has no slot (any more) is not booked, and nothing else either.
     *
     * @return void
     */
    public function test_book_checks_that_the_slot_exists(): void {
        global $DB;
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $planid = (int)$DB->get_field(plan_store::TABLE_PLAN, 'id', [
            'batchid' => $distribute->id,
            'optionid' => $this->options['ben'],
        ]);
        // 13:00 is after the closing time; nobody is busy then, but there is no such slot.
        $start = make_timestamp(2050, 1, 10, 13, 0);
        $DB->set_field(plan_store::TABLE_ITEM, 'slotstart', $start, ['planid' => $planid]);
        $DB->set_field(plan_store::TABLE_ITEM, 'slotend', $start + HOURSECS, ['planid' => $planid]);

        $book = self::do_run(batch_workflow::MODE_BOOK);

        $this->assertSame(0, (int)$book->complete);
        $this->assertStringContainsString(
            get_string('change_noslot', 'bookingextension_examplanning'),
            $book->report['options'][$this->options['ben']]['problem']
        );
        $this->assertSame(0, $this->bookings());
    }

    /**
     * If the second booking fails although the check was fine, the first one is rolled back: the booking of Ben breaks
     * in the middle, which no check can foresee.
     *
     * PHPUnit runs each test in a transaction, in which a rollback of the run would only be nested. Without it the
     * rollback is real.
     *
     * @return void
     */
    public function test_failing_booking_rolls_back_all(): void {
        global $DB;
        $this->preventResetByRollback();
        $distribute = self::do_run(batch_workflow::MODE_DISTRIBUTE);
        $plans = $DB->get_records_menu(plan_store::TABLE_PLAN, ['batchid' => $distribute->id], '', 'optionid, id');
        // The booking of Ben breaks after the check: an observer of the booking throws an error.
        self::$refused = $this->users['ben'];
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => '\\mod_booking\\event\\bookingoption_booked',
            'callback' => self::class . '::refuse',
            'internal' => true,
        ]]);

        $book = self::do_run(batch_workflow::MODE_BOOK);

        $this->assertSame(0, (int)$book->complete);
        $this->assertNull($book->report['options'][$this->options['anna']]['problem']);
        $this->assertNotNull($book->report['options'][$this->options['ben']]['problem']);
        $this->assertSame(0, $book->report['options'][$this->options['anna']]['booked']);
        $this->assertSame(0, $this->bookings(), 'The booking of Anna is rolled back.');
        foreach ($plans as $planid) {
            $this->assertSame(plan_store::READY, plan_store::get((int)$planid)->status);
        }
    }
}
