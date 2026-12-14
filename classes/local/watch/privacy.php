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

namespace mod_interactivevideo\local\watch;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * The Privacy API's part for watch analytics, called by the plugin's provider.
 *
 * Both tables name the course module by course_modules.id, so a module context resolves them directly; any other
 * context holds none of them.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class privacy {
    /**
     * Declare the two tables.
     *
     * @param collection $collection The plugin's collection.
     * @return void
     */
    public static function metadata(collection $collection): void {
        $collection->add_database_table(recorder::SESSIONS, [
            'userid' => 'privacy:metadata:userid',
            'cmid' => 'privacy:metadata:watch:cmid',
            'sessionkey' => 'privacy:metadata:watch:sessionkey',
            'libraryid' => 'privacy:metadata:watch:libraryid',
            'guid' => 'privacy:metadata:watch:guid',
            'length' => 'privacy:metadata:watch:length',
            'ranges' => 'privacy:metadata:watch:ranges',
            'credited' => 'privacy:metadata:watch:credited',
            'dropped' => 'privacy:metadata:watch:dropped',
            'timestart' => 'privacy:metadata:watch:timestart',
            'timelastbeat' => 'privacy:metadata:watch:timelastbeat',
            'timeexpires' => 'privacy:metadata:watch:timeexpires',
        ], 'privacy:metadata:interactivevideo_watchsession');
        $collection->add_database_table(recorder::SUMMARIES, [
            'userid' => 'privacy:metadata:userid',
            'cmid' => 'privacy:metadata:watch:cmid',
            'guid' => 'privacy:metadata:watch:guid',
            'length' => 'privacy:metadata:watch:length',
            'ranges' => 'privacy:metadata:watch:summaryranges',
            'watched' => 'privacy:metadata:watch:watched',
            'allowance' => 'privacy:metadata:watch:allowance',
            'allowanceat' => 'privacy:metadata:watch:allowanceat',
            'timecreated' => 'privacy:metadata:timecreated',
            'timemodified' => 'privacy:metadata:timemodified',
        ], 'privacy:metadata:interactivevideo_watchsummary');
    }

    /**
     * Add the module contexts where a user has a session or a summary.
     *
     * @param contextlist $contextlist The list.
     * @param int $userid The user.
     * @return void
     */
    public static function add_contexts(contextlist $contextlist, int $userid): void {
        foreach ([recorder::SESSIONS, recorder::SUMMARIES] as $table) {
            $contextlist->add_from_sql(
                "SELECT ctx.id
                   FROM {context} ctx
                   JOIN {{$table}} w ON w.cmid = ctx.instanceid AND ctx.contextlevel = :contextlevel
                  WHERE w.userid = :userid",
                ['contextlevel' => CONTEXT_MODULE, 'userid' => $userid]
            );
        }
    }

    /**
     * Add the users who have a session or a summary in a module context.
     *
     * @param userlist $userlist The list.
     * @return void
     */
    public static function add_users(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel != CONTEXT_MODULE) {
            return;
        }
        foreach ([recorder::SESSIONS, recorder::SUMMARIES] as $table) {
            $userlist->add_from_sql('userid', "SELECT userid FROM {{$table}} WHERE cmid = :cmid", ['cmid' => $context->instanceid]);
        }
    }

    /**
     * Export what was measured for the user in each approved module context.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     * @return void
     */
    public static function export(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel != CONTEXT_MODULE) {
                continue;
            }
            $cmid = (int) $context->instanceid;
            $summary = $DB->get_record(recorder::SUMMARIES, ['cmid' => $cmid, 'userid' => $userid]);
            $sessions = $DB->get_records(recorder::SESSIONS, ['cmid' => $cmid, 'userid' => $userid], 'timestart ASC, id ASC');
            if (!$summary && !$sessions) {
                continue;
            }
            $data = (object) ['sessions' => []];
            if ($summary) {
                $data->video = (string) $summary->guid;
                $data->length = (int) $summary->length;
                $data->watched = (float) $summary->watched;
                $data->ranges = ranges::from_json($summary->ranges, (float) $summary->length);
                $data->timemodified = transform::datetime((int) $summary->timemodified);
            }
            foreach ($sessions as $session) {
                $data->sessions[] = [
                    'video' => (string) $session->guid,
                    'timestart' => transform::datetime((int) $session->timestart),
                    'timelastbeat' => transform::datetime((int) $session->timelastbeat),
                    'credited' => (float) $session->credited,
                    'dropped' => (float) $session->dropped,
                    'ranges' => ranges::from_json($session->ranges, (float) $session->length),
                ];
            }
            writer::with_context($context)->export_data([get_string('privacy:watch', 'mod_interactivevideo')], $data);
        }
    }

    /**
     * Delete everything measured in a module context.
     *
     * @param \context $context The context.
     * @return void
     */
    public static function delete_context(\context $context): void {
        if ($context->contextlevel == CONTEXT_MODULE) {
            recorder::delete_for_cms([(int) $context->instanceid]);
        }
    }

    /**
     * Delete what was measured for users in a module context.
     *
     * @param \context $context The context.
     * @param array $userids The users.
     * @return void
     */
    public static function delete_users(\context $context, array $userids): void {
        if ($context->contextlevel == CONTEXT_MODULE) {
            recorder::delete_for_users($userids, [(int) $context->instanceid]);
        }
    }

    /**
     * Delete what was measured for a user in the approved module contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     * @return void
     */
    public static function delete_user(approved_contextlist $contextlist): void {
        $cmids = [];
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_MODULE) {
                $cmids[] = (int) $context->instanceid;
            }
        }
        recorder::delete_for_users([(int) $contextlist->get_user()->id], $cmids);
    }
}
