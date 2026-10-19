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
 * Deletes the report exports past their retention.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\task;

use mod_interactivevideo\local\report_export;

/**
 * Delete the report exports older than their retention.
 *
 * An export holds every learner's row of a report, and a learner's own privacy erasure cannot reach
 * a file owned by the teacher who asked for it. The short retention is what bounds that, so the
 * files are removed here rather than left for a teacher to delete.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_report_exports extends \core\task\scheduled_task {
    /**
     * The name shown in the scheduled tasks list.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_cleanup_report_exports', 'mod_interactivevideo');
    }

    /**
     * Delete the expired exports.
     *
     * @return void
     */
    public function execute() {
        mtrace('Report exports deleted: ' . report_export::delete_expired());
    }
}
