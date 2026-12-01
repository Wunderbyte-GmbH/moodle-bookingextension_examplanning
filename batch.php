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
 * Distributes and books the exams of all planned options at once: try, distribute, book.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/user/lib.php');

use bookingextension_examplanning\local\batch_store;
use bookingextension_examplanning\local\batch_workflow;
use bookingextension_examplanning\output\batch_page;
use bookingextension_examplanning\task\run_batch;

// Not only administrators: whoever may distribute and book all exams, e.g. a manager, uses this page.
$url = new moodle_url('/mod/booking/bookingextension/examplanning/batch.php');
$context = context_system::instance();
$PAGE->set_context($context);
$PAGE->set_url($url);
require_login(null, false);
require_capability('bookingextension/examplanning:planall', $context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('batch_title', 'bookingextension_examplanning'));
$PAGE->set_heading(get_string('batch_title', 'bookingextension_examplanning'));

// While the exam planning is switched off, the page only says so.
if (!\bookingextension_examplanning\examplanning::is_globally_enabled()) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('batch_title', 'bookingextension_examplanning'));
    echo $OUTPUT->notification(get_string('planning_disabled', 'bookingextension_examplanning'), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Each button starts a run in the background, unless a run is already waiting or working.
$action = optional_param('action', '', PARAM_ALPHA);
$modes = [
    batch_workflow::MODE_TRY,
    batch_workflow::MODE_DISTRIBUTE,
    batch_workflow::MODE_RECHECK,
    batch_workflow::MODE_BOOK,
];
if (in_array($action, $modes, true) && confirm_sesskey()) {
    if (!batch_store::busy()) {
        // Only a distribution can enrol the clerks of its draft plans in the courses.
        $enrolclerks = in_array($action, [batch_workflow::MODE_DISTRIBUTE, batch_workflow::MODE_RECHECK], true)
            && optional_param('enrolclerks', 0, PARAM_BOOL);
        run_batch::queue($action, (int)$USER->id, $enrolclerks);
    }
    redirect($url);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('batch_title', 'bookingextension_examplanning'));
echo $OUTPUT->render(new batch_page($url));
$PAGE->requires->js_call_amd('bookingextension_examplanning/batch_page', 'init');
echo $OUTPUT->footer();
