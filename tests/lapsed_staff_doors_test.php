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

use core_external\external_api;
use mod_interactivevideo\local\coursestaff;
use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/fixtures/lapsed_staff_fixtures.php');
require_once(__DIR__ . '/fixtures/servergraded_contenttype.php');

/**
 * The staff doors refuse a teacher whose own enrolment has lapsed, in a course with password-less guest access.
 *
 * The role an enrolment gave survives its suspension or end, so the capability each door asks stays true;
 * can_access_course(..., true), require_login() and validate_context() then admit the teacher as a temporary
 * guest wherever a guest method needs no password. The doors here are the ones that are functions, forms or
 * services, each entered for real; the entry scripts are in {@see lapsed_staff_scripts_test}. Every refusal
 * asserts first that the convenient facts answer yes (the capability, can_access_course()), and is followed by
 * the same call accepted once the enrolment is active again.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\coursestaff
 * @covers     \interactivevideo_util::require_import_source_access
 * @covers     \interactivevideo_util::render_interaction
 * @covers     \interactivevideo_util::manage_list_items
 * @covers     \interactivevideo_util::resolve_target_userid
 * @covers     \interactivevideo_util::require_log_read_access
 * @covers     \mod_interactivevideo\external\get_report_export_chunk
 * @covers     \ivplugin_skipsegment\external\add_skip
 * @covers     \mod_interactivevideo\form\base_form
 * @covers     \mod_interactivevideo\form\bulk_upload_form
 * @covers     \mod_interactivevideo\form\flexbook_upload
 * @covers     \mod_interactivevideo\form\quicksettings_form
 * @covers     \mod_interactivevideo\form\reset_form
 * @covers     \mod_interactivevideo\form\settings_form
 * @covers     \mod_interactivevideo\form\video_upload_form
 * @covers     \interactivevideo_can_access_log_file
 * @covers     \interactivevideo_pluginfile
 * @covers     \interactivevideo_dndupload_handle
 * @covers     \interactivevideo_afterlink
 * @covers     \interactivevideo_extend_settings_navigation
 * @covers     \interactivevideo_extend_navigation_course
 */
final class lapsed_staff_doors_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /** @var string The authoring capability of an activity. */
    private const EDIT = 'mod/interactivevideo:edit';

    /** @var string The capability that reads the learners' report. */
    private const VIEWREPORT = 'mod/interactivevideo:viewreport';

    /**
     * Drop the session key the service calls plant in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * An import does not copy a source activity's interactions out for an editor whose enrolment there lapsed.
     *
     * @return void
     */
    public function test_an_import_source_refuses_a_lapsed_editor_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->create_course();
        $video = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $source->id]);
        $teacher = $this->lapsed_teacher($source, 'mod/interactivevideo:edit');

        $this->assertSame(
            'requireloginerror',
            $this->answer(fn() => \interactivevideo_util::require_import_source_access($video->id))
        );

        $this->reactivate($teacher, $source);
        $this->assertSame(
            'allowed',
            $this->answer(fn() => \interactivevideo_util::require_import_source_access($video->id)),
            'The control: the same editor, enrolled again, may import'
        );
    }

    /**
     * A manager of the category who is not enrolled still imports: viewing the course is a way in as staff.
     *
     * @return void
     */
    public function test_an_import_source_admits_a_category_manager_who_is_not_enrolled(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->create_course();
        $video = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $source->id]);
        $manager = $this->getDataGenerator()->create_user();
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($managerrole, $manager->id, \context_coursecat::instance((int) $source->category)->id);
        $this->setUser($manager);

        $this->assertSame(
            'allowed',
            $this->answer(fn() => \interactivevideo_util::require_import_source_access($video->id))
        );
    }

    /**
     * A course with one interactive video.
     *
     * @return array [\stdClass course, \stdClass instance, \context_module context]
     */
    private function video_course(): array {
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        return [$course, $instance, \context_module::instance($instance->cmid)];
    }

    /**
     * The dynamic forms, each with the capability it asks and the ids its opener sends.
     *
     * @return array [string class, string capability, string[] parameters]
     */
    public static function forms(): array {
        return [
            'interaction' => ['ivplugin_richtext\\form', self::EDIT, ['annotationid' => '{video}', 'contextid' => '{context}']],
            'import package' => ['mod_interactivevideo\\form\\bulk_upload_form', self::EDIT, ['id' => '{cm}']],
            'quick settings' => ['mod_interactivevideo\\form\\quicksettings_form', self::EDIT, ['cmid' => '{cm}']],
            'reset activities' => [
                'mod_interactivevideo\\form\\reset_form', self::EDIT, ['courseid' => '{course}', 'cmids' => '{cm}'],
            ],
            'course settings' => [
                'mod_interactivevideo\\form\\settings_form', 'mod/interactivevideo:manage', ['courseid' => '{course}'],
            ],
            'video file, new activity' => [
                'mod_interactivevideo\\form\\video_upload_form', self::EDIT, ['contextid' => '{coursecontext}'],
            ],
            'video file, stored activity' => [
                'mod_interactivevideo\\form\\video_upload_form', self::EDIT, ['contextid' => '{context}'],
            ],
            'video file, flexbook' => [
                'mod_interactivevideo\\form\\flexbook_upload', 'mod/flexbook:addinstance', ['contextid' => '{coursecontext}'],
            ],
        ];
    }

    /**
     * A dynamic form is not opened for a lapsed teacher: core asks its access before it builds or saves it.
     *
     * Changes that must make it fail: check_access_for_dynamic_submission() of that form asking the capability alone.
     *
     * @dataProvider forms
     * @param string $class The form.
     * @param string $capability The capability it asks.
     * @param array $params What its opener sends.
     * @return void
     */
    public function test_a_form_refuses_a_lapsed_teacher(string $class, string $capability, array $params): void {
        if (!get_capability_info($capability)) {
            // The form serves mod_flexbook's editor; every_staff_door_test holds it where that module is not installed.
            $this->markTestSkipped('mod_flexbook is not installed');
        }
        $this->resetAfterTest();
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        [$course, $instance, $context] = $this->video_course();
        $ids = [
            '{course}' => $course->id,
            '{coursecontext}' => \context_course::instance($course->id)->id,
            '{cm}' => $instance->cmid,
            '{context}' => $context->id,
            '{video}' => $instance->id,
        ];
        $params = array_map(fn($value) => strtr($value, $ids), $params);
        $open = fn() => new $class(null, null, 'post', '', null, true, $params, true);
        $teacher = $this->lapsed_teacher($course, $capability);

        $this->assertSame('requireloginerror', $this->answer($open));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer($open));
    }

    /**
     * The report export's chunk service answers no learner to a lapsed teacher.
     *
     * Changes that must make it fail: the service asking viewreport alone after validate_context().
     *
     * @return void
     */
    public function test_the_export_service_refuses_a_lapsed_teacher(): void {
        $this->resetAfterTest();
        [$course, $instance, $context] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, self::VIEWREPORT, $context);
        $call = function () use ($instance): array {
            $_POST['sesskey'] = sesskey();
            return external_api::call_external_function(
                'mod_interactivevideo_get_report_export_chunk',
                ['instanceid' => (int) $instance->id]
            );
        };

        $refused = $call();
        $this->assertTrue($refused['error']);
        $this->assertSame('requireloginerror', $refused['exception']->errorcode);

        $this->reactivate($teacher, $course);
        $answered = $call();
        $this->assertFalse($answered['error'], json_encode($answered['exception'] ?? null));
    }

    /**
     * The skip segment service adds no interaction for a lapsed teacher.
     *
     * Changes that must make it fail: the service asking the capability alone after validate_context().
     *
     * @return void
     */
    public function test_the_skip_segment_service_refuses_a_lapsed_teacher(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $context] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, self::EDIT, $context);
        $skip = json_encode(['annotationid' => $instance->id, 'timestamp' => 5, 'title' => '10']);
        $add = fn() => \ivplugin_skipsegment\external\add_skip::execute($skip, $context->id);

        $this->assertSame('requireloginerror', $this->answer($add));
        $this->assertSame(0, $DB->count_records('interactivevideo_items', ['annotationid' => $instance->id]));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer($add));
        $this->assertSame(1, $DB->count_records('interactivevideo_items', ['annotationid' => $instance->id]));
    }

    /**
     * An interaction is rendered for a lapsed teacher as for a learner: projected, and never in edit mode.
     *
     * The test type answers with the arguments it was handed, and keeps its answer key in text2. Changes that must
     * make it fail: the projection, or the edit mode, asking the capability alone.
     *
     * @return void
     */
    public function test_an_interaction_is_rendered_for_a_lapsed_teacher_as_for_a_learner(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext,ivtestfixture_graded', 'mod_interactivevideo');
        [$course, $instance, $context] = $this->video_course();
        $item = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($instance, ['type' => 'testgraded', 'text2' => 'the answer key']);
        $teacher = $this->lapsed_teacher($course, self::EDIT, $context);
        $render = function () use ($item): array {
            $_POST['sesskey'] = sesskey();
            $result = external_api::call_external_function(
                'mod_interactivevideo_get_interaction_content',
                ['id' => (int) $item->id, 'editmode' => true]
            );
            $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
            return json_decode($result['data']['html'], true);
        };

        $asguest = $render();
        $this->assertArrayNotHasKey('text2', $asguest);
        $this->assertFalse($asguest['editmode']);

        $this->reactivate($teacher, $course);
        $aseditor = $render();
        $this->assertSame('the answer key', $aseditor['text2']);
        $this->assertTrue($aseditor['editmode']);
    }

    /**
     * The course defaults' files are not served to a lapsed teacher.
     *
     * The control ends at the file that is not stored, the step after the staff rule, so that nothing is sent.
     * Changes that must make it fail: the course-level branch of the file callback asking the capabilities alone.
     *
     * @return void
     */
    public function test_the_course_defaults_files_refuse_a_lapsed_teacher(): void {
        $this->resetAfterTest();
        [$course] = $this->video_course();
        $context = \context_course::instance($course->id);
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');
        // Suppressed: the missing file's status header cannot be sent once PHPUnit has printed.
        $read = fn() => @interactivevideo_pluginfile($course, null, $context, 'endscreentext', ['0', 'absent.png'], false);

        $this->assertSame('requireloginerror', $this->answer($read));

        $this->reactivate($teacher, $course);
        $this->assertSame('filenotfound', $this->answer($read));
    }

    /**
     * A learner's log file is not readable by a lapsed teacher, and their own still is.
     *
     * Changes that must make it fail: the log file gate asking viewreport alone.
     *
     * @return void
     */
    public function test_a_learners_log_file_refuses_a_lapsed_teacher(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $context] = $this->video_course();
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->lapsed_teacher($course, self::VIEWREPORT, $context);
        $log = fn(int $userid) => (int) $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $instance->id,
            'annotationid' => 0,
            'completionid' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $theirs = $log((int) $learner->id);
        $own = $log((int) $teacher->id);

        $this->assertFalse(interactivevideo_can_access_log_file($theirs, $context, $instance->id));
        $this->assertTrue(interactivevideo_can_access_log_file($own, $context, $instance->id));

        $this->reactivate($teacher, $course);
        $this->assertTrue(interactivevideo_can_access_log_file($theirs, $context, $instance->id));
    }

    /**
     * A list of videos dropped on the course creates no activity for a lapsed teacher.
     *
     * Core's drop script enters the course as any page does, then asks its own course capability, which the lapsed
     * role still answers. Changes that must make it fail: the handler trusting that entry.
     *
     * @return void
     */
    public function test_a_dropped_list_refuses_a_lapsed_teacher(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'completion' => 0,
            'completionpercentage' => 0,
            'extendedcompletion' => '',
            'displayoptions' => json_encode(['usecustomposterimage' => 0]),
        ]);
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');
        $this->assertTrue(
            has_capability('moodle/course:manageactivities', \context_course::instance($course->id)),
            'what core asks before it calls the handler'
        );
        $csv = "videourl,type,name,endtime,completion,completionpercentage,grade,gradepass,showdescription,displayasstartscreen\n"
            . "https://example.com/media/lesson.mp4,html5video,Lesson one,60,0,0,0,0,0,0\n";
        $drop = function () use ($course, $csv) {
            [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 0);
            $data->coursemodule = $data->id = add_course_module($data);
            interactivevideo_dndupload_handle(
                (object) ['course' => $course, 'coursemodule' => $data->coursemodule, 'draftitemid' => 0],
                $csv
            );
        };

        $this->assertSame('requireloginerror', $this->answer($drop));
        $this->assertSame(0, $DB->count_records('interactivevideo', ['course' => $course->id]));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer($drop));
        $this->assertSame(1, $DB->count_records('interactivevideo', ['course' => $course->id]));
    }

    /**
     * The course page, its navigation and the activity's navigation offer a lapsed teacher no staff link.
     *
     * Changes that must make it fail: any of the three callbacks asking the capability alone.
     *
     * @return void
     */
    public function test_the_navigation_offers_a_lapsed_teacher_no_staff_link(): void {
        global $PAGE;
        $this->resetAfterTest();
        [$course, $instance, $context] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, self::EDIT, $context);
        $links = function () use ($course, $instance, $context, &$PAGE): array {
            $PAGE = new \moodle_page();
            $PAGE->set_url('/mod/interactivevideo/view.php', ['id' => $instance->cmid]);
            $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
            $PAGE->set_cm($cm, $course);
            $activity = \navigation_node::create('Activity');
            interactivevideo_extend_settings_navigation(new \settings_navigation($PAGE), $activity);
            $coursenode = \navigation_node::create('Course');
            interactivevideo_extend_navigation_course($coursenode, $course, \context_course::instance($course->id));
            return [
                'activity' => $activity->children->count(),
                'course' => $coursenode->children->count(),
                'editor' => str_contains(interactivevideo_afterlink($cm), '/mod/interactivevideo/interactions.php'),
                'report' => str_contains(interactivevideo_afterlink($cm), 'report'),
            ];
        };

        $this->assertSame(['activity' => 0, 'course' => 0, 'editor' => false, 'report' => false], $links());

        $this->reactivate($teacher, $course);
        $this->assertSame(['activity' => 2, 'course' => 1, 'editor' => true, 'report' => true], $links());
    }

    /**
     * The manage page's list names no interaction of an activity to a lapsed teacher.
     *
     * Changes that must make it fail: manage_list_items() asking the capability alone.
     *
     * @return void
     */
    public function test_the_manage_list_gives_a_lapsed_teacher_no_interaction(): void {
        $this->resetAfterTest();
        [$course, $instance, $context] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, self::EDIT, $context);
        $rows = [(object) ['id' => 1]];
        $list = fn() => \interactivevideo_util::manage_list_items(
            get_fast_modinfo($course)->get_cm($instance->cmid),
            $rows
        );

        $this->assertSame([], $list());

        $this->reactivate($teacher, $course);
        $this->assertSame($rows, $list());
    }

    /**
     * The two rules that let a report reader act on somebody else refuse a lapsed teacher, who keeps their own data.
     *
     * Nothing in the module calls them; they are the contract other plugins authorise their callers by. Changes that
     * must make it fail: either rule asking the capability alone.
     *
     * @return void
     */
    public function test_another_users_data_is_refused_to_a_lapsed_teacher(): void {
        $this->resetAfterTest();
        [$course, , $context] = $this->video_course();
        $learner = (int) $this->getDataGenerator()->create_and_enrol($course, 'student')->id;
        $teacher = $this->lapsed_teacher($course, self::VIEWREPORT, $context);
        $target = fn(int $userid) => $this->answer(
            fn() => \interactivevideo_util::resolve_target_userid($context, $userid)
        );
        $logs = fn(int $userid) => $this->answer(
            fn() => \interactivevideo_util::require_log_read_access($context, [$userid])
        );

        $this->assertSame('nopermission', $target($learner));
        $this->assertSame('requireloginerror', $logs($learner));
        $this->assertSame('allowed', $target((int) $teacher->id));
        $this->assertSame('allowed', $logs((int) $teacher->id));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $target($learner));
        $this->assertSame('allowed', $logs($learner));
    }

    /**
     * The predicate keeps a hidden course from a teacher without moodle/course:viewhiddencourses.
     *
     * @return void
     */
    public function test_a_hidden_course_is_entered_only_by_who_may_see_it(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['visible' => 0]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $this->assertTrue(is_enrolled(\context_course::instance($course->id), null, '', true));
        $this->assertFalse(coursestaff::enters($course), 'an active learner cannot see a hidden course');

        $editor = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($editor);
        $this->assertTrue(coursestaff::enters($course), 'an editing teacher sees a hidden course');
        $this->assertTrue((bool) $DB->record_exists('course', ['id' => $course->id, 'visible' => 0]));
    }

    /**
     * No production code decides with can_access_course(): a staff decision asks coursestaff::enters().
     *
     * Read from PHP's own tokens, so a comment naming the function does not count.
     *
     * @return void
     */
    public function test_no_production_code_calls_can_access_course(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || preg_match('~^(tests|vendor|node_modules)/|/tests/~', $relative)) {
                continue;
            }
            foreach (\PhpToken::tokenize(file_get_contents($file->getPathname())) as $token) {
                $name = strtolower(ltrim($token->text, '\\'));
                if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && $name === 'can_access_course') {
                    $found[] = $relative . ':' . $token->line;
                }
            }
        }
        $this->assertSame([], $found);
    }
}
