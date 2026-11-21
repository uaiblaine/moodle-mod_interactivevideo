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

use mod_interactivevideo\local\video\embedded_captions;
use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\reevaluation;
use mod_interactivevideo\local\video\rule_set;

/**
 * Deletes the video measurements no file uses any more, and catches up a re-evaluation that was lost.
 *
 * A measurement row belongs to a content hash, and a hash is in use while any file of the pool names it, in any
 * area: an activity's video, a user's draft (a finished upload waits there until the form is saved), a flexbook
 * item, a backup. So a row goes only when no {files} row has its hash, and only when it was last written more
 * than a day ago, which keeps the row a finalisation records just before it registers the draft file. The
 * delete repeats both conditions, so a file created between the select and the delete keeps its row.
 * Chunked; a query when there is nothing to delete.
 *
 * Then the size cap in force is compared with the one last seen, which bumps the rules revision when the cap was
 * changed where no settings callback runs ({@see reevaluation::check_max_bytes()}); and when measured rows carry a
 * verdict of another revision than the one stored, a re-evaluation is queued for the stored revision (deduplicated
 * against one already queued).
 *
 * Last, the captions extracted from videos no activity plays any more are deleted ({@see embedded_captions::cleanup()}):
 * they are derived from the video, so a video that comes back has them extracted again on its first view.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_videoprobe extends \core\task\scheduled_task {
    /** @var int Rows deleted per statement. */
    const CHUNK = 1000;

    /** @var int How long a row is kept after it was written, whatever references it, in seconds. */
    const GRACE = DAYSECS;

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_cleanup_videoprobe', 'mod_interactivevideo');
    }

    /**
     * Delete unused rows, then queue a re-evaluation when one is owed, then delete the captions no activity video uses.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $unused = 'timemodified < :before AND NOT EXISTS (SELECT 1 FROM {files} f WHERE f.contenthash = '
            . '{' . probe_store::TABLE . '}.contenthash)';
        $params = ['before' => time() - self::GRACE];
        do {
            $ids = array_keys($DB->get_records_select(probe_store::TABLE, $unused, $params, 'id', 'id', 0, self::CHUNK));
            if ($ids) {
                [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'probe');
                $DB->delete_records_select(probe_store::TABLE, "id $insql AND $unused", $inparams + $params);
            }
        } while (count($ids) >= self::CHUNK);

        reevaluation::check_max_bytes();
        $revision = rule_set::load(true)->revision;
        if (reevaluation::stale_count($revision) > 0) {
            reevaluation::queue($revision);
        }

        embedded_captions::cleanup();
    }
}
