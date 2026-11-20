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

namespace mod_interactivevideo\local\video;

/**
 * Keeps every stored verdict computed under the rules in force (docs/video-upload-pipeline.md, 3.5).
 *
 * The report filters on interactivevideo_videoprobe.outcome in SQL, so the stored verdict is kept current rather
 * than evaluated on read: {@see rule_set::save()} queues the reevaluate_videos ad hoc task, which re-evaluates
 * every measured row whose rulesrevision is not the stored revision, from the stored measurement, without
 * running ffprobe. The revision is the cursor, so a run is resumable from wherever it stopped and idempotent:
 * a second run finds nothing. Rows are taken in chunks, each written with a compare-and-set on the revision
 * the row was read with, so a run that read older rules can never overwrite a newer verdict another node
 * wrote meanwhile; the newer row is no longer stale and is skipped.
 *
 * Everything a verdict depends on is in the revision: the rules, and the size cap, whose setting bumps the
 * revision when it changes ({@see self::max_bytes_changed()}), and whose value the daily probe cleanup compares with
 * the last one seen, for a cap changed where no callback runs ({@see self::check_max_bytes()}). Both are read from
 * the database (or config.php's forced settings), never from the config cache a long-running cron process may hold
 * stale. The probe cleanup task queues a run too when it
 * finds stale rows, so a run lost to a node failure is caught up within a day.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reevaluation {
    /** @var int Rows read and written per chunk. */
    const CHUNK = 500;

    /** @var int Seconds a task run goes on taking chunks before it queues the rest for another run. */
    const TIME_BUDGET = 120;

    /**
     * Queue the re-evaluation for a revision.
     *
     * The revision is in the custom data, so a save made while a run is going gets a task of its own instead of
     * being folded into the running one, whose identity core would otherwise match.
     *
     * @param int $revision The revision just saved.
     * @return void
     */
    public static function queue(int $revision): void {
        $task = new \mod_interactivevideo\task\reevaluate_videos();
        $task->set_custom_data(['revision' => $revision]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /** @var string The config name of the size cap the stored verdicts were last brought in step with. */
    const SEEN_MAX_BYTES = 'videomaxbytesseen';

    /**
     * The settings callback of videomaxbytes: a new size cap is a new revision of what a verdict depends on.
     *
     * @param string $name The setting's full name.
     * @return void
     */
    public static function max_bytes_changed(string $name): void {
        if (during_initial_install()) {
            return;
        }
        set_config(self::SEEN_MAX_BYTES, self::effective_max_bytes(), 'mod_interactivevideo');
        rule_set::load(true)->save();
    }

    /**
     * Bump the revision when the size cap in force is not the one last seen: a cap changed where no settings callback
     * runs (admin/cli/cfg.php, a forced setting in config.php). The first call only records the cap.
     *
     * @return bool Whether the revision was bumped.
     */
    public static function check_max_bytes(): bool {
        global $DB;
        $current = self::effective_max_bytes();
        $seen = $DB->get_field('config_plugins', 'value', ['plugin' => 'mod_interactivevideo', 'name' => self::SEEN_MAX_BYTES]);
        if ($seen !== false && (int) $seen === $current) {
            return false;
        }
        set_config(self::SEEN_MAX_BYTES, $current, 'mod_interactivevideo');
        if ($seen === false) {
            return false;
        }
        rule_set::load(true)->save();
        return true;
    }

    /**
     * The size cap in force: a forced setting from config.php, else the stored value read from the database for the
     * reason in the class docblock, else the default.
     *
     * @return int Bytes.
     */
    public static function effective_max_bytes(): int {
        global $CFG, $DB;
        $value = $CFG->forced_plugin_settings['mod_interactivevideo']['videomaxbytes'] ?? null;
        if ($value === null) {
            $value = $DB->get_field('config_plugins', 'value', ['plugin' => 'mod_interactivevideo', 'name' => 'videomaxbytes']);
        }
        return is_numeric($value) && (int) $value > 0 ? (int) $value : upload_settings::DEFAULT_MAX_BYTES;
    }

    /**
     * How many measured rows carry a verdict of another revision than the given one.
     *
     * @param int $revision The revision in force.
     * @return int
     */
    public static function stale_count(int $revision): int {
        global $DB;
        return $DB->count_records_select(
            probe_store::TABLE,
            'rulesrevision <> :revision AND ' . self::measured_sql(),
            ['revision' => $revision, 'error' => probe_store::OUTCOME_ERROR]
        );
    }

    /**
     * Re-evaluate stale rows, chunk by chunk, until none is left or the limits are reached.
     *
     * @param int $chunk Rows per chunk.
     * @param int $maxchunks Chunks to take at most; 0 for no limit but the time budget.
     * @param int $budget Seconds to go on taking chunks; 0 for no limit.
     * @return bool Whether stale rows may be left.
     */
    public static function run(int $chunk = self::CHUNK, int $maxchunks = 0, int $budget = self::TIME_BUDGET): bool {
        global $DB;
        $deadline = $budget > 0 ? time() + $budget : 0;
        $chunks = 0;
        while (true) {
            $rules = rule_set::load(true);
            $maxbytes = self::effective_max_bytes();
            $rows = $DB->get_records_select(
                probe_store::TABLE,
                'rulesrevision <> :revision AND ' . self::measured_sql(),
                ['revision' => $rules->revision, 'error' => probe_store::OUTCOME_ERROR],
                'id',
                'id, measurements, rulesrevision',
                0,
                $chunk
            );
            foreach ($rows as $row) {
                self::reevaluate_row($row, $rules, $maxbytes);
            }
            $chunks++;
            if (count($rows) < $chunk) {
                return false;
            }
            if (($maxchunks > 0 && $chunks >= $maxchunks) || ($deadline > 0 && time() >= $deadline)) {
                return true;
            }
        }
    }

    /**
     * Write one row's verdict under the given rules, unless another writer changed its revision since it was read.
     *
     * A row with nothing usable to judge ({@see probe_store::verdict_for()} answers null: no measurement, or a file
     * judged on its size alone that the cap now lets through) becomes an error row, so the measuring picks it up.
     *
     * @param \stdClass $row The row: id, measurements, rulesrevision.
     * @param rule_set $rules The rules in force.
     * @param int $maxbytes The size cap.
     * @return void
     */
    private static function reevaluate_row(\stdClass $row, rule_set $rules, int $maxbytes): void {
        global $DB;
        $values = json_decode((string) $row->measurements, true);
        $verdict = is_array($values) ? probe_store::verdict_for($values, $rules, $maxbytes) : null;
        if (!$verdict) {
            $DB->execute(
                'UPDATE {' . probe_store::TABLE . '} SET outcome = :error, timemodified = 0
                  WHERE id = :id AND rulesrevision = :old',
                ['error' => probe_store::OUTCOME_ERROR, 'id' => $row->id, 'old' => $row->rulesrevision]
            );
            return;
        }
        $DB->execute(
            'UPDATE {' . probe_store::TABLE . '}
                SET verdict = :verdict, outcome = :outcome, rulesrevision = :revision
              WHERE id = :id AND rulesrevision = :old',
            [
                'verdict' => json_encode($verdict->to_array()),
                'outcome' => $verdict->outcome,
                'revision' => $verdict->rulesrevision,
                'id' => $row->id,
                'old' => $row->rulesrevision,
            ]
        );
    }

    /**
     * The condition that keeps rows holding a measurement: not an error row, outcome present.
     *
     * @return string SQL with the :error placeholder.
     */
    private static function measured_sql(): string {
        return '(outcome IS NULL OR outcome <> :error)';
    }
}
