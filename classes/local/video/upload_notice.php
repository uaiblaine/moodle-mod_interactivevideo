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
 * The notifications an uploader receives about a finished upload (docs/video-upload-pipeline.md, 4.5 and 4.11).
 *
 * Three kinds, through the videoupload message provider: ready (sent at once when nobody is watching the panel),
 * rejected (always sent at once) and the reminder ({@see \mod_interactivevideo\task\remind_upload}) for a ready video no
 * save has used. Each is written in the language the uploader was using when the upload started, recorded on the
 * session, when that language is still installed, otherwise in the profile's; and links to the form the upload came
 * from ({@see self::form_url()}).
 *
 * Deciding whether to send, and recording that it was sent, is the callers': this class only writes and sends.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload_notice {
    /** @var string The video is ready. */
    const READY = 'ready';

    /** @var string The video was refused. */
    const REJECTED = 'rejected';

    /** @var string The ready video is still not in any activity. */
    const REMINDER = 'reminder';

    /** @var int How many days the ready video stays in the draft area: core purges older draft files (file_storage::cron()). */
    const DRAFT_DAYS = 4;

    /**
     * The language to write a session's notifications in.
     *
     * @param \stdClass $row The session.
     * @param \stdClass $user The uploader.
     * @return string A language code; empty for the default chain.
     */
    public static function language(\stdClass $row, \stdClass $user): string {
        $lang = (string) ($row->lang ?? '');
        if ($lang !== '' && get_string_manager()->translation_exists($lang, false)) {
            return $lang;
        }
        return (string) ($user->lang ?? '');
    }

    /**
     * Where the notification sends the uploader: the form the upload came from.
     *
     * The edit form of the interactive video the upload started in; the editor of the flexbook whose dialogue opened
     * the panel; the form of a new interactive video in the section it was opened for; the course page when none of
     * them is known, or the course module is gone or in another course. Each page authorises the visitor itself.
     *
     * @param \stdClass $row The session.
     * @return \moodle_url
     */
    public static function form_url(\stdClass $row): \moodle_url {
        global $DB;
        $courseid = (int) $row->courseid;
        $cmid = (int) ($row->cmid ?? 0);
        if ($cmid > 0) {
            $modname = $DB->get_field_sql(
                'SELECT m.name
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module
                  WHERE cm.id = :cmid AND cm.course = :courseid AND cm.deletioninprogress = 0',
                ['cmid' => $cmid, 'courseid' => $courseid]
            );
            if ($modname === 'interactivevideo') {
                return new \moodle_url('/course/modedit.php', ['update' => $cmid]);
            }
            if ($modname === 'flexbook') {
                return new \moodle_url('/mod/flexbook/interactions.php', ['id' => $cmid]);
            }
            return new \moodle_url('/course/view.php', ['id' => $courseid]);
        }
        $section = (int) ($row->section ?? -1);
        if ($section >= 0) {
            return new \moodle_url('/course/modedit.php', [
                'add' => 'interactivevideo',
                'course' => $courseid,
                'section' => $section,
            ]);
        }
        return new \moodle_url('/course/view.php', ['id' => $courseid]);
    }

    /**
     * Write and send one notification.
     *
     * @param string $kind One of the class constants.
     * @param \stdClass $row The session: ready for READY and REMINDER, rejected for REJECTED.
     * @param \stdClass $user The uploader.
     * @return void
     */
    public static function send(string $kind, \stdClass $row, \stdClass $user): void {
        $course = get_course((int) $row->courseid);
        $context = \context_course::instance((int) $course->id);
        $previous = force_current_language(self::language($row, $user));
        try {
            $a = (object) [
                'filename' => $row->filename,
                'course' => format_string($course->fullname, true, ['context' => $context, 'escape' => false]),
                'reason' => '',
                'days' => self::DRAFT_DAYS,
            ];
            switch ($kind) {
                case self::READY:
                    $subject = get_string('videouploadready_subject', 'mod_interactivevideo', $row->filename);
                    $body = get_string(
                        $row->needsack ? 'videouploadreadyack_body' : 'videouploadready_body',
                        'mod_interactivevideo',
                        $a
                    );
                    $linkname = get_string('videouploadusevideo', 'mod_interactivevideo');
                    break;
                case self::REMINDER:
                    $subject = get_string('videouploadreminder_subject', 'mod_interactivevideo', $row->filename);
                    $body = get_string(
                        $row->needsack ? 'videouploadreminderack_body' : 'videouploadreminder_body',
                        'mod_interactivevideo',
                        $a
                    );
                    $linkname = get_string('videouploadusevideo', 'mod_interactivevideo');
                    break;
                case self::REJECTED:
                    $a->reason = self::reason((string) $row->errorcode);
                    $subject = get_string('videouploadrejected_subject', 'mod_interactivevideo', $row->filename);
                    $body = get_string('videouploadrejected_body', 'mod_interactivevideo', $a);
                    $linkname = get_string('videouploadopenform', 'mod_interactivevideo');
                    break;
                default:
                    throw new \coding_exception('Unknown upload notice: ' . $kind);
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
            $message->contexturl = self::form_url($row)->out(false);
            $message->contexturlname = $linkname;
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
    private static function reason(string $errorcode): string {
        return match ($errorcode) {
            verdict::REASON_TOO_LARGE => get_string(
                'videouploadreason_toolarge',
                'mod_interactivevideo',
                display_size(reevaluation::effective_max_bytes())
            ),
            verdict::REASON_UNREADABLE => get_string('videouploadreason_unreadable', 'mod_interactivevideo'),
            upload_antivirus::FOUND => get_string('videouploadreason_virusfound', 'mod_interactivevideo'),
            upload_antivirus::FAILED => get_string('videouploadreason_scanfailed', 'mod_interactivevideo'),
            upload_finaliser::ERROR_NOT_CHECKED => get_string('videouploadreason_notchecked', 'mod_interactivevideo'),
            default => get_string('videouploadreason_blocked', 'mod_interactivevideo'),
        };
    }
}
