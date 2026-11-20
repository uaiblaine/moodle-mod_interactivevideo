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

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Importing interactions whose content type this site does not enable.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'import_annotations')]
final class import_annotations_test extends \advanced_testcase {
    /**
     * Import the given source rows from one activity into another of a second course.
     *
     * @param array $rows Source rows, as ajax.php re-reads them.
     * @param \stdClass $source The source instance.
     * @param \stdClass $target The target instance.
     * @return array The copied rows.
     */
    private function import(array $rows, \stdClass $source, \stdClass $target): array {
        $sourcecm = get_coursemodule_from_instance('interactivevideo', $source->id, 0, false, MUST_EXIST);
        $targetcm = get_coursemodule_from_instance('interactivevideo', $target->id, 0, false, MUST_EXIST);
        return \interactivevideo_util::import_annotations(
            (int) $sourcecm->course,
            (int) $targetcm->course,
            (int) $targetcm->id,
            (int) $sourcecm->id,
            (int) $target->id,
            array_map(fn($row) => (array) $row, $rows),
            \context_module::instance($targetcm->id)->id,
            \context_module::instance($sourcecm->id)->id
        );
    }

    /**
     * A row of a type outside the enabled map refuses the whole import before anything is inserted.
     *
     * The control imports the enabled row alone, so the refusal is the unknown row's doing.
     */
    public function test_an_unknown_type_refuses_the_import_before_any_insert(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $ivgenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $source = $ivgenerator->create_instance(['course' => $generator->create_course()->id]);
        $target = $ivgenerator->create_instance(['course' => $generator->create_course()->id]);
        $known = $ivgenerator->create_item($source, ['type' => 'richtext']);
        $unknown = $ivgenerator->create_item($source, ['type' => 'nosuchtype']);

        try {
            $this->import([$known, $unknown], $source, $target);
            $this->fail('An import with a type outside the enabled map was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('contenttypeunknown', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('interactivevideo_items', ['annotationid' => $target->id]));

        $copied = $this->import([$known], $source, $target);
        $this->assertCount(1, $copied);
        $this->assertSame(1, $DB->count_records('interactivevideo_items', ['annotationid' => $target->id]));
    }
}
