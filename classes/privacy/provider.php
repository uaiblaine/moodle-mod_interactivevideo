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
use mod_interactivevideo\local\report_export;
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

        // Outcome ratings computed from interaction scores live in the gradebook.
        $collection->add_subsystem_link('core_grades', [], 'privacy:metadata:core_grades');

        /* A report export is a file owned by the teacher who asked for it, holding every learner's row.
           It is that teacher's data here; the learners' side is bounded by its one-day retention. */
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:reportexport');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');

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

        // Report exports the user asked for.
        $sql = "SELECT ctx.id
                FROM {context} ctx
                JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                JOIN {files} f ON f.contextid = ctx.id
                WHERE f.component = :component AND f.filearea = :filearea AND f.userid = :userid";
        $contextlist->add_from_sql($sql, $params + [
            'component' => 'mod_interactivevideo',
            'filearea' => report_export::FILEAREA,
        ]);

        return $contextlist;
    }

    /**
     * Get the list of users in the specified context.
     *
     * @param userlist $userlist The user list to add users to.
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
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

        // Requesters of the report exports stored in this context.
        $sql = "SELECT f.userid
                FROM {files} f
                WHERE f.contextid = :contextid AND f.component = :component AND f.filearea = :filearea
                  AND f.filename <> '.'";
        $userlist->add_from_sql("userid", $sql, [
            'contextid' => $context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => report_export::FILEAREA,
        ]);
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

        // Remove contexts different from CONTEXT_MODULE.
        $contexts = array_reduce($contextlist->get_contexts(), function ($carry, $context) {
            if ($context->contextlevel == CONTEXT_MODULE) {
                $carry[] = $context->id;
            }
            return $carry;
        }, []);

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
        self::export_report_exports($contexts, (int) $userid);

        [$insql, $inparams] = $DB->get_in_or_equal($contexts, SQL_PARAMS_NAMED);

        /* The same two restrictions the deletion path needs, for the same reason: cm.instance and
           iv.id are ids from different sequences, so joining them on equality alone matches whichever
           interactive video happens to carry another module's instance number. Not exploitable here —
           the contexts can only have come from this provider's own get_contexts_for_userid(), which
           has always filtered properly — so this is the export agreeing with the deletion rather than
           a leak being closed. It matters that they agree: a subject access request that exported one
           set of rows while an erasure removed another would be worse than either alone. */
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
            $alldata[$data->contextid][] = (object)[
                'contextid' => $data->contextid,
                'component' => 'mod_interactivevideo',
                'itemid' => $data->id,
                'data' => [
                    'userid' => $data->userid,
                    'timecreated' => transform::datetime($data->timecreated),
                    'timecompleted' => transform::datetime($data->timecompleted),
                    'timeended' => transform::datetime($data->timeended),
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

        /* Core hands this method every context it is asked to erase, for every registered component
           and with no filtering by level: tool_dataprivacy's expired-contexts purge drives it with
           course contexts, with a user context, and with every child of one. The two statements below
           used to join {course_modules} on nothing but raw id equality, so a user context whose
           instanceid happened to match a course module id resolved to whichever activity carried that
           number, and then to whichever interactive video shared that module's instance value — and
           deleted every learner's progress and answers in it. Ids from different sequences collide as
           a matter of course, so that was the ordinary case rather than an exotic one.

           The guard and the helper below are the same two restrictions get_users_in_context() and
           get_contexts_for_userid() have always applied: the context must be a module context, and
           the module must be an interactive video. */
        if (!is_a($context, \context_module::class)) {
            return;
        }

        $instanceids = self::instance_ids_in_contexts([$context->id]);
        if (empty($instanceids)) {
            return;
        }
        get_file_storage()->delete_area_files($context->id, 'mod_interactivevideo', report_export::FILEAREA);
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
        /* Erasing a whole activity stays a bulk delete, unlike the two user-scoped methods below.
           Taking one lock per learner would mean a lock per row on a cohort-sized activity, and it
           would buy less than it does there: this runs when the activity itself is being torn down,
           and the interleaving a lock closes — a save already in flight — is the smaller half of the
           problem, since a save that starts afterwards writes the data again either way. */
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
            /* Files first, rows second. The learner's uploads are keyed by the log id, and nothing in
               the plugin ever enumerates an orphaned itemid, so a failure between the two steps has to
               leave the recoverable half: rows without their files can be retried from, files without
               their rows are lost for good. The context is the one already proved to own these
               instances, so it needs no second lookup. */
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
        if (!is_a($context, \context_module::class)) {
            return;
        }

        $instanceids = self::instance_ids_in_contexts([$context->id]);
        foreach ($instanceids as $instanceid) {
            foreach ($userlist->get_userids() as $userid) {
                \interactivevideo_util::delete_user_data_for_instance($instanceid, $userid);
            }
        }
        if ($instanceids) {
            report_export::delete_user_exports($context->id, $userlist->get_userids());
        }
    }

    /**
     * Export the report exports a user asked for, which are files of theirs.
     *
     * @param array $contextids Module context ids.
     * @param int $userid The user.
     * @return void
     */
    protected static function export_report_exports(array $contextids, int $userid): void {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED, 'rex');
        $params += ['component' => 'mod_interactivevideo', 'filearea' => report_export::FILEAREA, 'userid' => $userid];
        $exports = $DB->get_records_sql(
            "SELECT MIN(f.id) AS id, f.contextid, f.itemid
               FROM {files} f
              WHERE f.contextid $insql AND f.component = :component AND f.filearea = :filearea
                AND f.userid = :userid AND f.filename <> '.'
           GROUP BY f.contextid, f.itemid",
            $params
        );
        foreach ($exports as $export) {
            writer::with_context(\context::instance_by_id($export->contextid))->export_area_files(
                [get_string('privacy:path:reportexports', 'mod_interactivevideo')],
                'mod_interactivevideo',
                report_export::FILEAREA,
                (int) $export->itemid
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
        foreach (self::instance_ids_in_contexts($contextids) as $instanceid) {
            \interactivevideo_util::delete_user_data_for_instance($instanceid, $userid);
        }
        foreach ($contextids as $contextid) {
            report_export::delete_user_exports((int) $contextid, [(int) $userid]);
        }
    }
}
