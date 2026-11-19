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

use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\upload_settings;
use mod_interactivevideo\local\video\upload_store;

/**
 * Expires idle video uploads and deletes what they left on the shared disk.
 *
 * Three steps, each a query when there is nothing to do:
 *
 * 1. A session before ready that has been idle for longer than uploadretentiondays becomes expired and its
 *    part file is deleted, under the session's lock, skipped when a writer or the finalisation holds it.
 * 2. A finished session (ready, rejected, discarded, expired) idle for longer than the retention plus the
 *    four days core keeps an unused draft area is deleted: by then its draft file is gone too.
 * 3. A part file whose session is gone or finished is deleted.
 *
 * Any node may run it; it reads only the database and the shared dataroot.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_uploads extends \core\task\scheduled_task {
    /** @var int Days core keeps an unused draft area, {@see \file_storage::cron()}. */
    const DRAFT_DAYS = 4;

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_cleanup_uploads', 'mod_interactivevideo');
    }

    /**
     * Run the three steps.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $now = time();
        $retention = upload_settings::retention_days() * DAYSECS;

        [$insql, $params] = $DB->get_in_or_equal(upload_session::ACTIVE_STATES, SQL_PARAMS_NAMED);
        $params['cutoff'] = $now - $retention;
        $idle = $DB->get_fieldset_select(upload_session::TABLE, 'id', "state $insql AND timemodified < :cutoff", $params);
        foreach ($idle as $uploadid) {
            $this->expire((int) $uploadid, $now - $retention);
        }

        [$insql, $params] = $DB->get_in_or_equal(upload_session::FINAL_STATES, SQL_PARAMS_NAMED);
        $params['cutoff'] = $now - $retention - self::DRAFT_DAYS * DAYSECS;
        upload_session::delete_sessions("state $insql AND timemodified < :cutoff", $params);

        $parts = upload_store::part_ids();
        if ($parts) {
            [$insql, $params] = $DB->get_in_or_equal(upload_session::ACTIVE_STATES, SQL_PARAMS_NAMED);
            [$idsql, $idparams] = $DB->get_in_or_equal($parts, SQL_PARAMS_NAMED, 'part');
            $active = $DB->get_fieldset_select(upload_session::TABLE, 'id', "id $idsql AND state $insql", $params + $idparams);
            foreach (array_diff($parts, array_map('intval', $active)) as $uploadid) {
                upload_store::delete_part($uploadid);
            }
        }
    }

    /**
     * Expire one idle session, unless somebody is working on it.
     *
     * @param int $uploadid The session id.
     * @param int $cutoff The time it must have been idle since.
     * @return void
     */
    protected function expire(int $uploadid, int $cutoff): void {
        global $DB;
        $lock = upload_session::lock($uploadid, 0);
        if (!$lock) {
            return;
        }
        try {
            $row = upload_session::get($uploadid);
            if (!$row || !in_array($row->state, upload_session::ACTIVE_STATES, true) || (int) $row->timemodified >= $cutoff) {
                return;
            }
            $row->state = upload_session::STATE_EXPIRED;
            $row->leasetoken = '';
            $row->leaseexpires = 0;
            $row->timemodified = time();
            $DB->update_record(upload_session::TABLE, $row);
            upload_store::delete_part($uploadid);
        } finally {
            $lock->release();
        }
    }
}
