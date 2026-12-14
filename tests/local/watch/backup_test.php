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
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * What was measured travels with a backup that includes users: the summaries, read again on restore, and never the
 * viewing sessions.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\backup_interactivevideo_activity_structure_step::class)]
#[CoversClass(\restore_interactivevideo_activity_structure_step::class)]
final class backup_test extends \advanced_testcase {
    public function test_summaries_travel_and_are_read_again_and_sessions_stay(): void {
        global $CFG, $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $CFG->keeptempdirectoriesonbackup = true;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $cmid = (int) $generator->create_module('interactivevideo', ['course' => $course->id])->cmid;
        $student = $generator->create_and_enrol($course, 'student');
        $forged = $generator->create_and_enrol($course, 'student');
        $now = time();
        $guid = '0f0e0d0c-0b0a-4909-8807-060504030201';
        // The stored watched total disagrees with the ranges: the restore counts the ranges.
        $DB->insert_record(recorder::SUMMARIES, (object) ['userid' => $student->id, 'cmid' => $cmid, 'guid' => $guid,
            'length' => 60, 'ranges' => '[[0,10],[5,20],[50,90]]', 'watched' => 999, 'allowance' => 240,
            'allowanceat' => $now, 'timecreated' => $now - 50, 'timemodified' => $now]);
        // A row whose video is no guid does not come back.
        $DB->insert_record(recorder::SUMMARIES, (object) ['userid' => $forged->id, 'cmid' => $cmid, 'guid' => 'not-a-guid',
            'length' => 60, 'ranges' => '[[0,10]]', 'watched' => 10, 'allowance' => 0, 'allowanceat' => $now,
            'timecreated' => $now, 'timemodified' => $now]);
        $DB->insert_record(recorder::SESSIONS, (object) ['sessionkey' => bin2hex(random_bytes(32)), 'userid' => $student->id,
            'cmid' => $cmid, 'libraryid' => '12345', 'guid' => $guid, 'length' => 60, 'ranges' => '[[0,20]]', 'credited' => 20,
            'dropped' => 0, 'timestart' => $now - 50, 'timelastbeat' => $now, 'timeexpires' => $now + 7200]);

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $target = $generator->create_course();
        $rc = new \restore_controller(
            $backupid,
            $target->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $rc->get_plan()->get_setting('users')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        $newcmid = (int) $DB->get_field('course_modules', 'id', ['course' => $target->id,
            'module' => $DB->get_field('modules', 'id', ['name' => 'interactivevideo'])]);
        $this->assertNotSame($cmid, $newcmid);
        $restored = $DB->get_records(recorder::SUMMARIES, ['cmid' => $newcmid]);
        $this->assertCount(1, $restored);
        $summary = reset($restored);
        $this->assertSame([(int) $student->id, $guid, 60], [(int) $summary->userid, $summary->guid, (int) $summary->length]);
        $this->assertSame([[0.0, 20.0], [50.0, 60.0]], ranges::from_json($summary->ranges, 60));
        $this->assertSame(30.0, (float) $summary->watched);
        $this->assertSame(0.0, (float) $summary->allowance);
        $this->assertSame(0, $DB->count_records(recorder::SESSIONS, ['cmid' => $newcmid]));
        // Control: the source rows are untouched.
        $this->assertSame(2, $DB->count_records(recorder::SUMMARIES, ['cmid' => $cmid]));
    }
}
