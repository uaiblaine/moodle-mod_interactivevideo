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

namespace ivplugin_contentbank;

use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * The player markup names this plugin as the H5P tracking component and leaves the rest alone.
 *
 * @package    ivplugin_contentbank
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(main::class, 'get_contentbank_content')]
final class view_content_test extends \advanced_testcase {
    /**
     * A file name containing the word "component" survives; the iframe's bare component key is filled in.
     *
     * @return void
     */
    public function test_only_the_component_query_key_is_rewritten(): void {
        global $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => file_get_unused_draft_itemid(),
            'filepath' => '/',
            'filename' => 'component-card.h5p',
        ], $CFG->dirroot . '/h5p/tests/fixtures/greeting-card.h5p');
        $content = (new \core_contentbank\contentbank())->create_content_from_file($coursecontext, (int) $USER->id, $file);

        $html = main::get_contentbank_content($content->get_id(), $coursecontext->id);

        $this->assertMatchesRegularExpression(
            '~<iframe[^>]*src="[^"]*[?;]component=mod_interactivevideo"~',
            $html,
            'control: the tracking component is set'
        );
        $this->assertStringContainsString('component-card.h5p', $html);
        $this->assertSame(1, substr_count($html, 'component=mod_interactivevideo'), $html);
    }
}
