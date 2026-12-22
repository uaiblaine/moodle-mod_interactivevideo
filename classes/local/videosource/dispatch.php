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
 * Asks the video sources about an activity's form, save, restore and poster.
 *
 * What a source is told of an activity is read from its row here, never from the request.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dispatch {
    /**
     * The sources that take part.
     *
     * @return activity_source[] By type.
     */
    private static function sources(): array {
        return array_filter(registry::sources(), function (source $source): bool {
            return $source instanceof activity_source;
        });
    }

    /**
     * The video types the activity form accepts: the given ones, and the type of the source that plays the stored video,
     * so that the activity can still be edited after its source was unticked.
     *
     * @param string[] $types The ticked types.
     * @param int $instanceid The activity being edited, 0 for a new one.
     * @return string[]
     */
    public static function types(array $types, int $instanceid): array {
        $sources = self::sources();
        $current = $sources ? self::stored($instanceid) : null;
        if ($current === null || $current->source !== 'url') {
            return $types;
        }
        foreach ($sources as $type => $source) {
            if (!in_array($type, $types, true) && registry::claims($source, (string) $current->videourl)) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * Let the sources add to the activity form. A source that fails adds nothing.
     *
     * @param \MoodleQuickForm $mform The form.
     * @param int $courseid The course.
     * @param int $instanceid The activity being edited, 0 for a new one.
     * @return void
     */
    public static function form_elements(\MoodleQuickForm $mform, int $courseid, int $instanceid): void {
        foreach (self::sources() as $source) {
            try {
                $source->form_elements($mform, \context_course::instance($courseid), self::stored($instanceid));
            } catch (\Throwable $e) {
                registry::report($source, $e->getMessage());
            }
        }
    }

    /**
     * What the sources say is wrong with the submitted form. A source that fails refuses the submission.
     *
     * @param array $data The submitted data.
     * @param int $courseid The course.
     * @param int $instanceid The activity being edited, 0 for a new one.
     * @return array Error messages by element name.
     */
    public static function validate(array $data, int $courseid, int $instanceid): array {
        $errors = [];
        foreach (self::sources() as $source) {
            try {
                $errors += $source->validate($data, \context_course::instance($courseid), self::stored($instanceid));
            } catch (\Throwable $e) {
                registry::report($source, $e->getMessage());
                $errors += ['videourl' => get_string('videosourceunchecked', 'mod_interactivevideo')];
            }
        }
        return $errors;
    }

    /**
     * Ask the sources before an activity is written. A source that throws stops the save.
     *
     * @param \stdClass $data The activity about to be written.
     * @param int $instanceid The activity being updated, 0 for a new one.
     * @return void
     * @throws \moodle_exception When a source refuses the video.
     */
    public static function before_save(\stdClass $data, int $instanceid): void {
        global $USER;
        foreach (self::sources() as $source) {
            $context = \context_course::instance((int) $data->course);
            $source->before_save($data, $context, self::stored($instanceid), (int) $USER->id);
        }
    }

    /**
     * Tell the sources of an activity about to be restored. A source that fails does not stop the restore.
     *
     * @param \stdClass $instance The row about to be inserted.
     * @param int $userid The user restoring.
     * @param string $restoreid The restore.
     * @return void
     */
    public static function restored(\stdClass $instance, int $userid, string $restoreid): void {
        foreach (self::sources() as $source) {
            try {
                $context = \context_course::instance((int) $instance->course);
                $source->restored(clone $instance, $context, $userid, $restoreid);
            } catch (\Throwable $e) {
                registry::report($source, $e->getMessage());
            }
        }
    }

    /**
     * The poster a source has for an activity without one.
     *
     * @param \stdClass $instance The activity: source, videourl and posterimage.
     * @param int $cmid Its course module id.
     * @return string|null The address, not escaped, or null to leave the activity as it is.
     */
    public static function missing_poster(\stdClass $instance, int $cmid): ?string {
        if ($instance->source !== 'url' || trim((string) $instance->posterimage) !== '') {
            return null;
        }
        foreach (self::sources() as $source) {
            try {
                $url = $source->image_url($cmid, (string) $instance->videourl, 'thumbnail');
            } catch (\Throwable $e) {
                registry::report($source, $e->getMessage());
                continue;
            }
            if ($url !== null) {
                return $url->out(false);
            }
        }
        return null;
    }

    /**
     * An activity as a source is shown it.
     *
     * @param int $instanceid The activity, 0 for a new one.
     * @return \stdClass|null id, course, source, type and videourl.
     */
    private static function stored(int $instanceid): ?\stdClass {
        global $DB;
        if ($instanceid <= 0) {
            return null;
        }
        return $DB->get_record('interactivevideo', ['id' => $instanceid], 'id, course, source, type, videourl') ?: null;
    }
}
