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

namespace mod_interactivevideo\local\video;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/../../fixtures/video_upload_fixtures.php');
require_once(__DIR__ . '/../../fixtures/fake_ffprobe.php');

use mod_interactivevideo\external\acknowledge_upload;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * The lib.php save guard (docs/video-upload-pipeline.md, 3.4): an uploaded video enters an activity only through
 * the resumable upload.
 *
 * Every refusal has its control: the same save accepted once the missing fact exists (the acknowledgement, the
 * uploader's own session, the session's own course). The activity is added through the data generator, which
 * reaches interactivevideo_add_instance() through core's add_moduleinfo(), and updated through
 * interactivevideo_update_instance() itself.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(save_guard::class)]
#[CoversFunction('interactivevideo_add_instance')]
#[CoversFunction('interactivevideo_update_instance')]
#[CoversFunction('interactivevideo_dndupload_check_videos')]
#[CoversFunction('interactivevideo_dndupload_handle')]
final class save_guard_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, the uploader. */
    private $teacher;

    /** @var \stdClass Another editing teacher in the same course. */
    private $colleague;

    /**
     * A course with two teachers.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->colleague = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Upload some bytes the way the page does and finalise them: a ready session with the file in the draft area.
     *
     * @param \stdClass $user The uploader.
     * @param \stdClass $course The course.
     * @param string $bytes The file's content.
     * @param array $measured Measurement fields the fake ffprobe reports differently.
     * @return \stdClass The ready session.
     */
    private function ready_upload(\stdClass $user, \stdClass $course, string $bytes, array $measured = []): \stdClass {
        $row = $this->received_session($user, $course, $bytes);
        (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement($measured))))->finalise((int) $row->id);
        $row = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_READY, $row->state);
        $this->assertSame(sha1($bytes), $row->contenthash);
        return $row;
    }

    /**
     * A draft file that did not come through the upload: what the core file picker leaves.
     *
     * @param \stdClass $user The owner of the draft area; becomes the current user.
     * @param string $bytes The content.
     * @return int The draft item id.
     */
    private function picker_draft(\stdClass $user, string $bytes): int {
        $this->setUser($user);
        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance((int) $user->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'lesson.mp4',
        ], $bytes);
        return $draftitemid;
    }

    /**
     * Add an activity with an uploaded video, as a user.
     *
     * @param \stdClass $user The user saving the form.
     * @param \stdClass $course The course.
     * @param int $draftitemid The form's video field.
     * @param string $source The form's source field.
     * @return \stdClass The activity.
     */
    private function add_with_video(\stdClass $user, \stdClass $course, int $draftitemid, string $source = 'file'): \stdClass {
        $this->setUser($user);
        return $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'source' => $source,
            'video' => $draftitemid,
            'videourl' => '',
            'type' => 'html5video',
        ]);
    }

    /**
     * Update an activity as the form would, with a source and a video field.
     *
     * @param \stdClass $user The user saving the form.
     * @param \stdClass $instance The activity, as the generator returned it.
     * @param string $source file or url.
     * @param int|string $video The form's video field.
     * @return void
     */
    private function update_with(\stdClass $user, \stdClass $instance, string $source, $video): void {
        global $DB;
        $this->setUser($user);
        $data = $DB->get_record('interactivevideo', ['id' => $instance->id], '*', MUST_EXIST);
        $data->instance = $data->id;
        $data->coursemodule = $instance->cmid;
        $data->endscreentext = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0];
        $data->posterimagefile = 0;
        $data->source = $source;
        $data->video = $video;
        if ($source === 'url') {
            $data->videourl = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
            $data->type = 'yt';
        }
        $this->assertTrue(interactivevideo_update_instance($data));
    }

    /**
     * The content hashes of an activity's video area.
     *
     * @param \stdClass $instance The activity.
     * @return array
     */
    private function video_hashes(\stdClass $instance): array {
        $context = \context_module::instance((int) $instance->cmid);
        $files = get_file_storage()->get_area_files($context->id, 'mod_interactivevideo', 'video', 0, 'id', false);
        return array_values(array_map(fn(\stored_file $file): string => $file->get_contenthash(), $files));
    }

    /**
     * Assert a callable is refused with a save guard code.
     *
     * @param string $errorcode The code.
     * @param callable $save What saves.
     * @return void
     */
    private function assert_refused(string $errorcode, callable $save): void {
        try {
            $save();
            $this->fail('the save was not refused');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
    }

    /**
     * A video whose upload passed the rules saves, and lands in the activity's video area.
     *
     * @return void
     */
    public function test_a_passing_upload_saves(): void {
        $session = $this->ready_upload($this->teacher, $this->course, 'passing bytes');

        $instance = $this->add_with_video($this->teacher, $this->course, (int) $session->draftitemid);

        $this->assertSame([sha1('passing bytes')], $this->video_hashes($instance));
    }

    /**
     * A save that moves an uploaded video records its session as used, which stops the upload reminder; deciding alone
     * (the form's validation) records nothing, and neither do the same bytes' sessions of another user or another
     * course.
     *
     * @return void
     */
    public function test_a_save_records_the_session_as_used(): void {
        $other = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($this->teacher->id, $other->id, 'editingteacher');
        $session = $this->ready_upload($this->teacher, $this->course, 'used bytes');
        $colleagues = $this->ready_upload($this->colleague, $this->course, 'used bytes');
        $othercourse = $this->ready_upload($this->teacher, $other, 'used bytes');
        $usedtime = fn(\stdClass $row): int => (int) upload_session::get((int) $row->id)->usedtime;

        $this->setUser($this->teacher);
        $this->assertNull(save_guard::check((int) $this->teacher->id, (int) $this->course->id, (int) $session->draftitemid, []));
        $this->assertSame(0, $usedtime($session), 'deciding is not saving');

        $this->add_with_video($this->teacher, $this->course, (int) $session->draftitemid);

        $this->assertGreaterThanOrEqual(time() - 5, $usedtime($session));
        $this->assertSame(0, $usedtime($colleagues), 'another user\'s session of the same bytes');
        $this->assertSame(0, $usedtime($othercourse), 'the same user\'s session in another course');
        $this->assertSame((int) $session->timemodified, (int) upload_session::get((int) $session->id)->timemodified);
    }

    /**
     * A warned upload is refused until the uploader acknowledges it, and saves after.
     *
     * @return void
     */
    public function test_a_warned_upload_needs_the_acknowledgement(): void {
        global $DB;
        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);
        $session = $this->ready_upload($this->teacher, $this->course, 'warned bytes', ['container' => 'matroska']);
        $this->assertSame(1, (int) $session->needsack);

        $this->assert_refused(save_guard::NOT_ACKNOWLEDGED, fn() => $this->add_with_video(
            $this->teacher,
            $this->course,
            (int) $session->draftitemid
        ));
        $this->assertSame(0, $DB->count_records('interactivevideo'), 'nothing was written before the refusal');

        // Somebody else's acknowledgement of the same bytes in the same course is not the uploader's.
        $DB->insert_record('interactivevideo_videoack', (object) [
            'userid' => $this->colleague->id,
            'contextid' => \context_course::instance($this->course->id)->id,
            'contenthash' => sha1('warned bytes'),
            'violations' => '[]',
            'acktext' => 'Read',
            'timecreated' => time(),
        ]);
        $this->assert_refused(save_guard::NOT_ACKNOWLEDGED, fn() => $this->add_with_video(
            $this->teacher,
            $this->course,
            (int) $session->draftitemid
        ));

        // The control: the same save, once the acknowledgement is recorded.
        $this->setUser($this->teacher);
        acknowledge_upload::execute((int) $session->id);
        $instance = $this->add_with_video($this->teacher, $this->course, (int) $session->draftitemid);
        $this->assertSame([sha1('warned bytes')], $this->video_hashes($instance));
    }

    /**
     * A required rule's block saves for a holder of the bypass only after the acknowledgement.
     *
     * @return void
     */
    public function test_a_bypassed_block_needs_the_acknowledgement(): void {
        $manager = $this->getDataGenerator()->create_and_enrol($this->course, 'manager');
        self::set_rule_mode('container', rule_set::MODE_REQUIRED);
        $session = $this->ready_upload($manager, $this->course, 'blocked bytes', ['container' => 'matroska']);

        $this->assert_refused(save_guard::NOT_ACKNOWLEDGED, fn() => $this->add_with_video(
            $manager,
            $this->course,
            (int) $session->draftitemid
        ));

        $this->setUser($manager);
        acknowledge_upload::execute((int) $session->id);
        $instance = $this->add_with_video($manager, $this->course, (int) $session->draftitemid);
        $this->assertSame([sha1('blocked bytes')], $this->video_hashes($instance));
    }

    /**
     * A draft that did not come through the upload is refused, whatever its content.
     *
     * @return void
     */
    public function test_a_file_picker_draft_is_refused(): void {
        $draftitemid = $this->picker_draft($this->teacher, 'picker bytes');

        $this->assert_refused(save_guard::NOT_UPLOADED, fn() => $this->add_with_video(
            $this->teacher,
            $this->course,
            $draftitemid
        ));
    }

    /**
     * Another user's session does not vouch for the same bytes in this user's draft.
     *
     * @return void
     */
    public function test_another_users_session_is_refused(): void {
        $session = $this->ready_upload($this->colleague, $this->course, 'shared bytes');
        $draftitemid = $this->picker_draft($this->teacher, 'shared bytes');

        $this->assert_refused(save_guard::NOT_UPLOADED, fn() => $this->add_with_video(
            $this->teacher,
            $this->course,
            $draftitemid
        ));

        // The control: the session's own user saves the same bytes.
        $instance = $this->add_with_video($this->colleague, $this->course, (int) $session->draftitemid);
        $this->assertSame([sha1('shared bytes')], $this->video_hashes($instance));
    }

    /**
     * A session in another course does not vouch for a video in this one.
     *
     * @return void
     */
    public function test_another_courses_session_is_refused(): void {
        $other = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($this->teacher->id, $other->id, 'editingteacher');
        $session = $this->ready_upload($this->teacher, $other, 'other course bytes');

        $this->assert_refused(save_guard::NOT_UPLOADED, fn() => $this->add_with_video(
            $this->teacher,
            $this->course,
            (int) $session->draftitemid
        ));

        // The control: the session's own course.
        $instance = $this->add_with_video($this->teacher, $other, (int) $session->draftitemid);
        $this->assertSame([sha1('other course bytes')], $this->video_hashes($instance));
    }

    /**
     * An activity's existing video saves unchanged: the same draft item, and a new draft of the same file in the
     * hands of a colleague who has no session for it. A different file from that colleague is refused.
     *
     * @return void
     */
    public function test_an_unchanged_existing_video_saves(): void {
        $session = $this->ready_upload($this->teacher, $this->course, 'existing bytes');
        $instance = $this->add_with_video($this->teacher, $this->course, (int) $session->draftitemid);

        // The form sends back the draft item the activity already names: nothing moves.
        $this->update_with($this->colleague, $instance, 'file', (int) $session->draftitemid);
        $this->assertSame([sha1('existing bytes')], $this->video_hashes($instance));

        // A new draft holding the activity's own video is that video.
        $this->update_with($this->colleague, $instance, 'file', $this->picker_draft($this->colleague, 'existing bytes'));
        $this->assertSame([sha1('existing bytes')], $this->video_hashes($instance));

        // The control: another file from the same colleague.
        $draftitemid = $this->picker_draft($this->colleague, 'replacement bytes');
        $this->assert_refused(save_guard::NOT_UPLOADED, fn() => $this->update_with(
            $this->colleague,
            $instance,
            'file',
            $draftitemid
        ));
        $this->assertSame([sha1('existing bytes')], $this->video_hashes($instance), 'the refusal moved nothing');
    }

    /**
     * An activity whose source is a URL is not checked, even with a stray draft id in the video field.
     *
     * @return void
     */
    public function test_a_url_source_is_unaffected(): void {
        $this->setUser($this->teacher);
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $draftitemid = $this->picker_draft($this->teacher, 'stray bytes');

        $this->update_with($this->teacher, $instance, 'url', $draftitemid);

        $this->assertSame([], $this->video_hashes($instance));
        // The control: the same draft as an uploaded file is refused.
        $this->assert_refused(save_guard::NOT_UPLOADED, fn() => $this->update_with(
            $this->teacher,
            $instance,
            'file',
            $this->picker_draft($this->teacher, 'stray bytes')
        ));
    }

    /**
     * The form's validation reads the same decision, with the text the teacher sees.
     *
     * @return void
     */
    public function test_check_answers_what_the_form_shows(): void {
        $this->setUser($this->teacher);
        $draftitemid = $this->picker_draft($this->teacher, 'form bytes');
        $refusal = save_guard::check((int) $this->teacher->id, (int) $this->course->id, $draftitemid, []);
        $this->assertSame(save_guard::NOT_UPLOADED, $refusal);
        $this->assertSame(get_string('videonotuploaded', 'mod_interactivevideo'), save_guard::message($refusal));
        $this->assertSame(
            get_string('videonotacknowledged', 'mod_interactivevideo'),
            save_guard::message(save_guard::NOT_ACKNOWLEDGED)
        );
        // An empty draft carries no video to check.
        $this->assertNull(save_guard::check((int) $this->teacher->id, (int) $this->course->id, 0, []));
        $this->assertNull(
            save_guard::check((int) $this->teacher->id, (int) $this->course->id, file_get_unused_draft_itemid(), [])
        );
        // Unless the save needs a file: then an empty draft is refused, with its own text.
        $empty = file_get_unused_draft_itemid();
        $this->assertSame(
            save_guard::EMPTY_DRAFT,
            save_guard::check((int) $this->teacher->id, (int) $this->course->id, $empty, [], 0, true)
        );
        $this->assertSame(get_string('videodraftempty', 'mod_interactivevideo'), save_guard::message(save_guard::EMPTY_DRAFT));
        // The control: a non-positive id moves nothing, so it needs no file.
        $this->assertNull(save_guard::check((int) $this->teacher->id, (int) $this->course->id, 0, [], 0, true));
        $this->assertSame(get_string('videoblocked', 'mod_interactivevideo'), save_guard::message(save_guard::BLOCKED));
    }

    /**
     * Any source but a URL moves the draft, so any source but a URL is checked: an odd spelling is no way round.
     *
     * @return void
     */
    public function test_every_source_but_url_is_guarded(): void {
        foreach (['File', '', 'upload'] as $source) {
            $draftitemid = $this->picker_draft($this->teacher, 'odd source bytes');
            $this->assert_refused(save_guard::NOT_UPLOADED, fn() => $this->add_with_video(
                $this->teacher,
                $this->course,
                $draftitemid,
                $source
            ));
        }
        // The control: a URL source with the same kind of draft saves, and moves nothing.
        $instance = $this->add_with_video($this->teacher, $this->course, $this->picker_draft($this->teacher, 'x'), 'url');
        $this->assertSame([], $this->video_hashes($instance));
    }

    /**
     * A draft item of 0 or below moves nothing: the video the activity holds stays.
     *
     * @return void
     */
    public function test_a_non_positive_draft_moves_nothing(): void {
        $session = $this->ready_upload($this->teacher, $this->course, 'kept bytes');
        $instance = $this->add_with_video($this->teacher, $this->course, (int) $session->draftitemid);

        $this->update_with($this->teacher, $instance, 'file', 0);
        $this->assertSame([sha1('kept bytes')], $this->video_hashes($instance), 'a draft of 0 emptied the video area');
        $this->update_with($this->teacher, $instance, 'file', -5);
        $this->assertSame([sha1('kept bytes')], $this->video_hashes($instance));
    }

    /**
     * A draft changed between the decision and the move is caught after the move: the area is emptied and the save
     * refused. The swap is made by a subclass of the move seam, the only window there is.
     *
     * @return void
     */
    public function test_a_draft_changed_after_the_decision_is_refused(): void {
        $this->setUser($this->teacher);
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $context = \context_module::instance((int) $instance->cmid);
        $session = $this->ready_upload($this->teacher, $this->course, 'decided bytes');

        $guard = new class extends save_guard {
            /** @var string What the draft holds once the decision is made. */
            public static string $swap = '';

            /**
             * Replace the draft's file, then move.
             *
             * @param int $draftitemid The draft item id.
             * @param \context $context The target's context.
             * @param string $component The target's component.
             * @param string $filearea The target area.
             * @param int $itemid The target item id.
             * @param array $options Options.
             * @param string|null $text The text.
             * @return string|null
             */
            protected static function move(
                int $draftitemid,
                \context $context,
                string $component,
                string $filearea,
                int $itemid,
                array $options,
                ?string $text
            ): ?string {
                global $USER;
                $fs = get_file_storage();
                $usercontextid = \context_user::instance((int) $USER->id)->id;
                $fs->delete_area_files($usercontextid, 'user', 'draft', $draftitemid);
                $fs->create_file_from_string([
                    'contextid' => $usercontextid,
                    'component' => 'user',
                    'filearea' => 'draft',
                    'itemid' => $draftitemid,
                    'filepath' => '/',
                    'filename' => 'lesson.mp4',
                ], static::$swap);
                return parent::move($draftitemid, $context, $component, $filearea, $itemid, $options, $text);
            }
        };
        $guard::$swap = 'swapped bytes';

        $this->assert_refused(save_guard::NOT_UPLOADED, fn() => $guard::save_draft(
            (int) $this->teacher->id,
            (int) $this->course->id,
            (int) $session->draftitemid,
            [],
            $context,
            'mod_interactivevideo',
            'video',
            0
        ));
        $this->assertSame([], $this->video_hashes($instance), 'the swapped file stayed in the area');

        // The control: the same move without the swap lands the decided file.
        $other = $this->ready_upload($this->teacher, $this->course, 'unswapped bytes');
        save_guard::save_draft(
            (int) $this->teacher->id,
            (int) $this->course->id,
            (int) $other->draftitemid,
            [],
            $context,
            'mod_interactivevideo',
            'video',
            0
        );
        $this->assertSame([sha1('unswapped bytes')], $this->video_hashes($instance));
    }

    /**
     * The most recent session decides: an older pass of the same bytes does not cover a newer block.
     *
     * @return void
     */
    public function test_an_older_pass_does_not_cover_a_newer_block(): void {
        $manager = $this->getDataGenerator()->create_and_enrol($this->course, 'manager');
        $this->ready_upload($manager, $this->course, 'twice uploaded bytes');
        self::set_rule_mode('container', rule_set::MODE_REQUIRED);
        $newer = $this->ready_upload($manager, $this->course, 'twice uploaded bytes', ['container' => 'matroska']);

        $this->assert_refused(save_guard::NOT_ACKNOWLEDGED, fn() => $this->add_with_video(
            $manager,
            $this->course,
            (int) $newer->draftitemid
        ));

        // The control: acknowledging the newer verdict.
        $this->setUser($manager);
        acknowledge_upload::execute((int) $newer->id);
        $instance = $this->add_with_video($manager, $this->course, (int) $newer->draftitemid);
        $this->assertSame([sha1('twice uploaded bytes')], $this->video_hashes($instance));
    }

    /**
     * An acknowledgement recorded before a newer session became ready does not cover that session's verdict.
     *
     * @return void
     */
    public function test_an_older_acknowledgement_does_not_cover_a_newer_verdict(): void {
        global $DB;
        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);
        $older = $this->ready_upload($this->teacher, $this->course, 'acknowledged bytes', ['container' => 'matroska']);
        $this->setUser($this->teacher);
        acknowledge_upload::execute((int) $older->id);
        // The acknowledgement is from before the newer upload is finalised.
        $DB->execute('UPDATE {interactivevideo_videoack} SET timecreated = timecreated - 100');
        $newer = $this->ready_upload($this->teacher, $this->course, 'acknowledged bytes', ['container' => 'matroska']);

        $this->assert_refused(save_guard::NOT_ACKNOWLEDGED, fn() => $this->add_with_video(
            $this->teacher,
            $this->course,
            (int) $newer->draftitemid
        ));

        // The control: the newer session's own acknowledgement.
        $this->setUser($this->teacher);
        acknowledge_upload::execute((int) $newer->id);
        $instance = $this->add_with_video($this->teacher, $this->course, (int) $newer->draftitemid);
        $this->assertSame([sha1('acknowledged bytes')], $this->video_hashes($instance));
    }

    /**
     * A blocked video needs the bypass when it is saved, not only when it was uploaded and acknowledged.
     *
     * @return void
     */
    public function test_a_block_needs_the_bypass_at_save_time(): void {
        global $DB;
        $manager = $this->getDataGenerator()->create_and_enrol($this->course, 'manager');
        self::set_rule_mode('container', rule_set::MODE_REQUIRED);
        $session = $this->ready_upload($manager, $this->course, 'bypassed bytes', ['container' => 'matroska']);
        $this->setUser($manager);
        acknowledge_upload::execute((int) $session->id);
        // The control: with the bypass, the acknowledged block is accepted.
        $this->assertNull(save_guard::check((int) $manager->id, (int) $this->course->id, (int) $session->draftitemid, []));

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);
        assign_capability(
            'mod/interactivevideo:bypassvideorules',
            CAP_PROHIBIT,
            $roleid,
            \context_course::instance($this->course->id)->id,
            true
        );
        accesslib_clear_all_caches_for_unit_testing();

        $this->assert_refused(save_guard::BLOCKED, fn() => $this->add_with_video(
            $manager,
            $this->course,
            (int) $session->draftitemid
        ));
    }

    /**
     * A drag-and-drop list naming a draft the upload did not vouch for is refused before any activity is created.
     *
     * @return void
     */
    public function test_a_dropped_list_is_refused_before_any_activity(): void {
        global $DB;
        $draftitemid = $this->picker_draft($this->teacher, 'dropped bytes');
        $before = $DB->count_records('course_modules', ['course' => $this->course->id]);
        $csv = "videourl,type,endtime,name\n"
            . "https://www.example.com/draftfile.php/5/user/draft/$draftitemid/lesson.mp4,html5video,60,Lesson\n";
        $uploadinfo = (object) ['course' => $this->course, 'coursemodule' => 0, 'draftitemid' => 0];

        $this->assert_refused(save_guard::NOT_UPLOADED, fn() => interactivevideo_dndupload_handle($uploadinfo, $csv));
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $this->course->id]));
        $this->assertSame(0, $DB->count_records('interactivevideo'));

        // The control: the pre-pass accepts an uploaded draft and ignores a URL row.
        $session = $this->ready_upload($this->teacher, $this->course, 'listed upload');
        $this->setUser($this->teacher);
        interactivevideo_dndupload_check_videos([
            (object) ['source' => 'file', 'video' => (int) $session->draftitemid],
            (object) ['source' => 'url', 'video' => $draftitemid],
        ], (int) $this->course->id);
        $this->assertSame([], $DB->get_records('interactivevideo'));
    }

    /**
     * A list that fails after an uploaded video became an activity leaves the upload for the next try.
     *
     * Creating the activity empties the draft area it takes the file from, so deleting the activity again would lose
     * the upload. The second row's completion is larger than its column, which the database refuses.
     *
     * Change that must make it fail: the handler undoing without a rollback.
     *
     * @return void
     */
    public function test_a_dropped_list_that_fails_half_way_keeps_the_upload(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->preventResetByRollback();
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $this->course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'completion' => 0,
            'completionpercentage' => 0,
            'extendedcompletion' => '',
            'displayoptions' => json_encode(['usecustomposterimage' => 0]),
        ]);
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');
        $session = $this->ready_upload($this->teacher, $this->course, 'kept upload');
        $this->setUser($this->teacher);
        $draftitemid = (int) $session->draftitemid;
        $drop = function (int $completion) use ($draftitemid): int {
            [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'interactivevideo', 0);
            return interactivevideo_dndupload_handle(
                (object) ['course' => $this->course, 'coursemodule' => add_course_module($data), 'draftitemid' => 0],
                "videourl,type,name,endtime,completion,completionpercentage,grade,gradepass,showdescription,displayasstartscreen\n"
                    . "https://www.example.com/draftfile.php/5/user/draft/$draftitemid/a.mp4,html5video,Up,60,0,0,0,0,0,0\n"
                    . "https://example.com/media/b.mp4,html5video,Second,60,$completion,0,0,0,0,0\n"
            );
        };
        $draft = fn(): array => array_values(get_file_storage()->get_area_files(
            \context_user::instance($this->teacher->id)->id,
            'user',
            'draft',
            $draftitemid,
            'id',
            false
        ));

        try {
            $drop(99999);
            $this->fail('A completion larger than its column was stored.');
        } catch (\moodle_exception $e) {
            $this->assertDebuggingCalled();
            $this->assertSame('errorcreatingactivity', $e->errorcode);
            $this->assertSame(0, $DB->count_records('interactivevideo'));
        }
        $this->assertCount(1, $draft());
        $this->assertSame('kept upload', $draft()[0]->get_content());

        // The control: the same upload, in a list that is accepted, becomes an activity and leaves the draft area.
        $this->assertGreaterThan(0, $drop(0));
        $this->assertSame(2, $DB->count_records('interactivevideo'));
        $this->assertSame([], $draft());
    }

    /**
     * An empty draft that the save needs a file from is refused by save_draft() before the move, and a move that
     * leaves the area without a file throws, so neither deletes what the area holds.
     *
     * @return void
     */
    public function test_save_draft_refuses_an_empty_draft_when_a_file_is_required(): void {
        $this->setUser($this->teacher);
        $session = $this->ready_upload($this->teacher, $this->course, 'kept bytes');
        $instance = $this->add_with_video($this->teacher, $this->course, (int) $session->draftitemid);
        $context = \context_module::instance((int) $instance->cmid);
        $held = save_guard::held_hashes($context, 'mod_interactivevideo', 'video', 0);
        $empty = file_get_unused_draft_itemid();

        $this->assert_refused(save_guard::EMPTY_DRAFT, fn() => save_guard::save_draft(
            (int) $this->teacher->id,
            (int) $this->course->id,
            $empty,
            $held,
            $context,
            'mod_interactivevideo',
            'video',
            0,
            requirefile: true
        ));
        $this->assertSame([sha1('kept bytes')], $this->video_hashes($instance), 'the refusal deleted the video');

        // The defence in depth: the draft empties between the decision and the move.
        $guard = new class extends save_guard {
            /**
             * Empty the draft, then move.
             *
             * @param int $draftitemid The draft item id.
             * @param \context $context The target's context.
             * @param string $component The target's component.
             * @param string $filearea The target area.
             * @param int $itemid The target item id.
             * @param array $options Options.
             * @param string|null $text The text.
             * @return string|null
             */
            protected static function move(
                int $draftitemid,
                \context $context,
                string $component,
                string $filearea,
                int $itemid,
                array $options,
                ?string $text
            ): ?string {
                global $USER;
                get_file_storage()->delete_area_files(\context_user::instance((int) $USER->id)->id, 'user', 'draft', $draftitemid);
                return parent::move($draftitemid, $context, $component, $filearea, $itemid, $options, $text);
            }
        };
        $other = $this->ready_upload($this->teacher, $this->course, 'emptied bytes');
        $this->assert_refused(save_guard::EMPTY_DRAFT, fn() => $guard::save_draft(
            (int) $this->teacher->id,
            (int) $this->course->id,
            (int) $other->draftitemid,
            $held,
            $context,
            'mod_interactivevideo',
            'video',
            0,
            requirefile: true
        ));

        // The control: without the requirement the same empty draft is accepted by the guard.
        $this->assertNull(save_guard::check((int) $this->teacher->id, (int) $this->course->id, $empty, $held));
    }

    /**
     * A new activity whose video field names an empty draft is refused and no row is written; an uploaded draft saves.
     *
     * @return void
     */
    public function test_add_refuses_an_empty_draft(): void {
        global $DB;
        // A draft item id is allocated for the user in session, as the form does for the teacher.
        $this->setUser($this->teacher);
        $empty = file_get_unused_draft_itemid();
        $this->assert_refused(save_guard::EMPTY_DRAFT, fn() => $this->add_with_video($this->teacher, $this->course, $empty));
        $this->assertSame(0, $DB->count_records('interactivevideo'), 'an activity without a video was created');

        $session = $this->ready_upload($this->teacher, $this->course, 'added bytes');
        $instance = $this->add_with_video($this->teacher, $this->course, (int) $session->draftitemid);
        $this->assertSame([sha1('added bytes')], $this->video_hashes($instance));
    }

    /**
     * Updating an activity with an empty draft is refused and its video survives; a draft holding a file replaces it.
     *
     * @return void
     */
    public function test_update_refuses_an_empty_draft_and_keeps_the_video(): void {
        $session = $this->ready_upload($this->teacher, $this->course, 'old video bytes');
        $instance = $this->add_with_video($this->teacher, $this->course, (int) $session->draftitemid);

        $this->assert_refused(save_guard::EMPTY_DRAFT, fn() => $this->update_with(
            $this->teacher,
            $instance,
            'file',
            file_get_unused_draft_itemid()
        ));
        $this->assertSame([sha1('old video bytes')], $this->video_hashes($instance), 'the empty draft deleted the video');

        // The control: a draft holding an uploaded file replaces it.
        $replacement = $this->ready_upload($this->teacher, $this->course, 'new video bytes');
        $this->update_with($this->teacher, $instance, 'file', (int) $replacement->draftitemid);
        $this->assertSame([sha1('new video bytes')], $this->video_hashes($instance));
    }

    /**
     * The activity form's validation reports the empty draft where the other upload refusals land, and accepts a
     * draft holding an uploaded file.
     *
     * @return void
     */
    public function test_mod_form_validation_reports_an_empty_draft(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->setUser($this->teacher);
        [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'interactivevideo', 1);
        // A fresh page: the welcome message setUp()'s enrolments send can set the current page's theme up, after
        // which set_course() throws.
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $this->course->id, 'section' => 1]);
        $form = new \mod_interactivevideo_mod_form($data, 1, null, $this->course);
        $submitted = fn(int $draftitemid): array => [
            'grade' => 0,
            'gradepass' => 0,
            'source' => 'file',
            'video' => $draftitemid,
            'videourl' => '',
            'type' => 'html5video',
            'starttime' => 0,
            'endtime' => 0,
            'startassist' => '00:00:00',
            'endassist' => '00:00:00',
            'usecustomposterimage' => 0,
        ];

        $errors = $form->validation($submitted(file_get_unused_draft_itemid()), []);
        $this->assertSame(get_string('videodraftempty', 'mod_interactivevideo'), $errors['upload'] ?? null);

        // The control: an uploaded draft passes the same validation.
        $session = $this->ready_upload($this->teacher, $this->course, 'form bytes');
        $this->setUser($this->teacher);
        $errors = $form->validation($submitted((int) $session->draftitemid), []);
        $this->assertArrayNotHasKey('upload', $errors);
    }

    /**
     * A drag-and-dropped list naming an empty draft is refused before any activity is created.
     *
     * @return void
     */
    public function test_dndupload_refuses_an_empty_draft(): void {
        global $DB;
        $this->setUser($this->teacher);
        $empty = file_get_unused_draft_itemid();
        $before = $DB->count_records('course_modules', ['course' => $this->course->id]);
        $csv = "videourl,type,endtime,name\n"
            . "https://www.example.com/draftfile.php/5/user/draft/$empty/lesson.mp4,html5video,60,Lesson\n";
        $uploadinfo = (object) ['course' => $this->course, 'coursemodule' => 0, 'draftitemid' => 0];

        $this->assert_refused(save_guard::EMPTY_DRAFT, fn() => interactivevideo_dndupload_handle($uploadinfo, $csv));
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $this->course->id]));
        $this->assertSame(0, $DB->count_records('interactivevideo'));

        // The control: a URL row beside it is not checked.
        interactivevideo_dndupload_check_videos([(object) ['source' => 'url', 'video' => $empty]], (int) $this->course->id);
    }
}
