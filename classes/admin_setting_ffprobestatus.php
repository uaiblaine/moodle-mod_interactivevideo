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

namespace mod_interactivevideo;

use mod_interactivevideo\local\video\ffprobe_status;

/**
 * A read-only line on the uploaded-video settings page saying whether ffprobe was found, and how to install it when not.
 *
 * The answer is computed when the page is rendered, not when the admin tree is built: settings.php runs on every admin
 * page, and the detection may run the binary. It writes nothing, as any admin_setting_description.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_ffprobestatus extends \admin_setting_description {
    /**
     * The status as core's notification: a success with the path and version, or a warning with the advice.
     *
     * @param mixed $data Unused.
     * @param string $query Unused: the line is not searched for.
     * @return string HTML.
     */
    public function output_html($data, $query = '') {
        global $OUTPUT;
        $status = ffprobe_status::get();
        $summary = s(ffprobe_status::summary($status));
        $nodes = s(ffprobe_status::nodes_summary());
        switch (ffprobe_status::site_state()) {
            case ffprobe_status::SITE_OK:
                return $OUTPUT->notification($summary . '<br>' . $nodes, \core\output\notification::NOTIFY_SUCCESS, false);
            case ffprobe_status::SITE_PARTIAL:
                $summary = s(ffprobe_status::partial_summary());
                break;
            default:
                $nodes .= '<br>' . ffprobe_status::advice();
        }
        return $OUTPUT->notification($summary . '<br>' . $nodes, \core\output\notification::NOTIFY_WARNING, false);
    }
}
