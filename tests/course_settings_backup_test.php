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
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Tests that the course-level settings survive a second backup in the same process.
 *
 * The course settings hang off a per-activity task, so the plugin emits them once per operation:
 * a course with two interactive videos would otherwise write interactivevideo_settings.xml twice.
 * That state must be scoped to the operation, not the PHP process, because cron runs many adhoc
 * backup, restore and copy tasks in one process; a leak fails silently, leaving a copied course with
 * the site's interaction defaults. Each test runs its two operations in one method, the only way a
 * process-lifetime leak is reachable.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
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

        /* Two per-type defaults as well as the settings row. The restore step guards the two with
           separate state, so a fixture carrying only the settings row would leave the defaults half
           unreached. */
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
     * The first backup is the control: a process-lifetime flag lets it through and fails only the second.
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
     * Changes that must make it fail: memoising the controller type across the process, so that a
     * process starting with an activity backup skips the step for every later course backup. The
     * previous test cannot see that: it runs course backups only.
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

    /**
     * Restored course settings are read at once, though the target course was read before the restore.
     *
     * Reading a course without settings caches that it has none. The restore must drop that answer, or the
     * restored settings stay hidden from drag-and-drop and the new activity form until the cache is purged.
     * The database row is the control: it is there either way.
     * Change that must make it fail: drop the cache delete after the restore inserts the row.
     *
     * @return void
     */
    public function test_restored_settings_are_not_hidden_by_a_cached_empty_answer(): void {
        global $DB, $USER;

        $source = $this->create_course_with_settings(71);
        [$backupid] = $this->run_backup((int) $source->id, \backup::TYPE_1COURSE, (int) $source->id);
        $target = $this->getDataGenerator()->create_course();
        $this->assertSame([], get_object_vars(\interactivevideo_util::get_course_settings((int) $target->id)));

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

        $this->assertEquals(
            71,
            $DB->get_field('interactivevideo_settings', 'completionpercentage', ['courseid' => $target->id]),
            'control: the restore created the settings'
        );
        $this->assertEquals(71, \interactivevideo_util::get_course_settings((int) $target->id)->completionpercentage ?? null);
    }

    /**
     * Restore a package into a course.
     *
     * @param string $backupid The extracted package.
     * @param int $courseid The target course.
     * @return void
     */
    private function restore_into(string $backupid, int $courseid): void {
        global $USER;
        $rc = new \restore_controller(
            $backupid,
            $courseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_CURRENT_ADDING
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
    }

    /**
     * The files of the course defaults travel with them, and only where the restore writes the defaults.
     *
     * @return void
     */
    public function test_the_files_of_the_course_defaults_travel_with_them(): void {
        global $CFG, $DB;
        $CFG->keeptempdirectoriesonbackup = true;
        $source = $this->create_course_with_settings(63);
        $fs = get_file_storage();
        foreach (['endscreentext' => 'end.png', 'posterimage' => 'poster.png'] as $area => $name) {
            $fs->create_file_from_string([
                'contextid' => \context_course::instance($source->id)->id,
                'component' => 'mod_interactivevideo',
                'filearea' => $area,
                'itemid' => 0,
                'filepath' => '/',
                'filename' => $name,
            ], $name);
        }
        [$backupid] = $this->run_backup((int) $source->id, \backup::TYPE_1COURSE, (int) $source->id);

        $fresh = $this->getDataGenerator()->create_course();
        $settled = $this->getDataGenerator()->create_course();
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $settled->id,
            'completionpercentage' => 12,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        foreach ([$fresh, $settled] as $course) {
            $this->restore_into($backupid, (int) $course->id);
        }

        foreach (['endscreentext' => 'end.png', 'posterimage' => 'poster.png'] as $area => $name) {
            $context = \context_course::instance($fresh->id)->id;
            $file = $fs->get_file($context, 'mod_interactivevideo', $area, 0, '/', $name);
            $this->assertNotFalse($file, $area);
            $this->assertSame($name, $file->get_content());
            $this->assertTrue(
                $fs->is_area_empty(\context_course::instance($settled->id)->id, 'mod_interactivevideo', $area),
                'a course that keeps its own defaults got the files of others: ' . $area
            );
        }
        $this->assertEquals(
            12,
            $DB->get_field('interactivevideo_settings', 'completionpercentage', ['courseid' => $settled->id]),
            'control: that course kept its defaults'
        );
    }

    /**
     * Links to the site in an interaction's address and short fields, and in the course defaults, work after a restore.
     *
     * @return void
     */
    public function test_links_in_short_fields_and_defaults_are_decoded(): void {
        global $CFG, $DB;
        $source = $this->create_course_with_settings(63);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $source->id]);
        $link = $CFG->wwwroot . '/mod/page/view.php?id=' . $page->cmid;
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item(
            $DB->get_record('interactivevideo', ['id' => $source->instanceid]),
            ['iframeurl' => $link, 'char1' => $link, 'char2' => $link, 'char3' => null, 'content' => $link]
        );
        $DB->set_field('interactivevideo_settings', 'endscreentext', "See $link", ['courseid' => $source->id]);
        foreach (['content', 'text1', 'char1'] as $field) {
            $DB->set_field('interactivevideo_defaults', $field, $link, ['courseid' => $source->id, 'type' => 'richtext']);
        }
        [$backupid, $basepath] = $this->run_backup((int) $source->id, \backup::TYPE_1COURSE, (int) $source->id);
        // A package from a site with a longer address: what this one decodes to no longer fits the column.
        $path = "{$basepath}/activities/interactivevideo_{$source->cmid}/interactivevideo.xml";
        $token = '$@PAGEVIEWBYID*' . $page->cmid . '@$';
        $xml = str_replace(
            "<char2>{$token}</char2>",
            '<char2>' . str_repeat('x', 220) . "{$token}</char2>",
            file_get_contents($path),
            $count
        );
        $this->assertSame(1, $count, 'precondition: the package holds the address as a token');
        file_put_contents($path, $xml);

        $target = $this->getDataGenerator()->create_course();
        $this->restore_into($backupid, (int) $target->id);

        $newpage = get_fast_modinfo($target)->get_instances_of('page');
        $expected = $CFG->wwwroot . '/mod/page/view.php?id=' . reset($newpage)->id;
        $restored = $DB->get_record('interactivevideo_items', ['courseid' => $target->id], '*', MUST_EXIST);
        $this->assertSame($expected, $restored->content, 'control');
        $this->assertSame($expected, $restored->iframeurl);
        $this->assertSame($expected, $restored->char1);
        $this->assertSame(str_repeat('x', 220) . $token, $restored->char2, 'too long decoded: kept, and the restore goes on');
        $this->assertNull($restored->char3);
        $settings = \interactivevideo_util::get_course_settings((int) $target->id);
        $this->assertSame("See $expected", $settings->endscreentext);
        $default = $DB->get_record('interactivevideo_defaults', ['courseid' => $target->id, 'type' => 'richtext']);
        foreach (['content', 'text1', 'char1'] as $field) {
            $this->assertSame($expected, $default->$field, $field);
        }
    }
}
