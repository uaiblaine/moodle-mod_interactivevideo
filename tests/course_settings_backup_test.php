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
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Tests that the course-level settings survive a second backup in the same process.
 *
 * The course settings hang off a per-activity task, so the plugin dedups them: a course with two
 * interactive videos would otherwise write interactivevideo_settings.xml once per activity. The
 * dedup was a plain function static, which lives for the whole PHP process rather than the
 * operation — and cron runs many adhoc backup, restore and copy tasks in one unforked process. The
 * first course carried its settings; every course after it in that process silently did not.
 *
 * Nothing observes that: no warning, no log line, just a copied course whose interaction defaults
 * reverted to the site ones. These are the first tests in this repository to build a backup at all,
 * so each does its two operations in a single test method, which is the only way the defect is
 * reachable.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\backup_interactivevideo_activity_task::class)]
#[CoversClass(\restore_interactivevideo_activity_task::class)]
final class course_settings_backup_test extends \advanced_testcase {
    /**
     * Reset, act as admin, and silence the backup logger.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        // Core's own backup tests do this; the file logger is noise here and a Windows hazard there.
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
    }

    /**
     * Create a course carrying an interactive video, its course settings and one type default.
     *
     * Mirrors testing_module_generator the same way save_progress_test does, rather than going
     * through the module generator in tests/generator/lib.php: nothing here needs a grade item.
     *
     * @param int $percentage A distinctive completion percentage, so the restored row is identifiable.
     * @return \stdClass The course, plus cmid and instanceid of the activity it carries.
     */
    private function create_course_with_settings(int $percentage): \stdClass {
        global $DB;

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

        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $course->id,
            'completionpercentage' => $percentage,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        /* Two per-type defaults as well as the settings row. The step guards the two with separate
           state, so a fixture carrying only the settings row leaves the defaults half of the restore
           unreached -- and that is the half a course author notices, since it is what makes a copied
           course open its interaction forms with the wrong values. */
        foreach (['richtext', 'chapter'] as $type) {
            $DB->insert_record('interactivevideo_defaults', (object) [
                'courseid' => $course->id,
                'type' => $type,
                'xp' => $percentage,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }

        $course->cmid = (int) $cmid;
        $course->instanceid = (int) $instance->id;
        return $course;
    }

    /**
     * Back a course up and return the directory the plan wrote into.
     *
     * MODE_IMPORT so the package is left as a directory rather than zipped: get_plan()->get_basepath()
     * is only walkable before the archive step.
     *
     * @param int $courseid The course to back up.
     * @param string $type One of backup::TYPE_1COURSE or backup::TYPE_1ACTIVITY.
     * @param int $id The course id or the course module id, matching $type.
     * @return array [string $backupid, string $basepath]
     */
    private function run_backup(int $courseid, string $type, int $id): array {
        global $USER;

        $bc = new \backup_controller(
            $type,
            $id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $basepath = $bc->get_plan()->get_basepath();
        $bc->execute_plan();
        $bc->destroy();

        return [$backupid, $basepath];
    }

    /**
     * Whether a backup directory carries the course settings file for one activity.
     *
     * @param string $basepath The backup base path.
     * @param int $cmid The course module id whose task directory is checked.
     * @return bool
     */
    private function has_settings_file(string $basepath, int $cmid): bool {
        return file_exists($basepath . '/activities/interactivevideo_' . $cmid . '/interactivevideo_settings.xml');
    }

    /**
     * The second course backed up in the same process still carries its settings.
     *
     * The first backup is the control: it passed before the fix as well, which is exactly why the
     * defect went unnoticed.
     *
     * @return void
     */
    public function test_a_second_course_backup_still_writes_the_settings(): void {
        $first = $this->create_course_with_settings(40);
        $second = $this->create_course_with_settings(70);

        [, $firstpath] = $this->run_backup((int) $first->id, \backup::TYPE_1COURSE, (int) $first->id);
        [, $secondpath] = $this->run_backup((int) $second->id, \backup::TYPE_1COURSE, (int) $second->id);

        $this->assertTrue($this->has_settings_file($firstpath, $first->cmid), 'the first backup carried no settings');
        $this->assertTrue(
            $this->has_settings_file($secondpath, $second->cmid),
            'the second course backed up in this process silently lost its interaction settings'
        );
    }

    /**
     * An activity backup does not stop a later course backup from carrying the settings.
     *
     * A separate test because the memoised controller type failed differently from the flag: it
     * latched on whichever controller came first, so a process that started with an activity backup
     * skipped the step for every course afterwards without ever setting the flag. The first test
     * cannot see it, because there the flag short-circuits before the type is consulted.
     *
     * @return void
     */
    public function test_an_activity_backup_does_not_poison_a_later_course_backup(): void {
        $first = $this->create_course_with_settings(40);
        $second = $this->create_course_with_settings(70);

        [, $activitypath] = $this->run_backup((int) $first->id, \backup::TYPE_1ACTIVITY, $first->cmid);
        [, $coursepath] = $this->run_backup((int) $second->id, \backup::TYPE_1COURSE, (int) $second->id);

        $this->assertFalse(
            $this->has_settings_file($activitypath, $first->cmid),
            'an activity backup carried course-level settings'
        );
        $this->assertTrue(
            $this->has_settings_file($coursepath, $second->cmid),
            'a course backup after an activity backup lost its interaction settings'
        );
    }

    /**
     * A deselected activity does not take the settings slot with it.
     *
     * The one failure here that needs a single operation rather than two. A task builds its steps at
     * execute time — base_plan::execute() calls build() then execute() on each — so a deselected
     * activity still defines its steps, claims the slot, and is then skipped whole by
     * backup_activity_task::execute(). Without the guard the settings file is written nowhere while
     * the second interactive video is backed up perfectly, and the backup ends FINISHED_OK.
     *
     * @return void
     */
    public function test_a_deselected_activity_does_not_take_the_settings_slot(): void {
        global $DB, $USER;

        $course = $this->create_course_with_settings(55);

        // A second interactive video in the same course, which must end up carrying the settings.
        $second = $this->create_course_with_settings(55);
        $DB->set_field('course_modules', 'course', $course->id, ['id' => $second->cmid]);
        $DB->set_field('interactivevideo', 'course', $course->id, ['id' => $second->instanceid]);
        course_add_cm_to_section($course->id, $second->cmid, 0, null, 'interactivevideo');
        rebuild_course_cache($course->id, true);

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $basepath = $bc->get_plan()->get_basepath();

        // Deselect the first activity, the one that would otherwise claim the slot.
        $setting = $bc->get_plan()->get_setting('interactivevideo_' . $course->cmid . '_included');
        $setting->set_status(\base_setting::NOT_LOCKED);
        $setting->set_value(false);
        $this->assertFalse((bool) $bc->get_plan()->get_setting('interactivevideo_' . $course->cmid . '_included')->get_value());

        $bc->execute_plan();
        $bc->destroy();

        $this->assertFalse(
            $this->has_settings_file($basepath, $course->cmid),
            'the deselected activity wrote a settings file that will never be executed'
        );
        $this->assertTrue(
            $this->has_settings_file($basepath, $second->cmid),
            'the deselected activity took the settings slot and the course backup carries none'
        );
    }

    /**
     * The second course restored in the same process still gets its settings row.
     *
     * keeptempdirectoriesonbackup, because the first restore deletes the extracted directory on its
     * way out and the second controller would then have nothing to load a plan from.
     *
     * @return void
     */
    public function test_a_second_restore_still_creates_the_course_settings(): void {
        global $CFG, $DB, $USER;

        $CFG->keeptempdirectoriesonbackup = true;

        $source = $this->create_course_with_settings(63);
        [$backupid] = $this->run_backup((int) $source->id, \backup::TYPE_1COURSE, (int) $source->id);

        $firsttarget = $this->getDataGenerator()->create_course();
        $secondtarget = $this->getDataGenerator()->create_course();

        foreach ([$firsttarget, $secondtarget] as $target) {
            $rc = new \restore_controller(
                $backupid,
                $target->id,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                $USER->id,
                \backup::TARGET_CURRENT_ADDING
            );
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $rc->destroy();
        }

        $this->assertEquals(
            63,
            $DB->get_field('interactivevideo_settings', 'completionpercentage', ['courseid' => $firsttarget->id]),
            'the first restore did not create the course settings'
        );
        $this->assertEquals(
            63,
            $DB->get_field('interactivevideo_settings', 'completionpercentage', ['courseid' => $secondtarget->id]),
            'the second course restored in this process silently lost its interaction settings'
        );

        /* The per-type defaults are guarded by their own state inside the step, so they need their own
           assertion: the settings row can arrive while every default is suppressed. */
        $this->assertCount(
            2,
            $DB->get_records('interactivevideo_defaults', ['courseid' => $firsttarget->id]),
            'the first restore did not create the per-type defaults'
        );
        $this->assertCount(
            2,
            $DB->get_records('interactivevideo_defaults', ['courseid' => $secondtarget->id]),
            'the second course restored in this process silently lost its per-type defaults'
        );
    }
}
