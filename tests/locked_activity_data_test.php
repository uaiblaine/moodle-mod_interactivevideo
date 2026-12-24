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

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/course/externallib.php');

/**
 * What core's course contents service says of an activity that is still closed to the learner.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_get_coursemodule_info')]
#[CoversFunction('interactivevideo_cm_info_dynamic')]
final class locked_activity_data_test extends \advanced_testcase {
    /**
     * A learner the activity is closed for reads neither its video, its end screen nor its description.
     */
    public function test_a_locked_activity_publishes_no_video_end_screen_or_description(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->enableavailability = 1;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student');
        $fields = [
            'course' => $course->id,
            'videourl' => 'https://example.com/secret.mp4?password=hush',
            'type' => 'html5video',
            'intro' => 'What the video is about',
        ];
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $locked = $plugingenerator->create_instance($fields);
        $open = $plugingenerator->create_instance($fields);
        foreach ([$locked, $open] as $instance) {
            $DB->set_field('interactivevideo', 'endscreentext', 'The answer is 42', ['id' => $instance->id]);
        }
        $DB->set_field('course_modules', 'availability', json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]],
            'showc' => [true],
        ]), ['id' => $locked->cmid]);
        rebuild_course_cache($course->id, true);

        $this->setUser($student);
        $modules = [];
        foreach (\core_course_external::get_course_contents($course->id) as $section) {
            foreach ($section['modules'] as $module) {
                $modules[$module['id']] = (object) $module;
            }
        }

        $this->assertFalse($modules[$locked->cmid]->uservisible, 'precondition: listed, and closed');
        $this->assertTrue($modules[$open->cmid]->uservisible, 'control');
        $lockeddata = json_decode($modules[$locked->cmid]->customdata);
        $opendata = json_decode($modules[$open->cmid]->customdata);
        $this->assertSame('What the video is about', $opendata->intro, 'control: the open activity says what it is about');
        $this->assertSame('', $lockeddata->intro);
        $this->assertSame($opendata->displayoptions, $lockeddata->displayoptions, 'control: the rest is published');
        foreach ([$locked->cmid, $open->cmid] as $cmid) {
            $this->assertStringNotContainsString('secret.mp4', $modules[$cmid]->customdata);
            $this->assertStringNotContainsString('The answer is 42', $modules[$cmid]->customdata);
        }
    }
}
