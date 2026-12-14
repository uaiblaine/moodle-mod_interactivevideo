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

use mod_interactivevideo\local\watch\recorder;

/**
 * Deletes the viewing sessions whose last beat is older than the watch retention setting.
 *
 * The summaries completion reads are kept: they go with the activity, the user, a course reset or the privacy API.
 * One statement whether or not anything expired, so a run is idempotent and any node may make it; core runs a
 * scheduled task under its own lock, so two nodes never run it together.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_watch_sessions extends \core\task\scheduled_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_cleanup_watch_sessions', 'mod_interactivevideo');
    }

    /**
     * Delete the expired sessions.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $DB->delete_records_select(
            recorder::SESSIONS,
            'timelastbeat < :cutoff',
            ['cutoff' => recorder::now() - recorder::retention_days() * DAYSECS]
        );
    }
}
