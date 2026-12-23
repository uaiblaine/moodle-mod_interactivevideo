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

use stdClass;
use completion_info;
use mod_interactivevideo\local\learner_results;
use mod_interactivevideo\local\outcome_mapping;
use mod_interactivevideo\local\reconciler_state;
use mod_interactivevideo\task\settle_merged_progress;

/**
 * Completion reconciler for interactivevideo module.
 *
 * Four passes, each a keyset walk of one table in windows ({@see self::reconcile()}), each with its own
 * evidence:
 * - dedupe walks the completion rows; two rows of one learner in one activity are the evidence, and
 *   the merge unions them, a tombstone deciding its interaction ({@see self::merge_pair()}).
 * - repair walks the log rows; it puts an interaction back into completeditems when the learner has a
 *   log row for it AND the row still carries a live detail that reads as a finished completion
 *   ({@see self::is_finished_completion()}). The detail is the evidence (a log row alone is unfinished
 *   state as often as an answer, and so is the detail a content type keeps while it tracks an
 *   interaction); the log row only decides which interactions are looked at, so a completion that
 *   writes none is out of its reach.
 * - state walks the completion rows; a completion instant in the row with core's activity completion
 *   absent or incomplete (and not overridden) is the evidence, and the work a save does after its
 *   commit (the grade, the outcomes, core's completion) is run again. It writes no row of its own.
 * - details walks the completion rows; it puts an interaction back when the row carries a live detail
 *   that reads as a completion and keeps no log row (hasDetails false: mark-as-done interactions and
 *   the like), whatever the log holds ({@see self::sweep_details()}). Off unless asked for, on the
 *   command line only: those rows are not all the race's, and the pass can undo a learner's un-mark or a
 *   teacher's clear that raced an old write of the details column.
 *
 * The known limit of both repairs: a completed local_ivanalytics interaction keeps a detail with no
 * completion time (its own save overwrites the player's), which reads as unfinished, so neither puts one
 * back when it lost its id. The class never grants what the rows do not show was earned.
 *
 * The scheduled run's state pass never walks history again: even on the weekly full sweep, which walks
 * every row for dedupe and repair, it reads only the rows completed since the previous full sweep began,
 * less WATERMARK_OVERLAP (all of them on the very first run). A learner complete in the row whose other
 * completion condition is unmet (watched to the end, a view, a content type's own rule) would otherwise
 * cost a grade write and a completion re-derivation every week. The limit: a completion that becomes owed
 * without a save, such as one an administrator's change of a completion setting leaves for core to
 * re-derive, is not revisited by the schedule. cli/reconcile_completion.php --full walks every row for it.
 *
 * Nothing here is node-local. The walks read the database; the cursor, the watermarks and the retry
 * list are rows of interactivevideo_reconcile ({@see reconciler_state}), read from the primary and
 * written without touching the config cache, which every node would otherwise reload after each window;
 * the learner's completion lock comes from the core lock factory. A cold node, or a cron container that
 * is new on every run, resumes from the stored cursor as the node that left it would, and the scheduled
 * task's own lock keeps two nodes from running it at once. The details pass
 * keeps nothing at all between runs: the scheduled run never starts it, so no node or cron container
 * ever resumes one.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class completion_reconciler {
    /** @var int Seconds the watermark is moved back by, for clock skew and transactions in flight when it was taken. */
    public const WATERMARK_OVERLAP = DAYSECS;

    /** @var int How old the last full sweep may get before the scheduled run makes a full one. */
    public const FULL_SWEEP_INTERVAL = WEEKSECS;

    /** @var int Rows of the swept table read per window. */
    public const WINDOW_SIZE = 1000;

    /** @var int Windows the scheduled run reads at most, whatever the clock says, unless reconcilemaxwindows says otherwise. */
    public const MAX_WINDOWS_PER_RUN = 500;

    /** @var int The smallest window cap the reconcilemaxwindows setting takes: the least that still makes progress. */
    public const MIN_WINDOWS_SETTING = 1;

    /**
     * @var int The largest window cap the reconcilemaxwindows setting takes. Reaching it inside TASK_TIME_LIMIT
     *      means reading over 11,000 rows a second, so a larger cap would never be the one that stops a run.
     */
    public const MAX_WINDOWS_SETTING = 10000;

    /** @var int Seconds the scheduled run works before it stops and leaves a cursor for the next. */
    public const TASK_TIME_LIMIT = 900;

    /** @var int Learners the retry list keeps at most; the most recently added survive. */
    public const RETRY_CAP = 500;

    /** @var int Scheduled runs a learner is retried in before the list lets go of them. */
    public const RETRY_ATTEMPTS = 5;

    /**
     * Reconcile interactivevideo_completion records against interactivevideo_log.
     *
     * The drift this repairs is one shape: the historic race in which a stale client snapshot
     * overwrote completeditems while completiondetails, which was merged per item, kept the entry.
     * A completion detail is therefore the evidence, and by default an id is only put back into
     * completeditems when the record already carries its live detail. The repair also needs a log row
     * for the interaction: it walks the log table and weighs only the ids a learner has logged, so an
     * interaction completed without one (marked done with no details) is out of its reach; the details
     * pass, which this does not run, reaches those ({@see self::sweep_details()}). It is idempotent.
     *
     * A log row on its own is not that evidence. interactivevideo_log is also where content types
     * keep per-user state: the H5P resume snapshot, the last PDF page, the analytics watch log are
     * all written while the interaction is unfinished, and nothing in the row distinguishes them
     * from an answer. Promoting them would grant the interaction's full configured XP for having
     * opened it, so only $promotefromlogs turns that on.
     *
     * A full run over every pair, with the state pass; {@see self::reconcile()} takes the incremental
     * and bounded forms.
     *
     * @param int $cmidfilter Limit to a single interactive video instance (0 = all).
     * @param bool $dryrun When true, compute changes without writing them.
     * @param callable|null $report Optional callback invoked as $report(string $message) per changed record.
     * @param bool $updatecompletionstate When true, the repair pass also refreshes core activity
     *             completion for the learners it writes. A merge of duplicate rows and the state pass
     *             always refresh it, as a learner's save would.
     * @param bool $backdatecompletion When true, backdate the activity completion timestamp the repair
     *             and state passes refresh to the row's recorded completion instant.
     * @param bool $promotefromlogs When true, also treat a log row with no completion detail as a
     *             completed interaction, inventing the detail and crediting the configured XP. Never one
     *             whose live detail says it is unfinished ({@see self::is_finished_completion()}).
     * @return array The summary {@see self::reconcile()} returns.
     */
    public static function run(
        $cmidfilter = 0,
        $dryrun = false,
        ?callable $report = null,
        $updatecompletionstate = false,
        $backdatecompletion = false,
        $promotefromlogs = false
    ) {
        return self::reconcile([
            'instanceids' => $cmidfilter > 0 ? [(int) $cmidfilter] : null,
            'dryrun' => (bool) $dryrun,
            'updatecompletionstate' => (bool) $updatecompletionstate,
            'backdatecompletion' => (bool) $backdatecompletion,
            'promotefromlogs' => (bool) $promotefromlogs,
            'state' => true,
        ], $report);
    }

    /**
     * The scheduled run: incremental from the watermark, bounded, resumable, retrying what failed.
     *
     * Each run first retries the learners earlier runs failed or skipped (the retry list),
     * then looks only at rows changed since the start of the last completed run, less
     * WATERMARK_OVERLAP; a full sweep is made instead when the last one is older than
     * FULL_SWEEP_INTERVAL. The cursor is stored after every window, so a run that dies resumes there;
     * a run stopped by the time limit or the window cap leaves it too. The watermark moves, to the
     * start time of the run that began the period, only when a period is finished. The three passes run
     * in order; a cursor a two-pass build stored (dedupe or repair) resumes there and goes on to the
     * state pass. The state pass's lower bound ({@see self::state_since()}) is fixed when the period
     * begins and stored with the cursor, so a period resumed over several runs walks it with one bound.
     *
     * @param callable|null $report Called as $report(string $message).
     * @param callable|null $clock Returns the current unix time; time() when null.
     * @param int $timelimit Seconds to work before stopping (0 = no limit).
     * @param int $maxwindows Windows to read before stopping (0 = no cap). The scheduled task passes
     *             {@see self::max_windows_setting()}; the default is that setting's default.
     * @param int $windowsize Rows per window.
     * @return array The summary {@see self::reconcile()} returns, plus full (bool), since (int),
     *      statesince (int, the state pass's lower bound) and retried (learners taken off the retry list).
     */
    public static function run_scheduled(
        ?callable $report = null,
        ?callable $clock = null,
        int $timelimit = self::TASK_TIME_LIMIT,
        int $maxwindows = self::MAX_WINDOWS_PER_RUN,
        int $windowsize = self::WINDOW_SIZE
    ) {
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $clock = $clock ?? 'time';
        $now = (int) $clock();
        $store = reconciler_state::load();
        $state = json_decode((string) $store->get(reconciler_state::CURSOR), true);
        if (is_array($state) && isset($state['start'], $state['since'], $state['pass'], $state['t'], $state['id'])) {
            $start = (int) $state['start'];
            $since = (int) $state['since'];
            $full = !empty($state['full']);
            // A cursor stored before the state pass had a bound carries none; the previous full sweep it is
            // computed from moves only when a period finishes, so computing it again gives the same bound.
            $statesince = isset($state['statesince']) ? (int) $state['statesince'] : self::state_since($full, $since);
            $resume = ['pass' => (string) $state['pass'], 't' => (int) $state['t'], 'id' => (int) $state['id']];
        } else {
            $start = $now;
            $lastrun = (int) $store->get(reconciler_state::LAST_RUN);
            $lastfull = (int) $store->get(reconciler_state::LAST_FULL);
            $full = $lastrun === 0 || $lastfull <= $now - self::FULL_SWEEP_INTERVAL;
            $since = $full ? 0 : self::watermark($lastrun);
            $statesince = self::state_since($full, $since);
            $resume = null;
        }

        // One deadline for the whole run: the retries come out of the same budget as the walk.
        $deadline = $timelimit > 0 ? $now + $timelimit : 0;
        $late = function () use ($clock, $deadline) {
            return $deadline > 0 && (int) $clock() >= $deadline;
        };
        $retried = 0;
        $retry = self::process_retries(self::read_retry_list($store), $report, $retried, $late);
        self::write_retry_list($store, $retry);

        // Backdating is left to an operator who has decided the history should move, and so is
        // promoting log rows without a detail.
        $period = ['start' => $start, 'since' => $since, 'full' => $full, 'statesince' => $statesince];
        $summary = self::reconcile([
            'since' => $since,
            'statesince' => $statesince,
            'until' => $start,
            'updatecompletionstate' => true,
            'state' => true,
            'deadline' => $deadline,
            'maxwindows' => $maxwindows,
            'windowsize' => $windowsize,
            'clock' => $clock,
            'resume' => $resume,
            // The failures of the windows done so far are kept with the position, or a killed run
            // would resume past learners nobody is left to retry.
            'checkpoint' => function (array $cursor, array $failed) use ($period, $store) {
                $store->set(reconciler_state::CURSOR, json_encode($period + $cursor));
                self::write_retry_list($store, self::merge_retry_lists(self::read_retry_list($store), $failed));
            },
        ], $report);

        self::write_retry_list($store, self::merge_retry_lists(self::read_retry_list($store), $summary['retry']));
        if ($summary['stopped']) {
            $store->set(reconciler_state::CURSOR, json_encode($period + $summary['cursor']));
        } else {
            $store->clear(reconciler_state::CURSOR);
            $store->set(reconciler_state::LAST_RUN, (string) $start);
            if ($full) {
                $store->set(reconciler_state::LAST_FULL, (string) $start);
            }
        }
        $summary['full'] = $full;
        $summary['since'] = $since;
        $summary['statesince'] = $statesince;
        $summary['retried'] = $retried;
        return $summary;
    }

    /**
     * The earliest completion a scheduled period's state pass reads.
     *
     * An incremental period reads what the other passes read. A full one does not walk history again:
     * only the rows completed since the previous full sweep began, less WATERMARK_OVERLAP, or every row
     * when no full sweep has finished yet. What came before was read by an earlier sweep, and a learner
     * still owed something there is one whose row cannot complete core (another condition unmet), whom
     * every weekly sweep would otherwise take again.
     *
     * @param bool $full Whether the period is a full sweep.
     * @param int $since The period's lower bound for the other passes.
     * @return int A unix time, or 0 for every row.
     */
    private static function state_since(bool $full, int $since): int {
        if (!$full) {
            return $since;
        }
        $lastfull = (int) reconciler_state::read(reconciler_state::LAST_FULL);
        return $lastfull > 0 ? max(0, $lastfull - self::WATERMARK_OVERLAP) : 0;
    }

    /**
     * The stored retry list.
     *
     * @param reconciler_state $store The run's state.
     * @return array "cmid:userid" => ['n' => attempts so far, 'post' => only the post-commit work is owed]
     */
    private static function read_retry_list(reconciler_state $store): array {
        return $store->retry_list();
    }

    /**
     * Store the retry list, keeping the RETRY_CAP most recently added learners.
     *
     * @param reconciler_state $store The run's state.
     * @param array $list As read_retry_list() returns it.
     * @return void
     */
    private static function write_retry_list(reconciler_state $store, array $list): void {
        $store->save_retry_list(array_slice($list, -self::RETRY_CAP, null, true));
    }

    /**
     * Add a run's failures to the stored list. A learner already on it keeps its attempt count, and
     * owes the whole repair again unless both say only the post-commit work is left.
     *
     * @param array $list The stored list.
     * @param array $failed "cmid:userid" => ['post' => bool], from a run's summary.
     * @return array The merged list.
     */
    private static function merge_retry_lists(array $list, array $failed): array {
        foreach ($failed as $key => $entry) {
            if (isset($list[$key])) {
                $list[$key]['post'] = $list[$key]['post'] && $entry['post'];
            } else {
                $list[$key] = ['n' => 0, 'post' => $entry['post']];
            }
        }
        return $list;
    }

    /**
     * Retry the learners on the list: the whole repair, or only the post-commit work it still owes.
     *
     * A learner is taken off on success, and dropped, with a [DROP] line, after RETRY_ATTEMPTS
     * failures; the weekly full sweep still reaches them.
     *
     * @param array $list As read_retry_list() returns it.
     * @param callable|null $report Called as $report(string $message).
     * @param int $retried Incremented for each learner taken off the list.
     * @param callable $late Says whether the run's deadline has passed; the rest then wait, untouched.
     * @return array What is left on the list.
     */
    private static function process_retries(array $list, ?callable $report, int &$retried, callable $late): array {
        $summary = self::empty_summary();
        foreach ($list as $key => $entry) {
            if ($late()) {
                break;
            }
            [$cmid, $userid] = array_map('intval', explode(':', (string) $key) + [1 => 0]);
            $done = false;
            try {
                if (!empty($entry['post'])) {
                    self::after_commit($cmid, $userid, true, false, $summary);
                    $done = true;
                } else {
                    $removed = self::merge_rows($cmid, $userid, false, $report);
                    $wrote = $removed === null ? null : self::reconcile_pair($cmid, $userid, false, $report, false, $summary);
                    if ($removed !== null && $wrote !== null) {
                        $list[$key]['post'] = true;
                        if ($removed > 0 || $wrote) {
                            self::after_commit($cmid, $userid, true, false, $summary);
                        }
                        $done = true;
                    }
                }
            } catch (\Throwable $e) {
                self::report_failure($report, $cmid, $userid, $e);
            }
            if ($done) {
                unset($list[$key]);
                $retried++;
                continue;
            }
            $list[$key]['n'] = (int) ($entry['n'] ?? 0) + 1;
            if ($list[$key]['n'] >= self::RETRY_ATTEMPTS) {
                unset($list[$key]);
                if ($report) {
                    $report(sprintf('[DROP] cmid=%d userid=%d  left to the weekly full sweep', $cmid, $userid));
                }
            }
        }
        return $list;
    }

    /**
     * The earliest activity an incremental run looks at: the last completed run, less the overlap.
     *
     * @return int A unix time, or 0 when no run has completed yet (everything).
     */
    public static function since_watermark(): int {
        return self::watermark((int) reconciler_state::read(reconciler_state::LAST_RUN));
    }

    /**
     * The earliest activity a period that follows a run completed at $lastrun looks at.
     *
     * @param int $lastrun The start of the last completed period, 0 when none has completed.
     * @return int A unix time, or 0 for everything.
     */
    private static function watermark(int $lastrun): int {
        return $lastrun > 0 ? max(0, $lastrun - self::WATERMARK_OVERLAP) : 0;
    }

    /**
     * The window cap of a scheduled run: the reconcilemaxwindows setting, within its bounds.
     *
     * The setting's page refuses a value outside MIN_WINDOWS_SETTING..MAX_WINDOWS_SETTING, but a value
     * forced in config.php or written by admin/cli/cfg.php never passes through it, so the bounds are
     * applied here too; anything that is not a whole number reads as the default, MAX_WINDOWS_PER_RUN.
     *
     * @return int The number of windows.
     */
    public static function max_windows_setting(): int {
        $value = get_config('mod_interactivevideo', 'reconcilemaxwindows');
        if (!is_numeric($value) || (string) (int) $value !== trim((string) $value)) {
            return self::MAX_WINDOWS_PER_RUN;
        }
        return min(self::MAX_WINDOWS_SETTING, max(self::MIN_WINDOWS_SETTING, (int) $value));
    }

    /**
     * Read an id option: absent, or a positive whole number.
     *
     * @param array $cli The options.
     * @param string $name The option name.
     * @return int The id, or 0 when the option was not given.
     * @throws \moodle_exception When it was given and is not a positive whole number.
     */
    private static function cli_id(array $cli, string $name): int {
        $value = $cli[$name] ?? 0;
        if ($value === 0 || $value === '' || $value === false || $value === null) {
            return 0;
        }
        // A non-numeric value cast to int is 0, which would mean every activity on the site.
        if (!preg_match('/^[1-9]\d*$/', (string) $value)) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', "--{$name} takes a positive id");
        }
        return (int) $value;
    }

    /**
     * Translate the command line options into reconcile() options.
     *
     * --cmid is the old name of --instanceid: both hold an interactive video instance id, which is
     * what completion.cmid and log.cmid store. Without --full or --since a run is incremental from
     * the scheduled run's watermark. The state pass runs unless --skip-state is given; the details pass
     * only with --repair-from-details. --max-windows caps the windows of the run (0 or absent: no cap);
     * the reconcilemaxwindows setting bounds the scheduled run only.
     *
     * @param array $cli Options as cli_get_params() returns them.
     * @return array Options for reconcile().
     * @throws \moodle_exception When an option is invalid or names nothing.
     */
    public static function options_from_cli(array $cli): array {
        global $DB;

        $instanceid = self::cli_id($cli, 'instanceid');
        $alias = self::cli_id($cli, 'cmid');
        if ($instanceid && $alias && $instanceid !== $alias) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', '--cmid is an alias of --instanceid; give one');
        }
        $instanceid = $instanceid ?: $alias;
        $courseid = self::cli_id($cli, 'courseid');
        if ($courseid && $instanceid) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'Give --courseid or --instanceid, not both');
        }

        $instanceids = null;
        if ($instanceid) {
            if (!$DB->record_exists('interactivevideo', ['id' => $instanceid])) {
                throw new \moodle_exception('invalidrecord', 'error', '', 'interactivevideo');
            }
            $instanceids = [$instanceid];
        } else if ($courseid) {
            if (!$DB->record_exists('course', ['id' => $courseid])) {
                throw new \moodle_exception('invalidcourseid', 'error');
            }
            $instanceids = array_map('intval', $DB->get_fieldset_select('interactivevideo', 'id', 'course = ?', [$courseid]));
        }

        $full = !empty($cli['full']);
        $sincearg = trim((string) ($cli['since'] ?? ''));
        if ($full && $sincearg !== '') {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'Give --full or --since, not both');
        }
        if ($full) {
            $since = 0;
        } else if ($sincearg !== '') {
            $since = self::parse_since($sincearg);
        } else {
            $since = self::since_watermark();
        }

        $timelimit = (string) ($cli['time-limit'] ?? '0');
        if (!preg_match('/^\d+$/', $timelimit)) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', '--time-limit takes a number of seconds');
        }
        // The setting is the scheduled run's: a stopped scheduled run resumes from its cursor, a command line
        // run cannot, so the command line is capped only when it asks to be.
        $maxwindows = (string) ($cli['max-windows'] ?? '0');
        if (!preg_match('/^\d+$/', $maxwindows)) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', '--max-windows takes a number of windows');
        }

        return [
            'instanceids' => $instanceids,
            'since' => $since,
            'timelimit' => (int) $timelimit,
            'maxwindows' => (int) $maxwindows,
            'dryrun' => !empty($cli['dry-run']),
            'updatecompletionstate' => !empty($cli['update-completion-state']),
            'backdatecompletion' => !empty($cli['backdate-completion']),
            'promotefromlogs' => !empty($cli['promote-from-logs']),
            'state' => empty($cli['skip-state']),
            'details' => !empty($cli['repair-from-details']),
        ];
    }

    /**
     * Read a --since value: a unix time, or a date as YYYY-MM-DD at midnight in the server's timezone.
     *
     * @param string $value The option value.
     * @return int A unix time.
     * @throws \moodle_exception When the value is neither.
     */
    public static function parse_since(string $value): int {
        if (preg_match('/^\d+$/', $value)) {
            return (int) $value;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, \core_date::get_server_timezone_object());
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', '--since takes a unix time or YYYY-MM-DD');
        }
        return $date->getTimestamp();
    }

    /**
     * A summary with every counter at zero.
     *
     * @return array
     */
    private static function empty_summary(): array {
        return [
            'scanned' => 0,
            'changed' => 0,
            'created' => 0,
            'addeditems' => 0,
            'deduped' => 0,
            'stalestate' => 0,
            'stateupdated' => 0,
            'fromdetails' => 0,
            'backdated' => 0,
            'failed' => 0,
            'skipped' => 0,
            'windows' => 0,
            'stopped' => false,
            'cursor' => null,
            'retry' => [],
        ];
    }

    /**
     * Merge duplicate completion rows, put back items whose evidence survived, then, with the state
     * option, finish the post-commit work of learners whose row is complete while core is not, and,
     * with the details option, put back items whose live detail survived with no log row.
     *
     * Options, all optional: instanceids (array of interactive video instance ids, null for every
     * one), since (only rows changed after this unix time: completion rows created, for the merge;
     * log rows modified, for the repair; completion rows completed, for the state pass; 0 for every
     * row), until (with since, the latest change looked at; the start of the run by default), dryrun,
     * updatecompletionstate, backdatecompletion and promotefromlogs (see run()), state (run the state
     * pass, {@see self::sweep_states()}; off unless asked, as run(), run_scheduled() and the command
     * line ask), statesince (the state pass's own lower bound, a unix time, 0 for every row; since when
     * null), details (run the details pass, {@see self::sweep_details()}, which walks every row by id
     * whatever since says; off unless asked, as only the command line's --repair-from-details asks),
     * timelimit (seconds, 0 for none), deadline (a unix time to stop at instead of a time
     * limit), maxwindows (0 for none), clock (callable returning the time, for tests), resume (a cursor
     * a stopped run returned), checkpoint (called after every window with the cursor and the
     * learners to retry so far) and windowsize.
     *
     * Each pass walks its own table in windows of WINDOW_SIZE rows: by primary key for a full run,
     * by (time column, id) for an incremental one, so a window costs the rows it returns rather than
     * the rows skipped to reach them. It probes from the window's rows outward: the learners in the
     * window, then all their completion rows or log rows. A learner whose rows show nothing to repair
     * costs no statement of their own; only those that need a write take the lock and are re-read
     * from the primary, and the grade, outcome and completion work follows after the lock is gone.
     * The state pass writes no row of its own, so it takes no lock: that work alone is re-run.
     * The windows and probes are not routed to the primary: a stale read postpones a repair, it
     * cannot cause a bad write, and a stale state probe at worst re-runs work that re-reads the
     * primary and is idempotent. The time limit is checked before every window and every learner that
     * needs a write, the window cap before every window.
     *
     * @param array $options See above.
     * @param callable|null $report Called as $report(string $message).
     * @return array Summary keys: scanned, changed, created, addeditems, deduped, stalestate (learners
     *      the state pass found complete in their row and not in core), stateupdated, fromdetails
     *      (learners the details pass put interactions back for, or would in a dry run), backdated,
     *      failed (learners whose repair threw; each is reported as [FAIL] and the run carries on),
     *      skipped (learners left for a later run), windows (windows read), stopped (the time limit
     *      or the window cap was reached), cursor (when stopped, the resume value: pass, t, id) and
     *      retry ("cmid:userid" => ['post' => bool] for the learners to retry).
     */
    public static function reconcile(array $options, ?callable $report = null): array {
        global $CFG;

        // The interactivevideo_util class lives in locallib.php and is not autoloaded.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $options += [
            'instanceids' => null,
            'since' => 0,
            'until' => 0,
            'dryrun' => false,
            'updatecompletionstate' => false,
            'backdatecompletion' => false,
            'promotefromlogs' => false,
            'state' => false,
            'statesince' => null,
            'details' => false,
            'timelimit' => 0,
            'deadline' => 0,
            'maxwindows' => 0,
            'clock' => null,
            'resume' => null,
            'checkpoint' => null,
            'windowsize' => self::WINDOW_SIZE,
        ];
        if ($options['updatecompletionstate']) {
            require_once($CFG->libdir . '/completionlib.php');
        }

        $summary = self::empty_summary();
        if (is_array($options['instanceids']) && empty($options['instanceids'])) {
            return $summary;
        }

        $clock = $options['clock'] ?? 'time';
        $deadline = (int) $options['deadline'];
        if (!$deadline && $options['timelimit'] > 0) {
            $deadline = (int) $clock() + (int) $options['timelimit'];
        }
        $since = (int) $options['since'];
        $sweep = (object) [
            'options' => $options,
            'report' => $report,
            'size' => max(1, (int) $options['windowsize']),
            'incremental' => $since > 0,
            'until' => $since > 0 ? ((int) $options['until'] ?: time()) : 0,
            // Called before every learner that needs a write: a window already read is finished
            // unless the time is up.
            'late' => function () use ($clock, $deadline) {
                return $deadline > 0 && (int) $clock() >= $deadline;
            },
        ];
        // Called before every window.
        $sweep->stop = function () use ($sweep, $options, &$summary) {
            if ($options['maxwindows'] > 0 && $summary['windows'] >= $options['maxwindows']) {
                return true;
            }
            return ($sweep->late)();
        };

        // The state pass has a lower bound of its own, which the scheduled run sets on its full sweeps.
        $statesince = $options['statesince'] === null ? $since : (int) $options['statesince'];
        $statesweep = clone $sweep;
        $statesweep->incremental = $statesince > 0;
        $statesweep->until = $statesince > 0 ? ((int) $options['until'] ?: time()) : 0;
        // The details pass always walks by id: nothing in a row tells when its detail lost its id.
        $detailsweep = clone $sweep;
        $detailsweep->incremental = false;
        $detailsweep->until = 0;

        $first = ['t' => $since, 'id' => 0];
        $resume = is_array($options['resume']) ? $options['resume'] : null;
        // A cursor names the pass it stopped in; the passes before it are finished. A cursor stored by
        // a two-pass build names dedupe or repair, and resumes there as it always did; one stored by a
        // three-pass build names state at the latest. The details pass comes last, so every older
        // cursor resumes as it did and goes on to it when it is asked for.
        $passes = ['dedupe', 'repair', 'state', 'details'];
        $at = $resume ? array_search($resume['pass'], $passes, true) : false;
        if ($at !== false) {
            $passes = array_slice($passes, $at);
        }
        if (!$options['state']) {
            $passes = array_diff($passes, ['state']);
        }
        if (!$options['details']) {
            $passes = array_diff($passes, ['details']);
        }
        foreach ($passes as $pass) {
            if ($pass === 'state') {
                $origin = ['t' => $statesince, 'id' => 0];
            } else if ($pass === 'details') {
                $origin = ['t' => 0, 'id' => 0];
            } else {
                $origin = $first;
            }
            $from = $resume && $resume['pass'] === $pass ? ['t' => (int) $resume['t'], 'id' => (int) $resume['id']] : $origin;
            if ($pass === 'dedupe') {
                $stoppedat = self::sweep_duplicates($sweep, $from, $summary);
            } else if ($pass === 'repair') {
                $stoppedat = self::sweep_logs($sweep, $from, $summary);
            } else if ($pass === 'state') {
                $stoppedat = self::sweep_states($statesweep, $from, $summary);
            } else {
                $stoppedat = self::sweep_details($detailsweep, $from, $summary);
            }
            if ($stoppedat !== null) {
                $summary['stopped'] = true;
                $summary['cursor'] = ['pass' => $pass] + $stoppedat;
                return $summary;
            }
        }
        return $summary;
    }

    /**
     * The short instance list a run is limited to, as a condition on the swept table.
     *
     * @param array $options The reconcile() options.
     * @param string $alias The table alias, with its dot, or ''.
     * @return array [SQL fragment starting with AND, or empty, named parameters]
     */
    private static function instance_filter(array $options, string $alias = ''): array {
        global $DB;
        if (!is_array($options['instanceids'])) {
            return ['', []];
        }
        // One activity or one course's activities: a short list.
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $options['instanceids']), SQL_PARAMS_NAMED, 'iv');
        return [" AND {$alias}cmid $insql", $params];
    }

    /**
     * Read the next window of a table: the rows after the cursor, in walk order.
     *
     * @param stdClass $sweep The run.
     * @param string $table interactivevideo_completion or interactivevideo_log.
     * @param string $timecolumn The column an incremental run walks.
     * @param array $after The cursor: ['t' => time, 'id' => id].
     * @return array Rows (id, cmid, userid, t), in walk order.
     */
    private static function read_window(stdClass $sweep, string $table, string $timecolumn, array $after): array {
        global $DB;
        [$filter, $params] = self::instance_filter($sweep->options);
        if (!$sweep->incremental) {
            $rows = $DB->get_records_sql(
                "SELECT id, cmid, userid, 0 AS t
                   FROM {{$table}}
                  WHERE id > :afterid $filter
               ORDER BY id",
                ['afterid' => $after['id']] + $params,
                0,
                $sweep->size
            );
        } else {
            $rows = $DB->get_records_sql(
                "SELECT id, cmid, userid, $timecolumn AS t
                   FROM {{$table}}
                  WHERE $timecolumn >= :aftertlow
                    AND ($timecolumn > :aftert OR ($timecolumn = :aftertsame AND id > :afterid))
                    AND $timecolumn <= :until $filter
               ORDER BY $timecolumn, id",
                [
                    'aftertlow' => $after['t'],
                    'aftert' => $after['t'],
                    'aftertsame' => $after['t'],
                    'afterid' => $after['id'],
                    'until' => $sweep->until,
                ] + $params,
                0,
                $sweep->size
            );
        }
        return array_values($rows);
    }

    /**
     * The rows of one window, as a condition, so a probe can start from them.
     *
     * @param stdClass $sweep The run.
     * @param string $timecolumn The column an incremental run walks.
     * @param array $from The cursor the window started after.
     * @param stdClass $last The window's last row.
     * @return array [SQL condition, named parameters]
     */
    private static function window_rows_sql(stdClass $sweep, string $timecolumn, array $from, stdClass $last): array {
        [$filter, $params] = self::instance_filter($sweep->options);
        if (!$sweep->incremental) {
            return ["id > :fromid AND id <= :toid $filter", ['fromid' => $from['id'], 'toid' => (int) $last->id] + $params];
        }
        return [
            "$timecolumn >= :fromtlow AND $timecolumn <= :totlow
             AND ($timecolumn > :fromt OR ($timecolumn = :fromtsame AND id > :fromid))
             AND ($timecolumn < :tot OR ($timecolumn = :totsame AND id <= :toid)) $filter",
            [
                'fromtlow' => $from['t'],
                'totlow' => (int) $last->t,
                'fromt' => $from['t'],
                'fromtsame' => $from['t'],
                'fromid' => $from['id'],
                'tot' => (int) $last->t,
                'totsame' => (int) $last->t,
                'toid' => (int) $last->id,
            ] + $params,
        ];
    }

    /**
     * Where a row of a window sits in the walk, as a cursor.
     *
     * @param stdClass $row A window row.
     * @return array ['t' => time, 'id' => id]
     */
    private static function position(stdClass $row): array {
        return ['t' => (int) $row->t, 'id' => (int) $row->id];
    }

    /**
     * The cursor to stop at before a learner: just before the learner's first row in the window.
     *
     * Everything before that row belongs to learners already handled, and handling one again is
     * harmless, so resuming there loses nothing.
     *
     * @param array $window The window's rows.
     * @param int $firstrow The index of the learner's first row.
     * @param array $from The cursor the window started after.
     * @return array The cursor.
     */
    private static function cursor_before(array $window, int $firstrow, array $from): array {
        return $firstrow > 0 ? self::position($window[$firstrow - 1]) : $from;
    }

    /**
     * The learners of a window in walk order, each with the index of their first row.
     *
     * @param array $window The window's rows.
     * @return array "cmid:userid" => [cmid, userid, first row index]
     */
    private static function window_learners(array $window): array {
        $learners = [];
        foreach ($window as $index => $row) {
            $key = $row->cmid . ':' . $row->userid;
            if (!isset($learners[$key])) {
                $learners[$key] = [(int) $row->cmid, (int) $row->userid, $index];
            }
        }
        return $learners;
    }

    /**
     * Merge the duplicate completion rows of the learners in each window of the completion table.
     *
     * @param stdClass $sweep The run.
     * @param array $cursor Where to start: ['t' => time, 'id' => id].
     * @param array $summary The run's summary, updated in place.
     * @return array|null The cursor to resume after when the run stopped, null when the pass finished.
     */
    private static function sweep_duplicates(stdClass $sweep, array $cursor, array &$summary): ?array {
        global $DB;
        $handled = [];
        while (true) {
            if (($sweep->stop)()) {
                return $cursor;
            }
            $window = self::read_window($sweep, 'interactivevideo_completion', 'timecreated', $cursor);
            if (!$window) {
                return null;
            }
            $summary['windows']++;
            $last = end($window);

            // From the window's learners outward: every completion row each of them has.
            [$rowsql, $params] = self::window_rows_sql($sweep, 'timecreated', $cursor, $last);
            $dupes = [];
            $rows = $DB->get_recordset_sql(
                "SELECT c.cmid, c.userid
                   FROM (SELECT DISTINCT cmid, userid
                           FROM {interactivevideo_completion}
                          WHERE $rowsql) w
                   JOIN {interactivevideo_completion} c ON c.cmid = w.cmid AND c.userid = w.userid
               GROUP BY c.cmid, c.userid
                 HAVING COUNT(1) > 1",
                $params
            );
            foreach ($rows as $row) {
                $dupes[$row->cmid . ':' . $row->userid] = true;
            }
            $rows->close();

            foreach (self::window_learners($window) as $key => [$cmid, $userid, $firstrow]) {
                if (!isset($dupes[$key]) || isset($handled[$key])) {
                    continue;
                }
                if (($sweep->late)()) {
                    return self::cursor_before($window, $firstrow, $cursor);
                }
                $handled[$key] = true;
                // One learner's bad row must not leave every later learner unrepaired.
                try {
                    $removed = self::merge_rows($cmid, $userid, (bool) $sweep->options['dryrun'], $sweep->report);
                } catch (\Throwable $e) {
                    self::note_failure($summary, $sweep->report, $cmid, $userid, $e, false);
                    continue;
                }
                if ($removed === null) {
                    $summary['skipped']++;
                    $summary['retry'][$key] = ['post' => false];
                    continue;
                }
                $summary['deduped'] += $removed;
                if ($removed > 0 && !$sweep->options['dryrun']) {
                    try {
                        self::after_commit($cmid, $userid, true, false, $summary);
                    } catch (\Throwable $e) {
                        // The merge is committed; only the grade, outcome and completion work is owed.
                        self::note_failure($summary, $sweep->report, $cmid, $userid, $e, true);
                    }
                }
            }

            $cursor = self::position($last);
            if ($sweep->options['checkpoint']) {
                ($sweep->options['checkpoint'])(['pass' => 'dedupe'] + $cursor, $summary['retry']);
            }
            if (count($window) < $sweep->size) {
                return null;
            }
        }
    }

    /**
     * Put back the completed items of the learners in each window of the log table who need it.
     *
     * @param stdClass $sweep The run.
     * @param array $cursor Where to start: ['t' => time, 'id' => id].
     * @param array $summary The run's summary, updated in place.
     * @return array|null The cursor to resume after when the run stopped, null when the pass finished.
     */
    private static function sweep_logs(stdClass $sweep, array $cursor, array &$summary): ?array {
        global $DB;
        $options = $sweep->options;
        $handled = [];
        $itemscache = [];
        while (true) {
            if (($sweep->stop)()) {
                return $cursor;
            }
            $window = self::read_window($sweep, 'interactivevideo_log', 'timemodified', $cursor);
            if (!$window) {
                return null;
            }
            $summary['windows']++;
            $last = end($window);

            $learners = array_diff_key(self::window_learners($window), $handled);
            if ($learners) {
                // From the window's learners outward: what each has logged, and their completion rows.
                [$rowsql, $params] = self::window_rows_sql($sweep, 'timemodified', $cursor, $last);
                $windowpairs = "SELECT DISTINCT cmid, userid FROM {interactivevideo_log} WHERE $rowsql";
                $logged = [];
                $rows = $DB->get_recordset_sql(
                    "SELECT DISTINCT l.cmid, l.userid, l.annotationid
                       FROM ($windowpairs) w
                       JOIN {interactivevideo_log} l ON l.cmid = w.cmid AND l.userid = w.userid",
                    $params
                );
                foreach ($rows as $row) {
                    $logged[$row->cmid . ':' . $row->userid][] = (string) $row->annotationid;
                }
                $rows->close();
                $completions = [];
                $rows = $DB->get_recordset_sql(
                    "SELECT c.id, c.cmid, c.userid, c.completeditems, c.completiondetails
                       FROM ($windowpairs) w
                       JOIN {interactivevideo_completion} c ON c.cmid = w.cmid AND c.userid = w.userid",
                    $params
                );
                foreach ($rows as $row) {
                    $completions[$row->cmid . ':' . $row->userid][] = $row;
                }
                $rows->close();

                foreach ($learners as $key => [$cmid, $userid, $firstrow]) {
                    $handled[$key] = true;
                    $summary['scanned']++;
                    $records = $completions[$key] ?? [];
                    if (count($records) > 1) {
                        // A merge that failed or was skipped above; this pass reads one row per learner.
                        $summary['skipped']++;
                        $summary['retry'][$key] = ['post' => false];
                        if ($sweep->report) {
                            ($sweep->report)(sprintf(
                                '[SKIP] cmid=%d userid=%d  duplicate completion rows left unmerged',
                                $cmid,
                                $userid
                            ));
                        }
                        continue;
                    }
                    if (!array_key_exists($cmid, $itemscache)) {
                        $itemscache[$cmid] = \interactivevideo_util::get_completion_items($cmid);
                    }
                    $evidence = self::progress_evidence(
                        $records ? reset($records) : null,
                        $logged[$key] ?? [],
                        $itemscache[$cmid],
                        (bool) $options['promotefromlogs']
                    );
                    if (!$evidence['missing']) {
                        continue;
                    }
                    if (($sweep->late)()) {
                        unset($handled[$key]);
                        $summary['scanned']--;
                        return self::cursor_before($window, $firstrow, $cursor);
                    }
                    try {
                        $wrote = self::reconcile_pair(
                            $cmid,
                            $userid,
                            (bool) $options['dryrun'],
                            $sweep->report,
                            (bool) $options['promotefromlogs'],
                            $summary
                        );
                    } catch (\Throwable $e) {
                        self::note_failure($summary, $sweep->report, $cmid, $userid, $e, false);
                        continue;
                    }
                    if ($wrote === null) {
                        $summary['skipped']++;
                        $summary['retry'][$key] = ['post' => false];
                        continue;
                    }
                    if ($wrote) {
                        try {
                            self::after_commit(
                                $cmid,
                                $userid,
                                (bool) $options['updatecompletionstate'],
                                (bool) $options['backdatecompletion'],
                                $summary
                            );
                        } catch (\Throwable $e) {
                            self::note_failure($summary, $sweep->report, $cmid, $userid, $e, true);
                        }
                    }
                }
            }

            $cursor = self::position($last);
            if ($options['checkpoint']) {
                ($options['checkpoint'])(['pass' => 'repair'] + $cursor, $summary['retry']);
            }
            if (count($window) < $sweep->size) {
                return null;
            }
        }
    }

    /**
     * Finish the post-commit work of the learners in each window of the completion table whose row
     * is complete while core's activity completion is not.
     *
     * A save commits the row, releases the lock and only then writes the grade, rates the outcomes
     * and asks core to re-derive the activity's completion. A request that dies in between (a
     * timeout, a restart, an exception in a gradebook or completion observer) leaves the row complete
     * and core behind it, and a learner who has finished never saves again. This pass re-runs that
     * work, after_commit(), for them. It writes no row of its own and so takes no lock.
     *
     * Decided in one statement per window: the window's rows with a completion instant, in an
     * activity that tracks completion automatically, in a course with completion on, of a learner
     * who is not deleted, where course_modules_completion has no row or an incomplete one that no
     * teacher overrode. An override is excluded whatever it says: core keeps an override to
     * complete, and one to incomplete is a teacher's decision this pass has no evidence against.
     * Left out, with the reason:
     * - A stale grade on its own. The grade is the stored XP over the configured XP of the
     *   reachable interactions, and reachability (the trim window, the enabled content types)
     *   is decided in PHP, not in SQL; after_commit() rewrites the grade for every learner found.
     * - A row incomplete while core says complete. Another condition (a grade, a view, a content
     *   type's own rule) or a teacher can make that legitimate, and nothing in the rows tells it
     *   apart from a clear whose post-commit work died.
     * - A row complete while another of the activity's conditions is unmet (watched to the end, a
     *   view, a content type's own rule) is not told apart: those conditions live in the display
     *   options and in the content types' code. Such a learner is found again, with a [STATE] line,
     *   on every full sweep, and costs one run of the post-commit work, which leaves the grade and
     *   the state as they were.
     *
     * An incremental walk goes by (timecompleted, id), over the timecompletedid index, from the
     * statesince option: a save that reaches completion stamps the instant in the same commit, so a
     * crash after it is inside the period. A walk with no lower bound goes by id. The scheduled run
     * bounds the walk on its weekly full sweeps too ({@see self::state_since()}). Nothing node-local is
     * read: what a cold node or a fresh cron container sees is what any node sees, the rows and the
     * cursor in interactivevideo_reconcile.
     *
     * @param stdClass $sweep The run.
     * @param array $cursor Where to start: ['t' => time, 'id' => id].
     * @param array $summary The run's summary, updated in place.
     * @return array|null The cursor to resume after when the run stopped, null when the pass finished.
     */
    private static function sweep_states(stdClass $sweep, array $cursor, array &$summary): ?array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        // With completion off for the site core re-derives nothing, so there is nothing to finish.
        if (!completion_info::is_enabled_for_site()) {
            return null;
        }
        $options = $sweep->options;
        $handled = [];
        while (true) {
            if (($sweep->stop)()) {
                return $cursor;
            }
            $window = self::read_window($sweep, 'interactivevideo_completion', 'timecompleted', $cursor);
            if (!$window) {
                return null;
            }
            $summary['windows']++;
            $last = end($window);

            [$rowsql, $params] = self::window_rows_sql($sweep, 'timecompleted', $cursor, $last);
            $stale = [];
            $rows = $DB->get_recordset_sql(
                "SELECT c.id, c.cmid, c.userid, c.timecompleted, cmc.completionstate
                   FROM (SELECT id
                           FROM {interactivevideo_completion}
                          WHERE $rowsql) w
                   JOIN {interactivevideo_completion} c ON c.id = w.id
                   JOIN {user} u ON u.id = c.userid AND u.deleted = 0
                   JOIN {course_modules} cm ON cm.instance = c.cmid
                   JOIN {modules} m ON m.id = cm.module AND m.name = :modname AND m.visible = 1
                   JOIN {course} co ON co.id = cm.course AND co.enablecompletion = 1
              LEFT JOIN {course_modules_completion} cmc ON cmc.coursemoduleid = cm.id AND cmc.userid = c.userid
                  WHERE c.timecompleted > 0
                    AND cm.completion = :automatic
                    AND cm.deletioninprogress = 0
                    AND (cmc.id IS NULL OR (cmc.completionstate = :incomplete AND cmc.overrideby IS NULL))",
                $params + [
                    'modname' => 'interactivevideo',
                    'automatic' => COMPLETION_TRACKING_AUTOMATIC,
                    'incomplete' => COMPLETION_INCOMPLETE,
                ]
            );
            foreach ($rows as $row) {
                $stale[$row->cmid . ':' . $row->userid] = $row;
            }
            $rows->close();

            foreach (self::window_learners($window) as $key => [$cmid, $userid, $firstrow]) {
                if (!isset($stale[$key]) || isset($handled[$key])) {
                    continue;
                }
                if (($sweep->late)()) {
                    return self::cursor_before($window, $firstrow, $cursor);
                }
                $handled[$key] = true;
                $summary['stalestate']++;
                if ($sweep->report) {
                    ($sweep->report)(sprintf(
                        '[STATE] cmid=%d userid=%d  complete since %d, core %s: grade and completion re-derived',
                        $cmid,
                        $userid,
                        $stale[$key]->timecompleted,
                        $stale[$key]->completionstate === null ? 'has no state' : 'says incomplete'
                    ));
                }
                if ($options['dryrun']) {
                    continue;
                }
                try {
                    self::after_commit($cmid, $userid, true, (bool) $options['backdatecompletion'], $summary);
                } catch (\Throwable $e) {
                    // The row is right; only the work that follows it is owed.
                    self::note_failure($summary, $sweep->report, $cmid, $userid, $e, true);
                }
            }

            $cursor = self::position($last);
            if ($options['checkpoint']) {
                ($options['checkpoint'])(['pass' => 'state'] + $cursor, $summary['retry']);
            }
            if (count($window) < $sweep->size) {
                return null;
            }
        }
    }

    /**
     * Put back the completed items of the learners in each window of the completion table whose row
     * carries a live completion detail for an interaction that keeps no log row, and lacks its id.
     *
     * The repair pass starts from the log and so never sees an interaction completed without a log row:
     * a mark-as-done interaction, or any whose detail has hasDetails false (commit_item_completion()
     * writes a log row only for a detail that has details). This pass starts from the completion rows
     * and weighs, per row, every detail that {@see self::progress_evidence()} reads as a completion with
     * no log row. It decides in PHP from the rows one statement per window reads; a learner with nothing
     * missing costs no lock and no statement of their own, and one with something missing is re-read on
     * the primary under their lock and written as the repair pass writes ({@see self::reconcile_pair()}).
     *
     * What it can undo, and why it runs only when an operator asks. No writer ever meant to leave the live
     * detail of a completion without its id (details of unfinished interactions are another matter,
     * {@see self::is_finished_completion()}): an un-mark has always dropped the detail with the id, and
     * a clear has written a tombstone ({id, deleted: true}) since it first existed. But every writer of
     * completiondetails was once a read-modify-write of the whole column without the completion lock:
     * save_progress until the lock arrived, and the content types local_ivanalytics, local_ivvideotrack and
     * local_ivreaction, which rewrite the column themselves, for longer. Such a writer that read the column
     * before an un-mark or a clear and wrote it after put the old live detail back, over the tombstone too,
     * while completeditems kept the id out. That row is the race's row to the letter, and for an
     * interaction that keeps no log row nothing else in the database tells them apart. So this pass can
     * put back an interaction a learner un-marked or a teacher cleared, when that act raced such a write.
     * The repair pass meets it less often, not never: a clear, and an un-mark of an interaction with
     * details, also delete its log rows, so it takes such a row only after a later log row (a resume state)
     * for the same interaction.
     *
     * The window is by id, whatever the run's since: the rows carry no time at which a detail lost its id,
     * and the race left them in every period before the lock. Nothing node-local is read or kept: the
     * rows, the learner's lock from the core factory, and a per-run map of each activity's gradable
     * interactions rebuilt from the database by whichever node runs it. The scheduled run never runs this
     * pass, so a cold node or a fresh cron container never meets one half done.
     *
     * @param stdClass $sweep The run.
     * @param array $cursor Where to start: ['t' => 0, 'id' => id].
     * @param array $summary The run's summary, updated in place.
     * @return array|null The cursor to resume after when the run stopped, null when the pass finished.
     */
    private static function sweep_details(stdClass $sweep, array $cursor, array &$summary): ?array {
        global $DB;
        $options = $sweep->options;
        $handled = [];
        $itemscache = [];
        while (true) {
            if (($sweep->stop)()) {
                return $cursor;
            }
            $window = self::read_window($sweep, 'interactivevideo_completion', 'id', $cursor);
            if (!$window) {
                return null;
            }
            $summary['windows']++;
            $last = end($window);

            $learners = array_diff_key(self::window_learners($window), $handled);
            if ($learners) {
                // From the window's learners outward: every completion row each has, so two rows are seen.
                [$rowsql, $params] = self::window_rows_sql($sweep, 'id', $cursor, $last);
                $completions = [];
                $rows = $DB->get_recordset_sql(
                    "SELECT c.id, c.cmid, c.userid, c.completeditems, c.completiondetails
                       FROM (SELECT DISTINCT cmid, userid
                               FROM {interactivevideo_completion}
                              WHERE $rowsql) w
                       JOIN {interactivevideo_completion} c ON c.cmid = w.cmid AND c.userid = w.userid",
                    $params
                );
                foreach ($rows as $row) {
                    $completions[$row->cmid . ':' . $row->userid][] = $row;
                }
                $rows->close();

                foreach ($learners as $key => [$cmid, $userid, $firstrow]) {
                    $handled[$key] = true;
                    $summary['scanned']++;
                    $records = $completions[$key] ?? [];
                    if (count($records) > 1) {
                        // A merge that failed or was skipped; this pass reads one row per learner.
                        $summary['skipped']++;
                        $summary['retry'][$key] = ['post' => false];
                        if ($sweep->report) {
                            ($sweep->report)(sprintf(
                                '[SKIP] cmid=%d userid=%d  duplicate completion rows left unmerged',
                                $cmid,
                                $userid
                            ));
                        }
                        continue;
                    }
                    if (!array_key_exists($cmid, $itemscache)) {
                        $itemscache[$cmid] = \interactivevideo_util::get_completion_inputs($cmid)['items'];
                    }
                    $evidence = self::progress_evidence($records ? reset($records) : null, [], $itemscache[$cmid], false, true);
                    if (!$evidence['missing']) {
                        continue;
                    }
                    if (($sweep->late)()) {
                        unset($handled[$key]);
                        $summary['scanned']--;
                        return self::cursor_before($window, $firstrow, $cursor);
                    }
                    try {
                        $wrote = self::reconcile_pair(
                            $cmid,
                            $userid,
                            (bool) $options['dryrun'],
                            $sweep->report,
                            false,
                            $summary,
                            true
                        );
                    } catch (\Throwable $e) {
                        self::note_failure($summary, $sweep->report, $cmid, $userid, $e, false);
                        continue;
                    }
                    if ($wrote === null) {
                        $summary['skipped']++;
                        $summary['retry'][$key] = ['post' => false];
                        continue;
                    }
                    if ($wrote) {
                        try {
                            self::after_commit(
                                $cmid,
                                $userid,
                                (bool) $options['updatecompletionstate'],
                                (bool) $options['backdatecompletion'],
                                $summary
                            );
                        } catch (\Throwable $e) {
                            self::note_failure($summary, $sweep->report, $cmid, $userid, $e, true);
                        }
                    }
                }
            }

            $cursor = self::position($last);
            if ($options['checkpoint']) {
                ($options['checkpoint'])(['pass' => 'details'] + $cursor, $summary['retry']);
            }
            if (count($window) < $sweep->size) {
                return null;
            }
        }
    }

    /**
     * Count, report and queue for retry a learner whose repair threw.
     *
     * @param array $summary The run's summary, updated in place.
     * @param callable|null $report Called as $report(string $message).
     * @param int $cmid The interactive video instance id.
     * @param int $userid The learner.
     * @param \Throwable $e What was thrown.
     * @param bool $post Whether the rows were already written and only the post-commit work failed.
     * @return void
     */
    private static function note_failure(array &$summary, ?callable $report, int $cmid, int $userid, \Throwable $e, bool $post) {
        $summary['failed']++;
        $summary['retry'][$cmid . ':' . $userid] = ['post' => $post];
        self::report_failure($report, $cmid, $userid, $e);
    }

    /**
     * What follows a committed repair, outside the learner's lock, as save_progress() does it.
     *
     * The grade from the stored XP, the outcomes, and when asked core's activity completion (which
     * re-evaluates the content types' own rules and raises events) and its backdating. Everything
     * is derived from the committed row, re-read here, so running it again is harmless; that is
     * what lets a learner whose post-commit work failed be retried with this alone.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @param int $userid The learner.
     * @param bool $updatestate Re-derive core activity completion.
     * @param bool $backdate Backdate it to the recorded completion instant.
     * @param array $summary The run's summary, updated in place.
     * @return void
     */
    private static function after_commit(int $interactivevideo, int $userid, bool $updatestate, bool $backdate, array &$summary) {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');

        $cm = get_coursemodule_from_instance('interactivevideo', $interactivevideo, 0, false, IGNORE_MISSING);
        if (!$cm || !learner_results::progress($interactivevideo, $userid)) {
            return;
        }
        $updatestate = $updatestate && (int) $cm->completion === COMPLETION_TRACKING_AUTOMATIC;
        // A repair can earn an outcome the learner's own saves had not.
        $record = learner_results::derive(
            $cm,
            $userid,
            \interactivevideo_util::get_completion_inputs($interactivevideo),
            $updatestate ? COMPLETION_UNKNOWN : null
        )->progress;
        if (!$updatestate || !$record) {
            return;
        }
        $summary['stateupdated']++;

        if (!$backdate) {
            return;
        }
        $tcomplete = (int) $record->timecompleted;
        if ($tcomplete <= 0) {
            foreach (outcome_mapping::decode_progress($record)[0] as $decoded) {
                if (isset($decoded->timecompleted) && $decoded->timecompleted > 0) {
                    $tcomplete = max($tcomplete, (int) floor($decoded->timecompleted / 1000));
                }
            }
        }
        // This answer gates the timemodified write below, so it is routed too.
        $cmc = \interactivevideo_util::read_from_primary(
            function () use ($DB, $cm, $userid) {
                return $DB->get_record('course_modules_completion', ['coursemoduleid' => $cm->id, 'userid' => $userid]);
            },
            'course_modules_completion'
        );
        if ($cmc && $cmc->completionstate >= COMPLETION_COMPLETE && $tcomplete > 0 && $tcomplete < $cmc->timemodified) {
            $DB->set_field('course_modules_completion', 'timemodified', $tcomplete, ['id' => $cmc->id]);
            $summary['backdated']++;
        }
    }

    /**
     * What a completion record and a learner's logged interactions say should be completed.
     *
     * Shared by the window probes in sweep_logs() and sweep_details() and the locked repair in
     * reconcile_pair(), so a probe and the write it leads to cannot disagree about whether a pair needs
     * one. The candidates are the logged interactions, or with $fromdetails the interactions whose
     * detail reads as a finished completion ({@see self::is_finished_completion()}) without hasDetails,
     * whatever the log holds; a completion with hasDetails wrote a log row, which the log mode weighs, and
     * one whose log row is gone was most likely un-marked or cleared, which deletes it. Either way a
     * candidate counts only when it is one of the activity's reachable gradable interactions, and a logged
     * one only when its detail reads as a finished completion by the same rule. $promotefromlogs also
     * takes a logged interaction with no live detail at all, never one whose live detail is unfinished.
     *
     * @param stdClass|null $record The completion row, or null when the learner has none.
     * @param array $loggedids Interaction ids the learner has a log row for; unread with $fromdetails.
     * @param array $completionitems Map of item id => xp, as get_completion_items() returns it.
     * @param bool $promotefromlogs Whether a log row without a completion detail counts.
     * @param bool $fromdetails Take the candidates from the record's details instead of the log.
     * @return array ['completed' => ids, 'details' => detail strings, 'detailids' => id => true,
     *      'qualifying' => candidate ids that count as completed, 'missing' => those not in completed,
     *      'recorded' => id => the decoded detail that made it a candidate with $fromdetails]
     */
    private static function progress_evidence(
        ?stdClass $record,
        array $loggedids,
        array $completionitems,
        bool $promotefromlogs,
        bool $fromdetails = false
    ) {
        $completeditems = $record ? json_decode((string) $record->completeditems) : [];
        $completedset = is_array($completeditems) ? array_map('strval', $completeditems) : [];
        $details = $record ? json_decode((string) $record->completiondetails) : [];
        $details = is_array($details) ? $details : [];

        $detailids = [];
        $liveddetailids = [];
        $finished = [];
        $recorded = [];
        foreach ($details as $entry) {
            $decoded = json_decode($entry);
            if (isset($decoded->id)) {
                $id = (string) $decoded->id;
                $detailids[$id] = true;
                /* When a teacher clears one interaction, delete_completion_data() replaces its
                   detail with {id, deleted: true} and takes the id out of completeditems. That
                   tombstone is not evidence: otherwise the resume-state log row written when the
                   learner reopens the interaction would put the id back and undo the deletion. */
                if (empty($decoded->deleted)) {
                    $liveddetailids[$id] = true;
                }
                if (!self::is_finished_completion($decoded)) {
                    continue;
                }
                $finished[$id] = true;
                // A completion that wrote a log row is the log mode's to weigh.
                if ($fromdetails && empty($decoded->hasDetails)) {
                    $recorded[$id] = $decoded;
                }
            }
        }
        // A live detail that is not a finished completion: a content type still tracking the interaction.
        $unfinished = array_diff_key($liveddetailids, $finished);

        $qualifying = [];
        $missing = [];
        foreach ($fromdetails ? array_keys($recorded) : $loggedids as $logid) {
            $logid = (string) $logid;
            /* Content types also store per-user state in interactivevideo_log for interactions
               that grade nothing (local_ivreaction keeps one row per comment, with hascompletion
               0). Only the activity's own gradable interactions can be completed, so a row for
               anything else is never evidence; nor is a detail of an interaction that is gone, no
               longer gradable, or out of reach (trimmed, skipped, of a disabled content type). */
            if (!isset($completionitems[$logid])) {
                continue;
            }
            /* A live detail of an interaction a content type is still tracking (the analytics watch
               percentage, a video track in progress) says the interaction is unfinished, so not even
               $promotefromlogs takes it. */
            if (isset($unfinished[$logid])) {
                continue;
            }
            /* A finished completion detail is the evidence. Without one, this row may just as
               easily be the H5P resume state or the last PDF page, written while the
               interaction was unfinished and carrying no sign of which it is. */
            if (!$promotefromlogs && !isset($finished[$logid])) {
                continue;
            }
            $qualifying[] = $logid;
            if (!in_array($logid, $completedset, true)) {
                $missing[] = $logid;
            }
        }

        return [
            'completed' => $completedset,
            'details' => $details,
            'detailids' => $detailids,
            'qualifying' => $qualifying,
            'missing' => $missing,
            'recorded' => $recorded,
        ];
    }

    /**
     * Whether a decoded detail reads as a finished completion: the one rule both repair modes take evidence by.
     *
     * Not every live detail is a completion. local_ivanalytics stores the watch percentage of an
     * analytics interaction as its detail ({id, percentage, xp, hasDetails: false, reportView}, no
     * timecompleted) from the first seconds watched, and keeps it beside a log row of its own;
     * local_ivvideotrack stores its tracks' progress as {completed: false, ...} and, through the
     * player's own save, as a detail whose reportView is JSON with completed false. Both sit live beside
     * an id that is not in completeditems: the analytics entry under any server, the video track's under
     * one that wrote completeditems from the browser's snapshot (upstream's, and this fork's before the
     * completion lock). So a detail counts only when it is live, carries the completion instant every
     * completing writer stamps (the player's mark-done since details exist, record_graded_completion()'s
     * content types, the reconciler's own), and says nowhere that it is unfinished.
     *
     * The known limit: a finished analytics interaction usually fails this too. local_ivanalytics'
     * merge_detail() replaces the whole entry whenever the watched percentage rises, and the player's
     * mark-done detail carries no percentage, so the next save after the completion overwrites it with an
     * entry that has none of timecompleted; the stored detail of a completed analytics interaction is then
     * indistinguishable from one in progress. A completed analytics interaction that lost its id is not
     * put back by either mode. Video track details keep timecompleted and completed true once finished,
     * and stay repairable.
     *
     * @param \stdClass $detail A decoded completion detail.
     * @return bool
     */
    private static function is_finished_completion(\stdClass $detail): bool {
        // A tombstone is a clear, whatever else it carries.
        if (!empty($detail->deleted)) {
            return false;
        }
        if (!isset($detail->timecompleted) || !is_numeric($detail->timecompleted) || (float) $detail->timecompleted <= 0) {
            return false;
        }
        if (property_exists($detail, 'completed') && empty($detail->completed)) {
            return false;
        }
        $view = isset($detail->reportView) && is_string($detail->reportView) ? json_decode($detail->reportView) : null;
        if (is_object($view) && property_exists($view, 'completed') && empty($view->completed)) {
            return false;
        }
        return true;
    }

    /**
     * Merge one learner's completion rows in one activity into the oldest.
     *
     * The oldest row survives. Completed items are unioned; for an interaction both rows carry a
     * detail for, the one showing more progress wins ({@see self::detail_shows_more_progress()}). XP
     * and the percentage are recomputed from the union, the XP never below the highest a row stored,
     * and the earliest completion instant and the
     * earliest reached-the-end instant survive, because dropping either revokes a completion already
     * awarded. When the union meets the completion rule and no row has an instant, one is stamped as
     * save_progress() stamps it.
     *
     * A clear survives the merge. An interaction any row holds the tombstone of
     * ({@see \interactivevideo_util::delete_completion_data()}) leaves the union and keeps the newest
     * tombstone as its detail, unless another row's live detail was completed after the clear, which
     * only its timecompleted, in milliseconds, later than the clear's can show; a tombstone without a
     * time is a clear later than everything. Each row's stored XP is then a floor only less what the
     * cleared interaction was worth in it ({@see self::xp_of_cleared()}), and a union a clear left
     * below the completion rule loses its completion instant, as the clear itself does.
     *
     * The resume point stays the survivor's: no write time is recorded for
     * it, so which row holds the latest one cannot be told, and a removed row's is used only to fill
     * an empty one. The logs of the removed rows are repointed and none is deleted; two for one
     * interaction are read as the newest by {@see \interactivevideo_util::get_newest_log()}.
     *
     * After the commit and outside the lock, as save_progress() does, the grade is written from the
     * merged XP, the outcomes are rated and activity completion is re-derived, which re-evaluates the
     * content types' own rules as well.
     *
     * @param int $interactivevideo The interactive video instance id (completion.cmid).
     * @param int $userid The learner.
     * @param bool $dryrun When true, report and write nothing.
     * @param callable|null $report Called as $report(string $message).
     * @return int|null The number of rows removed (0 when there was nothing to merge), or null when
     *      the learner's lock was busy and the pair was left for the next run.
     */
    public static function merge_pair(int $interactivevideo, int $userid, bool $dryrun = false, ?callable $report = null): ?int {
        $removed = self::merge_rows($interactivevideo, $userid, $dryrun, $report);
        if ($removed && !$dryrun) {
            $summary = self::empty_summary();
            self::after_commit($interactivevideo, $userid, true, false, $summary);
        }
        return $removed;
    }

    /**
     * Merge the rows of every learner who has more than one in an activity, for the upgrade that makes the pair unique.
     *
     * Only the rows: what follows a merge ({@see self::settle()}) is queued for cron, and before the first merge. A
     * learner whose lock stays busy, or whose merge fails, stops the upgrade with the pair named, because the index
     * cannot be built over two rows and choosing one of them would lose what the other holds; the next attempt no
     * longer finds the learners merged by then, and their work has to be on the queue already.
     *
     * @param callable|null $report Called as $report(string $message).
     * @return array [instance id, user id] of each learner merged.
     */
    public static function merge_every_duplicate(?callable $report = null): array {
        global $DB;

        // Read whole before the first merge: the merges write to the table being read.
        $pairs = [];
        $rows = $DB->get_recordset_sql(
            "SELECT cmid, userid
               FROM {interactivevideo_completion}
           GROUP BY cmid, userid
             HAVING COUNT(1) > 1"
        );
        foreach ($rows as $row) {
            $pairs[] = [(int) $row->cmid, (int) $row->userid];
        }
        $rows->close();
        settle_merged_progress::queue($pairs);

        foreach ($pairs as [$cmid, $userid]) {
            upgrade_set_timeout();
            try {
                $removed = self::merge_rows($cmid, $userid, false, $report);
            } catch (\Throwable $e) {
                throw new \moodle_exception(
                    'duplicateprogress',
                    'mod_interactivevideo',
                    '',
                    (object) ['cmid' => $cmid, 'userid' => $userid],
                    $e->getMessage()
                );
            }
            if ($removed === null) {
                throw new \moodle_exception(
                    'duplicateprogress',
                    'mod_interactivevideo',
                    '',
                    (object) ['cmid' => $cmid, 'userid' => $userid],
                    'lock busy'
                );
            }
        }
        return $pairs;
    }

    /**
     * Do what follows a merge for the learners merge_every_duplicate() queued, one failing learner not stopping the rest.
     *
     * @param array $pairs [instance id, user id] pairs.
     * @param callable|null $report Called as $report(string $message).
     * @return void
     * @throws \Throwable The last failure, once every learner has been tried.
     */
    public static function settle(array $pairs, ?callable $report = null): void {
        $summary = self::empty_summary();
        $failure = null;
        foreach ($pairs as [$cmid, $userid]) {
            if ((int) $userid <= 0) {
                // A row an old restore stored for a user it could not map: nobody's grade.
                continue;
            }
            try {
                self::after_commit((int) $cmid, (int) $userid, true, false, $summary);
            } catch (\Throwable $e) {
                self::note_failure($summary, $report, (int) $cmid, (int) $userid, $e, true);
                $failure = $e;
            }
        }
        if ($failure) {
            throw $failure;
        }
    }

    /**
     * The locked half of merge_pair(): the merge itself, committed, with nothing after it.
     *
     * @param int $interactivevideo The interactive video instance id (completion.cmid).
     * @param int $userid The learner.
     * @param bool $dryrun When true, report and write nothing.
     * @param callable|null $report Called as $report(string $message).
     * @return int|null The number of rows removed, or null when the learner's lock was busy.
     */
    private static function merge_rows(int $interactivevideo, int $userid, bool $dryrun, ?callable $report): ?int {
        global $CFG, $DB;

        // The interactivevideo_util class lives in locallib.php and is not autoloaded.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        // Hold the same lock save_progress uses. This is a read-modify-write of rows a learner may
        // be updating right now, and a merge that raced a live save would write back a pre-save
        // snapshot, the drift this class repairs.
        $lock = $dryrun ? false : \interactivevideo_util::get_completion_lock($interactivevideo, $userid);
        if (!$dryrun && !$lock) {
            if ($report) {
                $report(sprintf(
                    '[SKIP] cmid=%d userid=%d  busy, could not acquire lock — rerun to pick it up',
                    $interactivevideo,
                    $userid
                ));
            }
            return null;
        }
        try {
            // These rows are what the merge is computed from.
            $rows = \interactivevideo_util::read_from_primary(
                function () use ($DB, $interactivevideo, $userid) {
                    return $DB->get_records(
                        'interactivevideo_completion',
                        ['cmid' => $interactivevideo, 'userid' => $userid],
                        'id ASC'
                    );
                },
                'interactivevideo_completion'
            );
            if (count($rows) < 2) {
                // Another process already merged these while we queued for the lock.
                return 0;
            }
            $keep = array_shift($rows);

            $items = [];
            // Per interaction, in the order first seen: its live details in row order, and its newest clear.
            $live = [];
            $tombstones = [];
            $rowdetails = [];
            $rowitems = [];
            $percentage = 0;
            $timecompleted = 0;
            $timeended = 0;
            foreach (array_merge([$keep], $rows) as $index => $row) {
                $decoded = json_decode((string) $row->completeditems);
                $rowitems[$index] = array_map('strval', is_array($decoded) ? $decoded : []);
                foreach ($rowitems[$index] as $itemid) {
                    $items[$itemid] = true;
                }
                $rowdetails[$index] = [];
                $decoded = json_decode((string) $row->completiondetails);
                foreach (is_array($decoded) ? $decoded : [] as $entry) {
                    $detail = json_decode((string) $entry);
                    if (!is_object($detail) || !isset($detail->id)) {
                        continue;
                    }
                    $rowdetails[$index][] = $detail;
                    $id = (string) $detail->id;
                    $live[$id] = $live[$id] ?? [];
                    if (empty($detail->deleted)) {
                        $live[$id][] = ['entry' => $entry, 'decoded' => $detail];
                        continue;
                    }
                    $clearedat = self::time_of_clear($detail);
                    if (!isset($tombstones[$id]) || $clearedat > $tombstones[$id]['time']) {
                        $tombstones[$id] = ['entry' => $entry, 'decoded' => $detail, 'time' => $clearedat];
                    }
                }
                $percentage = max($percentage, (int) $row->completionpercentage);
                $timecompleted = self::earliest($timecompleted, (int) $row->timecompleted);
                $timeended = self::earliest($timeended, (int) ($row->timeended ?? 0));
            }

            /* A clear in any row decides the interaction unless another row completed it again after the
               clear, which only a live detail's timecompleted (milliseconds) later than the clear's time
               proves. Otherwise the interaction leaves the union and keeps the tombstone as its detail. */
            $details = [];
            $cleared = [];
            foreach ($live as $id => $candidates) {
                if (isset($tombstones[$id])) {
                    $time = $tombstones[$id]['time'];
                    $candidates = array_values(array_filter($candidates, function ($candidate) use ($time) {
                        $completed = $candidate['decoded']->timecompleted ?? null;
                        return is_numeric($completed) && (float) $completed > $time;
                    }));
                }
                if (!$candidates) {
                    $details[$id] = $tombstones[$id];
                    $cleared[$id] = true;
                    continue;
                }
                $details[$id] = array_shift($candidates);
                foreach ($candidates as $candidate) {
                    if (self::detail_shows_more_progress($candidate['decoded'], $details[$id]['decoded'])) {
                        $details[$id] = $candidate;
                    }
                }
            }
            $removedbyclear = array_intersect_key($items, $cleared);
            $items = array_map('strval', array_keys(array_diff_key($items, $cleared)));
            $detailstrings = array_values(array_column($details, 'entry'));
            $decodeddetails = array_values(array_column($details, 'decoded'));

            /* The highest XP a row stored is the floor, less what a clear took out of the union is worth in
               that row, so the floor cannot hand a cleared interaction's XP back. */
            $configured = [];
            if ($removedbyclear) {
                [$insql, $inparams] = $DB->get_in_or_equal(array_keys($removedbyclear), SQL_PARAMS_NAMED, 'cl');
                $configured = $DB->get_records_select_menu(
                    'interactivevideo_items',
                    "annotationid = :instance AND id $insql",
                    ['instance' => $interactivevideo] + $inparams,
                    '',
                    'id, xp'
                );
            }
            $fallbackxp = 0.0;
            foreach (array_merge([$keep], $rows) as $index => $row) {
                $charge = $removedbyclear
                    ? self::xp_of_cleared($row, $rowdetails[$index], $rowitems[$index], $removedbyclear, $configured)
                    : 0.0;
                $fallbackxp = max($fallbackxp, (float) $row->xp - $charge);
            }

            // The newest removed row's resume point, for a survivor that has none.
            $lastviewed = 0;
            foreach (array_reverse($rows) as $extra) {
                if (!empty($extra->lastviewed)) {
                    $lastviewed = (int) $extra->lastviewed;
                    break;
                }
            }

            $inputs = \interactivevideo_util::get_completion_inputs($interactivevideo);
            $earnedxp = \mod_interactivevideo\report_helper::sum_earned_xp($decodeddetails, $items);
            /* The highest stored XP, less any cleared interaction's share, is a floor, as in save_progress(): a
               detail without an xp (a legacy one, or one the reconciler wrote before details carried it) sums as
               zero, so the details alone undercount. Kept as a decimal: the column is number(10,2) and
               save_progress stores fractions. */
            $keep->xp = max($earnedxp, $fallbackxp);
            $keep->completeditems = json_encode($items);
            $keep->completiondetails = json_encode($detailstrings);
            $keep->completionpercentage = \interactivevideo_util::calculate_completion_percentage(
                $items,
                $inputs['items'],
                $percentage
            );
            if (
                $timecompleted === 0
                && \interactivevideo_util::is_progress_complete(
                    $items,
                    $inputs['items'],
                    $inputs['threshold'],
                    (int) $keep->completionpercentage
                )
            ) {
                $timecompleted = time();
            }
            /* A clear that took an interaction out of the union takes away the completion the union no longer
               meets, as delete_completion_data() does on the row it clears; without a clear, the earliest
               instant survives, because dropping it revokes a completion already awarded. */
            if (
                $removedbyclear
                && !\interactivevideo_util::is_progress_complete(
                    $items,
                    $inputs['items'],
                    $inputs['threshold'],
                    (int) $keep->completionpercentage
                )
            ) {
                $timecompleted = 0;
            }
            $keep->timecompleted = $timecompleted;

            if ($report) {
                $report(sprintf(
                    '[DEDUPE] cmid=%d userid=%d  merged %d extra row(s) into id=%d',
                    $interactivevideo,
                    $userid,
                    count($rows),
                    $keep->id
                ));
            }
            if ($dryrun) {
                return count($rows);
            }

            $transaction = $DB->start_delegated_transaction();
            \interactivevideo_util::write_owned_completion_fields($keep, [
                'completeditems',
                'completiondetails',
                'completionpercentage',
                'xp',
                'timecompleted',
            ]);
            /* timeended and lastviewed belong to writers that do not take the lock, so each is written
               only where it cannot undo one of theirs: timeended is only ever lowered, and the resume
               point only fills a row that has none. */
            if ($timeended > 0) {
                $DB->execute(
                    "UPDATE {interactivevideo_completion}
                        SET timeended = :timeended
                      WHERE id = :id AND (timeended IS NULL OR timeended = 0 OR timeended > :earliest)",
                    ['timeended' => $timeended, 'earliest' => $timeended, 'id' => $keep->id]
                );
            }
            if ($lastviewed > 0) {
                $DB->execute(
                    "UPDATE {interactivevideo_completion}
                        SET lastviewed = :lastviewed
                      WHERE id = :id AND (lastviewed IS NULL OR lastviewed = 0)",
                    ['lastviewed' => $lastviewed, 'id' => $keep->id]
                );
            }
            foreach ($rows as $extra) {
                $DB->set_field('interactivevideo_log', 'completionid', $keep->id, ['completionid' => $extra->id]);
                $DB->delete_records('interactivevideo_completion', ['id' => $extra->id]);
            }
            $transaction->allow_commit();

            \interactivevideo_util::set_userprogress_cache($keep);
        } catch (\Throwable $e) {
            /* Roll back before the lock is released. A lock whose release is itself a database
               write — the db_record factory — has that release undone by the rollback while the
               factory has already forgotten about it, so the key stays held until it expires.
               save_progress carries the same guard for the same reason. */
            if (isset($transaction) && !$transaction->is_disposed()) {
                $transaction->rollback($e);
            }
            throw $e;
        } finally {
            if ($lock) {
                $lock->release();
            }
        }

        return count($rows);
    }

    /**
     * Whether a completion detail shows more progress than the one already chosen for its interaction.
     *
     * Content types store different details, so the comparison is by field, in this order, and only
     * on a field both carry: the later timecompleted (a finished attempt, as the quiz types record),
     * then the higher percentage (how much was watched or answered, as local_ivanalytics records),
     * then the higher xp. A tie on one field moves to the next; when nothing tells them apart the
     * detail already chosen, the survivor's, stays.
     *
     * @param \stdClass $candidate The detail from a later row.
     * @param \stdClass $current The detail chosen so far.
     * @return bool
     */
    private static function detail_shows_more_progress(\stdClass $candidate, \stdClass $current): bool {
        foreach (['timecompleted', 'percentage', 'xp'] as $field) {
            if (!isset($candidate->$field, $current->$field)) {
                continue;
            }
            if (!is_numeric($candidate->$field) || !is_numeric($current->$field)) {
                continue;
            }
            if ((float) $candidate->$field !== (float) $current->$field) {
                return (float) $candidate->$field > (float) $current->$field;
            }
        }
        return false;
    }

    /**
     * When a tombstone says its interaction was cleared, in milliseconds, as details record theirs.
     *
     * @param \stdClass $tombstone A detail whose deleted flag is set.
     * @return float The time of the clear; INF for a tombstone written before clears carried one, which
     *      is read as later than any completion, since the clear is the deliberate act.
     */
    private static function time_of_clear(\stdClass $tombstone): float {
        return isset($tombstone->timedeleted) && is_numeric($tombstone->timedeleted) ? (float) $tombstone->timedeleted : INF;
    }

    /**
     * What the interactions a clear took out of a merge's union are worth in one row's stored XP.
     *
     * Charged as delete_completion_data() charges a clear: for each cleared interaction the row lists,
     * its live detail's xp, or, for a detail without one, the interaction's configured XP capped at what
     * the row's stored XP holds above its xp-bearing details. An interaction the row does not list is
     * charged nothing. The configured XP stands in for what a legacy detail earned, so the charge is off
     * by the difference when the interaction was reconfigured or scored a fraction; it never exceeds the
     * row's unattributed XP.
     *
     * @param \stdClass $row A completion row of the merge.
     * @param array $details Its decoded details.
     * @param array $listed Its completed interaction ids, as strings.
     * @param array $cleared Interaction id => true, for each interaction a clear took out of the union.
     * @param array $configured Interaction id => configured xp, for those of $cleared that exist.
     * @return float The XP to take off the row's stored XP before it is used as a floor.
     */
    private static function xp_of_cleared(\stdClass $row, array $details, array $listed, array $cleared, array $configured): float {
        $charged = 0.0;
        $legacy = [];
        foreach (array_keys($cleared) as $id) {
            $id = (string) $id;
            if (!in_array($id, $listed, true)) {
                continue;
            }
            $xp = null;
            foreach ($details as $detail) {
                if ((string) $detail->id === $id && empty($detail->deleted) && isset($detail->xp) && is_numeric($detail->xp)) {
                    $xp = (float) $detail->xp;
                }
            }
            if ($xp === null) {
                $legacy[] = $id;
            } else {
                $charged += $xp;
            }
        }
        $unattributed = max(0.0, (float) $row->xp - \mod_interactivevideo\report_helper::sum_earned_xp($details, $listed));
        foreach ($legacy as $id) {
            $charge = min($unattributed, (float) ($configured[$id] ?? 0));
            $charged += $charge;
            $unattributed -= $charge;
        }
        return $charged;
    }

    /**
     * The earlier of two instants, where zero means "not set".
     *
     * @param int $current The instant so far, or 0.
     * @param int $candidate Another instant, or 0.
     * @return int The earliest non-zero of the two, or 0 when neither is set.
     */
    private static function earliest(int $current, int $candidate): int {
        if ($candidate <= 0) {
            return $current;
        }
        return $current > 0 ? min($current, $candidate) : $candidate;
    }

    /**
     * Report a pair whose repair threw.
     *
     * @param callable|null $report Called as $report(string $message).
     * @param int|string $cmid The interactive video instance id.
     * @param int|string $userid The learner.
     * @param \Throwable $e What was thrown.
     * @return void
     */
    private static function report_failure(?callable $report, $cmid, $userid, \Throwable $e) {
        if ($report) {
            $report(sprintf('[FAIL] cmid=%d userid=%d  %s: %s', $cmid, $userid, get_class($e), $e->getMessage()));
        }
    }

    /**
     * Put back the completed items of one learner whose evidence survived in the log.
     *
     * Only the locked write: the grade, outcome and completion work that follows a write is the
     * caller's, through after_commit(), once the lock is released. The progress cache is written
     * under the lock, as save_progress() writes it, so a concurrent first read cannot publish the
     * pre-repair row over it.
     *
     * @param int $cmid The interactive video instance id.
     * @param int $userid The learner.
     * @param bool $dryrun When true, report and write nothing.
     * @param callable|null $report Called as $report(string $message).
     * @param bool $promotefromlogs Treat a log row with no completion detail as a completion; never one whose
     *      live detail is unfinished.
     * @param array $summary The run's summary, updated in place.
     * @param bool $fromdetails Decide from the record's details alone, as the details pass does
     *      ({@see self::sweep_details()}), and report each interaction put back with a [DETAIL] line.
     * @return bool|null True when the row was written, false when there was nothing to write (or a
     *      dry run), null when the learner's lock was busy or the learner has duplicate rows the merge
     *      has not reached yet; either way the learner is left for a later run.
     */
    private static function reconcile_pair(
        int $cmid,
        int $userid,
        bool $dryrun,
        ?callable $report,
        bool $promotefromlogs,
        array &$summary,
        bool $fromdetails = false
    ): ?bool {
        global $DB;

        $lock = $dryrun ? false : \interactivevideo_util::get_completion_lock($cmid, $userid);
        if (!$dryrun && !$lock) {
            if ($report) {
                $report(sprintf(
                    '[SKIP] cmid=%d userid=%d  busy, could not acquire lock — rerun to pick it up',
                    $cmid,
                    $userid
                ));
            }
            return null;
        }
        try {
            // The details pass weighs no log row, so it reads none.
            $logrows = $fromdetails ? [] : \interactivevideo_util::read_from_primary(
                function () use ($DB, $userid, $cmid) {
                    return $DB->get_records_sql(
                        "SELECT annotationid, MAX(timemodified) AS timemodified
                           FROM {interactivevideo_log}
                          WHERE userid = :userid AND cmid = :cmid
                       GROUP BY annotationid",
                        ['userid' => $userid, 'cmid' => $cmid]
                    );
                },
                'interactivevideo_log'
            );
            if (!$fromdetails && empty($logrows)) {
                return false;
            }
            $loggedids = array_keys($logrows);

            /* From the primary: a replica reporting no row makes $createrecord true, and the
               insert that follows would be a duplicate completion row. At most two, so a learner the
               replica showed with one row and the primary with two is skipped, as the window probe
               skips them, instead of repairing whichever row came first. */
            $records = \interactivevideo_util::read_from_primary(
                function () use ($DB, $cmid, $userid) {
                    return $DB->get_records(
                        'interactivevideo_completion',
                        ['cmid' => $cmid, 'userid' => $userid],
                        'id ASC',
                        '*',
                        0,
                        2
                    );
                },
                'interactivevideo_completion'
            );
            if (count($records) > 1) {
                if ($report) {
                    $report(sprintf(
                        '[SKIP] cmid=%d userid=%d  duplicate completion rows left unmerged',
                        $cmid,
                        $userid
                    ));
                }
                return null;
            }
            $record = $records ? reset($records) : false;
            $createrecord = false;
            if (!$record) {
                $record = new stdClass();
                $record->cmid = $cmid;
                $record->userid = $userid;
                $record->timecreated = time();
                $record->timecompleted = 0;
                $record->completeditems = '[]';
                $record->completionpercentage = 0;
                $record->completiondetails = '[]';
                $createrecord = true;
            }

            $inputs = \interactivevideo_util::get_completion_inputs($cmid);
            $completionitems = $inputs['items'];
            $evidence = self::progress_evidence($record, $loggedids, $completionitems, $promotefromlogs, $fromdetails);
            $completedset = $evidence['completed'];
            $details = $evidence['details'];
            $detailids = $evidence['detailids'];
            $missing = $evidence['missing'];
            $completedset = array_merge($completedset, $missing);
            foreach ($evidence['qualifying'] as $logid) {
                if (!isset($detailids[$logid])) {
                    $logtimemodified = isset($logrows[$logid]) ? (int) $logrows[$logid]->timemodified : 0;
                    $timecompleted = $logtimemodified ? ($logtimemodified * 1000) : (time() * 1000);
                    // Record what the interaction is configured to be worth. A detail with no xp is
                    // counted as zero by sum_earned_xp, so omitting it would make the next
                    // save_progress permanently wipe the XP of every interaction repaired here.
                    $details[] = json_encode([
                        'id' => (int) $logid,
                        'hasDetails' => true,
                        'timecompleted' => $timecompleted,
                        'xp' => $completionitems[$logid] ?? 0,
                    ]);
                    $detailids[$logid] = true;
                }
            }

            /* Nothing to record, on the create path too: a learner with log rows but no qualifying
               interaction (someone who only commented) needs no empty completion row, which
               get_or_create_completion() makes on demand. */
            if (empty($missing)) {
                return false;
            }

            $percentage = \interactivevideo_util::calculate_completion_percentage(
                $completedset,
                $completionitems,
                $record->completionpercentage
            );

            $decodeddetails = array_map(function ($entry) {
                return json_decode($entry);
            }, $details);
            /* The stored XP is a floor, as in save_progress() and merge_rows(): details without an xp sum as
               zero, so a recompute alone would lower the grade of a legacy row. A cleared interaction whose
               detail carried its xp does not come back through it, because delete_completion_data() lowers the
               stored XP by exactly that xp. That holds only for such a detail: for a legacy one without an
               xp, the clear charges the interaction's configured XP, capped at what the row held above its
               xp-bearing details, so when what it earned differs, the difference stays in the floor (the
               interaction itself stays cleared: its tombstone is no evidence). */
            $record->xp = max(
                (float) ($record->xp ?? 0),
                \mod_interactivevideo\report_helper::sum_earned_xp($decodeddetails, $completedset)
            );
            $record->completeditems = json_encode(array_values($completedset));
            $record->completiondetails = json_encode(array_values($details));
            $record->completionpercentage = $percentage;
            // As merge_rows() and save_progress() do: the overview's completed count reads it.
            if (
                empty($record->timecompleted)
                && \interactivevideo_util::is_progress_complete(
                    $completedset,
                    $completionitems,
                    $inputs['threshold'],
                    (int) $percentage
                )
            ) {
                $record->timecompleted = time();
            }

            if ($report && $fromdetails) {
                // What an operator needs to judge each one: the detail's own completion instant and XP.
                $named = array_map(function ($id) use ($evidence) {
                    $detail = $evidence['recorded'][$id];
                    $xp = isset($detail->xp) && is_numeric($detail->xp) ? (float) $detail->xp : 0.0;
                    return sprintf('%s completed %d xp %s', $id, (int) floor((float) $detail->timecompleted / 1000), $xp);
                }, $missing);
                $report(sprintf(
                    '[DETAIL] cmid=%d userid=%d  +%d item(s) from live details without a log row [%s]  -> %d%%',
                    $cmid,
                    $userid,
                    count($missing),
                    implode('; ', $named),
                    $percentage
                ));
            } else if ($report) {
                $report(sprintf(
                    '[%s] cmid=%d userid=%d  +%d item(s) [%s]  -> %d%%',
                    $createrecord ? 'CREATE' : 'UPDATE',
                    $cmid,
                    $userid,
                    count($missing),
                    implode(',', $missing),
                    $percentage
                ));
            }

            if (!$dryrun) {
                $transaction = $DB->start_delegated_transaction();
                if ($createrecord) {
                    $record->id = $DB->insert_record('interactivevideo_completion', $record);
                } else {
                    \interactivevideo_util::write_owned_completion_fields($record, [
                        'completeditems',
                        'completiondetails',
                        'completionpercentage',
                        'xp',
                        'timecompleted',
                    ]);
                }
                $DB->execute(
                    'UPDATE {interactivevideo_log}
                        SET completionid = :completionid
                      WHERE userid = :userid AND cmid = :cmid
                        AND (completionid IS NULL OR completionid <> :completionid2)',
                    ['completionid' => $record->id, 'userid' => $userid, 'cmid' => $cmid, 'completionid2' => $record->id]
                );
                $transaction->allow_commit();

                // Without this, every affected learner keeps being served the pre-reconciliation
                // record from the cache for the rest of the TTL, and the run looks like it failed.
                \interactivevideo_util::set_userprogress_cache($record);
            }

            if ($createrecord) {
                $summary['created']++;
            }
            if ($fromdetails) {
                $summary['fromdetails']++;
            }
            $summary['changed']++;
            $summary['addeditems'] += count($missing);
            return !$dryrun;
        } catch (\Throwable $e) {
            // Roll back before the release, for the reason given in merge_rows().
            if (isset($transaction) && !$transaction->is_disposed()) {
                $transaction->rollback($e);
            }
            throw $e;
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }
}
