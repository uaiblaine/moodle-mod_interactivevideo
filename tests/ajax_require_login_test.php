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
 * Every ajax.php action that acts on one activity logs into it before checking a capability there.
 *
 * require_login() on the course module is what applies the activity's visibility and access
 * restrictions; a capability check alone passes for a teacher of a hidden or restricted activity.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class ajax_require_login_test extends \basic_testcase {
    /**
     * Each case that resolves an activity's context calls require_login() before require_capability().
     *
     * @return void
     */
    public function test_activity_actions_log_into_the_activity(): void {
        global $CFG;
        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $checked = [];
        $missing = [];
        foreach (array_slice(preg_split("/\n    case '/", $ajax), 1) as $case) {
            $name = strstr($case, "'", true);
            if (!preg_match('/resolve_(instance|item|completion|cm)_context\(/', $case)) {
                continue;
            }
            $checked[] = $name;
            $login = strpos($case, 'require_login(');
            $capability = strpos($case, 'require_capability(');
            if ($login === false || ($capability !== false && $capability < $login)) {
                $missing[] = $name;
            }
        }
        $this->assertContains('update_ivitems_cache', $checked, 'the scan no longer reads the actions');
        $this->assertSame([], $missing);
    }
}
