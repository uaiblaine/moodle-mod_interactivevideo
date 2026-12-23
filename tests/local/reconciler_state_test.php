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

namespace mod_interactivevideo\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/recording_lock_factory.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/throwing_lock_factory.php');

use mod_interactivevideo\completion_reconciler;
use mod_interactivevideo\tests\fixtures\throwing_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * The reconciler's working state in interactivevideo_reconcile, its move out of plugin config, and the window cap.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reconciler_state::class)]
#[CoversMethod(completion_reconciler::class, 'run_scheduled')]
#[CoversMethod(completion_reconciler::class, 'max_windows_setting')]
#[CoversMethod(completion_reconciler::class, 'options_from_cli')]
#[CoversClass(\mod_interactivevideo\task\reconcile_completion::class)]
final class reconciler_state_test extends \advanced_testcase {
    /**
     * An activity with one interaction worth 10 XP.
     *
     * @return \stdClass The instance.
     */
    private function activity(): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $course->id]);
        $generator->create_item($instance, ['xp' => 10, 'timestamp' => 5]);
        return $instance;
    }

    /**
     * A new learner whose row lost an interaction it holds the detail of, which the repair pass puts back.
     *
     * @param int $instanceid The interactive video instance id.
     * @return int The learner.
     */
    private function drifted_learner(int $instanceid): int {
        global $DB;
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $itemid = (int) $DB->get_field('interactivevideo_items', 'id', ['annotationid' => $instanceid], MUST_EXIST);
        $detail = ['id' => $itemid, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => 1700000000000];
        $completionid = $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instanceid,
            'userid' => $userid,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 0,
            'completeditems' => '[]',
            'completionpercentage' => 0,
            'completiondetails' => json_encode([json_encode($detail)]),
        ]);
        $DB->insert_record('interactivevideo_log', (object) [
            'cmid' => $instanceid,
            'userid' => $userid,
            'annotationid' => $itemid,
            'completionid' => $completionid,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        return $userid;
    }

    /**
     * The plugin config rows a reconciler run could have written: every name under the old reconcile_ prefix.
     *
     * @return array Name => value.
     */
    private function legacy_config_rows(): array {
        global $DB;
        return array_filter(
            $DB->get_records_menu('config_plugins', ['plugin' => 'mod_interactivevideo'], '', 'name, value'),
            function ($name) {
                return strpos($name, 'reconcile_') === 0;
            },
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * A sweep stopped part-way resumes from its stored cursor on the next run, and neither run writes plugin
     * config or invalidates the config cache, even with a learner on the retry list.
     *
     * @return void
     */
    public function test_a_resumed_sweep_writes_no_plugin_config(): void {
        global $CFG;
        $this->resetAfterTest();
        $instanceid = (int) $this->activity()->id;
        $failing = $this->drifted_learner($instanceid);
        foreach ([1, 2, 3] as $unused) {
            $this->drifted_learner($instanceid);
        }
        $CFG->lock_factory = '\\' . throwing_lock_factory::class;
        throwing_lock_factory::$failon = ["completion_{$instanceid}_{$failing}"];

        // The plugin's config is in the cache now; a set_config() or unset_config() would invalidate it.
        get_config('mod_interactivevideo');
        $cache = \cache::make('core', 'config');
        $this->assertNotFalse($cache->get('mod_interactivevideo'), 'the precondition: the config is cached');

        try {
            $first = completion_reconciler::run_scheduled(null, fn() => 1000, 0, 2, 1);
        } finally {
            throwing_lock_factory::$failon = [];
        }

        $this->assertTrue($first['stopped']);
        $this->assertSame(['pass' => 'repair'], array_intersect_key($first['cursor'], ['pass' => 1]));
        $cursor = json_decode((string) reconciler_state::read(reconciler_state::CURSOR), true);
        $this->assertSame(1000, $cursor['start'], 'the stopped run left no cursor in the table');
        $this->assertSame($first['cursor']['id'], $cursor['id']);
        $this->assertSame(["{$instanceid}:{$failing}"], array_keys(reconciler_state::load()->retry_list()));
        $this->assertSame([], $this->legacy_config_rows(), 'the run wrote its state to plugin config');
        $this->assertNotFalse($cache->get('mod_interactivevideo'), 'the run invalidated the config cache');

        $second = completion_reconciler::run_scheduled(null, fn() => 5000, 0, 0, 1);

        $this->assertFalse($second['stopped']);
        $this->assertNull(reconciler_state::read(reconciler_state::CURSOR));
        // The period the first run began, not a new one: the second run resumed the stored cursor.
        $this->assertSame('1000', reconciler_state::read(reconciler_state::LAST_RUN));
        $this->assertSame([], reconciler_state::load()->retry_list(), 'the retry was not taken off the list');
        $this->assertSame(4, $first['changed'] + $second['changed'] + $second['retried']);
        $this->assertSame([], $this->legacy_config_rows());
        $this->assertNotFalse($cache->get('mod_interactivevideo'));
    }

    /**
     * A run with nothing to do writes its watermarks once; another at the same instant writes nothing.
     *
     * @return void
     */
    public function test_an_idle_run_writes_only_its_watermarks(): void {
        global $DB;
        $this->resetAfterTest();
        completion_reconciler::run_scheduled(null, fn() => 1000);
        $this->assertSame('1000', reconciler_state::read(reconciler_state::LAST_RUN), 'the precondition: a first run');

        $writes = $DB->perf_get_writes();
        $summary = completion_reconciler::run_scheduled(null, fn() => 1000);

        $this->assertFalse($summary['full']);
        $this->assertSame(0, $DB->perf_get_writes() - $writes, 'an idle run rewrote a value it did not change');

        $writes = $DB->perf_get_writes();
        completion_reconciler::run_scheduled(null, fn() => 2000);
        $this->assertSame(1, $DB->perf_get_writes() - $writes, 'the control: a later idle run moves its watermark');
    }

    /**
     * Storing the retry list writes only what changed, in the order the learners were added.
     *
     * @return void
     */
    public function test_the_retry_list_is_written_as_a_difference(): void {
        global $DB;
        $this->resetAfterTest();
        $store = reconciler_state::load();
        $store->save_retry_list(['7:1' => ['n' => 0, 'post' => false], '7:2' => ['n' => 1, 'post' => true]]);

        $writes = $DB->perf_get_writes();
        reconciler_state::load()->save_retry_list(['7:1' => ['n' => 0, 'post' => false], '7:2' => ['n' => 1, 'post' => true]]);
        $this->assertSame(0, $DB->perf_get_writes() - $writes, 'an unchanged list was written again');

        $store = reconciler_state::load();
        $store->save_retry_list(['7:2' => ['n' => 2, 'post' => true], '8:3' => ['n' => 0, 'post' => false]]);
        $this->assertSame(
            ['7:2' => ['n' => 2, 'post' => true], '8:3' => ['n' => 0, 'post' => false]],
            reconciler_state::load()->retry_list()
        );
        $row = $DB->get_record(reconciler_state::TABLE, ['name' => reconciler_state::RETRY_PREFIX . '8:3']);
        $this->assertSame([8, 3], [(int) $row->instanceid, (int) $row->userid]);
    }

    /**
     * The upgrade's migration moves the cursor, the watermarks and the retry list into the table and removes the
     * config keys, and the next scheduled run resumes the period the config held.
     *
     * @return void
     */
    public function test_the_migration_moves_the_state_out_of_config(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = (int) $this->activity()->id;
        $learner = $this->drifted_learner($instanceid);
        $cursor = ['start' => 1000, 'since' => 0, 'full' => true, 'statesince' => 0, 'pass' => 'state', 't' => 0, 'id' => 0];
        $retry = [
            "{$instanceid}:{$learner}" => ['n' => 2, 'post' => false],
            "{$instanceid}:99" => ['n' => 0, 'post' => true],
        ];
        set_config('reconcile_cursor', json_encode($cursor), 'mod_interactivevideo');
        set_config('reconcile_lastrun', 900, 'mod_interactivevideo');
        set_config('reconcile_lastfull', 800, 'mod_interactivevideo');
        set_config('reconcile_retry', json_encode($retry), 'mod_interactivevideo');

        $this->assertSame(5, reconciler_state::migrate_from_config());

        $this->assertSame($cursor, json_decode((string) reconciler_state::read(reconciler_state::CURSOR), true));
        $this->assertSame('900', reconciler_state::read(reconciler_state::LAST_RUN));
        $this->assertSame('800', reconciler_state::read(reconciler_state::LAST_FULL));
        $this->assertSame($retry, reconciler_state::load()->retry_list());
        $row = $DB->get_record(reconciler_state::TABLE, ['name' => reconciler_state::RETRY_PREFIX . "{$instanceid}:{$learner}"]);
        $this->assertSame([$instanceid, $learner], [(int) $row->instanceid, (int) $row->userid]);
        $this->assertSame([], $this->legacy_config_rows(), 'the config keys were left behind');
        $this->assertFalse(get_config('mod_interactivevideo', 'reconcile_cursor'));

        // Run again, it finds nothing to move and leaves the table as it is.
        $this->assertSame(0, reconciler_state::migrate_from_config());
        $this->assertSame('900', reconciler_state::read(reconciler_state::LAST_RUN));

        // The period the config held is resumed, not restarted: its start becomes the watermark. Its cursor is past
        // the repair pass, so only the migrated retry entry can repair the learner.
        $summary = completion_reconciler::run_scheduled(null, fn() => 5000);
        $this->assertFalse($summary['stopped']);
        $this->assertSame('1000', reconciler_state::read(reconciler_state::LAST_RUN));
        $this->assertNotSame(
            '[]',
            $DB->get_field('interactivevideo_completion', 'completeditems', ['cmid' => $instanceid, 'userid' => $learner]),
            'the migrated retry entry was not retried'
        );
        $this->assertArrayNotHasKey("{$instanceid}:{$learner}", reconciler_state::load()->retry_list());
    }

    /**
     * The setting caps the windows of one scheduled run, within its bounds.
     *
     * @return void
     */
    public function test_the_window_cap_setting_bounds_a_scheduled_run(): void {
        $this->resetAfterTest();
        $instanceid = (int) $this->activity()->id;
        $this->drifted_learner($instanceid);
        set_config('reconcilemaxwindows', 1, 'mod_interactivevideo');

        ob_start();
        (new \mod_interactivevideo\task\reconcile_completion())->execute();
        $output = ob_get_clean();

        $this->assertStringContainsString('stopped after 1 windows', $output);
        $this->assertNotNull(reconciler_state::read(reconciler_state::CURSOR), 'the capped run left no cursor');

        // The control: with the default the next run finishes the period.
        unset_config('reconcilemaxwindows', 'mod_interactivevideo');
        ob_start();
        (new \mod_interactivevideo\task\reconcile_completion())->execute();
        $output = ob_get_clean();
        $this->assertStringNotContainsString('stopped after', $output);
        $this->assertNull(reconciler_state::read(reconciler_state::CURSOR));

        $cases = [
            'unset' => [null, completion_reconciler::MAX_WINDOWS_PER_RUN],
            'in range' => ['250', 250],
            'zero' => ['0', completion_reconciler::MIN_WINDOWS_SETTING],
            'negative' => ['-5', completion_reconciler::MIN_WINDOWS_SETTING],
            'too large' => ['20000', completion_reconciler::MAX_WINDOWS_SETTING],
            'not a number' => ['abc', completion_reconciler::MAX_WINDOWS_PER_RUN],
            'a fraction' => ['2.5', completion_reconciler::MAX_WINDOWS_PER_RUN],
        ];
        foreach ($cases as $case => [$value, $expected]) {
            if ($value === null) {
                unset_config('reconcilemaxwindows', 'mod_interactivevideo');
            } else {
                set_config('reconcilemaxwindows', $value, 'mod_interactivevideo');
            }
            $this->assertSame($expected, completion_reconciler::max_windows_setting(), $case);
        }
    }

    /**
     * The command line caps a run with --max-windows; the site setting, which is the scheduled run's, does not
     * reach it.
     *
     * @return void
     */
    public function test_the_command_line_flag_sets_the_cap(): void {
        $this->resetAfterTest();
        $instanceid = (int) $this->activity()->id;
        $this->drifted_learner($instanceid);
        set_config('reconcilemaxwindows', 1, 'mod_interactivevideo');

        $this->assertSame(0, completion_reconciler::options_from_cli([])['maxwindows'], 'the setting capped the command line');
        $this->assertSame(3, completion_reconciler::options_from_cli(['max-windows' => '3'])['maxwindows']);
        try {
            completion_reconciler::options_from_cli(['max-windows' => 'x']);
            $this->fail('accepted --max-windows=x');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('--max-windows takes a number of windows', $e->getMessage());
        }

        $capped = completion_reconciler::reconcile(
            completion_reconciler::options_from_cli(['full' => true, 'max-windows' => '1', 'dry-run' => true])
        );
        $this->assertTrue($capped['stopped']);
        $this->assertSame(1, $capped['windows']);

        $uncapped = completion_reconciler::reconcile(completion_reconciler::options_from_cli(['full' => true, 'dry-run' => true]));
        $this->assertFalse($uncapped['stopped'], 'the control: without the flag the command line reads every window');
    }

    /**
     * An erasure of the retry list never reaches the named rows, whatever instance id it is handed.
     *
     * @return void
     */
    public function test_forgetting_learners_keeps_the_named_rows(): void {
        $this->resetAfterTest();
        $store = reconciler_state::load();
        $store->set(reconciler_state::CURSOR, '{"pass":"repair"}');
        $store->set(reconciler_state::LAST_RUN, '1000');
        $store->save_retry_list(['5:6' => ['n' => 0, 'post' => false]]);

        reconciler_state::forget_learners([0, 5]);

        $this->assertSame('{"pass":"repair"}', reconciler_state::read(reconciler_state::CURSOR));
        $this->assertSame('1000', reconciler_state::read(reconciler_state::LAST_RUN));
        $this->assertSame([], reconciler_state::load()->retry_list(), 'the control: the retry entry went');
    }
}
