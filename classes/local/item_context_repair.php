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

namespace mod_interactivevideo\local;

/**
 * Rewrites the stale contextid of interaction rows to their own activity's context.
 *
 * An interaction belongs to the activity its annotationid names; its contextid is a copy of that activity's
 * module context, which older copies, imports and restores did not always rewrite. Nothing decides access by
 * it any more ({@see \interactivevideo_util::require_item_in_context()}), but import still refuses a source
 * whose stored contextid is not its activity's, since files are copied from that context. The upgrade step
 * of version 2026121306 runs this once.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class item_context_repair {
    /**
     * Point every non-empty contextid that differs from its activity's module context at that context.
     *
     * A row with no contextid is left alone (the readers fall back to its annotationid), and so is a row
     * whose activity or course module no longer exists: there is no context to point it at. Portable SQL on
     * every database family. The stale rows are listed first and written after the read is closed, since
     * some drivers stream a recordset and a write to the table it reads must not interleave with it; the
     * item cache of each activity touched is invalidated, which every node sees.
     *
     * @return int The number of rows rewritten.
     */
    public static function run(): int {
        global $DB;

        $sql = "SELECT i.id, i.annotationid, ctx.id AS modulecontextid
                  FROM {interactivevideo_items} i
                  JOIN {course_modules} cm ON cm.instance = i.annotationid
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE i.contextid IS NOT NULL
                   AND i.contextid <> 0
                   AND i.contextid <> ctx.id";
        $stale = $DB->get_records_sql($sql, ['modname' => 'interactivevideo', 'contextlevel' => CONTEXT_MODULE]);

        $instances = [];
        foreach ($stale as $row) {
            $DB->set_field('interactivevideo_items', 'contextid', (int) $row->modulecontextid, ['id' => (int) $row->id]);
            $instances[(int) $row->annotationid] = true;
        }
        if ($instances) {
            // The items cache is keyed by instance id, as interactivevideo_util::invalidate_items_cache() keys it.
            \cache::make('mod_interactivevideo', 'iv_items_by_cmid')->delete_many(array_keys($instances));
        }

        return count($stale);
    }
}
