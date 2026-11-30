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
use mod_interactivevideo\local\video\upload_finaliser;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The upload service fields the upload page (js/esm/src/video_upload.ts) reads: the draft of a ready session on
 * upload_status and list_incomplete_uploads, the ready sessions list_incomplete_uploads offers on request, and the
 * fingerprint the page compares a chosen file with. Called through call_external_function(), so
 * the return structures are checked as the browser gets them.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_status::class)]
#[CoversClass(list_incomplete_uploads::class)]
#[CoversClass(video_upload_structures::class)]
final class video_upload_client_shapes_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The uploader. */
    private $teacher;

    /** @var \stdClass Another teacher. */
    private $colleague;

    /**
     * A course with two teachers.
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
    }

    /**
     * Drop the sesskey the calls plant in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Call a service as a user and return its data.
     *
     * @param \stdClass $user The caller.
     * @param string $name The service name without its component prefix.
     * @param array $args The arguments.
     * @return array
     */
    private function data(\stdClass $user, string $name, array $args): array {
        $this->setUser($user);
        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function('mod_interactivevideo_' . $name, $args, true);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return $result['data'];
    }

    /**
     * A ready session of the teacher's, its file in the teacher's draft area.
     *
     * @param string $bytes The content.
     * @return \stdClass
     */
    private function ready(string $bytes): \stdClass {
        $row = $this->received_session($this->teacher, $this->course, $bytes);
        (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement())))->finalise((int) $row->id);
        return upload_session::get((int) $row->id);
    }

    /**
     * upload_status names the ready session's draft, and nothing before it is ready or once the draft is gone.
     *
     * @return void
     */
    public function test_upload_status_carries_the_draft(): void {
        global $DB;
        $writing = $this->start_session($this->teacher, $this->course, 100);
        $data = $this->data($this->teacher, 'upload_status', ['uploadid' => (int) $writing->id]);
        $this->assertSame(0, $data['draftitemid']);
        $this->assertSame('', $data['draftfileurl']);
        $this->assertSame(0, $data['draftexpires']);
        $this->assertSame([0, 0], [$data['videowidth'], $data['videoheight']]);

        $ready = $this->ready('ready bytes');
        $data = $this->data($this->teacher, 'upload_status', ['uploadid' => (int) $ready->id]);
        $this->assertSame('ready', $data['state']);
        $this->assertSame((int) $ready->draftitemid, $data['draftitemid']);
        $this->assertStringContainsString('/user/draft/' . $ready->draftitemid . '/lesson.mp4', $data['draftfileurl']);

        // Core purges a draft area four days after its root directory was created, whatever its files' times:
        // the deadline is read from that record, so an older root moves it earlier.
        $usercontextid = \context_user::instance((int) $this->teacher->id)->id;
        $root = get_file_storage()->get_file($usercontextid, 'user', 'draft', (int) $ready->draftitemid, '/', '.');
        $this->assertNotFalse($root);
        $this->assertSame((int) $root->get_timecreated() + 4 * DAYSECS, $data['draftexpires']);
        $DB->set_field('files', 'timecreated', time() - 3 * DAYSECS, ['id' => $root->get_id()]);
        $data = $this->data($this->teacher, 'upload_status', ['uploadid' => (int) $ready->id]);
        $this->assertEqualsWithDelta(time() + DAYSECS, $data['draftexpires'], 5);

        // Core purges an unused draft area after four days; the session then offers nothing to save.
        get_file_storage()->delete_area_files(
            \context_user::instance((int) $this->teacher->id)->id,
            'user',
            'draft',
            (int) $ready->draftitemid
        );
        $data = $this->data($this->teacher, 'upload_status', ['uploadid' => (int) $ready->id]);
        $this->assertSame(0, $data['draftitemid']);
        $this->assertSame('', $data['draftfileurl']);
        $this->assertSame(0, $data['draftexpires']);
    }

    /**
     * list_incomplete_uploads lists the active sessions with their fingerprint, and the unused ready ones on request.
     *
     * @return void
     */
    public function test_list_offers_the_ready_sessions_on_request(): void {
        $writing = $this->start_session($this->teacher, $this->course, 100, 'abc123');
        $ready = $this->ready('listed bytes');
        $this->start_session($this->colleague, $this->course, 100, 'def456');

        $data = $this->data($this->teacher, 'list_incomplete_uploads', ['courseid' => (int) $this->course->id]);
        $this->assertSame([(int) $writing->id], array_column($data['uploads'], 'uploadid'), 'default: active only, own only');
        $this->assertSame('abc123', $data['uploads'][0]['fingerprint']);
        $this->assertSame(0, $data['uploads'][0]['draftitemid']);

        $args = ['courseid' => (int) $this->course->id, 'includeready' => true];
        $data = $this->data($this->teacher, 'list_incomplete_uploads', $args);
        $ids = array_column($data['uploads'], 'uploadid');
        sort($ids);
        $this->assertSame([(int) $writing->id, (int) $ready->id], $ids);
        $entry = array_values(array_filter($data['uploads'], fn(array $u): bool => $u['uploadid'] === (int) $ready->id))[0];
        $this->assertSame((int) $ready->draftitemid, $entry['draftitemid']);
        $this->assertGreaterThan(time(), $entry['draftexpires'], 'the listing carries the purge deadline too');
        // What tells two uploads of one name apart: the server's measurement of the bytes (fake_ffprobe's defaults).
        $this->assertEqualsWithDelta(600.0, $entry['videoduration'], 0.01);
        $this->assertSame([1280, 720], [$entry['videowidth'], $entry['videoheight']]);
        $this->assertSame((int) $ready->timecreated, $entry['timecreated']);
        $this->assertSame(sha1('listed bytes'), $entry['fingerprint'], 'the fixture fingerprints a file by its SHA-1');

        // A ready session whose draft is gone, used by a saved activity or purged, drops out.
        get_file_storage()->delete_area_files(
            \context_user::instance((int) $this->teacher->id)->id,
            'user',
            'draft',
            (int) $ready->draftitemid
        );
        $data = $this->data($this->teacher, 'list_incomplete_uploads', $args);
        $this->assertSame([(int) $writing->id], array_column($data['uploads'], 'uploadid'));
    }
}
