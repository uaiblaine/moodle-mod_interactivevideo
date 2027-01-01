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

namespace local_ivpeerwork;

/**
 * A recording stand-in for the optional local_ivpeerwork score hooks this plugin calls.
 *
 * local_ivpeerwork is not installed on any test site, so its hooks are dead code there. Loading this
 * class arms them, so only a test that runs in a separate process may require it: once declared it
 * would stay armed for every later test of the run.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class score {
    /** @var array Log ids handed to authors_in_logs(), one list per call. */
    public static $logidsseen = [];

    /** @var array The [component, userid, itemid] of every sync() call. */
    public static $synced = [];

    /**
     * Record which log rows the caller considered, and name no reviewed author.
     *
     * @param array $logs Log rows keyed by id.
     * @return array The reviewed authors' user ids; always empty here.
     */
    public static function authors_in_logs(array $logs): array {
        self::$logidsseen[] = array_map('intval', array_keys($logs));
        return [];
    }

    /**
     * Record a score resync.
     *
     * @param string $component The activity module the score belongs to.
     * @param int $userid The author whose score is resynced.
     * @param int $itemid The interaction.
     * @return void
     */
    public static function sync(string $component, int $userid, int $itemid): void {
        self::$synced[] = [$component, $userid, $itemid];
    }
}
