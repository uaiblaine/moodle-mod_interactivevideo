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

use mod_interactivevideo\form\base_form;
use mod_interactivevideo\local\contenttype_activation;
use mod_interactivevideo\tests\fixtures\own_save_form;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once(__DIR__ . '/fixtures/own_save_form.php');

/**
 * Every content type form refuses to save a type the site may not use, its own save included.
 *
 * Several content types write the row themselves and never reach the parent's save; all of them start from
 * get_data(), which is where the type is checked. The fixture has that shape.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(base_form::class)]
final class base_form_type_check_test extends \advanced_testcase {
    /** @var \stdClass The activity. */
    private $instance;

    /** @var \stdClass Its course module. */
    private $cm;

    /** @var \stdClass A richtext interaction of the activity. */
    private $item;

    /**
     * An activity with a richtext interaction, and its editing teacher.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $generator->enable_bundled_contenttypes();
        $course = $this->getDataGenerator()->create_course();
        $this->instance = $generator->create_instance(['course' => $course->id]);
        $this->cm = get_coursemodule_from_instance('interactivevideo', $this->instance->id, 0, false, MUST_EXIST);
        $this->item = $generator->create_item($this->instance, ['type' => 'richtext', 'title' => 'Stored']);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
    }

    /**
     * Build a form the way core_form_dynamic_form does.
     *
     * @param string $class The form class the browser names.
     * @param array $data The form data.
     * @return \core_form\dynamic_form
     */
    private function build(string $class, array $data): \core_form\dynamic_form {
        return new $class(null, null, 'post', '', null, true, $data, true);
    }

    /**
     * The data of a save, as the editor posts it, marked submitted for the class and put in $_POST.
     *
     * @param string $class The form class.
     * @param int $id The interaction, 0 to create one.
     * @param array $fields Values that differ from a plain save.
     * @return array
     */
    private function submission(string $class, int $id, array $fields = []): array {
        $data = $fields + [
            'id' => $id,
            'annotationid' => (int) $this->instance->id,
            'contextid' => (int) \context_module::instance($this->cm->id)->id,
            'cmid' => (int) $this->cm->id,
            'courseid' => (int) $this->instance->course,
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
        $data['_qf__' . str_replace('\\', '_', $class)] = 1;
        $class::mock_submit($data);
        return $data;
    }

    /**
     * Mark richtext's content type as paid, with no activation: the type is locked.
     *
     * @return void
     */
    private function lock_richtext(): void {
        set_config(contenttype_activation::CONFIG_PAIDCOMPONENTS, 'ivplugin_richtext', 'mod_interactivevideo');
        $this->assertFalse(contenttype_activation::is_usable('ivplugin_richtext'), 'fixture: richtext is locked');
    }

    /**
     * A form that saves on its own cannot save an interaction whose type is locked; opening it still works.
     *
     * The control saves the same submission before the type is locked.
     *
     * @return void
     */
    public function test_a_form_saving_on_its_own_refuses_a_locked_type(): void {
        global $DB;

        // Control: the fixture's own save writes while the type is usable.
        $submitted = $this->submission(own_save_form::class, (int) $this->item->id, ['title' => 'First save']);
        $this->build(own_save_form::class, $submitted)->process_dynamic_submission();
        $this->assertSame('First save', $DB->get_field('interactivevideo_items', 'title', ['id' => $this->item->id]));

        $this->lock_richtext();

        // Opening the interaction is the display leg: built, filled, and nothing submitted.
        $opened = $this->build(own_save_form::class, ['id' => (int) $this->item->id]);
        $opened->set_data_for_dynamic_submission();
        $this->assertInstanceOf(own_save_form::class, $opened);

        $submitted = $this->submission(own_save_form::class, (int) $this->item->id, ['title' => 'Second save']);
        try {
            $this->build(own_save_form::class, $submitted)->process_dynamic_submission();
            $this->fail('An interaction of a locked type was saved.');
        } catch (\moodle_exception $e) {
            $this->assertSame('contenttypenotusable', $e->errorcode);
        }
        $this->assertSame('First save', $DB->get_field('interactivevideo_items', 'title', ['id' => $this->item->id]));
    }

    /**
     * A form no enabled content type declares cannot create an interaction, which would be stored with no type.
     *
     * The control creates one with the registered richtext form.
     *
     * @return void
     */
    public function test_a_form_no_type_declares_cannot_create(): void {
        global $DB;
        $before = $DB->count_records('interactivevideo_items', ['annotationid' => $this->instance->id]);

        $submitted = $this->submission(own_save_form::class, 0, ['title' => 'Untyped']);
        try {
            $this->build(own_save_form::class, $submitted)->process_dynamic_submission();
            $this->fail('An interaction was created with no type.');
        } catch (\moodle_exception $e) {
            $this->assertSame('contenttypeunknown', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('interactivevideo_items', ['title' => 'Untyped']));
        $this->assertFalse($DB->record_exists('interactivevideo_items', ['type' => '']));

        // Control: the form richtext declares creates one.
        $submitted = $this->submission(\ivplugin_richtext\form::class, 0, ['title' => 'Typed']);
        $this->build(\ivplugin_richtext\form::class, $submitted)->process_dynamic_submission();
        $this->assertSame($before + 1, $DB->count_records('interactivevideo_items', ['annotationid' => $this->instance->id]));
        $this->assertSame('richtext', $DB->get_field('interactivevideo_items', 'type', ['title' => 'Typed']));
    }

    /**
     * The submitted data carries the id of the row the form was opened for, never the posted one.
     *
     * @return void
     */
    public function test_the_submitted_id_is_the_opened_row(): void {
        $submitted = $this->submission(\ivplugin_richtext\form::class, -7);
        $data = $this->build(\ivplugin_richtext\form::class, $submitted)->get_data();
        $this->assertNotNull($data, 'control: the submission validates');
        $this->assertSame(0, $data->id);

        $submitted = $this->submission(\ivplugin_richtext\form::class, (int) $this->item->id);
        $data = $this->build(\ivplugin_richtext\form::class, $submitted)->get_data();
        $this->assertSame((int) $this->item->id, $data->id);
    }
}
