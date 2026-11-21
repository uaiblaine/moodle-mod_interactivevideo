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

use mod_interactivevideo\local\video\rule_set;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The admin form of the uploaded-video rules: one mode per rule and the repeatable accepted-format rows.
 *
 * The element names and the validation are {@see rule_set}'s ({@see rule_set::to_form_data()},
 * {@see rule_set::validate_form_data()}), so the round trip is tested there without a page. The custom
 * data "repeats" is the number of rows to draw before the user adds any, and "unenforced", when true, labels the modes as
 * not enforced: the site has no usable ffprobe.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class video_rules_form extends \moodleform {
    /**
     * Define the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('header', 'modesheader', get_string('videorulesmodes', 'mod_interactivevideo'));
        $mform->addElement('static', 'modesintro', '', get_string('videorulesmodes_desc', 'mod_interactivevideo'));
        if (!empty($this->_customdata['unenforced'])) {
            // Still editable, so the rules are ready when ffprobe is installed; until then nothing applies them.
            $mform->addElement('static', 'modesunenforced', '', get_string('videorulesunenforced', 'mod_interactivevideo'));
        }
        $modes = [];
        foreach (rule_set::MODES as $mode) {
            $modes[$mode] = rule_set::mode_label($mode);
        }
        foreach (rule_set::RULES as $rule) {
            $mform->addElement('select', 'mode_' . $rule, rule_set::rule_label($rule), $modes);
            $mform->setDefault('mode_' . $rule, rule_set::MODE_OFF);
        }

        $mform->addElement('header', 'rowsheader', get_string('videorulesrows', 'mod_interactivevideo'));
        $mform->addElement('static', 'rowsintro', '', get_string('videorulesrows_desc', 'mod_interactivevideo'));
        $multiple = ['multiple' => 'multiple', 'size' => 4];
        $elements = [
            $mform->createElement('text', 'rowname', get_string('videorulesrowname', 'mod_interactivevideo'), ['size' => 30]),
            $mform->createElement(
                'select',
                'rowcontainers',
                get_string('videorulesrowcontainers', 'mod_interactivevideo'),
                rule_set::CONTAINERS,
                $multiple
            ),
            $mform->createElement(
                'select',
                'rowvideocodecs',
                get_string('videorulesrowvideocodecs', 'mod_interactivevideo'),
                rule_set::VIDEO_CODECS,
                $multiple
            ),
            $mform->createElement(
                'select',
                'rowaudiocodecs',
                get_string('videorulesrowaudiocodecs', 'mod_interactivevideo'),
                rule_set::AUDIO_CODECS,
                $multiple
            ),
            $mform->createElement(
                'select',
                'rowvideoprofiles',
                get_string('videorulesrowvideoprofiles', 'mod_interactivevideo'),
                rule_set::PROFILES,
                $multiple
            ),
            $mform->createElement(
                'select',
                'rowchromas',
                get_string('videorulesrowchromas', 'mod_interactivevideo'),
                rule_set::CHROMAS,
                $multiple
            ),
            $mform->createElement('text', 'rowmaxshortside', get_string('videorulesrowmaxshortside', 'mod_interactivevideo')),
            $mform->createElement('text', 'rowmaxlongside', get_string('videorulesrowmaxlongside', 'mod_interactivevideo')),
            $mform->createElement('text', 'rowmaxfps', get_string('videorulesrowmaxfps', 'mod_interactivevideo')),
            $mform->createElement('text', 'rowmaxbitrate', get_string('videorulesrowmaxbitrate', 'mod_interactivevideo')),
            $mform->createElement(
                'text',
                'rowmaxaudiochannels',
                get_string('videorulesrowmaxaudiochannels', 'mod_interactivevideo')
            ),
            $mform->createElement('text', 'rowmaxbitdepth', get_string('videorulesrowmaxbitdepth', 'mod_interactivevideo')),
            $mform->createElement('advcheckbox', 'rowindexfirst', get_string('videorulesrowindexfirst', 'mod_interactivevideo')),
            $mform->createElement('advcheckbox', 'rowdelete', get_string('videorulesrowdelete', 'mod_interactivevideo')),
        ];
        $options = [
            'rowname' => ['type' => PARAM_TEXT],
            'rowmaxshortside' => ['type' => PARAM_RAW_TRIMMED],
            'rowmaxlongside' => ['type' => PARAM_RAW_TRIMMED],
            'rowmaxfps' => ['type' => PARAM_RAW_TRIMMED],
            'rowmaxbitrate' => ['type' => PARAM_RAW_TRIMMED],
            'rowmaxaudiochannels' => ['type' => PARAM_RAW_TRIMMED],
            'rowmaxbitdepth' => ['type' => PARAM_RAW_TRIMMED],
        ];
        $this->repeat_elements(
            $elements,
            max(1, (int) ($this->_customdata['repeats'] ?? 1)),
            $options,
            'rowrepeats',
            'rowadd',
            1,
            get_string('videorulesaddrow', 'mod_interactivevideo'),
            true
        );

        $this->add_action_buttons();
    }

    /**
     * Validate the submitted rules.
     *
     * @param array $data The submitted values.
     * @param array $files The submitted files.
     * @return array Element name => message.
     */
    public function validation($data, $files) {
        return array_merge(parent::validation($data, $files), rule_set::validate_form_data($data));
    }
}
