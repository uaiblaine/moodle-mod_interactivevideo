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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use mod_interactivevideo\privacy\provider;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * What the privacy provider declares and exports.
 *
 * Core's compliance check works at table level: it never compares the declared columns with the
 * schema, and it never looks at an export. Both gaps here passed it — seven columns of the log and
 * the learner's last playback position were undeclared, and an export carried the log's text with
 * links to files it did not include.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\privacy\provider::class)]
final class privacy_export_test extends \core_privacy\tests\provider_testcase {
    /**
     * The plugin counts as compliant with core's privacy API.
     *
     * Core's own sweep is not in the plugin's test suite, which is all a plugin's CI runs.
     *
     * @return void
     */
    public function test_the_component_is_compliant(): void {
        $this->assertTrue((new \core_privacy\manager())->component_is_compliant('mod_interactivevideo'));
    }

    /**
     * Every column of the two learner tables is declared, except the row id.
     *
     * Read from the live schema, so a column added by a later upgrade fails here until it is declared.
     *
     * @return void
     */
    public function test_every_learner_column_is_declared(): void {
        global $DB;

        $declared = [];
        foreach (provider::get_metadata(new collection('mod_interactivevideo'))->get_collection() as $item) {
            if ($item instanceof database_table) {
                $declared[$item->get_name()] = array_keys($item->get_privacy_fields());
            }
        }

        foreach (['interactivevideo_completion', 'interactivevideo_log'] as $table) {
            $columns = array_diff(array_keys($DB->get_columns($table)), ['id']);
            $this->assertNotEmpty($declared[$table] ?? [], "{$table} is declared");
            $this->assertEqualsCanonicalizing($columns, $declared[$table], "{$table}: declared columns differ from the schema");
            foreach ($declared[$table] as $column) {
                $this->assertTrue(
                    get_string_manager()->string_exists('privacy:metadata:' . $column, 'mod_interactivevideo'),
                    "privacy:metadata:{$column} has a string"
                );
            }
        }
    }

    /**
     * An export carries the learner's files from every log area, and the text points at them.
     *
     * @return void
     */
    public function test_an_export_carries_the_log_files_and_rewrites_their_links(): void {
        global $DB;
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $learner = $generator->create_and_enrol($course, 'student');
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $context = \context_module::instance($video->cmid);

        $completionid = $DB->insert_record('interactivevideo_completion', (object) [
            'userid' => $learner->id,
            'cmid' => $video->id,
            'completeditems' => '[]',
            'completiondetails' => '[]',
            'lastviewed' => 42,
            'timecreated' => time(),
        ]);
        $logid = $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $learner->id,
            'cmid' => $video->id,
            'annotationid' => 0,
            'completionid' => $completionid,
            'intg4' => 1,
            'char4' => 'resolved',
            'text1' => '<p><img src="@@PLUGINFILE@@/answer.png"></p>',
            'text2' => null,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        foreach (\interactivevideo_util::LOG_FILE_AREAS as $area) {
            get_file_storage()->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'mod_interactivevideo',
                'filearea' => $area,
                'itemid' => $logid,
                'filepath' => '/',
                'filename' => 'answer.png',
            ], 'file in ' . $area);
        }

        provider::export_user_data(new approved_contextlist($learner, 'mod_interactivevideo', [$context->id]));
        $writer = writer::with_context($context);

        foreach (['attachments', 'text1', 'text2', 'text3'] as $area) {
            $files = $writer->get_files(['log', $logid, $area]);
            $this->assertArrayHasKey('answer.png', $files, "the {$area} file is exported");
            $this->assertSame('file in ' . $area, $files['answer.png']->get_content());
        }

        $log = $writer->get_data(['log'])->log[0]->data;
        $this->assertStringNotContainsString('@@PLUGINFILE@@', $log['text1']);
        $this->assertStringContainsString('answer.png', $log['text1'], 'control: the link is still there, rewritten');
        $this->assertNull($log['text2'], 'an empty text stays empty');
        $this->assertEquals(1, $log['intg4']);
        $this->assertSame('resolved', $log['char4']);

        $completion = $writer->get_data(['completion'])->completion[0]->data;
        $this->assertEquals(42, $completion['lastviewed']);
    }
}
