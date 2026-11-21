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
require_once(__DIR__ . '/../fixtures/measure_videos_with_probe.php');
require_once(__DIR__ . '/../fixtures/unavailable_lock_factory.php');

use mod_interactivevideo\local\video\ffprobe;
use mod_interactivevideo\local\video\ffprobe_status;
use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\reevaluation;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_settings;
use mod_interactivevideo\local\video\verdict;
use mod_interactivevideo\local\video\video_measurer;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\measure_videos_with_probe;
use mod_interactivevideo\tests\fixtures\unavailable_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The measuring of activity videos that have no measurement, such as those a restore brings in.
 *
 * The deterministic cases replace ffprobe through the measurer's constructor or the task's probe(); one case runs
 * the real binary on the video the plugin ships, and is skipped where it is not installed.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(video_measurer::class)]
#[CoversClass(measure_videos::class)]
#[CoversClass(measure_unmeasured_videos::class)]
#[CoversClass(probe_store::class)]
final class measure_videos_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /**
     * A course, as an administrator.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course();
        // The site has ffprobe, whatever the machine running the test has: the fakes measure.
        fake_ffprobe::detected();
    }

    /**
     * An activity with a file of the given bytes in its video area, as a restore leaves it: no measurement.
     *
     * @param string $bytes The video's bytes.
     * @return \stored_file The video file.
     */
    private function activity_video(string $bytes): \stored_file {
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($instance->cmid)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'video',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'lesson.mp4',
        ], $bytes);
    }

    /**
     * The stored row of a content hash.
     *
     * @param string $bytes The bytes.
     * @return \stdClass|false
     */
    private static function probe_row(string $bytes) {
        global $DB;
        return $DB->get_record(probe_store::TABLE, ['contenthash' => sha1($bytes)]);
    }

    /**
     * A video with no measurement is measured, on its pool path, at the pool file's own size; a measured one is left.
     *
     * @return void
     */
    public function test_an_unmeasured_video_is_measured(): void {
        $file = $this->activity_video('old bytes');
        $this->activity_video('measured bytes');
        probe_store::record_error(sha1('measured bytes'));
        $probe = new fake_ffprobe(fake_ffprobe::measurement());

        $counts = (new video_measurer($probe))->measure_batch(0);

        $this->assertSame(
            ['measured' => 1, 'unreadable' => 0, 'toolarge' => 0, 'failed' => 0, 'more' => false, 'lowdisk' => false],
            $counts
        );
        $expected = get_file_storage()->get_file_system()->get_local_path_from_storedfile($file);
        $this->assertSame([$expected], $probe->paths, 'measured on the pool path, never a name a user gave');
        $row = self::probe_row('old bytes');
        $this->assertSame(verdict::PASS, $row->outcome);
        $this->assertSame(strlen('old bytes'), json_decode($row->measurements, true)['size']);
        $this->assertSame(probe_store::OUTCOME_ERROR, self::probe_row('measured bytes')->outcome, 'not retried before the cut-off');
    }

    /**
     * A file whose content cannot be read gets an error row and the batch goes on; a file ffprobe cannot read is
     * recorded as a reject.
     *
     * @return void
     */
    public function test_unreadable_files_are_recorded_and_skipped(): void {
        $missing = $this->activity_video('missing bytes');
        $this->activity_video('readable bytes');
        unlink(get_file_storage()->get_file_system()->get_local_path_from_storedfile($missing));

        $counts = (new video_measurer(new fake_ffprobe(fake_ffprobe::measurement())))->measure_batch(0);

        $this->assertSame(
            ['measured' => 1, 'unreadable' => 0, 'toolarge' => 0, 'failed' => 1, 'more' => false, 'lowdisk' => false],
            $counts
        );
        $this->assertSame(probe_store::OUTCOME_ERROR, self::probe_row('missing bytes')->outcome);
        $this->assertSame(verdict::PASS, self::probe_row('readable bytes')->outcome, 'the batch went on');

        // The error row is not picked again before its cut-off, and is after it.
        $again = (new video_measurer(new fake_ffprobe(fake_ffprobe::measurement())))->measure_batch(0);
        $this->assertSame(0, $again['failed'] + $again['measured']);
        $retry = (new video_measurer(new fake_ffprobe(fake_ffprobe::measurement())))->measure_batch(time() + 1);
        $this->assertSame(1, $retry['failed']);

        // A file ffprobe cannot read is a measurement like the finalisation's: a reject for an unreadable video.
        $this->activity_video('not a video');
        $counts = (new video_measurer(new fake_ffprobe(null)))->measure_batch(0);
        $this->assertSame(1, $counts['unreadable']);
        $verdict = json_decode(self::probe_row('not a video')->verdict, true);
        $this->assertSame(verdict::REJECT, $verdict['outcome']);
        $this->assertSame(verdict::REASON_UNREADABLE, $verdict['reason']);
    }

    /**
     * The measuring reads the cap from the database, past a config cache a long-running cron process holds stale.
     *
     * @return void
     */
    public function test_the_measuring_reads_the_cap_past_a_stale_config_cache(): void {
        global $DB;
        set_config('videomaxbytes', 1073741824, 'mod_interactivevideo');
        $this->assertSame('1073741824', get_config('mod_interactivevideo', 'videomaxbytes'));
        $DB->set_field('config_plugins', 'value', '5', ['plugin' => 'mod_interactivevideo', 'name' => 'videomaxbytes']);
        $this->assertSame('1073741824', get_config('mod_interactivevideo', 'videomaxbytes'), 'the precondition: a stale cache');
        $this->activity_video('larger than five bytes');

        $counts = (new video_measurer(new fake_ffprobe(fake_ffprobe::measurement())))->measure_batch(0);

        $this->assertSame(1, $counts['toolarge']);
        $this->assertSame(0, $counts['measured']);
    }

    /**
     * A file over the size cap is recorded as too large from its pool size, never fetched nor read; once the cap
     * lets it through, the re-evaluation hands it back to the measuring.
     *
     * @return void
     */
    public function test_a_file_over_the_cap_is_judged_on_its_size(): void {
        set_config('videomaxbytes', 5, 'mod_interactivevideo');
        $this->activity_video('larger than five bytes');
        $probe = new fake_ffprobe(fake_ffprobe::measurement());

        $counts = (new video_measurer($probe))->measure_batch(0);

        $this->assertSame(1, $counts['toolarge']);
        $this->assertSame(0, $counts['measured']);
        $this->assertSame([], $probe->paths, 'neither fetched nor read');
        $row = self::probe_row('larger than five bytes');
        $this->assertSame(verdict::REJECT, $row->outcome);
        $this->assertSame(verdict::REASON_TOO_LARGE, json_decode($row->verdict, true)['reason']);
        $this->assertNull(probe_store::measurement(sha1('larger than five bytes')), 'nothing was measured');

        // A larger cap: the re-evaluation turns the row into one the measuring picks up at once, and measures.
        set_config('videomaxbytes', 1073741824, 'mod_interactivevideo');
        rule_set::load(true)->save();
        reevaluation::run();
        $this->assertSame(probe_store::OUTCOME_ERROR, self::probe_row('larger than five bytes')->outcome);
        $counts = (new video_measurer($probe))->measure_batch(1);
        $this->assertSame(1, $counts['measured']);
        $this->assertSame(verdict::PASS, self::probe_row('larger than five bytes')->outcome);
    }

    /**
     * A batch stops at its byte bound after its first file, and leaves the rest for the next batch.
     *
     * @return void
     */
    public function test_a_batch_is_bounded_by_bytes(): void {
        $this->activity_video('ten bytes!');
        $this->activity_video('ten bytes?');
        $this->activity_video('ten bytes.');
        $probe = new fake_ffprobe(fake_ffprobe::measurement());

        $counts = (new video_measurer($probe, 15))->measure_batch(0);

        $this->assertSame(1, $counts['measured']);
        $this->assertTrue($counts['more']);
        $this->assertCount(1, $probe->paths);
        $this->assertSame(2, video_measurer::count_unmeasured(0));
    }

    /**
     * With too little free space the batch fetches nothing and ends the sequence.
     *
     * @return void
     */
    public function test_low_disk_stops_the_sequence(): void {
        $this->activity_video('old bytes');
        $probe = new fake_ffprobe(fake_ffprobe::measurement());
        $measurer = new class ($probe) extends video_measurer {
            /**
             * No room left.
             *
             * @return float|null
             */
            protected function free_bytes(): ?float {
                return 0.0;
            }
        };

        $counts = $measurer->measure_batch(0);

        $this->assertTrue($counts['lowdisk']);
        $this->assertFalse($counts['more'], 'the sequence ends');
        $this->assertSame([], $probe->paths);
        $this->assertFalse(self::probe_row('old bytes'));
    }

    /**
     * Without the binary nothing is touched.
     *
     * @return void
     */
    public function test_a_missing_binary_touches_nothing(): void {
        $this->activity_video('old bytes');
        try {
            (new video_measurer(new fake_ffprobe(null, 'ffprobemissing')))->measure_batch(0);
            $this->fail('a missing binary did not stop the batch');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $this->assertFalse(self::probe_row('old bytes'));
    }

    /**
     * A batch is bounded; the ad hoc task measures one and queues the next while the batch was full.
     *
     * @return void
     */
    public function test_batches_are_bounded_and_the_task_goes_on(): void {
        global $DB;
        for ($i = 0; $i < video_measurer::BATCH + 1; $i++) {
            $this->activity_video('old bytes ' . $i);
        }
        measure_videos_with_probe::$probe = new fake_ffprobe(fake_ffprobe::measurement());
        $task = new measure_videos_with_probe();
        $task->set_custom_data(['retrybefore' => time()]);

        ob_start();
        $task->execute();
        ob_end_clean();

        $this->assertSame(video_measurer::BATCH, $DB->count_records(probe_store::TABLE));
        $this->assertSame(1, video_measurer::count_unmeasured(time()));
        $queued = \core\task\manager::get_adhoc_tasks(measure_videos::class);
        $this->assertCount(1, $queued, 'the full batch queued the next one');

        $next = new measure_videos_with_probe();
        $next->set_custom_data(reset($queued)->get_custom_data());
        ob_start();
        $next->execute();
        ob_end_clean();
        $this->assertSame(0, video_measurer::count_unmeasured(time()));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(measure_videos::class), 'a short batch queues nothing');
    }

    /**
     * A run that finds the measuring lock held, as the scheduled task holds it, queues itself again for later.
     *
     * The control makes the lock available: the same run then measures and queues nothing.
     *
     * @return void
     */
    public function test_a_run_finding_the_lock_held_queues_itself_again(): void {
        global $CFG;
        $this->activity_video('old bytes');
        measure_videos_with_probe::$probe = new fake_ffprobe(fake_ffprobe::measurement());
        $retrybefore = time();
        $task = new measure_videos_with_probe();
        $task->set_custom_data(['retrybefore' => $retrybefore]);

        $CFG->lock_factory = '\\' . unavailable_lock_factory::class;
        ob_start();
        $task->execute();
        ob_end_clean();
        unset($CFG->lock_factory);

        $this->assertFalse(self::probe_row('old bytes'), 'the run measured without the lock');
        $queued = \core\task\manager::get_adhoc_tasks(measure_videos::class);
        $this->assertCount(1, $queued, 'the run that found the lock held was dropped');
        $again = reset($queued);
        $this->assertSame($retrybefore, (int) $again->get_custom_data()->retrybefore);
        $this->assertGreaterThan(time(), (int) $again->get_next_run_time());

        ob_start();
        $task->execute();
        ob_end_clean();
        $this->assertNotFalse(self::probe_row('old bytes'));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(measure_videos::class));
    }

    /**
     * The report's request queues a run from now; the scheduled task measures nothing without ffprobe.
     *
     * @return void
     */
    public function test_queueing_and_the_scheduled_task(): void {
        measure_videos::queue();
        $queued = \core\task\manager::get_adhoc_tasks(measure_videos::class);
        $this->assertCount(1, $queued);
        $this->assertGreaterThan(0, (int) reset($queued)->get_custom_data()->retrybefore);

        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        // What saving the setting does: the new path forgets the answers and the stamp of the old one.
        ffprobe_status::path_changed();
        $this->activity_video('old bytes');
        ob_start();
        (new measure_unmeasured_videos())->execute();
        $output = ob_get_clean();
        $this->assertStringContainsString('ffprobe is not available', $output);
        $this->assertFalse(self::probe_row('old bytes'));
    }

    /**
     * The real ffprobe measures the video the plugin ships, put in an activity's video area.
     *
     * @return void
     */
    public function test_the_real_binary(): void {
        global $CFG;
        if (!ffprobe::from_config()->is_available()) {
            $this->markTestSkipped('ffprobe is not executable at ' . upload_settings::ffprobe_path()
                . '; install it or set mod_interactivevideo/pathtoffprobe to run this test.');
        }
        $bytes = file_get_contents($CFG->dirroot . '/mod/interactivevideo/sounds/sample.mp4');
        $this->activity_video($bytes);
        $task = new measure_videos();
        $task->set_custom_data(['retrybefore' => time()]);

        ob_start();
        $task->execute();
        ob_end_clean();

        $row = self::probe_row($bytes);
        $measured = json_decode($row->measurements, true);
        $this->assertSame('h264', $measured['videocodec']);
        $this->assertSame(strlen($bytes), $measured['size']);
        $this->assertSame(verdict::PASS, $row->outcome, 'every rule is off by default');
    }
}
