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
 * rules in the config, the ffprobe record in the shared cache). It is idempotent: a session that is not received or
 * processing is left alone, and a run cut short in processing is done again whole by the task's retry. A cold node
 * keeps nothing of its own: its first run detects its own ffprobe once and records it ({@see ffprobe_status}), and the
 * extraction of the captions it queues runs in another ad hoc task, on whatever node and fresh container picks it up,
 * which finds the video in the uploader's draft area by its content hash.
 *
 * 1. Under the session's lock, the state becomes processing.
 * 2. The part file is opened and its size read from the handle, never from a path stat: a cron container
 *    on another node can hold a stale attribute cache for a file on NFS, and opening revalidates it
 *    (close-to-open). A size other than the announced one is not final: the session goes back to uploading
 *    with the bytes the file holds, nothing is deleted, and the browser resumes from there.
 * 3. The content hash is the file's SHA-1, as the file pool names it, read through the same handle.
 * 4. The site's antivirus scans the file first, as core scans every other upload ({@see upload_antivirus}): a threat
 *    refuses the upload (virusfound), and so does a failed scan that took the file with it or failed on the last scan
 *    the task allows (scanfailed); any other failed scan is let through and the task is retried. Then the probe
 *    measures the file; a file it cannot read is refused (unreadable). A binary missing here, or present but unable to
 *    run, is the server's fault, not the file's: the task fails with ffprobemissing and is retried, and on the task's
 *    last run the upload is refused as not checked ({@see self::ERROR_NOT_CHECKED}) rather than left processing. Only
 *    when the binary is absent here (missing or not executable) and no node of the site has a usable one
 *    ({@see self::unmeasurable()}) is nothing measured and the verdict a pass "not checked"
 *    ({@see verdict::unchecked()}), the size cap alone applied, no measurements row written, so the report
 *    lists the video as not measured and the measuring task reads it once ffprobe is installed. A probe that runs
 *    out of time is tried once more with {@see self::TIMEOUT_RETRY_FACTOR} times as long, because ffprobe reads
 *    only headers and the index and a timeout usually means a loaded node or a cold container; a second
 *    timeout refuses the file, so a file that hangs ffprobe cannot keep the uploader waiting.
 * 5. The size the evaluator judges is the file's own, not the one the probe printed.
 * 6. The verdict of the rules in force is recorded with the measurement in interactivevideo_videoprobe,
 *    one row per content hash, replaced when the same file is finalised again, and on the session row
 *    itself: another upload of the same bytes under other rules replaces the shared row, and this
 *    session's status and acknowledgement must keep the verdict this file was judged with. A session the
 *    browser said it converted marks the row's origin, when the row has none yet, for the report alone.
 * 7. A reject, or a block for an uploader without mod/interactivevideo:bypassvideorules in the course, is
 *    refused: nothing is kept. Anything else is registered in the uploader's draft area under a new item
 *    id, with the extension of the measured container ({@see self::stored_name()}; an unchecked file keeps the
 *    uploader's name), and the session is ready, needing an acknowledgement for a warning or a bypassed block. A failure
 *    to record ready deletes the draft just registered, so the retry does not leave a second one behind.
 * 8. The part file is deleted, and the uploader is told ({@see self::finished()}): a refusal at once; a ready video at
 *    once when nobody has polled its panel lately, or else a minute later if the panel never showed it, or by a
 *    reminder some minutes later, and then only when no save has used the video by then
 *    ({@see \mod_interactivevideo\task\remind_upload}).
 * 9. Last, for a measured file, the extraction of the captions it carries ({@see embedded_captions}) is queued as its
 *    own ad hoc task ({@see \mod_interactivevideo\task\extract_captions}), deduplicated on the content hash as the
 *    view queues it. Never inline: the file chooses how much ffprobe prints, and a process that dies reading it here
 *    would leave a ready session without its event, its notice and its part file deleted.
 *
 * Steps 3, 4 and 7 are reported to the reporter the task passes (its stored progress): the share of the file read
 * for its hash, then checking, then storing.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upload_finaliser {
    /** @var string Rejected: a required rule failed and the uploader may not bypass it. */
    const ERROR_BLOCKED = 'blocked';

    /**
     * @var string Rejected on the task's last run: ffprobe could not be run for it on any attempt, so nothing was measured
     *     and nothing may pass unmeasured ({@see self::unmeasurable()}). The uploader is told to try again later.
     */
    const ERROR_NOT_CHECKED = 'notchecked';

    /** @var float How many times the probe's timeout the one retry after a timeout gets. */
    const TIMEOUT_RETRY_FACTOR = 3.0;

    /** @var int How long to wait for the session's lock, in seconds, before the task is retried. */
    const LOCK_TIMEOUT = 10;

    /** @var int The longest file name the file pool stores, in characters ({files}.filename). */
    const MAX_FILENAME = 255;

    /** @var int How much of the file is read at a time for its hash, in bytes. */
    const HASH_BLOCK = 1048576;

    /** @var ffprobe The measurer. */
    protected ffprobe $probe;

    /** @var \Closure|null Told the stage and its percentage: fn(string $stage, float $percent): void. */
    protected ?\Closure $report;

    /**
     * A finaliser that measures with the given probe.
     *
     * @param ffprobe $probe The measurer; the finalise_upload task passes the one the site configures.
     * @param \Closure|null $report Told each stage (finalise_upload::STAGE_ASSEMBLING, _CHECKING, _STORING) and, while
     *     assembling, the percentage of the file read; null to report nothing.
     */
    public function __construct(ffprobe $probe, ?\Closure $report = null) {
        $this->probe = $probe;
        $this->report = $report;
    }

    /**
     * Finalise a session.
     *
     * @param int $uploadid The session id.
     * @param bool $lastscan Whether a failed antivirus scan refuses the upload rather than leaving it to the task's retry;
     *     the task says so on the last scan it allows ({@see \mod_interactivevideo\task\finalise_upload::SCAN_ATTEMPTS}).
     * @param bool $lastrun Whether this is the task's last run: an ffprobe that cannot be run refuses the upload as not
     *     checked ({@see self::ERROR_NOT_CHECKED}) instead of failing the run, which would leave the session processing
     *     until the cleanup expires it.
     * @return string The state it ended in: ready, rejected, or uploading when the file is not whole; empty
     *     when there was nothing to do.
     * @throws \moodle_exception uploadbusy when the lock is held, ffprobemissing when ffprobe cannot be run here and the
     *     file may not pass unmeasured, before the last run: the task is retried.
     * @throws \core\antivirus\scanner_exception When a scan that is not the last fails and leaves the file: the task is retried.
     */
    public function finalise(int $uploadid, bool $lastscan = false, bool $lastrun = false): string {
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
            // Written by other requests without the lock while this runs (the panel's poll, a save): never written
            // back from this copy, and read afresh where they decide something.
            unset($row->lastpolled, $row->usedtime);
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
            $contenthash = $this->hash_file($handle, $held);
            fclose($handle);

            $this->report(\mod_interactivevideo\task\finalise_upload::STAGE_CHECKING, 100);
            $scan = $this->scan($row, $user, $lastscan);
            if ($scan !== upload_antivirus::CLEAN) {
                return $this->reject($row, $scan, $user, $context);
            }
            // From the database, as reevaluation reads them: a long-running cron process can hold a stale config cache,
            // and the session keeps this verdict for the save guard.
            $rules = rule_set::load(true);
            try {
                $unchecked = $this->unmeasurable();
            } catch (\moodle_exception $e) {
                if ($lastrun && $e->errorcode === 'ffprobemissing') {
                    return $this->reject($row, self::ERROR_NOT_CHECKED, $user, $context);
                }
                throw $e;
            }
            if ($unchecked) {
                $verdict = verdict::unchecked($held, reevaluation::effective_max_bytes(), $rules->revision);
            } else {
                try {
                    $measured = $this->measure($path);
                } catch (\moodle_exception $e) {
                    if ($lastrun && $e->errorcode === 'ffprobemissing') {
                        return $this->reject($row, self::ERROR_NOT_CHECKED, $user, $context);
                    }
                    if ($e->errorcode === 'ffprobemissing') {
                        throw $e;
                    }
                    return $this->reject($row, verdict::REASON_UNREADABLE, $user, $context);
                }
                $measurement = measurement::from_array(array_merge($measured->to_array(), ['size' => $held]));
                $verdict = evaluator::evaluate($measurement, $rules, reevaluation::effective_max_bytes());
                $this->record_probe($contenthash, $measurement, $verdict);
                if (!empty($row->converted)) {
                    probe_store::record_origin($contenthash, probe_store::ORIGIN_BROWSER);
                }
            }
            $row->contenthash = $contenthash;
            $row->verdict = json_encode($verdict->to_array());

            $canbypass = has_capability('mod/interactivevideo:bypassvideorules', $context, $user);
            if ($verdict->outcome === verdict::REJECT) {
                return $this->reject($row, $verdict->reason, $user, $context);
            }
            if ($verdict->outcome === verdict::BLOCK && !$canbypass) {
                return $this->reject($row, self::ERROR_BLOCKED, $user, $context);
            }

            $this->report(\mod_interactivevideo\task\finalise_upload::STAGE_STORING, 100);
            $filename = $unchecked ? (string) $row->filename : self::stored_name((string) $row->filename, $measurement->container);
            $draftitemid = $this->register_draft($row, $user, $path, $filename);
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
            if (!$unchecked) {
                $this->queue_captions($contenthash);
            }
            return upload_session::STATE_READY;
        } finally {
            $lock->release();
        }
    }

    /**
     * The file's SHA-1, read through the open handle in blocks, reporting the share read.
     *
     * The stored progress is written only when the whole percentage changes, so a large file costs at most a hundred
     * writes.
     *
     * @param resource $handle The part file, at its start.
     * @param int $size Its size in bytes.
     * @return string The hash, lower-case hex.
     */
    protected function hash_file($handle, int $size): string {
        $stage = \mod_interactivevideo\task\finalise_upload::STAGE_ASSEMBLING;
        $hash = hash_init('sha1');
        $read = 0;
        $reported = -1;
        $this->report($stage, 0);
        while (!feof($handle)) {
            $buffer = fread($handle, self::HASH_BLOCK);
            if ($buffer === false || $buffer === '') {
                break;
            }
            hash_update($hash, $buffer);
            $read += strlen($buffer);
            $percent = $size > 0 ? (int) floor($read * 100 / $size) : 100;
            if ($percent !== $reported) {
                $this->report($stage, $percent);
                $reported = $percent;
            }
        }
        return hash_final($hash);
    }

    /**
     * Tell the reporter where the finalisation stands.
     *
     * @param string $stage A finalise_upload::STAGE_ constant.
     * @param float $percent The percentage of the stage done.
     * @return void
     */
    protected function report(string $stage, float $percent): void {
        if ($this->report !== null) {
            ($this->report)($stage, $percent);
        }
    }

    /**
     * Scan the part file with the site's antivirus (step 4, before anything reads the file's content).
     *
     * @param \stdClass $row The session, under its lock.
     * @param \stdClass $user The uploader.
     * @param bool $lastscan Whether a failed scan refuses the upload rather than leaving it to the task's retry.
     * @return string An {@see upload_antivirus} result.
     * @throws \core\antivirus\scanner_exception When the scan failed, the file is still there and it is not the last scan:
     *     the task is retried.
     */
    protected function scan(\stdClass $row, \stdClass $user, bool $lastscan): string {
        return upload_antivirus::scan((int) $row->id, (string) $row->filename, $user, $lastscan);
    }

    /**
     * Whether the file is accepted unmeasured (step 4): this node's recorded answer says the binary is absent, missing or
     * not executable ({@see ffprobe::status_here()}, {@see ffprobe_status::is_absence()}), and no node of the site has
     * reported a usable ffprobe ({@see ffprobe_status::site_has_ffprobe()}), this node's own answer included. That is the
     * documented "no ffprobe" case. Anything else that keeps this node from probing is a fault to retry, so the run fails
     * with ffprobemissing and the task is retried, possibly on another node: a binary missing here while another node has
     * one, and a binary that exists but failed "-version" (it timed out under load, crashed, printed no version), whatever
     * the site's record says, since that answer stands ten minutes and a single node would otherwise pass every upload in
     * them unmeasured. A node's lack or a binary's hiccup never lets a teacher past a required rule, and a broken binary
     * never refuses a file as unreadable; one that keeps failing ends the upload on the task's last run instead
     * ({@see self::ERROR_NOT_CHECKED}).
     *
     * @return bool
     * @throws \moodle_exception ffprobemissing when this node cannot probe and the case is not the documented absence.
     */
    protected function unmeasurable(): bool {
        $status = $this->probe->status_here();
        if ($status === ffprobe_status::FOUND) {
            return false;
        }
        if (ffprobe_status::is_absence($status) && !ffprobe_status::site_has_ffprobe()) {
            return true;
        }
        throw new \moodle_exception(
            'ffprobemissing',
            'mod_interactivevideo',
            '',
            $this->probe->get_binary(),
            ffprobe_status::describe(['status' => $status] + $this->recorded_reason($status))
        );
    }

    /**
     * The reason this node recorded for a failed version check of the configured binary, for the debug information.
     *
     * @param string $status This node's status, as {@see ffprobe::status_here()} answered it.
     * @return array reason => the error code, or nothing when none was recorded or the probe is not the configured one.
     */
    private function recorded_reason(string $status): array {
        if ($status !== ffprobe_status::FAILED || $this->probe->get_binary() !== upload_settings::ffprobe_path()) {
            return [];
        }
        $reason = (string) (ffprobe_status::get()['reason'] ?? '');
        return $reason !== '' ? ['reason' => $reason] : [];
    }

    /**
     * Queue the extraction of the captions a ready file carries (step 9). Nothing of it may fail the upload, which is
     * ready and told by now: a failure to queue is let go, since the view queues the extraction of a video that has no
     * manifest.
     *
     * @param string $contenthash The file's SHA-1.
     * @return void
     */
    protected function queue_captions(string $contenthash): void {
        try {
            \mod_interactivevideo\task\extract_captions::queue($contenthash);
        } catch (\Throwable $e) {
            // Left to the view, which queues a video without a manifest.
            return;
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
     * Measure the part file, trying a probe that ran out of time once more with a longer timeout (step 4).
     *
     * @param string $path The part file.
     * @return measurement
     * @throws \moodle_exception The probe's own, the second timeout included.
     */
    protected function measure(string $path): measurement {
        try {
            return $this->probe->probe($path);
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'ffprobetimeout') {
                throw $e;
            }
            return $this->probe->with_timeout($this->probe->get_timeout() * self::TIMEOUT_RETRY_FACTOR)->probe($path);
        }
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
        probe_store::record($contenthash, $measurement, $verdict);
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
     * @param string $filename The name to store it under ({@see self::stored_name()}).
     * @return int The draft item id.
     */
    protected function register_draft(\stdClass $row, \stdClass $user, string $path, string $filename): int {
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
            'filename' => $filename,
            'userid' => (int) $user->id,
            'author' => fullname($user),
        ], $path);
        return $draftitemid;
    }

    /**
     * The name a measured file is stored under: the uploader's, with an extension of the container ffprobe read.
     *
     * The stored file's mimetype, and with it how the file is served, follows its extension, which the uploader chose
     * freely; the container is what the bytes are. The uploader's extension stays when it is one of the container's.
     * The probe admits only the MP4/QuickTime and Matroska demuxers, so any other container names nothing playable and
     * gets an extension that is served as a download. The base is cut, never the extension, when the two would not fit
     * the file pool's 255 characters.
     *
     * @param string $filename The uploader's file name.
     * @param string $container The measured container ({@see ffprobe::container()}).
     * @return string
     */
    public static function stored_name(string $filename, string $container): string {
        $extensions = match ($container) {
            'mp4' => ['mp4', 'm4v'],
            'mov' => ['mov'],
            'matroska' => ['mkv', 'webm'],
            default => ['bin'],
        };
        $extension = \core_text::strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($extension, $extensions, true)) {
            return $filename;
        }
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $base = $base === '' ? 'video' : $base;
        // The session's name fills {files}.filename's 255 characters at most; a longer extension must not overflow it.
        $room = self::MAX_FILENAME - 1 - \core_text::strlen($extensions[0]);
        return \core_text::substr($base, 0, $room) . '.' . $extensions[0];
    }

    /**
     * Log the end of the finalisation and tell the uploader, or leave it to the reminder.
     *
     * Decided on recorded facts only, which every node reads alike: a refusal is sent at once; a ready video is sent
     * at once when the panel has not polled within {@see upload_session::WATCHED_SECONDS} (the person left), and
     * otherwise someone is watching it become ready, so nothing is sent now and the confirm phase of
     * {@see \mod_interactivevideo\task\remind_upload} is queued for {@see \mod_interactivevideo\task\remind_upload::CONFIRM_DELAY}
     * later with the time the video became ready: it sends the ready notice if the panel never saw the outcome, and
     * otherwise leaves the reminder, which sends only if no save has used the video.
     *
     * @param \stdClass $row The session, ready or rejected, under its lock.
     * @param \stdClass $user The uploader.
     * @param \context_course $context The course.
     * @return void
     */
    protected function finished(\stdClass $row, \stdClass $user, \context_course $context): void {
        global $DB;
        \mod_interactivevideo\event\video_upload_finalised::create([
            'objectid' => (int) $row->id,
            'context' => $context,
            'userid' => (int) $user->id,
            'other' => ['state' => (string) $row->state, 'errorcode' => (string) $row->errorcode],
        ])->trigger();

        if ($row->state === upload_session::STATE_READY && upload_session::is_watched((int) $row->id)) {
            \mod_interactivevideo\task\remind_upload::queue((int) $row->id, (int) $row->timemodified);
            return;
        }
        $DB->set_field(upload_session::TABLE, 'notifiedtime', time(), ['id' => $row->id]);
        upload_notice::send(
            $row->state === upload_session::STATE_READY ? upload_notice::READY : upload_notice::REJECTED,
            $row,
            $user
        );
    }
}
