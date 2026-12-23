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
 * A video source that also decides what happens to its videos when an activity is edited, saved, restored and drawn.
 *
 * A source that implements this interface is called for the activity form, its validation, every save, every restore
 * and the activity's poster ({@see dispatch}). A source that implements {@see source} alone is called for none of them.
 * A provider that supports versions of this plugin from before this interface registers it only where
 * interface_exists() finds it.
 *
 * Every method is asked about every activity, whatever its type, and decides from the URL or the data whether the video
 * is its own. Whether the administrator ticked the source is the source's to ask where it matters
 * ({@see registry::is_ticked()}): a published activity keeps its video when the source is unticked.
 *
 * The arguments this interface adds to the methods of {@see source} are optional only so that a class can implement
 * both; this plugin always passes them.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface activity_source extends source {
    /**
     * Refuse storing a video of this source that the user may not store, and record what storing it takes.
     *
     * Called before the activity's row is written, on add and on update, whichever route saves it (the form, the course
     * page's drop, a CSV, a generator), so validate() having been called is not assumed. A refusal is thrown.
     *
     * @param \stdClass $data The activity about to be written, as add_instance and update_instance receive it. A source
     *     whose own panel posted the video may set videourl on it.
     * @param \context $context The course's context.
     * @param \stdClass|null $current The activity's stored row (id, course, source, type, videourl), null for a new one.
     * @param int $userid The user saving.
     * @return void
     * @throws \moodle_exception When the video may not be stored.
     */
    #[\Override]
    public function before_save(\stdClass $data, \context $context, ?\stdClass $current = null, int $userid = 0): void;

    /**
     * Decide what a restored, duplicated or copied activity may do with its video, before its row is inserted.
     *
     * Must not end the restore: what the source cannot give stays stored and unplayable.
     *
     * @param \stdClass $instance The row about to be inserted: course, source, type and videourl as they will be stored.
     * @param \context $context The target course's context.
     * @param int $userid The user restoring.
     * @param string $restoreid The restore, for a source that bounds its work per restore.
     * @return void
     */
    #[\Override]
    public function restored(\stdClass $instance, \context $context, int $userid = 0, string $restoreid = ''): void;

    /**
     * The URL to store for a video this source's own panel put in the form, or null when the form carries none.
     *
     * An answer makes the form store a URL of this source's type, whatever URL was posted. '' is an answer: the panel
     * posted a video the source cannot name, which validate() refuses.
     *
     * @param array $data The submitted form data.
     * @return string|null
     */
    public function posted_video(array $data): ?string;

    /**
     * The address of an image of a video an activity plays, or null when the source has none for it.
     *
     * The address is stored in the course's cached module information and printed for everybody who sees the course
     * page, so it carries no token and grants nothing: whoever answers it decides on each request
     * ({@see activity::require_poster()}).
     *
     * @param int $cmid The activity's course module id.
     * @param string $videourl The URL the activity stores.
     * @param string $kind 'thumbnail' for the poster, 'preview' for the animated image of the card, 'clip' for a short silent
     *     video the card plays instead of the animated image. A source answers null for a kind it does not know.
     * @return \moodle_url|null
     */
    public function image_url(int $cmid, string $videourl, string $kind): ?\moodle_url;

    /**
     * Whether this source has animated previews, so that the appearance option for them is offered.
     *
     * @return bool
     */
    public function has_previews(): bool;
}
