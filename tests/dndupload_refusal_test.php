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

use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/dnduploadlib.php');
require_once(__DIR__ . '/fixtures/lapsed_staff_fixtures.php');

/**
 * A dropped list of videos that is refused, or fails half way, leaves the course as it was.
 *
 * Core creates the course module of the first video before it calls the handler, and never undoes it when the handler
 * throws. The module and the data handed over are made here by core's own class.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_dndupload_handle
 * @covers     \interactivevideo_dndupload_undo
 * @covers     \interactivevideo_dndupload_read_list
 * @covers     \interactivevideo_dndupload_create_activities
 */
final class dndupload_refusal_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /** @var string The columns every row of these lists carries. */
    const HEADER = 'videourl,type,name,endtime,completion,completionpercentage,grade,gradepass,showdescription,'
        . 'displayasstartscreen';

    /** @var string A row that becomes an activity. */
    const ROW = "https://example.com/media/lesson.mp4,html5video,Lesson,60,0,0,0,0,0,0\n";

    /** @var \stdClass The course. */
    private $course;

    /**
     * A course with defaults, an interactive video and a page, with the recycle bin on.
     *
     * The handler's own rollback is under test, so the test does not run inside PHPUnit's transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        set_config('coursebinenable', 1, 'tool_recyclebin');
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $this->course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'completion' => 0,
            'completionpercentage' => 0,
            'extendedcompletion' => '',
            'displayoptions' => json_encode(['usecustomposterimage' => 0]),
        ]);
        $generator->get_plugin_generator('mod_interactivevideo')->create_instance(['course' => $this->course->id]);
        $generator->create_module('page', ['course' => $this->course->id]);
    }

    /**
     * Drop a list on the course, as the current user, the way core's script does up to the handler's answer.
     *
     * Only the constructor is replaced, which asks for an AJAX request.
     *
     * @param string $csv The list.
     * @return \Throwable|null What the handler threw.
     */
    private function drop(string $csv): ?\Throwable {
        global $USER;
        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'list.csv',
        ], $csv);
        $processor = new class ($this->course) extends \dndupload_ajax_processor {
            /**
             * What core's constructor reads for a file dropped on the first section.
             *
             * @param \stdClass $course The course.
             */
            public function __construct(\stdClass $course) {
                global $DB;
                $this->course = $course;
                $this->section = 0;
                $this->type = 'Files';
                $this->module = $DB->get_record('modules', ['name' => 'interactivevideo'], '*', MUST_EXIST);
            }

            /**
             * Create the course module, then hand the file to the plugin.
             *
             * @param int $draftitemid The dropped file.
             * @return int What the plugin answered.
             */
            public function hand_over(int $draftitemid): int {
                $this->create_course_module();
                return plugin_callback(
                    'mod',
                    'interactivevideo',
                    'dndupload',
                    'handle',
                    [$this->prepare_module_data($draftitemid)]
                );
            }
        };
        try {
            $processor->hand_over($draftitemid);
            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    /**
     * Everything a dropped list could have left in the course.
     *
     * @return array
     */
    private function course_state(): array {
        global $DB;
        // The next request starts without this one's copy, and reads the shared cache.
        \course_modinfo::clear_instance_cache();
        return [
            'modules' => $DB->get_records('course_modules', ['course' => $this->course->id], 'id'),
            'sections' => $DB->get_records_menu('course_sections', ['course' => $this->course->id], 'id', 'id, sequence'),
            'course page' => array_keys(get_fast_modinfo($this->course->id)->get_cms()),
            'videos' => array_keys($DB->get_records('interactivevideo', null, 'id')),
            'contexts' => $DB->count_records('context', ['contextlevel' => CONTEXT_MODULE]),
            'recycle bin' => $DB->count_records('tool_recyclebin_course'),
        ];
    }

    /**
     * Assert that a list is accepted and adds its activities to the course page.
     *
     * @param string $csv The list.
     * @param int $activities How many activities it creates.
     * @return void
     */
    private function assert_accepted(string $csv, int $activities): void {
        global $DB;
        $before = $this->course_state();
        $thrown = $this->drop($csv);
        $this->assertNull($thrown, 'control: ' . ($thrown ? $thrown->getMessage() : ''));
        $after = $this->course_state();
        $this->assertCount(count($before['course page']) + $activities, $after['course page'], 'control: on the course page');
        $this->assertCount(count($before['videos']) + $activities, $after['videos'], 'control: created');
        $this->assertSame(
            0,
            $DB->count_records('course_modules', ['course' => $this->course->id, 'instance' => 0]),
            'control: every module has its instance'
        );
    }

    /**
     * A lapsed teacher is refused with core's own course entry error, and no module stays.
     *
     * Change that must make it fail: the staff question asked before the handler starts undoing.
     *
     * @return void
     */
    public function test_a_lapsed_teacher_leaves_no_module(): void {
        $teacher = $this->lapsed_teacher($this->course, 'mod/interactivevideo:addinstance');
        $before = $this->course_state();

        $thrown = $this->drop(self::HEADER . "\n" . self::ROW);

        $this->assertInstanceOf(\require_login_exception::class, $thrown);
        $this->assertEquals($before, $this->course_state());

        $this->reactivate($teacher, $this->course);
        $this->assert_accepted(self::HEADER . "\n" . self::ROW, 1);
    }

    /**
     * Lists the handler refuses while it reads them.
     *
     * @return array
     */
    public static function unreadable_lists(): array {
        return [
            'no address column' => ["address,name\nhttps://example.com/media/a.mp4,A\n", 'invalidcolumn'],
            'too many rows' => [self::HEADER . "\n" . str_repeat(self::ROW, 201), 'dnduploadtoomanyrows'],
            'no address in it' => [self::HEADER . "\nnot an address,,x,60,0,0,0,0,0,0\n", 'novalidvideoinfo'],
        ];
    }

    /**
     * A list that cannot be read is refused with its own error, and no module stays.
     *
     * Changes that must make it fail: the refusal leaving without the undoing, or under another error.
     *
     * @dataProvider unreadable_lists
     * @param string $csv The list.
     * @param string $errorcode The error its teacher reads.
     * @return void
     */
    public function test_an_unreadable_list_leaves_no_module(string $csv, string $errorcode): void {
        $before = $this->course_state();

        $thrown = $this->drop($csv);

        $this->assertInstanceOf(\moodle_exception::class, $thrown);
        $this->assertSame($errorcode, $thrown->errorcode);
        $this->assertEquals($before, $this->course_state());

        $this->assert_accepted(self::HEADER . "\n" . self::ROW, 1);
    }

    /**
     * A list that fails on its second video creates neither, and the course page shows neither.
     *
     * The second name is longer than its column, so the database refuses it once the first activity is complete. The
     * course's revision starts ahead of the clock, where each change adds one to it: the rolled back revision is then
     * below the copies cached while the first activity existed.
     *
     * Changes that must make it fail: no rollback, or a course revision left at or below those copies.
     *
     * @return void
     */
    public function test_a_list_that_fails_half_way_creates_nothing(): void {
        global $DB;
        $DB->set_field('course', 'cacherev', time() + 1000, ['id' => $this->course->id]);
        $second = fn(string $name): string => "https://example.com/media/second.mp4,html5video,{$name},60,0,0,0,0,0,0\n";
        $before = $this->course_state();

        $thrown = $this->drop(self::HEADER . "\n" . self::ROW . $second(str_repeat('a', 300)));

        $this->assertInstanceOf(\dml_write_exception::class, $thrown, 'the error of the second video');
        $this->assertFalse($DB->is_transaction_started());
        $this->assertEquals($before, $this->course_state());

        $this->assert_accepted(self::HEADER . "\n" . self::ROW . $second('Second'), 2);
    }

    /**
     * A video the teacher uploaded for a list that fails half way is still in their draft area for the next try.
     *
     * Creating an activity empties the draft area it takes the file from, so deleting the activity again would lose it.
     *
     * Change that must make it fail: no rollback.
     *
     * @return void
     */
    public function test_a_list_that_fails_half_way_keeps_the_uploaded_video(): void {
        global $USER;
        $context = \context_user::instance($USER->id);
        $draftitemid = file_get_unused_draft_itemid();
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'lesson.mp4',
        ], 'the lesson');
        $uploaded = "https://www.example.com/draftfile.php/5/user/draft/{$draftitemid}/lesson.mp4,html5video,Up,60,0,0,0,0,0,0\n";
        $toolong = 'https://example.com/media/b.mp4,html5video,' . str_repeat('a', 300) . ",60,0,0,0,0,0,0\n";

        $this->assertInstanceOf(\dml_write_exception::class, $this->drop(self::HEADER . "\n" . $uploaded . $toolong));
        $files = array_values($fs->get_area_files($context->id, 'user', 'draft', $draftitemid, 'id', false));
        $this->assertCount(1, $files);
        $this->assertSame('the lesson', $files[0]->get_content());

        $this->assert_accepted(self::HEADER . "\n" . $uploaded . self::ROW, 2);
        $this->assertTrue($fs->is_area_empty($context->id, 'user', 'draft', $draftitemid), 'control: a video taken is gone');
    }

    /**
     * A failure after the course page was read with the new activity on it leaves no copy of that page.
     *
     * The last thing the handler does for a video is read the page and announce the activity, so a failure there finds
     * the page cached at the very revision the course has; the same request may go on, as a course format's form does.
     *
     * Change that must make it fail: the course cache not cleared once the revision is restored.
     *
     * @return void
     */
    public function test_a_failure_after_the_page_was_read_leaves_no_copy_of_it(): void {
        global $DB;
        $DB->set_field('course', 'cacherev', time() + 1000, ['id' => $this->course->id]);
        $before = $this->course_state();
        $page = fn(): array => array_keys(get_fast_modinfo($this->course->id)->get_cms());

        $transaction = $DB->start_delegated_transaction();
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $this->course->id]);
        $this->assertCount(count($before['course page']) + 1, $page(), 'control: the page is cached with the activity');
        interactivevideo_dndupload_undo(
            (object) ['course' => $this->course, 'coursemodule' => 0],
            $transaction,
            new \moodle_exception('errorcreatingactivity', 'moodle', '', 'interactivevideo')
        );

        $this->assertSame($before['course page'], $page(), 'the same request');
        $this->assertEquals($before, $this->course_state(), 'the next request');
    }

    /**
     * Only the module the caller made for this call is removed: never one with an instance, of another module or of
     * another course.
     *
     * Changes that must make it fail: the removal keyed on less than those three, or leaving the module's context.
     *
     * @return void
     */
    public function test_only_the_callers_own_module_is_removed(): void {
        global $DB;
        $other = $this->getDataGenerator()->create_course();
        $ours = (int) $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);
        $page = (int) $DB->get_field('modules', 'id', ['name' => 'page'], MUST_EXIST);
        $made = function (\stdClass $course, int $module, int $instance): int {
            global $DB;
            $section = $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 0], MUST_EXIST);
            $cmid = add_course_module((object) [
                'course' => $course->id,
                'module' => $module,
                'instance' => $instance,
                'section' => $section,
            ]);
            \context_module::instance($cmid);
            return $cmid;
        };
        $refuse = function (int $cmid): string {
            try {
                interactivevideo_dndupload_handle(
                    (object) ['course' => $this->course, 'coursemodule' => $cmid, 'draftitemid' => 0],
                    "videourl\nnot an address\n"
                );
                return 'accepted';
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };
        $kept = [
            'with an instance' => $made($this->course, $ours, 987654),
            'of another module' => $made($this->course, $page, 0),
            'of another course' => $made($other, $ours, 0),
        ];

        foreach ($kept as $which => $cmid) {
            $this->assertSame('novalidvideoinfo', $refuse($cmid), $which);
            $this->assertTrue($DB->record_exists('course_modules', ['id' => $cmid]), "the module {$which} was removed");
            $this->assertTrue(
                $DB->record_exists('context', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $cmid]),
                "the context of the module {$which} was removed"
            );
        }

        $own = $made($this->course, $ours, 0);
        $this->assertSame('novalidvideoinfo', $refuse($own));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $own]), 'control: the module of this call is removed');
        $this->assertFalse(
            $DB->record_exists('context', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $own]),
            'control: with its context'
        );
    }
}
