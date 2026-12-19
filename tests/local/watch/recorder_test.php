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

namespace mod_interactivevideo\local\watch;

use core_external\external_api;
use mod_interactivevideo\local\bunnystream;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
if (file_exists($CFG->dirroot . '/local/bunnystream/tests/fixtures/fake_bunny.php')) {
    require_once($CFG->dirroot . '/local/bunnystream/tests/fixtures/fake_bunny.php');
}

/**
 * Watch analytics through its real doors: the playback answer that opens a session, the beat web service, the
 * completion rule, and every path that removes what was measured.
 *
 * Time passes by moving a session's and a summary's times back, as if it had been opened that long ago. Every refusal
 * sits beside the same beat accepted, in the same method. The companion is a private plugin: these cases skip where it
 * is not installed (GitHub's CI) and run in the local gate.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(recorder::class)]
#[CoversClass(\mod_interactivevideo\external\watch_beat::class)]
#[CoversClass(\mod_interactivevideo\task\cleanup_watch_sessions::class)]
#[CoversClass(totals::class)]
final class recorder_test extends \advanced_testcase {
    /** @var string The library the tests configure. */
    private const LIBRARY = '12345';

    /** @var \local_bunnystream\fake_bunny|null The fake library. */
    private ?\local_bunnystream\fake_bunny $fake = null;

    /**
     * Switch the companion on against a fresh fake library (videos 60 s long), or skip without it.
     *
     * @return \local_bunnystream\fake_bunny
     */
    private function configure_bunny(): \local_bunnystream\fake_bunny {
        if (!class_exists('\local_bunnystream\api') || !class_exists('\local_bunnystream\fake_bunny')) {
            $this->markTestSkipped('local_bunnystream is not installed.');
        }
        set_config('enabled', 1, 'local_bunnystream');
        set_config('libraryid', self::LIBRARY, 'local_bunnystream');
        set_config('apikey', \core\encryption::encrypt('library-api-key-secret'), 'local_bunnystream');
        set_config('tokenkey', \core\encryption::encrypt('token-auth-key-secret'), 'local_bunnystream');
        set_config('playbackauth', 'embedtoken', 'local_bunnystream');
        set_config('videosources', 'html5video,videolink,vimeo,yt,bunnystream', 'mod_interactivevideo');
        // The sessions here open through this plugin's own playback answer, which is closed while a source of the type
        // is declared, as the installed companion declares one.
        $this->redirectHook(\mod_interactivevideo\hook\video_sources::class, function (): void {
        });
        $this->fake = new \local_bunnystream\fake_bunny(self::LIBRARY);
        \local_bunnystream\local\api\client::set_transport_for_testing($this->fake);
        \cache::make('local_bunnystream', 'videostate')->purge();
        // The credits these cases assert are exact: no second may pass between moving a session back and its beat.
        $this->mock_clock_with_frozen();
        if (!bunnystream::library_available()) {
            $this->markTestSkipped('This local_bunnystream records no grants.');
        }
        return $this->fake;
    }

    #[\Override]
    public function tearDown(): void {
        if ($this->fake) {
            \local_bunnystream\local\api\client::set_transport_for_testing(null);
            $this->fake = null;
        }
        parent::tearDown();
    }

    /**
     * The player URL of a video of the library.
     *
     * @param string $guid Video guid.
     * @return string
     */
    private static function embed(string $guid): string {
        return 'https://player.mediadelivery.net/embed/' . self::LIBRARY . '/' . $guid;
    }

    /**
     * An activity playing a video of the library, its course holding the grant.
     *
     * @param \stdClass $course The course.
     * @param string $guid Video guid.
     * @param int $watchedpercent The measured-percentage completion rule, 0 for none.
     * @return \context_module
     */
    private function activity(\stdClass $course, string $guid, int $watchedpercent = 0): \context_module {
        global $DB;
        $options = ['course' => $course->id];
        if ($watchedpercent) {
            $options += ['completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionpercentage' => 0,
                'extendedcompletion' => json_encode(['watchedpercent' => $watchedpercent])];
        }
        $iv = $this->getDataGenerator()->create_module('interactivevideo', $options);
        $DB->update_record('interactivevideo', (object) ['id' => $iv->id, 'videourl' => self::embed($guid),
            'type' => 'bunnystream', 'starttime' => 0, 'endtime' => 0]);
        $this->grant($guid, $course);
        rebuild_course_cache($course->id, true);
        return \context_module::instance($iv->cmid);
    }

    /**
     * Record that a course holds a video's grant, as the companion writes it, once.
     *
     * @param string $guid Video guid.
     * @param \stdClass $course The course.
     * @return void
     */
    private function grant(string $guid, \stdClass $course): void {
        global $DB;
        $grant = ['videoguid' => $guid, 'contextid' => \context_course::instance($course->id)->id];
        if (!$DB->record_exists('local_bunnystream_grant', $grant)) {
            // The companion reads a grant of no recorded library as a video of none, which no course door plays.
            $DB->insert_record('local_bunnystream_grant', (object) ($grant + ['userid' => get_admin()->id, 'how' => 'picked',
                'libraryid' => self::LIBRARY, 'timecreated' => time()]));
        }
    }

    /**
     * Open a viewing session the way the player does: ask for the playback pair, as the current user.
     *
     * @param \context_module $context The activity.
     * @param string $guid The video.
     * @return string|null The session key in the answer.
     */
    private function open(\context_module $context, string $guid): ?string {
        global $PAGE;
        // Each playback is its own request on a site; require_login() refuses to move one page to another module.
        $PAGE = new \moodle_page();
        $answer = bunnystream::playback($context, self::embed($guid));
        return $answer['watch']['session'] ?? null;
    }

    /**
     * Send a beat through the web service, as the current user.
     *
     * @param string $key The session key.
     * @param array $ranges List of [start, end].
     * @return array The service's answer: error, and data or exception.
     */
    private function beat(string $key, array $ranges): array {
        $_POST['sesskey'] = sesskey();
        $claim = array_map(fn($r) => ['start' => (float) $r[0], 'end' => (float) $r[1]], $ranges);
        return external_api::call_external_function('mod_interactivevideo_watch_beat', ['session' => $key, 'ranges' => $claim]);
    }

    /**
     * Pretend a session was opened, and last beat, some seconds ago; its user's allowance was refilled then too.
     *
     * @param string $key The session key.
     * @param int $seconds Seconds ago.
     * @return void
     */
    private function ago(string $key, int $seconds): void {
        global $DB;
        $session = $DB->get_record(recorder::SESSIONS, ['sessionkey' => $key], '*', MUST_EXIST);
        $DB->execute('UPDATE {' . recorder::SESSIONS . '} SET timestart = timestart - :a, timelastbeat = timelastbeat - :b
                       WHERE id = :id', ['a' => $seconds, 'b' => $seconds, 'id' => $session->id]);
        $DB->execute(
            'UPDATE {' . recorder::SUMMARIES . '} SET allowanceat = allowanceat - :a WHERE cmid = :cmid AND userid = :userid',
            ['a' => $seconds, 'cmid' => $session->cmid, 'userid' => $session->userid]
        );
    }

    /**
     * The session row of a key.
     *
     * @param string $key The key.
     * @return \stdClass
     */
    private function session(string $key): \stdClass {
        global $DB;
        return $DB->get_record(recorder::SESSIONS, ['sessionkey' => $key], '*', MUST_EXIST);
    }

    /**
     * The summary row of a user in an activity.
     *
     * @param \context_module $context The activity.
     * @param int $userid The user.
     * @return \stdClass|false
     */
    private function summary(\context_module $context, int $userid): \stdClass|false {
        global $DB;
        return $DB->get_record(recorder::SUMMARIES, ['cmid' => $context->instanceid, 'userid' => $userid]);
    }

    public function test_a_learner_is_credited_what_was_played_and_not_what_was_skipped(): void {
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $key = $this->open($context, $guid);
        $this->assertNotNull($key);
        $this->assertSame(64, strlen($key));
        $session = $this->session($key);
        $this->assertSame(
            [(int) $student->id, (int) $context->instanceid, $guid, 60],
            [(int) $session->userid, (int) $session->cmid, $session->guid, (int) $session->length]
        );

        // Played 0-10, sought ahead to 40 and played 40-50, over 25 seconds.
        $this->ago($key, 25);
        $answer = $this->beat($key, [[0, 10], [40, 50]]);
        $this->assertFalse($answer['error'], json_encode($answer));
        $this->assertSame(20.0, (float) $answer['data']['credited']);
        $this->assertSame(0.0, (float) $answer['data']['dropped']);
        $summary = $this->summary($context, (int) $student->id);
        $this->assertSame([[0.0, 10.0], [40.0, 50.0]], ranges::from_json($summary->ranges, 60));
        $this->assertSame(20.0, (float) $summary->watched);
        // 20 of the 59 seconds required (the last second is not).
        $this->assertSame(33, $answer['data']['watched']);
    }

    public function test_a_claim_larger_than_real_time_is_cut_to_it(): void {
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $key = $this->open($context, $guid);

        // Ten seconds after opening, the whole video is claimed: 10 x 2.1 + 2 = 23 seconds at most.
        $this->ago($key, 10);
        $answer = $this->beat($key, [[0, 60]]);
        $this->assertFalse($answer['error'], json_encode($answer));
        $this->assertSame(21.0, (float) $answer['data']['credited']);
        $this->assertSame(39.0, (float) $answer['data']['dropped']);
        $this->assertSame([[0.0, 21.0]], ranges::from_json($this->summary($context, (int) $student->id)->ranges, 60));

        // Beating again at once credits nothing more: the slack is spent once, the allowance is empty.
        for ($i = 0; $i < 5; $i++) {
            $again = $this->beat($key, [[21, 60]]);
            $this->assertSame(0.0, (float) $again['data']['credited']);
        }
        $this->assertSame(21.0, (float) $this->session($key)->credited);

        // Control: once real time has passed, the same claim is credited.
        $this->ago($key, 20);
        $later = $this->beat($key, [[21, 60]]);
        $this->assertSame(39.0, (float) $later['data']['credited']);
    }

    public function test_two_sessions_of_one_learner_share_one_allowance(): void {
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $first = $this->open($context, $guid);
        $second = $this->open($context, $guid);
        $this->assertNotSame($first, $second);
        $this->ago($first, 10);
        $this->ago($second, 0);

        // Both tabs claim 20 seconds at once: together they get the 21 seconds ten seconds allow.
        $a = $this->beat($first, [[0, 20]]);
        $b = $this->beat($second, [[30, 50]]);
        $this->assertSame(20.0, (float) $a['data']['credited']);
        $this->assertSame(1.0, (float) $b['data']['credited']);
        $this->assertSame(21.0, (float) $this->summary($context, (int) $student->id)->watched);
    }

    public function test_another_users_session_credits_nothing(): void {
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $owner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($owner);
        $key = $this->open($context, $guid);
        $this->ago($key, 30);

        // The other learner watches the same activity: their own summary is there to be written.
        $this->setUser($other);
        $this->assertNotNull($this->open($context, $guid));
        $answer = $this->beat($key, [[0, 20]]);
        $this->assertTrue($answer['error']);
        $this->assertSame('watchsessionnotfound', $answer['exception']->errorcode);
        $this->assertSame(0.0, (float) $this->session($key)->credited);
        $this->assertSame('[]', $this->summary($context, (int) $owner->id)->ranges);
        $this->assertSame('[]', $this->summary($context, (int) $other->id)->ranges);
        // A key that names nothing gets the same answer.
        $this->assertSame('watchsessionnotfound', $this->beat(str_repeat('a', 64), [[0, 20]])['exception']->errorcode);

        // Control: the owner's beat is credited.
        $this->setUser($owner);
        $this->assertSame(20.0, (float) $this->beat($key, [[0, 20]])['data']['credited']);
    }

    public function test_a_session_of_a_video_the_activity_no_longer_plays_credits_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $newer = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $key = $this->open($context, $guid);
        $this->ago($key, 30);
        $instance = $DB->get_field('course_modules', 'instance', ['id' => $context->instanceid]);

        $DB->set_field('interactivevideo', 'videourl', self::embed($newer), ['id' => $instance]);
        $answer = $this->beat($key, [[0, 20]]);
        $this->assertSame('watchvideochanged', $answer['exception']->errorcode);
        $this->assertSame(0.0, (float) $this->session($key)->credited);

        // Control: the activity plays the session's video again, and the beat is credited.
        $DB->set_field('interactivevideo', 'videourl', self::embed($guid), ['id' => $instance]);
        $this->assertSame(20.0, (float) $this->beat($key, [[0, 20]])['data']['credited']);

        // A session of the newer video starts the summary again: what was watched of the old one is not its.
        $DB->set_field('interactivevideo', 'videourl', self::embed($newer), ['id' => $instance]);
        $this->grant($newer, $course);
        $this->assertNotNull($this->open($context, $newer));
        $summary = $this->summary($context, (int) $student->id);
        $this->assertSame([$newer, '[]'], [$summary->guid, $summary->ranges]);
        // And the old session cannot write into it, even once the activity plays the old video again.
        $DB->set_field('interactivevideo', 'videourl', self::embed($guid), ['id' => $instance]);
        $this->assertSame('watchvideochanged', $this->beat($key, [[20, 40]])['exception']->errorcode);
        $this->assertSame('[]', $this->summary($context, (int) $student->id)->ranges);
    }

    public function test_a_suspended_enrolment_credits_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $key = $this->open($context, $guid);
        $this->ago($key, 30);

        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $manual->update_user_enrol($instance, $student->id, ENROL_USER_SUSPENDED);
        // The next request: core reloads the enrolment it marked dirty.
        $this->setUser($student);
        // The convenient fact: the role, and with it the view capability, is still there.
        $this->assertTrue(has_capability('mod/interactivevideo:view', $context, $student));
        $answer = $this->beat($key, [[0, 20]]);
        $this->assertTrue($answer['error']);
        $this->assertSame(0.0, (float) $this->session($key)->credited);

        // Control: the enrolment active again, the beat is credited.
        $manual->update_user_enrol($instance, $student->id, ENROL_USER_ACTIVE);
        $this->setUser($student);
        $this->assertSame(20.0, (float) $this->beat($key, [[0, 20]])['data']['credited']);
    }

    public function test_a_pause_banks_no_time_for_the_next_beat(): void {
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $key = $this->open($context, $guid);

        // Open for 100 seconds, paused: the beat on pause claims nothing.
        $this->ago($key, 100);
        $this->assertSame(0.0, (float) $this->beat($key, [])['data']['credited']);
        // Five seconds after the pause, the whole video is claimed: 5 x 2.1 + 2 seconds are credited.
        $this->ago($key, 5);
        $answer = $this->beat($key, [[0, 60]]);
        $this->assertSame(12.5, (float) $answer['data']['credited']);
        $this->assertSame(47.5, (float) $answer['data']['dropped']);
    }

    public function test_a_new_viewing_spends_its_slack_once_whatever_the_allowance(): void {
        global $DB;
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $key = $this->open($context, $guid);
        // The learner's allowance is full: they came back after a long time.
        $DB->set_field(recorder::SUMMARIES, 'allowanceat', recorder::now() - 1000, ['userid' => $student->id]);

        // A fresh viewing beats at once, again and again: two seconds in all.
        for ($i = 0; $i < 5; $i++) {
            $this->beat($key, [[0, 60]]);
        }
        $this->assertSame(2.0, (float) $this->session($key)->credited);
    }

    public function test_a_summary_of_another_video_measures_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $context = $this->activity($course, $guid, 50);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $cm = get_fast_modinfo($course)->get_cm($context->instanceid);
        $now = recorder::now();
        $DB->insert_record(recorder::SUMMARIES, (object) ['userid' => $student->id, 'cmid' => $cm->id,
            'guid' => $fake->add_video(4), 'length' => 60, 'ranges' => '[[0,60]]', 'watched' => 60, 'allowance' => 0,
            'allowanceat' => $now, 'timecreated' => $now, 'timemodified' => $now]);
        $this->assertSame(0, recorder::user_percent($cm, (int) $student->id));

        // Control: the same summary of the activity's video measures all of it.
        $DB->set_field(recorder::SUMMARIES, 'guid', $guid, ['userid' => $student->id]);
        $this->assertSame(100, recorder::user_percent($cm, (int) $student->id));
    }

    public function test_an_expired_session_credits_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $key = $this->open($context, $guid);
        $this->ago($key, 30);
        $session = $this->session($key);
        // Its cap is the token's lifetime plus three times the video's length.
        $this->assertGreaterThanOrEqual(180, (int) $session->timeexpires - (int) $session->timestart);

        $DB->set_field(recorder::SESSIONS, 'timeexpires', recorder::now() - 1, ['id' => $session->id]);
        $this->assertSame('watchsessionexpired', $this->beat($key, [[0, 20]])['exception']->errorcode);
        $this->assertSame(0.0, (float) $this->session($key)->credited);

        // Control: within its cap the beat is credited.
        $DB->set_field(recorder::SESSIONS, 'timeexpires', recorder::now() + 60, ['id' => $session->id]);
        $this->assertSame(20.0, (float) $this->beat($key, [[0, 20]])['data']['credited']);
    }

    public function test_only_a_viewer_of_the_activitys_own_video_gets_a_session(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $other = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->grant($other, $course);
        $this->setUser($teacher);

        // An author's preview of another video of the library plays, and is not measured.
        $preview = bunnystream::playback($context, self::embed($other));
        $this->assertTrue($preview['playable']);
        $this->assertArrayNotHasKey('watch', $preview);
        // A video still converting gets no pair, so no session.
        $converting = $fake->add_video(2);
        $DB->set_field(
            'interactivevideo',
            'videourl',
            self::embed($converting),
            ['id' => $DB->get_field('course_modules', 'instance', ['id' => $context->instanceid])]
        );
        $this->grant($converting, $course);
        $this->assertArrayNotHasKey('watch', bunnystream::playback($context, self::embed($converting)));
        $this->assertSame(0, $DB->count_records(recorder::SESSIONS));

        // Control: the activity's own playable video opens one.
        $DB->set_field(
            'interactivevideo',
            'videourl',
            self::embed($guid),
            ['id' => $DB->get_field('course_modules', 'instance', ['id' => $context->instanceid])]
        );
        $this->assertNotNull($this->open($context, $guid));
        $this->assertSame(1, $DB->count_records(recorder::SESSIONS));
    }

    public function test_sessions_past_the_hourly_cap_reuse_the_latest(): void {
        global $DB;
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $keys = [];
        for ($i = 0; $i < recorder::SESSIONS_PER_HOUR; $i++) {
            $keys[] = $this->open($context, $guid);
        }
        $this->assertCount(recorder::SESSIONS_PER_HOUR, array_unique($keys));
        $this->assertContains($this->open($context, $guid), $keys);
        $this->assertSame(recorder::SESSIONS_PER_HOUR, $DB->count_records(recorder::SESSIONS));
    }

    public function test_the_measured_percentage_completes_the_activity(): void {
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $context = $this->activity($course, $guid, 50);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $cm = get_fast_modinfo($course)->get_cm($context->instanceid);
        $completion = new \completion_info($course);
        $key = $this->open($context, $guid);

        // 25 of 59 seconds: not yet.
        $this->ago($key, 30);
        $this->assertSame(42, $this->beat($key, [[0, 25]])['data']['watched']);
        $this->assertEquals(COMPLETION_INCOMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
        $this->assertSame(COMPLETION_INCOMPLETE, (new \mod_interactivevideo\completion\custom_completion($cm, (int) $student->id))
            ->get_state('watchedpercent'));

        // 30 seconds, five seconds later: the beat that reaches 50 % completes it.
        $this->ago($key, 5);
        $this->assertSame(50, $this->beat($key, [[25, 30]])['data']['watched']);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
    }

    public function test_the_form_takes_the_rule_for_a_library_video_only(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $course->id, 'section' => 1]);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 1);
        $form = new \mod_interactivevideo_mod_form($data, 1, null, $course);
        $posted = [
            'source' => 'url', 'videourl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'type' => 'yt', 'video' => 0,
            'grade' => 0, 'gradepass' => 0, 'starttime' => 0, 'endtime' => 10, 'startassist' => '00:00:00.00',
            'endassist' => '00:00:10.00', 'usecustomposterimage' => 0, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'watchedpercentenabled' => 1, 'watchedpercent' => 50,
        ];

        $refused = $form->validation($posted, []);
        $this->assertSame(
            get_string('completionwatchedpercent_notbunny', 'mod_interactivevideo'),
            $refused['completionwatchedpercentgroup'] ?? null
        );
        $outofrange = $form->validation(['watchedpercent' => 0, 'videourl' => self::embed($guid)] + $posted, []);
        $this->assertSame(
            get_string('completionpercentageerror', 'mod_interactivevideo'),
            $outofrange['completionwatchedpercentgroup'] ?? null
        );
        // Control: a video of the library takes it.
        $library = ['videourl' => self::embed($guid), 'type' => 'bunnystream'] + $posted;
        $this->assertArrayNotHasKey('completionwatchedpercentgroup', $form->validation($library, []));
    }

    public function test_retention_deletes_old_sessions_and_keeps_summaries(): void {
        global $DB;
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $old = $this->open($context, $guid);
        $recent = $this->open($context, $guid);
        set_config('watchretentiondays', 10, 'mod_interactivevideo');
        $DB->set_field(recorder::SESSIONS, 'timelastbeat', recorder::now() - 11 * DAYSECS, ['sessionkey' => $old]);
        $DB->set_field(recorder::SESSIONS, 'timelastbeat', recorder::now() - 9 * DAYSECS, ['sessionkey' => $recent]);

        (new \mod_interactivevideo\task\cleanup_watch_sessions())->execute();
        $this->assertFalse($DB->record_exists(recorder::SESSIONS, ['sessionkey' => $old]));
        $this->assertTrue($DB->record_exists(recorder::SESSIONS, ['sessionkey' => $recent]));
        $this->assertNotFalse($this->summary($context, (int) $student->id));
        // A second run finds nothing more.
        (new \mod_interactivevideo\task\cleanup_watch_sessions())->execute();
        $this->assertSame(1, $DB->count_records(recorder::SESSIONS));
    }

    public function test_deleting_the_activity_the_user_or_resetting_the_course_removes_the_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $guid = $this->configure_bunny()->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $a = $this->activity($course, $guid);
        $b = $this->activity($course, $guid);
        $other = $this->activity($this->getDataGenerator()->create_course(), $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $keep = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->getDataGenerator()->enrol_user($student->id, $other->get_course_context()->instanceid, 'student');
        foreach ([$student, $keep] as $user) {
            $this->setUser($user);
            $this->open($a, $guid);
            $this->open($b, $guid);
        }
        $this->setUser($student);
        $this->open($other, $guid);
        $this->setAdminUser();
        $count = fn($cmid) => $DB->count_records(recorder::SESSIONS, ['cmid' => $cmid])
            + $DB->count_records(recorder::SUMMARIES, ['cmid' => $cmid]);

        \core_courseformat\formatactions::cm($course->id)->delete($a->instanceid);
        $this->assertSame(0, $count($a->instanceid));
        $this->assertSame(4, $count($b->instanceid));

        delete_user($student);
        $this->assertSame(0, $DB->count_records(recorder::SUMMARIES, ['userid' => $student->id]));
        $this->assertSame(0, $DB->count_records(recorder::SESSIONS, ['userid' => $student->id]));
        $this->assertSame(2, $count($b->instanceid));

        $reset = ['id' => $course->id, 'courseid' => $course->id, 'reset_completion' => 1, 'reset_gradebook_grades' => 0];
        reset_course_userdata((object) $reset);
        $this->assertSame(0, $count($b->instanceid));
        $this->assertSame(0, $count($other->instanceid));
    }

    public function test_daily_totals_name_videos_and_days_only(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $played = $this->open($context, $guid);
        $this->ago($played, 10);
        $this->beat($played, [[0, 60]]);
        $this->open($context, $guid);
        $yesterday = (int) gmdate('Ymd', recorder::now() - DAYSECS);
        $today = (int) gmdate('Ymd');
        $DB->set_field(recorder::SESSIONS, 'timestart', (int) (floor(recorder::now() / DAYSECS) - 1) * DAYSECS + HOURSECS);

        $totals = totals::by_video_day(self::LIBRARY, $yesterday, $today);
        // Two loads, one played: 21 seconds credited, 39 claimed beyond real time.
        $this->assertSame(
            [['guid' => $guid, 'day' => $yesterday, 'loads' => 2, 'played' => 1, 'seconds' => 21, 'dropped' => 39]],
            $totals
        );
        // The current day is not closed, another library has nothing, and a bad day answers nothing.
        $this->assertSame([], totals::by_video_day(self::LIBRARY, $today, $today + 1));
        $this->assertSame([], totals::by_video_day('99999', $yesterday, $today));
        $this->assertSame([], totals::by_video_day(self::LIBRARY, 20261340, $today));
    }
}
