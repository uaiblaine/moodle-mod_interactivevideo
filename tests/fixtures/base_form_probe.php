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
 * A content type's edit form, reduced to the part that matters for authorisation.
 *
 * base_form itself declares no elements, so get_data() on a bare one has nothing to return and the
 * override that forces the fields deciding where a row lands cannot be observed. Every real content
 * type calls standard_elements(), which is what declares the hidden inputs those fields arrive in;
 * this does the same. No content type declares this class, so it takes the richtext type, which a
 * save of a form no content type declares would otherwise refuse.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class base_form_probe extends \mod_interactivevideo\form\base_form {
    /**
     * Declare the standard hidden inputs, as every content type's form does.
     *
     * @return void
     */
    public function definition() {
        $this->standard_elements(false);
    }

    /**
     * The type of the form richtext declares, as if this were it.
     *
     * @return string The interaction type name.
     */
    protected function authoritative_type(): string {
        return 'richtext';
    }
}
