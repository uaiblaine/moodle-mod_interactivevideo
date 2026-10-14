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
 * Two things were only ever repaired by someone remembering to run a CLI script. Duplicate
 * completion rows for one (instance, user) are created whenever the lock that prevents them cannot
 * be had, which is exactly what happens under the contention this is deployed into; while they
 * exist a learner's progress alternates between two rows depending on which one a query reaches
 * first. And an interaction whose completion detail survived while completeditems lost its id is
 * the residue of the historic race, which is repaired by putting the id back.
 *
 * Neither repairs itself, and nothing surfaces either of them, so on a site where nobody runs the
 * script they simply accumulate. That is the whole reason this is a task.
 *
 * What it deliberately does not do is promote a log row that carries no completion detail. Those are
 * where the content types keep per-user state — the H5P resume snapshot, the last page read, the
 * analytics watch log — and crediting them would grant the interaction's full configured XP for
 * having opened it. The reconciler asks for that behaviour with a flag; unattended, the answer is
 * no. Backdating completion timestamps is likewise left to an operator who has decided the history
 * should move.
 *
 * Each run looks only at what changed since the last one, stops at a time limit and resumes where it
 * stopped, with a full sweep weekly: {@see completion_reconciler::run_scheduled()}.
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
        // Refreshes core activity completion for the records that change: without it the row is
        // repaired but the mark the learner sees is not, until their next interaction.
        $summary = completion_reconciler::run_scheduled(function ($message) {
            mtrace($message);
        });

        mtrace(sprintf(
            'mod_interactivevideo: %s run since %d; scanned %d, changed %d, deduped %d, re-added %d items, '
                . 'created %d, refreshed %d completion states, skipped %d, failed %d.',
            $summary['full'] ? 'full' : 'incremental',
            $summary['since'],
            $summary['scanned'],
            $summary['changed'],
            $summary['deduped'],
            $summary['addeditems'],
            $summary['created'],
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
