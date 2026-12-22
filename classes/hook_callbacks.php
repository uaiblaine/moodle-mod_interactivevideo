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
     * Tell the pages that load a player of the video sources other plugins provide, for player/loader.
     *
     * @param \core\hook\output\before_footer_html_generation $hook
     */
    public static function tell_page_of_video_sources(\core\hook\output\before_footer_html_generation $hook): void {
        $page = $hook->renderer->get_page();
        if (!preg_match('/^mod-(?:interactivevideo|flexbook)-/', (string) $page->pagetype)) {
            return;
        }
        $sources = local\videosource\registry::page_data($page->context);
        if ($sources) {
            $page->requires->data_for_js('mod_interactivevideo_videosources', $sources);
        }
    }
}
