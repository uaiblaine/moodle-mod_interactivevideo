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
 * Admin report of the activity videos outside the current video standard (docs/video-upload-pipeline.md, 3.5).
 *
 * Requires mod/interactivevideo:viewvideoreport in the system context. For a holder of moodle/site:config it is the
 * external page mod_interactivevideo_videoreport of the admin tree (settings.php); anyone else holding the report
 * capability, whom core never shows a plugin's settings.php, opens it from the link on their profile, as a page of
 * its own in the admin layout. Queuing the measuring of the videos not measured also requires moodle/site:config: it
 * makes cron fetch and read whole videos.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use mod_interactivevideo\form\video_report_filter_form;
use mod_interactivevideo\local\video\reevaluation;
use mod_interactivevideo\local\video\video_measurer;
use mod_interactivevideo\local\video\video_report;
use mod_interactivevideo\output\video_report_table;

require_login(null, false);

$courseid = optional_param('courseid', 0, PARAM_INT);
$outcome = optional_param('outcome', '', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHA);

$baseurl = new moodle_url('/mod/interactivevideo/videoreport.php');
$context = context_system::instance();
if (has_capability('moodle/site:config', $context)) {
    admin_externalpage_setup('mod_interactivevideo_videoreport', '', null, '', ['pagelayout' => 'report']);
} else {
    $context = video_report::require_viewer();
    $PAGE->set_context($context);
    $PAGE->set_url($baseurl);
    $PAGE->set_pagelayout('admin');
    $PAGE->set_title(get_string('videoreport', 'mod_interactivevideo'));
    $PAGE->set_heading(get_string('videoreport', 'mod_interactivevideo'));
}
require_capability('mod/interactivevideo:viewvideoreport', $context);

if (!in_array($outcome, video_report::FILTERS, true)) {
    $outcome = '';
}
if ($courseid > 0 && ($courseid == SITEID || !$DB->record_exists('course', ['id' => $courseid]))) {
    $courseid = 0;
}
$url = new moodle_url($baseurl, array_filter(['courseid' => $courseid, 'outcome' => $outcome]));
$PAGE->set_url($url);

// The filters post with the session key and come back as a plain URL of the two filters (post/redirect/get).
$filters = new video_report_filter_form($baseurl);
if ($data = $filters->get_data()) {
    redirect(new moodle_url($baseurl, video_report_filter_form::filter_params($data)));
}
$filters->set_data(['courseid' => $courseid ?: null, 'outcome' => $outcome]);

$canmeasure = has_capability('moodle/site:config', $context);
if ($action === 'measure' && $canmeasure && confirm_sesskey()) {
    \mod_interactivevideo\task\measure_videos::queue();
    redirect(
        $url,
        get_string('videoreport_measurequeued', 'mod_interactivevideo'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$report = new video_report($context, $courseid, $outcome);
$table = new video_report_table($report, $url);
$table->is_downloadable(true);
$table->show_download_buttons_at([TABLE_P_BOTTOM]);
if ($table->is_downloading($download, 'videos-outside-standard', get_string('videoreport', 'mod_interactivevideo'))) {
    // The dataformat export ends the request itself.
    $table->out(0, false);
}

$hasrows = $report->count() > 0;
$tablehtml = '';
if ($hasrows) {
    ob_start();
    $table->out(50, false);
    $tablehtml = ob_get_clean();
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('videoreport', 'mod_interactivevideo'));
echo $OUTPUT->render_from_template('mod_interactivevideo/video_report', [
    'stale' => reevaluation::stale_count($report->rules()->revision),
    'unmeasured' => video_measurer::count_unmeasured(time()),
    'canmeasure' => $canmeasure,
    'actionurl' => $url->out(false),
    'sesskey' => sesskey(),
    'filters' => $filters->render(),
    'hasrows' => $hasrows,
    'table' => $tablehtml,
]);
echo $OUTPUT->footer();
