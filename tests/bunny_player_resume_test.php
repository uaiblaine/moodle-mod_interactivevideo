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

/**
 * The Bunny Stream player resumes at the stored point and learns the duration without playing.
 *
 * There is no JavaScript harness here, so the two behaviours are pinned on the source and on the built bundle:
 * Bunny's player goes to 0 for a time sent as text, and a video started to learn its duration looks like it began.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class bunny_player_resume_test extends \basic_testcase {
    /**
     * The player's source.
     *
     * @return string
     */
    private function source(): string {
        return file_get_contents(__DIR__ . '/../amd/src/player/bunnystream.js');
    }

    /**
     * Every time handed to the player is a number.
     */
    public function test_times_reach_the_player_as_numbers(): void {
        preg_match_all('/setCurrentTime\(([^)]*\)?[^)]*)\)/', $this->source(), $calls);
        $this->assertCount(3, $calls[1], 'seek(), stop() and restore() are the callers of setCurrentTime().');
        foreach ($calls[1] as $argument) {
            $this->assertStringStartsWith('Number(', $argument);
        }
    }

    /**
     * Loading a video plays it only inside the fallback, and every player address asks for the metadata.
     */
    public function test_duration_is_learnt_without_playing(): void {
        $source = $this->source();
        $start = strpos($source, '    wirePlayer(node, start, end) {');
        $end = strpos($source, '    readDuration(node) {');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $wiring = substr($source, $start, $end - $start);
        $this->assertStringNotContainsString('.play()', $wiring);
        $this->assertStringContainsString('await self.readDuration(node)', $wiring);
        $this->assertStringContainsString('self.learnDurationByPlaying(node, announce)', $wiring);

        $this->assertSame(1, substr_count($source, 'return withPreload(url.href);'));
        $this->assertSame(1, substr_count($source, 'buildIframe(node, withPreload(address),'));
        // The first load with a caption track and the rebuild that changes it.
        $captioned = 'withCaption(withPreload(address), this.tracks, this.caption)';
        $this->assertSame(2, substr_count($source, $captioned));
        $this->assertSame(0, substr_count($source, 'buildIframe(node, address,'));
    }

    /**
     * The built bundle carries both changes.
     */
    public function test_bundle_is_rebuilt(): void {
        $map = file_get_contents(__DIR__ . '/../amd/build/player/bunnystream.min.js.map');
        $this->assertStringContainsString('learnDurationByPlaying', $map);
        $this->assertStringContainsString('Number(time) || 0, true', $map);
    }
}
