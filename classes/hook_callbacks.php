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

namespace mod_interactivevideo;

/**
 * Class hook_callbacks
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /**
     * Load AMD for Interactive Video admin settings pages.
     *
     * Must not run from settings.php because that file is included while the admin tree is building.
     *
     * @param \core\hook\output\before_http_headers|null $hook Unused; present for hook registration.
     */
    public static function init_plugin_admin_settings(?\core\hook\output\before_http_headers $hook = null): void {
        global $PAGE;

        $allowedpagetypes = [
            'admin-setting-modivfolder',
            'admin-setting-modsettinginteractivevideo',
            'admin-setting-upgradesettings',
        ];
        if (!in_array($PAGE->pagetype, $allowedpagetypes, true)) {
            return;
        }

        $PAGE->requires->js_call_amd('mod_interactivevideo/settings', 'init');
    }

    /**
     * Mark Bootstrap 4 sites with the body class that gates the visually-hidden polyfill.
     *
     * Runs on every page because the activity cards render on course pages; the work is one
     * branch comparison. before_http_headers is dispatched before the header sets the page to
     * STATE_PRINTING_HEADER, the last point at which a body class can be added.
     *
     * @param \core\hook\output\before_http_headers $hook The hook carrying the page's renderer.
     * @return void
     */
    public static function mark_bootstrap_version(\core\hook\output\before_http_headers $hook): void {
        local\bootstrap::mark_page($hook->renderer->get_page());
    }

    /**
     * Add messaging widgets after the main region content.
     *
     * @param \core\hook\output\after_standard_main_region_html_generation $hook
     */
    public static function launch_player_modal(\core\hook\output\after_standard_main_region_html_generation $hook): void {
        global $PAGE, $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        if (!interactivevideo_page_has_instances()) {
            return;
        }

        $hook->add_html('<div id="iv-m-version" data-value="' . $CFG->branch . '"></div>');

        $PAGE->requires->js_call_amd('mod_interactivevideo/launch', 'init');
    }

    /**
     * Delete a user's uploaded-video acknowledgements when the account is deleted.
     *
     * The owner's decision (docs/video-upload-pipeline.md, 3.4): the rows go, they are not anonymised, and
     * the measurements, which hold no user, stay. Core's delete_user() calls no privacy provider, so without
     * this the rows would outlive the account until a data request reached them.
     *
     * @param \core_user\hook\before_user_deleted $hook The hook carrying the user being deleted.
     * @return void
     */
    public static function delete_video_acknowledgements(\core_user\hook\before_user_deleted $hook): void {
        global $DB;
        $DB->delete_records('interactivevideo_videoack', ['userid' => $hook->user->id]);
    }

    /**
     * Delete the video acknowledgements recorded under a course that is about to be deleted.
     *
     * Those uploaded before an activity existed sit on the course context, and the privacy context lists
     * join {context}, so once the course is gone no data request can reach them. Every context at or
     * below the course's, by path, is covered; module contexts are also cleaned by the activity's own deletion.
     *
     * @param \core_course\hook\before_course_deleted $hook The hook carrying the course being deleted.
     * @return void
     */
    public static function delete_course_video_acknowledgements(\core_course\hook\before_course_deleted $hook): void {
        global $DB;
        $context = \context_course::instance($hook->course->id, IGNORE_MISSING);
        if (!$context) {
            return;
        }
        $like = $DB->sql_like('path', ':path');
        $DB->delete_records_select(
            'interactivevideo_videoack',
            "contextid IN (SELECT id FROM {context} WHERE id = :contextid OR $like)",
            ['contextid' => $context->id, 'path' => $DB->sql_like_escape($context->path . '/') . '%']
        );
    }

    /**
     * Delete a user's video upload sessions and their part files when the account is deleted.
     *
     * The same reason as the acknowledgements: core's delete_user() calls no privacy provider. The draft file
     * of a ready upload is in the user's own context, which core deletes with the account.
     *
     * @param \core_user\hook\before_user_deleted $hook The hook carrying the user being deleted.
     * @return void
     */
    public static function delete_video_uploads(\core_user\hook\before_user_deleted $hook): void {
        local\video\upload_session::delete_sessions('userid = :userid', ['userid' => $hook->user->id]);
    }

    /**
     * Delete the video upload sessions started in a course that is about to be deleted, with their part files.
     *
     * Sessions are recorded on the course context, which the privacy context lists join, so once the course is
     * gone no data request could reach them, and the part files would stay on the shared disk until the cleanup
     * task swept them.
     *
     * @param \core_course\hook\before_course_deleted $hook The hook carrying the course being deleted.
     * @return void
     */
    public static function delete_course_video_uploads(\core_course\hook\before_course_deleted $hook): void {
        local\video\upload_session::delete_sessions('courseid = :courseid', ['courseid' => $hook->course->id]);
    }
}
