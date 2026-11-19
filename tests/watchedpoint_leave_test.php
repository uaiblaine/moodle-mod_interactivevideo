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

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The player records the resume position on every leave that moved it.
 *
 * Upstream 2.0.2 saves the watched point synchronously when the tab is hidden or the page unloads,
 * behind a once-only latch meant to stop pagehide and beforeunload from sending it twice — a latch
 * it never cleared, so after the first hidden tab every later leave was skipped, including the close
 * of a tab that kept playing while hidden. The fork drops the latch: a forced save is skipped only
 * when it repeats the point already stored (which is what the second unload event does) or when
 * there is no completion row to store it in. There is no JavaScript test harness in this repository
 * and upstream keeps editing that region, so these assertions read the source and the bundle built
 * from it: they are what stops the next sync from merging the latch back in cleanly.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\output\mobile::class)]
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
     * Extract the body of saveWatchedPoint(), up to the request it sends.
     *
     * @param string $source The module source.
     * @return string
     */
    private function save_body(string $source): string {
        $start = strpos($source, 'const saveWatchedPoint = ');
        $this->assertNotFalse($start, 'saveWatchedPoint() has moved or been renamed');
        $end = strpos($source, 'return true;', $start);
        $this->assertNotFalse($end);

        return substr($source, $start, $end - $start);
    }

    /**
     * No once-only latch stands between a leave and the request that records it.
     *
     * @return void
     */
    public function test_there_is_no_once_only_latch(): void {
        $this->assertStringNotContainsString(
            'leaveWatchedPointPending',
            $this->source(),
            'Upstream\'s single-fire latch is back: after the first hidden tab it swallows every later leave'
        );
    }

    /**
     * A forced save that has nothing new to say, or nobody to say it for, is not sent.
     *
     * @return void
     */
    public function test_a_leave_with_nothing_new_is_not_sent(): void {
        $body = $this->save_body($this->source());
        $this->assertStringContainsString('!Number(completionid)', $body, 'A guest must not post a leave');
        $this->assertStringContainsString(
            'force && watchedpoint === lastSaved',
            $body,
            'A repeated point must not post: that is the only thing that keeps pagehide and beforeunload from sending twice'
        );
    }

    /**
     * A leave that moved the position is sent, whether or not the tab ever came back.
     *
     * The value guard above is only correct because nothing else gates a forced save: the
     * throttle stays behind a force check, so a leave of five seconds' progress still counts.
     *
     * @return void
     */
    public function test_a_leave_that_moved_is_sent(): void {
        $body = $this->save_body($this->source());
        $guards = substr_count($body, 'return false;');
        $this->assertSame(
            4,
            $guards,
            'A guard was added to or removed from saveWatchedPoint(); re-check that a moved leave still sends'
        );
        $this->assertStringContainsString('if (!force && (', $body, 'The throttle must stay behind the force check');
    }

    /**
     * The shipped bundle was built from this source.
     *
     * @return void
     */
    public function test_the_bundle_was_built_from_this_source(): void {
        $map = file_get_contents(__DIR__ . '/../amd/build/viewannotation.min.js.map');
        $this->assertNotEmpty($map);
        $this->assertStringContainsString(
            'force && watchedpoint === lastSaved',
            $map,
            'amd/build is stale: rebuild it with mdl grunt'
        );
        $this->assertStringNotContainsString('leaveWatchedPointPending', $map);
    }
}
