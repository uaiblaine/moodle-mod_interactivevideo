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
 * The upload form, with something else done between the unpacking of the package and its reading.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class interrupted_upload_form extends bulk_upload_form {
    /** @var \Closure|null What is done meanwhile, once. */
    public static ?\Closure $meanwhile = null;

    /**
     * Do it, then read the package.
     *
     * @param \stdClass $fromform The submitted data.
     * @param \stored_file|false $annotationfile The package's annotations.json.
     * @param array $prevent Content types the editor asked to leave out.
     * @param int $unpackedid The draft item the package was unpacked into.
     * @return \stdClass
     */
    protected function import_unpacked(\stdClass $fromform, $annotationfile, array $prevent, int $unpackedid): \stdClass {
        $meanwhile = self::$meanwhile;
        self::$meanwhile = null;
        if ($meanwhile) {
            $meanwhile();
        }
        return parent::import_unpacked($fromform, $annotationfile, $prevent, $unpackedid);
    }
}
