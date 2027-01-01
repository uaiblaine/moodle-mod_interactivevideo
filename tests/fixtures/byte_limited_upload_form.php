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

namespace mod_interactivevideo\form;

/**
 * The upload form with a byte limit a test package can exceed, built without its constructor.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class byte_limited_upload_form extends bulk_upload_form {
    /**
     * A byte limit of ten.
     *
     * @return int[] The entry limit, then the byte limit.
     */
    protected function package_limits(): array {
        return [500, 10];
    }

    /**
     * Ask the size rule about a stored package.
     *
     * @param \stored_file $file The package.
     * @return void
     */
    public function check(\stored_file $file): void {
        $this->require_package_within_limits($file, get_file_packer('application/zip'));
    }
}
