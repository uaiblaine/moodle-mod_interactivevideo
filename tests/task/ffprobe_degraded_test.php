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

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/../fixtures/fake_ffprobe.php');
require_once(__DIR__ . '/../fixtures/fake_caption_probe.php');
require_once(__DIR__ . '/../fixtures/video_upload_fixtures.php');

use mod_interactivevideo\local\video\embedded_captions;
use mod_interactivevideo\local\video\ffprobe;
use mod_interactivevideo\local\video\ffprobe_status;
use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_finaliser;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\upload_store;
use mod_interactivevideo\local\video\verdict;
use mod_interactivevideo\tests\fixtures\fake_caption_probe;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * What runs without ffprobe (docs/video-upload-pipeline.md, 4.13): the finalisation accepts the video unmeasured and the
 * save takes it; the tasks that need the binary return at once; with ffprobe on the site but not on the node, the
 * finalisation is still retried; a binary that may not be executed counts as none, one that fails its version check is
 * retried and, on the task's last run, refused as not checked. And the caption extraction task with ffprobe, which the
 * finaliser queues.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_finaliser::class)]
#[CoversClass(finalise_upload::class)]
#[CoversClass(ffprobe::class)]
#[CoversClass(ffprobe_status::class)]
#[CoversClass(measure_videos::class)]
#[CoversClass(extract_captions::class)]
#[CoversClass(cleanup_videoprobe::class)]
#[CoversClass(record_ffprobe_status::class)]
final class ffprobe_degraded_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var string The bytes of the fixture video. */
    const BYTES = 'Not a video: nothing measures it without ffprobe.';

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, who may not bypass a required rule. */
    private $teacher;

    /**
     * A course with a teacher, a required rule, and no ffprobe anywhere.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        self::set_rule_mode('videocodec', rule_set::MODE_REQUIRED);
        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        ffprobe_status::purge();
    }

    /**
     * Without ffprobe a ready upload is accepted unmeasured: a pass "not checked", no acknowledgement, no measurements
     * row; and the save guard takes it into an activity. The control of the retry is the next test.
     *
     * @return void
     */
    public function test_an_upload_is_accepted_unmeasured_and_saves(): void {
        global $DB;
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        $state = (new upload_finaliser(new fake_ffprobe(null, 'ffprobemissing')))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_READY, $state);
        $row = upload_session::get((int) $row->id);
        $this->assertSame(0, (int) $row->needsack);
        $stored = json_decode($row->verdict, true);
        $this->assertSame([verdict::PASS, verdict::REASON_UNCHECKED], [$stored['outcome'], $stored['reason']]);
        $this->assertFalse($DB->record_exists(probe_store::TABLE, ['contenthash' => sha1(self::BYTES)]), 'listed as not measured');

        $this->setUser($this->teacher);
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'source' => 'file',
            'video' => (int) $row->draftitemid,
            'videourl' => '',
            'type' => 'html5video',
        ]);
        $context = \context_module::instance((int) $instance->cmid);
        $files = get_file_storage()->get_area_files($context->id, 'mod_interactivevideo', 'video', 0, 'id', false);
        $this->assertSame([sha1(self::BYTES)], array_values(array_map(fn($f) => $f->get_contenthash(), $files)));
    }

    /**
     * A node that has the binary measures, whatever the cached answer says: the detection decides only for a node without
     * it.
     *
     * @return void
     */
    public function test_a_node_with_the_binary_measures(): void {
        global $DB;
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $probe = new fake_ffprobe(fake_ffprobe::measurement());

        $this->assertSame(upload_session::STATE_READY, (new upload_finaliser($probe))->finalise((int) $row->id));

        $this->assertCount(1, $probe->paths);
        $this->assertTrue($DB->record_exists(probe_store::TABLE, ['contenthash' => sha1(self::BYTES)]));
    }

    /**
     * An upload accepted unmeasured queues no caption extraction, since there is no ffprobe to read them; a ready
     * upload queues one as an ad hoc task, with its event, and reads none itself; the task finds the video in the
     * uploader's draft area and extracts it there.
     *
     * @return void
     */
    public function test_a_ready_upload_queues_its_captions(): void {
        $unmeasured = $this->received_session($this->teacher, $this->course, self::BYTES . ' unmeasured');
        (new upload_finaliser(new fake_ffprobe(null, 'ffprobemissing')))->finalise((int) $unmeasured->id);
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(extract_captions::class), 'none queued unmeasured');

        $events = $this->redirectEvents();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        $state = (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement())))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_READY, $state);
        $this->assertNull(embedded_captions::manifest(sha1(self::BYTES)), 'nothing read in the finaliser');
        $this->assertCount(1, array_filter(
            $events->get_events(),
            fn($event) => $event instanceof \mod_interactivevideo\event\video_upload_finalised
        ));
        $queued = \core\task\manager::get_adhoc_tasks(extract_captions::class);
        $this->assertCount(1, $queued);
        $this->assertSame(sha1(self::BYTES), reset($queued)->get_custom_data()->contenthash);

        fake_ffprobe::detected();
        $task = new class () extends extract_captions {
            /**
             * The extractor, with recorded output instead of the binary.
             *
             * @return embedded_captions
             */
            protected function extractor(): embedded_captions {
                return new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g')));
            }
        };
        $task->set_custom_data(['contenthash' => sha1(self::BYTES)]);
        $task->execute();
        $this->assertCount(2, embedded_captions::manifest(sha1(self::BYTES))['tracks'], 'read from the draft area');
    }

    /**
     * A binary that exists but fails "-version" (here a program that prints no version; a timeout under load records the
     * same answer, for ten minutes) is a fault to retry, never the absence the unchecked pass is for: with no other node
     * and no stamp saying the site has ffprobe, the run still fails with ffprobemissing, writes no verdict and leaves the
     * upload processing, so a file a required rule rejects never becomes ready unmeasured. With a stamp, the same.
     *
     * @return void
     */
    public function test_a_binary_that_fails_is_retried_not_passed_unchecked(): void {
        global $DB;
        set_config('pathtoffprobe', '/bin/true', 'mod_interactivevideo');
        ffprobe_status::purge();
        $this->assertTrue((new ffprobe('/bin/true'))->is_available(), 'the file exists and may be executed');
        $this->assertSame(ffprobe_status::FAILED, ffprobe::from_config()->status_here(), 'recorded as failed');
        $this->assertFalse(ffprobe_status::site_has_ffprobe(), 'no node and no stamp say the site has ffprobe');
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        try {
            (new upload_finaliser(ffprobe::from_config()))->finalise((int) $row->id);
            $this->fail('a binary that failed its version check let the upload through');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
            $this->assertStringContainsString(ffprobe_status::FAILED, (string) $e->debuginfo, 'it says it was the version check');
        }
        $stored = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_PROCESSING, $stored->state);
        $this->assertEmpty($stored->verdict, 'no unchecked verdict was written');
        $usercontext = \context_user::instance((int) $this->teacher->id);
        $this->assertSame(0, $DB->count_records('files', ['contextid' => $usercontext->id, 'filearea' => 'draft']), 'no draft');

        ffprobe_status::use_hostname_for_tests('node-a');
        ffprobe_status::record_for_tests('node-b', ffprobe_status::FOUND, time(), '6.1');
        $other = $this->received_session($this->teacher, $this->course, self::BYTES . ' elsewhere');
        try {
            (new upload_finaliser(ffprobe::from_config()))->finalise((int) $other->id);
            $this->fail('a node whose binary cannot run judged the file');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $this->assertSame(upload_session::STATE_PROCESSING, upload_session::get((int) $other->id)->state);
    }

    /**
     * A file at the path that may not be executed is the documented absence, as a missing one is: with no node having
     * ffprobe the upload is accepted unmeasured, a pass "not checked".
     *
     * @return void
     */
    public function test_a_binary_that_may_not_be_executed_is_absent(): void {
        $path = make_request_directory() . '/ffprobe';
        file_put_contents($path, "#!/bin/sh\n");
        chmod($path, 0644);
        set_config('pathtoffprobe', $path, 'mod_interactivevideo');
        ffprobe_status::purge();
        $this->assertSame(ffprobe_status::NOT_EXECUTABLE, ffprobe::from_config()->status_here());
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        $state = (new upload_finaliser(ffprobe::from_config()))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_READY, $state);
        $stored = json_decode(upload_session::get((int) $row->id)->verdict, true);
        $this->assertSame([verdict::PASS, verdict::REASON_UNCHECKED], [$stored['outcome'], $stored['reason']]);
    }

    /**
     * A binary that keeps failing ends the upload on the task's last run: refused as not checked, its part file deleted,
     * its stored progress gone and the uploader told why, instead of waiting in the queue until the cleanup expires it.
     * The run before the last still fails to be retried.
     *
     * @return void
     */
    public function test_the_last_run_refuses_what_ffprobe_never_checked(): void {
        $this->setAdminUser();
        set_config('pathtoffprobe', '/bin/true', 'mod_interactivevideo');
        ffprobe_status::purge();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $part = upload_store::part_path((int) $row->id);
        finalise_upload::queue((int) $row->id);
        $messages = $this->redirectMessages();

        self::set_attempts(2);
        $e = $this->run_finalise_as_cron();
        $this->assertSame('ffprobemissing', $e->errorcode ?? null, 'not yet the last run');
        $this->assertSame(upload_session::STATE_PROCESSING, upload_session::get((int) $row->id)->state);
        $this->assertFileExists($part);

        self::set_attempts(1);
        $this->assertNull($this->run_finalise_as_cron());
        $row = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_REJECTED, $row->state);
        $this->assertSame(upload_finaliser::ERROR_NOT_CHECKED, $row->errorcode);
        $this->assertFileDoesNotExist($part);
        $this->assertSame(['', -1], finalise_upload::progress((int) $row->id), 'no longer waiting in the queue');
        $tellsuploader = array_values(array_filter(
            $messages->get_messages(),
            fn($m) => (int) $m->useridto === (int) $this->teacher->id && $m->eventtype === 'videoupload'
        ));
        $this->assertCount(1, $tellsuploader);
        $this->assertStringContainsString(
            get_string('videouploadreason_notchecked', 'mod_interactivevideo'),
            $tellsuploader[0]->fullmessage
        );
    }

    /**
     * A binary found by the detection but gone when the file is measured is a fault too: retried before the last run,
     * refused as not checked on it.
     *
     * @return void
     */
    public function test_a_binary_gone_while_measuring_is_refused_on_the_last_run(): void {
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $gone = new fake_ffprobe(fake_ffprobe::measurement(), 'ffprobemissing', 10);
        $this->assertSame(ffprobe_status::FOUND, $gone->status_here());

        try {
            (new upload_finaliser($gone))->finalise((int) $row->id);
            $this->fail('a binary gone while measuring ended the upload before the last run');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $this->assertSame(upload_session::STATE_PROCESSING, upload_session::get((int) $row->id)->state);

        $state = (new upload_finaliser($gone))->finalise((int) $row->id, false, true);

        $this->assertSame(upload_session::STATE_REJECTED, $state);
        $this->assertSame(upload_finaliser::ERROR_NOT_CHECKED, upload_session::get((int) $row->id)->errorcode);
    }

    /**
     * Run the queued finalise task the way cron does, recording a failure as core would.
     *
     * @return \Throwable|null What the run threw, if anything.
     */
    private function run_finalise_as_cron(): ?\Throwable {
        global $DB;
        $record = $DB->get_record('task_adhoc', ['classname' => '\\' . finalise_upload::class], '*', MUST_EXIST);
        $task = \core\task\manager::adhoc_task_from_record($record);
        $task->set_lock($this->createStub(\core\lock\lock::class));
        try {
            $task->execute();
        } catch (\Throwable $e) {
            \core\task\manager::adhoc_task_failed($task, false);
            return $e;
        }
        \core\task\manager::adhoc_task_complete($task);
        return null;
    }

    /**
     * Set the attempts core still allows the queued finalise task, and make it due.
     *
     * @param int $attempts The attempts left, this run's included.
     * @return void
     */
    private static function set_attempts(int $attempts): void {
        global $DB;
        $id = $DB->get_field('task_adhoc', 'id', ['classname' => '\\' . finalise_upload::class], MUST_EXIST);
        $DB->update_record('task_adhoc', (object) ['id' => $id, 'nextruntime' => 0, 'attemptsavailable' => $attempts]);
    }

    /**
     * Without ffprobe the size cap, which the file's own size decides, still refuses.
     *
     * @return void
     */
    public function test_the_size_cap_still_applies(): void {
        set_config('videomaxbytes', strlen(self::BYTES) - 1, 'mod_interactivevideo');
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        $state = (new upload_finaliser(new fake_ffprobe(null, 'ffprobemissing')))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_REJECTED, $state);
        $this->assertSame(verdict::REASON_TOO_LARGE, upload_session::get((int) $row->id)->errorcode);
    }

    /**
     * Back to the real host name after a test that played another node.
     *
     * @return void
     */
    protected function tearDown(): void {
        ffprobe_status::use_hostname_for_tests(null);
        parent::tearDown();
    }

    /**
     * Another node of the site has the binary and this one does not.
     *
     * @return void
     */
    private function site_has_it_elsewhere(): void {
        ffprobe_status::use_hostname_for_tests('node-a');
        fake_ffprobe::detected(ffprobe_status::MISSING);
        ffprobe_status::record_for_tests('node-b', ffprobe_status::FOUND, time(), '6.1');
    }

    /**
     * With ffprobe on another node of the site, the finalisation here fails to be retried rather than accept unmeasured:
     * no verdict is written, and the upload stays in processing. A teacher cannot get past a required rule by reaching the
     * node that lacks the binary.
     *
     * @return void
     */
    public function test_a_node_without_the_sites_binary_is_retried(): void {
        $this->site_has_it_elsewhere();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        try {
            (new upload_finaliser(new fake_ffprobe(null, 'ffprobemissing')))->finalise((int) $row->id);
            $this->fail('the video was accepted unmeasured on a site that has ffprobe');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $row = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_PROCESSING, $row->state);
        $this->assertEmpty($row->verdict, 'no unchecked verdict was written');
    }

    /**
     * After the cache is purged (Purge all caches, an upgrade) the durable stamp of the binary another node had still says
     * the site has ffprobe: the finalisation on a node without it throws and writes no verdict.
     *
     * @return void
     */
    public function test_a_cache_purge_does_not_make_the_site_look_without_ffprobe(): void {
        $this->site_has_it_elsewhere();
        \cache::make('mod_interactivevideo', ffprobe_status::CACHE)->purge();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        try {
            (new upload_finaliser(new fake_ffprobe(null, 'ffprobemissing')))->finalise((int) $row->id);
            $this->fail('the video was accepted unmeasured after a cache purge');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $this->assertEmpty(upload_session::get((int) $row->id)->verdict);
    }

    /**
     * On a site whose record holds only this node's own entry, and it says missing, the upload is accepted unmeasured: the
     * all-missing behaviour stays pinned beside the retry above.
     *
     * @return void
     */
    public function test_only_this_node_recorded_and_missing_accepts_unmeasured(): void {
        ffprobe_status::use_hostname_for_tests('node-a');
        fake_ffprobe::detected(ffprobe_status::MISSING);
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        $state = (new upload_finaliser(new fake_ffprobe(null, 'ffprobemissing')))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_READY, $state);
        $stored = json_decode(upload_session::get((int) $row->id)->verdict, true);
        $this->assertSame(verdict::REASON_UNCHECKED, $stored['reason']);
    }

    /**
     * The hourly task records this node's own answer on the site's record, and is registered to run every hour.
     *
     * @return void
     */
    public function test_the_recording_task_records_the_node(): void {
        ffprobe_status::use_hostname_for_tests('node-cron');
        $key = sha1('/nonexistent/ffprobe');
        $cache = \cache::make('mod_interactivevideo', ffprobe_status::CACHE);
        $this->assertFalse($cache->get($key), 'nothing recorded yet');

        (new record_ffprobe_status())->execute();

        $this->assertSame(ffprobe_status::MISSING, $cache->get($key)['node-cron']['status']);
        $this->assertSame('Record whether this node has ffprobe', (new record_ffprobe_status())->get_name());
        $task = \core\task\manager::get_scheduled_task(record_ffprobe_status::class);
        $this->assertSame(['0', '*'], [$task->get_minute(), $task->get_hour()]);
    }

    /**
     * The tasks that need the binary fail on a node without it while another node has it, so core retries them, and end
     * quietly only when no node has it (the tests above and below).
     *
     * @return void
     */
    public function test_the_tasks_fail_on_a_node_without_the_sites_binary(): void {
        $this->site_has_it_elsewhere();
        $video = $this->activity_video('elsewhere bytes');
        $measure = new measure_videos();
        $measure->set_custom_data(['retrybefore' => time()]);
        $extract = new extract_captions();
        $extract->set_custom_data(['contenthash' => $video->get_contenthash()]);

        foreach ([$measure, $extract, new measure_unmeasured_videos()] as $task) {
            try {
                $task->execute();
                $this->fail(get_class($task) . ' ended quietly on a node without the binary');
            } catch (\moodle_exception $e) {
                $this->assertSame('ffprobemissing', $e->errorcode, get_class($task));
            }
        }
    }

    /**
     * A binary that exists but fails its version check (here a program that prints no version; a "-version" that ran out
     * of time under load records the same answer) is a fault to retry in the tasks too, never the absence they end
     * quietly for: with no other node and no stamp saying the site has ffprobe, each task still fails, and the exception
     * says it was the version check. The control is the same site with nothing at the path: the measuring task ends
     * quietly there.
     *
     * @return void
     */
    public function test_the_tasks_retry_a_binary_that_fails_its_version_check(): void {
        set_config('pathtoffprobe', '/bin/true', 'mod_interactivevideo');
        ffprobe_status::purge();
        $this->assertSame(ffprobe_status::FAILED, ffprobe_status::get()['status'], 'recorded as failed');
        $this->assertFalse(ffprobe_status::site_has_ffprobe(), 'no node and no stamp say the site has ffprobe');
        $video = $this->activity_video('failing bytes');
        $measure = new measure_videos();
        $measure->set_custom_data(['retrybefore' => time()]);
        $extract = new extract_captions();
        $extract->set_custom_data(['contenthash' => $video->get_contenthash()]);

        foreach ([$measure, $extract, new measure_unmeasured_videos()] as $task) {
            try {
                ob_start();
                $task->execute();
                $this->fail(get_class($task) . ' ended quietly on a binary that failed its version check');
            } catch (\moodle_exception $e) {
                $this->assertSame('ffprobemissing', $e->errorcode, get_class($task));
                $this->assertStringContainsString(ffprobe_status::FAILED, (string) $e->debuginfo, get_class($task));
            } finally {
                ob_end_clean();
            }
        }

        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        ffprobe_status::purge();
        ob_start();
        $measure->execute();
        $output = ob_get_clean();
        $this->assertStringContainsString('ffprobe is not available', $output, 'control: nothing at the path');
    }

    /**
     * A version check that fails with an error (here a program that exits with an error at once, as a binary that
     * cannot start does) is recorded with that error, and the exception of a task and of the finalisation names it. The
     * control is a program that exits cleanly and prints no version: the answer is failed as well, with no reason to name.
     *
     * @return void
     */
    public function test_the_error_of_a_failed_version_check_is_named(): void {
        $cases = [
            '/bin/false' => 'ffprobe status here: failed: ffprobefailed',
            '/bin/true' => 'ffprobe status here: failed',
        ];
        foreach ($cases as $path => $expected) {
            set_config('pathtoffprobe', $path, 'mod_interactivevideo');
            ffprobe_status::purge();
            $own = ffprobe_status::get();
            $this->assertSame(ffprobe_status::FAILED, $own['status'], $path);
            $this->assertSame($path === '/bin/false' ? 'ffprobefailed' : '', (string) ($own['reason'] ?? ''), "$path: recorded");

            $task = new measure_videos();
            $task->set_custom_data(['retrybefore' => time()]);
            try {
                ob_start();
                $task->execute();
                $this->fail("$path: the task ended quietly");
            } catch (\moodle_exception $e) {
                $this->assertSame('ffprobemissing', $e->errorcode, $path);
                $this->assertSame($expected, $e->debuginfo, "$path: the task names it");
            } finally {
                ob_end_clean();
            }

            $row = $this->received_session($this->teacher, $this->course, self::BYTES . $path);
            try {
                (new upload_finaliser(ffprobe::from_config()))->finalise((int) $row->id);
                $this->fail("$path: the finalisation went on");
            } catch (\moodle_exception $e) {
                $this->assertSame('ffprobemissing', $e->errorcode, $path);
                $this->assertSame($expected, $e->debuginfo, "$path: the finalisation names it");
            }
        }
    }

    /**
     * The measuring task returns at once without ffprobe: no exception for core to retry, no next run queued.
     *
     * @return void
     */
    public function test_measuring_returns_at_once(): void {
        $this->activity_video('old bytes');
        $task = new measure_videos();
        $task->set_custom_data(['retrybefore' => time()]);

        ob_start();
        $task->execute();
        $output = ob_get_clean();

        $this->assertStringContainsString('ffprobe is not available', $output);
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(measure_videos::class));
    }

    /**
     * The caption task returns at once without ffprobe; with it, it extracts the video's captions.
     *
     * @return void
     */
    public function test_the_caption_task(): void {
        $video = $this->activity_video('captioned bytes');
        $task = new class () extends extract_captions {
            /**
             * The extractor, with recorded output instead of the binary.
             *
             * @return embedded_captions
             */
            protected function extractor(): embedded_captions {
                return new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g')));
            }
        };
        $task->set_custom_data(['contenthash' => $video->get_contenthash()]);

        ob_start();
        $task->execute();
        $output = ob_get_clean();
        $this->assertStringContainsString('ffprobe is not available', $output);
        $this->assertNull(embedded_captions::manifest($video->get_contenthash()));

        fake_ffprobe::detected();
        $task->execute();
        $this->assertCount(2, embedded_captions::manifest($video->get_contenthash())['tracks']);
    }

    /**
     * The daily cleanup also deletes the captions of a video no activity plays any more.
     *
     * @return void
     */
    public function test_the_cleanup_task_deletes_orphan_captions(): void {
        global $DB;
        $orphan = sha1('gone');
        (new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'))))->extract($orphan, '/f');
        $DB->set_field('files', 'timecreated', time() - 2 * DAYSECS, ['filearea' => embedded_captions::FILEAREA]);

        (new cleanup_videoprobe())->execute();

        $this->assertNull(embedded_captions::manifest($orphan));
    }

    /**
     * An activity video with no measurement, as a restore leaves it.
     *
     * @param string $bytes The video's bytes.
     * @return \stored_file
     */
    private function activity_video(string $bytes): \stored_file {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance((int) $page->cmid)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'video',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'lesson.mp4',
        ], $bytes);
    }
}
