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

use mod_interactivevideo\hook\video_sources;
use mod_interactivevideo\tests\fixtures\activity_source_fixture;
use mod_interactivevideo\local\videosource\activity as videoactivity;
use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;
use mod_interactivevideo\tests\fixtures\upload_source_fixture;
use mod_interactivevideo\tests\fixtures\videosource_fixture;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../fixtures/lapsed_staff_fixtures.php');
require_once(__DIR__ . '/../fixtures/videosource_fixture.php');
require_once(__DIR__ . '/../fixtures/activity_source_fixture.php');
require_once(__DIR__ . '/../fixtures/upload_source_fixture.php');
if (file_exists($CFG->dirroot . '/local/bunnystream/tests/fixtures/fake_bunny.php')) {
    require_once($CFG->dirroot . '/local/bunnystream/tests/fixtures/fake_bunny.php');
}

/**
 * The seam to local_bunnystream: who may play a video of the site's library, and which upload a save may use.
 *
 * Every refusal sits beside the same call accepted. The companion is a private plugin, so the cases that need it
 * skip where it is not installed; the last case runs everywhere and pins that without it nothing changes.
 *
 * The recorded fact is the companion's grant (local_bunnystream_grant): a stored video plays only where its course holds
 * one, and an author may use a video the course holds or may be given (its own collection or a category's).
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(bunnystream::class)]
#[CoversClass(videoactivity::class)]
final class bunnystream_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /** @var string The library the tests configure. */
    private const LIBRARY = '12345';

    /** @var \local_bunnystream\fake_bunny|null The fake library. */
    private ?\local_bunnystream\fake_bunny $fake = null;

    /**
     * Switch the companion on against a fresh fake library, or skip without it.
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
        // The administrator lists Bunny Stream among the video sources; test_a_hidden_source_* take it out.
        $this->show_source(true);
        // The installed companion declares Bunny Stream as a source, which closes this plugin's own doors; the cases about
        // that declare the source themselves.
        $this->declare_source(false);
        $this->fake = new \local_bunnystream\fake_bunny(self::LIBRARY);
        \local_bunnystream\local\api\client::set_transport_for_testing($this->fake);
        $this->purge();
        $this->require_grants();
        return $this->fake;
    }

    /**
     * List Bunny Stream among the site's video sources, or take it out, keeping the other sources.
     *
     * @param bool $shown Whether Bunny Stream is listed.
     * @return void
     */
    private function show_source(bool $shown): void {
        $sources = $shown ? 'html5video,videolink,vimeo,yt,bunnystream' : 'html5video,videolink,vimeo,yt';
        set_config('videosources', $sources, 'mod_interactivevideo');
    }

    /**
     * Skip a save case on a companion that cannot yet say whose upload a session is.
     *
     * @return void
     */
    private function require_ownership_reader(): void {
        if (!method_exists('\\local_bunnystream\\api', 'is_upload_of')) {
            $this->markTestSkipped('This local_bunnystream has no is_upload_of(); test_an_older_companion_is_refused covers it.');
        }
    }

    /**
     * Forget what the companion cached about videos, so the next read asks the fake.
     *
     * @return void
     */
    private function purge(): void {
        \cache::make('local_bunnystream', 'videostate')->purge();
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
     * The player URL of a video of a library.
     *
     * @param string $guid Video guid.
     * @param string $library Library id.
     * @return string
     */
    private static function embed(string $guid, string $library = self::LIBRARY): string {
        return "https://player.mediadelivery.net/embed/{$library}/{$guid}";
    }

    /**
     * An activity playing a video of the library, stored directly.
     *
     * @param \stdClass $course The course.
     * @param string $guid Video guid.
     * @param bool $granted Whether the course holds the video's grant, as a save or a restore that gave it leaves it.
     * @return \context_module
     */
    private function activity(\stdClass $course, string $guid, bool $granted = true): \context_module {
        global $DB;
        $iv = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        // Stored as a restore writes it, past the save rule this test is not about.
        $stored = (object) ['id' => $iv->id, 'videourl' => self::embed($guid), 'type' => 'bunnystream'];
        $DB->update_record('interactivevideo', $stored);
        if ($granted && $DB->get_manager()->table_exists('local_bunnystream_grant')) {
            $this->grant_row($guid, $course);
        }
        return \context_module::instance($iv->cmid);
    }

    /**
     * Record that a course holds a video's grant, as the companion writes it.
     *
     * @param string $guid Video guid.
     * @param \stdClass $course The course.
     * @return void
     */
    private function grant_row(string $guid, \stdClass $course): void {
        global $DB;
        $DB->insert_record('local_bunnystream_grant', (object) [
            'videoguid' => $guid,
            'contextid' => \context_course::instance($course->id)->id,
            'userid' => get_admin()->id,
            // The companion reads a grant of no recorded library as a video of none, which no course door plays.
            'libraryid' => self::LIBRARY,
            'how' => 'picked',
            'timecreated' => time(),
        ]);
    }

    /**
     * The grants of a video, as how and course id, in order.
     *
     * @param string $guid Video guid.
     * @return array
     */
    private function grants_of(string $guid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            'SELECT g.id, g.how, ctx.instanceid AS courseid, g.userid
               FROM {local_bunnystream_grant} g
               JOIN {context} ctx ON ctx.id = g.contextid
              WHERE g.videoguid = :guid
           ORDER BY g.id',
            ['guid' => $guid]
        );
        return array_values(array_map(fn($row) => [$row->how, (int) $row->courseid, (int) $row->userid], $rows));
    }

    /**
     * The course's collection in the library, made as the companion makes it on the first upload.
     *
     * @param \stdClass $course The course.
     * @return string The collection guid.
     */
    private function course_collection(\stdClass $course): string {
        return \local_bunnystream\local\collections::for_course(
            \context_course::instance($course->id),
            \local_bunnystream\local\api\client::from_config(\local_bunnystream\local\profile::course())
        );
    }

    /**
     * Skip where the companion cannot record grants yet; test_a_companion_without_grants_is_refused covers it.
     *
     * @return void
     */
    private function require_grants(): void {
        if (!bunnystream::library_available()) {
            $this->markTestSkipped('This local_bunnystream records no grants.');
        }
    }

    /**
     * A learner plays the activity's own video, and nothing else of the library.
     *
     * @return void
     */
    public function test_a_learner_plays_only_the_activitys_own_video(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $own = $fake->add_video(4);
        $other = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $context = $this->activity($course, $own);
        $this->setUser($student);

        $grant = bunnystream::playback($context, self::embed($own));
        $this->assertTrue($grant['managed']);
        $this->assertTrue($grant['playable']);
        $this->assertSame('https://player.mediadelivery.net/embed/' . self::LIBRARY . '/' . $own, $grant['embedurl']);
        $this->assertNotEmpty($grant['params']);
        $this->assertSame(['name', 'value'], array_keys($grant['params'][0]));
        $this->assertSame('strict-origin-when-cross-origin', $grant['referrerpolicy']);

        $this->assertSame('nopermissions', $this->answer(fn() => bunnystream::playback($context, self::embed($other))));
    }

    /**
     * Another video of the library plays in an activity only for a teacher who authors there now, and only when the
     * course may use it (F1: a preview token is a token).
     *
     * The teacher is suspended in a course open to guests, so core still answers yes to both convenient questions.
     *
     * @return void
     */
    public function test_another_video_plays_only_for_an_active_author(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $own = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $other = $fake->add_video(4, $this->course_collection($course));
        $outside = $fake->add_video(4, $this->course_collection($this->getDataGenerator()->create_course()));
        $context = $this->activity($course, $own);

        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:edit', $context);
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::playback($context, self::embed($other))));

        $this->reactivate($teacher, $course);
        $this->assertTrue(bunnystream::playback($context, self::embed($other))['playable']);
        $this->assertSame('bunnylibrary_notgranted', $this->answer(fn() => bunnystream::playback($context, self::embed($outside))));
        $this->assertSame([], $this->grants_of($other), 'a preview gives nothing');
    }

    /**
     * The form of a new activity plays a video for a teacher entering the course as staff, and nobody else.
     *
     * @return void
     */
    public function test_a_new_activitys_form_plays_for_staff_only(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $guid = $fake->add_video(4, $this->course_collection($course));
        $outside = $fake->add_video(4);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $this->setUser($student);
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::playback($coursecontext, self::embed($guid))));

        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::playback($coursecontext, self::embed($guid))));

        $this->reactivate($teacher, $course);
        $this->assertTrue(bunnystream::playback($coursecontext, self::embed($guid))['playable']);
        $this->assertSame('bunnylibrary_notgranted', $this->answer(
            fn() => bunnystream::playback($coursecontext, self::embed($outside))
        ));

        // The companion would answer yes for this teacher: only the activity's own capability refuses.
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/interactivevideo:addinstance', CAP_PROHIBIT, $role, $coursecontext->id);
        $this->assertTrue(\local_bunnystream\api::can_grant($guid, $coursecontext, (int) $teacher->id));
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::playback($coursecontext, self::embed($guid))));

        $category = \context_coursecat::instance($course->category);
        $this->setAdminUser();
        $this->assertSame('bunnylibrary_notgranted', $this->answer(fn() => bunnystream::playback($category, self::embed($guid))));
    }

    /**
     * The player is told the video's caption tracks, names as plain text and only codes the player can ask for.
     *
     * @return void
     */
    public function test_the_player_is_told_the_caption_tracks(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        if (!method_exists($fake, 'add_track')) {
            $this->markTestSkipped('This local_bunnystream has no caption tracks.');
        }
        $guid = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $context = $this->activity($course, $guid);
        $this->assertSame([], bunnystream::playback($context, self::embed($guid))['tracks']);

        $fake->add_track($guid, 'en', 'English <b>one</b>');
        $fake->add_track($guid, 'pt', '');
        $this->purge();
        $this->assertSame(
            [['code' => 'en', 'label' => 'English one'], ['code' => 'pt', 'label' => 'pt']],
            bunnystream::playback($context, self::embed($guid))['tracks']
        );
    }

    /**
     * The form links to the captions page only for who may open it.
     *
     * @return void
     */
    public function test_the_captions_page_is_linked_for_an_author_only(): void {
        $this->resetAfterTest();
        $this->configure_bunny();
        if (!method_exists('\local_bunnystream\api', 'get_captions_url')) {
            $this->markTestSkipped('This local_bunnystream has no captions page.');
        }
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $student = $gen->create_and_enrol($course, 'student');

        $this->assertNull(bunnystream::captions_url((int) $course->id, (int) $student->id));
        $url = bunnystream::captions_url((int) $course->id, (int) $teacher->id);
        $this->assertStringContainsString('/local/bunnystream/captions.php?courseid=' . $course->id, $url);
    }

    /**
     * A video not ready to play gets no token; a URL that is not the library's, or a module of another type, is
     * not this path; a context of another level is refused.
     *
     * @return void
     */
    public function test_what_the_player_is_told_besides_a_token(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $converting = $fake->add_video(3);
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $context = $this->activity($course, $converting);

        $grant = bunnystream::playback($context, self::embed($converting));
        $this->assertSame(['managed' => true, 'playable' => false, 'outcome' => 'processing'], $grant);

        $fake->videos[$converting]['status'] = 4;
        $this->purge();
        $this->assertArrayHasKey('params', bunnystream::playback($context, self::embed($converting)));

        $this->assertSame(['managed' => false], bunnystream::playback($context, self::embed($converting, '999')));

        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $pagecontext = \context_module::instance($page->cmid);
        $this->assertSame(['managed' => false], bunnystream::playback($pagecontext, self::embed($converting)));

        $this->assertSame('invalidcontext', $this->answer(fn() => bunnystream::playback(
            \context_system::instance(),
            self::embed($converting)
        )));
    }

    /**
     * Start an upload as a user and say where its video is.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $user The uploader, logged in.
     * @return string The guid.
     */
    private function start_upload(\stdClass $course, \stdClass $user): string {
        $this->setUser($user);
        $context = \context_course::instance($course->id);
        $session = \local_bunnystream\api::start_upload($context, (int) $user->id, 'Lesson', 1000, 10);
        return $session['guid'];
    }

    /**
     * The file has arrived in Bunny.
     *
     * @param string $guid The video.
     * @param int $status Bunny's status.
     * @return void
     */
    private function arrive(string $guid, int $status = 3): void {
        $this->fake->videos[$guid]['status'] = $status;
        $this->purge();
    }

    /**
     * A save takes an upload only once its file has arrived, only under its own URL, and not after a failure.
     *
     * @return void
     */
    public function test_a_save_takes_an_upload_only_once_it_arrived(): void {
        $this->resetAfterTest();
        $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $guid = $this->start_upload($course, $teacher);
        $userid = (int) $teacher->id;

        $this->assertSame('bunnyupload_notarrived', bunnystream::video_refusal($guid, self::embed($guid), $course->id, $userid));

        $this->arrive($guid);
        $this->assertNull(bunnystream::video_refusal($guid, self::embed($guid), $course->id, $userid));
        // The panel's upload and the link must name one video, even when the link names another upload of the user's.
        $other = $this->start_upload($course, $teacher);
        $this->arrive($other);
        $this->assertNull(bunnystream::video_refusal($other, self::embed($other), $course->id, $userid));
        $this->assertSame('bunnyupload_notfound', bunnystream::video_refusal($guid, self::embed($other), $course->id, $userid));
        $this->assertSame(
            'bunnyupload_notfound',
            bunnystream::video_refusal($guid, self::embed($guid, '999'), $course->id, $userid)
        );

        $this->arrive($guid, 5);
        $this->assertSame('bunnyupload_failed', bunnystream::video_refusal($guid, self::embed($guid), $course->id, $userid));
    }

    /**
     * Another teacher of the same course cannot save somebody else's upload.
     *
     * The companion tells status to any uploader of the course, so this is the case only is_upload_of() decides.
     *
     * @return void
     */
    public function test_a_save_takes_an_upload_the_course_may_use(): void {
        $this->resetAfterTest();
        $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $elsewhere = $gen->create_course();
        $uploader = $gen->create_and_enrol($course, 'editingteacher');
        $colleague = $gen->create_and_enrol($course, 'editingteacher');
        $stranger = $gen->create_and_enrol($elsewhere, 'editingteacher');
        $pending = $this->start_upload($course, $uploader);
        $guid = $this->start_upload($course, $uploader);
        $this->arrive($guid);

        $this->setUser($stranger);
        $refusal = bunnystream::video_refusal($guid, self::embed($guid), $elsewhere->id, (int) $stranger->id);
        $this->assertSame('bunnylibrary_notgranted', $refusal);

        $this->setUser($colleague);
        $this->assertNull(bunnystream::video_refusal($guid, self::embed($guid), $course->id, (int) $colleague->id));
        // A file still on its way is nobody's to pick: it may never arrive.
        $refusal = bunnystream::video_refusal($pending, self::embed($pending), $course->id, (int) $colleague->id);
        $this->assertSame('bunnylibrary_notgranted', $refusal);

        $this->setUser($uploader);
        $this->assertNull(bunnystream::video_refusal($guid, self::embed($guid), $course->id, (int) $uploader->id));
    }

    /**
     * A companion that cannot say whose upload a session is gets no save through: the rule fails closed.
     *
     * Runs only against such a companion; with is_upload_of() the cases above hold the accepted side.
     *
     * @return void
     */
    public function test_an_older_companion_is_refused(): void {
        $this->resetAfterTest();
        $this->configure_bunny();
        if (method_exists('\\local_bunnystream\\api', 'is_upload_of')) {
            $this->markTestSkipped('This local_bunnystream has is_upload_of().');
        }
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $guid = $this->start_upload($course, $teacher);
        $this->arrive($guid);
        $this->assertSame('uploaded', \local_bunnystream\api::get_upload_status($guid, (int) $teacher->id)['state']);

        $refusal = bunnystream::video_refusal($guid, self::embed($guid), $course->id, (int) $teacher->id);
        $this->assertSame('bunnyupload_notfound', $refusal);
    }

    /**
     * Saving an activity records the upload as used, and an upload of another course is refused before any write.
     *
     * Entered through add_instance(), which the form's save, a backup's restore and the generator all reach.
     *
     * @return void
     */
    public function test_saving_attaches_the_upload_of_this_course_only(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $elsewhere = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $gen->enrol_user($teacher->id, $elsewhere->id, 'editingteacher');
        $guid = $this->start_upload($course, $teacher);
        $this->arrive($guid);
        $record = ['videourl' => self::embed($guid), 'type' => 'bunnystream', 'bunnyupload' => $guid];

        $before = $DB->count_records('interactivevideo');
        $this->assertSame('bunnylibrary_notgranted', $this->answer(
            fn() => $gen->create_module('interactivevideo', ['course' => $elsewhere->id] + $record)
        ));
        $this->assertSame($before, $DB->count_records('interactivevideo'));
        $this->assertNotSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $guid]));
        $this->assertSame([], $this->grants_of($guid));

        $iv = $gen->create_module('interactivevideo', ['course' => $course->id] + $record);
        $this->assertSame(self::embed($guid), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $guid]));
        $this->assertSame([['upload', (int) $course->id, (int) $teacher->id]], $this->grants_of($guid));
    }

    /**
     * A save naming an upload that has not arrived writes nothing and attaches nothing.
     *
     * @return void
     */
    public function test_saving_refuses_an_upload_still_on_its_way(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $guid = $this->start_upload($course, $teacher);
        $record = ['course' => $course->id, 'videourl' => self::embed($guid), 'type' => 'bunnystream', 'bunnyupload' => $guid];

        $this->assertSame('bunnyupload_notarrived', $this->answer(fn() => $gen->create_module('interactivevideo', $record)));
        $this->assertSame(0, $DB->count_records('interactivevideo', ['course' => $course->id]));

        $this->arrive($guid);
        $gen->create_module('interactivevideo', $record);
        $this->assertSame(1, $DB->count_records('interactivevideo', ['course' => $course->id]));
    }

    /**
     * Updating an activity asks the same rule: an upload still on its way is refused before the write, an arrived one
     * is attached.
     *
     * @return void
     */
    public function test_updating_asks_the_same_rule(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $before = $fake->add_video(4);
        $iv = $gen->create_module('interactivevideo', ['course' => $course->id]);
        $DB->set_field('interactivevideo', 'videourl', self::embed($before), ['id' => $iv->id]);
        $guid = $this->start_upload($course, $teacher);
        $data = $DB->get_record('interactivevideo', ['id' => $iv->id]);
        $data->instance = $iv->id;
        $data->coursemodule = $iv->cmid;
        $data->endscreentext = ['itemid' => 0, 'text' => '', 'format' => FORMAT_HTML];
        $data->posterimagefile = 0;
        $data->videourl = self::embed($guid);
        $data->bunnyupload = $guid;

        $this->assertSame('bunnyupload_notarrived', $this->answer(fn() => interactivevideo_update_instance(clone $data)));
        $this->assertSame(self::embed($before), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));

        $this->arrive($guid);
        interactivevideo_update_instance(clone $data);
        $this->assertSame(self::embed($guid), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $guid]));
    }

    /**
     * An update data record for an activity, carrying a guid.
     *
     * @param \stdClass $iv The module the generator made.
     * @param string $guid The guid posted.
     * @return \stdClass
     */
    private function update_data(\stdClass $iv, string $guid): \stdClass {
        global $DB;
        $data = $DB->get_record('interactivevideo', ['id' => $iv->id]);
        $data->instance = $iv->id;
        $data->coursemodule = $iv->cmid;
        $data->endscreentext = ['itemid' => 0, 'text' => '', 'format' => FORMAT_HTML];
        $data->posterimagefile = 0;
        $data->videourl = self::embed($guid);
        $data->bunnyupload = $guid;
        return $data;
    }

    /**
     * A colleague editing the activity keeps the video it holds, may swap in an upload of the same course (which grants
     * it), and cannot swap in an upload of another course.
     *
     * is_upload_of() says who uploaded a video, not who may keep it: the guid already stored is not asked again.
     *
     * @return void
     */
    public function test_a_colleague_keeps_the_stored_video_but_cannot_swap_in_another(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $this->resetAfterTest();
        $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $elsewhere = $gen->create_course();
        $uploader = $gen->create_and_enrol($course, 'editingteacher');
        $colleague = $gen->create_and_enrol($course, 'editingteacher');
        $gen->enrol_user($uploader->id, $elsewhere->id, 'editingteacher');
        $first = $this->start_upload($course, $uploader);
        $this->arrive($first);
        $iv = $gen->create_module('interactivevideo', [
            'course' => $course->id, 'videourl' => self::embed($first), 'type' => 'bunnystream', 'bunnyupload' => $first,
        ]);
        $second = $this->start_upload($course, $uploader);
        $this->arrive($second);
        $foreign = $this->start_upload($elsewhere, $uploader);
        $this->arrive($foreign);

        $this->setUser($colleague);
        $coursecontext = \context_course::instance($course->id);
        $this->assertFalse(\local_bunnystream\api::is_upload_of($first, $coursecontext, (int) $colleague->id));

        // An activity restored with a video of another course's collection: kept as it is, never asked again.
        $this->setAdminUser();
        $alien = $this->fake->add_video(4, $this->course_collection($elsewhere));
        $restored = $this->activity($course, $alien, false);
        $restoredcm = get_coursemodule_from_id('interactivevideo', $restored->instanceid);
        $this->setUser($colleague);
        $this->assertFalse(\local_bunnystream\api::can_grant($alien, $coursecontext, (int) $colleague->id));
        $keep = $this->update_data((object) ['id' => $restoredcm->instance, 'cmid' => $restoredcm->id], $alien);
        unset($keep->bunnyupload);
        interactivevideo_update_instance($keep);
        $this->assertSame(self::embed($alien), $DB->get_field('interactivevideo', 'videourl', ['id' => $restoredcm->instance]));
        $this->assertSame([], $this->grants_of($alien), 'keeping a video gives nothing');
        $this->assertNull(bunnystream::video_refusal($first, self::embed($first), $course->id, (int) $colleague->id, $iv->id));
        interactivevideo_update_instance($this->update_data($iv, $first));
        $this->assertSame(self::embed($first), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));

        $this->assertSame('bunnylibrary_notgranted', $this->answer(
            fn() => interactivevideo_update_instance($this->update_data($iv, $foreign))
        ));
        $this->assertSame(self::embed($first), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame([], $this->grants_of($foreign));

        interactivevideo_update_instance($this->update_data($iv, $second));
        $this->assertSame(self::embed($second), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        // The colleague's save gives the grant; the upload stays its uploader's, not attached by somebody else.
        $this->assertSame([['picked', (int) $course->id, (int) $colleague->id]], $this->grants_of($second));
        $this->assertNotSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $second]));
    }

    /**
     * A URL of the library typed into the form is stored only when the course may use the video (the user's own upload
     * in this course, a video of its collection) or it is the video the activity already holds; a URL of another Bunny
     * library keeps the public path.
     *
     * Entered through add_instance() and update_instance(), as the form, the course page's drop and the CSV reach them.
     *
     * @return void
     */
    public function test_a_typed_library_url_is_stored_only_for_its_uploader(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $elsewhere = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $gen->enrol_user($teacher->id, $elsewhere->id, 'editingteacher');
        $colleague = $gen->create_and_enrol($elsewhere, 'editingteacher');
        $guid = $this->start_upload($course, $teacher);
        $this->arrive($guid);
        $typed = ['videourl' => self::embed($guid), 'type' => 'bunnystream'];

        $this->setUser($colleague);
        $refusal = bunnystream::video_refusal(null, self::embed($guid), $elsewhere->id, (int) $colleague->id);
        $this->assertSame('bunnyupload_notyours', $refusal);
        $this->assertSame('bunnyupload_notyours', $this->answer(
            fn() => $gen->create_module('interactivevideo', ['course' => $elsewhere->id] + $typed)
        ));
        $this->assertSame(0, $DB->count_records('interactivevideo', ['course' => $elsewhere->id]));

        $this->setUser($teacher);
        $this->assertSame('bunnyupload_notyours', $this->answer(
            fn() => $gen->create_module('interactivevideo', ['course' => $elsewhere->id] + $typed)
        ));
        $iv = $gen->create_module('interactivevideo', ['course' => $course->id] + $typed);
        $this->assertSame(self::embed($guid), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $guid]));

        $foreign = 'https://player.mediadelivery.net/embed/999/' . $fake->add_video(4);
        $this->setUser($colleague);
        $this->assertNull(bunnystream::video_refusal(null, $foreign, $elsewhere->id, (int) $colleague->id));
        $gen->create_module('interactivevideo', ['course' => $elsewhere->id, 'videourl' => $foreign, 'type' => 'bunnystream']);
        $this->assertSame(1, $DB->count_records('interactivevideo', ['course' => $elsewhere->id]));
    }

    /**
     * The form saves an upload from what the browser posts: the guid, with the URL field empty.
     *
     * The live form posted no address (the URL field sits under the source switch), so the address is built on the
     * server from the guid. Entered through the activity form's validation() and through add_instance().
     *
     * @return void
     */
    public function test_an_upload_is_saved_without_the_url_field(): void {
        global $CFG, $DB, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->resetAfterTest();
        $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        // Before any enrolment: its welcome mail sets up the page's theme, after which the course cannot change.
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $course->id, 'section' => 1]);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $elsewhere = $gen->create_course();
        $stranger = $gen->create_and_enrol($elsewhere, 'editingteacher');
        $theirs = $this->start_upload($elsewhere, $stranger);
        $this->arrive($theirs);
        $picked = $this->fake->add_video(4, $this->course_collection($course), 'Picked');
        $guid = $this->start_upload($course, $teacher);
        $this->arrive($guid);

        [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 1);
        $form = new \mod_interactivevideo_mod_form($data, 1, null, $course);
        $posted = [
            'source' => 'file', 'bunnyupload' => $guid, 'videourl' => '', 'type' => 'bunnystream', 'video' => 0,
            'grade' => 0, 'gradepass' => 0, 'starttime' => 0, 'endtime' => 10, 'startassist' => '00:00:00.00',
            'endassist' => '00:00:10.00', 'usecustomposterimage' => 0,
        ];
        $this->assertArrayNotHasKey('upload', $form->validation($posted, []));
        // A video picked from the library tab is posted the same way, its guid alone.
        $this->assertArrayNotHasKey('upload', $form->validation(['bunnyupload' => $picked] + $posted, []));
        $refused = $form->validation(['bunnyupload' => $theirs] + $posted, []);
        $this->assertSame(get_string('bunnylibrary_notgranted', 'mod_interactivevideo'), $refused['upload'] ?? null);

        $stored = (object) $posted;
        bunnystream::store_as_link($stored);
        $this->assertSame(self::embed($guid), $stored->videourl);

        $iv = $gen->create_module('interactivevideo', [
            'course' => $course->id, 'videourl' => '', 'type' => 'bunnystream', 'bunnyupload' => $guid,
        ]);
        $this->assertSame(self::embed($guid), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $guid]));
    }

    /**
     * The form's data: an upload counts only from the upload stage, and is stored as a link of type bunnystream.
     *
     * @return void
     */
    public function test_the_form_stores_an_upload_as_a_link(): void {
        // This plugin's own Bunny path: the companion registers no source that would take it over.
        $this->declare_source(false);
        $guid = '0000abcd-0000-4000-8000-000000000001';
        $data = (object) ['source' => 'file', 'bunnyupload' => strtoupper($guid), 'video' => 5, 'type' => 'yt'];
        $this->assertSame($guid, bunnystream::posted_upload($data));
        bunnystream::store_as_link($data);
        $this->assertSame(['url', 'bunnystream', 0], [$data->source, $data->type, $data->video]);

        $typed = (object) ['source' => 'url', 'bunnyupload' => $guid, 'type' => 'yt'];
        $this->assertNull(bunnystream::posted_upload($typed));
        bunnystream::store_as_link($typed);
        $this->assertSame('yt', $typed->type);
        $this->assertObjectNotHasProperty('bunnyupload', $typed);
    }

    /**
     * Without the companion, or with it switched off, nothing changes: no setting, Moodle uploads, the public player.
     *
     * Runs where the companion is not installed, too.
     *
     * @return void
     */
    public function test_without_the_companion_nothing_changes(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        // This plugin's own Bunny path: the companion registers no source that would take it over.
        $this->declare_source(false);
        set_config('uploaddestination', bunnystream::DESTINATION_BUNNY, 'mod_interactivevideo');
        // Listed as a source, so the companion being off is the only reason left.
        $this->show_source(true);
        $guid = '0000abcd-0000-4000-8000-000000000001';
        if (class_exists('\local_bunnystream\api')) {
            set_config('libraryid', self::LIBRARY, 'local_bunnystream');
            set_config('enabled', 0, 'local_bunnystream');
        }

        $this->assertFalse(bunnystream::available());
        $this->assertFalse(bunnystream::uploads_to_bunny());
        $this->assertNull(bunnystream::own_guid(self::embed($guid)));
        $course = $this->getDataGenerator()->create_course();
        $context = $this->activity($course, $guid);
        $this->assertSame(['managed' => false], bunnystream::playback($context, self::embed($guid)));
        $this->assertSame('bunnyupload_unavailable', bunnystream::video_refusal($guid, self::embed($guid), $course->id, 2));
        $this->assertSame(1, $DB->count_records('interactivevideo', ['course' => $course->id]));

        $page = \admin_get_root(true, false)->locate('modsettinginteractivevideo');
        $this->assertNotNull($page);
        $this->assertObjectHasProperty('mod_interactivevideodefaultvideosource', $page->settings);
        $this->assertObjectNotHasProperty('mod_interactivevideouploaddestination', $page->settings);
    }

    /**
     * With the companion on, the administrator is offered the destination; the control of the case above.
     *
     * @return void
     */
    public function test_with_the_companion_the_destination_is_offered(): void {
        $this->resetAfterTest();
        $this->configure_bunny();
        $this->setAdminUser();
        $this->assertTrue(bunnystream::available());
        $page = \admin_get_root(true, false)->locate('modsettinginteractivevideo');
        $this->assertObjectHasProperty('mod_interactivevideouploaddestination', $page->settings);

        $this->assertFalse(bunnystream::uploads_to_bunny());
        set_config('uploaddestination', bunnystream::DESTINATION_BUNNY, 'mod_interactivevideo');
        $this->assertTrue(bunnystream::uploads_to_bunny());
        // A source that takes Bunny Stream's uploads draws the panel instead: this plugin's own stands aside.
        $this->redirectHook(video_sources::class, function (video_sources $hook): void {
            $hook->add_source(new upload_source_fixture(type: 'bunnystream'));
        });
        $this->assertFalse(bunnystream::uploads_to_bunny());
        $this->declare_source(false);
        $this->assertTrue(bunnystream::uploads_to_bunny());
        // Out of the video sources, the destination stays chosen and nothing is sent to Bunny.
        $this->show_source(false);
        $this->assertFalse(bunnystream::uploads_to_bunny());
    }

    /**
     * A stored video its course was not given plays for nobody there and is shown as unavailable; the grant is the
     * control.
     *
     * @return void
     */
    public function test_a_stored_video_the_course_was_not_given_is_unavailable(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $context = $this->activity($course, $guid, false);

        $this->setUser($student);
        $notgranted = ['managed' => true, 'playable' => false, 'outcome' => bunnystream::OUTCOME_NOTGRANTED];
        $this->assertSame($notgranted, bunnystream::playback($context, self::embed($guid)));
        $this->setAdminUser();
        $this->assertSame($notgranted, bunnystream::playback($context, self::embed($guid)), 'not even for the admin');
        $this->assertSame(
            get_string('bunnylibrary_unavailable', 'mod_interactivevideo'),
            bunnystream::unavailable_notice(self::embed($guid), (int) $course->id)
        );

        $this->grant_row($guid, $course);
        $this->setUser($student);
        $this->assertTrue(bunnystream::playback($context, self::embed($guid))['playable']);
        $this->assertNull(bunnystream::unavailable_notice(self::embed($guid), (int) $course->id));
        $this->assertNull(bunnystream::unavailable_notice('https://www.youtube.com/watch?v=abc', (int) $course->id));
    }

    /**
     * Saving a video picked from the library grants it to the course; a video of another course's collection is
     * refused with nothing written, and the whole library is open to a holder of the companion's capability.
     *
     * Entered through add_instance(), as the form's save reaches it, as a teacher (not the administrator).
     *
     * @return void
     */
    public function test_a_picked_video_is_granted_when_saved(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $elsewhere = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $this->setAdminUser();
        $own = $fake->add_video(3, $this->course_collection($course), 'Converting');
        $foreign = $fake->add_video(4, $this->course_collection($elsewhere), 'Foreign');
        $picked = fn(string $guid) => ['course' => $course->id, 'videourl' => '', 'type' => 'bunnystream', 'bunnyupload' => $guid];

        $this->setUser($teacher);
        $this->assertSame('bunnylibrary_notgranted', $this->answer(
            fn() => $gen->create_module('interactivevideo', $picked($foreign))
        ));
        $this->assertSame(0, $DB->count_records('interactivevideo', ['course' => $course->id]));
        $this->assertSame([], $this->grants_of($foreign));

        $iv = $gen->create_module('interactivevideo', $picked($own));
        $this->assertSame(self::embed($own), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame([['picked', (int) $course->id, (int) $teacher->id]], $this->grants_of($own));

        $role = $gen->create_role();
        assign_capability('local/bunnystream:viewwholelibrary', CAP_ALLOW, $role, \context_system::instance()->id);
        role_assign($role, $teacher->id, \context_system::instance()->id);
        $gen->create_module('interactivevideo', $picked($foreign));
        $this->assertSame([['picked', (int) $course->id, (int) $teacher->id]], $this->grants_of($foreign));
    }

    /**
     * A duplicate in the same course plays its video: the course already holds the grant.
     *
     * @return void
     */
    public function test_a_duplicate_in_the_same_course_keeps_its_video(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $guid = $fake->add_video(4, $this->course_collection($course));
        $context = $this->activity($course, $guid);

        $newcm = (new \core_courseformat\local\cmactions($course))->duplicate((int) $context->instanceid);
        $this->setUser($student);
        $this->assertTrue(bunnystream::playback(\context_module::instance($newcm->id), self::embed($guid))['playable']);
        $this->assertCount(1, $this->grants_of($guid));
        $this->assertDebuggingNotCalled();
    }

    /**
     * Back an activity up as the administrator.
     *
     * @param int $cmid The course module.
     * @return string The backup id.
     */
    private function backup_activity(int $cmid): string {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            get_admin()->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        return $backupid;
    }

    /**
     * Restore a backup into a course as a user, and return the restored activity's context.
     *
     * @param string $backupid The backup.
     * @param \stdClass $course The target course.
     * @param int $userid The restore's user.
     * @return \context_module
     */
    private function restore_into(string $backupid, \stdClass $course, int $userid): \context_module {
        global $DB;
        $rc = new \restore_controller(
            $backupid,
            $course->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $userid,
            \backup::TARGET_CURRENT_ADDING
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $iv = $DB->get_records('interactivevideo', ['course' => $course->id], 'id DESC', 'id', 0, 1);
        $cm = get_coursemodule_from_instance('interactivevideo', (int) reset($iv)->id, $course->id);
        return \context_module::instance($cm->id);
    }

    /**
     * A restore into another course keeps the video playable as core keeps a content-bank alias: a video some course
     * of this site holds follows the activity whoever restores (local_bunnystream 2026100506 on); a video no course
     * here holds is granted only to a restorer who could pick it, else the activity is restored with its address, the
     * video unavailable, and the form says why. Before that companion version every restore asked the restorer.
     *
     * @return void
     */
    public function test_a_restore_grants_only_what_the_restoring_user_may_use(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $source = $gen->create_course();
        $target = $gen->create_course();
        $uploader = $gen->create_and_enrol($source, 'editingteacher');
        $gen->enrol_user($uploader->id, $target->id, 'editingteacher');
        $stranger = $gen->create_and_enrol($target, 'editingteacher');
        $student = $gen->create_and_enrol($target, 'student');
        $guid = $this->start_upload($source, $uploader);
        $this->arrive($guid, 4);
        $iv = $gen->create_module('interactivevideo', [
            'course' => $source->id, 'videourl' => self::embed($guid), 'type' => 'bunnystream', 'bunnyupload' => $guid,
        ]);
        $this->setAdminUser();
        $followsuse = (int) get_config('local_bunnystream', 'version') >= 2026100506;

        // A video of the library no course of this site holds: a backup's claim grants nothing, even to its uploader.
        $unused = $fake->add_video(4, $this->course_collection($source), 'Used nowhere');
        $this->assertFalse(bunnystream::grant_on_restore(self::embed($unused), (int) $target->id, (int) $stranger->id));
        $this->assertSame([], $this->grants_of($unused));

        // The video in use in the source course, restored by a teacher who could not pick it.
        $context = $this->restore_into($this->backup_activity((int) $iv->cmid), $target, (int) $stranger->id);
        $instance = get_coursemodule_from_id('interactivevideo', $context->instanceid)->instance;
        $this->assertSame(self::embed($guid), $DB->get_field('interactivevideo', 'videourl', ['id' => $instance]));
        $this->setUser($student);
        // Each activity is entered afresh, as in its own request.
        $PAGE = new \moodle_page();
        if ($followsuse) {
            $this->assertTrue(bunnystream::playback($context, self::embed($guid))['playable']);
            $this->assertNull(bunnystream::unavailable_notice(self::embed($guid), (int) $target->id));
            $this->assertSame(
                [['upload', (int) $source->id, (int) $uploader->id], ['restored', (int) $target->id, (int) $stranger->id]],
                $this->grants_of($guid)
            );
            $this->setAdminUser();
            $this->assertDebuggingNotCalled();
            return;
        }
        $this->assertSame(bunnystream::OUTCOME_NOTGRANTED, bunnystream::playback($context, self::embed($guid))['outcome']);
        $this->assertNotNull(bunnystream::unavailable_notice(self::embed($guid), (int) $target->id));
        $this->setAdminUser();
        $this->assertSame([['upload', (int) $source->id, (int) $uploader->id]], $this->grants_of($guid));

        // The control: the uploader holding the whole library.
        $role = $gen->create_role();
        assign_capability('local/bunnystream:viewwholelibrary', CAP_ALLOW, $role, \context_system::instance()->id);
        role_assign($role, $uploader->id, \context_system::instance()->id);
        $context = $this->restore_into($this->backup_activity((int) $iv->cmid), $target, (int) $uploader->id);
        $this->assertSame(['restored', (int) $target->id, (int) $uploader->id], $this->grants_of($guid)[1]);
        $this->setUser($student);
        // Each activity is entered afresh, as in its own request.
        $PAGE = new \moodle_page();
        $this->assertTrue(bunnystream::playback($context, self::embed($guid))['playable']);

        // Another site: a video this library does not hold is never granted, even by the administrator.
        $this->setAdminUser();
        $missing = '0000abcd-0000-4000-8000-00000000beef';
        $this->assertFalse(bunnystream::grant_on_restore(self::embed($missing), (int) $target->id, get_admin()->id));
        $this->assertSame([], $this->grants_of($missing));
        $this->assertTrue(bunnystream::grant_on_restore(self::embed($guid), (int) $target->id, (int) $stranger->id));
        $this->assertTrue(bunnystream::grant_on_restore('https://www.youtube.com/watch?v=abc', (int) $target->id, 0));
        $this->assertDebuggingNotCalled();
    }

    /**
     * A restore asks Bunny about a bounded number of videos: a backup naming more is restored with the rest unavailable.
     *
     * @return void
     */
    public function test_a_restore_asks_about_a_bounded_number_of_videos(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $guid = $fake->add_video(4, $this->course_collection($course));
        for ($i = 0; $i < bunnystream::RESTORE_GRANT_ATTEMPTS; $i++) {
            $missing = sprintf('0000abcd-0000-4000-8000-%012d', $i);
            $this->assertFalse(bunnystream::grant_on_restore(self::embed($missing), (int) $course->id, get_admin()->id, 'big'));
        }
        $this->assertFalse(bunnystream::grant_on_restore(self::embed($guid), (int) $course->id, get_admin()->id, 'big'));
        $this->assertSame([], $this->grants_of($guid));

        $this->assertTrue(bunnystream::grant_on_restore(self::embed($guid), (int) $course->id, get_admin()->id, 'small'));
        $this->assertCount(1, $this->grants_of($guid));
    }

    /**
     * The picker's list answers an author of the course only, through the companion's visibility, with an allowlist.
     *
     * @return void
     */
    public function test_the_library_lists_for_active_authors_only(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $own = $fake->add_video(4, $this->course_collection($course), 'Own');
        $fake->add_video(4, $this->course_collection($gen->create_course()), 'Foreign');
        $context = $this->activity($course, $own);
        $coursecontext = \context_course::instance($course->id);

        $this->setUser($student);
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::library($coursecontext, '', '', 1)));
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::library($context, '', '', 1)));

        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::library($coursecontext, '', '', 1)));
        $this->reactivate($teacher, $course);
        $page = bunnystream::library($coursecontext, '', '', 1);
        $this->assertSame(
            ['libraryid', 'collection', 'collections', 'canshowhidden', 'showhidden', 'whole', 'page', 'perpage',
                'totalitems', 'items'],
            array_keys($page)
        );
        $this->assertSame([$own], array_column($page['items'], 'guid'));
        $this->assertSame(
            ['guid', 'title', 'status', 'outcome', 'length', 'thumbnail', 'granted', 'pickable'],
            array_keys($page['items'][0])
        );
        $this->assertFalse($page['whole']);
        $this->assertSame([$own], array_column(bunnystream::library($context, '', '', 1)['items'], 'guid'));

        $pagecm = $gen->create_module('page', ['course' => $course->id]);
        $pagecontext = \context_module::instance($pagecm->cmid);
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::library($pagecontext, '', '', 1)));
        $this->assertSame('invalidcontext', $this->answer(fn() => bunnystream::library(\context_system::instance(), '', '', 1)));

        // The companion would list for this teacher: only the activity's own capabilities refuse.
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/interactivevideo:addinstance', CAP_PROHIBIT, $role, $coursecontext->id);
        assign_capability('mod/interactivevideo:edit', CAP_PROHIBIT, $role, $coursecontext->id);
        $this->assertTrue(has_capability('local/bunnystream:viewcourselibrary', $coursecontext));
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::library($coursecontext, '', '', 1)));
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::library($context, '', '', 1)));
    }

    /**
     * The Bunny type is recognised when the administrator lists it, and otherwise only for an activity whose stored row
     * holds a video of the site's library, so that activity's form keeps its URL field.
     *
     * @return void
     */
    public function test_the_bunny_type_follows_the_source_setting(): void {
        global $DB;
        $this->resetAfterTest();
        $this->assertSame(['yt'], bunnystream::video_types(['yt', '']));
        $fake = $this->configure_bunny();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $held = (int) get_coursemodule_from_id('interactivevideo', $this->activity($course, $fake->add_video(4))->instanceid)
            ->instance;
        $youtube = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        $DB->set_field('interactivevideo', 'videourl', 'https://www.youtube.com/watch?v=abc', ['id' => $youtube->id]);
        $foreign = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        $DB->set_field('interactivevideo', 'videourl', self::embed($fake->add_video(4), '999'), ['id' => $foreign->id]);

        $this->assertSame(['bunnystream', 'yt'], bunnystream::video_types(['bunnystream', 'yt']));
        $this->assertSame(['yt'], bunnystream::video_types(['yt', '']), 'a new activity');
        $this->assertSame(['yt'], bunnystream::video_types(['yt'], (int) $youtube->id));
        $this->assertSame(['yt'], bunnystream::video_types(['yt'], (int) $foreign->id), 'another library is not this rule');
        $this->assertSame(['yt', 'bunnystream'], bunnystream::video_types(['yt'], $held));

        set_config('enabled', 0, 'local_bunnystream');
        $this->assertSame(['yt'], bunnystream::video_types(['yt'], $held), 'without the companion, upstream\'s list');
    }

    /**
     * With Bunny Stream out of the video sources, the form offers neither the Bunny panel nor its library tab; listing it
     * is the control.
     *
     * @return void
     */
    public function test_a_hidden_source_offers_no_bunny_panel(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->resetAfterTest();
        $this->configure_bunny();
        set_config('uploaddestination', bunnystream::DESTINATION_BUNNY, 'mod_interactivevideo');
        $course = $this->getDataGenerator()->create_course();
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $course->id, 'section' => 1]);
        $this->setAdminUser();
        $render = function () use ($course): string {
            [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 1);
            return (new \mod_interactivevideo_mod_form($data, 1, null, $course))->render();
        };

        $this->assertTrue(bunnystream::uploads_to_bunny());
        $html = $render();
        $this->assertStringContainsString('data-destination="bunnystream"', $html);
        $this->assertStringContainsString('data-tabpanel="library"', $html);

        $this->show_source(false);
        $this->assertFalse(bunnystream::uploads_to_bunny());
        $html = $render();
        $this->assertStringNotContainsString('data-destination="bunnystream"', $html);
        $this->assertStringNotContainsString('data-tabpanel="library"', $html);
        $this->assertStringContainsString('data-region="interactivevideo-upload"', $html, 'the ordinary upload panel');
    }

    /**
     * With Bunny Stream out of the video sources, a new video of the library is refused at every door that saves one:
     * the rule, the form's validation, add_instance(); a posted panel guid and a typed address alike. Listing it again
     * is the control, in the same method.
     *
     * @return void
     */
    public function test_a_hidden_source_refuses_a_new_library_video(): void {
        global $CFG, $DB, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $course->id, 'section' => 1]);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $this->setAdminUser();
        $picked = $fake->add_video(4, $this->course_collection($course), 'Picked');
        $typed = $fake->add_video(4, $this->course_collection($course), 'Typed');
        $this->setUser($teacher);
        $userid = (int) $teacher->id;
        $refusal = get_string('bunnylibrary_sourceoff', 'mod_interactivevideo');
        [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 1);
        $form = new \mod_interactivevideo_mod_form($data, 1, null, $course);
        $posted = [
            'source' => 'file', 'bunnyupload' => $picked, 'videourl' => '', 'type' => 'bunnystream', 'video' => 0,
            'grade' => 0, 'gradepass' => 0, 'starttime' => 0, 'endtime' => 10, 'startassist' => '00:00:00.00',
            'endassist' => '00:00:10.00', 'usecustomposterimage' => 0,
        ];
        $asurl = ['source' => 'url', 'bunnyupload' => '', 'videourl' => self::embed($typed)] + $posted;
        $add = fn(array $record) => $gen->create_module('interactivevideo', ['course' => $course->id] + $record);

        $this->show_source(false);
        $this->assertSame(
            'bunnylibrary_sourceoff',
            bunnystream::video_refusal($picked, self::embed($picked), $course->id, $userid)
        );
        $this->assertSame('bunnylibrary_sourceoff', bunnystream::video_refusal(null, self::embed($typed), $course->id, $userid));
        $this->assertSame($refusal, $form->validation($posted, [])['upload'] ?? null);
        $this->assertSame($refusal, $form->validation($asurl, [])['videourl'] ?? null);
        $this->assertSame('bunnylibrary_sourceoff', $this->answer(
            fn() => $add(['videourl' => '', 'type' => 'bunnystream', 'bunnyupload' => $picked])
        ));
        $this->assertSame('bunnylibrary_sourceoff', $this->answer(
            fn() => $add(['videourl' => self::embed($typed), 'type' => 'bunnystream'])
        ));
        $this->assertSame(0, $DB->count_records('interactivevideo', ['course' => $course->id]));
        $this->assertSame([], $this->grants_of($picked));
        $this->assertSame([], $this->grants_of($typed));
        // Another source is not this rule's.
        $this->assertNull(bunnystream::video_refusal(null, 'https://www.youtube.com/watch?v=abc', $course->id, $userid));

        // The control: listed again, the same posts are taken and grant the course.
        $this->show_source(true);
        $this->assertNull(bunnystream::video_refusal($picked, self::embed($picked), $course->id, $userid));
        $this->assertNull(bunnystream::video_refusal(null, self::embed($typed), $course->id, $userid));
        $this->assertArrayNotHasKey('upload', $form->validation($posted, []));
        $this->assertArrayNotHasKey('videourl', $form->validation($asurl, []));
        $add(['videourl' => '', 'type' => 'bunnystream', 'bunnyupload' => $picked]);
        $add(['videourl' => self::embed($typed), 'type' => 'bunnystream']);
        $this->assertSame(2, $DB->count_records('interactivevideo', ['course' => $course->id]));
        $this->assertSame([['picked', (int) $course->id, $userid]], $this->grants_of($picked));
        $this->assertSame([['picked', (int) $course->id, $userid]], $this->grants_of($typed));
    }

    /**
     * With Bunny Stream out of the video sources, an activity that holds a video of the library still plays it and can
     * still be edited: its form keeps the URL field, the video it holds (read from its row) is kept, and another video
     * of the library, typed or posted by a panel, is refused with nothing written.
     *
     * @return void
     */
    public function test_a_hidden_source_keeps_an_existing_activitys_video(): void {
        global $CFG, $DB, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        // Before any enrolment: its welcome mail sets up the page's theme, after which the course cannot change.
        $PAGE->set_course($course);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $student = $gen->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $held = $fake->add_video(4, $this->course_collection($course), 'Held');
        $other = $fake->add_video(4, $this->course_collection($course), 'Other');
        $this->setUser($teacher);
        $iv = $gen->create_module('interactivevideo', [
            'course' => $course->id, 'videourl' => '', 'type' => 'bunnystream', 'bunnyupload' => $held,
        ]);
        $cm = get_coursemodule_from_id('interactivevideo', $iv->cmid);
        $context = \context_module::instance($iv->cmid);
        $this->show_source(false);

        // Learners keep playing it.
        $this->setUser($student);
        $this->assertTrue(bunnystream::playback($context, self::embed($held))['playable']);

        // The edit form recognises the type for this activity alone, so its URL field is posted.
        $this->setUser($teacher);
        $PAGE->set_url('/course/modedit.php', ['update' => $iv->cmid]);
        [$cm, , , $data, $cw] = get_moduleinfo_data($cm, $course);
        $form = new \mod_interactivevideo_mod_form($data, $cw->section, $cm, $course);
        $mform = (new \ReflectionProperty($form, '_form'))->getValue($form);
        $this->assertSame('bunnystream', $data->type);
        $this->assertNull($mform->getElement('videourl')->getAttribute('disabled'));
        $posted = [
            'source' => 'url', 'bunnyupload' => '', 'videourl' => self::embed($held), 'type' => 'bunnystream', 'video' => 0,
            'grade' => 0, 'gradepass' => 0, 'starttime' => 0, 'endtime' => 10, 'startassist' => '00:00:00.00',
            'endassist' => '00:00:10.00', 'usecustomposterimage' => 0,
        ];
        $this->assertArrayNotHasKey('videourl', $form->validation($posted, []));
        $refusal = get_string('bunnylibrary_sourceoff', 'mod_interactivevideo');
        $this->assertSame($refusal, $form->validation(['videourl' => self::embed($other)] + $posted, [])['videourl'] ?? null);

        // Its name and settings can change, the video stays; nothing is given.
        $keep = $this->update_data($iv, $held);
        unset($keep->bunnyupload);
        $keep->name = 'Renamed';
        interactivevideo_update_instance($keep);
        $this->assertSame('Renamed', $DB->get_field('interactivevideo', 'name', ['id' => $iv->id]));
        $this->assertSame(self::embed($held), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));

        // Another video of the library, typed or posted by a panel, is refused before the write; so is the held one
        // posted by a panel the form no longer offers.
        $typed = $this->update_data($iv, $other);
        unset($typed->bunnyupload);
        $typed->name = 'Swapped';
        $this->assertSame('bunnylibrary_sourceoff', $this->answer(fn() => interactivevideo_update_instance($typed)));
        $this->assertSame('bunnylibrary_sourceoff', $this->answer(
            fn() => interactivevideo_update_instance($this->update_data($iv, $other))
        ));
        $this->assertSame('bunnylibrary_sourceoff', $this->answer(
            fn() => interactivevideo_update_instance($this->update_data($iv, $held))
        ));
        $this->assertSame('Renamed', $DB->get_field('interactivevideo', 'name', ['id' => $iv->id]));
        $this->assertSame(self::embed($held), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame([], $this->grants_of($other));

        // The control: listed again, the same swap is taken and grants the course.
        $this->show_source(true);
        interactivevideo_update_instance($typed);
        $this->assertSame(self::embed($other), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame([['picked', (int) $course->id, (int) $teacher->id]], $this->grants_of($other));
    }

    /**
     * With Bunny Stream out of the video sources, the picker's list refuses, after the caller's own right was asked;
     * listing it is the control.
     *
     * @return void
     */
    public function test_a_hidden_source_lists_no_library(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $this->setAdminUser();
        $own = $fake->add_video(4, $this->course_collection($course), 'Own');
        $coursecontext = \context_course::instance($course->id);
        $this->show_source(false);

        // A caller with no right learns nothing about the setting.
        $this->setUser($student);
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::library($coursecontext, '', '', 1)));
        $this->assertNotSame('bunnylibrary_sourceoff', $this->answer(fn() => bunnystream::library($coursecontext, '', '', 1)));

        $this->setUser($teacher);
        $this->assertSame('bunnylibrary_sourceoff', $this->answer(fn() => bunnystream::library($coursecontext, '', '', 1)));
        $this->show_source(true);
        $this->assertSame([$own], array_column(bunnystream::library($coursecontext, '', '', 1)['items'], 'guid'));
    }

    /**
     * The picker's answer says whether to offer "Show hidden categories" and whether they are shown, false when the
     * companion does not say; asking for them reaches the companion as a real true, and only then.
     *
     * @return void
     */
    public function test_the_library_passes_hidden_categories_through(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $fake->add_video(4, $this->course_collection($course), 'Own');
        $coursecontext = \context_course::instance($course->id);

        // A key an older companion does not return must not be read: a warning fails this test, not only the CI run.
        set_error_handler(static function (int $errno, string $errstr): bool {
            throw new \ErrorException($errstr, 0, $errno);
        }, E_WARNING | E_NOTICE);
        try {
            $shown = bunnystream::library($coursecontext, '', '', 1, true);
            $default = bunnystream::library($coursecontext, '', '', 1);
        } finally {
            restore_error_handler();
        }
        foreach ([$shown, $default] as $page) {
            $this->assertIsBool($page['canshowhidden']);
            $this->assertIsBool($page['showhidden']);
        }
        $this->assertFalse($default['showhidden']);
        $raw = \local_bunnystream\api::list_library($coursecontext, (int) get_admin()->id, ['showhidden' => true], 1);
        if (!array_key_exists('showhidden', $raw)) {
            // A companion before hidden categories: neither key, so neither is offered.
            $this->assertFalse($shown['canshowhidden']);
            $this->assertFalse($shown['showhidden']);
            return;
        }
        // The companion echoes what it was asked: a real true only from the toggle.
        $this->assertTrue($shown['showhidden']);
        $this->assertSame($raw['canshowhidden'], $shown['canshowhidden']);
    }

    /**
     * A companion without grants lets no library video be stored, previewed or restored as playable: fails closed.
     *
     * Runs only against such a companion; with the grant methods the cases above hold the accepted side.
     *
     * @return void
     */
    public function test_a_companion_without_grants_is_refused(): void {
        if (!class_exists('\local_bunnystream\api') || !class_exists('\local_bunnystream\fake_bunny')) {
            $this->markTestSkipped('local_bunnystream is not installed.');
        }
        if (method_exists('\local_bunnystream\api', 'is_granted')) {
            $this->markTestSkipped('This local_bunnystream records grants.');
        }
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_bunnystream');
        set_config('libraryid', self::LIBRARY, 'local_bunnystream');
        $course = $this->getDataGenerator()->create_course();
        $guid = '0000abcd-0000-4000-8000-000000000001';
        $this->assertFalse(bunnystream::library_available());
        $this->assertFalse(bunnystream::is_granted($guid, (int) $course->id));
        $this->assertFalse(bunnystream::grant_on_restore(self::embed($guid), (int) $course->id, get_admin()->id));
    }

    /**
     * ajax.php's action hands the posted context and URL to the seam and decides nothing itself.
     *
     * @return void
     */
    public function test_the_ajax_action_is_the_seam_alone(): void {
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $this->assertSame(1, preg_match("/case 'get_bunnystream':\\s*\n(.*?)\n\\s*break;/s", $source, $match));
        $code = preg_grep('~^\s*//~', explode("\n", $match[1]), PREG_GREP_INVERT);
        $this->assertSame(
            ['echo json_encode(\\mod_interactivevideo\\local\\bunnystream::playback($context, ' .
                "required_param('url', PARAM_URL)));"],
            array_values(array_map('trim', $code))
        );

        $this->assertSame(1, preg_match("/case 'list_bunnystream':\\s*\n(.*?)\n\\s*break;/s", $source, $match));
        $code = preg_grep('~^\s*//~', explode("\n", $match[1]), PREG_GREP_INVERT);
        $this->assertSame(
            "echo json_encode(\\mod_interactivevideo\\local\\bunnystream::library(\$context," .
                "optional_param('search', '', PARAM_TEXT),optional_param('collection', '', PARAM_ALPHANUMEXT)," .
                "optional_param('page', 1, PARAM_INT),(bool) optional_param('showhidden', false, PARAM_BOOL)));",
            implode('', array_map('trim', $code))
        );
    }

    /**
     * Record that the library no longer has a video, as the companion does once a fresh read confirmed it.
     *
     * @param string $guid Video guid.
     * @param int $when When the video was found gone.
     * @return void
     */
    private function record_gone(string $guid, int $when): void {
        global $DB;
        \local_bunnystream\local\missing::suspect(
            $guid,
            \local_bunnystream\local\missing::SOURCE_PLAYBACK,
            \local_bunnystream\local\profile::course(),
            $when - 60
        );
        $row = \local_bunnystream\local\missing::get($guid);
        \local_bunnystream\local\missing::mark_gone($row, $when);
        $this->assertSame(
            $when,
            (int) $DB->get_field('local_bunnystream_missing', 'timegone', ['videoguid' => $guid]),
            'the fixture holds a confirmed row'
        );
    }

    /**
     * Skip where the companion cannot say when a video was removed; test_without_the_removal_api_nothing_asks covers it.
     *
     * @return void
     */
    private function require_removal_api(): void {
        if (!method_exists('\local_bunnystream\api', 'video_missing_since')) {
            $this->markTestSkipped('This local_bunnystream does not report removed videos.');
        }
    }

    /**
     * The learner reads that the video was removed, but only after the course's grant: a viewer the course did not
     * give the video to reads "not available" whether the video is there or gone.
     *
     * The control is the same video before it is deleted (it plays) and the same activity once granted.
     *
     * @return void
     */
    public function test_a_removed_video_reads_removed_only_after_the_grant(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $this->require_removal_api();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $other = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $outsider = $gen->create_and_enrol($other, 'student');
        $this->setAdminUser();
        $granted = $this->activity($course, $guid);
        $ungranted = $this->activity($other, $guid, false);
        $this->setUser($student);
        $this->assertTrue(bunnystream::playback($granted, self::embed($guid))['playable'], 'control: it plays while it exists');

        // Deleted at Bunny, and the companion's cache of the video forgotten, as a fresh read finds it.
        unset($fake->videos[$guid]);
        $this->purge();
        $answer = bunnystream::playback($granted, self::embed($guid));
        $this->assertSame(['managed' => true, 'playable' => false, 'outcome' => 'missing'], $answer);

        $this->setUser($outsider);
        $notgranted = ['managed' => true, 'playable' => false, 'outcome' => bunnystream::OUTCOME_NOTGRANTED];
        $this->assertSame($notgranted, bunnystream::playback($ungranted, self::embed($guid)), 'gone, and not given to this course');
        $this->setAdminUser();
        $this->assertSame($notgranted, bunnystream::playback($ungranted, self::embed($guid)), 'not even for the admin');

        $this->grant_row($guid, $other);
        $this->setUser($outsider);
        $this->assertSame('missing', bunnystream::playback($ungranted, self::embed($guid))['outcome'], 'control: once granted');
    }

    /**
     * Any outcome the companion adds later reads as unknown; only the listed ones reach the player.
     *
     * @return void
     */
    public function test_an_outcome_nobody_listed_reads_as_unknown(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(0);
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $context = $this->activity($course, $guid);
        $this->setUser($student);
        $this->assertSame('processing', bunnystream::playback($context, self::embed($guid))['outcome'], 'control: a listed one');
        $outcomes = (new \ReflectionClassConstant(bunnystream::class, 'OUTCOMES'))->getValue();
        $this->assertContains('missing', $outcomes);
        $this->assertNotContains('anything-else', $outcomes);
    }

    /**
     * The edit form dates the removal of the stored video, from the companion's record and with no call to Bunny.
     *
     * The refusals sit beside the control in one method: a video still in the library, a suspicion that nothing
     * confirmed, a video the course was not given (its grant notice, never the date of a removal the course has no
     * right to read), and another library's record.
     *
     * @return void
     */
    public function test_the_form_notice_dates_a_removal_from_the_record(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $this->require_removal_api();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $guid = $fake->add_video(4);
        $this->setAdminUser();
        $this->activity($course, $guid);
        $url = self::embed($guid);

        $this->assertNull(bunnystream::unavailable_notice($url, (int) $course->id), 'a video in the library');
        \local_bunnystream\local\missing::suspect(
            $guid,
            \local_bunnystream\local\missing::SOURCE_PLAYBACK,
            \local_bunnystream\local\profile::course()
        );
        $this->assertNull(bunnystream::unavailable_notice($url, (int) $course->id), 'suspected, not confirmed');

        // Near midnight UTC, so that the viewer's own day differs from the server's: the date is the viewer's.
        $when = gmmktime(20, 30, 0, 3, 10, 2026);
        $this->setAdminUser();
        get_admin()->timezone = 'Pacific/Auckland';
        $GLOBALS['USER']->timezone = 'Pacific/Auckland';
        $format = get_string('strftimedatefullshort', 'langconfig');
        $expected = userdate($when, $format);
        $this->assertNotSame(userdate($when, $format, 'UTC'), $expected, 'the fixture tells the viewer\'s day from UTC');
        $this->record_gone($guid, $when);
        $before = count($fake->requests_matching('GET', '#.*#'));
        $notice = bunnystream::unavailable_notice($url, (int) $course->id);
        $this->assertSame(get_string('bunnylibrary_removed', 'mod_interactivevideo', $expected), $notice);
        $this->assertStringContainsString($expected, $notice);
        $this->assertSame($before, count($fake->requests_matching('GET', '#.*#')), 'read from the record, not from Bunny');

        // Another library's record says nothing about this one, where the course holds the video in that library.
        $grant = ['videoguid' => $guid, 'contextid' => \context_course::instance($course->id)->id];
        $DB->set_field('local_bunnystream_grant', 'libraryid', '99999', $grant);
        set_config('libraryid', '99999', 'local_bunnystream');
        $this->assertNull(bunnystream::unavailable_notice(self::embed($guid, '99999'), (int) $course->id));
        set_config('libraryid', self::LIBRARY, 'local_bunnystream');
        $DB->set_field('local_bunnystream_grant', 'libraryid', self::LIBRARY, $grant);

        // A course that was not given the video reads the grant notice and never the date.
        $elsewhere = $gen->create_course();
        $this->activity($elsewhere, $guid, false);
        $this->assertSame(
            get_string('bunnylibrary_unavailable', 'mod_interactivevideo'),
            bunnystream::unavailable_notice($url, (int) $elsewhere->id)
        );
        $this->assertNull(bunnystream::unavailable_notice('https://www.youtube.com/watch?v=abc', (int) $course->id));
    }

    /**
     * The form an editing teacher opens carries the notice for a removed video, and a learner is not given the form.
     *
     * Rendered through the real form of an existing activity. The control is the same activity before its video is
     * removed, which carries no notice at all.
     *
     * @return void
     */
    public function test_the_edit_form_shows_the_removal_to_its_editors(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $this->require_removal_api();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $PAGE->set_course($course);
        $guid = $fake->add_video(4);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $student = $gen->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $context = $this->activity($course, $guid);
        $cm = get_coursemodule_from_id('interactivevideo', $context->instanceid, 0, false, MUST_EXIST);
        $PAGE->set_url('/course/modedit.php', ['update' => $cm->id]);

        $render = function () use ($cm, $course): string {
            [, , , $data, $section] = get_moduleinfo_data($cm, $course);
            $form = new \mod_interactivevideo_mod_form($data, $section->section, $cm, $course);
            ob_start();
            $form->display();
            return ob_get_clean();
        };

        $this->setUser($teacher);
        $this->assertStringNotContainsString('data-region="bunnyunavailable"', $render(), 'control: the video is in the library');
        $this->record_gone($guid, gmmktime(12, 0, 0, 3, 10, 2026));
        $html = $render();
        $this->assertStringContainsString('data-region="bunnyunavailable"', $html);
        $this->assertStringContainsString(
            s(get_string('bunnylibrary_removed', 'mod_interactivevideo', userdate(gmmktime(12, 0, 0, 3, 10, 2026), get_string(
                'strftimedatefullshort',
                'langconfig'
            )))),
            $html
        );

        // The form is the editors' door: core's modedit.php asks the capability before it builds this form.
        $this->assertTrue(has_capability('moodle/course:manageactivities', $context, $teacher));
        $this->assertFalse(has_capability('moodle/course:manageactivities', $context, $student));
    }

    /**
     * The notice is built in one place and only the activity form asks for it: a caller anywhere else would show a
     * removal to someone who cannot edit the activity.
     *
     * Members found by walking the tree, so a new caller is checked the day it is added.
     *
     * @return void
     */
    public function test_only_the_activity_form_asks_for_the_notice(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $callers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file->getPathname();
            $relative = substr($path, strlen($root) + 1);
            if (!str_ends_with($path, '.php') || str_starts_with($relative, 'tests/') || str_contains($relative, '/tests/')) {
                continue;
            }
            if (strpos(file_get_contents($path), 'unavailable_notice(') === false) {
                continue;
            }
            $callers[] = $relative;
        }
        sort($callers);
        $this->assertSame(['classes/local/bunnystream.php', 'mod_form.php'], $callers);
    }

    /**
     * The player maps the outcome to a sentence in one closed list: "missing" says the video was removed, "processing"
     * says it is converting, and any other outcome says "not available".
     *
     * Read from the source: the player's own run needs a browser, and the sentences must not drift apart from the lang
     * strings the server and the player share.
     *
     * @return void
     */
    public function test_the_player_names_the_removal_in_a_closed_list(): void {
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/mod/interactivevideo/amd/src/player/bunnystream_grant.js');
        $this->assertSame(1, preg_match('/const STATE_STRINGS = new Map\(\[(.*?)\]\);/s', $source, $match));
        $this->assertStringContainsString("['processing', 'bunnystream_processing']", $match[1]);
        $this->assertStringContainsString("['missing', 'bunnystream_removed']", $match[1]);
        $this->assertSame(2, substr_count($match[1], '['), 'two named outcomes, every other one is unavailable');
        $this->assertStringContainsString("'bunnystream_unavailable'", $source);
        $this->assertTrue(get_string_manager()->string_exists('bunnystream_removed', 'mod_interactivevideo'));
        $this->assertNotSame(
            get_string('bunnystream_removed', 'mod_interactivevideo'),
            get_string('bunnystream_unavailable', 'mod_interactivevideo')
        );
    }

    /**
     * Without the companion, or with one that cannot say when a video was removed, the notice asks nothing of it and
     * the playback keeps its answers.
     *
     * Runs where the companion is not installed, too.
     *
     * @return void
     */
    public function test_without_the_removal_api_nothing_asks(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $guid = '0000abcd-0000-4000-8000-000000000002';
        $course = $this->getDataGenerator()->create_course();
        if (class_exists('\local_bunnystream\api')) {
            set_config('enabled', 0, 'local_bunnystream');
        }
        $this->assertNull(bunnystream::unavailable_notice(self::embed($guid), (int) $course->id));
        $this->assertTrue(get_string_manager()->string_exists('bunnylibrary_removed', 'mod_interactivevideo'));
    }

    /**
     * Register what the companion registers once it provides Bunny Stream itself, or take it away again.
     *
     * @param bool $declared Whether a source of the type is registered.
     * @return void
     */
    private function declare_source(bool $declared): void {
        $this->redirectHook(video_sources::class, function (video_sources $hook) use ($declared): void {
            if ($declared) {
                $hook->add_source(new videosource_fixture(
                    type: 'bunnystream',
                    urlpatterns: ['^https://player\.mediadelivery\.net/embed/' . self::LIBRARY . '/'],
                    claimpatterns: ['^https://player\.mediadelivery\.net/embed/' . self::LIBRARY . '/'],
                ));
            }
        });
    }

    /**
     * Only an update has a stored video to keep: a new activity is decided as new, whatever instance its data names.
     *
     * @return void
     */
    public function test_a_new_activity_has_no_stored_video(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $gen->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $this->setAdminUser();
        $stored = $fake->add_video(4, $this->course_collection($gen->create_course()));
        $context = $this->activity($course, $stored, false);
        $instanceid = (int) get_coursemodule_from_id('interactivevideo', $context->instanceid)->instance;
        $this->setUser($teacher);
        $data = fn() => (object) [
            'coursemodule' => 0,
            'course' => (int) $course->id,
            'instance' => $instanceid,
            'source' => 'url',
            'videourl' => self::embed($stored),
        ];
        $userid = (int) $teacher->id;
        $this->assertSame(
            'allowed',
            $this->answer(fn() => bunnystream::require_video_allowed($data(), $userid)),
            'control: an update keeps the stored video'
        );

        $rows = $DB->count_records('interactivevideo');
        $refused = null;
        try {
            interactivevideo_add_instance($data());
        } catch (\moodle_exception $e) {
            $refused = $e->module;
        }
        $this->assertSame('mod_interactivevideo', $refused);
        $this->assertSame($rows, $DB->count_records('interactivevideo'));
    }

    /**
     * While the companion's source takes the form, the save, the restore and the poster, none of them is decided
     * here: the same calls under a source from before that interface are the control.
     *
     * @return void
     */
    public function test_the_old_path_stands_down_for_a_source_that_takes_part(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $gen = $this->getDataGenerator();
        $gen->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $this->setAdminUser();
        $outside = $fake->add_video(4, $this->course_collection($gen->create_course()));
        $mine = $fake->add_video(4, $this->course_collection($course));
        $context = $this->activity($course, $outside, false);
        $instanceid = (int) get_coursemodule_from_id('interactivevideo', $context->instanceid)->instance;
        $cmid = (int) $context->instanceid;
        $courseid = (int) $course->id;
        $this->setUser($teacher);
        $userid = (int) $teacher->id;
        $save = fn() => bunnystream::require_video_allowed(
            (object) ['videourl' => self::embed($outside), 'course' => $courseid],
            $userid
        );

        // A source from before the interface: this plugin decides.
        $this->declare_source(true);
        $this->assertFalse(bunnystream::handed_over());
        $this->assertNotSame('allowed', $this->answer($save));
        $this->assertNotNull(bunnystream::video_refusal(null, self::embed($outside), $courseid, $userid));
        $this->assertNotNull(bunnystream::unavailable_notice(self::embed($outside), $courseid));
        $this->assertNotNull(bunnystream::poster_address($cmid, self::embed($outside), 'thumbnail'));
        $this->assertNotNull(bunnystream::captions_url($courseid, $userid));
        $this->assertSame(['yt', 'bunnystream'], bunnystream::video_types(['yt'], $instanceid));
        $data = (object) ['source' => 'file', 'bunnyupload' => $mine];
        bunnystream::store_as_link($data);
        $this->assertSame('url', $data->source);

        // A source that takes part: nothing is decided, drawn or given here.
        $this->redirectHook(video_sources::class, function (video_sources $hook): void {
            $hook->add_source(new activity_source_fixture(type: 'bunnystream'));
        });
        $this->assertTrue(bunnystream::handed_over());
        $this->assertSame('allowed', $this->answer($save));
        $this->assertSame([], $this->grants_of($outside));
        $this->assertNull(bunnystream::video_refusal(null, self::embed($outside), $courseid, $userid));
        $this->assertNull(bunnystream::unavailable_notice(self::embed($outside), $courseid));
        $this->assertNull(bunnystream::poster_address($cmid, self::embed($outside), 'thumbnail'));
        $this->assertNull(bunnystream::captions_url($courseid, $userid));
        $this->assertSame(['yt'], bunnystream::video_types(['yt'], $instanceid));
        $data = (object) ['source' => 'file', 'bunnyupload' => $mine];
        bunnystream::store_as_link($data);
        $this->assertSame('file', $data->source, 'the source stores its own panel\'s video');
        $typed = (object) ['source' => 'url', 'bunnyupload' => $mine];
        bunnystream::store_as_link($typed);
        $this->assertObjectNotHasProperty('bunnyupload', $typed, 'a link typed after an upload still drops the guid');

        $this->setAdminUser();
        $inuse = $fake->add_video(4, $this->course_collection($course));
        $target = $gen->create_course();
        $this->grant_row($inuse, $course);
        $this->activity($course, $inuse, false);
        $this->assertFalse(bunnystream::grant_on_restore(self::embed($inuse), (int) $target->id, get_admin()->id));
        $this->assertCount(1, $this->grants_of($inuse));
        $this->declare_source(true);
        $this->assertTrue(bunnystream::grant_on_restore(self::embed($inuse), (int) $target->id, get_admin()->id));
        $this->assertCount(2, $this->grants_of($inuse));
    }

    /**
     * While the companion declares Bunny Stream as a source, this plugin's own door gives nobody a token for a video
     * of the library: not the learner its activity plays for, not its teacher, not the form of a new activity.
     *
     * @return void
     */
    public function test_the_old_playback_path_is_closed_while_a_source_is_declared(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $own = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $this->setAdminUser();
        $mine = $fake->add_video(4, $this->course_collection($course));
        $context = $this->activity($course, $own);
        $coursecontext = \context_course::instance($course->id);
        $public = self::embed('9a1c6c2e-2f4b-4c57-9d0e-6b1f1f4f2a10', '99999');

        $doors = [
            'the stored video' => [$student, $context, $own],
            'another video in the editor' => [$teacher, $context, $mine],
            'the form of a new activity' => [$teacher, $coursecontext, $mine],
        ];
        foreach ($doors as $door => [$user, $where, $guid]) {
            $this->declare_source(true);
            $this->setUser($user);
            $fake->requests = [];
            $this->assertSame(
                'bunnystream_sourcedeclared',
                $this->answer(fn() => bunnystream::playback($where, self::embed($guid))),
                $door
            );
            $this->assertSame([], $fake->requests, $door);
            // A video that is not of the site's library keeps the public player.
            $this->assertSame(['managed' => false], bunnystream::playback($where, $public), $door);

            $this->declare_source(false);
            $this->assertTrue(bunnystream::playback($where, self::embed($guid))['playable'], $door);
        }
    }

    /**
     * The library tab's old door is closed the same way.
     *
     * @return void
     */
    public function test_the_old_library_path_is_closed_while_a_source_is_declared(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $fake->add_video(4, $this->course_collection($course));
        $context = \context_course::instance($course->id);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $this->declare_source(true);
        $this->assertSame('bunnystream_sourcedeclared', $this->answer(fn() => bunnystream::library($context, '', '', 1)));

        $this->declare_source(false);
        $this->assertSame(1, bunnystream::library($context, '', '', 1)['totalitems']);
    }

    /**
     * How many viewing sessions are recorded.
     *
     * @return int
     */
    private function sessions(): int {
        global $DB;
        return $DB->count_records('interactivevideo_watchsession');
    }

    /**
     * A source opens a viewing session for the video the activity stores and its course was given, and for no other.
     *
     * @return void
     */
    public function test_a_viewing_session_opens_for_the_granted_stored_video_only(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $own = $fake->add_video(4);
        $other = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $elsewhere = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $gen->enrol_user($student->id, $elsewhere->id, 'student');
        $this->setAdminUser();
        $cmid = (int) $this->activity($course, $own)->instanceid;
        $ungranted = (int) $this->activity($elsewhere, $own, false)->instanceid;
        $this->setUser($student);
        $this->declare_source(true);
        $open = fn(int $id, string $guid): ?array => videoactivity::open_viewing_session(
            $id,
            self::LIBRARY,
            $guid,
            600,
            time() + 3600
        );

        $this->assertNull($open($cmid, $other), 'a video the activity does not store');
        $this->assertNull($open($cmid, ''), 'no video');
        $this->assertNull($open($ungranted, $own), 'a video the course was not given');
        $this->assertSame(0, $this->sessions());

        $this->declare_source(false);
        $this->assertNull($open($cmid, $own), 'a type no source provides');
        $this->assertSame(0, $this->sessions());

        $this->declare_source(true);
        $opened = $open($cmid, $own);
        $this->assertSame(['session', 'interval'], array_keys($opened));
        $this->assertSame(watch\recorder::BEAT_SECONDS, $opened['interval']);
        $this->assertSame(1, $this->sessions());
    }

    /**
     * A source that claims other URLs than the one stored measures nothing there.
     *
     * @return void
     */
    public function test_a_viewing_session_needs_a_source_that_claims_the_stored_url(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $own = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $cmid = (int) $this->activity($course, $own)->instanceid;
        $this->setUser($student);
        $this->redirectHook(video_sources::class, function (video_sources $hook): void {
            $hook->add_source(new videosource_fixture(type: 'bunnystream', claimpatterns: ['^https://elsewhere\.test/']));
        });
        $this->assertNull(videoactivity::open_viewing_session($cmid, self::LIBRARY, $own, 600, time() + 3600));

        $this->declare_source(true);
        $this->assertNotNull(videoactivity::open_viewing_session($cmid, self::LIBRARY, $own, 600, time() + 3600));
    }

    /**
     * The session's door enters the activity as the reader: without :view nothing is opened.
     *
     * @return void
     */
    public function test_a_viewing_session_is_refused_without_view(): void {
        global $DB;
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $own = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setAdminUser();
        $context = $this->activity($course, $own);
        $cmid = (int) $context->instanceid;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/interactivevideo:view', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->setUser($student);
        $this->declare_source(true);
        $open = fn() => videoactivity::open_viewing_session($cmid, self::LIBRARY, $own, 600, time() + 3600);
        $this->assertNotSame('allowed', $this->answer($open));
        $this->assertSame(0, $this->sessions());

        unassign_capability('mod/interactivevideo:view', $roleid, $context->id);
        \course_modinfo::clear_instance_cache();
        $this->setUser(null);
        $this->setUser($student);
        $this->assertSame('allowed', $this->answer($open));
        $this->assertSame(1, $this->sessions());
    }
}
