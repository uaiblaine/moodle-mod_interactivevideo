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

namespace mod_interactivevideo\courseformat;

use core\output\action_link;
use core\output\local\properties\text_align;
use core_courseformat\local\overview\overviewitem;
use core\url;
use mod_interactivevideo\local\coursestaff;

/**
 * Interactive Video overview integration (for Moodle 5.1+)
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview extends \core_courseformat\activityoverviewbase {
    /** @var array The interactive video items. */
    private array $ivitems;

    /** @var int The total number of students the viewer may count. */
    private int $allstudents;

    /** @var int[]|null The groups the counts are narrowed to, null for the whole activity. */
    private ?array $groupids;

    /**
     * Constructor.
     *
     * @param \cm_info $cm the course module instance.
     * @param \core\output\renderer_helper $rendererhelper the renderer helper.
     */
    public function __construct(
        \cm_info $cm,
        \core\output\renderer_helper $rendererhelper
    ) {
        global $CFG;
        // The interactivevideo_util class lives in locallib.php and is not autoloaded. This
        // overview integration is instantiated by core's activity overview report, which never
        // passes through view.php or another entry point that already require_once()s it.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        parent::__construct($cm);

        $this->groupids = $this->narrowed_groups();
        if ($this->groupids === null) {
            $this->allstudents = count_enrolled_users($cm->context);
        } else {
            // An empty list to count_enrolled_users() means every group, so a viewer in no group is answered here.
            $this->allstudents = $this->groupids ? count_enrolled_users($cm->context, '', $this->groupids) : 0;
        }

        // The same reachable items grading and completion use: enabled types matched exactly, an unusable
        // window (end of 0, or not after the start) meaning untrimmed, and skipped segments left out.
        // The window comes from the cm's custom data (written by lib.php from the instance row), so the
        // helper does not read the instance from the primary once per activity on the overview page.
        $customdata = $cm->get_custom_data();
        [$starttime, $endtime] = array_pad(explode('-', (string) ($customdata['startendtime'] ?? '')), 2, '0');
        $this->ivitems = \interactivevideo_util::get_reachable_gradable_items(
            $cm->instance,
            $cm->context->id,
            (object) ['starttime' => $starttime, 'endtime' => $endtime]
        );
    }

    /**
     * The groups a viewer holding viewreport may count, or null when they may count everyone.
     *
     * Under separate groups a viewer without moodle/site:accessallgroups sees only the learners of the
     * groups they may use in the activity, as the report does ({@see \interactivevideo_util::resolve_report_group()}),
     * and a viewer in no group sees nobody. Visible groups and no groups restrict nothing.
     *
     * @return int[]|null Group ids, possibly none; null for no restriction.
     */
    private function narrowed_groups(): ?array {
        if (
            groups_get_activity_groupmode($this->cm) != SEPARATEGROUPS
            || has_capability('moodle/site:accessallgroups', $this->cm->context)
        ) {
            return null;
        }
        return array_map('intval', array_keys(groups_get_activity_allowed_groups($this->cm)));
    }

    /**
     * Count the distinct enrolled users with a completion row whose given time column is set.
     *
     * The population is the one the denominator counts, {@see count_enrolled_users()} with the same
     * group list and every enrolment state: users enrolled in the course (everyone, on the site course),
     * not deleted, and under separate groups members of the viewer's groups. It is not the report's
     * gradebook-role population, and a leftover row of a user no longer enrolled is not counted.
     *
     * @param string $column One of timecreated, timecompleted or timeended.
     * @return int
     */
    private function count_learners(string $column): int {
        global $DB;

        if ($this->groupids === null) {
            [$enrolledsql, $params] = get_enrolled_sql($this->cm->context);
        } else if (!$this->groupids) {
            return 0;
        } else {
            [$enrolledsql, $params] = get_enrolled_sql($this->cm->context, '', $this->groupids);
        }
        $params['cmid'] = $this->cm->instance;
        $sql = "SELECT COUNT(DISTINCT c.userid) FROM {interactivevideo_completion} c
                WHERE c.cmid = :cmid AND c.$column > 0 AND c.userid IN ($enrolledsql)";
        return (int) $DB->count_records_sql($sql, $params);
    }

    #[\Override]
    public function get_actions_overview(): ?overviewitem {
        if (!coursestaff::is_staff($this->cm->context, 'mod/interactivevideo:viewreport')) {
            return null;
        }

        $viewresults = get_string('fullreport', 'mod_interactivevideo');
        $reporturl = new url('/mod/interactivevideo/report.php', ['id' => $this->cm->id]);
        $content = new action_link(
            $reporturl,
            $viewresults,
            null,
            ['class' => 'btn btn-outline-secondary'],
        );

        return new overviewitem(
            get_string('actions'),
            '',
            $content,
            text_align::CENTER,
        );
    }

    #[\Override]
    public function get_extra_overview_items(): array {
        return [
            'interactions' => $this->get_extra_interactions(),
            'userxp' => $this->get_extra_user_xp(),
            'usercompletion' => $this->get_extra_user_completion(),
            'studentstarted' => $this->get_extra_students_started(),
            'studentcompleted' => $this->get_extra_students_completed(),
            'studentended' => $this->get_extra_students_ended(),
        ];
    }

    /**
     * Get the number of interactions for the given module instance.
     *
     * @return overviewitem|null An overview item or null if the user lacks the required capability.
     */
    private function get_extra_interactions(): ?overviewitem {
        if (coursestaff::is_staff($this->cm->context, 'mod/interactivevideo:viewreport')) {
            return null;
        }

        return new overviewitem(
            get_string('interactions', 'mod_interactivevideo'),
            count($this->ivitems),
            count($this->ivitems),
        );
    }

    /**
     * Get the number of students who started the activity.
     *
     * @return overviewitem|null An overview item or null if the user lacks the required capability.
     */
    private function get_extra_user_xp(): ?overviewitem {
        if (coursestaff::is_staff($this->cm->context, 'mod/interactivevideo:viewreport')) {
            return null;
        }

        global $DB, $USER;
        $xp = $DB->get_field_sql("SELECT c.xp FROM {interactivevideo_completion} c
                WHERE c.cmid = :cmid AND c.userid = :userid", ['cmid' => $this->cm->instance, 'userid' => $USER->id]);

        if (empty($xp)) {
            return new overviewitem(
                get_string('xp', 'mod_interactivevideo'),
                '-',
                '-'
            );
        }

        return new overviewitem(
            get_string('xp', 'mod_interactivevideo'),
            $xp,
            $xp,
        );
    }

    /**
     * Get the number of students who completed the activity.
     *
     * @return overviewitem|null An overview item or null if the user lacks the required capability.
     */
    private function get_extra_user_completion(): ?overviewitem {
        if (coursestaff::is_staff($this->cm->context, 'mod/interactivevideo:viewreport')) {
            return null;
        }

        global $DB, $USER;
        $completion = $DB->get_field_sql("SELECT c.completionpercentage FROM {interactivevideo_completion} c
                WHERE c.cmid = :cmid AND c.userid = :userid", ['cmid' => $this->cm->instance, 'userid' => $USER->id]);

        if (empty($completion)) {
            return new overviewitem(
                get_string('completionpercentage', 'mod_interactivevideo'),
                '-',
                '-'
            );
        }

        return new overviewitem(
            get_string('completionpercentage', 'mod_interactivevideo'),
            $completion,
            $completion,
        );
    }

    /**
     * Get the students started overview item.
     *
     * @return overviewitem|null An overview item or null if the user lacks the required capability.
     */
    private function get_extra_students_started(): ?overviewitem {
        if (!coursestaff::is_staff($this->cm->context, 'mod/interactivevideo:viewreport')) {
            return null;
        }

        $started = $this->count_learners('timecreated');

        return new overviewitem(
            get_string('studentsstarted', 'mod_interactivevideo'),
            $started,
            $started . " / " . $this->allstudents,
        );
    }

    /**
     * Get the number of students who completed the activity.
     *
     * @return overviewitem|null An overview item or null if the user lacks the required capability.
     */
    private function get_extra_students_completed(): ?overviewitem {
        if (!coursestaff::is_staff($this->cm->context, 'mod/interactivevideo:viewreport')) {
            return null;
        }

        if (count($this->ivitems) == 0) {
            return new overviewitem(
                get_string('studentscompleted', 'mod_interactivevideo'),
                '-',
                '-'
            );
        }

        $completed = $this->count_learners('timecompleted');

        return new overviewitem(
            get_string('studentscompleted', 'mod_interactivevideo'),
            $completed,
            $completed . " / " . $this->allstudents,
        );
    }

    /**
     * Get the number of students who completed the activity.
     *
     * @return overviewitem|null An overview item or null if the user lacks the required capability.
     */
    private function get_extra_students_ended(): ?overviewitem {
        if (!coursestaff::is_staff($this->cm->context, 'mod/interactivevideo:viewreport')) {
            return null;
        }

        $ended = $this->count_learners('timeended');

        return new overviewitem(
            get_string('studentsended', 'mod_interactivevideo'),
            $ended,
            $ended . " / " . $this->allstudents,
        );
    }
}
