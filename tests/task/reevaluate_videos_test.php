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

namespace mod_interactivevideo\task;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_ffprobe.php');

use mod_interactivevideo\local\video\evaluator;
use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\reevaluation;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_settings;
use mod_interactivevideo\local\video\verdict;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The re-evaluation of the stored video measurements when the rules change (docs/video-upload-pipeline.md, 3.5).
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(reevaluate_videos::class)]
#[CoversClass(reevaluation::class)]
#[CoversClass(rule_set::class)]
#[CoversClass(cleanup_videoprobe::class)]
final class reevaluate_videos_test extends \advanced_testcase {
    /** @var int Bytes of a 10-minute video at 9800 kbps: over every default row's bitrate ceiling. */
    const HEAVY = 735000000;

    /**
     * Save the default rows with one rule's mode, every other rule off.
     *
     * @param string $rule The rule.
     * @param string $mode Its mode.
     * @return rule_set The saved rules.
     */
    private static function save_mode(string $rule, string $mode): rule_set {
        $values = rule_set::defaults()->to_array();
        $values['modes'][$rule] = $mode;
        return rule_set::from_array($values)->save();
    }

    /**
     * Record heavy measurements under the rules in force.
     *
     * @param int $count How many.
     * @return array The content hashes.
     */
    private static function heavy_rows(int $count): array {
        $hashes = [];
        for ($i = 0; $i < $count; $i++) {
            $hash = sha1('heavy ' . $i);
            $measurement = fake_ffprobe::measurement(['size' => self::HEAVY]);
            $verdict = evaluator::evaluate($measurement, rule_set::load(), upload_settings::max_bytes());
            probe_store::record($hash, $measurement, $verdict);
            $hashes[] = $hash;
        }
        return $hashes;
    }

    /**
     * The stored outcome and revision of each hash.
     *
     * @param array $hashes The hashes.
     * @return array Hash => [outcome, rulesrevision].
     */
    private static function stored(array $hashes): array {
        global $DB;
        $stored = [];
        foreach ($hashes as $hash) {
            $row = $DB->get_record(probe_store::TABLE, ['contenthash' => $hash], 'outcome, rulesrevision, verdict', MUST_EXIST);
            $stored[$hash] = [$row->outcome, (int) $row->rulesrevision, $row->verdict];
        }
        return $stored;
    }

    /**
     * Saving the rules queues the task for the saved revision, one task per revision.
     *
     * @return void
     */
    public function test_saving_the_rules_queues_the_task(): void {
        $this->resetAfterTest();
        $saved = self::save_mode('bitrate', rule_set::MODE_INFORMATIVE);
        $again = self::save_mode('bitrate', rule_set::MODE_REQUIRED);

        $revisions = array_map(
            fn($task) => (int) $task->get_custom_data()->revision,
            \core\task\manager::get_adhoc_tasks(reevaluate_videos::class)
        );
        sort($revisions);
        $this->assertSame([$saved->revision, $again->revision], $revisions);
    }

    /**
     * The re-evaluation goes chunk by chunk, resumes from the revision alone, and a second run changes nothing.
     *
     * @return void
     */
    public function test_chunked_resumable_and_idempotent(): void {
        global $DB;
        $this->resetAfterTest();
        self::save_mode('bitrate', rule_set::MODE_INFORMATIVE);
        $hashes = self::heavy_rows(3);
        probe_store::record_error(sha1('unreadable'));
        foreach (self::stored($hashes) as [$outcome]) {
            $this->assertSame(verdict::WARN, $outcome);
        }

        $rules = self::save_mode('bitrate', rule_set::MODE_REQUIRED);
        $this->assertSame(3, reevaluation::stale_count($rules->revision), 'the error row is not stale: it holds nothing');

        // One chunk of two: two rows move, one is left, and the run says so.
        $this->assertTrue(reevaluation::run(2, 1, 0));
        $this->assertSame(1, reevaluation::stale_count($rules->revision));
        $moved = array_filter(self::stored($hashes), fn(array $row): bool => $row[0] === verdict::BLOCK);
        $this->assertCount(2, $moved);

        // The next run picks up where the first stopped.
        $this->assertFalse(reevaluation::run(2, 1, 0));
        $this->assertSame(0, reevaluation::stale_count($rules->revision));
        $after = self::stored($hashes);
        foreach ($after as [$outcome, $revision, $json]) {
            $this->assertSame(verdict::BLOCK, $outcome);
            $this->assertSame($rules->revision, $revision);
            $this->assertSame(verdict::BLOCK, json_decode($json, true)['outcome']);
        }

        // Again: nothing to do, nothing written.
        $this->assertFalse(reevaluation::run());
        $this->assertSame($after, self::stored($hashes));
        $this->assertSame(
            probe_store::OUTCOME_ERROR,
            $DB->get_field(probe_store::TABLE, 'outcome', ['contenthash' => sha1('unreadable')])
        );
    }

    /**
     * The task runs the re-evaluation to the end; with rows left past its limits it queues the next run.
     *
     * @return void
     */
    public function test_the_task(): void {
        $this->resetAfterTest();
        self::save_mode('bitrate', rule_set::MODE_INFORMATIVE);
        $hashes = self::heavy_rows(2);
        $rules = self::save_mode('bitrate', rule_set::MODE_OFF);
        $this->assertSame(2, reevaluation::stale_count($rules->revision));

        (new reevaluate_videos())->execute();

        $this->assertSame(0, reevaluation::stale_count($rules->revision));
        foreach (self::stored($hashes) as [$outcome]) {
            $this->assertSame(verdict::PASS, $outcome);
        }
    }

    /**
     * A new size cap is a new revision: the task is queued, and the verdicts follow the cap.
     *
     * @return void
     */
    public function test_a_new_size_cap_is_a_new_revision(): void {
        $this->resetAfterTest();
        [$hash] = self::heavy_rows(1);
        $before = rule_set::load()->revision;

        set_config('videomaxbytes', self::HEAVY - 1, 'mod_interactivevideo');
        reevaluation::max_bytes_changed('mod_interactivevideo/videomaxbytes');

        $this->assertSame($before + 1, rule_set::load()->revision);
        $this->assertNotEmpty(\core\task\manager::get_adhoc_tasks(reevaluate_videos::class));
        reevaluation::run();
        $this->assertSame(verdict::REJECT, self::stored([$hash])[$hash][0]);
    }

    /**
     * A cap changed where no settings callback runs (admin/cli/cfg.php) is caught by the daily cleanup, once.
     *
     * @return void
     */
    public function test_a_cap_changed_without_the_callback_is_caught(): void {
        $this->resetAfterTest();
        [$hash] = self::heavy_rows(1);
        (new cleanup_videoprobe())->execute();
        $before = rule_set::load()->revision;
        $this->assertSame(verdict::PASS, self::stored([$hash])[$hash][0]);

        set_config('videomaxbytes', self::HEAVY - 1, 'mod_interactivevideo');
        (new cleanup_videoprobe())->execute();

        $this->assertSame($before + 1, rule_set::load()->revision);
        $this->assertNotEmpty(\core\task\manager::get_adhoc_tasks(reevaluate_videos::class));
        reevaluation::run();
        $this->assertSame(verdict::REJECT, self::stored([$hash])[$hash][0]);

        (new cleanup_videoprobe())->execute();
        $this->assertSame($before + 1, rule_set::load()->revision, 'the same cap is not a new revision again');
    }
}
