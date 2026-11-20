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

namespace mod_interactivevideo\local\video;

/**
 * The uploaded-video settings, read with their defaults (the "Uploaded video" settings page).
 *
 * The DEFAULT_ constants are the single source of the defaults: settings.php declares the admin settings
 * with them, and the getters apply them on a site whose settings were never saved (a fresh install before
 * the admin tree has been visited, a PHPUnit site).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload_settings {
    /** @var int Default of videomaxbytes: 1 GB. */
    const DEFAULT_MAX_BYTES = 1073741824;

    /** @var int Default of uploadretentiondays. */
    const DEFAULT_RETENTION_DAYS = 3;

    /** @var string Default of pathtoffprobe. */
    const DEFAULT_FFPROBE_PATH = '/usr/bin/ffprobe';

    /** @var int Default of browserconvert: on. */
    const DEFAULT_BROWSER_CONVERT = 1;

    /**
     * The largest video an upload may assemble, in bytes; one of the two limits no rule mode turns off.
     *
     * @return int Bytes, more than 0.
     */
    public static function max_bytes(): int {
        $value = get_config('mod_interactivevideo', 'videomaxbytes');
        return is_numeric($value) && (int) $value > 0 ? (int) $value : self::DEFAULT_MAX_BYTES;
    }

    /**
     * How long an incomplete upload is kept, in days.
     *
     * @return int Days, more than 0.
     */
    public static function retention_days(): int {
        $value = get_config('mod_interactivevideo', 'uploadretentiondays');
        return is_numeric($value) && (int) $value > 0 ? (int) $value : self::DEFAULT_RETENTION_DAYS;
    }

    /**
     * The path of the ffprobe binary.
     *
     * @return string
     */
    public static function ffprobe_path(): string {
        $value = get_config('mod_interactivevideo', 'pathtoffprobe');
        return is_string($value) && trim($value) !== '' ? trim($value) : self::DEFAULT_FFPROBE_PATH;
    }

    /**
     * Whether the upload panel may offer to convert a video in the browser (docs/video-upload-pipeline.md, 4.10).
     *
     * A default-on checkbox: only an explicit '0' turns it off, so a site that never saved the setting, or lost
     * the row, keeps the offer as installed.
     *
     * @return bool
     */
    public static function browser_convert(): bool {
        return get_config('mod_interactivevideo', 'browserconvert') !== '0';
    }

    /**
     * The acknowledgement text shown with a warning, as the administrator wrote it, multilang included.
     *
     * @return string Plain text in the viewer's language: the administrator's text with its multilang resolved, or the
     *     lang string when the setting is empty.
     */
    public static function ack_message(): string {
        $value = get_config('mod_interactivevideo', 'videoackmessage');
        if (is_string($value) && trim($value) !== '') {
            return format_string(trim($value), true, ['context' => \context_system::instance(), 'escape' => false]);
        }
        return get_string('videoackmessage_default', 'mod_interactivevideo');
    }
}
