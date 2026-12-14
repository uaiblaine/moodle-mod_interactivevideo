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

namespace mod_interactivevideo\local\watch;

use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Deleting a learner's progress deletes what the server measured of the video for them: it feeds the same completion.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\interactivevideo_util::class)]
final class progress_deletion_test extends \advanced_testcase {
    public function test_deleting_progress_removes_the_learners_watch_rows_only(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $other = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $context = \context_module::instance($instance->cmid);
        $student = $generator->create_and_enrol($course, 'student');
        $classmate = $generator->create_and_enrol($course, 'student');
        $now = time();
        $rows = function (\stdClass $user, int $cmid) use ($DB): int {
            $where = ['userid' => $user->id, 'cmid' => $cmid];
            return $DB->count_records(recorder::SESSIONS, $where) + $DB->count_records(recorder::SUMMARIES, $where);
        };
        foreach ([[$student, $instance->cmid], [$classmate, $instance->cmid], [$student, $other->cmid]] as [$user, $cmid]) {
            $DB->insert_record(recorder::SESSIONS, (object) ['sessionkey' => bin2hex(random_bytes(32)), 'userid' => $user->id,
                'cmid' => $cmid, 'libraryid' => '12345', 'guid' => '0f0e0d0c-0b0a-4909-8807-060504030201', 'length' => 60,
                'ranges' => '[[0,30]]', 'credited' => 30, 'dropped' => 0, 'timestart' => $now - 40, 'timelastbeat' => $now,
                'timeexpires' => $now + 7200]);
            $DB->insert_record(recorder::SUMMARIES, (object) ['userid' => $user->id, 'cmid' => $cmid,
                'guid' => '0f0e0d0c-0b0a-4909-8807-060504030201', 'length' => 60, 'ranges' => '[[0,30]]', 'watched' => 30,
                'allowance' => 0, 'allowanceat' => $now, 'timecreated' => $now, 'timemodified' => $now]);
        }
        // The completion row names the instance, as every older table of the plugin does.
        $completionid = $DB->insert_record('interactivevideo_completion', (object) ['cmid' => $instance->id,
            'userid' => $student->id, 'timecreated' => $now, 'timecompleted' => 0, 'completeditems' => '[]',
            'completiondetails' => '[]', 'completionpercentage' => 0, 'xp' => 0]);
        $this->setAdminUser();

        \interactivevideo_util::delete_progress_by_id($context->id, $completionid, $course->id, $instance->id);

        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['id' => $completionid]));
        $this->assertSame(0, $rows($student, (int) $instance->cmid));
        $this->assertSame(2, $rows($classmate, (int) $instance->cmid), 'control: another learner');
        $this->assertSame(2, $rows($student, (int) $other->cmid), 'control: another activity');
    }
}
