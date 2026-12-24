<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo\local;

/**
 * What every request this plugin sends through Moodle's \curl asks of it.
 *
 * Core's \curl accepts any certificate unless told otherwise. A site whose servers use a private certificate
 * authority adds it to the system store or to PHP's curl.cainfo.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class outbound {
    /**
     * The options of a request: the server's certificate is verified, whatever else is asked.
     *
     * @param array $options The request's own options, its timeouts among them.
     * @return array
     */
    public static function options(array $options): array {
        return ['CURLOPT_SSL_VERIFYPEER' => true, 'CURLOPT_SSL_VERIFYHOST' => 2] + $options;
    }
}
