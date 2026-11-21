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

namespace mod_interactivevideo\route\controller;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/video_upload_fixtures.php');

use core\router\route_loader_interface;
use core\tests\router\route_testcase;
use core_external\external_api;
use GuzzleHttp\Psr7\Utils;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\upload_store;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * The chunk route of the resumable video upload, through the real router.
 *
 * Every request goes through the page group's middleware as a browser's would: the route's login
 * requirement, the query validation that drops undeclared parameters, the body as a PSR-7 stream. Each
 * refusal has a control: the same request succeeds when the one thing it lacks is supplied.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_controller::class)]
#[CoversClass(upload_session::class)]
final class upload_controller_test extends route_testcase {
    use video_upload_fixtures;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, the uploader. */
    private $teacher;

    /**
     * A course with an editing teacher.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * resetAfterTest() does not restore superglobals: drop the sesskey the service calls plant in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Post a chunk as the current user, as its own HTTP request.
     *
     * Each chunk is a request of its own in production, so the page globals one request leaves behind are
     * reset first, as core resets them between tests (phpunit_util::reset_all_data()): a fresh $PAGE, $OUTPUT
     * and $COURSE. The session ($USER, $SESSION) is what setUser() left, as a browser's cookie would keep it.
     *
     * @param int $uploadid The session.
     * @param int $start The first byte.
     * @param string $bytes The chunk.
     * @param string $lease The lease token.
     * @param array $override Query values to replace (sesskey, sha256, end) or drop (null).
     * @return ResponseInterface
     */
    private function post_chunk(int $uploadid, int $start, string $bytes, string $lease, array $override = []): ResponseInterface {
        global $PAGE, $OUTPUT, $COURSE, $SITE;
        $query = array_merge([
            'start' => $start,
            'end' => $start + strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'lease' => $lease,
            'sesskey' => sesskey(),
        ], $override);
        $query = array_filter($query, fn($value): bool => $value !== null);

        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        $COURSE = clone($SITE);

        return $this->process_request(
            'POST',
            'mod_interactivevideo/upload/' . $uploadid . '/chunk?' . http_build_query($query, '', '&'),
            route_loader_interface::ROUTE_GROUP_PAGE,
            ['Accept' => 'application/json'],
            Utils::streamFor($bytes),
            'application/octet-stream'
        );
    }

    /**
     * The JSON body of an answer.
     *
     * @param ResponseInterface $response The answer.
     * @return array
     */
    private static function body(ResponseInterface $response): array {
        return (array) json_decode((string) $response->getBody(), true);
    }

    /**
     * The part file's content, or null when there is none.
     *
     * @param int $uploadid The session.
     * @return string|null
     */
    private static function part(int $uploadid): ?string {
        $path = upload_store::part_path($uploadid);
        clearstatcache(true, $path);
        return is_file($path) ? file_get_contents($path) : null;
    }

    /**
     * The finalisation tasks queued for a session.
     *
     * @param int $uploadid The session.
     * @return int
     */
    private static function queued_finalisations(int $uploadid): int {
        $tasks = \core\task\manager::get_adhoc_tasks('\\mod_interactivevideo\\task\\finalise_upload');
        return count(array_filter($tasks, fn($task): bool => (int) ($task->get_custom_data()->uploadid ?? 0) === $uploadid));
    }

    /**
     * A chunk is written at its offset, the lease is renewed, and the next chunk resumes from the received bytes.
     *
     * @return void
     */
    public function test_a_chunk_is_written_and_resumed(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);

        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $answer = self::body($response);
        $this->assertSame('uploading', $answer['state']);
        $this->assertSame(4, $answer['receivedbytes']);
        $this->assertSame(12, $answer['filesize']);
        $this->assertGreaterThan(time(), $answer['leaseexpires']);
        $this->assertSame('abcd', self::part((int) $row->id));

        // Resumed from what the server holds, as a page would after a reload.
        $response = $this->post_chunk((int) $row->id, 4, 'efgh', $row->leasetoken);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(8, self::body($response)['receivedbytes']);
        $this->assertSame('abcdefgh', self::part((int) $row->id));
        $this->assertSame(8, (int) upload_session::get((int) $row->id)->receivedbytes);
        $this->assertSame(0, self::queued_finalisations((int) $row->id), 'not the last chunk');
    }

    /**
     * Resending a chunk after a lost answer rewrites the same range: nothing is appended twice.
     *
     * An earlier range resent also cuts the file at its end, so the file never runs past what the row says.
     *
     * @return void
     */
    public function test_a_resent_chunk_rewrites_the_same_range(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);
        $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);

        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(4, self::body($response)['receivedbytes']);
        $this->assertSame('abcd', self::part((int) $row->id), 'the same four bytes, not eight');

        $this->post_chunk((int) $row->id, 4, 'efgh', $row->leasetoken);
        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $this->assertSame(4, self::body($response)['receivedbytes']);
        $this->assertSame('abcd', self::part((int) $row->id), 'truncated at the rewritten range');
    }

    /**
     * A chunk that starts past the received bytes would leave a hole: refused with where to go on from.
     *
     * @return void
     */
    public function test_a_range_past_the_received_bytes_is_refused(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);
        $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);

        $response = $this->post_chunk((int) $row->id, 6, 'gh', $row->leasetoken);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('badrange', self::body($response)['error']);
        $this->assertSame(4, self::body($response)['receivedbytes']);
        $this->assertSame('abcd', self::part((int) $row->id));

        // Past the announced size.
        $response = $this->post_chunk((int) $row->id, 4, str_repeat('x', 9), $row->leasetoken);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('abcd', self::part((int) $row->id));

        // Control: the chunk that starts at the received bytes is written.
        $this->assertSame(200, $this->post_chunk((int) $row->id, 4, 'efgh', $row->leasetoken)->getStatusCode());
    }

    /**
     * A chunk larger than the maximum is refused before its body is read.
     *
     * @return void
     */
    public function test_a_chunk_above_the_maximum_is_refused(): void {
        $this->setUser($this->teacher);
        $max = upload_session::max_chunk_bytes();
        $row = $this->start_session($this->teacher, $this->course, $max + 10);

        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken, ['end' => $max + 1]);
        $this->assertSame(413, $response->getStatusCode());
        $this->assertSame($max, self::body($response)['maxchunkbytes']);
        $this->assertNull(self::part((int) $row->id));
    }

    /**
     * The administrator's ceiling is the maximum the route enforces and names, for a proxy that refuses larger bodies.
     *
     * @return void
     */
    public function test_the_ceiling_setting_is_enforced(): void {
        set_config('maxchunkbytes', 1048576, 'mod_interactivevideo');
        $this->setUser($this->teacher);
        $max = upload_session::max_chunk_bytes();
        $this->assertLessThanOrEqual(1048576, $max);
        $row = $this->start_session($this->teacher, $this->course, 2097152);

        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken, ['end' => $max + 1]);
        $this->assertSame(413, $response->getStatusCode());
        $this->assertSame($max, self::body($response)['maxchunkbytes']);

        // Control: the same chunk passes the size check once the ceiling is the default again.
        unset_config('maxchunkbytes', 'mod_interactivevideo');
        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken, ['end' => $max + 1]);
        $this->assertNotSame(413, $response->getStatusCode());
    }

    /**
     * A part file that lost bytes the row counts (gone from the shared disk) is never written past its end.
     *
     * The row is brought back to what the file holds, and the browser is told to go on from there.
     *
     * @return void
     */
    public function test_a_lost_part_file_is_never_written_past_its_end(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);
        $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        unlink(upload_store::part_path((int) $row->id));

        $response = $this->post_chunk((int) $row->id, 4, 'efgh', $row->leasetoken);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(0, self::body($response)['receivedbytes']);
        $this->assertSame(0, (int) upload_session::get((int) $row->id)->receivedbytes);
        $this->assertSame('', (string) self::part((int) $row->id), 'no hole of zeros before the chunk');

        $this->assertSame(200, $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken)->getStatusCode());
        $this->assertSame('abcd', self::part((int) $row->id));
    }

    /**
     * A chunk whose bytes do not match its SHA-256 is not written.
     *
     * @return void
     */
    public function test_a_hash_mismatch_is_refused(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);
        $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);

        $response = $this->post_chunk((int) $row->id, 4, 'efgh', $row->leasetoken, ['sha256' => hash('sha256', 'EFGH')]);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('hashmismatch', self::body($response)['error']);
        $this->assertSame('abcd', self::part((int) $row->id));
        $this->assertSame(4, (int) upload_session::get((int) $row->id)->receivedbytes);
    }

    /**
     * Another user's session is refused, even with its lease token, with the very answer a missing id gets, so
     * ids cannot be probed; its owner writes it.
     *
     * @return void
     */
    public function test_another_users_session_answers_as_a_missing_one(): void {
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $row = $this->start_session($this->teacher, $this->course, 12);

        $this->setUser($other);
        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $missing = $this->post_chunk((int) $row->id + 1000, 0, 'abcd', $row->leasetoken);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['error' => 'nosession'], self::body($response));
        $this->assertSame($missing->getStatusCode(), $response->getStatusCode());
        $this->assertSame(self::body($missing), self::body($response));
        $this->assertNull(self::part((int) $row->id));

        $this->setUser($this->teacher);
        $control = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $this->assertSame(200, $control->getStatusCode(), (string) $control->getBody());
        $this->assertSame('abcd', self::part((int) $row->id));
    }

    /**
     * An owner whose enrolment is suspended may not enter the course, so writes nothing, although the role
     * assignment, and with it the capability, is still there; an active teacher writes.
     *
     * @return void
     */
    public function test_a_suspended_enrolment_is_refused(): void {
        $suspended = $this->getDataGenerator()->create_and_enrol(
            $this->course,
            'editingteacher',
            null,
            'manual',
            0,
            0,
            ENROL_USER_SUSPENDED
        );
        $row = $this->start_session($suspended, $this->course, 12);
        $this->assertTrue(has_capability(
            'mod/interactivevideo:addinstance',
            \context_course::instance($this->course->id),
            $suspended
        ), 'precondition: the capability alone would let it through');

        $this->setUser($suspended);
        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('noaccess', self::body($response)['error']);
        $this->assertNull(self::part((int) $row->id));

        $this->setUser($this->teacher);
        $active = $this->start_session($this->teacher, $this->course, 12);
        $control = $this->post_chunk((int) $active->id, 0, 'abcd', $active->leasetoken);
        $this->assertSame(200, $control->getStatusCode(), (string) $control->getBody());
        $this->assertSame('abcd', self::part((int) $active->id));
    }

    /**
     * An owner who lost mod/interactivevideo:addinstance in the session's course writes nothing more.
     *
     * @return void
     */
    public function test_an_owner_without_the_capability_is_refused(): void {
        global $DB;
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);
        $this->assertSame(200, $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken)->getStatusCode());

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/interactivevideo:addinstance', CAP_PROHIBIT, $roleid, \context_course::instance($this->course->id));
        accesslib_clear_all_caches_for_unit_testing();
        $response = $this->post_chunk((int) $row->id, 4, 'efgh', $row->leasetoken);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('nopermission', self::body($response)['error']);
        $this->assertSame('abcd', self::part((int) $row->id));
    }

    /**
     * A second writer is refused while the first one's lease is live, and goes on once it has taken the
     * lease over after it expired; the first writer is then the one refused.
     *
     * @return void
     */
    public function test_a_live_lease_of_another_writer_is_refused_until_taken_over(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);
        $first = (string) $row->leasetoken;
        $this->post_chunk((int) $row->id, 0, 'abcd', $first);

        // A second tab has no token: it cannot take the lease, and a chunk with any other token is refused.
        $_POST['sesskey'] = sesskey();
        $takeover = external_api::call_external_function('mod_interactivevideo_take_over_upload', ['uploadid' => $row->id], true);
        $this->assertTrue($takeover['error']);
        $this->assertSame('uploadleaseheld', $takeover['exception']->errorcode);
        $response = $this->post_chunk((int) $row->id, 4, 'efgh', 'sometoken');
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('leaseheld', self::body($response)['error']);
        $this->assertGreaterThan(0, self::body($response)['leaserenewed']);

        // The first writer goes quiet; the second takes over.
        $this->expire_lease((int) $row->id);
        $_POST['sesskey'] = sesskey();
        $takeover = external_api::call_external_function('mod_interactivevideo_take_over_upload', ['uploadid' => $row->id], true);
        $this->assertFalse($takeover['error'], json_encode($takeover['exception'] ?? null));
        $second = $takeover['data']['lease'];
        $this->assertNotSame('', $second);
        $this->assertNotSame($first, $second);

        $response = $this->post_chunk((int) $row->id, 4, 'efgh', $second);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(8, self::body($response)['receivedbytes']);

        $response = $this->post_chunk((int) $row->id, 8, 'ijkl', $first);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('leaseheld', self::body($response)['error']);
        $this->assertSame('abcdefgh', self::part((int) $row->id));
    }

    /**
     * The holder's own expired lease is refused too: it has to take the lease over, like anyone.
     *
     * @return void
     */
    public function test_an_expired_lease_is_refused(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);
        $this->expire_lease((int) $row->id);

        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('leaseexpired', self::body($response)['error']);
        $this->assertNull(self::part((int) $row->id));
    }

    /**
     * Without the session key nothing is written, whether it is wrong or missing.
     *
     * @return void
     */
    public function test_a_request_without_the_sesskey_is_refused(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 12);

        foreach (['wrong', null] as $sesskey) {
            $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken, ['sesskey' => $sesskey]);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame('sesskey', self::body($response)['error']);
            $this->assertNull(self::part((int) $row->id));
        }
        $this->assertSame(200, $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken)->getStatusCode());
    }

    /**
     * An anonymous request never reaches the method, and the guest user is refused by it.
     *
     * The anonymous request stops at the route's login requirement: it is sent to the login page, which in
     * a test is the exception core raises for a redirect. The method would answer it with its own JSON
     * refusal, so that answer's absence is what proves the route stopped it, with automatic guest login on
     * for the site, which the route turns off.
     *
     * @return void
     */
    public function test_anonymous_and_guest_requests_are_refused(): void {
        global $CFG;
        $row = $this->start_session($this->teacher, $this->course, 12);

        $CFG->autologinguests = 1;
        $this->setUser(null);
        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken, ['sesskey' => 'none']);
        $this->resetDebugging();
        $this->assertGreaterThanOrEqual(300, $response->getStatusCode());
        $this->assertArrayNotHasKey('error', self::body($response), 'stopped by the route, not by the method');
        $this->assertFalse(isloggedin(), 'no guest login on the way');
        $this->assertNull(self::part((int) $row->id));
        $this->assertSame(0, (int) upload_session::get((int) $row->id)->receivedbytes);
        $CFG->autologinguests = 0;

        $this->setGuestUser();
        $response = $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('guest', self::body($response)['error']);
        $this->assertNull(self::part((int) $row->id));

        $this->setUser($this->teacher);
        $this->assertSame(200, $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken)->getStatusCode());
    }

    /**
     * A session that does not exist answers 404.
     *
     * @return void
     */
    public function test_a_missing_session_answers_404(): void {
        $this->setUser($this->teacher);
        $response = $this->post_chunk(999999, 0, 'abcd', 'token');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('nosession', self::body($response)['error']);
    }

    /**
     * The last chunk sets received and queues exactly one finalisation; resending it queues none.
     *
     * @return void
     */
    public function test_the_last_chunk_queues_one_finalisation(): void {
        $this->setUser($this->teacher);
        $row = $this->start_session($this->teacher, $this->course, 8);
        $this->post_chunk((int) $row->id, 0, 'abcd', $row->leasetoken);
        $this->assertSame(0, self::queued_finalisations((int) $row->id));

        $response = $this->post_chunk((int) $row->id, 4, 'efgh', $row->leasetoken);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('received', self::body($response)['state']);
        $this->assertSame(1, self::queued_finalisations((int) $row->id));

        // The answer was lost and the browser resends the last chunk: the same answer, nothing more queued.
        $response = $this->post_chunk((int) $row->id, 4, 'efgh', $row->leasetoken);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('received', self::body($response)['state']);
        $this->assertSame(1, self::queued_finalisations((int) $row->id));
        $this->assertSame('abcdefgh', self::part((int) $row->id));

        // A chunk for bytes the server does not hold, in a session past its last chunk, is refused.
        $response = $this->post_chunk((int) $row->id, 0, 'abcd', 'othertoken');
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('notwritable', self::body($response)['error']);
    }
}
