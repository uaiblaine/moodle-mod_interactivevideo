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
 * A lock factory that throws for the lock keys it was told to fail on.
 *
 * Stands in for a learner whose repair dies, which nothing else here can produce on demand.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class throwing_lock_factory extends recording_lock_factory {
    /** @var array Lock keys whose get_lock() throws. */
    public static $failon = [];

    /**
     * Throw for a listed key, grant any other.
     *
     * @param string $resource The lock key.
     * @param int $timeout Seconds the caller is willing to wait.
     * @param int $maxlifetime Seconds the lock may live, ignored.
     * @return lock The lock.
     * @throws \RuntimeException For a listed key.
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        if (in_array($resource, self::$failon, true)) {
            throw new \RuntimeException("lock failure for {$resource}");
        }
        return parent::get_lock($resource, $timeout, $maxlifetime);
    }
}
