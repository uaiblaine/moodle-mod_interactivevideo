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

/**
 * Admin page of the uploaded-video rules: the accepted formats and the mode of each rule.
 *
 * Registered in settings.php as the external page mod_interactivevideo_videorules, which requires
 * moodle/site:config. Each save stores the rules under a new revision.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use mod_interactivevideo\form\video_rules_form;
use mod_interactivevideo\local\video\rule_set;

admin_externalpage_setup('mod_interactivevideo_videorules');

$url = new moodle_url('/mod/interactivevideo/videorules.php');
$rules = rule_set::load();
$ffprobe = \mod_interactivevideo\local\video\ffprobe_status::get();
$unenforced = !\mod_interactivevideo\local\video\ffprobe_status::site_has_ffprobe();
$form = new video_rules_form($url, ['repeats' => count($rules->rows), 'unenforced' => $unenforced]);

if ($form->is_cancelled()) {
    redirect(new moodle_url('/admin/settings.php', ['section' => 'mod_interactivevideo_uploadedvideo']));
}
if ($data = $form->get_data()) {
    $saved = rule_set::from_form_data((array) $data)->save();
    redirect(
        $url,
        get_string('videorulessaved', 'mod_interactivevideo', $saved->revision),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}
$form->set_data($rules->to_form_data());

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('videorules', 'mod_interactivevideo'));
if ($unenforced) {
    echo $OUTPUT->notification(
        s(\mod_interactivevideo\local\video\ffprobe_status::summary($ffprobe)) . '<br>'
            . \mod_interactivevideo\local\video\ffprobe_status::advice(),
        \core\output\notification::NOTIFY_WARNING,
        false
    );
}
echo $OUTPUT->notification(
    get_string('videorulesrevision', 'mod_interactivevideo', $rules->revision),
    \core\output\notification::NOTIFY_INFO,
    false
);
$form->display();
echo $OUTPUT->footer();
