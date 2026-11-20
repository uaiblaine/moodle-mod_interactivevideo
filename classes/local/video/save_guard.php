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
 *   pass or acknowledgement never covers a newer verdict.
 *
 * Nothing the browser sends is read beyond the draft item id: the user is the one whose draft area holds the
 * file, the course is derived from the target's own context. {@see self::check()} decides before anything is
 * written, so a form can show the reason; {@see self::save_draft()} decides again, moves the draft, and then
 * verifies what landed in the area, because the move re-reads the draft area and the user could have changed it
 * in between: a file whose hash was not accepted is deleted with the rest of the area and the save refused. A
 * non-positive draft item id moves nothing.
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
     * @return array The refusal (null when accepted) and the accepted hashes (held ones included), hash => true.
     */
    public static function decide(int $userid, int $courseid, int $draftitemid, array $held): array {
        $accepted = $held;
        if ($draftitemid <= 0) {
            return [null, $accepted];
        }
        $usercontext = \context_user::instance($userid);
        $files = get_file_storage()->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false);
        foreach ($files as $file) {
            $hash = $file->get_contenthash();
            if (isset($accepted[$hash])) {
                continue;
            }
            $refusal = self::check_hash($userid, $courseid, $hash);
            if ($refusal !== null) {
                return [$refusal, $accepted];
            }
            $accepted[$hash] = true;
        }
        return [null, $accepted];
    }

    /**
     * Decide whether every file of a draft area may be saved.
     *
     * @param int $userid The user whose draft area holds the files.
     * @param int $courseid The course the target is in.
     * @param int $draftitemid The draft item id the form carries.
     * @param array $held {@see self::held_hashes()} of the target area.
     * @return string|null Null when accepted; otherwise the refusal, one of the class constants (a lang string id).
     */
    public static function check(int $userid, int $courseid, int $draftitemid, array $held): ?string {
        return self::decide($userid, $courseid, $draftitemid, $held)[0];
    }

    /**
     * Throw unless {@see self::check()} accepts the draft.
     *
     * @param int $userid The user whose draft area holds the files.
     * @param int $courseid The course the target is in.
     * @param int $draftitemid The draft item id.
     * @param array $held {@see self::held_hashes()} of the target area.
     * @return void
     * @throws \moodle_exception videonotuploaded, videonotacknowledged or videoblocked.
     */
    public static function require_accepted(int $userid, int $courseid, int $draftitemid, array $held): void {
        $refusal = self::check($userid, $courseid, $draftitemid, $held);
        if ($refusal !== null) {
            throw new \moodle_exception($refusal, 'mod_interactivevideo');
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
     * @return string|null What file_save_draft_area_files() returns: the rewritten text, or null without one.
     * @throws \moodle_exception videonotuploaded, videonotacknowledged or videoblocked; the area is emptied when a
     *     file that was not accepted landed in it.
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
        ?string $text = null
    ): ?string {
        if ($draftitemid <= 0) {
            return $text;
        }
        [$refusal, $accepted] = self::decide($userid, $courseid, $draftitemid, $held);
        if ($refusal !== null) {
            throw new \moodle_exception($refusal, 'mod_interactivevideo');
        }
        $result = static::move($draftitemid, $context, $component, $filearea, $itemid, $options, $text);

        // The move read the draft area again; what it wrote is checked against what was decided.
        $fs = get_file_storage();
        foreach ($fs->get_area_files($context->id, $component, $filearea, $itemid, 'id', false) as $file) {
            if (!isset($accepted[$file->get_contenthash()])) {
                $fs->delete_area_files($context->id, $component, $filearea, $itemid);
                throw new \moodle_exception(self::NOT_UPLOADED, 'mod_interactivevideo');
            }
        }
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
     * @return string
     * @throws \coding_exception On an unknown code.
     */
    public static function message(string $refusal): string {
        return match ($refusal) {
            self::NOT_UPLOADED => get_string('videonotuploaded', 'mod_interactivevideo'),
            self::NOT_ACKNOWLEDGED => get_string('videonotacknowledged', 'mod_interactivevideo'),
            self::BLOCKED => get_string('videoblocked', 'mod_interactivevideo'),
            default => throw new \coding_exception('Unknown save guard refusal: ' . $refusal),
        };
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
        $verdict = new verdict($values);
        $coursecontext = \context_course::instance($courseid);
        switch ($verdict->outcome) {
            case verdict::PASS:
                return null;
            case verdict::WARN:
                break;
            case verdict::BLOCK:
                if (!has_capability('mod/interactivevideo:bypassvideorules', $coursecontext, $userid)) {
                    return self::BLOCKED;
                }
                break;
            default:
                return self::NOT_UPLOADED;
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
