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

use core\hook\navigation\primary_extend;

/**
 * Tests that a manager reaches the page that distributes and books all exams, without being an administrator.
 *
 * @package     bookingextension_examplanning
 * @category    test
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \bookingextension_examplanning\hook_callbacks
 */
final class hook_callbacks_test extends \advanced_testcase {
    /**
     * Does the main navigation of the current user have the entry?
     *
     * @return bool
     */
    private static function has_entry(): bool {
        global $PAGE;
        $PAGE = new \moodle_page();
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url('/');
        $primary = new \core\navigation\views\primary($PAGE);
        hook_callbacks::primary_extend(new primary_extend($primary));
        return (bool)$primary->find('bookingextension_examplanning_batch', \navigation_node::TYPE_CUSTOM);
    }

    /**
     * A manager has the right and the entry, a teacher has neither; with the planning switched off nobody has the entry.
     *
     * @return void
     */
    public function test_entry_for_manager_only(): void {
        global $DB;
        $this->resetAfterTest();
        set_config(examplanning::CONFIG_ENABLED, 1, 'bookingextension_examplanning');
        $system = \context_system::instance();
        $manager = self::getDataGenerator()->create_user();
        role_assign((int)$DB->get_field('role', 'id', ['shortname' => 'manager']), $manager->id, $system);
        $teacher = self::getDataGenerator()->create_user();
        self::getDataGenerator()->enrol_user($teacher->id, self::getDataGenerator()->create_course()->id, 'editingteacher');

        $this->setUser($manager);
        $this->assertFalse(has_capability('moodle/site:config', $system));
        $this->assertTrue(has_capability('bookingextension/examplanning:planall', $system));
        $this->assertTrue(self::has_entry());

        $this->setUser($teacher);
        $this->assertFalse(self::has_entry());

        $this->setUser($manager);
        set_config(examplanning::CONFIG_ENABLED, 0, 'bookingextension_examplanning');
        $this->assertFalse(self::has_entry());
    }
}
