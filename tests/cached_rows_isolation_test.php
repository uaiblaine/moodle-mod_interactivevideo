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
 * Readers that change what they read from a cache work on a copy.
 *
 * The item list and the course settings are cached with static acceleration and simple data, so a cache read
 * in a request hands out the cached object itself: a reader that writes to it changes what every later reader
 * of the request sees, formatted titles and form values included.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'get_items')]
#[CoversClass(\mod_interactivevideo\form\settings_form::class)]
final class cached_rows_isolation_test extends \advanced_testcase {
    /**
     * get_items() formats each title on a copy; the cached row keeps none.
     *
     * Change that must make it fail: set formattedtitle on the cached row again.
     *
     * @return void
     */
    public function test_get_items_leaves_the_cached_rows_alone(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $course->id]);
        $context = \context_module::instance(get_coursemodule_from_instance('interactivevideo', $instance->id)->id);
        $item = $generator->create_item($instance, ['title' => 'A & B']);

        \interactivevideo_util::get_cached_items($instance->id);
        $items = \interactivevideo_util::get_items($instance->id, $context->id);
        $this->assertSame('A &amp; B', $items[$item->id]->formattedtitle, 'control: the reader got its titles');

        $cached = \interactivevideo_util::get_cached_items($instance->id);
        $this->assertObjectNotHasProperty('formattedtitle', $cached[$item->id]);
    }

    /**
     * Opening the course settings form leaves the cached settings as the database holds them.
     *
     * The form turns the end screen text into an editor value and adds the context and the user; on the cached
     * object, the next drag-and-drop in the request would read an array as the end screen text. Both ways the
     * form finds the settings are covered: in the cache, and in the database on a miss, which it then caches.
     * Change that must make it fail: fill in the cached object rather than a copy, on either way.
     *
     * @return void
     */
    public function test_the_settings_form_leaves_the_cached_settings_alone(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (['primed' => true, 'miss' => false] as $case => $primed) {
            $course = $this->getDataGenerator()->create_course();
            $DB->insert_record('interactivevideo_settings', (object) [
                'courseid' => $course->id,
                'timecreated' => time(),
                'timemodified' => time(),
                'endscreentext' => '<p>Well done</p>',
                'extendedcompletion' => '[]',
                'displayoptions' => json_encode(['showdescription' => 0]),
            ]);
            if ($primed) {
                \interactivevideo_util::get_course_settings((int) $course->id);
            }

            $form = new \mod_interactivevideo\form\settings_form(
                null,
                null,
                'post',
                '',
                null,
                true,
                ['courseid' => $course->id],
                true
            );
            $form->set_data_for_dynamic_submission();
            $property = new \ReflectionProperty($form, '_form');
            $defaults = $property->getValue($form)->_defaultValues;
            $this->assertIsArray($defaults['endscreentext'] ?? null, "{$case}: control: the form was given the editor value");

            $settings = \interactivevideo_util::get_course_settings((int) $course->id);
            $this->assertSame('<p>Well done</p>', $settings->endscreentext, "{$case}: the cached text was replaced");
            $this->assertObjectNotHasProperty('contextid', $settings, "{$case}: the form's values reached the cache");
        }
    }

    /**
     * Saving the course settings hands back a copy of what it cached.
     *
     * The control is the cached value itself, which must be the one the save wrote.
     * Change that must make it fail: return the object given to the cache.
     *
     * @return void
     */
    public function test_saving_the_settings_returns_a_copy_of_the_cached_row(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $form = new class (
            null,
            null,
            'post',
            '',
            null,
            true,
            ['courseid' => $course->id],
            true
        ) extends \mod_interactivevideo\form\settings_form {
            /** @var \stdClass Stands in for the submitted values. */
            public $stubbeddata;

            /**
             * Return the stubbed submission instead of parsing a real one.
             *
             * @return \stdClass The stubbed submitted values.
             */
            public function get_data() {
                return $this->stubbeddata;
            }
        };
        $form->stubbeddata = (object) [
            'posterimagefile' => 0,
            'showdescription' => 0,
            'source' => 'url',
            'completionview' => 0,
            'grade' => 100,
            'gradepass' => 0,
            'gradecat' => 0,
            'completionusegrade' => 0,
            'endscreentext' => ['text' => '<p>Saved</p>', 'format' => FORMAT_HTML, 'itemid' => 0],
            'displayasstartscreen' => 0,
            'completionpercentage' => 0,
            'watchtillend' => 0,
        ];

        $saved = $form->process_dynamic_submission();
        $saved->endscreentext = 'changed by the caller';

        $cached = \cache::make('mod_interactivevideo', 'interactivevideo_settings')->get((int) $course->id);
        $this->assertIsObject($cached, 'control: the save cached the settings');
        $this->assertSame('<p>Saved</p>', $cached->endscreentext, 'the caller changed the cached settings');
    }
}
