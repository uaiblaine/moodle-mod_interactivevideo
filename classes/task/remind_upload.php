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
 * Remind the uploader of a ready video that no save has used (docs/video-upload-pipeline.md, 4.11).
 *
 * Queued by the finalisation instead of the ready notification when the uploader was watching the panel as the video
 * became ready, to run {@see self::DELAY} later. It sends only when, on the row as it is then, the session is still
 * ready, no save has used its video (usedtime), nothing was sent for it (notifiedtime) and its draft still holds the
 * file. Nothing else is read, so it is cheap when nothing is due: one row. It runs on any node; the notification is
 * recorded under the session's lock before it is sent, so a second run, or a run on another node, sends nothing.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remind_upload extends \core\task\adhoc_task {
    /** @var int How long after the video became ready the reminder runs, in seconds. */
    const DELAY = 15 * MINSECS;

    /**
     * Queue the reminder for a session.
     *
     * @param int $uploadid The session id.
     * @return void
     */
    public static function queue(int $uploadid): void {
        $task = new self();
        $task->set_custom_data(['uploadid' => $uploadid]);
        $task->set_next_run_time(time() + self::DELAY);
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
     * Send the reminder when it is still due.
     *
     * @return void
     * @throws \moodle_exception uploadbusy when the session's lock is held: the task is retried.
     */
    public function execute(): void {
        global $DB;
        $uploadid = (int) ($this->get_custom_data()->uploadid ?? 0);
        if ($uploadid <= 0 || !self::due(upload_session::get($uploadid))) {
            return;
        }
        $lock = upload_session::lock($uploadid);
        if (!$lock) {
            throw new \moodle_exception('uploadbusy', 'mod_interactivevideo');
        }
        try {
            $row = upload_session::get($uploadid);
            if (!self::due($row)) {
                return;
            }
            $user = \core_user::get_user((int) $row->userid);
            if (!$user || !empty($user->deleted)) {
                return;
            }
            // Recorded first: a failure after this loses one reminder, which is better than sending two.
            $DB->set_field(upload_session::TABLE, 'notifiedtime', time(), ['id' => $uploadid]);
            upload_notice::send(upload_notice::REMINDER, $row, $user);
        } finally {
            $lock->release();
        }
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
