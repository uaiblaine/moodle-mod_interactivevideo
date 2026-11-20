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

namespace mod_interactivevideo\task;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_ffprobe.php');

use mod_interactivevideo\local\video\evaluator;
use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_settings;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The deletion of video measurements no file uses (docs/video-upload-pipeline.md, 3.4 and 4.9).
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(cleanup_videoprobe::class)]
final class cleanup_videoprobe_test extends \advanced_testcase {
    /**
     * Record a measurement for some bytes, written long enough ago to be past the grace period.
     *
     * @param string $bytes The bytes.
     * @param int $age Seconds since the row was written.
     * @return void
     */
    private static function measured(string $bytes, int $age = 2 * DAYSECS): void {
        global $DB;
        $measurement = fake_ffprobe::measurement();
        probe_store::record(
            sha1($bytes),
            $measurement,
            evaluator::evaluate($measurement, rule_set::load(), upload_settings::max_bytes())
        );
        $DB->set_field(probe_store::TABLE, 'timemodified', time() - $age, ['contenthash' => sha1($bytes)]);
    }

    /**
     * A file of the given bytes in an area.
     *
     * @param int $contextid The context.
     * @param string $component The component.
     * @param string $filearea The area.
     * @param int $itemid The item.
     * @param string $bytes The bytes.
     * @return void
     */
    private static function file(int $contextid, string $component, string $filearea, int $itemid, string $bytes): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $contextid,
            'component' => $component,
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => 'lesson.mp4',
        ], $bytes);
    }

    /**
     * Rows whose hash a file has, in any area, stay: an activity's video, a draft, a flexbook item. An unused row
     * goes, unless it was written within the grace period.
     *
     * @return void
     */
    public function test_only_unused_rows_go(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        $modulecontext = \context_module::instance($instance->cmid);
        $user = $this->getDataGenerator()->create_user();

        self::file($modulecontext->id, 'mod_interactivevideo', 'video', 0, 'activity bytes');
        self::measured('activity bytes');
        self::file(\context_user::instance($user->id)->id, 'user', 'draft', 1234, 'draft bytes');
        self::measured('draft bytes');
        self::file($modulecontext->id, 'mod_flexbook', 'content', 7, 'flexbook bytes');
        self::measured('flexbook bytes');
        self::measured('orphan bytes');
        self::measured('recent orphan bytes', 60);
        probe_store::record_error(sha1('orphan error'));
        $DB->set_field(probe_store::TABLE, 'timemodified', time() - 2 * DAYSECS, ['contenthash' => sha1('orphan error')]);

        (new cleanup_videoprobe())->execute();

        $left = $DB->get_fieldset_select(probe_store::TABLE, 'contenthash', '1 = 1');
        sort($left);
        $expected = [
            sha1('activity bytes'),
            sha1('draft bytes'),
            sha1('flexbook bytes'),
            sha1('recent orphan bytes'),
        ];
        sort($expected);
        $this->assertSame($expected, $left);
    }

    /**
     * Stale verdicts queue a re-evaluation; with none, nothing is queued.
     *
     * @return void
     */
    public function test_a_lost_reevaluation_is_queued(): void {
        global $DB;
        $this->resetAfterTest();
        self::measured('activity bytes');
        self::file(\context_system::instance()->id, 'mod_interactivevideo', 'video', 0, 'activity bytes');

        (new cleanup_videoprobe())->execute();
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(reevaluate_videos::class), 'nothing is stale');

        $values = rule_set::defaults()->to_array();
        $values['modes']['bitrate'] = rule_set::MODE_INFORMATIVE;
        rule_set::from_array($values)->save();
        $DB->delete_records('task_adhoc', ['classname' => '\\' . reevaluate_videos::class]);
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(reevaluate_videos::class), 'the save\'s task was lost');

        (new cleanup_videoprobe())->execute();
        $this->assertNotEmpty(\core\task\manager::get_adhoc_tasks(reevaluate_videos::class));
        $this->assertTrue($DB->record_exists(probe_store::TABLE, ['contenthash' => sha1('activity bytes')]));
    }
}
