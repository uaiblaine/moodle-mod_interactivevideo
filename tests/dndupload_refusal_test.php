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
use mod_interactivevideo\tests\fixtures\plugin_refusal;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/dnduploadlib.php');
require_once(__DIR__ . '/fixtures/lapsed_staff_fixtures.php');
require_once(__DIR__ . '/fixtures/plugin_refusal.php');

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
 * @covers     \interactivevideo_dndupload_reason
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
     * Assert what a browser can read of an exception, which a dynamic form prints as JSON: the sentence, and nothing else.
     *
     * @param string $errorcode The error.
     * @param \Throwable|null $thrown What was thrown.
     * @return void
     */
    private function assert_told(string $errorcode, ?\Throwable $thrown): void {
        $this->assertInstanceOf(\moodle_exception::class, $thrown);
        $this->assertSame($errorcode, $thrown->errorcode);
        $told = json_decode(json_encode($thrown, JSON_THROW_ON_ERROR), true);
        $this->assertSame(array_keys(json_decode(json_encode(new \moodle_exception('error')), true)), array_keys($told));
        $this->assertNull($told['debuginfo'], 'debug data left the handler');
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
        $this->assert_told('requireloginerror', $thrown);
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

        $this->assert_told($errorcode, $thrown);
        $this->assertEquals($before, $this->course_state());

        $this->assert_accepted(self::HEADER . "\n" . self::ROW, 1);
    }

    /**
     * A list that fails on its second video creates neither, and the course page shows neither.
     *
     * The second row's completion is larger than its column, so the database refuses it once the first activity is made.
     *
     * Change that must make it fail: no rollback.
     *
     * @return void
     */
    public function test_a_list_that_fails_half_way_creates_nothing(): void {
        global $DB;
        $second = fn(int $completion): string =>
            "https://example.com/media/second.mp4,html5video,Second,60,{$completion},0,0,0,0,0\n";
        $before = $this->course_state();

        $thrown = $this->drop(self::HEADER . "\n" . self::ROW . $second(99999));

        $this->assertDebuggingCalled();
        $this->assert_told('errorcreatingactivity', $thrown);
        $this->assertFalse($DB->is_transaction_started());
        $this->assertEquals($before, $this->course_state());

        $this->assert_accepted(self::HEADER . "\n" . self::ROW . $second(0), 2);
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
        $toolarge = "https://example.com/media/b.mp4,html5video,Second,60,99999,0,0,0,0,0\n";

        $this->assert_told('errorcreatingactivity', $this->drop(self::HEADER . "\n" . $uploaded . $toolarge));
        $this->assertDebuggingCalled();
        $files = array_values($fs->get_area_files($context->id, 'user', 'draft', $draftitemid, 'id', false));
        $this->assertCount(1, $files);
        $this->assertSame('the lesson', $files[0]->get_content());

        $this->assert_accepted(self::HEADER . "\n" . $uploaded . self::ROW, 2);
        $this->assertTrue($fs->is_area_empty($context->id, 'user', 'draft', $draftitemid), 'control: a video taken is gone');
    }

    /**
     * A failure after the course page was read with the new activity on it leaves no copy of that page.
     *
     * The handler does not read the page itself, but whoever hears an activity announced may, and the page is then cached
     * at the very revision the course has; the same request may go on, as a course format's form does.
     *
     * Changes that must make it fail: the course's revision left at or below those copies, or this request's copy kept.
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
     * The section's sequence and the course's revision are touched after every activity is made, and the course page is
     * not read before the commit.
     *
     * The grade item of each activity and its announcement are where the handler is watched. A page read inside the
     * transaction would be cached for every node with activities that do not exist yet.
     *
     * Changes that must make it fail: an activity placed, or the course cache cleared, while the others are made; the
     * page read to announce an activity.
     *
     * @return void
     */
    public function test_what_others_share_is_touched_last(): void {
        $courseid = (int) $this->course->id;
        $before = $this->course_state();
        $seen = [];
        $watch = function (\core\event\base $event) use (&$seen, $courseid): void {
            global $DB;
            $revision = (int) $DB->get_field('course', 'cacherev', ['id' => $courseid]);
            $seen[] = [
                'event' => $event->eventname,
                'revision' => $revision,
                'sections' => $DB->get_records_menu('course_sections', ['course' => $courseid], 'id', 'id, sequence'),
                'page cached' => \cache::make('core', 'coursemodinfo')->get_versioned($courseid, $revision) !== false,
            ];
        };
        \core\event\manager::phpunit_replace_observers([
            ['eventname' => '\core\event\grade_item_created', 'callback' => $watch],
            ['eventname' => '\core\event\course_module_created', 'callback' => $watch],
        ]);
        $row = fn(string $name): string => "https://example.com/media/a.mp4,html5video,{$name},60,0,0,100,0,0,0\n";

        $this->assertNull($this->drop(self::HEADER . "\n" . $row('One') . $row('Two') . $row('Three')));

        $events = array_column($seen, 'event');
        $this->assertSame(
            array_merge(
                array_fill(0, 3, '\core\event\grade_item_created'),
                array_fill(0, 3, '\core\event\course_module_created')
            ),
            $events
        );
        $this->assertSame($before['sections'], $seen[2]['sections'], 'an activity was placed before the last was made');
        $this->assertCount(1, array_unique(array_column(array_slice($seen, 0, 3), 'revision')), 'the course cache was cleared');
        $this->assertFalse($seen[5]['page cached'], 'the course page was read before the commit');

        $after = $this->course_state();
        $this->assertSame($after['sections'], $seen[3]['sections'], 'control: all are placed when the first is announced');
        $this->assertSame(
            ['One', 'Two', 'Three'],
            array_slice(array_values(array_map(fn($cm) => $cm->name, get_fast_modinfo($courseid)->get_cms())), -3),
            'control: in the order of the list'
        );
    }

    /**
     * A failure of the code or the database leaves as a general error, and only the developers read the rest.
     *
     * Changes that must make it fail: the failure leaving as it was thrown.
     *
     * @dataProvider faults
     * @param string $row The second row of the list.
     * @param string $fault What the developers read.
     * @return void
     */
    public function test_a_fault_tells_the_browser_nothing_of_itself(string $row, string $fault): void {
        $thrown = $this->drop(self::HEADER . "\n" . self::ROW . $row);

        $this->assert_told('errorcreatingactivity', $thrown);
        $general = new \moodle_exception('errorcreatingactivity', 'moodle', '', 'interactivevideo');
        $this->assertSame(json_encode($general), json_encode($thrown));
        $debugging = $this->getDebuggingMessages();
        $this->assertDebuggingCalled();
        $this->assertStringContainsString($fault, $debugging[0]->message);
    }

    /**
     * Rows that fail inside the handler, in the database and in the code.
     *
     * @return array
     */
    public static function faults(): array {
        return [
            'a number too large for its column' => [
                "https://example.com/media/b.mp4,html5video,Second,60,99999,0,0,0,0,0\n",
                'dml_write_exception',
            ],
            'an end time that is no number' => [
                "https://example.com/media/b.mp4,html5video,Second,abc,0,0,0,0,0,0\n",
                'TypeError',
            ],
        ];
    }

    /**
     * A refusal of a plugin that has its own exception class keeps its sentence, without what the class adds.
     *
     * Changes that must make it fail: the object leaving as it is, or the refusal read as a fault.
     *
     * @return void
     */
    public function test_a_plugins_own_refusal_keeps_its_sentence(): void {
        $refusal = new plugin_refusal('invalidcolumn', 'mod_interactivevideo', '', ['field' => 'x'], 'for developers');
        $this->assertArrayHasKey('internal', json_decode(json_encode($refusal), true), 'control: the class has more to tell');

        $told = interactivevideo_dndupload_reason($refusal);

        $this->assert_told('invalidcolumn', $told);
        $this->assertSame(get_string('invalidcolumn', 'mod_interactivevideo', ['field' => 'x']), $told->getMessage());
    }

    /**
     * A failure core reports under an exception class of its own is a fault, though it is a moodle_exception.
     *
     * Change that must make it fail: a class of core's read as a plugin's.
     *
     * @return void
     */
    public function test_a_core_exception_is_a_fault(): void {
        $told = interactivevideo_dndupload_reason(new \coding_exception('a hint', 'for developers'));

        $this->assertDebuggingCalled();
        $this->assert_told('errorcreatingactivity', $told);
    }

    /**
     * A name longer than its column is shortened by characters, and the list is accepted.
     *
     * Change that must make it fail: the name stored as it came.
     *
     * @return void
     */
    public function test_a_long_name_is_shortened(): void {
        global $DB;
        $name = str_repeat("\u{00e3}", 300);

        $this->assertNull($this->drop(self::HEADER . "\nhttps://example.com/media/a.mp4,html5video,{$name},60,0,0,0,0,0,0\n"));

        $this->assertTrue($DB->record_exists('interactivevideo', ['name' => str_repeat("\u{00e3}", 255)]));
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
