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
 * A lock factory that grants every lock and remembers what was asked of it.
 *
 * The budget a caller is willing to wait is invisible from outside: a lock that is free arrives at
 * once whatever the timeout, and one that is held cannot be produced by a single-threaded test. So
 * the only way to prove that the learner's save asks for a shorter wait than a teacher's delete is
 * to record the argument, which is what this does. Locks are still granted and must still be
 * released, so the code under test runs to completion exactly as it would in production.
 *
 * Point $CFG->lock_factory at this class name, call reset(), exercise the path, then read requests().
 *
 * The interface is not the same on every branch this plugin supports: 4.01 and 4.02 also declare
 * supports_recursion() and extend_lock(), which 4.03 dropped. A class that implements only what the
 * newest branch requires is a fatal error at load on the oldest two — and it would be raised by the
 * test file itself, so the whole PHPUnit leg dies rather than one test failing. Both are implemented
 * here; on the branches that no longer declare them they are simply unused public methods.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_lock_factory implements lock_factory {
    /** @var array Every get_lock() call, in order, as ['resource' => string, 'timeout' => int]. */
    protected static $requests = [];

    /**
     * Build the factory.
     *
     * @param string $type The prefix core passes for the lock namespace.
     */
    public function __construct($type) {
        // The type is irrelevant: every key is granted.
    }

    /**
     * Forget everything recorded so far.
     *
     * Core builds a fresh factory per get_lock_factory() call, so the log has to live on the class
     * rather than the instance, and a test that does not clear it first would read another test's
     * calls.
     *
     * @return void
     */
    public static function reset() {
        self::$requests = [];
    }

    /**
     * Every lock that was asked for, in the order it was asked for.
     *
     * @return array List of ['resource' => string, 'timeout' => int].
     */
    public static function requests() {
        return self::$requests;
    }

    /**
     * The timeouts asked for the given lock key, in order.
     *
     * @param string $resource The lock key, as get_completion_lock() builds it.
     * @return array The timeout of each request for that key.
     */
    public static function timeouts_for($resource) {
        $found = [];
        foreach (self::$requests as $request) {
            if ($request['resource'] === $resource) {
                $found[] = $request['timeout'];
            }
        }
        return $found;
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
     * Timeouts are recorded rather than honoured, because nothing here ever waits.
     *
     * @return bool
     */
    public function supports_timeout() {
        return true;
    }

    /**
     * Nothing is held, so nothing needs auto-releasing.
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
     * @return bool Always true: nothing constrains the lifetime here.
     */
    public function extend_lock(lock $lock, $maxlifetime = 86400) {
        return true;
    }

    /**
     * Record the request and grant it.
     *
     * @param string $resource The lock key.
     * @param int $timeout Seconds the caller is willing to wait. This is what the test is after.
     * @param int $maxlifetime Seconds the lock may live, ignored.
     * @return lock Always a lock.
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        self::$requests[] = [
            'resource' => $resource,
            'timeout' => $timeout,
        ];
        return new lock($resource, $this);
    }

    /**
     * Release a lock. Nothing was held, so there is nothing to undo.
     *
     * @param lock $lock The lock to release.
     * @return bool
     */
    public function release_lock(lock $lock) {
        return true;
    }
}
