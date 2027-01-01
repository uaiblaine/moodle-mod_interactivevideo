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
 * The address of a video or poster image that lives outside this site.
 *
 * Both are printed into href, src, style and data attributes, and a provider response or a CSV cell can carry
 * any scheme. Only an absolute http or https address is kept, so a javascript:, data: or vbscript: value, a
 * protocol-relative or relative one, and text that is not an address at all, all come back empty.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class external_url {
    /**
     * The address when it is an absolute http(s) URL that PARAM_URL keeps whole, else an empty string.
     *
     * @param string|null $url The stored or posted value.
     * @return string The address, trimmed, or ''.
     */
    public static function clean(?string $url): string {
        $url = trim((string) $url);
        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return '';
        }
        return clean_param($url, PARAM_URL) === $url ? $url : '';
    }

    /**
     * Whether a non-empty value is not an address this class keeps.
     *
     * @param string|null $url The stored or posted value.
     * @return bool True when the value has content and clean() empties it.
     */
    public static function is_refused(?string $url): bool {
        return trim((string) $url) !== '' && self::clean($url) === '';
    }
}
