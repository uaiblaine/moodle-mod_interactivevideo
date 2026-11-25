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

namespace mod_interactivevideo\external;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/video_upload_fixtures.php');
require_once(__DIR__ . '/../fixtures/fake_ffprobe.php');
require_once(__DIR__ . '/../fixtures/finalise_upload_with_probe.php');

use core\output\stored_progress_bar;
use core_external\external_api;
use mod_interactivevideo\local\video\ffprobe_status;
use mod_interactivevideo\local\video\upload_finaliser;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\task\finalise_upload;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\finalise_upload_with_probe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * What the upload services record and report for the processing stage and the notification: where the upload
 * started (start_upload), when the panel last looked (upload_status's lastpolled) and how far the finalisation is
 * (the stored progress upload_status returns).
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(start_upload::class)]
#[CoversClass(upload_status::class)]
#[CoversClass(upload_session::class)]
#[CoversClass(finalise_upload::class)]
#[CoversClass(upload_finaliser::class)]
final class upload_origin_progress_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var string The bytes of the fixture video. */
    const BYTES = 'Not a video: the fake probe never reads it.';

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, the uploader. */
    private $teacher;

    /**
     * A course with a teacher.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course(['numsections' => 3]);
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Drops the sesskey the calls plant in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Call a service as the teacher and return its data.
     *
     * @param string $name The service name without its component prefix.
     * @param array $args The arguments.
     * @return array
     */
    private function call(string $name, array $args): array {
        $this->setUser($this->teacher);
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function('mod_interactivevideo_' . $name, $args, true);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return $result['data'];
    }

    /**
     * Start an upload with an origin.
     *
     * @param string $fingerprint The file's fingerprint.
     * @param array $origin cmid and section, as the page sends them; none for an old client.
     * @return \stdClass The session row.
     */
    private function start(string $fingerprint, array $origin = []): \stdClass {
        $data = $this->call('start_upload', [
            'courseid' => $this->course->id,
            'filename' => 'lesson.mp4',
            'filesize' => 100,
            'fingerprint' => $fingerprint,
        ] + $origin);
        return upload_session::get((int) $data['uploadid']);
    }

    /**
     * start_upload records the language in use and where the upload started; a course module of another course and a
     * section the course lacks are recorded as unknown, and an old client sending neither leaves both unknown.
     *
     * @return void
     */
    public function test_start_upload_records_the_origin(): void {
        $generator = $this->getDataGenerator();
        $video = $generator->create_module('interactivevideo', ['course' => $this->course->id]);
        $other = $generator->create_course();
        $elsewhere = $generator->create_module('interactivevideo', ['course' => $other->id]);

        $row = $this->start('same', ['cmid' => (int) $video->cmid, 'section' => 1]);
        $this->assertSame((int) $video->cmid, (int) $row->cmid);
        $this->assertSame(1, (int) $row->section);
        $this->assertSame(current_language(), $row->lang);

        $row = $this->start('other', ['cmid' => (int) $elsewhere->cmid, 'section' => 99]);
        $this->assertSame(0, (int) $row->cmid, 'a module of another course is not kept');
        $this->assertSame(-1, (int) $row->section, 'a section the course does not have is not kept');

        $row = $this->start('old');
        $this->assertSame(0, (int) $row->cmid);
        $this->assertSame(-1, (int) $row->section);
    }

    /**
     * Resuming the same file from another form records that form, without touching the session's last activity.
     *
     * @return void
     */
    public function test_a_resume_records_the_new_origin(): void {
        global $DB;
        $video = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $row = $this->start('resumed', ['section' => 2]);
        $DB->set_field(upload_session::TABLE, 'timemodified', 1000, ['id' => $row->id]);

        $resumed = $this->start('resumed', ['cmid' => (int) $video->cmid]);

        $this->assertSame((int) $row->id, (int) $resumed->id);
        $this->assertSame((int) $video->cmid, (int) $resumed->cmid);
        $this->assertSame(-1, (int) $resumed->section);
        $this->assertSame(1000, (int) $DB->get_field(upload_session::TABLE, 'timemodified', ['id' => $row->id]));
    }

    /**
     * upload_status records the poll, at most once every few seconds, and only that column.
     *
     * @return void
     */
    public function test_upload_status_records_the_poll_throttled(): void {
        global $DB;
        $row = $this->start_session($this->teacher, $this->course, 100);
        $DB->set_field(upload_session::TABLE, 'timemodified', 1000, ['id' => $row->id]);
        $polled = fn(): int => (int) $DB->get_field(upload_session::TABLE, 'lastpolled', ['id' => $row->id]);
        $this->assertSame(0, $polled());

        $this->call('upload_status', ['uploadid' => (int) $row->id]);
        $first = $polled();
        $this->assertGreaterThanOrEqual(time() - 1, $first);
        $this->assertSame(1000, (int) $DB->get_field(upload_session::TABLE, 'timemodified', ['id' => $row->id]));

        $recent = time() - upload_session::POLL_STAMP_SECONDS + 3;
        $DB->set_field(upload_session::TABLE, 'lastpolled', $recent, ['id' => $row->id]);
        $this->call('upload_status', ['uploadid' => (int) $row->id]);
        $this->assertSame($recent, $polled(), 'polled a few seconds ago: not written again');

        $old = time() - upload_session::POLL_STAMP_SECONDS - 1;
        $DB->set_field(upload_session::TABLE, 'lastpolled', $old, ['id' => $row->id]);
        $this->call('upload_status', ['uploadid' => (int) $row->id]);
        $this->assertGreaterThan($old, $polled(), 'past the interval: written');
    }

    /**
     * The first poll that returns an outcome is written even inside the throttle window, since it is the recorded fact
     * "the panel saw it"; the next poll, and any poll of a session still processing, stay throttled.
     *
     * @return void
     */
    public function test_upload_status_records_the_first_poll_of_the_outcome(): void {
        global $DB;
        $row = $this->start_session($this->teacher, $this->course, 100);
        $polled = fn(): int => (int) $DB->get_field(upload_session::TABLE, 'lastpolled', ['id' => $row->id]);
        $now = time();

        $recent = $now - 3;
        $DB->set_field(upload_session::TABLE, 'lastpolled', $recent, ['id' => $row->id]);
        $this->call('upload_status', ['uploadid' => (int) $row->id]);
        $this->assertSame($recent, $polled(), 'still uploading: throttled');

        $DB->set_field(upload_session::TABLE, 'state', upload_session::STATE_READY, ['id' => $row->id]);
        $DB->set_field(upload_session::TABLE, 'timemodified', $now - 1, ['id' => $row->id]);
        $this->call('upload_status', ['uploadid' => (int) $row->id]);
        $this->assertGreaterThan($recent, $polled(), 'ready and not yet seen: written inside the window');

        $seen = $polled();
        $DB->set_field(upload_session::TABLE, 'lastpolled', $now - 1, ['id' => $row->id]);
        $DB->set_field(upload_session::TABLE, 'timemodified', $now - 5, ['id' => $row->id]);
        $this->call('upload_status', ['uploadid' => (int) $row->id]);
        $this->assertSame($now - 1, $polled(), 'ready and already seen: throttled again');
        $this->assertGreaterThanOrEqual($now - 1, $seen);
    }

    /**
     * The progress upload_status returns: queued from the moment the last chunk queues the task, the stage and the
     * percentage the running task stores, and nothing once the session has left processing.
     *
     * @return void
     */
    public function test_upload_status_returns_the_progress(): void {
        global $DB;
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $status = fn(): array => $this->call('upload_status', ['uploadid' => (int) $row->id]);

        $data = $status();
        $this->assertSame(['', -1], [$data['progressstage'], $data['progresspercent']], 'no record yet');

        finalise_upload::queue((int) $row->id);
        $data = $status();
        $this->assertSame(['queued', -1], [$data['progressstage'], $data['progresspercent']]);

        $bar = new stored_progress_bar(finalise_upload::progress_idnumber((int) $row->id));
        $bar->auto_update(false);
        $bar->start();
        $bar->update_full(41.7, finalise_upload::STAGE_ASSEMBLING);
        $data = $status();
        $this->assertSame(['assembling', 41], [$data['progressstage'], $data['progresspercent']]);

        $bar->update_full(100, finalise_upload::STAGE_CHECKING);
        $data = $status();
        $this->assertSame(['checking', -1], [$data['progressstage'], $data['progresspercent']]);

        $bar->update_full(100, finalise_upload::STAGE_STORING);
        $data = $status();
        $this->assertSame(['storing', -1], [$data['progressstage'], $data['progresspercent']]);

        $DB->set_field(upload_session::TABLE, 'state', upload_session::STATE_READY, ['id' => $row->id]);
        $data = $status();
        $this->assertSame(['', -1], [$data['progressstage'], $data['progresspercent']], 'ready: no progress, record or not');
    }

    /**
     * The finaliser reports the share of the file read, then checking, then storing, in that order.
     *
     * @return void
     */
    public function test_the_finaliser_reports_its_stages(): void {
        $this->redirectMessages();
        $row = $this->received_session($this->teacher, $this->course, str_repeat('v', 3 * upload_finaliser::HASH_BLOCK));
        $reports = [];
        $report = function (string $stage, float $percent) use (&$reports): void {
            $reports[] = [$stage, (int) $percent];
        };

        $state = (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement()), $report))->finalise((int) $row->id);

        $this->assertSame('ready', $state);
        $this->assertSame([
            ['assembling', 0],
            ['assembling', 33],
            ['assembling', 66],
            ['assembling', 100],
            ['checking', 100],
            ['storing', 100],
        ], $reports);
    }

    /**
     * The task stores its progress under the session's name while it runs and deletes it when it ends; a failed run
     * leaves it pending for the retry.
     *
     * @return void
     */
    public function test_the_task_keeps_the_stored_progress(): void {
        global $DB;
        $this->redirectMessages();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $idnumber = finalise_upload::progress_idnumber((int) $row->id);
        /* The site has ffprobe, so a node without it fails to be retried. Recorded here rather than left to the machine:
           otherwise the site's answer is this machine's binary answering "-version" within ffprobe_status::TIMEOUT, and a
           machine without one, or a loaded one, accepts the upload unmeasured and the run never fails. */
        fake_ffprobe::detected();
        $this->assertTrue(ffprobe_status::site_has_ffprobe(), 'the site has ffprobe, whatever this machine has');
        finalise_upload_with_probe::$probe = new fake_ffprobe(null, 'ffprobemissing');
        $task = new finalise_upload_with_probe();
        $task->set_custom_data(['uploadid' => (int) $row->id]);

        try {
            $task->execute();
            $this->fail('A missing binary was taken for an unreadable file.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $this->assertSame(['queued', -1], finalise_upload::progress((int) $row->id), 'pending again for the retry');

        finalise_upload_with_probe::$probe = new fake_ffprobe(fake_ffprobe::measurement());
        $task->execute();
        $this->assertSame('ready', upload_session::get((int) $row->id)->state);
        $this->assertFalse($DB->record_exists('stored_progress', ['idnumber' => $idnumber]), 'deleted once it ended');
    }
}
