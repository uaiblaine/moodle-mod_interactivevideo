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

use core\lock\lock;

/**
 * A recording lock factory that runs a callback as the lock is granted, standing for the request that held it first.
 *
 * Point $CFG->lock_factory at this class name, set the callback, and the code under test sees what a concurrent request
 * wrote while it waited.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class racing_lock_factory extends recording_lock_factory {
    /** @var \Closure|null Run once, as the next lock is granted. */
    protected static ?\Closure $whilewaiting = null;

    /**
     * Set what the previous holder does before the lock is granted.
     *
     * @param \Closure|null $callback The callback, or null for none.
     * @return void
     */
    public static function while_waiting(?\Closure $callback): void {
        self::$whilewaiting = $callback;
    }

    /**
     * Run the callback, then record the request and grant it.
     *
     * @param string $resource The lock key.
     * @param int $timeout Seconds the caller is willing to wait.
     * @param int $maxlifetime Seconds the lock may live, ignored.
     * @return lock Always a lock.
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        if (self::$whilewaiting !== null) {
            $callback = self::$whilewaiting;
            self::$whilewaiting = null;
            $callback();
        }
        return parent::get_lock($resource, $timeout, $maxlifetime);
    }
}
