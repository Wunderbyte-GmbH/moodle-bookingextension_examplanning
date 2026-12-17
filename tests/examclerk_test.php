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
use bookingextension_examplanning\local\distribution\distribution_result;
use bookingextension_examplanning\local\occupations;
use bookingextension_examplanning\local\option_slots;
use bookingextension_examplanning\local\plan_confirmer;
use bookingextension_examplanning\local\plan_store;
use bookingextension_examplanning\local\planned_options;
use local_entities\persons;
use local_entities\planning_period;
use mod_booking\placeholders\placeholders_info;
use mod_booking\singleton_service;
use mod_booking\task\send_mail_by_rule_adhoc;
use mod_booking\teachers_handler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/booking/lib.php');

/**
 * Tests the placeholder {examclerk}, alone and in the mails of booking rules about a booked exam.
 *
 * @package     bookingextension_examplanning
 * @category    test
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \bookingextension_examplanning\placeholders\examclerk
 * @covers      \bookingextension_examplanning\local\occupations::clerk_of_participant
 */
final class examclerk_test extends \advanced_testcase {
    /** @var int The option. */
    private int $optionid = 0;

    /** @var int The course module of the booking instance. */
    private int $cmid = 0;

    /** @var int The draft plan. */
    private int $planid = 0;

    /** @var array<string, int> User ids of anna, ben and tom, the trainer. */
    private array $users = [];

    /**
     * An option with a draft plan: Anna with the clerk Cleo Clerk, Ben with the clerk Carl Clerk.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $datagenerator = self::getDataGenerator();
        $course = $datagenerator->create_course();
        /** @var \mod_booking_generator $generator */
        $generator = $datagenerator->get_plugin_generator('mod_booking');
        $booking = $generator->create_instance(['course' => $course->id]);
        $record = [
            'bookingid' => $booking->id,
            'text' => 'Exam',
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
        $this->optionid = (int)$generator->create_option((object)$record)->id;
        singleton_service::destroy_instance();
        $this->cmid = (int)singleton_service::get_instance_of_booking_option_settings($this->optionid)->cmid;

        set_config(examplanning::CONFIG_ENABLED, 1, 'bookingextension_examplanning');
        set_config(planning_period::CONFIG_START, '2050-01-01', 'local_entities');
        set_config(planning_period::CONFIG_END, '2050-01-31', 'local_entities');
        planned_options::set_planned($this->optionid, true);

        $this->users['tom'] = (int)$datagenerator->create_user(['firstname' => 'Tom', 'lastname' => 'Trainer'])->id;
        (new teachers_handler($this->optionid))->subscribe_teacher_to_booking_option(
            $this->users['tom'],
            $this->optionid,
            $this->cmid
        );
        $clerks = [];
        foreach (['anna' => 'Cleo', 'ben' => 'Carl'] as $participant => $clerk) {
            $this->users[$participant] = (int)$datagenerator->create_user(['firstname' => ucfirst($participant)])->id;
            $datagenerator->enrol_user($this->users[$participant], $course->id, 'student');
            $user = $datagenerator->create_user(['firstname' => $clerk, 'lastname' => 'Clerk']);
            $clerks[$this->users[$participant]] = persons::get_or_create_for_user((int)$user->id);
        }
        clerk_sources::set($this->optionid, clerk_sources::ENTITY, array_values($clerks));
        assignments::save($this->optionid, $clerks, 2);

        $slots = option_slots::slots($this->optionid);
        $result = new distribution_result();
        $result->plan($this->users['anna'], ...$slots[0]);
        $result->plan($this->users['ben'], ...$slots[1]);
        $this->planid = plan_store::create($this->optionid, null, 2);
        plan_store::save_result($this->planid, persons::get_or_create_for_user($this->users['tom']), $clerks, $result);
    }

    /**
     * Renders the placeholder.
     *
     * @param string $recipient name of the user the text is for
     * @param string|null $participant name of the participant the event of the rule is about, null without an event
     * @return string
     */
    private function render(string $recipient, ?string $participant = null): string {
        $rulejson = $participant === null
            ? null
            : json_encode(['datafromevent' => ['relateduserid' => $this->users[$participant]]]);
        return placeholders_info::render_text(
            'Clerk: {examclerk}.',
            $this->cmid,
            $this->optionid,
            $this->users[$recipient],
            0,
            0,
            0,
            MOD_BOOKING_DESCRIPTION_MAIL,
            $rulejson
        );
    }

    /**
     * Without an event it is the clerk of the recipient. With an event it is the clerk of the participant of the event,
     * also when the examiner or another participant is the recipient.
     *
     * @return void
     */
    public function test_clerk_of_the_participant(): void {
        plan_confirmer::confirm($this->planid, 2);

        $this->assertSame('Clerk: Cleo Clerk.', $this->render('anna'));
        $this->assertSame('Clerk: Carl Clerk.', $this->render('ben'));
        $this->assertSame('Clerk: Cleo Clerk.', $this->render('tom', 'anna'));
        $this->assertSame('Clerk: Carl Clerk.', $this->render('tom', 'ben'));
        $this->assertSame('Clerk: Carl Clerk.', $this->render('anna', 'ben'));
    }

    /**
     * A draft plan is not told: without a booked exam the placeholder is empty.
     *
     * @return void
     */
    public function test_empty_without_a_booked_exam(): void {
        $this->assertSame('Clerk: .', $this->render('anna'));
        $this->assertSame('Clerk: .', $this->render('tom', 'anna'));
    }

    /**
     * A mail about a cancelled exam can still name the clerk.
     *
     * @return void
     */
    public function test_cancelled_exam_keeps_the_clerk(): void {
        global $DB;
        plan_confirmer::confirm($this->planid, 2);
        $DB->set_field(occupations::TABLE, 'timecancelled', time(), ['userid' => $this->users['anna']]);

        $this->assertSame('Clerk: Cleo Clerk.', $this->render('tom', 'anna'));
    }

    /**
     * The placeholder is in the list of the rule form only while the exam planning is switched on.
     *
     * @return void
     */
    public function test_is_offered_while_switched_on(): void {
        $this->assertTrue(placeholders\examclerk::is_applicable());
        $this->assertStringContainsString('{examclerk}', placeholders_info::return_list_of_placeholders());

        set_config(examplanning::CONFIG_ENABLED, 0, 'bookingextension_examplanning');
        $this->assertFalse(placeholders\examclerk::is_applicable());
    }

    /**
     * When the plan is booked, one rule writes to each participant and one to the examiner per exam, each mail with the
     * participant, the slot and the clerk of that exam.
     *
     * @return void
     */
    public function test_mails_of_the_rules(): void {
        /** @var \mod_booking_generator $generator */
        $generator = self::getDataGenerator()->get_plugin_generator('mod_booking');
        $conditions = [
            'select_user_from_event' => '{"userfromeventtype":"relateduserid"}',
            'select_teacher_in_bo' => '',
        ];
        foreach ($conditions as $condition => $conditiondata) {
            $generator->create_rule([
                'name' => $condition,
                'rulename' => 'rule_react_on_event',
                'conditionname' => $condition,
                'conditiondata' => $conditiondata,
                'actionname' => 'send_mail',
                'actiondata' => json_encode([
                    'subject' => 'Exam',
                    'template' => 'Of {firstnamerelated}, slot {slotsbooked}, clerk {examclerk}!',
                    'templateformat' => FORMAT_HTML,
                ]),
                'ruledata' => json_encode([
                    'boevent' => '\mod_booking\event\bookinganswer_slotbooked',
                    'aftercompletion' => 0,
                    'condition' => 0,
                ]),
            ]);
        }

        $sink = $this->redirectMessages();
        plan_confirmer::confirm($this->planid, 2);
        $this->expectOutputRegex('/mail successfully sent/');
        $this->runAdhocTasks('\\' . send_mail_by_rule_adhoc::class);
        $mails = [];
        foreach ($sink->get_messages() as $message) {
            preg_match('/Of (\w+), slot (.*2050.*), clerk (.*)!/', $message->fullmessagehtml, $found);
            $mails[] = [(int)$message->useridto, $found[1] ?? '', $found[3] ?? ''];
        }
        $sink->close();

        $this->assertEqualsCanonicalizing([
            [$this->users['anna'], 'Anna', 'Cleo Clerk'],
            [$this->users['ben'], 'Ben', 'Carl Clerk'],
            [$this->users['tom'], 'Anna', 'Cleo Clerk'],
            [$this->users['tom'], 'Ben', 'Carl Clerk'],
        ], $mails);
    }
}
