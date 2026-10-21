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
use mod_interactivevideo\local\report_module;
use mod_interactivevideo\local\report_page;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The report's module descriptor, in both shapes the shared report classes serve.
 *
 * This plugin's CI installs no mod_flexbook, so its shape (completion rows and services keyed by the course
 * module id) is built here over this plugin's own tables. The activity is created after three other
 * modules, so its course module id and instance id differ and a query keyed by the wrong one finds the
 * other row instead of passing by coincidence. The metadata stays in the class docblock because the plugin
 * still supports 4.5, whose moodle-cs cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\report_module
 * @covers     \mod_interactivevideo\local\report_page
 * @covers     \mod_interactivevideo\local\report_export
 */
final class report_module_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The course module of the activity. */
    private $cm;

    /** @var \context_module Its context. */
    private $context;

    /** @var \stdClass A learner whose completion row is keyed by the instance id. */
    private $byinstance;

    /** @var \stdClass A learner whose completion row is keyed by the course module id. */
    private $bycm;

    /**
     * An activity whose course module id is not its instance id, and one completion row under each.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $this->course = $generator->create_course();
        for ($i = 0; $i < 3; $i++) {
            $generator->create_module('label', ['course' => $this->course->id]);
        }
        $instance = $generator->create_module('interactivevideo', ['course' => $this->course->id]);
        $this->cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->assertNotEquals((int) $this->cm->id, (int) $this->cm->instance, 'the two ids must differ');

        $this->byinstance = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Ana', 'lastname' => 'Alves']);
        $this->bycm = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Bia', 'lastname' => 'Brito']);
        $rows = [
            [$this->byinstance, (int) $this->cm->instance, 60],
            [$this->bycm, (int) $this->cm->id, 90],
        ];
        foreach ($rows as [$user, $key, $percentage]) {
            $DB->insert_record('interactivevideo_completion', (object) [
                'cmid' => $key,
                'userid' => $user->id,
                'timecreated' => 1000,
                'timecompleted' => 0,
                'completionpercentage' => $percentage,
                'xp' => 0,
                'completeditems' => '[]',
                'completiondetails' => '[]',
            ]);
        }
        $this->setAdminUser();
    }

    /**
     * A descriptor shaped as mod_flexbook's, keyed by course module id, over this plugin's tables.
     *
     * @return report_module
     */
    private function cm_keyed(): report_module {
        return new report_module(
            'interactivevideo',
            'interactivevideo_completion',
            report_module::KEY_COURSEMODULE,
            report_module::KEY_COURSEMODULE,
            '\\interactivevideo_util',
            'probe_get_report_page',
            'probe_get_report_export_chunk',
            'cmid',
            '/mod/interactivevideo/report_export.php'
        );
    }

    /**
     * The completion percentage of each learner on the first page, by user id; null without a row.
     *
     * @param report_module $module The descriptor.
     * @return array
     */
    private function page_percentages(report_module $module): array {
        $page = new report_page($this->cm, $this->context, 0, '', [], null, $module);
        $percentages = [];
        foreach ($page->rows(0, 10, 'name', 'asc') as $row) {
            $percentages[(int) $row->id] = $row->completionpercentage === null ? null : (int) $row->completionpercentage;
        }
        return $percentages;
    }

    /**
     * This module's own descriptor: instance ids, its own services, tables and export page.
     *
     * @return void
     */
    public function test_interactivevideo_shape(): void {
        $module = report_module::interactivevideo();
        $this->assertSame('mod_interactivevideo', $module->component());
        $this->assertSame('interactivevideo', $module->instance_table());
        $this->assertSame('interactivevideo_completion', $module->completion_table());
        $this->assertSame((int) $this->cm->instance, $module->completion_cmid($this->cm));
        $this->assertSame((int) $this->cm->instance, $module->service_id($this->cm));
        $this->assertSame('mod_interactivevideo_get_report_page', $module->page_service());
        $this->assertSame('mod_interactivevideo_get_report_export_chunk', $module->chunk_service());
        $this->assertSame('instanceid', $module->chunk_id_param());
        $this->assertSame('/mod/interactivevideo/report_export.php', $module->export_url()->out_as_local_url(false));
        $this->assertSame('\\interactivevideo_util', $module->util_class());
    }

    /**
     * mod_flexbook's shape: course module ids, its own services, and its own report fields.
     *
     * @return void
     */
    public function test_flexbook_shape(): void {
        $module = new report_module(
            'flexbook',
            'flexbook_completion',
            report_module::KEY_COURSEMODULE,
            report_module::KEY_COURSEMODULE,
            '\\mod_flexbook\\util',
            'mod_flexbook_get_report_page',
            'mod_flexbook_get_report_export_chunk',
            'cmid',
            '/mod/flexbook/report_export.php'
        );
        $this->assertSame('mod_flexbook', $module->component());
        $this->assertSame('flexbook', $module->instance_table());
        $this->assertSame('flexbook_completion', $module->completion_table());
        $this->assertSame((int) $this->cm->id, $module->completion_cmid($this->cm));
        $this->assertSame((int) $this->cm->id, $module->service_id($this->cm));
        $this->assertSame('/mod/flexbook/report_export.php', $module->export_url()->out_as_local_url(false));

        // Each module's report fields come from its own component.
        set_config('reportfields', 'email', 'mod_interactivevideo');
        set_config('reportfields', ' IDNUMBER ,city', 'mod_flexbook');
        $this->assertSame(['idnumber', 'city'], $module->report_fields());
        $this->assertSame(['email'], report_module::interactivevideo()->report_fields());
        $this->assertSame(['email'], \mod_interactivevideo\local\report_rows::report_fields());
        $this->assertSame(['idnumber', 'city'], \mod_interactivevideo\local\report_rows::report_fields($module));
    }

    /**
     * A string the module lacks comes from mod_interactivevideo; one it has comes from itself.
     *
     * @return void
     */
    public function test_strings_fall_back_to_interactivevideo(): void {
        $probe = new report_module(
            'reportprobe',
            'reportprobe_completion',
            report_module::KEY_INSTANCE,
            report_module::KEY_INSTANCE,
            '\\interactivevideo_util',
            'a',
            'b',
            'c',
            '/d.php'
        );
        $this->assertSame(get_string('timestarted', 'mod_interactivevideo'), $probe->get_string('timestarted'));
        $this->assertSame(
            get_string('reportchoosegroup', 'mod_interactivevideo', 5),
            report_module::interactivevideo()->get_string('reportchoosegroup', 5)
        );
    }

    /**
     * An id key outside the two known ones is refused.
     *
     * @return void
     */
    public function test_unknown_key_is_refused(): void {
        $this->expectException(\coding_exception::class);
        new report_module(
            'interactivevideo',
            'interactivevideo_completion',
            report_module::KEY_INSTANCE,
            'cm',
            '\\interactivevideo_util',
            'a',
            'b',
            'c',
            '/d.php'
        );
    }

    /**
     * The page, its footer and the export read the completion rows by the key the descriptor declares.
     *
     * @return void
     */
    public function test_rows_follow_the_declared_key(): void {
        global $DB;
        $byinstance = (int) $this->byinstance->id;
        $bycm = (int) $this->bycm->id;

        $this->assertSame([$byinstance => 60, $bycm => null], $this->page_percentages(report_module::interactivevideo()));
        $this->assertSame([$byinstance => null, $bycm => 90], $this->page_percentages($this->cm_keyed()));

        $started = [['name' => 'started', 'values' => ['started']]];
        $page = new report_page($this->cm, $this->context, 0, '', $started, null, $this->cm_keyed());
        $this->assertSame(1, $page->filtered());
        $this->assertEquals(90, $page->aggregates()['maxpercentage']);
        $control = new report_page($this->cm, $this->context, 0, '', $started);
        $this->assertEquals(60, $control->aggregates()['maxpercentage'], 'control: the instance-keyed row');

        $this->assertTrue(report_module::interactivevideo()->has_completion($this->cm));
        $this->assertTrue($this->cm_keyed()->has_completion($this->cm));
        $DB->delete_records('interactivevideo_completion', ['cmid' => $this->cm->id]);
        $this->assertFalse($this->cm_keyed()->has_completion($this->cm));
        $this->assertTrue(report_module::interactivevideo()->has_completion($this->cm), 'control');
    }

    /**
     * The tab-bound export's chunk carries the row the descriptor's key selects.
     *
     * @return void
     */
    public function test_export_follows_the_declared_key(): void {
        $percentages = function (report_module $module): array {
            $chunk = (new report_export($this->cm, $this->context, 0, report_export::CHUNK_SIZE, $module))->chunk(0, 10);
            $index = array_search(get_string('completionpercentage', 'mod_interactivevideo'), $chunk['columns'], true);
            $this->assertNotFalse($index);
            $out = [];
            foreach ($chunk['rows'] as $row) {
                $out[(int) $row[0]] = $row[$index];
            }
            return $out;
        };
        $byinstance = (int) $this->byinstance->id;
        $bycm = (int) $this->bycm->id;
        $this->assertSame([$byinstance => '60%', $bycm => ''], $percentages(report_module::interactivevideo()));
        $this->assertSame([$byinstance => '', $bycm => '90%'], $percentages($this->cm_keyed()));
    }

    /**
     * The export controls name the module's chunk service and the id that service takes.
     *
     * @return void
     */
    public function test_template_context_names_the_modules_service(): void {
        $own = report_export::template_context($this->cm, 0, false);
        $this->assertSame('mod_interactivevideo_get_report_export_chunk', $own['chunkservice']);
        $this->assertSame('instanceid', $own['chunkidparam']);
        $this->assertSame((int) $this->cm->instance, $own['chunkid']);

        $other = report_export::template_context($this->cm, 0, true, $this->cm_keyed());
        $this->assertSame('probe_get_report_export_chunk', $other['chunkservice']);
        $this->assertSame('cmid', $other['chunkidparam']);
        $this->assertSame((int) $this->cm->id, $other['chunkid']);
        $this->assertSame((int) $this->cm->instance, $other['instanceid']);
        $this->assertTrue($other['paged']);
    }

    /**
     * A course module of another module is refused rather than read through this descriptor's tables.
     *
     * @return void
     */
    public function test_a_course_module_of_another_module_is_refused(): void {
        $flexbook = new report_module(
            'flexbook',
            'flexbook_completion',
            report_module::KEY_COURSEMODULE,
            report_module::KEY_COURSEMODULE,
            '\\mod_flexbook\\util',
            'mod_flexbook_get_report_page',
            'mod_flexbook_get_report_export_chunk',
            'cmid',
            '/mod/flexbook/report_export.php'
        );
        // Control: each class accepts the course module of its own descriptor's module.
        $this->assertInstanceOf(report_page::class, new report_page($this->cm, $this->context, 0));
        $this->assertInstanceOf(report_export::class, new report_export($this->cm, $this->context, 0));

        $builds = [
            'page' => fn() => new report_page($this->cm, $this->context, 0, '', [], null, $flexbook),
            'export' => fn() => new report_export($this->cm, $this->context, 0, report_export::CHUNK_SIZE, $flexbook),
        ];
        foreach ($builds as $name => $build) {
            try {
                $build();
                $this->fail("The {$name} read an interactivevideo course module as a flexbook one");
            } catch (\coding_exception $e) {
                $this->assertStringContainsString('interactivevideo course module read as flexbook', $e->getMessage());
            }
        }
    }
}
