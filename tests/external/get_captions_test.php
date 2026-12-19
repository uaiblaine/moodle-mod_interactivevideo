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
require_once(__DIR__ . '/../fixtures/videosource_fixture.php');
require_once(__DIR__ . '/../fixtures/lapsed_staff_fixtures.php');

use core_external\external_api;
use mod_interactivevideo\hook\video_sources;
use mod_interactivevideo\local\videosource\captions;
use mod_interactivevideo\local\videosource\source;
use mod_interactivevideo\tests\fixtures\caption_source_fixture;
use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;
use mod_interactivevideo\tests\fixtures\videosource_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * mod_interactivevideo_get_captions lists an activity's caption tracks and hands one over, for an editor of the activity.
 *
 * Called through call_external_function(), so the parameter types, the session key and the returns allowlist are core's
 * own. Every refusal is followed, in the same method, by the same call accepted.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(get_captions::class)]
#[CoversClass(captions::class)]
final class get_captions_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /** @var string The URL the activities store. */
    private const STORED = 'https://videos.example.test/managed/stored';

    /** @var string A WebVTT document a source may hand over. */
    private const VTT = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n";

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass Its editing teacher. */
    private \stdClass $teacher;

    /**
     * A course and its teacher.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Drops the sesskey the calls plant in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Register sources, as provider plugins would through the hook.
     *
     * @param source ...$sources The sources.
     * @return void
     */
    private function register(source ...$sources): void {
        $this->redirectHook(video_sources::class, function (video_sources $hook) use ($sources): void {
            foreach ($sources as $source) {
                $hook->add_source($source);
            }
        });
    }

    /**
     * An interactive video of the course that plays STORED.
     *
     * @param string $type The stored type.
     * @return int Its course module id.
     */
    private function activity(string $type = 'fixturetube'): int {
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'videourl' => self::STORED,
            'type' => $type,
        ]);
        return (int) $instance->cmid;
    }

    /**
     * Call the service as a user, as the browser would.
     *
     * @param \stdClass $user The caller.
     * @param int $cmid The course module id.
     * @param string $code The track's code, or ''.
     * @return array call_external_function()'s answer.
     */
    private function call(\stdClass $user, int $cmid, string $code = ''): array {
        $this->setUser($user);
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function('mod_interactivevideo_get_captions', ['cmid' => $cmid, 'code' => $code], true);
    }

    /**
     * The error code of a refused call, or 'allowed'.
     *
     * @param array $result call_external_function()'s answer.
     * @return string
     */
    private function outcome(array $result): string {
        return empty($result['error']) ? 'allowed' : (string) $result['exception']->errorcode;
    }

    /**
     * The teacher lists the tracks and reads one; the source is handed the activity it plays and the teacher.
     *
     * @return void
     */
    public function test_an_editor_lists_and_reads_the_tracks(): void {
        $source = new caption_source_fixture();
        $this->register($source);
        $cmid = $this->activity();

        $listed = $this->call($this->teacher, $cmid);
        $this->assertSame('allowed', $this->outcome($listed));
        $this->assertSame([['code' => 'en', 'label' => 'English']], $listed['data']['tracks']);
        $this->assertSame('', $listed['data']['vtt']);
        $this->assertCount(0, $source->calls_to('caption_vtt'), 'no track is read for a list');

        $read = $this->call($this->teacher, $cmid, 'en');
        $this->assertSame('allowed', $this->outcome($read));
        $this->assertSame(self::VTT, $read['data']['vtt']);
        [$activity, $userid, $code] = $source->calls_to('caption_vtt')[0];
        $this->assertSame($cmid, $activity->cmid);
        $this->assertSame(self::STORED, $activity->videourl);
        $this->assertSame((int) $this->course->id, $activity->courseid);
        $this->assertSame((int) $this->teacher->id, $userid);
        $this->assertSame('en', $code);
    }

    /**
     * A learner, who plays the activity, is refused before the source is asked anything; the teacher is answered.
     *
     * @return void
     */
    public function test_a_learner_is_refused_before_the_source_is_asked(): void {
        $source = new caption_source_fixture();
        $this->register($source);
        $cmid = $this->activity();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');

        $this->assertNotSame('allowed', $this->outcome($this->call($student, $cmid)));
        $this->assertNotSame('allowed', $this->outcome($this->call($student, $cmid, 'en')));
        $this->assertSame([], $source->calls);

        $this->assertSame('allowed', $this->outcome($this->call($this->teacher, $cmid, 'en')));
        $this->assertCount(1, $source->calls_to('caption_vtt'));
    }

    /**
     * A teacher whose enrolment lapsed, let into the course as a guest, keeps :edit and is refused; reactivated, answered.
     *
     * @return void
     */
    public function test_a_lapsed_teacher_let_in_as_a_guest_is_refused(): void {
        $source = new caption_source_fixture();
        $this->register($source);
        $cmid = $this->activity();
        $teacher = $this->lapsed_teacher($this->course, 'mod/interactivevideo:edit', \context_module::instance($cmid));

        $this->assertNotSame('allowed', $this->outcome($this->call($teacher, $cmid, 'en')));
        $this->assertSame([], $source->calls);

        $this->reactivate($teacher, $this->course);
        $this->assertSame('allowed', $this->outcome($this->call($teacher, $cmid, 'en')));
    }

    /**
     * A token restricted to another course is refused before the source is asked; restricted to the activity's course,
     * it is answered.
     *
     * @return void
     */
    public function test_a_token_restricted_elsewhere_is_refused_before_the_source_is_asked(): void {
        $source = new caption_source_fixture();
        $this->register($source);
        $cmid = $this->activity();
        $other = \context_course::instance($this->getDataGenerator()->create_course()->id);
        try {
            external_api::set_context_restriction($other);
            $this->assertSame('restrictedcontextexception', $this->outcome($this->call($this->teacher, $cmid, 'en')));
            $this->assertSame([], $source->calls);

            external_api::set_context_restriction(\context_course::instance($this->course->id));
            $this->assertSame('allowed', $this->outcome($this->call($this->teacher, $cmid, 'en')));
        } finally {
            external_api::set_context_restriction(null);
        }
    }

    /**
     * A course module of another kind is refused as a missing one is, and the source is not asked.
     *
     * @return void
     */
    public function test_another_kind_of_module_is_refused_as_a_missing_one(): void {
        $source = new caption_source_fixture();
        $this->register($source);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);

        $other = $this->outcome($this->call($this->teacher, (int) $forum->cmid));
        $this->assertNotSame('allowed', $other);
        $this->assertSame($other, $this->outcome($this->call($this->teacher, (int) $forum->cmid + 100000)));
        $this->assertSame([], $source->calls);

        $this->assertSame('allowed', $this->outcome($this->call($this->teacher, $this->activity())));
    }

    /**
     * A source without the caption methods has no tracks, and none of its codes is read; one with them is answered.
     *
     * @return void
     */
    public function test_a_source_without_caption_methods_has_no_tracks(): void {
        $this->register(new videosource_fixture());
        $cmid = $this->activity();

        $listed = $this->call($this->teacher, $cmid);
        $this->assertSame('allowed', $this->outcome($listed));
        $this->assertSame([], $listed['data']['tracks']);
        $this->assertSame('captiontracknotfound', $this->outcome($this->call($this->teacher, $cmid, 'en')));

        $this->register(new caption_source_fixture());
        $this->assertSame('allowed', $this->outcome($this->call($this->teacher, $cmid, 'en')));
    }

    /**
     * Only the source registered for the activity's stored type is asked.
     *
     * @return void
     */
    public function test_only_the_source_of_the_stored_type_is_asked(): void {
        $source = new caption_source_fixture();
        $this->register($source);

        $listed = $this->call($this->teacher, $this->activity('youtube'));
        $this->assertSame([], $listed['data']['tracks']);
        $this->assertSame([], $source->calls);

        $this->assertCount(1, $this->call($this->teacher, $this->activity())['data']['tracks']);
        $this->assertCount(1, $source->calls_to('caption_tracks'));
    }

    /**
     * The source of the stored type is asked only about an address it claims: one it plays but does not manage, stored
     * past the save rules, has no tracks.
     *
     * @return void
     */
    public function test_an_address_the_source_does_not_claim_has_no_tracks(): void {
        global $DB;
        $source = new caption_source_fixture();
        $this->register($source);
        $cmid = $this->activity();
        $instanceid = (int) get_coursemodule_from_id('interactivevideo', $cmid)->instance;
        $DB->set_field('interactivevideo', 'videourl', 'https://videos.example.test/elsewhere', ['id' => $instanceid]);

        $this->assertSame([], $this->call($this->teacher, $cmid)['data']['tracks']);
        $this->assertTrue($this->call($this->teacher, $cmid, 'en')['error']);
        $this->assertSame([], $source->calls);

        $DB->set_field('interactivevideo', 'videourl', self::STORED, ['id' => $instanceid]);
        $this->assertCount(1, $this->call($this->teacher, $cmid)['data']['tracks']);
    }

    /**
     * An activity that plays a file of its own has no tracks, whatever its row holds, and the source is not asked.
     *
     * @return void
     */
    public function test_an_activity_playing_its_own_file_has_no_tracks(): void {
        global $DB;
        // A source registered for the type a file-playing activity is answered with, claiming every address, empty
        // included: only the check of what the activity plays refuses.
        $source = new caption_source_fixture(type: 'html5video', claims: ['^']);
        $this->register($source);
        $cmid = $this->activity('html5video');
        $instanceid = (int) get_coursemodule_from_id('interactivevideo', $cmid)->instance;
        $DB->set_field('interactivevideo', 'source', 'file', ['id' => $instanceid]);

        $this->assertSame([], $this->call($this->teacher, $cmid)['data']['tracks']);
        $this->assertSame([], $source->calls);

        $DB->set_field('interactivevideo', 'source', 'url', ['id' => $instanceid]);
        $this->assertCount(1, $this->call($this->teacher, $cmid)['data']['tracks']);
    }

    /**
     * A code the source did not list is refused without being read; a listed one is read.
     *
     * @return void
     */
    public function test_a_code_the_source_did_not_list_is_refused_unread(): void {
        $source = new caption_source_fixture(files: ['en' => self::VTT, 'fr' => self::VTT]);
        $this->register($source);
        $cmid = $this->activity();

        $this->assertSame('captiontracknotfound', $this->outcome($this->call($this->teacher, $cmid, 'fr')));
        $this->assertSame([], $source->calls_to('caption_vtt'));

        $this->assertSame('allowed', $this->outcome($this->call($this->teacher, $cmid, 'en')));
        $this->assertCount(1, $source->calls_to('caption_vtt'));
    }

    /**
     * Answers that are not a WebVTT document this plugin hands over.
     *
     * @return array
     */
    public static function unreadable_answers(): array {
        return [
            'no signature' => ["1\n00:00:01,000 --> 00:00:02,000\nHello\n"],
            'a longer word' => ["WEBVTTX\n\n00:00:01.000 --> 00:00:02.000\nHello\n"],
            'empty' => [''],
            'over the size' => [self::VTT . str_repeat('a', captions::MAX_BYTES)],
            'not UTF-8' => ["WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nH\xC3\x28llo\n"],
        ];
    }

    /**
     * A source's answer that is not a WebVTT document of bounded size is refused; a document is handed over.
     *
     * @param string $answer What the source answers.
     * @return void
     */
    #[DataProvider('unreadable_answers')]
    public function test_an_answer_that_is_not_webvtt_is_refused(string $answer): void {
        $this->register(new caption_source_fixture(files: ['en' => $answer]));
        $cmid = $this->activity();
        $this->assertSame('captiontrackunreadable', $this->outcome($this->call($this->teacher, $cmid, 'en')));

        $this->register(new caption_source_fixture(files: ['en' => "\xEF\xBB\xBF" . self::VTT]));
        $this->assertSame('allowed', $this->outcome($this->call($this->teacher, $cmid, 'en')));
    }

    /**
     * Entries of another shape are left out, a code is kept once, a label is plain text, and the list is bounded.
     *
     * @return void
     */
    public function test_the_track_list_keeps_the_contracts_shape(): void {
        $tracks = [
            ['code' => 'en', 'label' => '<b>English</b> & more'],
            ['code' => 'bad code', 'label' => 'Spaced'],
            ['code' => 'en', 'label' => 'Again'],
            'pt',
            ['code' => 7, 'label' => 'Number'],
            ['code' => 'pt-br'],
            [
                'code' => 'ml',
                'label' => '<span lang="en" class="multilang">English</span><span lang="pt" class="multilang">Inglês</span>',
            ],
            ['code' => 'long', 'label' => str_repeat('a', 250) . '<span lang="en" class="multilang">English</span>'],
        ];
        $this->register(new caption_source_fixture(tracks: $tracks));
        $cmid = $this->activity();
        $this->assertSame(
            [
                ['code' => 'en', 'label' => 'English & more'],
                ['code' => 'pt-br', 'label' => 'pt-br'],
                ['code' => 'ml', 'label' => 'EnglishInglês'],
                ['code' => 'long', 'label' => str_repeat('a', 250) . 'Engli'],
            ],
            $this->call($this->teacher, $cmid)['data']['tracks']
        );

        $many = array_map(fn(int $i): array => ['code' => "t{$i}", 'label' => "Track {$i}"], range(1, captions::MAX_TRACKS + 20));
        $this->register(new caption_source_fixture(tracks: $many));
        $listed = $this->call($this->teacher, $cmid)['data']['tracks'];
        $this->assertCount(captions::MAX_TRACKS, $listed);
        $this->assertSame('t1', $listed[0]['code']);
    }
}
