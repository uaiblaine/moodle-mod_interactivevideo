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

use mod_interactivevideo\completion_reconciler;

/**
 * Repair completion records that drifted away from the evidence in the log.
 *
 * Two drifts neither repair themselves nor show anywhere. Duplicate completion rows for one (instance,
 * user) are created when the lock that prevents them cannot be had under contention; while they exist a
 * learner's progress alternates between two rows depending on which one a query reaches first. And an
 * interaction whose completion detail survived while completeditems lost its id is repaired by putting
 * the id back. A third drift is in what a save derives after its commit: a request that died between the
 * commit and the grade or core's activity completion leaves a learner complete in the row and not in the
 * gradebook or the course, and the state pass finishes that work for them.
 *
 * It does not promote a log row that carries no completion detail: content types keep per-user state
 * there (the H5P resume snapshot, the last page read, the analytics watch log), and crediting it would
 * grant the interaction's full configured XP for having opened it. That and backdating completion
 * timestamps stay operator choices, flags of cli/reconcile_completion.php. So does the repair of an
 * interaction that keeps no log row from its detail alone (--repair-from-details): such a row cannot be
 * told from an un-mark or a clear that raced an old write of the details column, so this task never runs
 * it ({@see completion_reconciler::sweep_details()}).
 *
 * Each run looks only at what changed since the last one, stops at a time limit or after the windows the
 * reconcilemaxwindows setting allows and resumes where it stopped, with a full sweep weekly:
 * {@see completion_reconciler::run_scheduled()}.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reconcile_completion extends \core\task\scheduled_task {
    /**
     * The name shown in the scheduled tasks list.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_reconcile_completion', 'mod_interactivevideo');
    }

    /**
     * Run the reconciler over every instance.
     *
     * @return void
     */
    public function execute() {
        // The scheduled run also refreshes core activity completion for the records it changes: without
        // that the row is repaired but the mark the learner sees is not, until their next interaction.
        $summary = completion_reconciler::run_scheduled(
            function ($message) {
                mtrace($message);
            },
            null,
            completion_reconciler::TASK_TIME_LIMIT,
            completion_reconciler::max_windows_setting()
        );

        mtrace(sprintf(
            'mod_interactivevideo: %s run since %d; scanned %d, changed %d, deduped %d, re-added %d items, '
                . 'created %d, found %d stale completion states, refreshed %d completion states, skipped %d, failed %d.',
            $summary['full'] ? 'full' : 'incremental',
            $summary['since'],
            $summary['scanned'],
            $summary['changed'],
            $summary['deduped'],
            $summary['addeditems'],
            $summary['created'],
            $summary['stalestate'],
            $summary['stateupdated'],
            $summary['skipped'],
            $summary['failed']
        ));
        if ($summary['stopped']) {
            mtrace(sprintf(
                'mod_interactivevideo: stopped after %d windows; the next run resumes the %s pass after row id %d.',
                $summary['windows'],
                $summary['cursor']['pass'],
                $summary['cursor']['id']
            ));
        }
    }
}
