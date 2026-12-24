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

/**
 * The decoder of site links in columns that hold a limited number of characters.
 *
 * A decoded address is longer than its token, and one longer than the column would fail the update and with it the
 * whole restore.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_interactivevideo_decode_content extends restore_decode_content {
    /** @var string[] The columns of 255 characters. */
    private const SHORT = ['iframeurl', 'char1', 'char2', 'char3'];

    /** @var int What they hold. */
    private const MAXLENGTH = 255;

    /**
     * Store a decoded row, leaving a short column whose decoded value does not fit as the backup had it.
     *
     * @param array $row The row, with its decoded values.
     * @return void
     */
    protected function update_iterator_row($row) {
        foreach (self::SHORT as $field) {
            if (isset($row[$field]) && core_text::strlen($row[$field]) > self::MAXLENGTH) {
                unset($row[$field]);
            }
        }
        parent::update_iterator_row($row);
    }
}
