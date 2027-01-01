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

/**
 * A content type's form whose get_data() names another row and another type after the parent's has run.
 *
 * local_ivtranscript and local_ivaudiotrack set the type in their get_data() after calling the parent's;
 * this one goes further, as a form could, so that what the parent's save writes afterwards can be observed.
 * It declares itself the registered form of every type, which no real form can, so the class check lets it
 * open a richtext row.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class retyping_form extends \mod_interactivevideo\form\base_form {
    /** @var int The row get_data() names in place of the one the form was opened for. */
    public static $otherid = 0;

    /**
     * Declare the standard hidden inputs, as every content type's form does.
     *
     * @return void
     */
    public function definition() {
        $this->standard_elements(false);
    }

    /**
     * Claim to be the form of every type.
     *
     * @param string $type The interaction type name.
     * @return string|null This class.
     */
    protected function registered_form_class(string $type): ?string {
        return static::class;
    }

    /**
     * The parent's data, then another row, another type and a title to find the written row by.
     *
     * @return \stdClass|null The submitted data, or null when the form did not validate.
     */
    public function get_data() {
        $data = parent::get_data();
        if ($data !== null) {
            $data->id = self::$otherid;
            $data->type = 'iframe';
            $data->title = 'Written by the fixture';
        }
        return $data;
    }
}
