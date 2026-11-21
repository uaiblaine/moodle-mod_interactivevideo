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

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The upload page reads a chunk answer of 200 as written only when the body is the endpoint's JSON.
 *
 * There is no JavaScript harness here, so the source of chunkAction() and its committed build are read.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class upload_chunk_answer_test extends \basic_testcase {
    /**
     * A 200 with no JSON body is retried, and that is decided before the status table says written.
     *
     * Change that must make it fail: drop the null-body check from chunkAction(), or ship the source without
     * rebuilding js/esm/build.
     *
     * @return void
     */
    public function test_a_200_without_json_is_retried(): void {
        $source = file_get_contents(__DIR__ . '/../js/esm/src/upload_logic.ts');
        $start = strpos($source, 'export const chunkAction');
        $this->assertNotFalse($start, 'chunkAction() has been renamed; this test needs updating');
        $body = substr($source, $start, strpos($source, "\n};", $start) - $start);

        $guard = strpos($body, "if (answer.status === 200 && answer.body === null) {\n        return 'retry';");
        $this->assertNotFalse($guard, 'a 200 without JSON is read as a written chunk');
        $this->assertLessThan(strpos($body, '"200": \'written\''), $guard, 'control: the table still says written for 200');

        $build = file_get_contents(__DIR__ . '/../js/esm/build/upload_logic.js');
        $this->assertMatchesRegularExpression('/status===200&&\w+\.body===null\)return"retry"/', $build, 'the build is stale');
    }
}
