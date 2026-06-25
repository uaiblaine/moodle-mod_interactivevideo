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
 * Utility functions for interactivevideo module
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class interactivevideo_util {
    /**
     * Get all interactions in one interactive video module.
     *
     * @param int $interactivevideo
     * @param int $contextid
     * @param bool $hascompletion
     * @return array
     */
    public static function get_items($interactivevideo, $contextid, $hascompletion = false) {
        global $DB, $PAGE;
        $PAGE->set_context(context::instance_by_id($contextid));
        $cache = cache::make('mod_interactivevideo', 'iv_items_by_cmid');
        $items = $cache->get($interactivevideo);
        if (!$items) {
            $items = $DB->get_records('interactivevideo_items', ['annotationid' => $interactivevideo]);
            $cache->set($interactivevideo, $items);
        }
        if ($hascompletion) {
            $items = (array) $items;
            $items = array_filter($items, function ($item) {
                return $item->hascompletion == 1;
            });
        }
        foreach ($items as $key => $item) {
            $items[$key]->formattedtitle = format_string($items[$key]->title);
        }
        return $items;
    }

    /**
     * Get one interaction by id.
     *
     * @param int $id
     * @param int $contextid
     * @return stdClass
     */
    public static function get_item($id, $contextid) {
        global $DB, $PAGE;
        $PAGE->set_context(context::instance_by_id($contextid));
        $record = $DB->get_record('interactivevideo_items', ['id' => $id]);
        $record->formattedtitle = format_string($record->title);
        return $record;
    }

    /**
     * Copy an interaction.
     *
     * @param int $id
     * @param int $contextid
     * @param float $timestamp
     * @return mixed
     */
    public static function copy_item($id, $contextid, $timestamp): mixed {
        global $DB, $CFG;
        $record = $DB->get_record('interactivevideo_items', ['id' => $id]);
        if ($timestamp == $record->timestamp) {
            $record->timestamp = $record->timestamp + 0.01; // Make sure the timestamp isn't the same.
        } else {
            $record->timestamp = $timestamp; // Put the new item at the current timestamp.
        }
        $record->title = $record->title . ' (' . get_string('copynoun', 'mod_interactivevideo') . ')';
        $record->id = $DB->insert_record('interactivevideo_items', $record);
        // Handle related files in item fileareas.
        require_once($CFG->libdir . '/filelib.php');
        $fs = get_file_storage();
        $contentfiles = $fs->get_area_files($contextid, 'mod_interactivevideo', 'content', $id, 'id ASC', false);
        $text1files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext1', $id, 'id ASC', false);
        $text2files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext2', $id, 'id ASC', false);
        $text3files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext3', $id, 'id ASC', false);

        // Merge the files.
        $files = array_merge($contentfiles, $text1files, $text2files, $text3files);
        foreach ($files as $file) {
            $filerecord = ['itemid' => $record->id];
            $fs->create_file_from_storedfile($filerecord, $file);
        }

        return self::get_item($record->id, $contextid);
    }

    /**
     * Format content.
     *
     * @param mixed $content
     * @param string $format
     * @param int $contextid
     * @return mixed
     */
    public static function format_content($content, $format, $contextid) {
        global $PAGE;
        $context = context::instance_by_id($contextid);
        $PAGE->set_context($context);
        return format_text($content, $format, [
            'noclean' => true,
            'overflowdiv' => false,
            'context' => $context,
            'trusttext' => true,
        ]);
    }

    /**
     * Get progress data per user.
     *
     * @param int $interactivevideo
     * @param int $userid
     * @param bool $preview
     * @return stdClass
     */
    public static function get_progress($interactivevideo, $userid, $preview = false) {
        global $DB;
        if ($userid == 1 || $preview || isguestuser()) {
            global $SESSION;
            $progress = isset($SESSION->ivprogress) ? $SESSION->ivprogress : null;
            if (!isset($progress)) {
                $SESSION->ivprogress = [];
            }
            if (isset($progress[$interactivevideo])) {
                return $progress[$interactivevideo];
            } else {
                $SESSION->ivprogress[$interactivevideo] = [
                    'cmid' => $interactivevideo,
                    'completeditems' => '',
                    'xp' => 0,
                    'completionid' => 0,
                    'completionpercentage' => 0,
                    'userid' => $userid,
                    'completiondetails' => '',
                ];
            }
            return $SESSION->ivprogress[$interactivevideo];
        }

        return self::get_or_create_completion($interactivevideo, $userid);
    }

    /**
     * Get the completion record for a user, creating it if it does not exist yet.
     *
     * The create path is serialised with a short lock per (cmid, userid) so two concurrent first-time
     * requests cannot insert duplicate rows. There is intentionally no UNIQUE index on (cmid, userid)
     * to avoid a heavy dedupe migration on large sites; reconcile_completion_from_log() merges any
     * residual duplicates. The common path (the record already exists) takes no lock and adds no cost.
     *
     * @param int $interactivevideo The interactive video instance id (completion.cmid).
     * @param int $userid The user id.
     * @return stdClass The completion record.
     */
    public static function get_or_create_completion($interactivevideo, $userid) {
        global $DB;
        $record = $DB->get_record('interactivevideo_completion', ['cmid' => $interactivevideo, 'userid' => $userid]);
        if ($record) {
            return $record;
        }
        // Serialise concurrent first-time creation per (cmid, userid) to avoid duplicate rows. The
        // holder only does a single insert, so contention is sub-second; the 5s ceiling is just a
        // safety cap. If the lock can't be acquired ($lock === false), we degrade to a best-effort
        // create — a rare duplicate is then resolved by reconcile_completion_from_log().
        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_interactivevideo_completion');
        $lock = $lockfactory->get_lock("completion_{$interactivevideo}_{$userid}", 5);
        try {
            // Re-check inside the lock: another request may have created it meanwhile.
            $record = $DB->get_record('interactivevideo_completion', ['cmid' => $interactivevideo, 'userid' => $userid]);
            if (!$record) {
                $record = new stdClass();
                $record->cmid = $interactivevideo;
                $record->userid = $userid;
                $record->timecreated = time();
                $record->timecompleted = 0;
                $record->completeditems = '[]';
                $record->completionpercentage = 0;
                $record->completiondetails = '[]';
                $record->id = $DB->insert_record('interactivevideo_completion', $record);
            }
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
        return $record;
    }

    /**
     * Save the progress of an interactive video for a user.
     *
     * @param int $interactivevideo The ID of the interactive video.
     * @param int $userid The ID of the user.
     * @param int $completeditems The number of completed items.
     * @param string $completiondetails JSON encoded string of completion details.
     * @param bool $markdone Whether to mark the item as done.
     * @param string $type The type of the interactive video.
     * @param string $details Additional details (optional).
     * @param int $completed Whether the interactive video is completed (optional, default is 0).
     * @param float $percentage The completion percentage (optional, default is 0).
     * @param float $grade The grade achieved (optional, default is 0).
     * @param int $gradeiteminstance The grade item instance (optional, default is 0).
     * @param int $xp The experience points earned (optional, default is 0).
     * @param bool $updatestate Whether to update the completion state (optional, default is true).
     * @param int $courseid The ID of the course (optional, default is 0).
     * @return stdClass The updated progress record.
     */
    public static function save_progress(
        $interactivevideo,
        $userid,
        $completeditems,
        $completiondetails,
        $markdone,
        $type,
        $details = '',
        $completed = 0,
        $percentage = 0,
        $grade = 0,
        $gradeiteminstance = 0,
        $xp = 0,
        $updatestate = true,
        $courseid = 0
    ) {
        global $DB, $CFG, $SESSION;
        // If guess user, save progress in the session; otherwise in the database.
        if ($userid == 1 || isguestuser()) {
            // First get the progress from the session.
            $progress = [
                'cmid' => $interactivevideo,
                'completeditems' => $completeditems,
                'completed' => $completed,
                'completionpercentage' => $percentage,
                'xp' => $xp,
                'userid' => $userid,
                'completionid' => 0,
            ];
            $currentprogress = $SESSION->ivprogress[$interactivevideo];
            if ($currentprogress) {
                $completion = json_decode($completiondetails);
                $cdetails = $currentprogress['completiondetails'];
                $cdetails = json_decode($cdetails);
                // Remove the detail item with the same id.
                $cdetails = array_filter($cdetails, function ($item) use ($completion) {
                    $item = json_decode($item);
                    return $item->id != $completion->id;
                });
                if ($markdone) {
                    $cdetails[] = $completiondetails;
                }
                $progress['completiondetails'] = json_encode($cdetails);
            }
            $SESSION->ivprogress[$interactivevideo] = $progress;
            return $SESSION->ivprogress[$interactivevideo];
        }
        $completion = json_decode($completiondetails);

        // Ensure the completion row exists (locked create path) before opening the transaction, so two
        // concurrent first-time requests cannot create duplicate rows.
        $record = self::get_or_create_completion($interactivevideo, $userid);

        // Keep the completion update and the log writes atomic so the two tables can never
        // diverge because of a partial failure.
        $transaction = $DB->start_delegated_transaction();

        // Merge completeditems server-side instead of overwriting with the client's full snapshot.
        // Overlapping/stale requests would otherwise drop previously-completed items from the
        // completion while their interactivevideo_log rows (written per-item below) survive,
        // leaving log entries with no matching completion. Mirrors the per-item completiondetails
        // and log handling: remove the toggled id, then re-add it when marking done.
        $completeditemsarr = json_decode($record->completeditems);
        if (!is_array($completeditemsarr)) {
            $completeditemsarr = [];
        }
        $toggledid = (string) $completion->id;
        $completeditemsarr = array_values(array_filter($completeditemsarr, function ($itemid) use ($toggledid) {
            return (string) $itemid !== $toggledid;
        }));
        if ($markdone) {
            $completeditemsarr[] = $toggledid;
        }
        $record->completeditems = json_encode($completeditemsarr);

        $record->timecompleted = $completed ? time() : 0;
        $cdetails = json_decode($record->completiondetails);
        if (!is_array($cdetails)) {
            $cdetails = [];
        }
        // Remove the detail item with the same id.
        $cdetails = array_filter($cdetails, function ($item) use ($completion) {
            $item = json_decode($item);
            return $item->id != $completion->id;
        });
        if ($markdone) {
            $cdetails[] = $completiondetails;
        }
        $cdetails = array_values($cdetails);
        $record->completiondetails = json_encode($cdetails);

        // Recompute xp and completionpercentage from the server-authoritative state so they stay
        // consistent with completeditems even when a stale/concurrent request sent mismatched values.
        // xp is summed from the merged completion details (each completed item carries its earned xp,
        // honouring any teacher override and excluding soft-deleted entries, via sum_earned_xp). The
        // gradable-item denominator is taken from the client's own self-consistent (count, percentage)
        // pair, where percentage = count / gradable * 100, so the gradable count is invariant and
        // cancels out when rescaling to the authoritative count (no extra query on the common path).
        $decodeddetails = array_map(function ($entry) {
            return json_decode($entry);
        }, $cdetails);
        $earnedxp = \mod_interactivevideo\report_helper::sum_earned_xp($decodeddetails, $completeditemsarr);
        $record->xp = (int) round($earnedxp);

        $servercount = count($completeditemsarr);
        $clientitems = json_decode($completeditems);
        $clientcount = is_array($clientitems) ? count($clientitems) : 0;
        if ($servercount === 0) {
            $record->completionpercentage = 0;
        } else if ($clientcount > 0 && $percentage > 0 && is_finite((float) $percentage)) {
            $record->completionpercentage = min(100, (int) round($percentage * $servercount / $clientcount));
        } else {
            // Rare fallback (e.g. empty client snapshot): count gradable items once.
            $gradable = $DB->count_records('interactivevideo_items', [
                'annotationid' => $interactivevideo,
                'hascompletion' => 1,
            ]);
            $record->completionpercentage = $gradable > 0 ? min(100, (int) round($servercount / $gradable * 100)) : 0;
        }

        $DB->update_record('interactivevideo_completion', $record);

        // Add/delete details to interactivevideo_log table.
        if ($completion->hasDetails) { // We don't want to query the database if there is no details.
            if (!$markdone) {
                $DB->delete_records_select('interactivevideo_log', "annotationid = :annotationid AND userid = :userid", [
                    'annotationid' => $completion->id,
                    'userid' => $userid,
                ]);
            } else {
                // Check if the log already exists.
                $existing = $DB->get_record('interactivevideo_log', [
                    'annotationid' => $completion->id,
                    'userid' => $userid,
                    'completionid' => $record->id,
                ]);
                if (!$existing) {
                    $log = new stdClass();
                    $log->userid = $userid;
                    $log->cmid = $interactivevideo;
                    $log->char1 = $type;
                    $log->annotationid = $completion->id;
                    $log->timecreated = time();
                    $log->text1 = $details;
                    $log->timemodified = time();
                    $log->completionid = $record->id;  // Store the completion id.
                    $DB->insert_record('interactivevideo_log', $log);
                } else {
                    $existing->text1 = $details;
                    $existing->timemodified = time();
                    $existing->completionid = $record->id;  // Store the completion id.
                    $DB->update_record('interactivevideo_log', $existing);
                }
            }
        }

        $transaction->allow_commit();

        // Update grade.
        if ($gradeiteminstance > 0) {
            require_once($CFG->libdir . '/gradelib.php');
            // Rescale the grade to the server-authoritative xp so the gradebook stays consistent with
            // the stored xp. grademax/totalxp is invariant, so grade = clientgrade * serverxp / clientxp.
            if ($xp > 0) {
                $grade = $grade * $earnedxp / $xp;
            }
            $gradeitem = new stdClass();
            $gradeitem->userid = $userid;
            $gradeitem->rawgrade = $grade;
            if ($grade <= 0) {
                $gradeitem->rawgrade = null;
            }
            grade_update('mod/interactivevideo', $courseid, 'mod', 'interactivevideo', $gradeiteminstance, 0, $gradeitem);

            $record->grade = $grade;
            $record->gradeiteminstance = $gradeiteminstance;
            $record->gradeitem = $gradeitem;
        }

        // Update completion state.
        if ($updatestate) {
            $cm = get_coursemodule_from_instance('interactivevideo', $interactivevideo);
            if ($cm->completion > 1) {
                require_once($CFG->libdir . '/completionlib.php');
                $course = new stdClass();
                $course->id = $courseid;
                $completion = new completion_info($course);
                $completion->update_state($cm);
                $record->overallcomplete = $completion->internal_get_state($cm, $userid, null);
            }
        }

        return $record;
    }

    /**
     * Reconcile interactivevideo_completion records against interactivevideo_log.
     *
     * A surviving log row means the item is currently completed (mark-undone deletes the log
     * row), so any annotation id present in the log for a user/instance must appear in the
     * matching completion's completeditems. This rebuilds completeditems/completiondetails and
     * recomputes completionpercentage for records that drifted (e.g. from a historic race where
     * a stale client snapshot overwrote the completion). It is idempotent.
     *
     * @param int $cmidfilter Limit to a single interactive video instance (0 = all).
     * @param bool $dryrun When true, compute changes without writing them.
     * @param callable|null $report Optional callback invoked as $report(string $message) per changed record.
     * @param bool $updatecompletionstate When true, also refresh the core activity completion state
     *             (course_modules_completion) for affected users with automatic completion tracking.
     *             This can trigger completion events/notifications, so it is opt-in.
     * @param bool $backdatecompletion When true (and $updatecompletionstate is on), backdate the activity
     *             completion timestamp (course_modules_completion.timemodified) to the historical
     *             completion instant instead of leaving the reconcile run time. Uses the plugin's recorded
     *             timecompleted, else the latest counted item-completion time. Only the activity row is
     *             backdated; course-level aggregation and events still use the current time.
     * @return array Summary keys: scanned, changed, created, addeditems, deduped, stateupdated, backdated.
     */
    public static function reconcile_completion_from_log(
        $cmidfilter = 0,
        $dryrun = false,
        ?callable $report = null,
        $updatecompletionstate = false,
        $backdatecompletion = false
    ) {
        global $DB, $CFG;

        if ($updatecompletionstate) {
            require_once($CFG->libdir . '/completionlib.php');
        }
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

        // First pass: merge duplicate completion rows for the same (cmid, userid). These can arise from
        // a concurrent first-time create (there is intentionally no UNIQUE index on (cmid, userid) to
        // avoid a heavy migration on large sites). Keep the lowest id, union completeditems and
        // completiondetails, repoint the logs, and delete the extras. On large sites, scope this with
        // the cmid filter to keep the grouping cheap.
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
            $rows = $DB->get_records(
                'interactivevideo_completion',
                ['cmid' => $dupe->cmid, 'userid' => $dupe->userid],
                'id ASC'
            );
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
            $maxxp = (int) $keep->xp;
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
                $maxxp = max($maxxp, (int) $extra->xp);
                if ($extra->timecompleted > 0) {
                    $tcompleted = $tcompleted > 0
                        ? min($tcompleted, (int) $extra->timecompleted)
                        : (int) $extra->timecompleted;
                }
            }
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
                $DB->update_record('interactivevideo_completion', $keep);
                foreach ($rows as $extra) {
                    $DB->set_field('interactivevideo_log', 'completionid', $keep->id, ['completionid' => $extra->id]);
                    $DB->delete_records('interactivevideo_completion', ['id' => $extra->id]);
                }
                $transaction->allow_commit();
            }
            $summary['deduped'] += count($rows);
        }

        // Second pass: reconcile each completion against the log.
        $pairs = $DB->get_records_sql(
            "SELECT DISTINCT userid, cmid
               FROM {interactivevideo_log}
               $where
           ORDER BY cmid, userid",
            $params
        );

        foreach ($pairs as $pair) {
            $summary['scanned']++;
            $userid = $pair->userid;
            $cmid = $pair->cmid;

            // A surviving log row implies the item is currently completed. Fetch the latest
            // timemodified per annotation in a single query (used for synthesised detail timestamps).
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
                // Orphaned logs without a completion row: create one so the data is consistent.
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
            // Index existing detail entries by their item id.
            $detailids = [];
            foreach ($details as $entry) {
                $decoded = json_decode($entry);
                if (isset($decoded->id)) {
                    $detailids[(string) $decoded->id] = true;
                }
            }

            $missing = [];
            foreach ($loggedids as $logid) {
                $logid = (string) $logid;
                if (!in_array($logid, $completedset, true)) {
                    $completedset[] = $logid;
                    $missing[] = $logid;
                }
                // Ensure a (best-effort) detail entry exists so reports do not break.
                if (!isset($detailids[$logid])) {
                    $logtimemodified = isset($logrows[$logid]) ? (int) $logrows[$logid]->timemodified : 0;
                    $timecompleted = $logtimemodified ? ($logtimemodified * 1000) : (time() * 1000);
                    $details[] = json_encode([
                        'id' => (int) $logid,
                        'hasDetails' => true,
                        'timecompleted' => $timecompleted,
                    ]);
                    $detailids[$logid] = true;
                }
            }

            if (empty($missing) && !$createrecord) {
                continue; // Already consistent.
            }

            // Recompute the raw completion percentage from gradable items.
            $gradable = $DB->count_records('interactivevideo_items', ['annotationid' => $cmid, 'hascompletion' => 1]);
            $percentage = $gradable > 0 ? (int) round((count($completedset) / $gradable) * 100) : 0;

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
                    $DB->update_record('interactivevideo_completion', $record);
                }
                // Point any logs with a missing/mismatched completionid at this completion.
                $DB->execute(
                    'UPDATE {interactivevideo_log}
                        SET completionid = :completionid
                      WHERE userid = :userid AND cmid = :cmid
                        AND (completionid IS NULL OR completionid <> :completionid2)',
                    ['completionid' => $record->id, 'userid' => $userid, 'cmid' => $cmid, 'completionid2' => $record->id]
                );
                $transaction->allow_commit();

                // Optionally refresh the core activity completion state so course_modules_completion
                // reflects the rebuilt completeditems. Done after commit (it writes/raises events).
                if ($updatecompletionstate) {
                    if (!array_key_exists($cmid, $cmcache)) {
                        $cmcache[$cmid] = get_coursemodule_from_instance('interactivevideo', $cmid) ?: false;
                    }
                    $cm = $cmcache[$cmid];
                    if ($cm && $cm->completion == COMPLETION_TRACKING_AUTOMATIC) {
                        $course = (object) ['id' => $cm->course];
                        $completion = new completion_info($course);
                        $completion->update_state($cm, null, $userid);
                        $summary['stateupdated']++;

                        if ($backdatecompletion) {
                            // Historical completion instant: the plugin's recorded timecompleted, else the
                            // latest counted item-completion time (completiondetails stores it in ms).
                            $tcomplete = (int) ($record->timecompleted ?? 0);
                            if ($tcomplete <= 0) {
                                foreach ($details as $entry) {
                                    $decoded = json_decode($entry);
                                    if (isset($decoded->timecompleted) && $decoded->timecompleted > 0) {
                                        $tcomplete = max($tcomplete, (int) floor($decoded->timecompleted / 1000));
                                    }
                                }
                            }
                            // Only move the activity completion date earlier, and only when actually complete.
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
        }

        return $summary;
    }

    /**
     * Get completion data by group for report.
     *
     * @param int $interactivevideo
     * @param int $group
     * @param int $contextid
     * @param int $courseid
     * @return array
     */
    public static function get_report_data_by_group($interactivevideo, $group, $contextid, $courseid = 0) {
        global $DB, $OUTPUT, $PAGE, $CFG;
        require_once($CFG->dirroot . '/user/profile/lib.php');
        require_once($CFG->dirroot . '/user/lib.php');
        $context = \context::instance_by_id($contextid);
        $PAGE->set_context($context);

        if (!$courseid) {
            $cm = get_coursemodule_from_instance('interactivevideo', $interactivevideo);
            $courseid = $cm->course;
        }
        $coursecontext = \context_course::instance($courseid);

        // Prepare user fields using the modern Moodle API.
        $identityfields = get_config('mod_interactivevideo', 'reportfields');
        $extrafields = !empty($identityfields) ? explode(',', $identityfields) : [];
        $extrafields = array_map('strtolower', $extrafields);

        // Fetch custom field metadata once to avoid N+1 queries.
        $customfieldmetadata = [];
        if (!empty($extrafields)) {
            $customfieldshortnames = [];
            foreach ($extrafields as $field) {
                if (strpos($field, 'profile_field_') === 0) {
                    $customfieldshortnames[] = str_replace('profile_field_', '', $field);
                }
            }
            if (!empty($customfieldshortnames)) {
                [$insql, $inparams] = $DB->get_in_or_equal($customfieldshortnames, SQL_PARAMS_NAMED);
                $customfieldmetadata = $DB->get_records_select(
                    'user_info_field',
                    "shortname $insql",
                    $inparams,
                    '',
                    'shortname, datatype as type, id'
                );
                $customfieldmetadata = array_change_key_case($customfieldmetadata, CASE_LOWER);
            }
        }

        // Pre-instantiate field objects and prepare mapping to avoid overhead inside the student loop.
        $fieldobjects = [];
        $customfieldmap = [];
        foreach ($extrafields as $field) {
            if (strpos($field, 'profile_field_') === 0) {
                $shortname = str_replace('profile_field_', '', $field);
                $metadata = $customfieldmetadata[$shortname] ?? null;
                if ($metadata) {
                    if (!isset($fieldobjects[$metadata->id])) {
                        require_once($CFG->dirroot . '/user/profile/field/' . $metadata->type . '/field.class.php');
                        $classname = 'profile_field_' . $metadata->type;
                        $fieldobjects[$metadata->id] = new $classname($metadata->id);
                    }
                    $customfieldmap[$field] = [
                        'shortname' => $shortname,
                        'type' => $metadata->type,
                        'id' => $metadata->id,
                        'lowercased' => strtolower($field),
                    ];
                }
            }
        }

        // We use for_userpic() as a base and add identity fields.
        $userfields = \core_user\fields::for_userpic()->with_identity($context)->including(...$extrafields);
        $fieldsql = $userfields->get_sql('u', true, '', '', false);

        // Graded roles.
        $roles = get_config('core', 'gradebookroles');
        if (empty($roles)) {
            return [];
        }
        [$inparams, $inparamsvalues] = $DB->get_in_or_equal(explode(',', $roles), SQL_PARAMS_NAMED);

        if ($group == 0) {
            // Get all enrolled users (student only).
            $sql = "SELECT {$fieldsql->selects}, ac.timecompleted, ac.timecreated,
                           ac.completionpercentage, ac.completeditems, ac.xp, ac.completiondetails, ac.id as completionid
                    FROM {user} u
                    {$fieldsql->joins}
                    LEFT JOIN {interactivevideo_completion} ac ON ac.userid = u.id AND ac.cmid = :cmid
                    WHERE u.id IN (SELECT userid FROM {role_assignments} WHERE contextid = :coursecontextid AND roleid $inparams)
                    ORDER BY u.lastname, u.firstname";
            $params = array_merge(
                $fieldsql->params,
                ['cmid' => $interactivevideo, 'coursecontextid' => $coursecontext->id],
                $inparamsvalues
            );
        } else {
            // Get users in group (student only).
            $sql = "SELECT {$fieldsql->selects}, ac.timecompleted, ac.timecreated,
                           ac.completionpercentage, ac.completeditems, ac.xp, ac.completiondetails, ac.id as completionid
                    FROM {user} u
                    {$fieldsql->joins}
                    LEFT JOIN {interactivevideo_completion} ac ON ac.userid = u.id AND ac.cmid = :cmid
                    WHERE u.id IN (SELECT userid FROM {groups_members} WHERE groupid = :groupid)
                    AND u.id IN (SELECT userid FROM {role_assignments} WHERE contextid = :coursecontextid AND roleid $inparams)
                    ORDER BY u.lastname, u.firstname";
            $params = array_merge(
                $fieldsql->params,
                ['cmid' => $interactivevideo, 'groupid' => $group, 'coursecontextid' => $coursecontext->id],
                $inparamsvalues
            );
        }

        $records = [];
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $record) {
            // Render the photo of the user.
            $userpic = new \user_picture($record);
            $userpic->link = false;
            $userpic->includefullname = true;
            $record->pictureonly = $OUTPUT->render($userpic);
            $userpic->courseid = $courseid;
            $userpic->link = true;
            $userpic->popup = true;
            $record->picture = $OUTPUT->render($userpic);
            $record->fullname = fullname($record);

            // Handle custom fields efficiently using the pre-calculated map.
            $record->customfields = [];
            foreach ($customfieldmap as $info) {
                $field = $info['lowercased'];
                if (isset($record->{$field})) {
                    $fieldobj = $fieldobjects[$info['id']];
                    $fieldobj->data = $record->{$field};
                    $formatted = $fieldobj->display_data();

                    $record->customfields[] = [
                        'shortname' => $info['shortname'],
                        'type' => $info['type'],
                        'value' => $record->{$field}, // Raw value.
                        'formatted' => $formatted,
                    ];
                } else {
                    $record->{$field} = '';
                }
            }

            $records[$record->id] = $record;
        }
        $rs->close();

        return $records;
    }

    /**
     * Get all activity types.
     *
     * @param bool $fromview from view.php
     * @return array
     */
    public static function get_all_activitytypes($fromview = false) {
        $subplugins = get_config('mod_interactivevideo', 'enablecontenttypes');
        $subplugins = explode(',', $subplugins);
        // If fromview, make sure to include ivplugin_chapter.
        if ($fromview && !in_array('ivplugin_chapter', $subplugins)) {
            $subplugins[] = 'ivplugin_chapter';
        }
        $subplugins = array_map(function ($subplugin) {
            return [
                'name' => $subplugin,
                'custom' => strpos($subplugin, 'ivplugin_') === false,
                'class' => $subplugin . '\\main',
            ];
        }, $subplugins);

        $contentoptions = [];

        foreach ($subplugins as $subplugin) {
            $class = $subplugin['class'];

            if (!class_exists($class)) {
                continue;
            }

            $contenttype = new $class();
            if ($contenttype && $contenttype->can_used() && $contenttype->get_property()) {
                $properties = $contenttype->get_property();
                if (
                    !isset($properties['name']) || !isset($properties['class'])
                    || !isset($properties['amdmodule']) || !isset($properties['form'])
                ) {
                    continue;
                }
                if (!isset($properties['hascompletion'])) {
                    $properties['hascompletion'] = false;
                }
                if (!isset($properties['hastimestamp'])) {
                    $properties['hastimestamp'] = true;
                }
                if (!isset($properties['allowmultiple'])) {
                    $properties['allowmultiple'] = true;
                }
                if (!isset($properties['icon'])) {
                    $properties['icon'] = 'bi bi-cursor';
                }
                if (!isset($properties['title'])) {
                    $properties['title'] = get_string('unknowncontenttype', 'mod_interactivevideo');
                }
                if (!isset($properties['description'])) {
                    $properties['description'] = '';
                }
                if (!isset($properties['stringcomponent'])) {
                    $properties['stringcomponent'] = $subplugin['name'];
                }
                if (!isset($properties['initonreport'])) {
                    $properties['initonreport'] = false;
                }
                if (!isset($properties['preloadstrings'])) {
                    $properties['preloadstrings'] = true;
                }
                if ($fromview) { // Remove unneeded properties.
                    unset($properties['form']);
                    unset($properties['description']);
                    unset($properties['stringcomponent']);
                    unset($properties['initonreport']);
                    unset($properties['author']);
                    unset($properties['tutorial']);
                    unset($properties['pro']);
                }
                $contentoptions[] = $properties;
            }
        }

        // Make sure contentTypes do not have the same name key.
        $contentoptions = array_values(array_column($contentoptions, null, 'name'));
        return $contentoptions;
    }

    /**
     * Get activity types that have a specific property.
     *
     * @param string $propertyname The property to filter activity types by.
     * @param string $propertyvalue The value of the property.
     * @return array The filtered activity types.
     */
    public static function get_activitytypes_by_property($propertyname, $propertyvalue = true) {
        $alltypes = self::get_all_activitytypes();
        $activitytypes = [];
        foreach ($alltypes as $type) {
            if (isset($type[$propertyname]) && $type[$propertyname] == $propertyvalue) {
                $activitytypes[] = $type;
            }
        }
        return $activitytypes;
    }

    /**
     * Quick edit field.
     *
     * @param int $id
     * @param string $field
     * @param string $value
     * @param int $contextid
     * @param int $draftitemid
     * @return stdClass
     */
    public static function quick_edit_field($id, $field, $value, $contextid, $draftitemid = 0) {
        global $DB, $PAGE, $CFG;
        $context = \context::instance_by_id($contextid);
        $PAGE->set_context($context);
        if ($field == 'content') { // Inline annnotation contenttype.
            require_once($CFG->libdir . '/filelib.php');
            // Delete the old files before saving the new files.
            $fs = get_file_storage();
            $fs->delete_area_files($context->id, 'mod_interactivevideo', 'content', $id);
            if (!$draftitemid) {
                $draftitemid = file_get_submitted_draft_itemid('content');
            }
            $postvalue = file_save_draft_area_files(
                $draftitemid,
                $contextid,
                'mod_interactivevideo',
                'content',
                $id,
                [
                    'maxfiles' => -1,
                    'maxbytes' => 0,
                    'trusttext' => true,
                    'noclean' => true, // Don't clean the text, keep it as it is.
                    'context' => $context,
                ],
                $value
            );

            // Remove orphaned files.
            self::file_remove_editor_orphaned_files($draftitemid, $value);
            $value = $postvalue;
        }
        $DB->set_field('interactivevideo_items', $field, $value, ['id' => $id]);
        $record = $DB->get_record('interactivevideo_items', ['id' => $id]);
        $record->formattedtitle = format_string($record->title);
        return $record;
    }

    /**
     * Remove orphaned files.
     *
     * @param int $draftid
     * @param string $text
     * @return void
     */
    public static function file_remove_editor_orphaned_files($draftid, $text) {
        global $CFG, $USER;
        // Find those draft files included in the text, and generate their hashes.
        $context = context_user::instance($USER->id);
        $baseurl = $CFG->wwwroot . '/draftfile.php/' . $context->id . '/user/draft/' . $draftid . '/';
        $pattern = "/" . preg_quote($baseurl, '/') . "(.+?)[\?\"'<>\s:\\\\]/";
        preg_match_all($pattern, $text, $matches);
        $usedfilehashes = [];
        foreach ($matches[1] as $matchedfilename) {
            $matchedfilename = urldecode($matchedfilename);
            $usedfilehashes[] = \file_storage::get_pathname_hash(
                $context->id,
                'user',
                'draft',
                $draftid,
                '/',
                $matchedfilename
            );
        }

        // Now, compare the hashes of all draft files, and remove those which don't match used files.
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'user', 'draft', $draftid, 'id', false);
        foreach ($files as $file) {
            $tmphash = $file->get_pathnamehash();
            if (!in_array($tmphash, $usedfilehashes)) {
                $file->delete();
            }
        }
    }

    /**
     * Save log.
     *
     * @param int $userid
     * @param int $annotationid
     * @param int $cmid
     * @param string $data
     * @param int $contextid
     * @param int $replace
     * @return mixed $record
     */
    public static function save_log($userid, $annotationid, $cmid, $data, $contextid, $replace) {
        global $DB;
        $record = json_decode($data);
        $record->userid = $userid;
        $record->annotationid = $annotationid;
        $record->cmid = $cmid;
        $record->timecreated = time();
        $record->timemodified = time();
        if ($replace) {
            $existingrecord = $DB->get_record('interactivevideo_log', ['userid' => $userid, 'annotationid' => $annotationid]);
            if ($existingrecord) {
                $record->id = $existingrecord->id;
                $record->timemodified = time();
                $DB->update_record('interactivevideo_log', $record);
            } else {
                $record->id = $DB->insert_record('interactivevideo_log', $record);
            }
        } else {
            $record->id = $DB->insert_record('interactivevideo_log', $record);
        }
        $record->formattedtimecreated = userdate($record->timecreated, get_string('strftimedatetime'));
        $record->formattedtimemodified = userdate($record->timemodified, get_string('strftimedatetime'));

        return $record;
    }

    /**
     * Encodes the given text.
     *
     * This function takes a string of text and applies encoding to it.
     *
     * @param string $text The text to be encoded.
     * @return string The encoded text.
     */
    public static function encode_text($text) {
        $search = '/@@ANNOID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return $matches[1];
        }, $text);

        $search = '/@@INSTANCEID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return $matches[1];
        }, $text);

        $search = '/@@CMID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return $matches[1];
        }, $text);

        $search = '/@@COURSEID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return $matches[1];
        }, $text);

        return $text;
    }

    /**
     * Remap @@ANNOID# placeholders using an old-id => new-id map.
     *
     * @param string|null $text The text to remap.
     * @param array $annotationidmap Old annotation item id => new annotation item id.
     * @return string|null
     */
    public static function remap_annotation_placeholders($text, array $annotationidmap) {
        if ($text === null || $text === '') {
            return $text;
        }

        $search = '/@@ANNOID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) use ($annotationidmap) {
            $oldid = (int) $matches[1];
            if (isset($annotationidmap[$oldid])) {
                return '@@ANNOID#' . $annotationidmap[$oldid];
            }
            return $matches[0];
        }, $text);

        return $text;
    }

    /**
     * Remap @@ANNOID# placeholders in all text fields on an interaction item.
     *
     * @param stdClass $item The interaction item record.
     * @param array $annotationidmap Old annotation item id => new annotation item id.
     * @return stdClass
     */
    public static function remap_item_placeholders($item, array $annotationidmap) {
        foreach (['content', 'advanced', 'text1', 'text2', 'text3', 'char1', 'char2', 'char3'] as $field) {
            if (!empty($item->$field)) {
                $item->$field = self::remap_annotation_placeholders($item->$field, $annotationidmap);
            }
        }
        return $item;
    }

    /**
     * Processes the given text within a specific context.
     *
     * @param string $text The text to be processed.
     * @param int $contextid The ID of the context in which the text is being processed.
     * @param string $field The field associated with the text.
     * @param int $id The ID related to the text processing.
     *
     * @return string The processed text.
     */
    public static function process_text($text, $contextid, $field, $id) {
        if (!$text) {
            return $text;
        }
        $text = file_rewrite_pluginfile_urls(
            str_replace('\\/', '/', $text),
            'pluginfile.php',
            $contextid,
            'mod_interactivevideo',
            $field,
            $id
        );
        $text = self::encode_text($text);
        return $text;
    }

    /**
     * Get log.
     *
     * @param int $userid
     * @param int $cmid
     * @param int $annotationid
     * @param int $contextid
     * @return stdClass
     */
    public static function get_log($userid, $cmid, $annotationid, $contextid) {
        global $DB, $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $record = $DB->get_record('interactivevideo_log', ['userid' => $userid, 'cmid' => $cmid, 'annotationid' => $annotationid]);
        if ($record) {
            $record->text1 = self::process_text($record->text1, $contextid, 'text1', $record->id);
            $record->text2 = self::process_text($record->text2, $contextid, 'text2', $record->id);
            $record->text3 = self::process_text($record->text3, $contextid, 'text3', $record->id);
        }
        return $record;
    }

    /**
     * Get logs by userids.
     *
     * @param array $userids
     * @param int $annotationid
     * @param int $contextid
     * @param string $type
     * @param int $cmid
     * @return array
     */
    public static function get_logs_by_userids($userids, $annotationid, $contextid, $type, $cmid) {
        global $DB, $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $inparams = $DB->get_in_or_equal($userids)[1];
        $inparams = implode(',', $inparams);
        $where = '';
        if ($annotationid != 0) {
            $where = "annotationid = ? ";
        }
        if ($type) {
            $where .= "char1 = ? AND cmid = ?";
        }
        $sql = "SELECT * FROM {interactivevideo_log} WHERE {$where} AND userid IN ($inparams) ORDER BY
        timecreated DESC";
        $params = [];
        if ($annotationid != 0) {
            $params[] = $annotationid;
        }
        if ($type) {
            $params[] = $type;
            $params[] = $cmid;
        }
        $records = $DB->get_records_sql($sql, $params);
        foreach ($records as $record) {
            $record->formattedtimecreated = userdate($record->timecreated, get_string('strftimedatetime'));
            $record->formattedtimemodified = userdate($record->timemodified, get_string('strftimedatetime'));
            $record->text1 = self::process_text($record->text1, $contextid, 'text1', $record->id);
            $record->text2 = self::process_text($record->text2, $contextid, 'text2', $record->id);
            $record->text3 = self::process_text($record->text3, $contextid, 'text3', $record->id);
        }
        return array_values($records);
    }

    /**
     * Get taught courses
     * @param int $userid
     */
    public static function get_taught_courses($userid) {
        global $DB, $PAGE, $USER;
        if (!$userid) {
            $userid = $USER->id;
        }
        $PAGE->set_context(\context_system::instance());
        // Get all courses where the user is a teacher.
        $sql = "SELECT c.id, c.fullname, c.shortname FROM {course} c
                JOIN {context} ctx ON c.id = ctx.instanceid AND ctx.contextlevel = 50
                JOIN {role_assignments} ra ON ra.contextid = ctx.id
                JOIN {role} r ON ra.roleid = r.id
                WHERE ra.userid = :userid AND r.shortname = 'editingteacher'";
        if (is_siteadmin($userid)) {
            $sql = "SELECT c.id, c.fullname, c.shortname FROM {course} c WHERE c.id > 1 ORDER BY c.fullname ASC";
        }
        $courses = $DB->get_records_sql($sql, ['userid' => $userid]);
        if (!$courses) {
            return [];
        }
        // Format string on fullname.
        $courses = array_map(function ($course) {
            $course->fullname = format_string($course->fullname);
            return $course;
        }, $courses);

        return array_values($courses);
    }

    /**
     * Retrieves the course module by course ID.
     *
     * @param int $courseid The ID of the course.
     * @return array The course modules.
     */
    public static function get_cm_by_courseid($courseid) {
        global $DB, $PAGE;
        $PAGE->set_context(context_system::instance());
        $cms = get_fast_modinfo($courseid);
        $cms = $cms->get_cms();
        // Filter out the interactivevideo modules.
        $cms = array_filter($cms, function ($cm) {
            return $cm->modname == 'interactivevideo';
        });
        if (!$cms) {
            return [];
        }
        $cms = array_map(function ($cm) {
            $newcm = new stdClass();
            $newcm->name = format_string($cm->get_name());
            $newcm->id = $cm->instance;
            return $newcm;
        }, $cms);
        // Sort the array by name.
        usort($cms, function ($a, $b) {
            return strcmp($a->name, $b->name);
        });
        return $cms;
    }

    /**
     * Get annotations by course
     * @param int $courseid
     */
    public static function get_annotations_by_course($courseid) {
        global $DB;
        $sql = "SELECT * FROM {interactivevideo_items} WHERE courseid = :courseid";
        return $DB->get_records_sql($sql, ['courseid' => $courseid]);
    }

    /**
     * Import annotations
     * @param int $fromcourse
     * @param int $tocourse
     * @param int $module
     * @param int $fromcm
     * @param int $tocm
     * @param array $annotations
     * @param int $contextid
     */
    public static function import_annotations($fromcourse, $tocourse, $module, $fromcm, $tocm, $annotations, $contextid) {
        global $DB, $PAGE;
        // Get the old context from cmid field.
        $annotation = (object) $annotations[0];
        $oldcontextid = $annotation->contextid;
        $PAGE->set_context(context::instance_by_id($contextid));
        $copied = [];
        $idmap = [];
        foreach ($annotations as $annotation) {
            $annotation = (object) $annotation;
            $annotation->courseid = $tocourse;
            $annotation->annotationid = $tocm;
            $annotation->cmid = $module;
            $annotation->oldid = $annotation->id;
            $annotation->id = null;
            $annotation->timecreated = time();
            $annotation->timemodified = time();
            $annotation->contextid = $contextid;
            $annotation->id = $DB->insert_record('interactivevideo_items', $annotation);
            $idmap[(int) $annotation->oldid] = (int) $annotation->id;
            $prop = json_decode($annotation->prop);
            $class = $prop->class;
            if (class_exists($class)) {
                $contenttype = new $class($annotation);
                $annotation = $contenttype->copy($fromcourse, $tocourse, $fromcm, $tocm, $annotation, $oldcontextid);
            }
            $annotation->formattedtitle = format_string($annotation->title);
            $copied[] = $annotation;
        }

        if (count($idmap) > 1) {
            foreach ($idmap as $newid) {
                $item = $DB->get_record('interactivevideo_items', ['id' => $newid], '*', MUST_EXIST);
                $item = self::remap_item_placeholders($item, $idmap);
                $DB->update_record('interactivevideo_items', $item);
            }
        }

        return $copied;
    }


    /**
     * Get completion information for a course module.
     *
     * @param int $cmid The course module ID.
     * @param int $userid The user ID.
     * @param int $courseid The course ID.
     * @param int $contextid The context ID.
     * @return array The completion information.
     */
    public static function get_cm_completion($cmid, $userid, $courseid, $contextid) {
        global $OUTPUT, $CFG, $PAGE, $USER, $DB;
        if (!$userid || $userid == 0) {
            $userid = $USER->id;
        }
        $context = \context::instance_by_id($contextid);
        $PAGE->set_context($context);
        // Get completion information.
        $completion = '';
        $cminfo = get_fast_modinfo($courseid);
        $cm = $cminfo->get_cm($cmid);

        if (!$cm) {
            return [];
        }

        if ($cm->completion == COMPLETION_TRACKING_NONE) {
            return [
                'overallcompletion' => 0,
                'completion' => '',
            ];
        }

        $completiondetails = \core_completion\cm_completion_details::get_instance($cm, $userid);
        $response = [
            'overallcompletion' => $completiondetails->get_overall_completion() == COMPLETION_COMPLETE ? 1 : 0,
        ];

        // If moodle version is 4.4 or below, use a different completion information.
        if ($CFG->branch < 404) {
            $completion = $OUTPUT->activity_information($cm, $completiondetails, []);
            $response['completion'] = $completion;
        } else {
            $activitycompletion = new \core_course\output\activity_completion($cm, $completiondetails);
            $output = $PAGE->get_renderer('core');
            $activitycompletiondata = (array) $activitycompletion->export_for_template($output);
            if ($activitycompletiondata["hascompletion"]) {
                $completion = $OUTPUT->render_from_template('core_course/activity_info', $activitycompletiondata);
                $response['completion'] = $completion;
            }
        }
        return $response;
    }

    /**
     * Delete progress by ID.
     *
     * @param int $contextid The context ID.
     * @param int $recordid The record ID.
     * @param int $courseid The course ID.
     * @param int $cmid The course module ID.
     * @return string The result of the deletion.
     */
    public static function delete_progress_by_id($contextid, $recordid, $courseid, $cmid) {
        global $DB, $CFG;
        // Delete completion record.
        $DB->delete_records('interactivevideo_completion', ['id' => $recordid]);
        // Delete logs.
        $logs = $DB->get_records('interactivevideo_log', ['completionid' => $recordid], 'id', 'id, userid');
        // Delete associated files.
        if ($logs) {
            $fs = get_file_storage();
            foreach ($logs as $log) {
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'attachments', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text1', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text2', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text3', $log->id);
            }
            $DB->delete_records('interactivevideo_log', ['completionid' => $recordid]);
        }

        $userids = array_column($logs, 'userid');
        $userids = array_unique($userids);
        $userids = array_values($userids);

        // Update completion state.
        $cm = get_coursemodule_from_instance('interactivevideo', $cmid);
        require_once($CFG->libdir . '/completionlib.php');
        if ($cm->completion == COMPLETION_TRACKING_AUTOMATIC) {
            $course = new stdClass();
            $course->id = $courseid;
            $completion = new completion_info($course);
            foreach ($userids as $userid) {
                $completion->update_state($cm, null, $userid);
            }
        }

        return 'deleted';
    }

    /**
     * Delete progress by IDs.
     *
     * @param int $contextid The context ID.
     * @param array $recordids The record IDs.
     * @param int $courseid The course ID.
     * @param int $cmid The course module ID.
     * @return string The result of the deletion.
     */
    public static function delete_progress_by_ids($contextid, $recordids, $courseid, $cmid) {
        global $DB, $CFG;
        // Delete completion record.
        $DB->delete_records_list('interactivevideo_completion', 'id', $recordids);
        // Delete logs.
        $logs = $DB->get_records_list('interactivevideo_log', 'completionid', $recordids, 'id', 'id, userid');
        // Delete associated files.
        if ($logs) {
            $fs = get_file_storage();
            foreach ($logs as $log) {
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'attachments', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text1', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text2', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text3', $log->id);
            }
            $DB->delete_records_list('interactivevideo_log', 'completionid', $recordids);
        }

        // Update completion state.
        $cm = get_coursemodule_from_instance('interactivevideo', $cmid);
        require_once($CFG->libdir . '/completionlib.php');
        if ($cm->completion == COMPLETION_TRACKING_AUTOMATIC) {
            $course = new stdClass();
            $course->id = $courseid;
            $completion = new completion_info($course);
            $userids = array_column($logs, 'userid');
            $userids = array_unique($userids);
            $userids = array_values($userids);
            foreach ($userids as $userid) {
                $completion->update_state($cm, null, $userid);
            }
        }

        return 'deleted';
    }

    /**
     * Save iv items in cache.
     *
     * @param int $cmid
     * @return array The items.
     */
    public static function update_ivitems_cache($cmid) {
        global $DB;
        $items = $DB->get_records('interactivevideo_items', ['annotationid' => $cmid]);
        $cache = cache::make('mod_interactivevideo', 'iv_items_by_cmid');
        $cache->set($cmid, $items);
        return $items;
    }

    /**
     * Download annotations as zip file.
     *
     * @param string $annotations The annotations to download.
     * @param int $cmid The course module ID.
     * @param int $courseid The course ID.
     * @param int $contextid The context ID.
     * @return string The URL to download the annotations.
     */
    public static function download_annotations($annotations, $cmid, $courseid, $contextid) {
        global $USER, $CFG;
        $fs = get_file_storage();
        // First create a json file with the annotations in draft area.
        $usercontext = \context_user::instance($USER->id);
        $coursecontextid = context_course::instance($courseid)->id;
        $annotations = json_decode($annotations);
        $annotations = array_map(function ($annotation) use ($contextid, $fs, $coursecontextid) {
            $annotation = (object) $annotation;
            $annotation->files = [];
            $files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'content', $annotation->id, false, false);
            foreach ($files as $file) {
                if ($file->get_filename() == '.') {
                    continue;
                }
                $annotation->files[] = [
                    'filename' => $file->get_filename(),
                    'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                    'itemid' => $file->get_itemid(),
                    'file' => $file,
                    'area' => 'content',
                ];
            }

            $text1files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext1', $annotation->id, 'id ASC', false);
            foreach ($text1files as $file) {
                if ($file->get_filename() == '.') {
                    continue;
                }
                $annotation->files[] = [
                    'filename' => $file->get_filename(),
                    'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                    'itemid' => $file->get_itemid(),
                    'file' => $file,
                    'area' => 'itext1',
                ];
            }

            $text2files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext2', $annotation->id, 'id ASC', false);
            foreach ($text2files as $file) {
                if ($file->get_filename() == '.') {
                    continue;
                }
                $annotation->files[] = [
                    'filename' => $file->get_filename(),
                    'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                    'itemid' => $file->get_itemid(),
                    'file' => $file,
                    'area' => 'itext2',
                ];
            }

            $text3files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext3', $annotation->id, 'id ASC', false);
            foreach ($text3files as $file) {
                if ($file->get_filename() == '.') {
                    continue;
                }
                $annotation->files[] = [
                    'filename' => $file->get_filename(),
                    'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                    'itemid' => $file->get_itemid(),
                    'file' => $file,
                    'area' => 'itext3',
                ];
            }

            // Handle contentbank items.
            if ($annotation->type == 'contentbank') {
                $contentid = $annotation->contentid;
                // File is in contentbank.
                $contentbankfiles = $fs->get_area_files($coursecontextid, 'contentbank', 'public', $contentid);
                foreach ($contentbankfiles as $file) {
                    if ($file->get_filename() == '.') {
                        continue;
                    }
                    $annotation->files[] = [
                        'filename' => $file->get_filename(),
                        'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                        'itemid' => $file->get_itemid(),
                        'file' => $file,
                    ];
                }
            }
            return $annotation;
        }, $annotations);

        // Prep files for packaging.
        $files = array_map(function ($annotation) {
            $array = $annotation->files;
            $array = array_map(function ($file) {
                return $file['file'];
            }, $array);
            return $array;
        }, $annotations);

        $files = array_merge(...$files);

        // Get an unused draft item id.
        $draftitemid = file_get_unused_draft_itemid();
        $fileinfo = [
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftitemid,
            'filepath'  => '/',
            'filename'  => 'annotations.json',
        ];

        $fs->delete_area_files($usercontext->id, 'user', 'draft', $draftitemid);
        $fs->create_file_from_string($fileinfo, json_encode($annotations));
        $jsonfile = $fs->get_file($usercontext->id, 'user', 'draft', $draftitemid, '/', 'annotations.json');

        $zipper = new zip_packer();
        $tempzip = tempnam($CFG->tempdir, $cmid) . '.ivz';

        $archieved = [];
        foreach ($files as $file) {
            $name = $file->get_filename();
            $name = '$$' . $file->get_itemid() . '$$' . $name;
            $name = clean_param($name, PARAM_FILE);
            $archieved[$name] = $file;
        }
        // Also add the json file to the zip.
        $archieved['annotations.json'] = $jsonfile;
        $zipper->archive_to_pathname($archieved, $tempzip);

        $draftitemid = file_get_unused_draft_itemid();
        $fileinfo = [
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftitemid,
            'filepath'  => '/',
            'filename'  => $cmid . '.ivz',
        ];

        // Save the zip file in the user's draft area.
        $fs->delete_area_files($usercontext->id, 'user', 'draft', $draftitemid);
        $fs->create_file_from_pathname($fileinfo, $tempzip);

        // Generate a download link to the stored draft file.
        $url = moodle_url::make_draftfile_url($draftitemid, '/', $cmid . '.ivz');

        return $url->out(false);
    }

    /**
     * Save defaults for interactive video.
     *
     * @param array $defaults The defaults to save.
     * @return stdClass The record of the saved defaults.
     */
    public static function save_defaults($defaults) {
        global $DB;
        $saved = [];
        // Validate the defaults array.
        if (!is_array($defaults) || empty($defaults)) {
            throw new \moodle_exception('invaliddefaults', 'mod_interactivevideo');
        }
        foreach ($defaults as $default) {
            $default = (object) $default;
            $default->timecreated = time();
            $default->timemodified = time();
            // Check if the default already exists using type and courseid.
            $existingrecord = $DB->get_record(
                'interactivevideo_defaults',
                [
                    'type' => $default->type,
                    'courseid' => $default->courseid,
                ],
                'id',
                IGNORE_MISSING
            );
            if ($existingrecord) {
                // Update the existing record.
                $default->id = $existingrecord->id;
                $DB->update_record('interactivevideo_defaults', $default);
            } else {
                // Insert a new record.
                $default->id = $DB->insert_record('interactivevideo_defaults', $default);
            }

            $saved[] = $default;
        }
        // Return the last saved default.
        return $saved;
    }

    /**
     * Get all saved interaction-type defaults for a course.
     *
     * @param int $courseid The course ID.
     * @return array The default records ordered by type.
     */
    public static function get_course_defaults($courseid) {
        global $DB;
        return array_values($DB->get_records('interactivevideo_defaults', ['courseid' => $courseid], 'type ASC'));
    }

    /**
     * Delete a saved interaction-type default for a course.
     *
     * @param int $courseid The course ID.
     * @param string $type The interaction type.
     * @return void
     */
    public static function delete_default($courseid, $type) {
        global $DB;
        $DB->delete_records('interactivevideo_defaults', ['courseid' => $courseid, 'type' => $type]);
    }

    /**
     * Delete completion data for a given itemid and userid.
     *
     * @param int $id The completion id.
     * @param int $itemid The item id.
     * @param int $userid The user id.
     * @param int $contextid The context id.
     * @return string
     */
    public static function delete_completion_data($id, $itemid, $userid, $contextid) {
        global $DB;
        $completion = $DB->get_record('interactivevideo_completion', ['id' => $id]);
        if ($completion) {
            $completeditems = json_decode($completion->completeditems);
            $key = array_search($itemid, $completeditems);
            if ($key !== false) {
                unset($completeditems[$key]);
                $completion->completeditems = json_encode(array_values($completeditems));
            }
            $completiondetails = json_decode($completion->completiondetails);
            // Update the item with id = $itemid to mark its detail as "deleted".
            $completiondetails = array_map(function ($item) use ($itemid) {
                $decoded = json_decode($item);
                if ($decoded->id == $itemid) {
                    $new = [
                        'id' => $decoded->id,
                        'deleted' => true,
                    ];
                    return json_encode($new);
                }
                return json_encode($decoded);
            }, $completiondetails);
            $completion->completiondetails = json_encode(array_values($completiondetails));
            $DB->update_record('interactivevideo_completion', $completion);

            // Delete associated logs.
            $logs = $DB->get_records('interactivevideo_log', ['userid' => $userid, 'annotationid' => $itemid]);
            $fs = get_file_storage();
            if ($logs) {
                foreach ($logs as $log) {
                    $fs->delete_area_files($contextid, 'mod_interactivevideo', 'attachments', $log->id);
                    $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text1', $log->id);
                    $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text2', $log->id);
                    $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text3', $log->id);
                }
                $DB->delete_records('interactivevideo_log', ['userid' => $userid, 'annotationid' => $itemid]);
            }
            return json_encode(['id' => $id, 'itemid' => $itemid]);
        } else {
            return json_encode(['error' => 'Completion record not found']);
        }
    }

    /**
     * Override the earned XP of a single completed interaction for a user.
     *
     * Recalculates the row total XP and the gradebook grade, and keeps the
     * per-item percent and reportView in sync so the learner view reflects the
     * overridden value on revisit.
     *
     * @param int $id The completion record id.
     * @param int $itemid The interaction item id.
     * @param int $userid The user id.
     * @param int $contextid The module context id.
     * @param float $newxp The overridden earned XP (0..item max).
     * @param int $courseid The course id.
     * @param string|null $reportview Client-built reportView (optional).
     * @return string JSON-encoded result.
     */
    public static function override_completion_xp($id, $itemid, $userid, $contextid, $newxp, $courseid = 0, $reportview = null) {
        global $DB, $CFG;

        $context = context::instance_by_id($contextid);
        require_capability('mod/interactivevideo:editreport', $context);

        $record = $DB->get_record('interactivevideo_completion', ['id' => $id]);
        if (!$record) {
            return json_encode(['error' => 'Completion record not found']);
        }
        $userid = $record->userid;
        $cmid = $record->cmid;

        // Gradable items for this activity (cmid here is the module instance id).
        $items = (array) self::get_items($cmid, $contextid, true);
        $itemmaxmap = [];
        $totalmax = 0;
        foreach ($items as $item) {
            $itemmaxmap[(string)$item->id] = (float)$item->xp;
            $totalmax += (float)$item->xp;
        }

        if (!isset($itemmaxmap[(string)$itemid])) {
            return json_encode(['error' => 'Interaction not found or not gradable']);
        }
        $itemmax = $itemmaxmap[(string)$itemid];

        // Validate bounds: 0..item max.
        $newxp = (float)$newxp;
        if ($newxp < 0 || ($itemmax > 0 && $newxp > $itemmax) || ($itemmax <= 0 && $newxp != 0)) {
            return json_encode(['error' => 'invalidxpvalue']);
        }

        $completeditems = json_decode($record->completeditems);
        if (!is_array($completeditems)) {
            $completeditems = [];
        }
        if (!in_array((string)$itemid, array_map('strval', $completeditems), true)) {
            return json_encode(['error' => 'Interaction not completed']);
        }

        $rawdetails = json_decode($record->completiondetails);
        if (!is_array($rawdetails)) {
            $rawdetails = [];
        }

        $found = false;
        $updateditemdetail = null;
        $rawdetails = array_map(function ($entry) use ($itemid, $itemmax, $newxp, $reportview, &$found, &$updateditemdetail) {
            $decoded = json_decode($entry);
            if ($decoded && isset($decoded->id) && $decoded->id == $itemid && empty($decoded->deleted)) {
                $decoded->xp = $newxp;
                $decoded->percent = $itemmax > 0 ? ($newxp / $itemmax) : 0;
                $decoded->xpOverridden = true;
                if (isset($decoded->reportView)) {
                    if ($reportview !== null && $reportview !== '') {
                        $clean = clean_param($reportview, PARAM_RAW);
                        if ($clean !== '' && strlen($clean) <= 4096) {
                            $decoded->reportView = $clean;
                        } else {
                            $decoded->reportView = \mod_interactivevideo\report_helper::patch_report_view_xp(
                                $decoded->reportView,
                                $newxp
                            );
                        }
                    } else {
                        $decoded->reportView = \mod_interactivevideo\report_helper::patch_report_view_xp(
                            $decoded->reportView,
                            $newxp
                        );
                    }
                }
                $found = true;
                $updateditemdetail = $decoded;
            }
            return json_encode($decoded);
        }, $rawdetails);

        if (!$found) {
            return json_encode(['error' => 'Interaction completion not found']);
        }

        $record->completiondetails = json_encode(array_values($rawdetails));

        // Re-sum earned XP from the updated, non-deleted, completed details.
        $decodeddetails = array_map(fn($entry) => json_decode($entry), $rawdetails);
        $earned = \mod_interactivevideo\report_helper::sum_earned_xp($decodeddetails, $completeditems);
        $record->xp = $earned;

        $DB->update_record('interactivevideo_completion', $record);

        // Recalculate and update the gradebook grade.
        require_once($CFG->libdir . '/gradelib.php');
        if (!$courseid) {
            $cm = get_coursemodule_from_instance('interactivevideo', $cmid);
            $courseid = $cm->course;
        }
        $grade = null;
        $gradeitem = \grade_item::fetch([
            'iteminstance' => $cmid,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'courseid' => $courseid,
        ]);
        if ($gradeitem) {
            $grade = \mod_interactivevideo\report_helper::calculate_grade($earned, $totalmax, (float)$gradeitem->grademax);
            $gradeobj = new stdClass();
            $gradeobj->userid = $userid;
            $gradeobj->rawgrade = ($grade === null || $grade <= 0) ? null : $grade;
            grade_update('mod/interactivevideo', $courseid, 'mod', 'interactivevideo', $cmid, 0, $gradeobj);
        }

        return json_encode([
            'id' => $id,
            'itemid' => $itemid,
            'xp' => $earned,
            'itemxp' => $newxp,
            'completiondetails' => $record->completiondetails,
            'itemdetail' => $updateditemdetail,
            'grade' => $grade,
        ]);
    }
}
