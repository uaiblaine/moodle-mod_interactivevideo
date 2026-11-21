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
 * Reads the subtitle streams of a video file and every packet of them with ffprobe, for {@see embedded_captions}.
 *
 * The process discipline is {@see ffprobe}'s, inherited whole: an argument array through proc_open(), never a shell; the
 * file protocol and the MP4/QuickTime and Matroska demuxers only, so an uploaded playlist cannot make ffprobe open other
 * files or the network; a timeout. Only the command differs: the selected streams with their index, type, codec, codec
 * tag and language tag, and each of their packets with its stream, time, duration and payload as a hex dump. ffprobe
 * reads the packets of the selected streams only; the others are discarded by the demuxer without being read.
 *
 * It runs twice, once for the subtitle streams (-select_streams s) and once for the data streams (d), and merges the
 * two: FFmpeg's MP4 demuxer reads a tx3g track as a subtitle stream, but a WebVTT track (wvtt, what a copy converted in
 * the browser carries) as a data stream of unknown codec whose codec tag is "wvtt" (measured with ffprobe 5.1.9 on a
 * copy Mediabunny wrote). A data stream of anything else (a QuickTime timecode track, say) is listed and ignored by
 * {@see embedded_captions::tracks_from_probe()}.
 *
 * A subtitle packet is a line of text, but an hour-long lesson has a thousand of them and the hex dump quadruples each,
 * so the output is allowed {@see self::MAX_OUTPUT} rather than the stream measurement's 4 MB.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class caption_probe extends ffprobe {
    /** @var int The most output read from ffprobe, in bytes. */
    const MAX_OUTPUT = 33554432;

    /** @var float The timeout from_config() gives, in seconds: the packets of a long video are read, not only its index. */
    const DEFAULT_TIMEOUT = 60.0;

    /** @var string The stream type the next run selects: s or d. */
    protected string $selector = 's';

    /**
     * A runner for the binary the site's pathtoffprobe setting names.
     *
     * @return self
     */
    public static function from_config(): self {
        return new self(upload_settings::ffprobe_path(), self::DEFAULT_TIMEOUT);
    }

    /**
     * Read the subtitle and the data streams of a file, and their packets.
     *
     * @param string $path A local file path.
     * @return array streams and packets, as ffprobe's JSON decodes them, of both runs.
     * @throws \moodle_exception ffprobemissing, ffprobefailed, ffprobetimeout or ffprobenotjson.
     */
    public function run(string $path): array {
        $merged = ['streams' => [], 'packets' => []];
        foreach (['s', 'd'] as $selector) {
            $this->selector = $selector;
            $data = parent::run($path);
            $merged['streams'] = array_merge($merged['streams'], array_values((array) ($data['streams'] ?? [])));
            $merged['packets'] = array_merge($merged['packets'], array_values((array) ($data['packets'] ?? [])));
        }
        return $merged;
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
            '-select_streams', $this->selector,
            '-show_entries',
            'stream=index,codec_type,codec_name,codec_tag_string:stream_tags=language'
                . ':packet=stream_index,pts_time,duration_time,data',
            '-show_data',
            '-print_format', 'json',
            '-i', 'file:' . $path,
        ];
    }
}
