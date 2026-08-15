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
 * Fired when an interaction is created in an interactive video.
 *
 * Raised by the import and paste flows, which also copy the source interaction's files into the
 * destination context, so the log records where the content came from as well as what was made.
 * Those two pass sourceitemid and sourceinstanceid; a plain creation, such as the skip segment
 * endpoint adding a segment from the timeline, has no source and omits both.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class interaction_created extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'interactivevideo_items';
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Return localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_interaction_created', 'mod_interactivevideo');
    }

    /**
     * Returns a description of what happened.
     *
     * @return string
     */
    public function get_description() {
        if (!isset($this->other['sourceitemid'])) {
            return "The user with id '$this->userid' created the interaction with id '$this->objectid' in the "
                . "interactive video with course module id '$this->contextinstanceid'.";
        }
        return "The user with id '$this->userid' copied the interaction with id '" . $this->other['sourceitemid']
            . "' from the interactive video instance with id '" . $this->other['sourceinstanceid']
            . "', creating the interaction with id '$this->objectid' in the interactive video with course module id "
            . "'$this->contextinstanceid'.";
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
     * The two source values are optional as a pair, not individually: an event carrying one of them
     * describes a copy whose origin is half recorded, which is worse than one that does not claim to
     * be a copy at all.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (isset($this->other['sourceitemid']) !== isset($this->other['sourceinstanceid'])) {
            throw new \coding_exception('The \'sourceitemid\' and \'sourceinstanceid\' values must be set together.');
        }
    }

    /**
     * Map the object id for backup and restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'interactivevideo_items', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Map the other values for backup and restore.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return [
            'sourceitemid' => \core\event\base::NOT_MAPPED,
            'sourceinstanceid' => \core\event\base::NOT_MAPPED,
        ];
    }
}
