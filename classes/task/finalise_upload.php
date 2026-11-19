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
use mod_interactivevideo\local\video\upload_finaliser;

/**
 * Finalises one received video upload: ffprobe, the rules, the draft area ({@see upload_finaliser}).
 *
 * Queued once per session by the request that writes its last chunk, so no web request carries the
 * reading and copying of a whole video. It may run on any node, in a cron container started for it; ffprobe
 * must be installed there. A run that cannot take the session's lock, or finds no ffprobe, fails and is
 * retried by core's ad hoc task backoff.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class finalise_upload extends \core\task\adhoc_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_finalise_upload', 'mod_interactivevideo');
    }

    /**
     * Finalise the session named in the custom data.
     *
     * @return void
     */
    public function execute(): void {
        $data = $this->get_custom_data();
        $uploadid = (int) ($data->uploadid ?? 0);
        if ($uploadid <= 0) {
            return;
        }
        (new upload_finaliser($this->probe()))->finalise($uploadid);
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
