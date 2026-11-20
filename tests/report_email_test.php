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

namespace mod_interactivevideo;

use mod_interactivevideo\local\report_page;
use mod_interactivevideo\local\report_rows;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The report sends a learner's email address only to a viewer who may read it, and searches it only then.
 *
 * The viewer is an editing teacher. Two settings decide: whether email is in showuseridentity, and whether
 * the teacher holds moodle/site:viewuseridentity; email as a report field grants nothing on its own
 * ({@see \mod_interactivevideo\local\report_field_visibility}). Each case that hides the address has a
 * control that differs from it by one of the two and shows it, and every case reads
 * both ways the report loads its rows (the whole population for the client-side table, one page through
 * the web service) and the server-side search.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\local\report_rows::class)]
#[CoversClass(\mod_interactivevideo\local\report_page::class)]
#[CoversClass(\mod_interactivevideo\external\get_report_page::class)]
#[CoversMethod(\interactivevideo_util::class, 'get_report_data_by_group')]
final class report_email_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The activity instance. */
    private $instance;

    /** @var \stdClass The course module. */
    private $cm;

    /** @var \context_module The module context. */
    private $context;

    /** @var \stdClass The editing teacher who reads the report. */
    private $teacher;

    /** @var \stdClass A learner without a picture, whose address is dora.dias@example.com. */
    private $learner;

    /**
     * A course with one learner and a teacher, and an identity setting that names email.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        set_config('showuseridentity', 'email');
        $this->course = $generator->create_course();
        $this->instance = $generator->create_module('interactivevideo', ['course' => $this->course->id]);
        $this->cm = get_coursemodule_from_id('interactivevideo', $this->instance->cmid, 0, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->learner = $generator->create_and_enrol($this->course, 'student', [
            'firstname' => 'Dora',
            'lastname' => 'Dias',
            'email' => 'dora.dias@example.com',
        ]);
    }

    /**
     * Set the report fields and whether the teacher may see identity fields, then act as the teacher.
     *
     * @param string $reportfields The report fields setting.
     * @param bool $identity Whether the teacher holds moodle/site:viewuseridentity in the course.
     * @return void
     */
    private function viewer(string $reportfields, bool $identity): void {
        global $DB;
        set_config('reportfields', $reportfields, 'mod_interactivevideo');
        if (!$identity) {
            $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
            assign_capability(
                'moodle/site:viewuseridentity',
                CAP_PROHIBIT,
                $roleid,
                \context_course::instance($this->course->id)->id,
                true
            );
        }
        $this->setUser($this->teacher);
    }

    /**
     * The learner's row as the client-side table loads it, through ajax.php's arguments.
     *
     * @return \stdClass
     */
    private function client_row(): \stdClass {
        $rows = \interactivevideo_util::get_report_data_by_group(
            (int) $this->instance->id,
            0,
            \context_course::instance($this->course->id)->id,
            (int) $this->course->id
        );
        $this->assertArrayHasKey($this->learner->id, $rows);
        return $rows[$this->learner->id];
    }

    /**
     * One page of the server-side table, through the web service as the browser calls it.
     *
     * @param string $search The global search.
     * @return array The service's answer.
     */
    private function service(string $search = ''): array {
        $_POST['sesskey'] = sesskey();
        $response = \core_external\external_api::call_external_function('mod_interactivevideo_get_report_page', [
            'cmid' => (int) $this->instance->id,
            'search' => $search,
        ]);
        $this->assertFalse($response['error'], json_encode($response['exception'] ?? null));
        return $response['data'];
    }

    /**
     * Assert that every way the report loads its rows carries the address and that the search matches it.
     *
     * @param string $case What the case is, for the messages.
     * @return void
     */
    private function assert_shown(string $case): void {
        $this->assertSame('dora.dias@example.com', $this->client_row()->email, "$case: client-side row");
        $page = $this->service();
        $this->assertSame('dora.dias@example.com', $page['data'][0]['email'], "$case: web service row");
        $this->assertSame(1, $this->service('dora.dias@')['recordsFiltered'], "$case: search by address");
    }

    /**
     * Assert that no way the report loads its rows carries the address and that the search does not match it.
     *
     * @param string $case What the case is, for the messages.
     * @return void
     */
    private function assert_hidden(string $case): void {
        $row = $this->client_row();
        $this->assertFalse(property_exists($row, 'email'), "$case: client-side row");
        $this->assertStringNotContainsString('dora.dias', json_encode($row), "$case: nowhere in the client-side row");
        $page = $this->service();
        $this->assertNull($page['data'][0]['email'], "$case: web service row");
        $this->assertStringNotContainsString('dora.dias', json_encode($page), "$case: nowhere in the page");
        $this->assertSame(0, $this->service('dora.dias@')['recordsFiltered'], "$case: search by address");
        $this->assertSame(0, $this->service('@example')['recordsFiltered'], "$case: search by domain");
        // Control: the search itself still runs, on the name.
        $this->assertSame(1, $this->service('Dora')['recordsFiltered'], "$case: search by name");
    }

    /**
     * A report field grants nothing: a teacher who may not see identity fields gets no address and no
     * search on it, though the administrator chose email in the report fields setting.
     *
     * @return void
     */
    public function test_email_as_a_report_field_grants_nothing(): void {
        $this->viewer('email', false);
        $this->assert_hidden('report field, without identity');
    }

    /**
     * The control of the case above: only the capability differs.
     *
     * @return void
     */
    public function test_email_as_a_report_field_follows_the_capability(): void {
        $this->viewer('email', true);
        $this->assert_shown('report field, with identity');
    }

    /**
     * Neither a report field nor an identity field the teacher may see: absent and unsearchable.
     *
     * @return void
     */
    public function test_email_is_hidden_and_unsearchable_otherwise(): void {
        $this->viewer('idnumber', false);
        $this->assert_hidden('neither');
        // The picture is still drawn without it.
        $this->assertSame('DD', $this->client_row()->initials);
    }

    /**
     * An identity field is shown and searched for a teacher holding moodle/site:viewuseridentity.
     *
     * The control of the case above: only the capability differs.
     *
     * @return void
     */
    public function test_email_as_an_identity_field_follows_the_capability(): void {
        $this->viewer('idnumber', true);
        $this->assert_shown('identity field');
    }

    /**
     * An identity field the site does not list is hidden even to a teacher holding the capability.
     *
     * @return void
     */
    public function test_email_outside_showuseridentity_is_hidden(): void {
        set_config('showuseridentity', 'idnumber');
        $this->viewer('idnumber', true);
        $this->assert_hidden('not listed');
    }

    /**
     * With Gravatar the picture URL carries the hash core publishes, never the address itself.
     *
     * @return void
     */
    public function test_gravatar_picture_needs_no_address_in_the_row(): void {
        set_config('enablegravatar', 1);
        $this->viewer('idnumber', false);
        $row = $this->client_row();
        $this->assertFalse(property_exists($row, 'email'));
        $this->assertStringContainsString(md5('dora.dias@example.com'), $row->pictureurl);
        $this->assertStringNotContainsString('dora.dias', $row->pictureurl);
        $page = $this->service();
        $this->assertStringContainsString(md5('dora.dias@example.com'), $page['data'][0]['pictureurl']);
        $this->assertNull($page['data'][0]['email']);
    }

    /**
     * The decision itself, asked in the module context.
     *
     * @return void
     */
    public function test_email_shown_decides_on_the_viewer(): void {
        $this->viewer('email', false);
        $this->assertFalse(report_rows::email_shown($this->context));
        $this->setAdminUser();
        $this->assertTrue(report_rows::email_shown($this->context), 'control: the admin may see identity');
        $page = new report_page($this->cm, $this->context, 0);
        $this->assertSame('dora.dias@example.com', $page->rows(0, 10, 'name', 'asc')[0]->email);
    }
}
