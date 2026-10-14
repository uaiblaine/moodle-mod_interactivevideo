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
 * An event observer that records which completion locks were held when the event was raised.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class completion_lock_probe {
    /** @var array One entry per observed event: the completion lock keys held at that moment. */
    public static $seen = [];

    /**
     * Record the completion locks held now.
     *
     * @param \core\event\base $event The event.
     * @return void
     */
    public static function observe(\core\event\base $event): void {
        self::$seen[] = array_values(array_filter(array_keys(tracking_lock_factory::$held), function ($key) {
            return strpos($key, 'completion_') === 0;
        }));
    }
}
