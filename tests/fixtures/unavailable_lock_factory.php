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
use core\lock\lock_factory;

/**
 * A lock factory whose locks are never available.
 *
 * Standing in for the state the plugin has to survive rather than one it can create: a lock held by
 * another request for longer than the timeout. Nothing single-threaded can produce that, and the
 * behaviour it decides — whether a writer proceeds unserialised or refuses — is the whole point of
 * the locking, so it is worth a factory of its own.
 *
 * Point $CFG->lock_factory at this class name, then take the lock as usual.
 *
 * The interface is not the same on every branch this plugin supports: 4.01 and 4.02 also declare
 * supports_recursion() and extend_lock(), which 4.03 dropped. A class that implements only what the
 * newest branch requires is a fatal error at load on the oldest two — and it would be raised by the
 * test file itself, so the whole PHPUnit leg dies rather than one test failing. Both are implemented
 * here; on the branches that no longer declare them they are simply unused public methods.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class unavailable_lock_factory implements lock_factory {
    /**
     * Build the factory.
     *
     * @param string $type The prefix core passes for the lock namespace.
     */
    public function __construct($type) {
        // The type is irrelevant: no key is ever granted.
    }

    /**
     * This factory is usable in any environment.
     *
     * @return bool
     */
    public function is_available() {
        return true;
    }

    /**
     * Timeouts are honoured by returning immediately rather than by waiting.
     *
     * @return bool
     */
    public function supports_timeout() {
        return true;
    }

    /**
     * There is never a lock to auto-release.
     *
     * @return bool
     */
    public function supports_auto_release() {
        return false;
    }

    /**
     * Declared by the lock_factory interface on Moodle 4.01 and 4.02 only.
     *
     * @return bool
     */
    public function supports_recursion() {
        return false;
    }

    /**
     * Declared by the lock_factory interface on Moodle 4.01 and 4.02 only.
     *
     * @param lock $lock The lock to extend.
     * @param int $maxlifetime Seconds to extend it by, ignored.
     * @return bool Always false: nothing was ever granted.
     */
    public function extend_lock(lock $lock, $maxlifetime = 86400) {
        return false;
    }

    /**
     * Never grant the lock.
     *
     * @param string $resource The lock key.
     * @param int $timeout Seconds the caller is willing to wait, ignored.
     * @param int $maxlifetime Seconds the lock may live, ignored.
     * @return bool Always false.
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        return false;
    }

    /**
     * Nothing was ever granted, so nothing can be released.
     *
     * @param lock $lock The lock to release.
     * @return bool
     */
    public function release_lock(lock $lock) {
        return false;
    }
}
