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

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/servergraded_contenttype.php');

/**
 * Tests for the getcontent fragment callback.
 *
 * The callback is reached through core's get_fragment web service, which validates the context the
 * caller supplied and then passes the arguments through untouched. Everything the callback acts on
 * therefore has to come from the stored row: these tests pin that a learner still renders their own
 * interactions, and that the two values the request used to control -- the handler class and the
 * content bank id -- no longer have any effect.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_output_fragment_getcontent')]
final class fragment_getcontent_test extends \advanced_testcase {
    /**
     * Create a real interactivevideo activity with its course module.
     *
     * Mirrors testing_module_generator (precreate the course module, insert the instance, point the
     * course module at it) the same way save_progress_test does, rather than going through the
     * module generator in tests/generator/lib.php: nothing here needs a grade item.
     *
     * @param \stdClass|null $course Course to add the activity to. A new one is created when null.
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(?\stdClass $course = null): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and since 2.0 the reachability
           rule drops interactions whose type is not enabled, so enable them the way upstream's own
           generator does or every richtext fixture is unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $course = $course ?? $this->getDataGenerator()->create_course();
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
     * Insert an interaction belonging to an activity.
     *
     * annotationid is the interactivevideo INSTANCE id, not course_modules.id.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param string $type The interaction type, which selects the handler class.
     * @param array $overrides Column values to override.
     * @return int The new interactivevideo_items id.
     */
    private function create_item(\stdClass $video, string $type = 'richtext', array $overrides = []): int {
        global $DB;

        return (int) $DB->insert_record('interactivevideo_items', (object) array_merge([
            'timecreated' => time(),
            'timemodified' => time(),
            'courseid' => $video->courseid,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'timestamp' => 10.0,
            'title' => 'Interaction',
            'content' => '<p>Stored body</p>',
            'xp' => 0,
            'displayoptions' => 'popup',
            'type' => $type,
            'hascompletion' => 0,
            'completiontracking' => 'manual',
            'contentid' => 0,
            'contextid' => \context_module::instance($video->cmid)->id,
        ], $overrides));
    }

    /**
     * Enrol a fresh student and make them the acting user.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @return \stdClass The student.
     */
    private function login_as_student(\stdClass $video): \stdClass {
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);
        return $student;
    }

    /**
     * A learner still renders an interaction in an activity they are enrolled in.
     *
     * The control for every other test here: without it they would all pass on a callback that
     * refused everything.
     *
     * @return void
     */
    public function test_enrolled_learner_gets_the_content(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video();
        $itemid = $this->create_item($video);
        $this->login_as_student($video);

        $content = interactivevideo_output_fragment_getcontent(['id' => $itemid]);

        $this->assertStringContainsString('Stored body', $content);
    }

    /**
     * The handler class comes from the row's type, not from a posted prop blob.
     *
     * prop is a decoration the editor attaches client-side, never a stored column. Naming a
     * different class in it used to decide what got instantiated.
     *
     * @return void
     */
    public function test_posted_prop_does_not_choose_the_handler(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video();
        $itemid = $this->create_item($video);
        $this->login_as_student($video);

        $content = interactivevideo_output_fragment_getcontent([
            'id' => $itemid,
            'prop' => json_encode(['class' => 'ivplugin_contentbank\\main']),
        ]);

        // Rendered by richtext, which the row asks for, rather than by the class the caller named.
        $this->assertStringContainsString('Stored body', $content);
    }

    /**
     * Values posted alongside the id are discarded in favour of the stored row.
     *
     * contentid is the one that mattered: contentbank's handler fetches whatever id it is handed,
     * with no regard for which course owns it, so a learner could read any item on the site by
     * naming it next to an interaction they could legitimately see. The fixture type echoes the
     * arguments, which is what makes them assertable; a learner gets nothing for an unmapped type.
     *
     * @return void
     */
    public function test_posted_arguments_are_replaced_by_the_row(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext,ivtestfixture_graded', 'mod_interactivevideo');

        $video = $this->create_video();
        $itemid = $this->create_item($video, 'testgraded', ['contentid' => 11]);
        $this->login_as_student($video);
        $modulecontextid = (int) \context_module::instance($video->cmid)->id;

        $content = interactivevideo_output_fragment_getcontent([
            'id' => $itemid,
            'contentid' => 4711,
            'contextid' => 1,
            'content' => '<p>Injected body</p>',
        ]);

        $decoded = json_decode($content, true);
        $this->assertSame(11, (int) $decoded['contentid']);
        $this->assertSame($modulecontextid, (int) $decoded['contextid']);
        $this->assertSame('<p>Stored body</p>', $decoded['content']);
    }

    /**
     * A learner enrolled elsewhere cannot render an interaction from another course.
     *
     * The web service validated whatever context the caller passed, so this is the check that was
     * missing entirely.
     *
     * @return void
     */
    public function test_learner_from_another_course_is_refused(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $target = $this->create_video();
        $itemid = $this->create_item($target);

        // Enrolled in a different course entirely, with no role in the target one.
        $other = $this->create_video();
        $this->login_as_student($other);

        $this->expectException(\moodle_exception::class);
        interactivevideo_output_fragment_getcontent(['id' => $itemid]);
    }

    /**
     * A request naming no interaction is refused rather than reaching the row lookup.
     *
     * @return void
     */
    public function test_missing_id_is_refused(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $this->login_as_student($video);

        $this->expectException(\moodle_exception::class);
        interactivevideo_output_fragment_getcontent(['prop' => json_encode(['class' => 'ivplugin_richtext\\main'])]);
    }

    /**
     * A prop that cannot be decoded is ignored rather than fatal.
     *
     * The callback stopped reading prop, so nothing in it can select a handler any more. What is
     * left to pin is that a value the editor happens to attach -- or a mangled one -- does not
     * abort the render of a row that is otherwise perfectly valid.
     *
     * @return void
     */
    public function test_a_malformed_prop_does_not_stop_the_render(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video();
        $itemid = $this->create_item($video);
        $this->login_as_student($video);

        foreach (['not json', '', 'null', json_encode(['noclass' => 1])] as $prop) {
            $content = interactivevideo_output_fragment_getcontent(['id' => $itemid, 'prop' => $prop]);
            $this->assertStringContainsString('Stored body', $content, 'refused a valid row over its prop');
        }
    }
}
