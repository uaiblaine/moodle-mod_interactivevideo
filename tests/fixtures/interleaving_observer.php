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
 * An event observer that runs a callback once, standing for a request that lands between two steps of another.
 *
 * Point an event at observe() with \core\event\manager::phpunit_replace_observers() and set the callback:
 * progress_updated is raised once a save has released the completion lock and before it writes the grade, and
 * user_graded while the grade is being written.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class interleaving_observer {
    /** @var callable|null What the next observed event runs, once. */
    public static $run = null;

    /** @var array The locks held at each user_graded event, one list of keys per event. */
    public static $held = [];

    /**
     * Run the callback, once.
     *
     * @param \core\event\base $event The event.
     * @return void
     */
    public static function observe(\core\event\base $event): void {
        $run = self::$run;
        self::$run = null;
        if ($run) {
            $run();
        }
    }

    /**
     * Note the locks held while a grade is written.
     *
     * @param \core\event\base $event The event.
     * @return void
     */
    public static function note_locks(\core\event\base $event): void {
        self::$held[] = array_keys(tracking_lock_factory::$held);
    }
}
