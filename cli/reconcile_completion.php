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
 * Historically, overlapping/stale save_progress requests could overwrite the completion's
 * completeditems/completiondetails with a stale client snapshot, dropping items whose
 * interactivevideo_log row had already been written. This leaves log entries with no matching
 * entry in the completion. This script rebuilds completeditems/completiondetails from the log
 * (a surviving log row means the item is currently "done", because mark-undone deletes the log
 * row) and recomputes completionpercentage. It is idempotent.
 *
 * Usage:
 *   php cli/reconcile_completion.php --dry-run
 *   php cli/reconcile_completion.php
 *   php cli/reconcile_completion.php --cmid=123
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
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
        'cmid' => 0,
        'update-completion-state' => false,
        'backdate-completion' => false,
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

Rebuilds completeditems/completiondetails (and recomputes completionpercentage) for completion
records that are missing items already present in the log. It also merges any duplicate completion
rows for the same (cmid, userid). Safe to run repeatedly.

Note: there is intentionally no UNIQUE index on interactivevideo_completion(cmid, userid) so large
sites avoid a heavy dedupe migration; concurrent first-time creates are serialised by a lock and this
script cleans up any residual duplicates. Run with --cmid on very large tables to keep it scoped.

Options:
  -h, --help                     Print this help.
  -d, --dry-run                  Report what would change without writing anything.
      --cmid=N                   Limit to a single interactive video instance (completion.cmid / log.cmid).
      --update-completion-state  Also refresh core activity completion (course_modules_completion) for
                                 affected users with automatic completion. May raise completion
                                 events/notifications, so it is off by default.
      --backdate-completion      With --update-completion-state, backdate the activity completion date
                                 (course_modules_completion.timemodified) to the historical completion
                                 instant instead of the reconcile run time. Note: only the activity row
                                 is backdated; course-level completion and events still use the current
                                 time.

Examples:
  php cli/reconcile_completion.php --dry-run
  php cli/reconcile_completion.php --cmid=123
  php cli/reconcile_completion.php --update-completion-state
  php cli/reconcile_completion.php --update-completion-state --backdate-completion
";
    exit(0);
}

$dryrun = (bool) $options['dry-run'];
$cmidfilter = (int) $options['cmid'];
$updatestate = (bool) $options['update-completion-state'];
$backdate = (bool) $options['backdate-completion'];

if ($backdate && !$updatestate) {
    cli_error('--backdate-completion requires --update-completion-state.');
}

if ($dryrun) {
    cli_heading('Reconcile completion vs log (DRY RUN — no changes will be written)');
} else {
    cli_heading('Reconcile completion vs log');
}

$summary = interactivevideo_util::reconcile_completion_from_log(
    $cmidfilter,
    $dryrun,
    function ($message) {
        cli_writeln('  ' . $message);
    },
    $updatestate,
    $backdate
);

cli_heading('Summary');
cli_writeln("  Pairs scanned:        {$summary['scanned']}");
cli_writeln("  Duplicates merged:    {$summary['deduped']}");
cli_writeln("  Records changed:      {$summary['changed']}");
cli_writeln("  Completions created:  {$summary['created']}");
cli_writeln("  Items re-added:       {$summary['addeditems']}");
cli_writeln("  Completion refreshed: {$summary['stateupdated']}");
cli_writeln("  Completion backdated: {$summary['backdated']}");
if ($dryrun) {
    cli_writeln('  (dry run — nothing was written)');
}

exit(0);
