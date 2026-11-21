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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The interaction form takes no id, context or type from what the browser posts.
 *
 * Two channels carry them: the hidden inputs, and the advanced JSON the editor sends on the display
 * leg, whose keys used to be merged over the derived values. Each test pairs the refusal with a
 * control showing the same call does what the author meant.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\form\base_form::class)]
#[CoversClass(\ivplugin_richtext\form::class)]
#[CoversMethod(\ivplugin_richtext\helper::class, 'prepare_editor_data')]
final class base_form_client_values_test extends \advanced_testcase {
    /** @var \stdClass The activity the actor edits. */
    private $own;

    /** @var \stdClass An activity in a course the actor has no role in. */
    private $foreign;

    /**
     * Two activities in two courses, and an editing teacher of the first only.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $owncourse = $generator->create_course();
        $foreigncourse = $generator->create_course();
        $this->own = $this->create_activity((int) $owncourse->id);
        $this->foreign = $this->create_activity((int) $foreigncourse->id);
        $teacher = $generator->create_and_enrol($owncourse, 'editingteacher');
        $this->setUser($teacher);
    }

    /**
     * An activity with one richtext interaction that has an audio file in its itext1 area.
     *
     * @param int $courseid The course.
     * @return \stdClass instance, context and item, plus the audio file's name.
     */
    private function create_activity(int $courseid): \stdClass {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $courseid]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $item = $generator->create_item($instance, ['type' => 'richtext', 'completiontracking' => 'none', 'xp' => 0]);
        $filename = 'audio' . $instance->id . '.mp3';
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'itext1',
            'itemid' => $item->id,
            'filepath' => '/',
            'filename' => $filename,
        ], 'audio bytes');
        return (object) [
            'instance' => $instance,
            'cm' => $cm,
            'context' => $context,
            'item' => $item,
            'filename' => $filename,
        ];
    }

    /**
     * Build the richtext form the way core_form_dynamic_form does.
     *
     * @param array $data The form data the browser sends.
     * @return \ivplugin_richtext\form
     */
    private function build(array $data): \ivplugin_richtext\form {
        return new \ivplugin_richtext\form(null, null, 'post', '', null, true, $data, true);
    }

    /**
     * The file names in a draft area of the current user.
     *
     * @param int $draftid The draft item id.
     * @return string[]
     */
    private function draft_filenames(int $draftid): array {
        global $USER;
        $files = get_file_storage()->get_area_files(
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftid,
            'filename',
            false
        );
        return array_values(array_map(fn($file) => $file->get_filename(), $files));
    }

    /**
     * The advanced JSON cannot point the draft area at another activity's interaction.
     *
     * The editor opens its own interaction while the JSON names the foreign one's id and context: the
     * draft area must hold the own audio file (the control) and not the foreign one.
     *
     * @return void
     */
    public function test_advanced_json_cannot_name_the_files_copied_into_the_draft_area(): void {
        $forged = json_encode([
            'id' => (int) $this->foreign->item->id,
            'contextid' => (int) $this->foreign->context->id,
            'annotationid' => (int) $this->foreign->instance->id,
            'cmid' => (int) $this->foreign->cm->id,
            'courseid' => (int) $this->foreign->instance->course,
            'type' => 'iframe',
            'autolaunch' => 0,
        ]);
        $form = $this->build([
            'id' => (int) $this->own->item->id,
            'annotationid' => (int) $this->own->instance->id,
            'advanced' => $forged,
        ]);

        $data = $form->set_data_default();

        $this->assertSame((int) $this->own->item->id, (int) $data->id);
        $this->assertSame((int) $this->own->context->id, (int) $data->contextid);
        $this->assertSame((int) $this->own->instance->id, (int) $data->annotationid);
        $this->assertSame((int) $this->own->cm->id, (int) $data->cmid);
        $this->assertSame((int) $this->own->instance->course, (int) $data->courseid);
        $this->assertSame('richtext', $data->type);
        // Control: the JSON was read, so the keys above were refused rather than never merged.
        $this->assertSame(0, (int) $data->autolaunch);

        $data = \ivplugin_richtext\helper::prepare_editor_data($data, 'mod_interactivevideo', $form);
        $names = $this->draft_filenames((int) $data->audiofile);
        $this->assertContains($this->own->filename, $names, 'the own audio file is missing from the draft area');
        $this->assertNotContains($this->foreign->filename, $names, 'a foreign interaction\'s file was copied');
    }

    /**
     * Submit the richtext form as the editor's save does.
     *
     * @param array $fields Values that differ from a plain save of the own interaction.
     * @return \stdClass What process_dynamic_submission() returned.
     */
    private function submit(array $fields): \stdClass {
        $submitted = $fields + [
            'id' => (int) $this->own->item->id,
            'annotationid' => (int) $this->own->instance->id,
            'contextid' => (int) $this->own->context->id,
            'cmid' => (int) $this->own->cm->id,
            'courseid' => (int) $this->own->instance->course,
            'type' => 'richtext',
            'title' => 'Saved title',
            'content' => ['text' => '<p>Body</p>', 'format' => FORMAT_HTML, 'itemid' => 0],
            'audiofile' => 0,
            'intg1' => 0,
            'completiontracking' => 'none',
            'xp' => 0,
            'displayoptions' => 'popup',
            'timestamp' => 5.0,
            'hascompletion' => 0,
            'start' => '00:00:00.00',
            'end' => '00:00:10.00',
            'timestampassist' => '00:00:05.00',
        ];
        $submitted['_qf__ivplugin_richtext_form'] = 1;
        \ivplugin_richtext\form::mock_submit($submitted);
        return $this->build($submitted)->process_dynamic_submission();
    }

    /**
     * Saving an existing interaction keeps its stored type, whatever type is posted.
     *
     * The control is the title, saved by the same submission, and a forged type the site would
     * accept: iframe is an enabled, usable type.
     *
     * @return void
     */
    public function test_a_forged_type_is_ignored_on_edit(): void {
        global $DB;
        \interactivevideo_util::require_usable_type('iframe');

        $saved = $this->submit(['type' => 'iframe', 'title' => 'Renamed']);

        $row = $DB->get_record('interactivevideo_items', ['id' => $this->own->item->id], '*', MUST_EXIST);
        $this->assertSame('Renamed', $row->title, 'the submission did not save');
        $this->assertSame('richtext', $row->type, 'the posted type was written');
        $this->assertSame('richtext', $saved->type);
    }

    /**
     * Creating an interaction takes the type of the form class.
     *
     * @return void
     */
    public function test_a_new_interaction_takes_the_type_of_its_form(): void {
        global $DB;
        $saved = $this->submit(['id' => 0, 'type' => 'iframe']);

        $this->assertNotEquals((int) $this->own->item->id, (int) $saved->id);
        $this->assertSame('richtext', $DB->get_field('interactivevideo_items', 'type', ['id' => $saved->id]));
    }

    /**
     * The richtext save refuses a type the site may not use, as the parent's save does.
     *
     * With richtext disabled no enabled content type declares this form, so its type is empty and the
     * save must stop before writing. The control is the same submission with richtext enabled.
     *
     * @return void
     */
    public function test_the_richtext_save_refuses_an_unusable_type(): void {
        global $DB;
        $enabled = (string) get_config('mod_interactivevideo', 'enablecontenttypes');
        set_config('enablecontenttypes', 'ivplugin_iframe', 'mod_interactivevideo');
        $count = $DB->count_records('interactivevideo_items');

        try {
            $this->submit(['id' => 0, 'title' => 'Refused']);
            $this->fail('A disabled type was saved');
        } catch (\moodle_exception $e) {
            $this->assertSame('contenttypeunknown', $e->errorcode);
        }
        $this->assertSame($count, $DB->count_records('interactivevideo_items'), 'a row was written');

        // Control: enabled again, the same submission is saved.
        set_config('enablecontenttypes', $enabled, 'mod_interactivevideo');
        $saved = $this->submit(['id' => 0, 'title' => 'Accepted']);
        $this->assertSame('Accepted', $DB->get_field('interactivevideo_items', 'title', ['id' => $saved->id]));
    }

    /**
     * The richtext save drops the activity's cached interaction list.
     *
     * @return void
     */
    public function test_the_richtext_save_invalidates_the_items_cache(): void {
        $instanceid = (int) $this->own->instance->id;
        $itemid = (int) $this->own->item->id;
        // Control: the cache is warm with the old title before the save.
        $this->assertSame('Test interaction', \interactivevideo_util::get_cached_items($instanceid)[$itemid]->title);

        $this->submit(['title' => 'Fresh title']);

        $this->assertSame('Fresh title', \interactivevideo_util::get_cached_items($instanceid)[$itemid]->title);
    }
}
