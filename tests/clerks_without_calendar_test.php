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
use bookingextension_examplanning\local\clerk_sources;
use bookingextension_examplanning\local\clerks_without_calendar;
use bookingextension_examplanning\local\planned_options;
use local_entities\always_free;
use local_entities\persons;
use local_entities\planning_period;
use local_entities\unavailability;
use mod_booking\singleton_service;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/booking/lib.php');

/**
 * Tests the list of clerks who may not have looked at their calendar.
 *
 * One planned option with three participants, each with an own clerk. The planning period is 16 to 30 November 2026.
 *
 * @package     bookingextension_examplanning
 * @category    test
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \bookingextension_examplanning\local\clerks_without_calendar
 */
final class clerks_without_calendar_test extends \advanced_testcase {
    /** @var int The option. */
    private int $optionid = 0;

    /** @var array<string, int> user ids of the participants */
    private array $users = [];

    /** @var array<string, int> entity ids of the clerks */
    private array $clerks = [];

    /**
     * Creates the option, the participants and their clerks.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setTimezone('Europe/Vienna', 'Europe/Vienna');

        set_config(examplanning::CONFIG_ENABLED, 1, 'bookingextension_examplanning');
        set_config(planning_period::CONFIG_START, '2026-11-16', 'local_entities');
        set_config(planning_period::CONFIG_END, '2026-11-30', 'local_entities');

        $course = self::getDataGenerator()->create_course();
        /** @var \mod_booking_generator $generator */
        $generator = self::getDataGenerator()->get_plugin_generator('mod_booking');
        $booking = $generator->create_instance(['course' => $course->id]);
        $this->optionid = (int)$generator->create_option((object)[
            'bookingid' => $booking->id,
            'text' => 'Exam',
            'course' => $course->id,
        ])->id;
        planned_options::set_planned($this->optionid, true);

        $assign = [];
        foreach (['a', 'b', 'c'] as $name) {
            $this->users[$name] = (int)self::getDataGenerator()->create_user()->id;
            self::getDataGenerator()->enrol_user($this->users[$name], $course->id, 'student');
            $this->clerks[$name] = persons::get_or_create_for_user((int)self::getDataGenerator()->create_user()->id);
            $assign[$this->users[$name]] = $this->clerks[$name];
        }
        clerk_sources::set($this->optionid, clerk_sources::ENTITY, array_values($this->clerks));
        assignments::save($this->optionid, $assign, 2);
    }

    /**
     * A time in Vienna.
     *
     * @param string $time
     * @return int
     */
    private static function at(string $time): int {
        return (new \DateTimeImmutable($time, new \DateTimeZone('Europe/Vienna')))->getTimestamp();
    }

    /**
     * An absence of a clerk.
     *
     * @param string $clerk
     * @param string $day e.g. '2026-11-20'
     * @return void
     */
    private function absent(string $clerk, string $day): void {
        unavailability::replace_in_window(
            $this->clerks[$clerk],
            self::at($day . ' 00:00'),
            self::at($day . ' 00:00') + DAYSECS,
            [],
            [['starttime' => self::at($day . ' 08:00'), 'endtime' => self::at($day . ' 12:00')]]
        );
    }

    /**
     * Clerk A has an absence in the period, clerk B confirmed, clerk C did nothing: only C is on the list.
     *
     * @return void
     */
    public function test_only_who_did_nothing(): void {
        $this->absent('a', '2026-11-20');
        always_free::set($this->clerks['b'], true, 2);

        $this->assertSame([$this->clerks['c'] => [$this->optionid]], clerks_without_calendar::find());
    }

    /**
     * An absence outside the period does not count.
     *
     * @return void
     */
    public function test_absence_outside_the_period_does_not_count(): void {
        $this->absent('a', '2026-12-10');

        $this->assertArrayHasKey($this->clerks['a'], clerks_without_calendar::find());
    }

    /**
     * A clerk whose participant is booked is not on the list.
     *
     * @return void
     */
    public function test_booked_participant_does_not_count(): void {
        global $DB;
        $DB->insert_record('booking_answers', (object)[
            'bookingid' => singleton_service::get_instance_of_booking_option_settings($this->optionid)->bookingid,
            'optionid' => $this->optionid,
            'userid' => $this->users['c'],
            'waitinglist' => MOD_BOOKING_STATUSPARAM_BOOKED,
            'timemodified' => time(),
            'timecreated' => time(),
        ]);

        $this->assertArrayNotHasKey($this->clerks['c'], clerks_without_calendar::find());
        $this->assertArrayHasKey($this->clerks['a'], clerks_without_calendar::find());
    }

    /**
     * Without a planning period, or in an option that is not planned, nobody is on the list.
     *
     * @return void
     */
    public function test_no_period_or_not_planned(): void {
        set_config(planning_period::CONFIG_START, '', 'local_entities');
        $this->assertSame([], clerks_without_calendar::find());

        set_config(planning_period::CONFIG_START, '2026-11-16', 'local_entities');
        planned_options::set_planned($this->optionid, false);
        $this->assertSame([], clerks_without_calendar::find());
    }
}
