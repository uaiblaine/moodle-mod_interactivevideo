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

namespace mod_interactivevideo\tests\fixtures;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/recording_lock_factory.php');

/**
 * A lock factory whose keys another request may hold: past the wait, or until just before it is granted.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class contended_lock_factory extends recording_lock_factory {
    /** @var array Lock keys that are never granted. */
    public static $busy = [];

    /** @var array Lock key => what the request holding it does before the lock is granted, once. */
    public static $holders = [];

    /** @var \Closure|null Told the key of each granted lock just before it is given back. */
    public static ?\Closure $releasing = null;

    /**
     * Let the holder of the key finish, then grant the lock unless the key is busy.
     *
     * @param string $resource The lock key.
     * @param int $timeout Seconds the caller is willing to wait.
     * @param int $maxlifetime Seconds the lock may live, ignored.
     * @return \core\lock\lock|false The lock, or false for a busy key.
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        $lock = parent::get_lock($resource, $timeout, $maxlifetime);
        $holder = self::$holders[$resource] ?? null;
        unset(self::$holders[$resource]);
        if ($holder) {
            $holder();
        }
        if (in_array($resource, self::$busy, true)) {
            // Core complains about a lock object that is dropped unreleased.
            $lock->release();
            return false;
        }
        return $lock;
    }

    /**
     * Say which lock is given back, then give it back.
     *
     * @param \core\lock\lock $lock The lock.
     * @return bool
     */
    public function release_lock(\core\lock\lock $lock) {
        if (self::$releasing !== null && !in_array($lock->get_key(), self::$busy, true)) {
            (self::$releasing)($lock->get_key());
        }
        return parent::release_lock($lock);
    }
}
