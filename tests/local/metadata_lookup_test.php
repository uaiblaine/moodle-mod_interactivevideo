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

/**
 * The provider metadata lookup: which URL a caller may have fetched, what is cached, failures and the ceiling.
 *
 * Nothing here touches the network. Every answer comes from core's \curl::mock_response(), a stack read last in first
 * out, and every provider host the tests name is on the site's blocked list, so a request the test did not script is
 * refused by Moodle's curl security helper (which reports it through debugging(), failing the test) instead of going
 * out. Whether a request was made is read from the mock stack: a scripted answer still on it was never asked for.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\metadata_lookup
 * @covers     \mod_interactivevideo\local\video_sources
 */
final class metadata_lookup_test extends \advanced_testcase {
    /** @var string The activity's own video. */
    const VIDEO = 'https://vimeo.com/76979871';

    /** @var string The lookup the Vimeo player builds for it. */
    const OWN_LOOKUP = 'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F76979871';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The interactive video. */
    private \stdClass $video;

    /** @var \context_module Its context. */
    private \context_module $context;

    /** @var \stdClass A student of the course. */
    private \stdClass $student;

    /** @var \stdClass An editing teacher of the course. */
    private \stdClass $teacher;

    /**
     * A course with a Vimeo activity, a student and an editing teacher, every provider host the tests use blocked.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->libdir . '/filelib.php');
        $this->resetAfterTest();
        $this->clear_mocks();
        set_config('curlsecurityblockedhosts', "vimeo.com\nrumble.com\nrutube.ru\nshare.viostream.com\nsoundcloud.com");

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->video = $generator->create_module('interactivevideo', [
            'course' => $this->course->id,
            'source' => 'url',
            'type' => 'vimeo',
            'videourl' => self::VIDEO,
        ]);
        $this->context = \context_module::instance($this->video->cmid);
        $this->student = $generator->create_and_enrol($this->course, 'student');
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Leave no scripted answer behind for the next test: the stack is static and outlives a test.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->clear_mocks();
        parent::tearDown();
    }

    /**
     * Empty core's mock stack.
     *
     * @return void
     */
    private function clear_mocks(): void {
        (new \ReflectionProperty(\curl::class, 'mockresponses'))->setValue(null, []);
    }

    /**
     * How many scripted answers are still waiting: one left means its request was never made.
     *
     * @return int
     */
    private function pending_mocks(): int {
        return count((new \ReflectionProperty(\curl::class, 'mockresponses'))->getValue());
    }

    /**
     * Give the activity a video track interaction playing one Rumble video per number, so a learner has that many lookups
     * of their own.
     *
     * @param array $numbers The numbers naming the videos.
     * @return callable Maps a number to the lookup the Rumble player builds for its video.
     */
    private function add_tracks(array $numbers): callable {
        global $DB;
        $video = fn(int $n): string => 'https://rumble.com/v' . $n . '-title.html';
        $files = array_map(fn(int $n): array => ['video' => $video($n), 'type' => 'rumble'], $numbers);
        $DB->insert_record('interactivevideo_items', (object) [
            'annotationid' => $this->video->id,
            'courseid' => $this->course->id,
            'contextid' => $this->context->id,
            'type' => video_sources::VIDEOTRACK_TYPE,
            'timestamp' => 0,
            'content' => json_encode(['files' => $files]),
        ]);
        \interactivevideo_util::invalidate_items_cache($this->video->id);
        return fn(int $n): string => 'https://rumble.com/api/Media/oembed.json?url='
            . metadata_lookup::encode_uri_component($video($n));
    }

    /**
     * A learner gets the lookup the player builds from the activity's own video, and nothing else.
     *
     * The refusal is checked before anything is fetched (the scripted answer stays unused); the control, the activity's
     * own lookup, is fetched once and then answered from the shared cache.
     *
     * @return void
     */
    public function test_a_learner_gets_only_the_activitys_own_lookup(): void {
        $this->setUser($this->student);

        \curl::mock_response('{"title":"own"}');
        foreach (
            [
                'https://vimeo.com/?x=1',
                'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F1',
                self::OWN_LOOKUP . '&x=1',
            ] as $url
        ) {
            $this->assertSame('', metadata_lookup::answer($this->context, $url), $url);
            $this->assertSame(1, $this->pending_mocks(), "nothing was fetched for {$url}");
        }

        $this->assertSame('{"title":"own"}', metadata_lookup::answer($this->context, self::OWN_LOOKUP));
        $this->assertSame(0, $this->pending_mocks(), 'the own lookup went out once');
        // A second request would hit the blocked host and come back empty, with a debugging() call.
        $this->assertSame('{"title":"own"}', metadata_lookup::answer($this->context, self::OWN_LOOKUP));
        $this->assertSame(
            '{"title":"own"}',
            metadata_lookup::answer($this->context, 'HTTPS://VIMEO.COM/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F76979871'),
            'scheme and host compare without case'
        );
    }

    /**
     * An author in the module looks up any URL the allow list accepts; so does one creating an activity in the course.
     *
     * @return void
     */
    public function test_an_author_looks_up_any_allowed_url(): void {
        $this->setUser($this->teacher);
        $url = 'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F999';
        \curl::mock_response('{"title":"typed"}');
        $this->assertSame('{"title":"typed"}', metadata_lookup::answer($this->context, $url));
        $this->assertSame(0, $this->pending_mocks());

        $url = 'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F998';
        \curl::mock_response('{"title":"new activity"}');
        $this->assertSame('{"title":"new activity"}', metadata_lookup::answer(\context_course::instance($this->course->id), $url));

        // A host off the allow list is refused before anything is counted or fetched, author or not.
        \curl::mock_response('{"title":"elsewhere"}');
        $this->assertSame('', metadata_lookup::answer($this->context, 'https://example.com/oembed'));
        $this->assertSame(1, $this->pending_mocks());

        $this->setUser($this->student);
        $this->assertFalse(metadata_lookup::is_author($this->context));
        $this->assertFalse(metadata_lookup::is_author(\context_course::instance($this->course->id)));
    }

    /**
     * The tracks of a video track interaction are videos the learner is shown, so their lookups are the learner's too;
     * an uploaded video adds none.
     *
     * @return void
     */
    public function test_video_track_interactions_add_their_videos(): void {
        global $DB;
        $DB->insert_record('interactivevideo_items', (object) [
            'annotationid' => $this->video->id,
            'courseid' => $this->course->id,
            'contextid' => $this->context->id,
            'type' => video_sources::VIDEOTRACK_TYPE,
            'timestamp' => 0,
            'content' => json_encode(['files' => [['video' => 'https://rumble.com/v4abc-title.html', 'type' => 'rumble']]]),
        ]);
        \interactivevideo_util::invalidate_items_cache($this->video->id);

        $cm = get_coursemodule_from_id('', $this->video->cmid, 0, false, MUST_EXIST);
        $this->assertEqualsCanonicalizing(
            [self::OWN_LOOKUP, 'https://rumble.com/api/Media/oembed.json?url=https%3A%2F%2Frumble.com%2Fv4abc-title.html'],
            metadata_lookup::expected_for_cm($cm)
        );

        $this->setUser($this->student);
        \curl::mock_response('{"title":"track"}');
        $this->assertSame('{"title":"track"}', metadata_lookup::answer(
            $this->context,
            'https://rumble.com/api/Media/oembed.json?url=https%3A%2F%2Frumble.com%2Fv4abc-title.html'
        ));

        $DB->set_field('interactivevideo', 'source', 'file', ['id' => $this->video->id]);
        $this->assertEquals(
            ['https://rumble.com/api/Media/oembed.json?url=https%3A%2F%2Frumble.com%2Fv4abc-title.html'],
            metadata_lookup::expected_for_cm($cm),
            'an uploaded video looks nothing up'
        );
    }

    /**
     * In a module that lists no videos, a caller who is not authoring gets no lookup at all, not even one the activity
     * next door would answer; an author there still may look up what the allow list accepts.
     *
     * @return void
     */
    public function test_a_module_that_lists_nothing_answers_no_learner(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $pagecm = get_coursemodule_from_id('', $page->cmid, 0, false, MUST_EXIST);
        $pagecontext = \context_module::instance($page->cmid);
        $this->assertNull(metadata_lookup::sources_for($pagecm));
        $this->assertNull(metadata_lookup::expected_for_cm($pagecm));

        $this->setUser($this->student);
        \curl::mock_response('{"title":"own"}');
        foreach ([self::OWN_LOOKUP, 'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F5'] as $url) {
            $this->assertSame('', metadata_lookup::answer($pagecontext, $url), $url);
            $this->assertSame(1, $this->pending_mocks(), "nothing was fetched for {$url}");
        }
        $this->assertSame('', metadata_lookup::answer($pagecontext, 'https://share.viostream.com/ritie6zritioc1'));
        $this->assertSame(1, $this->pending_mocks(), 'nor for a page host');

        // Control: the same learner and URL in the activity that plays the video.
        $this->assertSame('{"title":"own"}', metadata_lookup::answer($this->context, self::OWN_LOOKUP));
        $this->assertSame(0, $this->pending_mocks());

        $this->setUser($this->teacher);
        $pagehtml = '<!DOCTYPE html><html><head><meta name="twitter:title" content="T"></head></html>';
        \curl::mock_response($pagehtml);
        $this->assertSame($pagehtml, metadata_lookup::answer($pagecontext, 'https://share.viostream.com/ritie6zritioc1'));
    }

    /**
     * A fragment is dropped before the comparison and the cache: it never reaches the provider, so a learner may add one
     * to an own lookup, and it neither makes a new cache entry nor causes a new request.
     *
     * @return void
     */
    public function test_a_fragment_is_dropped(): void {
        $this->assertSame(self::OWN_LOOKUP, metadata_lookup::normalise(self::OWN_LOOKUP . '#t=10'));
        $this->assertSame('https://vimeo.com/x', metadata_lookup::normalise('HTTPS://Vimeo.COM/x#a#b'));

        $this->setUser($this->student);
        \curl::mock_response('{"title":"own"}');
        $this->assertSame('{"title":"own"}', metadata_lookup::answer($this->context, self::OWN_LOOKUP . '#first'));
        $this->assertSame(0, $this->pending_mocks());
        // A second request would hit the blocked host and come back empty, with a debugging() call.
        $this->assertSame('{"title":"own"}', metadata_lookup::answer($this->context, self::OWN_LOOKUP . '#second'));
        $this->assertSame('{"title":"own"}', metadata_lookup::answer($this->context, self::OWN_LOOKUP));
        $this->assertNotFalse(\cache::make('mod_interactivevideo', 'oembed_by_url')->get(sha1(self::OWN_LOOKUP)));
    }

    /**
     * A JSON answer over the cap is a failed lookup, neither cached nor relayed; one at the cap passes.
     *
     * @return void
     */
    public function test_a_json_answer_over_the_cap_is_refused(): void {
        $this->setUser($this->teacher);
        $cache = \cache::make('mod_interactivevideo', 'oembed_by_url');

        $atcap = '{"title":"' . str_repeat('a', metadata_lookup::JSON_MAX_BYTES - 12) . '"}';
        $this->assertSame(metadata_lookup::JSON_MAX_BYTES, strlen($atcap));
        $over = '{"title":"' . str_repeat('a', metadata_lookup::JSON_MAX_BYTES - 11) . '"}';

        $url = 'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F1';
        \curl::mock_response($over);
        $this->assertSame('', metadata_lookup::answer($this->context, $url));
        $this->assertFalse($cache->get(sha1($url)), 'nothing cached');

        $url = 'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F2';
        \curl::mock_response($atcap);
        $this->assertSame($atcap, metadata_lookup::answer($this->context, $url));
        $this->assertSame($atcap, $cache->get(sha1($url)));
    }

    /**
     * Rutube's answer, whose statistics alone pass the cap, reaches a learner with what the player reads and no more.
     *
     * Changes that must make it fail: judge the answer whole, which refuses it, or relay and cache it whole.
     *
     * @return void
     */
    public function test_a_rutube_answer_is_cut_to_what_its_player_reads(): void {
        $video = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'source' => 'url',
            'type' => 'rutube',
            'videourl' => 'https://rutube.ru/video/43937397c694e5ed27681d9b16ce0a32/',
        ]);
        // The player keeps the slash the link ends in.
        $url = 'https://rutube.ru/api/play/options/43937397c694e5ed27681d9b16ce0a32/';
        $read = [
            'title' => 'Работа в Moodle',
            'duration' => 1144170,
            'thumbnail_url' => 'https://pic.rtbcdn.ru/video/a.jpg',
            'html' => '<iframe width="720" height="405" src="https://rutube.ru/embed/43937397c694e5ed27681d9b16ce0a32"></iframe>',
            'captions' => [['sub_id' => 7, 'code' => 'ru', 'langTitle' => 'Русский']],
        ];
        $unread = ['stat' => array_fill(0, 2000, 'https://goya.rutube.ru/' . str_repeat('a', 40)), 'advert' => [['name' => 'x']]];
        $whole = json_encode($read + $unread);
        $this->assertGreaterThan(metadata_lookup::JSON_MAX_BYTES, strlen($whole), 'the precondition: over the cap');

        $this->setUser($this->student);
        \curl::mock_response($whole);
        $answer = metadata_lookup::answer(\context_module::instance($video->cmid), $url);
        $this->assertSame($read, json_decode($answer, true));
        $this->assertSame($answer, \cache::make('mod_interactivevideo', 'oembed_by_url')->get(sha1($url)));

        // Control: what the player reads is still held to the cap.
        $url = 'https://rutube.ru/api/play/options/2';
        $this->setUser($this->teacher);
        \curl::mock_response(json_encode(['title' => str_repeat('a', metadata_lookup::JSON_MAX_BYTES)] + $read));
        $this->assertSame('', metadata_lookup::answer($this->context, $url));

        // Control: a refusal by Rutube reaches the player as it came.
        \curl::mock_response('{"detail":"gone"}');
        $this->assertSame('{"detail":"gone"}', metadata_lookup::answer($this->context, 'https://rutube.ru/api/play/options/3'));
    }

    /**
     * Only the hosts of the two players that read a page may answer with one; text that is neither is no answer.
     *
     * @return void
     */
    public function test_a_page_is_accepted_only_from_a_page_host(): void {
        $this->setUser($this->teacher);
        $page = "\u{FEFF}<!DOCTYPE html><html><head><meta name=\"twitter:title\" content=\"T\"></head></html>";

        \curl::mock_response($page);
        $this->assertSame('', metadata_lookup::answer($this->context, 'https://vimeo.com/76979871'));
        $this->assertFalse(\cache::make('mod_interactivevideo', 'oembed_by_url')->get(sha1('https://vimeo.com/76979871')));

        \curl::mock_response('Not found');
        $this->assertSame('', metadata_lookup::answer($this->context, 'https://vimeo.com/76979872'), 'plain text');

        \curl::mock_response($page);
        $this->assertSame($page, metadata_lookup::answer($this->context, 'https://share.viostream.com/ritie6zritioc1'));

        $this->assertTrue(metadata_lookup::page_allowed('https://demo.hosted.panopto.com/Panopto/Pages/Viewer.aspx?id=1'));
        $this->assertTrue(metadata_lookup::page_allowed('https://share.viostream.com/x'));
        $this->assertFalse(metadata_lookup::page_allowed('https://www.youtube.com/'));
        $this->assertFalse(metadata_lookup::page_allowed('https://vimeo.com/'));
    }

    /**
     * A failure is remembered for a minute, never cached as a success, and fetched again once the minute is over.
     *
     * @return void
     */
    public function test_a_failure_is_remembered_for_a_minute(): void {
        $this->setUser($this->teacher);
        $url = 'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F3';
        $key = sha1($url);

        \curl::mock_response('');
        $this->assertSame('', metadata_lookup::answer($this->context, $url));
        $this->assertFalse(\cache::make('mod_interactivevideo', 'oembed_by_url')->get($key), 'not stored as a success');
        $failures = \cache::make('mod_interactivevideo', 'oembed_failures');
        $this->assertNotFalse($failures->get($key));

        \curl::mock_response('{"title":"back"}');
        $this->assertSame('', metadata_lookup::answer($this->context, $url));
        $this->assertSame(1, $this->pending_mocks(), 'a remembered failure is not fetched again');

        // Control: once the failure is older than the window, the same URL goes out again.
        $failures->set($key, time() - metadata_lookup::FAILURE_TTL);
        $this->assertSame('{"title":"back"}', metadata_lookup::answer($this->context, $url));
        $this->assertSame(0, $this->pending_mocks());
    }

    /**
     * A caller gets at most the ceiling of uncached lookups in a window; cached answers do not count, and the ceiling is
     * the caller's own.
     *
     * @return void
     */
    public function test_uncached_lookups_stop_at_the_callers_ceiling(): void {
        $context = $this->context;
        $this->setUser($this->student);
        $url = $this->add_tracks([...range(1, metadata_lookup::VIEWER_RATE_LIMIT), 100, 101]);

        for ($n = 1; $n <= metadata_lookup::VIEWER_RATE_LIMIT; $n++) {
            \curl::mock_response('{"title":"' . $n . '"}');
            $this->assertSame('{"title":"' . $n . '"}', metadata_lookup::answer($context, $url($n)), "lookup {$n}");
        }
        \curl::mock_response('{"title":"over"}');
        $this->assertSame('', metadata_lookup::answer($context, $url(100)));
        $this->assertSame(1, $this->pending_mocks(), 'over the ceiling nothing is fetched');
        $this->assertFalse(
            \cache::make('mod_interactivevideo', 'oembed_failures')->get(sha1($url(100))),
            'a refusal at the ceiling is not a remembered failure: it must not refuse anybody else'
        );
        $this->assertSame('{"title":"1"}', metadata_lookup::answer($context, $url(1)), 'a cached answer is still served');

        // Another user has a ceiling of their own and takes the scripted answer.
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $this->assertSame('{"title":"over"}', metadata_lookup::answer($context, $url(100)));

        // The first user again, once the window is over.
        $this->setUser($this->student);
        \cache::make('mod_interactivevideo', 'oembed_lookup_rate')->set(
            metadata_lookup::rate_key(),
            ['start' => time() - metadata_lookup::RATE_WINDOW, 'count' => metadata_lookup::VIEWER_RATE_LIMIT]
        );
        \curl::mock_response('{"title":"later"}');
        $this->assertSame('{"title":"later"}', metadata_lookup::answer($context, $url(101)));
    }

    /**
     * The guest account is one user for every guest, so guests are counted by address: one at the ceiling leaves another
     * address free.
     *
     * @return void
     */
    public function test_guests_are_counted_by_address(): void {
        $url = $this->add_tracks([...range(1, metadata_lookup::VIEWER_RATE_LIMIT), 200]);
        $this->setGuestUser();

        $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
        $first = metadata_lookup::rate_key();
        $this->assertSame('g' . sha1('192.0.2.1'), $first);
        // A guest is no author anywhere, so the activity's own lookups and the viewer ceiling apply.
        $context = $this->context;
        for ($n = 1; $n <= metadata_lookup::VIEWER_RATE_LIMIT; $n++) {
            \curl::mock_response('{"title":"' . $n . '"}');
            metadata_lookup::answer($context, $url($n));
        }
        \curl::mock_response('{"title":"other guest"}');
        $this->assertSame('', metadata_lookup::answer($context, $url(200)), 'this address is at the ceiling');

        $_SERVER['REMOTE_ADDR'] = '192.0.2.2';
        $this->assertNotSame($first, metadata_lookup::rate_key());
        $this->assertSame('{"title":"other guest"}', metadata_lookup::answer($context, $url(200)));

        $this->setUser($this->student);
        $this->assertSame('u' . $this->student->id, metadata_lookup::rate_key());
    }

    /**
     * The server-side entry point keeps its contract: a cached answer, or invalidurl when the lookup fails.
     *
     * @return void
     */
    public function test_the_server_side_fetch_throws_on_a_failure(): void {
        \curl::mock_response('{"title":"server"}');
        $this->assertSame('{"title":"server"}', \interactivevideo_util::fetch_remote_metadata(self::OWN_LOOKUP));
        \curl::mock_response('<html></html>');
        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::fetch_remote_metadata('https://vimeo.com/76979873');
    }
}
