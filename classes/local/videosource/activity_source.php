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
 * A video source that takes part in the activity's form, save, restore and poster.
 *
 * Every method is called for every activity, whatever its type and whether or not the source is ticked in the settings:
 * the source looks at the URL and ignores the videos that are not its own.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface activity_source extends source {
    /**
     * Add to the activity form, above the video URL field.
     *
     * @param \MoodleQuickForm $mform The form.
     * @param \context $context The course's context.
     * @param \stdClass|null $current The stored activity (id, course, source, type, videourl), null for a new one.
     * @return void
     */
    public function form_elements(\MoodleQuickForm $mform, \context $context, ?\stdClass $current): void;

    /**
     * Validate the submitted activity form.
     *
     * @param array $data The submitted data.
     * @param \context $context The course's context.
     * @param \stdClass|null $current The stored activity, null for a new one.
     * @return array Error messages by element name.
     */
    public function validate(array $data, \context $context, ?\stdClass $current): array;

    /**
     * Refuse a video that may not be stored, or record what storing it takes.
     *
     * Called before the activity is written, by the form and by every other way of adding or updating an activity, so
     * it does not assume that validate() ran.
     *
     * @param \stdClass $data The data interactivevideo_add_instance() or interactivevideo_update_instance() was given.
     * @param \context $context The course's context.
     * @param \stdClass|null $current The stored activity, null for a new one.
     * @param int $userid The user saving.
     * @return void
     * @throws \moodle_exception When the video may not be stored.
     */
    public function before_save(\stdClass $data, \context $context, ?\stdClass $current, int $userid): void;

    /**
     * Decide what a restored, duplicated or imported activity may do with its video, before it is written.
     *
     * The activity is restored whatever happens here.
     *
     * @param \stdClass $instance A copy of the row about to be inserted.
     * @param \context $context The target course's context.
     * @param int $userid The user restoring.
     * @param string $restoreid The restore, for a source that limits its work per restore.
     * @return void
     */
    public function restored(\stdClass $instance, \context $context, int $userid, string $restoreid): void;

    /**
     * The address of an image of the video, or null when the source has none.
     *
     * The address is kept in the course's cached information and shown to everybody who sees the activity on the course
     * page, so it must not grant anything by itself. The script behind it asks {@see activity::require_poster()}.
     *
     * @param int $cmid The course module id.
     * @param string $videourl The stored URL.
     * @param string $kind What the image is for: 'thumbnail', the poster. Answer null for a kind you do not know.
     * @return \moodle_url|null
     */
    public function image_url(int $cmid, string $videourl, string $kind): ?\moodle_url;
}
