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

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Parsing recorded ffprobe output, and running the binary.
 *
 * The fixtures under tests/fixtures/ffprobe/ have the shape ffprobe 7 prints for
 * -v error -print_format json -show_format -show_streams: an Android phone's portrait recording (H.264
 * High 720p30 stored landscape with a display matrix), an iPhone's HDR HEVC recording in a QuickTime
 * file with a metadata track, and a screen recording with no audio.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(ffprobe::class)]
#[CoversClass(measurement::class)]
final class ffprobe_test extends \advanced_testcase {
    /**
     * A recorded ffprobe output, decoded.
     *
     * @param string $name The fixture's file name without .json.
     * @return array
     */
    private static function fixture(string $name): array {
        global $CFG;
        $json = file_get_contents($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/ffprobe/' . $name . '.json');
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The phone recording: rotation from the display matrix, so it displays portrait; H.264 High 3.1, AAC-LC.
     *
     * @return void
     */
    public function test_a_rotated_phone_recording(): void {
        $m = ffprobe::parse(self::fixture('phone_h264_720p30_rotated'), true);

        $this->assertSame('mp4', $m->container);
        $this->assertSame('h264', $m->videocodec);
        $this->assertSame('high', $m->profile);
        $this->assertSame(3.1, $m->level);
        $this->assertSame(8, $m->bitdepth);
        $this->assertSame('4:2:0', $m->chroma);
        $this->assertSame([1280, 720], [$m->codedwidth, $m->codedheight]);
        $this->assertSame(90, $m->rotation);
        $this->assertSame([720, 1280], [$m->displaywidth, $m->displayheight]);
        $this->assertSame([720, 1280], [$m->short_side(), $m->long_side()]);
        $this->assertEqualsWithDelta(30.0, $m->fps, 0.01);
        $this->assertEqualsWithDelta(120.007, $m->duration, 0.0001);
        $this->assertSame(37869254, $m->size);
        $this->assertSame((int) round(37869254 * 8 / 120.007), $m->totalbitrate);
        $this->assertSame('aac-lc', $m->audiocodec);
        $this->assertSame(2, $m->audiochannels);
        $this->assertSame(128012, $m->audiobitrate);
        $this->assertTrue($m->indexfirst);

        // In the standard: the 720p30 row, every rule required.
        $values = rule_set::defaults()->to_array();
        $values['modes'] = array_fill_keys(rule_set::RULES, rule_set::MODE_REQUIRED);
        $verdict = evaluator::evaluate($m, rule_set::from_array($values), upload_settings::DEFAULT_MAX_BYTES);
        $this->assertSame(verdict::PASS, $verdict->outcome);
        $this->assertSame('720p30', $verdict->rowname);
    }

    /**
     * The iPhone recording: QuickTime by its brand, HEVC Main 10 at level 4.1, 10-bit, the data track ignored.
     *
     * @return void
     */
    public function test_an_iphone_hevc_recording(): void {
        $m = ffprobe::parse(self::fixture('iphone_hevc_1080p30'), null);

        $this->assertSame('mov', $m->container);
        $this->assertSame('hevc', $m->videocodec);
        $this->assertSame('main 10', $m->profile);
        $this->assertSame(4.1, $m->level);
        $this->assertSame(10, $m->bitdepth);
        $this->assertSame('4:2:0', $m->chroma);
        $this->assertSame(0, $m->rotation);
        $this->assertSame([1920, 1080], [$m->displaywidth, $m->displayheight]);
        $this->assertSame(30.0, $m->fps);
        $this->assertSame('aac-lc', $m->audiocodec);
        $this->assertSame(2, $m->audiochannels);
        $this->assertNull($m->indexfirst);
        $this->assertSame(9961, (int) round($m->totalbitrate / 1000));
    }

    /**
     * The screen recording: no audio track, so the audio fields stay empty; H.264 Main 4.2 at 60 fps.
     *
     * @return void
     */
    public function test_a_recording_without_audio(): void {
        $m = ffprobe::parse(self::fixture('screen_h264_1080p60_noaudio'), false);

        $this->assertSame('h264', $m->videocodec);
        $this->assertSame('main', $m->profile);
        $this->assertSame(4.2, $m->level);
        $this->assertSame(60.0, $m->fps);
        $this->assertFalse($m->has_audio());
        $this->assertSame('', $m->audiocodec);
        $this->assertSame(0, $m->audiochannels);
        $this->assertFalse($m->indexfirst);
        $this->assertTrue($m->is_readable());
    }

    /**
     * An output with no video stream gives a measurement that is not readable; cover art is not video.
     *
     * The control is the same output with the cover art's flag cleared: then it is the video.
     *
     * @return void
     */
    public function test_no_video_is_unreadable(): void {
        $data = self::fixture('phone_h264_720p30_rotated');
        $data['streams'][0]['disposition']['attached_pic'] = 1;
        $this->assertFalse(ffprobe::parse($data, null)->is_readable());

        $data['streams'][0]['disposition']['attached_pic'] = 0;
        $this->assertTrue(ffprobe::parse($data, null)->is_readable());

        $this->assertFalse(ffprobe::parse([], null)->is_readable());
    }

    /**
     * Older ffprobe reports the rotation as a clockwise tag instead of side data.
     *
     * @return void
     */
    public function test_the_rotate_tag_of_older_ffprobe(): void {
        $data = self::fixture('phone_h264_720p30_rotated');
        unset($data['streams'][0]['side_data_list']);
        $this->assertSame(0, ffprobe::parse($data, null)->rotation);

        $data['streams'][0]['tags']['rotate'] = '90';
        $m = ffprobe::parse($data, null);
        $this->assertSame(90, $m->rotation);
        $this->assertSame([720, 1280], [$m->displaywidth, $m->displayheight]);
    }

    /**
     * The command is an argument array that holds ffprobe to the file protocol, the two demuxers and a file: input.
     *
     * Each assertion names one argument whose removal would let an uploaded playlist open other files or the network.
     *
     * @return void
     */
    public function test_the_command_is_a_restricted_argument_array(): void {
        $runner = new class ('/usr/bin/ffprobe') extends ffprobe {
            /**
             * Expose the protected builder.
             *
             * @param string $path The file.
             * @return array
             */
            public function build(string $path): array {
                return $this->command($path);
            }
        };

        $command = $runner->build('/tmp/upload.mp4');

        $this->assertIsArray($command);
        $this->assertSame('/usr/bin/ffprobe', $command[0]);
        $value = fn(string $flag) => $command[array_search($flag, $command, true) + 1] ?? null;
        $this->assertContains('-protocol_whitelist', $command);
        $this->assertSame('file', $value('-protocol_whitelist'));
        $this->assertContains('-format_whitelist', $command);
        $this->assertSame('mov,matroska', $value('-format_whitelist'));
        $this->assertSame('file:/tmp/upload.mp4', $value('-i'));
    }

    /**
     * A pixel format that is not known to be 8-bit has an unknown bit depth, not 8.
     *
     * The control is yuv420p, which is 8; rgb48le is 16 bits per component and must not read as 8.
     *
     * @return void
     */
    public function test_an_unmatched_pixel_format_has_an_unknown_bit_depth(): void {
        $data = self::fixture('phone_h264_720p30_rotated');
        unset($data['streams'][0]['bits_per_raw_sample']);
        $this->assertSame(8, ffprobe::parse($data, null)->bitdepth);

        $data['streams'][0]['pix_fmt'] = 'rgb48le';
        $this->assertSame(0, ffprobe::parse($data, null)->bitdepth);
    }

    /**
     * The smaller positive duration of the container and the video stream wins, so the bitrate cannot be lowered.
     *
     * The control is the unchanged fixture, whose two durations agree; and a stream duration above the
     * container's leaves the container's.
     *
     * @return void
     */
    public function test_an_inflated_container_duration_does_not_lower_the_bitrate(): void {
        $data = self::fixture('phone_h264_720p30_rotated');
        $honest = ffprobe::parse($data, null);

        $data['format']['duration'] = (string) (2 * (float) $data['streams'][0]['duration']);
        $inflated = ffprobe::parse($data, null);
        $this->assertEqualsWithDelta((float) $honest->duration, $inflated->duration, 0.001);
        $this->assertSame($honest->totalbitrate, $inflated->totalbitrate);

        $data = self::fixture('phone_h264_720p30_rotated');
        $data['streams'][0]['duration'] = '999';
        $this->assertSame($honest->duration, ffprobe::parse($data, null)->duration);

        unset($data['format']['duration']);
        $this->assertSame(999.0, ffprobe::parse($data, null)->duration);
    }

    /**
     * The real binary measures the file the plugin ships for its autoplay probe.
     *
     * Skipped where pathtoffprobe (or its default) is not executable; the CI images carry ffprobe.
     *
     * @return void
     */
    public function test_the_real_binary(): void {
        global $CFG;
        $this->resetAfterTest();

        $runner = ffprobe::from_config();
        if (!$runner->is_available()) {
            $this->markTestSkipped('ffprobe is not executable at ' . upload_settings::ffprobe_path()
                . '; install it or set mod_interactivevideo/pathtoffprobe to run this test.');
        }
        $m = $runner->probe($CFG->dirroot . '/mod/interactivevideo/sounds/sample.mp4');

        $this->assertSame('mp4', $m->container);
        $this->assertSame('h264', $m->videocodec);
        $this->assertSame([852, 480], [$m->displaywidth, $m->displayheight]);
        $this->assertStringStartsWith('aac', $m->audiocodec);
        $this->assertGreaterThan(0, $m->duration);
        $this->assertSame(15739, $m->size);
        $this->assertFalse($m->indexfirst);
    }

    /**
     * A missing binary is named in the error, before anything is started.
     *
     * @return void
     */
    public function test_a_missing_binary(): void {
        $runner = new ffprobe(make_request_directory() . '/ffprobe');

        $this->assertFalse($runner->is_available());
        try {
            $runner->run('/dev/null');
            $this->fail('A missing binary was run.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
    }

    /**
     * Output that is not JSON is an error of its own.
     *
     * @return void
     */
    public function test_output_that_is_not_json(): void {
        $runner = $this->fake_runner(['/bin/echo', 'not json'], 10);
        try {
            $runner->run('/dev/null');
            $this->fail('Non-JSON output was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobenotjson', $e->errorcode);
        }
    }

    /**
     * A non-zero exit is a failure even when something was printed.
     *
     * @return void
     */
    public function test_a_failing_binary(): void {
        $runner = $this->fake_runner(['/bin/sh', '-c', 'echo "{}"; echo "Invalid data found" >&2; exit 1'], 10);
        try {
            $runner->run('/dev/null');
            $this->fail('A failing run was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobefailed', $e->errorcode);
            $this->assertStringContainsString('Invalid data found', $e->debuginfo);
        }

        // The control: the same output with a zero exit is decoded.
        $this->assertSame([], $this->fake_runner(['/bin/sh', '-c', 'echo "{}"'], 10)->run('/dev/null'));
    }

    /**
     * A process that hangs is killed at the timeout.
     *
     * @return void
     */
    public function test_a_hanging_binary_times_out(): void {
        $runner = $this->fake_runner(['/bin/sleep', '20'], 0.5);
        $start = microtime(true);
        try {
            $runner->run('/dev/null');
            $this->fail('A hanging run returned.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobetimeout', $e->errorcode);
        }
        $this->assertLessThan(5, microtime(true) - $start);
    }

    /**
     * A runner whose command is replaced, to exercise the process handling without ffprobe.
     *
     * The binary given is /bin/sh, so the availability check passes wherever a shell exists.
     *
     * @param array $command The command to run instead of ffprobe.
     * @param float $timeout Seconds.
     * @return ffprobe
     */
    private function fake_runner(array $command, float $timeout): ffprobe {
        return new class ($command, $timeout) extends ffprobe {
            /** @var array The command run instead of ffprobe. */
            private array $fake;

            /**
             * Set up the fake.
             *
             * @param array $command The command.
             * @param float $timeout Seconds.
             */
            public function __construct(array $command, float $timeout) {
                parent::__construct('/bin/sh', $timeout);
                $this->fake = $command;
            }

            /**
             * The replaced command.
             *
             * @param string $path Ignored.
             * @return array
             */
            protected function command(string $path): array {
                return $this->fake;
            }
        };
    }
}
