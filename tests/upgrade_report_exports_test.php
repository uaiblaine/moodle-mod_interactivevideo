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
require_once($CFG->dirroot . '/mod/interactivevideo/db/upgradelib.php');

/**
 * The upgrade to the tab-bound export deletes what the background export left behind.
 *
 * The background path stored each export in the reportexport area and queued it as an export_report
 * ad hoc task; neither is read any more. The metadata stays in the class docblock because the plugin
 * still supports 4.5, whose moodle-cs cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::interactivevideo_delete_background_report_exports
 */
final class upgrade_report_exports_test extends \advanced_testcase {
    /**
     * Store a file in an area of an activity's context.
     *
     * @param \context_module $context The context.
     * @param string $filearea The area.
     * @param int $itemid The item.
     * @return \stored_file
     */
    private function store(\context_module $context, string $filearea, int $itemid): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/0/',
            'filename' => 'export.csv',
        ], "id,name\n1,Ana\n");
    }

    /**
     * Every stored export goes, in every activity, with every export still waiting; other areas and
     * other tasks stay.
     *
     * @return void
     */
    public function test_the_upgrade_deletes_the_old_exports(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $contexts = [];
        foreach ([1, 2] as $i) {
            $instance = $generator->create_module('interactivevideo', ['course' => $course->id]);
            $contexts[$i] = \context_module::instance($instance->cmid);
        }
        $this->store($contexts[1], 'reportexport', 7);
        $this->store($contexts[1], 'reportexport', 8);
        $this->store($contexts[2], 'reportexport', 9);
        $kept = $this->store($contexts[1], 'public', 0);
        foreach (['\\mod_interactivevideo\\task\\export_report', '\\mod_interactivevideo\\task\\rate_outcomes'] as $classname) {
            $DB->insert_record('task_adhoc', (object) [
                'component' => 'mod_interactivevideo',
                'classname' => $classname,
                'nextruntime' => time(),
                'customdata' => '{}',
                'blocking' => 0,
            ]);
        }

        $this->assertSame(2, interactivevideo_delete_background_report_exports());

        $this->assertSame(0, $DB->count_records('files', ['component' => 'mod_interactivevideo', 'filearea' => 'reportexport']));
        $this->assertTrue(get_file_storage()->file_exists_by_hash($kept->get_pathnamehash()), 'another area stays');
        $this->assertFalse($DB->record_exists('task_adhoc', ['classname' => '\\mod_interactivevideo\\task\\export_report']));
        $this->assertTrue(
            $DB->record_exists('task_adhoc', ['classname' => '\\mod_interactivevideo\\task\\rate_outcomes']),
            'another task stays'
        );

        // Run again, as a retried upgrade would: nothing is left to find.
        $this->assertSame(0, interactivevideo_delete_background_report_exports());
    }

    /**
     * The step runs the helper and ends at its own savepoint, which is the version this plugin declares.
     *
     * Structural: running the upgrade itself would replay every step from the version it is handed.
     *
     * @return void
     */
    public function test_the_step_runs_the_helper(): void {
        $source = file_get_contents(__DIR__ . '/../db/upgrade.php');
        $this->assertMatchesRegularExpression(
            '/if \(\$oldversion < 2026101902\) \{.*?'
                . 'interactivevideo_delete_background_report_exports\(\);\s*'
                . "upgrade_mod_savepoint\(true, 2026101902, 'interactivevideo'\);/s",
            $source
        );
        $plugin = new \stdClass();
        require(__DIR__ . '/../version.php');
        $this->assertGreaterThanOrEqual(2026101902, $plugin->version);
    }
}
