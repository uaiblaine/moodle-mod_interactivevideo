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

namespace mod_interactivevideo;

use mod_interactivevideo\local\video\embedded_captions;
use mod_interactivevideo\local\video\upload_session;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The upload client never sends without progress: an answer that changes the plan instead of writing waits like a
 * retry and is bounded.
 *
 * A chunk refused as too large is sent again smaller, after a wait, from the size just sent, and the run stops once it
 * cannot get smaller than the server's smallest chunk; a range correction waits as well and stops after a bounded
 * number in a row. Jest covers the size rule itself (js/esm/tests/upload_logic.test.ts); the loop that applies it has
 * no harness, so these assertions read its source and its build. The constants the browser shares with the server are
 * compared with the PHP ones.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class upload_transport_loop_test extends \basic_testcase {
    /**
     * A file of the plugin.
     *
     * @param string $path The path, relative to the plugin.
     * @return string
     */
    private function read(string $path): string {
        $source = file_get_contents(__DIR__ . '/../' . $path);
        $this->assertNotEmpty($source, $path);
        return $source;
    }

    /**
     * The text of the loop from one marker to the next.
     *
     * @param string $source The module source.
     * @param string $from The marker the part starts at.
     * @param string $to The marker after it.
     * @return string
     */
    private function between(string $source, string $from, string $to): string {
        $start = strpos($source, $from);
        $this->assertNotFalse($start, "{$from} has moved or been renamed");
        $end = strpos($source, $to, $start);
        $this->assertNotFalse($end, "{$to} no longer follows {$from}");
        return substr($source, $start, $end - $start);
    }

    /**
     * A chunk refused as too large is planned from the size just sent, waited for, and the run stops when it cannot
     * shrink.
     *
     * @return void
     */
    public function test_a_refused_chunk_shrinks_waits_and_stops_at_the_floor(): void {
        $shrink = $this->between(
            $this->read('js/esm/src/upload_transport.ts'),
            "if (action === 'shrink') {",
            "if (action === 'resync') {"
        );
        $this->assertStringContainsString('shrunkChunkSize(range.end - range.start, body.maxchunkbytes)', $shrink);
        $this->assertMatchesRegularExpression(
            "~if \\(next === null\\) \\{\\s*this\\.events\\.stopped\\('fatal', \\{error: 'toolarge'\\}\\);\\s*return;~",
            $shrink,
            'a chunk that cannot shrink stops the run'
        );
        $this->assertStringContainsString('await this.wait(backoffDelay(shrinks, Math.random()));', $shrink);
    }

    /**
     * A range correction waits, and the run stops after a bounded number of them in a row.
     *
     * @return void
     */
    public function test_range_corrections_wait_and_are_bounded(): void {
        $resync = $this->between(
            $this->read('js/esm/src/upload_transport.ts'),
            "if (action === 'resync') {",
            "if (action === 'leaseexpired') {"
        );
        $this->assertMatchesRegularExpression(
            "~resyncs\\+\\+;\\s*if \\(resyncs > MAX_RESYNCS\\) \\{\\s*this\\.events\\.stopped\\('fatal', body\\);\\s*return;~",
            $resync
        );
        $this->assertStringContainsString('await this.wait(backoffDelay(resyncs, Math.random()));', $resync);
    }

    /**
     * A written chunk starts both counts again, so the bounds hold only for answers in a row.
     *
     * @return void
     */
    public function test_a_written_chunk_resets_the_counts(): void {
        $written = $this->between(
            $this->read('js/esm/src/upload_transport.ts'),
            "if (action === 'written') {",
            "if (action === 'retry') {"
        );
        $this->assertStringContainsString('shrinks = 0;', $written);
        $this->assertStringContainsString('resyncs = 0;', $written);
    }

    /**
     * The committed build carries the loop as the source writes it.
     *
     * @return void
     */
    public function test_the_build_follows_the_source(): void {
        $build = $this->read('js/esm/build/upload_transport.dev.js');
        $this->assertStringContainsString('shrunkChunkSize(range.end - range.start, body.maxchunkbytes)', $build);
        $this->assertStringContainsString('if (resyncs > MAX_RESYNCS) {', $build);
        $this->assertStringContainsString('const shrunkChunkSize = ', $this->read('js/esm/build/upload_logic.dev.js'));
    }

    /**
     * The constants the browser shares with the server are the server's: the smallest chunk it ever asks for, and the
     * latest WebVTT timestamp.
     *
     * @return void
     */
    public function test_the_shared_constants_match_the_server(): void {
        preg_match('~export const SHRINK_FLOOR = (\d+);~', $this->read('js/esm/src/upload_logic.ts'), $floor);
        $this->assertNotEmpty($floor, 'upload_logic.ts names no SHRINK_FLOOR');
        $this->assertSame(upload_session::MIN_CHUNK_BYTES, (int) $floor[1]);

        preg_match('~export const MAX_SECONDS = ([\d.]+);~', $this->read('js/esm/src/captions.ts'), $seconds);
        $this->assertNotEmpty($seconds, 'captions.ts names no MAX_SECONDS');
        $this->assertSame(embedded_captions::MAX_SECONDS, (float) $seconds[1]);
        $this->assertStringContainsString(
            'Math.min(Math.max(0, seconds), MAX_SECONDS)',
            $this->read('js/esm/src/captions.ts'),
            'the browser caps its timestamps as the server does'
        );
    }
}
