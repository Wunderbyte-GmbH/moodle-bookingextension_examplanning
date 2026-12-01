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

use bookingextension_examplanning\local\batch_store;
use bookingextension_examplanning\local\batch_workflow;
use bookingextension_examplanning\task\run_batch;

/**
 * Tests that the task does a run of the admin page and marks a broken run as failed without throwing.
 *
 * @package     bookingextension_examplanning
 * @category    test
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \bookingextension_examplanning\task\run_batch
 * @covers      \bookingextension_examplanning\local\batch_store
 */
final class run_batch_test extends \advanced_testcase {
    /**
     * Queue creates a waiting run; the task does it and stores the report.
     *
     * @return void
     */
    public function test_queue_and_execute(): void {
        $this->resetAfterTest();

        $batchid = run_batch::queue(batch_workflow::MODE_TRY, 2);
        $this->assertSame(batch_store::QUEUED, batch_store::get($batchid)->status);
        $this->assertTrue(batch_store::busy());

        $this->expectOutputRegex('/.*/');
        $this->runAdhocTasks(run_batch::class);

        $batch = batch_store::get($batchid);
        $this->assertSame(batch_store::DONE, $batch->status);
        $this->assertSame(1, (int)$batch->complete, 'Without planned options there is nothing that fails.');
        $this->assertSame([], $batch->report['options']);
        $this->assertFalse(batch_store::busy());
        $this->assertSame($batchid, (int)batch_store::latest(batch_workflow::MODE_TRY, true)->id);
    }

    /**
     * A run that breaks off is marked as failed, and the task does not throw, so Moodle does not try it again.
     *
     * @return void
     */
    public function test_broken_run_is_failed(): void {
        $this->resetAfterTest();

        $batchid = run_batch::queue('nosuchmode', 2);
        $this->expectOutputRegex('/failed/');
        $this->runAdhocTasks(run_batch::class);

        $batch = batch_store::get($batchid);
        $this->assertSame(batch_store::FAILED, $batch->status);
        $this->assertStringContainsString('nosuchmode', $batch->error);
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(run_batch::class), 'The task is not queued again.');
    }
}
