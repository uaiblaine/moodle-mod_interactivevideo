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
 * Where the chunks of a resumable upload are assembled: one part file per upload session.
 *
 * The directory is the plugin's own under the shared dataroot ($CFG->dataroot/mod_interactivevideo/uploads),
 * so any web node writes any chunk of any session and a fresh cron container finds the assembled file.
 * Never $CFG->localcachedir (node-local) and never $CFG->tempdir: core's temp cleanup task deletes what it
 * finds there by age, and a session may sit idle for days before it is resumed.
 *
 * A part file is named after its session id. Each chunk request opens, writes and closes it, which NFS
 * close-to-open consistency supports across nodes; the session's core lock keeps two writers apart.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload_store {
    /** @var string The directory under the dataroot. */
    const DIRECTORY = 'mod_interactivevideo/uploads';

    /** @var string The part file extension. */
    const EXTENSION = '.part';

    /** @var string Appended to a part file's path for the link the antivirus scans ({@see self::scan_path()}). */
    const SCAN_SUFFIX = '.scan';

    /**
     * The directory, created or not.
     *
     * @return string An absolute path without a trailing slash.
     */
    public static function directory(): string {
        global $CFG;
        return $CFG->dataroot . '/' . self::DIRECTORY;
    }

    /**
     * The part file of a session, created or not; nothing is created on the way.
     *
     * For reading and deleting. A write goes through {@see self::writable_part_path()}.
     *
     * @param int $uploadid The session id.
     * @return string An absolute path.
     */
    public static function part_path(int $uploadid): string {
        return self::directory() . '/' . $uploadid . self::EXTENSION;
    }

    /**
     * The second name of a part file that the antivirus is given to scan, a hard link to it.
     *
     * Core's ClamAV deletes the file it was given when the scan fails and its failure setting is "try again", whatever
     * the caller asked: scanning a second name of the part file keeps a received video when only the scan failed.
     * The name does not end in {@see self::EXTENSION}: {@see self::part_ids()} reads it as its session's id, never as a
     * session of its own.
     *
     * @param int $uploadid The session id.
     * @return string An absolute path.
     */
    public static function scan_path(int $uploadid): string {
        return self::part_path($uploadid) . self::SCAN_SUFFIX;
    }

    /**
     * The part file of a session, with its directory created when missing: the write path only.
     *
     * @param int $uploadid The session id.
     * @return string An absolute path.
     */
    public static function writable_part_path(int $uploadid): string {
        make_upload_directory(self::DIRECTORY);
        return self::part_path($uploadid);
    }

    /**
     * Delete the part file of a session, if there is one, and the antivirus's link to it, which a run cut short leaves.
     *
     * The link goes first: a process that dies between the two leaves the part file, which {@see self::part_ids()}
     * finds, rather than a link alone.
     *
     * @param int $uploadid The session id.
     * @return void
     */
    public static function delete_part(int $uploadid): void {
        foreach ([self::scan_path($uploadid), self::part_path($uploadid)] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * The session ids that have a part file or an antivirus link to one, without creating the directory.
     *
     * A link without its part file is the leftover of a deletion cut short; listing it lets the cleanup task sweep it.
     *
     * @return array Session ids, as ints, each once.
     */
    public static function part_ids(): array {
        $directory = self::directory();
        if (!is_dir($directory)) {
            return [];
        }
        $ids = [];
        foreach ([self::EXTENSION, self::EXTENSION . self::SCAN_SUFFIX] as $suffix) {
            foreach (glob($directory . '/*' . $suffix) ?: [] as $path) {
                $name = basename($path, $suffix);
                if (ctype_digit($name)) {
                    $ids[(int) $name] = (int) $name;
                }
            }
        }
        return array_values($ids);
    }
}
