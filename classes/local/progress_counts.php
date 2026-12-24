<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo\local;

/**
 * How many learners have progress in an activity, as far as the viewer may know.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress_counts {
    /**
     * The groups the current user may count in an activity, or null when they may count everyone.
     *
     * Under separate groups a viewer without moodle/site:accessallgroups sees only the learners of the
     * groups they may use in the activity, as the report does ({@see \interactivevideo_util::resolve_report_group()}),
     * and a viewer in no group sees nobody. Visible groups and no groups restrict nothing.
     *
     * @param \cm_info $cm The activity.
     * @return int[]|null Group ids, possibly none; null for no restriction.
     */
    public static function viewer_groups(\cm_info $cm): ?array {
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
            || has_capability('moodle/site:accessallgroups', $cm->context)
        ) {
            return null;
        }
        return array_map('intval', array_keys(groups_get_activity_allowed_groups($cm)));
    }

    /**
     * The number of progress rows of each activity, of learners the current user may see.
     *
     * One grouped query for the activities open to the viewer whole, and one more for each activity their groups narrow.
     *
     * @param \cm_info[] $cms Interactive video activities.
     * @return int[] Instance id => count. An activity nobody started is absent.
     */
    public static function started(array $cms): array {
        global $DB;
        $whole = [];
        $counts = [];
        foreach ($cms as $cm) {
            $groupids = self::viewer_groups($cm);
            if ($groupids === null) {
                $whole[] = (int) $cm->instance;
                continue;
            }
            if (!$groupids) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED);
            $counts[(int) $cm->instance] = $DB->count_records_select(
                'interactivevideo_completion',
                "cmid = :cmid AND userid IN (SELECT userid FROM {groups_members} WHERE groupid $insql)",
                $params + ['cmid' => $cm->instance]
            );
        }
        if ($whole) {
            [$insql, $params] = $DB->get_in_or_equal($whole);
            $counts += array_map('intval', $DB->get_records_sql_menu(
                "SELECT cmid, COUNT(id) FROM {interactivevideo_completion} WHERE cmid $insql GROUP BY cmid",
                $params
            ));
        }
        return $counts;
    }
}
