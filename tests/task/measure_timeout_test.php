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

require_once(__DIR__ . '/../fixtures/fake_ffprobe.php');

use mod_interactivevideo\local\video\caption_probe;
use mod_interactivevideo\local\video\ffprobe;
use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\verdict;
use mod_interactivevideo\local\video\video_measurer;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * An ffprobe timeout while measuring existing videos is an error to try again, not a reject; and ffprobe runs on one
 * thread.
 *
 * None of these tests needs the ffprobe binary: the measurer is given a fake, and the command is only built.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(video_measurer::class)]
#[CoversClass(ffprobe::class)]
#[CoversClass(caption_probe::class)]
final class measure_timeout_test extends \advanced_testcase {
    /**
     * An activity with a file of the given bytes in its video area and no measurement.
     *
     * @param \stdClass $course The course.
     * @param string $bytes The video's bytes.
     * @return void
     */
    private function activity_video(\stdClass $course, string $bytes): void {
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($instance->cmid)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'video',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'lesson.mp4',
        ], $bytes);
    }

    /**
     * The stored outcome of some bytes.
     *
     * @param string $bytes The bytes.
     * @return string|false
     */
    private static function outcome(string $bytes) {
        global $DB;
        return $DB->get_field(probe_store::TABLE, 'outcome', ['contenthash' => sha1($bytes)]);
    }

    /**
     * A timeout records an error row, which the next batch past the cut-off measures; the control is a file ffprobe
     * fails to read, recorded as a reject for an unreadable video.
     *
     * @return void
     */
    public function test_a_timeout_is_an_error_to_retry(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        fake_ffprobe::detected();
        $course = $this->getDataGenerator()->create_course();

        $this->activity_video($course, 'slow bytes');
        $counts = (new video_measurer(new fake_ffprobe(null, 'ffprobetimeout')))->measure_batch(0);
        $this->assertSame([0, 1], [$counts['unreadable'], $counts['failed']]);
        $this->assertSame(probe_store::OUTCOME_ERROR, self::outcome('slow bytes'));

        $retry = (new video_measurer(new fake_ffprobe(fake_ffprobe::measurement())))->measure_batch(time() + 1);
        $this->assertSame(1, $retry['measured']);
        $this->assertSame(verdict::PASS, self::outcome('slow bytes'), 'measured on the retry');

        $this->activity_video($course, 'unreadable bytes');
        $counts = (new video_measurer(new fake_ffprobe(null, 'ffprobefailed')))->measure_batch(0);
        $this->assertSame([1, 0], [$counts['unreadable'], $counts['failed']]);
        $this->assertSame(verdict::REJECT, self::outcome('unreadable bytes'));
    }

    /**
     * Both ffprobe commands, the measurement's and the captions', ask for one thread, as an option of the input.
     *
     * @return void
     */
    public function test_ffprobe_runs_on_one_thread(): void {
        $measure = new class ('/usr/bin/ffprobe') extends ffprobe {
            /**
             * Expose the protected builder.
             *
             * @return array
             */
            public function build(): array {
                return $this->command('/tmp/upload.mp4');
            }
        };
        $captions = new class ('/usr/bin/ffprobe') extends caption_probe {
            /**
             * Expose the protected builder.
             *
             * @return array
             */
            public function build(): array {
                $this->selector = 's';
                return $this->command('/tmp/upload.mp4');
            }
        };
        foreach ([$measure->build(), $captions->build()] as $command) {
            $threads = array_search('-threads', $command, true);
            $this->assertNotFalse($threads);
            $this->assertSame('1', $command[$threads + 1]);
            $this->assertLessThan(array_search('-i', $command, true), $threads, 'before the input it applies to');
        }
    }
}
