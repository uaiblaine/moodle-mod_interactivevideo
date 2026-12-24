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

namespace mod_interactivevideo\local;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The number of learners the management page shows for each activity.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(progress_counts::class)]
final class progress_counts_test extends \advanced_testcase {
    /**
     * Every activity is counted, in one read, and only learners of the viewer's groups where groups are separate.
     */
    public function test_started_counts_what_the_viewer_may_see(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $groups = [
            $generator->create_group(['courseid' => $course->id]),
            $generator->create_group(['courseid' => $course->id]),
        ];
        $tutor = $generator->create_and_enrol($course, 'teacher');
        $loner = $generator->create_and_enrol($course, 'teacher');
        $manager = $generator->create_and_enrol($course, 'editingteacher');
        $generator->create_group_member(['groupid' => $groups[0]->id, 'userid' => $tutor->id]);
        $learners = [];
        foreach ($groups as $group) {
            $learner = $generator->create_and_enrol($course, 'student');
            $generator->create_group_member(['groupid' => $group->id, 'userid' => $learner->id]);
            $learners[] = (int) $learner->id;
        }
        $ids = [];
        $modes = ['separate' => SEPARATEGROUPS, 'none' => NOGROUPS, 'also none' => NOGROUPS, 'empty' => NOGROUPS];
        foreach ($modes as $key => $mode) {
            $ids[$key] = (int) $generator->create_module('interactivevideo', ['course' => $course->id, 'groupmode' => $mode])->id;
            foreach ($key === 'empty' ? [] : $learners as $userid) {
                $DB->insert_record('interactivevideo_completion', (object) [
                    'cmid' => $ids[$key],
                    'userid' => $userid,
                    'timecreated' => time(),
                ]);
            }
        }
        $started = function (\stdClass $viewer) use ($course, $ids): array {
            $this->setUser($viewer);
            $counts = progress_counts::started(get_fast_modinfo($course)->get_instances_of('interactivevideo'));
            return array_map(fn($id) => $counts[$id] ?? 0, $ids);
        };

        $this->assertSame(['separate' => 1, 'none' => 2, 'also none' => 2, 'empty' => 0], $started($tutor));
        $this->assertSame(['separate' => 0, 'none' => 2, 'also none' => 2, 'empty' => 0], $started($loner), 'in no group');
        $this->assertSame(['separate' => 2, 'none' => 2, 'also none' => 2, 'empty' => 0], $started($manager), 'control');

        $cms = get_fast_modinfo($course)->get_instances_of('interactivevideo');
        progress_counts::started($cms);
        $reads = $DB->perf_get_reads();
        progress_counts::started($cms);
        $this->assertSame(1, $DB->perf_get_reads() - $reads, 'one read for the activities seen whole');
    }

    /**
     * The management page takes the number from there and reads no progress row itself.
     */
    public function test_the_management_page_loads_no_progress_rows(): void {
        global $CFG;
        $page = file_get_contents($CFG->dirroot . '/mod/interactivevideo/manage.php');
        $this->assertStringContainsString('progress_counts::started(', $page);
        $this->assertStringNotContainsString('interactivevideo_completion', $page);
    }
}
