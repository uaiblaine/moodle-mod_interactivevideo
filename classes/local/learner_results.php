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

use mod_interactivevideo\report_helper;

/**
 * What follows a learner's progress in an activity: the grade, the outcome ratings and core's activity completion.
 *
 * All three are derived from the completion row, after its writer has committed and released the completion lock,
 * because the gradebook and core's completion can take seconds on a large course. Two writers of one row can
 * therefore reach this step in the opposite order of their commits, so nothing here is written from what a writer
 * holds in memory: the row is read again, from the primary, inside a lock of its own that covers the read and the
 * writes. Whoever comes last writes what is stored, whatever the order.
 *
 * The lock is taken with no other lock of the plugin held, never inside the completion lock.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class learner_results {
    /** @var int Seconds to wait for the results lock where no learner is waiting for the answer. */
    public const LOCK_TIMEOUT = 10;

    /**
     * The key of a learner's results lock in an activity.
     *
     * @param string $modname interactivevideo or flexbook: the modules number their instances apart.
     * @param int $instanceid The activity's instance id.
     * @param int $userid The learner.
     * @return string
     */
    public static function lock_key(string $modname, int $instanceid, int $userid): string {
        return "results_{$modname}_{$instanceid}_{$userid}";
    }

    /**
     * Run work that reads a learner's stored progress and writes what follows from it, one at a time.
     *
     * A lock that does not arrive in time does not stop the work: the progress is already stored, and leaving its
     * grade unwritten is worse than writing it beside another request that read the same row. The work reads the
     * row itself, inside, so what it writes was stored a moment ago in either case.
     *
     * @param string $modname interactivevideo or flexbook.
     * @param int $instanceid The activity's instance id.
     * @param int $userid The learner.
     * @param callable $work Reads the row and writes. Called once.
     * @param int $timeout Seconds to wait for the lock.
     * @return mixed What $work returned.
     */
    public static function serialise(
        string $modname,
        int $instanceid,
        int $userid,
        callable $work,
        int $timeout = self::LOCK_TIMEOUT
    ) {
        $lock = \core\lock\lock_config::get_lock_factory('mod_interactivevideo_results')
            ->get_lock(self::lock_key($modname, $instanceid, $userid), $timeout);
        try {
            return $work();
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * Write a learner's grade, outcome ratings and activity completion from their stored progress.
     *
     * Every writer of a completion row calls it after its commit. A learner with no row left has no grade and no
     * evidence for an outcome. The completion state comes last, because a grade condition reads the grade.
     *
     * @param \stdClass|\cm_info $cm The activity's course module.
     * @param int $userid The learner.
     * @param array $inputs What the progress is measured against: items (interaction id to XP) and rows, as
     *      {@see \interactivevideo_util::get_completion_inputs()} returns them.
     * @param int|null $possiblestate Core's completion state is derived again, with this hint for
     *      {@see \completion_info::update_state()}: COMPLETION_COMPLETE where the write can only have moved the
     *      learner towards complete, COMPLETION_UNKNOWN otherwise. Null leaves it alone.
     * @param int $timeout Seconds to wait for the learner's results lock.
     * @return \stdClass progress (the row read, or null) and graded (as update_grade_from_xp() returns it).
     */
    public static function derive(
        \stdClass|\cm_info $cm,
        int $userid,
        array $inputs,
        ?int $possiblestate = null,
        int $timeout = self::LOCK_TIMEOUT
    ): \stdClass {
        $instanceid = (int) $cm->instance;
        return self::serialise('interactivevideo', $instanceid, $userid, function () use (
            $cm,
            $instanceid,
            $userid,
            $inputs,
            $possiblestate
        ) {
            $progress = self::progress($instanceid, $userid);
            [$details, $completed] = $progress ? outcome_mapping::decode_progress($progress) : [[], []];
            $graded = \interactivevideo_util::update_grade_from_xp(
                $instanceid,
                (int) $cm->course,
                $userid,
                $progress
                    ? report_helper::gradable_xp((float) $progress->xp, $details, $completed, $inputs['items'])
                    : 0.0,
                $progress ? (float) array_sum($inputs['items']) : 0.0
            );
            outcome_mapping::rate_user('interactivevideo', $instanceid, $userid, $inputs['rows'], $details, $completed);
            if ($possiblestate !== null) {
                self::update_state($cm, $userid, $possiblestate);
            }
            return (object) ['progress' => $progress, 'graded' => $graded];
        }, $timeout);
    }

    /**
     * Have core derive the activity's completion for a learner. Call it inside {@see self::serialise()}.
     *
     * @param \stdClass|\cm_info $cm The activity's course module.
     * @param int $userid The learner.
     * @param int $possiblestate The hint, as in {@see self::derive()}.
     * @return void
     */
    public static function update_state(\stdClass|\cm_info $cm, int $userid, int $possiblestate): void {
        global $CFG;
        if ((int) $cm->completion !== COMPLETION_TRACKING_AUTOMATIC) {
            return;
        }
        require_once($CFG->libdir . '/completionlib.php');
        /* For core's read of the stored state it compares against; the plugin's own rules route theirs. Here and not
           earlier, because the grade written before it can outlast the replica-latency window. */
        \interactivevideo_util::pin_tables_to_primary('interactivevideo_completion', 'course_modules_completion');
        // A real course record: completion_info reads its cacherev.
        (new \completion_info(get_course($cm->course)))->update_state($cm, $possiblestate, $userid);
    }

    /**
     * A learner's completion row as stored now, or null.
     *
     * From the primary, since what is written follows from it. The oldest, where a learner has two until the
     * upgrade merges them.
     *
     * @param int $instanceid The interactive video instance id.
     * @param int $userid The learner.
     * @return \stdClass|null
     */
    public static function progress(int $instanceid, int $userid): ?\stdClass {
        global $CFG, $DB;
        // The interactivevideo_util class is not autoloaded, and a task reaches this with nothing else to load it.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $rows = \interactivevideo_util::read_from_primary(
            fn() => $DB->get_records(
                'interactivevideo_completion',
                ['cmid' => $instanceid, 'userid' => $userid],
                'id ASC',
                '*',
                0,
                1
            ),
            'interactivevideo_completion'
        );
        return $rows ? reset($rows) : null;
    }
}
