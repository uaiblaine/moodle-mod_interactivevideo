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
 * The two AJAX scripts tell the browser not to sniff their answers into HTML.
 *
 * Neither script can run under PHPUnit, so their source is read.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class ajax_nosniff_test extends \basic_testcase {
    /**
     * Each script sends nosniff before its first action.
     *
     * Change that must make it fail: remove the header from either script, or move it below the action switch.
     *
     * @return void
     */
    public function test_both_scripts_send_nosniff_before_any_action(): void {
        foreach (['ajax.php', 'plugins/iframe/ajax.php'] as $path) {
            $source = file_get_contents(__DIR__ . '/../' . $path);
            $header = strpos($source, "header('X-Content-Type-Options: nosniff');");
            $this->assertNotFalse($header, $path);
            $this->assertLessThan(strpos($source, 'switch ($action)'), $header, $path);
        }
    }
}
