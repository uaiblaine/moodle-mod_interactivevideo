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

/**
 * Reconcile interactivevideo_completion against interactivevideo_log.
 *
 * Puts back into completeditems every interaction the record still holds a completion detail for,
 * recomputes completionpercentage and merges duplicate completion rows of one (instance, user), then
 * finishes the grade and completion work of learners whose row is complete while core is not; it is
 * idempotent. The scheduled task {@see \mod_interactivevideo\task\reconcile_completion} runs the same
 * repair unattended; this script adds the operator options (--promote-from-logs, --backdate-completion,
 * --repair-from-details), which --help describes.
 *
 * Usage:
 *   php cli/reconcile_completion.php --dry-run
 *   php cli/reconcile_completion.php --full
 *   php cli/reconcile_completion.php --instanceid=123 --full
 *   php cli/reconcile_completion.php --help
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

[$options, $unrecognized] = cli_get_params(
    [
        'help' => false,
        'dry-run' => false,
        'instanceid' => 0,
        'cmid' => 0,
        'courseid' => 0,
        'since' => '',
        'full' => false,
        'time-limit' => 0,
        'max-windows' => 0,
        'update-completion-state' => false,
        'backdate-completion' => false,
        'promote-from-logs' => false,
        'skip-state' => false,
        'repair-from-details' => false,
    ],
    [
        'h' => 'help',
        'd' => 'dry-run',
    ]
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if ($options['help']) {
    echo "Reconcile interactivevideo_completion against interactivevideo_log.

Repairs completion records whose completeditems lost an interaction the record still holds a
completion detail for, recomputes completionpercentage, and merges any duplicate completion rows for
the same (instance, user). Then, unless --skip-state, finishes what a save does after its commit for
learners whose completion row is complete while core's activity completion is not (no state, or
incomplete without a teacher's override): the grade, the outcomes and core's completion, which raises
completion events as the save would have. Safe to run repeatedly.

The completion detail is what counts as evidence, when it reads as a finished completion: it carries
a completion time and does not say it is unfinished. A log row on its own is not: interactivevideo_log
is also where content types keep per-user state — the H5P resume snapshot, the last PDF page, the
analytics watch log — all written while the interaction is unfinished, and indistinguishable in the
row from an answer. Nor is the detail a content type keeps while it still tracks an interaction (the
analytics watch percentage, a video track in progress). A completed analytics interaction keeps such a
detail too, so one that lost its id is not put back. See --promote-from-logs.

By default a run is incremental: it looks only at learners with activity since the scheduled task's
last completed run, less a day (a log row modified, for the repair; a completion row created, for
the merge; a completion row completed, for the state pass). Before the task has ever completed, and
with --full, it looks at everyone. The command line never moves the task's watermark or cursor.

Note: there is intentionally no UNIQUE index on interactivevideo_completion(cmid, userid) so large
sites avoid a heavy dedupe migration; concurrent first-time creates are serialised by a lock and this
script cleans up any residual duplicates.

Options:
  -h, --help                     Print this help.
  -d, --dry-run                  Report what would change without writing anything.
      --instanceid=N             Limit to one interactive video instance (interactivevideo.id, which is
                                 what completion.cmid and log.cmid hold).
      --cmid=N                   Old name of --instanceid, kept as an alias: despite the name it takes
                                 an instance id, not a course module id.
      --courseid=N               Limit to every interactive video in one course.
      --since=T                  Only learners with activity after T: a unix time, or YYYY-MM-DD
                                 (midnight, server timezone). Overrides the watermark.
      --full                     Ignore the watermark and look at every learner. The state pass then
                                 reads every completed row too, which the scheduled task's weekly full
                                 sweep does not: use it after a change that leaves completions owed
                                 without a save (an administrator's change of a completion setting).
      --time-limit=S             Stop after S seconds and print where it stopped (0 = no limit).
      --max-windows=N            Stop after reading N windows of 1000 rows and print where it stopped
                                 (0 = no cap, the default). The site setting reconcilemaxwindows caps
                                 the scheduled task only; this flag sets the cap of this run instead.
      --update-completion-state  Also refresh core activity completion (course_modules_completion) for
                                 affected users with automatic completion. May raise completion
                                 events/notifications, so it is off by default. A merge of duplicate
                                 rows always refreshes it, as a learner's save would.
      --backdate-completion      With --update-completion-state, backdate the activity completion date
                                 the repair and the state pass refresh
                                 (course_modules_completion.timemodified) to the historical completion
                                 instant instead of the reconcile run time. Note: only the activity row
                                 is backdated; course-level completion and events still use the current
                                 time.
      --promote-from-logs        Also treat a log row that has no completion detail as a completed
                                 interaction, inventing the detail and crediting the interaction's
                                 full configured XP. Content types that store draft state in the log
                                 (H5P resume, PDF page, analytics watch data) are indistinguishable
                                 from answers there, so this grants XP for unfinished attempts. Use
                                 it only against data you have checked, ideally with --instanceid, and
                                 run --dry-run first. An interaction whose detail says it is still in
                                 progress is never promoted.
      --skip-state               Do not look for learners complete in their row and not in core
                                 (the [STATE] lines).
      --repair-from-details      Also walk every completion row (by id, whatever --since says) and put
                                 back an interaction whose live completion detail survived while
                                 completeditems lost its id, for interactions that keep no log row
                                 (mark-as-done ones and others whose detail has hasDetails false), which
                                 the log-driven repair never sees. A detail counts only when it carries
                                 a completion time and does not say it is unfinished (an analytics watch
                                 percentage or a video track in progress does not count), and only for
                                 a gradable interaction the activity still reaches. Each learner gets a
                                 [DETAIL] line naming every interaction, its completion time and XP.
                                 What it can undo: before the completion lock, a write of the whole
                                 completiondetails column that raced a learner's un-mark or a teacher's
                                 clear put the old detail back while the id stayed out, and such a row
                                 cannot be told from the race this repairs; the pass puts that
                                 interaction back, with its XP. Never run by the scheduled task. Run
                                 --dry-run first, read the [DETAIL] lines, then narrow it with
                                 --instanceid or --courseid.

Examples:
  php cli/reconcile_completion.php --dry-run
  php cli/reconcile_completion.php --full --time-limit=1800
  php cli/reconcile_completion.php --full --max-windows=200
  php cli/reconcile_completion.php --instanceid=123 --full
  php cli/reconcile_completion.php --courseid=45 --since=2026-10-01
  php cli/reconcile_completion.php --update-completion-state
  php cli/reconcile_completion.php --update-completion-state --backdate-completion
  php cli/reconcile_completion.php --instanceid=123 --promote-from-logs --dry-run
  php cli/reconcile_completion.php --courseid=45 --repair-from-details --dry-run
";
    exit(0);
}

if ($options['backdate-completion'] && !$options['update-completion-state']) {
    cli_error('--backdate-completion requires --update-completion-state.');
}

try {
    $reconcile = \mod_interactivevideo\completion_reconciler::options_from_cli($options);
} catch (moodle_exception $e) {
    cli_error($e->getMessage());
}
$dryrun = $reconcile['dryrun'];

if ($dryrun) {
    cli_heading('Reconcile completion vs log (DRY RUN — no changes will be written)');
} else {
    cli_heading('Reconcile completion vs log');
}
cli_writeln($reconcile['since'] > 0 ? '  Learners with activity since ' . userdate($reconcile['since']) : '  Every learner');

$summary = \mod_interactivevideo\completion_reconciler::reconcile(
    $reconcile,
    function ($message) {
        cli_writeln('  ' . $message);
    }
);

cli_heading('Summary');
cli_writeln("  Pairs scanned:        {$summary['scanned']}");
cli_writeln("  Duplicates merged:    {$summary['deduped']}");
cli_writeln("  Records changed:      {$summary['changed']}");
cli_writeln("  Completions created:  {$summary['created']}");
cli_writeln("  Items re-added:       {$summary['addeditems']}");
cli_writeln("  Stale states found:   {$summary['stalestate']}");
cli_writeln("  From details:         {$summary['fromdetails']}");
cli_writeln("  Completion refreshed: {$summary['stateupdated']}");
cli_writeln("  Completion backdated: {$summary['backdated']}");
cli_writeln("  Skipped (rerun):      {$summary['skipped']}");
cli_writeln("  Failed (see [FAIL]):  {$summary['failed']}");
cli_writeln("  Windows read:         {$summary['windows']}");
if ($summary['stopped']) {
    cli_writeln("  Stopped by --time-limit or --max-windows in the {$summary['cursor']['pass']} pass after row id "
        . "{$summary['cursor']['id']}; the rows after it were not examined.");
}
if ($dryrun) {
    cli_writeln('  (dry run — nothing was written)');
}

exit($summary['failed'] > 0 ? 1 : 0);
