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
 * An antivirus whose scan fails the way core's ClamAV does under its "try again" failure setting: the file it was given
 * is deleted and ClamAV's antivirusfailed is thrown.
 *
 * ClamAV deletes the file before it throws, and core's manager then reads the file's size for the incident, a PHP warning
 * on the missing file that fails the suite. Here the deletion waits for the scanner to be destroyed, which happens as the
 * exception leaves the manager, after the incident and before the caller's catch: the caller sees what it sees after
 * ClamAV. The file name decides what else goes. "gone.mp4" also deletes the part file the scanned name links to, which is
 * what a scan of the part file itself does where the file system refused the link; any other name deletes only the name
 * it was given. Core's testable antivirus (lib/tests/fixtures/testable_antivirus.php) answers OK and FOUND.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scanner extends \core\antivirus\scanner {
    /** @var array The paths deleted when the scanner is destroyed. */
    private array $todelete = [];

    /**
     * Always configured, so the manager runs it.
     *
     * @return bool
     */
    public function is_configured() {
        return true;
    }

    /**
     * Fail the scan, deleting what ClamAV deletes once the manager is done with the file.
     *
     * @param string $file The path given to scan.
     * @param string $filename The uploader's file name.
     * @return int Never returns.
     * @throws \core\antivirus\scanner_exception Always.
     */
    public function scan_file($file, $filename) {
        $this->todelete[] = $file;
        $suffix = \mod_interactivevideo\local\video\upload_store::SCAN_SUFFIX;
        if ($filename === 'gone.mp4' && str_ends_with($file, $suffix)) {
            $this->todelete[] = substr($file, 0, -strlen($suffix));
        }
        throw new \core\antivirus\scanner_exception('antivirusfailed', '', ['item' => $filename], null, 'antivirus_clamav');
    }

    /**
     * Delete what the failed scan took.
     */
    public function __destruct() {
        foreach ($this->todelete as $path) {
            @unlink($path);
        }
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
