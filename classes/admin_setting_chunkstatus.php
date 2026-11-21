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

use mod_interactivevideo\local\video\upload_session;

/**
 * A read-only line on the uploaded-video settings page saying how large a chunk of an upload this web server accepts, and
 * what sets that size: the ceiling setting or the PHP limits.
 *
 * The PHP limits are read on the node that renders the page; each web server answers a chunk by its own, so a node
 * configured apart can accept less than this line says. It writes nothing, as any admin_setting_description.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_chunkstatus extends \admin_setting_description {
    /**
     * The effective chunk size as core's notification: information when the ceiling sets it, a warning when PHP does.
     *
     * @param mixed $data Unused.
     * @param string $query Unused: the line is not searched for.
     * @return string HTML.
     */
    public function output_html($data, $query = '') {
        global $OUTPUT;
        $limits = upload_session::chunk_limits();
        $nolimit = get_string('chunkstatus_nolimit', 'mod_interactivevideo');
        $a = (object) [
            'effective' => display_size($limits['effective']),
            'ceiling' => display_size($limits['ceiling']),
            'postmaxsize' => $limits['postmaxsize'] > 0 ? display_size($limits['postmaxsize']) : $nolimit,
            'uploadmaxfilesize' => $limits['uploadmaxfilesize'] > 0 ? display_size($limits['uploadmaxfilesize']) : $nolimit,
        ];
        $text = s(get_string('chunkstatus_effective', 'mod_interactivevideo', $a));
        if ($limits['phpbound']) {
            $text .= '<br>' . s(get_string('chunkstatus_phpbound', 'mod_interactivevideo'));
            return $OUTPUT->notification($text, \core\output\notification::NOTIFY_WARNING, false);
        }
        return $OUTPUT->notification($text, \core\output\notification::NOTIFY_INFO, false);
    }
}
