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

namespace mod_interactivevideo\local\video;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/lib/tests/fixtures/testable_antivirus.php');
require_once(__DIR__ . '/../../fixtures/failing_antivirus.php');
require_once(__DIR__ . '/../../fixtures/video_upload_fixtures.php');
require_once(__DIR__ . '/../../fixtures/fake_ffprobe.php');
require_once(__DIR__ . '/../../fixtures/finalise_upload_with_probe.php');

use mod_interactivevideo\task\finalise_upload;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\finalise_upload_with_probe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The antivirus scan of a received upload, run by the finaliser before anything reads the file.
 *
 * Core's testable antivirus answers by file name: "OK" passes and "FOUND" reports a threat. The plugin's failing antivirus
 * fails the way ClamAV does under "try again", deleting the file it was given.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_antivirus::class)]
#[CoversClass(upload_finaliser::class)]
#[CoversClass(upload_store::class)]
#[CoversClass(finalise_upload::class)]
final class upload_antivirus_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var string The bytes of the fixture video. */
    const BYTES = 'Not a video: the fake probe never reads it, and the antivirus fixtures never look.';

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The uploader. */
    private $teacher;

    /**
     * A course with a teacher; the cron process's user is the administrator, as in a cron run.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setAdminUser();
    }

    /**
     * A received session whose file name is the given one, which the antivirus fixtures read.
     *
     * @param string $filename The name.
     * @return \stdClass The session.
     */
    private function session_named(string $filename): \stdClass {
        global $DB;
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $DB->set_field(upload_session::TABLE, 'filename', $filename, ['id' => $row->id]);
        return upload_session::get((int) $row->id);
    }

    /**
     * Enable one antivirus on the site.
     *
     * @param string $name The plugin name without its type.
     * @return void
     */
    private static function enable(string $name): void {
        global $CFG;
        $CFG->antiviruses = $name;
    }

    /**
     * A file the antivirus passes goes on to be measured and is ready; the link it scanned is gone.
     *
     * @return void
     */
    public function test_a_clean_file_is_measured_and_ready(): void {
        self::enable('testable');
        $row = $this->session_named('OK');
        $probe = new fake_ffprobe(fake_ffprobe::measurement());

        $state = (new upload_finaliser($probe))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_READY, $state);
        $this->assertSame([upload_store::part_path((int) $row->id)], $probe->paths, 'measured after the scan');
        $this->assertFileDoesNotExist(upload_store::scan_path((int) $row->id));
    }

    /**
     * A threat refuses the upload before ffprobe reads the file, keeps nothing, tells the uploader why, and names the
     * uploader in the incident, not the cron process's user, who is the current user again afterwards.
     *
     * @return void
     */
    public function test_a_threat_is_refused_before_the_probe_reads_it(): void {
        global $USER;
        self::enable('testable');
        $row = $this->session_named('FOUND');
        $probe = new fake_ffprobe(fake_ffprobe::measurement());
        $events = $this->redirectEvents();
        $messages = $this->redirectMessages();

        $state = (new upload_finaliser($probe))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_REJECTED, $state);
        $row = upload_session::get((int) $row->id);
        $this->assertSame(upload_antivirus::FOUND, $row->errorcode);
        $this->assertSame(0, (int) $row->draftitemid);
        $this->assertSame([], $probe->paths, 'ffprobe never read the file');
        $this->assertFileDoesNotExist(upload_store::part_path((int) $row->id));
        $this->assertFileDoesNotExist(upload_store::scan_path((int) $row->id));

        $infected = array_values(array_filter(
            $events->get_events(),
            fn($e) => $e instanceof \core\event\virus_infected_file_detected
        ));
        $this->assertCount(1, $infected);
        $this->assertSame((int) $this->teacher->id, (int) $infected[0]->relateduserid);
        $this->assertSame(get_admin()->id, $USER->id, 'the process user is put back');

        $tellsuploader = array_values(array_filter(
            $messages->get_messages(),
            fn($m) => (int) $m->useridto === (int) $this->teacher->id && $m->eventtype === 'videoupload'
        ));
        $this->assertCount(1, $tellsuploader);
        $this->assertStringContainsString(
            get_string('videouploadreason_virusfound', 'mod_interactivevideo'),
            $tellsuploader[0]->fullmessage
        );
    }

    /**
     * A scan that fails keeps the received video, because the antivirus deleted only the link it was given: the task is
     * retried, and a later run with a working antivirus finishes it.
     *
     * @return void
     */
    public function test_a_failed_scan_keeps_the_file_and_is_retried(): void {
        global $CFG;
        self::enable('ivfailing');
        $row = $this->session_named('kept.mp4');
        $probe = new fake_ffprobe(fake_ffprobe::measurement());

        try {
            (new upload_finaliser($probe))->finalise((int) $row->id);
            $this->fail('the scan failure is let through for the retry');
        } catch (\core\antivirus\scanner_exception $e) {
            $this->assertSame('antivirusfailed', $e->errorcode);
        }

        $part = upload_store::part_path((int) $row->id);
        $this->assertFileExists($part);
        $this->assertSame(self::BYTES, file_get_contents($part));
        $this->assertFileDoesNotExist(upload_store::scan_path((int) $row->id));
        $this->assertSame(upload_session::STATE_PROCESSING, upload_session::get((int) $row->id)->state);
        $this->assertSame([], $probe->paths);

        $CFG->antiviruses = '';
        $this->assertSame(upload_session::STATE_READY, (new upload_finaliser($probe))->finalise((int) $row->id));
    }

    /**
     * A scan that fails and takes the received file with it refuses the upload, saying to send it again later.
     *
     * @return void
     */
    public function test_a_failed_scan_that_took_the_file_is_refused(): void {
        self::enable('ivfailing');
        $row = $this->session_named('gone.mp4');

        $state = (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement())))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_REJECTED, $state);
        $this->assertSame(upload_antivirus::FAILED, upload_session::get((int) $row->id)->errorcode);
    }

    /**
     * A threat found on the last scan is still a threat, not a failed scan.
     *
     * @return void
     */
    public function test_a_threat_on_the_last_scan_is_a_threat(): void {
        self::enable('testable');
        $row = $this->session_named('FOUND');

        $this->assertSame(upload_antivirus::FOUND, upload_antivirus::scan((int) $row->id, 'FOUND', $this->teacher, true));
    }

    /**
     * Without an antivirus nothing is scanned and no link is made.
     *
     * @return void
     */
    public function test_nothing_is_scanned_without_an_antivirus(): void {
        global $CFG;
        $CFG->antiviruses = '';
        $row = $this->session_named('FOUND');

        $this->assertSame(upload_antivirus::CLEAN, upload_antivirus::scan((int) $row->id, 'FOUND', $this->teacher));
        $this->assertFileDoesNotExist(upload_store::scan_path((int) $row->id));
        $this->assertFileExists(upload_store::part_path((int) $row->id));
    }

    /**
     * The link a run cut short leaves is deleted with the part file, and is never read as a session of its own.
     *
     * @return void
     */
    public function test_a_left_link_goes_with_the_part_file(): void {
        $row = $this->session_named('lesson.mp4');
        $part = upload_store::part_path((int) $row->id);
        $link = upload_store::scan_path((int) $row->id);
        $this->assertTrue(link($part, $link));

        $this->assertSame([(int) $row->id], upload_store::part_ids());
        upload_store::delete_part((int) $row->id);

        $this->assertFileDoesNotExist($part);
        $this->assertFileDoesNotExist($link);
    }

    /**
     * Run the queued finalise task once the way cron does, a failure included: core then writes the task's custom data
     * back with its next run time.
     *
     * @return \Throwable|null What the run threw, null when it completed.
     */
    private function run_task_as_cron(): ?\Throwable {
        global $DB;
        $record = $DB->get_record('task_adhoc', ['classname' => '\\' . finalise_upload_with_probe::class], '*', MUST_EXIST);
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
     * Change the queued finalise task's record.
     *
     * @param array $fields The fields to set; scanfailures goes into the custom data.
     * @return void
     */
    private static function set_task(array $fields): void {
        global $DB;
        $record = $DB->get_record('task_adhoc', ['classname' => '\\' . finalise_upload_with_probe::class], '*', MUST_EXIST);
        if (array_key_exists('scanfailures', $fields)) {
            $data = json_decode($record->customdata);
            $data->scanfailures = $fields['scanfailures'];
            $record->customdata = json_encode($data);
            unset($fields['scanfailures']);
        }
        $DB->update_record('task_adhoc', (object) (['id' => $record->id, 'nextruntime' => 0] + $fields + (array) $record));
    }

    /**
     * The queued finalise task's scan failures, as core stored them.
     *
     * @return int|null The count, null when nothing was counted.
     */
    private static function scan_failures(): ?int {
        global $DB;
        $data = json_decode($DB->get_field('task_adhoc', 'customdata', ['classname' => '\\' . finalise_upload_with_probe::class]));
        return isset($data->scanfailures) ? (int) $data->scanfailures : null;
    }

    /**
     * A scan that keeps failing is retried, each failure counted in what core stores for the task, until the last scan
     * the task allows: that one refuses the upload and deletes the file, instead of leaving it processing to expire.
     *
     * @return void
     */
    public function test_a_failing_scan_is_retried_until_the_last_scan_refuses_it(): void {
        self::enable('ivfailing');
        finalise_upload_with_probe::$probe = new fake_ffprobe(fake_ffprobe::measurement());
        $row = $this->session_named('kept.mp4');
        $part = upload_store::part_path((int) $row->id);
        finalise_upload_with_probe::queue((int) $row->id);
        $messages = $this->redirectMessages();

        $this->assertInstanceOf(\core\antivirus\scanner_exception::class, $this->run_task_as_cron());
        $this->assertSame(1, self::scan_failures());
        $this->assertSame(upload_session::STATE_PROCESSING, upload_session::get((int) $row->id)->state);
        $this->assertFileExists($part);

        // The one before the last is still retried.
        self::set_task(['scanfailures' => finalise_upload::SCAN_ATTEMPTS - 2]);
        $this->assertInstanceOf(\core\antivirus\scanner_exception::class, $this->run_task_as_cron());
        $this->assertSame(finalise_upload::SCAN_ATTEMPTS - 1, self::scan_failures());
        $this->assertFileExists($part);

        self::set_task([]);
        $this->assertNull($this->run_task_as_cron());
        $row = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_REJECTED, $row->state);
        $this->assertSame(upload_antivirus::FAILED, $row->errorcode);
        $this->assertFileDoesNotExist($part);
        $this->assertFileDoesNotExist(upload_store::scan_path((int) $row->id));
        $tellsuploader = array_values(array_filter(
            $messages->get_messages(),
            fn($m) => (int) $m->useridto === (int) $this->teacher->id && $m->eventtype === 'videoupload'
        ));
        $this->assertCount(1, $tellsuploader);
        $this->assertStringContainsString(
            get_string('videouploadreason_scanfailed', 'mod_interactivevideo'),
            $tellsuploader[0]->fullmessage
        );
    }

    /**
     * The task's own last run refuses an upload whose scan fails, however few scans failed before it.
     *
     * @return void
     */
    public function test_the_tasks_last_run_is_a_last_scan(): void {
        self::enable('ivfailing');
        finalise_upload_with_probe::$probe = new fake_ffprobe(fake_ffprobe::measurement());
        $row = $this->session_named('kept.mp4');
        finalise_upload_with_probe::queue((int) $row->id);

        self::set_task(['attemptsavailable' => 2]);
        $this->assertInstanceOf(\core\antivirus\scanner_exception::class, $this->run_task_as_cron(), 'not yet the last run');

        $this->assertNull($this->run_task_as_cron());
        $this->assertSame(upload_antivirus::FAILED, upload_session::get((int) $row->id)->errorcode);
        $this->assertFileDoesNotExist(upload_store::part_path((int) $row->id));
    }

    /**
     * Only scan failures use up the scans: a run that fails for a missing ffprobe counts none.
     *
     * @return void
     */
    public function test_other_failures_use_up_no_scan(): void {
        global $CFG;
        $CFG->antiviruses = '';
        fake_ffprobe::detected();
        finalise_upload_with_probe::$probe = new fake_ffprobe(null, 'ffprobemissing');
        $row = $this->session_named('kept.mp4');
        finalise_upload_with_probe::queue((int) $row->id);

        $e = $this->run_task_as_cron();

        $this->assertInstanceOf(\moodle_exception::class, $e);
        $this->assertSame('ffprobemissing', $e->errorcode);
        $this->assertNull(self::scan_failures());
        $this->assertFileExists(upload_store::part_path((int) $row->id));
    }
}
