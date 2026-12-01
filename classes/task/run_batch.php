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

namespace bookingextension_examplanning\task;

use bookingextension_examplanning\local\batch_store;
use bookingextension_examplanning\local\batch_workflow;

/**
 * Does a run of the admin page in the background: try, distribute or book over all planned options.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_batch extends \core\task\adhoc_task {
    /**
     * Starts a run and queues the task for it.
     *
     * @param string $mode one of the modes of batch_workflow
     * @param int $userid who started it
     * @param bool $enrolclerks a distribution that enrols the clerks of its draft plans in the courses
     * @return int id of the run
     */
    public static function queue(string $mode, int $userid, bool $enrolclerks = false): int {
        $batchid = batch_store::create($mode, $userid, $enrolclerks);
        $task = new self();
        $task->set_custom_data(['batchid' => $batchid]);
        $task->set_userid($userid);
        \core\task\manager::queue_adhoc_task($task);
        return $batchid;
    }

    /**
     * Does the run. A run that breaks off is marked as failed and not tried again: the admin starts a new one.
     *
     * @return void
     */
    public function execute(): void {
        $batchid = (int)($this->get_custom_data()->batchid ?? 0);
        try {
            batch_workflow::run($batchid);
        } catch (\Throwable $e) {
            mtrace('Run ' . $batchid . ' failed: ' . $e->getMessage());
        }
    }
}
