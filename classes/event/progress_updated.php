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

namespace mod_interactivevideo\event;

/**
 * Fired when a learner's progress on one interaction has been committed: completed, un-marked or scored.
 *
 * Triggered once per save, after the completion row is written and its lock released, so an observer reads
 * the committed row. The cron reconciler's bulk repairs do not trigger it; progress_deleted and xp_overridden
 * cover deletions and a teacher's override.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class progress_updated extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'interactivevideo_completion';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /**
     * Return localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_progress_updated', 'mod_interactivevideo');
    }

    /**
     * Returns a description of what happened.
     *
     * @return string
     */
    public function get_description() {
        return "The progress of the user with id '$this->relateduserid' on the interaction with id '"
            . $this->other['itemid'] . "' was updated, leaving " . $this->other['xp'] . " XP in the interactive video "
            . "with course module id '$this->contextinstanceid'.";
    }

    /**
     * Get URL related to the action.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/interactivevideo/view.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Custom validation.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        foreach (['itemid', 'xp'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception('The \'' . $key . '\' value must be set in other.');
            }
        }
    }

    /**
     * Map the object id for backup and restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'interactivevideo_completion', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Map the other values for backup and restore.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return [
            'itemid' => \core\event\base::NOT_MAPPED,
            'xp' => \core\event\base::NOT_MAPPED,
        ];
    }
}
