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

namespace mod_interactivevideo\tests\fixtures;

/**
 * Two progress rows for one learner in one activity, as a site held them before (cmid, userid) was unique.
 *
 * For the tests of the merge, which the upgrade to the unique index runs, and of the readers a site not yet upgraded
 * still uses. Changing an index commits MariaDB's transaction, so a test that uses this resets without a rollback.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait duplicate_progress {
    /** @var bool Whether the unique index is away. */
    private bool $duplicatesallowed = false;

    /**
     * Put the index back to the one this plugin had before the pair was unique.
     *
     * @return void
     */
    protected function allow_duplicate_progress(): void {
        if ($this->duplicatesallowed) {
            return;
        }
        $this->preventResetByRollback();
        $this->replace_progress_index(XMLDB_INDEX_NOTUNIQUE);
        $this->duplicatesallowed = true;
    }

    /**
     * Insert a progress row, a learner's second one included.
     *
     * @param \stdClass $row The row.
     * @return int The row id.
     */
    protected function insert_progress_row(\stdClass $row): int {
        global $DB;
        if ($DB->record_exists('interactivevideo_completion', ['cmid' => $row->cmid, 'userid' => $row->userid])) {
            $this->allow_duplicate_progress();
        }
        return (int) $DB->insert_record('interactivevideo_completion', $row);
    }

    /**
     * Empty the table and make the pair unique again; for tearDown().
     *
     * @return void
     */
    protected function forbid_duplicate_progress(): void {
        global $DB;
        if (!$this->duplicatesallowed) {
            return;
        }
        $DB->delete_records('interactivevideo_completion');
        $this->replace_progress_index(XMLDB_INDEX_UNIQUE);
        $this->duplicatesallowed = false;
    }

    /**
     * Swap the index on (cmid, userid).
     *
     * @param bool $unique XMLDB_INDEX_UNIQUE or XMLDB_INDEX_NOTUNIQUE.
     * @return void
     */
    private function replace_progress_index($unique): void {
        global $DB;
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('interactivevideo_completion');
        $index = new \xmldb_index('cmiduserid', $unique, ['cmid', 'userid']);
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }
        $dbman->add_index($table, $index);
    }
}
