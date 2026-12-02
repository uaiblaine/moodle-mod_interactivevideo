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
use GuzzleHttp\Psr7\Utils;
use mod_interactivevideo\local\coursestaff;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * The chunk route refuses a teacher whose own enrolment has lapsed, in a course with password-less guest access.
 *
 * The teacher keeps mod/interactivevideo:addinstance through the role the enrolment gave, and
 * can_access_course(..., true) admits them there as a temporary guest; the route asks
 * {@see coursestaff::enters()}, so the chunk is refused and nothing is written.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_session::class)]
final class upload_lapsed_test extends route_testcase {
    use video_upload_fixtures;

    /**
     * Drop the sesskey a request may plant in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Post a chunk as the current user, as its own HTTP request (see upload_controller_test::post_chunk()).
     *
     * @param \stdClass $row The session, with its lease token.
     * @param string $bytes The chunk.
     * @return ResponseInterface
     */
    private function post_chunk(\stdClass $row, string $bytes): ResponseInterface {
        global $PAGE, $OUTPUT, $COURSE, $SITE;
        $query = [
            'start' => 0,
            'end' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'lease' => $row->leasetoken,
            'sesskey' => sesskey(),
        ];
        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        $COURSE = clone($SITE);
        return $this->process_request(
            'POST',
            'mod_interactivevideo/upload/' . $row->id . '/chunk?' . http_build_query($query, '', '&'),
            route_loader_interface::ROUTE_GROUP_PAGE,
            ['Accept' => 'application/json'],
            Utils::streamFor($bytes),
            'application/octet-stream'
        );
    }

    /**
     * Set the teacher's manual enrolment, through core's own write.
     *
     * @param \stdClass $user The teacher.
     * @param \stdClass $course The course.
     * @param int $status ENROL_USER_SUSPENDED or ENROL_USER_ACTIVE.
     * @return void
     */
    private function set_enrolment(\stdClass $user, \stdClass $course, int $status): void {
        global $DB;
        $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($manual, (int) $user->id, $status);
    }

    /**
     * A lapsed teacher's chunk is refused with 403 and nothing written; enrolled again, the same chunk is written.
     *
     * @return void
     */
    public function test_a_lapsed_teacher_let_in_as_a_guest_writes_no_chunk(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $row = $this->start_session($teacher, $course, 12);

        $guest = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        $DB->set_field('enrol', 'password', '', ['id' => $guest->id]);
        enrol_get_plugin('guest')->update_status($guest, ENROL_INSTANCE_ENABLED);
        $this->set_enrolment($teacher, $course, ENROL_USER_SUSPENDED);
        $this->setUser($teacher);
        $context = \context_course::instance($course->id);
        $this->assertTrue(has_capability('mod/interactivevideo:addinstance', $context), 'the role survives');
        $this->assertTrue(can_access_course($course, null, '', true), 'core lets them in as a temporary guest');

        $response = $this->post_chunk($row, 'abcd');
        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('noaccess', json_decode((string) $response->getBody(), true)['error']);
        $this->assertSame(0, (int) upload_session::get((int) $row->id)->receivedbytes);

        $this->set_enrolment($teacher, $course, ENROL_USER_ACTIVE);
        $this->setUser(null);
        $this->setUser($teacher);
        $control = $this->post_chunk($row, 'abcd');
        $this->assertSame(200, $control->getStatusCode(), (string) $control->getBody());
        $this->assertSame(4, (int) upload_session::get((int) $row->id)->receivedbytes);
    }
}
