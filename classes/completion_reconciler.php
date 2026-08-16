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

/**
 * Completion reconciler for interactivevideo module.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class completion_reconciler {
    /**
     * Reconcile interactivevideo_completion records against interactivevideo_log.
     *
     * The drift this repairs is one shape: the historic race in which a stale client snapshot
     * overwrote completeditems while completiondetails, which was merged per item, kept the entry.
     * A completion detail is therefore the evidence, and by default an id is only put back into
     * completeditems when the record already carries its detail. It is idempotent.
     *
     * A log row on its own is not that evidence. interactivevideo_log is also where content types
     * keep per-user state: the H5P resume snapshot, the last PDF page, the analytics watch log are
     * all written while the interaction is unfinished, and nothing in the row distinguishes them
     * from an answer. Promoting them granted the interaction's full configured XP for having opened
     * it, so $promotefromlogs asks for that behaviour explicitly rather than assuming it.
     *
     * @param int $cmidfilter Limit to a single interactive video instance (0 = all).
     * @param bool $dryrun When true, compute changes without writing them.
     * @param callable|null $report Optional callback invoked as $report(string $message) per changed record.
     * @param bool $updatecompletionstate When true, also refresh core activity completion state.
     * @param bool $backdatecompletion When true, backdate activity completion timestamp.
     * @param bool $promotefromlogs When true, also treat a log row with no completion detail as a
     *             completed interaction, inventing the detail and crediting the configured XP.
     * @return array Summary keys: scanned, changed, created, addeditems, deduped, stateupdated, backdated.
     */
    public static function run(
        $cmidfilter = 0,
        $dryrun = false,
        ?callable $report = null,
        $updatecompletionstate = false,
        $backdatecompletion = false,
        $promotefromlogs = false
    ) {
        global $DB, $CFG;

        // The interactivevideo_util class lives in locallib.php and is not autoloaded.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        if ($updatecompletionstate) {
            require_once($CFG->libdir . '/completionlib.php');
        }

        /* This is a repair job, so a read it cannot trust is worse than not running. It scans for
           rows that look wrong and then writes; answered by a replica that has not caught up, a
           learner's row reads as missing and the repair creates the duplicate it exists to merge.

           This asks only whether this branch CAN direct a read to the primary. It is not the pinning
           itself: a pin lasts as long as the configured replica latency, about a second, and this
           runs for minutes — so each decisive read re-arms it just before running, through
           self::pin_reads() below. */
        $replicaaware = !$dryrun && \interactivevideo_util::uses_read_replica();
        if ($replicaaware) {
            if (!\interactivevideo_util::pin_tables_to_primary('interactivevideo_completion')) {
                if ($report) {
                    $report(
                        '[ABORT] this site reads through a database replica and this Moodle version cannot '
                            . 'direct these reads to the primary. Exclude interactivevideo_completion, '
                            . 'interactivevideo_log and interactivevideo_items from the replica in '
                            . '$CFG->dboptions[\'readonly\'][\'exclude_tables\'], or run this from the CLI '
                            . 'against a site without one. Repairing from a stale read creates duplicates.'
                    );
                }
                return [
                    'scanned' => 0,
                    'changed' => 0,
                    'created' => 0,
                    'addeditems' => 0,
                    'deduped' => 0,
                    'stateupdated' => 0,
                    'backdated' => 0,
                ];
            }
        }

        /* Re-arm before each decisive read. A no-op on the sites that have no replica, which is
           almost all of them. course_modules_completion is in the list for the update_state and
           backdate legs below: core reads the stored state it compares against, and that is the
           one read in this run the plugin cannot own. */
        $pinreads = function () use ($replicaaware) {
            if ($replicaaware) {
                \interactivevideo_util::pin_tables_to_primary(
                    'interactivevideo_completion',
                    'interactivevideo_log',
                    'interactivevideo_items',
                    'course_modules_completion'
                );
            }
        };
        $pinreads();

        $cmcache = [];

        $params = [];
        $where = '';
        if ($cmidfilter > 0) {
            $where = 'WHERE cmid = :cmid';
            $params['cmid'] = $cmidfilter;
        }

        $summary = [
            'scanned' => 0,
            'changed' => 0,
            'created' => 0,
            'addeditems' => 0,
            'deduped' => 0,
            'stateupdated' => 0,
            'backdated' => 0,
        ];

        // First pass: merge duplicate completion rows for the same (cmid, userid).
        $dupers = $DB->get_recordset_sql(
            "SELECT cmid, userid
               FROM {interactivevideo_completion}
               $where
           GROUP BY cmid, userid
             HAVING COUNT(*) > 1",
            $params
        );
        $dupes = [];
        foreach ($dupers as $dupe) {
            $dupes[] = $dupe;
        }
        $dupers->close();

        foreach ($dupes as $dupe) {
            // Hold the same lock save_progress uses. This is a read-modify-write of rows a learner may
            // be updating right now, and a merge that raced a live save would write back a pre-save
            // snapshot — the exact drift this tool exists to repair.
            $lock = $dryrun ? false : \interactivevideo_util::get_completion_lock($dupe->cmid, $dupe->userid);
            if (!$dryrun && !$lock) {
                if ($report) {
                    $report(sprintf(
                        '[SKIP] cmid=%d userid=%d  busy, could not acquire lock — rerun to pick it up',
                        $dupe->cmid,
                        $dupe->userid
                    ));
                }
                continue;
            }
            try {
                // These rows are what the merge is computed from, and the pin expires in about a
                // second, so it is re-armed per learner rather than once for the run.
                $pinreads();
                $rows = $DB->get_records(
                    'interactivevideo_completion',
                    ['cmid' => $dupe->cmid, 'userid' => $dupe->userid],
                    'id ASC'
                );
                if (count($rows) < 2) {
                    // Another process already merged these while we queued for the lock.
                    continue;
                }
                $keep = array_shift($rows);
                $items = json_decode($keep->completeditems);
                $items = is_array($items) ? array_map('strval', $items) : [];
                $detailstrings = json_decode($keep->completiondetails);
                $detailstrings = is_array($detailstrings) ? $detailstrings : [];
                $detailids = [];
                foreach ($detailstrings as $d) {
                    $dd = json_decode($d);
                    if (isset($dd->id)) {
                        $detailids[(string) $dd->id] = true;
                    }
                }
                $maxpct = (int) $keep->completionpercentage;
                $fallbackxp = (int) $keep->xp;
                $tcompleted = (int) $keep->timecompleted;
                foreach ($rows as $extra) {
                    $eitems = json_decode($extra->completeditems);
                    if (is_array($eitems)) {
                        foreach ($eitems as $it) {
                            $it = (string) $it;
                            if (!in_array($it, $items, true)) {
                                $items[] = $it;
                            }
                        }
                    }
                    $edetails = json_decode($extra->completiondetails);
                    if (is_array($edetails)) {
                        foreach ($edetails as $d) {
                            $dd = json_decode($d);
                            if (isset($dd->id) && !isset($detailids[(string) $dd->id])) {
                                $detailstrings[] = $d;
                                $detailids[(string) $dd->id] = true;
                            }
                        }
                    }
                    $maxpct = max($maxpct, (int) $extra->completionpercentage);
                    $fallbackxp = max($fallbackxp, (int) $extra->xp);
                    if ($extra->timecompleted > 0) {
                        $tcompleted = $tcompleted > 0
                            ? min($tcompleted, (int) $extra->timecompleted)
                            : (int) $extra->timecompleted;
                    }
                }
                // Recalculate XP and completion percentage based on the unioned completion details.
                $decodeddetails = array_map(function ($entry) {
                    return json_decode($entry);
                }, $detailstrings);
                $earnedxp = \mod_interactivevideo\report_helper::sum_earned_xp($decodeddetails, $items);
                $maxxp = $earnedxp > 0 ? (int) round($earnedxp) : $fallbackxp;

                $maxpct = \interactivevideo_util::calculate_completion_percentage(
                    $items,
                    \interactivevideo_util::get_completion_items($dupe->cmid),
                    $maxpct
                );

                if ($report) {
                    $report(sprintf(
                        '[DEDUPE] cmid=%d userid=%d  merged %d extra row(s) into id=%d',
                        $dupe->cmid,
                        $dupe->userid,
                        count($rows),
                        $keep->id
                    ));
                }
                if (!$dryrun) {
                    $transaction = $DB->start_delegated_transaction();
                    $keep->completeditems = json_encode(array_values($items));
                    $keep->completiondetails = json_encode(array_values($detailstrings));
                    $keep->completionpercentage = $maxpct;
                    $keep->xp = $maxxp;
                    $keep->timecompleted = $tcompleted;
                    \interactivevideo_util::write_owned_completion_fields($keep, [
                        'completeditems',
                        'completiondetails',
                        'completionpercentage',
                        'xp',
                        'timecompleted',
                    ]);
                    foreach ($rows as $extra) {
                        $DB->set_field('interactivevideo_log', 'completionid', $keep->id, ['completionid' => $extra->id]);
                        $DB->delete_records('interactivevideo_completion', ['id' => $extra->id]);
                    }
                    $transaction->allow_commit();

                    \interactivevideo_util::set_userprogress_cache($keep);
                }
                $summary['deduped'] += count($rows);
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
        }

        // Second pass: reconcile each completion against the log. Oracle's CONCAT takes exactly two
        // arguments, and the synthetic key was never read, so plain DISTINCT is both portable and cheaper.
        $pairsrecordset = $DB->get_recordset_sql(
            "SELECT DISTINCT cmid, userid
               FROM {interactivevideo_log}
               $where
           ORDER BY cmid, userid",
            $params
        );

        foreach ($pairsrecordset as $pair) {
            $summary['scanned']++;
            $userid = $pair->userid;
            $cmid = $pair->cmid;

            $lock = $dryrun ? false : \interactivevideo_util::get_completion_lock($cmid, $userid);
            if (!$dryrun && !$lock) {
                if ($report) {
                    $report(sprintf(
                        '[SKIP] cmid=%d userid=%d  busy, could not acquire lock — rerun to pick it up',
                        $cmid,
                        $userid
                    ));
                }
                continue;
            }
            try {
                /* Re-armed per learner. The completion read below is the one that matters most: a
                   replica reporting no row makes $createrecord true, and the insert that follows is
                   the duplicate this pass was written to clean up. */
                $pinreads();
                $logrows = $DB->get_records_sql(
                    "SELECT annotationid, MAX(timemodified) AS timemodified
                       FROM {interactivevideo_log}
                      WHERE userid = :userid AND cmid = :cmid
                   GROUP BY annotationid",
                    ['userid' => $userid, 'cmid' => $cmid]
                );
                if (empty($logrows)) {
                    continue;
                }
                $loggedids = array_keys($logrows);

                $record = $DB->get_record('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $userid]);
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

                $completeditems = json_decode($record->completeditems);
                if (!is_array($completeditems)) {
                    $completeditems = [];
                }
                $completedset = array_map('strval', $completeditems);

                $details = json_decode($record->completiondetails);
                if (!is_array($details)) {
                    $details = [];
                }
                $detailids = [];
                $liveddetailids = [];
                foreach ($details as $entry) {
                    $decoded = json_decode($entry);
                    if (isset($decoded->id)) {
                        $detailids[(string) $decoded->id] = true;
                        /* delete_completion_data() does not remove the detail when a teacher clears
                           one interaction for a learner: it replaces it with {id, deleted: true} and
                           takes the id out of completeditems. That tombstone is a record of the
                           deletion, not of a completion, so it must not read as evidence — the
                           learner reopening the interaction writes a resume-state log row, and the
                           id would go straight back into completeditems with the percentage behind
                           it, undoing the deletion the tombstone exists to remember. */
                        if (empty($decoded->deleted)) {
                            $liveddetailids[(string) $decoded->id] = true;
                        }
                    }
                }

                $completionitems = \interactivevideo_util::get_completion_items($cmid);

                $missing = [];
                foreach ($loggedids as $logid) {
                    $logid = (string) $logid;
                    /* interactivevideo_log is not only a completion journal. Content types store
                       per-user state in it for interactions that grade nothing — local_ivreaction
                       keeps one row per comment on an interaction whose hascompletion is 0 — and a
                       row there says nothing about completion. Promoting one put a phantom item into
                       completeditems for every learner who had ever commented. Nothing outside the
                       activity's own gradable interactions can be completed, so nothing else is
                       evidence of a completion. */
                    if (!isset($completionitems[$logid])) {
                        continue;
                    }
                    /* A live completion detail is the evidence. Without one, this row may just as
                       easily be the H5P resume state or the last PDF page, written while the
                       interaction was unfinished and carrying no sign of which it is. */
                    if (!$promotefromlogs && !isset($liveddetailids[$logid])) {
                        continue;
                    }
                    if (!in_array($logid, $completedset, true)) {
                        $completedset[] = $logid;
                        $missing[] = $logid;
                    }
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

                /* Nothing to record. The create path is included deliberately: once the rows above
                   have been filtered down to the activity's own gradable interactions, a learner can
                   reach here with log rows and no completion of any kind — someone who only ever
                   commented — and inserting an empty completion row for them records nothing that
                   get_or_create_completion would not make on demand. */
                if (empty($missing)) {
                    continue;
                }

                $percentage = \interactivevideo_util::calculate_completion_percentage(
                    $completedset,
                    $completionitems,
                    $record->completionpercentage
                );

                $decodeddetails = array_map(function ($entry) {
                    return json_decode($entry);
                }, $details);
                $record->xp = (int) round(
                    \mod_interactivevideo\report_helper::sum_earned_xp($decodeddetails, $completedset)
                );
                $record->completeditems = json_encode(array_values($completedset));
                $record->completiondetails = json_encode(array_values($details));
                $record->completionpercentage = $percentage;

                if ($report) {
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

                    if ($updatecompletionstate) {
                        if (!array_key_exists($cmid, $cmcache)) {
                            $cmcache[$cmid] = get_coursemodule_from_instance('interactivevideo', $cmid) ?: false;
                        }
                        $cm = $cmcache[$cmid];
                        if ($cm && $cm->completion == COMPLETION_TRACKING_AUTOMATIC) {
                            $course = (object) ['id' => $cm->course];
                            $completion = new completion_info($course);
                            /* The plugin's own reads inside the re-derivation defend themselves;
                               this re-arm is for core's read of course_modules_completion, and for
                               the backdate read below. */
                            $pinreads();
                            $completion->update_state($cm, null, $userid);
                            $summary['stateupdated']++;

                            if ($backdatecompletion) {
                                $tcomplete = (int) ($record->timecompleted ?? 0);
                                if ($tcomplete <= 0) {
                                    foreach ($details as $entry) {
                                        $decoded = json_decode($entry);
                                        if (isset($decoded->timecompleted) && $decoded->timecompleted > 0) {
                                            $tcomplete = max($tcomplete, (int) floor($decoded->timecompleted / 1000));
                                        }
                                    }
                                }
                                $cmc = $DB->get_record('course_modules_completion', [
                                    'coursemoduleid' => $cm->id,
                                    'userid' => $userid,
                                ]);
                                if (
                                    $cmc && $cmc->completionstate >= COMPLETION_COMPLETE
                                    && $tcomplete > 0 && $tcomplete < $cmc->timemodified
                                ) {
                                    $DB->set_field('course_modules_completion', 'timemodified', $tcomplete, ['id' => $cmc->id]);
                                    $summary['backdated']++;
                                }
                            }
                        }
                    }
                }

                if ($createrecord) {
                    $summary['created']++;
                }
                $summary['changed']++;
                $summary['addeditems'] += count($missing);
            } catch (\Throwable $e) {
                // Roll back before the release, for the reason given in the dedupe pass above.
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
        $pairsrecordset->close();

        return $summary;
    }
}
