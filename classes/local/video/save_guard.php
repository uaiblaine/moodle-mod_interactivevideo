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
 * Whether a draft video may become an activity's video, and the move that holds to that decision
 * (docs/video-upload-pipeline.md, 3.4 and 4.8).
 *
 * A file in the draft area passes when its content hash is one of these recorded facts:
 *
 * - the file the target area already holds (the activity's video, a flexbook item's content), so an unchanged
 *   video always saves;
 * - otherwise the most recent ready upload session of the same user in the same course with that content hash.
 *   Its snapshotted verdict decides: a pass is accepted; a warning, or a block for a user who still holds
 *   mod/interactivevideo:bypassvideorules, needs an interactivevideo_videoack row of that user, that course's
 *   context and that hash, recorded no earlier than the session's last change (which is when it became ready,
 *   or the acknowledgement itself: {@see \mod_interactivevideo\external\acknowledge_upload}). An older session's
 *   pass or acknowledgement never covers a newer verdict, and a verdict given under other rules or another size cap
 *   is judged again from the stored measurement ({@see self::current_verdict()}).
 *
 * Replacing an activity's video keeps its duration (section 3.5): when the activity has interactions on its timeline
 * (an interactivevideo_items row with a timestamp of 0 or more), a new file must last the duration of the video the
 * area holds within {@see self::DURATION_TOLERANCE}, because the interactions are placed at moments of it. Both
 * durations are the server's measurements (interactivevideo_videoprobe, by content hash). When the area holds no
 * measured video (the old one predates the measurements or came through a restore, or the activity was switched to a
 * URL source, which empties the area and keeps the interactions), nothing is measured here, since ffprobe is needed
 * only where cron runs and the file may sit in an object store: the activity's own window is the fallback, and the new
 * file must reach the end of it and the last interaction, within the same tolerance. An activity without interactions
 * changes its video freely. A switch from a file to a URL source is not checked: the server cannot know the duration
 * of a URL's video.
 *
 * Nothing the browser sends is read beyond the draft item id: the user is the one whose draft area holds the
 * file, the course is derived from the target's own context. {@see self::check()} decides before anything is
 * written, so a form can show the reason; {@see self::save_draft()} decides again, moves the draft, and then
 * verifies what landed in the area, because the move re-reads the draft area and the user could have changed it
 * in between: a file whose hash was not accepted is deleted with the rest of the area and the save refused. A
 * non-positive draft item id moves nothing. Once a save has put the files in the target area, the uploader's ready
 * sessions of those content hashes in that course are recorded as used ({@see upload_session::mark_used()}), the fact
 * the upload reminder reads.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class save_guard {
    /** @var string Refusal: the file did not arrive through the video upload. */
    const NOT_UPLOADED = 'videonotuploaded';

    /** @var string Refusal: the file arrived through the upload, outside the standard, and was not acknowledged. */
    const NOT_ACKNOWLEDGED = 'videonotacknowledged';

    /** @var string Refusal: the file fails a required rule and the user no longer holds the bypass. */
    const BLOCKED = 'videoblocked';

    /** @var string Refusal: the replacement's duration differs from the measured duration of the video it replaces. */
    const DURATION_CHANGED = 'videoreplaceduration';

    /** @var string Refusal: the replacement is shorter than the window and interactions of an unmeasured old video. */
    const DURATION_SHORT = 'videoreplacewindow';

    /** @var string Refusal: the replacement has no measured duration to compare. */
    const DURATION_UNKNOWN = 'videoreplaceunmeasured';

    /** @var string Refusal: the draft the form names holds no file, where the save needs one. */
    const EMPTY_DRAFT = 'videodraftempty';

    /** @var float How far a replacement's duration may be from the old one's, in seconds. */
    const DURATION_TOLERANCE = 1.0;

    /**
     * The content hashes a file area holds now: the exemption for an unchanged video.
     *
     * @param \context $context The area's context.
     * @param string $component The area's component.
     * @param string $filearea The area.
     * @param int $itemid The item id.
     * @return array Content hash => true.
     */
    public static function held_hashes(\context $context, string $component, string $filearea, int $itemid): array {
        $held = [];
        foreach (get_file_storage()->get_area_files($context->id, $component, $filearea, $itemid, 'id', false) as $file) {
            $held[$file->get_contenthash()] = true;
        }
        return $held;
    }

    /**
     * Decide whether every file of a draft area may be saved, and which content hashes that accepts.
     *
     * @param int $userid The user whose draft area holds the files.
     * @param int $courseid The course the target is in.
     * @param int $draftitemid The draft item id.
     * @param array $held {@see self::held_hashes()} of the target area, before anything is written.
     * @param int $instanceid The activity whose video area is the target, for the duration rule; 0 for any other
     *     target (a new activity, a flexbook item).
     * @param bool $requirefile True when the save needs a file in the draft: an empty draft is then refused, since
     *     moving it would delete what the target area holds.
     * @return array The refusal (null when accepted), the accepted hashes (held ones included, hash => true), and
     *     the refusal's lang string parameters (null when it has none).
     */
    public static function decide(
        int $userid,
        int $courseid,
        int $draftitemid,
        array $held,
        int $instanceid = 0,
        bool $requirefile = false
    ): array {
        $accepted = $held;
        if ($draftitemid <= 0) {
            return [null, $accepted, null];
        }
        $usercontext = \context_user::instance($userid);
        $files = get_file_storage()->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false);
        if ($requirefile && !$files) {
            return [self::EMPTY_DRAFT, $accepted, null];
        }
        foreach ($files as $file) {
            $hash = $file->get_contenthash();
            if (isset($accepted[$hash])) {
                continue;
            }
            $refusal = self::check_hash($userid, $courseid, $hash);
            if ($refusal !== null) {
                return [$refusal, $accepted, null];
            }
            if ($instanceid > 0) {
                [$refusal, $detail] = self::check_duration($instanceid, array_keys($held), $hash);
                if ($refusal !== null) {
                    return [$refusal, $accepted, $detail];
                }
            }
            $accepted[$hash] = true;
        }
        return [null, $accepted, null];
    }

    /**
     * Decide whether every file of a draft area may be saved.
     *
     * @param int $userid The user whose draft area holds the files.
     * @param int $courseid The course the target is in.
     * @param int $draftitemid The draft item id the form carries.
     * @param array $held {@see self::held_hashes()} of the target area.
     * @param int $instanceid The activity whose video area is the target, for the duration rule; 0 otherwise.
     * @param bool $requirefile True when an empty draft is a refusal ({@see self::decide()}).
     * @return string|null Null when accepted; otherwise the refusal, one of the class constants (a lang string id).
     */
    public static function check(
        int $userid,
        int $courseid,
        int $draftitemid,
        array $held,
        int $instanceid = 0,
        bool $requirefile = false
    ): ?string {
        return self::decide($userid, $courseid, $draftitemid, $held, $instanceid, $requirefile)[0];
    }

    /**
     * Throw unless {@see self::check()} accepts the draft.
     *
     * @param int $userid The user whose draft area holds the files.
     * @param int $courseid The course the target is in.
     * @param int $draftitemid The draft item id.
     * @param array $held {@see self::held_hashes()} of the target area.
     * @param int $instanceid The activity whose video area is the target, for the duration rule; 0 otherwise.
     * @param bool $requirefile True when an empty draft is a refusal ({@see self::decide()}).
     * @return void
     * @throws \moodle_exception videonotuploaded, videonotacknowledged, videoblocked, videodraftempty, or a duration
     *     refusal.
     */
    public static function require_accepted(
        int $userid,
        int $courseid,
        int $draftitemid,
        array $held,
        int $instanceid = 0,
        bool $requirefile = false
    ): void {
        [$refusal, , $detail] = self::decide($userid, $courseid, $draftitemid, $held, $instanceid, $requirefile);
        if ($refusal !== null) {
            throw new \moodle_exception($refusal, 'mod_interactivevideo', '', $detail);
        }
    }

    /**
     * Decide, move the draft into the target area, and verify what landed there.
     *
     * @param int $userid The user whose draft area holds the files.
     * @param int $courseid The course the target is in.
     * @param int $draftitemid The draft item id; nothing moves when it is not positive.
     * @param array $held {@see self::held_hashes()} of the target area, read before anything was written.
     * @param \context $context The target's context.
     * @param string $component The target's component.
     * @param string $filearea The target area.
     * @param int $itemid The target item id.
     * @param array $options file_save_draft_area_files() options.
     * @param string|null $text The text whose draft file links are rewritten, as file_save_draft_area_files() takes it.
     * @param int $instanceid The activity whose video area is the target, for the duration rule; 0 otherwise.
     * @param bool $requirefile True when the save needs a file: an empty draft is refused before the move, and a move
     *     that leaves the area without a file throws.
     * @return string|null What file_save_draft_area_files() returns: the rewritten text, or null without one.
     * @throws \moodle_exception videonotuploaded, videonotacknowledged, videoblocked, videodraftempty or a duration
     *     refusal; the area is emptied when a file that was not accepted landed in it.
     */
    public static function save_draft(
        int $userid,
        int $courseid,
        int $draftitemid,
        array $held,
        \context $context,
        string $component,
        string $filearea,
        int $itemid,
        array $options = [],
        ?string $text = null,
        int $instanceid = 0,
        bool $requirefile = false
    ): ?string {
        if ($draftitemid <= 0) {
            return $text;
        }
        [$refusal, $accepted, $detail] = self::decide($userid, $courseid, $draftitemid, $held, $instanceid, $requirefile);
        if ($refusal !== null) {
            throw new \moodle_exception($refusal, 'mod_interactivevideo', '', $detail);
        }
        $result = static::move($draftitemid, $context, $component, $filearea, $itemid, $options, $text);

        // The move read the draft area again; what it wrote is checked against what was decided.
        $fs = get_file_storage();
        $landed = [];
        foreach ($fs->get_area_files($context->id, $component, $filearea, $itemid, 'id', false) as $file) {
            if (!isset($accepted[$file->get_contenthash()])) {
                $fs->delete_area_files($context->id, $component, $filearea, $itemid);
                throw new \moodle_exception(self::NOT_UPLOADED, 'mod_interactivevideo');
            }
            $landed[$file->get_contenthash()] = $file->get_contenthash();
        }
        if ($requirefile && !$landed) {
            // The draft emptied between the decision and the move, and the move replaced the area with nothing.
            throw new \moodle_exception(self::EMPTY_DRAFT, 'mod_interactivevideo');
        }
        // The upload sessions of these files are used now: no reminder about them is sent.
        upload_session::mark_used($userid, $courseid, $landed);
        return $result;
    }

    /**
     * The move itself: file_save_draft_area_files(). A seam for the test that changes the draft between the
     * decision and the move.
     *
     * @param int $draftitemid The draft item id.
     * @param \context $context The target's context.
     * @param string $component The target's component.
     * @param string $filearea The target area.
     * @param int $itemid The target item id.
     * @param array $options file_save_draft_area_files() options.
     * @param string|null $text The text to rewrite.
     * @return string|null
     */
    protected static function move(
        int $draftitemid,
        \context $context,
        string $component,
        string $filearea,
        int $itemid,
        array $options,
        ?string $text
    ): ?string {
        return file_save_draft_area_files($draftitemid, $context->id, $component, $filearea, $itemid, $options, $text);
    }

    /**
     * The course a target context belongs to, derived on the server.
     *
     * @param int $contextid A context in a course (a flexbook item's module context).
     * @return int The course id.
     * @throws \coding_exception When the context is not in a course.
     */
    public static function course_of_context(int $contextid): int {
        return (int) \context::instance_by_id($contextid, MUST_EXIST)->get_course_context()->instanceid;
    }

    /**
     * The refusal text for a refusal code, for a form error.
     *
     * @param string $refusal One of the class constants.
     * @param \stdClass|null $detail The refusal's parameters, as {@see self::decide()} returns them.
     * @return string
     * @throws \coding_exception On an unknown code.
     */
    public static function message(string $refusal, ?\stdClass $detail = null): string {
        return match ($refusal) {
            self::NOT_UPLOADED => get_string('videonotuploaded', 'mod_interactivevideo'),
            self::NOT_ACKNOWLEDGED => get_string('videonotacknowledged', 'mod_interactivevideo'),
            self::BLOCKED => get_string('videoblocked', 'mod_interactivevideo'),
            self::DURATION_CHANGED => get_string('videoreplaceduration', 'mod_interactivevideo', $detail),
            self::DURATION_SHORT => get_string('videoreplacewindow', 'mod_interactivevideo', $detail),
            self::DURATION_UNKNOWN => get_string('videoreplaceunmeasured', 'mod_interactivevideo'),
            self::EMPTY_DRAFT => get_string('videodraftempty', 'mod_interactivevideo'),
            default => throw new \coding_exception('Unknown save guard refusal: ' . $refusal),
        };
    }

    /**
     * Decide whether a new file may replace an activity's video on duration (the class docblock).
     *
     * @param int $instanceid The activity (interactivevideo.id; interactivevideo_items.annotationid holds it).
     * @param array $heldhashes The content hashes the activity's video area holds now; may be empty.
     * @param string $newhash The new file's SHA-1.
     * @return array The refusal (null when accepted) and its lang string parameters (null without).
     */
    private static function check_duration(int $instanceid, array $heldhashes, string $newhash): array {
        global $DB;
        $timeline = 'annotationid = :instanceid AND timestamp >= 0';
        $params = ['instanceid' => $instanceid];
        if (!$DB->record_exists_select('interactivevideo_items', $timeline, $params)) {
            return [null, null];
        }
        $new = probe_store::measurement($newhash);
        if (!$new || $new->duration <= 0) {
            return [self::DURATION_UNKNOWN, null];
        }
        foreach ($heldhashes as $hash) {
            $old = probe_store::measurement((string) $hash);
            if ($old && $old->duration > 0) {
                if (abs($new->duration - $old->duration) <= self::DURATION_TOLERANCE) {
                    return [null, null];
                }
                return [self::DURATION_CHANGED, (object) [
                    'new' => video_report::clock($new->duration, true),
                    'old' => video_report::clock($old->duration, true),
                ]];
            }
        }
        // The old video was never measured: the activity's window and its last interaction stand in for it.
        $end = (float) $DB->get_field('interactivevideo', 'endtime', ['id' => $instanceid]);
        $last = (float) $DB->get_field_select('interactivevideo_items', 'MAX(timestamp)', $timeline, $params);
        $end = max($end, $last);
        if ($new->duration + self::DURATION_TOLERANCE >= $end) {
            return [null, null];
        }
        return [self::DURATION_SHORT, (object) [
            'new' => video_report::clock($new->duration, true),
            'end' => video_report::clock($end, true),
        ]];
    }

    /**
     * The session's verdict as the rules in force judge it.
     *
     * The verdict snapshotted on the session was given under the rules and the size cap of its finalisation. When
     * either has changed since, the stored measurement of the bytes (interactivevideo_videoprobe) is judged again under
     * the current ones, as the re-evaluation judges the report's rows; nothing is measured here. Only what that verdict
     * refuses outright refuses the save: a reject, or a block for a user without the bypass. One that would need an
     * acknowledgement the snapshot did not ask for is let through ({@see self::check_hash()}). Without a usable
     * measurement the snapshot stands, except that an unchecked verdict (no ffprobe when it was given) has the current
     * size cap applied to the size it recorded: it enforced nothing else, so a change of rules leaves nothing else to
     * apply.
     *
     * @param verdict $verdict The session's snapshot.
     * @param string $hash The file's SHA-1.
     * @return verdict
     */
    private static function current_verdict(verdict $verdict, string $hash): verdict {
        $rules = rule_set::load();
        $maxbytes = reevaluation::effective_max_bytes();
        if ($verdict->rulesrevision === $rules->revision && $verdict->maxbytes === $maxbytes) {
            return $verdict;
        }
        $measurement = probe_store::measurement($hash);
        if ($measurement !== null) {
            return evaluator::evaluate($measurement, $rules, $maxbytes);
        }
        if ($verdict->reason === verdict::REASON_UNCHECKED) {
            return verdict::unchecked($verdict->size, $maxbytes, $rules->revision);
        }
        return $verdict;
    }

    /**
     * Decide one content hash the target does not already hold, on the uploader's most recent ready session.
     *
     * @param int $userid The uploader.
     * @param int $courseid The course.
     * @param string $hash The file's SHA-1.
     * @return string|null Null when that session vouches for it.
     */
    private static function check_hash(int $userid, int $courseid, string $hash): ?string {
        global $DB;
        $sessions = $DB->get_records(upload_session::TABLE, [
            'userid' => $userid,
            'courseid' => $courseid,
            'state' => upload_session::STATE_READY,
            'contenthash' => $hash,
        ], 'id DESC', 'id, verdict, timemodified', 0, 1);
        $session = reset($sessions);
        if (!$session) {
            return self::NOT_UPLOADED;
        }
        $values = json_decode((string) $session->verdict, true);
        if (!is_array($values) || !isset($values['outcome'])) {
            return self::NOT_UPLOADED;
        }
        $snapshot = new verdict($values);
        $verdict = self::current_verdict($snapshot, $hash);
        $coursecontext = \context_course::instance($courseid);
        $canbypass = has_capability('mod/interactivevideo:bypassvideorules', $coursecontext, $userid);
        switch ($verdict->outcome) {
            case verdict::PASS:
                return null;
            case verdict::WARN:
                break;
            case verdict::BLOCK:
                if (!$canbypass) {
                    return self::BLOCKED;
                }
                break;
            default:
                return self::NOT_UPLOADED;
        }
        // An acknowledgement the session never asked for cannot be given: acknowledge_upload reads the snapshot. So a
        // verdict judged again that only needs one is let through: the upload was accepted under the rules of its time,
        // and the uploader could have dismissed the warning anyway.
        if ($verdict !== $snapshot && !$snapshot->needs_acknowledgement($canbypass)) {
            return null;
        }
        $acknowledged = $DB->record_exists_select(
            'interactivevideo_videoack',
            'userid = :userid AND contextid = :contextid AND contenthash = :contenthash AND timecreated >= :since',
            [
                'userid' => $userid,
                'contextid' => $coursecontext->id,
                'contenthash' => $hash,
                'since' => (int) $session->timemodified,
            ]
        );
        return $acknowledged ? null : self::NOT_ACKNOWLEDGED;
    }
}
