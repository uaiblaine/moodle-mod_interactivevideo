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

namespace mod_interactivevideo\task;

use core\output\stored_progress_bar;
use mod_interactivevideo\local\video\ffprobe;
use mod_interactivevideo\local\video\upload_finaliser;

/**
 * Finalises one received video upload: ffprobe, the rules, the draft area ({@see upload_finaliser}).
 *
 * Queued once per session by the request that writes its last chunk ({@see self::queue()}), so no web request carries
 * the reading and copying of a whole video. It may run on any node, in a cron container started for it; ffprobe must
 * be installed there. A run that cannot take the session's lock, or finds no ffprobe, fails and is retried by core's
 * ad hoc task backoff; on the last run core allows, an ffprobe that still cannot be run refuses the upload as not checked
 * ({@see upload_finaliser::ERROR_NOT_CHECKED}) and the uploader is told.
 *
 * Its progress is core's stored progress (the stored_progress table, shared by every node), named after the upload
 * session rather than the task id, so upload_status finds it from the session alone: pending from the moment the task
 * is queued ("waiting in the queue"), then the stage the finaliser reports, its code in the record's message
 * ({@see self::STAGES}). The record is deleted when the finalisation ends, and set back to pending when a run fails and
 * waits for its retry.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class finalise_upload extends \core\task\adhoc_task {
    use \core\task\stored_progress_task_trait;

    /** @var string Queued, not started: the stored record is pending. */
    const STAGE_QUEUED = 'queued';

    /** @var string Reading the received file whole for its content hash; the percentage is of its bytes. */
    const STAGE_ASSEMBLING = 'assembling';

    /** @var string Measuring the video and applying the rules. */
    const STAGE_CHECKING = 'checking';

    /** @var string Copying the file into the file pool. */
    const STAGE_STORING = 'storing';

    /** @var array The stage codes a running finalisation stores, in order. */
    const STAGES = [self::STAGE_ASSEMBLING, self::STAGE_CHECKING, self::STAGE_STORING];

    /**
     * @var int How many antivirus scans an upload gets before a failed one refuses it. Core waits 1, 2, 4, 8, 16 and
     *     32 minutes between failed runs, so the last scan comes about an hour after the first: long enough for a scanner
     *     that is restarting or reloading its signatures, short of resending a video the scanner never accepts (one
     *     above clamd's StreamMaxLength) for the 12 runs core allows a task, over two days.
     */
    const SCAN_ATTEMPTS = 7;

    /**
     * Queue the finalisation of a session, with its stored progress pending.
     *
     * @param int $uploadid The session id.
     * @return void
     */
    public static function queue(int $uploadid): void {
        $task = new static();
        $task->set_custom_data(['uploadid' => $uploadid]);
        $taskid = \core\task\manager::queue_adhoc_task($task, true);
        if ($taskid) {
            $task->set_id((int) $taskid);
            $task->initialise_stored_progress();
        }
    }

    /**
     * The idnumber of a session's stored progress record.
     *
     * @param int $uploadid The session id.
     * @return string
     */
    public static function progress_idnumber(int $uploadid): string {
        return stored_progress_bar::convert_to_idnumber(self::class, $uploadid);
    }

    /**
     * Where a session's finalisation stands, from its stored progress record.
     *
     * @param int $uploadid The session id.
     * @return array The stage (one of the STAGE_ constants, or '' when there is no record) and, for assembling, the
     *     percentage of the file read (0 to 100); -1 for the other stages.
     */
    public static function progress(int $uploadid): array {
        global $DB;
        $record = $DB->get_record(
            'stored_progress',
            ['idnumber' => self::progress_idnumber($uploadid)],
            'id, timestart, percentcompleted, message'
        );
        if (!$record) {
            return ['', -1];
        }
        if (empty($record->timestart)) {
            return [self::STAGE_QUEUED, -1];
        }
        $stage = in_array((string) $record->message, self::STAGES, true) ? (string) $record->message : self::STAGE_ASSEMBLING;
        if ($stage !== self::STAGE_ASSEMBLING) {
            return [$stage, -1];
        }
        return [$stage, max(0, min(100, (int) floor((float) $record->percentcompleted)))];
    }

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_finalise_upload', 'mod_interactivevideo');
    }

    /**
     * The stored progress record's name: the session's, so it does not change with the task id.
     *
     * @return string
     */
    protected function get_progress_name(): string {
        return self::class . '_' . (int) ($this->get_custom_data()->uploadid ?? 0);
    }

    /**
     * Finalise the session named in the custom data.
     *
     * @return void
     */
    public function execute(): void {
        $data = $this->get_custom_data();
        $uploadid = (int) ($data->uploadid ?? 0);
        if ($uploadid <= 0) {
            return;
        }
        $this->start_stored_progress();
        // The record is the output; nothing is echoed into the cron log.
        $this->progress->auto_update(false);
        $bar = $this->progress;
        $report = function (string $stage, float $percent) use ($bar): void {
            $bar->update_full($percent, $stage);
        };
        // Counted in the custom data, which core writes back with the failed run: the scan failures alone, so a busy lock
        // or a missing ffprobe does not use up the scans. The task's own last run is a last scan as well.
        $scanfailures = (int) ($data->scanfailures ?? 0);
        $lastscan = $scanfailures + 1 >= self::SCAN_ATTEMPTS || $this->get_attempts_available() <= 1;
        // On the last run core allows, an ffprobe that cannot be run refuses the upload as not checked, so the uploader is
        // told instead of watching it wait in the queue until the cleanup expires it.
        $lastrun = $this->get_attempts_available() <= 1;
        try {
            (new upload_finaliser($this->probe(), $report))->finalise($uploadid, $lastscan, $lastrun);
        } catch (\Throwable $e) {
            if ($e instanceof \core\antivirus\scanner_exception) {
                $data->scanfailures = $scanfailures + 1;
                $this->set_custom_data($data);
            }
            // Back in the queue until core retries the task.
            (new stored_progress_bar(self::progress_idnumber($uploadid), autostart: false))->store_pending();
            throw $e;
        }
        $this->clear_progress($uploadid);
    }

    /**
     * Delete the session's stored progress record once the finalisation has ended.
     *
     * @param int $uploadid The session id.
     * @return void
     */
    protected function clear_progress(int $uploadid): void {
        global $DB;
        $DB->delete_records('stored_progress', ['idnumber' => self::progress_idnumber($uploadid)]);
    }

    /**
     * The measurer: the ffprobe binary the site's pathtoffprobe setting names.
     *
     * @return ffprobe
     */
    protected function probe(): ffprobe {
        return ffprobe::from_config();
    }
}
