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
 * Report for interactivevideo module
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/locallib.php');

$id = required_param('id', PARAM_INT); // Course_module ID.
$cm = get_coursemodule_from_id('interactivevideo', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);

require_login($course, false, $cm);

$moduleinstance = $DB->get_record('interactivevideo', ['id' => $cm->instance], '*', MUST_EXIST);
$context = \context_module::instance($cm->id);

// 1. Access and Page Setup.
\mod_interactivevideo\report_helper::validate_access('mod_interactivevideo', $context, $course, $cm);

/* The group the menu shows, which core decides from the request, the session and the group mode;
   ajax.php decides the same again for the data, since that request can be sent without this page. */
$group = \interactivevideo_util::resolve_report_group($cm, $context, (int) groups_get_activity_group($cm, true));

/* The table loads its whole population in one request, which ajax.php refuses above reportmaxlearners.
   When all participants are too many, "All participants" leaves the group menu and the report opens on
   the first group the viewer may choose, through core's own menu parameter so that the session and the
   menu agree. A population still too large gets a notice and keeps the server export. */
$hideallparticipants = false;
$toolarge = false;
if (\mod_interactivevideo\local\report_population::max_learners() > 0) {
    $hideallparticipants = \mod_interactivevideo\local\report_population::too_large((int) $course->id, 0);
    if ($hideallparticipants && $group === 0) {
        $firstgroup = \mod_interactivevideo\local\report_population::first_allowed_group($cm);
        /* Once only: the flag stops a loop should core decline the group. The page never reads the
           group parameter itself; core's menu does, above. */
        if ($firstgroup && !optional_param('firstgroup', 0, PARAM_BOOL)) {
            $params = ['id' => $cm->id, 'group' => $firstgroup, 'firstgroup' => 1];
            $embed = optional_param('embed', 0, PARAM_INT);
            if ($embed) {
                $params['embed'] = $embed;
            }
            redirect(new moodle_url('/mod/interactivevideo/report.php', $params));
        }
    }
    $toolarge = $group === 0
        ? $hideallparticipants
        : \mod_interactivevideo\local\report_population::too_large((int) $course->id, $group);
}

// Get content types for requirements setup.
$contenttypes = \interactivevideo_util::get_all_activitytypes();
\mod_interactivevideo\report_helper::setup_page_requirements(
    $moduleinstance,
    'mod_interactivevideo',
    $cm,
    $course,
    $context,
    $contenttypes
);

// 2. Data Preparation.
$reportdata = \mod_interactivevideo\report_helper::get_standard_report_items(
    'mod_interactivevideo',
    $moduleinstance,
    '\\interactivevideo_util',
    $context,
    $cm
);
$items = $reportdata['items'];
$allitems = $reportdata['allitems'];
$data = \mod_interactivevideo\report_helper::prepare_template_data(
    'mod_interactivevideo',
    $cm,
    $moduleinstance,
    $course,
    $context,
    $items
);

if ($hideallparticipants) {
    $data['reporttable']['groupselector'] = groups_print_activity_menu($cm, $PAGE->url, true, true);
}
$data['reporttable']['export'] = \mod_interactivevideo\local\report_export::template_context($cm, $group, $toolarge);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_interactivevideo/pagenav', $data['pagenav']);
echo $OUTPUT->render_from_template('mod_interactivevideo/blocksettingshack', []);

echo '<textarea class="d-none" id="itemsdata">' . json_encode($allitems) . '</textarea>';

echo $OUTPUT->render_from_template('mod_interactivevideo/reporttable', $data['reporttable']);

// Module specific video URL logic.
$url = '';
if ($moduleinstance->source == 'url') {
    $url = $moduleinstance->videourl;
} else {
    $fs = get_file_storage();
    $files = $fs->get_area_files($context->id, 'mod_interactivevideo', 'video', 0, 'filesize DESC', false);
    $file = reset($files);
    if ($file) {
        $url = \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        )->out();
    }
    $moduleinstance->type = 'html5video';
}

echo '<div id="iv-m-version" data-value="' . $CFG->branch . '"></div>';

$PAGE->requires->js_call_amd('mod_interactivevideo/report', "init", [
    $cm->instance,
    $group,
    $moduleinstance->grade,
    array_column($items, 'id'),
    $moduleinstance->completionpercentage,
    $url,
    $moduleinstance->type,
    $cm->id,
    $course->id,
    $moduleinstance->starttime,
    $moduleinstance->endtime,
    $moduleinstance->posterimage,
    format_string($moduleinstance->name),
    [
        'canedit' => has_capability('mod/interactivevideo:editreport', $context),
        'canview' => has_capability('mod/interactivevideo:viewreport', $context),
        // The table is not requested at all: ajax.php would refuse it, and the page already says why.
        'toolarge' => $toolarge,
    ],
]);

echo $OUTPUT->footer();
