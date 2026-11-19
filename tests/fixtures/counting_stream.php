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

namespace mod_interactivevideo\tests\fixtures;

/**
 * A seekable read-only stream over a string that counts the bytes read from it.
 *
 * Registered as a stream wrapper, so a reader that should only touch box headers can be shown to have
 * read a small part of a large stream.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class counting_stream {
    /** @var string The bytes every stream opened through the wrapper reads. */
    public static string $data = '';

    /** @var int Bytes handed out by stream_read() since the last reset. */
    public static int $bytesread = 0;

    /** @var resource|null The stream context, set by PHP. */
    public $context;

    /** @var int The position in the data. */
    private int $position = 0;

    /**
     * Open the stream.
     *
     * @param string $path The URL.
     * @param string $mode The mode.
     * @param int $options Flags.
     * @param string|null $openedpath Unused.
     * @return bool
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedpath): bool {
        $this->position = 0;
        return true;
    }

    /**
     * Read bytes and count them.
     *
     * @param int $count Bytes asked for.
     * @return string
     */
    public function stream_read(int $count): string {
        $chunk = (string) substr(self::$data, $this->position, $count);
        $this->position += strlen($chunk);
        self::$bytesread += strlen($chunk);
        return $chunk;
    }

    /**
     * Whether the position is at the end.
     *
     * @return bool
     */
    public function stream_eof(): bool {
        return $this->position >= strlen(self::$data);
    }

    /**
     * The position.
     *
     * @return int
     */
    public function stream_tell(): int {
        return $this->position;
    }

    /**
     * Move the position; past the end is allowed, as on a file.
     *
     * @param int $offset The offset.
     * @param int $whence SEEK_SET, SEEK_CUR or SEEK_END.
     * @return bool
     */
    public function stream_seek(int $offset, int $whence = SEEK_SET): bool {
        $base = match ($whence) {
            SEEK_CUR => $this->position,
            SEEK_END => strlen(self::$data),
            default => 0,
        };
        if ($base + $offset < 0) {
            return false;
        }
        $this->position = $base + $offset;
        return true;
    }

    /**
     * Accept the read-buffer option the reader sets.
     *
     * @param int $option The option.
     * @param int $arg1 First argument.
     * @param int|null $arg2 Second argument.
     * @return bool
     */
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool {
        return true;
    }

    /**
     * Stat the stream.
     *
     * @return array
     */
    public function stream_stat(): array {
        return ['size' => strlen(self::$data)];
    }
}
