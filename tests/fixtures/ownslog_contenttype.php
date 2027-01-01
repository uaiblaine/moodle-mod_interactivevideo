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

namespace ivtestfixture_ownslog;

/**
 * A content type that keeps its own records in interactivevideo_log, for the tests only.
 *
 * Resolved as "<component>\main" from the enablecontenttypes list, as the server-graded fixture is: a
 * test requires this file and adds ivtestfixture_ownslog to that list; no plugin of that name is installed.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class main extends \ivplugin_richtext\main {
    /** @var bool Log rows of this type are written through its own services, never by the module's generic writes. */
    public $ownslog = true;

    /**
     * Describe the type.
     *
     * @return array
     */
    public function get_property() {
        return [
            'name' => 'testownslog',
            'title' => 'Log-owning test type',
            'icon' => 'bi bi-check',
            'amdmodule' => 'ivplugin_richtext/main',
            'class' => 'ivtestfixture_ownslog\\main',
            'form' => 'ivplugin_richtext\\form',
            'hascompletion' => true,
            'hastimestamp' => true,
            'allowmultiple' => true,
            'component' => 'ivtestfixture_ownslog',
        ];
    }
}
