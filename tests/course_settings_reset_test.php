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

use mod_interactivevideo\form\quicksettings_form;
use mod_interactivevideo\form\reset_form;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Resetting activities to the course defaults when the settings cache is cold.
 *
 * aligncenter is in no shipped site default, so a value of 1 can only have come from the course row.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reset_form::class)]
#[CoversClass(quicksettings_form::class)]
final class course_settings_reset_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $cm;

    /**
     * A course with one activity whose display options are off, and course settings enabled.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');
        $this->course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_instance([
            'course' => $this->course->id,
            'displayoptions' => json_encode(['aligncenter' => 0]),
        ]);
        $this->cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
    }

    /**
     * Save course defaults that centre the activity, and leave the settings cache cold.
     *
     * @return void
     */
    private function save_course_defaults(): void {
        global $DB;
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $this->course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'displayoptions' => json_encode(['aligncenter' => 1, 'theme' => '']),
            'extendedcompletion' => '[]',
        ]);
        \cache::make('mod_interactivevideo', 'interactivevideo_settings')->purge();
    }

    /**
     * Submit the bulk reset of the appearance and behaviour settings for the activity.
     *
     * @param array|null $answer What the form answered, set here.
     * @return array The stored display options afterwards.
     */
    private function bulk_reset(?array &$answer = null): array {
        global $DB;
        $submitted = reset_form::mock_ajax_submit([
            'courseid' => $this->course->id,
            'cmids' => (string) $this->cm->id,
            'action' => 'reset',
            'resetappearance' => 1,
            'resetbehavior' => 1,
            'resetpasswordprotected' => 0,
            'resetintro' => 0,
            'showdescriptiononheader' => 0,
            'displayasstartscreen' => 0,
            'showdescription' => 0,
        ]);
        $form = new reset_form(null, null, 'post', '', null, true, $submitted, true);
        $form->set_data_for_dynamic_submission();
        $this->assertTrue($form->is_validated());
        // The form definition reads the settings too and warms the cache; the submission must not need that.
        \cache::make('mod_interactivevideo', 'interactivevideo_settings')->purge();
        $answer = $form->process_dynamic_submission();
        return json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $this->cm->instance]), true);
    }

    /**
     * A cold cache still resets to the course's saved defaults, not to the site's.
     *
     * @return void
     */
    public function test_the_bulk_reset_reads_the_course_row_on_a_cold_cache(): void {
        $this->save_course_defaults();
        $this->assertSame(1, (int) $this->bulk_reset()['aligncenter']);
    }

    /**
     * With no course row, the site defaults apply, including the options no site default lists.
     *
     * Run under --fail-on-warning, an unguarded read of an option the site defaults omit fails it.
     *
     * @return void
     */
    public function test_the_bulk_reset_falls_back_to_the_site_defaults_without_a_course_row(): void {
        set_config('defaultappearance', 'darkmode', 'mod_interactivevideo');
        set_config('defaultbehavior', 'autoplay', 'mod_interactivevideo');
        $options = $this->bulk_reset();
        $this->assertSame(1, (int) $options['darkmode']);
        $this->assertSame(0, (int) $options['aligncenter']);
        $this->assertSame(0, (int) $options['beforecompletionbehavior']['preventseeking']);
    }

    /**
     * The quick settings' reset loads the course's saved defaults on a cold cache.
     *
     * @return void
     */
    public function test_the_quick_settings_reset_reads_the_course_row_on_a_cold_cache(): void {
        $this->save_course_defaults();
        $submitted = quicksettings_form::mock_ajax_submit(['cmid' => $this->cm->id, 'action' => 'reset']);
        $form = new quicksettings_form(null, null, 'post', '', null, true, $submitted, true);
        $form->set_data_for_dynamic_submission();
        $mform = (new \ReflectionProperty($form, '_form'))->getValue($form);
        $this->assertEquals(1, $mform->_defaultValues['aligncenter']);
    }

    /**
     * The bulk reset shows an uploaded poster and leaves the video's own poster address in the activity.
     *
     * @return void
     */
    public function test_the_bulk_reset_stores_no_address_of_the_uploaded_poster(): void {
        global $DB;
        $poster = 'https://example.com/thumbnail.jpg';
        $DB->update_record('interactivevideo', (object) [
            'id' => $this->cm->instance,
            'posterimage' => $poster,
            'displayoptions' => json_encode(['usecustomposterimage' => 1]),
        ]);
        rebuild_course_cache($this->course->id, true);
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($this->cm->id)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'posterimage',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'own.png',
        ], 'an image');
        $answer = null;
        $options = $this->bulk_reset($answer);

        $this->assertSame(1, (int) $options['usecustomposterimage'], 'control: the poster is still the uploaded one');
        $this->assertStringContainsString('/posterimage/0/own.png', $answer[0]->posterimage, 'control: the table shows it');
        $this->assertSame($poster, $DB->get_field('interactivevideo', 'posterimage', ['id' => $this->cm->instance]));
    }
}
