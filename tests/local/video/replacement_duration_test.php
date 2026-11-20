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

use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * Replacing an activity's video keeps its duration (docs/video-upload-pipeline.md, 3.5): the save guard's duration
 * rule, reached through interactivevideo_update_instance() as the form's save reaches it.
 *
 * Every refusal has its control: the same replacement accepted once the interactions are gone, or within the
 * second the rule allows.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(save_guard::class)]
#[CoversFunction('interactivevideo_update_instance')]
final class replacement_duration_test extends \advanced_testcase {
    use video_upload_fixtures;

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
     * Upload some bytes the way the page does and finalise them, with a duration: a ready session with a draft.
     *
     * @param string $bytes The file's content.
     * @param float $duration The duration the fake ffprobe reports.
     * @return int The draft item id.
     */
    private function upload(string $bytes, float $duration): int {
        $row = $this->received_session($this->teacher, $this->course, $bytes);
        (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement(['duration' => $duration]))))->finalise((int) $row->id);
        $row = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_READY, $row->state);
        return (int) $row->draftitemid;
    }

    /**
     * An activity whose video is the given bytes, with an interaction when asked.
     *
     * @param string $bytes The video.
     * @param float $duration Its duration.
     * @param bool $interaction Whether to place an interaction on its timeline.
     * @return \stdClass The activity, with cmid.
     */
    private function activity(string $bytes, float $duration, bool $interaction): \stdClass {
        $draftitemid = $this->upload($bytes, $duration);
        $this->setUser($this->teacher);
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'source' => 'file',
            'video' => $draftitemid,
            'videourl' => '',
            'type' => 'html5video',
            'endtime' => $duration,
        ]);
        if ($interaction) {
            $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item($instance, ['timestamp' => 30]);
        }
        return $instance;
    }

    /**
     * Save the activity's form with a new draft, as the teacher.
     *
     * @param \stdClass $instance The activity.
     * @param int $draftitemid The form's video field.
     * @return void
     */
    private function replace(\stdClass $instance, int $draftitemid): void {
        global $DB;
        $this->setUser($this->teacher);
        $data = $DB->get_record('interactivevideo', ['id' => $instance->id], '*', MUST_EXIST);
        $data->instance = $data->id;
        $data->coursemodule = $instance->cmid;
        $data->endscreentext = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0];
        $data->posterimagefile = 0;
        $data->source = 'file';
        $data->video = $draftitemid;
        $this->assertTrue(interactivevideo_update_instance($data));
    }

    /**
     * Save the activity's form with a video link instead of its file, as the teacher: core's path empties the video
     * area and keeps the interactions.
     *
     * @param \stdClass $instance The activity.
     * @return void
     */
    private function to_url(\stdClass $instance): void {
        global $DB;
        $this->setUser($this->teacher);
        $data = $DB->get_record('interactivevideo', ['id' => $instance->id], '*', MUST_EXIST);
        $data->instance = $data->id;
        $data->coursemodule = $instance->cmid;
        $data->endscreentext = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0];
        $data->posterimagefile = 0;
        $data->source = 'url';
        $data->videourl = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
        $data->type = 'yt';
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
     * Assert a save is refused with a code, and return the message.
     *
     * @param string $errorcode The code.
     * @param callable $save What saves.
     * @return string The exception's message.
     */
    private function assert_refused(string $errorcode, callable $save): string {
        try {
            $save();
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
            return $e->getMessage();
        }
        $this->fail('the save was not refused');
    }

    /**
     * A replacement within one second of the old duration saves.
     *
     * @return void
     */
    public function test_within_one_second_saves(): void {
        $instance = $this->activity('old bytes', 600, true);

        $this->replace($instance, $this->upload('new encoding', 600.8));

        $this->assertSame([sha1('new encoding')], $this->video_hashes($instance));
    }

    /**
     * Beyond one second, an activity with interactions refuses the replacement and says both durations; the form's
     * check says the same. The control: the same replacement once the interactions are gone.
     *
     * @return void
     */
    public function test_beyond_one_second_is_refused_with_interactions(): void {
        global $DB, $USER;
        $instance = $this->activity('old bytes', 600, true);
        $draftitemid = $this->upload('re-edited bytes', 601.5);

        $message = $this->assert_refused(save_guard::DURATION_CHANGED, fn() => $this->replace($instance, $draftitemid));
        $this->assertStringContainsString('10:01.5', $message);
        $this->assertStringContainsString('10:00.0', $message);
        $this->assertSame([sha1('old bytes')], $this->video_hashes($instance), 'the refusal moved nothing');

        $held = save_guard::held_hashes(\context_module::instance($instance->cmid), 'mod_interactivevideo', 'video', 0);
        [$refusal, , $detail] = save_guard::decide(
            (int) $USER->id,
            (int) $this->course->id,
            $draftitemid,
            $held,
            (int) $instance->id
        );
        $this->assertSame(save_guard::DURATION_CHANGED, $refusal);
        $this->assertStringContainsString('10:01.5', save_guard::message($refusal, $detail));
        $this->assertNull(
            save_guard::check((int) $USER->id, (int) $this->course->id, $draftitemid, $held),
            'without the activity the rule does not apply: a new activity or a flexbook item'
        );

        $DB->delete_records('interactivevideo_items', ['annotationid' => $instance->id]);
        $this->replace($instance, $draftitemid);
        $this->assertSame([sha1('re-edited bytes')], $this->video_hashes($instance));
    }

    /**
     * An activity without interactions on its timeline changes its video freely; an interaction without a timeline
     * position does not count.
     *
     * @return void
     */
    public function test_free_without_interactions(): void {
        $instance = $this->activity('old bytes', 600, false);
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item($instance, ['timestamp' => -1]);

        $this->replace($instance, $this->upload('another lesson', 1800));

        $this->assertSame([sha1('another lesson')], $this->video_hashes($instance));
    }

    /**
     * An old video never measured: the window and the last interaction stand in for its duration.
     *
     * @return void
     */
    public function test_an_unmeasured_old_video_falls_back_to_the_window(): void {
        global $DB;
        $instance = $this->activity('old bytes', 600, true);
        $DB->delete_records(probe_store::TABLE, ['contenthash' => sha1('old bytes')]);
        $DB->set_field('interactivevideo', 'endtime', 120, ['id' => $instance->id]);

        $short = $this->upload('short bytes', 90);
        $message = $this->assert_refused(save_guard::DURATION_SHORT, fn() => $this->replace($instance, $short));
        $this->assertStringContainsString('2:00.0', $message);
        $this->assertSame([sha1('old bytes')], $this->video_hashes($instance));

        // The control: a video that reaches the window's end, within the second.
        $this->replace($instance, $this->upload('long enough bytes', 119.5));
        $this->assertSame([sha1('long enough bytes')], $this->video_hashes($instance));
    }

    /**
     * Going through a video link and back to a file does not escape the rule: the area is empty then, so the window
     * and the last interaction stand in for the old duration.
     *
     * @return void
     */
    public function test_a_url_round_trip_keeps_the_rule(): void {
        global $DB;
        $instance = $this->activity('old bytes', 600, true);
        $this->to_url($instance);
        $this->assertSame([], $this->video_hashes($instance), 'the link emptied the video area');
        $this->assertTrue($DB->record_exists('interactivevideo_items', ['annotationid' => $instance->id]));

        $short = $this->upload('short bytes', 90);
        $message = $this->assert_refused(save_guard::DURATION_SHORT, fn() => $this->replace($instance, $short));
        $this->assertStringContainsString('10:00.0', $message);
        $this->assertSame([], $this->video_hashes($instance));

        // The control: a file that reaches the window's end.
        $this->replace($instance, $this->upload('same length bytes', 600));
        $this->assertSame([sha1('same length bytes')], $this->video_hashes($instance));
    }

    /**
     * A replacement whose own duration is unknown cannot be compared, and is refused under interactions.
     *
     * @return void
     */
    public function test_an_unmeasured_new_video_is_refused(): void {
        global $DB;
        $instance = $this->activity('old bytes', 600, true);
        $draftitemid = $this->upload('new bytes', 600);
        $DB->delete_records(probe_store::TABLE, ['contenthash' => sha1('new bytes')]);

        $this->assert_refused(save_guard::DURATION_UNKNOWN, fn() => $this->replace($instance, $draftitemid));
        $this->assertSame([sha1('old bytes')], $this->video_hashes($instance));
    }
}
