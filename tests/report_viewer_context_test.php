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

use mod_interactivevideo\local\report_page;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * What the report shows of a learner is decided in the activity, in both modes of its table.
 *
 * The teacher may see identity fields and the alternative full name in the course, and a prohibition set on the
 * activity alone takes both away. A report that asked the course would still show them.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\report_rows
 * @covers     \mod_interactivevideo\local\report_page
 * @covers     \interactivevideo_util::get_report_data_by_group
 */
final class report_viewer_context_test extends \advanced_testcase {
    /** @var string The learner's phone, an identity field. */
    private const PHONE = '+55 11 5555-0101';

    /**
     * The learner's row in one mode of the table, as JSON.
     *
     * @param \stdClass $instance The activity.
     * @param int $userid The learner.
     * @param bool $servermode Whether the table pages on the server.
     * @return string
     */
    private function row(\stdClass $instance, int $userid, bool $servermode): string {
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        if ($servermode) {
            $rows = (new report_page($cm, \context_module::instance($cm->id), 0))->rows(0, 10, '', '');
        } else {
            // The course's context, as ajax.php hands it.
            $context = \context_course::instance($cm->course);
            $rows = \interactivevideo_util::get_report_data_by_group((int) $instance->id, 0, $context->id, (int) $cm->course);
        }
        $byid = array_column(array_map(fn($row) => (array) $row, array_values($rows)), null, 'id');
        $this->assertArrayHasKey($userid, $byid);
        return json_encode($byid[$userid], JSON_UNESCAPED_SLASHES);
    }

    /**
     * The two modes of the table.
     *
     * @return array
     */
    public static function modes(): array {
        return ['client-side' => [false], 'server-side' => [true]];
    }

    /**
     * A prohibition on the activity alone hides the identity field and the alternative full name.
     *
     * The control is the same read before the prohibition, which shows both.
     *
     * @dataProvider modes
     * @param bool $servermode Whether the table pages on the server.
     * @return void
     */
    public function test_a_prohibition_on_the_activity_is_followed(bool $servermode): void {
        global $DB;
        $this->resetAfterTest();
        set_config('showuseridentity', 'phone1');
        set_config('alternativefullnameformat', 'lastname, firstname');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $learner = $generator->create_and_enrol($course, 'student', [
            'firstname' => 'Ana',
            'lastname' => 'Souza',
            'phone1' => self::PHONE,
        ]);
        $this->setUser($generator->create_and_enrol($course, 'editingteacher'));

        $row = $this->row($instance, (int) $learner->id, $servermode);
        $this->assertStringContainsString(self::PHONE, $row, 'control: the identity field is shown');
        $this->assertStringContainsString('Souza, Ana', $row, 'control: the alternative name is shown');

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $context = \context_module::instance($instance->cmid);
        assign_capability('moodle/site:viewuseridentity', CAP_PROHIBIT, $roleid, $context->id, true);
        assign_capability('moodle/site:viewfullnames', CAP_PROHIBIT, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $coursecontext = \context_course::instance($course->id);
        $this->assertTrue(has_capability('moodle/site:viewuseridentity', $coursecontext), 'precondition: allowed in the course');

        $row = $this->row($instance, (int) $learner->id, $servermode);
        $this->assertStringNotContainsString(self::PHONE, $row);
        $this->assertStringNotContainsString('Souza, Ana', $row);
    }
}
