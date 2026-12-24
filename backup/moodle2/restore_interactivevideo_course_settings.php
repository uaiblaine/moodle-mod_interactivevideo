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

/**
 * Restore step that reads the course-level interactive video settings.
 *
 * @package    mod_interactivevideo
 * @copyright  2025 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_interactivevideo_course_settings extends restore_activity_structure_step {
    /** @var bool Whether the one course-settings row in this restore has been processed. */
    private $settingdone = false;

    /** @var int|null The course whose settings row this restore wrote, null when it wrote none. */
    private $settingscourse = null;

    /** @var array The content types whose defaults this restore has already processed. */
    private $defaultsdone = [];

    /** @var bool|null Whether the restoring user may write the course's settings; null until first asked. */
    private $maywrite = null;

    /**
     * Whether the user running this restore may write the destination course's settings and defaults.
     *
     * The same capability ajax.php (save_defaults) and the settings form ask for, checked for the
     * restore's own user ($this->task->get_userid()), not $USER: an adhoc restore runs as nobody in
     * particular. A site administrator passes without holding the capability by role, so a whole-course
     * restore by an administrator still brings the settings along; so does one by a user who holds
     * `:manage` in the destination course, which a restore into a new course gives the restoring user
     * through the creator role. Anyone else restores the activity alone.
     *
     * @return bool
     */
    private function user_may_write_settings(): bool {
        if ($this->maywrite === null) {
            $this->maywrite = has_capability(
                'mod/interactivevideo:manage',
                \context_course::instance($this->get_courseid()),
                (int) $this->task->get_userid()
            );
        }
        return $this->maywrite;
    }

    /**
     * Structure step to restore one interactivevideo activity
     *
     * @return array
     */
    protected function define_structure() {
        $paths = [];

        // No controller type check: restore_interactivevideo_activity_task adds this step to course restores only.

        // Restore course settings.
        $paths[] = new restore_path_element(
            'interactivevideosetting',
            '/activity/interactivevideo_container/interactivevideosetting'
        );

        $paths[] = new restore_path_element(
            'defaultinfos',
            '/activity/interactivevideo_container/defaultinfos/defaultinfo'
        );

        // Return the paths wrapped into standard activity structure.
        return $this->prepare_activity_structure($paths);
    }

    /**
     * Process a interactivevideo restore
     *
     * @param array $data
     * @return void
     */
    protected function process_interactivevideosetting($data) {
        if (empty($data) || !$this->user_may_write_settings()) {
            return;
        }

        /* An instance property, not a function static: the step object lives for one restore, while a
           static would outlive it and skip the row in every later restore of the same cron process.
           The record_exists() below is the real idempotence guard; this only avoids repeating the work. */
        if ($this->settingdone) {
            return;
        }
        $this->settingdone = true;

        // If the courseid is the same as the current course, we don't need to restore it.
        if ($data['courseid'] == $this->get_courseid()) {
            return;
        }

        if ($this->get_mappingid('interactivevideosetting', $data['courseid'])) {
            // If the courseid is already mapped, we don't need to restore it.
            return;
        }

        // If the current course already has the settings, we don't need to restore it.
        global $DB;
        if ($DB->record_exists('interactivevideo_settings', ['courseid' => $this->get_courseid()])) {
            return;
        }

        $data = (object)$data;
        $oldrowid = $data->id;
        $oldid = $data->courseid;
        $data->courseid = $this->get_courseid();
        $data->timecreated = time();
        $data->timemodified = time();
        // The row's own mapping, which the link decoder joins on; the one below is keyed by course and only a guard.
        $this->set_mapping('interactivevideosettingrow', $oldrowid, $DB->insert_record('interactivevideo_settings', $data));
        $this->settingscourse = (int) $data->courseid;
        // A read of the course before the restore cached that it had no settings; that answer is now wrong.
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        \interactivevideo_util::invalidate_course_settings((int) $data->courseid);
        $this->set_mapping('interactivevideosetting', $oldid, $data->courseid);
    }

    /**
     * Process default infos
     *
     * @param array $data
     * @return void
     */
    protected function process_defaultinfos($data) {
        if (empty($data) || !$this->user_may_write_settings()) {
            return;
        }

        // If the courseid is the same as the current course, we don't need to restore it.
        if ($data['courseid'] == $this->get_courseid()) {
            return;
        }

        // An instance property for the same reason as in process_interactivevideosetting().
        if (in_array($data['type'], $this->defaultsdone)) {
            return;
        }
        $this->defaultsdone[] = $data['type'];

        global $DB;
        // If the current course already has the defaults for this type, we don't need to restore it.
        if (
            $DB->record_exists('interactivevideo_defaults', [
                'courseid' => $this->get_courseid(),
                'type' => $data['type'],
            ])
        ) {
            return;
        }

        $data = (object)$data;
        $oldrowid = $data->id;
        $data->courseid = $this->get_courseid();
        $data->timecreated = time();
        $data->timemodified = time();
        $this->set_mapping('interactivevideodefaultrow', $oldrowid, $DB->insert_record('interactivevideo_defaults', $data));
    }

    /**
     * Bring the files of the settings along, only when this restore wrote the settings they belong to.
     *
     * @return void
     */
    protected function after_execute() {
        if ($this->settingscourse === null) {
            return;
        }
        $oldcontextid = $this->task->get_info()->original_course_contextid;
        $this->add_related_files('mod_interactivevideo', 'endscreentext', null, $oldcontextid);
        $this->add_related_files('mod_interactivevideo', 'posterimage', null, $oldcontextid);
    }

    /**
     * Forget the settings cached before the links in them were decoded.
     *
     * @return void
     */
    protected function after_restore() {
        if ($this->settingscourse !== null) {
            \interactivevideo_util::invalidate_course_settings($this->settingscourse);
        }
    }
}
