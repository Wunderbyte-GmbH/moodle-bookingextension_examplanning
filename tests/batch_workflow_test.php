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
use bookingextension_examplanning\local\availability;
use bookingextension_examplanning\local\batch_workflow;
use bookingextension_examplanning\local\clerk_sources;
use bookingextension_examplanning\local\distribution\distribution_result;
use bookingextension_examplanning\local\distribution\distribution_strategy;
use bookingextension_examplanning\local\plan_store;
use bookingextension_examplanning\local\planned_options;
use local_entities\daily_limit;
use local_entities\persons;
use local_entities\planning_period;
use mod_booking\singleton_service;
use mod_booking\teachers_handler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/booking/lib.php');

/**
 * Tests the check that distributes all planned options in one calendar.
 *
 * Each option has its own course, so its own participants. The strategy is replaced by one with two fixed slots
 * that takes the first one in which examiner and clerk are free, so the test does not depend on the slot grid.
 *
 * @package     bookingextension_examplanning
 * @category    test
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \bookingextension_examplanning\local\batch_workflow
 * @covers      \bookingextension_examplanning\local\plan_runner
 */
final class batch_workflow_test extends \advanced_testcase {
    /** @var array<int, int> option id => course id, each option has its own course and so its own participants */
    private array $courses = [];

    /** @var int The clerk all options share. */
    private int $clerk = 0;

    /**
     * Creates the clerk.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->clerk = persons::get_or_create_for_user((int)self::getDataGenerator()->create_user()->id);

        set_config(examplanning::CONFIG_ENABLED, 1, 'bookingextension_examplanning');
        set_config(planning_period::CONFIG_START, '', 'local_entities');
        set_config(planning_period::CONFIG_END, '', 'local_entities');
        set_config(daily_limit::CONFIG_DEFAULT, 0, 'local_entities');
    }

    /**
     * An option in its own course with its own trainer and the shared clerk as source.
     *
     * @param bool $planned planned by the trainer
     * @return int option id
     */
    private function option(bool $planned = true): int {
        $course = self::getDataGenerator()->create_course();
        /** @var \mod_booking_generator $generator */
        $generator = self::getDataGenerator()->get_plugin_generator('mod_booking');
        $booking = $generator->create_instance(['course' => $course->id]);
        $cmid = (int)get_coursemodule_from_instance('booking', $booking->id)->id;
        $optionid = (int)$generator->create_option((object)[
            'bookingid' => $booking->id,
            'text' => 'Exam',
            'course' => $course->id,
        ])->id;
        $this->courses[$optionid] = (int)$course->id;
        $trainer = (int)self::getDataGenerator()->create_user()->id;
        (new teachers_handler($optionid))->subscribe_teacher_to_booking_option($trainer, $optionid, $cmid);
        clerk_sources::set($optionid, clerk_sources::ENTITY, [$this->clerk]);
        planned_options::set_planned($optionid, $planned);
        return $optionid;
    }

    /**
     * A participant of the course, with the shared clerk in the option or without clerk.
     *
     * @param int $optionid
     * @param bool $withclerk
     * @return int user id
     */
    private function participant(int $optionid, bool $withclerk = true): int {
        $userid = (int)self::getDataGenerator()->create_user()->id;
        self::getDataGenerator()->enrol_user($userid, $this->courses[$optionid], 'student');
        if ($withclerk) {
            assignments::save($optionid, [$userid => $this->clerk], 2);
        }
        return $userid;
    }

    /**
     * A strategy with two slots that takes the first slot in which examiner and clerk are free.
     *
     * @return distribution_strategy
     */
    private static function strategy(): distribution_strategy {
        return new class implements distribution_strategy {
            /**
             * Plans each participant in the first free of two slots.
             *
             * @param int|null $examinerentityid
             * @param array $clerks
             * @param array $slots
             * @param int $gap
             * @param availability $availability
             * @param int|null $seed
             * @return distribution_result
             */
            public function distribute(
                ?int $examinerentityid,
                array $clerks,
                array $slots,
                int $gap,
                availability $availability,
                ?int $seed = null
            ): distribution_result {
                $result = new distribution_result();
                foreach ($clerks as $userid => $clerk) {
                    if (!$clerk) {
                        $result->fail((int)$userid, [['reason' => distribution_result::NO_CLERK, 'role' => '', 'count' => 0]]);
                        continue;
                    }
                    foreach ([[1000, 2800], [3000, 4800]] as [$start, $end]) {
                        if (
                            $availability->reason((int)$examinerentityid, $start, $end) === null
                            && $availability->reason((int)$clerk, $start, $end) === null
                        ) {
                            $availability->reserve((int)$examinerentityid, $start, $end);
                            $availability->reserve((int)$clerk, $start, $end);
                            $result->plan((int)$userid, $start, $end);
                            continue 2;
                        }
                    }
                    $result->fail((int)$userid, [['reason' => availability::OCCUPIED, 'role' => 'clerk', 'count' => 2]]);
                }
                return $result;
            }
        };
    }

    /**
     * Two options share a clerk: the second option gets the next slot, not the same one. Options that are not planned
     * by the trainer are left out.
     *
     * @return void
     */
    public function test_options_share_one_calendar(): void {
        $first = $this->option();
        $second = $this->option();
        $this->option(false);
        $anna = $this->participant($first);
        $ben = $this->participant($second);

        $report = batch_workflow::check(self::strategy());

        $this->assertTrue($report['complete']);
        $this->assertSame([$first, $second], array_keys($report['options']));
        $this->assertSame([1000, 2800], $report['options'][$first]['planned'][$anna]);
        $this->assertSame([3000, 4800], $report['options'][$second]['planned'][$ben], 'The clerk is busy at 1000.');
    }

    /**
     * One participant who can not be planned makes the whole check incomplete, and the check stores nothing.
     *
     * @return void
     */
    public function test_one_unplanned_participant_makes_it_incomplete(): void {
        global $DB;
        $first = $this->option();
        $second = $this->option();
        $this->participant($first);
        $nobody = $this->participant($second, false);

        $report = batch_workflow::check(self::strategy());

        $this->assertFalse($report['complete']);
        $this->assertSame([], $report['options'][$first]['unplanned']);
        $this->assertSame(
            distribution_result::NO_CLERK,
            $report['options'][$second]['unplanned'][$nobody][0]['reason']
        );
        $this->assertSame(0, $DB->count_records(plan_store::TABLE_PLAN));
    }

    /**
     * Who is booked already is not distributed again but counted.
     *
     * @return void
     */
    public function test_booked_participants_are_counted(): void {
        global $DB;
        $optionid = $this->option();
        $booked = $this->participant($optionid);
        $open = $this->participant($optionid);
        $DB->insert_record('booking_answers', (object)[
            'bookingid' => singleton_service::get_instance_of_booking_option_settings($optionid)->bookingid,
            'optionid' => $optionid,
            'userid' => $booked,
            'waitinglist' => MOD_BOOKING_STATUSPARAM_BOOKED,
            'timemodified' => time(),
            'timecreated' => time(),
        ]);

        $report = batch_workflow::check(self::strategy());

        $this->assertSame(1, $report['options'][$optionid]['booked']);
        $this->assertSame([$open], array_keys($report['options'][$optionid]['planned']));
    }
}
