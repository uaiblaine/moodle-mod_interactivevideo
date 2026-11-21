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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The HandBrake presets follow the rows in force, so a file encoded with one meets its row.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(handbrake_preset::class)]
final class handbrake_preset_test extends \advanced_testcase {
    /**
     * The default rows, one per class of the standard, with the settings of docs/video-upload-pipeline.md, section 2.
     *
     * @return array
     */
    public static function default_rows(): array {
        return [
            '720p30' => ['720p30', 1280, '3.1', '30', 2500, 120],
            '720p60' => ['720p60', 1280, '3.2', '60', 3500, 240],
            '1080p30' => ['1080p30', 1920, '4.0', '30', 4500, 120],
            '1080p60' => ['1080p60', 1920, '4.2', '60', 6000, 240],
        ];
    }

    /**
     * Each default row's preset carries the box, level, frame rate, rate cap and keyframe interval of its class.
     *
     * @param string $row The row's name.
     * @param int $box The side of the square box the picture is scaled into.
     * @param string $level The H.264 level.
     * @param string $fps The peak frame rate.
     * @param int $maxrate The VBV maximum rate.
     * @param int $keyint The keyframe interval in frames.
     * @return void
     */
    #[DataProvider('default_rows')]
    public function test_each_default_row(string $row, int $box, string $level, string $fps, int $maxrate, int $keyint): void {
        $this->resetAfterTest();
        $package = handbrake_preset::package(rule_set::defaults(), 'Site', $row);

        $this->assertSame(handbrake_preset::VERSION_MAJOR, $package['VersionMajor']);
        $this->assertCount(1, $package['PresetList']);
        $preset = $package['PresetList'][0];
        $this->assertSame("Site {$row}", $preset['PresetName']);
        $this->assertSame([$box, $box], [$preset['PictureWidth'], $preset['PictureHeight']]);
        $this->assertTrue($preset['PictureUseMaximumSize']);
        $this->assertFalse($preset['PictureAllowUpscaling']);
        $this->assertSame('x264', $preset['VideoEncoder']);
        $this->assertSame('high', $preset['VideoProfile']);
        $this->assertSame($level, $preset['VideoLevel']);
        $this->assertSame($fps, $preset['VideoFramerate']);
        $this->assertSame('pfr', $preset['VideoFramerateMode']);
        $options = "vbv-maxrate={$maxrate}:vbv-bufsize=" . (2 * $maxrate) . ":keyint={$keyint}";
        $this->assertSame($options, $preset['VideoOptionExtra']);
        $this->assertSame('mp4', $preset['FileFormat']);
        $this->assertTrue($preset['Optimize'], 'the index first, which the indexfirst rule requires');
        $this->assertSame(2, $preset['PictureCropMode']);
        $this->assertSame('aac', $preset['AudioList'][0]['AudioEncoder']);
        $this->assertSame('stereo', $preset['AudioList'][0]['AudioMixdown']);
    }

    /**
     * Every subtitle track passes through, none burned in: "all" with an empty language list, which HandBrake reads as
     * any language (libhb/preset.c), and no burn-in behaviour, so a tx3g track stays a tx3g track the player reads.
     *
     * @return void
     */
    public function test_subtitles_pass_through(): void {
        $this->resetAfterTest();
        foreach (handbrake_preset::package(rule_set::defaults(), 'Site')['PresetList'] as $preset) {
            $this->assertSame('all', $preset['SubtitleTrackSelectionBehavior'], $preset['PresetName']);
            $this->assertSame([], $preset['SubtitleLanguageList']);
            $this->assertSame('none', $preset['SubtitleBurnBehavior']);
            $this->assertFalse($preset['SubtitleBurnDVDSub']);
            $this->assertFalse($preset['SubtitleBurnBDSub']);
            $this->assertFalse($preset['SubtitleAddForeignAudioSearch']);
        }
    }

    /**
     * The rate cap plus the audio stays under the row's ceiling, which counts both.
     *
     * @return void
     */
    public function test_the_cap_and_the_audio_fit_the_ceiling(): void {
        $this->resetAfterTest();
        $rules = rule_set::defaults();
        foreach (handbrake_preset::package($rules, 'Site')['PresetList'] as $i => $preset) {
            preg_match('/vbv-maxrate=(\d+)/', $preset['VideoOptionExtra'], $match);
            $total = (int) $match[1] + $preset['AudioList'][0]['AudioBitrate'];
            $this->assertLessThan((int) $rules->rows[$i]['maxbitrate'], $total, $preset['PresetName']);
        }
    }

    /**
     * A row whose ceiling leaves the video less than the floor gets no preset, rather than one above the ceiling.
     *
     * @return void
     */
    public function test_a_ceiling_below_the_floor_gets_no_preset(): void {
        $this->resetAfterTest();
        $row = rule_set::defaults()->rows[0];
        $room = handbrake_preset::MIN_VIDEO_KBPS + handbrake_preset::AUDIO_KBPS_STEREO + handbrake_preset::MARGIN_KBPS;

        $this->assertNull(handbrake_preset::preset(array_merge($row, ['maxbitrate' => 350]), 'Site'));
        $this->assertNull(handbrake_preset::preset(array_merge($row, ['maxbitrate' => $room - 1]), 'Site'));
        $atfloor = handbrake_preset::preset(array_merge($row, ['maxbitrate' => $room]), 'Site');
        $this->assertNotNull($atfloor, 'the control: a ceiling with room for the floor has a preset');
        $this->assertStringStartsWith('vbv-maxrate=' . handbrake_preset::MIN_VIDEO_KBPS . ':', $atfloor['VideoOptionExtra']);
    }

    /**
     * Without a row named, the package holds every row in order; a name no row carries gives an empty list.
     *
     * @return void
     */
    public function test_the_row_filter(): void {
        $this->resetAfterTest();
        $all = handbrake_preset::package(rule_set::defaults(), 'Site');
        $names = ['Site 720p30', 'Site 720p60', 'Site 1080p30', 'Site 1080p60'];
        $this->assertSame($names, array_column($all['PresetList'], 'PresetName'));
        $this->assertSame([], handbrake_preset::package(rule_set::defaults(), 'Site', '480p')['PresetList']);
    }

    /**
     * A row HandBrake cannot meet gets no preset; one it can meet another way gets the encoder and mixdown it allows.
     *
     * @return void
     */
    public function test_rows_outside_what_handbrake_makes(): void {
        $this->resetAfterTest();
        $row = rule_set::defaults()->rows[0];

        $vp9 = array_merge($row, ['videocodecs' => ['vp9']]);
        $this->assertNull(handbrake_preset::preset($vp9, 'Site'));
        $mov = array_merge($row, ['containers' => ['mov']]);
        $this->assertNull(handbrake_preset::preset($mov, 'Site'));
        $opus = array_merge($row, ['audiocodecs' => ['opus']]);
        $this->assertNull(handbrake_preset::preset($opus, 'Site'));
        $this->assertNotNull(handbrake_preset::preset($row, 'Site'), 'the control: the unchanged row has a preset');

        $hevc = handbrake_preset::preset(array_merge($row, ['videocodecs' => ['hevc']]), 'Site');
        $this->assertSame(['x265', 'main', 'auto'], [$hevc['VideoEncoder'], $hevc['VideoProfile'], $hevc['VideoLevel']]);
        $main = handbrake_preset::preset(array_merge($row, ['videoprofiles' => ['baseline', 'main']]), 'Site');
        $this->assertSame('main', $main['VideoProfile']);

        $mono = handbrake_preset::preset(array_merge($row, ['maxaudiochannels' => 1]), 'Site');
        $this->assertSame('mono', $mono['AudioList'][0]['AudioMixdown']);
        $this->assertSame(handbrake_preset::AUDIO_KBPS_MONO, $mono['AudioList'][0]['AudioBitrate']);
        $this->assertStringStartsWith('vbv-maxrate=2532:', $mono['VideoOptionExtra']);
    }

    /**
     * A row's maximum frame rate becomes the highest peak HandBrake offers at or below it.
     *
     * @return void
     */
    public function test_the_peak_frame_rate(): void {
        $this->resetAfterTest();
        $row = rule_set::defaults()->rows[0];
        $this->assertSame('25', handbrake_preset::preset(array_merge($row, ['maxfps' => 25]), 'Site')['VideoFramerate']);
        $twentynine = handbrake_preset::preset(array_merge($row, ['maxfps' => 29]), 'Site');
        $this->assertSame('25', $twentynine['VideoFramerate']);
        $this->assertStringEndsWith(':keyint=100', $twentynine['VideoOptionExtra'], 'four seconds at the peak rate');
        $this->assertNull(handbrake_preset::preset(array_merge($row, ['maxfps' => 4]), 'Site'));
    }

    /**
     * The level holds a portrait picture as it holds the landscape one, and rises with the frame rate.
     *
     * @return void
     */
    public function test_the_level(): void {
        $this->assertSame('3.1', handbrake_preset::h264_level(1280, 720, 30));
        $this->assertSame('3.1', handbrake_preset::h264_level(720, 1280, 30));
        $this->assertSame('5.1', handbrake_preset::h264_level(3840, 2160, 30));
        $this->assertSame('auto', handbrake_preset::h264_level(7680, 4320, 60));
    }
}
