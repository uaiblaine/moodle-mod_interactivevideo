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

require_once(__DIR__ . '/../fixtures/pt_br_language.php');
require_once(__DIR__ . '/../fixtures/fake_ffprobe.php');

use core_external\external_api;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\ffprobe_status;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\pt_br_language;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * mod_interactivevideo_check_video answers the rules' verdict on what the browser measured.
 *
 * Called through call_external_function(), so the parameter types, the session key and the returns
 * allowlist are core's own. Each refusal has a control: the same call succeeds for the right caller.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(check_video::class)]
final class check_video_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, who holds addinstance but not bypassvideorules. */
    private $teacher;

    /** @var \stdClass A manager in the course, who holds both. */
    private $manager;

    /** @var \stdClass A student, who holds neither. */
    private $student;

    /**
     * A course with a teacher, a manager and a student.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->manager = $generator->create_and_enrol($this->course, 'manager');
        $this->student = $generator->create_and_enrol($this->course, 'student');
        // The site has ffprobe, whatever the machine running the test has: the rules are enforced.
        fake_ffprobe::detected();
    }

    /**
     * Drops the sesskey the calls plant in $_POST; the core reset after each test clears it as well.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        ffprobe_status::use_hostname_for_tests(null);
        parent::tearDown();
    }

    /**
     * A 10-minute 720p30 H.264 + AAC-LC MP4 with the index first, at the given bitrate.
     *
     * @param int $kbps The average bitrate.
     * @return array The service's arguments.
     */
    private function args(int $kbps): array {
        return [
            'courseid' => (int) $this->course->id,
            'container' => 'mp4',
            'videocodec' => 'h264',
            'profile' => 'High',
            'level' => 3.1,
            'bitdepth' => 8,
            'chroma' => '4:2:0',
            'codedwidth' => 1280,
            'codedheight' => 720,
            'displaywidth' => 1280,
            'displayheight' => 720,
            'rotation' => 0,
            'fps' => 30,
            'duration' => 600,
            'size' => $kbps * 125 * 600,
            'audiocodec' => 'aac-lc',
            'audiochannels' => 2,
            'audiobitrate' => 96000,
            'indexfirst' => 1,
        ];
    }

    /**
     * Call the service as a user, as the browser would.
     *
     * @param \stdClass $user The caller.
     * @param array $args The arguments.
     * @return array call_external_function()'s answer.
     */
    private function call(\stdClass $user, array $args): array {
        $this->setUser($user);
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function('mod_interactivevideo_check_video', $args, true);
    }

    /**
     * Require the bitrate rule.
     *
     * @return void
     */
    private function require_bitrate(): void {
        $values = rule_set::defaults()->to_array();
        $values['modes']['bitrate'] = rule_set::MODE_REQUIRED;
        rule_set::from_array($values)->save();
    }

    /**
     * A file in the standard passes, with every rule listed and no acknowledgement asked.
     *
     * @return void
     */
    public function test_a_pass(): void {
        $this->require_bitrate();
        $result = $this->call($this->teacher, $this->args(2000));

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $data = $result['data'];
        $this->assertSame('pass', $data['outcome']);
        $this->assertSame('', $data['reason']);
        $this->assertSame(rule_set::RULES, array_column($data['rules'], 'rule'));
        $this->assertSame('720p30', $data['rowname']);
        $this->assertSame(2700 * 125 * 600, $data['estimatedbytes']);
        $this->assertSame(1, $data['rulesrevision']);
        $this->assertFalse($data['canbypass']);
        $this->assertSame('', $data['acktext']);
    }

    /**
     * Over a required bitrate the teacher is blocked with no way on; a manager may go on with the text.
     *
     * @return void
     */
    public function test_a_block(): void {
        $this->require_bitrate();

        $teacher = $this->call($this->teacher, $this->args(9800));
        $this->assertFalse($teacher['error'], json_encode($teacher['exception'] ?? null));
        $this->assertSame('block', $teacher['data']['outcome']);
        $bitrate = array_values(array_filter($teacher['data']['rules'], fn($rule) => $rule['rule'] === 'bitrate'))[0];
        $this->assertFalse($bitrate['passed']);
        $this->assertSame('required', $bitrate['mode']);
        $this->assertSame('9800', $bitrate['actual']);
        $this->assertSame('2700', $bitrate['expected']);
        $this->assertFalse($teacher['data']['canbypass']);
        $this->assertSame('', $teacher['data']['acktext']);

        $manager = $this->call($this->manager, $this->args(9800));
        $this->assertSame('block', $manager['data']['outcome']);
        $this->assertTrue($manager['data']['canbypass']);
        $this->assertStringContainsString('choose to upload it as it is', $manager['data']['acktext']);
    }

    /**
     * The rows' values reach the browser as display text in the caller's language, and the answer is the same
     * rows the verdict stores otherwise.
     *
     * @return void
     */
    public function test_the_rows_read_in_the_callers_language(): void {
        global $DB;
        $this->require_bitrate();
        $english = $this->call($this->teacher, $this->args(2000));
        $this->assertFalse($english['error'], json_encode($english['exception'] ?? null));
        $format = array_values(array_filter($english['data']['rules'], fn($rule) => $rule['rule'] === 'videoformat'))[0];
        $this->assertSame('High 8-bit 4:2:0', $format['actual']);
        $this->assertSame('Baseline, Main, High up to 8-bit 4:2:0', $format['expected']);
        $index = array_values(array_filter($english['data']['rules'], fn($rule) => $rule['rule'] === 'indexfirst'))[0];
        $this->assertSame('Yes', $index['actual']);
        $this->assertSame('Yes', $index['expected'], 'the default rows require the index first');

        pt_br_language::activate();
        // A real request reads the caller's own language. setUser() in call() starts a new session, which drops
        // the language activate() forced, so the teacher's profile carries it, as it would on a live site.
        $DB->set_field('user', 'lang', 'pt_br', ['id' => $this->teacher->id]);
        $this->teacher->lang = 'pt_br';
        $portuguese = $this->call($this->teacher, $this->args(2000));
        $format = array_values(array_filter($portuguese['data']['rules'], fn($rule) => $rule['rule'] === 'videoformat'))[0];
        $this->assertSame('High 8 bits 4:2:0', $format['actual']);
        $this->assertSame('Baseline, Main, High até 8 bits 4:2:0', $format['expected']);
        $index = array_values(array_filter($portuguese['data']['rules'], fn($rule) => $rule['rule'] === 'indexfirst'))[0];
        $this->assertSame('Sim', $index['actual']);
        $this->assertSame('Sim', $index['expected']);
    }

    /**
     * An informative failure asks anyone allowed to add the activity for the acknowledgement.
     *
     * @return void
     */
    public function test_a_warning_carries_the_acknowledgement_text(): void {
        $values = rule_set::defaults()->to_array();
        $values['modes']['bitrate'] = rule_set::MODE_INFORMATIVE;
        rule_set::from_array($values)->save();
        set_config('videoackmessage', 'I accept the cost.', 'mod_interactivevideo');

        $result = $this->call($this->teacher, $this->args(9800));
        $this->assertSame('warn', $result['data']['outcome']);
        $this->assertSame('I accept the cost.', $result['data']['acktext']);
    }

    /**
     * A file over the size cap is rejected whatever the modes.
     *
     * @return void
     */
    public function test_a_reject(): void {
        set_config('videomaxbytes', 1000, 'mod_interactivevideo');

        $result = $this->call($this->manager, $this->args(2000));
        $this->assertSame('reject', $result['data']['outcome']);
        $this->assertSame('toolarge', $result['data']['reason']);
        $this->assertSame(1000, $result['data']['maxbytes']);
        $this->assertSame('', $result['data']['acktext']);
    }

    /**
     * A student, who may not add the activity, is refused; the teacher in the same course is the control.
     *
     * @return void
     */
    public function test_the_capability_is_required(): void {
        $student = $this->call($this->student, $this->args(2000));
        $this->assertTrue($student['error']);
        $this->assertSame('nopermissions', $student['exception']->errorcode);

        $teacher = $this->call($this->teacher, $this->args(2000));
        $this->assertFalse($teacher['error']);
    }

    /**
     * Holding addinstance outside the course is not access to it: the course context is validated.
     *
     * The user holds the capability through a site-level role, so require_capability() alone would let
     * them through; the control is the same user once enrolled.
     *
     * @return void
     */
    public function test_the_course_must_be_reachable(): void {
        $generator = $this->getDataGenerator();
        $outsider = $generator->create_user();
        $roleid = $generator->create_role(['shortname' => 'videochecker']);
        assign_capability('mod/interactivevideo:addinstance', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $outsider->id, \context_system::instance());
        $coursecontext = \context_course::instance($this->course->id);
        $this->assertTrue(has_capability('mod/interactivevideo:addinstance', $coursecontext, $outsider));

        $refused = $this->call($outsider, $this->args(2000));
        $this->assertTrue($refused['error']);
        $this->assertSame('requireloginerror', $refused['exception']->errorcode);

        $generator->enrol_user($outsider->id, $this->course->id, 'student');
        $this->assertFalse($this->call($outsider, $this->args(2000))['error']);
    }

    /**
     * A teacher whose own enrolment is suspended, in a course whose guest method has no password, is refused.
     *
     * The role survives the suspension, addinstance with it, and validate_context() lets the teacher in as a
     * temporary guest: the convenient facts are asserted first. The control is the same teacher enrolled again.
     *
     * @return void
     */
    public function test_a_lapsed_teacher_let_in_as_a_guest_is_refused(): void {
        global $DB;
        $guest = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        $DB->set_field('enrol', 'password', '', ['id' => $guest->id]);
        enrol_get_plugin('guest')->update_status($guest, ENROL_INSTANCE_ENABLED);
        $manual = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($manual, (int) $this->teacher->id, ENROL_USER_SUSPENDED);
        $this->setUser($this->teacher);
        $coursecontext = \context_course::instance($this->course->id);
        $this->assertTrue(has_capability('mod/interactivevideo:addinstance', $coursecontext));
        $this->assertTrue(can_access_course($this->course, null, '', true));

        $refused = $this->call($this->teacher, $this->args(2000));
        $this->assertTrue($refused['error']);
        $this->assertSame('requireloginerror', $refused['exception']->errorcode);

        enrol_get_plugin('manual')->update_user_enrol($manual, (int) $this->teacher->id, ENROL_USER_ACTIVE);
        $this->setUser(null);
        $this->assertFalse($this->call($this->teacher, $this->args(2000))['error']);
    }

    /**
     * The guest account is refused first, by its own check.
     *
     * Core never lets the guest hold a write capability, so require_capability() would refuse it too; the
     * error code is what tells the guest check apart. Changes that must make it fail: removing that check.
     *
     * @return void
     */
    public function test_the_guest_is_refused(): void {
        $result = $this->call(guest_user(), $this->args(2000));
        $this->assertTrue($result['error']);
        $this->assertSame('guestsarenotallowed', $result['exception']->errorcode);
    }

    /**
     * A negative or impossible number is refused rather than judged.
     *
     * @return void
     */
    public function test_impossible_numbers_are_refused(): void {
        $args = $this->args(2000);
        $args['displaywidth'] = 70000;
        $result = $this->call($this->teacher, $args);
        $this->assertTrue($result['error']);
        $this->assertSame('invalidparameter', $result['exception']->errorcode);

        $args = $this->args(2000);
        $args['size'] = -1;
        $this->assertSame('invalidparameter', $this->call($this->teacher, $args)['exception']->errorcode);
    }

    /**
     * Without ffprobe on the site the server cannot check the upload, so the browser's word alone blocks nothing: the
     * required failure is shown as informative and the verdict is a warning "not checked" that asks for no
     * acknowledgement. The control is the block above.
     *
     * @return void
     */
    public function test_without_ffprobe_nothing_blocks(): void {
        $this->require_bitrate();
        fake_ffprobe::detected(ffprobe_status::MISSING);
        // The setUp's found answer left its stamp; no node has had the binary on this site.
        unset_config('ffprobeseen', 'mod_interactivevideo');

        $result = $this->call($this->teacher, $this->args(9800));

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame(['warn', 'unchecked'], [$result['data']['outcome'], $result['data']['reason']]);
        $bitrate = array_values(array_filter($result['data']['rules'], fn($rule) => $rule['rule'] === 'bitrate'))[0];
        $this->assertFalse($bitrate['passed']);
        $this->assertSame('informative', $bitrate['mode']);
        $this->assertSame('', $result['data']['acktext']);
    }

    /**
     * A 4:2:2 file on a site without ffprobe is outside the standard, shown as such and information only: a warning with
     * the reason "unchecked", the failing rule informative, and no acknowledgement text. The control is the same call on a
     * site that has ffprobe, which blocks it; and a 4:2:0 file, which is a pass.
     *
     * @return void
     */
    public function test_without_ffprobe_a_422_file_warns_without_an_acknowledgement(): void {
        $values = rule_set::defaults()->to_array();
        $values['modes']['videoformat'] = rule_set::MODE_REQUIRED;
        rule_set::from_array($values)->save();
        $args = $this->args(2000);
        $args['chroma'] = '4:2:2';

        $control = $this->call($this->teacher, $args);
        $this->assertFalse($control['error'], json_encode($control['exception'] ?? null));
        $this->assertSame('block', $control['data']['outcome']);

        fake_ffprobe::detected(ffprobe_status::MISSING);
        unset_config('ffprobeseen', 'mod_interactivevideo');
        $result = $this->call($this->manager, $args);

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame(['warn', 'unchecked', ''], [
            $result['data']['outcome'], $result['data']['reason'], $result['data']['acktext'],
        ]);
        $format = array_values(array_filter($result['data']['rules'], fn($rule) => $rule['rule'] === 'videoformat'))[0];
        $this->assertFalse($format['passed']);
        $this->assertSame('informative', $format['mode']);

        $passing = $this->call($this->teacher, $this->args(2000));
        $this->assertSame(['pass', 'unchecked'], [$passing['data']['outcome'], $passing['data']['reason']]);
    }

    /**
     * The check reads the recorded ffprobe status and never detects this node: a web request runs no "ffprobe -version".
     * The record of another node decides; the control is the detecting question, which adds this node's entry.
     *
     * @return void
     */
    public function test_the_check_runs_no_ffprobe_in_the_request(): void {
        $this->require_bitrate();
        ffprobe_status::use_hostname_for_tests('web-node');
        $record = fn(): array => (array) \cache::make('mod_interactivevideo', ffprobe_status::CACHE)
            ->get(sha1(\mod_interactivevideo\local\video\upload_settings::ffprobe_path()));

        $result = $this->call($this->teacher, $this->args(9800));

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame('block', $result['data']['outcome'], 'another node recorded the binary');
        $this->assertArrayNotHasKey('web-node', $record(), 'this node was not detected');
        // Control: the question that detects this node records it.
        ffprobe_status::site_has_ffprobe();
        $this->assertArrayHasKey('web-node', $record());
    }

    /**
     * A node without ffprobe on a site that has it elsewhere keeps the rules: the verdict stays a block, not an informative
     * pass, since the finalisation would measure the file on a node that has the binary. The control is the test above.
     *
     * @return void
     */
    public function test_a_node_without_ffprobe_on_a_site_that_has_it_still_blocks(): void {
        $this->require_bitrate();
        ffprobe_status::use_hostname_for_tests('node-a');
        fake_ffprobe::detected(ffprobe_status::MISSING);
        ffprobe_status::record_for_tests('node-b', ffprobe_status::FOUND, time(), '6.1');

        $result = $this->call($this->teacher, $this->args(9800));

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame('block', $result['data']['outcome']);
    }
}
