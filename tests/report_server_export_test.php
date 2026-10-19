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

/**
 * The server export reads the whole population in keyset chunks, and serves a stored export to its requester only.
 *
 * Named apart from report_export_test, which pins the browser's spreadsheet buttons that mod_flexbook
 * still uses. The metadata stays in the class docblock because the plugin still supports 4.5, whose
 * moodle-cs cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\report_export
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
     * A data cell that starts a formula reaches the file neutralised.
     *
     * The escape is core's (spout_base, which the CSV dataformat extends); this pins that the export
     * relies on it for the cells and that it holds for the file a teacher downloads.
     *
     * @return void
     */
    public function test_csv_cells_cannot_carry_a_formula(): void {
        $this->student('=HYPERLINK("http://example.com")', 'Alves');
        $export = new report_export($this->cm, $this->context, 0);

        $file = $export->write_to_filearea('csv', 5, (int) $this->teacher->id);
        $this->assertStringContainsString("'=HYPERLINK(", $file->get_content());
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
     * The stored export is owned by its requester, and a retry replaces it.
     *
     * @return void
     */
    public function test_the_stored_export_is_owned_by_its_requester(): void {
        $this->student('Ana', 'Alves');
        $this->setUser($this->teacher);
        $export = new report_export($this->cm, $this->context, 0);

        $file = $export->write_to_filearea('csv', 42, (int) $this->teacher->id);
        $this->assertSame((int) $this->context->id, (int) $file->get_contextid());
        $this->assertSame(report_export::FILEAREA, $file->get_filearea());
        $this->assertSame(42, (int) $file->get_itemid());
        $this->assertSame((int) $this->teacher->id, (int) $file->get_userid());
        $this->assertStringEndsWith('.csv', $file->get_filename());
        $this->assertSame('/0/', $file->get_filepath(), 'the group it was written for');
        $content = $file->get_content();
        $this->assertStringContainsString(get_string('timestarted', 'mod_interactivevideo'), $content);
        $this->assertStringContainsString('Alves', $content);

        // A retried task writes the same item again rather than failing on the file left behind.
        $export->write_to_filearea('csv', 42, (int) $this->teacher->id);
        $files = get_file_storage()->get_area_files(
            $this->context->id,
            'mod_interactivevideo',
            report_export::FILEAREA,
            42,
            '',
            false
        );
        $this->assertCount(1, $files);
    }

    /**
     * Store an export for the teacher.
     *
     * @return \stored_file
     */
    private function stored_export(): \stored_file {
        $this->setUser($this->teacher);
        return (new report_export($this->cm, $this->context, 0))->write_to_filearea('csv', 7, (int) $this->teacher->id);
    }

    /**
     * Only the requester downloads the export, while they hold viewreport and within its retention.
     *
     * @return void
     */
    public function test_only_the_requester_downloads_the_export(): void {
        $file = $this->stored_export();
        $this->assertTrue(report_export::can_download($file, $this->cm, $this->context), 'control: the requester');

        $colleague = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($colleague);
        $this->assertTrue(has_capability('mod/interactivevideo:viewreport', $this->context));
        $this->assertFalse(report_export::can_download($file, $this->cm, $this->context), 'another teacher');

        $this->setGuestUser();
        $this->assertFalse(report_export::can_download($file, $this->cm, $this->context), 'a guest');
    }

    /**
     * The requester loses the export with the capability.
     *
     * @return void
     */
    public function test_the_requester_without_viewreport_is_refused(): void {
        global $DB;
        $file = $this->stored_export();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('mod/interactivevideo:viewreport', CAP_PROHIBIT, $roleid, $this->context->id, true);

        $this->assertFalse(report_export::can_download($file, $this->cm, $this->context));
    }

    /**
     * The requester loses a group's export with the group, as they would lose the group's report.
     *
     * @return void
     */
    public function test_the_requester_who_left_the_group_is_refused(): void {
        global $DB;
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'groupmode' => SEPARATEGROUPS,
        ]);
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->teacher->id]);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->setUser($this->teacher);
        $file = (new report_export($cm, $context, (int) $group->id))->write_to_filearea('csv', 8, (int) $this->teacher->id);
        $this->assertTrue(report_export::can_download($file, $cm, $context), 'control: still a member');

        groups_remove_member($group->id, $this->teacher->id);
        $this->assertFalse(report_export::can_download($file, $cm, $context));
    }

    /**
     * An export past its retention is not served, even before the cleanup deletes it.
     *
     * @return void
     */
    public function test_an_expired_export_is_not_served(): void {
        global $DB;
        $file = $this->stored_export();
        $DB->set_field('files', 'timecreated', time() - report_export::RETENTION - 60, ['id' => $file->get_id()]);
        $file = get_file_storage()->get_file_by_id($file->get_id());

        $this->assertFalse(report_export::can_download($file, $this->cm, $this->context));
    }

    /**
     * An export of one activity is not served through another activity's context.
     *
     * @return void
     */
    public function test_an_export_belongs_to_its_activity(): void {
        $file = $this->stored_export();
        $other = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);

        $othercm = get_coursemodule_from_id('interactivevideo', $other->cmid, 0, false, MUST_EXIST);
        $this->assertFalse(report_export::can_download($file, $othercm, \context_module::instance($other->cmid)));
    }

    /**
     * pluginfile serves the export area only through can_download(), and only as a download.
     *
     * Structural, because a file that is served ends the request: what is pinned is that the area is
     * listed and that its branch asks can_download() before send_stored_file().
     *
     * @return void
     */
    public function test_pluginfile_serves_the_area_through_the_rule(): void {
        $source = file_get_contents(__DIR__ . '/../lib.php');
        $this->assertStringContainsString(
            '$exportareas = [\\mod_interactivevideo\\local\\report_export::FILEAREA];',
            $source
        );
        $this->assertMatchesRegularExpression(
            '/if \(in_array\(\$filearea, \$exportareas, true\)\) \{\s*'
                . 'if \(!\\\\mod_interactivevideo\\\\local\\\\report_export::can_download\(\$file, \$cm, \$context\)\) \{\s*'
                . 'send_file_not_found\(\);\s*\}\s*'
                . 'send_stored_file\(\$file, 0, 0, true, \$options\);/',
            $source
        );
    }

    /**
     * The cleanup deletes exports past their retention and keeps the fresh ones.
     *
     * @return void
     */
    public function test_the_cleanup_deletes_expired_exports(): void {
        global $DB;
        $export = new report_export($this->cm, $this->context, 0);
        $old = $export->write_to_filearea('csv', 1, (int) $this->teacher->id);
        $export->write_to_filearea('csv', 2, (int) $this->teacher->id);
        $DB->set_field_select(
            'files',
            'timecreated',
            time() - report_export::RETENTION - 60,
            'component = ? AND filearea = ? AND itemid = ?',
            ['mod_interactivevideo', report_export::FILEAREA, 1]
        );

        $this->expectOutputString("Report exports deleted: 1\n");
        (new \mod_interactivevideo\task\cleanup_report_exports())->execute();

        $fs = get_file_storage();
        $this->assertTrue($fs->is_area_empty($this->context->id, 'mod_interactivevideo', report_export::FILEAREA, 1, true));
        $this->assertFalse($fs->is_area_empty($this->context->id, 'mod_interactivevideo', report_export::FILEAREA, 2));
        $this->assertFalse($fs->file_exists_by_hash($old->get_pathnamehash()));
    }

    /**
     * An export above reportexportsyncmax goes to the background, and 0 keeps every export in the request.
     *
     * @return void
     */
    public function test_large_exports_go_to_the_background(): void {
        $this->student('Ana', 'Alves');
        $this->student('Bia', 'Brito');

        set_config('reportexportsyncmax', '2', 'mod_interactivevideo');
        $this->assertFalse(report_export::runs_in_background((int) $this->course->id, 0), 'at the limit');
        $this->student('Caio', 'Costa');
        $this->assertTrue(report_export::runs_in_background((int) $this->course->id, 0));

        set_config('reportexportsyncmax', '0', 'mod_interactivevideo');
        $this->assertFalse(report_export::runs_in_background((int) $this->course->id, 0));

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
     * The export endpoint authorises, resolves the group and sends large exports to the task.
     *
     * Structural, because the endpoint ends the request: what is pinned is the order of its checks.
     *
     * @return void
     */
    public function test_the_endpoint_checks_before_it_exports(): void {
        $source = file_get_contents(__DIR__ . '/../report_export.php');
        $this->assertMatchesRegularExpression(
            '/require_login\(\$course, false, \$cm\);.*?'
                . "require_capability\('mod\/interactivevideo:viewreport', \\\$context\);.*?"
                . 'require_sesskey\(\);.*?'
                . 'report_export::require_format\(\$format\);.*?'
                . 'interactivevideo_util::resolve_report_group\(\$cm, \$context, \$groupid\);.*?'
                . 'report_export::runs_in_background\(.*?export_report::queue\(.*?->download\(\$format\)/s',
            $source
        );
    }
}
