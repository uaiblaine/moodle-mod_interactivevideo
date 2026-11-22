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
 * Lists the streams of a video file with ffprobe, then reads the packets of one caption stream at a time, for
 * {@see embedded_captions}.
 *
 * The process discipline is {@see ffprobe}'s, inherited whole: an argument array through proc_open(), never a shell; the
 * file protocol and the MP4/QuickTime and Matroska demuxers only, so an uploaded playlist cannot make ffprobe open other
 * files or the network; a timeout. Two commands, run in turn:
 *
 * - {@see self::streams()} lists every stream with its index, type, codec, codec tag and language tag, and reads no
 *   packet. The caller keeps the caption streams ({@see embedded_captions::caption_streams()}): FFmpeg's MP4 demuxer
 *   reads a tx3g track as a mov_text subtitle stream, but a WebVTT track (wvtt, what a copy converted in the browser
 *   carries) as a data stream of unknown codec whose codec tag is "wvtt" (measured with ffprobe 5.1.9 on a copy
 *   Mediabunny wrote). A camera's telemetry (gpmd, mebx) or a timecode track (tmcd) is a data stream too, and is never
 *   read past this listing.
 * - {@see self::packets()} reads one stream alone (-select_streams with its index) and dumps the payload of at most
 *   {@see self::MAX_PACKETS} of its packets (-read_intervals %+#N counts the selected stream's packets only, measured
 *   with ffprobe 5.1.9), so a sample table that repeats one tiny sample a hundred thousand times prints a bounded output.
 *
 * Each run is held to its own output cap ({@see self::output_limit()}): a hex dump quadruples a payload, and the cap is
 * what bounds the memory of decoding one stream's packets, since ffprobe has no limit on the size of one packet it dumps.
 * A stream past the cap fails alone; {@see embedded_captions} goes on with the others.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class caption_probe extends ffprobe {
    /**
     * @var int The most output read from one stream's packets, in bytes. A track of {@see embedded_captions::MAX_CUES}
     *     cues of a line of text each, with their gaps, printed 10.9 MB (measured with ffprobe 5.1.9).
     */
    const MAX_OUTPUT = 16777216;

    /** @var int The most output read from the stream listing, in bytes: a few hundred per stream. */
    const MAX_LIST_OUTPUT = 1048576;

    /** @var int The most packets read from one stream: a cue and the gap after it for each cue kept. */
    const MAX_PACKETS = embedded_captions::MAX_CUES * 2;

    /** @var float The timeout from_config() gives, in seconds: the packets of a long video are read, not only its index. */
    const DEFAULT_TIMEOUT = 60.0;

    /** @var int|null The stream the next run reads the packets of; null to list the streams. */
    protected ?int $stream = null;

    /**
     * A runner for the binary the site's pathtoffprobe setting names.
     *
     * @return self
     */
    public static function from_config(): self {
        return new self(upload_settings::ffprobe_path(), self::DEFAULT_TIMEOUT);
    }

    /**
     * List the streams of a file, without reading any packet.
     *
     * @param string $path A local file path.
     * @return array The streams, as ffprobe's JSON decodes them: index, codec_type, codec_name, codec_tag_string, tags.
     * @throws \moodle_exception ffprobemissing, ffprobefailed, ffprobetimeout or ffprobenotjson.
     */
    public function streams(string $path): array {
        $this->stream = null;
        return array_values(array_filter((array) ($this->run($path)['streams'] ?? []), 'is_array'));
    }

    /**
     * Read the packets of one stream, at most {@see self::MAX_PACKETS} of them.
     *
     * @param string $path A local file path.
     * @param int $index The stream's index, from {@see self::streams()}.
     * @return array The packets, as ffprobe's JSON decodes them: stream_index, pts_time, duration_time, size and data.
     * @throws \moodle_exception ffprobemissing, ffprobefailed (the output cap included), ffprobetimeout or ffprobenotjson.
     */
    public function packets(string $path, int $index): array {
        $this->stream = max(0, $index);
        try {
            return array_values(array_filter((array) ($this->run($path)['packets'] ?? []), 'is_array'));
        } finally {
            $this->stream = null;
        }
    }

    /**
     * The command line of the next run, as an argument array: the listing, or one stream's packets.
     *
     * @param string $path A local file path.
     * @return array The binary and its arguments.
     */
    protected function command(string $path): array {
        $command = [
            $this->binary,
            '-v', 'error',
            '-protocol_whitelist', 'file',
            '-format_whitelist', 'mov,matroska',
            '-threads', '1',
        ];
        if ($this->stream === null) {
            $command = array_merge($command, [
                '-show_entries', 'stream=index,codec_type,codec_name,codec_tag_string:stream_tags=language',
            ]);
        } else {
            $command = array_merge($command, [
                '-select_streams', (string) $this->stream,
                '-read_intervals', '%+#' . self::MAX_PACKETS,
                '-show_entries', 'packet=stream_index,pts_time,duration_time,size,data',
                '-show_data',
            ]);
        }
        return array_merge($command, ['-print_format', 'json=compact=1', '-i', 'file:' . $path]);
    }

    /**
     * The output cap of the next run: the listing's, or one stream's packets'.
     *
     * @return int Bytes.
     */
    protected function output_limit(): int {
        return $this->stream === null ? self::MAX_LIST_OUTPUT : static::MAX_OUTPUT;
    }
}
