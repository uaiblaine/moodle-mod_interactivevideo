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
     * Delete the part file of a session, if there is one.
     *
     * @param int $uploadid The session id.
     * @return void
     */
    public static function delete_part(int $uploadid): void {
        $path = self::part_path($uploadid);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * The session ids that have a part file, without creating the directory.
     *
     * @return array Session ids, as ints.
     */
    public static function part_ids(): array {
        $directory = self::directory();
        if (!is_dir($directory)) {
            return [];
        }
        $ids = [];
        foreach (glob($directory . '/*' . self::EXTENSION) ?: [] as $path) {
            $name = basename($path, self::EXTENSION);
            if (ctype_digit($name)) {
                $ids[] = (int) $name;
            }
        }
        return $ids;
    }
}
