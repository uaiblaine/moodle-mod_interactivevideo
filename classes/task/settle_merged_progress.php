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
 * What follows the merge of duplicate progress rows an upgrade made: the grade, the outcomes and activity completion.
 *
 * Everything is derived from the merged row, so a run repeated after a failure is harmless.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class settle_merged_progress extends \core\task\adhoc_task {
    /** @var int How many learners one task takes. */
    public const BATCH = 200;

    /**
     * Queue the work for a list of learners.
     *
     * @param array $pairs [interactive video instance id, user id] pairs.
     * @return void
     */
    public static function queue(array $pairs): void {
        foreach (array_chunk($pairs, self::BATCH) as $batch) {
            $task = new self();
            $task->set_component('mod_interactivevideo');
            $task->set_custom_data(['pairs' => $batch]);
            \core\task\manager::queue_adhoc_task($task);
        }
    }

    /**
     * Do the work, and fail at the end when some learner's failed, so core runs the task again.
     *
     * @return void
     */
    public function execute() {
        completion_reconciler::settle((array) ($this->get_custom_data()->pairs ?? []), 'mtrace');
    }
}
