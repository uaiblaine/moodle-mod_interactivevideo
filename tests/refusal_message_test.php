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
 * No refusal is raised under a string core does not have.
 *
 * Core has no "nopermission" in its error component, so a refusal raised there reaches people as the key itself. The
 * code stays "nopermission", which clients read; the component is mod_interactivevideo, which holds the sentence.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class refusal_message_test extends \advanced_testcase {
    /**
     * Every production PHP file raises the refusal under a component that has the string.
     *
     * @return void
     */
    public function test_no_production_code_raises_nopermission_without_a_string(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $wrong = [];
        $right = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || preg_match('~^(tests|vendor|node_modules)/|/tests/~', $relative)) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (preg_match('~moodle_exception\(\s*([\'"])nopermission\1\s*,\s*([\'"])error\2~', $source)) {
                $wrong[] = $relative;
            }
            $right += preg_match_all('~moodle_exception\(\s*\'nopermission\'\s*,\s*\'mod_interactivevideo\'~', $source);
        }
        $this->assertGreaterThan(0, $right, 'control: the scan reads the files that refuse');
        $this->assertSame([], $wrong);
    }
}
