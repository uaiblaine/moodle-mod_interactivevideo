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
require_once(__DIR__ . '/../fixtures/finalise_upload_with_probe.php');

use mod_interactivevideo\local\video\ffprobe;
use mod_interactivevideo\local\video\ffprobe_status;
use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_finaliser;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\upload_settings;
use mod_interactivevideo\local\video\upload_store;
use mod_interactivevideo\local\video\verdict;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\finalise_upload_with_probe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The finalisation of a received upload: measure, judge, record, then keep the file in the draft area or refuse it.
 *
 * The deterministic cases replace ffprobe through the finaliser's constructor or the task's probe(); one case
 * runs the real binary on the video the plugin ships, and is skipped where it is not installed.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(finalise_upload::class)]
#[CoversClass(upload_finaliser::class)]
final class finalise_upload_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var string The bytes of the fixture video; the fake probe never reads them. */
    const BYTES = 'Not a video: the fake probe never reads it, and the size checks do.';

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, who may not bypass a required rule. */
    private $teacher;

    /** @var \stdClass A manager in the course, who may. */
    private $manager;

    /**
     * A course with a teacher and a manager.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->manager = $this->getDataGenerator()->create_and_enrol($this->course, 'manager');
    }

    /**
     * The files in a user's draft area, by item id.
     *
     * @param \stdClass $user The user.
     * @return array Item id => list of stored files.
     */
    private static function drafts(\stdClass $user): array {
        $files = get_file_storage()->get_area_files(\context_user::instance($user->id)->id, 'user', 'draft', false, 'id', false);
        $byitem = [];
        foreach ($files as $file) {
            $byitem[$file->get_itemid()][] = $file;
        }
        return $byitem;
    }

    /**
     * The recorded verdict for a content hash, or null.
     *
     * @param string $contenthash The hash.
     * @return array|null
     */
    private static function probe_verdict(string $contenthash): ?array {
        global $DB;
        $json = $DB->get_field('interactivevideo_videoprobe', 'verdict', ['contenthash' => $contenthash]);
        return $json === false ? null : json_decode($json, true);
    }

    /**
     * A file in the standard is registered in the uploader's draft area, recorded, and the part file goes.
     *
     * @return void
     */
    public function test_a_pass_is_ready_in_the_draft_area(): void {
        $sink = $this->redirectMessages();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $probe = new fake_ffprobe(fake_ffprobe::measurement());

        $state = (new upload_finaliser($probe))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_READY, $state);
        $row = upload_session::get((int) $row->id);
        $this->assertSame('ready', $row->state);
        $this->assertSame(sha1(self::BYTES), $row->contenthash);
        $this->assertSame(0, (int) $row->needsack);
        $drafts = self::drafts($this->teacher);
        $this->assertArrayHasKey((int) $row->draftitemid, $drafts);
        $file = $drafts[(int) $row->draftitemid][0];
        $this->assertSame('lesson.mp4', $file->get_filename());
        $this->assertSame(self::BYTES, $file->get_content());
        $this->assertSame(verdict::PASS, self::probe_verdict($row->contenthash)['outcome']);
        $this->assertSame(self::probe_verdict($row->contenthash), json_decode($row->verdict, true), 'and on the session');
        $this->assertSame([upload_store::part_path((int) $row->id)], $probe->paths);
        $this->assertFileDoesNotExist(upload_store::part_path((int) $row->id));

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame((int) $this->teacher->id, (int) $messages[0]->useridto);
        $this->assertSame('videoupload', $messages[0]->eventtype);
    }

    /**
     * The origin of the bytes on the measurements row: "browser" for a session the browser said it converted,
     * nothing for one it did not, and an origin already recorded is left as it is.
     *
     * @return void
     */
    public function test_a_converted_session_records_the_origin(): void {
        global $DB;
        $this->redirectMessages();
        $plain = $this->received_session($this->teacher, $this->course, self::BYTES);
        $finaliser = new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement()));
        $this->assertSame('ready', $finaliser->finalise((int) $plain->id));
        $this->assertNull($DB->get_field('interactivevideo_videoprobe', 'origin', ['contenthash' => sha1(self::BYTES)]));

        $bytes = 'Converted bytes, which the fake probe never reads.';
        $converted = $this->received_session($this->teacher, $this->course, $bytes);
        $DB->set_field(upload_session::TABLE, 'converted', 1, ['id' => $converted->id]);
        $this->assertSame('ready', $finaliser->finalise((int) $converted->id));
        $this->assertSame(
            probe_store::ORIGIN_BROWSER,
            $DB->get_field('interactivevideo_videoprobe', 'origin', ['contenthash' => sha1($bytes)])
        );

        // The same bytes again, under an origin recorded by something else: the first origin stays.
        $DB->set_field('interactivevideo_videoprobe', 'origin', 'other', ['contenthash' => sha1($bytes)]);
        $again = $this->received_session($this->manager, $this->course, $bytes);
        $DB->set_field(upload_session::TABLE, 'converted', 1, ['id' => $again->id]);
        $this->assertSame('ready', $finaliser->finalise((int) $again->id));
        $this->assertSame('other', $DB->get_field('interactivevideo_videoprobe', 'origin', ['contenthash' => sha1($bytes)]));
    }

    /**
     * A file that fails an informative rule is ready, and waits for the acknowledgement.
     *
     * @return void
     */
    public function test_a_warning_is_ready_and_needs_an_acknowledgement(): void {
        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        $state = (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement(['container' => 'matroska']))))
            ->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_READY, $state);
        $row = upload_session::get((int) $row->id);
        $this->assertSame(1, (int) $row->needsack);
        $this->assertArrayHasKey((int) $row->draftitemid, self::drafts($this->teacher));
        $verdict = self::probe_verdict($row->contenthash);
        $this->assertSame(verdict::WARN, $verdict['outcome']);
    }

    /**
     * A file that fails a required rule is refused for an uploader who may not bypass it: no draft is kept.
     *
     * The control is the same file from a manager, who holds the bypass: it is kept, needing the acknowledgement.
     *
     * @return void
     */
    public function test_a_block_is_refused_without_the_bypass(): void {
        self::set_rule_mode('container', rule_set::MODE_REQUIRED);
        $matroska = fake_ffprobe::measurement(['container' => 'matroska']);
        $sink = $this->redirectMessages();

        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $state = (new upload_finaliser(new fake_ffprobe($matroska)))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_REJECTED, $state);
        $row = upload_session::get((int) $row->id);
        $this->assertSame('blocked', $row->errorcode);
        $this->assertSame(0, (int) $row->draftitemid);
        $this->assertSame([], self::drafts($this->teacher));
        $this->assertFileDoesNotExist(upload_store::part_path((int) $row->id));
        $this->assertSame(verdict::BLOCK, self::probe_verdict(sha1(self::BYTES))['outcome'], 'recorded all the same');
        $this->assertCount(1, $sink->get_messages());

        $row = $this->received_session($this->manager, $this->course, self::BYTES);
        $state = (new upload_finaliser(new fake_ffprobe($matroska)))->finalise((int) $row->id);
        $this->assertSame(upload_session::STATE_READY, $state);
        $this->assertSame(1, (int) upload_session::get((int) $row->id)->needsack);
        $this->assertCount(1, self::drafts($this->manager));
    }

    /**
     * The cap is read from the database, not from a config cache a long-running cron process may hold stale.
     *
     * The cache is warmed with a large cap, then the row is lowered underneath it; the control is the same
     * file finalised under the large cap, which passes.
     *
     * @return void
     */
    public function test_the_cap_is_read_past_a_stale_config_cache(): void {
        global $DB;
        set_config('videomaxbytes', 1000000, 'mod_interactivevideo');
        $probe = new fake_ffprobe(fake_ffprobe::measurement(['size' => 1]));
        $control = $this->received_session($this->manager, $this->course, self::BYTES);
        $this->assertSame(upload_session::STATE_READY, (new upload_finaliser($probe))->finalise((int) $control->id));

        $this->assertSame('1000000', get_config('mod_interactivevideo', 'videomaxbytes'));
        $DB->set_field('config_plugins', 'value', '10', ['plugin' => 'mod_interactivevideo', 'name' => 'videomaxbytes']);
        $this->assertSame('1000000', get_config('mod_interactivevideo', 'videomaxbytes'), 'the precondition: a stale cache');
        $row = $this->received_session($this->manager, $this->course, self::BYTES . ' again');

        $this->assertSame(upload_session::STATE_REJECTED, (new upload_finaliser($probe))->finalise((int) $row->id));
        $this->assertSame(verdict::REASON_TOO_LARGE, upload_session::get((int) $row->id)->errorcode);
    }

    /**
     * A hard limit refuses the file whatever the capability: larger than the cap, judged on the file's own size.
     *
     * The probe claims one byte; the file has more than ten, and the cap is ten.
     *
     * @return void
     */
    public function test_a_reject_is_refused(): void {
        set_config('videomaxbytes', 10, 'mod_interactivevideo');
        $row = $this->received_session($this->manager, $this->course, self::BYTES);

        $state = (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement(['size' => 1]))))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_REJECTED, $state);
        $this->assertSame(verdict::REASON_TOO_LARGE, upload_session::get((int) $row->id)->errorcode);
        $this->assertSame([], self::drafts($this->manager));
        $this->assertSame(strlen(self::BYTES), self::probe_verdict(sha1(self::BYTES))['size']);
    }

    /**
     * A file ffprobe cannot read is refused, and nothing is recorded for it.
     *
     * @return void
     */
    public function test_an_unreadable_file_is_refused(): void {
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        $state = (new upload_finaliser(new fake_ffprobe(null, 'ffprobefailed')))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_REJECTED, $state);
        $this->assertSame(verdict::REASON_UNREADABLE, upload_session::get((int) $row->id)->errorcode);
        $this->assertNull(self::probe_verdict(sha1(self::BYTES)));
        $this->assertFileDoesNotExist(upload_store::part_path((int) $row->id));
    }

    /**
     * A probe that runs out of time once is tried again with a longer timeout, and the file is then judged.
     *
     * Changes that must make it fail: the timeout taken for an unreadable file again (the session is refused),
     * or the retry run with the same timeout (the second recorded timeout equals the first).
     *
     * @return void
     */
    public function test_a_probe_timeout_is_retried_with_a_longer_timeout(): void {
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $probe = new fake_ffprobe(fake_ffprobe::measurement(), 'ffprobetimeout', 1);

        $state = (new upload_finaliser($probe))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_READY, $state);
        $this->assertCount(2, $probe->paths);
        $this->assertEqualsWithDelta(
            ffprobe::DEFAULT_TIMEOUT * upload_finaliser::TIMEOUT_RETRY_FACTOR,
            $probe->timeouts[1],
            0.001
        );
        $this->assertGreaterThan($probe->timeouts[0], $probe->timeouts[1]);
    }

    /**
     * A probe that runs out of time twice refuses the file as unreadable, so the uploader is not left waiting.
     *
     * Control for the retry: the same timeout, but a third call is never made.
     *
     * @return void
     */
    public function test_a_second_probe_timeout_refuses_the_file(): void {
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $probe = new fake_ffprobe(null, 'ffprobetimeout');

        $state = (new upload_finaliser($probe))->finalise((int) $row->id);

        $this->assertSame(upload_session::STATE_REJECTED, $state);
        $this->assertSame(verdict::REASON_UNREADABLE, upload_session::get((int) $row->id)->errorcode);
        $this->assertCount(2, $probe->paths);
    }

    /**
     * An unreadable file is not tried twice: only a timeout is.
     *
     * @return void
     */
    public function test_an_unreadable_file_is_probed_once(): void {
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $probe = new fake_ffprobe(null, 'ffprobefailed');

        (new upload_finaliser($probe))->finalise((int) $row->id);

        $this->assertCount(1, $probe->paths);
    }

    /**
     * A part file that does not hold the announced size is not final: back to uploading, every byte kept.
     *
     * Nothing is measured, refused, deleted or sent; the browser resumes from what the file holds. A missing
     * file goes back to the start the same way.
     *
     * @return void
     */
    public function test_a_short_file_goes_back_to_uploading(): void {
        $sink = $this->redirectMessages();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        file_put_contents(upload_store::writable_part_path((int) $row->id), 'short');
        $probe = new fake_ffprobe(fake_ffprobe::measurement());

        $this->assertSame(upload_session::STATE_UPLOADING, (new upload_finaliser($probe))->finalise((int) $row->id));
        $row = upload_session::get((int) $row->id);
        $this->assertSame('uploading', $row->state);
        $this->assertSame(5, (int) $row->receivedbytes);
        $this->assertSame('', (string) $row->errorcode);
        $this->assertSame('short', file_get_contents(upload_store::part_path((int) $row->id)), 'the bytes are kept');
        $this->assertSame([], $probe->paths);
        $this->assertSame([], self::drafts($this->teacher));
        $this->assertCount(0, $sink->get_messages());

        $gone = $this->received_session($this->teacher, $this->course, 'another file');
        upload_store::delete_part((int) $gone->id);
        $this->assertSame(upload_session::STATE_UPLOADING, (new upload_finaliser($probe))->finalise((int) $gone->id));
        $this->assertSame(0, (int) upload_session::get((int) $gone->id)->receivedbytes);
    }

    /**
     * A failure to record ready deletes the draft just registered and leaves the session for the retry,
     * which registers exactly one.
     *
     * @return void
     */
    public function test_a_failed_ready_update_leaves_no_draft(): void {
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $failing = new class (new fake_ffprobe(fake_ffprobe::measurement())) extends upload_finaliser {
            /**
             * Fail the way a lost database connection would.
             *
             * @param \stdClass $row The session.
             * @return void
             * @throws \dml_write_exception Always.
             */
            protected function mark_ready(\stdClass $row): void {
                throw new \dml_write_exception('forced');
            }
        };

        try {
            $failing->finalise((int) $row->id);
            $this->fail('The forced failure was swallowed.');
        } catch (\dml_write_exception $e) {
            $this->assertStringContainsString('forced', (string) $e->debuginfo);
        }
        $this->assertSame([], self::drafts($this->teacher), 'the registered draft is gone');
        $this->assertSame('processing', upload_session::get((int) $row->id)->state);
        $this->assertFileExists(upload_store::part_path((int) $row->id), 'the retry still has the file');

        $this->assertSame('ready', (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement())))->finalise((int) $row->id));
        $this->assertCount(1, self::drafts($this->teacher));
    }

    /**
     * A missing ffprobe is the server's fault: the task fails to be retried, the session stays processing,
     * and the retry finishes it.
     *
     * @return void
     */
    public function test_a_missing_binary_is_retried(): void {
        // The site has ffprobe, so a node without it fails and leaves the file to a node or a retry that has it.
        fake_ffprobe::detected();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);

        try {
            (new upload_finaliser(new fake_ffprobe(null, 'ffprobemissing')))->finalise((int) $row->id);
            $this->fail('A missing binary was taken for an unreadable file.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $this->assertSame('processing', upload_session::get((int) $row->id)->state);
        $this->assertFileExists(upload_store::part_path((int) $row->id));

        $state = (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement())))->finalise((int) $row->id);
        $this->assertSame(upload_session::STATE_READY, $state);
    }

    /**
     * A second run does nothing: no second draft, no second message, the measurer not called.
     *
     * The first run is what proves the second one could have done something.
     *
     * @return void
     */
    public function test_finalising_twice_is_harmless(): void {
        $sink = $this->redirectMessages();
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        $this->assertSame('ready', (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement())))->finalise((int) $row->id));
        $this->assertCount(1, self::drafts($this->teacher));

        $again = new fake_ffprobe(fake_ffprobe::measurement());
        $this->assertSame('', (new upload_finaliser($again))->finalise((int) $row->id));
        $this->assertSame([], $again->paths);
        $this->assertCount(1, self::drafts($this->teacher));
        $this->assertCount(1, $sink->get_messages());

        // A session that never reached its last chunk is left alone too.
        $partial = $this->start_session($this->teacher, $this->course, 100, 'partial');
        $this->assertSame('', (new upload_finaliser($again))->finalise((int) $partial->id));
        $this->assertSame('created', upload_session::get((int) $partial->id)->state);
    }

    /**
     * The task finalises the session named in its custom data, with the measurer its probe() returns.
     *
     * @return void
     */
    public function test_the_task_runs_the_finaliser(): void {
        $row = $this->received_session($this->teacher, $this->course, self::BYTES);
        finalise_upload_with_probe::$probe = new fake_ffprobe(fake_ffprobe::measurement());
        $task = new finalise_upload_with_probe();
        $task->set_custom_data(['uploadid' => (int) $row->id]);

        $task->execute();

        $this->assertSame('ready', upload_session::get((int) $row->id)->state);
        $this->assertInstanceOf(ffprobe::class, (new \ReflectionMethod(finalise_upload::class, 'probe'))
            ->invoke(new finalise_upload()));
    }

    /**
     * The real ffprobe measures the video the plugin ships, and the file is kept under its own hash.
     *
     * @return void
     */
    public function test_the_real_binary(): void {
        global $CFG, $DB;
        if (!ffprobe::from_config()->is_available()) {
            $this->markTestSkipped('ffprobe is not executable at ' . upload_settings::ffprobe_path()
                . '; install it or set mod_interactivevideo/pathtoffprobe to run this test.');
        }
        $detected = fake_ffprobe::detected_by_the_real_binary();
        $this->assertSame(ffprobe_status::FOUND, $detected['status'], 'the real binary answers its version run');
        $bytes = file_get_contents($CFG->dirroot . '/mod/interactivevideo/sounds/sample.mp4');
        $row = $this->received_session($this->teacher, $this->course, $bytes);
        $task = new finalise_upload();
        $task->set_custom_data(['uploadid' => (int) $row->id]);

        $task->execute();

        $row = upload_session::get((int) $row->id);
        $this->assertSame('ready', $row->state, 'every rule is off by default, so a readable video passes');
        $this->assertSame(sha1($bytes), $row->contenthash);
        $measured = json_decode(
            $DB->get_field('interactivevideo_videoprobe', 'measurements', ['contenthash' => $row->contenthash]),
            true
        );
        $this->assertSame('h264', $measured['videocodec']);
        $this->assertSame(strlen($bytes), $measured['size']);
        $this->assertSame($bytes, self::drafts($this->teacher)[(int) $row->draftitemid][0]->get_content());
    }
}
