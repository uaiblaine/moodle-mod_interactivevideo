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

/* Ask for the session without its write lock, which is what lib/ajax/service.php declares for every
   web service. On a site that sets $CFG->enable_read_only_sessions the lock is then never taken for
   this script at all, rather than taken at startup and given back a few lines below; the two actions
   that need it take it back for themselves. Without that setting the constant changes nothing, which
   is why the write_close() below stays: between them they cover both kinds of site.

   The declaration is the whole of what migrating these actions to external functions would have
   bought on the session front, since 'readonlysession' in db/services.php resolves to exactly this
   constant plus the same restart call. */
define('READ_ONLY_SESSION', true);
require_once('../../config.php');
require_once('locallib.php');

// Core's setup sends a JSON content type for every AJAX_SCRIPT (text/plain when files are posted); nosniff keeps the
// browser to it, so an answer holding text a caller wrote is never read as HTML.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
}

$action = required_param('action', PARAM_TEXT);
$token = optional_param('token', '', PARAM_TEXT);
$cmid = optional_param('cmid', 0, PARAM_INT);
$contextid = required_param('contextid', PARAM_INT);
$context = context::instance_by_id($contextid);

require_sesskey();

/* Moodle otherwise opens the session read-write and holds that lock for the whole request, so calls
   from one player queue behind one another on this user's session rather than running in parallel,
   each holding a PHP-FPM worker for the wait — and a slow action, an outbound provider lookup or a
   wait for the completion lock, delays every later call from the same player.

   Two actions reach a $SESSION write, and only on their guest and preview branches, which is where
   the progress of a user who has no completion record is kept (locallib.php get_progress and
   save_progress). A request that arrives without a session joins them: require_login() below may
   admit the guest account where $CFG->autologinguests is on, and that writes both a new session id
   and $SESSION->lang.

   The lock is taken back here rather than later because the restart re-reads the session, so doing
   it after require_login() would discard what require_login() had established.

   Two flags, not one, because the two questions have different answers. A caller arriving without a
   session needs the lock for require_login() and not for a byte longer: write_close() below writes
   the session before releasing it, so the guest login persists either way. Folding it into one flag
   would have run that caller's whole action under the lock — every concurrent call of a guest's
   first player burst sees no session, so they would all take it and serialise for their full
   duration, on the outbound provider lookup in get_from_url and on the completion lock in save_log.
   That is the queueing this file exists to remove. */
$hassession = isloggedin();
$keepssessionwrite = in_array($action, ['get_progress', 'save_progress'], true);
if ($keepssessionwrite || !$hassession) {
    \core\session\manager::restart_with_write_lock(false);
}

/* preventredirect, though nothing here redirects: it is what selects the LAX arm of
   user_not_fully_set_up(), and the strict arm memoises itself by writing $SESSION->fullysetupstrict.
   That write is core's, not the plugin's, and it lands on every single request — so without this the
   declaration above would log "SESSION attributes were changed" for each of them and, because the
   memo can never persist, would run the required-custom-fields query every time instead of once an
   hour. It would have made the sites it targets slower. Core's own read-only services never meet
   this because external_api::validate_context() always passes preventredirect.

   Asked for only where it buys that, which is a caller who already has a session: for one who does
   not, preventredirect returns before the pre_loginpage_hook() sequence, and an auth plugin that
   authenticates without redirecting would stop working. That caller is reachable on a site with
   guest access — every page carries a sesskey, so the check above passes — and the branch is already
   holding the write lock, so it has nothing to gain from the flag either. */
require_login(null, true, null, false, $hassession);

/* get_progress closes the session itself once it knows which branch it is on. save_progress keeps
   the lock throughout: it drives core activity completion, which raises events, and an observer in
   another plugin may write to the session. Everything else, including the guest whose session was
   just created above, is written out and released here. */
if (!$keepssessionwrite) {
    \core\session\manager::write_close();
}

/* The editor and many interaction types send the course context with the activity's cmid. Work in
   that activity's context instead, so the actions that read the posted context
   (get_all_contenttypes, format_text, get_from_url, get_vdocipher) see the activity. The cmid must be an
   Interactive Video in that course. This decides nothing on its own: it names the same context the caller could have
   posted, and every action that acts on a row (an item, an instance, a completion) still derives its
   context from that row and never reads this one. */
if ($context->contextlevel == CONTEXT_COURSE && $cmid) {
    $requestcm = get_coursemodule_from_id('interactivevideo', $cmid, $context->instanceid, false, MUST_EXIST);
    $context = context_module::instance($requestcm->id);
    $contextid = $context->id;
}

switch ($action) {
    case 'get_all_contenttypes':
        // The player and the interaction editor ask it with their activity's context (an interactive video, or a
        // mod_flexbook page sharing the players), so that is the one level accepted, and the activity is entered.
        // Learners ask it: no staff capability here.
        if ($context->contextlevel != CONTEXT_MODULE) {
            throw new moodle_exception('invalidcontext');
        }
        $typescm = get_coursemodule_from_id('', $context->instanceid, 0, false, MUST_EXIST);
        require_login($typescm->course, false, $typescm);
        require_capability('mod/interactivevideo:view', $context);
        echo json_encode(interactivevideo_util::get_all_activitytypes(optional_param('fromview', 0, PARAM_INT)));
        break;
    case 'format_text':
        // The caller sends no instance, so the context cannot be derived. Constrain what it may send
        // instead. The text is rendered with noclean because learners reach this too: annotation, quiz and
        // content-bank feedback written by authors (whose capability carries RISK_XSS) is formatted here on the
        // playback path, and cleaning it would strip their embeds. What a caller posts comes back only to that
        // caller, behind its sesskey, under the JSON content type core sends for an AJAX script, which nosniff above keeps
        // the browser to, so a learner can only reflect markup into their own session.
        if ($context->contextlevel != CONTEXT_MODULE) {
            throw new moodle_exception('invalidcontext');
        }
        /* require_capability answers "may this role do this here", never "may this person reach this
           activity at all": it does not evaluate uservisible, so a restricted-access rule, a group
           restriction and a hidden activity all pass it. The context names a module, which is enough
           to ask properly. Deliberately not asserting the module type — the content types of other
           plugins reach this through base.js with their own activity's context, and nothing in the
           formatting depends on which module it is. */
        $formatcm = get_coursemodule_from_id('', $context->instanceid, 0, false, MUST_EXIST);
        require_login($formatcm->course, false, $formatcm);
        // Learners reach this: the content-bank interaction renders its pass/fail feedback through
        // here, and that path runs only when the caller is NOT in edit mode. The rendered output goes
        // back to the requester alone and is never stored.
        require_capability('mod/interactivevideo:view', $context);
        $text = required_param('text', PARAM_RAW);
        echo interactivevideo_util::format_content($text, 1, $contextid);
        break;
    case 'get_from_url':
        // Reachable while an activity is still being created, when no course module exists yet, so a
        // module context cannot be required. Accept only contexts in which the caller could plausibly
        // be authoring, and prove they may author there.
        if ($context->contextlevel == CONTEXT_MODULE) {
            // Several providers resolve their oEmbed metadata server-side from inside the player's
            // load(), so this sits on the learner playback path and cannot require an authoring
            // capability. The module is resolved without naming its type: the players are shared with
            // mod_flexbook, which posts its own module context.
            $urlcm = get_coursemodule_from_id('', $context->instanceid, 0, false, MUST_EXIST);
            require_login($urlcm->course, false, $urlcm);
            require_capability('mod/interactivevideo:view', $context);
        } else if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT], true)) {
            // Authoring a new activity: the course is entered as staff, a category by the capability and its visibility.
            \mod_interactivevideo\local\coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');
        } else {
            throw new moodle_exception('invalidcontext');
        }
        $url = required_param('url', PARAM_URL);
        /* metadata_lookup decides which URL this caller may have fetched (a learner only those the players build
           from the module's own videos), and fetches it through the provider allow list with a bounded, shared
           cache, a remembered failure and a per-caller ceiling. A refusal answers exactly as a failed fetch always
           has, the invalidurl error: the players raise their error event on that envelope, while an empty body
           leaves some of them (soundcloud, rumble, rutube) waiting on a parse that throws.
           Several players build their embed from an answer's html, so the answer is cleaned on the way out (a fresh
           one and a cached one alike); only a page, which two players read themselves, passes as it is. */
        $answer = \mod_interactivevideo\local\metadata_lookup::answer($context, $url);
        if ($answer === '') {
            throw new moodle_exception('invalidurl', 'error');
        }
        echo \mod_interactivevideo\local\oembed_html::clean_json_body($answer);
        break;
    case 'update_videotime':
        $id = required_param('id', PARAM_INT);
        [$cm, $modulecontext] = interactivevideo_util::resolve_instance_context($id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $start = required_param('start', PARAM_FLOAT);
        $end = required_param('end', PARAM_FLOAT);
        // The player backfills the duration on first view, because providers do not always report it at
        // creation time; what a viewer without edit rights may write is decided in the helper.
        echo json_encode(interactivevideo_util::store_video_window($cm, $modulecontext, $start, $end));
        break;
    case 'get_items':
        $id = required_param('id', PARAM_INT);
        if ($id <= 0) {
            // The import picker's placeholder option posts an empty id.
            echo json_encode([]);
            break;
        }
        [$cm, $modulecontext] = interactivevideo_util::resolve_instance_context($id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        echo json_encode(interactivevideo_util::get_items_for_viewer($id, $modulecontext));
        break;
    case 'get_item':
        $id = required_param('id', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($id);
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:edit');
        $record = interactivevideo_util::get_item($id, $modulecontext->id);
        echo json_encode($record);
        break;
    case 'copy_item':
        $id = required_param('id', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($id);
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:edit');
        $timestamp = required_param('timestamp', PARAM_FLOAT);
        $newitem = interactivevideo_util::copy_item($id, $modulecontext->id, $timestamp);
        echo json_encode($newitem);
        break;
    case 'delete_item':
        $id = required_param('id', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($id);
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:edit');
        // Use the resolved context for the file areas too: with a caller-supplied context the deletes
        // silently target the wrong area and leave the interaction's files orphaned.
        $itemcontextid = $modulecontext->id;
        /* Read before the row goes: the type is what makes the log entry legible afterwards, and the
           outcome mapping says whether ratings it fed have to be recomputed. */
        $deleteditem = $DB->get_record('interactivevideo_items', ['id' => $id], 'id, annotationid, type, advanced', MUST_EXIST);
        $deletedtype = (string) $deleteditem->type;
        $DB->delete_records('interactivevideo_items', ['id' => $id]);
        /* From the primary: an empty answer skips the log file and row deletes below, leaving rows
           that reference an interaction that no longer exists, plus their files. */
        $logs = interactivevideo_util::read_from_primary(
            function () use ($DB, $id) {
                return $DB->get_records('interactivevideo_log', ['annotationid' => $id]);
            },
            'interactivevideo_log'
        );
        $fs = get_file_storage();
        // Delete files.
        $fs->delete_area_files($itemcontextid, 'mod_interactivevideo', 'content', $id);
        $fs->delete_area_files($itemcontextid, 'mod_interactivevideo', 'public', $id);
        $fs->delete_area_files($itemcontextid, 'mod_interactivevideo', 'itext1', $id);
        $fs->delete_area_files($itemcontextid, 'mod_interactivevideo', 'itext2', $id);
        $fs->delete_area_files($itemcontextid, 'mod_interactivevideo', 'itext3', $id);
        $fs->delete_area_files($itemcontextid, 'mod_interactivevideo', 'asset', $id);
        // Delete logs files & logs, through the one helper every log deletion shares.
        if ($logs) {
            interactivevideo_util::delete_log_files_in_context($itemcontextid, array_keys($logs));
            $DB->delete_records('interactivevideo_log', ['annotationid' => $id]);
        }
        interactivevideo_util::invalidate_items_cache($item->annotationid);
        // An interaction that fed outcomes leaves ratings behind that no longer add up.
        if (\mod_interactivevideo\local\outcome_mapping::parse_mapping($deleteditem)) {
            \mod_interactivevideo\local\outcome_mapping::queue_backfill('interactivevideo', (int) $item->annotationid);
        }
        \mod_interactivevideo\event\interaction_deleted::create([
            'objectid' => $id,
            'context' => $modulecontext,
            'other' => ['type' => $deletedtype],
        ])->trigger();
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
        $previewmode = $previewmode
            && \mod_interactivevideo\local\coursestaff::is_staff($modulecontext, 'mod/interactivevideo:edit');
        /* The branch is settled now, so the session lock can go for the case that matters. A learner
           with a completion record reads and writes only the database from here, and this is one of
           the three calls the player makes at once — holding the lock across it is what makes the
           other two wait. Guests and preview keep their progress in the session, so they keep it. */
        if (!$previewmode && $userid != 1 && !isguestuser()) {
            \core\session\manager::write_close();
        }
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
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:viewreport');
        $groupid = interactivevideo_util::resolve_report_group($cm, $modulecontext, required_param('groupid', PARAM_INT));
        // Counted before any row is built: a population above the limit would exhaust the worker's memory.
        \mod_interactivevideo\local\report_population::require_within_limit((int) $cm->course, $groupid);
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
        /* A server-graded type's report reads this row, so only its grader may write it; a type that owns
           its log rows writes them through its own services. */
        interactivevideo_util::require_client_writable_log_type((string) $item->type);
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
    case 'upload_recording':
        /* A recording from H5P content, such as a spoken answer a teacher grades, stored as a file of
           the caller's own log for the interaction. The interaction decides the activity and the
           context the file lands in; the posted cmid and contextid are not consulted. */
        $annotationid = required_param('annotationid', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($annotationid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        // Every guest is one account, so a log row of theirs would be shared by all of them.
        if (isguestuser()) {
            throw new moodle_exception('guestsarenotallowed', 'error');
        }
        // The recording is a file of the same log row save_log writes, so the same refusal applies.
        interactivevideo_util::require_client_writable_log_type((string) $item->type);
        $logid = interactivevideo_util::get_recording_log_id($item->annotationid, $USER->id, $annotationid);
        $url = \mod_interactivevideo\local\recording_store::save(
            $modulecontext,
            'mod_interactivevideo',
            $logid,
            required_param('extension', PARAM_ALPHANUM),
            required_param('data', PARAM_RAW)
        );
        echo json_encode(['url' => $url]);
        break;
    case 'get_logs_by_userids':
        $annotationid = required_param('annotationid', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($annotationid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        $userids = array_values(array_filter(array_map('intval', explode(',', required_param('userids', PARAM_SEQUENCE)))));
        $userids = interactivevideo_util::resolve_log_userids($modulecontext, $userids);
        // The report hands a content type at most its limit of learners; a longer list is refused, not cut.
        \mod_interactivevideo\local\report_population::require_ids_within_limit(count($userids));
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
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:editreport');
        $result = interactivevideo_util::delete_progress_by_id($modulecontext->id, $recordid, $cm->course, $rec->cmid);
        \mod_interactivevideo\event\progress_deleted::create([
            'objectid' => $recordid,
            'context' => $modulecontext,
            'relateduserid' => (int) $rec->userid,
        ])->trigger();
        echo $result;
        break;
    case 'delete_own_progress_by_id':
        $recordid = required_param('recordid', PARAM_INT);
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($recordid);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        // The activity must actually offer self-service resets, not just hide the button.
        interactivevideo_util::require_own_progress_deletion_allowed($modulecontext);
        // Ownership is decided by the record, not by a userid the caller supplies alongside it.
        interactivevideo_util::require_user_access($rec->userid, $modulecontext, 'mod/interactivevideo:editreport');
        $result = interactivevideo_util::delete_progress_by_id($modulecontext->id, $recordid, $cm->course, $rec->cmid);
        \mod_interactivevideo\event\progress_deleted::create([
            'objectid' => $recordid,
            'context' => $modulecontext,
            'relateduserid' => (int) $rec->userid,
        ])->trigger();
        echo $result;
        break;
    case 'delete_progress_by_ids':
        $ids = array_values(array_filter(array_map('intval', explode(',', required_param('completionids', PARAM_SEQUENCE)))));
        if (empty($ids)) {
            echo json_encode([]);
            break;
        }
        // Every record must belong to the activity the first one identifies, otherwise a single request
        // could reach across activities and courses.
        [$firstrec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context(reset($ids));
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:editreport');
        /* From the primary: this filter decides which requested ids survive into the delete, and a
           row a lagging replica has not seen is silently dropped from a bulk delete that reports
           success. */
        $owned = interactivevideo_util::read_from_primary(
            function () use ($DB, $firstrec) {
                return $DB->get_fieldset_select(
                    'interactivevideo_completion',
                    'id',
                    'cmid = :cmid',
                    ['cmid' => $firstrec->cmid]
                );
            },
            'interactivevideo_completion'
        );
        $ids = array_values(array_intersect($ids, array_map('intval', $owned)));
        // Owners read before the delete, so the log can name whose data each record held.
        $ownerbyid = $DB->get_records_list('interactivevideo_completion', 'id', $ids, '', 'id, userid');
        $result = interactivevideo_util::delete_progress_by_ids($modulecontext->id, $ids, $cm->course, $firstrec->cmid);
        foreach ($ownerbyid as $deleted) {
            \mod_interactivevideo\event\progress_deleted::create([
                'objectid' => (int) $deleted->id,
                'context' => $modulecontext,
                'relateduserid' => (int) $deleted->userid,
            ])->trigger();
        }
        echo $result;
        break;
    case 'get_taught_courses':
        // This action is about the caller and nobody else, so a userid on the wire proves nothing.
        // It names no course: the list is the caller's own courses, by active enrolment.
        $courses = interactivevideo_util::get_taught_courses($USER->id);
        echo json_encode($courses);
        break;
    case 'get_cm_by_courseid':
        // Names a course, not an activity: course entry is asked before the capability, since ajax.php
        // logs in without a course and a role outlives the enrolment that gave it.
        $courseid = required_param('courseid', PARAM_INT);
        \mod_interactivevideo\local\course_entry::require_capability($courseid, 'mod/interactivevideo:edit');
        $cms = interactivevideo_util::get_cm_by_courseid($courseid);
        echo json_encode($cms);
        break;
    case 'import_annotations':
        $tocm = required_param('tocm', PARAM_INT);
        [$cm, $modulecontext] = interactivevideo_util::resolve_instance_context($tocm);
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:edit');

        // Take only the ids from the request and re-read the rows. The posted bodies carry their own
        // contextid and item id, and those drive the file copy downstream — trusting them lets a
        // caller pull files out of any activity on the site, whatever the source id says.
        $requested = json_decode(required_param('annotations', PARAM_RAW), true);
        $requestedids = [];
        $edits = [];
        foreach ((array) $requested as $entry) {
            $entry = (array) $entry;
            if (empty($entry['id'])) {
                continue;
            }
            $itemid = (int) $entry['id'];
            $requestedids[] = $itemid;
            // The import modal and the paste flow let the author retitle, re-time and re-score each
            // interaction before copying, so those three fields are legitimate input and must survive
            // the re-read. Nothing else from the payload is kept.
            $edits[$itemid] = [
                'title' => isset($entry['title']) ? clean_param((string) $entry['title'], PARAM_TEXT) : null,
                'timestamp' => isset($entry['timestamp']) ? (float) $entry['timestamp'] : null,
                'xp' => isset($entry['xp']) ? max(0, (int) $entry['xp']) : null,
            ];
        }
        if (empty($requestedids)) {
            echo json_encode([]);
            break;
        }
        /* From the primary: these rows become the insert payload of the import and drive the
           cross-context file copy, and an author often imports something edited moments ago. */
        $rows = interactivevideo_util::read_from_primary(
            function () use ($DB, $requestedids) {
                return $DB->get_records_list('interactivevideo_items', 'id', array_unique($requestedids));
            },
            'interactivevideo_items'
        );
        if (empty($rows)) {
            echo json_encode([]);
            break;
        }
        // Every row must belong to one source activity, and the caller must be allowed to edit it.
        // annotationid is the instance id; the fromcm parameter is not usable here because its two
        // callers disagree on whether it holds an instance id or a course module id.
        $sourceinstance = (int) reset($rows)->annotationid;
        $rows = array_filter($rows, function ($row) use ($sourceinstance) {
            return (int) $row->annotationid === $sourceinstance;
        });
        [$sourcecm, $sourcecontext] = interactivevideo_util::require_import_source_access($sourceinstance);

        foreach ($rows as $row) {
            $edit = $edits[(int) $row->id] ?? [];
            if (isset($edit['title']) && $edit['title'] !== '') {
                $row->title = $edit['title'];
            }
            if (isset($edit['timestamp'])) {
                $row->timestamp = $edit['timestamp'];
            }
            if (isset($edit['xp'])) {
                $row->xp = $edit['xp'];
            }
        }

        $annotations = interactivevideo_util::import_annotations(
            $sourcecm->course,
            $cm->course,
            $cm->id,
            $sourcecm->id,
            $tocm,
            array_values($rows),
            $modulecontext->id,
            $sourcecontext->id
        );
        // One per created interaction, carrying where it came from: the import also copies the source
        // files across, so the origin is the part worth being able to trace later.
        foreach ($annotations as $created) {
            \mod_interactivevideo\event\interaction_created::create([
                'objectid' => $created->id,
                'context' => $modulecontext,
                'other' => [
                    'sourceitemid' => (int) ($created->oldid ?? 0),
                    'sourceinstanceid' => $sourceinstance,
                ],
            ])->trigger();
        }
        echo json_encode($annotations);
        break;
    case 'quick_edit_field':
        $id = required_param('id', PARAM_INT);
        [$item, $cm, $modulecontext] = interactivevideo_util::resolve_item_context($id);
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:edit');
        // A column name, not free text: PARAM_TEXT would carry the spaces, quotes and parentheses a
        // statement needs. quick_edit_field() checks it against the schema as well.
        $field = required_param('field', PARAM_ALPHANUMEXT);
        $value = required_param('value', PARAM_TEXT);
        $draftitemid = optional_param('draftitemid', 0, PARAM_INT);
        $record = interactivevideo_util::quick_edit_field($id, $field, $value, $modulecontext->id, $draftitemid);
        \mod_interactivevideo\event\interaction_updated::create([
            'objectid' => $id,
            'context' => $modulecontext,
            'other' => ['field' => $field],
        ])->trigger();
        echo json_encode($record);
        break;
    case 'get_cm_completion':
        $cmid = required_param('cmid', PARAM_INT);
        $cm = get_coursemodule_from_id('interactivevideo', $cmid, 0, false, MUST_EXIST);
        $modulecontext = context_module::instance($cm->id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        // Completion lookup falls back to the current user when handed 0; preserve that.
        $userid = required_param('userid', PARAM_INT) ?: (int) $USER->id;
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
            /* Tie the record to the instance this request was authorised against. require_user_access
               returns straight away for the caller's own record, so without this the module context
               resolved above never constrains which row is written, and a learner enrolled in two
               courses could end one activity's attempt while authorising against the other.
               interactivevideo_completion.cmid holds the instance id, not course_modules.id. */
            if ((int) $rec->cmid !== $interactivevideo) {
                throw new moodle_exception('invalidaccess', 'error');
            }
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
            /* The plugin's reads defend themselves inside get_state; this pin is for core's read of
               the stored state it compares against, same as the save path. */
            interactivevideo_util::pin_tables_to_primary('interactivevideo_completion', 'course_modules_completion');
            $completion->update_state($cm, COMPLETION_UNKNOWN, $userid);
            $overallcomplete = $completion->internal_get_state($cm, $userid, null);
        }
        echo json_encode(['id' => $id, 'timeended' => time(), 'overallcomplete' => $overallcomplete]);
        break;
    case 'update_ivitems_cache':
        $cmid = required_param('cmid', PARAM_INT);
        [$cm, $modulecontext] = interactivevideo_util::resolve_instance_context($cmid);
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:edit');
        interactivevideo_util::invalidate_items_cache($cmid);
        break;
    case 'delete_completion_data':
        $id = required_param('id', PARAM_INT);
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($id);
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:editreport');
        $itemid = required_param('itemid', PARAM_INT);
        $result = interactivevideo_util::delete_completion_data($id, $itemid, $rec->userid, $modulecontext->id);
        \mod_interactivevideo\event\progress_deleted::create([
            'objectid' => $id,
            'context' => $modulecontext,
            'relateduserid' => (int) $rec->userid,
            'other' => ['itemid' => $itemid],
        ])->trigger();
        echo $result;
        break;
    case 'delete_own_completion_data':
        $id = required_param('id', PARAM_INT);
        [$rec, $cm, $modulecontext] = interactivevideo_util::resolve_completion_context($id);
        require_login($cm->course, false, $cm);
        require_capability('mod/interactivevideo:view', $modulecontext);
        // The record decides whose data this is; a userid sent alongside it proves nothing.
        interactivevideo_util::require_user_access($rec->userid, $modulecontext, 'mod/interactivevideo:editreport');
        $itemid = required_param('itemid', PARAM_INT);
        $item = interactivevideo_util::require_own_clearable_item($itemid, (int) $rec->cmid);
        // The item's own deletion settings and the owned-log rule, which the player applies before it shows the control.
        interactivevideo_util::require_own_clear_allowed($item, $cm, (int) $rec->userid);
        $result = interactivevideo_util::delete_completion_data($id, $itemid, $rec->userid, $modulecontext->id);
        \mod_interactivevideo\event\progress_deleted::create([
            'objectid' => $id,
            'context' => $modulecontext,
            'relateduserid' => (int) $rec->userid,
            'other' => ['itemid' => $itemid],
        ])->trigger();
        echo $result;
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
        // Unlike most 'cmid' params in this file, the interactions editor sends a course module id
        // here, so this one resolves by course module rather than by instance.
        $cmid = required_param('cmid', PARAM_INT);
        $cm = get_coursemodule_from_id('interactivevideo', $cmid, 0, false, MUST_EXIST);
        $modulecontext = context_module::instance($cm->id);
        require_login($cm->course, false, $cm);
        \mod_interactivevideo\local\coursestaff::require_staff($modulecontext, 'mod/interactivevideo:edit');
        $annotations = required_param('annotations', PARAM_TEXT);
        $link = interactivevideo_util::download_annotations($annotations, $cmid, $cm->course, $modulecontext->id);
        echo $link;
        break;
    case 'set_defaults':
        // Defaults are stored per course, and the capability that guards them is declared at course
        // level, so the course is the right thing to key on. Course entry is asked before it, as
        // manage.php asks it for the same rows.
        $courseid = required_param('courseid', PARAM_INT);
        \mod_interactivevideo\local\course_entry::require_capability($courseid, 'mod/interactivevideo:manage');
        $defaults = required_param('defaults', PARAM_TEXT);
        $defaults = json_decode($defaults, true);
        $saved = interactivevideo_util::save_defaults_for_course($defaults, $courseid);
        echo json_encode($saved);
        break;
    case 'delete_default':
        $courseid = required_param('courseid', PARAM_INT);
        \mod_interactivevideo\local\course_entry::require_capability($courseid, 'mod/interactivevideo:manage');
        $type = required_param('type', PARAM_TEXT);
        if ($courseid != $context->get_course_context()->instanceid) {
            throw new moodle_exception('invalidcourseid', 'error');
        }
        interactivevideo_util::delete_default($courseid, $type);
        echo json_encode(['status' => 'success', 'type' => $type]);
        break;
    case 'get_vdocipher':
        $videoid = required_param('videoid', PARAM_ALPHANUMEXT);
        // Minting an OTP hands out playback rights, so the caller must be entitled to this specific
        // video: either it is the video of the activity they are watching, or they are authoring and
        // are still choosing one. Without this, any authenticated user could mint an OTP for any video
        // in the account just by knowing its id.
        if ($context->contextlevel == CONTEXT_MODULE) {
            require_capability('mod/interactivevideo:view', $context);
            $watchedcm = get_coursemodule_from_id('interactivevideo', $context->instanceid, 0, false, MUST_EXIST);
            require_login($watchedcm->course, false, $watchedcm);
            $videourl = (string) $DB->get_field('interactivevideo', 'videourl', ['id' => $watchedcm->instance]);
            /* Compare whole ids. A substring test passed on any prefix of the real id, and strpos
               returns 0 for an empty needle, so an empty videoid satisfied it as well. Anything that
               is not an exact match, including an activity whose video is not on VdoCipher at all,
               falls back to requiring the authoring capability. */
            $instancevideoid = interactivevideo_util::extract_vdocipher_videoid($videourl);
            if ($videoid === '' || $instancevideoid === '' || $videoid !== $instancevideoid) {
                \mod_interactivevideo\local\coursestaff::require_staff($context, 'mod/interactivevideo:edit');
            }
        } else if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT], true)) {
            // The activity does not exist yet, so there is nothing to match the video against. The course is entered
            // as staff; a category, whose roles have no enrolment to lapse, by the capability and its visibility.
            \mod_interactivevideo\local\coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');
        } else {
            throw new moodle_exception('invalidcontext');
        }
        $key = get_config('mod_interactivevideo', 'auth_vdocipher');
        $info = required_param('info', PARAM_ALPHA);
        require_once($CFG->libdir . '/filelib.php');
        // The VdoCipher host is fixed, so the security helper must stay enabled.
        $curl = new curl();
        $curl->setHeader('Accept: application/json');
        $curl->setHeader('Authorization: Apisecret ' . $key);
        $curl->setHeader('Content-Type: application/json');

        if ($info == 'otp') {
            // Minted per viewer on every load: the watermark rides on the OTP and names $USER.
            $url = "https://www.vdocipher.com/api/videos/$videoid/otp";
            $payload = json_encode(\mod_interactivevideo\local\vdocipher_otp::build_payload(
                $USER,
                (string) get_config('mod_interactivevideo', 'vdocipher_annotate'),
                getremoteaddr()
            ));
            $response = $curl->post($url, $payload, ['CURLOPT_TIMEOUT' => 15, 'CURLOPT_CONNECTTIMEOUT' => 10]);
        } else {
            $url = "https://www.vdocipher.com/api/videos/$videoid";
            $response = $curl->get($url, [], ['CURLOPT_TIMEOUT' => 15, 'CURLOPT_CONNECTTIMEOUT' => 10]);
        }

        echo $response;
        break;
}
