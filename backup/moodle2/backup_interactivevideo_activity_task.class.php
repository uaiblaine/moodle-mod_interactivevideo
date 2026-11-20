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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/interactivevideo/backup/moodle2/backup_interactivevideo_stepslib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/backup/moodle2/backup_interactivevideo_course_settings.php');
/**
 * Provides the steps to perform one complete backup of the Interactivevideo instance
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_interactivevideo_activity_task extends backup_activity_task {
    /**
     * No specific settings for this activity
     */
    protected function define_my_settings() {
    }

    /**
     * Defines a backup step to store the instance data in the interactivevideo.xml file
     */
    protected function define_my_steps() {
        // Every activity gets its own structure step, before any of the guards below.
        $this->add_step(new backup_interactivevideo_activity_structure_step('interactivevideo_structure', 'interactivevideo.xml'));

        // The course settings belong to the course, not to an activity, so only a course backup
        // carries them. The plan holds the controller type in memory; no backup_controllers query.
        if ($this->plan->get_type() !== backup::TYPE_1COURSE) {
            return;
        }

        /* A task deselected in the backup form still defines its steps (base_plan::execute() builds
           every task; backup_activity_task::execute() skips the deselected one), so without this it
           would claim the slot below and the course settings would be missing from a backup that
           contains other interactive videos. The setting already holds the user's choice here,
           because steps are defined inside base_plan::execute(), not when the plan is loaded. */
        if (!$this->get_setting_value('included')) {
            return;
        }

        /* One settings file per backup, however many interactive videos the course has. Keyed by
           backup id because a function static outlives the controller: cron runs many adhoc backups
           in one PHP process. Core uses the same idiom in restore_step::apply_date_offset(). */
        static $emitted = [];

        $backupid = $this->get_backupid();
        if (!empty($emitted[$backupid])) {
            return;
        }

        $this->add_step(new backup_interactivevideo_course_settings(
            'interactivevideosettings_structure',
            'interactivevideo_settings.xml'
        ));
        $emitted[$backupid] = true;
    }

    /**
     * Encodes URLs to the index.php and view.php scripts
     *
     * @param string $content some HTML text that eventually contains URLs to the activity instance scripts
     * @return string the content with the URLs encoded
     */
    public static function encode_content_links($content) {
        global $CFG;

        $base = preg_quote($CFG->wwwroot, "/");

        // Link to the list of interactivevideos.
        $search = "/(" . $base . "\/mod\/interactivevideo\/index.php\?id\=)([0-9]+)/";
        $content = preg_replace($search, '$@INTERACTIVEVIDEOINDEX*$2@$', $content);

        // Link to interactivevideo view by moduleid.
        $search = "/(" . $base . "\/mod\/interactivevideo\/view.php\?id\=)([0-9]+)/";
        $content = preg_replace($search, '$@INTERACTIVEVIDEOVIEWBYID*$2@$', $content);

        // Link to interactivevideo view by cmid.
        $search = "/(" . $base . "\/mod\/interactivevideo\/view.php\?i\=)([0-9]+)/";
        $content = preg_replace($search, '$@INTERACTIVEVIDEOVIEWCMID*$2@$', $content);

        return $content;
    }
}
