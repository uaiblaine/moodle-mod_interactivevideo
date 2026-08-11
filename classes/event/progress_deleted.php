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
 * Fired when a learner's progress in an interactive video is deleted.
 *
 * Covers both granularities: an itemid in other means one interaction's completion was cleared,
 * and its absence means the whole record went. relateduserid is always the learner whose data it
 * was, which is the question an audit actually asks.
 *
 * The level is teaching even though learners may clear their own progress, because the reason to
 * log it is report management; a self-deletion is visible as relateduserid matching userid.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class progress_deleted extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'interactivevideo_completion';
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Return localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_progress_deleted', 'mod_interactivevideo');
    }

    /**
     * Returns a description of what happened.
     *
     * @return string
     */
    public function get_description() {
        $scope = empty($this->other['itemid'])
            ? "the whole progress record with id '$this->objectid'"
            : "the completion of the interaction with id '" . $this->other['itemid']
                . "' from the progress record with id '$this->objectid'";

        return "The user with id '$this->userid' deleted $scope for the user with id '$this->relateduserid' "
            . "in the interactive video with course module id '$this->contextinstanceid'.";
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
        return ['itemid' => \core\event\base::NOT_MAPPED];
    }
}
