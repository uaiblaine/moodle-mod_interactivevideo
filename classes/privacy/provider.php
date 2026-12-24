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

namespace mod_interactivevideo\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_interactivevideo\local\reconciler_state;
use mod_interactivevideo\local\video\upload_session;
use stdClass;

/**
 * Privacy API implementation for the Interactive Video activity.
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Returns metadata about this plugin's privacy data.
     *
     * @param collection $collection The collection to add metadata to.
     * @return collection The updated collection of metadata.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table("interactivevideo_completion", [
            "userid" => "privacy:metadata:userid",
            "timecreated" => "privacy:metadata:timecreated",
            "timecompleted" => "privacy:metadata:timecompleted",
            "timeended" => "privacy:metadata:timeended",
            "xp" => "privacy:metadata:xp",
            "completeditems" => "privacy:metadata:completeditems",
            "completionpercentage" => "privacy:metadata:completionpercentage",
            "completiondetails" => "privacy:metadata:completiondetails",
            "cmid" => "privacy:metadata:cmid",
            "lastviewed" => "privacy:metadata:lastviewed",
        ], "privacy:metadata:interactivevideo_completion");

        $collection->add_database_table("interactivevideo_log", [
            "userid" => "privacy:metadata:userid",
            "timecreated" => "privacy:metadata:timecreated",
            "timemodified" => "privacy:metadata:timemodified",
            "completionid" => "privacy:metadata:completionid",
            "attachments" => "privacy:metadata:attachments",
            "intg1" => "privacy:metadata:intg1",
            "intg2" => "privacy:metadata:intg2",
            "intg3" => "privacy:metadata:intg3",
            "char1" => "privacy:metadata:char1",
            "char2" => "privacy:metadata:char2",
            "char3" => "privacy:metadata:char3",
            "text1" => "privacy:metadata:text1",
            "text2" => "privacy:metadata:text2",
            "text3" => "privacy:metadata:text3",
            "cmid" => "privacy:metadata:cmid",
            "annotationid" => "privacy:metadata:annotationid",
            "intg4" => "privacy:metadata:intg4",
            "intg5" => "privacy:metadata:intg5",
            "intg6" => "privacy:metadata:intg6",
            "char4" => "privacy:metadata:char4",
            "char5" => "privacy:metadata:char5",
            "char6" => "privacy:metadata:char6",
        ], "privacy:metadata:interactivevideo_log");

        /* The scheduled reconciler's retry list: a learner whose repair failed, in an activity, to be tried again.
           The table's other rows (the reconciler's cursor and watermarks) hold no user. Nothing is exported for
           it: an entry says only that the learner's completion row, which is exported, awaits a repair, and it
           lives for a few nightly runs at most. */
        $collection->add_database_table(reconciler_state::TABLE, [
            'userid' => 'privacy:metadata:userid',
            'instanceid' => 'privacy:metadata:reconcile:instanceid',
            'name' => 'privacy:metadata:reconcile:name',
            'value' => 'privacy:metadata:reconcile:value',
            'timemodified' => 'privacy:metadata:reconcile:timemodified',
        ], 'privacy:metadata:interactivevideo_reconcile');

        /* A user's acknowledgement of an uploaded video outside the video standard. The measurements of the
           video (interactivevideo_videoprobe) hold no user and are not declared. */
        $collection->add_database_table('interactivevideo_videoack', [
            'userid' => 'privacy:metadata:userid',
            'contextid' => 'privacy:metadata:videoack:contextid',
            'contenthash' => 'privacy:metadata:videoack:contenthash',
            'violations' => 'privacy:metadata:videoack:violations',
            'acktext' => 'privacy:metadata:videoack:acktext',
            'timecreated' => 'privacy:metadata:videoack:timecreated',
        ], 'privacy:metadata:interactivevideo_videoack');

        /* A resumable upload: the session row, and while it is active the part file of the bytes received so
           far, under the plugin's directory in the dataroot. A ready video goes to the user's draft area,
           which is core_files'. */
        $collection->add_database_table('interactivevideo_upload', [
            'userid' => 'privacy:metadata:userid',
            'courseid' => 'privacy:metadata:upload:courseid',
            'contextid' => 'privacy:metadata:upload:contextid',
            'fingerprint' => 'privacy:metadata:upload:fingerprint',
            'filename' => 'privacy:metadata:upload:filename',
            'filesize' => 'privacy:metadata:upload:filesize',
            'receivedbytes' => 'privacy:metadata:upload:receivedbytes',
            'state' => 'privacy:metadata:upload:state',
            'leasetoken' => 'privacy:metadata:upload:leasetoken',
            'leaseexpires' => 'privacy:metadata:upload:leaseexpires',
            'contenthash' => 'privacy:metadata:upload:contenthash',
            'verdict' => 'privacy:metadata:upload:verdict',
            'draftitemid' => 'privacy:metadata:upload:draftitemid',
            'needsack' => 'privacy:metadata:upload:needsack',
            'errorcode' => 'privacy:metadata:upload:errorcode',
            'converted' => 'privacy:metadata:upload:converted',
            'lang' => 'privacy:metadata:upload:lang',
            'cmid' => 'privacy:metadata:upload:cmid',
            'section' => 'privacy:metadata:upload:section',
            'lastpolled' => 'privacy:metadata:upload:lastpolled',
            'usedtime' => 'privacy:metadata:upload:usedtime',
            'notifiedtime' => 'privacy:metadata:upload:notifiedtime',
            'timecreated' => 'privacy:metadata:upload:timecreated',
            'timemodified' => 'privacy:metadata:upload:timemodified',
        ], 'privacy:metadata:interactivevideo_upload');

        // What the server measured of the Bunny Stream videos the user played: local\watch\recorder.
        \mod_interactivevideo\local\watch\privacy::metadata($collection);

        // The uploader is told when a video is ready or refused.
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');

        // Outcome ratings computed from interaction scores live in the gradebook.
        $collection->add_subsystem_link('core_grades', [], 'privacy:metadata:core_grades');

        /* The OTP request for a VdoCipher video carries the watermark statement, filled in with the
           viewer's details; the fields are the placeholders vdocipher_otp::render_annotate() knows,
           and must stay in step with it. */
        $collection->add_external_location_link('vdocipher', [
            'fullname' => 'privacy:metadata:vdocipher:fullname',
            'email' => 'privacy:metadata:vdocipher:email',
            'username' => 'privacy:metadata:vdocipher:username',
            'userid' => 'privacy:metadata:vdocipher:userid',
            'ipaddress' => 'privacy:metadata:vdocipher:ipaddress',
        ], 'privacy:metadata:vdocipher');

        // Activating a paid content type registers the site with its vendor's licence server.
        $collection->add_external_location_link('licenseserver', [
            'sitename' => 'privacy:metadata:licenseserver:sitename',
            'email' => 'privacy:metadata:licenseserver:email',
            'component' => 'privacy:metadata:licenseserver:component',
        ], 'privacy:metadata:licenseserver');

        /* The player loads two script libraries from a CDN into the viewer's browser: Embedly's player.js
           for the Bunny Stream and Viostream players (the player and editor templates, mod_form.php),
           and jsDelivr's copies of the Mux and Gumlet players (amd/src/player/mux.js, gumlet.js). The
           request carries what any browser request does. */
        $collection->add_external_location_link('embedly', [
            'ipaddress' => 'privacy:metadata:embedly:ipaddress',
            'useragent' => 'privacy:metadata:embedly:useragent',
        ], 'privacy:metadata:embedly');
        $collection->add_external_location_link('jsdelivr', [
            'ipaddress' => 'privacy:metadata:jsdelivr:ipaddress',
            'useragent' => 'privacy:metadata:jsdelivr:useragent',
        ], 'privacy:metadata:jsdelivr');

        /* The server looks up a video's title, poster and duration from its provider (oEmbed and the
           provider's pages, through remote_fetcher): the request carries the video's address and no
           detail of the user who asked. */
        $collection->add_external_location_link('oembed', [
            'url' => 'privacy:metadata:oembed:url',
        ], 'privacy:metadata:oembed');

        // The public Bunny Stream player: every viewer's browser loads it from Bunny, whatever plugin provides the library.
        $collection->add_external_location_link('bunnystream', [
            'ipaddress' => 'privacy:metadata:bunnystream:ipaddress',
            'useragent' => 'privacy:metadata:bunnystream:useragent',
            'video' => 'privacy:metadata:bunnystream:video',
        ], 'privacy:metadata:bunnystream');

        // Every other player in amd/src/player loads from its own service, or from the host of the link, in the same way.
        $collection->add_external_location_link('videoproviders', [
            'ipaddress' => 'privacy:metadata:videoproviders:ipaddress',
            'useragent' => 'privacy:metadata:videoproviders:useragent',
            'video' => 'privacy:metadata:videoproviders:video',
        ], 'privacy:metadata:videoproviders');

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * @param int $userid The user ID.
     * @return contextlist The list of contexts containing user information.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        $params = [
            'userid' => $userid,
            'modname' => 'interactivevideo',
            'contextlevel' => CONTEXT_MODULE,
        ];

        // Completion data.
        $sql = "SELECT ctx.id
                FROM {context} ctx
                JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                JOIN {interactivevideo} iv ON iv.id = cm.instance
                JOIN {interactivevideo_completion} ivc ON ivc.cmid = iv.id
                WHERE ivc.userid = :userid";

        $contextlist->add_from_sql($sql, $params);

        // Log data.
        $sql = "SELECT ctx.id
                FROM {context} ctx
                JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                JOIN {interactivevideo} iv ON iv.id = cm.instance
                JOIN {interactivevideo_log} ivc ON ivc.cmid = iv.id
                WHERE ivc.userid = :userid";
        $contextlist->add_from_sql($sql, $params);

        // Retry entries of the scheduled reconciler.
        $sql = "SELECT ctx.id
                FROM {context} ctx
                JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                JOIN {interactivevideo} iv ON iv.id = cm.instance
                JOIN {interactivevideo_reconcile} r ON r.instanceid = iv.id
                WHERE r.userid = :userid";
        $contextlist->add_from_sql($sql, $params);

        // Video acknowledgements, in the context they were recorded in: a course or a module context.
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {interactivevideo_videoack} a ON a.contextid = ctx.id
                 WHERE a.userid = :userid";
        $contextlist->add_from_sql($sql, ['userid' => $userid]);

        // Video upload sessions, in the course context they were started in.
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {interactivevideo_upload} u ON u.contextid = ctx.id
                 WHERE u.userid = :userid";
        $contextlist->add_from_sql($sql, ['userid' => $userid]);

        \mod_interactivevideo\local\watch\privacy::add_contexts($contextlist, $userid);

        return $contextlist;
    }

    /**
     * Get the list of users in the specified context.
     *
     * @param userlist $userlist The user list to add users to.
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();

        // Acknowledgements are matched on the context they recorded, whatever its level.
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {interactivevideo_videoack} WHERE contextid = :contextid',
            ['contextid' => $context->id]
        );
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {interactivevideo_upload} WHERE contextid = :contextid',
            ['contextid' => $context->id]
        );
        \mod_interactivevideo\local\watch\privacy::add_users($userlist);

        if (!is_a($context, \context_module::class)) {
            return;
        }

        $params = [
            'instanceid'    => $context->instanceid,
            'modulename'    => 'interactivevideo',
        ];

        $sql = "SELECT d.userid
                FROM {course_modules} cm
                JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                JOIN {interactivevideo} iv ON iv.id = cm.instance
                JOIN {interactivevideo_completion} d ON d.cmid = iv.id
                WHERE cm.id = :instanceid";
        $userlist->add_from_sql("userid", $sql, $params);

        $sql = "SELECT d.userid
                FROM {course_modules} cm
                JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                JOIN {interactivevideo} iv ON iv.id = cm.instance
                JOIN {interactivevideo_log} d ON d.cmid = iv.id
                WHERE cm.id = :instanceid";
        $userlist->add_from_sql("userid", $sql, $params);

        $sql = "SELECT d.userid
                FROM {course_modules} cm
                JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
                JOIN {interactivevideo} iv ON iv.id = cm.instance
                JOIN {interactivevideo_reconcile} d ON d.instanceid = iv.id
                WHERE cm.id = :instanceid AND d.userid > 0";
        $userlist->add_from_sql("userid", $sql, $params);
    }

    /**
     * Export all user data for the specified contextlist.
     *
     * @param approved_contextlist $contextlist The approved contextlist.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $CFG, $DB;
        // For the log file areas, named in the one constant every deletion path uses.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        self::export_video_acknowledgements($contextlist);
        self::export_video_uploads($contextlist);
        \mod_interactivevideo\local\watch\privacy::export($contextlist);

        // Only this module's contexts: another module's would get a generic export of its own context data here.
        $contexts = array_reduce($contextlist->get_contexts(), function ($carry, $context) {
            if ($context->contextlevel == CONTEXT_MODULE) {
                $carry[] = $context->id;
            }
            return $carry;
        }, []);
        if (!empty($contexts)) {
            [$ctxsql, $ctxparams] = $DB->get_in_or_equal($contexts, SQL_PARAMS_NAMED);
            $contexts = array_keys($DB->get_records_sql_menu(
                "SELECT c.id, c.id AS contextid
                   FROM {context} c
                   JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :modulelevel
                   JOIN {modules} m ON m.id = cm.module AND m.name = :name
                  WHERE c.id $ctxsql",
                $ctxparams + ['modulelevel' => CONTEXT_MODULE, 'name' => 'interactivevideo']
            ));
        }

        if (empty($contexts)) {
            return;
        }

        $user = $contextlist->get_user();
        $userid = $user->id;

        // Get Interactive Video data.
        foreach ($contexts as $contextid) {
            $context = \context::instance_by_id($contextid);
            $data = helper::get_context_data($context, $user);
            writer::with_context($context)->export_data([], $data);
            helper::export_context_files($context, $user);
        }

        [$insql, $inparams] = $DB->get_in_or_equal($contexts, SQL_PARAMS_NAMED);

        /* The same two restrictions as the deletion path (a module context, of an interactivevideo module):
           cm.instance and iv.id come from different sequences, so equality alone matches whichever interactive
           video carries another module's instance number. The contexts here come from get_contexts_for_userid(),
           which already filters; this keeps the export on the same rows the erasure removes. */
        $restrict = "JOIN {modules} m ON m.id = cm.module AND m.name = :modname";

        // Export completion data.
        $sql = "SELECT c.id AS contextid, ivc.*
                FROM {context} c
                JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                $restrict
                JOIN {interactivevideo} iv ON iv.id = cm.instance
                JOIN {interactivevideo_completion} ivc ON ivc.cmid = iv.id
                WHERE ivc.userid = :userid AND
                    c.id $insql";
        $params = array_merge($inparams, [
            'userid' => $userid,
            'modname' => 'interactivevideo',
            'contextlevel' => CONTEXT_MODULE,
        ]);

        $alldata = [];
        $completiondata = $DB->get_recordset_sql($sql, $params);
        foreach ($completiondata as $data) {
            $row = [
                'userid' => $data->userid,
                'timecreated' => transform::datetime($data->timecreated),
            ];
            // Not completed and not ended are absent, not dated 1 January 1970.
            if (!empty($data->timecompleted)) {
                $row['timecompleted'] = transform::datetime($data->timecompleted);
            }
            if (!empty($data->timeended)) {
                $row['timeended'] = transform::datetime($data->timeended);
            }
            $alldata[$data->contextid][] = (object)[
                'contextid' => $data->contextid,
                'component' => 'mod_interactivevideo',
                'itemid' => $data->id,
                'data' => $row + [
                    'xp' => $data->xp,
                    'completeditems' => $data->completeditems,
                    'completionpercentage' => $data->completionpercentage,
                    'completiondetails' => $data->completiondetails,
                    'lastviewed' => $data->lastviewed,
                ],
            ];
        }
        $completiondata->close();

        array_walk($alldata, function ($comdata, $contextid) {
            $context = \context::instance_by_id($contextid);
            writer::with_context($context)->export_data(['completion'], (object)[
                'completion' => $comdata,
            ]);
        });

        // Export log data.
        $sql = "SELECT c.id AS contextid, ivl.*
                FROM {context} c
                JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                $restrict
                JOIN {interactivevideo} iv ON iv.id = cm.instance
                JOIN {interactivevideo_log} ivl ON ivl.cmid = iv.id
                WHERE ivl.userid = :userid AND
                    c.id $insql";
        $params = array_merge($inparams, [
            'userid' => $userid,
            'modname' => 'interactivevideo',
            'contextlevel' => CONTEXT_MODULE,
        ]);

        $alldata = [];
        $logdata = $DB->get_recordset_sql($sql, $params);
        foreach ($logdata as $data) {
            $writer = writer::with_context(\context::instance_by_id($data->contextid));
            /* The learner's files are keyed by the log row: an upload, the images of an answer typed in
               an editor, a recording. Each area goes under its own folder, since two areas can hold the
               same file name, and the text that addresses them is rewritten to point there. */
            foreach (\interactivevideo_util::LOG_FILE_AREAS as $area) {
                $writer->export_area_files(['log', $data->id, $area], 'mod_interactivevideo', $area, $data->id);
            }
            $texts = [];
            foreach (['text1', 'text2', 'text3'] as $area) {
                $texts[$area] = $data->{$area} === null ? null : $writer->rewrite_pluginfile_urls(
                    ['log', $data->id, $area],
                    'mod_interactivevideo',
                    $area,
                    $data->id,
                    $data->{$area}
                );
            }
            $alldata[$data->contextid][] = (object)[
                'contextid' => $data->contextid,
                'component' => 'mod_interactivevideo',
                'itemid' => $data->id,
                'data' => [
                    'userid' => $data->userid,
                    'timecreated' => transform::datetime($data->timecreated),
                    'timemodified' => transform::datetime($data->timemodified),
                    'completionid' => $data->completionid,
                    'annotationid' => $data->annotationid,
                    'attachments' => $data->attachments,
                    'intg1' => $data->intg1,
                    'intg2' => $data->intg2,
                    'intg3' => $data->intg3,
                    'intg4' => $data->intg4,
                    'intg5' => $data->intg5,
                    'intg6' => $data->intg6,
                    'char1' => $data->char1,
                    'char2' => $data->char2,
                    'char3' => $data->char3,
                    'char4' => $data->char4,
                    'char5' => $data->char5,
                    'char6' => $data->char6,
                    'text1' => $texts['text1'],
                    'text2' => $texts['text2'],
                    'text3' => $texts['text3'],
                ],
            ];
        }
        $logdata->close();

        array_walk($alldata, function ($logdata, $contextid) {
            $context = \context::instance_by_id($contextid);
            writer::with_context($context)->export_data([
                'log',
            ], (object)[
                'log' => $logdata,
            ]);
        });
    }

    /**
     * Delete all user data for the specified context.
     *
     * @param \context $context The context to delete data for.
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        // Acknowledgements are erased by the context they recorded, which needs no join to resolve.
        $DB->delete_records('interactivevideo_videoack', ['contextid' => $context->id]);
        upload_session::delete_sessions('contextid = :contextid', ['contextid' => $context->id]);
        \mod_interactivevideo\local\watch\privacy::delete_context($context);

        /* Core calls this for every registered component on every context it erases, whatever its level:
           tool_dataprivacy's expired-contexts purge passes course contexts, user contexts and their children.
           A context's instanceid matches some course module id as a matter of course, so the rows are resolved
           only from a module context of an interactivevideo module, the restrictions get_contexts_for_userid()
           and get_users_in_context() apply. */
        if (!is_a($context, \context_module::class)) {
            return;
        }

        $instanceids = self::instance_ids_in_contexts([$context->id]);
        if (empty($instanceids)) {
            return;
        }
        reconciler_state::forget_learners($instanceids);
        [$insql, $inparams] = $DB->get_in_or_equal($instanceids, SQL_PARAMS_NAMED);

        /* From the primary: rows written within the replica-latency window would otherwise survive
           an approved erasure, and their cache entries would never be invalidated. */
        $completions = \interactivevideo_util::read_from_primary(
            function () use ($DB, $insql, $inparams) {
                return $DB->get_records_select(
                    'interactivevideo_completion',
                    "cmid $insql",
                    $inparams,
                    '',
                    'id, cmid, userid'
                );
            },
            'interactivevideo_completion'
        );
        /* A bulk delete without the per-learner completion lock the user-scoped methods take: a lock per
           learner on a cohort-sized activity costs a lock per row, and only closes a save already in flight,
           while a save that starts afterwards writes the data again either way. */
        if (!empty($completions)) {
            $DB->delete_records_list('interactivevideo_completion', 'id', array_keys($completions));
            // Invalidation must follow the delete: purging first leaves a window in which a concurrent
            // read repopulates the cache from rows that are about to disappear.
            foreach ($completions as $completion) {
                \interactivevideo_util::invalidate_userprogress_cache($completion->cmid, $completion->userid);
            }
        }

        /* From the primary: this list gates both deletes below, and a log id the replica has not
           seen means the learner's upload outlives the erasure as an unenumerable orphan. */
        $logids = \interactivevideo_util::read_from_primary(
            function () use ($DB, $insql, $inparams) {
                return $DB->get_fieldset_select('interactivevideo_log', 'id', "cmid $insql", $inparams);
            },
            'interactivevideo_log'
        );
        if (!empty($logids)) {
            /* Files first, rows second: the files are keyed by the log id and nothing enumerates an
               orphaned itemid, so a failure in between must leave rows, which a retry can start from.
               The context is the one already proved to own these instances. */
            \interactivevideo_util::delete_log_files_in_context($context->id, $logids);
            $DB->delete_records_list('interactivevideo_log', 'id', $logids);
        }
    }

    /**
     * Delete data for users in the approved user list.
     *
     * @param approved_userlist $userlist The approved user list.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $context = $userlist->get_context();
        $userids = $userlist->get_userids();
        if ($userids) {
            [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            $params['contextid'] = $context->id;
            $DB->delete_records_select('interactivevideo_videoack', "contextid = :contextid AND userid $insql", $params);
            upload_session::delete_sessions("contextid = :contextid AND userid $insql", $params);
            \mod_interactivevideo\local\watch\privacy::delete_users($context, $userids);
        }

        if (!is_a($context, \context_module::class)) {
            return;
        }

        $instanceids = self::instance_ids_in_contexts([$context->id]);
        reconciler_state::forget_learners($instanceids, $userids);
        foreach ($instanceids as $instanceid) {
            foreach ($userlist->get_userids() as $userid) {
                \interactivevideo_util::delete_user_data_for_instance($instanceid, $userid);
            }
        }
    }

    /**
     * Export the subject's video acknowledgements, each under the context it recorded.
     *
     * Not limited to module contexts like the rest of the export: a video for a new activity is
     * acknowledged in the course context, since the activity has no module yet.
     *
     * @param approved_contextlist $contextlist The approved contextlist.
     * @return void
     */
    protected static function export_video_acknowledgements(approved_contextlist $contextlist): void {
        global $DB;

        $contextids = $contextlist->get_contextids();
        if (!$contextids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED);
        $params['userid'] = $contextlist->get_user()->id;
        $records = $DB->get_records_select(
            'interactivevideo_videoack',
            "userid = :userid AND contextid $insql",
            $params,
            'contextid, timecreated, id'
        );
        $bycontext = [];
        foreach ($records as $record) {
            $bycontext[$record->contextid][] = (object) [
                'contenthash' => $record->contenthash,
                'violations' => json_decode($record->violations, true),
                'acktext' => $record->acktext,
                'timecreated' => transform::datetime($record->timecreated),
            ];
        }
        foreach ($bycontext as $contextid => $acknowledgements) {
            writer::with_context(\context::instance_by_id($contextid))->export_data(
                [get_string('privacy:videoacknowledgements', 'mod_interactivevideo')],
                (object) ['acknowledgements' => $acknowledgements]
            );
        }
    }

    /**
     * Export the subject's video upload sessions, each under the course context it was started in.
     *
     * The row, not the part file: an incomplete upload can be as large as the video size cap, and the
     * bytes are the user's own file, which they still hold. The lease token is left out: it is a
     * short-lived credential, not data about the user.
     *
     * @param approved_contextlist $contextlist The approved contextlist.
     * @return void
     */
    protected static function export_video_uploads(approved_contextlist $contextlist): void {
        global $DB;

        $contextids = $contextlist->get_contextids();
        if (!$contextids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED);
        $params['userid'] = $contextlist->get_user()->id;
        $records = $DB->get_records_select(
            'interactivevideo_upload',
            "userid = :userid AND contextid $insql",
            $params,
            'contextid, timecreated, id'
        );
        $bycontext = [];
        foreach ($records as $record) {
            $bycontext[$record->contextid][] = (object) [
                'filename' => $record->filename,
                'filesize' => (int) $record->filesize,
                'receivedbytes' => (int) $record->receivedbytes,
                'state' => $record->state,
                'fingerprint' => $record->fingerprint,
                'contenthash' => $record->contenthash,
                'verdict' => $record->verdict === null ? null : json_decode($record->verdict, true),
                'draftitemid' => (int) $record->draftitemid,
                'needsack' => transform::yesno($record->needsack),
                'errorcode' => $record->errorcode,
                'converted' => transform::yesno($record->converted),
                'lang' => (string) $record->lang,
                'cmid' => (int) $record->cmid,
                'section' => (int) $record->section,
                'lastpolled' => $record->lastpolled ? transform::datetime($record->lastpolled) : '',
                'usedtime' => $record->usedtime ? transform::datetime($record->usedtime) : '',
                'notifiedtime' => $record->notifiedtime ? transform::datetime($record->notifiedtime) : '',
                'leaseexpires' => $record->leaseexpires ? transform::datetime($record->leaseexpires) : '',
                'timecreated' => transform::datetime($record->timecreated),
                'timemodified' => transform::datetime($record->timemodified),
            ];
        }
        foreach ($bycontext as $contextid => $uploads) {
            writer::with_context(\context::instance_by_id($contextid))->export_data(
                [get_string('privacy:videouploads', 'mod_interactivevideo')],
                (object) ['uploads' => $uploads]
            );
        }
    }

    /**
     * The interactive video instance ids that live in the given module contexts.
     *
     * The erasure is driven per (instance, user) rather than by a join across both tables, so that a
     * learner with log rows but no completion record is erased too.
     *
     * @param array $contextids Module context ids.
     * @return array The interactivevideo instance ids.
     */
    protected static function instance_ids_in_contexts(array $contextids) {
        global $DB;

        if (empty($contextids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED);
        $sql = "SELECT DISTINCT iv.id
                  FROM {interactivevideo} iv
                  JOIN {course_modules} cm ON cm.instance = iv.id
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'interactivevideo'
                  JOIN {context} c ON c.instanceid = cm.id AND c.contextlevel = :ctxlevel
                 WHERE c.id $insql";
        $params['ctxlevel'] = CONTEXT_MODULE;
        return $DB->get_fieldset_sql($sql, $params);
    }

    /**
     * Delete all user data for the specified contextlist.
     *
     * @param approved_contextlist $contextlist The approved contextlist.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $allcontextids = $contextlist->get_contextids();
        if ($allcontextids) {
            [$insql, $params] = $DB->get_in_or_equal($allcontextids, SQL_PARAMS_NAMED);
            $params['userid'] = $contextlist->get_user()->id;
            $DB->delete_records_select('interactivevideo_videoack', "userid = :userid AND contextid $insql", $params);
            upload_session::delete_sessions("userid = :userid AND contextid $insql", $params);
            \mod_interactivevideo\local\watch\privacy::delete_user($contextlist);
        }

        // Remove contexts different from COURSE_MODULE.
        $contextids = array_reduce($contextlist->get_contexts(), function ($carry, $context) {
            if ($context->contextlevel == CONTEXT_MODULE) {
                $carry[] = $context->id;
            }
            return $carry;
        }, []);

        if (empty($contextids)) {
            return;
        }
        $userid = $contextlist->get_user()->id;
        $instanceids = self::instance_ids_in_contexts($contextids);
        reconciler_state::forget_learners($instanceids, [$userid]);
        foreach ($instanceids as $instanceid) {
            \interactivevideo_util::delete_user_data_for_instance($instanceid, $userid);
        }
    }
}
