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

use Psr\Http\Message\StreamInterface;

/**
 * The server side of a resumable video upload (docs/video-upload-pipeline.md, 4).
 *
 * One row of interactivevideo_upload per file, owned by a user and recorded against a course; the
 * chunks are assembled in the session's part file ({@see upload_store}). The states:
 *
 *     created -> uploading -> received -> processing -> ready | rejected
 *     created, uploading, received, processing -> discarded (the user) | expired (the cleanup task)
 *
 * One writer at a time: the lease. Whoever starts a session, or takes it over once the previous lease has
 * expired, gets a token, and only a chunk carrying the token, before the lease expires, is written; each
 * written chunk renews the lease for {@see self::LEASE_SECONDS}. A token is handed out only when it is
 * granted, never to a second caller while the lease is live, so a second tab or browser sees "in progress
 * elsewhere" and can take over only after the first writer has gone quiet.
 *
 * Every write of the part file and every change of the row that depends on its current values happens
 * under the session's core lock, which every node sees ({@see self::lock()}); the decisions are taken
 * again from the row read under the lock. The body of a chunk is read and hashed before the lock is
 * taken, so the lock is held for the disk write only and never while a slow client sends its bytes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload_session {
    /** @var string The table. */
    const TABLE = 'interactivevideo_upload';

    /** @var string Started, no byte written yet. */
    const STATE_CREATED = 'created';

    /** @var string Some bytes written. */
    const STATE_UPLOADING = 'uploading';

    /** @var string Every byte written; the finalisation task is queued. */
    const STATE_RECEIVED = 'received';

    /** @var string The finalisation task is measuring and storing the file. */
    const STATE_PROCESSING = 'processing';

    /** @var string The file is in the user's draft area. */
    const STATE_READY = 'ready';

    /** @var string The file was refused; nothing was kept. */
    const STATE_REJECTED = 'rejected';

    /** @var string The user ended the session. */
    const STATE_DISCARDED = 'discarded';

    /** @var string The session was idle for longer than the retention. */
    const STATE_EXPIRED = 'expired';

    /** @var array The states in which a chunk is written. */
    const WRITABLE_STATES = [self::STATE_CREATED, self::STATE_UPLOADING];

    /** @var array The states before ready: resumed by start_upload, listed as incomplete, expired when idle. */
    const ACTIVE_STATES = [self::STATE_CREATED, self::STATE_UPLOADING, self::STATE_RECEIVED, self::STATE_PROCESSING];

    /** @var array The states nothing leaves. */
    const FINAL_STATES = [self::STATE_READY, self::STATE_REJECTED, self::STATE_DISCARDED, self::STATE_EXPIRED];

    /** @var int How many active sessions one user may have at a time, site-wide; each may hold a video's size on disk. */
    const MAX_ACTIVE_SESSIONS = 3;

    /** @var int How long a lease lasts after it is granted or renewed, in seconds. */
    const LEASE_SECONDS = 60;

    /** @var int The largest chunk ever accepted, in bytes (16 MiB). */
    const MAX_CHUNK_BYTES = 16777216;

    /** @var int How far below the PHP body limits a chunk stays, in bytes. */
    const CHUNK_MARGIN = 262144;

    /** @var int The smallest maximum chunk size offered, whatever the PHP limits say, in bytes. */
    const MIN_CHUNK_BYTES = 262144;

    /** @var string The lock factory type. */
    const LOCK_TYPE = 'mod_interactivevideo_upload';

    /** @var int How long a request waits for the session's lock, in seconds. */
    const LOCK_TIMEOUT = 5;

    /** @var int How much of a chunk's body is read at a time, in bytes. */
    const READ_BLOCK = 65536;

    /** @var int The least time between two writes of lastpolled, in seconds: the panel polls every few seconds. */
    const POLL_STAMP_SECONDS = 10;

    /**
     * @var int How recent a poll must be, in seconds, for the session to count as watched when it becomes ready: the
     *     stamp's interval, plus the panel's polling backoff and a margin.
     */
    const WATCHED_SECONDS = 30;

    /**
     * A session row.
     *
     * @param int $uploadid The session id.
     * @return \stdClass|null
     */
    public static function get(int $uploadid): ?\stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $uploadid]) ?: null;
    }

    /**
     * Take the session's lock, shared by every node.
     *
     * @param int $uploadid The session id.
     * @param int $timeout Seconds to wait.
     * @return \core\lock\lock|null Null when it could not be taken in time.
     */
    public static function lock(int $uploadid, int $timeout = self::LOCK_TIMEOUT): ?\core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        return $factory->get_lock('session_' . $uploadid, $timeout) ?: null;
    }

    /**
     * The largest chunk the browser may send: the administrator's ceiling, and below the PHP body limits by a margin.
     *
     * The ceiling is {@see upload_settings::max_chunk_bytes()}, at most 16 MiB. upload_max_filesize binds multipart
     * uploads only, but it is honoured too: a site that lowered it meant to bound what one request carries. The PHP
     * limits are this web server's own; the chunk route checks a chunk against the node that receives it.
     *
     * @return int Bytes.
     */
    public static function max_chunk_bytes(): int {
        return self::chunk_limits()['effective'];
    }

    /**
     * What bounds a chunk on this web server, for {@see self::max_chunk_bytes()} and the settings page.
     *
     * @return array Keys ceiling (the setting), postmaxsize and uploadmaxfilesize (the PHP limits in bytes, 0 for none),
     *     effective (the largest chunk accepted) and phpbound (whether a PHP limit, not the ceiling, sets it).
     */
    public static function chunk_limits(): array {
        $ceiling = upload_settings::max_chunk_bytes();
        $limits = ['postmaxsize' => 0, 'uploadmaxfilesize' => 0];
        $effective = $ceiling;
        foreach (['postmaxsize' => 'post_max_size', 'uploadmaxfilesize' => 'upload_max_filesize'] as $key => $setting) {
            $bytes = (int) get_real_size((string) ini_get($setting));
            if ($bytes > 0) {
                $limits[$key] = $bytes;
                $effective = min($effective, $bytes - self::CHUNK_MARGIN);
            }
        }
        $effective = max(self::MIN_CHUNK_BYTES, $effective);
        return [
            'ceiling' => $ceiling,
            'postmaxsize' => $limits['postmaxsize'],
            'uploadmaxfilesize' => $limits['uploadmaxfilesize'],
            'effective' => $effective,
            'phpbound' => $effective < $ceiling,
        ];
    }

    /**
     * Whether somebody holds a lease that has not expired.
     *
     * @param \stdClass $row The session.
     * @param int|null $now The time; now by default.
     * @return bool
     */
    public static function lease_is_live(\stdClass $row, ?int $now = null): bool {
        return (string) $row->leasetoken !== '' && (int) $row->leaseexpires > ($now ?? time());
    }

    /**
     * When the lease was last granted or renewed.
     *
     * @param \stdClass $row The session.
     * @return int A time, 0 when nobody ever held it.
     */
    public static function lease_renewed(\stdClass $row): int {
        return (int) $row->leaseexpires > 0 ? (int) $row->leaseexpires - self::LEASE_SECONDS : 0;
    }

    /**
     * When the cleanup task expires a session that stays idle from now on.
     *
     * @param \stdClass $row The session.
     * @return int A time, 0 for a session that is no longer active.
     */
    public static function expires(\stdClass $row): int {
        if (!in_array($row->state, self::ACTIVE_STATES, true)) {
            return 0;
        }
        return (int) $row->timemodified + upload_settings::retention_days() * DAYSECS;
    }

    /**
     * The URL the browser posts the session's chunks to.
     *
     * Built by the router, so it carries /r.php on a site without $CFG->routerconfigured and not on one with it.
     *
     * @param int $uploadid The session id.
     * @return string
     */
    public static function chunk_url(int $uploadid): string {
        return \core\router\util::get_path_for_callable(
            [\mod_interactivevideo\route\controller\upload_controller::class, 'write_chunk'],
            ['uploadid' => $uploadid]
        )->out(false);
    }

    /**
     * Start a session, or resume the user's active one for the same file in the same course.
     *
     * The same file is the same fingerprint and the same size. A writable session whose lease has expired
     * gets a new lease for the caller; one whose lease is live is returned without a token; a session past
     * its last chunk is returned as it is, for the caller to follow its state. A new session is refused while
     * the user has {@see self::MAX_ACTIVE_SESSIONS} active ones anywhere on the site, since each can hold up
     * to videomaxbytes of shared disk for the retention; resuming one is never refused. Serialised under a
     * lock per user, since nothing unique in the table would stop two concurrent starts, and the cap counts
     * across courses and files.
     *
     * @param int $userid The uploader.
     * @param \context_course $context The course the video goes to.
     * @param string $filename The cleaned file name.
     * @param int $filesize The size in bytes.
     * @param string $fingerprint The browser's digest of the file.
     * @param bool $converted Whether the browser says it converted the file; stored on a new session only, since a
     *     resumed one is the same bytes, and never read for a decision.
     * @param array $origin Where the caller started or resumed it, {@see self::origin()}: lang, cmid and section,
     *     already checked against the course. Recorded on a new session and replaced on a resumed one, so the
     *     notifications follow the form and the language the person last used. Missing keys are unknown.
     * @return array The session row, whether it was created, whether a lease was granted to the caller.
     * @throws \moodle_exception uploadbusy when the start lock cannot be taken, uploadtoomany at the cap.
     */
    public static function start(
        int $userid,
        \context_course $context,
        string $filename,
        int $filesize,
        string $fingerprint,
        bool $converted = false,
        array $origin = []
    ): array {
        global $DB;
        $origin = [
            'lang' => (string) ($origin['lang'] ?? ''),
            'cmid' => (int) ($origin['cmid'] ?? 0),
            'section' => (int) ($origin['section'] ?? -1),
        ];

        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        $lock = $factory->get_lock('start_' . $userid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('uploadbusy', 'mod_interactivevideo');
        }
        try {
            [$insql, $params] = $DB->get_in_or_equal(self::ACTIVE_STATES, SQL_PARAMS_NAMED);
            $params += [
                'userid' => $userid,
                'courseid' => $context->instanceid,
                'fingerprint' => $fingerprint,
                'filesize' => $filesize,
            ];
            $rows = $DB->get_records_select(
                self::TABLE,
                "userid = :userid AND courseid = :courseid AND fingerprint = :fingerprint AND filesize = :filesize
                 AND state $insql",
                $params,
                'timecreated DESC, id DESC',
                '*',
                0,
                1
            );
            $now = time();
            $row = reset($rows);
            if ($row) {
                $granted = false;
                if (in_array($row->state, self::WRITABLE_STATES, true) && !self::lease_is_live($row, $now)) {
                    $row->leasetoken = self::new_token();
                    $row->leaseexpires = $now + self::LEASE_SECONDS;
                    $row->timemodified = $now;
                    $DB->update_record(self::TABLE, (object) [
                        'id' => $row->id,
                        'leasetoken' => $row->leasetoken,
                        'leaseexpires' => $row->leaseexpires,
                        'timemodified' => $now,
                    ]);
                    $granted = true;
                }
                // Not under the session's lock, so only these columns are written, never the whole row the
                // finalisation may be changing; timemodified is left alone, since this is not activity on the upload.
                $recorded = ['lang' => (string) $row->lang, 'cmid' => (int) $row->cmid, 'section' => (int) $row->section];
                $changed = array_diff_assoc($origin, $recorded);
                if ($changed) {
                    $DB->update_record(self::TABLE, (object) (['id' => $row->id] + $changed));
                    foreach ($changed as $name => $value) {
                        $row->$name = $value;
                    }
                }
                return [$row, false, $granted];
            }

            [$activesql, $activeparams] = $DB->get_in_or_equal(self::ACTIVE_STATES, SQL_PARAMS_NAMED);
            $active = $DB->count_records_select(
                self::TABLE,
                "userid = :userid AND state $activesql",
                $activeparams + ['userid' => $userid]
            );
            if ($active >= self::MAX_ACTIVE_SESSIONS) {
                throw new \moodle_exception('uploadtoomany', 'mod_interactivevideo', '', self::MAX_ACTIVE_SESSIONS);
            }

            $row = (object) [
                'userid' => $userid,
                'courseid' => $context->instanceid,
                'contextid' => $context->id,
                'fingerprint' => $fingerprint,
                'filename' => $filename,
                'filesize' => $filesize,
                'receivedbytes' => 0,
                'state' => self::STATE_CREATED,
                'leasetoken' => self::new_token(),
                'leaseexpires' => $now + self::LEASE_SECONDS,
                'contenthash' => '',
                'draftitemid' => 0,
                'needsack' => 0,
                'errorcode' => '',
                'converted' => $converted ? 1 : 0,
                'lang' => $origin['lang'],
                'cmid' => $origin['cmid'],
                'section' => $origin['section'],
                'lastpolled' => 0,
                'usedtime' => 0,
                'notifiedtime' => 0,
                'timecreated' => $now,
                'timemodified' => $now,
            ];
            $row->id = $DB->insert_record(self::TABLE, $row);
            return [$row, true, true];
        } finally {
            $lock->release();
        }
    }

    /**
     * Where an upload starts, checked against its course: the language in use, and the form it was opened from.
     *
     * A course module the caller names counts only when it is in the course; a section only when the course has it.
     * They are not trusted for anything but a link in the notification, which the form at the other end authorises
     * again.
     *
     * @param \context_course $context The course the video is uploaded in.
     * @param int $cmid The course module whose form the panel is in; 0 for none.
     * @param int $section The section number a new activity's form was opened for; -1 for none.
     * @return array lang, cmid (0 when unknown or not in the course), section (-1 when unknown or not in the course).
     */
    public static function origin(\context_course $context, int $cmid, int $section): array {
        global $DB;
        $courseid = (int) $context->instanceid;
        if ($cmid > 0 && !$DB->record_exists('course_modules', ['id' => $cmid, 'course' => $courseid])) {
            $cmid = 0;
        }
        if ($section < 0 || !$DB->record_exists('course_sections', ['course' => $courseid, 'section' => $section])) {
            $section = -1;
        }
        return ['lang' => current_language(), 'cmid' => $cmid, 'section' => $section];
    }

    /**
     * Record that the owner's panel asked for the session's state, at most once every {@see self::POLL_STAMP_SECONDS}.
     *
     * The throttle does not apply to the first poll that returns an outcome (ready or rejected), the one whose
     * lastpolled is older than the moment the session reached it (timemodified): that poll is the recorded fact "the
     * panel saw the outcome", which the confirm phase of {@see \mod_interactivevideo\task\remind_upload} reads.
     *
     * Only lastpolled is written, never the whole row: this runs outside the session's lock, beside a finalisation that
     * may be writing the row, and it is not activity on the upload, so timemodified and the retention are untouched.
     *
     * @param \stdClass $row The session, as read for the answer.
     * @param int|null $now The time; now by default.
     * @return bool Whether it was written.
     */
    public static function mark_polled(\stdClass $row, ?int $now = null): bool {
        global $DB;
        $now ??= time();
        $sawoutcome = in_array($row->state, [self::STATE_READY, self::STATE_REJECTED], true)
            && (int) $row->lastpolled < (int) $row->timemodified;
        if (!$sawoutcome && $now - (int) $row->lastpolled < self::POLL_STAMP_SECONDS) {
            return false;
        }
        $DB->set_field(self::TABLE, 'lastpolled', $now, ['id' => $row->id]);
        $row->lastpolled = $now;
        return true;
    }

    /**
     * Whether someone is watching the session's panel: it polled within {@see self::WATCHED_SECONDS}.
     *
     * Read from the database, not from a row the caller holds, since the poll that decides it is written by another
     * request while the finalisation runs.
     *
     * @param int $uploadid The session id.
     * @param int|null $now The time; now by default.
     * @return bool
     */
    public static function is_watched(int $uploadid, ?int $now = null): bool {
        global $DB;
        $polled = (int) $DB->get_field(self::TABLE, 'lastpolled', ['id' => $uploadid]);
        return $polled > 0 && ($now ?? time()) - $polled <= self::WATCHED_SECONDS;
    }

    /**
     * Record that a save put these videos into an activity or a flexbook item: the ready sessions of that user and
     * course with those content hashes are used, and no reminder is sent for them.
     *
     * Called by {@see save_guard::save_draft()} once the files are in the target area. Only usedtime is written, and
     * only where it is still 0, so the first save is the one recorded; timemodified is left alone, since the save
     * guard compares acknowledgements with it.
     *
     * @param int $userid The user whose draft held the files.
     * @param int $courseid The course of the target.
     * @param array $hashes The content hashes now in the target area.
     * @param int|null $now The time; now by default.
     * @return void
     */
    public static function mark_used(int $userid, int $courseid, array $hashes, ?int $now = null): void {
        global $DB;
        if (!$hashes) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values($hashes), SQL_PARAMS_NAMED);
        $DB->set_field_select(
            self::TABLE,
            'usedtime',
            $now ?? time(),
            "userid = :userid AND courseid = :courseid AND state = :state AND usedtime = 0 AND contenthash $insql",
            $params + ['userid' => $userid, 'courseid' => $courseid, 'state' => self::STATE_READY]
        );
    }

    /**
     * A new lease for the acting user, once nobody holds a live one.
     *
     * The owner is checked here, on the row read under the lock, whatever the caller checked before; another
     * user's session answers as a missing one. The course access is the caller's to authorise.
     *
     * @param int $uploadid The session id.
     * @param int $userid The acting user.
     * @return \stdClass The session, with the new token.
     * @throws \moodle_exception uploadbusy, uploadnotfound, uploadnotwritable or uploadleaseheld.
     */
    public static function take_over(int $uploadid, int $userid): \stdClass {
        global $DB;
        $lock = self::lock($uploadid);
        if (!$lock) {
            throw new \moodle_exception('uploadbusy', 'mod_interactivevideo');
        }
        try {
            $row = self::get($uploadid);
            if (!$row || (int) $row->userid !== $userid) {
                throw new \moodle_exception('uploadnotfound', 'mod_interactivevideo');
            }
            if (!in_array($row->state, self::WRITABLE_STATES, true)) {
                throw new \moodle_exception('uploadnotwritable', 'mod_interactivevideo');
            }
            $now = time();
            if (self::lease_is_live($row, $now)) {
                throw new \moodle_exception('uploadleaseheld', 'mod_interactivevideo');
            }
            $row->leasetoken = self::new_token();
            $row->leaseexpires = $now + self::LEASE_SECONDS;
            $row->timemodified = $now;
            $DB->update_record(self::TABLE, $row);
            return $row;
        } finally {
            $lock->release();
        }
    }

    /**
     * End one of the acting user's sessions before it is used, and delete what it holds.
     *
     * An active session loses its part file. A ready one loses its draft area too, while no saved activity has
     * used it (usedtime, recorded by {@see self::mark_used()} when a form saved its file): the person who
     * uploaded a video twice drops the copy they will not use instead of waiting four days for core to purge it.
     * A used session is refused, so its row keeps recording the use. A rejected, discarded or expired session is
     * refused as well. The decision reads the row again under the session's lock, before any write.
     *
     * The row is kept, discarded, so the cleanup task deletes it with the other finished sessions; a part
     * file left behind by a failed unlink is swept by the same task. The owner is checked here, as in
     * {@see self::take_over()}.
     *
     * @param int $uploadid The session id.
     * @param int $userid The acting user.
     * @return \stdClass The session, discarded.
     * @throws \moodle_exception uploadbusy, uploadnotfound or uploadnotdiscardable.
     */
    public static function discard(int $uploadid, int $userid): \stdClass {
        global $DB;
        $lock = self::lock($uploadid);
        if (!$lock) {
            throw new \moodle_exception('uploadbusy', 'mod_interactivevideo');
        }
        try {
            $row = self::get($uploadid);
            if (!$row || (int) $row->userid !== $userid) {
                throw new \moodle_exception('uploadnotfound', 'mod_interactivevideo');
            }
            if (!self::is_discardable($row)) {
                throw new \moodle_exception('uploadnotdiscardable', 'mod_interactivevideo');
            }
            $draftitemid = (int) $row->draftitemid;
            // Only the columns this decides: usedtime and lastpolled are written without the lock
            // (mark_used(), mark_polled()), so writing the row read above back whole could undo them.
            $changes = [
                'state' => self::STATE_DISCARDED,
                'leasetoken' => '',
                'leaseexpires' => 0,
                'draftitemid' => 0,
                'timemodified' => time(),
            ];
            $DB->update_record(self::TABLE, (object) (['id' => (int) $row->id] + $changes));
            foreach ($changes as $field => $value) {
                $row->$field = $value;
            }
            upload_store::delete_part((int) $row->id);
            if ($draftitemid > 0) {
                get_file_storage()->delete_area_files(
                    \context_user::instance($userid)->id,
                    'user',
                    'draft',
                    $draftitemid
                );
            }
            return $row;
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a session may still be discarded: active, or ready and not used by a saved activity.
     *
     * @param \stdClass $row The session, read under its lock.
     * @return bool
     */
    private static function is_discardable(\stdClass $row): bool {
        if (in_array($row->state, self::ACTIVE_STATES, true)) {
            return true;
        }
        return $row->state === self::STATE_READY && (int) $row->usedtime === 0;
    }

    /**
     * Write one chunk of a session, from the chunk route.
     *
     * The query carries start and end (the byte range, end exclusive), sha256 (of the chunk, lower-case hex)
     * and lease (the token). A start below the received bytes rewrites that range and truncates the file at
     * its end, so a chunk resent after a lost answer is harmless and the file never has a hole; the answer's
     * receivedbytes is where the browser goes on from. A chunk resent after the last one was received is
     * answered with the session as it is, and writes nothing.
     *
     * The caller is $USER. Another user's session answers exactly as a missing one, so ids cannot be probed.
     * Course access is decided as the upload services decide it, without require_login()'s side effects: the
     * route's own login requirement has already checked the account (maintenance, password change, site policy,
     * profile set up), and {@see self::can_enter_course()} checks the course as staff (hidden from the user, an
     * enrolment suspended or ended, no temporary guest access), with the real user's access too in a login-as
     * session. require_login() itself is not called here: it sets the course on the process's $PAGE, which
     * throws once the page's theme is initialised, and logs a course access; a catch around it would turn any
     * such error into a refusal. Then mod/interactivevideo:addinstance in the course.
     *
     * @param int $uploadid The session id, from the path.
     * @param array $query The query parameters.
     * @param StreamInterface $body The chunk.
     * @return array The answer: state, receivedbytes, filesize, leaseexpires.
     * @throws chunk_refused For anything not written.
     */
    public static function write_chunk(int $uploadid, array $query, StreamInterface $body): array {
        global $DB, $USER;

        $row = self::get($uploadid);
        if (!$row || (int) $row->userid !== (int) $USER->id) {
            throw new chunk_refused(404, 'nosession');
        }
        $course = $DB->get_record('course', ['id' => (int) $row->courseid]);
        if (!$course || !empty($course->deletioninprogress)) {
            throw new chunk_refused(404, 'nosession');
        }
        if (!self::can_enter_course($course)) {
            throw new chunk_refused(403, 'noaccess');
        }
        $context = \context_course::instance((int) $course->id);
        if (!\mod_interactivevideo\local\coursestaff::is_staff($context, 'mod/interactivevideo:addinstance')) {
            throw new chunk_refused(403, 'nopermission');
        }
        [$start, $end, $sha256, $lease] = self::chunk_query($query);
        $answer = self::check_chunk($row, $start, $end, $lease, time());
        if ($answer !== null) {
            return $answer;
        }

        $spool = self::spool($body, $end - $start, $sha256);
        try {
            $lock = self::lock($uploadid);
            if (!$lock) {
                throw new chunk_refused(503, 'busy');
            }
            try {
                // Decided again from the row as it is now: another request may have moved it meanwhile.
                $row = self::get($uploadid);
                if (!$row) {
                    throw new chunk_refused(404, 'nosession');
                }
                $answer = self::check_chunk($row, $start, $end, $lease, time());
                if ($answer !== null) {
                    return $answer;
                }
                self::write_part($row, $start, $end, $spool);

                $now = time();
                $row->receivedbytes = $end;
                $row->leaseexpires = $now + self::LEASE_SECONDS;
                $row->timemodified = $now;
                if ($end < (int) $row->filesize) {
                    $row->state = self::STATE_UPLOADING;
                    $DB->update_record(self::TABLE, $row);
                    return self::answer($row);
                }

                // The last chunk: received, and the finalisation queued in the same transaction, so a session
                // is never received without its task. Only this transition queues it, and it happens once.
                $row->state = self::STATE_RECEIVED;
                // The router's error handling never reaches the default exception handler, which is what would
                // otherwise dispose of an open transaction, so it is rolled back here.
                $transaction = $DB->start_delegated_transaction();
                try {
                    $DB->update_record(self::TABLE, $row);
                    \mod_interactivevideo\task\finalise_upload::queue((int) $row->id);
                    $transaction->allow_commit();
                } catch (\Throwable $e) {
                    $transaction->rollback($e);
                }

                \mod_interactivevideo\event\video_upload_received::create([
                    'objectid' => (int) $row->id,
                    'context' => $context,
                ])->trigger();
                return self::answer($row);
            } finally {
                $lock->release();
            }
        } finally {
            fclose($spool);
        }
    }

    /**
     * Whether $USER may enter a course as staff, without require_login()'s side effects.
     *
     * Mirrors the course half of require_login() but for guest access: a login-as session opened from a course
     * enters only that course, and in a login-as session the real user must be enrolled, be viewing or be a site
     * administrator; then the course must be visible to the user, and the user viewing it or actively enrolled in
     * it ({@see \mod_interactivevideo\local\coursestaff::enters()}). Temporary guest access is not a way in:
     * uploading is a staff write, and a password-less guest method would readmit a teacher whose own enrolment has
     * lapsed, whose role still holds mod/interactivevideo:addinstance. The upload services ask the same predicate
     * after validate_context().
     *
     * @param \stdClass $course The course record.
     * @return bool
     */
    private static function can_enter_course(\stdClass $course): bool {
        global $USER;
        if ((int) $course->id === SITEID) {
            return true;
        }
        $context = \context_course::instance((int) $course->id);
        if (\core\session\manager::is_loggedinas()) {
            // A login-as session opened from a course is held to that course, as require_login() holds it.
            $loginascontext = $USER->loginascontext ?? null;
            if (
                $loginascontext instanceof \context
                && (int) $loginascontext->contextlevel === CONTEXT_COURSE
                && (int) $loginascontext->instanceid !== (int) $course->id
            ) {
                return false;
            }
            $realuser = \core\session\manager::get_realuser();
            if (
                !is_enrolled($context, $realuser->id, '', true)
                && !is_viewing($context, $realuser->id)
                && !is_siteadmin($realuser->id)
            ) {
                return false;
            }
        }
        return \mod_interactivevideo\local\coursestaff::enters($course);
    }

    /**
     * Delete sessions and their part files.
     *
     * Files first, rows second: a row left by a failure can be deleted again, a file without a row is
     * found only by the cleanup task's sweep.
     *
     * @param string $select A where clause on the table.
     * @param array $params Its parameters.
     * @return int How many sessions were deleted.
     */
    public static function delete_sessions(string $select, array $params): int {
        global $DB;
        $ids = $DB->get_fieldset_select(self::TABLE, 'id', $select, $params);
        foreach ($ids as $id) {
            upload_store::delete_part((int) $id);
        }
        if ($ids) {
            $DB->delete_records_list(self::TABLE, 'id', $ids);
        }
        return count($ids);
    }

    /**
     * What a chunk request is answered with when it was written, or was already in.
     *
     * @param \stdClass $row The session.
     * @return array
     */
    private static function answer(\stdClass $row): array {
        return [
            'state' => (string) $row->state,
            'receivedbytes' => (int) $row->receivedbytes,
            'filesize' => (int) $row->filesize,
            'leaseexpires' => (int) $row->leaseexpires,
        ];
    }

    /**
     * Read the chunk's query parameters.
     *
     * @param array $query The query parameters.
     * @return array start, end, sha256 and lease.
     * @throws chunk_refused 400 badrequest when one is missing or malformed.
     */
    private static function chunk_query(array $query): array {
        $start = (string) ($query['start'] ?? '');
        $end = (string) ($query['end'] ?? '');
        $sha256 = strtolower((string) ($query['sha256'] ?? ''));
        $lease = (string) ($query['lease'] ?? '');
        if (
            !preg_match('/^\d{1,15}$/', $start) || !preg_match('/^\d{1,15}$/', $end)
            || !preg_match('/^[0-9a-f]{64}$/', $sha256) || !preg_match('/^[0-9A-Za-z]{1,64}$/', $lease)
        ) {
            throw new chunk_refused(400, 'badrequest');
        }
        return [(int) $start, (int) $end, $sha256, $lease];
    }

    /**
     * Whether a chunk may be written to the session as it is.
     *
     * @param \stdClass $row The session.
     * @param int $start The first byte.
     * @param int $end The byte after the last.
     * @param string $lease The caller's token.
     * @param int $now The time.
     * @return array|null Null when the chunk is to be written; the answer when it was already in.
     * @throws chunk_refused 409 for the state or the lease, 413 for the size, 400 for the range.
     */
    private static function check_chunk(\stdClass $row, int $start, int $end, string $lease, int $now): ?array {
        $leasematches = (string) $row->leasetoken !== '' && hash_equals((string) $row->leasetoken, $lease);
        if (!in_array($row->state, self::WRITABLE_STATES, true)) {
            $past = [self::STATE_RECEIVED, self::STATE_PROCESSING, self::STATE_READY, self::STATE_REJECTED];
            if ($leasematches && $end <= (int) $row->receivedbytes && in_array($row->state, $past, true)) {
                return self::answer($row);
            }
            throw new chunk_refused(409, 'notwritable', ['state' => (string) $row->state]);
        }
        if (!$leasematches) {
            if (self::lease_is_live($row, $now)) {
                throw new chunk_refused(409, 'leaseheld', ['leaserenewed' => self::lease_renewed($row)]);
            }
            throw new chunk_refused(409, 'leaselost');
        }
        if ((int) $row->leaseexpires <= $now) {
            throw new chunk_refused(409, 'leaseexpired');
        }
        $max = self::max_chunk_bytes();
        if ($end - $start > $max) {
            throw new chunk_refused(413, 'toolarge', ['maxchunkbytes' => $max]);
        }
        if ($end <= $start || $end > (int) $row->filesize || $start > (int) $row->receivedbytes) {
            throw new chunk_refused(400, 'badrange', [
                'receivedbytes' => (int) $row->receivedbytes,
                'filesize' => (int) $row->filesize,
            ]);
        }
        return null;
    }

    /**
     * Copy the chunk's body to a temporary stream, checking its length and its SHA-256 on the way.
     *
     * Read in blocks, so the chunk is never one PHP string; php://temp keeps the first megabyte in memory
     * and the rest in a file of this request.
     *
     * @param StreamInterface $body The body.
     * @param int $length The length the range announces.
     * @param string $sha256 The hash the browser computed.
     * @return resource The stream, at its start.
     * @throws chunk_refused 400 lengthmismatch, 422 hashmismatch, 500 writefailed.
     */
    private static function spool(StreamInterface $body, int $length, string $sha256) {
        $spool = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($spool === false) {
            throw new chunk_refused(500, 'writefailed');
        }
        try {
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $hash = hash_init('sha256');
            $read = 0;
            while (!$body->eof()) {
                // One byte beyond the announced length is enough to tell a longer body.
                $buffer = $body->read(min(self::READ_BLOCK, $length + 1 - $read));
                if ($buffer === '') {
                    break;
                }
                $read += strlen($buffer);
                if ($read > $length) {
                    throw new chunk_refused(400, 'lengthmismatch');
                }
                hash_update($hash, $buffer);
                if (fwrite($spool, $buffer) !== strlen($buffer)) {
                    throw new chunk_refused(500, 'writefailed');
                }
            }
            if ($read !== $length) {
                throw new chunk_refused(400, 'lengthmismatch');
            }
            if (!hash_equals($sha256, hash_final($hash))) {
                throw new chunk_refused(422, 'hashmismatch');
            }
            rewind($spool);
            return $spool;
        } catch (\Throwable $e) {
            fclose($spool);
            throw $e;
        }
    }

    /**
     * Write a checked chunk into the part file at its offset, and cut the file at the chunk's end.
     *
     * A part file shorter than the chunk's start (lost from the shared disk) is never written past its end,
     * which would leave a hole of zeros: the row is brought back to what the file holds and the browser told
     * to go on from there.
     *
     * @param \stdClass $row The session, read under its lock; receivedbytes is corrected in it when needed.
     * @param int $start The first byte.
     * @param int $end The byte after the last.
     * @param resource $spool The checked chunk, at its start.
     * @return void
     * @throws chunk_refused 400 badrange when the file holds less than the start, 500 writefailed.
     */
    private static function write_part(\stdClass $row, int $start, int $end, $spool): void {
        global $DB;
        $handle = @fopen(upload_store::writable_part_path((int) $row->id), 'c+b');
        if ($handle === false) {
            throw new chunk_refused(500, 'writefailed');
        }
        try {
            $held = (int) (fstat($handle)['size'] ?? 0);
            if ($held < $start) {
                $row->receivedbytes = min((int) $row->receivedbytes, $held);
                $row->timemodified = time();
                $DB->update_record(self::TABLE, $row);
                throw new chunk_refused(400, 'badrange', [
                    'receivedbytes' => (int) $row->receivedbytes,
                    'filesize' => (int) $row->filesize,
                ]);
            }
            if (
                fseek($handle, $start) !== 0
                || stream_copy_to_stream($spool, $handle) !== $end - $start
                || !fflush($handle)
                || !ftruncate($handle, $end)
            ) {
                throw new chunk_refused(500, 'writefailed');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * A new lease token.
     *
     * @return string 32 alphanumeric characters.
     */
    private static function new_token(): string {
        return random_string(32);
    }
}
