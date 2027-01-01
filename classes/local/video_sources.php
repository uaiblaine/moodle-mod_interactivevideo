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
 * The videos an interactive video activity plays to its learners.
 *
 * Two places hold one: the activity's own video (videourl and type, when its source is a link: view.php plays it with
 * the player named by type), and the tracks of a video track interaction (local_ivvideotrack), which replace the player
 * with another video while the learner watches. Those are kept in the interaction's content as JSON, a files list whose
 * entries carry the video URL in video and the player in type; local_ivvideotrack's main.js loads the player from
 * exactly those two members.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class video_sources implements video_source_provider {
    /** @var string The interaction type of local_ivvideotrack, whose rows list further videos. */
    const VIDEOTRACK_TYPE = 'videotrack';

    /**
     * The activity's own video and the tracks of its video track interactions.
     *
     * @param \stdClass $cm The course module row.
     * @return array A list of ['type' => player type, 'url' => video URL].
     */
    public static function videos_for_cm(\stdClass $cm): array {
        global $DB;

        $instance = $DB->get_record('interactivevideo', ['id' => $cm->instance], 'id, source, type, videourl');
        if (!$instance) {
            return [];
        }
        $sources = [];
        // As view.php decides: any other source is an uploaded file, played by html5video, which looks nothing up.
        if ($instance->source == 'url') {
            $sources[] = ['type' => (string) $instance->type, 'url' => (string) $instance->videourl];
        }
        foreach (\interactivevideo_util::get_cached_items((int) $instance->id) as $item) {
            if ($item->type !== self::VIDEOTRACK_TYPE || empty($item->content)) {
                continue;
            }
            $content = json_decode((string) $item->content);
            if (!is_object($content) || !isset($content->files) || !is_array($content->files)) {
                continue;
            }
            foreach ($content->files as $file) {
                if (is_object($file) && isset($file->video, $file->type) && is_string($file->video) && is_string($file->type)) {
                    $sources[] = ['type' => $file->type, 'url' => $file->video];
                }
            }
        }
        return $sources;
    }
}
