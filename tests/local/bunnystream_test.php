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

use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../fixtures/lapsed_staff_fixtures.php');
if (file_exists($CFG->dirroot . '/local/bunnystream/tests/fixtures/fake_bunny.php')) {
    require_once($CFG->dirroot . '/local/bunnystream/tests/fixtures/fake_bunny.php');
}

/**
 * The seam to local_bunnystream: who may play a video of the site's library, and which upload a save may use.
 *
 * Every refusal sits beside the same call accepted. The companion is a private plugin, so the cases that need it
 * skip where it is not installed; the last case runs everywhere and pins that without it nothing changes.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(bunnystream::class)]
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
        $this->fake = new \local_bunnystream\fake_bunny(self::LIBRARY);
        \local_bunnystream\local\api\client::set_transport_for_testing($this->fake);
        $this->purge();
        return $this->fake;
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
     * @return \context_module
     */
    private function activity(\stdClass $course, string $guid): \context_module {
        global $DB;
        $iv = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        // Stored as a restore writes it, past the save rule this test is not about.
        $stored = (object) ['id' => $iv->id, 'videourl' => self::embed($guid), 'type' => 'bunnystream'];
        $DB->update_record('interactivevideo', $stored);
        return \context_module::instance($iv->cmid);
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
     * Another video of the library plays in an activity only for a teacher who authors there now.
     *
     * The teacher is suspended in a course open to guests, so core still answers yes to both convenient questions.
     *
     * @return void
     */
    public function test_another_video_plays_only_for_an_active_author(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $own = $fake->add_video(4);
        $other = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $context = $this->activity($course, $own);

        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:edit', $context);
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::playback($context, self::embed($other))));

        $this->reactivate($teacher, $course);
        $this->assertTrue(bunnystream::playback($context, self::embed($other))['playable']);
    }

    /**
     * The form of a new activity plays a video for a teacher entering the course as staff, and nobody else.
     *
     * @return void
     */
    public function test_a_new_activitys_form_plays_for_staff_only(): void {
        $this->resetAfterTest();
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $this->setUser($student);
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::playback($coursecontext, self::embed($guid))));

        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');
        $this->assertNotSame('allowed', $this->answer(fn() => bunnystream::playback($coursecontext, self::embed($guid))));

        $this->reactivate($teacher, $course);
        $this->assertTrue(bunnystream::playback($coursecontext, self::embed($guid))['playable']);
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
    public function test_a_save_takes_only_the_users_own_upload(): void {
        $this->resetAfterTest();
        $this->configure_bunny();
        $this->require_ownership_reader();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $uploader = $gen->create_and_enrol($course, 'editingteacher');
        $colleague = $gen->create_and_enrol($course, 'editingteacher');
        $guid = $this->start_upload($course, $uploader);
        $this->arrive($guid);
        $this->assertSame('uploaded', \local_bunnystream\api::get_upload_status($guid, (int) $colleague->id)['state']);

        $this->setUser($colleague);
        $refusal = bunnystream::video_refusal($guid, self::embed($guid), $course->id, (int) $colleague->id);
        $this->assertSame('bunnyupload_notfound', $refusal);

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
        $this->assertSame('bunnyupload_notfound', $this->answer(
            fn() => $gen->create_module('interactivevideo', ['course' => $elsewhere->id] + $record)
        ));
        $this->assertSame($before, $DB->count_records('interactivevideo'));
        $this->assertNotSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $guid]));

        $iv = $gen->create_module('interactivevideo', ['course' => $course->id] + $record);
        $this->assertSame(self::embed($guid), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $guid]));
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
     * A colleague editing the activity keeps the video it holds, and cannot swap in somebody else's upload.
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
        $uploader = $gen->create_and_enrol($course, 'editingteacher');
        $colleague = $gen->create_and_enrol($course, 'editingteacher');
        $first = $this->start_upload($course, $uploader);
        $this->arrive($first);
        $iv = $gen->create_module('interactivevideo', [
            'course' => $course->id, 'videourl' => self::embed($first), 'type' => 'bunnystream', 'bunnyupload' => $first,
        ]);
        $second = $this->start_upload($course, $uploader);
        $this->arrive($second);

        $this->setUser($colleague);
        $coursecontext = \context_course::instance($course->id);
        $this->assertFalse(\local_bunnystream\api::is_upload_of($first, $coursecontext, (int) $colleague->id));
        $this->assertNull(bunnystream::video_refusal($first, self::embed($first), $course->id, (int) $colleague->id, $iv->id));
        interactivevideo_update_instance($this->update_data($iv, $first));
        $this->assertSame(self::embed($first), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));

        $this->assertSame('bunnyupload_notfound', $this->answer(
            fn() => interactivevideo_update_instance($this->update_data($iv, $second))
        ));
        $this->assertSame(self::embed($first), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertNotSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $second]));

        $this->setUser($uploader);
        interactivevideo_update_instance($this->update_data($iv, $second));
        $this->assertSame(self::embed($second), $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame('attached', $DB->get_field('local_bunnystream_upload', 'state', ['videoguid' => $second]));
    }

    /**
     * A URL of the library typed into the form is stored only for the user's own upload in this course or the video
     * the activity already holds; a URL of another Bunny library keeps the public path.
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
        $colleague = $gen->create_and_enrol($course, 'editingteacher');
        $theirs = $this->start_upload($course, $colleague);
        $this->arrive($theirs);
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
        $refused = $form->validation(['bunnyupload' => $theirs] + $posted, []);
        $this->assertSame(get_string('bunnyupload_notfound', 'mod_interactivevideo'), $refused['upload'] ?? null);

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
        set_config('uploaddestination', bunnystream::DESTINATION_BUNNY, 'mod_interactivevideo');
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
    }
}
