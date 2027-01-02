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

use mod_interactivevideo\local\public_link;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

/**
 * The two areas that used to be served without a session: the poster image and the public copy of a document.
 *
 * Every request goes through interactivevideo_pluginfile() as core calls it. A served file is answered as a 304 (the
 * request carries the stored file's ETag), so it returns; a refusal throws. A login refusal surfaces under PHPUnit as
 * require_login()'s redirect (redirecterrordetected) or a capability exception, a signature refusal as filenotfound,
 * the answer a missing file gets.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_pluginfile')]
#[CoversFunction('interactivevideo_require_poster_access')]
#[CoversClass(public_link::class)]
final class pluginfile_signed_areas_test extends \advanced_testcase {
    /** @var string The name every stored file carries. */
    private const FILENAME = 'report.docx';

    /**
     * Reset after every test and make the bundled types usable.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
    }

    /**
     * Forget the query a request carried.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_GET[public_link::PARAM_EXPIRES], $_GET[public_link::PARAM_SIGNATURE]);
        parent::tearDown();
    }

    /**
     * A real activity in a course of its own.
     *
     * @param array $options Module options.
     * @return \stdClass The instance, with cmid and course.
     */
    private function create_activity(array $options = []): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        return $this->getDataGenerator()->create_module('interactivevideo', $options + [
            'course' => $course->id,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
        ]);
    }

    /**
     * Store a file in one of the activity's areas.
     *
     * @param \stdClass $instance The activity.
     * @param string $filearea The area.
     * @param int $itemid The item id.
     * @param string $filename The file name.
     * @return \stored_file
     */
    private function store(\stdClass $instance, string $filearea, int $itemid, string $filename = self::FILENAME): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance((int) $instance->cmid)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
        ], "{$filearea} {$itemid} {$filename}");
    }

    /**
     * Ask for a file the way core does after resolving the module from the URL, with a query string.
     *
     * @param \stdClass $instance The activity the URL names.
     * @param string $filearea The area.
     * @param int $itemid The item id.
     * @param string $filename The file name.
     * @param array $query The query parameters the URL carries.
     * @return string 'served', or the error code of the refusal.
     */
    private function serve(
        \stdClass $instance,
        string $filearea,
        int $itemid,
        string $filename = self::FILENAME,
        array $query = []
    ): string {
        global $DB, $PAGE;
        // Each request has its own page: a page whose theme an earlier call set up refuses the next require_login().
        $PAGE = new \moodle_page();
        $course = $DB->get_record('course', ['id' => $instance->course], '*', MUST_EXIST);
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance((int) $instance->cmid);
        $file = get_file_storage()->get_file($context->id, 'mod_interactivevideo', $filearea, $itemid, '/', $filename);
        // An ETag match makes a served file a 304, which returns before any output.
        $_SERVER['HTTP_IF_NONE_MATCH'] = $file ? '"' . $file->get_contenthash() . '"' : '';
        foreach ($query as $name => $value) {
            $_GET[$name] = $value;
        }
        try {
            // Suppressed: send_file_not_found() sets a 404 header after PHPUnit has written output.
            $args = [(string) $itemid, $filename];
            @interactivevideo_pluginfile($course, $cm, $context, $filearea, $args, false, ['dontdie' => true]);
            return 'served';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        } finally {
            unset($_SERVER['HTTP_IF_NONE_MATCH'], $_GET[public_link::PARAM_EXPIRES], $_GET[public_link::PARAM_SIGNATURE]);
        }
    }

    /**
     * The query a signed link carries.
     *
     * @param \stored_file $file The file.
     * @return array
     */
    private function signature_of(\stored_file $file): array {
        $url = public_link::url($file);
        return [
            public_link::PARAM_EXPIRES => (string) $url->get_param(public_link::PARAM_EXPIRES),
            public_link::PARAM_SIGNATURE => (string) $url->get_param(public_link::PARAM_SIGNATURE),
        ];
    }

    /**
     * Assert that a request was refused by the login or the capability, not answered as a missing file.
     *
     * @param string $answer What serve() returned.
     * @param string $message What was wrongly served.
     * @return void
     */
    private function assert_login_refused(string $answer, string $message): void {
        $this->assertNotSame('served', $answer, $message);
        $this->assertNotSame('filenotfound', $answer, $message . ' (refused as missing, not by the login)');
    }

    /**
     * A visitor without a session gets no poster; an enrolled learner does.
     *
     * @return void
     */
    public function test_the_poster_needs_a_session(): void {
        $instance = $this->create_activity();
        $this->store($instance, 'posterimage', 0, 'poster.png');
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($instance->course), 'student');

        $this->setUser($learner);
        $this->assertSame('served', $this->serve($instance, 'posterimage', 0, 'poster.png'), 'control: the learner');

        $this->setUser(null);
        $this->assert_login_refused($this->serve($instance, 'posterimage', 0, 'poster.png'), 'Served without a session.');
    }

    /**
     * A user of another course, and a learner whose role may not view the activity, get no poster.
     *
     * @return void
     */
    public function test_the_poster_is_refused_to_whoever_may_not_see_the_activity(): void {
        global $DB;
        $instance = $this->create_activity();
        $this->store($instance, 'posterimage', 0, 'poster.png');
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($instance->course), 'student');
        $outsider = $this->getDataGenerator()->create_and_enrol($this->getDataGenerator()->create_course(), 'student');

        $this->setUser($outsider);
        $this->assert_login_refused($this->serve($instance, 'posterimage', 0, 'poster.png'), 'Served to another course.');

        $this->setUser($learner);
        $this->assertSame('served', $this->serve($instance, 'posterimage', 0, 'poster.png'), 'control: before the prohibition');
        $context = \context_module::instance((int) $instance->cmid);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/interactivevideo:view', CAP_PROHIBIT, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        rebuild_course_cache((int) $instance->course, true);
        $this->assert_login_refused($this->serve($instance, 'posterimage', 0, 'poster.png'), 'Served without :view.');
    }

    /**
     * A learner whose enrolment is suspended gets no poster, though the role the enrolment left still holds :view.
     *
     * The control is the same learner once the enrolment is active again.
     *
     * @return void
     */
    public function test_the_poster_is_refused_to_a_suspended_learner(): void {
        global $DB;
        $instance = $this->create_activity();
        $this->store($instance, 'posterimage', 0, 'poster.png');
        $course = get_course($instance->course);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $context = \context_module::instance((int) $instance->cmid);

        $this->setUser($learner);
        $this->assertTrue(has_capability('mod/interactivevideo:view', $context), 'precondition: the role answers :view');
        $this->assert_login_refused($this->serve($instance, 'posterimage', 0, 'poster.png'), 'Served to a suspended learner.');

        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $learner->id]);
        // A fresh $USER: require_login() keeps what it learnt about the enrolment on it.
        $this->setUser($learner);
        $this->assertSame('served', $this->serve($instance, 'posterimage', 0, 'poster.png'), 'control: active again');
    }

    /**
     * The poster of an activity shown on the course page with its restrictions is served, as the card draws it; the
     * poster of a hidden activity is not.
     *
     * The precondition is the fact require_login() with the module reads: the restricted activity is not uservisible,
     * and its content is refused to the same learner.
     *
     * @return void
     */
    public function test_the_poster_follows_the_course_page(): void {
        global $DB;
        set_config('enableavailability', 1);
        $instance = $this->create_activity();
        $this->store($instance, 'posterimage', 0, 'poster.png');
        $this->store($instance, 'content', 3);
        $course = get_course($instance->course);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $tree = \core_availability\tree::get_root_json(
            [\availability_date\condition::get_json('>=', time() + DAYSECS)],
            \core_availability\tree::OP_AND,
            true
        );
        $DB->set_field('course_modules', 'availability', json_encode($tree), ['id' => $instance->cmid]);
        rebuild_course_cache((int) $course->id, true);

        $this->setUser($learner);
        $cminfo = get_fast_modinfo($course)->get_cm((int) $instance->cmid);
        $this->assertFalse($cminfo->uservisible, 'precondition: the activity is restricted');
        $this->assertTrue($cminfo->is_visible_on_course_page(), 'precondition: its card is on the course page');
        $this->assert_login_refused($this->serve($instance, 'content', 3), 'precondition: its content is refused');
        $this->assertSame('served', $this->serve($instance, 'posterimage', 0, 'poster.png'));

        set_coursemodule_visible((int) $instance->cmid, 0);
        rebuild_course_cache((int) $course->id, true);
        $this->assert_login_refused($this->serve($instance, 'posterimage', 0, 'poster.png'), 'A hidden activity\'s poster.');
    }

    /**
     * The poster is refused while the activity's section is closed to the learner, for whom the course page then draws
     * no card, though the activity's own restriction is one that is shown.
     *
     * @return void
     */
    public function test_the_poster_of_an_activity_in_a_closed_section_is_refused(): void {
        global $DB;
        set_config('enableavailability', 1);
        $instance = $this->create_activity();
        $this->store($instance, 'posterimage', 0, 'poster.png');
        $course = get_course($instance->course);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $tree = json_encode(\core_availability\tree::get_root_json(
            [\availability_date\condition::get_json('>=', time() + DAYSECS)],
            \core_availability\tree::OP_AND,
            true
        ));
        $DB->set_field('course_modules', 'availability', $tree, ['id' => $instance->cmid]);
        $sectionid = $DB->get_field('course_modules', 'section', ['id' => $instance->cmid], MUST_EXIST);
        $DB->set_field('course_sections', 'availability', $tree, ['id' => $sectionid]);
        rebuild_course_cache((int) $course->id, true);

        $this->setUser($learner);
        $cminfo = get_fast_modinfo($course)->get_cm((int) $instance->cmid);
        $this->assertTrue($cminfo->is_visible_on_course_page(), 'precondition: the activity alone says it is shown');
        $this->assert_login_refused($this->serve($instance, 'posterimage', 0, 'poster.png'), 'A closed section\'s poster.');

        $DB->set_field('course_sections', 'availability', null, ['id' => $sectionid]);
        rebuild_course_cache((int) $course->id, true);
        $this->assertSame('served', $this->serve($instance, 'posterimage', 0, 'poster.png'), 'control: the section is open');
    }

    /**
     * A visitor without a login gets the poster of a front page activity, whose card the front page shows them, until the
     * site asks everybody to log in. An activity of any other course stays closed to them.
     *
     * @return void
     */
    public function test_the_front_page_poster_is_served_to_a_visitor_the_site_lets_in(): void {
        set_config('forcelogin', 0);
        $instance = $this->create_activity(['course' => SITEID]);
        $this->store($instance, 'posterimage', 0, 'poster.png');
        $this->store($instance, 'content', 3);
        $elsewhere = $this->create_activity();
        $this->store($elsewhere, 'posterimage', 0, 'poster.png');

        $this->setUser(null);
        $this->assertSame('served', $this->serve($instance, 'posterimage', 0, 'poster.png'));
        $this->assert_login_refused($this->serve($instance, 'content', 3), 'The content of a front page activity.');
        $this->assert_login_refused($this->serve($elsewhere, 'posterimage', 0, 'poster.png'), 'Another course\'s poster.');

        set_config('forcelogin', 1);
        $this->assert_login_refused($this->serve($instance, 'posterimage', 0, 'poster.png'), 'A site that asks a login.');
    }

    /**
     * Without a signature the public copy needs a session and the view capability like any area.
     *
     * @return void
     */
    public function test_an_unsigned_public_file_needs_a_session(): void {
        $instance = $this->create_activity();
        $this->store($instance, 'public', 7);
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($instance->course), 'student');

        $this->setUser($learner);
        $this->assertSame('served', $this->serve($instance, 'public', 7), 'control: a viewer of the activity');

        $this->setUser(null);
        $this->assert_login_refused($this->serve($instance, 'public', 7), 'The public copy was served without a session.');
    }

    /**
     * A signed link opens the public copy without a session; the same request without its signature is refused.
     *
     * @return void
     */
    public function test_a_signed_public_file_is_served_without_a_session(): void {
        $instance = $this->create_activity();
        $file = $this->store($instance, 'public', 7);
        $query = $this->signature_of($file);

        $this->setUser(null);
        $this->assertSame('served', $this->serve($instance, 'public', 7, self::FILENAME, $query));
        $this->assert_login_refused($this->serve($instance, 'public', 7), 'control: refused without the signature');
    }

    /**
     * A signature presented for another name, item or activity is answered as a missing file, though that file exists.
     *
     * @return void
     */
    public function test_a_signature_opens_only_its_own_file(): void {
        $instance = $this->create_activity();
        $other = $this->create_activity();
        $file = $this->store($instance, 'public', 7);
        $othername = $this->store($instance, 'public', 7, 'other.docx');
        $otheritem = $this->store($instance, 'public', 8);
        $otheractivity = $this->store($other, 'public', 7);
        $query = $this->signature_of($file);

        $this->setUser(null);
        $controls = [
            [$instance, 8, self::FILENAME, $otheritem],
            [$instance, 7, 'other.docx', $othername],
            [$other, 7, self::FILENAME, $otheractivity],
        ];
        foreach ($controls as [$activity, $itemid, $filename, $ownfile]) {
            $ownquery = $this->signature_of($ownfile);
            $this->assertSame('served', $this->serve($activity, 'public', $itemid, $filename, $ownquery), 'control');
        }

        $this->assertSame('filenotfound', $this->serve($instance, 'public', 7, 'other.docx', $query), 'another name');
        $this->assertSame('filenotfound', $this->serve($instance, 'public', 8, self::FILENAME, $query), 'another item');
        $this->assertSame('filenotfound', $this->serve($other, 'public', 7, self::FILENAME, $query), 'another activity');
    }

    /**
     * An expired signature is answered as a missing file, also to a viewer of the activity, who keeps the unsigned way.
     *
     * @return void
     */
    public function test_an_expired_signature_is_not_found(): void {
        $clock = $this->mock_clock_with_frozen();
        $instance = $this->create_activity();
        $file = $this->store($instance, 'public', 7);
        $query = $this->signature_of($file);
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($instance->course), 'student');

        $this->setUser(null);
        $clock->set_to((int) $query[public_link::PARAM_EXPIRES] - 1);
        $this->assertSame('served', $this->serve($instance, 'public', 7, self::FILENAME, $query), 'control: the last second');
        $clock->set_to((int) $query[public_link::PARAM_EXPIRES]);
        $this->assertSame('filenotfound', $this->serve($instance, 'public', 7, self::FILENAME, $query));

        $this->setUser($learner);
        $this->assertSame('filenotfound', $this->serve($instance, 'public', 7, self::FILENAME, $query), 'no login fall back');
        $this->assertSame('served', $this->serve($instance, 'public', 7), 'control: the learner without a signature');
    }

    /**
     * A partial, empty or garbled signature is answered as a missing file, never as a login page.
     *
     * @return void
     */
    public function test_a_garbled_signature_is_not_found(): void {
        $instance = $this->create_activity();
        $file = $this->store($instance, 'public', 7);
        $query = $this->signature_of($file);
        $expires = $query[public_link::PARAM_EXPIRES];
        $signature = $query[public_link::PARAM_SIGNATURE];

        $this->setUser(null);
        $this->assertSame('served', $this->serve($instance, 'public', 7, self::FILENAME, $query), 'control');
        $garbled = [
            'expiry alone' => [public_link::PARAM_EXPIRES => $expires],
            'signature alone' => [public_link::PARAM_SIGNATURE => $signature],
            'both empty' => [public_link::PARAM_EXPIRES => '', public_link::PARAM_SIGNATURE => ''],
            'a flipped digit' => [
                public_link::PARAM_EXPIRES => $expires,
                public_link::PARAM_SIGNATURE => ($signature[0] === 'a' ? 'b' : 'a') . substr($signature, 1),
            ],
            'an array' => [public_link::PARAM_EXPIRES => [$expires], public_link::PARAM_SIGNATURE => $signature],
        ];
        foreach ($garbled as $label => $garbledquery) {
            $this->assertSame('filenotfound', $this->serve($instance, 'public', 7, self::FILENAME, $garbledquery), $label);
        }
    }

    /**
     * A signature does not open any other area of the activity.
     *
     * @return void
     */
    public function test_a_signature_does_not_open_another_area(): void {
        $instance = $this->create_activity();
        $public = $this->store($instance, 'public', 7);
        $this->store($instance, 'content', 7);
        $query = $this->signature_of($public);

        $this->setUser(null);
        $this->assertSame('served', $this->serve($instance, 'public', 7, self::FILENAME, $query), 'control');
        $this->assert_login_refused($this->serve($instance, 'content', 7, self::FILENAME, $query), 'The content area opened.');
    }
}
