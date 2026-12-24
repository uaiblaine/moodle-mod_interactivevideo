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

namespace mod_interactivevideo\local\video;

/**
 * Scans a received upload with the site's antivirus, as core scans the uploads it takes itself
 * (docs/video-upload-pipeline.md, 4.14).
 *
 * Core's upload repository, its web service upload and its H5P endpoint call \core\antivirus\manager::scan_file() before a
 * file reaches the pool; a resumable upload assembles its file outside them, so the finaliser asks for the same scan before
 * anything else reads the file, ffprobe included. With no antivirus enabled on the site nothing is done.
 *
 * Three things differ from a form upload, and each is handled here:
 * - The scan runs in a cron process, whose $USER is not the uploader. Core names $USER in the incident it records and
 *   sends to the administrators, so the uploader is set as $USER for the scan and the process's user put back after it.
 * - Core's ClamAV deletes the file it scans when the scan fails and its failure setting is "try again", whatever the
 *   caller asked. It is given a hard link to the part file ({@see upload_store::scan_path()}), so a failed scan leaves the
 *   received video in place and the task is retried; only where the file system refuses the link is the part file
 *   scanned itself, and a failed scan then refuses the upload.
 * - A threat found and a scan that failed both arrive as \core\antivirus\scanner_exception. They are told apart by the
 *   virus-found message each enabled scanner declares ({@see \core\antivirus\scanner::get_virus_found_message()}).
 *   ClamAV's "act like a virus" failure setting reports a failure as a threat, which it is meant to.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload_antivirus {
    /** @var string The file passed the scan, or no antivirus is enabled. */
    const CLEAN = 'clean';

    /** @var string An antivirus found a threat: the upload is refused, with this as its error code. */
    const FOUND = 'virusfound';

    /**
     * @var string The scan failed and took the file with it, or failed on the upload's last attempt: the upload is refused,
     *     with this as its error code.
     */
    const FAILED = 'scanfailed';

    /**
     * Whether the site has an antivirus enabled, configured or not; core skips one that is not configured.
     *
     * @return bool
     */
    public static function enabled(): bool {
        global $CFG;
        return trim((string) ($CFG->antiviruses ?? '')) !== '';
    }

    /**
     * Scan a session's part file.
     *
     * @param int $uploadid The session id.
     * @param string $filename The name the uploader gave the file, which core reports with an incident.
     * @param \stdClass $user The uploader.
     * @param bool $lastattempt Whether a failed scan that kept the file is refused rather than left to a retry: a failure
     *     that repeats on every try, such as a video above clamd's StreamMaxLength, would otherwise keep the upload
     *     processing until it expired, and send the whole file to the scanner on every retry.
     * @return string {@see self::CLEAN}, {@see self::FOUND} or {@see self::FAILED}.
     * @throws \core\antivirus\scanner_exception When the scan failed, the part file is still there and this is not the last
     *     attempt: the task is retried.
     */
    public static function scan(int $uploadid, string $filename, \stdClass $user, bool $lastattempt = false): string {
        global $USER;
        if (!self::enabled()) {
            return self::CLEAN;
        }
        $part = upload_store::part_path($uploadid);
        $link = upload_store::scan_path($uploadid);
        if (is_file($link)) {
            // Left by a run cut short; a fresh link to the current part file replaces it.
            @unlink($link);
        }
        $linked = @link($part, $link);
        $previous = $USER;
        try {
            // A copy: set_user() strips fields from the object it is given, and the finaliser goes on using its own.
            \core\session\manager::set_user(clone $user);
            \core\antivirus\manager::scan_file($linked ? $link : $part, $filename, true);
            return self::CLEAN;
        } catch (\core\antivirus\scanner_exception $e) {
            if (self::is_threat($e)) {
                return self::FOUND;
            }
            if (is_file($part) && !$lastattempt) {
                throw $e;
            }
            return self::FAILED;
        } finally {
            \core\session\manager::set_user($previous);
            if ($linked && is_file($link)) {
                @unlink($link);
            }
        }
    }

    /**
     * Whether a scanner's exception reports a threat, as one of the enabled scanners words it.
     *
     * @param \core\antivirus\scanner_exception $e The exception.
     * @return bool
     */
    private static function is_threat(\core\antivirus\scanner_exception $e): bool {
        global $CFG;
        foreach (explode(',', (string) $CFG->antiviruses) as $name) {
            $scanner = \core\antivirus\manager::get_antivirus(trim($name));
            if (!$scanner) {
                continue;
            }
            $message = $scanner->get_virus_found_message();
            if ($e->errorcode === $message['string'] && $e->module === $message['component']) {
                return true;
            }
        }
        return false;
    }
}
