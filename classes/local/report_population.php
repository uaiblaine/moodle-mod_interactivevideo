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
 * The size of the population the report loads, and the limit it is held to.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * The report's population: the learners one report request would load, and the limit it is held to.
 *
 * The report table loads every learner of its population in one request, so a population above the
 * reportmaxlearners setting is refused before any row is built rather than allowed to exhaust the
 * web worker's memory. The population is the one {@see \interactivevideo_util::get_report_data_by_group()}
 * selects: the users holding a gradebook role in the course context, narrowed to a group's members
 * when a group is named. Keep the two in step.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_population {
    /** @var int The limit while the reportmaxlearners setting has never been saved. */
    const DEFAULT_MAX_LEARNERS = 10000;

    /**
     * The largest population the report table may load, 0 for no limit.
     *
     * @return int
     */
    public static function max_learners(): int {
        $value = get_config('mod_interactivevideo', 'reportmaxlearners');
        if ($value === false || trim((string) $value) === '') {
            return self::DEFAULT_MAX_LEARNERS;
        }
        return max(0, (int) $value);
    }

    /**
     * The largest population whose client-side table sorts its interaction columns, 0 for no limit.
     *
     * The one place that limit is read. Sorting an interaction column parses every row's completion
     * details in the browser, and the owner's bound is an answer within two seconds; for now it is the
     * report's own limit, so every client-side table sorts them.
     *
     * @return int
     */
    public static function interaction_sort_max(): int {
        return self::max_learners();
    }

    /**
     * Whether the client-side table of a course or group sorts its interaction columns.
     *
     * @param int $courseid The course of the activity.
     * @param int $groupid A group to narrow to, 0 for all participants.
     * @return bool
     */
    public static function interaction_sort_allowed(int $courseid, int $groupid): bool {
        $max = self::interaction_sort_max();
        return $max === 0 || self::count($courseid, $groupid) <= $max;
    }

    /**
     * Count the learners of the report's population.
     *
     * Reads role_assignments alone, without the user table: core deletes a user's role assignments
     * when it deletes the user, and get_report_data_by_group() does not filter deleted users either.
     *
     * @param int $courseid The course of the activity.
     * @param int $groupid A group to narrow to, 0 for all participants.
     * @return int
     */
    public static function count(int $courseid, int $groupid): int {
        global $DB;

        $roles = get_config('core', 'gradebookroles');
        if (empty($roles)) {
            return 0;
        }
        $roleids = array_map('intval', explode(',', $roles));
        [$insql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'popr');
        $params['popctx'] = \context_course::instance($courseid)->id;

        $join = '';
        if ($groupid) {
            $join = 'JOIN {groups_members} gm ON gm.userid = ra.userid AND gm.groupid = :popgroup';
            $params['popgroup'] = $groupid;
        }
        $sql = "SELECT COUNT(DISTINCT ra.userid)
                  FROM {role_assignments} ra
                  $join
                 WHERE ra.contextid = :popctx
                   AND ra.roleid $insql";
        return (int) $DB->count_records_sql($sql, $params);
    }

    /**
     * Whether a population of this size is above the limit.
     *
     * @param int $count The number of learners.
     * @return bool
     */
    public static function exceeds(int $count): bool {
        $max = self::max_learners();
        return $max > 0 && $count > $max;
    }

    /**
     * Whether the population of a course or group is above the limit.
     *
     * Without a limit nothing is counted, so a site that sets 0 pays no query for the guard.
     *
     * @param int $courseid The course of the activity.
     * @param int $groupid A group to narrow to, 0 for all participants.
     * @return bool
     */
    public static function too_large(int $courseid, int $groupid): bool {
        if (self::max_learners() === 0) {
            return false;
        }
        return self::exceeds(self::count($courseid, $groupid));
    }

    /**
     * Refuse a report request whose population is above the limit.
     *
     * @param int $courseid The course of the activity.
     * @param int $groupid A group to narrow to, 0 for all participants.
     * @return void
     * @throws \moodle_exception reporttoolarge, whose message names the limit.
     */
    public static function require_within_limit(int $courseid, int $groupid): void {
        if (self::too_large($courseid, $groupid)) {
            throw new \moodle_exception('reporttoolarge', 'mod_interactivevideo', '', self::max_learners());
        }
    }

    /**
     * Refuse a list of user ids longer than the limit.
     *
     * The list is refused, not truncated: a content type handed part of its population would report
     * on it without any sign that learners were missing.
     *
     * @param int $count The number of ids in the request.
     * @return void
     * @throws \moodle_exception reporttoolarge, whose message names the limit.
     */
    public static function require_ids_within_limit(int $count): void {
        if (self::exceeds($count)) {
            throw new \moodle_exception('reporttoolarge', 'mod_interactivevideo', '', self::max_learners());
        }
    }

    /**
     * The group the report shows instead of all participants when they are too many.
     *
     * The first of the groups the viewer may choose in the activity's menu, which is what core's
     * menu lists once "All participants" is hidden. Without group mode there is no menu to choose
     * from, so 0 comes back and the report offers only the export.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @return int A group id, or 0 when there is none to choose.
     */
    public static function first_allowed_group($cm): int {
        if (groups_get_activity_groupmode($cm) == NOGROUPS) {
            return 0;
        }
        $allowed = groups_get_activity_allowed_groups($cm);
        return $allowed ? (int) array_key_first($allowed) : 0;
    }
}
