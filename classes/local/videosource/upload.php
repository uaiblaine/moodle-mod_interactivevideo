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
 * The activity form's upload panel when a video source takes the uploads ({@see upload_source}).
 *
 * The uploaddestination setting names the destination: this plugin's own storage, or the type of a source. A source
 * draws the panel only while it is registered, implements upload_source with a module of its own plugin, is ticked in
 * videosources, plays in the course and says it is available there; otherwise the form draws the panel it had before.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload {
    /** @var string The uploaddestination value of this plugin's own storage. */
    public const OWN = 'moodle';

    /**
     * The module a source's panel loads, as the import map serves it.
     *
     * @param source $source The source.
     * @return string|null The specifier, `@moodle/lms/<component>/<path>`, or null when the source takes no uploads or
     *     names a module that is not of its own plugin.
     */
    public static function module(source $source): ?string {
        if (!$source instanceof upload_source) {
            return null;
        }
        try {
            $module = $source->upload_module();
        } catch (\Throwable $e) {
            self::report($source, $e);
            return null;
        }
        // The first part of a class name is the component it belongs to, so the module is the plugin's own code.
        $component = strstr(get_class($source), '\\', true);
        $owned = '~^' . preg_quote((string) $component, '~') . '(?:/[A-Za-z0-9_]+)+$~D';
        if ($module === null || !$component || !preg_match($owned, $module)) {
            return null;
        }
        return '@moodle/lms/' . $module;
    }

    /**
     * Whether the source registered for a type takes the uploads for it, ticked or not.
     *
     * While it does, the activity's own upload path for that type stands down: the two never both draw a panel.
     *
     * @param string $type The type.
     * @return bool
     */
    public static function handed_over(string $type): bool {
        $source = registry::sources()[$type] ?? null;
        return $source !== null && self::module($source) !== null;
    }

    /**
     * The destinations the uploaddestination setting offers besides this plugin's own storage.
     *
     * @return string[] The sources' names, by type: registered, taking uploads and ticked in videosources.
     */
    public static function destinations(): array {
        $names = registry::names();
        $destinations = [];
        foreach (registry::sources() as $type => $source) {
            if (registry::is_ticked($type) && self::module($source) !== null) {
                $destinations[$type] = $names[$type];
            }
        }
        return $destinations;
    }

    /**
     * The source the form's uploads go to in a course, or null for the panel the form had before.
     *
     * @param \context_course $context The course.
     * @return upload_source|null
     */
    public static function destination(\context_course $context): ?upload_source {
        $type = (string) get_config('mod_interactivevideo', 'uploaddestination');
        if ($type === '' || $type === self::OWN) {
            return null;
        }
        $source = registry::offered($context)[$type] ?? null;
        return $source instanceof upload_source && self::module($source) !== null ? $source : null;
    }

    /**
     * The panel of the source the form's uploads go to, for the current user.
     *
     * Asked only of a user who may add an interactive video to the course, or edit the one the form is for
     * ({@see activity::authoring_course()}); anyone else gets no source panel, and the form draws the panel it had before.
     * Called while the form is drawn, after the page entered the course.
     *
     * @param int $courseid The activity's course.
     * @param int $cmid The course module edited, 0 for a new activity.
     * @return string|null The form row, or null when no source draws the panel.
     */
    public static function panel(int $courseid, int $cmid): ?string {
        $context = activity::authoring_course($courseid, $cmid);
        if ($context === null) {
            return null;
        }
        $source = self::destination($context);
        if ($source === null) {
            return null;
        }
        try {
            $html = $source->upload_panel($context);
        } catch (\Throwable $e) {
            self::report($source, $e);
            return null;
        }
        // The holder js/esm/src/video_upload.ts reads the module from; the panel inside it is the source's markup.
        return '<div data-region="interactivevideo-uploadsource" data-type="' . s($source->type()) . '" data-module="'
            . s((string) self::module($source)) . '">' . $html . '</div>';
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
