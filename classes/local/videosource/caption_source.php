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

namespace mod_interactivevideo\local\videosource;

/**
 * A video source that lists the caption tracks of an activity's video and hands one of them over as WebVTT.
 *
 * Called through {@see captions} alone, after {@see activity::require_edit()} admitted the current user to the activity as
 * its editor, for the source registered for the activity's stored type, and only when the source claims the activity's
 * stored address ({@see source::claim_patterns()}). A source that does not implement this interface has no tracks. What a
 * reader may do with a track is still the source's to decide: the answer of require_edit() names the activity, its course
 * and the video it stores, and the source refuses a video it does not hand over in that course.
 *
 * What is handed over is a copy: the caller keeps it, and a later change of the track on the service does not reach it.
 * Only the document's size, signature and encoding are checked here; its cue text is the source's writing, and the
 * caller cleans it as it cleans a file a user uploads.
 *
 * A provider that supports versions of this plugin from before this interface registers it only where interface_exists()
 * finds it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface caption_source extends source {
    /**
     * The caption tracks of the video an activity plays.
     *
     * @param \stdClass $activity What {@see activity::require_edit()} answered for the activity.
     * @param int $userid The user asking, the current user.
     * @return array A list of arrays with code (letters, digits, '_' and '-', as the service names the track) and label
     *     (plain text), in the service's order; empty when the source has no track of this video to hand over.
     * @throws \moodle_exception When the service cannot be asked.
     */
    public function caption_tracks(\stdClass $activity, int $userid): array;

    /**
     * One caption track of the video an activity plays, as a WebVTT document.
     *
     * Called only for a code caption_tracks() listed in the same request. The document is the source's own writing of the
     * track, not the service's file passed through: its cues carry no markup but <b>, <i> and <u>, everything else in their
     * text escaped.
     *
     * @param \stdClass $activity What {@see activity::require_edit()} answered for the activity.
     * @param int $userid The user asking, the current user.
     * @param string $code The track's code, as caption_tracks() listed it.
     * @return string The WebVTT document, starting with its WEBVTT signature.
     * @throws \moodle_exception When the track cannot be read.
     */
    public function caption_vtt(\stdClass $activity, int $userid, string $code): string;
}
