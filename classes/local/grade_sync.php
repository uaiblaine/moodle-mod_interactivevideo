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
 * Brings the gradebook back into step after an activity's grade setting changes.
 *
 * Two situations need handling, and they are deliberately different:
 *
 * - Grading is switched on. No grade item existed, so nobody has a grade even though
 *   learners may already have earned XP. Their grades are computed from the stored
 *   completion records.
 * - The grade maximum changes. Existing grades are rescaled to keep each learner's
 *   percentage, rather than recomputed from XP. Recomputing would fold in any interaction
 *   added since the grade was awarded, which must not affect a learner until they next
 *   attempt the activity. The raw grade is rescaled and a teacher's manual override stays at
 *   its absolute value, because update_raw_grade() does not recompute an overridden final
 *   grade; a recomputation would have discarded such an override altogether.
 *   The activity's own form changes the maximum only while nobody has a grade: core locks the
 *   field after that, since the module offers no rescale of its own. So a rescale from the
 *   form meets learners with progress and no grade, who keep none, and those who earned one
 *   between the save and this task, on the new maximum already.
 *
 * A change to the interactions themselves is deliberately not handled here at all: those
 * take effect when the learner next saves progress.
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grade_sync {
    /** @var string Compute grades from completion records for everyone with progress. */
    public const MODE_BACKFILL = 'backfill';

    /** @var string Rescale existing grades to a new maximum, keeping percentages. */
    public const MODE_RESCALE = 'rescale';

    /**
     * Queue a grade sync to run out of band.
     *
     * Grading changes can touch every learner with a completion record, which is too much
     * work to do while an editing form is being saved.
     *
     * The time of the change is part of the task: core takes a task that is already running for an identical one,
     * and a maximum changed away and back while the first sync runs would then never be applied.
     *
     * @param int $instanceid The interactivevideo instance id.
     * @param string $mode One of the MODE_* constants.
     * @param float $oldmax Previous grade maximum, for a rescale.
     * @param float $newmax New grade maximum, for a rescale.
     */
    public static function queue(int $instanceid, string $mode, float $oldmax = 0, float $newmax = 0): void {
        $task = new \mod_interactivevideo\task\sync_grades();
        $task->set_custom_data([
            'instanceid' => $instanceid,
            'mode' => $mode,
            'oldmax' => $oldmax,
            'newmax' => $newmax,
            'changed' => \core\di::get(\core\clock::class)->time(),
        ]);
        $task->set_component('mod_interactivevideo');

        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Perform a queued grade sync.
     *
     * @param int $instanceid The interactivevideo instance id.
     * @param string $mode One of the MODE_* constants.
     * @param float $oldmax Previous grade maximum. A rescale reads the bounds each grade was written with instead,
     *      because the maximum can move more than once before the task runs.
     * @param float $newmax New grade maximum. A rescale reads the grade item's instead.
     */
    public static function run(int $instanceid, string $mode, float $oldmax = 0, float $newmax = 0): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        require_once($CFG->libdir . '/gradelib.php');

        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        // The grade maximum read here is what the gradebook is written from.
        $instance = \interactivevideo_util::read_from_primary(
            function () use ($DB, $instanceid) {
                return $DB->get_record('interactivevideo', ['id' => $instanceid]);
            },
            'interactivevideo'
        );
        if (!$instance) {
            return;
        }

        if ($mode === self::MODE_BACKFILL) {
            interactivevideo_update_grades($instance);
            return;
        }

        if ($mode === self::MODE_RESCALE) {
            // Item number 0 is the activity's own grade item; outcomes attached to
            // this activity add sibling items that fetch() would refuse to choose between.
            $gradeitem = \grade_item::fetch([
                'iteminstance' => $instanceid,
                'itemtype' => 'mod',
                'itemmodule' => 'interactivevideo',
                'itemnumber' => 0,
                'courseid' => $instance->course,
            ]);
            if (!$gradeitem) {
                return;
            }
            self::rescale($gradeitem, $instanceid);
        }
    }

    /**
     * Bring the raw grades of an item that already carries its new maximum to that maximum.
     *
     * Core's rescale_grades_keep_percentage() multiplies every row by one factor: "no grade" becomes 0, and a grade
     * earned on the new maximum is scaled a second time. Each row records the bounds it was written with, so each is
     * scaled from its own, under its learner's results lock, and one already on the item's bounds is left alone.
     *
     * @param \grade_item $gradeitem The activity's grade item.
     * @param int $instanceid The interactivevideo instance id.
     */
    private static function rescale(\grade_item $gradeitem, int $instanceid): void {
        global $DB;
        // Core's own limit: over a range this small the scaled grade loses too much precision.
        if ($gradeitem->grademax - $gradeitem->grademin <= 1) {
            return;
        }
        $rows = $DB->get_recordset_select(
            'grade_grades',
            'itemid = :itemid AND rawgrade IS NOT NULL',
            ['itemid' => $gradeitem->id],
            'id',
            'id, userid'
        );
        foreach ($rows as $row) {
            learner_results::serialise('interactivevideo', $instanceid, (int) $row->userid, function () use ($gradeitem, $row) {
                $grade = \interactivevideo_util::read_from_primary(
                    fn() => \grade_grade::fetch(['id' => $row->id]),
                    'grade_grades'
                );
                if (!$grade || $grade->rawgrade === null || $grade->rawgrademax <= $grade->rawgrademin) {
                    return;
                }
                if (
                    abs($grade->rawgrademax - $gradeitem->grademax) < 0.00001
                    && abs($grade->rawgrademin - $gradeitem->grademin) < 0.00001
                ) {
                    return;
                }
                $rawgrade = \grade_grade::standardise_score(
                    (float) $grade->rawgrade,
                    (float) $grade->rawgrademin,
                    (float) $grade->rawgrademax,
                    (float) $gradeitem->grademin,
                    (float) $gradeitem->grademax
                );
                $gradeitem->update_raw_grade(
                    false,
                    $rawgrade,
                    'mod/interactivevideo',
                    false,
                    FORMAT_MOODLE,
                    null,
                    null,
                    null,
                    $grade
                );
            });
        }
        $rows->close();
        $gradeitem->force_regrading();
    }
}
