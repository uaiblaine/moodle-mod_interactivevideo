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

namespace mod_interactivevideo\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/user/profile/lib.php');

/**
 * The report fields setting caps the report's user columns; core's rules decide which a viewer sees.
 *
 * The viewer is an editing teacher holding mod/interactivevideo:viewreport. One case per kind of field,
 * each read on every path the report has: the decision itself, the table's column header, the
 * client-side rows, one page of the web service and the export. A hidden case and its control differ by
 * the one capability or setting the rule reads, so each proves the rule is what removed the column.
 *
 * - An identity field (phone1): moodle/site:viewuseridentity, with phone1 in showuseridentity, read in the
 *   activity's module context, so an override on the activity alone decides it, email included.
 * - A field in hiddenuserfields (city): moodle/course:viewhiddenuserfields.
 * - A custom profile field visible to the user only: moodle/user:viewalldetails.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\report_field_visibility
 * @covers     \mod_interactivevideo\local\report_rows
 * @covers     \mod_interactivevideo\local\report_page
 * @covers     \mod_interactivevideo\local\report_export
 * @covers     \mod_interactivevideo\report_helper
 * @covers     \interactivevideo_util::get_report_data_by_group
 */
final class report_field_visibility_test extends \advanced_testcase {
    /** @var string The learner's phone, an identity field. */
    const PHONE = '555-0101-7';

    /** @var string The learner's city, a field hiddenuserfields can hide. */
    const CITY = 'Quixeramobim';

    /** @var string The learner's private custom profile field. */
    const NICK = 'Nickname-Zeta';

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The activity instance, with cmid. */
    private $instance;

    /** @var \stdClass The course module. */
    private $cm;

    /** @var \context_module The module context. */
    private $context;

    /** @var \context_course The course context. */
    private $coursecontext;

    /** @var \stdClass The editing teacher who reads the report. */
    private $teacher;

    /** @var int The editing teacher role. */
    private $roleid;

    /** @var \stdClass The learner whose fields the report shows. */
    private $learner;

    /**
     * A course with one learner whose phone, city and private profile field are filled in.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $field = $generator->create_custom_profile_field([
            'datatype' => 'text',
            'shortname' => 'nick',
            'name' => 'Nick',
            'visible' => PROFILE_VISIBLE_PRIVATE,
        ]);
        set_config('reportfields', 'phone1,city,profile_field_nick', 'mod_interactivevideo');
        set_config('showuseridentity', 'email,phone1');
        set_config('hiddenuserfields', '');

        $this->course = $generator->create_course();
        $this->coursecontext = \context_course::instance($this->course->id);
        $this->instance = $generator->create_module('interactivevideo', ['course' => $this->course->id]);
        $this->cm = get_coursemodule_from_id('interactivevideo', $this->instance->cmid, 0, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $learner = $this->learner = $generator->create_and_enrol($this->course, 'student', [
            'firstname' => 'Dora',
            'lastname' => 'Dias',
            'phone1' => self::PHONE,
            'city' => self::CITY,
        ]);
        $DB->insert_record('user_info_data', (object) [
            'userid' => $learner->id,
            'fieldid' => $field->id,
            'data' => self::NICK,
            'dataformat' => 0,
        ]);
    }

    /**
     * Set a capability for the editing teacher in the course, then act as the teacher.
     *
     * @param string $capability The capability.
     * @param int $permission CAP_ALLOW or CAP_PROHIBIT.
     * @return void
     */
    private function teacher_with(string $capability, int $permission): void {
        assign_capability($capability, $permission, $this->roleid, $this->coursecontext->id, true);
        $this->act_as_teacher();
    }

    /**
     * Act as the teacher, with a fresh session key for the web service.
     *
     * @return void
     */
    private function act_as_teacher(): void {
        $this->setUser($this->teacher);
        $_POST['sesskey'] = sesskey();
    }

    /**
     * What every path of the report gives the current viewer, one JSON string per path.
     *
     * @return array Path name => what it carries, encoded.
     */
    private function paths(): array {
        global $DB, $PAGE;

        $PAGE = new \moodle_page();
        $PAGE->set_url(new \moodle_url('/mod/interactivevideo/report.php', ['id' => $this->cm->id]));
        $PAGE->set_cm($this->cm, $this->course);
        $PAGE->set_context($this->context);
        $template = \mod_interactivevideo\report_helper::prepare_template_data(
            'mod_interactivevideo',
            $this->cm,
            $DB->get_record('interactivevideo', ['id' => $this->instance->id], '*', MUST_EXIST),
            $this->course,
            $this->context,
            []
        );
        $header = array_column($template['reporttable']['identity'], 'name');

        // The course context id, as ajax.php hands it: the rows must still be decided in the activity's. A
        // fresh page, as that request has: moving this one from the module context to the course's is a
        // debugging() call.
        $PAGE = new \moodle_page();
        $client = \interactivevideo_util::get_report_data_by_group(
            (int) $this->instance->id,
            0,
            $this->coursecontext->id,
            (int) $this->course->id
        );

        $response = \core_external\external_api::call_external_function('mod_interactivevideo_get_report_page', [
            'cmid' => (int) $this->instance->id,
        ]);
        $this->assertFalse($response['error'], json_encode($response['exception'] ?? null));

        $chunk = (new report_export($this->cm, $this->context, 0))->chunk(0, 10);

        return [
            'decision' => json_encode(report_field_visibility::filter(
                report_rows::report_fields(),
                $this->context
            )),
            'header' => json_encode($header),
            'client rows' => json_encode($client),
            'web service' => json_encode($response['data']),
            'export' => json_encode($chunk),
        ];
    }

    /**
     * Assert that a field reaches the viewer on every path: its name in the decision, the header and the
     * export's columns, its value in every set of rows.
     *
     * @param string $field The field name.
     * @param string $value The learner's value.
     * @param string $case What the case is, for the messages.
     * @return void
     */
    private function assert_shown(string $field, string $value, string $case): void {
        $paths = $this->paths();
        $this->assertStringContainsString('"' . $field . '"', $paths['decision'], "$case: decision");
        $this->assertStringContainsString('"' . $field . '"', $paths['header'], "$case: header");
        foreach (['client rows', 'web service', 'export'] as $path) {
            $this->assertStringContainsString($value, $paths[$path], "$case: $path");
        }
    }

    /**
     * Assert that a field reaches the viewer on no path, neither its name as a column nor its value.
     *
     * @param string $field The field name.
     * @param string $value The learner's value.
     * @param string $case What the case is, for the messages.
     * @return void
     */
    private function assert_hidden(string $field, string $value, string $case): void {
        $paths = $this->paths();
        $this->assertStringNotContainsString('"' . $field . '"', $paths['decision'], "$case: decision");
        $this->assertStringNotContainsString('"' . $field . '"', $paths['header'], "$case: header");
        foreach (['client rows', 'web service', 'export'] as $path) {
            $this->assertStringNotContainsString($value, $paths[$path], "$case: $path");
        }
        // Control: the learner is still in every set of rows.
        foreach (['client rows', 'web service', 'export'] as $path) {
            $this->assertStringContainsString('Dora', $paths[$path], "$case: the learner, $path");
        }
    }

    /**
     * An identity field needs moodle/site:viewuseridentity, whatever the report fields setting says.
     *
     * The control is the same teacher holding the capability.
     *
     * @return void
     */
    public function test_an_identity_field_needs_viewuseridentity(): void {
        $this->teacher_with('moodle/site:viewuseridentity', CAP_ALLOW);
        $this->assert_shown('phone1', self::PHONE, 'control: with viewuseridentity');
        $this->teacher_with('moodle/site:viewuseridentity', CAP_PROHIBIT);
        $this->assert_hidden('phone1', self::PHONE, 'without viewuseridentity');
    }

    /**
     * The server-side table neither sorts nor filters by a field its viewer may not see.
     *
     * Either would tell the value without showing it: a filter by its matches, a sort by the order of the rows.
     * A name the viewer's table does not have is read as no column and as no filter. The control is the same teacher
     * holding the capability.
     *
     * @return void
     */
    public function test_a_hidden_field_neither_sorts_nor_filters(): void {
        $second = $this->getDataGenerator()->create_and_enrol($this->course, 'student', [
            'firstname' => 'Zilda',
            'lastname' => 'Zago',
            'phone1' => '111',
        ]);
        $first = function (string $order, array $filters): array {
            $response = \core_external\external_api::call_external_function('mod_interactivevideo_get_report_page', [
                'cmid' => (int) $this->instance->id,
                'ordercolumn' => $order,
                'orderdir' => 'desc',
                'filters' => $filters,
            ]);
            $this->assertFalse($response['error'], json_encode($response['exception'] ?? null));
            return array_map(fn($row) => (int) $row['id'], $response['data']['data']);
        };
        $byphone = [['name' => 'phone1', 'values' => ['111']]];

        $this->teacher_with('moodle/site:viewuseridentity', CAP_ALLOW);
        $ids = [(int) $this->learner->id, (int) $second->id];
        $this->assertSame(array_reverse($ids), $first('', []), 'precondition: the order with no column is another');
        $this->assertSame($ids, $first('phone1', []), 'control: sorted by phone');
        $this->assertSame([(int) $second->id], $first('', $byphone), 'control: filtered by phone');

        $this->teacher_with('moodle/site:viewuseridentity', CAP_PROHIBIT);
        $this->assertSame(array_reverse($ids), $first('phone1', []), 'sorted as with no column');
        $this->assertEqualsCanonicalizing($ids, $first('', $byphone), 'not filtered');
        $sortable = array_keys(report_page::sort_expressions(
            report_field_visibility::filter(report_rows::report_fields(), $this->context)
        ));
        $this->assertNotContains('phone1', $sortable);
        $this->assertContains('name', $sortable);
    }

    /**
     * A prohibit of moodle/site:viewuseridentity on the activity alone hides the identity fields on every
     * path, though the course allows it: the report decides them in the module context, as core does on
     * the activity's own pages, and selects them in that context too.
     *
     * The control is the same teacher before the override: phone1 and the email address on every path
     * that carries them. Email is not a report field here, so the export, which writes only the report
     * fields' columns, never carries it either way.
     *
     * @return void
     */
    public function test_an_identity_field_follows_an_override_on_the_activity(): void {
        $email = $this->learner->email;
        $this->teacher_with('moodle/site:viewuseridentity', CAP_ALLOW);
        $this->assert_shown('phone1', self::PHONE, 'control: allowed in the course');
        $this->assertTrue(report_rows::email_shown($this->context), 'control: email, decision');
        $paths = $this->paths();
        foreach (['client rows', 'web service'] as $path) {
            $this->assertStringContainsString($email, $paths[$path], "control: email, $path");
        }

        assign_capability('moodle/site:viewuseridentity', CAP_PROHIBIT, $this->roleid, $this->context->id, true);
        $this->act_as_teacher();
        $this->assert_hidden('phone1', self::PHONE, 'prohibited in the activity');
        $this->assertFalse(report_rows::email_shown($this->context), 'prohibited in the activity: email, decision');
        $paths = $this->paths();
        foreach (['client rows', 'web service', 'export'] as $path) {
            $this->assertStringNotContainsString($email, $paths[$path], "prohibited in the activity: email, $path");
        }
    }

    /**
     * A prohibit of moodle/course:viewhiddenuserfields on the activity alone hides a field hiddenuserfields
     * hides, though the course allows it; the control is the same teacher before the override.
     *
     * @return void
     */
    public function test_a_hidden_field_follows_an_override_on_the_activity(): void {
        set_config('hiddenuserfields', 'city,country');
        $this->teacher_with('moodle/course:viewhiddenuserfields', CAP_ALLOW);
        $this->assert_shown('city', self::CITY, 'control: allowed in the course');

        assign_capability('moodle/course:viewhiddenuserfields', CAP_PROHIBIT, $this->roleid, $this->context->id, true);
        $this->act_as_teacher();
        $this->assert_hidden('city', self::CITY, 'prohibited in the activity');
    }

    /**
     * The report refuses to decide its user fields in a context other than the activity's.
     *
     * @return void
     */
    public function test_a_course_context_is_refused(): void {
        $this->setAdminUser();
        $this->assertSame(['phone1'], report_field_visibility::filter(['phone1'], $this->context), 'control: the activity');
        $this->expectException(\coding_exception::class);
        report_field_visibility::filter(['phone1'], $this->coursecontext);
    }

    /**
     * An identity field the site does not list in showuseridentity is hidden even with the capability.
     *
     * The control is the same teacher while the site lists it.
     *
     * @return void
     */
    public function test_an_identity_field_outside_showuseridentity_is_hidden(): void {
        $this->teacher_with('moodle/site:viewuseridentity', CAP_ALLOW);
        $this->assert_shown('phone1', self::PHONE, 'control: listed');
        set_config('showuseridentity', 'email');
        $this->teacher_with('moodle/site:viewuseridentity', CAP_ALLOW);
        $this->assert_hidden('phone1', self::PHONE, 'not listed');
    }

    /**
     * A field in hiddenuserfields needs moodle/course:viewhiddenuserfields.
     *
     * The controls are the capability, and a city hiddenuserfields does not hide.
     *
     * @return void
     */
    public function test_a_hidden_field_needs_viewhiddenuserfields(): void {
        set_config('hiddenuserfields', 'city,country');
        $this->teacher_with('moodle/course:viewhiddenuserfields', CAP_ALLOW);
        $this->assert_shown('city', self::CITY, 'control: hidden, with viewhiddenuserfields');
        $this->teacher_with('moodle/course:viewhiddenuserfields', CAP_PROHIBIT);
        $this->assert_hidden('city', self::CITY, 'hidden, without viewhiddenuserfields');

        set_config('hiddenuserfields', 'country');
        $this->assert_shown('city', self::CITY, 'control: not hidden, without viewhiddenuserfields');
    }

    /**
     * A custom profile field visible to the user alone needs moodle/user:viewalldetails.
     *
     * An editing teacher does not hold it by default, so the default role is the hidden case; the control is the
     * same teacher holding it.
     *
     * @return void
     */
    public function test_a_private_profile_field_needs_viewalldetails(): void {
        $this->act_as_teacher();
        $this->assert_hidden('profile_field_nick', self::NICK, 'private, the default teacher');
        $this->teacher_with('moodle/user:viewalldetails', CAP_ALLOW);
        $this->assert_shown('profile_field_nick', self::NICK, 'private, with viewalldetails');
    }

    /**
     * The other profile field visibilities, and a field the setting names that no longer exists.
     *
     * Each visibility is its own field, created before the first read: core keeps the fields in a
     * request cache, which one test method never leaves.
     *
     * @return void
     */
    public function test_profile_field_visibilities(): void {
        $generator = $this->getDataGenerator();
        $visibilities = ['open' => PROFILE_VISIBLE_ALL, 'team' => PROFILE_VISIBLE_TEACHERS, 'secret' => PROFILE_VISIBLE_NONE];
        foreach ($visibilities as $name => $visible) {
            $generator->create_custom_profile_field([
                'datatype' => 'text',
                'shortname' => $name,
                'name' => ucfirst($name),
                'visible' => $visible,
            ]);
        }
        $fields = ['profile_field_open', 'profile_field_team', 'profile_field_secret', 'profile_field_gone'];
        $decide = fn() => report_field_visibility::filter($fields, $this->context);

        $this->teacher_with('moodle/site:viewuseridentity', CAP_PROHIBIT);
        $this->assertSame(['profile_field_open'], $decide(), 'without viewuseridentity');
        $this->teacher_with('moodle/site:viewuseridentity', CAP_ALLOW);
        $this->assertSame(['profile_field_open', 'profile_field_team'], $decide(), 'with viewuseridentity');
        $this->setAdminUser();
        $this->assertSame(
            ['profile_field_open', 'profile_field_team', 'profile_field_secret'],
            $decide(),
            'the admin, who holds viewalldetails'
        );
    }

    /**
     * A name the setting no longer offers is never shown, even to the admin.
     *
     * @return void
     */
    public function test_an_unknown_field_is_never_shown(): void {
        $this->setAdminUser();
        $this->assertSame(['phone1'], report_field_visibility::filter(['password', 'phone1', 'lastip'], $this->context));
    }

    /**
     * report.php hands the page the sortable columns of its viewer, not the setting's.
     *
     * The page is a script, so its call is read in the source; what it calls is held by the cases above.
     *
     * @return void
     */
    public function test_report_page_offers_the_viewers_sortable_columns(): void {
        $source = file_get_contents(dirname(__DIR__, 2) . '/report.php');
        $this->assertSame(1, preg_match("/'sortable' => .*?\n        \)\),/s", $source, $matches));
        $this->assertStringContainsString('report_field_visibility::filter(', $matches[0]);
    }
}
