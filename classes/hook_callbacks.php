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
     * Tell the pages that load a video player about the video sources other plugins provide.
     *
     * This activity's pages and mod_flexbook's, whose content type plays videos through this plugin's loader. A page
     * with no source to hear of is left as it was.
     *
     * @param \core\hook\output\before_footer_html_generation $hook The hook.
     * @return void
     */
    public static function video_sources_for_page(\core\hook\output\before_footer_html_generation $hook): void {
        $page = $hook->renderer->get_page();
        if (!preg_match('/^mod-(?:interactivevideo|flexbook)-/', (string) $page->pagetype)) {
            return;
        }

        $data = \mod_interactivevideo\local\videosource\registry::page_data($page->context);
        if ($data) {
            $page->requires->data_for_js('mod_interactivevideo_videosources', $data);
        }
    }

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
     * The rows are deleted, not anonymised; the measurements, which hold no user, stay
     * (docs/video-upload-pipeline.md, 3.4). Core's delete_user() calls no privacy provider, so without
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
     * They are recorded on the course context, and the privacy context lists join {context}, so once the
     * course is gone no data request can reach them. Every context at or below the course's, by path, is
     * covered.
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

    /**
     * Take a deleted account off the scheduled reconciler's retry list, in every activity.
     *
     * Core's delete_user() calls no privacy provider, and the entry names the learner.
     *
     * @param \core_user\hook\before_user_deleted $hook The hook carrying the user being deleted.
     * @return void
     */
    public static function delete_reconcile_retries(\core_user\hook\before_user_deleted $hook): void {
        local\reconciler_state::forget_user((int) $hook->user->id);
    }

    /**
     * Take the learners of a course that is about to be deleted off the scheduled reconciler's retry list.
     *
     * Deleting each activity does the same later; this runs when the deletion is asked for, so an asynchronous
     * deletion, which reaches the activities in a later cron run, leaves no entry for the reconciler meanwhile.
     *
     * @param \core_course\hook\before_course_deleted $hook The hook carrying the course being deleted.
     * @return void
     */
    public static function delete_course_reconcile_retries(\core_course\hook\before_course_deleted $hook): void {
        global $DB;
        local\reconciler_state::forget_learners(
            $DB->get_fieldset('interactivevideo', 'id', ['course' => $hook->course->id])
        );
    }

    /**
     * Remove the activity's configuration of a course that is about to be deleted: its settings, their cached copy and
     * its interaction defaults.
     *
     * They are keyed by the course alone, so the deletion of the course's activities never reaches them. The
     * course-context files the settings page saves go with the course context, which core deletes.
     *
     * @param \core_course\hook\before_course_deleted $hook The hook carrying the course being deleted.
     * @return void
     */
    public static function delete_course_configuration(\core_course\hook\before_course_deleted $hook): void {
        local\course_configuration::delete((int) $hook->course->id);
    }
}
