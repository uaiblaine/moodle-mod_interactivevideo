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

require_once(__DIR__ . '/../fixtures/caption_source_fixture.php');

use core_external\external_api;
use mod_interactivevideo\local\plugins_catalog;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A service declared 'readonlysession' runs without the session lock, so nothing it writes to
 * $SESSION survives the request.
 *
 * Core's contract for a read-only session is the one write_close() checks
 * (lib/classes/session/manager.php, the array_session_diff() of $SESSION taken at session start
 * and at close): no $SESSION key added, removed or changed. That is what is asserted here around
 * each read, made the way its page makes it. $USER is not compared, as core does not compare it.
 * The progress the player keeps in $SESSION->ivprogress is written by ajax.php's get_progress and
 * save_progress actions, which keep the session write lock.
 *
 * interaction_content_ws_test pins the declaration of get_interaction_content by reading
 * db/services.php, because PHPUnit has no session for write_close() to act on; this test calls each
 * read through the read-only branch of external_api::call_external_function() instead.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\external\check_video::class)]
#[CoversClass(\mod_interactivevideo\external\get_captions::class)]
#[CoversClass(\mod_interactivevideo\external\get_interaction_content::class)]
#[CoversClass(\mod_interactivevideo\external\get_plugins_catalog::class)]
#[CoversClass(\mod_interactivevideo\external\get_report_page::class)]
#[CoversClass(\mod_interactivevideo\external\get_report_export_chunk::class)]
final class readonly_session_test extends \advanced_testcase {
    /**
     * Drops the sesskey the calls plant in $_POST; the core reset after each test clears it as well.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Read the plugin's db/services.php as core does.
     *
     * @return array The $functions array it declares.
     */
    private static function declared_functions(): array {
        $functions = null;
        include(\core_component::get_component_directory('mod_interactivevideo') . '/db/services.php');

        return $functions;
    }

    /**
     * $SESSION as core compares it: one entry per key, the value serialised so a change inside a
     * nested object is seen too.
     *
     * @return array Key => serialised value.
     */
    private static function session_snapshot(): array {
        global $SESSION;

        return array_map('serialize', (array) $SESSION);
    }

    /**
     * The $SESSION keys added, removed or changed between two snapshots.
     *
     * @param array $before Snapshot taken before.
     * @param array $after Snapshot taken after.
     * @return array The keys, sorted.
     */
    private static function changed_keys(array $before, array $after): array {
        $keys = array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));
        sort($keys);

        return $keys;
    }

    /**
     * Start a call as a fresh request would: an empty session, the caller, a new page, the login
     * core's after_require_login callbacks pay for (tool_mfa writes a marker under PHPUnit), and the
     * session key the AJAX endpoint checks.
     *
     * @param \stdClass $user The caller.
     * @return void
     */
    private function begin_request(\stdClass $user): void {
        global $PAGE;

        \core\session\manager::init_empty_session();
        $this->setUser($user);
        $PAGE = new \moodle_page();
        require_login();
        $_POST['sesskey'] = sesskey();
    }

    /**
     * Every read and no write is declared read-only, and core's own reader of db/services.php sees
     * the flag.
     *
     * Reading through external_function_info() is the point: it is the value
     * external_api::call_external_function() decides the session lock from.
     *
     * @return void
     */
    public function test_every_read_and_no_write_is_declared_read_only(): void {
        $declared = [];
        foreach (self::declared_functions() as $name => $function) {
            $readonly = !empty($function['readonlysession']);
            $this->assertSame($function['type'] === 'read', $readonly, $name);
            $this->assertSame($readonly, (bool) external_api::external_function_info($name)->readonlysession, $name);
            if ($readonly) {
                $declared[] = $name;
            }
        }
        sort($declared);

        $this->assertSame(
            [
                'mod_interactivevideo_check_video',
                'mod_interactivevideo_get_captions',
                'mod_interactivevideo_get_interaction_content',
                'mod_interactivevideo_get_plugins_catalog',
                'mod_interactivevideo_get_report_export_chunk',
                'mod_interactivevideo_get_report_page',
                'mod_interactivevideo_list_incomplete_uploads',
                'mod_interactivevideo_upload_status',
            ],
            $declared
        );
    }

    /**
     * The comparison sees a write, so an empty result below is not an empty comparison.
     *
     * @return void
     */
    public function test_the_snapshot_sees_a_write(): void {
        global $SESSION;

        $this->resetAfterTest();
        $before = self::session_snapshot();
        $SESSION->mod_interactivevideo_probe = (object) ['seen' => 1];
        $added = self::session_snapshot();
        $SESSION->mod_interactivevideo_probe->seen = 2;

        $this->assertSame(['mod_interactivevideo_probe'], self::changed_keys($before, $added));
        $this->assertSame(['mod_interactivevideo_probe'], self::changed_keys($added, self::session_snapshot()));
    }

    /**
     * A learner rendering an interaction leaves $SESSION as it found it.
     *
     * The control is the stored body in the rendered HTML: the whole render ran.
     *
     * @return void
     */
    public function test_rendering_an_interaction_leaves_the_session_untouched(): void {
        global $CFG;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $video = $generator->create_instance(['course' => $course->id]);
        $item = $generator->create_item($video, ['content' => '<p>Stored body</p>']);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $CFG->enable_read_only_sessions = true;

        $this->begin_request($learner);
        $before = self::session_snapshot();
        $result = external_api::call_external_function(
            'mod_interactivevideo_get_interaction_content',
            ['id' => (int) $item->id],
            true
        );
        $after = self::session_snapshot();

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertStringContainsString('Stored body', $result['data']['html']);
        $this->assertSame([], self::changed_keys($before, $after), 'get_interaction_content changed $SESSION');
    }

    /**
     * A teacher reading a report page, with its footer and filter options, leaves $SESSION as it found it.
     *
     * The control is the learner's row in the answer: the whole query ran.
     *
     * @return void
     */
    public function test_reading_a_report_page_leaves_the_session_untouched(): void {
        global $CFG;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $video = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $CFG->enable_read_only_sessions = true;

        $this->begin_request($teacher);
        $before = self::session_snapshot();
        $result = external_api::call_external_function(
            'mod_interactivevideo_get_report_page',
            ['cmid' => (int) $video->id, 'withaggregates' => true, 'withoptions' => true],
            true
        );
        $after = self::session_snapshot();

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame([(int) $learner->id], array_column($result['data']['data'], 'id'));
        $this->assertSame([], self::changed_keys($before, $after), 'get_report_page changed $SESSION');
    }

    /**
     * A teacher reading an export chunk leaves $SESSION as it found it.
     *
     * The control is the learner's row in the answer: the whole chunk was read. The session the service
     * closes for sites without read-only sessions is not observable here: PHPUnit runs without one.
     *
     * @return void
     */
    public function test_reading_an_export_chunk_leaves_the_session_untouched(): void {
        global $CFG;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $video = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $CFG->enable_read_only_sessions = true;

        $this->begin_request($teacher);
        $before = self::session_snapshot();
        $result = external_api::call_external_function(
            'mod_interactivevideo_get_report_export_chunk',
            ['instanceid' => (int) $video->id],
            true
        );
        $after = self::session_snapshot();

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame([(string) $learner->id], array_column($result['data']['rows'], 0));
        $this->assertSame([], self::changed_keys($before, $after), 'get_report_export_chunk changed $SESSION');
    }

    /**
     * An admin reading the catalog leaves $SESSION as it found it, on a server that cannot reach
     * GitHub.
     *
     * Every outbound URL is refused at Moodle's curl security helper, as plugins_catalog_offline_test
     * does, and the first fetch happens before the snapshot so the call itself answers from the
     * bundled catalog without a request. The control is a catalog entry for a component the bundled
     * file names, enriched with its installed state: the whole path ran.
     *
     * @return void
     */
    public function test_reading_the_catalog_leaves_the_session_untouched(): void {
        global $CFG;

        $this->resetAfterTest();
        $CFG->curlsecurityallowedport = '9';
        \cache::make('mod_interactivevideo', 'iv_plugins_catalog')->purge();
        plugins_catalog::ensure_catalog(true);
        $this->assertDebuggingCalledCount(1, [], [], 'the warm-up must try the network once');
        $CFG->enable_read_only_sessions = true;

        $this->begin_request(get_admin());
        $before = self::session_snapshot();
        $result = external_api::call_external_function('mod_interactivevideo_get_plugins_catalog', [], true);
        $after = self::session_snapshot();

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $catalog = json_decode($result['data']['catalog'], true);
        $components = array_column($catalog['subplugins'], 'component');
        $this->assertContains('local_ivquiz', $components);
        $this->assertArrayHasKey('installed', $catalog['subplugins'][0]);
        $this->assertDebuggingNotCalled('the call itself must not go to the network');
        $this->assertSame([], self::changed_keys($before, $after), 'get_plugins_catalog changed $SESSION');
    }

    /**
     * A teacher checking a video leaves $SESSION as it found it.
     *
     * The control is the verdict in the answer: the whole check ran, rules and capability included.
     *
     * @return void
     */
    public function test_checking_a_video_leaves_the_session_untouched(): void {
        global $CFG;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $CFG->enable_read_only_sessions = true;

        $this->begin_request($teacher);
        $before = self::session_snapshot();
        $result = external_api::call_external_function('mod_interactivevideo_check_video', [
            'courseid' => (int) $course->id,
            'container' => 'mp4',
            'videocodec' => 'h264',
            'codedwidth' => 1280,
            'codedheight' => 720,
            'displaywidth' => 1280,
            'displayheight' => 720,
            'fps' => 30,
            'duration' => 60,
            'size' => 15000000,
        ], true);
        $after = self::session_snapshot();

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertSame('pass', $result['data']['outcome']);
        $this->assertSame([], self::changed_keys($before, $after), 'check_video changed $SESSION');
    }

    /**
     * Reading an activity's caption track as its editor leaves the session untouched.
     *
     * The control is the document in the answer: the whole read ran, the editor's entry and the source included.
     *
     * @return void
     */
    public function test_reading_a_caption_track_leaves_the_session_untouched(): void {
        global $CFG;

        $this->resetAfterTest();
        $this->redirectHook(\mod_interactivevideo\hook\video_sources::class, function ($hook): void {
            $hook->add_source(new \mod_interactivevideo\tests\fixtures\caption_source_fixture());
        });
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'videourl' => 'https://videos.example.test/managed/stored',
            'type' => 'fixturetube',
        ]);
        $CFG->enable_read_only_sessions = true;

        $this->begin_request($teacher);
        $before = self::session_snapshot();
        $result = external_api::call_external_function('mod_interactivevideo_get_captions', [
            'cmid' => (int) $instance->cmid,
            'code' => 'en',
        ], true);
        $after = self::session_snapshot();

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertStringStartsWith('WEBVTT', $result['data']['vtt']);
        $this->assertSame([], self::changed_keys($before, $after), 'get_captions changed $SESSION');
    }
}
