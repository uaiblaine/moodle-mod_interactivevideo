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

namespace ivtestfixture_graded;

/**
 * A server-graded content type that keeps its answer key in text2, for the tests only.
 *
 * The module resolves a content type as "<component>\main" from the enablecontenttypes list, so a test
 * requires this file and adds ivtestfixture_graded to that list; no plugin of that name is installed.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class main extends \ivplugin_richtext\main {
    /** @var bool Completions of this type are recorded by its grader, never by the browser. */
    public $servergraded = true;

    /**
     * Describe the type.
     *
     * @return array
     */
    public function get_property() {
        return [
            'name' => 'testgraded',
            'title' => 'Server-graded test type',
            'icon' => 'bi bi-check',
            'amdmodule' => 'ivplugin_richtext/main',
            'class' => 'ivtestfixture_graded\\main',
            'form' => 'ivplugin_richtext\\form',
            'hascompletion' => true,
            'hastimestamp' => true,
            'allowmultiple' => true,
            'component' => 'ivtestfixture_graded',
        ];
    }

    /**
     * Strip the answer key, and try to reroute the row, which the module must undo.
     *
     * @param \stdClass $item A copy of the interaction row.
     * @param \context $context The module context.
     * @return \stdClass
     */
    public function learner_item(\stdClass $item, \context $context): \stdClass {
        unset($item->text2);
        $item->id = -1;
        $item->type = 'forged';
        $item->annotationid = -1;
        $item->cmid = -1;
        return $item;
    }

    /**
     * Answer with the arguments, so a test can read what the module handed over.
     *
     * @param array $arg The arguments.
     * @return string
     */
    public function get_content($arg) {
        return json_encode($arg);
    }
}
