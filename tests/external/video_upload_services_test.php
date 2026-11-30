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

use core_external\external_api;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_finaliser;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\upload_store;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The six video upload services, through call_external_function() as the browser calls them.
 *
 * Every service is refused to the guest user, to a caller without mod/interactivevideo:addinstance, and, for
 * those that name a session, to anyone but its owner; each refusal has a control, the same call succeeding for
 * the right caller. The course is always the session's own, never one the caller names.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(start_upload::class)]
#[CoversClass(upload_status::class)]
#[CoversClass(take_over_upload::class)]
#[CoversClass(discard_upload::class)]
#[CoversClass(list_incomplete_uploads::class)]
#[CoversClass(acknowledge_upload::class)]
#[CoversClass(upload_service::class)]
#[CoversClass(video_upload_structures::class)]
final class video_upload_services_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, the uploader. */
    private $teacher;

    /** @var \stdClass Another editing teacher in the same course. */
    private $colleague;

    /** @var \stdClass A manager in the course, who may bypass a required rule. */
    private $manager;

    /** @var \stdClass A student, without addinstance. */
    private $student;

    /**
     * A course with two teachers, a manager and a student.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->colleague = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->manager = $generator->create_and_enrol($this->course, 'manager');
        $this->student = $generator->create_and_enrol($this->course, 'student');
    }

    /**
     * Drops the sesskey the calls plant in $_POST; the core reset after each test clears it as well.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Call a service as a user, as the browser would.
     *
     * @param \stdClass|null $user The caller; null for the guest user.
     * @param string $name The service name without its component prefix.
     * @param array $args The arguments.
     * @return array call_external_function()'s answer.
     */
    private function call(?\stdClass $user, string $name, array $args): array {
        if ($user === null) {
            $this->setGuestUser();
        } else {
            $this->setUser($user);
        }
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function('mod_interactivevideo_' . $name, $args, true);
    }

    /**
     * Assert a call succeeded and return its data.
     *
     * @param array $result call_external_function()'s answer.
     * @return array
     */
    private function data(array $result): array {
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return $result['data'];
    }

    /**
     * Assert a call failed with an error code.
     *
     * @param array $result call_external_function()'s answer.
     * @param string $errorcode The expected code.
     * @return void
     */
    private function assert_refused(array $result, string $errorcode): void {
        $this->assertTrue($result['error'], 'the call was not refused');
        $this->assertSame($errorcode, $result['exception']->errorcode);
    }

    /**
     * Take mod/interactivevideo:addinstance away from editing teachers in the course.
     *
     * @return void
     */
    private function prohibit_addinstance(): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/interactivevideo:addinstance', CAP_PROHIBIT, $roleid, \context_course::instance($this->course->id));
        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * The arguments of each service that names a session, for the shared refusals.
     *
     * @return array
     */
    public static function session_services(): array {
        return [
            'upload_status' => ['upload_status'],
            'take_over_upload' => ['take_over_upload'],
            'discard_upload' => ['discard_upload'],
            'acknowledge_upload' => ['acknowledge_upload'],
        ];
    }

    /**
     * A service that names a session refuses another user's (as a missing one), the guest, and an owner without
     * the capability.
     *
     * The control is the owner's own call, which passes the authorisation (it may then fail on the session's
     * state, as acknowledge_upload does on a session with nothing to acknowledge: that is not a refusal of
     * the caller).
     *
     * @param string $service The service.
     * @return void
     */
    #[DataProvider('session_services')]
    public function test_session_services_authorise_on_the_session(string $service): void {
        $row = $this->start_session($this->teacher, $this->course, 100);
        $this->expire_lease((int) $row->id);
        $args = ['uploadid' => (int) $row->id];

        // Another user's session answers as a missing one.
        $this->assert_refused($this->call($this->colleague, $service, $args), 'uploadnotfound');
        $this->assert_refused($this->call($this->colleague, $service, ['uploadid' => (int) $row->id + 1000]), 'uploadnotfound');
        $this->assert_refused($this->call(null, $service, $args), 'guestsarenotallowed');
        // A student is not the owner either, so the session is missing to them; the capability refusal of
        // the owner is the case at the end.
        $this->assert_refused($this->call($this->student, $service, $args), 'uploadnotfound');

        $own = $this->call($this->teacher, $service, $args);
        if ($service === 'acknowledge_upload') {
            $this->assert_refused($own, 'uploadnotacknowledgeable');
        } else {
            $this->data($own);
        }

        $row = $this->start_session($this->teacher, $this->course, 100, 'another');
        $this->expire_lease((int) $row->id);
        $this->prohibit_addinstance();
        $this->assert_refused($this->call($this->teacher, $service, ['uploadid' => (int) $row->id]), 'nopermissions');
    }

    /**
     * start_upload creates a session with a lease for the caller, the chunk URL and the chunk size.
     *
     * @return void
     */
    public function test_start_upload_creates_a_session(): void {
        global $CFG;
        // The router's base path is decided once per DI container, and a site's config.php may set routerconfigured.
        $CFG->routerconfigured = false;
        \core\di::reset_container();
        $data = $this->data($this->call($this->teacher, 'start_upload', [
            'courseid' => (int) $this->course->id,
            'filename' => 'Lesson: one.mp4',
            'filesize' => 5000,
            'fingerprint' => 'ABC123',
        ]));

        $this->assertFalse($data['resumed']);
        $this->assertSame('created', $data['state']);
        $this->assertSame(0, $data['receivedbytes']);
        $this->assertSame(32, strlen($data['lease']));
        $this->assertFalse($data['leaseheld']);
        $this->assertSame(upload_session::max_chunk_bytes(), $data['maxchunkbytes']);
        $this->assertLessThanOrEqual(upload_session::MAX_CHUNK_BYTES, $data['maxchunkbytes']);
        $this->assertStringEndsWith('/mod_interactivevideo/upload/' . $data['uploadid'] . '/chunk', $data['chunkurl']);
        $this->assertStringStartsWith($CFG->wwwroot . '/r.php/', $data['chunkurl'], 'no routerconfigured: through r.php');
        $row = upload_session::get($data['uploadid']);
        $this->assertSame('Lesson one.mp4', $row->filename, 'cleaned as a file name');
        $this->assertSame('abc123', $row->fingerprint);
        $this->assertSame((int) $this->teacher->id, (int) $row->userid);
        $this->assertSame(\context_course::instance($this->course->id)->id, (int) $row->contextid);

        // With the router configured the URL has no r.php.
        $CFG->routerconfigured = true;
        \core\di::reset_container();
        $this->assertSame(
            $CFG->wwwroot . '/mod_interactivevideo/upload/' . $data['uploadid'] . '/chunk',
            upload_session::chunk_url((int) $data['uploadid'])
        );
    }

    /**
     * The same file resumes its session: without a token while the lease is live, with a new one after.
     *
     * Another user with the same file gets a session of their own, so the match is the owner's too.
     *
     * @return void
     */
    public function test_start_upload_resumes_the_same_file(): void {
        $args = ['courseid' => (int) $this->course->id, 'filename' => 'a.mp4', 'filesize' => 5000, 'fingerprint' => 'f1'];
        $first = $this->data($this->call($this->teacher, 'start_upload', $args));

        $again = $this->data($this->call($this->teacher, 'start_upload', $args));
        $this->assertTrue($again['resumed']);
        $this->assertSame($first['uploadid'], $again['uploadid']);
        $this->assertSame('', $again['lease'], 'a live lease is never handed to a second caller');
        $this->assertTrue($again['leaseheld']);
        $this->assertGreaterThan(0, $again['leaserenewed']);

        $this->expire_lease($first['uploadid']);
        $resumed = $this->data($this->call($this->teacher, 'start_upload', $args));
        $this->assertSame($first['uploadid'], $resumed['uploadid']);
        $this->assertSame(32, strlen($resumed['lease']));
        $this->assertNotSame($first['lease'], $resumed['lease']);
        $this->assertFalse($resumed['leaseheld']);

        $theirs = $this->data($this->call($this->colleague, 'start_upload', $args));
        $this->assertNotSame($first['uploadid'], $theirs['uploadid']);
        $this->assertFalse($theirs['resumed']);

        $other = $this->data($this->call($this->teacher, 'start_upload', ['filesize' => 5001] + $args));
        $this->assertNotSame($first['uploadid'], $other['uploadid'], 'another size is another file');
    }

    /**
     * start_upload stores whether the browser says it converted the file, off unless it says so.
     *
     * @return void
     */
    public function test_start_upload_records_a_conversion(): void {
        $args = ['courseid' => (int) $this->course->id, 'filename' => 'a.mp4', 'filesize' => 5000, 'fingerprint' => 'f1'];
        $plain = $this->data($this->call($this->teacher, 'start_upload', $args));
        $this->assertSame(0, (int) upload_session::get($plain['uploadid'])->converted, 'not converted unless the browser says');

        $converted = $this->data(
            $this->call($this->teacher, 'start_upload', ['fingerprint' => 'f2', 'converted' => true] + $args)
        );
        $this->assertNotSame($plain['uploadid'], $converted['uploadid']);
        $this->assertSame(1, (int) upload_session::get($converted['uploadid'])->converted);

        $notconverted = $this->data(
            $this->call($this->teacher, 'start_upload', ['fingerprint' => 'f3', 'converted' => false] + $args)
        );
        $this->assertSame(0, (int) upload_session::get($notconverted['uploadid'])->converted);
    }

    /**
     * start_upload refuses a size above videomaxbytes, the guest and a caller without the capability.
     *
     * @return void
     */
    public function test_start_upload_refusals(): void {
        global $DB;
        set_config('videomaxbytes', 1000, 'mod_interactivevideo');
        $args = ['courseid' => (int) $this->course->id, 'filename' => 'a.mp4', 'filesize' => 1001, 'fingerprint' => 'f1'];

        $this->assert_refused($this->call($this->teacher, 'start_upload', $args), 'uploadtoolarge');
        $this->assert_refused($this->call(null, 'start_upload', ['filesize' => 1000] + $args), 'guestsarenotallowed');
        $this->assert_refused($this->call($this->student, 'start_upload', ['filesize' => 1000] + $args), 'nopermissions');
        $this->data($this->call($this->teacher, 'start_upload', ['filesize' => 1000] + $args));
        $this->assertSame(1, $DB->count_records(upload_session::TABLE));
    }

    /**
     * upload_status tells the caller's own lease from another writer's, and carries the server's verdict.
     *
     * @return void
     */
    public function test_upload_status(): void {
        $row = $this->start_session($this->teacher, $this->course, 100);

        $data = $this->data($this->call($this->teacher, 'upload_status', ['uploadid' => (int) $row->id]));
        $this->assertTrue($data['leaseheld'], 'without a token, the lease is somebody else\'s');
        $this->assertFalse($data['hasverdict']);
        $this->assertArrayNotHasKey('verdict', $data);
        $args = ['uploadid' => (int) $row->id, 'lease' => $row->leasetoken];
        $data = $this->data($this->call($this->teacher, 'upload_status', $args));
        $this->assertFalse($data['leaseheld'], 'its own token');
        $this->assertGreaterThan(time(), $data['expires']);

        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);
        $ready = $this->received_session($this->teacher, $this->course, 'warned bytes');
        (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement(['container' => 'matroska']))))
            ->finalise((int) $ready->id);
        $data = $this->data($this->call($this->teacher, 'upload_status', ['uploadid' => (int) $ready->id]));
        $this->assertSame('ready', $data['state']);
        $this->assertTrue($data['needsack']);
        $this->assertSame(0, $data['expires']);
        $this->assertTrue($data['hasverdict']);
        $this->assertSame('warn', $data['verdict']['outcome']);
        $this->assertSame(rule_set::RULES, array_column($data['verdict']['rules'], 'rule'));
        $this->assertFalse($data['verdict']['canbypass']);
        $this->assertNotSame('', $data['verdict']['acktext']);
    }

    /**
     * take_over_upload is refused while the lease is live and grants a new one after it expired.
     *
     * @return void
     */
    public function test_take_over_upload(): void {
        $row = $this->start_session($this->teacher, $this->course, 100);
        $this->assert_refused($this->call($this->teacher, 'take_over_upload', ['uploadid' => (int) $row->id]), 'uploadleaseheld');

        $this->expire_lease((int) $row->id);
        $data = $this->data($this->call($this->teacher, 'take_over_upload', ['uploadid' => (int) $row->id]));
        $this->assertSame(32, strlen($data['lease']));
        $this->assertNotSame($row->leasetoken, $data['lease']);
        $this->assertSame($data['lease'], upload_session::get((int) $row->id)->leasetoken);
        $this->assertFalse($data['leaseheld']);

        $done = $this->received_session($this->teacher, $this->course, 'done');
        $this->expire_lease((int) $done->id);
        $result = $this->call($this->teacher, 'take_over_upload', ['uploadid' => (int) $done->id]);
        $this->assert_refused($result, 'uploadnotwritable');
    }

    /**
     * discard_upload ends an active session and deletes what was received; a rejected one stays.
     *
     * @return void
     */
    public function test_discard_upload(): void {
        $row = $this->received_session($this->teacher, $this->course, 'bytes', upload_session::STATE_UPLOADING);
        $this->assertFileExists(upload_store::part_path((int) $row->id));

        $data = $this->data($this->call($this->teacher, 'discard_upload', ['uploadid' => (int) $row->id]));
        $this->assertSame('discarded', $data['state']);
        $this->assertSame('', upload_session::get((int) $row->id)->leasetoken);
        $this->assertFileDoesNotExist(upload_store::part_path((int) $row->id));

        $rejected = $this->received_session($this->teacher, $this->course, 'rejected', upload_session::STATE_REJECTED);
        $result = $this->call($this->teacher, 'discard_upload', ['uploadid' => (int) $rejected->id]);
        $this->assert_refused($result, 'uploadnotdiscardable');
        $this->assertSame('rejected', upload_session::get((int) $rejected->id)->state);
    }

    /**
     * A ready video no activity has used is discarded by its uploader alone, with its draft; a used one stays.
     *
     * Each refusal leaves the session ready and its draft whole; the control, the uploader's own call on an
     * unused one, empties the draft, so the listing no longer offers it and core has nothing left to purge.
     *
     * @return void
     */
    public function test_discard_a_ready_upload(): void {
        $ready = $this->ready_session($this->teacher, 'unused ready bytes');
        $args = ['uploadid' => (int) $ready->id];

        $this->assert_refused($this->call($this->colleague, 'discard_upload', $args), 'uploadnotfound');
        $this->assert_ready_and_drafted($ready);

        $used = $this->ready_session($this->teacher, 'used ready bytes');
        upload_session::mark_used((int) $this->teacher->id, (int) $this->course->id, [sha1('used ready bytes')]);
        $this->assertGreaterThan(0, (int) upload_session::get((int) $used->id)->usedtime);
        $result = $this->call($this->teacher, 'discard_upload', ['uploadid' => (int) $used->id]);
        $this->assert_refused($result, 'uploadnotdiscardable');
        $this->assert_ready_and_drafted($used);

        $sink = $this->redirectEvents();
        $data = $this->data($this->call($this->teacher, 'discard_upload', $args));
        $this->assertSame('discarded', $data['state']);
        $this->assertSame(0, (int) upload_session::get((int) $ready->id)->draftitemid);
        $this->assertSame([], $this->draft_files($ready));
        $events = array_filter(
            $sink->get_events(),
            fn($event): bool => $event instanceof \mod_interactivevideo\event\video_upload_discarded
        );
        $this->assertCount(1, $events);

        $list = $this->data($this->call($this->teacher, 'list_incomplete_uploads', [
            'courseid' => (int) $this->course->id,
            'includeready' => true,
        ]));
        $this->assertNotContains((int) $ready->id, array_column($list['uploads'], 'uploadid'));

        $other = $this->ready_session($this->teacher, 'other ready bytes');
        $this->prohibit_addinstance();
        $this->assert_refused($this->call($this->teacher, 'discard_upload', ['uploadid' => (int) $other->id]), 'nopermissions');
        $this->assert_ready_and_drafted($other);
    }

    /**
     * A ready session of a user's, finalised as cron would, its file in the user's draft area.
     *
     * @param \stdClass $user The uploader.
     * @param string $bytes The content.
     * @return \stdClass
     */
    private function ready_session(\stdClass $user, string $bytes): \stdClass {
        $row = $this->received_session($user, $this->course, $bytes);
        (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement())))->finalise((int) $row->id);
        $row = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_READY, $row->state);
        return $row;
    }

    /**
     * The files of a session's draft area.
     *
     * @param \stdClass $row The session as it was when ready.
     * @return array
     */
    private function draft_files(\stdClass $row): array {
        return get_file_storage()->get_area_files(
            \context_user::instance((int) $row->userid)->id,
            'user',
            'draft',
            (int) $row->draftitemid,
            'id',
            false
        );
    }

    /**
     * Assert a session is still ready and its draft still holds its video.
     *
     * @param \stdClass $row The session as it was when ready.
     * @return void
     */
    private function assert_ready_and_drafted(\stdClass $row): void {
        $now = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_READY, $now->state);
        $this->assertSame((int) $row->draftitemid, (int) $now->draftitemid);
        $this->assertCount(1, $this->draft_files($row));
    }

    /**
     * list_incomplete_uploads lists the caller's active sessions in the course, and nobody else's.
     *
     * @return void
     */
    public function test_list_incomplete_uploads(): void {
        $othercourse = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($this->teacher->id, $othercourse->id, 'editingteacher');
        $mine = $this->start_session($this->teacher, $this->course, 100, 'mine');
        $received = $this->received_session($this->teacher, $this->course, 'received');
        $this->received_session($this->teacher, $this->course, 'ready', upload_session::STATE_READY);
        $this->start_session($this->colleague, $this->course, 100, 'theirs');
        $this->start_session($this->teacher, $othercourse, 100, 'elsewhere');

        $data = $this->data($this->call($this->teacher, 'list_incomplete_uploads', ['courseid' => (int) $this->course->id]));
        $this->assertEqualsCanonicalizing([(int) $mine->id, (int) $received->id], array_column($data['uploads'], 'uploadid'));

        $args = ['courseid' => (int) $this->course->id];
        $this->assert_refused($this->call(null, 'list_incomplete_uploads', $args), 'guestsarenotallowed');
        $this->assert_refused($this->call($this->student, 'list_incomplete_uploads', $args), 'nopermissions');
    }

    /**
     * The acknowledgement records the violations the server recorded, whatever the caller sends or the rules
     * say now; it is idempotent, and clears the session's flag.
     *
     * @return void
     */
    public function test_acknowledge_upload_records_the_servers_verdict(): void {
        global $DB;
        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);
        $row = $this->received_session($this->teacher, $this->course, 'warned bytes');
        (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement(['container' => 'matroska']))))
            ->finalise((int) $row->id);
        // The rules change after the verdict: the acknowledgement must not re-evaluate.
        self::set_rule_mode('container', rule_set::MODE_OFF);

        // The caller cannot send violations of its own: the service takes none.
        $forged = $this->call($this->teacher, 'acknowledge_upload', [
            'uploadid' => (int) $row->id,
            'violations' => [['rule' => 'bitrate', 'mode' => 'off']],
        ]);
        $this->assertTrue($forged['error']);
        $this->assertSame(0, $DB->count_records('interactivevideo_videoack'));

        $data = $this->data($this->call($this->teacher, 'acknowledge_upload', ['uploadid' => (int) $row->id]));
        $expected = [['rule' => 'container', 'mode' => 'informative']];
        $this->assertSame($expected, $data['violations']);
        $ack = $DB->get_record('interactivevideo_videoack', ['id' => $data['ackid']], '*', MUST_EXIST);
        $this->assertSame($expected, json_decode($ack->violations, true));
        $probe = json_decode((string) upload_session::get((int) $row->id)->verdict, true);
        $this->assertSame($expected, array_values(array_map(
            fn(array $result): array => ['rule' => $result['rule'], 'mode' => $result['mode']],
            array_filter($probe['rules'], fn(array $result): bool => !$result['passed'] && $result['mode'] !== 'off')
        )), 'the same violations as the verdict recorded on the session');
        $this->assertSame((int) $this->teacher->id, (int) $ack->userid);
        $this->assertSame(\context_course::instance($this->course->id)->id, (int) $ack->contextid);
        $this->assertSame(sha1('warned bytes'), $ack->contenthash);
        $this->assertNotSame('', $ack->acktext);
        $this->assertSame(0, (int) upload_session::get((int) $row->id)->needsack);

        $again = $this->data($this->call($this->teacher, 'acknowledge_upload', ['uploadid' => (int) $row->id]));
        $this->assertSame($data['ackid'], $again['ackid']);
        $this->assertSame(1, $DB->count_records('interactivevideo_videoack'));
    }

    /**
     * A bypassed block is acknowledged only by a holder of the bypass now.
     *
     * @return void
     */
    public function test_acknowledging_a_block_needs_the_bypass(): void {
        global $DB;
        self::set_rule_mode('container', rule_set::MODE_REQUIRED);
        $row = $this->received_session($this->manager, $this->course, 'blocked bytes');
        (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement(['container' => 'matroska']))))
            ->finalise((int) $row->id);
        $this->assertSame(1, (int) upload_session::get((int) $row->id)->needsack);

        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $context = \context_course::instance($this->course->id);
        assign_capability('mod/interactivevideo:bypassvideorules', CAP_PROHIBIT, $managerrole, $context);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assert_refused($this->call($this->manager, 'acknowledge_upload', ['uploadid' => (int) $row->id]), 'nopermissions');

        unassign_capability('mod/interactivevideo:bypassvideorules', $managerrole, $context->id);
        accesslib_clear_all_caches_for_unit_testing();
        $data = $this->data($this->call($this->manager, 'acknowledge_upload', ['uploadid' => (int) $row->id]));
        $this->assertSame([['rule' => 'container', 'mode' => 'required']], $data['violations']);
    }

    /**
     * Two uploads of the same bytes, judged under different rules, each acknowledge their own violations.
     *
     * The second finalisation replaces the shared probe row of the content hash; the first session keeps the
     * verdict it was judged with, on its own row.
     *
     * @return void
     */
    public function test_each_session_acknowledges_its_own_verdict(): void {
        global $DB;
        $matroska = fake_ffprobe::measurement(['container' => 'matroska']);

        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);
        $first = $this->received_session($this->teacher, $this->course, 'the same bytes');
        (new upload_finaliser(new fake_ffprobe($matroska)))->finalise((int) $first->id);

        self::set_rule_mode('container', rule_set::MODE_REQUIRED);
        $second = $this->received_session($this->manager, $this->course, 'the same bytes');
        (new upload_finaliser(new fake_ffprobe($matroska)))->finalise((int) $second->id);
        $json = $DB->get_field('interactivevideo_videoprobe', 'verdict', ['contenthash' => sha1('the same bytes')]);
        $shared = json_decode($json, true);
        $this->assertSame('block', $shared['outcome'], 'precondition: the shared row holds the second verdict');

        $status = $this->data($this->call($this->teacher, 'upload_status', ['uploadid' => (int) $first->id]));
        $this->assertSame('warn', $status['verdict']['outcome']);
        $data = $this->data($this->call($this->teacher, 'acknowledge_upload', ['uploadid' => (int) $first->id]));
        $this->assertSame([['rule' => 'container', 'mode' => 'informative']], $data['violations']);

        $data = $this->data($this->call($this->manager, 'acknowledge_upload', ['uploadid' => (int) $second->id]));
        $this->assertSame([['rule' => 'container', 'mode' => 'required']], $data['violations']);
    }

    /**
     * A user may have three active uploads site-wide; the fourth is refused, resuming one is not, and
     * finishing one frees a slot.
     *
     * @return void
     */
    public function test_active_sessions_are_capped(): void {
        $othercourse = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($this->teacher->id, $othercourse->id, 'editingteacher');
        $args = fn(string $fingerprint, \stdClass $course): array => [
            'courseid' => (int) $course->id,
            'filename' => 'a.mp4',
            'filesize' => 5000,
            'fingerprint' => $fingerprint,
        ];
        $first = $this->data($this->call($this->teacher, 'start_upload', $args('one', $this->course)));
        $this->data($this->call($this->teacher, 'start_upload', $args('two', $this->course)));
        $this->data($this->call($this->teacher, 'start_upload', $args('three', $othercourse)));
        $this->assertSame(upload_session::MAX_ACTIVE_SESSIONS, 3);

        $this->assert_refused($this->call($this->teacher, 'start_upload', $args('four', $this->course)), 'uploadtoomany');
        $this->data($this->call($this->teacher, 'start_upload', $args('one', $this->course)));
        $this->data($this->call($this->colleague, 'start_upload', $args('four', $this->course)));

        $this->data($this->call($this->teacher, 'discard_upload', ['uploadid' => $first['uploadid']]));
        $fourth = $this->data($this->call($this->teacher, 'start_upload', $args('four', $this->course)));
        $this->assertFalse($fourth['resumed']);
    }
}
