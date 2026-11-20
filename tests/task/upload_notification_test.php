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

namespace mod_interactivevideo\task;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/video_upload_fixtures.php');
require_once(__DIR__ . '/../fixtures/fake_ffprobe.php');

use mod_interactivevideo\local\video\upload_finaliser;
use mod_interactivevideo\local\video\upload_notice;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Who is told what when an upload finishes (docs/video-upload-pipeline.md, 4.11): the ready notification for someone
 * who left, a reminder instead for someone who watched it become ready, sent only while no save has used the video;
 * the language of the page the upload came from; the link to that page's form.
 *
 * Every decision is read from the session row (lastpolled, usedtime, notifiedtime, state, lang, cmid, section), so
 * each test sets those facts and runs the code that reads them; each "nothing sent" has a sent control beside it.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_finaliser::class)]
#[CoversClass(remind_upload::class)]
#[CoversClass(upload_notice::class)]
final class upload_notification_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var string The bytes of the fixture video; the fake probe never reads them. */
    const BYTES = 'Not a video: the fake probe never reads it.';

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, the uploader. */
    private $teacher;

    /**
     * A course with a teacher.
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
     * A received session whose panel last polled some seconds ago (null: never).
     *
     * @param int|null $polledago Seconds since the last poll.
     * @param string $bytes The file.
     * @return \stdClass The session.
     */
    private function received(?int $polledago, string $bytes = self::BYTES): \stdClass {
        global $DB;
        $row = $this->received_session($this->teacher, $this->course, $bytes);
        if ($polledago !== null) {
            $DB->set_field(upload_session::TABLE, 'lastpolled', time() - $polledago, ['id' => $row->id]);
        }
        return $row;
    }

    /**
     * Finalise a session with a probe that passes it.
     *
     * @param \stdClass $row The session.
     * @param array $measured Measurement fields the fake probe reports differently.
     * @return string The state.
     */
    private static function finalise(\stdClass $row, array $measured = []): string {
        return (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement($measured))))->finalise((int) $row->id);
    }

    /**
     * The queued reminder tasks for a session.
     *
     * @param int $uploadid The session.
     * @return array Task records.
     */
    private static function reminders(int $uploadid): array {
        global $DB;
        return array_values(array_filter(
            $DB->get_records('task_adhoc', ['classname' => '\\' . remind_upload::class]),
            fn(\stdClass $task): bool => (int) json_decode($task->customdata)->uploadid === $uploadid
        ));
    }

    /**
     * Run the reminder for a session.
     *
     * @param int $uploadid The session.
     * @return void
     */
    private static function remind(int $uploadid): void {
        $task = new remind_upload();
        $task->set_custom_data(['uploadid' => $uploadid]);
        $task->execute();
    }

    /**
     * Run the confirm phase for a session, as the finalisation queued it.
     *
     * @param int $uploadid The session.
     * @param int $readyat When it became ready.
     * @return void
     */
    private static function confirm(int $uploadid, int $readyat): void {
        $task = new remind_upload();
        $task->set_custom_data(['uploadid' => $uploadid, 'phase' => remind_upload::PHASE_CONFIRM, 'readyat' => $readyat]);
        $task->execute();
    }

    /**
     * Someone who left: the ready notification at once, no task. Someone watching: nothing now, the confirm phase
     * queued a minute on. The boundary is the recorded poll's age.
     *
     * @return void
     */
    public function test_watching_or_left_at_finalisation(): void {
        global $DB;
        $sink = $this->redirectMessages();

        $left = $this->received(upload_session::WATCHED_SECONDS + 5, 'left bytes');
        $this->assertSame('ready', self::finalise($left));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages, 'nobody polled lately: told at once');
        $this->assertSame(get_string('videouploadready_subject', 'mod_interactivevideo', 'lesson.mp4'), $messages[0]->subject);
        $this->assertSame([], self::reminders((int) $left->id));
        $this->assertGreaterThan(0, (int) upload_session::get((int) $left->id)->notifiedtime);
        $sink->clear();

        $watched = $this->received(2, 'watched bytes');
        $before = time();
        $this->assertSame('ready', self::finalise($watched));
        $this->assertCount(0, $sink->get_messages(), 'the panel polled two seconds ago: nothing sent now');
        $reminders = self::reminders((int) $watched->id);
        $this->assertCount(1, $reminders);
        $this->assertSame(remind_upload::PHASE_CONFIRM, json_decode($reminders[0]->customdata)->phase);
        $this->assertGreaterThanOrEqual($before + remind_upload::CONFIRM_DELAY, (int) $reminders[0]->nextruntime);
        $this->assertLessThan($before + remind_upload::DELAY, (int) $reminders[0]->nextruntime);
        $this->assertSame(0, (int) $DB->get_field(upload_session::TABLE, 'notifiedtime', ['id' => $watched->id]));
    }

    /**
     * The finalisation reads the poll from the database as it is when it ends, not from the row it read at the start:
     * a poll written while it ran counts, and the finaliser's own writes never put an older value back.
     *
     * @return void
     */
    public function test_a_poll_during_the_finalisation_counts(): void {
        global $DB;
        $sink = $this->redirectMessages();
        $row = $this->received(null);
        $probe = new class (fake_ffprobe::measurement()) extends fake_ffprobe {
            /**
             * Measure, while the panel polls.
             *
             * @param string $path The file.
             * @return \mod_interactivevideo\local\video\measurement
             */
            public function probe(string $path): \mod_interactivevideo\local\video\measurement {
                global $DB;
                $DB->set_field(upload_session::TABLE, 'lastpolled', time(), []);
                return parent::probe($path);
            }
        };

        $this->assertSame('ready', (new upload_finaliser($probe))->finalise((int) $row->id));

        $this->assertCount(0, $sink->get_messages());
        $this->assertCount(1, self::reminders((int) $row->id));
        $this->assertGreaterThan(0, (int) $DB->get_field(upload_session::TABLE, 'lastpolled', ['id' => $row->id]));
    }

    /**
     * A refusal is sent at once, watched or not.
     *
     * @return void
     */
    public function test_a_refusal_is_sent_at_once_while_watched(): void {
        $sink = $this->redirectMessages();
        $row = $this->received(1);

        $this->assertSame('rejected', (new upload_finaliser(new fake_ffprobe(null, 'ffprobefailed')))->finalise((int) $row->id));

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame(get_string('videouploadrejected_subject', 'mod_interactivevideo', 'lesson.mp4'), $messages[0]->subject);
        $this->assertSame([], self::reminders((int) $row->id));
    }

    /**
     * The reminder is sent once to a watched, unused, ready video; a second run sends nothing.
     *
     * @return void
     */
    public function test_the_reminder_is_sent_once(): void {
        $sink = $this->redirectMessages();
        $row = $this->received(1);
        $this->assertSame('ready', self::finalise($row));
        $this->assertCount(0, $sink->get_messages());

        self::remind((int) $row->id);

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame(get_string('videouploadreminder_subject', 'mod_interactivevideo', 'lesson.mp4'), $messages[0]->subject);
        $this->assertStringContainsString((string) upload_notice::DRAFT_DAYS, $messages[0]->fullmessage);
        $this->assertGreaterThan(0, (int) upload_session::get((int) $row->id)->notifiedtime);

        self::remind((int) $row->id);
        $this->assertCount(1, $sink->get_messages(), 'already notified: the second run sends nothing');
    }

    /**
     * The confirm phase of a watched, ready session: a poll at or after the ready time means the panel showed it, so
     * the reminder is requeued for fifteen minutes after ready and nothing is sent; no such poll means the person left
     * first, so the ready notice is sent once and stamped.
     *
     * @return void
     */
    public function test_the_confirm_phase_requeues_or_sends(): void {
        global $DB;
        $sink = $this->redirectMessages();

        $seen = $this->received(1, 'seen bytes');
        $this->assertSame('ready', self::finalise($seen));
        $readyat = (int) upload_session::get((int) $seen->id)->timemodified;
        $DB->set_field(upload_session::TABLE, 'lastpolled', $readyat, ['id' => $seen->id]);
        self::confirm((int) $seen->id, $readyat);
        $this->assertCount(0, $sink->get_messages(), 'the panel saw ready: nothing sent');
        $this->assertSame(0, (int) upload_session::get((int) $seen->id)->notifiedtime);
        $tasks = array_values(array_filter(
            self::reminders((int) $seen->id),
            fn(\stdClass $task): bool => json_decode($task->customdata)->phase === remind_upload::PHASE_REMIND
        ));
        $this->assertCount(1, $tasks);
        $this->assertSame($readyat + remind_upload::DELAY, (int) $tasks[0]->nextruntime);

        $left = $this->received(1, 'left bytes');
        $this->assertSame('ready', self::finalise($left));
        $readyat = (int) upload_session::get((int) $left->id)->timemodified;
        $DB->set_field(upload_session::TABLE, 'lastpolled', $readyat - 1, ['id' => $left->id]);
        self::confirm((int) $left->id, $readyat);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages, 'no poll since ready: the person left');
        $this->assertSame(get_string('videouploadready_subject', 'mod_interactivevideo', 'lesson.mp4'), $messages[0]->subject);
        $this->assertGreaterThan(0, (int) upload_session::get((int) $left->id)->notifiedtime);
        $remind = array_filter(
            self::reminders((int) $left->id),
            fn(\stdClass $task): bool => json_decode($task->customdata)->phase === remind_upload::PHASE_REMIND
        );
        $this->assertSame([], array_values($remind), 'no reminder after the notice');

        self::confirm((int) $left->id, $readyat);
        $this->assertCount(1, $sink->get_messages(), 'a second run sends nothing');
    }

    /**
     * Both phases do nothing for a video a save used, each starting from a session that would otherwise send.
     *
     * @return void
     */
    public function test_both_phases_skip_a_used_video(): void {
        global $DB;
        $sink = $this->redirectMessages();
        $row = $this->received(1, 'used bytes');
        $this->assertSame('ready', self::finalise($row));
        $readyat = (int) upload_session::get((int) $row->id)->timemodified;
        $DB->set_field(upload_session::TABLE, 'lastpolled', $readyat - 1, ['id' => $row->id]);
        $DB->set_field(upload_session::TABLE, 'usedtime', time(), ['id' => $row->id]);

        self::confirm((int) $row->id, $readyat);
        self::remind((int) $row->id);

        $this->assertCount(0, $sink->get_messages());
        $this->assertSame(0, (int) upload_session::get((int) $row->id)->notifiedtime);
        $this->assertSame([], array_filter(
            self::reminders((int) $row->id),
            fn(\stdClass $task): bool => json_decode($task->customdata)->phase === remind_upload::PHASE_REMIND
        ));
    }

    /**
     * The reminder is skipped for a video a save used, a session no longer ready, and a draft core purged; each case
     * starts from a session the reminder would be sent for.
     *
     * @return void
     */
    public function test_the_reminder_is_skipped_when_not_due(): void {
        global $DB;
        $sink = $this->redirectMessages();
        $cases = [
            'used' => fn(\stdClass $row) => $DB->set_field(upload_session::TABLE, 'usedtime', time(), ['id' => $row->id]),
            'discarded' => fn(\stdClass $row) => $DB->set_field(upload_session::TABLE, 'state', 'discarded', ['id' => $row->id]),
            'expired' => fn(\stdClass $row) => $DB->set_field(upload_session::TABLE, 'state', 'expired', ['id' => $row->id]),
            'draft gone' => fn(\stdClass $row) => get_file_storage()->delete_area_files(
                \context_user::instance((int) $this->teacher->id)->id,
                'user',
                'draft',
                (int) upload_session::get((int) $row->id)->draftitemid
            ),
        ];
        foreach ($cases as $name => $change) {
            $row = $this->received(1, 'bytes for ' . $name);
            $this->assertSame('ready', self::finalise($row));
            $change($row);

            self::remind((int) $row->id);

            $this->assertCount(0, $sink->get_messages(), $name);
            $this->assertSame(0, (int) upload_session::get((int) $row->id)->notifiedtime, $name);
        }
    }

    /**
     * The notification is written in the language recorded on the session when it is installed, otherwise in the
     * profile's.
     *
     * @return void
     */
    public function test_the_language_chosen(): void {
        global $CFG, $DB;
        $folder = $CFG->dataroot . '/lang/xx';
        check_dir_exists($folder);
        file_put_contents($folder . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Test language';\n");
        file_put_contents(
            $folder . '/interactivevideo.php',
            "<?php\n\$string['videouploadready_subject'] = 'XX ready {\$a}';\n"
        );
        get_string_manager()->reset_caches(true);
        $sink = $this->redirectMessages();
        $english = get_string('videouploadready_subject', 'mod_interactivevideo', 'lesson.mp4');

        $cases = [
            // Session language, profile language, expected subject.
            'the session\'s' => ['xx', 'en', 'XX ready lesson.mp4'],
            'not installed: the profile\'s' => ['yy', 'xx', 'XX ready lesson.mp4'],
            'none: the profile\'s' => ['', 'xx', 'XX ready lesson.mp4'],
            'the session\'s over the profile\'s' => ['en', 'xx', $english],
        ];
        foreach ($cases as $name => [$sessionlang, $profilelang, $expected]) {
            $DB->set_field('user', 'lang', $profilelang, ['id' => $this->teacher->id]);
            $row = $this->received(null, 'bytes for ' . $name);
            $DB->set_field(upload_session::TABLE, 'lang', $sessionlang, ['id' => $row->id]);
            $sink->clear();

            $this->assertSame('ready', self::finalise($row));

            $this->assertSame($expected, $sink->get_messages()[0]->subject, $name);
        }
        $this->assertSame('en', current_language(), 'the language is put back');
    }

    /**
     * The link goes to the form the upload came from: the activity's edit form, the flexbook editor, a new activity's
     * form in its section, or the course when none is known or the module is not one of the two.
     *
     * @return void
     */
    public function test_the_link_to_the_form(): void {
        $generator = $this->getDataGenerator();
        $video = $generator->create_module('interactivevideo', ['course' => $this->course->id]);
        $forum = $generator->create_module('forum', ['course' => $this->course->id]);
        $row = (object) ['courseid' => $this->course->id, 'cmid' => 0, 'section' => -1];
        $course = (new \moodle_url('/course/view.php', ['id' => $this->course->id]))->out(false);

        $this->assertSame($course, upload_notice::form_url($row)->out(false), 'unknown');

        $row->section = 2;
        $this->assertSame(
            (new \moodle_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $this->course->id, 'section' => 2]))
                ->out(false),
            upload_notice::form_url($row)->out(false),
            'a new activity in section 2'
        );

        $row->cmid = (int) $video->cmid;
        $this->assertSame(
            (new \moodle_url('/course/modedit.php', ['update' => $video->cmid]))->out(false),
            upload_notice::form_url($row)->out(false),
            'the activity being edited, whatever the section'
        );

        $row->cmid = (int) $forum->cmid;
        $this->assertSame($course, upload_notice::form_url($row)->out(false), 'a module of another type');

        if (\core_component::get_component_directory('mod_flexbook')) {
            $book = $generator->create_module('flexbook', ['course' => $this->course->id]);
            $row->cmid = (int) $book->cmid;
            $this->assertSame(
                (new \moodle_url('/mod/flexbook/interactions.php', ['id' => $book->cmid]))->out(false),
                upload_notice::form_url($row)->out(false),
                'the flexbook editor'
            );
        }

        $other = $generator->create_course();
        $row->courseid = (int) $other->id;
        $row->cmid = (int) $video->cmid;
        $this->assertSame(
            (new \moodle_url('/course/view.php', ['id' => $other->id]))->out(false),
            upload_notice::form_url($row)->out(false),
            'a module of another course'
        );
    }

    /**
     * The notification carries that link and its name.
     *
     * @return void
     */
    public function test_the_message_links_to_the_form(): void {
        global $DB;
        $sink = $this->redirectMessages();
        $video = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $row = $this->received(null);
        $DB->set_field(upload_session::TABLE, 'cmid', $video->cmid, ['id' => $row->id]);

        $this->assertSame('ready', self::finalise($row));

        $message = $sink->get_messages()[0];
        $this->assertSame((new \moodle_url('/course/modedit.php', ['update' => $video->cmid]))->out(false), $message->contexturl);
        $this->assertSame(get_string('videouploadusevideo', 'mod_interactivevideo'), $message->contexturlname);
    }
}
