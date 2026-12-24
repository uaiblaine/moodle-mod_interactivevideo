<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo\tests\fixtures;

/**
 * The database, with a callback run once after the first call of one method on one table.
 *
 * It stands for what another request does between two statements of the code under test, where no event marks the
 * place. Put it in $DB for the call under test only, and the real one back in a finally.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class interleaving_database {
    /** @var \moodle_database The real database. */
    private $db;

    /** @var string The method to wait for. */
    private $method;

    /** @var string The table it is called on. */
    private $table;

    /** @var callable|null What runs after it, once; null when it has run. */
    public $run;

    /**
     * Wrap the database.
     *
     * @param \moodle_database $db The real database.
     * @param string $method The method to wait for.
     * @param string $table The table it is called on.
     * @param callable $run What runs after it, once.
     */
    public function __construct(\moodle_database $db, string $method, string $table, callable $run) {
        $this->db = $db;
        $this->method = $method;
        $this->table = $table;
        $this->run = $run;
    }

    /**
     * Pass a call on, and run the callback after the one it waits for.
     *
     * @param string $name The method.
     * @param array $arguments Its arguments.
     * @return mixed What the database answered.
     */
    public function __call(string $name, array $arguments) {
        $answer = $this->db->$name(...$arguments);
        if ($this->run && $name === $this->method && ($arguments[0] ?? null) === $this->table) {
            $run = $this->run;
            $this->run = null;
            $run();
        }
        return $answer;
    }
}
