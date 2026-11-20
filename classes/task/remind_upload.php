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

use mod_interactivevideo\local\video\upload_notice;
use mod_interactivevideo\local\video\upload_session;

/**
 * Settle the uploader's notice for a ready video that someone watched become ready (docs/video-upload-pipeline.md,
 * 4.11).
 *
 * Queued by the finalisation instead of the ready notification when the uploader was watching the panel as the video
 * became ready. It runs in two phases, read from its custom data:
 *
 * - confirm, {@see self::CONFIRM_DELAY} after the video became ready: the panel's first poll that returns the outcome
 *   is recorded in lastpolled ({@see upload_session::mark_polled()}), so a lastpolled at or after `readyat` means the
 *   panel saw "ready" and the task requeues itself as the reminder; otherwise the person left before seeing it and the
 *   ready notification is sent now, the one the finalisation sends when nobody is watching.
 * - remind, {@see self::DELAY} after the video became ready (a task without a phase is this one, queued before the
 *   confirm existed): the reminder.
 *
 * Either phase sends only when, on the row as it is then, the session is still ready and no save has used its video
 * (usedtime) and nothing was sent for it (notifiedtime); the reminder also needs the draft to still hold the file.
 * Nothing else is read, so it is cheap when nothing is due: one row. It runs on any node; the notification is recorded
 * under the session's lock before it is sent, so a second run, or a run on another node, sends nothing.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remind_upload extends \core\task\adhoc_task {
    /** @var int How long after the video became ready the reminder runs, in seconds. */
    const DELAY = 15 * MINSECS;

    /** @var int How long after the video became ready the confirm phase runs, in seconds. */
    const CONFIRM_DELAY = MINSECS;

    /** @var string The custom data's phase that checks whether the panel saw the outcome. */
    const PHASE_CONFIRM = 'confirm';

    /** @var string The custom data's phase that sends the reminder. */
    const PHASE_REMIND = 'remind';

    /**
     * Queue the confirm phase for a session that became ready while its panel was watched.
     *
     * @param int $uploadid The session id.
     * @param int $readyat When the session became ready.
     * @return void
     */
    public static function queue(int $uploadid, int $readyat): void {
        self::queue_phase($uploadid, self::PHASE_CONFIRM, $readyat, $readyat + self::CONFIRM_DELAY);
    }

    /**
     * Queue one phase; one task per session and phase, since the queue matches on the custom data.
     *
     * @param int $uploadid The session id.
     * @param string $phase PHASE_CONFIRM or PHASE_REMIND.
     * @param int $readyat When the session became ready.
     * @param int $runat When the phase runs.
     * @return void
     */
    private static function queue_phase(int $uploadid, string $phase, int $readyat, int $runat): void {
        $task = new self();
        $task->set_custom_data(['uploadid' => $uploadid, 'phase' => $phase, 'readyat' => $readyat]);
        $task->set_next_run_time($runat);
        \core\task\manager::reschedule_or_queue_adhoc_task($task);
    }

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_remind_upload', 'mod_interactivevideo');
    }

    /**
     * Run the task's phase.
     *
     * @return void
     * @throws \moodle_exception uploadbusy when the session's lock is held: the task is retried.
     */
    public function execute(): void {
        global $DB;
        $data = $this->get_custom_data();
        $uploadid = (int) ($data->uploadid ?? 0);
        $confirm = ($data->phase ?? self::PHASE_REMIND) === self::PHASE_CONFIRM;
        if ($uploadid <= 0 || !self::open($uploadid, upload_session::get($uploadid), $confirm)) {
            return;
        }
        $lock = upload_session::lock($uploadid);
        if (!$lock) {
            throw new \moodle_exception('uploadbusy', 'mod_interactivevideo');
        }
        try {
            $row = upload_session::get($uploadid);
            if (!self::open($uploadid, $row, $confirm)) {
                return;
            }
            if ($confirm) {
                $readyat = (int) ($data->readyat ?? 0);
                if ((int) $row->lastpolled >= $readyat) {
                    // The panel saw the outcome: the reminder, as it was.
                    self::queue_phase($uploadid, self::PHASE_REMIND, $readyat, $readyat + self::DELAY);
                    return;
                }
            }
            $user = \core_user::get_user((int) $row->userid);
            if (!$user || !empty($user->deleted)) {
                return;
            }
            // Recorded first: a failure after this loses one notice, which is better than sending two.
            $DB->set_field(upload_session::TABLE, 'notifiedtime', time(), ['id' => $uploadid]);
            upload_notice::send($confirm ? upload_notice::READY : upload_notice::REMINDER, $row, $user);
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a phase has anything left to do for a session.
     *
     * @param int $uploadid The session id.
     * @param \stdClass|null $row The session, or null when it is gone.
     * @param bool $confirm Whether the phase is the confirm one, which does not need the draft.
     * @return bool
     */
    private static function open(int $uploadid, ?\stdClass $row, bool $confirm): bool {
        if (!$row || $row->state !== upload_session::STATE_READY) {
            return false;
        }
        if ((int) $row->usedtime > 0 || (int) $row->notifiedtime > 0) {
            return false;
        }
        return $confirm || self::due($row);
    }

    /**
     * Whether a session is due a reminder.
     *
     * @param \stdClass|null $row The session, or null when it is gone.
     * @return bool
     */
    private static function due(?\stdClass $row): bool {
        if (!$row || $row->state !== upload_session::STATE_READY) {
            return false;
        }
        if ((int) $row->usedtime > 0 || (int) $row->notifiedtime > 0) {
            return false;
        }
        if ((int) $row->draftitemid <= 0) {
            return false;
        }
        // Read for the uploader, not $USER, who is nobody in a cron run.
        $usercontext = \context_user::instance((int) $row->userid, IGNORE_MISSING);
        return $usercontext && !get_file_storage()->is_area_empty(
            $usercontext->id,
            'user',
            'draft',
            (int) $row->draftitemid
        );
    }
}
