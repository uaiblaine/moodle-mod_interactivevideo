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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');

use mod_interactivevideo\output\mobile;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * Tests for the key the Moodle app trades for a session on the embedded player.
 *
 * The app renders the activity in a web view that carries no session, so something in the URL has to
 * open one. That used to be the caller's permanent web-service token, honoured by a query that
 * checked neither its validity nor the state of the account behind it. These tests pin what replaced
 * it: a single-use key, bound to one activity and one address, that expires, and that refuses an
 * account which is no longer allowed to log in.
 *
 * They also cover the two ends the key hangs between: the app callback that mints one, which has to
 * establish that the caller may see the activity it is asked about, and the handler view.php runs on
 * an embedded request, which has to answer a learner with a page rather than with an exception.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\mod_interactivevideo\output\mobile::class, 'create_embed_key')]
#[CoversMethod(\mod_interactivevideo\output\mobile::class, 'login_with_embed_key')]
#[CoversMethod(\mod_interactivevideo\output\mobile::class, 'discard_embed_key')]
#[CoversMethod(\mod_interactivevideo\output\mobile::class, 'handle_embed_request')]
#[CoversMethod(\mod_interactivevideo\output\mobile::class, 'mobile_module_view')]
final class embed_key_test extends \advanced_testcase {
    /**
     * Put the site in the state the embed path requires, so a rejection means what it says.
     *
     * Without this every test would fail on the https or web-services guard and prove nothing about
     * the key itself.
     *
     * @return void
     */
    private function enable_embedding(): void {
        global $CFG;
        $CFG->wwwroot = 'https://www.example.com/moodle';
        $CFG->enablewebservices = 1;
        $CFG->enablemobilewebservice = 1;
        $_SERVER['REMOTE_ADDR'] = '10.1.2.3';
    }

    /**
     * Create a real interactivevideo activity with its course module.
     *
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and since 2.0 the reachability
           rule drops interactions whose type is not enabled, so enable them the way upstream's own
           generator does or every richtext fixture is unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $course = $this->getDataGenerator()->create_course();
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);

        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $course->id,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => 0,
        ]);
        course_add_cm_to_section($course->id, $cmid, 0, null, 'interactivevideo');

        $instance = (object) [
            'course' => $course->id,
            'name' => 'Interactive video',
            'timecreated' => time(),
            'timemodified' => time(),
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
            'video' => '',
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'starttime' => 0,
            'endtime' => 0,
            'completionpercentage' => 0,
            'grade' => 0,
            'displayoptions' => '{}',
        ];
        $instance->id = $DB->insert_record('interactivevideo', $instance);

        $DB->set_field('course_modules', 'instance', $instance->id, ['id' => $cmid]);
        \context_module::instance($cmid);
        rebuild_course_cache($course->id, true);

        $instance->cmid = $cmid;
        $instance->courseid = $course->id;
        return $instance;
    }

    /**
     * A key is bound to the user, the activity and the requesting address, and expires.
     *
     * @return void
     */
    public function test_key_records_its_bounds(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);

        $before = time();
        $value = mobile::create_embed_key($video->cmid);

        $key = $DB->get_record('user_private_key', [
            'script' => mobile::EMBED_KEY_SCRIPT,
            'value' => $value,
        ], '*', MUST_EXIST);

        $this->assertSame((int) $student->id, (int) $key->userid);
        $this->assertSame((int) $video->cmid, (int) $key->instance);
        $this->assertSame('10.1.2.3', $key->iprestriction);
        $this->assertGreaterThan($before, (int) $key->validuntil);
        $this->assertLessThanOrEqual($before + mobile::EMBED_KEY_TTL + 1, (int) $key->validuntil);
    }

    /**
     * Minting a second key retires the first.
     *
     * @return void
     */
    public function test_a_new_key_retires_the_previous_one(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);

        $first = mobile::create_embed_key($video->cmid);
        $second = mobile::create_embed_key($video->cmid);

        $this->assertNotSame($first, $second);
        $this->assertFalse($DB->record_exists('user_private_key', [
            'script' => mobile::EMBED_KEY_SCRIPT,
            'value' => $first,
        ]));
    }

    /**
     * A valid key logs the user in, and is then spent.
     *
     * The control for every rejection below: without it they would all pass on a helper that refused
     * everything.
     *
     * @return void
     */
    public function test_a_valid_key_logs_in_once(): void {
        global $USER;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        $this->setUser(null);
        /* Suppressed the way core's own test_complete_user_login does: session_regenerate_id() warns
           under CLI because there is no active session to regenerate. The warning belongs to the test
           environment, not to the code, and CI runs phpunit with --fail-on-warning. */
        @mobile::login_with_embed_key($value, $video->cmid);
        $this->assertSame((int) $student->id, (int) $USER->id);

        // Spent: the same key must not open a second session.
        $this->setUser(null);
        $this->expectException(\moodle_exception::class);
        mobile::login_with_embed_key($value, $video->cmid);
    }

    /**
     * A key minted for one activity does not open another.
     *
     * @return void
     */
    public function test_a_key_is_bound_to_its_activity(): void {
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $other = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        $this->setUser(null);
        $this->expectException(\moodle_exception::class);
        mobile::login_with_embed_key($value, $other->cmid);
    }

    /**
     * An expired key is refused.
     *
     * @return void
     */
    public function test_an_expired_key_is_refused(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        // Age it past its window rather than waiting for the clock.
        $DB->set_field('user_private_key', 'validuntil', time() - 1, [
            'script' => mobile::EMBED_KEY_SCRIPT,
            'value' => $value,
        ]);

        $this->setUser(null);
        $this->expectException(\moodle_exception::class);
        mobile::login_with_embed_key($value, $video->cmid);
    }

    /**
     * A key presented from another address is refused.
     *
     * @return void
     */
    public function test_a_key_from_another_address_is_refused(): void {
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->setUser(null);
        $this->expectException(\moodle_exception::class);
        mobile::login_with_embed_key($value, $video->cmid);
    }

    /**
     * A suspended account cannot log in, even holding a valid key.
     *
     * The old token query joined only on the token value, so an account that had since been
     * suspended, deleted or left unconfirmed was still honoured.
     *
     * @return void
     */
    public function test_a_suspended_user_is_refused(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        $DB->set_field('user', 'suspended', 1, ['id' => $student->id]);

        $this->setUser(null);
        $this->expectException(\moodle_exception::class);
        mobile::login_with_embed_key($value, $video->cmid);
    }

    /**
     * An administrator cannot use this path at all.
     *
     * complete_user_login() opens a session for the whole site rather than for this activity, so an
     * admin key would be worth the site. tool_mobile refuses admins for the same reason.
     *
     * @return void
     */
    public function test_an_administrator_is_refused(): void {
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $this->setAdminUser();
        $value = mobile::create_embed_key($video->cmid);

        $this->setUser(null);
        $this->expectException(\moodle_exception::class);
        mobile::login_with_embed_key($value, $video->cmid);
    }

    /**
     * The path is closed when the site is not serving over https.
     *
     * The key travels in a query string, so anything between the app and the site can read it.
     *
     * @return void
     */
    public function test_plain_http_is_refused(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        $CFG->wwwroot = 'http://www.example.com/moodle';
        $this->setUser(null);
        $this->expectException(\moodle_exception::class);
        mobile::login_with_embed_key($value, $video->cmid);
    }

    /**
     * A key that arrives on a request which already has a session is spent, not left lying around.
     *
     * The app logs its own web view in on the first activity opened in each six-minute window, so
     * this is the ordinary case rather than an edge one. Nothing else would consume the key, and it
     * stays replayable from the access log for the rest of its minute.
     *
     * @return void
     */
    public function test_a_key_is_discarded_when_a_session_already_exists(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        // The control: it really is there before the call, so its absence after means it was spent.
        $this->assertTrue($DB->record_exists('user_private_key', ['value' => $value]));

        mobile::discard_embed_key($value);

        $this->assertFalse($DB->record_exists('user_private_key', ['value' => $value]));
    }

    /**
     * Discarding is a no-op when no key was sent, so an ordinary page load costs nothing.
     *
     * @return void
     */
    public function test_discarding_nothing_leaves_a_live_key_alone(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        mobile::discard_embed_key('');

        $this->assertTrue($DB->record_exists('user_private_key', ['value' => $value]));
    }

    /**
     * The embedded request handler redeems a good key.
     *
     * This is the control for the two refusal tests below: without it they would both keep passing
     * on a handler that had been emptied out, since a method that does nothing also throws nothing.
     *
     * @return void
     */
    public function test_the_embed_handler_redeems_a_valid_key(): void {
        global $USER;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        $this->setUser(null);
        /* Suppressed the way core's own test_complete_user_login does: session_regenerate_id() warns
           under CLI because there is no active session to regenerate. */
        @mobile::handle_embed_request($value, $video->cmid);

        $this->assertSame((int) $student->id, (int) $USER->id);
    }

    /**
     * A guest session does not stand in the way of a key opening the learner's real session.
     *
     * Reachable because of the fall-through this branch introduced: a refused key now reaches
     * require_login() with autologinguest on, so a site with $CFG->autologinguests set answers it
     * with a guest cookie. Treating that cookie as a session would block every later key and leave
     * each one unspent. Core reads it the same way -- autologin.php takes its already-logged-in
     * branch on "isloggedin() and !isguestuser()".
     *
     * @return void
     */
    public function test_the_embed_handler_redeems_a_valid_key_over_a_guest_session(): void {
        global $USER;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        $this->setGuestUser();
        // The control: the request really does arrive holding a session, just not a usable one.
        $this->assertTrue(isloggedin());

        /* Suppressed the way core's own test_complete_user_login does: session_regenerate_id() warns
           under CLI because there is no active session to regenerate. */
        @mobile::handle_embed_request($value, $video->cmid);

        $this->assertSame((int) $student->id, (int) $USER->id);
    }

    /**
     * A key the server will not redeem leaves the request anonymous instead of raising an exception.
     *
     * Found by driving the real app rather than by reading the code, which is the only way it shows
     * up: the app caches the HTML a key was minted into and reloads it, so the second visit presents
     * a key the first visit already spent. That is the key working as designed. view.php goes on to
     * require_login(), which renders the page for a web view holding a session and shows the login
     * page to one without -- either of which a learner can act on, unlike an exception page.
     *
     * @return void
     */
    public function test_the_embed_handler_survives_a_key_it_cannot_redeem(): void {
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        // The app's first visit spends the key.
        $this->setUser(null);
        @mobile::login_with_embed_key($value, $video->cmid);

        // Its reload presents the same key, now spent.
        $this->setUser(null);
        mobile::handle_embed_request($value, $video->cmid);

        $this->assertFalse(isloggedin());
        /*
         * And it stays quiet about it. debugging() means a developer made a mistake; a spent key on
         * a second visit is ordinary operation, and reporting it that way would fail every Behat
         * scenario and PHPUnit test that reloads an embedded page. Asserted rather than left to the
         * runner: only the 4.05 leg turns a notice into a failure, so on 5.1 and 5.2 a debugging()
         * added here later would ship green.
         */
        $this->assertDebuggingNotCalled();
    }

    /**
     * A request that already has a session spends the key it carries; it never redeems one.
     *
     * Mint the key for someone other than the session holder, because minting it for the same person
     * makes the test unable to fail: redeeming would log in that same user and would delete that same
     * key, so both assertions would hold in either world. With two people, dropping the session guard
     * turns an embedded request into session takeover -- present A's key while holding B's session and
     * the page answers as A.
     *
     * @return void
     */
    public function test_the_embed_handler_does_not_trade_another_users_key_for_a_session(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $owner = $this->getDataGenerator()->create_user();
        $bystander = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($owner->id, $video->courseid, 'student');
        $this->getDataGenerator()->enrol_user($bystander->id, $video->courseid, 'student');

        $this->setUser($owner);
        $value = mobile::create_embed_key($video->cmid);

        $this->setUser($bystander);
        mobile::handle_embed_request($value, $video->cmid);

        $this->assertSame((int) $bystander->id, (int) $USER->id);
        // The control: the key really was redeemable, so this did not pass on a dead one.
        $this->assertTrue($DB->record_exists('user_private_key', ['value' => $value]));
    }

    /**
     * Discarding does nothing under a guest session, because that account is shared site-wide.
     *
     * Spending "the guest's key" would revoke it for every concurrent guest. The clause is otherwise
     * unreachable through view.php, since a guest now takes the redemption branch, so nothing but
     * this test says whether it is load-bearing or leftover.
     *
     * @return void
     */
    public function test_discarding_under_a_guest_session_leaves_the_key_alone(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();

        /*
         * The key has to belong to the guest account for this to test anything: delete_user_key()
         * deletes by script and userid, so a key owned by a real learner survives a guest discard
         * whether the clause is there or not. A first draft did exactly that and passed with the
         * clause removed.
         */
        $this->setGuestUser();
        $value = mobile::create_embed_key($video->cmid);
        $this->assertTrue($DB->record_exists('user_private_key', ['value' => $value]));

        mobile::discard_embed_key($value);

        $this->assertTrue($DB->record_exists('user_private_key', ['value' => $value]));
    }

    /**
     * view.php hands the embedded request to the helper, before require_login, and without demanding
     * a key.
     *
     * A source check rather than a render, the way test_view_escapes_the_hidden_poster_image already
     * does it here: view.php is a page script and cannot be invoked from a unit test, and this plugin
     * ships no Behat suite. Everything the helper decides is tested above; what this pins is that the
     * page still calls it, still calls it early enough, and still tolerates a request with no key --
     * three edits that would otherwise revert with the whole suite green.
     *
     * @return void
     */
    public function test_view_hands_the_embedded_request_to_the_helper(): void {
        global $CFG;

        $view = file_get_contents($CFG->dirroot . '/mod/interactivevideo/view.php');
        $this->assertNotFalse($view);

        $this->assertStringContainsString(
            "optional_param('key', '', PARAM_ALPHANUMEXT)",
            $view,
            'view.php must tolerate an embedded request with no key; cached app HTML sends none'
        );
        $this->assertStringNotContainsString(
            "required_param('key'",
            $view,
            'a missing key must not be a missingparam exception a learner cannot act on'
        );

        $handled = strpos($view, 'mobile::handle_embed_request(');
        $this->assertNotFalse($handled, 'view.php must hand the embedded request to the helper');
        $requirelogin = strpos($view, 'require_login($course, true, $cm)');
        $this->assertNotFalse($requirelogin);
        $this->assertLessThan(
            $requirelogin,
            $handled,
            'the key must be settled before require_login, which is what the fall-through falls to'
        );

        $this->assertStringContainsString(
            "['no-referrer', 'origin', 'strict-origin']",
            $view,
            'an embedded request must raise the referrer policy unless it already withholds the path'
        );
    }

    /**
     * The handler spends a key that arrived on a request which already carries a session.
     *
     * Separate from the discard_embed_key test above, and not redundant with it: that one proves the
     * helper works, this one proves the handler still calls it. Removing the call passed every other
     * test in this file, which is how the gap was found.
     *
     * @return void
     */
    public function test_the_embed_handler_spends_a_key_on_a_request_that_is_already_logged_in(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        // The control: the key really is live before the call, so its absence after means it was spent.
        $this->assertTrue($DB->record_exists('user_private_key', ['value' => $value]));

        mobile::handle_embed_request($value, $video->cmid);

        $this->assertFalse($DB->record_exists('user_private_key', ['value' => $value]));
        // Still the session it arrived with: the key was spent, not traded for a second login.
        $this->assertSame((int) $student->id, (int) $USER->id);
    }

    /**
     * A request carrying no key at all is not an error either.
     *
     * The app serves cached template HTML, so for a while after an upgrade the web view still asks
     * for this page with no key. require_param would answer that with missingparam; the learner has
     * no way out of that, and a login page they do.
     *
     * @return void
     */
    public function test_the_embed_handler_survives_a_request_with_no_key(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);
        $value = mobile::create_embed_key($video->cmid);

        // Logged in and no key sent: nothing to spend, and a live key is not collateral damage.
        mobile::handle_embed_request('', $video->cmid);
        $this->assertTrue($DB->record_exists('user_private_key', ['value' => $value]));

        // Logged out and no key sent: the request stays anonymous, and require_login() takes over.
        $this->setUser(null);
        mobile::handle_embed_request('', $video->cmid);
        $this->assertFalse(isloggedin());
    }

    /**
     * The app callback refuses someone with no access to the course.
     *
     * tool_mobile passes it a cmid straight from the request and validates none of it, so before
     * this the callback minted a session credential for whatever activity it was named.
     *
     * @return void
     */
    public function test_module_view_refuses_a_user_who_is_not_enrolled(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $outsider = $this->getDataGenerator()->create_user();
        $this->setUser($outsider);

        $this->expectException(\require_login_exception::class);
        mobile::mobile_module_view(['cmid' => $video->cmid, 'applang' => 'en']);
    }

    /**
     * An enrolled user still needs the capability the activity is gated on.
     *
     * @return void
     */
    public function test_module_view_refuses_a_user_without_the_view_capability(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability(
            'mod/interactivevideo:view',
            CAP_PREVENT,
            $studentrole,
            \context_module::instance($video->cmid)->id,
            true
        );
        $this->setUser($student);

        /*
         * require_login_exception, not required_capability_exception, and that is not a slip.
         * cm_info::is_user_access_restricted_by_capability() consults mod/interactivevideo:view, so
         * require_login() refuses first and the explicit require_capability() in the callback is
         * never reached for this capability. That call stays because it is what the rest of the
         * plugin does and because it becomes load-bearing the moment the course module stops being
         * passed to require_login(); what this test pins down is that the callback refuses, not
         * which of its lines does the refusing.
         */
        $this->expectException(\require_login_exception::class);
        mobile::mobile_module_view(['cmid' => $video->cmid, 'applang' => 'en']);
    }

    /**
     * The callback does not accept a course module belonging to another module type.
     *
     * @return void
     */
    public function test_module_view_refuses_another_modules_course_module(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $video->courseid]);
        $this->setAdminUser();

        $this->expectException(\dml_missing_record_exception::class);
        mobile::mobile_module_view(['cmid' => $page->cmid, 'applang' => 'en']);
    }

    /**
     * A user who may see the activity is served, and gets a key minted for that activity.
     *
     * The control for the three refusals above. Without it they would all keep passing on a callback
     * that refused everyone, and a test suite that only proves a door is shut has not shown it is a
     * door.
     *
     * @return void
     */
    public function test_module_view_serves_a_user_who_may_see_the_activity(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_embedding();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);

        $result = mobile::mobile_module_view(['cmid' => $video->cmid, 'applang' => 'en']);

        $this->assertArrayHasKey('templates', $result);
        $this->assertSame('main', $result['templates'][0]['id']);
        $this->assertStringContainsString('id=' . $video->cmid, $result['templates'][0]['html']);

        $key = $DB->get_record('user_private_key', [
            'script' => mobile::EMBED_KEY_SCRIPT,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertSame((int) $video->cmid, (int) $key->instance);
    }
}
