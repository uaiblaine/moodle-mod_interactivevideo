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
 * The player records the resume position on every leave, not only the first.
 *
 * Upstream 2.0.2 saves the watched point synchronously when the tab is hidden or the page unloads,
 * behind a flag that stops pagehide and beforeunload from sending it twice — and never cleared the
 * flag, so after the first hidden tab every later leave was skipped. The fork clears it when the
 * document becomes visible again and on pageshow, and sends nothing for a guest or for a point
 * already stored. There is no JavaScript test harness in this repository, and upstream keeps
 * editing that region, so these assertions read the source and the bundle built from it: they
 * are what stops the next sync from merging the flag back in cleanly.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\output\mobile
 */
final class watchedpoint_leave_test extends \basic_testcase {
    /**
     * Read the player module's source.
     *
     * @return string
     */
    private function source(): string {
        $source = file_get_contents(__DIR__ . '/../amd/src/viewannotation.js');
        $this->assertNotEmpty($source);

        return $source;
    }

    /**
     * Extract the body of the visibilitychange handler.
     *
     * @param string $source The module source.
     * @return string
     */
    private function visibility_handler(string $source): string {
        $start = strpos($source, "$(document).on('visibilitychange'");
        $this->assertNotFalse($start, 'The visibilitychange handler has moved or been renamed');
        $end = strpos($source, "\n            });", $start);
        $this->assertNotFalse($end);

        return substr($source, $start, $end - $start);
    }

    /**
     * The flag that suppresses a duplicate leave is cleared once the tab is back in view.
     *
     * @return void
     */
    public function test_leave_flag_clears_when_the_tab_returns(): void {
        $handler = $this->visibility_handler($this->source());

        $hidden = strpos($handler, "document.visibilityState == 'hidden'");
        $this->assertNotFalse($hidden);
        $cleared = strpos($handler, 'leaveWatchedPointPending = false;');
        $this->assertNotFalse($cleared, 'The visible branch no longer clears the leave flag');
        $this->assertGreaterThan($hidden, $cleared, 'The flag must clear in the visible branch, after the hidden one');

        // And it clears for every pauseonblur setting: the reset sits before that option is consulted.
        $visible = substr($handler, $cleared);
        $this->assertStringContainsString('displayoptions.pauseonblur', $visible);
    }

    /**
     * A page restored from the back-forward cache clears the flag its pagehide set.
     *
     * @return void
     */
    public function test_leave_flag_clears_on_pageshow(): void {
        $source = $this->source();
        $listener = strpos($source, "window.addEventListener('pageshow'");
        $this->assertNotFalse($listener, 'The pageshow listener is gone');
        $body = substr($source, $listener, 200);
        $this->assertStringContainsString('leaveWatchedPointPending = false;', $body);
    }

    /**
     * A forced save that has nothing new to say, or nobody to say it for, is not sent.
     *
     * @return void
     */
    public function test_a_leave_with_nothing_new_is_not_sent(): void {
        $source = $this->source();
        $fn = strpos($source, 'const saveWatchedPoint = ');
        $this->assertNotFalse($fn);
        $body = substr($source, $fn, strpos($source, 'return true;', $fn) - $fn);
        $this->assertStringContainsString('!Number(completionid)', $body, 'A guest must not post a leave');
        $this->assertStringContainsString('force && watchedpoint === lastSaved', $body, 'A repeated point must not post');
    }

    /**
     * The shipped bundle was built from this source.
     *
     * @return void
     */
    public function test_the_bundle_carries_the_fix(): void {
        $bundle = file_get_contents(__DIR__ . '/../amd/build/viewannotation.min.js');
        $this->assertNotEmpty($bundle);
        $this->assertStringContainsString('pageshow', $bundle, 'amd/build is stale: rebuild it with mdl grunt');
    }
}
