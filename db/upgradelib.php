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
 * Helpers for the upgrade steps of mod_interactivevideo.
 *
 * @package    mod_interactivevideo
 * @category   upgrade
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Delete what the background report export left: its stored files and its waiting tasks.
 *
 * The files of the reportexport area each held every learner's row of a report, kept for a day for the
 * teacher who asked; nothing serves or deletes them any more, so they go now rather than never. The
 * names are literals on purpose: the class that defined them is gone.
 *
 * The scheduled cleanup task and the message provider need nothing here: core drops a scheduled task
 * and a provider that db/tasks.php and db/messages.php no longer declare when it upgrades the plugin.
 *
 * @return int The number of contexts whose exports were deleted.
 */
function interactivevideo_delete_background_report_exports(): int {
    global $DB;

    $contextids = $DB->get_fieldset_sql(
        "SELECT DISTINCT contextid
           FROM {files}
          WHERE component = :component AND filearea = :filearea",
        ['component' => 'mod_interactivevideo', 'filearea' => 'reportexport']
    );
    $fs = get_file_storage();
    foreach ($contextids as $contextid) {
        $fs->delete_area_files((int) $contextid, 'mod_interactivevideo', 'reportexport');
    }

    $DB->delete_records('task_adhoc', ['classname' => '\\mod_interactivevideo\\task\\export_report']);

    return count($contextids);
}

/**
 * Reset the acknowledgement text to "the built-in text in each viewer's language" when it still holds the English default.
 *
 * The setting used to default to the English lang string, so installs stored that literal and every viewer read English.
 * An empty value now means the lang string in the viewer's language; a text the administrator changed is kept.
 *
 * The text compared is the one installs stored, written out: the lang string has changed since (it holds only the
 * commitment sentence now), so reading it would miss every site that still holds the old text.
 *
 * @return bool Whether the stored value was reset.
 */
function interactivevideo_reset_default_ack_message(): bool {
    $stored = get_config('mod_interactivevideo', 'videoackmessage');
    if (!is_string($stored) || trim($stored) === '') {
        return false;
    }
    // The English default installs stored up to version 2026111906.
    $olddefault = 'This video is outside the platform\'s video standard. Video is the largest share of what the platform '
        . 'spends on storage and delivery, and a heavier file is harder to play for students on slow or mobile connections. '
        . 'I have read the points above and choose to upload it as it is.';
    if (trim($stored) !== $olddefault) {
        return false;
    }
    set_config('videoackmessage', '', 'mod_interactivevideo');
    return true;
}

/**
 * Delete the course settings and interaction defaults of courses that no longer exist.
 *
 * A course deleted before the course deletion removed them (local\course_configuration) left both behind. Nothing reads
 * them: a course id is never given again, so no page, cache or backup reaches them. Their cache entries go with the
 * purge that ends every upgrade.
 *
 * @return int The number of rows deleted.
 */
function interactivevideo_delete_orphaned_course_configuration(): int {
    global $DB;

    $deleted = 0;
    foreach (['interactivevideo_settings', 'interactivevideo_defaults'] as $table) {
        $orphaned = "NOT EXISTS (SELECT 1 FROM {course} c WHERE c.id = {" . $table . "}.courseid)";
        $deleted += $DB->count_records_select($table, $orphaned);
        $DB->delete_records_select($table, $orphaned);
    }
    return $deleted;
}

/**
 * Make (cmid, userid) unique on interactivevideo_completion: one progress row per learner and activity.
 *
 * The rows two requests once made for one learner are merged first, by the merge the reconciler runs. What follows a
 * merge (the grade, the outcomes, activity completion and its events) is left to an ad hoc task, since an upgrade
 * raises no events.
 *
 * The non-unique index on the same columns has to go before the unique one is added: index_exists() compares columns
 * and not uniqueness, so add_index() would refuse. Safe to run again after a failure at any point.
 *
 * @return int How many learners' rows were merged.
 */
function interactivevideo_make_progress_unique(): int {
    global $DB;

    foreach ($DB->get_indexes('interactivevideo_completion') as $index) {
        if ($index['unique'] && $index['columns'] === ['cmid', 'userid']) {
            return 0;
        }
    }

    $merged = \mod_interactivevideo\completion_reconciler::merge_every_duplicate();

    $dbman = $DB->get_manager();
    $table = new xmldb_table('interactivevideo_completion');
    $index = new xmldb_index('cmiduserid', XMLDB_INDEX_UNIQUE, ['cmid', 'userid']);
    if ($dbman->index_exists($table, $index)) {
        $dbman->drop_index($table, $index);
    }
    $dbman->add_index($table, $index);

    return count($merged);
}
