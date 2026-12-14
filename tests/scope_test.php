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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Tests that interactions can only be reached through the activity they belong to.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_util::require_item_in_context
 * @covers     \interactivevideo_util::get_item
 * @covers     \interactivevideo_util::get_items
 * @covers     \interactivevideo_util::copy_item
 * @covers     \interactivevideo_util::quick_edit_field
 * @covers     \interactivevideo_util::override_completion_xp
 * @covers     \interactivevideo_util::import_annotations
 * @covers     \mod_interactivevideo\form\base_form::get_data
 * @covers     \mod_interactivevideo\form\bulk_upload_form::get_data
 *
 * Metadata in this docblock rather than in attributes: this branch supports Moodle 4.5, whose moodle-cs leg
 * cannot read attributes and warns once per test method.
 */
final class scope_test extends \advanced_testcase {
    /**
     * Build a course with an interactivevideo activity and one rich text interaction.
     *
     * @return array [course, instance, cm, context, item]
     */
    private function setup_activity(): array {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $course->id]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $item = $generator->create_item($instance, ['type' => 'richtext', 'title' => 'Secret', 'content' => 'answer']);
        return [$course, $instance, $cm, $context, $item];
    }

    /**
     * An item can be read through its own activity only.
     */
    public function test_get_item_is_scoped(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, , , $context, $item] = $this->setup_activity();
        [, , , $othercontext] = $this->setup_activity();

        $this->assertEquals($item->id, \interactivevideo_util::get_item($item->id, $context->id)->id);
        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::get_item($item->id, $othercontext->id);
    }

    /**
     * An activity's items can be listed through its own context only.
     */
    public function test_get_items_is_scoped(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, $instance, , $context] = $this->setup_activity();
        [, , , $othercontext] = $this->setup_activity();

        global $DB;
        $expected = $DB->count_records('interactivevideo_items', ['annotationid' => $instance->id]);
        $this->assertCount($expected, \interactivevideo_util::get_items($instance->id, $context->id));
        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::get_items($instance->id, $othercontext->id);
    }

    /**
     * Copying only works for an item of the same activity, and the copy stays there.
     */
    public function test_copy_item_is_scoped(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [, $instance, , $context, $item] = $this->setup_activity();
        [, , , $othercontext] = $this->setup_activity();

        $copy = \interactivevideo_util::copy_item($item->id, $context->id, 5);
        $this->assertEquals($context->id, $DB->get_field('interactivevideo_items', 'contextid', ['id' => $copy->id]));
        $this->assertEquals($instance->id, $copy->annotationid);

        $before = $DB->count_records('interactivevideo_items');
        try {
            \interactivevideo_util::copy_item($item->id, $othercontext->id, 5);
            $this->fail('An item was copied through another activity.');
        } catch (\moodle_exception $e) {
            $this->assertEquals($before, $DB->count_records('interactivevideo_items'));
        }
    }

    /**
     * Quick edit cannot reach another activity's item or move an item.
     */
    public function test_quick_edit_field_is_scoped(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [, , , $context, $item] = $this->setup_activity();
        [, $otherinstance, , $othercontext] = $this->setup_activity();

        $edited = \interactivevideo_util::quick_edit_field($item->id, 'title', 'Renamed', $context->id);
        $this->assertEquals('Renamed', $edited->title);

        try {
            \interactivevideo_util::quick_edit_field($item->id, 'title', 'Hijacked', $othercontext->id);
            $this->fail('An item was edited through another activity.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('Renamed', $DB->get_field('interactivevideo_items', 'title', ['id' => $item->id]));
        }

        foreach (['annotationid', 'contextid', 'cmid', 'courseid', 'type', 'id'] as $field) {
            try {
                \interactivevideo_util::quick_edit_field($item->id, $field, $otherinstance->id, $context->id);
                $this->fail("The $field column was edited.");
            } catch (\invalid_parameter_exception $e) {
                $stored = $DB->get_field('interactivevideo_items', 'annotationid', ['id' => $item->id]);
                $this->assertEquals($item->annotationid, $stored);
            }
        }
    }

    /**
     * XP can only be overridden on a completion record of the same activity.
     */
    public function test_override_completion_xp_is_scoped(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [, $instance, , $context, $item] = $this->setup_activity();
        [, , , $othercontext] = $this->setup_activity();
        $completionid = $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instance->id,
            'userid' => $this->getDataGenerator()->create_user()->id,
            'timecreated' => time(),
            'completeditems' => json_encode([(string) $item->id]),
            'completiondetails' => json_encode([json_encode(['id' => $item->id, 'xp' => 10])]),
            'xp' => 10,
        ]);

        try {
            \interactivevideo_util::override_completion_xp($completionid, $item->id, 0, $othercontext->id, 0);
            $this->fail('A completion record was overridden through another activity.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidcoursemodule', $e->errorcode);
            $this->assertEquals(10, (float) $DB->get_field('interactivevideo_completion', 'xp', ['id' => $completionid]));
        }

        // Control: the same override through the record's own activity is accepted and writes.
        \interactivevideo_util::override_completion_xp($completionid, $item->id, 0, $context->id, 0);
        $this->assertEquals(0, (float) $DB->get_field('interactivevideo_completion', 'xp', ['id' => $completionid]));
    }

    /**
     * Import needs edit rights in the source activity, reads the source from the database
     * and always lands in the destination context.
     *
     * Of the submitted fields only the title, the timestamp and the XP are kept: the import dialogue and
     * the paste flow let the author retitle, re-time and re-score each interaction (upstream keeps the
     * first two only; this fork keeps the re-score it already took).
     */
    public function test_import_annotations_uses_source_rows(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, $context] = $this->setup_activity();
        [$sourcecourse, , , $sourcecontext, $sourceitem] = $this->setup_activity();
        [, , , , $hiddenitem] = $this->setup_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->getDataGenerator()->enrol_user($teacher->id, $sourcecourse->id, 'editingteacher');
        get_file_storage()->create_file_from_string([
            'contextid' => $sourcecontext->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'content',
            'itemid' => $sourceitem->id,
            'filepath' => '/',
            'filename' => 'image.txt',
        ], 'source file');
        $this->setUser($teacher);

        $copied = \interactivevideo_util::import_annotations(0, 0, 0, 0, 0, [[
            'id' => $sourceitem->id,
            'title' => 'Imported',
            'content' => 'forged',
            'contextid' => $sourcecontext->id,
            'annotationid' => 999,
            'xp' => 999,
        ]], $context->id, 0);

        $this->assertCount(1, $copied);
        $record = $DB->get_record('interactivevideo_items', ['id' => $copied[0]->id], '*', MUST_EXIST);
        $this->assertEquals($context->id, $record->contextid);
        $this->assertEquals($instance->id, $record->annotationid);
        $this->assertEquals($cm->id, $record->cmid);
        $this->assertEquals('Imported', $record->title);
        $this->assertEquals('answer', $record->content);
        $this->assertEquals(999, (int) $record->xp);
        $files = get_file_storage()->get_area_files($context->id, 'mod_interactivevideo', 'content', $record->id, 'id', false);
        $this->assertCount(1, $files);

        /* The teacher cannot import from a course they cannot edit, and nothing is written. Not being enrolled
           there, they are refused by require_import_source_access()'s course entry before its capability check. */
        $before = $DB->count_records('interactivevideo_items');
        try {
            \interactivevideo_util::import_annotations(0, 0, 0, 0, 0, [['id' => $hiddenitem->id]], $context->id, 0);
            $this->fail('An interaction was imported from an activity the teacher cannot edit.');
        } catch (\require_login_exception $e) {
            $this->assertEquals($before, $DB->count_records('interactivevideo_items'));
        }
    }

    /**
     * Submit the rich text form for an activity.
     *
     * @param array $data The submitted values.
     * @return \stdClass|null
     */
    private function form_data(array $data) {
        $formdata = \ivplugin_richtext\form::mock_ajax_submit($data);
        $form = new \ivplugin_richtext\form(null, null, 'post', '', [], true, $formdata, true);
        $form->set_data_for_dynamic_submission();
        return $form->get_data();
    }

    /**
     * The item form saves into the activity it names, whatever context, course and module it posts.
     *
     * This fork's form takes its activity from the posted annotationid (or, editing, from the item's row) and
     * forces every other id from it; the posted contextid is never read. Upstream's version of this case named the
     * activity by the posted context instead.
     */
    public function test_base_form_ids_come_from_the_named_activity(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $instance, $cm, $context] = $this->setup_activity();
        [$othercourse, , $othercm, $othercontext] = $this->setup_activity();

        $data = $this->form_data([
            'id' => 0,
            'contextid' => $othercontext->id,
            'courseid' => $othercourse->id,
            'cmid' => $othercm->id,
            'annotationid' => $instance->id,
            'type' => 'richtext',
            'title' => 'New',
            'timestamp' => 2,
            'content' => ['text' => 'Body', 'format' => FORMAT_HTML, 'itemid' => 0],
        ]);

        $this->assertNotNull($data);
        $this->assertEquals($context->id, $data->contextid);
        $this->assertEquals($cm->id, $data->cmid);
        $this->assertEquals($course->id, $data->courseid);
        $this->assertEquals($instance->id, $data->annotationid);
    }

    /**
     * The upload form imports into the course module it names, whatever context, course and instance it posts.
     */
    public function test_bulk_upload_ids_come_from_the_named_course_module(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $instance, $cm, $context] = $this->setup_activity();
        [$othercourse, $otherinstance, , $othercontext] = $this->setup_activity();
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => 'items.ivz',
        ], 'zip');

        $formdata = \mod_interactivevideo\form\bulk_upload_form::mock_ajax_submit([
            'contextid' => $othercontext->id,
            'id' => $cm->id,
            'courseid' => $othercourse->id,
            'annotationid' => $otherinstance->id,
            'prevent' => '',
            'annotations' => $draftid,
        ]);
        $form = new \mod_interactivevideo\form\bulk_upload_form(null, null, 'post', '', [], true, $formdata, true);
        $form->set_data_for_dynamic_submission();
        $data = $form->get_data();

        $this->assertNotNull($data);
        $this->assertEquals($context->id, $data->contextid);
        $this->assertEquals($cm->id, $data->id);
        $this->assertEquals($course->id, $data->courseid);
        $this->assertEquals($instance->id, $data->annotationid);
    }

    /**
     * Editing, the item's own row decides the activity: a posted context of another activity cannot move it there.
     *
     * Upstream refuses such a request; this fork never reads the posted context, so the save stays in the item's
     * activity, where check_access_for_dynamic_submission() requires the edit capability
     * ({@see \mod_interactivevideo\dynamic_form_context_test::test_base_form_editing_takes_its_target_from_the_row()}).
     */
    public function test_base_form_keeps_an_item_in_its_own_activity(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, , , $context] = $this->setup_activity();
        [$othercourse, $otherinstance, $othercm, $othercontext, $otheritem] = $this->setup_activity();

        $data = $this->form_data([
            'id' => $otheritem->id,
            'contextid' => $context->id,
            'type' => 'richtext',
            'title' => 'Overwrite',
            'timestamp' => 2,
            'content' => ['text' => 'Body', 'format' => FORMAT_HTML, 'itemid' => 0],
        ]);

        $this->assertNotNull($data);
        $this->assertEquals($otheritem->id, $data->id);
        $this->assertEquals($othercontext->id, $data->contextid);
        $this->assertEquals($othercm->id, $data->cmid);
        $this->assertEquals($othercourse->id, $data->courseid);
        $this->assertEquals($otherinstance->id, $data->annotationid);
    }
}
