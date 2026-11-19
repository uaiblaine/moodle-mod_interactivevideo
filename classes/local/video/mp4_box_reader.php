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
 * Tells whether an MP4 or QuickTime file has its index (moov) before its media data (mdat).
 *
 * ffprobe does not report it, and it decides whether a player can start without first fetching the
 * end of the file. Only top-level box headers are read, 8 bytes each (16 with a 64-bit largesize),
 * and the reader seeks over every box body, so a 1 GB file costs a handful of small reads, also on
 * NFS. It stops at the first of the two boxes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mp4_box_reader {
    /** @var int Top-level boxes read before giving up; real files have under ten. */
    const MAX_BOXES = 1000;

    /**
     * Whether the file at a path has moov before mdat.
     *
     * @param string $path A local file path; a path with a stream-wrapper scheme, or that is not a regular file, is refused.
     * @return bool|null True for moov first, false for mdat first, null when neither is found, the
     *     path is refused, the file cannot be opened, or a header is truncated or impossible.
     */
    public static function index_first(string $path): ?bool {
        if (str_contains($path, '://') || !is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            return self::index_first_in_stream($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Whether an open, seekable stream, positioned anywhere, has moov before mdat.
     *
     * @param resource $handle A readable, seekable stream; read from its start.
     * @return bool|null As {@see self::index_first()}.
     */
    public static function index_first_in_stream($handle): ?bool {
        // Box bodies are skipped by seeking, so a read buffer would only read data nobody looks at.
        stream_set_read_buffer($handle, 0);
        $offset = 0;
        for ($boxes = 0; $boxes < self::MAX_BOXES; $boxes++) {
            if (fseek($handle, $offset) !== 0) {
                return null;
            }
            $header = self::read_exactly($handle, 8);
            if ($header === null) {
                return null;
            }
            ['size' => $size, 'type' => $type] = unpack('Nsize/a4type', $header);
            if ($type === 'moov') {
                return true;
            }
            if ($type === 'mdat') {
                return false;
            }
            $headerlength = 8;
            if ($size === 1) {
                $large = self::read_exactly($handle, 8);
                if ($large === null) {
                    return null;
                }
                // A box of 2^63 bytes or more wraps to a negative PHP int, which the check below refuses.
                $size = unpack('J', $large)[1];
                $headerlength = 16;
            } else if ($size === 0) {
                // The box runs to the end of the file, and it is neither of the two.
                return null;
            }
            if ($size < $headerlength || $size > PHP_INT_MAX - $offset) {
                return null;
            }
            $offset += $size;
        }
        return null;
    }

    /**
     * Read exactly a number of bytes, or nothing.
     *
     * @param resource $handle The stream.
     * @param int $length Bytes wanted.
     * @return string|null The bytes, or null at the end of the stream before that many.
     */
    private static function read_exactly($handle, int $length): ?string {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($handle, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $data .= $chunk;
        }
        return $data;
    }
}
