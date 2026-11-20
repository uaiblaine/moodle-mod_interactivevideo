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

use mod_interactivevideo\local\video\ffprobe;
use mod_interactivevideo\local\video\video_measurer;

/**
 * Measures one bounded batch of activity videos that have no measurement, on a schedule ({@see video_measurer}).
 *
 * Optional and shipped disabled: the report's "measure the videos not measured" is the on-demand path. Enabled,
 * it catches the videos that arrive later through restore, course copy or import, and tries a file that could
 * not be read again a day after its error row. A query when there is nothing to do. It shares the measuring lock
 * with the ad hoc task, and does nothing without ffprobe but say so.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class measure_unmeasured_videos extends \core\task\scheduled_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_measure_unmeasured_videos', 'mod_interactivevideo');
    }

    /**
     * Measure one batch.
     *
     * @return void
     */
    public function execute() {
        $probe = $this->probe();
        if (!$probe->is_available()) {
            mtrace('ffprobe is not available: nothing measured.');
            return;
        }
        $lock = \core\lock\lock_config::get_lock_factory('mod_interactivevideo_measure')->get_lock('videos', 0);
        if (!$lock) {
            return;
        }
        try {
            $counts = (new video_measurer($probe))->measure_batch(time() - video_measurer::RETRY_AFTER);
        } finally {
            $lock->release();
        }
        mtrace('Measured ' . $counts['measured'] . ', unreadable ' . $counts['unreadable'] . ', too large '
            . $counts['toolarge'] . ', failed ' . $counts['failed']);
        if ($counts['lowdisk']) {
            mtrace('Stopped: too little free space where the file pool is to fetch the next video.');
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
}
