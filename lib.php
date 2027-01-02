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
 * Callback implementations for Interactivevideo
 *
 * Documentation: {@link https://moodledev.io/docs/apis/plugintypes/mod}
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_interactivevideo\local\remote_fetcher;

define('INTERACTIVEVIDEO_DISPLAY_INLINE', 1);
define('INTERACTIVEVIDEO_EVENT_TYPE_DUE', 'due');
// The most rows one drag-and-dropped list of videos may hold.
define('INTERACTIVEVIDEO_DNDUPLOAD_MAX_ROWS', 200);
// Learners whose grades are read and written at once: under 200, core looks their grades up by user id.
define('INTERACTIVEVIDEO_GRADE_BATCH', 100);

/**
 * Return if the plugin supports $feature.
 *
 * @param string $feature Constant representing the feature.
 * @return true | null True if the feature is supported, null otherwise.
 */
function interactivevideo_supports($feature) {
    global $CFG;
    $features = [
        FEATURE_MOD_INTRO,
        FEATURE_BACKUP_MOODLE2,
        FEATURE_SHOW_DESCRIPTION,
        FEATURE_COMPLETION_TRACKS_VIEWS,
        FEATURE_COMPLETION_HAS_RULES,
        FEATURE_GRADE_HAS_GRADE,
        FEATURE_GROUPS,
        FEATURE_GROUPINGS,
    ];
    if (in_array($feature, $features, true)) {
        return true;
    }
    if ($feature === FEATURE_MODEDIT_DEFAULT_COMPLETION) {
        return false;
    }
    if ($feature === FEATURE_MOD_PURPOSE) {
        return MOD_PURPOSE_CONTENT;
    }
    if ($CFG->branch >= 501 && $feature === FEATURE_MOD_OTHERPURPOSE) {
        return MOD_PURPOSE_ASSESSMENT;
    }
    return null;
}

/**
 * Returns subplugins with class name.
 * @param string $classname The class name.
 * @return array The subplugins.
 */
function interactivevideo_get_subplugins($classname) {
    return \mod_interactivevideo\local\installed_contenttypes::get_enabled_classes($classname);
}

/**
 * Mod edit form display options
 *
 * @param mixed $moduleinstance
 * @param array $current The options already stored on the activity, for settings the
 *      submitted form does not offer.
 * @return mixed
 */
function interactivevideo_display_options($moduleinstance, array $current = []) {
    $options = [];
    $options['cardsize'] = $moduleinstance->cardsize ?? 'large';
    $options['theme'] = $moduleinstance->theme ?? '';
    $options['darkmode'] = $moduleinstance->darkmode ?? 1;
    $options['customdescription'] = $moduleinstance->customdescription ?? '';
    $fields = [
        'distractionfreemode',
        'startscreenonly',
        'usefixedratio',
        'alignindicator',
        'autohidecontrols',
        'pauseonblur',
        'usecustomposterimage',
        'displayinline',
        'posterimagesize',
        'cardonly',
        'showposterimageright',
        'usecustomdescription',
        'launchinpopup',
        'aligncenter',
        'showprogressbar',
        'showcompletionrequirements',
        'showposterimage',
        'squareposterimage',
        'animatedposter',
        'showname',
        'autoplay',
        'allowdeleteprogress',
        'preventdevtools',
        'columnlayout',
        'showdescriptiononheader',
        'passwordprotected',
        'courseindex',
    ];
    foreach ($fields as $field) {
        $options[$field] = $moduleinstance->$field ?? 0;
    }

    // The outcome screen settings are offered by the activity form only. A form that
    // does not show them, such as quick settings, must not silently switch them off, so
    // they fall back to what is already stored rather than to zero.
    foreach (['showoutcomesonstartscreen', 'showoutcomesonendscreen', 'showoutcomesonreport'] as $field) {
        $options[$field] = isset($moduleinstance->$field)
            ? (int) $moduleinstance->$field
            : (int) ($current[$field] ?? 0);
    }
    $options['beforecompletion'] = $moduleinstance->beforecompletion ?? interactivevideo_default_appearance();
    $options['aftercompletion'] = $moduleinstance->aftercompletion ?? interactivevideo_default_appearance();
    $options['beforecompletionbehavior'] = $moduleinstance->beforecompletionbehavior ?? [];
    $options['aftercompletionbehavior'] = $moduleinstance->aftercompletionbehavior ?? [];

    return $options;
}

/**
 * Saves a new instance of the mod_interactivevideo into the database.
 *
 * Given an object containing all the necessary data, (defined by the form
 * in mod_form.php) this function will create a new instance and return the id
 * number of the instance.
 *
 * @param object $moduleinstance An object from the form.
 * @param mod_interactivevideo_mod_form $mform The form.
 * @param bool $batch True if the function is called from bulk insert.
 * @return int The id of the newly inserted record.
 */
function interactivevideo_add_instance($moduleinstance, $mform = null, $batch = false) {
    global $DB, $USER;

    $cmid = $moduleinstance->coursemodule;

    // An uploaded video enters only through the resumable upload, checked before anything is written, on the
    // same predicate as the move below: anything but a URL source moves the draft.
    $guardvideo = ($moduleinstance->source ?? null) != 'url';
    if ($guardvideo) {
        \mod_interactivevideo\local\video\save_guard::require_accepted(
            (int) $USER->id,
            (int) $moduleinstance->course,
            (int) ($moduleinstance->video ?? 0),
            [],
            requirefile: true
        );
    }
    // A video of a source another plugin provides: refused or recorded before the write.
    \mod_interactivevideo\local\videosource\dispatch::before_save($moduleinstance, (int) $USER->id, true);

    $moduleinstance->timecreated = time();
    $moduleinstance->timemodified = time();

    if (empty($moduleinstance->displayasstartscreen)) {
        $moduleinstance->displayasstartscreen = 0;
    }

    $moduleinstance->text = $moduleinstance->endscreentext;

    $moduleinstance->endscreentext = '';

    $moduleinstance->displayoptions = json_encode(interactivevideo_display_options($moduleinstance));

    // Validation can be skipped by other routes, and both values reach href, src and style attributes.
    foreach (['videourl', 'posterimage'] as $urlfield) {
        if (isset($moduleinstance->$urlfield)) {
            $moduleinstance->$urlfield = \mod_interactivevideo\local\external_url::clean((string) $moduleinstance->$urlfield);
        }
    }

    $moduleinstance->id = $DB->insert_record('interactivevideo', $moduleinstance);

    $context = context_module::instance($cmid);

    if (!$batch) {
        // Update the completion expected date.
        if (!empty($moduleinstance->completionexpected)) {
            \core_completion\api::update_completion_date_event(
                $moduleinstance->coursemodule,
                'interactivevideo',
                $moduleinstance->id,
                $moduleinstance->completionexpected
            );
        }

        $cmexist = $DB->record_exists('course_modules', [
            'module' => $moduleinstance->module,
            'instance' => $moduleinstance->id,
        ]);
        if (!$cmexist) {
            $DB->set_field('course_modules', 'instance', $moduleinstance->id, ['id' => $cmid]);
        }
    }

    // Handle the file upload for video.
    if ($moduleinstance->source == 'url') {
        // Make sure the video field is empty.
        $DB->set_field('interactivevideo', 'video', '', ['id' => $moduleinstance->id]);

        // Delete the draft area files. This is normally done by the cron job, but we might as well do it now.
        if (!empty($moduleinstance->video)) {
            $fs = get_file_storage();
            $usercontext = context_user::instance($USER->id);
            $fs->delete_area_files($usercontext->id, 'user', 'draft', $moduleinstance->video);
        }
    } else {
        $draftitemid = (int) ($moduleinstance->video ?? 0);
        // Move the file from the draft area, decided again and verified after the move (save_guard::save_draft());
        // a non-positive draft item moves nothing. A refusal leaves no half-made activity behind.
        try {
            \mod_interactivevideo\local\video\save_guard::save_draft(
                (int) $USER->id,
                (int) $moduleinstance->course,
                $draftitemid,
                [],
                $context,
                'mod_interactivevideo',
                'video',
                0,
                requirefile: true
            );
        } catch (moodle_exception $e) {
            $DB->delete_records('interactivevideo', ['id' => $moduleinstance->id]);
            throw $e;
        }

        // Clear the videourl field.
        $DB->set_field('interactivevideo', 'videourl', '', ['id' => $moduleinstance->id]);

        // Delete the draft area files. This is normally done by the cron job, but we might as well do it now.
        if ($draftitemid > 0) {
            $usercontext = context_user::instance($USER->id);
            get_file_storage()->delete_area_files($usercontext->id, 'user', 'draft', $draftitemid);
        }
    }

    $requiredupdate = false;
    if (!empty($moduleinstance->text['itemid'])) {
        $draftitemid = $moduleinstance->text['itemid'];
        $moduleinstance->endscreentext = file_save_draft_area_files(
            $draftitemid,
            $context->id,
            'mod_interactivevideo',
            'endscreentext',
            0,
            ['subdirs' => 0],
            $moduleinstance->text['text']
        );
        $requiredupdate = true;
    }

    // Save poster image file from draft area.
    $draftitemid = isset($moduleinstance->posterimagefile)
        && $moduleinstance->usecustomposterimage == 1 ? $moduleinstance->posterimagefile : null;
    if ($draftitemid) {
        file_save_draft_area_files(
            $draftitemid,
            $context->id,
            'mod_interactivevideo',
            'posterimage',
            0
        );
        $requiredupdate = true;
    }

    if ($requiredupdate) {
        $DB->update_record('interactivevideo', $moduleinstance);
    }

    interactivevideo_grade_item_update($moduleinstance);

    // Handle external plugins.
    $subplugins = interactivevideo_get_subplugins('ivmform');
    foreach ($subplugins as $subplugin) {
        if (method_exists($subplugin, 'add_instance')) {
            $subplugin::add_instance($moduleinstance, $mform, $context);
        }
    }

    return $moduleinstance->id;
}

/**
 * Updates an instance of the mod_interactivevideo in the database.
 *
 * Given an object containing all the necessary data (defined in mod_form.php),
 * this function will update an existing instance with new data.
 *
 * @param object $moduleinstance An object from the form in mod_form.php.
 * @param mod_interactivevideo_mod_form $mform The form.
 * @return bool True if successful, false otherwise.
 */
function interactivevideo_update_instance($moduleinstance, $mform = null) {
    global $CFG, $DB, $USER;
    $moduleinstance->id = $moduleinstance->instance;
    // Before we do anything, we need to check if the module instance has any video file, so we can delete it later.
    $oldvideo = $DB->get_field('interactivevideo', 'video', ['id' => $moduleinstance->id]);
    // A changed draft item (any source but a URL) becomes the video only when the resumable upload vouches for it
    // or it is the video already held, and, when the activity has interactions, only if it keeps the duration
    // (see save_guard). The move below runs on the same predicate; an unchanged draft item moves nothing.
    $videocontext = context_module::instance($moduleinstance->coursemodule);
    $heldvideo = \mod_interactivevideo\local\video\save_guard::held_hashes($videocontext, 'mod_interactivevideo', 'video', 0);
    $movevideo = ($moduleinstance->source ?? null) != 'url' && $oldvideo != $moduleinstance->video;
    if ($movevideo) {
        \mod_interactivevideo\local\video\save_guard::require_accepted(
            (int) $USER->id,
            (int) $moduleinstance->course,
            (int) $moduleinstance->video,
            $heldvideo,
            (int) $moduleinstance->id,
            true
        );
    }
    \mod_interactivevideo\local\videosource\dispatch::before_save($moduleinstance, (int) $USER->id);
    // The previous grade maximum decides how existing grades are brought back into step, so it is
    // read from the primary: a replica still holding the old maximum would rescale the wrong way.
    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
    $oldgrademax = (float) interactivevideo_util::read_from_primary(
        function () use ($DB, $moduleinstance) {
            return $DB->get_field('interactivevideo', 'grade', ['id' => $moduleinstance->id]);
        },
        'interactivevideo'
    );
    $moduleinstance->timemodified = time();
    $cmid = $moduleinstance->coursemodule;
    $draftitemid = $moduleinstance->endscreentext['itemid'];
    $text = $moduleinstance->endscreentext['text'];

    // Put the endscreentext stdClass into a single field.
    $moduleinstance->endscreentext = json_encode($moduleinstance->endscreentext);
    // Put all the display options into a single field.
    $moduleinstance->displayoptions = json_encode(interactivevideo_display_options($moduleinstance));

    $completiontimeexpected = !empty($moduleinstance->completionexpected) ? $moduleinstance->completionexpected : null;
    \core_completion\api::update_completion_date_event(
        $moduleinstance->coursemodule,
        'interactivevideo',
        $moduleinstance->id,
        $completiontimeexpected
    );

    $context = context_module::instance($cmid);
    if ($draftitemid) {
        $moduleinstance->endscreentext = file_save_draft_area_files(
            $draftitemid,
            $context->id,
            'mod_interactivevideo',
            'endscreentext',
            0,
            ['subdirs' => 0],
            $text
        );
    }

    if ($moduleinstance->source == 'url') {
        // Delete video file if any.
        if ($oldvideo) {
            // Delete the draft area files.
            $fs = get_file_storage();
            $fs->delete_area_files($context->id, 'mod_interactivevideo', 'video', 0);
            if ($moduleinstance->video) {
                $usercontext = context_user::instance($USER->id);
                $fs->delete_area_files($usercontext->id, 'user', 'draft', $moduleinstance->video);
            }
            $moduleinstance->video = '';
        }
    } else {
        if ($movevideo && (int) $moduleinstance->video > 0) {
            // Move the file from draft area to the correct area, replacing the old file, decided again and verified
            // after the move (save_guard::save_draft()). A non-positive draft item moves nothing and keeps the video.
            $draftitemid = (int) $moduleinstance->video;
            \mod_interactivevideo\local\video\save_guard::save_draft(
                (int) $USER->id,
                (int) $moduleinstance->course,
                $draftitemid,
                $heldvideo,
                $context,
                'mod_interactivevideo',
                'video',
                0,
                instanceid: (int) $moduleinstance->id,
                requirefile: true
            );
            // Delete the draft area files. This is normally done by the cron job, but we might as well do it now.
            $usercontext = context_user::instance($USER->id);
            get_file_storage()->delete_area_files($usercontext->id, 'user', 'draft', $draftitemid);
        }

        // Make sure the videourl field is empty.
        $moduleinstance->videourl = '';
    }

    foreach (['videourl', 'posterimage'] as $urlfield) {
        if (isset($moduleinstance->$urlfield)) {
            $moduleinstance->$urlfield = \mod_interactivevideo\local\external_url::clean((string) $moduleinstance->$urlfield);
        }
    }

    // Finally update the record.
    $DB->update_record('interactivevideo', $moduleinstance);

    // Save poster image file from draft area.
    $draftitemid = $moduleinstance->posterimagefile;
    if ($draftitemid) {
        $moduleinstance->posterimage = file_save_draft_area_files(
            $draftitemid,
            $context->id,
            'mod_interactivevideo',
            'posterimage',
            0
        );
    }

    // Let's update the grade item.
    interactivevideo_grade_item_update($moduleinstance);

    // Bring existing grades back into step, out of band. Note this is deliberately not an
    // unconditional recalculation: adding or removing an interaction changes what the
    // activity is worth, but must not move anybody's grade until they next attempt it.
    $newgrademax = (float) $moduleinstance->grade;
    if ($oldgrademax <= 0 && $newgrademax > 0) {
        // Grading has just been switched on, so nobody has a grade yet even though
        // learners may already have earned XP.
        \mod_interactivevideo\local\grade_sync::queue(
            $moduleinstance->id,
            \mod_interactivevideo\local\grade_sync::MODE_BACKFILL
        );
    } else if ($oldgrademax > 0 && $newgrademax > 0 && abs($oldgrademax - $newgrademax) > 0.00001) {
        // The maximum moved: keep every learner's percentage rather than recomputing.
        \mod_interactivevideo\local\grade_sync::queue(
            $moduleinstance->id,
            \mod_interactivevideo\local\grade_sync::MODE_RESCALE,
            $oldgrademax,
            $newgrademax
        );
    }

    // Attaching an outcome here creates its grade item once this function returns, so a
    // rating pass is queued to catch up learners who already have progress.
    \mod_interactivevideo\local\outcome_mapping::queue_backfill_for_activity(
        $moduleinstance,
        'interactivevideo',
        (int) $moduleinstance->id
    );
    // Handle external plugins.
    $subplugins = interactivevideo_get_subplugins('ivmform');
    foreach ($subplugins as $subplugin) {
        if (method_exists($subplugin, 'update_instance')) {
            $subplugin::update_instance($moduleinstance, $mform, $context);
        }
    }

    return true;
}

/**
 * Removes an instance of the mod_interactivevideo from the database.
 *
 * @param int $id Id of the module instance.
 * @return bool True if successful, false on failure.
 */
function interactivevideo_delete_instance($id) {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

    $exists = $DB->get_record('interactivevideo', ['id' => $id]);
    if (!$exists) {
        return false;
    }

    $cm = get_coursemodule_from_instance('interactivevideo', $id);

    /* Video acknowledgements are recorded on the course, not the activity, and stay: the save guard of every
       activity in the course reads them. The course deletion removes them (hook_callbacks). */

    // Handle external plugins.
    $subplugins = interactivevideo_get_subplugins('ivmform');
    foreach ($subplugins as $subplugin) {
        if (method_exists($subplugin, 'delete_instance')) {
            $subplugin::delete_instance($exists, $cm);
        }
    }

    \core_completion\api::update_completion_date_event($cm->id, 'interactivevideo', $exists->id, null);

    interactivevideo_grade_item_delete($exists);

    $DB->delete_records('interactivevideo', ['id' => $id]);

    // Delete all the annotations and their items.
    $DB->delete_records('interactivevideo_items', ['annotationid' => $id]);
    interactivevideo_util::invalidate_items_cache($id);

    // Delete all the completion records.
    $completions = $DB->get_recordset('interactivevideo_completion', ['cmid' => $id], '', 'id, cmid, userid');
    $cachekeys = [];
    foreach ($completions as $completion) {
        $cachekeys[] = [$completion->cmid, $completion->userid];
    }
    $completions->close();

    $DB->delete_records('interactivevideo_completion', ['cmid' => $id]);

    // Invalidation must follow the delete: purging first leaves a window in which a concurrent read
    // repopulates the cache from rows that are about to disappear.
    foreach ($cachekeys as $cachekey) {
        interactivevideo_util::invalidate_userprogress_cache($cachekey[0], $cachekey[1]);
    }

    // Delete all the logs.
    $DB->delete_records('interactivevideo_log', ['cmid' => $id]);

    // The scheduled reconciler's retry entries name the learners of this activity.
    \mod_interactivevideo\local\reconciler_state::forget_learners([$id]);

    // What the server measured of the activity's video, per learner.
    if ($cm) {
        \mod_interactivevideo\local\watch\recorder::delete_for_cms([(int) $cm->id]);
    }

    return true;
}

/**
 * Returns the lists of all browsable file areas within the given module context.
 *
 * The file area 'intro' for the activity introduction field is added automatically
 * by {@see file_browser::get_file_info_context_module()}.
 *
 * @package     mod_interactivevideo
 * @category    files
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param stdClass $context
 * @return string[].
 */
function interactivevideo_get_file_areas($course, $cm, $context) {
    return [
        'public',
        'content',
        'endscreentext',
        'attachments',
        'text1',
        'text2',
        'text3',
    ];
}

/**
 * File browsing support for mod_interactivevideo file areas.
 *
 * @package     mod_interactivevideo
 * @category    files
 *
 * @param file_browser $browser
 * @param array $areas
 * @param stdClass $course
 * @param stdClass $cm
 * @param stdClass $context
 * @param string $filearea
 * @param int $itemid
 * @param string $filepath
 * @param string $filename
 * @return file_info Instance or null if not found.
 */
function interactivevideo_get_file_info($browser, $areas, $course, $cm, $context, $filearea, $itemid, $filepath, $filename) {
    return null;
}

/**
 * Whether a file area holds a learner's own submitted answers.
 *
 * These areas are keyed by interactivevideo_log id, so serving one discloses that learner's
 * submission. Every other area of this module holds authored content, which stays readable
 * to anyone who can view the activity. The same list as {@see interactivevideo_util::LOG_FILE_AREAS},
 * kept here so serving a file does not load locallib.php.
 *
 * @param string $filearea The file area being served.
 * @return bool
 */
function interactivevideo_is_user_owned_filearea($filearea) {
    return in_array($filearea, ['attachments', 'text1', 'text2', 'text3'], true);
}

/**
 * Whether a file of this area and mimetype must be sent as an attachment rather than rendered by the browser.
 *
 * A learner's upload, a public copy, or anything in the video area that is not a video or audio file, would run as
 * a page of the Moodle origin for whoever opens it. The content area is exempt: local_ivhtmlviewer frames it on
 * purpose.
 *
 * @param string $filearea The file area being served.
 * @param string $mimetype The stored file's mimetype.
 * @return bool
 */
function interactivevideo_pluginfile_forcedownload($filearea, $mimetype) {
    if (interactivevideo_is_user_owned_filearea($filearea) || $filearea === 'public') {
        return true;
    }
    return $filearea === 'video' && !preg_match('~^(video|audio)/~', (string) $mimetype);
}

/**
 * Whether the current user may read the files attached to a given interaction log.
 *
 * The optional instance id confines the log to one activity. Without it, a teacher holding
 * viewreport on activity A could serve a log file belonging to activity B by presenting A's
 * pluginfile URL with B's log id. The parameter defaults to 0, which skips the confinement, so
 * existing two-argument callers keep working.
 *
 * A viewreport holder reads another learner's files only where separate groups let them see that
 * learner. An allocated peer reviewer is asked after that and is not held to groups: the allocation
 * is the grant.
 *
 * @param int $logid The interactivevideo_log id used as the file itemid.
 * @param context $context The module context the file lives in.
 * @param int $instanceid The interactivevideo instance the log must belong to, or 0 for no check.
 * @return bool
 */
function interactivevideo_can_access_log_file($logid, $context, $instanceid = 0) {
    global $DB, $USER;

    $log = $DB->get_record('interactivevideo_log', ['id' => $logid], 'id, userid, cmid');
    if (!$log) {
        return false;
    }

    // Cmid on a log row is the instance id, not course_modules.id.
    if ($instanceid && (int) $log->cmid !== (int) $instanceid) {
        return false;
    }

    if ((int) $log->userid === (int) $USER->id) {
        return true;
    }

    if (
        \mod_interactivevideo\local\coursestaff::is_staff($context, 'mod/interactivevideo:viewreport')
        && \mod_interactivevideo\local\group_visibility::user_visible($context, (int) $log->userid)
    ) {
        return true;
    }

    // An allocated peer reviewer may read that submission's files, whatever groups separate the two.
    if (class_exists(\local_ivpeerwork\access::class)) {
        return \local_ivpeerwork\access::reviewer_can_read('interactivevideo', (int) $log->id, (int) $USER->id);
    }

    return false;
}

/**
 * The WebVTT file of one embedded caption track of an activity's video, from a pluginfile path "<stream>.vtt".
 *
 * The video is the activity's own (the largest file of its video area, as view.php plays it); the request names only
 * the stream, so it can never point at the captions of a video another activity holds.
 *
 * @param context $context The activity's context.
 * @param array $args The path after the file area.
 * @return stored_file|null The file, or null when the path, the video or the track does not exist.
 */
function interactivevideo_embedded_captions_file($context, array $args): ?stored_file {
    if (!$context instanceof context_module || count($args) !== 1) {
        return null;
    }
    if (!preg_match('/^(\d{1,4})\.vtt$/', (string) $args[0], $match)) {
        return null;
    }
    $video = \mod_interactivevideo\local\video\embedded_captions::activity_video($context);
    if (!$video) {
        return null;
    }
    return \mod_interactivevideo\local\video\embedded_captions::track_file($video->get_contenthash(), (int) $match[1]);
}

/**
 * Refuse the activity's poster image to whoever does not see the activity on the course page.
 *
 * The course page draws the poster on the activity's card, and draws that card for an activity the viewer cannot open
 * yet (an access restriction shown with its conditions) as well as for one they can; core serves an activity's intro
 * files on that rule (file_pluginfile(), the intro area), without asking the section. A visitor without a login (but
 * on the front page, whose card they see), a learner of another course, a learner kept out of a hidden activity and a
 * role without mod/interactivevideo:view are refused: cm_info hides the activity from the course page for each of
 * them. So is a viewer who may not open the activity's section, for whom the page draws no card at all: cm_info
 * answers for the activity alone, so the section is asked beside it.
 *
 * @param stdClass $course The course object.
 * @param stdClass $cm The course module object.
 * @param context $context The module context.
 * @return void
 * @throws moodle_exception When the course may not be entered, or the activity is not shown.
 * @throws required_capability_exception Without mod/interactivevideo:view.
 */
function interactivevideo_require_poster_access($course, $cm, $context): void {
    // The site course lets a visitor in when the site asks no login, as its page does; any other course is require_login().
    require_course_login($course, true, null, false);
    $cminfo = cm_info::create($cm);
    $shown = $cminfo->is_visible_on_course_page() && $cminfo->get_section_info()->uservisible;
    if (!$cminfo->uservisible && !$shown) {
        // Never returns: the activity is neither available nor shown, so this is require_login()'s own refusal.
        require_login($course, true, $cminfo, false);
    }
    require_capability('mod/interactivevideo:view', $context);
}

/**
 * Serves the files from the mod_interactivevideo file areas.
 *
 * Core calls this for a module context with its course module, and for a course or the system context with
 * none. The plugin writes two areas at course level, the course defaults classes/form/settings_form.php
 * saves; every other context level, and every other area at course level, is not found before anything
 * reads the course module.
 *
 * @package     mod_interactivevideo
 * @category    files
 *
 * @param stdClass $course The course object.
 * @param stdClass|null $cm The course module object, null outside a module context.
 * @param context $context The context the file was asked for in.
 * @param string $filearea The name of the file area.
 * @param array $args Extra arguments (itemid, path).
 * @param bool $forcedownload Whether or not force download.
 * @param array $options Additional options affecting the file serving.
 */
function interactivevideo_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, $options = []) {
    /* The areas this activity writes; anything else is refused. Core has resolved the course module
       from the URL, so $context already confines every lookup to this activity, but the log areas
       hold one learner's work rather than the activity's content and are checked further below. */
    $itemareas = ['content', 'itext1', 'itext2', 'itext3', 'asset'];
    $instanceareas = ['video', 'endscreentext', \mod_interactivevideo\local\video\embedded_captions::FILEAREA];
    /* The poster is drawn on the course page as well, so it follows that page's rule
       ({@see interactivevideo_require_poster_access()}). The public copy is what the online document viewers fetch
       without a session: such a request carries a signature, and only a valid one stands in for the login. */
    $ownruleareas = [\mod_interactivevideo\local\public_link::FILEAREA, 'posterimage'];

    if ($context->contextlevel == CONTEXT_COURSE) {
        /* The course defaults, the poster image and the end screen. Only the pages that author them read them
           (the course settings, the activity form, the drag-and-drop upload); an activity created from the
           defaults copies both into its own context, which is where its learners read them. */
        if (!in_array($filearea, ['posterimage', 'endscreentext'], true)) {
            send_file_not_found();
        }
        require_login($course, true);
        // As staff: require_login() admits a teacher whose own enrolment lapsed as a temporary guest wherever guest
        // access needs no password.
        \mod_interactivevideo\local\coursestaff::require_staff(
            $context,
            ['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance']
        );
    } else {
        if ($context->contextlevel != CONTEXT_MODULE || empty($cm)) {
            send_file_not_found();
        }

        if (
            !interactivevideo_is_user_owned_filearea($filearea)
            && !in_array($filearea, array_merge($itemareas, $instanceareas, $ownruleareas), true)
        ) {
            send_file_not_found();
        }

        /* Null without a signature. A signature that does not open this very file now is the not-found answer a
           missing file gets, never a fall back to the login, so a viewer cannot tell a wrong MAC from an expired one. */
        $signed = null;
        if ($filearea === \mod_interactivevideo\local\public_link::FILEAREA) {
            $signed = \mod_interactivevideo\local\public_link::verify_request($context, 'mod_interactivevideo', $args);
            if ($signed === false) {
                send_file_not_found();
            }
        }

        if ($filearea === 'posterimage') {
            interactivevideo_require_poster_access($course, $cm, $context);
        } else if ($signed !== true) {
            require_login($course, true, $cm);
            /* require_login() with the course module already refuses a viewer without :view: cm_info marks the
               activity not uservisible when is_user_access_restricted_by_capability() finds no mod/<name>:view for
               the viewer, and require_login() then redirects (or throws, when it may not redirect). Asked again so
               the check stays when the module is not handed to require_login(). */
            require_capability('mod/interactivevideo:view', $context);
        }

        // The captions extracted from the activity's own video (local\video\embedded_captions): the path names a stream,
        // never a video, so the content hash comes from the activity's video area and one activity cannot read another's.
        if ($filearea === \mod_interactivevideo\local\video\embedded_captions::FILEAREA) {
            $file = interactivevideo_embedded_captions_file($context, $args);
            if (!$file) {
                send_file_not_found();
            }
            send_stored_file($file, 0, 0, false, $options);
            return;
        }
    }

    /* Item ids are digits. A text that is not is not found rather than read as item 0, which the course defaults
       and the activity's own poster and end screen use, and digits followed by text never read as that item; the
       log query never receives it. Checked after the login and capability checks, so a visitor who may not read
       the area learns nothing from the id. {@see flexbook_pluginfile_resolve()} carries the same check. */
    $itemid = array_shift($args);
    if (!is_string($itemid) && !is_int($itemid) || !ctype_digit((string) $itemid)) {
        send_file_not_found();
    }
    $itemid = (int) $itemid;
    $filename = array_pop($args);
    if (!$args) {
        $filepath = '/';
    } else {
        $filepath = '/' . implode('/', $args) . '/';
    }

    // A log row's files are one learner's upload, so viewing the activity is not enough to read them. The
    // instance id stops one activity's URL serving another activity's log file.
    if (
        interactivevideo_is_user_owned_filearea($filearea)
        && !interactivevideo_can_access_log_file($itemid, $context, $cm->instance)
    ) {
        send_file_not_found();
    }

    // Retrieve the file from the Files API.
    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'mod_interactivevideo', $filearea, $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        send_file_not_found();
    }

    // Finally send the file.
    $forcedownload = $forcedownload || interactivevideo_pluginfile_forcedownload($filearea, $file->get_mimetype());
    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * Extends the settings navigation with the mod_interactivevideo settings.
 *
 * This function is called when the context for the page is a mod_interactivevideo module.
 * This is not called by AJAX so it is safe to rely on the $PAGE.
 *
 * @param settings_navigation $settingsnav {@see settings_navigation}
 * @param navigation_node $interactivevideonode {@see navigation_node}
 */
function interactivevideo_extend_settings_navigation($settingsnav, $interactivevideonode = null) {
    $page = $settingsnav->get_page();

    // Interaction tab.
    if (\mod_interactivevideo\local\coursestaff::is_staff($page->context, 'mod/interactivevideo:edit')) {
        $interactivevideonode->add(
            get_string('interactions', 'mod_interactivevideo'),
            new moodle_url('/mod/interactivevideo/interactions.php', ['id' => $page->cm->id]),
            $interactivevideonode::TYPE_SETTING,
            null,
            null,
            new pix_icon('i/edit', '')
        );
    }

    // Report tab.
    if (\mod_interactivevideo\local\coursestaff::is_staff($page->context, 'mod/interactivevideo:viewreport')) {
        $interactivevideonode->add(
            get_string('report', 'mod_interactivevideo'),
            new moodle_url('/mod/interactivevideo/report.php', ['id' => $page->cm->id, 'group' => 0]),
            $interactivevideonode::TYPE_SETTING,
            null,
            null,
            new pix_icon('i/report', '')
        );
    }
}

/**
 * Add a get_coursemodule_info function.
 *
 * Given a course_module object, this function returns any "extra" information that may be needed
 * when printing this activity in a course listing.  See get_array_of_activities() in course/lib.php.
 *
 * @param stdClass $coursemodule The coursemodule object (record).
 * @return cached_cm_info An object on information that the courses
 *                        will know about (most noticeably, an icon).
 */
function interactivevideo_get_coursemodule_info($coursemodule) {
    global $DB;
    $dbparams = ['id' => $coursemodule->instance];
    $interactive = $DB->get_record('interactivevideo', $dbparams, '*');
    if (!$interactive) {
        return false;
    }

    $result = new cached_cm_info();
    $result->name = $interactive->name;
    // Published to everybody who sees the activity on the course page, a learner it is still locked for included:
    // core_course_get_contents returns all of it. The video's address and the end screen therefore stay in the table,
    // and the description is emptied for that learner in interactivevideo_cm_info_dynamic().
    $result->customdata['displayoptions'] = $interactive->displayoptions;
    $result->customdata['intro'] = $interactive->intro;
    $result->customdata['displayasstartscreen'] = $interactive->displayasstartscreen;
    if ($coursemodule->showdescription) {
        $result->content = format_module_intro('interactivevideo', $interactive, $coursemodule->id, false);
    }

    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $result->customdata['customcompletionrules']['completionpercentage'] = $interactive->completionpercentage;
        // Add extended completion.
        $result->customdata['extendedcompletion'] = $interactive->extendedcompletion ?? '[]';
        // An activity without extended conditions stores an empty string, which decodes to null.
        foreach ((array) json_decode((string) $result->customdata['extendedcompletion']) as $rule => $value) {
            $result->customdata['customcompletionrules'][$rule] = $value;
        }
    }
    // Pass startendtime to be used in the completion tracking.
    $result->customdata['startendtime'] = $interactive->starttime . "-" . $interactive->endtime;
    $result->customdata['type'] = $interactive->type;
    // Printed into attributes on the course page and the manage page, so a stored value that is not an
    // external http(s) address (a row written before the check, or restored from a backup) never leaves here.
    // The stored poster only: the forms that read this key save it back to the column, so it never carries an address
    // bound to this course module.
    $result->customdata['posterimage'] = \mod_interactivevideo\local\external_url::clean((string) $interactive->posterimage);
    // Only for a video whose source has images: core_course_get_contents publishes customdata, which stays as it was
    // without one. The thumbnail address is what a page draws while there is no stored poster; it is kept apart from
    // posterimage. The keys keep the names they had when Bunny Stream was the only such source.
    if ($interactive->source === 'url') {
        foreach (['bunnyposter' => 'thumbnail', 'bunnypreview' => 'preview', 'bunnyclip' => 'clip'] as $key => $kind) {
            $address = \mod_interactivevideo\local\videosource\dispatch::image_url(
                (int) $coursemodule->id,
                (string) $interactive->videourl,
                $kind
            );
            if ($address !== null) {
                $result->customdata[$key] = $address;
            }
        }
    }
    return $result;
}

/**
 * Create an afterlink action buttons.
 *
 * @param cm_info $cm
 * @return string
 */
function interactivevideo_afterlink(cm_info $cm) {
    // Set after link.
    $afterlink = '';

    $context = context_module::instance($cm->id);
    if (\mod_interactivevideo\local\coursestaff::is_staff($context, 'mod/interactivevideo:edit')) {
        $afterlink .= html_writer::link(
            'javascript:void(0)',
            '<i class="fa fa-edit" aria-hidden="true"></i>',
            [
                'class' => 'p-1 iv-mr-1 iv_quickform',
                'title' => get_string('editwithctrlclick', 'mod_interactivevideo'),
                'aria-label' => get_string('editwithctrlclick', 'mod_interactivevideo'),
                'data-contextid' => $context->id,
                'data-courseid' => $cm->course,
                'data-cmid' => $cm->id,
                'data-interaction' => $cm->instance,
                'data-href' => new moodle_url('/course/modedit.php?', ['update' => $cm->id]),
            ]
        );

        $afterlink .= html_writer::link(
            new moodle_url('/mod/interactivevideo/interactions.php', ['id' => $cm->id]),
            '<i class="fa fa-bullseye" aria-hidden="true"></i>',
            [
                'class' => 'p-1 iv-mr-1',
                'title' => get_string('interactions', 'mod_interactivevideo'),
                'aria-label' => get_string('interactions', 'mod_interactivevideo'),
            ]
        );
    }
    if (\mod_interactivevideo\local\coursestaff::is_staff($context, 'mod/interactivevideo:viewreport')) {
        $afterlink .= html_writer::link(
            'javascript:void(0)',
            '<i class="fa fa-table" aria-hidden="true"></i>',
            [
                'class' => 'p-1 iv-mr-1 launch-report',
                'title' => get_string('reportwithctrlclick', 'mod_interactivevideo'),
                'aria-label' => get_string('reportwithctrlclick', 'mod_interactivevideo'),
                'data-title' => $cm->get_name(),
                'data-href' => new moodle_url('/mod/interactivevideo/report.php', ['id' => $cm->id, 'group' => 0]),
            ]
        );
    }

    return $afterlink;
}

/**
 * Whether this page is the one that renders the course's activity listing.
 *
 * The inline card replaces the activity's own link, so set_no_view_link() may only be applied
 * where the card is actually drawn. Everywhere else — navigation, the course index, blocks,
 * the activity chooser — still needs cm_info::$url, and nulling it there is fatal as soon as
 * anything casts the URL to a string.
 *
 * Covers course/view.php and the site home, which is the same listing rendered at a different
 * page type, plus the course editor's cm and section fragments. Excludes the course overview
 * fragment (course/overview.php), whose table drops any activity without a view URL.
 *
 * @return bool
 */
function interactivevideo_page_lists_activities() {
    global $PAGE;

    // Deliberately a body-class test rather than a page-type or WS_SERVER one. Body classes
    // derive from the page type, so a web service request carries neither of these, which is
    // what keeps the activity URL intact for the mobile app. A page-type test would be
    // equivalent here, but WS_SERVER is not: format_mtube renders its sections through a web
    // service and does want the cards, so web services cannot be excluded as a class.
    $classes = (string) $PAGE->bodyclasses;

    if (strpos($classes, 'path-course-view') !== false) {
        return true;
    }
    if (strpos($classes, 'path-site') === false) {
        return false;
    }

    // A real site home is not an AJAX request. Under AJAX, path-site comes from the
    // $PAGE->set_url('/') hack in core_external::get_fragment(), which is shared by the course
    // editor's cm and section fragments (they do draw the cards) and by the course overview
    // fragment. The overview table only lists activities that have a view URL, so keep it there.
    if (!defined('AJAX_SCRIPT') || !AJAX_SCRIPT) {
        return true;
    }

    // Match on get_fragment()'s own arguments, not on the overview callback being in the stack:
    // get_fragment() renders the page header before calling back, and a course index drawn in
    // that header already builds this activity's dynamic data, which is then kept for the request.
    foreach (debug_backtrace() as $frame) {
        if (($frame['class'] ?? '') === 'core_external' && $frame['function'] === 'get_fragment') {
            $args = $frame['args'] ?? [];
            return ($args[0] ?? '') !== 'core_course' || ($args[1] ?? '') !== 'course_overview';
        }
    }

    return true;
}

/**
 * Whether the current page shows any interactive video, so page assets are worth loading.
 *
 * Asks about the page's content rather than its type: the cards render wherever Moodle lists
 * activities, which includes the site home, not only course/view.php.
 *
 * @return bool
 */
function interactivevideo_page_has_instances() {
    global $PAGE;

    if (empty($PAGE->course->id)) {
        return false;
    }

    try {
        $modinfo = get_fast_modinfo($PAGE->course);
    } catch (moodle_exception $e) {
        return false;
    }

    return !empty($modinfo->get_instances_of('interactivevideo'));
}

/**
 * Dynamically updates the course module information.
 *
 * @param cm_info $cm The course module information object.
 */
function interactivevideo_cm_info_dynamic(cm_info $cm) {
    // Before the page test: a web service lists no activities, and core_course_get_contents publishes the custom data of
    // an activity whose restriction is only displayed. The key stays, because course formats read it. The method and
    // not the property, which core refuses while dynamic data is being built.
    if (!$cm->get_user_visible()) {
        $cm->override_customdata('intro', '');
    }

    if (!interactivevideo_page_lists_activities()) {
        return;
    }

    $afterlink = interactivevideo_afterlink($cm);

    // Must be the method, not the ->customdata property: this callback runs while dynamic data
    // is being built, and the property form would re-enter __get() and fail. Core documents
    // get_custom_data() as the form to use when it may be reached recursively.
    $customdata = $cm->get_custom_data();
    $displayoptions = json_decode($customdata['displayoptions']);
    if ((isset($displayoptions->displayinline) && $displayoptions->displayinline == INTERACTIVEVIDEO_DISPLAY_INLINE)) {
        $cm->set_no_view_link();
    } else {
        $cm->set_after_link($afterlink);
    }
}

/**
 * Callback function to display custom information for the interactive video module.
 *
 * This function is called when viewing the course module information.
 *
 * @param cm_info $cm The course module information object.
 */
function interactivevideo_cm_info_view(cm_info $cm) {
    global $PAGE;
    $customdata = $cm->customdata;
    $displayoptions = json_decode($customdata['displayoptions']);
    $displayinline = isset($displayoptions->displayinline) && $displayoptions->displayinline == INTERACTIVEVIDEO_DISPLAY_INLINE;
    if ($displayoptions->launchinpopup) {
        $cm->set_extra_classes('launchinpopup');
    }
    // Deliberately broader than the link-suppression test in cm_info_dynamic. A course context
    // is enough, because renderers other than course/view.php draw these cards too, notably
    // format_mtube fetching its sections over a web service. Narrowing this to the listing
    // pages stops those cards rendering at all.
    if ($displayinline && strpos((string) $PAGE->bodyclasses, 'format-') !== false) {
        $cm->set_content(interactivevideo_displayinline($cm));
    }
}

/**
 * The learner's stored progress, as the inline activity card needs it.
 *
 * Runs once per inline activity on every course page render, so it reads only the columns the card uses.
 *
 * get_records() with a limit rather than get_record(), for a site whose upgrade has not made (cmid, userid) unique
 * yet: on a duplicate get_record() raises a debugging notice and returns an arbitrary row, while ordering by id
 * picks the row the upgrade keeps.
 *
 * Not interactivevideo_util::get_progress(): on a cache miss it creates the completion row, so a course
 * page would create one for every learner who loads it, and it never returns false, which is what tells
 * the card that the learner has not opened the activity.
 *
 * @param int $interactivevideo The interactive video instance id, which is completion.cmid here.
 * @param int $userid The learner.
 * @param bool $withdetails Whether completiondetails is needed, which only the analytics card reads.
 * @return stdClass|false The completion row, or false when the learner has none.
 */
function interactivevideo_card_progress($interactivevideo, $userid, $withdetails = false) {
    global $DB;

    $fields = 'id, xp, completeditems, completionpercentage';
    if ($withdetails) {
        $fields .= ', completiondetails';
    }

    $records = $DB->get_records(
        'interactivevideo_completion',
        [
            'userid' => $userid,
            'cmid' => $interactivevideo,
        ],
        'id ASC',
        $fields,
        0,
        1
    );

    return reset($records);
}

/**
 * Displays the interactive video inline.
 *
 * @param cm_info $cm Course module information.
 */
function interactivevideo_displayinline(cm_info $cm) {
    global $DB, $USER, $CFG, $OUTPUT, $PAGE;
    // The interactivevideo_util class lives in locallib.php, which is not autoloaded, and this runs wherever a
    // course format renders the activity, including a format's web service that loads no page of this plugin.
    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
    $customdata = $cm->customdata;
    if (!isset($customdata['type'])) {
        // Fall back in case the customdata is not fully built.
        $interactivevideo = $DB->get_record(
            'interactivevideo',
            ['id' => $cm->instance],
            'id, name, starttime, endtime, type, posterimage, intro, introformat, completionpercentage'
        );
        if (!$interactivevideo) {
            return '';
        }
    } else {
        $startend = explode('-', $customdata['startendtime']);
        $interactivevideo = [
            'id' => $cm->instance,
            'name' => $cm->name,
            'starttime' => $startend[0],
            'endtime' => $startend[1],
            'type' => $customdata['type'],
            'posterimage' => $customdata['posterimage'],
            'intro' => $cm->content,
            'introformat' => FORMAT_HTML,
            'completionpercentage' => isset($customdata['customcompletionrules'])
                ? $customdata['customcompletionrules']['completionpercentage'] : 0,
        ];
    }

    $interactivevideo = (object) $interactivevideo;

    // Set after link.
    $afterlink = interactivevideo_afterlink($cm);

    $displayoptions = json_decode($cm->customdata['displayoptions']);
    $customposter = false;
    if (isset($displayoptions->usecustomposterimage) && $displayoptions->usecustomposterimage) {
        $fs = get_file_storage();
        $file = $fs->get_area_files(
            $cm->context->id,
            'mod_interactivevideo',
            'posterimage',
            0,
            'filesize DESC',
        );
        $file = reset($file);
        if ($file) {
            $posterimage = moodle_url::make_pluginfile_url(
                $file->get_contextid(),
                $file->get_component(),
                $file->get_filearea(),
                $file->get_itemid(),
                $file->get_filepath(),
                $file->get_filename()
            );
            $interactivevideo->posterimage = $posterimage->out();
            $customposter = true;
        }
    }

    // The animated preview a video source has for the activity's video, painted over the poster on hover by styles.css;
    // an uploaded poster is the teacher's choice and keeps the card still.
    // A source may have a clip too, which launch.js plays instead, over the preview only when the clip fails.
    $bunnypreview = '';
    $previewclip = '';
    if (!empty($displayoptions->animatedposter) && !$customposter) {
        $previewclip = \mod_interactivevideo\local\external_url::clean($customdata['bunnyclip'] ?? '');
        $bunnypreview = \mod_interactivevideo\local\sink_text::css_url(
            \mod_interactivevideo\local\external_url::clean($customdata['bunnypreview'] ?? '')
        );
    }

    // No stored or uploaded poster: the thumbnail address a video source has for the video, else the generated image.
    // A poster that is the video's own frame has the shape of the preview, which launch.js sizes the card by.
    $previewfit = false;
    if ($interactivevideo->posterimage == '') {
        $interactivevideo->posterimage = \mod_interactivevideo\local\external_url::clean($customdata['bunnyposter'] ?? '');
        $previewfit = $bunnypreview !== '' && $interactivevideo->posterimage != '';
    }
    $interactivevideo->posterimage = $interactivevideo->posterimage == '' ?
        $OUTPUT->get_generated_image_for_id($cm->id) : $interactivevideo->posterimage; // Fallback to default image.
    $duration = (int)$interactivevideo->endtime - (int)$interactivevideo->starttime;
    // Convert to hh:mm:ss format.
    $duration = gmdate($duration >= 3600 ? 'H:i:s' : 'i:s', (int) $duration);

    // A course format hands both over already formatted, and the card prints them as text.
    foreach (['sectionname', 'subsection'] as $namefield) {
        if (isset($displayoptions->$namefield) && is_string($displayoptions->$namefield)) {
            $displayoptions->$namefield = \mod_interactivevideo\local\sink_text::plain_name($displayoptions->$namefield);
        }
    }

    // Format the intro: keep text only and truncate it.
    $datafortemplate = [
        'interactivevideo' => $interactivevideo,
        'cm' => $cm,
        'displayoptions' => $displayoptions,
        'hascompletion' => isset($displayoptions->hascompletion),
        'passwordprotected' => isset($displayoptions->passwordprotected) && $displayoptions->passwordprotected,
        'overallcomplete' => isset($displayoptions->hascompletion)
            && isset($displayoptions->overallcompletion) && $displayoptions->overallcompletion == 1,
        'launchinpopup' => isset($displayoptions->launchinpopup) && $displayoptions->launchinpopup,
        'baseurl' => $CFG->wwwroot,
        'duration' => $duration,
        'formattedname' => format_string($cm->name),
        // The same name for attributes: format_string() keeps quotes and numeric entities.
        'plainname' => \mod_interactivevideo\local\sink_text::plain_name($cm->name),
        'showdescription' => $cm->showdescription,
        'formattedintro' => format_module_intro('interactivevideo', $interactivevideo, $cm->id, false),
        'originalintro' => htmlentities($interactivevideo->intro ?? ''),
        'size' => isset($displayoptions->cardsize) ? $displayoptions->cardsize : 'large',
        'posterimagesize' => isset($displayoptions->posterimagesize)
            && $displayoptions->posterimagesize,
        'issmall' => isset($displayoptions->cardsize)
            && ($displayoptions->cardsize == 'small' || $displayoptions->cardsize == 'medium'
                || $displayoptions->cardsize == 'mediumlarge'),
        'columnlayout' => isset($displayoptions->columnlayout) ? $displayoptions->columnlayout : '1',
        'afterlink' => $afterlink,
        'posterimagesquare' => isset($displayoptions->squareposterimage) && $displayoptions->squareposterimage,
        'aligncenter' => isset($displayoptions->aligncenter) && $displayoptions->aligncenter,
        'bunnypreview' => $bunnypreview,
        'previewclip' => $previewclip,
        'previewfit' => $previewfit,
    ];

    if (isset($displayoptions->cardsize)) {
        $datafortemplate['usecustomdesc'] = isset($displayoptions->usecustomdescription) && $displayoptions->usecustomdescription;
        $datafortemplate['customdesc'] = isset($displayoptions->customdescription)
            ? $displayoptions->customdescription : '';
        $datafortemplate['showposterimageright'] = isset($displayoptions->showposterimageright)
            && $displayoptions->showposterimageright;
        $datafortemplate['showposterimage'] = isset($displayoptions->showposterimage) && $displayoptions->showposterimage;
        $datafortemplate['showprogressbar'] = isset($displayoptions->showprogressbar) && $displayoptions->showprogressbar;
        $datafortemplate['showcompletion'] = isset($displayoptions->showcompletionrequirements)
            && $displayoptions->showcompletionrequirements;
        $datafortemplate['cardonly'] = isset($displayoptions->cardonly) && $displayoptions->cardonly;
        $datafortemplate['showname'] = isset($displayoptions->showname) && $displayoptions->showname;

        if ($datafortemplate['cardonly']) {
            $datafortemplate['showposterimageright'] = false;
            $datafortemplate['usecustomdesc'] = false;
            $datafortemplate['showdescription'] = false;
            $datafortemplate['showposterimage'] = true;
            $datafortemplate['columnlayout'] = false;
        }
        if ($datafortemplate['usecustomdesc']) {
            $datafortemplate['showdescription'] = true;
            $datafortemplate['formattedintro'] = '<span class="nolink">'
                . format_text($datafortemplate['customdesc'], FORMAT_PLAIN) . '</span>';
            $datafortemplate['originalintro'] = $datafortemplate['customdesc'];
        }
    }

    if (!$cm->uservisible) {
        return $OUTPUT->render_from_template('mod_interactivevideo/activitycard', $datafortemplate);
    }

    // Completion details.
    $completion = null;
    $getcompletion = false;
    if ($datafortemplate['launchinpopup']) {
        $getcompletion = true;
    }

    if ($datafortemplate['showcompletion']) {
        $getcompletion = true;
    }

    if (isguestuser()) {
        // Guest user.
        $getcompletion = false;
    }

    if ($getcompletion) {
        $completiondetails = \core_completion\cm_completion_details::get_instance($cm, $USER->id);
        if ($CFG->branch < 404) {
            $completion = $OUTPUT->activity_information($cm, $completiondetails, []);
        } else {
            $activitycompletion = new \core_course\output\activity_completion($cm, $completiondetails);
            $output = $PAGE->get_renderer('core');
            $activitycompletiondata = (array) $activitycompletion->export_for_template($output);
            if ($activitycompletiondata["hascompletion"]) {
                if ($CFG->branch >= 503 && !empty($activitycompletiondata["showmanualcompletion"])) {
                    $completion = $OUTPUT->render_from_template('core_course/completion_manual', $activitycompletiondata);
                } else {
                    $completion = $OUTPUT->render_from_template('core_course/activity_info', $activitycompletiondata);
                }
            }
        }
    }
    $datafortemplate['completion'] = $completion;

    // Get interactive_items. Must include skipsegments for filtering later.
    $enabledcontenttypes = \mod_interactivevideo\local\installed_contenttypes::get_enabled();
    $contenttypes = implode(',', $enabledcontenttypes);
    $includeanalytics = in_array('local_ivanalytics', $enabledcontenttypes);
    $items = interactivevideo_util::get_cached_items($cm->instance);

    // What if $enabedcontenttypes changes?
    $items = array_filter($items, function ($item) use ($contenttypes) {
        return strpos($contenttypes, $item->type) !== false;
    });

    // Has video track?
    $hastracks = false;
    $hasalternative = false;
    $videotrack = array_filter($items, function ($item) {
        return $item->type == 'videotrack';
    });

    $videotrack = reset($videotrack);

    if ($videotrack && $videotrack->char1 == 'series') {
        $hastracks = true;
    } else if ($videotrack && $videotrack->char1 == 'alternative') {
        $hasalternative = true;
    }

    // The analytics interaction is not gradable, so it is picked up separately from the
    // reachable-items rule below; it only tells the card whether to load detail data.
    $analytics = false;
    if ($includeanalytics) {
        $analytics = array_filter($items, function ($item) use ($interactivevideo) {
            // An end that is not after the start is no trim at all, as in get_reachable_gradable_items().
            $trimmed = (float) $interactivevideo->endtime > (float) $interactivevideo->starttime;
            return $item->type === 'analytics'
                && (!$trimmed
                    || ($item->timestamp >= $interactivevideo->starttime
                        && $item->timestamp <= $interactivevideo->endtime)
                    || $item->timestamp < 0);
        });
        $analytics = reset($analytics);
    }

    // Shared with completion and grading so the counts on the card cannot drift from them.
    $relevantitems = interactivevideo_util::get_reachable_gradable_items(
        $cm->instance,
        \context_module::instance($cm->id)->id,
        $interactivevideo
    );

    if (!isguestuser()) {
        $usercompletion = interactivevideo_card_progress($cm->instance, $USER->id, (bool) $analytics);
    } else {
        $usercompletion = interactivevideo_util::get_progress($cm->instance, 1, false);
    }

    // Only bail when there is genuinely nothing to draw. An analytics interaction is not
    // gradable, so it never appears in the reachable-gradable set, but it still renders the
    // watch progress bar further down and must not be short-circuited away here.
    if (!$relevantitems && !$analytics) {
        $datafortemplate['noitems'] = true;
        if (!$usercompletion) {
            $datafortemplate['new'] = true;
        }
        return $OUTPUT->render_from_template('mod_interactivevideo/activitycard', $datafortemplate);
    }

    if (!$usercompletion) {
        $datafortemplate['new'] = true;
        $usercompletion = [
            'xp' => 0,
            'completionpercentage' => 0,
            'completeditems' => '[]',
            'completiondetails' => '[]',
        ];
    } else {
        $usercompletion = (array) $usercompletion;
    }
    if ($usercompletion['completeditems'] == '') {
        $usercompletion['completeditems'] = '[]';
    }
    $completeditems = json_decode($usercompletion['completeditems'], true);
    // Make sure $completeditems are in the relevantitems.
    $completeditems = array_filter($completeditems, function ($item) use ($relevantitems) {
        foreach ($relevantitems as $ri) {
            if ($item == $ri->id) {
                return true;
            }
        }
        return false;
    });
    // Must be unique.
    $completeditems = array_unique($completeditems);
    $datafortemplate['completeditems'] = count($completeditems);

    $datafortemplate['noitems'] = count($relevantitems) == 0;

    if (!$datafortemplate['noitems']) {
        $datafortemplate['totalitems'] = count($relevantitems);
        // XP is stored as decimal(10,2), so it arrives as '5.00'. Cast to float so the card
        // shows 5 and 2.5 rather than 5.00 and 2.50.
        $datafortemplate['totalxp'] = (float) array_sum(array_column($relevantitems, 'xp'));

        if ((float) $datafortemplate['totalxp'] == 0) {
            $datafortemplate['noxp'] = true;
        }

        // Get completion information.
        $usercompletion['completionpercentage'] = round(($datafortemplate['completeditems'] / $datafortemplate['totalitems'])
            * 100);
        $usercompletion['xp'] = (float) $usercompletion['xp'];
        $datafortemplate['usercompletion'] = $usercompletion;
        $datafortemplate['completed'] = $usercompletion['completionpercentage'] == 100
            || ($interactivevideo->completionpercentage > 0
                && $usercompletion['completionpercentage'] >= $interactivevideo->completionpercentage);
    }

    if ($analytics && $datafortemplate['showprogressbar']) {
        $datafortemplate['analyticsexpected'] = (int) $analytics->char1;
        $datafortemplate['hasanalytics'] = true;
        $datafortemplate['analytics'] = 0;
        $datafortemplate['analyticscompleted'] = false;
        if ($usercompletion) {
            $analyticsid = $analytics->id;
            $completiondetails = (array)json_decode($usercompletion['completiondetails'], true);
            $completiondetails = array_map(function ($item) {
                $item = json_decode($item, true);
                return (object)$item;
            }, $completiondetails);

            $analyticsitem = array_filter($completiondetails, function ($item) use ($analyticsid) {
                return $item->id == $analyticsid;
            });
            $analyticsitem = reset($analyticsitem);

            // Printed into a style attribute: a stored value that is not a number is not shown.
            if ($analyticsitem && is_numeric($analyticsitem->percentage ?? null)) {
                $datafortemplate['analytics'] = min(max((float) $analyticsitem->percentage, 0.0), 100.0);
            }

            if (
                $datafortemplate['analytics'] == 100 || ($datafortemplate['analyticsexpected'] > 0 &&
                    $datafortemplate['analytics'] >= $datafortemplate['analyticsexpected'])
            ) {
                $datafortemplate['analyticscompleted'] = true;
            }
        }
    }

    $datafortemplate['hastracks'] = $hastracks;
    $datafortemplate['hasalternative'] = $hasalternative;

    return $OUTPUT->render_from_template('mod_interactivevideo/activitycard', $datafortemplate);
}

/**
 * Load admin settings AMD on Moodle versions without hook support.
 *
 * Legacy callback for Moodle versions before core hooks (4.4). Not called when hooks are available.
 */
function interactivevideo_before_http_headers() {
    \mod_interactivevideo\hook_callbacks::init_plugin_admin_settings();
}

if ($CFG->branch <= 403) {
    /**
     * Adds JavaScript before the footer is rendered.
     *
     * This function is called to add JavaScript before the footer is rendered
     * when the page is a course view.
     */
    function interactivevideo_before_footer() {
        global $PAGE, $CFG;
        if (!interactivevideo_page_has_instances()) {
            return;
        }
        echo '<div id="iv-m-version" data-value="' . $CFG->branch . '"></div>';
        $PAGE->requires->js_call_amd('mod_interactivevideo/launch', 'init');
    }
}

/**
 * Creates or updates grade item for the given mod_interactivevideo instance.
 *
 * Needed by {@see grade_update_mod_grades()}.
 *
 * @param stdClass $moduleinstance Instance object with extra cmidnumber and modname property.
 * @param mixed $grades Null to update all grades, false to delete all grades, or array of user grades.
 * @return void.
 */
function interactivevideo_grade_item_update($moduleinstance, $grades = null) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    if (!isset($moduleinstance->courseid)) {
        $moduleinstance->courseid = $moduleinstance->course;
    }

    $item = [];
    $item['iteminfo'] = null;
    $item['itemname'] = clean_param($moduleinstance->name, PARAM_NOTAGS);
    if ($moduleinstance->grade > 0) {
        $item['gradetype'] = GRADE_TYPE_VALUE;
        $item['grademax']  = $moduleinstance->grade;
        $item['grademin']  = 0;
    } else {
        $item['gradetype'] = GRADE_TYPE_NONE;
    }

    if ($grades === 'reset') {
        $item['reset'] = true;
        $grades = null;
    }

    grade_update(
        '/mod/interactivevideo',
        $moduleinstance->course,
        'mod',
        'interactivevideo',
        $moduleinstance->id,
        0,
        $grades,
        $item
    );
}

/**
 * Delete grade item for given mod_interactivevideo instance.
 *
 * @param stdClass $moduleinstance Instance object.
 * @return grade_item.
 */
function interactivevideo_grade_item_delete($moduleinstance) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    if (!isset($moduleinstance->courseid)) {
        $moduleinstance->courseid = $moduleinstance->course;
    }

    return grade_update(
        '/mod/interactivevideo',
        $moduleinstance->courseid,
        'mod',
        'interactivevideo',
        $moduleinstance->id,
        0,
        null,
        ['deleted' => 1]
    );
}

/**
 * Update mod_interactivevideo grades in the gradebook.
 *
 * Needed by {@see grade_update_mod_grades()}. A whole activity goes in batches, because the details of every
 * learner's progress do not fit in memory on a large one.
 *
 * @param stdClass $moduleinstance Instance object with extra cmidnumber and modname property.
 * @param int $userid Update grade of specific user only, 0 means all participants.
 */
function interactivevideo_update_grades($moduleinstance, $userid = 0) {
    global $CFG, $DB;
    require_once($CFG->libdir . '/gradelib.php');
    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
    if ($moduleinstance->grade == 0) {
        $moduleinstance->{'grade[modgrade_type]'} = GRADE_TYPE_NONE;
        interactivevideo_grade_item_update($moduleinstance);
        return;
    }
    $learners = $userid ? [(int) $userid] : interactivevideo_util::read_from_primary(
        fn() => $DB->get_fieldset('interactivevideo_completion', 'userid', ['cmid' => $moduleinstance->id]),
        'interactivevideo_completion'
    );
    $written = false;
    foreach (array_chunk($learners, INTERACTIVEVIDEO_GRADE_BATCH) as $number => $batch) {
        if ($number > 0) {
            // Each batch writes the grade item too: a name or a maximum saved since the first one must not go back.
            $current = interactivevideo_util::read_from_primary(
                fn() => $DB->get_record('interactivevideo', ['id' => $moduleinstance->id], 'id, name, grade'),
                'interactivevideo'
            );
            if (!$current || $current->grade <= 0) {
                return;
            }
            $moduleinstance = clone($moduleinstance);
            $moduleinstance->name = $current->name;
            $moduleinstance->grade = $current->grade;
        }
        if ($grades = interactivevideo_get_user_grades($moduleinstance, $batch)) {
            interactivevideo_grade_item_update($moduleinstance, $grades);
            interactivevideo_settle_grades($moduleinstance, $grades, $batch);
            $written = true;
        }
    }
    if (!$written) {
        interactivevideo_grade_item_update($moduleinstance);
    }
}

/**
 * Write again the grades whose progress changed while a set of them was being written.
 *
 * A batch of grades is read at once and written one learner at a time, too long to hold every learner's
 * results lock. A save in between writes a newer grade, which the set can then replace. Read again after the write,
 * the progress tells which learners those are; a save that commits later still writes its own grade after this.
 *
 * @param stdClass $moduleinstance The module instance object.
 * @param array $written The grades just written, keyed by user id, as interactivevideo_get_user_grades() gave them.
 * @param int|array $userid The one learner or the learners asked for, 0 for all.
 * @return void
 */
function interactivevideo_settle_grades($moduleinstance, array $written, $userid = 0) {
    $stored = interactivevideo_get_user_grades($moduleinstance, $userid);
    $changed = array_filter(array_keys($written), function ($id) use ($written, $stored) {
        return !isset($stored[$id]) || $stored[$id]->rawgrade !== $written[$id]->rawgrade;
    });
    if (!$changed) {
        return;
    }
    $cm = get_coursemodule_from_instance('interactivevideo', $moduleinstance->id, 0, false, IGNORE_MISSING);
    if (!$cm) {
        return;
    }
    $inputs = interactivevideo_util::get_completion_inputs((int) $moduleinstance->id);
    foreach ($changed as $id) {
        \mod_interactivevideo\local\learner_results::derive($cm, (int) $id, $inputs);
    }
}

/**
 * Get user grades for the mod_interactivevideo module.
 *
 * @param stdClass $moduleinstance The module instance object.
 * @param int|array $userid The user ID, or several (optional).
 * @return array The user grades.
 */
function interactivevideo_get_user_grades($moduleinstance, $userid = 0) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

    // Derive grades from the module's own completion records. Reading them back out of
    // grade_grades, as this once did, meant a freshly created grade item had nothing to
    // report and a changed grade max reinterpreted old raw values against a new maximum.
    if (empty($moduleinstance->grade) || $moduleinstance->grade <= 0) {
        return [];
    }

    $cm = get_coursemodule_from_instance('interactivevideo', $moduleinstance->id, 0, false, IGNORE_MISSING);
    if (!$cm) {
        return [];
    }
    $contextid = context_module::instance($cm->id)->id;

    /* These reads decide what grade_update() writes, so they must not come from a replica: a copy
       predating the learner's last save would push a lower grade into the gradebook. */
    [$items, $records] = interactivevideo_util::read_from_primary(
        function () use ($moduleinstance, $contextid, $userid) {
            global $DB;

            // Only interactions the learner can reach count towards the maximum.
            $reachable = interactivevideo_util::get_reachable_gradable_items($moduleinstance->id, $contextid);
            $select = 'cmid = :cmid';
            $params = ['cmid' => $moduleinstance->id];
            if ($userid) {
                [$insql, $inparams] = $DB->get_in_or_equal($userid, SQL_PARAMS_NAMED);
                $select .= " AND userid $insql";
                $params += $inparams;
            }
            return [$reachable, $DB->get_recordset_select(
                'interactivevideo_completion',
                $select,
                $params,
                'id',
                'id, userid, xp, completeditems, completiondetails'
            )];
        },
        'interactivevideo_completion',
        'interactivevideo_items',
        'interactivevideo'
    );

    $worth = array_map(fn($item) => (float) $item->xp, $items);
    $totalmax = array_sum($worth);
    if ($totalmax <= 0) {
        $records->close();
        return [];
    }

    $grades = [];
    foreach ($records as $record) {
        $completeditems = json_decode($record->completeditems);
        if (!is_array($completeditems)) {
            $completeditems = [];
        }
        $details = json_decode($record->completiondetails);
        if (!is_array($details)) {
            $details = [];
        }
        // A row whose completiondetails does not hold strings would otherwise fatal the whole
        // gradebook update for the activity, since json_decode() raises a TypeError.
        $details = array_map(fn($entry) => is_string($entry) ? json_decode($entry) : null, $details);

        /* Never below the committed value: save_progress() floors the stored xp against details that
           carry none (reconciler-written and legacy rows), and a recompute from the details alone
           would silently lower those learners' grades on every core-triggered gradebook update. */
        $earned = \mod_interactivevideo\report_helper::gradable_xp((float) $record->xp, $details, $completeditems, $worth);
        $grade = \mod_interactivevideo\report_helper::calculate_grade(
            $earned,
            $totalmax,
            (float) $moduleinstance->grade
        );

        $grades[$record->userid] = (object) [
            'userid' => $record->userid,
            'rawgrade' => ($grade === null || $grade <= 0) ? null : $grade,
        ];
    }
    $records->close();

    return $grades;
}

/**
 * Reset all user grades for the mod_interactivevideo module.
 *
 * @param stdClass $data The module instance object.
 * @return array The status.
 */
function interactivevideo_reset_userdata($data) {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
    $status = [];
    $resetcompletion = isset($data->reset_completion) && $data->reset_completion;
    $courseid = $data->courseid;

    if ($resetcompletion) {
        // Reset completion and grade since they are related.
        $completions = $DB->get_recordset_select(
            'interactivevideo_completion',
            'cmid IN (SELECT id FROM {interactivevideo} WHERE course = :courseid)',
            ['courseid' => $courseid],
            '',
            'id, cmid, userid'
        );
        $cachekeys = [];
        foreach ($completions as $completion) {
            $cachekeys[] = [$completion->cmid, $completion->userid];
        }
        $completions->close();

        $DB->delete_records_select(
            'interactivevideo_completion',
            'cmid IN (SELECT id FROM {interactivevideo} WHERE course = :courseid)',
            ['courseid' => $courseid]
        );

        // After the delete, for the reason given in interactivevideo_delete_instance().
        foreach ($cachekeys as $cachekey) {
            interactivevideo_util::invalidate_userprogress_cache($cachekey[0], $cachekey[1]);
        }

        // Delete interactivevideo_log.
        $DB->delete_records_select(
            'interactivevideo_log',
            'cmid IN (SELECT id FROM {interactivevideo} WHERE course = :courseid)',
            ['courseid' => $courseid]
        );

        // What the server measured of each activity's video goes with the completion it feeds.
        \mod_interactivevideo\local\watch\recorder::delete_for_cms(
            \mod_interactivevideo\local\watch\recorder::course_cmids((int) $courseid)
        );

        // The reconciler's retry entries would repair progress the reset has just removed.
        \mod_interactivevideo\local\reconciler_state::forget_learners(
            $DB->get_fieldset('interactivevideo', 'id', ['course' => $courseid])
        );

        // Delete interactivevideo associated files in text1, text2, text3 and attachments areas.
        $fs = get_file_storage();
        // Get context ids for all interactivevideo instances in the course.
        $coursemoduleids = $DB->get_fieldset_select(
            'course_modules',
            'id',
            'module = :module AND course = :course',
            ['module' => $DB->get_field('modules', 'id', ['name' => 'interactivevideo']), 'course' => $courseid]
        );

        $contextids = [];
        if ($coursemoduleids) {
            [$insql, $params] = $DB->get_in_or_equal($coursemoduleids, SQL_PARAMS_NAMED);
            $contextids = $DB->get_fieldset_select(
                'context',
                'id',
                "instanceid {$insql} AND contextlevel = :contextlevel",
                $params + ['contextlevel' => CONTEXT_MODULE]
            );
        }

        foreach ($contextids as $contextid) {
            $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text1');
            $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text2');
            $fs->delete_area_files($contextid, 'mod_interactivevideo', 'text3');
            $fs->delete_area_files($contextid, 'mod_interactivevideo', 'attachments');
            if (class_exists(\local_ivpeerwork\service::class)) {
                \local_ivpeerwork\service::delete_public_copies($contextid, 'mod_interactivevideo');
            }
        }

        // Get all related modules and reset their grades, outcome ratings included.
        $interactivevideos = $DB->get_records('interactivevideo', ['course' => $courseid]);
        foreach ($interactivevideos as $interactivevideo) {
            interactivevideo_grade_item_update($interactivevideo, 'reset');
            \mod_interactivevideo\local\outcome_mapping::reset_ratings('interactivevideo', (int) $interactivevideo->id);
        }

        $status[] = [
            'component' => get_string('modulenameplural', 'interactivevideo'),
            'item' => get_string('resetcompletion', 'interactivevideo'),
            'error' => false,
        ];
    }

    if (!empty($data->reset_gradebook_grades)) {
        $interactivevideos = $DB->get_records('interactivevideo', ['course' => $courseid]);
        foreach ($interactivevideos as $interactivevideo) {
            interactivevideo_grade_item_update($interactivevideo, 'reset');
        }

        $status[] = [
            'component' => get_string('modulenameplural', 'interactivevideo'),
            'item' => get_string('resetgrades', 'interactivevideo'),
            'error' => false,
        ];
    }

    return $status;
}

/**
 * Get content of the interaction.
 *
 * Reached through core's get_fragment web service, which validates only the context the caller supplied
 * and passes the arguments through, so a caller can name an item of an activity other than that context.
 * The item is therefore re-read from its row and the access check made against the module it belongs to.
 *
 * @param array $arg Fragment arguments. Only id is read; the rest is rebuilt from the database.
 * @return string The rendered content.
 * @throws moodle_exception When no interaction id was supplied.
 * @throws dml_missing_record_exception When the interaction does not exist.
 * @throws require_login_exception When the caller may not enter the course or the activity; without
 *     mod/interactivevideo:view the activity is not user-visible, so the refusal usually arrives here.
 * @throws required_capability_exception When the caller may not view the interaction's activity.
 */
function interactivevideo_output_fragment_getcontent($arg) {
    global $CFG;

    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

    $id = isset($arg['id']) ? (int) $arg['id'] : 0;
    [$item, $cm, $modulecontext] = interactivevideo_util::resolve_interaction_for_render($id);
    // Preventredirect is on because this runs inside a web service, the form validate_context uses.
    require_login($cm->course, false, $cm, false, true);
    require_capability('mod/interactivevideo:view', $modulecontext);

    return interactivevideo_util::render_interaction($item, $modulecontext, !empty($arg['editmode']));
}

/**
 * The video upload panel, for a page that opens it in a dialogue (the flexbook editor's video upload).
 *
 * Reached through core's get_fragment web service, which has validated the context the caller supplied
 * and nothing else. The course is that context's own course, and the panel is offered only to whoever enters it
 * as staff and may add an interactive video there, which every upload service checks again on each call. No
 * argument is read.
 * When the context is a course module's (the flexbook editor's page), that module is the panel's origin, which
 * start_upload records for the notification's link to the editor.
 *
 * @param array $arg Fragment arguments; context is the validated context.
 * @return string The rendered panel.
 * @throws moodle_exception guestsarenotallowed for the guest user.
 * @throws coding_exception When the context is not in a course.
 * @throws require_login_exception When the caller does not enter the course as staff.
 * @throws required_capability_exception Without mod/interactivevideo:addinstance in the course.
 */
function interactivevideo_output_fragment_upload_panel($arg) {
    if (isguestuser()) {
        throw new moodle_exception('guestsarenotallowed', 'error');
    }
    $coursecontext = $arg['context']->get_course_context();
    \mod_interactivevideo\local\coursestaff::require_staff($coursecontext, 'mod/interactivevideo:addinstance');
    $cmid = $arg['context']->contextlevel == CONTEXT_MODULE ? (int) $arg['context']->instanceid : 0;
    return \mod_interactivevideo\local\video\upload_page::render((int) $coursecontext->instanceid, false, $cmid);
}

/**
 * Refuse a drag-and-drop list that names a draft video the resumable upload did not vouch for.
 *
 * Runs before interactivevideo_dndupload_handle() creates any activity of the list, on the predicate the
 * add path moves a draft on (any source but a URL); interactivevideo_add_instance() decides each one again.
 *
 * @param array $videoinfo The parsed rows, each with source and video (the draft item id) when it is a file.
 * @param int $courseid The course the list is dropped in.
 * @return void
 * @throws moodle_exception videonotuploaded, videonotacknowledged or videoblocked.
 */
function interactivevideo_dndupload_check_videos(array $videoinfo, int $courseid): void {
    global $USER;
    foreach ($videoinfo as $video) {
        if (($video->source ?? null) != 'url') {
            \mod_interactivevideo\local\video\save_guard::require_accepted(
                (int) $USER->id,
                $courseid,
                (int) ($video->video ?? 0),
                [],
                requirefile: true
            );
        }
    }
}

/**
 * Register the ability to handle drag and drop csv file which contains list of videos and details.
 * @return array containing details of the files / types the mod can handle
 */
function interactivevideo_dndupload_register() {
    return ['files' => [
        ['extension' => 'csv', 'message' => get_string('createinteractivevideofromlist', 'mod_interactivevideo')],
    ]];
}

/**
 * The columns a drag-and-dropped list of videos may set.
 *
 * The ones interactivevideo_dndupload_read_list() reads, and the display options, which it lets a row set over
 * the course defaults; the completion appearance and behaviour lists are arrays a CSV cell cannot hold. Any
 * other column would reach the activity record as written, the video, poster and end screen among them.
 *
 * @return array Column names.
 */
function interactivevideo_dndupload_csv_columns(): array {
    $displayoptions = array_diff(
        array_keys(interactivevideo_display_options(new stdClass())),
        ['beforecompletion', 'aftercompletion', 'beforecompletionbehavior', 'aftercompletionbehavior']
    );
    return array_values(array_unique(array_merge([
        'videourl',
        'type',
        'name',
        'intro',
        'starttime',
        'endtime',
        'completion',
        'completionpercentage',
        'extendedcompletion',
        'grade',
        'gradepass',
        'showdescription',
        'displayasstartscreen',
    ], $displayoptions)));
}

/**
 * Create the activities of a list of videos dropped on a course page: every one of them, or none.
 *
 * The caller (core's dndupload_ajax_processor, a course format) creates a course module first and hands it over for
 * the first video. Core undoes that only when this function returns nothing, and then through course_delete_module(),
 * which refuses a module without an instance; so a refusal is undone here, before the exception leaves. What leaves is
 * {@see interactivevideo_dndupload_reason()}: the refusal itself, or a general error for a fault.
 *
 * @param stdClass $uploadinfo Information about the uploaded file
 * @param string|null $videodata Optional video data in csv format
 * @param int|null $beforemod Optional course module id to insert before
 * @return int The instance id of the first activity created.
 * @throws required_capability_exception Without mod/interactivevideo:addinstance in the course.
 * @throws require_login_exception When the reader does not enter the course as staff.
 * @throws moodle_exception
 */
function interactivevideo_dndupload_handle($uploadinfo, ?string $videodata = null, ?int $beforemod = null) {
    global $DB;
    $transaction = null;
    try {
        $videoinfo = interactivevideo_dndupload_read_list($uploadinfo, $videodata);
        // Opened once the list is read, which asks the providers for titles and posters. A source another plugin provides is
        // still asked inside it, as each of its videos is stored.
        $transaction = $DB->start_delegated_transaction();
        $id = interactivevideo_dndupload_create_activities($uploadinfo, $videoinfo, $beforemod);
        $transaction->allow_commit();
        return $id;
    } catch (Throwable $e) {
        interactivevideo_dndupload_undo($uploadinfo, $transaction, $e);
        throw interactivevideo_dndupload_reason($e);
    }
}

/**
 * Leave the course as it was before the caller of interactivevideo_dndupload_handle() made its course module.
 *
 * The module is removed only while it is what that caller made: this plugin's, in this course, with no instance.
 *
 * @param stdClass $uploadinfo Information about the uploaded file
 * @param moodle_transaction|null $transaction The transaction of the activities, when it was opened.
 * @param Throwable $reason Why the list was refused. A failure of the undoing never replaces it.
 * @return void
 */
function interactivevideo_dndupload_undo($uploadinfo, ?moodle_transaction $transaction, Throwable $reason): void {
    global $DB;
    $courseid = (int) $uploadinfo->course->id;
    try {
        $revision = 0;
        if ($transaction && !$transaction->is_disposed()) {
            try {
                $revision = (int) $DB->get_field('course', 'cacherev', ['id' => $courseid]);
            } finally {
                try {
                    $transaction->rollback($reason);
                } catch (Throwable $rethrown) {
                    // The rollback ends by throwing the reason it was given.
                    if ($rethrown !== $reason) {
                        throw $rethrown;
                    }
                }
            }
        }

        // The course structure is cached by revision, and the rollback took the revision back below any copy cached while
        // the activities existed: it goes past them, or the course would go on showing those activities.
        $DB->set_field_select(
            'course',
            'cacherev',
            $revision + 1,
            'id = :id AND cacherev <= :revision',
            ['id' => $courseid, 'revision' => $revision]
        );

        $made = [
            'id' => (int) $uploadinfo->coursemodule,
            'course' => $courseid,
            'module' => $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST),
            'instance' => 0,
        ];
        if ($DB->record_exists('course_modules', $made)) {
            $DB->delete_records('course_modules', $made);
            context_helper::delete_instance(CONTEXT_MODULE, $made['id']);
        }
        rebuild_course_cache($courseid, true);
    } catch (Throwable $failure) {
        debugging('A refused list of videos was not undone: ' . $failure->getMessage(), DEBUG_DEVELOPER);
    }
}

/**
 * What the caller of interactivevideo_dndupload_handle() is told of a failure.
 *
 * The caller may print it whole: a dynamic form answers with the exception as JSON, every public property included. A
 * refusal written for a person is told by its class, never by its code: a plain moodle_exception, core's two refusals of
 * a person's access, or a class of a plugin's own (a video source's). Every other class is a fault of the code or of the
 * database, whose properties hold queries and values: it goes to the developers, and the caller gets a general error.
 *
 * @param Throwable $e What was thrown.
 * @return moodle_exception
 */
function interactivevideo_dndupload_reason(Throwable $e): moodle_exception {
    $plain = (new ReflectionClass(moodle_exception::class))->getName();
    if (get_class($e) === $plain || $e instanceof require_login_exception || $e instanceof required_capability_exception) {
        $e->debuginfo = null;
        return $e;
    }
    $component = (string) core_component::get_component_from_classname(get_class($e));
    if ($e instanceof moodle_exception && $component !== '' && !preg_match('/^core(_|$)/', $component)) {
        // The sentence alone: a plugin's class may carry public properties of its own.
        return new moodle_exception($e->errorcode, $e->module, $e->link, $e->a);
    }
    debugging(
        'A list of videos failed: ' . get_class($e) . ': ' . $e->getMessage() . ' ' . ($e->debuginfo ?? ''),
        DEBUG_DEVELOPER,
        $e->getTrace()
    );
    return new moodle_exception('errorcreatingactivity', 'moodle', '', 'interactivevideo');
}

/**
 * Read a list of videos, as staff of the course, without creating anything.
 *
 * @param stdClass $uploadinfo Information about the uploaded file
 * @param string|null $videodata Optional video data in csv format
 * @return array The videos, each a stdClass.
 * @throws required_capability_exception Without mod/interactivevideo:addinstance in the course.
 * @throws require_login_exception When the reader does not enter the course as staff.
 * @throws moodle_exception
 */
function interactivevideo_dndupload_read_list($uploadinfo, ?string $videodata = null): array {
    global $USER, $CFG;
    // As staff, before the list is read: the course's require_login() in core's drop script admits a teacher whose own
    // enrolment lapsed as a temporary guest wherever guest access needs no password.
    \mod_interactivevideo\local\coursestaff::require_staff(
        context_course::instance((int) $uploadinfo->course->id),
        'mod/interactivevideo:addinstance'
    );
    if (!$videodata) {
        // First get the file content.
        $usercontextid = context_user::instance($USER->id)->id;
        $fs = get_file_storage();
        $files = $fs->get_area_files($usercontextid, 'user', 'draft', $uploadinfo->draftitemid, 'filesize DESC');
        if (!$files) {
            throw new moodle_exception('nofile', 'error');
        }
        $file = reset($files);

        $content = $file->get_content();

        $csv = str_getcsv($content, "\n", '"', '\\');
        $headers = array_map('trim', str_getcsv(array_shift($csv), ',', '"', '\\'));

        // Verify the first row contains the correct headers.
        $requiredfields = [
            'videourl',
        ];
        foreach ($requiredfields as $field) {
            if (!in_array($field, $headers)) {
                throw new moodle_exception('invalidcolumn', 'mod_interactivevideo', null, ['field' => $field]);
            }
        }
    } else {
        $csv = str_getcsv($videodata, "\n", '"', '\\');
        $headers = array_map('trim', str_getcsv(array_shift($csv), ',', '"', '\\'));
    }

    // One provider request per row follows, so the size of the list is bounded before the first of them.
    if (count(array_filter($csv, fn($line) => trim((string) $line) !== '')) > INTERACTIVEVIDEO_DNDUPLOAD_MAX_ROWS) {
        throw new moodle_exception('dnduploadtoomanyrows', 'mod_interactivevideo', null, INTERACTIVEVIDEO_DNDUPLOAD_MAX_ROWS);
    }

    $videotypes = get_config('mod_interactivevideo', 'videosources');
    $videotypes = explode(',', $videotypes);
    $columns = interactivevideo_dndupload_csv_columns();
    $videoinfo = [];
    foreach ($csv as $row) {
        $row = array_map('trim', str_getcsv($row, ',', '"', '\\'));
        $video = new stdClass();
        foreach ($headers as $key => $header) {
            // The row becomes the activity record, so a column the list does not define is dropped.
            if (in_array($header, $columns, true)) {
                $video->{$header} = $row[$key] ?? '';
            }
        }

        if (!isset($video->starttime) || $video->starttime < 0 || $video->starttime == '') {
            $video->starttime = 0;
        }

        if (!isset($video->endtime) || $video->endtime < 0 || $video->endtime == '') {
            $video->endtime = 0;
        }

        // Only an absolute http(s) address goes on: every provider branch below fetches it or stores it.
        $video->videourl = \mod_interactivevideo\local\external_url::clean($video->videourl ?? '');
        if ($video->videourl === '') {
            continue;
        }

        $video->source = 'url';

        if (($video->type ?? '') === 'html5video' && !empty($video->endtime)) {
            // To be uploaded.
            // Regex to get the draft item id from URL: {randomhttpsaddress}/user/draft/{id}/{filename}.{ext}.
            $draftregex = '/\/user\/draft\/(\d+)\/(.*)\.(\w+)/i';
            if (preg_match($draftregex, $video->videourl, $matches)) {
                // If the video is uploaded.
                $video->video = $matches[1];
                $video->filename = $matches[2];
                $video->videourl = '';
                $video->source = 'file';
                $video->name = !empty($video->name) ? $video->name : $video->filename;
                $videoinfo[] = $video;
                continue;
            } else {
                $video->source = 'url';
                $video->name = !empty($video->name) ? $video->name : 'Untitled';
                $videoinfo[] = $video;
                continue;
            }
        }

        // Start processing the url to get the name, poster image and duration. Note that the duration is not always available.
        // In such cases, we will set it to 0. The end time will be updated later when the video is first viewed.
        // Check if it is a youtube url using regex.
        $ytregex = '/(?:https?:\/\/)?(?:www\.)?(?:youtube\.com|youtu\.be|youtube-nocookie\.com)\/';
        $ytregex .= '(?:embed\/|watch\?v=|v\/|.+\?v=)?([^&\/\?]+)(?:[&\/\?].*)?/i';
        if (preg_match($ytregex, $video->videourl, $matches) && in_array('yt', $videotypes)) {
            $videoid = explode(',', $matches[1])[0];
            $video->videourl = 'https://www.youtube.com/watch?v=' . $videoid;
            $video->type = 'yt';
            $video->posterimage = 'https://img.youtube.com/vi/' . $matches[1] . '/hqdefault.jpg';
            if (!isset($video->name) || empty($video->name)) {
                // Call oembed.
                $response = remote_fetcher::fetch_provider(
                    'https://www.youtube.com/oembed?url=' . urlencode('https://www.youtube.com/watch?v=' . $videoid)
                );
                $response = json_decode($response);
                $video->name = $response->title ?? 'Untitled';
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a vimeo url using regex.
        // E.g. https://vimeo.com/*.
        $vimeoregex = '/(?:https?:\/\/)?(?:www\.)?(?:vimeo\.com)\/([^\/]+)/i';
        if (preg_match($vimeoregex, $video->videourl, $matches) && in_array('vimeo', $videotypes)) {
            $video->type = 'vimeo';
            // Make request to oembed api to get the thumbnail.
            $response = remote_fetcher::fetch_provider('https://vimeo.com/api/oembed.json?url=' . urlencode($video->videourl));
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $response->duration) {
                $video->endtime = $response->duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a dailymotion video:
        // https://www.dailymotion.com/video/k3uOm6Zw7FskZ5C80Yu
        // https://dai.ly/k3uOm6Zw7FskZ5C80Yu.
        $dailymotionregex = '/(?:https?:\/\/)?(?:www\.)?(?:dailymotion\.com|dai\.ly)\/(?:embed\/video\/|video\/|)([a-zA-Z0-9]+)/i';
        if (preg_match($dailymotionregex, $video->videourl, $matches) && in_array('dailymotion', $videotypes)) {
            // The id is letters and digits only: anything after it (a path, query or fragment) is not part of the id.
            $videoid = $matches[1];
            $video->videourl = 'https://www.dailymotion.com/video/' . $videoid;
            $video->type = 'dailymotion';
            $response = remote_fetcher::fetch_provider(
                'https://api.dailymotion.com/video/' . rawurlencode($videoid) . '?fields=thumbnail_720_url,title,duration'
            );
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_720_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $response->duration) {
                $video->endtime = (int)$response->duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if the video is from wistia e.g. https://sokunthearithmakara.wistia.com/medias/kojs3bi9bf.
        $wistiaregex = '/(?:https?:\/\/)?(?:www\.)?(?:wistia\.com)\/medias\/([a-zA-Z0-9]+)/i';
        if (preg_match($wistiaregex, $video->videourl, $matches) && in_array('wistia', $videotypes)) {
            $video->type = 'wistia';
            $response = remote_fetcher::fetch_provider('https://fast.wistia.com/oembed?url=' . rawurlencode($video->videourl));
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $response->duration) {
                $video->endtime = (int)$response->duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if the video is from SproutVideo e.g. https://sproutvideo.com/videos/{id}.
        // or https://*.vids.io/videos/{id} where * is the subdomain.
        $sproutvideoregex = '/(?:https?:\/\/)?(?:[^.]+\.)*(?:sproutvideo\.com\/(?:videos|embed)|vids\.io\/videos)\/(.+)/';
        if (preg_match($sproutvideoregex, $video->videourl, $matches) && in_array('sproutvideo', $videotypes)) {
            $video->type = 'sproutvideo';
            $id = $matches[1];
            if (strpos($id, 'embed') === false) {
                $id = explode('/', $id)[0];
            }
            $response = remote_fetcher::fetch_provider(
                'https://sproutvideo.com/oembed.json?url=' . urlencode('https://sproutvideo.com/videos/' . $id)
            );
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $response->duration) {
                $video->endtime = (int)$response->duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Rumble e.g. https://rumble.com/vb1z1z-2021-2022-panini-chronicles-draft-picks-basketball-3-box-break-1-ebay.html.
        $rumbleregex = '/(?:https?:\/\/)?(?:www\.)?(?:rumble\.com)\/([a-zA-Z0-9]+)/i';
        if (preg_match($rumbleregex, $video->videourl, $matches) && in_array('rumble', $videotypes)) {
            $video->type = 'rumble';
            $id = explode('/', $matches[1])[0];
            $response = remote_fetcher::fetch_provider(
                'https://rumble.com/api/Media/oembed.json?url=' . urlencode($video->videourl)
            );
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $response->duration) {
                $video->endtime = (int)$response->duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if the video is from Kinescope e.g. https://kinescope.io/{id}.
        $kinescoperegex = '/(?:https?:\/\/)?(?:www\.)?(?:kinescope\.io)\/([a-zA-Z0-9]+)/i';
        if (preg_match($kinescoperegex, $video->videourl, $matches) && in_array('kinescope', $videotypes)) {
            $video->type = 'kinescope';
            $id = $matches[1];
            $response = remote_fetcher::fetch_provider('https://kinescope.io/embed/' . $id);
            $title = '';
            $posterimage = '';
            $duration = 0;
            $doc = new DOMDocument();
            if (trim((string) $response) !== '') {
                // An unreachable provider leaves the metadata at its defaults rather than
                // failing the import; loadHTML() rejects an empty string outright.
                @$doc->loadHTML($response);
            }
            $metatags = $doc->getElementsByTagName('meta');
            foreach ($metatags as $tag) {
                if ($tag->getAttribute('property') == 'og:title') {
                    $title = $tag->getAttribute('content');
                }
                if ($tag->getAttribute('property') == 'og:image') {
                    $posterimage = $tag->getAttribute('content');
                }
                if ($tag->getAttribute('property') == 'og:video:duration') {
                    $duration = $tag->getAttribute('content');
                }
            }
            $video->posterimage = $posterimage;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $duration) {
                $video->endtime = (int)$duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a panopto url.
        // Ex. https://upenn.hosted.panopto.com/Panopto/Pages/Viewer.aspx?id=f4f968b2-eb20-4972-9ec1-XXXXXXXX.
        // The id may follow other parameters, e.g. ?start=5&id=..., and ends at the next & or #.
        $panoptoregex = '/(?:https?:\/\/)?(?:www\.)?(?:[^\/]*panopto\.[^\/]+)\/Panopto\/[^?]+\?(?:[^#]*&)?id=([^&#]+)/i';
        if (preg_match($panoptoregex, $video->videourl, $matches) && in_array('panopto', $videotypes)) {
            $response = remote_fetcher::fetch_provider($video->videourl);
            $title = '';
            $posterimage = '';
            $duration = 0;
            $doc = new DOMDocument();
            if (trim((string) $response) !== '') {
                // An unreachable provider leaves the metadata at its defaults rather than
                // failing the import; loadHTML() rejects an empty string outright.
                @$doc->loadHTML($response);
            }
            $metatags = $doc->getElementsByTagName('meta');
            foreach ($metatags as $tag) {
                if ($tag->getAttribute('property') == 'og:title') {
                    $title = $tag->getAttribute('content');
                }
                if ($tag->getAttribute('property') == 'og:image') {
                    $posterimage = $tag->getAttribute('content');
                }
            }
            $video->type = 'panopto';
            $video->posterimage = $posterimage;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $duration) {
                $video->endtime = (int)$duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if the video is from RuTube e.g. https://rutube.ru/video/{id}.
        $rutuberegex = '/(?:https?:\/\/)?(?:www\.)?(?:rutube\.ru\/video\/(?:private\/)?)(.+)/';
        if (preg_match($rutuberegex, $video->videourl, $matches) && in_array('rutube', $videotypes)) {
            $video->type = 'rutube';
            // The pattern takes the rest of the address, query and fragment included; the id is its first segment.
            $id = rawurlencode((string) strtok($matches[1], '/?#&'));
            $response = remote_fetcher::fetch_provider('https://rutube.ru/api/play/options/' . $id);
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $response->duration) {
                $video->endtime = (int)$response->duration / 1000;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if the link is from PeerTube. e.g. https://{{any domain}}/w/{{id}}.
        // e.g. https://my-sunshine.video/w/vtrf5bo4Tx9dfmyyNETpfa.
        $peertuberegex = '~^https?://([a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/w/([A-Za-z0-9]+)(?:/)?(?:\?.*)?$~';
        if (preg_match($peertuberegex, $video->videourl, $matches) && in_array('peertube', $videotypes)) {
            $video->type = 'peertube';
            // PeerTube is federated, so the instance host cannot be allow listed; the curl
            // security helper is what stops this reaching an internal address.
            $response = remote_fetcher::fetch_federated('https://' . $matches[1] . '/api/v1/videos/' . $matches[2]);
            $response = json_decode($response);
            if (!$response || !isset($response->thumbnailPath)) {
                // Make sure the video exists or accessible.
                continue;
            }
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->name ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $response->duration) {
                $video->endtime = (int)$response->duration;
            }
            $video->posterimage = 'https://' . $matches[1] . $response->thumbnailPath;
            $videoinfo[] = $video;
            continue;
        }

        // Check if the link is Spotify.
        // e.g. https://open.spotify.com/track/3n3Ppam7vgaVa1iaRUc9Lp. OR https://open.spotify.com/episode/37i9dQZF1DXcBWIGoYBM5M.
        $spotifyregex = '/(?:https?:\/\/)?(?:open\.spotify\.com)\/(episode|track)\/([^\/\?]+)(?:\?.*)?/i';
        if (preg_match($spotifyregex, $video->videourl, $matches) && in_array('spotify', $videotypes)) {
            $video->type = 'spotify';
            $response = remote_fetcher::fetch_provider('https://open.spotify.com/oembed?url=' . urlencode($video->videourl));
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if the link is from SoundCloud.
        // e.g. https://soundcloud.com/user-555/song-name.
        $soundcloudregex = '/(?:https?:\/\/)?(?:www\.)?(?:soundcloud\.com)\/([^\/\?]+)/i';
        if (preg_match($soundcloudregex, $video->videourl, $matches) && in_array('soundcloud', $videotypes)) {
            $video->type = 'soundcloud';
            $response = remote_fetcher::fetch_provider(
                'https://soundcloud.com/oembed?url=' . rawurlencode($video->videourl) . '&format=json'
            );
            if (!$response) {
                continue;
            }
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a Dyntube url.
        $dyntuberegex = $dyntuberegex = '~^https?://(?:videos\.)?dyntube\.com/(?:videos|iframes)/([A-Za-z0-9]+)(?:/)?(?:\?.*)?$~';
        if (preg_match($dyntuberegex, $video->videourl, $matches) && in_array('dyntube', $videotypes)) {
            $video->type = 'dyntube';
            // Get info from OEmbed endpoint.
            $videoid = $matches[1];
            $response = remote_fetcher::fetch_provider(
                'https://videos.dyntube.com/oembed/oembed.json?url=' . urlencode('https://videos.dyntube.com/videos/' . $videoid)
            );
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $response->duration) {
                $video->endtime = (int)$response->duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a vdocipher url.
        // E.g. https://www.vdocipher.com/dashboard/video/embed/5a8c3b0c-e7e8-4e2d-a7b3-c0e5e6f7a8b9.
        $vdocipherregex = '/(?:https?:\/\/)?(?:www\.)?vdocipher\.com\/dashboard\/video\/(?:embed\/|)([a-zA-Z0-9_-]+)/i';
        if (preg_match($vdocipherregex, $video->videourl, $matches) && in_array('vdocipher', $videotypes)) {
            $video->type = 'vdocipher';
            $key = \mod_interactivevideo\local\vdocipher_credential::read();
            $videoid = explode('/', $matches[1])[0];
            require_once($CFG->libdir . '/filelib.php');
            // The VdoCipher host is fixed, so the security helper must stay enabled.
            $curl = new curl();
            $curl->setHeader('Accept: application/json');
            $curl->setHeader('Authorization: Apisecret ' . $key);
            $curl->setHeader('Content-Type: application/json');
            // Timeouts are explicit: a provider that accepts the connection and then stalls would
            // otherwise hold the PHP worker until the web server gives up.
            $response = $curl->get(
                "https://www.vdocipher.com/api/videos/$videoid",
                [],
                \mod_interactivevideo\local\outbound::options(['CURLOPT_TIMEOUT' => 15, 'CURLOPT_CONNECTTIMEOUT' => 10])
            );
            $response = json_decode($response, true);
            $video->posterimage = $response['posters'][0] ? $response['posters'][0]['url'] : $response['poster'];
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response['title'];
            }
            if ($video->endtime == 0 || $video->endtime > $response['length']) {
                $video->endtime = (int)$response['length'];
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a vidyard url.
        // E.g. https://share.vidyard.com/watch/q7u7z7Z-2021-2022-panini-chronicles-draft-picks-basketball-3-box-break-1-ebay.
        $vidyardregex = '/(?:https?:\/\/)?(?:share\.vidyard\.com)\/watch\/([a-zA-Z0-9]+)/i';
        if (preg_match($vidyardregex, $video->videourl, $matches) && in_array('vidyard', $videotypes)) {
            $video->type = 'vidyard';
            $response = remote_fetcher::fetch_provider($video->videourl);
            $title = '';
            $posterimage = '';
            $duration = 0;
            $doc = new DOMDocument();
            if (trim((string) $response) !== '') {
                // An unreachable provider leaves the metadata at its defaults rather than
                // failing the import; loadHTML() rejects an empty string outright.
                @$doc->loadHTML($response);
            }
            $metatags = $doc->getElementsByTagName('meta');
            foreach ($metatags as $tag) {
                if ($tag->getAttribute('property') == 'og:title') {
                    $title = $tag->getAttribute('content');
                }
                if ($tag->getAttribute('property') == 'og:image') {
                    $posterimage = $tag->getAttribute('content');
                }
                if ($tag->getAttribute('property') == 'video:duration') {
                    $duration = $tag->getAttribute('content');
                }
            }
            $video->posterimage = $posterimage;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $duration) {
                $video->endtime = (int)$duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a viostream url.
        // E.g. https://share.viostream.com/nhedxonrxsyfee .
        $viostreamregex = '/(?:https?:\/\/)?(?:share\.viostream\.com)\/([a-zA-Z0-9]+)/i';
        if (preg_match($viostreamregex, $video->videourl, $matches) && in_array('viostream', $videotypes)) {
            $video->type = 'viostream';
            $response = remote_fetcher::fetch_provider($video->videourl);
            $title = '';
            $posterimage = '';
            $duration = 0;
            $doc = new DOMDocument();
            if (trim((string) $response) !== '') {
                // An unreachable provider leaves the metadata at its defaults rather than
                // failing the import; loadHTML() rejects an empty string outright.
                @$doc->loadHTML($response);
            }
            $metatags = $doc->getElementsByTagName('meta');
            foreach ($metatags as $tag) {
                if ($tag->getAttribute('property') == 'og:title') {
                    $title = $tag->getAttribute('content');
                }
                if ($tag->getAttribute('property') == 'og:image') {
                    $posterimage = $tag->getAttribute('content');
                }
            }
            $video->posterimage = $posterimage;
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $title ?? 'Untitled';
            }
            if ($video->endtime == 0 || $video->endtime > $duration) {
                $video->endtime = (int)$duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a Spotlightr url.
        // E.g. https://account.cdn.spotlightr.com/watch/MTM1MjA5MA== .
        $spotlightrregex = '/(?:https?:\/\/)?(?:[a-z0-9-]+\.)?cdn\.spotlightr\.com\/watch\/([A-Za-z0-9=]+)/i';
        if (preg_match($spotlightrregex, $video->videourl, $matches) && in_array('spotlightr', $videotypes)) {
            $video->type = 'spotlightr';
            $oembedurl = 'https://api.spotlightr.com/getOEmbed?format=json&url=' . urlencode($video->videourl);
            $response = remote_fetcher::fetch_provider($oembedurl);
            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url ?? '';
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            $duration = isset($response->duration) ? (int)$response->duration : 0;
            if ($video->endtime == 0 || ($duration > 0 && $video->endtime > $duration)) {
                $video->endtime = $duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a bunnystream url.
        $bunnyregex = '/https?:\/\/(?:iframe|player)\.mediadelivery\.net\/(?:embed|watch|play)\/\d+\/([a-zA-Z0-9-]+)/i';
        if (preg_match($bunnyregex, $video->videourl, $matches) && in_array('bunnystream', $videotypes)) {
            $video->type = 'bunnystream';
            $oembedurl = 'https://video.bunnycdn.com/OEmbed?url=' . urlencode($video->videourl);
            $response = remote_fetcher::fetch_provider($oembedurl);

            $response = json_decode($response);
            $video->posterimage = $response->thumbnail_url ?? '';
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            // A duration the provider does not report is resolved by the player on the first view.
            $duration = isset($response->duration) ? (int) $response->duration : 0;
            if ($video->endtime == 0 || ($duration > 0 && $video->endtime > $duration)) {
                $video->endtime = $duration;
            }
            if ($video->starttime >= $video->endtime) {
                $video->starttime = 0;
            }
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a mux url.
        // E.g. https://player.mux.com/qxb01i6T202018GFS02vp9RIe01icTcDCjVzQpmaB00CUisJ4 .
        // Only the watch URL is handled here; a raw stream.mux.com/*.m3u8 is left to the
        // direct file check below so it keeps playing through html5video.
        $muxregex = '/(?:https?:\/\/)?player\.mux\.com\/([A-Za-z0-9]+)(?:[\/?#]|$)/i';
        if (preg_match($muxregex, $video->videourl, $matches) && in_array('mux', $videotypes)) {
            $video->type = 'mux';
            // Mux publishes no metadata endpoint, so the poster is derived from the playback id
            // and the duration is resolved client side once the player has its metadata.
            $video->posterimage = 'https://image.mux.com/' . $matches[1] . '/thumbnail.jpg';
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $matches[1];
            }
            $video->endtime = 0;
            $video->starttime = 0;
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a gumlet url.
        // E.g. https://play.gumlet.io/embed/6740b1e4b0e0f0a1b2c3d4e5 .
        $gumletregex = '/(?:https?:\/\/)?(?:play\.gumlet\.io\/embed|gumlet\.tv\/watch)\/([A-Za-z0-9]+)/i';
        if (preg_match($gumletregex, $video->videourl, $matches) && in_array('gumlet', $videotypes)) {
            $video->type = 'gumlet';
            $oembedurl = 'https://api.gumlet.com/v1/oembed?url='
                . urlencode('https://gumlet.tv/watch/' . $matches[1]);
            $response = json_decode(remote_fetcher::fetch_provider($oembedurl));
            $video->posterimage = $response->thumbnail_url ?? '';
            if (!isset($video->name) || empty($video->name)) {
                $video->name = $response->title ?? 'Untitled';
            }
            // The duration is not part of the oEmbed payload; the player resolves it.
            $video->endtime = 0;
            $video->starttime = 0;
            $videoinfo[] = $video;
            continue;
        }

        // Check if it is a direct video/audio file using mime type.
        // Read the extension off the path only: pathinfo() on the whole URL reports
        // "mp4?token=x" for a signed link, which matches nothing in the list below.
        $filepath = parse_url($video->videourl, PHP_URL_PATH) ?: '';
        $fileextension = pathinfo($filepath, PATHINFO_EXTENSION);
        if (empty($fileextension)) {
            continue;
        }
        $acceptedextensions = ['mp4', 'webm', 'ogg', 'mp3', 'wav', 'm4a', 'flac', 'aac', 'wma', 'aiff', 'alac', 'mpd', 'm3u8'];
        if (in_array($fileextension, $acceptedextensions) && in_array('videolink', $videotypes)) {
            $video->type = 'html5video';
            $video->posterimage = '';
            if (!isset($video->name) || empty($video->name)) {
                // Name from the path too, so a query string cannot leak into the activity title.
                $video->name = basename($filepath);
                // Take into account the name that was encoded in the url.
                $video->name = urldecode($video->name);
                // Remove the extension.
                $video->name = str_replace('.' . $fileextension, '', $video->name);
            }
            $videoinfo[] = $video;
            continue;
        }
    }

    // If there are no valid videos, throw an exception.
    if (empty($videoinfo)) {
        throw new moodle_exception('novalidvideoinfo', 'mod_interactivevideo');
    }
    foreach ($videoinfo as $video) {
        // A provider may answer without a title. The column's length: neither a provider's title nor a list has a limit.
        $video->name = core_text::substr(trim((string) ($video->name ?? '')) ?: 'Untitled', 0, 255);
    }
    // Every uploaded video is decided before the first activity of the list is created, so a refusal leaves none
    // of them behind.
    interactivevideo_dndupload_check_videos($videoinfo, (int) $uploadinfo->course->id);

    return $videoinfo;
}

/**
 * Create an activity for each video of a list, the first on the course module its caller made.
 *
 * Undoes nothing when it throws: {@see interactivevideo_dndupload_handle()} runs it in a transaction.
 *
 * @param stdClass $uploadinfo Information about the uploaded file
 * @param array $videoinfo The videos, as interactivevideo_dndupload_read_list() returns them.
 * @param int|null $beforemod Optional course module id to insert before
 * @return int The instance id of the first activity created.
 * @throws moodle_exception
 */
function interactivevideo_dndupload_create_activities($uploadinfo, array $videoinfo, ?int $beforemod = null) {
    global $DB, $CFG;
    require_once($CFG->dirroot . '/course/modlib.php');
    // Get section number from course_modules table.
    $sectionid = $DB->get_field('course_modules', 'section', ['id' => $uploadinfo->coursemodule]);
    // Put the defaults from site settings.
    $appearancesettings = get_config('mod_interactivevideo', 'defaultappearance');
    $appearancesettings = explode(',', $appearancesettings);
    $cardsize = get_config('mod_interactivevideo', 'cardsize');
    $behaviorsettings = get_config('mod_interactivevideo', 'defaultbehavior');
    $behaviorsettings = explode(',', $behaviorsettings);

    // The course's own defaults, cache-first with the database fallback inside the helper.
    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
    $defaultsettings = interactivevideo_util::get_course_settings($uploadinfo->course->id);

    $displayoptions = [];
    if (isset($defaultsettings->displayoptions) && get_config('mod_interactivevideo', 'enablecoursesettings')) {
        $displayoptions = json_decode($defaultsettings->displayoptions, true);
    }

    // What every further activity of the list starts from, read before anything is written.
    [, , , , $prepared] = prepare_new_moduleinfo_data($uploadinfo->course, 'interactivevideo', $sectionid);

    // Prepare moduleinstance data for each video.
    $count = 0;
    $created = [];

    foreach ($videoinfo as $video) {
        $data = (array)$video;
        $data['starttime'] = round($data['starttime'], 2, PHP_ROUND_HALF_DOWN);
        $data['endtime'] = round($data['endtime'], 2, PHP_ROUND_HALF_DOWN);

        $data['completion'] = $video->completion ?
            $video->completion : (isset($defaultsettings->completion) ? $defaultsettings->completion : 0);

        $data['course'] = $uploadinfo->course->id;
        $data['source'] = $video->source;
        $data['section'] = $sectionid;
        $data['introformat'] = FORMAT_HTML;
        $data['completionpercentage'] =
            is_numeric($video->completionpercentage) ?
            $video->completionpercentage : (isset($defaultsettings->completionpercentage)
                ? $defaultsettings->completionpercentage : 0);

        $data['completionpercentage'] = $data['completionpercentage'] > 100 ? 100 : $data['completionpercentage'];
        $extendedcompletion = isset($video->extendedcompletion) ? $video->extendedcompletion
            : (isset($defaultsettings->extendedcompletion) ? $defaultsettings->extendedcompletion : '');
        $data['extendedcompletion'] = $extendedcompletion;
        $data['grade'] = $video->grade && is_numeric($video->grade) && !empty($video->grade) ?
            $video->grade : (isset($displayoptions['grade']) ? $displayoptions['grade'] : 0);
        $data['grade[modgrade_point]'] = $video->grade && is_numeric($video->grade) && !empty($video->grade) ?
            $video->grade : (isset($displayoptions['grade']) ? $displayoptions['grade'] : 0);
        $data['gradepass'] = $video->gradepass && is_numeric($video->gradepass) && !empty($video->gradepass) ?
            $video->gradepass : (isset($displayoptions['gradepass']) ? $displayoptions['gradepass'] : 0);
        $data['showdescription'] = $video->showdescription ?
            $video->showdescription : (isset($displayoptions['showdescription']) ? $displayoptions['showdescription'] : 0);

        // For the first row, we're using the cm that was created by dndupload. The rest, we're creating new ones.
        if ($count == 0) {
            $cmid = $uploadinfo->coursemodule;
            $data['coursemodule'] = $cmid;
            // If the completion percentage is greater than 0, set the completion to 2 (tracking_automatic).
            if ($data['completionpercentage'] > 0 || !empty($extendedcompletion)) {
                $data['completion'] = 2;
            }
            $DB->update_record(
                'course_modules',
                [
                    'id' => $cmid,
                    'completion' => $data['completion'],
                    'showdescription' => $data['showdescription'],
                    'completionview' => isset($displayoptions['completionview']) ? $displayoptions['completionview'] : 0,
                    'completiongradeitemnumber' => !empty($displayoptions['completionusegrade']) ? 0 : null,
                ]
            );
        } else {
            $d = clone $prepared;

            // Here we want to add completion to $d so that it is added to the course_modules table.
            if ($data['completionpercentage'] > 0 || !empty($extendedcompletion)) {
                $data['completion'] = 2;
            }

            $d->completion = $data['completion'];
            $d->showdescription = $data['showdescription'];
            $d->completionview = isset($displayoptions['completionview']) ? $displayoptions['completionview'] : 0;
            $d->completiongradeitemnumber = !empty($displayoptions['completionusegrade']) ? 0 : null;
            // What core's add_course_module() does, but for clearing the course cache, which would keep the course's row locked
            // until the commit.
            $d->added = time();
            unset($d->id);
            $data['coursemodule'] = $cmid = $DB->insert_record('course_modules', $d);
        }

        $count++;

        if (isset($defaultsettings->displayoptions)) {
            // Apply the course settings.
            $displayoptions = json_decode($defaultsettings->displayoptions, true);
            $keys = array_keys((array)$displayoptions);

            foreach ($keys as $key) {
                if (empty($video->$key)) {
                    $data[$key] = $displayoptions[$key];
                }
            }
            $data['displayasstartscreen'] = $video->displayasstartscreen ?
                $video->displayasstartscreen : $defaultsettings->displayasstartscreen;
            $endscreenarray = [
                'format' => FORMAT_HTML,
            ];
            $draftitemid = (int) file_get_submitted_draft_itemid('endscreentext');
            $coursecontext = context_course::instance($uploadinfo->course->id);
            $endscreenarray['text'] = file_prepare_draft_area(
                $draftitemid,
                $coursecontext->id,
                'mod_interactivevideo',
                'endscreentext',
                0,
                ['subdirs' => 0],
                $defaultsettings->endscreentext
            );
            $data['endscreentext'] = [
                'text' => $endscreenarray['text'],
                'format' => $endscreenarray['format'],
                'itemid' => $draftitemid,
            ];
            if ($data['usecustomposterimage'] == 1) {
                $draftitemid = file_get_submitted_draft_itemid('posterimagefile');
                file_prepare_draft_area(
                    $draftitemid,
                    $coursecontext->id,
                    'mod_interactivevideo',
                    'posterimage',
                    0,
                    ['subdirs' => 0]
                );
                $data['posterimagefile'] = $draftitemid;
            }
        } else {
            // Apply site settings.
            // Default appearance settings.
            foreach ($appearancesettings as $key) {
                if ($data[$key] == '' || !is_numeric($data[$key])) {
                    $data[$key] = 1;
                }
            }

            // Default card size.
            $data['cardsize'] = $video->cardsize != '' ? $video->cardsize : $cardsize;

            // Default behavior settings.
            foreach ($behaviorsettings as $key) {
                if ($data[$key] == '' || !is_numeric($data[$key])) {
                    $data[$key] = 1;
                }
            }
        }

        $data = (object)$data;

        $instanceid = interactivevideo_add_instance($data, null, true);
        if (!$instanceid) {
            throw new moodle_exception('errorcreatingactivity', 'moodle', '', 'interactivevideo');
        }

        $DB->set_field('course_modules', 'instance', $instanceid, ['id' => $cmid]);
        $created[] = (object) [
            'id' => $cmid,
            'course' => $data->course,
            'modname' => 'interactivevideo',
            'instance' => $instanceid,
            'name' => $data->name,
        ];
    }

    // What other people read or write too (the section's sequence, the course's revision) is touched only now, so that it is
    // held for these few queries and not while the activities are made.
    $visible = $DB->get_field(
        'course_sections',
        'visible',
        ['course' => $uploadinfo->course->id, 'section' => $sectionid],
        MUST_EXIST
    );
    foreach ($created as $cm) {
        // The course cache is cleared by the next call, which places the activity.
        set_coursemodule_visible($cm->id, $visible, 1, false);
        if (!$visible) {
            $DB->set_field('course_modules', 'visibleold', 1, ['id' => $cm->id]);
        }
        course_add_cm_to_section($uploadinfo->course, $cm->id, $sectionid, $beforemod);
    }
    // As core's add_moduleinfo() announces it, without reading the course structure: read before the commit, it would be
    // cached for every node with activities that do not exist yet.
    foreach ($created as $cm) {
        \core\event\course_module_created::create_from_cm($cm)->trigger();
    }

    return $created[0]->instance;
}

/**
 * Default appearance settings
 *
 * @return array
 */
function interactivevideo_default_appearance() {
    return [
        'useoriginalvideocontrols' => 0,
        'hidemainvideocontrols' => 0,
        'interactionbar' => 1,
        'progressbar' => 1,
        'chaptertoggle' => 1,
        'chaptertitle' => 1,
        'timestamp' => 1,
        'rewind' => 0,
        'forward' => 0,
        'captions' => 1,
        'playbackrate' => 1,
        'quality' => 1,
        'mute' => 1,
        'share' => 1,
        'expand' => 1,
        'fullscreen' => 1,
    ];
}

/**
 * Remove Scale from the modgrade group; these modules only support None and Point.
 *
 * @param MoodleQuickForm $mform
 * @return void
 */
function interactivevideo_remove_scale_grade_option(MoodleQuickForm $mform): void {
    global $CFG;
    require_once($CFG->dirroot . '/lib/form/modgrade.php');

    $gradefieldname = \core_grades\component_gradeitems::get_field_name_for_itemnumber('mod_interactivevideo', 0, 'grade');
    if (!$mform->elementExists($gradefieldname)) {
        return;
    }
    $group = $mform->getElement($gradefieldname);
    if (!$group instanceof MoodleQuickForm_modgrade) {
        return;
    }

    $elements = $group->getElements();
    $scaleindex = null;
    foreach ($elements as $i => $element) {
        $name = $element->getName();
        if ($name === 'modgrade_scale') {
            $scaleindex = $i;
        } else if ($name === 'modgrade_type' && method_exists($element, 'removeOption')) {
            $element->removeOption('scale');
        }
    }
    if ($scaleindex !== null) {
        $drop = [$scaleindex];
        if (isset($elements[$scaleindex - 1]) && $elements[$scaleindex - 1]->getName() === 'scalelabel') {
            $drop[] = $scaleindex - 1;
        }
        if (isset($elements[$scaleindex + 1]) && $elements[$scaleindex + 1]->getName() === 'scalespacer') {
            $drop[] = $scaleindex + 1;
        }
        foreach ($drop as $i) {
            unset($elements[$i]);
        }
        $group->setElements(array_values($elements));
    }
}

/**
 * Form elements for appearance and behavior settings.
 *
 * @param mixed $mform
 * @param mixed $current
 * @param mixed $sections
 * @return void
 */
function interactivevideo_appearanceandbehavior_form($mform, $current, $sections = ['appearance', 'behavior']) {
    global $CFG;
    if (in_array('appearance', $sections)) {
        $mform->addElement(
            'html',
            '<div class="iv-form-group row fitem"><div class="col-md-12 col-form-label d-flex pb-0  iv-pr-md-0">
        <h5 class="w-100 border-bottom">' . get_string('appearancesettings', 'mod_interactivevideo')
                . '</h5></div></div>',
        );

        // Set theme.
        if (get_config('mod_interactivevideo', 'allowcustomtheme')) {
            $themeobjects = get_list_of_themes();
            $themes = [];
            $themes[''] = get_string('forceno');
            foreach ($themeobjects as $key => $theme) {
                if (empty($theme->hidefromselector)) {
                    $themes[$key] = get_string('pluginname', 'theme_' . $theme->name);
                }
            }
            $mform->addElement('select', 'theme', get_string('forcetheme'), $themes);
        } else {
            $mform->addElement('hidden', 'theme', '');
        }
        $mform->setType('theme', PARAM_TEXT);

        $mform->addElement(
            'advcheckbox',
            'courseindex',
            get_string('courseindex', 'mod_interactivevideo'),
            get_string('showindexindf', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        // Use custom poster image.
        $mform->addElement(
            'advcheckbox',
            'usecustomposterimage',
            get_string('posterimage', 'mod_interactivevideo'),
            get_string('usecustomposterimage', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        $mform->addElement(
            'filemanager',
            'posterimagefile',
            '',
            null,
            [
                'subdirs' => 0,
                'maxbytes' => 500 * 1024,
                'accepted_types' => ['web_image'],
            ]
        );
        $mform->hideIf('posterimagefile', 'usecustomposterimage', 'eq', 0);

        $htmlgroup = [];
        $htmlgroup[] = $mform->createElement('html', '<hr class="w-100 m-0 border-bottom">');
        $mform->addGroup(
            $htmlgroup,
            'posterimagehr',
            '',
            '',
            false
        );
        $mform->hideIf('posterimagehr', 'usecustomposterimage', 'eq', 0);

        $group = [];
        $group[] = $mform->createElement(
            'advcheckbox',
            'launchinpopup',
            '',
            get_string('launchinpopup', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        $group[] = $mform->createElement(
            'advcheckbox',
            'displayinline',
            '',
            get_string('displayinline', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        $mform->addGroup($group, 'activitycardgroup', get_string('activitycard', 'mod_interactivevideo'), '', false);

        // Card sizes.
        if ($CFG->branch >= 403) {
            $mform->addElement(
                'static',
                'cardsizeheader',
                '',
                '<b>' . get_string('cardsize', 'mod_interactivevideo') . '</b>'
            );
            $mform->hideIf('cardsizeheader', 'displayinline', 'eq', 0);
        }

        $mform->addElement(
            'select',
            'cardsize',
            $CFG->branch >= 403 ? '' : get_string('cardsize', 'mod_interactivevideo'),
            [
                'large' => '100%',
                'largemedium' => '75%',
                'mediumlarge' => '67%',
                'medium' => '50%',
                'small' => '33%',
                'tiny' => '25%',
            ]
        );

        $mform->hideIf('cardsize', 'displayinline', 'eq', 0);

        $checkboxes = [
            ['aligncenter', get_string('centeroncoursepage', 'mod_interactivevideo')],
            ['posterimagesize', get_string('fullavailablewidth', 'mod_interactivevideo')],
            ['cardonly', get_string('usecardonlydesign', 'mod_interactivevideo')],
            ['columnlayout', get_string('usecolumnlayout', 'mod_interactivevideo')],
            ['showprogressbar', get_string('showprogressbar', 'mod_interactivevideo')],
            ['showcompletionrequirements', get_string('showcompletionrequirements', 'mod_interactivevideo')],
            ['showposterimage', get_string('showposterimage', 'mod_interactivevideo')],
            ['squareposterimage', get_string('squareposterimage', 'mod_interactivevideo')],
            ['showname', get_string('showname', 'mod_interactivevideo')],
            ['showposterimageright', get_string('showposterimageright', 'mod_interactivevideo')],
            ['usecustomdescription', get_string('usecustomdescription', 'mod_interactivevideo')],
        ];
        if (\mod_interactivevideo\local\videosource\dispatch::has_previews()) {
            // Painted only for a video whose source has animated previews, so offered only while one has.
            array_splice(
                $checkboxes,
                8,
                0,
                [['animatedposter', get_string('animatedposter', 'mod_interactivevideo')]]
            );
        }

        $group = [];
        foreach ($checkboxes as $checkbox) {
            $group[] = $mform->createElement(
                'advcheckbox',
                $checkbox[0],
                '',
                $checkbox[1],
                ['group' => 1],
                [0, 1]
            );
            $mform->hideIf($checkbox[0], 'displayinline', 'eq', 0);
        }
        $mform->hideIf('columnlayout', 'cardonly', 'eq', 1);
        $mform->hideIf('showposterimage', 'cardonly', 'eq', 1);
        $mform->hideIf('showposterimageright', 'cardonly', 'eq', 1);
        $mform->hideIf('usecustomdescription', 'cardonly', 'eq', 1);

        $mform->addGroup($group, 'cardoptiongroup', '', '', false);

        if ($CFG->branch >= 403) {
            $mform->addElement(
                'static',
                'customdescriptionheader',
                '',
                '<b>' . get_string('customdescription', 'mod_interactivevideo') . '</b>'
            );
            $mform->hideIf('customdescriptionheader', 'usecustomdescription', 'eq', 0);
            $mform->hideIf('customdescriptionheader', 'displayinline', 'eq', 0);
            $mform->hideIf('customdescriptionheader', 'cardonly', 'eq', 1);
        }

        $mform->addElement(
            'textarea',
            'customdescription',
            $CFG->branch >= 403 ? '' : get_string('customdescription', 'mod_interactivevideo'),
            ['rows' => 5, 'cols' => 100]
        );
        $mform->hideIf('customdescription', 'usecustomdescription', 'eq', 0);
        $mform->hideIf('customdescription', 'displayinline', 'eq', 0);
        $mform->hideIf('customdescription', 'cardonly', 'eq', 1);
        $mform->setType('customdescription', PARAM_RAW);

        $htmlgroup = [];
        $htmlgroup[] = $mform->createElement('html', '<hr class="w-100 m-0 border-bottom">');
        $mform->addGroup(
            $htmlgroup,
            'displayinlinehr',
            '',
            '',
            false
        );
        $mform->hideIf('displayinlinehr', 'displayinline', 'eq', 0);

        // Use distraction-free mode.
        $group = [];
        $group[] = $mform->createElement(
            'advcheckbox',
            'distractionfreemode',
            '',
            get_string('distractionfreemode', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        // Start screen only: the video opens in a full-viewport popup on play.
        $group[] = $mform->createElement(
            'advcheckbox',
            'startscreenonly',
            '',
            get_string('startscreenonly', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );
        $mform->hideIf('startscreenonly', 'distractionfreemode', 'eq', 1);

        // Dark mode.
        $group[] = $mform->createElement(
            'advcheckbox',
            'darkmode',
            '',
            get_string('darkmode', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );
        $mform->hideIf('darkmode', 'distractionfreemode', 'eq', 0);

        // Fix aspect ratio.
        $group[] = $mform->createElement(
            'advcheckbox',
            'usefixedratio',
            '',
            get_string('usefixedratio', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );
        $mform->hideIf('userfixedratio', 'distractionfreemode', 'eq', 0);

        // Autohide controls.
        $group[] = $mform->createElement(
            'advcheckbox',
            'autohidecontrols',
            '',
            get_string('autohidecontrols', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        $group[] = $mform->createElement(
            'advcheckbox',
            'alignindicator',
            '',
            get_string('alignindicatorcenter', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        $mform->addGroup($group, 'beforecompletionbehavior', get_string('player', 'mod_interactivevideo'), '', false);

        // 1.4.5 options.
        // Controls before completion.
        $controls = [
            'useoriginalvideocontrols',
            'hidemainvideocontrols',
            'interactionbar',
            'progressbar',
            'chaptertoggle',
            'chaptertitle',
            'rewind',
            'forward',
            'timestamp',
            'captions',
            'playbackrate',
            'quality',
            'mute',
            'share',
            'expand',
            'fullscreen',
        ];

        $mform->addElement(
            'static',
            'beforecompletionheader',
            '',
            '<b class="w-100 d-block">' . get_string('controlsbeforecompletion', 'mod_interactivevideo') . '</b>'
        );
        $group = [];
        foreach ($controls as $control) {
            $group[] = $mform->createElement(
                'advcheckbox',
                $control,
                '',
                get_string($control, 'mod_interactivevideo'),
                ['group' => 1],
                [0, 1]
            );
        }

        $mform->addGroup(
            $group,
            'beforecompletion',
            '',
            '',
            true
        );

        // Controls after completion.
        $mform->addElement(
            'static',
            'aftercompletionheader',
            '',
            '<b class="w-100 d-block">' . get_string('controlsaftercompletion', 'mod_interactivevideo') . '</b>'
        );
        $group = [];
        foreach ($controls as $control) {
            $group[] = $mform->createElement(
                'advcheckbox',
                $control,
                '',
                get_string($control, 'mod_interactivevideo'),
                ['group' => 1],
                [0, 1]
            );
        }

        $mform->addGroup(
            $group,
            'aftercompletion',
            '',
            '',
            true
        );

        $defaultappearance = interactivevideo_default_appearance();
        $mform->setDefaults([
            'beforecompletion' => $defaultappearance,
            'aftercompletion' => $defaultappearance,
        ]);
    }
    if (in_array('behavior', $sections)) {
        $mform->addElement(
            'html',
            '<div class="iv-form-group row fitem"><div class="col-md-12 col-form-label d-flex pb-0  iv-pr-md-0">
        <h5 class="w-100 border-bottom">' . get_string('behaviorsettings', 'mod_interactivevideo')
                . '</h5></div></div>',
        );

        // Auto play.
        $group = [];
        $group[] = $mform->createElement(
            'advcheckbox',
            'autoplay',
            '',
            get_string('autoplay', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        // Pause video if window is not active.
        $group[] = $mform->createElement(
            'advcheckbox',
            'pauseonblur',
            '',
            get_string('pauseonblur', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        // Allow deleting own progress until.
        $group[] = $mform->createElement(
            'advcheckbox',
            'allowdeleteprogress',
            '',
            get_string('allowdeleteprogress', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );
        $mform->setDefault('allowdeleteprogress', 0);

        // Disable right-click and detect DevTools.
        $group[] = $mform->createElement(
            'advcheckbox',
            'preventdevtools',
            '',
            get_string('preventdevtools', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );
        $mform->setDefault('preventdevtools', 0);

        $mform->addGroup($group, 'behaviorgroup', '', '', false);

        // The reset also erases results that server-graded interactions recorded, so the teacher is told.
        $mform->addElement(
            'static',
            'allowdeleteprogresswarning',
            '',
            '<div class="alert alert-warning small mb-0">' . get_string('allowdeleteprogresswarning', 'mod_interactivevideo')
                . '</div>'
        );

        // 1.4.5 options.
        // Behavior before completion.
        $controls = [
            'preventskipping',
            'preventseeking',
            'disableinteractionclick',
            'disableinteractionclickuntilcompleted',
        ];
        $group = [];
        $group[] = $mform->createElement(
            'static',
            'beforecompletionheader',
            '',
            '<b class="w-100 d-block">' . get_string('behaviorbeforecompletion', 'mod_interactivevideo') . '</b>'
        );
        foreach ($controls as $control) {
            $group[] = $mform->createElement(
                'advcheckbox',
                $control,
                '',
                get_string($control, 'mod_interactivevideo'),
                ['group' => 1],
                [0, 1]
            );
        }

        $mform->addGroup(
            $group,
            'beforecompletionbehavior',
            '',
            '',
            true
        );

        // Behavior after completion.
        $group = [];
        $group[] = $mform->createElement(
            'static',
            'aftercompletionheader',
            '',
            '<b class="w-100 d-block">' . get_string('behavioraftercompletion', 'mod_interactivevideo') . '</b>'
        );
        foreach ($controls as $control) {
            $group[] = $mform->createElement(
                'advcheckbox',
                $control,
                '',
                get_string($control, 'mod_interactivevideo'),
                ['group' => 1],
                [0, 1]
            );
        }

        $mform->addGroup(
            $group,
            'aftercompletionbehavior',
            '',
            '',
            true
        );

        $mform->hideIf(
            'beforecompletionbehavior[disableinteractionclickuntilcompleted]',
            'beforecompletionbehavior[disableinteractionclick]',
            'eq',
            1
        );
        $mform->hideIf(
            'aftercompletionbehavior[disableinteractionclickuntilcompleted]',
            'aftercompletionbehavior[disableinteractionclick]',
            'eq',
            1
        );
    }

    if ($current && !$current->instance) {
        // Check if we have course defaults, through the database on a cold cache: the mod form reads the same
        // record to apply them, and a cache miss here would put the site defaults in their place.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $coursedefaults = \interactivevideo_util::get_course_settings((int) $current->course);
        if (!empty((array) $coursedefaults) && get_config('mod_interactivevideo', 'enablecoursesettings')) {
            // We're going to set the defaults later on the mod form with other defaults.
            return;
        }
    }

    $defaults = get_config('mod_interactivevideo', 'defaultappearance') . ','
        . get_config('mod_interactivevideo', 'defaultbehavior');
    $defaults = explode(',', $defaults);
    $defaultarray = [];
    foreach ($defaults as $default) {
        if (empty($default)) {
            continue;
        }
        $defaultarray[$default] = 1;
    }

    $defaultarray['cardsize'] = get_config('mod_interactivevideo', 'cardsize');
    $defaultarray['source'] = get_config('mod_interactivevideo', 'defaultvideosource');
    $defaultarray['theme'] = get_config('mod_interactivevideo', 'defaulttheme');

    // Backward compatibility.
    $defaultarray['beforecompletion'] = [
        'chaptertoggle' => isset($defaultarray['disablechapternavigation']) ?
            ($defaultarray['disablechapternavigation'] ? 0 : 1) : 1,
        'useoriginalvideocontrols' => isset($defaultarray['useoriginalvideocontrols']) ?
            $defaultarray['useoriginalvideocontrols'] : null,
        'hidemainvideocontrols' => isset($defaultarray['hidemainvideocontrols']) ?
            $defaultarray['hidemainvideocontrols'] : null,
        'interactionbar' => isset($defaultarray['hideinteractions']) ?
            ($defaultarray['hideinteractions'] ? 0 : 1) : null,
    ];
    $defaultarray['aftercompletion'] = $defaultarray['beforecompletion'];

    $defaultarray['beforecompletionbehavior'] = [
        'preventseeking' => isset($defaultarray['preventseeking']) ? $defaultarray['preventseeking'] : null,
        'preventskipping' => isset($defaultarray['preventskipping']) ? $defaultarray['preventskipping'] : null,
        'disableinteractionclick' => isset($defaultarray['disableinteractionclick']) ?
            $defaultarray['disableinteractionclick'] : null,
        'disableinteractionclickuntilcompleted' => isset($defaultarray['disableinteractionclickuntilcompleted']) ?
            $defaultarray['disableinteractionclickuntilcompleted'] : null,
    ];
    $defaultarray['aftercompletionbehavior'] = $defaultarray['beforecompletionbehavior'];

    $mform->setDefaults($defaultarray);
}

/**
 * This function receives a calendar event and returns the action associated with it, or null if there is none.
 *
 * This is used by block_myoverview in order to display the event appropriately. If null is returned then the event
 * is not displayed on the block.
 *
 * @param calendar_event $event
 * @param \core_calendar\action_factory $factory
 * @param int $userid User id to use for all capability checks, etc. Set to 0 for current user (default).
 * @return \core_calendar\local\event\entities\action_interface|null
 */
function mod_interactivevideo_core_calendar_provide_event_action(
    calendar_event $event,
    \core_calendar\action_factory $factory,
    int $userid = 0
) {
    global $USER;

    if (!$userid) {
        $userid = $USER->id;
    }

    $cm = get_fast_modinfo($event->courseid, $userid)->instances['interactivevideo'][$event->instance];

    if (!$cm->uservisible) {
        // The module is not visible to the user for any reason.
        return null;
    }

    $completion = new \completion_info($cm->get_course());

    $completiondata = $completion->get_data($cm, false, $userid);

    if ($completiondata->completionstate != COMPLETION_INCOMPLETE) {
        return null;
    }

    return $factory->create_instance(
        get_string('watch', 'interactivevideo'),
        new \moodle_url('/mod/interactivevideo/view.php', ['id' => $cm->id]),
        1,
        true
    );
}

/**
 * This function is called when a module instance is updated.
 *
 * @param stdClass $moduleinstance The module instance object.
 * @return bool
 */
function interactivevideo_update_event($moduleinstance) {
    global $DB, $CFG;
    require_once($CFG->dirroot . '/calendar/lib.php');

    // Start with creating the event.
    $event = new stdClass();
    $event->modulename  = 'interactivevideo';
    $event->courseid = $moduleinstance->course;
    $event->groupid = 0;
    $event->userid  = 0;
    $event->instance  = $moduleinstance->id;
    $event->type = CALENDAR_EVENT_TYPE_ACTION;

    // Convert the links to pluginfile. It is a bit hacky but at this stage the files
    // might not have been saved in the module area yet.
    $intro = $moduleinstance->intro;
    if ($draftid = file_get_submitted_draft_itemid('introeditor')) {
        $intro = file_rewrite_urls_to_pluginfile($intro, $draftid);
    }

    // We need to remove the links to files as the calendar is not ready
    // to support module events with file areas.
    $intro = strip_pluginfile_content($intro);
    if ($moduleinstance->showdescription == 1) {
        $event->description = [
            'text' => $intro,
            'format' => $moduleinstance->introformat,
        ];
    } else {
        $event->description = [
            'text' => '',
            'format' => $moduleinstance->introformat,
        ];
    }

    $eventtype = INTERACTIVEVIDEO_EVENT_TYPE_DUE;
    if ($moduleinstance->completionexpected) {
        $event->name = get_string('calendardue', 'assign', $moduleinstance->name);
        $event->eventtype = $eventtype;
        $event->timestart = $moduleinstance->completionexpected;
        $event->timesort = $moduleinstance->completionexpected;
        $select = "modulename = :modulename
                       AND instance = :instance
                       AND eventtype = :eventtype
                       AND groupid = 0
                       AND courseid <> 0";
        $params = ['modulename' => 'interactivevideo', 'instance' => $moduleinstance->id, 'eventtype' => $eventtype];
        $event->id = $DB->get_field_select('event', 'id', $select, $params);

        // Now process the event.
        if ($event->id) {
            $calendarevent = calendar_event::load($event->id);
            $calendarevent->update($event, false);
        } else {
            calendar_event::create($event, false);
        }
    } else {
        $DB->delete_records('event', [
            'modulename' => 'interactivevideo',
            'instance' => $moduleinstance->id,
            'eventtype' => $eventtype,
        ]);
    }

    return true;
}

/**
 * Add 'Course ratings' to the course administration menu
 *
 * @param navigation_node $navigation The navigation node to extend
 * @param stdClass $course The course to object for the report
 * @param context $context The context of the course
 */
function interactivevideo_extend_navigation_course(\navigation_node $navigation, \stdClass $course, \context $context) {
    // Get enrolment instance.
    if (!\mod_interactivevideo\local\coursestaff::is_staff($context, 'mod/interactivevideo:manage')) {
        return;
    }
    $url = new moodle_url('/mod/interactivevideo/manage.php', ['courseid' => $course->id]);
    $navigation->add(
        get_string('managevideos', 'mod_interactivevideo'),
        $url,
        navigation_node::TYPE_SETTING,
        null,
        null,
        new pix_icon('i/report', '')
    );
}

/**
 * Utility function to get the type of the video from the url.
 *
 * @param string $url The url of the video.
 * @return string The type of the video.
 */
function interactivevideo_get_type_from_url($url) {
    $provided = \mod_interactivevideo\local\videosource\registry::type_for_url((string) $url, \context_system::instance());
    if ($provided !== null) {
        return $provided;
    }

    $patterns = [
        'yt' => '/(?:https?:\/\/)?(?:www\.)?(?:youtube\.com|youtu\.be|youtube-nocookie\.com)\/' .
            '(?:embed\/|watch\?v=|v\/|.+\?v=)?([^&\/\?]+)(?:[&\/\?].*)?/i',
        'vimeo' => '/(?:https?:\/\/)?(?:www\.)?(?:vimeo\.com)\/([^\/]+)/i',
        'dailymotion' => '/(?:https?:\/\/)?(?:www\.)?(?:dailymotion\.com|dai\.ly)\/(?:embed\/video\/|video\/|)?([^_]+)/i',
        'wistia' => '/(?:https?:\/\/)?(?:www\.)?(?:wistia\.com)\/medias\/([a-zA-Z0-9]+)/i',
        'sproutvideo' => '/(?:https?:\/\/)?(?:[^.]+\.)*(?:sproutvideo\.com\/(?:videos|embed)|vids\.io\/videos)\/(.+)/i',
        'rumble' => '/(?:https?:\/\/)?(?:www\.)?(?:rumble\.com)\/([a-zA-Z0-9]+)/i',
        'kinescope' => '/(?:https?:\/\/)?(?:www\.)?(?:kinescope\.io)\/([a-zA-Z0-9]+)/i',
        'peertube' => '/(?:https?:\/\/)?(?:www\.)?(?:[^\/]+)\/w\/([^\/]+)/',
        'panopto' => '/(?:https?:\/\/)?(?:www\.)?(?:[^\/]*panopto\.[^\/]+)\/Panopto\/[^?]+\?(?:[^#]*&)?id=([^&#]+)/i',
        'rutube' => '/(?:https?:\/\/)?(?:www\.)?(?:rutube\.ru)\/video\/([a-zA-Z0-9]+)/i',
        'spotify' => '/(?:https?:\/\/)?(?:open\.spotify\.com)\/(episode|track)\/([^\/\?]+)(?:\?.*)?/i',
        'soundcloud' => '/(?:https?:\/\/)?(?:www\.)?(?:soundcloud\.com)\/([^\/\?]+)/i',
        'vdocipher' => '/(?:https?:\/\/)?(?:www\.)?vdocipher\.com\/dashboard\/video\/(?:embed\/|)([a-zA-Z0-9_-]+)/i',
        'dyntube' => '/(?:https?:\/\/)?(?:videos\.dyntube\.com|dyntube\.com)\/(?:videos|iframes)\/([^\/]+)/i',
        'vidyard' => '/(?:https?:\/\/)?(?:share\.vidyard\.com)\/watch\/([a-zA-Z0-9]+)/i',
        'viostream' => '/(?:https?:\/\/)?(?:share\.viostream\.com)\/([a-zA-Z0-9]+)/i',
        'bunnystream' => '/(?:https?:\/\/)?(?:(?:iframe|player)\.mediadelivery\.net\/(?:embed|watch|play)\/\d+|' .
            '(?:www\.)?bunnystream\.com\/embed)\/([a-zA-Z0-9-]+)/i',
        'spotlightr' => '/(?:https?:\/\/)?(?:[a-z0-9-]+\.)?cdn\.spotlightr\.com\/watch\/([A-Za-z0-9=]+)/i',
        // Mux watch URL only; a raw stream.mux.com/*.m3u8 falls through to html5video below.
        'mux' => '/(?:https?:\/\/)?player\.mux\.com\/([A-Za-z0-9]+)(?:[\/?#]|$)/i',
        'gumlet' => '/(?:https?:\/\/)?(?:play\.gumlet\.io\/embed|gumlet\.tv\/watch)\/([A-Za-z0-9]+)/i',
    ];

    foreach ($patterns as $type => $regex) {
        if (preg_match($regex, $url)) {
            return $type;
        }
    }

    // Read the extension off the path only: pathinfo() on the whole URL reports
    // "mp4?token=x" for a signed link, which matches nothing in the list below.
    $filepath = parse_url($url, PHP_URL_PATH) ?: '';
    $fileextension = pathinfo($filepath, PATHINFO_EXTENSION);
    if (empty($fileextension)) {
        return '';
    }

    // Must stay in step with the list in interactivevideo_dndupload_read_list().
    $acceptedextensions = ['mp4', 'webm', 'ogg', 'mp3', 'wav', 'm4a', 'flac', 'aac', 'wma', 'aiff', 'alac', 'mpd', 'm3u8'];
    if (in_array($fileextension, $acceptedextensions)) {
        return 'html5video';
    }

    return '';
}

/**
 * Render outline report row for interactive video
 *
 * @param mixed $course The course object
 * @param mixed $user The user object
 * @param mixed $mod The mod object
 * @param mixed $iv The interactive video object
 * @return void
 */
function interactivevideo_user_complete($course, $user, $mod, $iv) {
    global $DB;

    $completion = $DB->get_record('interactivevideo_completion', ['cmid' => $iv->id, 'userid' => $user->id]);
    if (!$completion) {
        echo '<p>' . get_string('notstarted', 'mod_interactivevideo') . '</p>';
        return;
    }

    // Completiondetails is nullable and may be an empty string, so a value that does not decode renders as
    // no details rather than breaking the outline report.
    $details = json_decode($completion->completiondetails ?? '', true);
    if (!is_array($details)) {
        $details = [];
    }
    $details = array_map(function ($item) {
        $item = is_string($item) ? json_decode($item, true) : $item;
        return (object)(is_array($item) ? $item : []);
    }, $details);
    // Has analytics?
    $analytics = array_filter($details, function ($item) {
        return isset($item->percentage);
    });
    $analytics = reset($analytics);
    // Has reaction?
    $reaction = array_filter($details, function ($item) {
        return isset($item->type) && $item->type == 'reaction';
    });
    $reaction = reset($reaction);

    // Render table row for start time, time ended, completion percentage, xp.
    echo '<table class="table table-sm table-striped small w-100">';
    echo '<thead>';
    echo '<tr>';
    echo '<th>' . get_string('timestarted', 'mod_interactivevideo') . '</th>';
    echo '<th>' . get_string('completionpercentage', 'mod_interactivevideo')
        . ($iv->completionpercentage ? ' (' . $iv->completionpercentage . '%)' : '') . '</th>';
    echo '<th>' . get_string('xp', 'mod_interactivevideo') . '</th>';
    echo '<th>' . get_string('timecompleted', 'mod_interactivevideo') . '</th>';
    echo '<th>' . get_string('watchtillend', 'mod_interactivevideo') . '</th>';
    if ($analytics) {
        $requiredpercentage = null;
        $extendedcompletion = json_decode($iv->extendedcompletion ?? '[]', true);
        /* Author-supplied rather than learner-supplied, so this is the quieter half of the same
           defect below: extendedcompletion is a JSON blob assembled by a content type's own form and
           stored whole, and this echoes a value out of it into a page. Constrained to the number the
           column heading claims to be showing. */
        if (isset($extendedcompletion['watchedpercentage']) && is_numeric($extendedcompletion['watchedpercentage'])) {
            $requiredpercentage = (float) $extendedcompletion['watchedpercentage'];
        }
        echo '<th>' . get_string('watchedpercentage', 'mod_interactivevideo')
            . ($requiredpercentage ? ' (' . $requiredpercentage . '%)' : '') . '</th>';
    }
    if ($reaction) {
        echo '<th>' . get_string('reaction', 'local_ivreaction') . '</th>';
    }
    echo '</tr>';
    echo '</thead>';
    echo '<tbody>';
    echo '<tr>';
    echo '<td>' . userdate($completion->timecreated, get_string('strftimedatetime', 'langconfig')) . '</td>';
    echo '<td>' . $completion->completionpercentage . '%</td>';
    echo '<td>' . $completion->xp . '</td>';
    echo '<td>' . ($completion->timecompleted ?
        userdate($completion->timecompleted, get_string('strftimedatetime', 'langconfig'))
        : '-') . '</td>';
    echo '<td>' . ($completion->timeended ? get_string('yes') : get_string('no')) . '</td>';
    if ($analytics) {
        /* This is the learner's own string. save_progress() validates the interaction id and clamps
           the xp, and stores every other key of the completion detail verbatim — without an xp in
           the payload the client's JSON is not even re-encoded — so anything a learner sends under
           this name arrives here and is echoed into a teacher's session.

           local_ivanalytics writes Math.round(), so the legitimate value is always a number and a
           numeric constraint costs nothing. Anything else renders as an empty cell rather than as
           its own markup, which is what the reaction branch below already does. */
        $watched = is_numeric($analytics->percentage) ? (float) $analytics->percentage . '%' : '';
        echo '<td>' . $watched . '</td>';
    }
    if ($reaction) {
        global $OUTPUT;
        /* reportView is the learner's own string: ajax.php stores completiondetails as PARAM_RAW and
           local_ivreaction copies the reaction key out of it unchanged. Here it becomes both a pix
           name and a language string id, and core answers a missing id with the identifier itself,
           unescaped — the PARAM_STRINGID guard only throws under developer debugging, so a
           production site echoes whatever the learner sent into this teacher-facing table.

           Constrained to the shape a reaction key actually has, and escaped on the way out. An
           unrecognised key renders nothing rather than its own name. */
        $reactionkey = clean_param($reaction->reportView, PARAM_ALPHANUMEXT);
        if ($reactionkey !== '' && $reactionkey === $reaction->reportView) {
            $reactionlabel = get_string($reactionkey . '-emoji', 'local_ivreaction');
            $reactionemoji = $OUTPUT->image_icon(
                $reactionkey,
                $reactionlabel,
                'local_ivreaction',
                [
                    'class' => 'iv-ml-2',
                ]
            );
            echo '<td>' . s($reactionlabel) . $reactionemoji . '</td>';
        } else {
            echo '<td></td>';
        }
    }
    echo '</tr>';
    echo '</tbody>';
    echo '</table>';
}

/**
 * Return the plugin type and the class name for flexbook content type.
 *
 * @return array
 */
function mod_interactivevideo_fbplugin() {
    return [
        'class' => 'mod_interactivevideo\main',
        'name' => 'interactivevideo',
    ];
}

/**
 * Add the report of the videos outside the standard to its holder's own profile, under Reports.
 *
 * The report's admin page is registered in settings.php, which core loads only for holders of moodle/site:config
 * (core\plugininfo\mod::load_settings()); this link is how anyone else holding mod/interactivevideo:viewvideoreport,
 * a manager typically, finds videoreport.php.
 *
 * @param core_user\output\myprofile\tree $tree The profile tree.
 * @param stdClass $user The profile's user.
 * @param bool $iscurrentuser Whether the profile is the viewer's own.
 * @param stdClass|null $course The course the profile is seen in, if any.
 * @return void
 */
function mod_interactivevideo_myprofile_navigation(core_user\output\myprofile\tree $tree, $user, $iscurrentuser, $course) {
    if (!$iscurrentuser || !has_capability('mod/interactivevideo:viewvideoreport', context_system::instance())) {
        return;
    }
    $tree->add_node(new core_user\output\myprofile\node(
        'reports',
        'mod_interactivevideo_videoreport',
        get_string('videoreport', 'mod_interactivevideo'),
        null,
        new moodle_url('/mod/interactivevideo/videoreport.php')
    ));
}

/**
 * The plugin's checks for the system status report: whether ffprobe is usable.
 *
 * @return array Check objects.
 */
function mod_interactivevideo_status_checks(): array {
    return [new \mod_interactivevideo\check\ffprobe()];
}
