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

        /* The controller type is deliberately not re-checked here. This step is only ever added by
           restore_interactivevideo_activity_task, which has already answered that question, so the
           query this method used to run was one per restore for an answer it was handed. */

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

        /* An instance property, not a function static. The step object is built per restore, so the
           scope the dedup wants is exactly this object's lifetime; as a static it outlived the
           controller and suppressed the insert for every later restore in the same cron process. The
           real idempotence guard is the record_exists() below — this only avoids repeating the work. */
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
        $oldid = $data->courseid;
        $data->courseid = $this->get_courseid();
        $data->timecreated = time();
        $data->timemodified = time();
        $DB->insert_record('interactivevideo_settings', $data);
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

        /* An instance property for the same reason as above. As a static the list accumulated across
           restores in one cron process, so the second course copy skipped every content type the
           first one had already seen. */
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
        $data->courseid = $this->get_courseid();
        $data->timecreated = time();
        $data->timemodified = time();
        $DB->insert_record('interactivevideo_defaults', $data);
    }
}
