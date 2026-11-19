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

namespace mod_interactivevideo\local\video;

/**
 * Finalises a received upload: measure, judge, record, and keep the file or refuse it (docs/video-upload-pipeline.md, 4.5).
 *
 * Runs in the finalise_upload ad hoc task, on whichever node a cron container is started on: everything it
 * reads and writes is shared (the session row, the part file on the shared dataroot, the file pool, the
 * rules in the config). It is idempotent: a session that is not received or processing is left alone, and a
 * run cut short in processing is done again whole by the task's retry.
 *
 * 1. Under the session's lock, the state becomes processing.
 * 2. The part file is opened and its size read from the handle, never from a path stat: a cron container
 *    on another node can hold a stale attribute cache for a file on NFS, and opening revalidates it
 *    (close-to-open). A size other than the announced one is not final: the session goes back to uploading
 *    with the bytes the file holds, nothing is deleted, and the browser resumes from there.
 * 3. The content hash is the file's SHA-1, as the file pool names it, read through the same handle.
 * 4. The probe measures the file; a file it cannot read is refused (unreadable). A missing binary is the
 *    server's fault, not the file's: the exception is let through and the task is retried.
 * 5. The size the evaluator judges is the file's own, not the one the probe printed.
 * 6. The verdict of the rules in force is recorded with the measurement in interactivevideo_videoprobe,
 *    one row per content hash, replaced when the same file is finalised again, and on the session row
 *    itself: another upload of the same bytes under other rules replaces the shared row, and this
 *    session's status and acknowledgement must keep the verdict this file was judged with.
 * 7. A reject, or a block for an uploader without mod/interactivevideo:bypassvideorules in the course, is
 *    refused: nothing is kept. Anything else is registered in the uploader's draft area under a new item
 *    id and the session is ready, needing an acknowledgement for a warning or a bypassed block. A failure
 *    to record ready deletes the draft just registered, so the retry does not leave a second one behind.
 * 8. The part file is deleted, and the uploader is told through the videoupload message provider.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upload_finaliser {
    /** @var string Rejected: a required rule failed and the uploader may not bypass it. */
    const ERROR_BLOCKED = 'blocked';

    /** @var int How long to wait for the session's lock, in seconds, before the task is retried. */
    const LOCK_TIMEOUT = 10;

    /** @var ffprobe The measurer. */
    protected ffprobe $probe;

    /**
     * A finaliser that measures with the given probe.
     *
     * @param ffprobe $probe The measurer; the finalise_upload task passes the one the site configures.
     */
    public function __construct(ffprobe $probe) {
        $this->probe = $probe;
    }

    /**
     * Finalise a session.
     *
     * @param int $uploadid The session id.
     * @return string The state it ended in: ready, rejected, or uploading when the file is not whole; empty
     *     when there was nothing to do.
     * @throws \moodle_exception uploadbusy when the lock is held, ffprobemissing without the binary: the task is retried.
     */
    public function finalise(int $uploadid): string {
        global $DB;

        $pending = [upload_session::STATE_RECEIVED, upload_session::STATE_PROCESSING];
        $row = upload_session::get($uploadid);
        if (!$row || !in_array($row->state, $pending, true)) {
            return '';
        }
        $lock = upload_session::lock($uploadid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('uploadbusy', 'mod_interactivevideo');
        }
        try {
            $row = upload_session::get($uploadid);
            if (!$row || !in_array($row->state, $pending, true)) {
                return '';
            }
            $row->state = upload_session::STATE_PROCESSING;
            $row->timemodified = time();
            $DB->update_record(upload_session::TABLE, $row);

            $user = \core_user::get_user((int) $row->userid);
            $context = \context_course::instance((int) $row->courseid, IGNORE_MISSING);
            if (!$user || !empty($user->deleted) || !$context) {
                // Nobody left to hand the file to; the deletion hooks normally get here first.
                upload_session::delete_sessions('id = :id', ['id' => $uploadid]);
                return '';
            }

            $path = upload_store::part_path($uploadid);
            $handle = @fopen($path, 'rb');
            $held = $handle === false ? -1 : (int) (fstat($handle)['size'] ?? 0);
            if ($held !== (int) $row->filesize) {
                if ($handle !== false) {
                    fclose($handle);
                }
                return $this->resume($row, $held);
            }
            $hash = hash_init('sha1');
            hash_update_stream($hash, $handle);
            fclose($handle);
            $contenthash = hash_final($hash);

            try {
                $measured = $this->probe->probe($path);
            } catch (\moodle_exception $e) {
                if ($e->errorcode === 'ffprobemissing') {
                    throw $e;
                }
                return $this->reject($row, verdict::REASON_UNREADABLE, $user, $context);
            }
            $measurement = measurement::from_array(array_merge($measured->to_array(), ['size' => $held]));
            $verdict = evaluator::evaluate($measurement, rule_set::load(), upload_settings::max_bytes());
            $this->record_probe($contenthash, $measurement, $verdict);
            $row->contenthash = $contenthash;
            $row->verdict = json_encode($verdict->to_array());

            $canbypass = has_capability('mod/interactivevideo:bypassvideorules', $context, $user);
            if ($verdict->outcome === verdict::REJECT) {
                return $this->reject($row, $verdict->reason, $user, $context);
            }
            if ($verdict->outcome === verdict::BLOCK && !$canbypass) {
                return $this->reject($row, self::ERROR_BLOCKED, $user, $context);
            }

            $draftitemid = $this->register_draft($row, $user, $path);
            $row->draftitemid = $draftitemid;
            $row->state = upload_session::STATE_READY;
            $row->needsack = $verdict->needs_acknowledgement($canbypass) ? 1 : 0;
            $row->errorcode = '';
            $row->timemodified = time();
            try {
                $this->mark_ready($row);
            } catch (\Throwable $e) {
                // The session is still processing and the task is retried; the draft it would never name goes.
                get_file_storage()->delete_area_files(\context_user::instance((int) $user->id)->id, 'user', 'draft', $draftitemid);
                throw $e;
            }
            upload_store::delete_part($uploadid);
            $this->finished($row, $user, $context);
            return upload_session::STATE_READY;
        } finally {
            $lock->release();
        }
    }

    /**
     * Record the session as ready, with its draft item and verdict.
     *
     * @param \stdClass $row The session, under its lock, with its new values.
     * @return void
     */
    protected function mark_ready(\stdClass $row): void {
        global $DB;
        $DB->update_record(upload_session::TABLE, $row);
    }

    /**
     * Put a session whose part file is not whole back to uploading, keeping every byte it holds.
     *
     * Never final: a short file may be a stale view of the shared disk as much as a lost write, and a
     * refusal would delete a complete upload for good. The browser resumes from the received bytes, which
     * the next chunk checks against the file again.
     *
     * @param \stdClass $row The session, under its lock.
     * @param int $held The bytes the file holds, -1 when it could not be opened.
     * @return string The uploading state.
     */
    protected function resume(\stdClass $row, int $held): string {
        global $DB;
        $row->state = upload_session::STATE_UPLOADING;
        $row->receivedbytes = max(0, min($held, (int) $row->filesize));
        $row->timemodified = time();
        $DB->update_record(upload_session::TABLE, $row);
        return upload_session::STATE_UPLOADING;
    }

    /**
     * Refuse the file: nothing is kept.
     *
     * @param \stdClass $row The session, under its lock.
     * @param string $errorcode Why.
     * @param \stdClass $user The uploader.
     * @param \context_course $context The course.
     * @return string The rejected state.
     */
    protected function reject(\stdClass $row, string $errorcode, \stdClass $user, \context_course $context): string {
        global $DB;
        $row->state = upload_session::STATE_REJECTED;
        $row->errorcode = $errorcode;
        $row->needsack = 0;
        $row->draftitemid = 0;
        $row->timemodified = time();
        $DB->update_record(upload_session::TABLE, $row);
        upload_store::delete_part((int) $row->id);
        $this->finished($row, $user, $context);
        return upload_session::STATE_REJECTED;
    }

    /**
     * Record the measurement and the verdict for the content hash, replacing an earlier row for it.
     *
     * @param string $contenthash The file's SHA-1.
     * @param measurement $measurement What was measured.
     * @param verdict $verdict The verdict.
     * @return void
     */
    protected function record_probe(string $contenthash, measurement $measurement, verdict $verdict): void {
        global $DB;
        $now = time();
        $values = [
            'measurements' => json_encode($measurement->to_array()),
            'verdict' => json_encode($verdict->to_array()),
            'rulesrevision' => $verdict->rulesrevision,
            'timemodified' => $now,
        ];
        $existing = $DB->get_record('interactivevideo_videoprobe', ['contenthash' => $contenthash], 'id');
        if ($existing) {
            $DB->update_record('interactivevideo_videoprobe', (object) (['id' => $existing->id] + $values));
            return;
        }
        try {
            $DB->insert_record('interactivevideo_videoprobe', (object) (['contenthash' => $contenthash, 'timecreated' => $now]
                + $values));
        } catch (\dml_write_exception $e) {
            // Another session finalised the same file meanwhile; its row is replaced with this verdict.
            $existing = $DB->get_record('interactivevideo_videoprobe', ['contenthash' => $contenthash], 'id', MUST_EXIST);
            $DB->update_record('interactivevideo_videoprobe', (object) (['id' => $existing->id] + $values));
        }
    }

    /**
     * Register the file in the uploader's draft area, under an item id nothing uses.
     *
     * file_get_unused_draft_itemid() answers for $USER, who is not the uploader in a cron run, so its loop is
     * repeated here for the uploader's own context. The draft area is core's: its file is a copy in the pool,
     * and core purges draft areas that stay unused for four days.
     *
     * @param \stdClass $row The session.
     * @param \stdClass $user The uploader.
     * @param string $path The assembled file.
     * @return int The draft item id.
     */
    protected function register_draft(\stdClass $row, \stdClass $user, string $path): int {
        $usercontext = \context_user::instance((int) $user->id);
        $fs = get_file_storage();
        do {
            $draftitemid = random_int(1, 999999999);
        } while ($fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false));

        $fs->create_file_from_pathname([
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => $row->filename,
            'userid' => (int) $user->id,
            'author' => fullname($user),
        ], $path);
        return $draftitemid;
    }

    /**
     * Log the end of the finalisation and tell the uploader, in their language.
     *
     * @param \stdClass $row The session, ready or rejected.
     * @param \stdClass $user The uploader.
     * @param \context_course $context The course.
     * @return void
     */
    protected function finished(\stdClass $row, \stdClass $user, \context_course $context): void {
        \mod_interactivevideo\event\video_upload_finalised::create([
            'objectid' => (int) $row->id,
            'context' => $context,
            'userid' => (int) $user->id,
            'other' => ['state' => (string) $row->state, 'errorcode' => (string) $row->errorcode],
        ])->trigger();

        $course = get_course((int) $row->courseid);
        $previous = force_current_language($user->lang ?? '');
        try {
            $a = (object) [
                'filename' => $row->filename,
                'course' => format_string($course->fullname, true, ['context' => $context, 'escape' => false]),
                'reason' => '',
            ];
            if ($row->state === upload_session::STATE_READY) {
                $subject = get_string('videouploadready_subject', 'mod_interactivevideo', $row->filename);
                $bodyid = $row->needsack ? 'videouploadreadyack_body' : 'videouploadready_body';
                $body = get_string($bodyid, 'mod_interactivevideo', $a);
            } else {
                $a->reason = $this->reason($row->errorcode);
                $subject = get_string('videouploadrejected_subject', 'mod_interactivevideo', $row->filename);
                $body = get_string('videouploadrejected_body', 'mod_interactivevideo', $a);
            }

            $message = new \core\message\message();
            $message->component = 'mod_interactivevideo';
            $message->name = 'videoupload';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = $subject;
            $message->fullmessage = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '<p>' . s($body) . '</p>';
            $message->smallmessage = $subject;
            $message->notification = 1;
            $message->courseid = (int) $course->id;
            $message->contexturl = (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false);
            $message->contexturlname = $a->course;
            message_send($message);
        } finally {
            force_current_language($previous);
        }
    }

    /**
     * The reason a file was refused, in words.
     *
     * @param string $errorcode The session's error code.
     * @return string
     */
    protected function reason(string $errorcode): string {
        return match ($errorcode) {
            verdict::REASON_TOO_LARGE => get_string(
                'videouploadreason_toolarge',
                'mod_interactivevideo',
                display_size(upload_settings::max_bytes())
            ),
            verdict::REASON_UNREADABLE => get_string('videouploadreason_unreadable', 'mod_interactivevideo'),
            default => get_string('videouploadreason_blocked', 'mod_interactivevideo'),
        };
    }
}
