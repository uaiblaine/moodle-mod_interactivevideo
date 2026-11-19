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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Tests for the events the destructive actions emit.
 *
 * The point of these is that a malformed event class is not a quiet problem: core validates on
 * create(), so a missing required value or an unset relateduserid turns a working delete into a
 * coding_exception. Each class is created, triggered and read back here, which is what the ajax
 * endpoints do at runtime.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\event\interaction_created::class)]
#[CoversClass(\mod_interactivevideo\event\interaction_updated::class)]
#[CoversClass(\mod_interactivevideo\event\interaction_deleted::class)]
#[CoversClass(\mod_interactivevideo\event\progress_deleted::class)]
#[CoversClass(\mod_interactivevideo\event\xp_overridden::class)]
#[CoversClass(\mod_interactivevideo\event\progress_updated::class)]
final class event_test extends \advanced_testcase {
    /**
     * Create a real interactivevideo activity with its course module.
     *
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and since 2.0 the reachability
           rule drops interactions whose type is not enabled, so enable them the way upstream's own
           generator does or every richtext fixture is unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $course = $this->getDataGenerator()->create_course();
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);

        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $course->id,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => 0,
        ]);
        course_add_cm_to_section($course->id, $cmid, 0, null, 'interactivevideo');

        $instance = (object) [
            'course' => $course->id,
            'name' => 'Interactive video',
            'timecreated' => time(),
            'timemodified' => time(),
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
            'video' => '',
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'starttime' => 0,
            'endtime' => 0,
            'completionpercentage' => 0,
            'grade' => 0,
            'displayoptions' => '{}',
        ];
        $instance->id = $DB->insert_record('interactivevideo', $instance);

        $DB->set_field('course_modules', 'instance', $instance->id, ['id' => $cmid]);
        \context_module::instance($cmid);
        rebuild_course_cache($course->id, true);

        $instance->cmid = $cmid;
        $instance->courseid = $course->id;
        return $instance;
    }

    /**
     * Every event class creates, validates, triggers and describes itself.
     *
     * @return void
     */
    public function test_each_event_triggers_and_describes_itself(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $context = \context_module::instance($video->cmid);
        $teacher = $this->getDataGenerator()->create_user();
        $learner = $this->getDataGenerator()->create_user();
        $this->setUser($teacher);

        $cases = [
            \mod_interactivevideo\event\interaction_created::class => [
                'objectid' => 42,
                'context' => $context,
                'other' => ['sourceitemid' => 7, 'sourceinstanceid' => 3],
            ],
            \mod_interactivevideo\event\interaction_updated::class => [
                'objectid' => 42,
                'context' => $context,
                'other' => ['field' => 'title'],
            ],
            \mod_interactivevideo\event\interaction_deleted::class => [
                'objectid' => 42,
                'context' => $context,
                'other' => ['type' => 'richtext'],
            ],
            \mod_interactivevideo\event\progress_deleted::class => [
                'objectid' => 55,
                'context' => $context,
                'relateduserid' => (int) $learner->id,
            ],
            \mod_interactivevideo\event\xp_overridden::class => [
                'objectid' => 55,
                'context' => $context,
                'relateduserid' => (int) $learner->id,
                'other' => ['itemid' => 42, 'oldxp' => 3.0, 'newxp' => 8.0],
            ],
            \mod_interactivevideo\event\progress_updated::class => [
                'objectid' => 55,
                'context' => $context,
                'relateduserid' => (int) $learner->id,
                'other' => ['itemid' => 42, 'xp' => 8.0],
            ],
        ];

        foreach ($cases as $class => $data) {
            $sink = $this->redirectEvents();
            $class::create($data)->trigger();
            $events = $sink->get_events();
            $sink->close();

            $this->assertCount(1, $events, "$class did not reach the sink");
            $event = reset($events);
            $this->assertInstanceOf($class, $event);
            $this->assertSame((int) $context->id, (int) $event->contextid);
            $this->assertSame((int) $teacher->id, (int) $event->userid);

            // A description that throws would only surface when an admin opened the log report.
            $this->assertNotEmpty($event->get_description());
            $this->assertNotEmpty($class::get_name());
            $this->assertInstanceOf(\moodle_url::class, $event->get_url());
        }
    }

    /**
     * The name of every event resolves to a real string rather than a placeholder.
     *
     * get_name() is only called when someone reads the log, so a missing lang string would sit
     * unnoticed until then and show up as the raw key in brackets.
     *
     * @return void
     */
    public function test_event_names_have_lang_strings(): void {
        $this->resetAfterTest();

        $classes = [
            \mod_interactivevideo\event\interaction_created::class,
            \mod_interactivevideo\event\interaction_updated::class,
            \mod_interactivevideo\event\interaction_deleted::class,
            \mod_interactivevideo\event\progress_deleted::class,
            \mod_interactivevideo\event\progress_updated::class,
            \mod_interactivevideo\event\xp_overridden::class,
        ];

        foreach ($classes as $class) {
            $name = $class::get_name();
            $this->assertStringNotContainsString('[[', $name, "$class has no lang string for its name");
        }
    }

    /**
     * The required values each event declares are actually enforced.
     *
     * Without this the validate_data() overrides would be decoration: an endpoint could omit a value
     * and the log entry would render with a hole in the sentence instead of failing loudly.
     *
     * @return void
     */
    public function test_missing_required_values_are_rejected(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $context = \context_module::instance($video->cmid);
        $this->setUser($this->getDataGenerator()->create_user());

        // The deletion event needs the type, so the log can say what was removed.
        try {
            \mod_interactivevideo\event\interaction_deleted::create([
                'objectid' => 42,
                'context' => $context,
            ]);
            $this->fail('interaction_deleted accepted a payload with no type.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('type', $e->getMessage());
        }

        // The progress event needs the owner, which is the question an audit actually asks.
        try {
            \mod_interactivevideo\event\progress_deleted::create([
                'objectid' => 55,
                'context' => $context,
            ]);
            $this->fail('progress_deleted accepted a payload with no relateduserid.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('relateduserid', $e->getMessage());
        }

        // The XP event needs both values, since the old one is the point of recording it.
        try {
            \mod_interactivevideo\event\xp_overridden::create([
                'objectid' => 55,
                'context' => $context,
                'relateduserid' => 2,
                'other' => ['itemid' => 42, 'newxp' => 8.0],
            ]);
            $this->fail('xp_overridden accepted a payload with no oldxp.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('oldxp', $e->getMessage());
        }
    }
}
