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

use mod_interactivevideo\tests\fixtures\counting_stream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/counting_stream.php');

/**
 * The MP4 box reader tells moov-first from mdat-first by reading top-level box headers only.
 *
 * The inputs are built byte by byte, so each case has exactly the layout it names.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(mp4_box_reader::class)]
final class mp4_box_reader_test extends \advanced_testcase {
    /** @var string The scheme the counting stream is registered under. */
    private const SCHEME = 'ivboxcount';

    /**
     * A box with a 32-bit size.
     *
     * @param string $type The four-character type.
     * @param string $payload The body.
     * @return string
     */
    private static function box(string $type, string $payload = ''): string {
        return pack('N', 8 + strlen($payload)) . $type . $payload;
    }

    /**
     * A box with size 1 and a 64-bit largesize.
     *
     * @param string $type The four-character type.
     * @param int $largesize The size the header declares, header included.
     * @param string $payload The body actually present.
     * @return string
     */
    private static function large_box(string $type, int $largesize, string $payload = ''): string {
        return pack('N', 1) . $type . pack('J', $largesize) . $payload;
    }

    /**
     * Run the reader over bytes held in memory.
     *
     * The stream is left at offset 3, so every case also checks that the reader reads from the start.
     *
     * @param string $bytes The stream's content.
     * @return bool|null
     */
    private static function read(string $bytes): ?bool {
        $handle = fopen('php://memory', 'w+b');
        fwrite($handle, $bytes);
        fseek($handle, 3);
        try {
            return mp4_box_reader::index_first_in_stream($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Layouts and what the reader answers for each.
     *
     * @return array Name => [bytes, expected].
     */
    public static function layouts(): array {
        $ftyp = self::box('ftyp', 'isom' . pack('N', 512) . 'isomiso2avc1mp41');
        return [
            'moov first' => [$ftyp . self::box('moov', str_repeat("\0", 40)) . self::box('mdat', str_repeat('x', 64)), true],
            'mdat first' => [$ftyp . self::box('free') . self::box('mdat', str_repeat('x', 64)) . self::box('moov', 'm'), false],
            'moov after a largesize box' => [
                $ftyp . self::large_box('free', 16 + 32, str_repeat("\0", 32)) . self::box('moov'),
                true,
            ],
            'largesize mdat first, body far beyond the input' => [$ftyp . self::large_box('mdat', 4294967296 + 16), false],
            'a largesize box running past the end' => [$ftyp . self::large_box('free', 4294967296 + 16) . self::box('moov'), null],
            'neither box' => [$ftyp . self::box('free', 'abc'), null],
            'truncated header' => [substr($ftyp, 0, 5), null],
            'truncated largesize' => [$ftyp . pack('N', 1) . 'free' . pack('N', 0), null],
            'a largesize that would overflow the offset' => [$ftyp . self::large_box('free', PHP_INT_MAX - 4), null],
            'a largesize of 2^64 - 1' => [$ftyp . pack('N', 1) . 'free' . str_repeat("\xff", 8), null],
            'a size past the end' => [pack('N', 1000) . 'ftyp' . 'isom', null],
            'a size smaller than its header' => [pack('N', 4) . 'ftyp' . self::box('moov'), null],
            'a box that runs to the end' => [$ftyp . pack('N', 0) . 'free' . self::box('moov'), null],
            'empty input' => ['', null],
        ];
    }

    /**
     * Each layout gets its answer.
     *
     * @param string $bytes The stream's content.
     * @param bool|null $expected What the reader answers.
     * @return void
     */
    #[DataProvider('layouts')]
    public function test_layouts(string $bytes, ?bool $expected): void {
        $this->assertSame($expected, self::read($bytes));
    }

    /**
     * The reader reads headers only: a stream of over a megabyte costs it a few dozen bytes.
     *
     * The control is the answer itself: moov was found behind the large box, so the reader did reach it.
     *
     * @return void
     */
    public function test_only_headers_are_read(): void {
        stream_wrapper_register(self::SCHEME, counting_stream::class);
        try {
            $ftyp = self::box('ftyp', 'isom' . pack('N', 512) . 'isomiso2avc1mp41');
            counting_stream::$data = $ftyp . self::box('free', str_repeat("\0", 1048576)) . self::box('moov', 'm');
            counting_stream::$bytesread = 0;
            $handle = fopen(self::SCHEME . '://video', 'rb');
            $this->assertTrue(mp4_box_reader::index_first_in_stream($handle));
            fclose($handle);
            $this->assertLessThan(strlen(counting_stream::$data) / 10, counting_stream::$bytesread);
        } finally {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    /**
     * The file the plugin ships for its autoplay probe has mdat before moov, read through a path.
     *
     * @return void
     */
    public function test_a_real_file_with_mdat_first(): void {
        global $CFG;
        $this->assertFalse(mp4_box_reader::index_first($CFG->dirroot . '/mod/interactivevideo/sounds/sample.mp4'));
    }

    /**
     * A path with a stream-wrapper scheme, or one that is not a regular file, is refused without being opened.
     *
     * The wrapper serves a valid moov-first file, and the same bytes read through the stream entry point
     * answer true, so null here comes from the refusal and not from the data.
     *
     * @return void
     */
    public function test_a_wrapper_path_and_a_directory_are_refused(): void {
        stream_wrapper_register(self::SCHEME, counting_stream::class);
        try {
            counting_stream::$data = self::box('moov', 'm');
            counting_stream::$bytesread = 0;
            $handle = fopen(self::SCHEME . '://video', 'rb');
            $this->assertTrue(mp4_box_reader::index_first_in_stream($handle));
            fclose($handle);
            counting_stream::$bytesread = 0;

            $this->assertNull(mp4_box_reader::index_first(self::SCHEME . '://video'));
            $this->assertSame(0, counting_stream::$bytesread);
        } finally {
            stream_wrapper_unregister(self::SCHEME);
        }
        $this->assertNull(mp4_box_reader::index_first('file://' . make_request_directory() . '/absent.mp4'));
        $this->assertNull(mp4_box_reader::index_first(make_request_directory()));
    }

    /**
     * A path that cannot be opened gives no answer rather than an error.
     *
     * @return void
     */
    public function test_a_missing_file(): void {
        $this->assertNull(mp4_box_reader::index_first(make_request_directory() . '/absent.mp4'));
    }
}
