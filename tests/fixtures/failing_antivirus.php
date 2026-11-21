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

namespace antivirus_ivfailing;

/**
 * An antivirus whose scan fails the way core's ClamAV does under its "try again" failure setting: it deletes the file it
 * was given and throws ClamAV's antivirusfailed.
 *
 * The file name decides what else it deletes. "gone.mp4" also deletes the part file the scanned name links to, which is
 * what a scan of the part file itself does where the file system refused the link; any other name deletes only the name
 * it was given. Core's testable antivirus (lib/tests/fixtures/testable_antivirus.php) answers OK and FOUND.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scanner extends \core\antivirus\scanner {
    /**
     * Always configured, so the manager runs it.
     *
     * @return bool
     */
    public function is_configured() {
        return true;
    }

    /**
     * Fail the scan, deleting what ClamAV deletes.
     *
     * @param string $file The path given to scan.
     * @param string $filename The uploader's file name.
     * @return int Never returns.
     * @throws \core\antivirus\scanner_exception Always.
     */
    public function scan_file($file, $filename) {
        @unlink($file);
        $suffix = \mod_interactivevideo\local\video\upload_store::SCAN_SUFFIX;
        if ($filename === 'gone.mp4' && str_ends_with($file, $suffix)) {
            @unlink(substr($file, 0, -strlen($suffix)));
        }
        throw new \core\antivirus\scanner_exception('antivirusfailed', '', ['item' => $filename], null, 'antivirus_clamav');
    }

    /**
     * The incident text, without the file's size.
     *
     * Core's version reads the size of the file it was given, which ClamAV has just deleted: a PHP warning in production,
     * a failed suite here. The upload's code never reads this text.
     *
     * @param string $file The path given to scan.
     * @param string $filename The uploader's file name.
     * @param string $notice The scanner's notice.
     * @param bool $virus Whether a threat was found.
     * @return string
     */
    public function get_incident_details($file = '', $filename = '', $notice = '', $virus = true) {
        return 'Scan failed: ' . $filename;
    }

    /**
     * Not used by the upload.
     *
     * @param string $data The data.
     * @return int
     */
    public function scan_data($data) {
        return self::SCAN_RESULT_OK;
    }
}
