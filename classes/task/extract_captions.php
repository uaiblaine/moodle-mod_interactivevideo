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
use mod_interactivevideo\local\video\ffprobe_status;

/**
 * Extracts the captions embedded in one video ({@see embedded_captions}): a ready upload, or an activity video uploaded
 * before the extraction existed or whose captions were cleaned up.
 *
 * Queued by the finaliser of a ready upload, whose video then waits in the uploader's draft area, and by the view of an
 * activity whose video has no captions manifest; deduplicated on the content hash, so a video viewed by a whole class
 * waits in one row. It runs on any node, possibly a cron container started for it: it finds a file with that content hash
 * in the activity video area, or else in a draft area, reads it where the file system keeps it (with tool_objectfs,
 * fetched back from the bucket first), and writes the files under the content hash's lock. A video extracted meanwhile,
 * or in neither area any more, leaves nothing to do. A video whose last extraction never ended has an error manifest
 * and is left alone for a day ({@see embedded_captions::extract()}), however often it is queued. A site where no node
 * has ffprobe ({@see ffprobe_status}) ends the run at once; a node lacking a binary that another node has fails it, and
 * core retries it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class extract_captions extends \core\task\adhoc_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_extract_captions', 'mod_interactivevideo');
    }

    /**
     * Queue the extraction of a video's captions, unless one is queued already.
     *
     * @param string $contenthash The video's content hash.
     * @return void
     */
    public static function queue(string $contenthash): void {
        if (!embedded_captions::is_hash($contenthash)) {
            return;
        }
        $task = new self();
        $task->set_custom_data(['contenthash' => $contenthash]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Extract the captions, when the video still has none and is still an activity's.
     *
     * @return void
     * @throws \moodle_exception ffprobemissing (this node lacks the binary) or ffprobetimeout, so core retries the run.
     */
    public function execute(): void {
        global $DB;
        if (!ffprobe_status::can_run_here()) {
            // No retry: no node has ffprobe, and the view queues the video again once one does.
            mtrace('ffprobe is not available: no captions extracted.');
            return;
        }
        $contenthash = (string) ($this->get_custom_data()->contenthash ?? '');
        if (!embedded_captions::is_hash($contenthash) || embedded_captions::manifest($contenthash) !== null) {
            return;
        }
        $fileid = false;
        foreach ([['mod_interactivevideo', 'video'], ['user', 'draft']] as [$component, $filearea]) {
            $fileid = $DB->get_field_select(
                'files',
                'MIN(id)',
                'component = :component AND filearea = :filearea AND contenthash = :contenthash AND filename <> :dot',
                ['component' => $component, 'filearea' => $filearea, 'contenthash' => $contenthash, 'dot' => '.']
            );
            if ($fileid) {
                break;
            }
        }
        $file = $fileid ? get_file_storage()->get_file_by_id((int) $fileid) : false;
        if (!$file) {
            return;
        }
        $this->extractor()->extract_stored_file($file);
    }

    /**
     * The extractor; a test replaces it through a subclass.
     *
     * @return embedded_captions
     */
    protected function extractor(): embedded_captions {
        return embedded_captions::from_config();
    }
}
