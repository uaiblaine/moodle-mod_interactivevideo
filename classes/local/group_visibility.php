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
 * Whether the caller may see a user under the activity's separate groups.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * Whether the caller may see a user under the activity's separate groups.
 *
 * Autoloaded rather than kept in locallib.php so the log file gate in lib.php can ask it without loading
 * that file; {@see \interactivevideo_util::require_user_in_visible_group()} is the throwing form.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_visibility {
    /**
     * Whether the current user may reach a user's data in an activity, as far as groups decide.
     *
     * The rule is core's ({@see groups_user_groups_visible()}): under separate groups a caller without
     * moodle/site:accessallgroups sees only the members of the groups they share in the activity's
     * grouping, so a learner in no group is seen by nobody short of that capability. Visible groups and
     * no groups restrict nothing. The caller's own data is never restricted, nor the guest account's:
     * preview acts as the guest and keeps its progress in the session, so it is nobody's learner data.
     * Whether the caller may act on another user at all is a capability, which this does not check.
     *
     * @param \context_module $context The activity's module context.
     * @param int $userid The user whose data is being reached.
     * @return bool
     */
    public static function user_visible(\context_module $context, int $userid): bool {
        global $USER;
        if ($userid === (int) $USER->id || isguestuser($userid)) {
            return true;
        }
        if (has_capability('moodle/site:accessallgroups', $context)) {
            return true;
        }
        [$course, $cm] = get_course_and_cm_from_cmid($context->instanceid);
        return groups_user_groups_visible($course, $userid, $cm);
    }
}
