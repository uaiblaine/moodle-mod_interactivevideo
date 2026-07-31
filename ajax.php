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
 * AJAX script for interactivevideo module
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);
require_once('../../config.php');
require_once('locallib.php');

$action = required_param('action', PARAM_TEXT);
$token = optional_param('token', '', PARAM_TEXT);
$cmid = optional_param('cmid', 0, PARAM_INT);
$contextid = required_param('contextid', PARAM_INT);
$context = context::instance_by_id($contextid);

require_sesskey();
require_login();

switch ($action) {
    case 'get_all_contenttypes':
        echo json_encode(interactivevideo_util::get_all_activitytypes(optional_param('fromview', 0, PARAM_INT)));
        break;
    case 'format_text':
        $text = required_param('text', PARAM_RAW);
        echo interactivevideo_util::format_content($text, 1, $contextid);
        break;
    case 'get_from_url':
        require_capability('mod/interactivevideo:view', $context);
        $url = required_param('url', PARAM_URL);
        // Send get request to the URL.
        $response = file_get_contents($url);
        if (!$response) {
            require_once($CFG->libdir . '/filelib.php');
            $curl = new curl(['ignoresecurity' => true]);
            $curl->setHeader('Content-Type: application/json');
            $response = $curl->get($url);
        }
        echo $response;
        break;
    case 'update_videotime':
        require_capability('mod/interactivevideo:view', $context);
        $id = required_param('id', PARAM_INT);
        $start = required_param('start', PARAM_FLOAT);
        $end = required_param('end', PARAM_FLOAT);
        $DB->set_field('interactivevideo', 'starttime', $start, ['id' => $id]);
        $DB->set_field('interactivevideo', 'endtime', $end, ['id' => $id]);
        $courseid = required_param('courseid', PARAM_INT);
        $cmid = required_param('cmid', PARAM_INT);
        // Purge the course module cache after update action.
        \course_modinfo::purge_course_module_cache($courseid, $cmid);
        echo json_encode(['id' => $id, 'start' => $start, 'end' => $end]);
        break;
    case 'get_items':
        require_capability('mod/interactivevideo:view', $context);
        $id = required_param('id', PARAM_INT);
        $annotations = interactivevideo_util::get_items($id, $contextid);
        $annotations = array_values($annotations);
        echo json_encode($annotations);
        break;
    case 'get_item':
        require_capability('mod/interactivevideo:view', $context);
        $id = required_param('id', PARAM_INT);
        $item = interactivevideo_util::get_item($id, $contextid);
        echo json_encode($item);
        break;
    case 'copy_item':
        require_capability('mod/interactivevideo:view', $context);
        $id = required_param('id', PARAM_INT);
        $timestamp = required_param('timestamp', PARAM_FLOAT);
        $item = interactivevideo_util::copy_item($id, $contextid, $timestamp);
        echo json_encode($item);
        break;
    case 'get_content':
        require_capability('mod/interactivevideo:view', $context);
        $content = required_param('content', PARAM_RAW);
        $id = required_param('id', PARAM_INT);
        $format = FORMAT_HTML;
        // Process the content from editor for displaying.
        require_once($CFG->libdir . '/filelib.php');
        $content = file_rewrite_pluginfile_urls($content, 'pluginfile.php', $contextid, 'mod_interactivevideo', 'content', $id);
        $content = interactivevideo_util::format_content($content, $format, $contextid);
        echo $content;
        break;
    case 'delete_item':
        require_capability('mod/interactivevideo:edit', $context);
        $id = required_param('id', PARAM_INT);
        $DB->delete_records('interactivevideo_items', ['id' => $id]);
        $logs = $DB->get_records('interactivevideo_log', ['annotationid' => $id]);
        $fs = get_file_storage();
        // Delete files.
        $fs->delete_area_files($contextid, 'mod_interactivevideo', 'content', $id);
        $fs->delete_area_files($contextid, 'mod_interactivevideo', 'public', $id);
        $fs->delete_area_files($contextid, 'mod_interactivevideo', 'itext1', $id);
        $fs->delete_area_files($contextid, 'mod_interactivevideo', 'itext2', $id);
        $fs->delete_area_files($contextid, 'mod_interactivevideo', 'itext3', $id);
        $fs->delete_area_files($contextid, 'mod_interactivevideo', 'asset', $id);
        // Delete logs files & logs.
        if ($logs) {
            foreach ($logs as $log) {
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'attachments', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text1', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text2', $log->id);
                $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text3', $log->id);
            }
            $DB->delete_records('interactivevideo_log', ['annotationid' => $id]);
        }
        $cache = cache::make('mod_interactivevideo', 'iv_items_by_cmid');
        $cache->delete($cmid);
        echo $id;
        break;
    case 'get_progress':
        $id = required_param('id', PARAM_INT);
        [$cm, $modulecontext] = interactivevideo_util::resolve_instance_context($id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $userid = required_param('uid', PARAM_INT);
        interactivevideo_util::require_user_access($userid, $modulecontext);
        $previewmode = required_param('previewmode', PARAM_BOOL);
        // Preview is an authoring feature (see view.php); a learner asserting it would otherwise opt
        // out of having their progress recorded.
        $previewmode = $previewmode && has_capability('mod/interactivevideo:edit', $modulecontext);
        $progress = interactivevideo_util::get_progress($id, $userid, $previewmode);
        echo json_encode($progress);
        break;
    case 'save_progress':
        $id = required_param('id', PARAM_INT);
        [$cm, $modulecontext] = interactivevideo_util::resolve_instance_context($id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $userid = required_param('uid', PARAM_INT);
        interactivevideo_util::require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport');
        $c = required_param('c', PARAM_INT);
        $percentage = required_param('percentage', PARAM_FLOAT);
        $completeditems = required_param('completeditems', PARAM_TEXT);
        $g = required_param('g', PARAM_FLOAT);
        $ginstance = required_param('gradeiteminstance', PARAM_INT);
        $xp = required_param('xp', PARAM_INT);
        $completiondetails = required_param('completiondetails', PARAM_RAW);
        $details = required_param('details', PARAM_RAW);
        $markdone = required_param('markdone', PARAM_BOOL);
        $type = required_param('annotationtype', PARAM_TEXT);
        $updatestate = required_param('updatestate', PARAM_INT);
        $courseid = required_param('courseid', PARAM_INT);
        $progress = interactivevideo_util::save_progress(
            $id,
            $userid,
            $completeditems,
            $completiondetails,
            $markdone,
            $type,
            $details,
            $c,
            $percentage,
            $g,
            $ginstance,
            $xp,
            $updatestate == 1,
            $courseid
        );
        echo json_encode($progress);
        break;
    case 'get_report_data_by_group':
        $cmid = required_param('cmid', PARAM_INT);
        [$cm, $modulecontext] = interactivevideo_util::resolve_instance_context($cmid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:viewreport', $modulecontext);
        $groupid = required_param('groupid', PARAM_INT);
        $ctxid = context_course::instance($cm->course)->id;
        echo json_encode(array_values(
            interactivevideo_util::get_report_data_by_group($cmid, $groupid, $ctxid, $cm->course)
        ));
        break;
    case 'get_log':
        $annotationid = required_param('annotationid', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($annotationid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $userid = required_param('userid', PARAM_INT);
        interactivevideo_util::require_user_access($userid, $modulecontext);
        $log = interactivevideo_util::get_log($userid, $item->annotationid, $annotationid, $modulecontext->id);
        echo json_encode($log);
        break;
    case 'save_log':
        $annotationid = required_param('annotationid', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($annotationid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $userid = required_param('userid', PARAM_INT);
        interactivevideo_util::require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport');
        $data = required_param('data', PARAM_RAW);
        $replaceexisting = optional_param('replaceexisting', 0, PARAM_INT);
        $log = interactivevideo_util::save_log(
            $userid,
            $annotationid,
            $item->annotationid,
            $data,
            $modulecontext->id,
            $replaceexisting
        );
        echo json_encode($log);
        break;
    case 'get_logs_by_userids':
        $annotationid = required_param('annotationid', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($annotationid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $userids = array_values(array_filter(array_map('intval', explode(',', required_param('userids', PARAM_TEXT)))));
        // Narrow rather than throw: preview mode legitimately asks for the guest user id, and failing
        // there would stall the interaction renderer instead of simply showing no peer answers.
        if (!has_capability('mod/interactivevideo:viewreport', $modulecontext)) {
            $userids = array_values(array_intersect($userids, [(int) $USER->id]));
        }
        if (empty($userids)) {
            echo json_encode([]);
            break;
        }
        $type = optional_param('type', '', PARAM_TEXT);
        $log = interactivevideo_util::get_logs_by_userids(
            $userids,
            $annotationid,
            $modulecontext->id,
            $type,
            $item->annotationid
        );
        echo json_encode($log);
        break;
    case 'delete_progress_by_id':
        $recordid = required_param('recordid', PARAM_INT);
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($recordid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:editreport', $modulecontext);
        echo interactivevideo_util::delete_progress_by_id($modulecontext->id, $recordid, $cm->course, $rec->cmid);
        break;
    case 'delete_own_progress_by_id':
        $recordid = required_param('recordid', PARAM_INT);
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($recordid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        // Ownership is decided by the record, not by a userid the caller supplies alongside it.
        interactivevideo_util::require_user_access($rec->userid, $modulecontext, 'mod/interactivevideo:editreport');
        echo interactivevideo_util::delete_progress_by_id($modulecontext->id, $recordid, $cm->course, $rec->cmid);
        break;
    case 'delete_progress_by_ids':
        $ids = array_values(array_filter(array_map('intval', explode(',', required_param('completionids', PARAM_TEXT)))));
        if (empty($ids)) {
            echo json_encode([]);
            break;
        }
        // Every record must belong to the activity the first one identifies, otherwise a single request
        // could reach across activities and courses.
        [$firstrec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context(reset($ids));
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:editreport', $modulecontext);
        $owned = $DB->get_fieldset_select(
            'interactivevideo_completion',
            'id',
            'cmid = :cmid',
            ['cmid' => $firstrec->cmid]
        );
        $ids = array_values(array_intersect($ids, array_map('intval', $owned)));
        echo interactivevideo_util::delete_progress_by_ids($modulecontext->id, $ids, $cm->course, $firstrec->cmid);
        break;
    case 'get_taught_courses':
        require_capability('mod/interactivevideo:edit', $context);
        $userid = required_param('userid', PARAM_INT);
        $courses = interactivevideo_util::get_taught_courses($userid);
        echo json_encode($courses);
        break;
    case 'get_cm_by_courseid':
        require_capability('mod/interactivevideo:edit', $context);
        $courseid = required_param('courseid', PARAM_INT);
        $cms = interactivevideo_util::get_cm_by_courseid($courseid);
        echo json_encode($cms);
        break;
    case 'import_annotations':
        require_capability('mod/interactivevideo:edit', $context);
        $fromcourse = required_param('fromcourse', PARAM_INT);
        $tocourse = required_param('tocourse', PARAM_INT);
        $fromcm = required_param('fromcm', PARAM_INT);
        $tocm = required_param('tocm', PARAM_INT);
        $module = required_param('module', PARAM_INT);
        $annotations = required_param('annotations', PARAM_RAW);
        $annotations = json_decode($annotations, true);
        $annotations = interactivevideo_util::import_annotations(
            $fromcourse,
            $tocourse,
            $module,
            $fromcm,
            $tocm,
            $annotations,
            $contextid
        );
        echo json_encode($annotations);
        break;
    case 'quick_edit_field':
        require_capability('mod/interactivevideo:edit', $context);
        $id = required_param('id', PARAM_INT);
        $field = required_param('field', PARAM_TEXT);
        $value = required_param('value', PARAM_TEXT);
        $draftitemid = optional_param('draftitemid', 0, PARAM_INT);
        $item = interactivevideo_util::quick_edit_field($id, $field, $value, $contextid, $draftitemid);
        echo json_encode($item);
        break;
    case 'get_cm_completion':
        $cmid = required_param('cmid', PARAM_INT);
        $cm = get_coursemodule_from_id('interactivevideo', $cmid, 0, false, MUST_EXIST);
        $modulecontext = context_module::instance($cm->id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $userid = required_param('userid', PARAM_INT);
        interactivevideo_util::require_user_access($userid, $modulecontext);
        $completion = interactivevideo_util::get_cm_completion($cmid, $userid, $cm->course, $modulecontext->id);
        echo json_encode($completion);
        break;
    case 'update_watchedpoint':
        $id = required_param('completionid', PARAM_INT);
        $watchedpoint = required_param('watchedpoint', PARAM_INT);
        // Preview and guest sessions have no completion row, so the client sends 0 here on every pause.
        if (!$id) {
            echo json_encode(['id' => 0, 'watchedpoint' => $watchedpoint]);
            break;
        }
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        interactivevideo_util::require_user_access($rec->userid, $modulecontext, 'mod/interactivevideo:editreport');
        $DB->set_field('interactivevideo_completion', 'lastviewed', $watchedpoint, ['id' => $id]);
        interactivevideo_util::invalidate_userprogress_cache($rec->cmid, $rec->userid);
        echo json_encode(['id' => $id, 'watchedpoint' => $watchedpoint]);
        break;
    case 'update_timeended':
        $interactivevideo = required_param('interactivevideo', PARAM_INT);
        [$cm, $modulecontext] = interactivevideo_util::resolve_instance_context($interactivevideo);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $updatestate = required_param('updatestate', PARAM_INT);
        $id = required_param('completionid', PARAM_INT);
        $userid = $USER->id;
        $overallcomplete = false;
        if ($id) {
            // Derive the owner from the record: timeended drives the watchtillend completion rule, so
            // accepting a caller-supplied userid here would let anyone complete the activity for anyone.
            [$rec] = interactivevideo_util::resolve_completion_context($id);
            interactivevideo_util::require_user_access($rec->userid, $modulecontext, 'mod/interactivevideo:editreport');
            $userid = $rec->userid;
            $DB->set_field('interactivevideo_completion', 'timeended', time(), ['id' => $id]);
            interactivevideo_util::invalidate_userprogress_cache($rec->cmid, $rec->userid);
        }
        if ($updatestate && $cm->completion > 1) {
            require_once($CFG->libdir . '/completionlib.php');
            $course = new stdClass();
            $course->id = $cm->course;
            $completion = new completion_info($course);
            $completion->update_state($cm, COMPLETION_UNKNOWN, $userid);
            $overallcomplete = $completion->internal_get_state($cm, $userid, null);
        }
        echo json_encode(['id' => $id, 'timeended' => time(), 'overallcomplete' => $overallcomplete]);
        break;
    case 'update_ivitems_cache':
        require_capability('mod/interactivevideo:edit', $context);
        $cmid = required_param('cmid', PARAM_INT);
        $cache = cache::make('mod_interactivevideo', 'iv_items_by_cmid');
        $cache->delete($cmid);
        break;
    case 'delete_completion_data':
        $id = required_param('id', PARAM_INT);
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:editreport', $modulecontext);
        $itemid = required_param('itemid', PARAM_INT);
        echo interactivevideo_util::delete_completion_data($id, $itemid, $rec->userid, $modulecontext->id);
        break;
    case 'delete_own_completion_data':
        $id = required_param('id', PARAM_INT);
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        // The record decides whose data this is; a userid sent alongside it proves nothing.
        interactivevideo_util::require_user_access($rec->userid, $modulecontext, 'mod/interactivevideo:editreport');
        $itemid = required_param('itemid', PARAM_INT);
        echo interactivevideo_util::delete_completion_data($id, $itemid, $rec->userid, $modulecontext->id);
        break;
    case 'override_completion_xp':
        $id = required_param('id', PARAM_INT);
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($id);
        require_login($cm->course, false, $cm);
        $itemid = required_param('itemid', PARAM_INT);
        $xp = required_param('xp', PARAM_FLOAT);
        $reportview = optional_param('reportview', '', PARAM_RAW);
        // The helper re-derives the context from the record and requires editreport on it.
        echo interactivevideo_util::override_completion_xp(
            $id,
            $itemid,
            $rec->userid,
            $modulecontext->id,
            $xp,
            $cm->course,
            $reportview
        );
        break;
    case 'download_annotations':
        require_capability('mod/interactivevideo:edit', $context);
        $annotations = required_param('annotations', PARAM_TEXT);
        $cmid = required_param('cmid', PARAM_INT);
        $courseid = required_param('courseid', PARAM_INT);
        $link = interactivevideo_util::download_annotations($annotations, $cmid, $courseid, $contextid);
        echo $link;
        break;
    case 'set_defaults':
        require_capability('mod/interactivevideo:edit', $context);
        $defaults = required_param('defaults', PARAM_TEXT);
        $defaults = json_decode($defaults, true);
        $saved = interactivevideo_util::save_defaults($defaults, $contextid);
        echo json_encode($saved);
        break;
    case 'delete_default':
        require_capability('mod/interactivevideo:manage', $context);
        $courseid = required_param('courseid', PARAM_INT);
        $type = required_param('type', PARAM_TEXT);
        interactivevideo_util::delete_default($courseid, $type);
        echo json_encode(['status' => 'success', 'type' => $type]);
        break;
    case 'get_vdocipher':
        require_capability('mod/interactivevideo:view', $context);
        $key = get_config('mod_interactivevideo', 'auth_vdocipher');
        $videoid = required_param('videoid', PARAM_TEXT);
        $info = required_param('info', PARAM_TEXT);
        require_once($CFG->libdir . '/filelib.php');
        $curl = new curl(['ignoresecurity' => true]);
        $curl->setHeader('Accept: application/json');
        $curl->setHeader('Authorization: Apisecret ' . $key);
        $curl->setHeader('Content-Type: application/json');

        if ($info == 'otp') {
            $url = "https://www.vdocipher.com/api/videos/$videoid/otp";

            $payload = json_encode([
                "ttl" => // 30 years in seconds.
                30 * 365 * 24 * 60 * 60,
            ]);
            $response = $curl->post($url, $payload);
        } else {
            $url = "https://www.vdocipher.com/api/videos/$videoid";
            $response = $curl->get($url);
        }

        echo $response;
        break;
    case 'fragment_getcontent':
        require_capability('mod/interactivevideo:view', $context);
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $arg = required_param('arg', PARAM_RAW);
        $content = interactivevideo_output_fragment_getcontent($arg);
        echo $content;
        break;
}
