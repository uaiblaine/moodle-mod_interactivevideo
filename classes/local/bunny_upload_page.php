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

namespace mod_interactivevideo\local;

/**
 * The activity form's upload panel when the site uploads to Bunny Stream (js/esm/src/bunny_upload.ts).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class bunny_upload_page {
    /**
     * @var array The strings js/esm/src/bunny_upload.ts reads from M.str; tests/local/bunnystream_seam_test.php keeps
     *     this list in step with the module.
     */
    const STRINGS = [
        'bunnyupload_checking', 'bunnyupload_checknoduration', 'bunnyupload_checkok', 'bunnyupload_error',
        'bunnyupload_incomplete', 'bunnyupload_notsame', 'bunnyupload_offline', 'bunnyupload_processingwait',
        'bunnyupload_progress', 'bunnyupload_savewait', 'bunnyupload_status_checking', 'bunnyupload_status_failed',
        'bunnyupload_status_paused', 'bunnyupload_status_processing', 'bunnyupload_status_ready',
        'bunnyupload_status_readywitherrors', 'bunnyupload_status_refused', 'bunnyupload_status_slow',
        'bunnyupload_status_stopped', 'bunnyupload_status_uploading', 'bunnyupload_toolarge', 'bunnyupload_toolong',
        'bunnylibrary_busy', 'bunnylibrary_chosen', 'bunnylibrary_empty', 'bunnylibrary_error', 'bunnylibrary_loading',
        'bunnylibrary_nomatch', 'bunnylibrary_page', 'bunnylibrary_status_failed', 'bunnylibrary_status_notuploaded',
        'bunnylibrary_status_processing', 'bunnylibrary_status_ready', 'bunnylibrary_untitled', 'bunnylibrary_wholelibrary',
    ];

    /**
     * The template's context.
     *
     * @param int $courseid The course the video is uploaded for.
     * @return array
     */
    public static function context(int $courseid): array {
        global $USER;
        $coursecontext = \context_course::instance($courseid);
        $limits = bunnystream::limits();
        return [
            'uniqid' => 'ivbunny' . random_string(8),
            'courseid' => $courseid,
            'userid' => (int) $USER->id,
            'contextid' => $coursecontext->id,
            'coursename' => format_string(get_course($courseid)->fullname, true, ['context' => $coursecontext, 'escape' => false]),
            'maxbytes' => $limits['maxbytes'],
            'maxsize' => $limits['maxbytes'] > 0 ? display_size($limits['maxbytes']) : '',
            'maxduration' => $limits['maxduration'],
            'maxdurationtext' => $limits['maxduration'] > 0 ? format_time($limits['maxduration']) : '',
            'library' => bunnystream::library_available(),
            'libraryservice' => bunnystream::source_declared(),
        ];
    }

    /**
     * Render the panel as a row of the activity form and send its strings with the page.
     *
     * @param int $courseid The course.
     * @return string The HTML.
     */
    public static function render(int $courseid): string {
        global $OUTPUT, $PAGE;
        $PAGE->requires->strings_for_js(self::STRINGS, 'mod_interactivevideo');
        return $OUTPUT->render_from_template('mod_interactivevideo/bunny_upload_panel', self::context($courseid));
    }
}
