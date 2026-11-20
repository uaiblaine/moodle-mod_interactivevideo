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

use mod_interactivevideo\local\video\reevaluation;

/**
 * Re-evaluates the stored video measurements under the rules in force ({@see reevaluation}).
 *
 * Queued by every save of the rules (the revision saved is its custom data), and by the probe cleanup when it
 * finds stale rows. Any node may run it: it reads and writes the database only, chunk by chunk, and a run that
 * spends its time budget with rows left queues another run for the rest.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reevaluate_videos extends \core\task\adhoc_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_reevaluate_videos', 'mod_interactivevideo');
    }

    /**
     * Re-evaluate, and queue a follow-up run when rows are left.
     *
     * @return void
     */
    public function execute(): void {
        if (reevaluation::run()) {
            // Not deduplicated: this run's own row is still queued and would match.
            \core\task\manager::queue_adhoc_task(new self());
        }
    }
}
