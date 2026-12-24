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
 * Upgrade steps for Interactivevideo
 *
 * Documentation: {@link https://moodledev.io/docs/guides/upgrade}
 *
 * @package    mod_interactivevideo
 * @category   upgrade
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Execute the plugin upgrade steps from the given old version.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_interactivevideo_upgrade($oldversion) {
    global $DB, $OUTPUT;
    $dbman = $DB->get_manager();
    if ($oldversion < 2024092204) {
        // Changing type of field start on table interactivevideo to number.
        $table = new xmldb_table('interactivevideo');
        $field = new xmldb_field('start', XMLDB_TYPE_NUMBER, '10, 2', null, null, null, null, 'displayasstartscreen');

        // Launch change of type for field start.
        $dbman->change_field_type($table, $field);

        $field = new xmldb_field('end', XMLDB_TYPE_NUMBER, '10, 2', null, null, null, null, 'start');

        // Launch change of type for field end.
        $dbman->change_field_type($table, $field);

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2024092204, 'interactivevideo');
    }

    if ($oldversion < 2024092214) {
        // Define field extendedcompletion to be added to interactivevideo.
        $table = new xmldb_table('interactivevideo');
        $field = new xmldb_field('extendedcompletion', XMLDB_TYPE_TEXT, null, null, null, null, null, 'posterimage');

        // Conditionally launch add field extendedcompletion.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2024092214, 'interactivevideo');
    }

    if ($oldversion < 2024092222) {
        // Rename field start on table interactivevideo to starttime.
        $table = new xmldb_table('interactivevideo');
        $field = new xmldb_field('start', XMLDB_TYPE_NUMBER, '10, 2', null, null, null, null, 'displayasstartscreen');

        // Launch rename field start.
        $dbman->rename_field($table, $field, 'starttime');

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2024092222, 'interactivevideo');
    }

    if ($oldversion < 2024092223) {
        // Rename field end on table interactivevideo to endtime.
        $table = new xmldb_table('interactivevideo');
        $field = new xmldb_field('end', XMLDB_TYPE_NUMBER, '10, 2', null, null, null, null, 'starttime');

        // Launch rename field end.
        $dbman->rename_field($table, $field, 'endtime');

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2024092223, 'interactivevideo');
    }

    if ($oldversion < 2025010100) {
        // Define field intg1 to be added to interactivevideo_items.
        $table = new xmldb_table('interactivevideo_items');
        $field = new xmldb_field('intg1', XMLDB_TYPE_INTEGER, '20', null, null, null, '0', 'advanced');

        // Conditionally launch add field intg1.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('intg2', XMLDB_TYPE_INTEGER, '20', null, null, null, '0', 'intg1');

        // Conditionally launch add field intg2.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('intg3', XMLDB_TYPE_INTEGER, '20', null, null, null, '0', 'intg2');

        // Conditionally launch add field intg3.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2025010100, 'interactivevideo');
    }

    if ($oldversion < 2025010101) {
        // Define field lastviewed to be added to interactivevideo_completion.
        $table = new xmldb_table('interactivevideo_completion');
        $field = new xmldb_field('lastviewed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'completiondetails');

        // Conditionally launch add field lastviewed.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2025010101, 'interactivevideo');
    }

    if ($oldversion < 2025011309) {
        // Define table interactivevideo_settings to be created.
        $table = new xmldb_table('interactivevideo_settings');

        // Adding fields to table interactivevideo_settings.
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '20', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('endscreentext', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('displayasstartscreen', XMLDB_TYPE_INTEGER, '1', null, null, null, null);
        $table->add_field('completionpercentage', XMLDB_TYPE_INTEGER, '3', null, null, null, null);
        $table->add_field('displayoptions', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('extendedcompletion', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('completion', XMLDB_TYPE_INTEGER, '1', null, null, null, null);

        // Adding keys to table interactivevideo_settings.
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);

        // Adding indexes to table interactivevideo_settings.
        $table->add_index('courseid', XMLDB_INDEX_UNIQUE, ['courseid']);

        // Conditionally launch create table for interactivevideo_settings.
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2025011309, 'interactivevideo');
    }

    if ($oldversion < 2025033001) {
        // Define key usermodified (foreign) to be dropped form interactivevideo_settings.
        $table = new xmldb_table('interactivevideo_settings');
        $key = new xmldb_key('usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);

        // Launch drop key usermodified.
        $dbman->drop_key($table, $key);

        $field = new xmldb_field('usermodified');

        // Conditionally launch drop field usermodified.
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2025033001, 'interactivevideo');
    }

    if ($oldversion < 2025041202) {
        // Define field timeended to be added to interactivevideo_completion.
        $table = new xmldb_table('interactivevideo_completion');
        $field = new xmldb_field('timeended', XMLDB_TYPE_INTEGER, '20', null, null, null, null, 'timecompleted');

        // Conditionally launch add field timeended.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2025041202, 'interactivevideo');
    }

    if ($oldversion < 2025052803) {
        // Define field intg4 to be added to interactivevideo_log.
        $table = new xmldb_table('interactivevideo_log');
        $field = new xmldb_field('intg4', XMLDB_TYPE_INTEGER, '20', null, null, null, null, 'intg3');

        // Conditionally launch add field intg4.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('intg5', XMLDB_TYPE_INTEGER, '20', null, null, null, null, 'intg4');

        // Conditionally launch add field intg5.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('intg6', XMLDB_TYPE_INTEGER, '20', null, null, null, null, 'intg5');

        // Conditionally launch add field intg5.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('char4', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'char3');

        // Conditionally launch add field char4.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('char5', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'char4');

        // Conditionally launch add field char4.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('char6', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'char5');

        // Conditionally launch add field char4.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Define field defaults to be added to interactivevideo_settings.
        $table = new xmldb_table('interactivevideo_settings');
        $field = new xmldb_field('defaults', XMLDB_TYPE_TEXT, null, null, null, null, null, 'completion');

        // Conditionally launch add field defaults.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2025052803, 'interactivevideo');
    }

    if ($oldversion < 2025052805) {
        // Define table interactivevideo_defaults to be created.
        $table = new xmldb_table('interactivevideo_defaults');

        // Adding fields to table interactivevideo_defaults.
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '20', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timestamp', XMLDB_TYPE_NUMBER, '20, 2', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('content', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('xp', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('displayoptions', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, 'popup');
        $table->add_field('type', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, 'richtext');
        $table->add_field('hascompletion', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('completiontracking', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, 'manual');
        $table->add_field('advanced', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('intg1', XMLDB_TYPE_INTEGER, '20', null, null, null, '0');
        $table->add_field('intg2', XMLDB_TYPE_INTEGER, '20', null, null, null, '0');
        $table->add_field('intg3', XMLDB_TYPE_INTEGER, '20', null, null, null, '0');
        $table->add_field('char1', XMLDB_TYPE_CHAR, '255', null, null, null, 'null');
        $table->add_field('char2', XMLDB_TYPE_CHAR, '255', null, null, null, 'null');
        $table->add_field('char3', XMLDB_TYPE_CHAR, '255', null, null, null, 'null');
        $table->add_field('text1', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('text2', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('text3', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('requiremintime', XMLDB_TYPE_INTEGER, '20', null, null, null, null);

        // Adding keys to table interactivevideo_defaults.
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);

        // Conditionally launch create table for interactivevideo_defaults.
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2025052805, 'interactivevideo');
    }

    if ($oldversion < 2025091802) {
        // Changing precision of field videourl on table interactivevideo to (1333).
        $table = new xmldb_table('interactivevideo');
        $field = new xmldb_field('videourl', XMLDB_TYPE_CHAR, '1333', null, null, null, null, 'source');

        // Launch change of precision for field videourl.
        $dbman->change_field_precision($table, $field);

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2025091802, 'interactivevideo');
    }

    if ($oldversion < 2026073000) {
        // Every completion read and every write resolves a row by (cmid, userid), and the reconciler
        // scans both tables by that pair. Only cmid was indexed.
        $table = new xmldb_table('interactivevideo_completion');
        $index = new xmldb_index('cmiduserid', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'userid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        $table = new xmldb_table('interactivevideo_log');
        $index = new xmldb_index('cmiduserid', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'userid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Interactivevideo savepoint reached.
        upgrade_mod_savepoint(true, 2026073000, 'interactivevideo');
    }

    if ($oldversion < 2026080100) {
        // Register web services and admin settings hook for content types modal.
        upgrade_mod_savepoint(true, 2026080100, 'interactivevideo');
    }

    if ($oldversion < 2026080101) {
        // Add target parameter to get_plugins_catalog web service.
        upgrade_mod_savepoint(true, 2026080101, 'interactivevideo');
    }

    if ($oldversion < 2026080102) {
        // Add iv_activation cache for content type plugin activation.
        upgrade_mod_savepoint(true, 2026080102, 'interactivevideo');
    }

    if ($oldversion < 2026080103) {
        // Add iv_plugins_catalog cache for remote content types catalog.
        upgrade_mod_savepoint(true, 2026080103, 'interactivevideo');
    }

    if ($oldversion < 2026081002) {
        // Earned XP is fractional whenever an interaction awards partial credit, so the
        // integer column was rounding it. The per-interaction values in completiondetails
        // were always stored as decimals, so widening this loses nothing.
        $table = new xmldb_table('interactivevideo_completion');
        $field = new xmldb_field('xp', XMLDB_TYPE_NUMBER, '10, 2', null, XMLDB_NOTNULL, null, '0', 'cmid');

        if ($dbman->field_exists($table, $field)) {
            $dbman->change_field_type($table, $field);
        }

        upgrade_mod_savepoint(true, 2026081002, 'interactivevideo');
    }

    if ($oldversion < 2026082810) {
        // Activation used to live only in a cache with no TTL, so purging caches made every paid
        // content type read as inactive. Seed the durable confirmation for components that are
        // demonstrably activated here, and queue a background re-confirmation for the rest, so
        // upgrading sites do not all fall into the grace path at once.
        foreach (\mod_interactivevideo\local\contenttype_activation::get_paid_components() as $component) {
            if (!get_config($component, \mod_interactivevideo\local\contenttype_activation::CONFIG_HASHKEY)) {
                continue;
            }
            if (\mod_interactivevideo\local\contenttype_activation::is_active($component)) {
                set_config(
                    \mod_interactivevideo\local\contenttype_activation::CONFIG_CONFIRMED,
                    time(),
                    $component
                );
                continue;
            }
            \mod_interactivevideo\local\contenttype_activation::queue_confirmation($component);
        }

        upgrade_mod_savepoint(true, 2026082810, 'interactivevideo');
    }

    if ($oldversion < 2026090201) {
        // Scale was offered in modgrade but never created a grade item; normalise legacy values.
        $DB->execute('UPDATE {interactivevideo} SET grade = 0 WHERE grade < 0');

        upgrade_mod_savepoint(true, 2026090201, 'interactivevideo');
    }

    if ($oldversion < 2026090300) {
        /* The 2026081002 step above widens interactivevideo_completion.xp to a decimal column, but a site
           that upgraded from a build already numbered past 2026081002 never ran it, while db/install.xml
           declares the decimal type. This step repeats the change; change_field_type is idempotent, so a
           site that did run the earlier step is unaffected. */
        $table = new xmldb_table('interactivevideo_completion');
        $field = new xmldb_field('xp', XMLDB_TYPE_NUMBER, '10, 2', null, XMLDB_NOTNULL, null, '0', 'cmid');

        if ($dbman->field_exists($table, $field)) {
            $dbman->change_field_type($table, $field);
        }

        upgrade_mod_savepoint(true, 2026090300, 'interactivevideo');
    }

    if ($oldversion < 2026101401) {
        // The scheduled reconciler walks the log rows changed since its last run by (time, id). A site that
        // ran a development build of this step has the single-column index; it is replaced.
        $table = new xmldb_table('interactivevideo_log');
        $single = new xmldb_index('timemodified', XMLDB_INDEX_NOTUNIQUE, ['timemodified']);
        if ($dbman->index_exists($table, $single)) {
            $dbman->drop_index($table, $single);
        }
        $index = new xmldb_index('timemodifiedid', XMLDB_INDEX_NOTUNIQUE, ['timemodified', 'id']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, 2026101401, 'interactivevideo');
    }

    if ($oldversion < 2026101902) {
        // Report exports are no longer prepared in the background: delete the files that path stored
        // and the exports still waiting for cron, whose task class is gone.
        require_once(__DIR__ . '/upgradelib.php');
        interactivevideo_delete_background_report_exports();

        upgrade_mod_savepoint(true, 2026101902, 'interactivevideo');
    }

    if ($oldversion < 2026101903) {
        // The report table's search is accent-insensitive on PostgreSQL once the unaccent extension exists.
        // A database account that cannot create extensions keeps the search accent-sensitive.
        \mod_interactivevideo\local\search_sql::ensure_unaccent();

        upgrade_mod_savepoint(true, 2026101903, 'interactivevideo');
    }

    if ($oldversion < 2026111901) {
        // Uploaded video: what the server measured per content hash, and who acknowledged a video outside the standard.
        $table = new xmldb_table('interactivevideo_videoprobe');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('contenthash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('measurements', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('verdict', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('rulesrevision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('contenthash', XMLDB_INDEX_UNIQUE, ['contenthash']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('interactivevideo_videoack');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('contextid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('contenthash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('violations', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('acktext', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('contextid', XMLDB_KEY_FOREIGN, ['contextid'], 'context', ['id']);
        $table->add_index('contenthash', XMLDB_INDEX_NOTUNIQUE, ['contenthash']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026111901, 'interactivevideo');
    }

    if ($oldversion < 2026111902) {
        // Uploaded video: the server side of a resumable upload, one row per file being sent in chunks.
        $table = new xmldb_table('interactivevideo_upload');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('contextid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('fingerprint', XMLDB_TYPE_CHAR, '128', null, XMLDB_NOTNULL, null, null);
        $table->add_field('filename', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('filesize', XMLDB_TYPE_INTEGER, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('receivedbytes', XMLDB_TYPE_INTEGER, '20', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('state', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'created');
        $table->add_field('leasetoken', XMLDB_TYPE_CHAR, '32', null, null, null, null);
        $table->add_field('leaseexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('contenthash', XMLDB_TYPE_CHAR, '40', null, null, null, null);
        $table->add_field('verdict', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('draftitemid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('needsack', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('errorcode', XMLDB_TYPE_CHAR, '30', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_key('contextid', XMLDB_KEY_FOREIGN, ['contextid'], 'context', ['id']);
        $table->add_index('usercoursefingerprint', XMLDB_INDEX_NOTUNIQUE, ['userid', 'courseid', 'fingerprint']);
        $table->add_index('statetimemodified', XMLDB_INDEX_NOTUNIQUE, ['state', 'timemodified']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026111902, 'interactivevideo');
    }

    if ($oldversion < 2026111904) {
        // Uploaded video: the verdict's outcome beside its JSON, so the report of the videos outside the standard
        // filters on it in SQL. Existing rows take the outcome their stored verdict names.
        $table = new xmldb_table('interactivevideo_videoprobe');
        $field = new xmldb_field('outcome', XMLDB_TYPE_CHAR, '10', null, null, null, null, 'verdict');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $rows = $DB->get_recordset('interactivevideo_videoprobe', null, 'id', 'id, verdict');
        foreach ($rows as $row) {
            $verdict = json_decode((string) $row->verdict, true);
            $outcome = is_array($verdict) && is_string($verdict['outcome'] ?? null) ? $verdict['outcome'] : 'error';
            $DB->set_field('interactivevideo_videoprobe', 'outcome', substr($outcome, 0, 10), ['id' => $row->id]);
        }
        $rows->close();

        upgrade_mod_savepoint(true, 2026111904, 'interactivevideo');
    }

    if ($oldversion < 2026111907) {
        // The acknowledgement text defaults to the lang string in each viewer's language: an empty setting. A site that
        // stored the English default at install gets the empty value back; a text the administrator wrote stays.
        require_once(__DIR__ . '/upgradelib.php');
        interactivevideo_reset_default_ack_message();

        upgrade_mod_savepoint(true, 2026111907, 'interactivevideo');
    }

    if ($oldversion < 2026112000) {
        // Uploaded video: whether the browser converted the file, on the upload session and, as an origin, on the
        // measurements of its bytes. Existing rows were never converted: 0 on the session, no origin on the probe.
        $table = new xmldb_table('interactivevideo_upload');
        $field = new xmldb_field('converted', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'errorcode');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $table = new xmldb_table('interactivevideo_videoprobe');
        $field = new xmldb_field('origin', XMLDB_TYPE_CHAR, '10', null, null, null, null, 'rulesrevision');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026112000, 'interactivevideo');
    }

    if ($oldversion < 2026112002) {
        /* The 2026073000 step above adds the cmiduserid indexes, but upstream's own steps from 2026080100 on are
           numbered after it, so a site that installed this plugin over an upstream build at or above 2026073000
           never ran it, while db/install.xml declares both. The same guarded pair again; a site that has them is
           unaffected. */
        foreach (['interactivevideo_completion', 'interactivevideo_log'] as $tablename) {
            $table = new xmldb_table($tablename);
            $index = new xmldb_index('cmiduserid', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'userid']);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }

        upgrade_mod_savepoint(true, 2026112002, 'interactivevideo');
    }

    if ($oldversion < 2026112003) {
        // Uploaded video: where the upload started and in which language, whether the panel is being watched, whether an
        // activity was saved with the video, and whether the uploader was told. Existing rows take the defaults: unknown
        // origin, no language (the profile's is used), never polled, used or notified.
        $table = new xmldb_table('interactivevideo_upload');
        $fields = [
            new xmldb_field('lang', XMLDB_TYPE_CHAR, '30', null, null, null, null, 'converted'),
            new xmldb_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'lang'),
            new xmldb_field('section', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '-1', 'cmid'),
            new xmldb_field('lastpolled', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'section'),
            new xmldb_field('usedtime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'lastpolled'),
            new xmldb_field('notifiedtime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'usedtime'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026112003, 'interactivevideo');
    }

    if ($oldversion < 2026112024) {
        // The reconciler's state pass walks completion rows by (timecompleted, id) from its watermark; without the
        // index every window of an incremental run reads the whole table.
        $table = new xmldb_table('interactivevideo_completion');
        $index = new xmldb_index('timecompletedid', XMLDB_INDEX_NOTUNIQUE, ['timecompleted', 'id']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_mod_savepoint(true, 2026112024, 'interactivevideo');
    }

    if ($oldversion < 2026112027) {
        // The reconciler's cursor, watermarks and retry list move out of plugin config, where each write invalidated
        // the config cache on every node, into a table of their own. A site upgraded mid-period resumes it there.
        $table = new xmldb_table('interactivevideo_reconcile');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('name', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('instanceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('value', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('name', XMLDB_INDEX_UNIQUE, ['name']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        \mod_interactivevideo\local\reconciler_state::migrate_from_config();

        upgrade_mod_savepoint(true, 2026112027, 'interactivevideo');
    }

    if ($oldversion < 2026112038) {
        // The settings and interaction defaults that courses deleted before this version left behind.
        require_once(__DIR__ . '/upgradelib.php');
        interactivevideo_delete_orphaned_course_configuration();

        upgrade_mod_savepoint(true, 2026112038, 'interactivevideo');
    }

    if ($oldversion < 2026120403) {
        // The secret that signs the links the online document viewers fetch the public area through.
        \mod_interactivevideo\local\public_link::ensure_secret();

        upgrade_mod_savepoint(true, 2026120403, 'interactivevideo');
    }

    if ($oldversion < 2026121306) {
        // Interactions whose stored contextid an older copy, import or restore left pointing at another context.
        \mod_interactivevideo\local\item_context_repair::run();

        upgrade_mod_savepoint(true, 2026121306, 'interactivevideo');
    }

    if ($oldversion < 2026121400) {
        // Watch analytics: the viewing sessions the server opens for a Bunny Stream video, and the user's summary.
        $table = new xmldb_table('interactivevideo_watchsession');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('sessionkey', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('libraryid', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, null);
        $table->add_field('guid', XMLDB_TYPE_CHAR, '36', null, XMLDB_NOTNULL, null, null);
        $table->add_field('length', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('ranges', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('credited', XMLDB_TYPE_NUMBER, '12, 1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('dropped', XMLDB_TYPE_NUMBER, '12, 1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timestart', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timelastbeat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timeexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('cmid', XMLDB_KEY_FOREIGN, ['cmid'], 'course_modules', ['id']);
        $table->add_index('sessionkey', XMLDB_INDEX_UNIQUE, ['sessionkey']);
        $table->add_index('useridcmidtimestart', XMLDB_INDEX_NOTUNIQUE, ['userid', 'cmid', 'timestart']);
        $table->add_index('timestart', XMLDB_INDEX_NOTUNIQUE, ['timestart']);
        $table->add_index('timelastbeat', XMLDB_INDEX_NOTUNIQUE, ['timelastbeat']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('interactivevideo_watchsummary');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('guid', XMLDB_TYPE_CHAR, '36', null, XMLDB_NOTNULL, null, null);
        $table->add_field('length', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('ranges', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('watched', XMLDB_TYPE_NUMBER, '12, 1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('allowance', XMLDB_TYPE_NUMBER, '12, 1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('allowanceat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('cmid', XMLDB_KEY_FOREIGN, ['cmid'], 'course_modules', ['id']);
        $table->add_index('cmiduserid', XMLDB_INDEX_UNIQUE, ['cmid', 'userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026121400, 'interactivevideo');
    }

    if ($oldversion < 2026122300) {
        // One progress row per learner and activity, held by the database rather than by the lock alone.
        require_once(__DIR__ . '/upgradelib.php');
        interactivevideo_make_progress_unique();

        upgrade_mod_savepoint(true, 2026122300, 'interactivevideo');
    }

    if ($oldversion < 2026122303) {
        // Only the nightly search for duplicate progress rows walked the table by creation time, and it is gone. The
        // single-column index is the one a development build of the 2026101401 step made.
        $table = new xmldb_table('interactivevideo_completion');
        foreach ([['timecreated', 'id'], ['timecreated']] as $fields) {
            $index = new xmldb_index('timecreatedid', XMLDB_INDEX_NOTUNIQUE, $fields);
            if ($dbman->index_exists($table, $index)) {
                $dbman->drop_index($table, $index);
            }
        }

        upgrade_mod_savepoint(true, 2026122303, 'interactivevideo');
    }

    if ($oldversion < 2026122400) {
        // The VdoCipher API secret was stored in clear; the setting encrypts it from here on.
        \mod_interactivevideo\local\vdocipher_credential::encrypt_stored();

        upgrade_mod_savepoint(true, 2026122400, 'interactivevideo');
    }

    // Enforcement is otherwise silent: an unactivated content type simply stops appearing. Say so
    // while the administrator is looking at the upgrade output.
    interactivevideo_report_unactivated_contenttypes($OUTPUT);

    return true;
}

/**
 * Print a warning naming content types that are installed but cannot be used.
 *
 * Shared by install and upgrade. Prints nothing when every installed paid content type is
 * activated, so it does not become noise on a healthy site.
 *
 * @param \renderer_base $output The page renderer.
 */
function interactivevideo_report_unactivated_contenttypes($output) {
    $message = \mod_interactivevideo\local\activation_notice::message(
        \mod_interactivevideo\local\activation_notice::MODULE_INTERACTIVEVIDEO
    );

    if ($message === null) {
        return;
    }

    echo $output->notification(
        $message,
        \core\output\notification::NOTIFY_WARNING,
        false,
        get_string('activationnoticetitle', 'mod_interactivevideo'),
        'i/warning'
    );
}
