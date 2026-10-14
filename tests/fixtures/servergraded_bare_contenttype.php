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

namespace ivtestfixture_bare;

/**
 * A server-graded content type that does not extend the base class, so it declares no learner_item().
 *
 * Enabled as ivtestfixture_bare in enablecontenttypes by the tests that require this file.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class main {
    /** @var bool Completions of this type are recorded by its grader, never by the browser. */
    public $servergraded = true;

    /**
     * Whether the type may be used.
     *
     * @return bool
     */
    public function can_used() {
        return true;
    }

    /**
     * Describe the type.
     *
     * @return array
     */
    public function get_property() {
        return [
            'name' => 'testbare',
            'title' => 'Server-graded test type without a projection',
            'amdmodule' => 'ivplugin_richtext/main',
            'class' => 'ivtestfixture_bare\\main',
            'form' => 'ivplugin_richtext\\form',
            'hascompletion' => true,
            'component' => 'ivtestfixture_bare',
        ];
    }
}
