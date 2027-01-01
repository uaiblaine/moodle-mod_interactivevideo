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

/**
 * What the editor's import dialogue writes into the page, read from its source: no AMD module runs here.
 *
 * Which rows can be chosen is tested in js/esm/tests/import_rows.test.ts, on Moodle 5.3.
 *
 * Metadata stays in docblocks while the plugin supports 4.5, whose moodle-cs cannot see attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class import_dialogue_test extends \basic_testcase {
    /**
     * The source of the editor module.
     *
     * @return string The source.
     */
    private function editor_source(): string {
        return file_get_contents(dirname(__DIR__) . '/amd/src/editannotation.js');
    }

    /**
     * The shipped bundle was built from the source the other tests read.
     *
     * Change that must make it fail: edit the source and leave the bundle as it was.
     */
    public function test_the_bundle_was_built_from_this_source(): void {
        $map = json_decode(file_get_contents(dirname(__DIR__) . '/amd/build/editannotation.min.js.map'), true);
        $this->assertContains($this->editor_source(), $map['sourcesContent'] ?? []);
    }

    /**
     * Interaction titles, course names and activity names reach the fields through the DOM, never as markup.
     *
     * They belong to other activities and courses, and a quote in one ended the attribute it was written into.
     *
     * Changes that must make it fail: build the title field with `value="${int.title}"`, or an option as
     * `<option value="${course.id}">` or `<option value="${cm.id}">` markup, again.
     */
    public function test_names_reach_the_fields_through_the_dom(): void {
        $source = $this->editor_source();
        $this->assertDoesNotMatchRegularExpression('/value="\$\{\s*int\.title\s*\}"/', $source);
        $this->assertStringContainsString("find('.name').val(int.title)", $source);
        $this->assertDoesNotMatchRegularExpression('/<option[^>]*\$\{\s*(course|cm)\./', $source);
        $this->assertStringContainsString("new Option(\x60\${fullname} (\${course.shortname})\x60, course.id)", $source);
        $this->assertStringContainsString('new Option(name, cm.id)', $source);
    }

    /**
     * No preview is asked for while the activity field is on its placeholder option.
     *
     * Change that must make it fail: drop the early return, so the preview asks for an activity with no id.
     */
    public function test_the_placeholder_opens_no_preview(): void {
        $source = $this->editor_source();
        $start = strpos($source, "root.on('change', '#importcm'");
        $this->assertNotFalse($start);
        $preview = strpos($source, 'view.php?i=', $start);
        $this->assertNotFalse($preview);
        $before = substr($source, $start, $preview - $start);
        $this->assertMatchesRegularExpression('/if \(!\$\(this\)\.val\(\)\) \{\s*return;/', $before);
    }

    /**
     * The list is drawn from the rows that say which interactions this site can import.
     *
     * Change that must make it fail: describe the rows in the dialogue again, where one unknown type emptied the list.
     */
    public function test_the_list_is_drawn_from_the_described_rows(): void {
        $this->assertStringContainsString('interactions = describeRows(interactions,', $this->editor_source());
    }
}
