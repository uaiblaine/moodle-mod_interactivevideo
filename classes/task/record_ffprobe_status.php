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

namespace mod_interactivevideo\task;

use mod_interactivevideo\local\video\ffprobe_status;

/**
 * Has the node that runs cron record whether it has ffprobe ({@see ffprobe_status}), once an hour.
 *
 * The degraded mode decides from what the nodes of the site have reported, and a node reports only when it asks. A
 * cron node that has the binary but runs no measuring task for a day would leave the record empty, and a node without
 * it could then accept an upload unmeasured. This keeps every node that runs cron on the record. Nothing else: a
 * fresh entry makes it a cache read, and a stale one runs "ffprobe -version" once, under the record's lock.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class record_ffprobe_status extends \core\task\scheduled_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_record_ffprobe_status', 'mod_interactivevideo');
    }

    /**
     * Record this node's answer.
     *
     * @return void
     */
    public function execute() {
        ffprobe_status::get();
    }
}
