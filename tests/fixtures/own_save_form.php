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
 * A content type's form that saves on its own, never reaching the parent's process_dynamic_submission().
 *
 * The shape of local_ivpoll, local_ivquiz, local_ivquestion and local_ivcourseactivity: their save starts at
 * get_data(), runs the parent's pre_processing_data() and process_advanced_settings(), and writes the row itself.
 * It claims to be the registered form of every type, so it may open a richtext row; on create no content type
 * declares it, so it gets the empty type.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class own_save_form extends \mod_interactivevideo\form\base_form {
    /**
     * The standard hidden inputs and a title.
     *
     * @return void
     */
    public function definition() {
        $this->standard_elements(false);
        $this->_form->addElement('text', 'title', 'Title');
        $this->_form->setType('title', PARAM_TEXT);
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
     * Write the row from get_data(), without the parent's save.
     *
     * @return \stdClass The written row.
     */
    public function process_dynamic_submission() {
        global $DB;
        $fromform = $this->get_data();
        $fromform = $this->pre_processing_data($fromform);
        $fromform->advanced = $this->process_advanced_settings($fromform);
        if ($fromform->id > 0) {
            $fromform->timemodified = time();
            $DB->update_record('interactivevideo_items', $fromform);
        } else {
            $fromform->timecreated = time();
            $fromform->timemodified = $fromform->timecreated;
            $fromform->id = $DB->insert_record('interactivevideo_items', $fromform);
        }
        return $fromform;
    }
}
