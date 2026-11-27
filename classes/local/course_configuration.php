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

namespace mod_interactivevideo\local;

/**
 * The activity's configuration of one course, which has no course module and so no activity deletion reaches.
 *
 * Three stores, all keyed by the course id alone: the settings row the course settings page saves
 * (interactivevideo_settings), its copy in the shared interactivevideo_settings application cache, and the
 * interaction defaults (interactivevideo_defaults). The course-context files the settings page saves
 * (posterimage and endscreentext, item 0) are not here: core deletes every file of a context with it.
 *
 * {@see self::delete()} is the one place a course's whole configuration is removed;
 * {@see \interactivevideo_util::delete_default()} removes one interaction type's row on the teacher's request.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_configuration {
    /**
     * Remove a course's settings row, its cached copy and its interaction defaults.
     *
     * The cache entry goes after the rows, so a concurrent read cannot put back a row that is about to go. The cache
     * has no TTL and lives in the shared store, so an entry left behind would stay there for good.
     *
     * @param int $courseid The course.
     * @return void
     */
    public static function delete(int $courseid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $DB->delete_records('interactivevideo_settings', ['courseid' => $courseid]);
        $DB->delete_records('interactivevideo_defaults', ['courseid' => $courseid]);
        \interactivevideo_util::invalidate_course_settings($courseid);
    }
}
