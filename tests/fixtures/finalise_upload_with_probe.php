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

namespace mod_interactivevideo\tests\fixtures;

use mod_interactivevideo\local\video\ffprobe;

/**
 * The finalise_upload task with its measurer replaced, the way a subclass may: through probe().
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class finalise_upload_with_probe extends \mod_interactivevideo\task\finalise_upload {
    /** @var ffprobe|null The measurer every instance uses. */
    public static ?ffprobe $probe = null;

    /**
     * The measurer set on the class.
     *
     * @return ffprobe
     */
    protected function probe(): ffprobe {
        return self::$probe;
    }
}
