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
#[CoversMethod(\ivplugin_contentbank\main::class, 'copy')]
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
        global $PAGE;
        // The import sets the page context, which a second import in one test may not change.
        $PAGE = new \moodle_page();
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
        // Content types installed beside this plugin may give a new activity rows of their own.
        $existing = $DB->count_records('interactivevideo_items', ['annotationid' => $target->id]);

        try {
            $this->import([$known, $unknown], $source, $target);
            $this->fail('An import with a type outside the enabled map was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('contenttypeunknown', $e->errorcode);
        }
        $this->assertSame($existing, $DB->count_records('interactivevideo_items', ['annotationid' => $target->id]));

        $copied = $this->import([$known], $source, $target);
        $this->assertCount(1, $copied);
        $this->assertSame($existing + 1, $DB->count_records('interactivevideo_items', ['annotationid' => $target->id]));
    }

    /**
     * An H5P item in a course's content bank, created from core's fixture.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $author Its author, who must be the current user.
     * @return int The item id.
     */
    private function create_h5p(\stdClass $course, \stdClass $author): int {
        global $CFG;
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => \context_user::instance($author->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => file_get_unused_draft_itemid(),
            'filepath' => '/',
            'filename' => 'greeting-card.h5p',
        ], $CFG->dirroot . '/h5p/tests/fixtures/greeting-card.h5p');
        $content = (new \core_contentbank\contentbank())->create_content_from_file(
            \context_course::instance($course->id),
            (int) $author->id,
            $file
        );
        return (int) $content->get_id();
    }

    /**
     * A content bank interaction copied into another course gets a copy of its item, or no item at all.
     *
     * The control copies an item the teacher may add to the destination bank, which arrives as a new item
     * there. A deleted item, and an item the teacher may not add to the destination bank, leave the new
     * interaction with no contentid rather than the source course's.
     *
     * @return void
     */
    public function test_a_failed_content_bank_copy_leaves_no_contentid(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $ivgenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $course = $generator->create_course();
        $source = $ivgenerator->create_instance(['course' => $course->id]);
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $contentid = $this->create_h5p($course, $teacher);
        $deletedid = $this->create_h5p($course, $teacher);
        $item = $ivgenerator->create_item($source, ['type' => 'contentbank', 'title' => 'kept', 'contentid' => $contentid]);
        $deleted = $ivgenerator->create_item($source, ['type' => 'contentbank', 'title' => 'gone', 'contentid' => $deletedid]);
        $DB->delete_records('contentbank_content', ['id' => $deletedid]);

        $copy = function () use ($generator, $ivgenerator, $teacher, $source, $item, $deleted): array {
            $destination = $generator->create_course();
            $generator->enrol_user($teacher->id, $destination->id, 'editingteacher');
            $target = $ivgenerator->create_instance(['course' => $destination->id]);
            \cache::make('core', 'contentbank_context_extensions')->purge();
            $this->import([$item, $deleted], $source, $target);
            return [$destination, $target];
        };
        $links = function (\stdClass $target) use ($DB): array {
            return $DB->get_records_menu(
                'interactivevideo_items',
                ['annotationid' => $target->id, 'type' => 'contentbank'],
                '',
                'title, contentid'
            );
        };

        [$destination, $target] = $copy();
        $copied = $links($target);
        $this->assertNotEquals($contentid, $copied['kept'], 'control: the item is copied, not linked');
        $this->assertEquals(
            \context_course::instance($destination->id)->id,
            $DB->get_field('contentbank_content', 'contextid', ['id' => $copied['kept']], MUST_EXIST),
            'control: the copy lives in the destination course'
        );
        $this->assertNull($copied['gone'], 'a deleted item leaves no contentid');

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/contentbank:upload', CAP_PROHIBIT, $roleid, \context_system::instance()->id, true);
        // The source course keeps the capability: only the destination's bank is refused.
        assign_capability('moodle/contentbank:upload', CAP_ALLOW, $roleid, \context_course::instance($course->id)->id, true);
        $before = $DB->count_records('contentbank_content');
        [, $target] = $copy();
        $this->assertNull($links($target)['kept'], 'an item the teacher may not add to the destination leaves no contentid');
        $this->assertSame($before, $DB->count_records('contentbank_content'), 'and nothing is created there');
    }
}
