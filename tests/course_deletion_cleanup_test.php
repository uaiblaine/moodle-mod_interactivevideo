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
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/db/upgradelib.php');

/**
 * A course's own configuration of the activity does not outlive the course.
 *
 * The course settings row, its cached copy, the interaction defaults and the course-context files are keyed by the
 * course alone, with no course module, so deleting the activities does not reach them.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(local\course_configuration::class, 'delete')]
#[CoversMethod(hook_callbacks::class, 'delete_course_configuration')]
#[CoversFunction('interactivevideo_delete_orphaned_course_configuration')]
final class course_deletion_cleanup_test extends \advanced_testcase {
    /**
     * A course with one activity, a settings row read into the cache, two interaction defaults and the two
     * course-context file areas the settings form writes.
     *
     * @return \stdClass The course.
     */
    private function seed_course(): \stdClass {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $course->id]);

        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'completionpercentage' => 80,
        ]);
        // Read once, so the settings cache holds the row.
        $this->assertEquals(80, \interactivevideo_util::get_course_settings((int) $course->id)->completionpercentage);

        \interactivevideo_util::save_defaults_for_course(
            [['type' => 'richtext', 'xp' => 5], ['type' => 'skipsegment', 'xp' => 0]],
            $course->id
        );

        $context = \context_course::instance($course->id);
        $fs = get_file_storage();
        foreach (['posterimage', 'endscreentext'] as $area) {
            $fs->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'mod_interactivevideo',
                'filearea' => $area,
                'itemid' => 0,
                'filepath' => '/',
                'filename' => $area . '.png',
            ], 'bytes of ' . $area);
        }
        return $course;
    }

    /**
     * What the plugin keeps for a course, counted by the course id and its context id.
     *
     * @param int $courseid The course.
     * @param int $contextid The course context, read before the course was deleted.
     * @return array Counts by store, with the cache entry as a bool.
     */
    private function kept(int $courseid, int $contextid): array {
        global $DB;
        return [
            'settings' => $DB->count_records('interactivevideo_settings', ['courseid' => $courseid]),
            'defaults' => $DB->count_records('interactivevideo_defaults', ['courseid' => $courseid]),
            'cached' => \cache::make('mod_interactivevideo', 'interactivevideo_settings')->get($courseid) !== false,
            'files' => $DB->count_records_select(
                'files',
                "contextid = :contextid AND component = :component AND filename <> '.'",
                ['contextid' => $contextid, 'component' => 'mod_interactivevideo']
            ),
        ];
    }

    /**
     * Deleting a course through core removes its settings, their cached copy, its defaults and its files; another
     * course keeps all four.
     *
     * The other course is the control: a delete that ignored the course id would empty it too.
     *
     * @return void
     */
    public function test_deleting_the_course_removes_its_configuration(): void {
        $this->resetAfterTest();
        $course = $this->seed_course();
        $other = $this->seed_course();
        $contextid = (int) \context_course::instance($course->id)->id;
        $othercontextid = (int) \context_course::instance($other->id)->id;

        $full = ['settings' => 1, 'defaults' => 2, 'cached' => true, 'files' => 2];
        $this->assertSame($full, $this->kept((int) $course->id, $contextid), 'the fixture');

        delete_course($course, false);

        $this->assertSame(
            ['settings' => 0, 'defaults' => 0, 'cached' => false, 'files' => 0],
            $this->kept((int) $course->id, $contextid)
        );
        $this->assertSame($full, $this->kept((int) $other->id, $othercontextid));
    }

    /**
     * The callback removes the configuration of the course it is handed, before core deletes anything.
     *
     * Entered through the hook object, so the course comes from the hook, the one fact the callback has.
     *
     * @return void
     */
    public function test_the_hook_callback_removes_the_configuration_of_its_course(): void {
        $this->resetAfterTest();
        $course = $this->seed_course();
        $other = $this->seed_course();
        $contextid = (int) \context_course::instance($course->id)->id;

        hook_callbacks::delete_course_configuration(new \core_course\hook\before_course_deleted($course));

        $kept = $this->kept((int) $course->id, $contextid);
        $this->assertSame(['settings' => 0, 'defaults' => 0, 'cached' => false], array_slice($kept, 0, 3));
        $this->assertSame(2, $kept['files'], 'the files go with the context, which core deletes later');
        $this->assertSame(1, $this->kept((int) $other->id, 0)['settings']);
        $this->assertSame(2, $this->kept((int) $other->id, 0)['defaults']);
    }

    /**
     * The upgrade step removes the rows a course deleted before this version left, and nothing of a live course.
     *
     * @return void
     */
    public function test_the_upgrade_removes_rows_whose_course_is_gone(): void {
        global $DB;
        $this->resetAfterTest();
        $live = $this->seed_course();
        $gone = (int) $DB->get_field_sql('SELECT MAX(id) FROM {course}') + 1000;
        $DB->insert_record('interactivevideo_settings', (object) ['courseid' => $gone, 'completionpercentage' => 10]);
        $DB->insert_record('interactivevideo_defaults', (object) ['courseid' => $gone, 'type' => 'richtext']);
        $DB->insert_record('interactivevideo_defaults', (object) ['courseid' => $gone, 'type' => 'skipsegment']);

        $this->assertSame(3, interactivevideo_delete_orphaned_course_configuration());

        $this->assertSame(0, $DB->count_records('interactivevideo_settings', ['courseid' => $gone]));
        $this->assertSame(0, $DB->count_records('interactivevideo_defaults', ['courseid' => $gone]));
        $this->assertSame(1, $DB->count_records('interactivevideo_settings', ['courseid' => $live->id]));
        $this->assertSame(2, $DB->count_records('interactivevideo_defaults', ['courseid' => $live->id]));

        // Run again, it finds nothing: the step is safe to repeat.
        $this->assertSame(0, interactivevideo_delete_orphaned_course_configuration());
    }
}
