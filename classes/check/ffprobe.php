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

namespace mod_interactivevideo\check;

use core\check\check;
use core\check\result;
use mod_interactivevideo\local\video\ffprobe_status;

/**
 * The system status check of ffprobe ({@see ffprobe_status}): OK when every node seen in the last day has the
 * binary, a warning naming the nodes that lack it, and the install advice when no node has it. Listed by
 * mod_interactivevideo_status_checks() in lib.php.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ffprobe extends check {
    /**
     * The link to the setting that names the binary.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/settings.php', ['section' => 'mod_interactivevideo_uploadedvideo']),
            get_string('pathtoffprobe', 'mod_interactivevideo')
        );
    }

    /**
     * The result: OK with the path and version, or a warning with what to do.
     *
     * @return result
     */
    public function get_result(): result {
        $status = ffprobe_status::get();
        $nodes = s(ffprobe_status::nodes_summary());
        switch (ffprobe_status::site_state()) {
            case ffprobe_status::SITE_OK:
                return new result(result::OK, s(ffprobe_status::summary($status)), $nodes);
            case ffprobe_status::SITE_PARTIAL:
                return new result(result::WARNING, s(ffprobe_status::partial_summary()), $nodes);
            default:
                return new result(result::WARNING, s(ffprobe_status::summary($status)), $nodes . '<br>' . ffprobe_status::advice());
        }
    }
}
