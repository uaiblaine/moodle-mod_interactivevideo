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

/**
 * HandBrake presets built from the accepted-format rows in force.
 *
 * One preset per row that HandBrake can produce within the row: an MP4 container, H.264 (x264) or else H.265 (x265)
 * video, and AAC-LC audio. A file encoded with a row's preset meets that row by construction: the picture is scaled
 * down into a square box of the row's long side, so a landscape and a portrait source both come out within the
 * row's long and short sides (a square source keeps its short side up to the long side, the one case it misses);
 * the frame rate is capped at the row's maximum and never converted upwards; constant quality is capped by a VBV
 * maximum rate below the row's average-bitrate ceiling, which counts video and audio together; the index is
 * written first ("Web optimized"); a keyframe every four seconds, since the player seeks to interaction times.
 *
 * The package declares preset version 59.0.0, HandBrake 1.9's: 1.9 imports it as it is, and 1.10 and later run
 * their own upgrade steps over it, none of which changes a value set here. A version newer than the application's
 * is refused on import, which is why it is not the newest one.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class handbrake_preset {
    /** @var int The preset format's major version the package declares (HandBrake 1.9). */
    const VERSION_MAJOR = 59;

    /** @var int Audio bitrate in kbps for stereo; mono takes {@see self::AUDIO_KBPS_MONO}. */
    const AUDIO_KBPS_STEREO = 96;

    /** @var int Audio bitrate in kbps for mono. */
    const AUDIO_KBPS_MONO = 64;

    /** @var int What the VBV maximum rate leaves below a row's ceiling besides the audio, in kbps (container, peaks). */
    const MARGIN_KBPS = 104;

    /** @var int The lowest VBV maximum rate a preset is given, in kbps; a row with less room gets no preset. */
    const MIN_VIDEO_KBPS = 300;

    /** @var int Seconds between keyframes. */
    const KEYFRAME_SECONDS = 4;

    /** @var array The frame rates HandBrake offers as a peak, lowest first (libhb/common.c, hb_video_rates). */
    const FRAME_RATES = ['5', '10', '12', '15', '23.976', '24', '25', '29.97', '30', '48', '50', '59.94', '60', '72', '75',
        '90', '100', '120'];

    /**
     * @var array H.264 levels, lowest first: level => [max frame size, max macroblocks per second] (ITU-T H.264,
     *     table A-1). The bitrate limits are far above every row's ceiling and are not checked.
     */
    const H264_LEVELS = [
        '3.0' => [1620, 40500],
        '3.1' => [3600, 108000],
        '3.2' => [5120, 216000],
        '4.0' => [8192, 245760],
        '4.1' => [8192, 245760],
        '4.2' => [8704, 522240],
        '5.0' => [22080, 589824],
        '5.1' => [36864, 983040],
        '5.2' => [36864, 2073600],
    ];

    /**
     * The package HandBrake imports: one preset per producible row, or only the row named.
     *
     * @param rule_set $rules The rules in force.
     * @param string $sitename The site's short name, which starts each preset's name.
     * @param string|null $rowname Only this row (its name as stored), or every row.
     * @return array The package, ready for json_encode(); its PresetList is empty when no row can be produced.
     */
    public static function package(rule_set $rules, string $sitename, ?string $rowname = null): array {
        $presets = [];
        foreach ($rules->rows as $row) {
            if ($rowname !== null && (string) $row['name'] !== $rowname) {
                continue;
            }
            $preset = self::preset($row, $sitename);
            if ($preset !== null) {
                $presets[] = $preset;
            }
        }
        return [
            'PresetList' => $presets,
            'VersionMajor' => self::VERSION_MAJOR,
            'VersionMicro' => 0,
            'VersionMinor' => 0,
        ];
    }

    /**
     * One row's preset, or null when HandBrake cannot produce a file within the row.
     *
     * A row whose ceiling leaves less than {@see self::MIN_VIDEO_KBPS} for the video, after the audio and the margin,
     * gets none: a preset at that floor would make files above the row's own ceiling.
     *
     * @param array $row An accepted-format row of {@see rule_set}.
     * @param string $sitename The site's short name.
     * @return array|null The preset.
     */
    public static function preset(array $row, string $sitename): ?array {
        $video = self::video_encoder($row);
        $fps = self::peak_frame_rate((int) $row['maxfps']);
        $long = (int) $row['maxlongside'];
        $short = (int) $row['maxshortside'];
        if (
            $video === null || $fps === null || $long < 2 || $short < 2
            || !in_array('mp4', (array) $row['containers'], true)
            || !in_array('aac-lc', (array) $row['audiocodecs'], true)
            || !in_array('420', array_map('strval', (array) $row['chromas']), true)
        ) {
            return null;
        }
        $mono = (int) $row['maxaudiochannels'] < 2;
        $audiokbps = $mono ? self::AUDIO_KBPS_MONO : self::AUDIO_KBPS_STEREO;
        $maxrate = (int) $row['maxbitrate'] - $audiokbps - self::MARGIN_KBPS;
        if ($maxrate < self::MIN_VIDEO_KBPS) {
            return null;
        }
        $keyint = (int) ceil((float) $fps) * self::KEYFRAME_SECONDS;
        $name = format_string((string) $row['name'], true, ['context' => \context_system::instance(), 'escape' => false]);

        $preset = self::base();
        $preset['PresetName'] = get_string('handbrakepreset_name', 'mod_interactivevideo', (object) [
            'site' => $sitename,
            'row' => $name,
        ]);
        $preset['PresetDescription'] = get_string('handbrakepreset_description', 'mod_interactivevideo', $name);
        $preset['PictureWidth'] = $long;
        $preset['PictureHeight'] = $long;
        $preset['VideoEncoder'] = $video['encoder'];
        $preset['VideoProfile'] = $video['profile'];
        /* Sized for long x short, not for the long x long box: a square picture larger than long x short in
           macroblocks has a side above the row's short side, so the row refuses that file whatever its level. */
        $preset['VideoLevel'] = $video['encoder'] === 'x264' ? self::h264_level($long, $short, (float) $fps) : 'auto';
        $preset['VideoFramerate'] = $fps;
        // The same option names reach x264 and x265.
        $preset['VideoOptionExtra'] = "vbv-maxrate={$maxrate}:vbv-bufsize=" . (2 * $maxrate) . ":keyint={$keyint}";
        $preset['AudioList'][0]['AudioBitrate'] = $audiokbps;
        $preset['AudioList'][0]['AudioMixdown'] = $mono ? 'mono' : 'stereo';
        return $preset;
    }

    /**
     * The encoder and profile a row allows: x264 with its best allowed profile, else x265 Main.
     *
     * @param array $row The row.
     * @return array|null ['encoder' => ..., 'profile' => ...], or null for a row of neither codec.
     */
    private static function video_encoder(array $row): ?array {
        $codecs = (array) $row['videocodecs'];
        if (in_array('h264', $codecs, true)) {
            $profiles = (array) $row['videoprofiles'];
            foreach (['high', 'main', 'baseline'] as $profile) {
                if (in_array($profile, $profiles, true)) {
                    return ['encoder' => 'x264', 'profile' => $profile];
                }
            }
            return null;
        }
        return in_array('hevc', $codecs, true) ? ['encoder' => 'x265', 'profile' => 'main'] : null;
    }

    /**
     * The highest HandBrake peak frame rate at or below the row's maximum.
     *
     * @param int $maxfps The row's maximum frame rate.
     * @return string|null The rate as HandBrake names it, or null below the lowest.
     */
    private static function peak_frame_rate(int $maxfps): ?string {
        $chosen = null;
        foreach (self::FRAME_RATES as $rate) {
            if ((float) $rate <= $maxfps) {
                $chosen = $rate;
            }
        }
        return $chosen;
    }

    /**
     * The lowest H.264 level that holds the largest picture the preset can produce at its peak frame rate.
     *
     * @param int $long The long side.
     * @param int $short The short side.
     * @param float $fps The peak frame rate.
     * @return string The level, or 'auto' above level 5.2.
     */
    public static function h264_level(int $long, int $short, float $fps): string {
        $macroblocks = (int) (ceil($long / 16) * ceil($short / 16));
        foreach (self::H264_LEVELS as $level => [$maxframe, $maxrate]) {
            if ($macroblocks <= $maxframe && $macroblocks * $fps <= $maxrate) {
                return (string) $level;
            }
        }
        return 'auto';
    }

    /**
     * Every key of a preset, at the values every row shares: HandBrake's "Fast 1080p30" in the 1.11 template's
     * shape, changed where these presets need it.
     *
     * @return array
     */
    private static function base(): array {
        return [
            'AlignAVStart' => true,
            'AudioAutomaticNamingBehavior' => 'unnamed',
            'AudioCopyMask' => [],
            'AudioEncoderFallback' => 'aac',
            'AudioLanguageList' => [],
            'AudioList' => [[
                'AudioBitrate' => self::AUDIO_KBPS_STEREO,
                'AudioCompressionLevel' => -1.0,
                'AudioDitherMethod' => 'auto',
                'AudioEncoder' => 'aac',
                'AudioMixdown' => 'stereo',
                'AudioNormalizeMixLevel' => false,
                'AudioSamplerate' => '48',
                'AudioTrackDRCSlider' => 0.0,
                'AudioTrackGainSlider' => 0.0,
                'AudioTrackQuality' => -1.0,
                'AudioTrackQualityEnable' => false,
            ]],
            'AudioSecondaryEncoderMode' => true,
            'AudioTrackNamePassthru' => true,
            'AudioTrackSelectionBehavior' => 'first',
            'ChapterMarkers' => true,
            'ChildrenArray' => [],
            'Default' => false,
            'FileFormat' => 'mp4',
            'Folder' => false,
            'FolderOpen' => false,
            'InlineParameterSets' => false,
            'MetadataPassthru' => true,
            'Mp4iPodCompatible' => false,
            'Optimize' => true,
            'PictureAllowUpscaling' => false,
            'PictureAutoCrop' => false,
            'PictureBottomCrop' => 0,
            'PictureChromaSmoothCustom' => '',
            'PictureChromaSmoothPreset' => 'off',
            'PictureChromaSmoothTune' => 'none',
            'PictureColorspaceCustom' => '',
            'PictureColorspacePreset' => 'off',
            'PictureCombDetectCustom' => '',
            'PictureCombDetectPreset' => 'default',
            // No crop: automatic crop eats the dark edges of slides and screen recordings.
            'PictureCropMode' => 2,
            'PictureDARWidth' => 0,
            'PictureDeblockCustom' => 'strength=strong:thresh=20:blocksize=8',
            'PictureDeblockPreset' => 'off',
            'PictureDeblockTune' => 'medium',
            'PictureDeinterlaceCustom' => '',
            'PictureDeinterlaceFilter' => 'decomb',
            'PictureDeinterlacePreset' => 'default',
            'PictureDenoiseCustom' => '',
            'PictureDenoiseFilter' => 'off',
            'PictureDenoisePreset' => 'light',
            'PictureDenoiseTune' => 'none',
            'PictureDetelecine' => 'off',
            'PictureDetelecineCustom' => '',
            'PictureForceHeight' => 0,
            'PictureForceWidth' => 0,
            'PictureHeight' => 0,
            'PictureItuPAR' => false,
            'PictureKeepRatio' => true,
            'PictureLeftCrop' => 0,
            'PictureModulus' => 2,
            'PicturePadBottom' => 0,
            'PicturePadColor' => 'black',
            'PicturePadLeft' => 0,
            'PicturePadMode' => 'none',
            'PicturePadRight' => 0,
            'PicturePadTop' => 0,
            'PicturePAR' => 'auto',
            'PicturePARHeight' => 720,
            'PicturePARWidth' => 853,
            'PictureRightCrop' => 0,
            'PictureRotate' => 'angle=0:hflip=0',
            'PictureSharpenCustom' => '',
            'PictureSharpenFilter' => 'off',
            'PictureSharpenPreset' => 'medium',
            'PictureSharpenTune' => 'none',
            'PictureTopCrop' => 0,
            'PictureUseMaximumSize' => true,
            'PictureWidth' => 0,
            'PresetDescription' => '',
            'PresetDisabled' => false,
            'PresetName' => '',
            // Every subtitle track passes through, none burned in (libhb/preset.c, hb_preset_job_add_subtitles() and
            // add_subtitle_for_lang()): "all" adds every track matching the language list, and an empty list stands
            // for "any" language. A text track (tx3g, SRT, SSA) can pass to MP4 (libhb/common.c,
            // hb_subtitle_can_pass()), so it stays a tx3g track; HandBrake burns in only a track MP4 cannot carry
            // (PGS, DVB), and then only the first. The player reads the kept track (local\video\embedded_captions).
            'SubtitleAddCC' => false,
            'SubtitleAddForeignAudioSearch' => false,
            'SubtitleAddForeignAudioSubtitle' => false,
            'SubtitleBurnBDSub' => false,
            'SubtitleBurnBehavior' => 'none',
            'SubtitleBurnDVDSub' => false,
            'SubtitleLanguageList' => [],
            'SubtitleTrackNamePassthru' => true,
            'SubtitleTrackSelectionBehavior' => 'all',
            'Type' => 1,
            'UsesPictureFilters' => true,
            'UsesPictureSettings' => 1,
            'VideoAvgBitrate' => 0,
            'VideoColorMatrixCodeOverride' => 0,
            'VideoColorRange' => 'limited',
            'VideoEncoder' => 'x264',
            'VideoFramerate' => '30',
            'VideoFramerateMode' => 'pfr',
            'VideoGrayScale' => false,
            'VideoHWDecode' => 0,
            'VideoLevel' => 'auto',
            'VideoMultiPass' => false,
            'VideoOptionExtra' => '',
            'VideoPasshtruHDRDynamicMetadata' => 'all',
            'VideoPreset' => 'slow',
            'VideoProfile' => 'high',
            'VideoQSVDecode' => false,
            'VideoQualitySlider' => 22.0,
            'VideoQualityType' => 2,
            'VideoScaler' => 'swscale',
            'VideoTune' => '',
            'VideoTurboMultiPass' => false,
            'x264Option' => '',
            'x264UseAdvancedOptions' => false,
        ];
    }
}
