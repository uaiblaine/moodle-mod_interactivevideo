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

use mod_interactivevideo\local\video\embedded_captions;
use mod_interactivevideo\local\video\ffprobe;
use mod_interactivevideo\local\video\ffprobe_status;
use mod_interactivevideo\local\video\video_measurer;

/**
 * Measures the activity videos that have no measurement, one bounded batch per run ({@see video_measurer}).
 *
 * Queued from the report of the videos outside the standard ("measure the videos not measured"), with the time
 * of that request as retrybefore: error rows written before it are tried again, and a file that fails again in
 * this sequence gets a newer error row, so it is not picked up a second time. A run whose batch was full queues
 * the next one. Runs are serialised under a core lock, on any node, which the scheduled
 * {@see measure_unmeasured_videos} shares; a run that finds the lock held queues itself again a minute later, since
 * that task never queues a follow-up. A batch that stopped for lack of free disk space ends the
 * sequence: the report's button starts it again. ffprobe must be installed where cron runs: a site where no
 * node has ffprobe ({@see ffprobe_status}) ends the run at once, and a node lacking a binary that another node has fails it,
 * so core retries it later.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class measure_videos extends \core\task\adhoc_task {
    /** @var int Seconds a run that found the lock held waits before it is tried again. */
    const LOCKED_RETRY_SECONDS = 60;

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_measure_videos', 'mod_interactivevideo');
    }

    /**
     * Queue a sequence of runs from now.
     *
     * @return void
     */
    public static function queue(): void {
        $task = new self();
        $task->set_custom_data(['retrybefore' => time()]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Measure one batch and queue the next when it was full.
     *
     * @return void
     * @throws \moodle_exception ffprobemissing when this node lacks a binary the site has, so core retries the run.
     */
    public function execute(): void {
        if (!ffprobe_status::can_run_here()) {
            // No retry: no node of the site has ffprobe, and the report's button starts a new sequence once one does.
            mtrace('ffprobe is not available: nothing measured.');
            return;
        }
        $retrybefore = (int) ($this->get_custom_data()->retrybefore ?? 0);
        $lock = \core\lock\lock_config::get_lock_factory('mod_interactivevideo_measure')->get_lock('videos', 0);
        if (!$lock) {
            $again = new self();
            $again->set_custom_data(['retrybefore' => $retrybefore]);
            $again->set_next_run_time(time() + self::LOCKED_RETRY_SECONDS);
            // Not deduplicated: this run's own row is still queued and would match.
            \core\task\manager::queue_adhoc_task($again);
            return;
        }
        try {
            $measurer = new video_measurer($this->probe(), video_measurer::BATCH_BYTES, $this->captions());
            $counts = $measurer->measure_batch($retrybefore);
        } finally {
            $lock->release();
        }
        mtrace('Measured ' . $counts['measured'] . ', unreadable ' . $counts['unreadable'] . ', too large '
            . $counts['toolarge'] . ', failed ' . $counts['failed']);
        if ($counts['lowdisk']) {
            mtrace('Stopped: too little free space where the file pool is to fetch the next video.');
        }
        if ($counts['more']) {
            $next = new self();
            $next->set_custom_data(['retrybefore' => $retrybefore]);
            // Not deduplicated: this run's own row is still queued and would match.
            \core\task\manager::queue_adhoc_task($next);
        }
    }

    /**
     * The measurer: the ffprobe binary the site's pathtoffprobe setting names.
     *
     * @return ffprobe
     */
    protected function probe(): ffprobe {
        return ffprobe::from_config();
    }

    /**
     * The extractor of the captions embedded in each video measured: the one the site configures.
     *
     * @return embedded_captions|null Null to extract none.
     */
    protected function captions(): ?embedded_captions {
        return embedded_captions::from_config();
    }
}
