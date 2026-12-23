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
 * Calls the video sources that take part in an activity's form, save, restore and poster.
 *
 * Only sources that implement {@see activity_source} are called, each about every activity, ticked or not: a source
 * decides from the URL or the data whether the video is its own. What a source stores or reads is taken from the
 * activity's row and the course's context, resolved here, never from a posted context.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dispatch {
    /**
     * The registered sources that take part, by type.
     *
     * @return activity_source[]
     */
    public static function sources(): array {
        return array_filter(registry::sources(), fn(source $source): bool => $source instanceof activity_source);
    }

    /**
     * The video types the activity form recognises: the given ones, plus the type of a source that claims the video the
     * activity already stores, so that the activity stays editable while its source is unticked.
     *
     * @param array $types The types recognised so far.
     * @param int $instanceid The activity being edited, 0 for a new one; from the server, never the post.
     * @return array
     */
    public static function types(array $types, int $instanceid): array {
        $current = self::stored($instanceid);
        if ($current === null || $current->source !== 'url') {
            return $types;
        }
        foreach (self::sources() as $type => $source) {
            if (!in_array($type, $types, true) && registry::claims($source, (string) $current->videourl)) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * Let each source add its part to the activity form. A source that throws adds nothing.
     *
     * @param \MoodleQuickForm $mform The form, as far as it is built.
     * @param int $courseid The activity's course.
     * @param int $instanceid The activity being edited, 0 for a new one.
     * @return void
     */
    public static function form_elements(\MoodleQuickForm $mform, int $courseid, int $instanceid): void {
        $current = self::stored($instanceid);
        foreach (self::sources() as $source) {
            try {
                $source->form_elements($mform, \context_course::instance($courseid), $current);
            } catch (\Throwable $e) {
                self::report($source, $e);
            }
        }
    }

    /**
     * The URL to store for a video a source's panel put in the form, with that source's type.
     *
     * @param array $data The submitted form data.
     * @return array|null ['type' => string, 'videourl' => string], or null when no source's panel posted a video.
     */
    public static function posted_video(array $data): ?array {
        foreach (self::sources() as $type => $source) {
            $videourl = $source->posted_video($data);
            if ($videourl !== null) {
                return ['type' => $type, 'videourl' => $videourl];
            }
        }
        return null;
    }

    /**
     * Turn a video a source's panel put in the form into the record the activity stores: a URL of the source's type.
     *
     * @param \stdClass $data The form's data, changed in place.
     * @return void
     */
    public static function store_posted(\stdClass $data): void {
        $posted = self::posted_video((array) $data);
        if ($posted === null) {
            return;
        }
        $data->source = 'url';
        $data->type = $posted['type'];
        $data->video = 0;
        $data->videourl = $posted['videourl'];
    }

    /**
     * What the sources say is wrong with a submitted activity form.
     *
     * A source that throws while it validates refuses the submission under the URL field.
     *
     * @param array $data The submitted data.
     * @param int $courseid The activity's course.
     * @param int $instanceid The activity being edited, 0 for a new one; from the server, never the post.
     * @return array Error messages keyed by element name.
     */
    public static function validate(array $data, int $courseid, int $instanceid): array {
        $current = self::stored($instanceid);
        $errors = [];
        foreach (self::sources() as $source) {
            try {
                $errors += $source->validate($data, \context_course::instance($courseid), $current);
            } catch (\Throwable $e) {
                self::report($source, $e);
                $errors += ['videourl' => get_string('videosource_unchecked', 'mod_interactivevideo')];
            }
        }
        return $errors;
    }

    /**
     * Ask each source to take or refuse the video an activity is about to be saved with, before its row is written.
     *
     * @param \stdClass $data The activity as it is about to be saved.
     * @param int $userid The user saving it.
     * @param bool $new Whether the activity is being added: it has no stored row then, whatever instance its data names.
     * @return void
     * @throws \moodle_exception When a source refuses the video.
     */
    public static function before_save(\stdClass $data, int $userid, bool $new = false): void {
        $current = $new ? null : self::stored((int) ($data->instance ?? 0));
        foreach (self::sources() as $source) {
            $source->before_save($data, \context_course::instance((int) $data->course), $current, $userid);
        }
    }

    /**
     * Tell each source of an activity about to be restored. A source that throws does not end the restore.
     *
     * @param \stdClass $instance The row about to be inserted.
     * @param int $userid The user restoring.
     * @param string $restoreid The restore.
     * @return void
     */
    public static function restored(\stdClass $instance, int $userid, string $restoreid): void {
        foreach (self::sources() as $source) {
            try {
                // A copy: the row that is inserted is not a source's to change.
                $source->restored(clone $instance, \context_course::instance((int) $instance->course), $userid, $restoreid);
            } catch (\Throwable $e) {
                self::report($source, $e);
            }
        }
    }

    /**
     * The address a source has for an image of an activity's video.
     *
     * @param int $cmid The activity's course module id.
     * @param string $videourl The URL the activity stores.
     * @param string $kind 'thumbnail', 'preview' or 'clip' ({@see activity_source::image_url()}).
     * @return string|null The absolute address, unescaped, or null when no source has one.
     */
    public static function image_url(int $cmid, string $videourl, string $kind): ?string {
        foreach (self::sources() as $source) {
            try {
                $url = $source->image_url($cmid, $videourl, $kind);
            } catch (\Throwable $e) {
                self::report($source, $e);
                continue;
            }
            if ($url !== null) {
                return $url->out(false);
            }
        }
        return null;
    }

    /**
     * The poster a page prints: the stored one when it is an address, else the thumbnail a source has for the video, else
     * the stored value as it was.
     *
     * The value handed back still goes through each page's own cleaning and escaping, as the stored one always did; an
     * uploaded custom poster is decided by the caller before or after, and wins.
     *
     * @param string $poster The stored poster.
     * @param int $cmid The activity's course module id.
     * @param string $videourl The activity's stored video URL.
     * @return string
     */
    public static function poster_or_thumbnail(string $poster, int $cmid, string $videourl): string {
        if (\mod_interactivevideo\local\external_url::clean($poster) !== '') {
            return $poster;
        }
        return self::image_url($cmid, $videourl, 'thumbnail') ?? $poster;
    }

    /**
     * The poster shown for an activity that has none stored or uploaded: the one its video's source gives, else the
     * generated image.
     *
     * For showing only: stored, either would stand for a choice of the teacher, and the first is bound to this module.
     *
     * @param \cm_info $cm The activity.
     * @return string The address, unescaped, or the generated image's data URI.
     */
    public static function fallback_poster(\cm_info $cm): string {
        global $OUTPUT;
        $address = \mod_interactivevideo\local\external_url::clean($cm->customdata['bunnyposter'] ?? '');
        return $address !== '' ? $address : $OUTPUT->get_generated_image_for_id($cm->id);
    }

    /**
     * Whether any source has animated previews.
     *
     * @return bool
     */
    public static function has_previews(): bool {
        foreach (self::sources() as $source) {
            try {
                if ($source->has_previews()) {
                    return true;
                }
            } catch (\Throwable $e) {
                self::report($source, $e);
            }
        }
        return false;
    }

    /**
     * The stored row of an activity, as a source is shown it.
     *
     * @param int $instanceid The activity, 0 for a new one.
     * @return \stdClass|null id, course, source, type and videourl, or null when there is no such activity.
     */
    private static function stored(int $instanceid): ?\stdClass {
        global $DB;
        if ($instanceid <= 0) {
            return null;
        }
        return $DB->get_record('interactivevideo', ['id' => $instanceid], 'id, course, source, type, videourl') ?: null;
    }

    /**
     * Note that a source failed where its failure is not the caller's answer.
     *
     * @param source $source The source.
     * @param \Throwable $e What it threw.
     * @return void
     */
    private static function report(source $source, \Throwable $e): void {
        $class = get_class($source);
        debugging("mod_interactivevideo: the video source {$class} failed: {$e->getMessage()}", DEBUG_DEVELOPER);
    }
}
