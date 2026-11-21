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
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * The chunk route in a login-as session opened from a course: like require_login(), it enters that course only.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_session::class)]
final class upload_loginas_test extends route_testcase {
    use video_upload_fixtures;

    /**
     * resetAfterTest() does not restore superglobals: drop the sesskey a request may plant in $_POST.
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
     * An administrator logged in as a teacher from one course writes to the teacher's upload in that course and not to
     * the teacher's upload in another course the teacher also teaches.
     *
     * @return void
     */
    public function test_a_login_as_session_enters_its_own_course_only(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $other = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $generator->enrol_user($teacher->id, $other->id, 'editingteacher');
        $here = $this->start_session($teacher, $course, 12);
        $there = $this->start_session($teacher, $other, 12, 'beef');

        $this->setAdminUser();
        \core\session\manager::loginas((int) $teacher->id, \context_course::instance($course->id));
        $this->assertTrue(\core\session\manager::is_loggedinas(), 'precondition');

        $response = $this->post_chunk($there, 'abcd');
        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('noaccess', json_decode((string) $response->getBody(), true)['error']);
        $this->assertSame(0, (int) upload_session::get((int) $there->id)->receivedbytes);

        $control = $this->post_chunk($here, 'abcd');
        $this->assertSame(200, $control->getStatusCode(), (string) $control->getBody());
        $this->assertSame(4, (int) upload_session::get((int) $here->id)->receivedbytes);
    }
}
