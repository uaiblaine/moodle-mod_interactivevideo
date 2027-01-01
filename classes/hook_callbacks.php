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
}
