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

namespace bookingextension_examplanning\local;

/**
 * The runs of the admin page: try, distribute or book over all planned options, with their report.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class batch_store {
    /** @var string Table of the runs. */
    public const TABLE = 'bookingextension_examplanning_batch';

    /** @var string Waits for the task. */
    public const QUEUED = 'queued';
    /** @var string The task works on it. */
    public const RUNNING = 'running';
    /** @var string The task is done; complete tells whether everything worked. */
    public const DONE = 'done';
    /** @var string The task broke off. */
    public const FAILED = 'failed';

    /**
     * Starts a new run.
     *
     * @param string $mode one of the modes of batch_workflow
     * @param int $userid who started it
     * @param bool $enrolclerks a distribution that enrols the clerks of its draft plans in the courses
     * @return int id of the run
     */
    public static function create(string $mode, int $userid, bool $enrolclerks = false): int {
        global $DB;
        $now = time();
        return (int)$DB->insert_record(self::TABLE, (object)[
            'mode' => $mode,
            'status' => self::QUEUED,
            'complete' => 0,
            'enrolclerks' => (int)$enrolclerks,
            'usermodified' => $userid,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * A run, with the report decoded to an array.
     *
     * @param int $batchid
     * @return \stdClass|null
     */
    public static function get(int $batchid): ?\stdClass {
        global $DB;
        $batch = $DB->get_record(self::TABLE, ['id' => $batchid]);
        return $batch ? self::decode($batch) : null;
    }

    /**
     * The newest run of a mode.
     *
     * @param string $mode
     * @param bool $completeonly only a run that is done and complete
     * @return \stdClass|null
     */
    public static function latest(string $mode, bool $completeonly = false): ?\stdClass {
        global $DB;
        $conditions = ['mode' => $mode];
        if ($completeonly) {
            $conditions += ['status' => self::DONE, 'complete' => 1];
        }
        $batches = $DB->get_records(self::TABLE, $conditions, 'id DESC', '*', 0, 1);
        return $batches ? self::decode(reset($batches)) : null;
    }

    /**
     * Is a run waiting or working right now?
     *
     * @return bool
     */
    public static function busy(): bool {
        global $DB;
        return $DB->record_exists_select(self::TABLE, 'status IN (:queued, :running)', [
            'queued' => self::QUEUED,
            'running' => self::RUNNING,
        ]);
    }

    /**
     * Sets the state of a run.
     *
     * @param int $batchid
     * @param string $status
     * @param string|null $error why it broke off
     * @return void
     */
    public static function set_status(int $batchid, string $status, ?string $error = null): void {
        global $DB;
        $DB->update_record(self::TABLE, (object)[
            'id' => $batchid,
            'status' => $status,
            'error' => $error,
            'timemodified' => time(),
        ]);
    }

    /**
     * Stores the report and marks the run as done.
     *
     * @param int $batchid
     * @param array $report as batch_workflow made it
     * @return void
     */
    public static function finish(int $batchid, array $report): void {
        global $DB;
        $DB->update_record(self::TABLE, (object)[
            'id' => $batchid,
            'status' => self::DONE,
            'complete' => empty($report['complete']) ? 0 : 1,
            'report' => json_encode($report),
            'error' => null,
            'timemodified' => time(),
        ]);
    }

    /**
     * The report as an array.
     *
     * @param \stdClass $batch
     * @return \stdClass
     */
    private static function decode(\stdClass $batch): \stdClass {
        $batch->report = $batch->report ? json_decode($batch->report, true) : null;
        return $batch;
    }
}
