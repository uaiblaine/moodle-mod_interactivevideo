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
        // carries them. Read from the plan rather than re-queried from backup_controllers: it is the
        // same value, in memory, and the query ran once per activity in the course.
        if ($this->plan->get_type() !== backup::TYPE_1COURSE) {
            return;
        }

        /* An activity deselected in the backup form still has its plan built — base_plan::execute()
           calls build() then execute() on every task it holds, and backup_activity_task::execute()
           is what skips a deselected one — so without this it would claim the slot below and the
           course settings would be dropped from a backup that does contain other interactive videos.
           That failure needs one operation, not two.

           The setting is readable here because a task's steps are defined at execute time, not when
           the controller is constructed: load_plan() only builds the plan, which adds the tasks
           (backup_plan_builder does nothing but add_task), and each task builds itself inside
           base_plan::execute(), by which point the user has chosen. */
        if (!$this->get_setting_value('included')) {
            return;
        }

        /* The settings step hangs off a per-activity task, so a course with two interactive videos
           would otherwise write interactivevideo_settings.xml twice; the flag is what stops that, and
           it is wanted. What was wrong is that a plain function static outlives the controller: cron
           runs many adhoc backup tasks in one unforked PHP process, so the first course carried its
           settings and every course after it in that process silently did not. Keyed by the backup,
           which is core's own idiom for the same problem (restore_step::apply_date_offset). */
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
