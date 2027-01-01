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
 * Exports an interactive video report on the server.
 *
 * Up to reportexportsyncmax learners the file streams in this request. A larger population is refused
 * here: the report page builds that export in the tab that asks for it, from
 * mod_interactivevideo_get_report_export_chunk, so no request comes near the balancer's timeout.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_interactivevideo\local\report_export;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/locallib.php');

$id = required_param('id', PARAM_INT);
$groupid = required_param('group', PARAM_INT);
$format = required_param('format', PARAM_ALPHA);

$cm = get_coursemodule_from_id('interactivevideo', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
\mod_interactivevideo\local\coursestaff::require_staff($context, 'mod/interactivevideo:viewreport');
require_sesskey();

$PAGE->set_url(new moodle_url('/mod/interactivevideo/report_export.php', ['id' => $cm->id]));
$PAGE->set_context($context);

$format = report_export::require_format($format);
// The same group rule as the report's own data request: the posted group is only a request.
$groupid = interactivevideo_util::resolve_report_group($cm, $context, $groupid);

// The page sends a larger population to the tab-bound export; a request arriving here anyway is refused.
if (report_export::is_tab_export($course->id, $groupid)) {
    throw new moodle_exception('reportexportinpage', 'mod_interactivevideo', '', report_export::sync_max());
}

(new report_export($cm, $context, $groupid))->download($format);
