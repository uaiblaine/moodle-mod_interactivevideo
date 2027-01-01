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

use mod_interactivevideo\local\report_export;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/user/profile/lib.php');

/**
 * The server export reads the whole population in keyset chunks, and streams it up to reportexportsyncmax.
 *
 * Named apart from report_export_test, which pins the browser's spreadsheet buttons that mod_flexbook
 * still uses. The metadata stays in the class docblock because the plugin still supports 4.5, whose
 * moodle-cs cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\report_export
 * @covers     \mod_interactivevideo\local\report_rows
 */
final class report_server_export_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The activity instance, with cmid. */
    private $instance;

    /** @var \stdClass The course module. */
    private $cm;

    /** @var \context_module The module context. */
    private $context;

    /** @var \stdClass An editing teacher, who may read the report. */
    private $teacher;

    /**
     * A course with an activity and its teacher.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        set_config('reportfields', 'email', 'mod_interactivevideo');

        $this->course = $generator->create_course();
        $this->instance = $generator->create_module('interactivevideo', ['course' => $this->course->id]);
        $this->cm = get_coursemodule_from_id('interactivevideo', $this->instance->cmid, 0, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        // The export carries the report fields its viewer may see (report_field_visibility): the teacher's.
        $this->setUser($this->teacher);
    }

    /**
     * Enrol a student with the given names.
     *
     * @param string $firstname The first name.
     * @param string $lastname The last name.
     * @return \stdClass
     */
    private function student(string $firstname, string $lastname): \stdClass {
        return $this->getDataGenerator()->create_and_enrol($this->course, 'student', [
            'firstname' => $firstname,
            'lastname' => $lastname,
        ]);
    }

    /**
     * Read every row of an export, stopping a runaway iterator rather than hanging on it.
     *
     * @param report_export $export The export.
     * @return array The user ids in the order the rows came.
     */
    private function exported_ids(report_export $export): array {
        $ids = [];
        foreach ($export->rows() as $record) {
            $ids[] = (int) $record->id;
            if (count($ids) > 50) {
                break;
            }
        }
        return $ids;
    }

    /**
     * Chunks neither overlap nor skip, even where a chunk ends inside a run of equal names.
     *
     * @return void
     */
    public function test_the_keyset_chunks_cover_the_population_once_in_order(): void {
        $students = [$this->student('Ana', 'Alves')];
        for ($i = 0; $i < 4; $i++) {
            $students[] = $this->student('Ana', 'Brito');
        }
        $students[] = $this->student('Bia', 'Costa');
        $students[] = $this->student('Caio', 'Costa');
        usort($students, function ($a, $b) {
            return [$a->lastname, $a->firstname, (int) $a->id] <=> [$b->lastname, $b->firstname, (int) $b->id];
        });
        $expected = array_map(fn($user) => (int) $user->id, $students);

        // Chunks of three end inside the run of four Ana Brito, so the id decides the next chunk's start.
        $this->assertSame($expected, $this->exported_ids(new report_export($this->cm, $this->context, 0, 3)));
        // Control: one chunk.
        $this->assertSame($expected, $this->exported_ids(new report_export($this->cm, $this->context, 0)));
    }

    /**
     * A group's export holds its members alone, and a teacher is never a row.
     *
     * @return void
     */
    public function test_a_group_export_holds_its_members(): void {
        $member = $this->student('Ana', 'Alves');
        $other = $this->student('Bia', 'Brito');
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $member->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->teacher->id]);

        $this->assertSame(
            [(int) $member->id],
            $this->exported_ids(new report_export($this->cm, $this->context, (int) $group->id))
        );
        $this->assertSame(
            [(int) $member->id, (int) $other->id],
            $this->exported_ids(new report_export($this->cm, $this->context, 0))
        );
    }

    /**
     * The cells follow the header, and an interaction's cell is the text of its stored reportView.
     *
     * @return void
     */
    public function test_the_cells_follow_the_header(): void {
        global $DB;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $first = $generator->create_item($this->instance, ['title' => 'Question & answer', 'timestamp' => 5]);
        $second = $generator->create_item($this->instance, ['title' => 'Second', 'timestamp' => 10]);
        $started = $this->student('Ana', 'Alves');
        $untouched = $this->student('Bia', 'Brito');
        $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $this->instance->id,
            'userid' => $started->id,
            'timecreated' => 1700000000,
            'timecompleted' => 0,
            'completionpercentage' => 50,
            'xp' => 12.5,
            'completeditems' => json_encode([(string) $first->id]),
            'completiondetails' => json_encode([
                json_encode(['id' => $first->id, 'reportView' => '<span class="x">Answered <b>B</b></span>']),
                json_encode(['id' => $second->id, 'deleted' => true, 'reportView' => 'gone']),
            ]),
        ]);

        $export = new report_export($this->cm, $this->context, 0);
        $columns = $export->get_columns();
        $this->assertSame(
            ['id', 'firstname', 'lastname', 'identity_email', 'timecreated', 'timecompleted', 'completionpercentage', 'xp'],
            array_slice(array_keys($columns), 0, 8)
        );
        // The interactions follow, in the report's order; the instance may carry others of its own.
        $this->assertSame(
            ['item_' . $first->id, 'item_' . $second->id],
            array_slice(array_keys($columns), -2)
        );
        $this->assertSame('Question & answer', $columns['item_' . $first->id]);

        $rows = [];
        foreach ($export->rows() as $record) {
            $rows[(int) $record->id] = $export->format_row($record);
        }
        $row = $rows[(int) $started->id];
        $this->assertSame(array_keys($columns), array_keys($row));
        $expected = [
            'id' => (int) $started->id,
            'firstname' => 'Ana',
            'lastname' => 'Alves',
            'identity_email' => $started->email,
            'timecreated' => userdate(1700000000),
            'timecompleted' => get_string('inprogress', 'mod_interactivevideo'),
            'completionpercentage' => '50%',
            'xp' => '12.5',
            'item_' . $first->id => 'Answered B',
            'item_' . $second->id => '-',
        ];
        $this->assertSame($expected, array_intersect_key($row, $expected));

        $blank = $rows[(int) $untouched->id];
        $this->assertSame(['', '', '', ''], [$blank['timecreated'], $blank['timecompleted'], $blank['completionpercentage'],
            $blank['xp']]);
        $this->assertSame('-', $blank['item_' . $first->id]);
    }

    /**
     * A data cell that starts a formula reaches the streamed file neutralised.
     *
     * The escape is core's (spout_base, which the CSV dataformat extends); this pins that the streamed
     * export relies on it for the cells. The tab-bound export escapes its own cells
     * (get_report_export_chunk_test).
     *
     * @return void
     */
    public function test_csv_cells_cannot_carry_a_formula(): void {
        $this->student('=HYPERLINK("http://example.com")', 'Alves');
        $export = new report_export($this->cm, $this->context, 0);

        ob_start();
        $export->download('csv');
        $content = ob_get_clean();
        $this->assertStringContainsString("'=HYPERLINK(", $content);
        $this->assertStringNotContainsString(',=HYPERLINK(', $content);
    }

    /**
     * A header can carry a formula as easily as a cell, and core does not escape the header row.
     *
     * @return void
     */
    public function test_headers_cannot_carry_a_formula(): void {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $item = $generator->create_item($this->instance, ['title' => '=SUM(1,2)', 'timestamp' => 5]);

        $columns = (new report_export($this->cm, $this->context, 0))->get_columns();
        $this->assertSame("'=SUM(1,2)", $columns['item_' . $item->id]);
        $this->assertSame(get_string('timestarted', 'mod_interactivevideo'), $columns['timecreated'], 'control');
    }

    /**
     * An export above reportexportsyncmax is built in the tab, and 0 keeps every export on the server.
     *
     * The page's controls carry the same decision, so the buttons take the path the endpoint accepts.
     *
     * @return void
     */
    public function test_large_exports_are_built_in_the_tab(): void {
        $this->student('Ana', 'Alves');
        $this->student('Bia', 'Brito');

        set_config('reportexportsyncmax', '2', 'mod_interactivevideo');
        $this->assertFalse(report_export::is_tab_export((int) $this->course->id, 0), 'at the limit');
        $this->assertFalse(report_export::template_context($this->cm, 0, false)['tabexport'], 'at the limit');
        $this->student('Caio', 'Costa');
        $this->assertTrue(report_export::is_tab_export((int) $this->course->id, 0));
        $context = report_export::template_context($this->cm, 0, false);
        $this->assertTrue($context['tabexport']);
        $this->assertSame((int) $this->instance->id, $context['instanceid']);

        set_config('reportexportsyncmax', '0', 'mod_interactivevideo');
        $this->assertFalse(report_export::is_tab_export((int) $this->course->id, 0));

        unset_config('reportexportsyncmax', 'mod_interactivevideo');
        $this->assertSame(25000, report_export::sync_max());
    }

    /**
     * Only CSV and Excel are offered, and only while their dataformat is enabled.
     *
     * @return void
     */
    public function test_the_offered_formats(): void {
        $this->assertSame(['csv', 'excel'], report_export::available_formats());
        $this->assertSame('csv', report_export::require_format('csv'));

        \core\plugininfo\dataformat::enable_plugin('excel', 0);
        \core_plugin_manager::reset_caches();
        $this->assertSame(['csv'], report_export::available_formats());

        $this->expectException(\moodle_exception::class);
        report_export::require_format('json');
    }

    /**
     * The export endpoint authorises, resolves the group and refuses to stream an export above the limit.
     *
     * Structural, because the endpoint ends the request: what is pinned is the order of its checks.
     *
     * @return void
     */
    public function test_the_endpoint_checks_before_it_exports(): void {
        $source = file_get_contents(__DIR__ . '/../report_export.php');
        $this->assertMatchesRegularExpression(
            '/require_login\(\$course, false, \$cm\);.*?'
                . "coursestaff::require_staff\(\\\$context, 'mod\/interactivevideo:viewreport'\);.*?"
                . 'require_sesskey\(\);.*?'
                . 'report_export::require_format\(\$format\);.*?'
                . 'interactivevideo_util::resolve_report_group\(\$cm, \$context, \$groupid\);.*?'
                . 'if \(report_export::is_tab_export\(\$course->id, \$groupid\)\) \{\s*'
                . "throw new moodle_exception\\('reportexportinpage'.*?"
                . '->download\(\$format\)/s',
            $source
        );
        $this->assertStringNotContainsString('export_report::queue', $source);
    }

    /**
     * A custom profile field whose short name has capitals is found by the export and the table alike.
     *
     * The setting holds field names lower-cased, so the field is matched ignoring case, as core matches it.
     * Found, the checkbox shows as the field displays it; missed, the export would carry the stored 1 and the
     * table would not offer the field. The lower-case field beside it is the control.
     * Change that must make it fail: look the short names up by case-sensitive equality again.
     *
     * @return void
     */
    public function test_a_profile_field_with_capitals_is_found(): void {
        global $DB, $PAGE;
        $generator = $this->getDataGenerator();
        $fields = [];
        foreach (['Consent', 'agreed'] as $shortname) {
            $fields[$shortname] = $generator->create_custom_profile_field([
                'datatype' => 'checkbox',
                'shortname' => $shortname,
                'name' => ucfirst($shortname),
                'visible' => PROFILE_VISIBLE_ALL,
            ]);
        }
        set_config('reportfields', 'email,profile_field_Consent,profile_field_agreed', 'mod_interactivevideo');
        $learner = $this->student('Ana', 'Alves');
        foreach ($fields as $field) {
            $DB->insert_record('user_info_data', (object) ['userid' => $learner->id, 'fieldid' => $field->id, 'data' => '1']);
        }

        $export = new report_export($this->cm, $this->context, 0);
        $row = null;
        foreach ($export->rows() as $record) {
            if ((int) $record->id === (int) $learner->id) {
                $row = $export->format_row($record);
            }
        }
        $this->assertSame(get_string('yes'), $row['identity_profile_field_agreed'], 'control: the lower-case field');
        $this->assertSame(get_string('yes'), $row['identity_profile_field_consent']);

        $PAGE->set_context($this->context);
        $rows = new \mod_interactivevideo\local\report_rows($PAGE, (int) $this->instance->id, null, $this->context);
        $this->assertArrayHasKey('profile_field_agreed', $rows->get_custom_fields(), 'control');
        $this->assertArrayHasKey('profile_field_consent', $rows->get_custom_fields());
    }
}
