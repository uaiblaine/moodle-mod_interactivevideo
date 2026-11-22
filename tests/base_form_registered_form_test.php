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
use mod_interactivevideo\tests\fixtures\retyping_form;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once(__DIR__ . '/fixtures/retyping_form.php');

/**
 * Which form class may write an interaction, and what the shared save writes after a content type's get_data().
 *
 * The browser names the form class core_form_dynamic_form builds. An existing interaction is opened only by the
 * form its type's content type registers, base_form itself by nobody, and the row and type written are the
 * authorised ones whatever a subclass's get_data() returned.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(base_form::class)]
final class base_form_registered_form_test extends \advanced_testcase {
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
        $this->item = $generator->create_item($this->instance, ['type' => 'richtext', 'completiontracking' => 'none']);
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
     * The data of a save of the interaction, as the editor posts it.
     *
     * @param string $class The form class, whose submission marker the data carries.
     * @param array $fields Values that differ from a plain save.
     * @return array
     */
    private function submission(string $class, array $fields = []): array {
        $data = $fields + [
            'id' => (int) $this->item->id,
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
        return $data;
    }

    /**
     * Assert that building a form is refused as core refuses a form class.
     *
     * @param string $class The form class.
     * @param array $data The form data.
     * @param string $message What was built when it was not refused.
     * @return void
     */
    private function assert_refused(string $class, array $data, string $message): void {
        try {
            $this->build($class, $data);
            $this->fail($message);
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissionform', $e->errorcode, $message);
        }
    }

    /**
     * The form of another type cannot open an interaction; the richtext form still edits its own.
     *
     * iframe is an enabled, usable type with a form of its own, so the refusal is about the class, not the type.
     *
     * @return void
     */
    public function test_only_the_form_of_the_rows_type_edits_it(): void {
        global $DB;
        \interactivevideo_util::require_usable_type('iframe');

        $this->assert_refused(
            \ivplugin_iframe\form::class,
            ['id' => (int) $this->item->id, 'annotationid' => (int) $this->instance->id],
            'The iframe form opened a richtext interaction.'
        );

        // Control: the registered form opens and saves the same row.
        $submitted = $this->submission(\ivplugin_richtext\form::class, ['title' => 'Edited']);
        \ivplugin_richtext\form::mock_submit($submitted);
        $this->build(\ivplugin_richtext\form::class, $submitted)->process_dynamic_submission();
        $row = $DB->get_record('interactivevideo_items', ['id' => $this->item->id], '*', MUST_EXIST);
        $this->assertSame('Edited', $row->title);
        $this->assertSame('richtext', $row->type);
    }

    /**
     * base_form itself, which declares no field, is refused on edit and on create.
     *
     * @return void
     */
    public function test_base_form_itself_is_refused(): void {
        $this->assert_refused(
            base_form::class,
            ['id' => (int) $this->item->id, 'annotationid' => (int) $this->instance->id],
            'base_form opened an interaction.'
        );
        $this->assert_refused(
            base_form::class,
            ['id' => 0, 'annotationid' => (int) $this->instance->id],
            'base_form was built to create an interaction.'
        );

        // Control: a content type's form is built for the same new interaction.
        $this->assertInstanceOf(
            \ivplugin_richtext\form::class,
            $this->build(\ivplugin_richtext\form::class, ['id' => 0, 'annotationid' => (int) $this->instance->id])
        );
    }

    /**
     * The shared save writes the row and type that were authorised, whatever the subclass's get_data() returned.
     *
     * The fixture's get_data() names another row of the same activity and the iframe type after the parent's ran.
     *
     * @return void
     */
    public function test_the_save_pins_the_row_and_type_after_the_subclass(): void {
        global $DB;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $other = $generator->create_item($this->instance, ['type' => 'richtext', 'title' => 'Other']);
        retyping_form::$otherid = (int) $other->id;

        $submitted = $this->submission(retyping_form::class);
        retyping_form::mock_submit($submitted);
        $form = $this->build(retyping_form::class, $submitted);
        // Control: the fixture really returns the other row and type, so the save below has something to undo.
        $data = $form->get_data();
        $this->assertSame((int) $other->id, (int) $data->id);
        $this->assertSame('iframe', $data->type);

        $form->process_dynamic_submission();

        $row = $DB->get_record('interactivevideo_items', ['id' => $this->item->id], '*', MUST_EXIST);
        $this->assertSame('Written by the fixture', $row->title, 'the authorised row was not written');
        $this->assertSame('richtext', $row->type, 'the row was retyped');
        $otherrow = $DB->get_record('interactivevideo_items', ['id' => $other->id], '*', MUST_EXIST);
        $this->assertSame('Other', $otherrow->title, 'another row was written');
        $this->assertSame('richtext', $otherrow->type);
    }
}
