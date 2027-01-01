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
 * The videos a Flexbook plays to its learners through this plugin's players.
 *
 * Flexbook's video page is this plugin's own content type ({@see \mod_interactivevideo\main}): its row keeps the player
 * type in char1 and the address in content, and amd/src/fbmain.js loads the player from exactly those two. So the list is
 * kept here, where the row is written, and {@see metadata_lookup::sources_for()} uses it for a Flexbook that brings none.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class flexbook_video_sources implements video_source_provider {
    /**
     * The linked videos of a Flexbook's video pages.
     *
     * @param \stdClass $cm The course module row of the Flexbook.
     * @return array A list of ['type' => player type, 'url' => video URL].
     */
    public static function videos_for_cm(\stdClass $cm): array {
        global $DB;

        $sources = [];
        $pages = $DB->get_records(
            'flexbook_items',
            ['annotationid' => $cm->instance, 'type' => 'interactivevideo'],
            'id',
            'id, char1, content'
        );
        foreach ($pages as $page) {
            // An uploaded file is played by html5video, which looks nothing up.
            if (strpos((string) $page->content, '@@PLUGINFILE@@') === 0) {
                continue;
            }
            $sources[] = ['type' => (string) $page->char1, 'url' => (string) $page->content];
        }
        return $sources;
    }
}
