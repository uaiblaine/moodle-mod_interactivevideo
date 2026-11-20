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

use mod_interactivevideo\local\video\video_report;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The filters of the report of the videos outside the standard: a course and a status.
 *
 * Posted with the session key like any moodleform; videoreport.php answers a valid submission with a redirect to the
 * report's own URL carrying only the two filters ({@see self::filter_params()}), so a filtered report has a URL to
 * share and download from, and no session key lands in a URL (logs, referrers).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class video_report_filter_form extends \moodleform {
    /**
     * Define the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $mform->addElement('course', 'courseid', get_string('videoreport_course', 'mod_interactivevideo'), [
            'multiple' => false,
            'includefrontpage' => false,
        ]);
        $mform->setType('courseid', PARAM_INT);

        $outcomes = ['' => get_string('videoreport_filter_all', 'mod_interactivevideo')];
        foreach (video_report::FILTERS as $outcome) {
            $outcomes[$outcome] = video_report::status_label($outcome);
        }
        $mform->addElement('select', 'outcome', get_string('videoreport_status', 'mod_interactivevideo'), $outcomes);
        $mform->setType('outcome', PARAM_ALPHA);

        $this->add_action_buttons(false, get_string('videoreport_filter', 'mod_interactivevideo'));
    }

    /**
     * The URL parameters of submitted filters: a course other than the site and an outcome of the report's own,
     * each left out when empty or not one of those.
     *
     * @param \stdClass $data What get_data() returned.
     * @return array courseid and outcome, each only when set.
     */
    public static function filter_params(\stdClass $data): array {
        $params = [];
        $courseid = (int) ($data->courseid ?? 0);
        if ($courseid > 0 && $courseid != SITEID) {
            $params['courseid'] = $courseid;
        }
        $outcome = (string) ($data->outcome ?? '');
        if (in_array($outcome, video_report::FILTERS, true)) {
            $params['outcome'] = $outcome;
        }
        return $params;
    }
}
