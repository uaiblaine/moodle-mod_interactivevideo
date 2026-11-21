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
 * Measures a video file on the server with ffprobe.
 *
 * The binary is started with proc_open() and an argument array, so no shell ever parses the path. It
 * reads headers and the index only, which takes milliseconds; the timeout is for a binary or a file
 * that hangs. The file name is given as a file: URL and ffprobe is held to the file protocol and to the
 * MP4/QuickTime and Matroska demuxers, so an uploaded playlist cannot make it open other files or
 * the network. One thread: several finalisations and measuring batches may run at once on a cron node, and
 * reading headers gains nothing from more.
 *
 * {@see self::parse()} turns ffprobe's JSON, already decoded, into a {@see measurement}; it takes no
 * binary, so the tests feed it recorded output. Only the finalise and measure tasks run it, so ffprobe is
 * needed where cron runs, not on the web nodes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ffprobe {
    /** @var float Default timeout, in seconds. */
    const DEFAULT_TIMEOUT = 30.0;

    /** @var int The most output read from ffprobe, in bytes; its JSON for one file is a few kilobytes. */
    const MAX_OUTPUT = 4194304;

    /** @var string The path of the binary. */
    protected string $binary;

    /** @var float Seconds before the process is killed. */
    protected float $timeout;

    /**
     * Set up a runner.
     *
     * @param string $binary The path of the ffprobe binary.
     * @param float $timeout Seconds before the process is killed.
     */
    public function __construct(string $binary, float $timeout = self::DEFAULT_TIMEOUT) {
        $this->binary = $binary;
        $this->timeout = $timeout;
    }

    /**
     * The path of the binary.
     *
     * @return string
     */
    public function get_binary(): string {
        return $this->binary;
    }

    /**
     * Seconds before the process is killed.
     *
     * @return float
     */
    public function get_timeout(): float {
        return $this->timeout;
    }

    /**
     * The same runner with another timeout.
     *
     * @param float $timeout Seconds before the process is killed.
     * @return static
     */
    public function with_timeout(float $timeout): static {
        $copy = clone $this;
        $copy->timeout = $timeout;
        return $copy;
    }

    /**
     * A runner for the binary the site's pathtoffprobe setting names.
     *
     * @return self
     */
    public static function from_config(): self {
        return new self(upload_settings::ffprobe_path());
    }

    /**
     * Whether the binary exists and may be executed.
     *
     * @return bool
     */
    public function is_available(): bool {
        return $this->binary !== '' && is_file($this->binary) && is_executable($this->binary);
    }

    /**
     * What this node knows of the binary ({@see ffprobe_status}): found, missing, not executable, or failed (it exists and
     * may be executed, but "-version" did not answer in time or printed no version line).
     *
     * The configured binary is answered from this node's recorded entry, so "-version" runs at most once per entry's life;
     * any other path is detected now.
     *
     * @return string One of ffprobe_status's FOUND, MISSING, NOT_EXECUTABLE or FAILED.
     */
    public function status_here(): string {
        if ($this->binary === upload_settings::ffprobe_path()) {
            return ffprobe_status::get()['status'];
        }
        return ffprobe_status::detect($this)['status'];
    }

    /**
     * Whether the binary runs on this node: it exists, may be executed and prints its version ({@see self::status_here()}).
     *
     * @return bool
     */
    public function usable_here(): bool {
        return $this->status_here() === ffprobe_status::FOUND;
    }

    /**
     * Measure a file: ffprobe for the streams, {@see mp4_box_reader} for the index position.
     *
     * @param string $path A local file path.
     * @return measurement
     * @throws \moodle_exception When the binary is missing, fails, times out or prints no JSON.
     */
    public function probe(string $path): measurement {
        $data = $this->run($path);
        $container = self::container((array) ($data['format'] ?? []));
        $indexfirst = in_array($container, ['mp4', 'mov'], true) ? mp4_box_reader::index_first($path) : null;
        return self::parse($data, $indexfirst);
    }

    /**
     * The command line, as an argument array.
     *
     * @param string $path A local file path.
     * @return array The binary and its arguments.
     */
    protected function command(string $path): array {
        return [
            $this->binary,
            '-v', 'error',
            '-protocol_whitelist', 'file',
            '-format_whitelist', 'mov,matroska',
            '-threads', '1',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            '-i', 'file:' . $path,
        ];
    }

    /**
     * Run ffprobe on a file and decode what it printed.
     *
     * @param string $path A local file path.
     * @return array ffprobe's JSON, decoded.
     * @throws \moodle_exception ffprobemissing, ffprobefailed, ffprobetimeout or ffprobenotjson.
     */
    public function run(string $path): array {
        $output = $this->capture($this->command($path));
        $decoded = json_decode($output, true);
        if (!is_array($decoded)) {
            throw new \moodle_exception('ffprobenotjson', 'mod_interactivevideo', '', null, $this->first_line($output));
        }
        return $decoded;
    }

    /**
     * The version line the binary prints, for {@see ffprobe_status}: "ffprobe version 6.1.1-3ubuntu5 ...".
     *
     * @return string The version, the word after "version"; empty when the first line names none.
     * @throws \moodle_exception ffprobemissing, ffprobefailed or ffprobetimeout, as {@see self::run()}.
     */
    public function version(): string {
        $line = strtok(trim($this->capture([$this->binary, '-version'])), "\n") ?: '';
        return preg_match('/^ffprobe version (\S+)/', $line, $match) ? \core_text::substr($match[1], 0, 100) : '';
    }

    /**
     * Run a command of the binary and return what it printed on its standard output.
     *
     * @param array $command The binary and its arguments.
     * @return string The output.
     * @throws \moodle_exception ffprobemissing, ffprobefailed or ffprobetimeout.
     */
    protected function capture(array $command): string {
        if (!$this->is_available()) {
            throw new \moodle_exception('ffprobemissing', 'mod_interactivevideo', '', $this->binary);
        }

        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \moodle_exception('ffprobefailed', 'mod_interactivevideo', '', null, 'proc_open failed');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = ['', ''];
        $deadline = microtime(true) + $this->timeout;
        $problem = null;
        while (true) {
            $open = array_filter([1 => $pipes[1], 2 => $pipes[2]], fn($pipe): bool => !feof($pipe));
            if (!$open) {
                break;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $problem = 'ffprobetimeout';
                break;
            }
            $read = array_values($open);
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1) * 1000000));
            if ($ready === false) {
                $problem = 'ffprobefailed';
                break;
            }
            foreach ($read as $pipe) {
                $slot = $pipe === $pipes[1] ? 0 : 1;
                $output[$slot] .= (string) fread($pipe, 65536);
            }
            if (strlen($output[0]) > $this->output_limit() || strlen($output[1]) > $this->output_limit()) {
                $problem = 'ffprobefailed';
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        if ($problem !== null) {
            proc_terminate($process, 9);
            proc_close($process);
            throw new \moodle_exception($problem, 'mod_interactivevideo', '', null, $this->first_line($output[1]));
        }
        $status = proc_get_status($process);
        $exitcode = proc_close($process);
        // When proc_get_status() has already seen the exit, proc_close() can only answer -1.
        if (!$status['running'] && $status['exitcode'] !== -1) {
            $exitcode = $status['exitcode'];
        }
        if ($exitcode !== 0) {
            throw new \moodle_exception('ffprobefailed', 'mod_interactivevideo', '', null, $this->first_line($output[1]));
        }
        return $output[0];
    }

    /**
     * The most output read from one run, in bytes; past it the process is killed and the run fails with ffprobefailed.
     *
     * @return int
     */
    protected function output_limit(): int {
        return static::MAX_OUTPUT;
    }

    /**
     * The first line of an output, cut short, for an exception's debug information.
     *
     * @param string $text The output.
     * @return string
     */
    private function first_line(string $text): string {
        return \core_text::substr(strtok(trim($text), "\n") ?: '', 0, 300);
    }

    /**
     * Turn ffprobe's decoded JSON into a measurement.
     *
     * The first video stream that is not attached cover art is the video, and the first audio stream the
     * audio. A file without a video stream gives a measurement that is not readable
     * ({@see measurement::is_readable()}).
     *
     * @param array $data ffprobe's -show_format -show_streams JSON, decoded to arrays.
     * @param bool|null $indexfirst Whether moov comes before mdat, from {@see mp4_box_reader}; null when unknown.
     * @return measurement
     */
    public static function parse(array $data, ?bool $indexfirst): measurement {
        $format = (array) ($data['format'] ?? []);
        $video = null;
        $audio = null;
        foreach ((array) ($data['streams'] ?? []) as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $type = $stream['codec_type'] ?? '';
            if ($type === 'video' && $video === null && empty($stream['disposition']['attached_pic'])) {
                $video = $stream;
            } else if ($type === 'audio' && $audio === null) {
                $audio = $stream;
            }
        }

        $values = [
            'container' => self::container($format),
            'size' => (int) ($format['size'] ?? 0),
            'duration' => self::duration($format, $video),
            'indexfirst' => $indexfirst,
        ];
        if ($video !== null) {
            $videocodec = strtolower((string) ($video['codec_name'] ?? ''));
            $pixfmt = strtolower((string) ($video['pix_fmt'] ?? ''));
            $width = (int) ($video['width'] ?? 0);
            $height = (int) ($video['height'] ?? 0);
            $rotation = self::rotation($video);
            $sar = (string) ($video['sample_aspect_ratio'] ?? '');
            [$displaywidth, $displayheight] = self::display_size($width, $height, $sar);
            if ($rotation % 180 === 90) {
                [$displaywidth, $displayheight] = [$displayheight, $displaywidth];
            }
            $values += [
                'videocodec' => $videocodec,
                'profile' => (string) ($video['profile'] ?? ''),
                'level' => self::level($videocodec, $video['level'] ?? null),
                'bitdepth' => self::bit_depth($video, $pixfmt),
                'chroma' => self::chroma($pixfmt),
                'codedwidth' => $width,
                'codedheight' => $height,
                'displaywidth' => $displaywidth,
                'displayheight' => $displayheight,
                'rotation' => $rotation,
                'fps' => self::rate((string) ($video['avg_frame_rate'] ?? ''))
                    ?: self::rate((string) ($video['r_frame_rate'] ?? '')),
            ];
        }
        if ($audio !== null) {
            $values += [
                'audiocodec' => self::audio_codec($audio),
                'audiochannels' => (int) ($audio['channels'] ?? 0),
                'audiobitrate' => (int) ($audio['bit_rate'] ?? 0),
            ];
        }
        return measurement::from_array($values);
    }

    /**
     * The container, in the measurement's vocabulary.
     *
     * ffprobe names the demuxer, which reads MP4 and QuickTime alike ("mov,mp4,m4a,3gp,3g2,mj2"); the
     * major brand tells them apart. Matroska and WebM share a demuxer and are one value.
     *
     * @param array $format ffprobe's format object.
     * @return string
     */
    public static function container(array $format): string {
        $names = explode(',', strtolower((string) ($format['format_name'] ?? '')));
        if (in_array('mp4', $names, true) || in_array('mov', $names, true)) {
            $brand = trim((string) ($format['tags']['major_brand'] ?? ''));
            return $brand === 'qt' ? 'mov' : 'mp4';
        }
        if (in_array('matroska', $names, true) || in_array('webm', $names, true)) {
            return 'matroska';
        }
        return $names[0];
    }

    /**
     * The audio codec, in the measurement's vocabulary: AAC is split by profile.
     *
     * @param array $audio ffprobe's audio stream.
     * @return string
     */
    private static function audio_codec(array $audio): string {
        $codec = strtolower((string) ($audio['codec_name'] ?? ''));
        if ($codec !== 'aac') {
            return $codec;
        }
        return match (strtolower((string) ($audio['profile'] ?? ''))) {
            'lc' => 'aac-lc',
            'he-aac' => 'aac-he',
            'he-aacv2' => 'aac-hev2',
            default => 'aac',
        };
    }

    /**
     * The clockwise display rotation, from the display matrix side data or, from older ffprobe, the rotate tag.
     *
     * The side data's rotation is counter-clockwise (av_display_rotation_get()); the tag is clockwise.
     *
     * @param array $video ffprobe's video stream.
     * @return int 0, 90, 180 or 270.
     */
    private static function rotation(array $video): int {
        foreach ((array) ($video['side_data_list'] ?? []) as $sidedata) {
            if (is_array($sidedata) && isset($sidedata['rotation']) && is_numeric($sidedata['rotation'])) {
                return ((int) round(-(float) $sidedata['rotation']) % 360 + 360) % 360;
            }
        }
        if (isset($video['tags']['rotate']) && is_numeric($video['tags']['rotate'])) {
            return ((int) round((float) $video['tags']['rotate']) % 360 + 360) % 360;
        }
        return 0;
    }

    /**
     * The frame size scaled by the sample aspect ratio, before rotation.
     *
     * @param int $width Stored width.
     * @param int $height Stored height.
     * @param string $sar The sample aspect ratio, "N:D".
     * @return array Width and height.
     */
    private static function display_size(int $width, int $height, string $sar): array {
        if (preg_match('/^(\d+):(\d+)$/', $sar, $match) && (int) $match[1] > 0 && (int) $match[2] > 0) {
            $width = (int) round($width * (int) $match[1] / (int) $match[2]);
        }
        return [$width, $height];
    }

    /**
     * A frame rate from ffprobe's "N/D" form.
     *
     * @param string $rate The rate, "30000/1001" or "0/0".
     * @return float Frames per second, 0 when unknown.
     */
    private static function rate(string $rate): float {
        if (!preg_match('/^(\d+)\/(\d+)$/', $rate, $match) || (int) $match[2] === 0) {
            return 0.0;
        }
        return round((int) $match[1] / (int) $match[2], 3);
    }

    /**
     * The codec level as the standard writes it.
     *
     * ffprobe gives level_idc: ten times the H.264 level, thirty times the HEVC one; other codecs, and -99,
     * have no level here.
     *
     * @param string $codec The video codec.
     * @param mixed $level ffprobe's level.
     * @return float|null
     */
    private static function level(string $codec, $level): ?float {
        if (!is_numeric($level) || (int) $level <= 0) {
            return null;
        }
        return match ($codec) {
            'h264' => round((int) $level / 10, 1),
            'hevc' => round((int) $level / 30, 1),
            default => null,
        };
    }

    /**
     * Bits per sample, from bits_per_raw_sample or else the pixel format.
     *
     * @param array $video ffprobe's video stream.
     * @param string $pixfmt The pixel format, lower case.
     * @return int 0 when unknown.
     */
    private static function bit_depth(array $video, string $pixfmt): int {
        if (isset($video['bits_per_raw_sample']) && is_numeric($video['bits_per_raw_sample'])) {
            return (int) $video['bits_per_raw_sample'];
        }
        if (preg_match('/p(9|10|12|14|16)(le|be)?$/', $pixfmt, $match) || preg_match('/^p0(10|12|16)/', $pixfmt, $match)) {
            return (int) $match[1];
        }
        // Only the formats known to carry 8 bits per sample say so; any other (rgb48le, say) is unknown.
        return preg_match('/^(yuvj?4[0-4]\dp|yuva4[0-4]\dp|nv12|nv16|nv21|nv24|gray|rgb24|bgr24|rgba|bgra)$/', $pixfmt) ? 8 : 0;
    }

    /**
     * The duration the bitrate is derived from: the smaller positive of the container's and the video stream's.
     *
     * The file chooses both numbers, so an inflated container duration must not be able to lower the bitrate.
     *
     * @param array $format ffprobe's format object.
     * @param array|null $video ffprobe's video stream, null without one.
     * @return float Seconds, 0 when neither is positive.
     */
    private static function duration(array $format, ?array $video): float {
        $durations = array_filter(
            [(float) ($format['duration'] ?? 0), (float) ($video['duration'] ?? 0)],
            fn(float $seconds): bool => is_finite($seconds) && $seconds > 0
        );
        return $durations ? min($durations) : 0.0;
    }

    /**
     * Chroma subsampling from the pixel format.
     *
     * @param string $pixfmt The pixel format, lower case.
     * @return string "4:2:0", "4:2:2", "4:4:4", "4:0:0", or empty when unknown.
     */
    private static function chroma(string $pixfmt): string {
        return match (true) {
            (bool) preg_match('/^(yuvj?420|nv12|nv21|p010|p012|p016)/', $pixfmt) => '4:2:0',
            (bool) preg_match('/^(yuvj?422|nv16|p210)/', $pixfmt) => '4:2:2',
            (bool) preg_match('/^(yuvj?444|nv24|p410)/', $pixfmt) => '4:4:4',
            (bool) preg_match('/^gray/', $pixfmt) => '4:0:0',
            default => '',
        };
    }
}
