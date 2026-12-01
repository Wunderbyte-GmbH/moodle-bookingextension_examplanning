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
 * Callbacks of the extension on hooks of Moodle, registered in db/hooks.php.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hook_callbacks {
    /**
     * Adds the page that distributes and books all exams to the main navigation, for those who may use it.
     *
     * Managers do not see the administration tree, so this is their way to the page.
     *
     * @param primary_extend $hook
     * @return void
     */
    public static function primary_extend(primary_extend $hook): void {
        if (!isloggedin() || isguestuser() || !examplanning::is_globally_enabled()) {
            return;
        }
        if (!has_capability('bookingextension/examplanning:planall', \context_system::instance())) {
            return;
        }
        $hook->get_primaryview()->add(
            get_string('batch_title', 'bookingextension_examplanning'),
            new \moodle_url('/mod/booking/bookingextension/examplanning/batch.php'),
            \navigation_node::TYPE_CUSTOM,
            null,
            'bookingextension_examplanning_batch'
        );
    }
}
