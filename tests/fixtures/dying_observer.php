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

/**
 * An event observer that ends the request while armed, standing for a request that dies after a commit.
 *
 * It throws an \Error, which core's event manager does not catch (it catches \Exception), so the
 * failure leaves the code that raised the event as a timeout or a restart would. The manager keeps
 * believing it is dispatching afterwards; call \core\event\manager::phpunit_reset() to start the next
 * "request".
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dying_observer {
    /** @var bool Whether the next observed event ends the request. */
    public static $armed = false;

    /**
     * End the request while armed.
     *
     * @param \core\event\base $event The event.
     * @return void
     * @throws \Error While armed.
     */
    public static function observe(\core\event\base $event): void {
        if (self::$armed) {
            throw new \Error('the request died after the commit');
        }
    }
}
