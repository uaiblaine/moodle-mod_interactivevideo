<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo;

use mod_interactivevideo\form\quicksettings_form;
use mod_interactivevideo\form\settings_form;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/calendar/lib.php');

/**
 * Saving a settings form as it was opened changes no stored text and deletes no file.
 *
 * The form is opened, rendered and posted back with what its own controls hold, the editors' draft areas included: a
 * draft id the test prepared would hide an editor that was given none.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(quicksettings_form::class)]
#[CoversClass(settings_form::class)]
final class form_file_areas_test extends \advanced_testcase {
    /**
     * Store a file in one of the plugin's areas.
     *
     * @param \context $context The context.
     * @param string $area The file area.
     * @param string $name The file name.
     * @return void
     */
    private function store(\context $context, string $area, string $name): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => $area,
            'itemid' => 0,
            'filepath' => '/',
            'filename' => $name,
        ], "$area $name");
    }

    /**
     * Open a form, render it, and post it back with the values of its controls.
     *
     * @param string $class The form.
     * @param array $args What the dialogue opens it with.
     * @param array $changes Control name => value the user changes.
     * @return mixed What the form answers.
     */
    private function open_and_save(string $class, array $args, array $changes = []) {
        global $PAGE;
        $PAGE->set_url('/');
        $form = new $class(null, null, 'post', '', [], true, $args, false);
        $form->set_data_for_dynamic_submission();
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $form->render());
        $xpath = new \DOMXPath($document);
        $pairs = [];
        foreach ($xpath->query('//input[@name] | //textarea[@name] | //select[@name]') as $control) {
            $name = $control->getAttribute('name');
            $type = $control->getAttribute('type');
            if (in_array($type, ['checkbox', 'radio'], true) && !$control->hasAttribute('checked')) {
                continue;
            }
            if (in_array($type, ['submit', 'button'], true)) {
                continue;
            }
            if ($control->nodeName === 'select') {
                $options = $xpath->query('.//option[@selected]', $control);
                $option = $options->item(0) ?? $xpath->query('.//option', $control)->item(0);
                $value = $option ? $option->getAttribute('value') : '';
            } else {
                $value = $control->nodeName === 'textarea' ? $control->textContent : $control->getAttribute('value');
            }
            $pairs[] = urlencode($name) . '=' . urlencode($value);
        }
        parse_str(implode('&', $pairs), $posted);
        $_POST['sesskey'] = sesskey();
        try {
            $form = new $class(null, null, 'post', '', [], true, array_replace($posted, $changes), true);
            $this->assertTrue($form->is_validated(), 'precondition: the form accepts what it rendered');
            return $form->process_dynamic_submission();
        } finally {
            unset($_POST['sesskey']);
        }
    }

    /**
     * The names of the files of an area.
     *
     * @param \context $context The context.
     * @param string $area The file area.
     * @return string[]
     */
    private function files(\context $context, string $area): array {
        $files = get_file_storage()->get_area_files($context->id, 'mod_interactivevideo', $area, 0, 'filename', false);
        return array_values(array_map(fn($file) => $file->get_filename(), $files));
    }

    /**
     * Quick settings keep the files and the relative addresses of the end screen and of the description.
     */
    public function test_the_quick_settings_keep_the_end_screen(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $course->id, 'name' => 'Before']);
        $context = \context_module::instance($instance->cmid);
        $text = '<p><img src="@@PLUGINFILE@@/used.png" alt="used"></p>';
        $DB->update_record('interactivevideo', (object) ['id' => $instance->id, 'intro' => $text, 'endscreentext' => $text]);
        foreach (['intro', 'endscreentext'] as $area) {
            $this->store($context, $area, 'used.png');
            $this->store($context, $area, 'unused.png');
        }
        rebuild_course_cache($course->id, true);

        $this->open_and_save(
            quicksettings_form::class,
            ['cmid' => $instance->cmid, 'contextid' => $context->id, 'courseid' => $course->id, 'origin' => 'view'],
            ['name' => 'After']
        );

        $row = $DB->get_record('interactivevideo', ['id' => $instance->id]);
        $this->assertSame('After', $row->name, 'control: the form was saved');
        foreach (['endscreentext', 'intro'] as $area) {
            $this->assertStringContainsString('@@PLUGINFILE@@/used.png', $row->$area, $area);
            $this->assertStringNotContainsString('pluginfile.php', $row->$area, $area);
            $this->assertSame(['unused.png', 'used.png'], $this->files($context, $area), $area);
        }
    }

    /**
     * The course defaults keep a file of the default end screen its text does not name.
     */
    public function test_the_course_defaults_keep_the_end_screen(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $course->id,
            'timecreated' => 1,
            'timemodified' => 1,
            'completionpercentage' => 0,
            'displayasstartscreen' => 0,
            'endscreentext' => '<p><img src="@@PLUGINFILE@@/used.png" alt="used"></p>',
            'displayoptions' => json_encode(['theme' => '', 'showdescription' => 0]),
            'extendedcompletion' => '[]',
        ]);
        $this->store($context, 'endscreentext', 'used.png');
        $this->store($context, 'endscreentext', 'unused.png');

        $this->open_and_save(settings_form::class, ['courseid' => $course->id, 'contextid' => $context->id]);

        $row = $DB->get_record('interactivevideo_settings', ['courseid' => $course->id]);
        $this->assertGreaterThan(1, (int) $row->timemodified, 'control: the form was saved');
        $this->assertStringContainsString('@@PLUGINFILE@@/used.png', $row->endscreentext);
        $this->assertSame(['unused.png', 'used.png'], $this->files($context, 'endscreentext'));
    }

    /**
     * Renaming in the quick settings renames the grade item and the calendar event, says so once, and leaves grades alone.
     */
    public function test_a_rename_reaches_the_gradebook_and_the_calendar(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->enablecompletion = 1;
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_instance([
            'course' => $course->id,
            'name' => 'Lesson 1',
            'grade' => 100,
            'completion' => COMPLETION_TRACKING_MANUAL,
            'completionexpected' => time() + DAYSECS,
        ]);
        \core_completion\api::update_completion_date_event(
            $instance->cmid,
            'interactivevideo',
            $instance->id,
            time() + DAYSECS
        );
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        grade_update('mod/interactivevideo', $course->id, 'mod', 'interactivevideo', $instance->id, 0, (object) [
            'userid' => $student->id,
            'rawgrade' => 40,
        ]);
        $item = ['itemtype' => 'mod', 'itemmodule' => 'interactivevideo', 'iteminstance' => $instance->id, 'itemnumber' => 0];
        $event = ['modulename' => 'interactivevideo', 'instance' => $instance->id];
        $this->assertSame('Lesson 1', $DB->get_field('grade_items', 'itemname', $item), 'precondition');
        $this->assertStringContainsString('Lesson 1', $DB->get_field('event', 'name', $event), 'precondition');
        $args = ['cmid' => $instance->cmid, 'courseid' => $course->id, 'origin' => 'view'];
        $updated = fn($sink) => count(array_filter(
            $sink->get_events(),
            fn($raised) => $raised instanceof \core\event\course_module_updated
                && (int) $raised->objectid === (int) $instance->cmid && $raised->other['name'] === 'Lesson 2'
        ));

        $sink = $this->redirectEvents();
        $this->open_and_save(quicksettings_form::class, $args, ['name' => 'Lesson 2']);

        $this->assertSame(1, $updated($sink));
        $this->assertSame('Lesson 2', $DB->get_field('grade_items', 'itemname', $item));
        $this->assertStringContainsString('Lesson 2', $DB->get_field('event', 'name', $event));
        $grades = grade_get_grades($course->id, 'mod', 'interactivevideo', $instance->id, $student->id);
        $this->assertEquals(40, $grades->items[0]->grades[$student->id]->grade, 'a rename is no reason to compute grades again');

        // A save that renames nothing is an update too.
        $sink->clear();
        \course_modinfo::clear_instance_cache();
        $this->open_and_save(quicksettings_form::class, $args);
        $this->assertSame(1, $updated($sink));
    }
}
