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
 * External functions and service declaration for Interactive Video.
 *
 * @package    mod_interactivevideo
 * @category   webservice
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_interactivevideo_get_captions' => [
        'classname' => mod_interactivevideo\external\get_captions::class,
        'description' => 'List the caption tracks of an interactive video\'s video, and read one as WebVTT, for an editor of it',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:edit',
        /* Nothing on its path writes the session: the activity is entered with preventredirect, and a source reads its
           service, before which execute() closes the session for sites without read-only sessions. Not offered to any
           service: an editor's page is the only caller. */
        'readonlysession' => true,
    ],
    'mod_interactivevideo_get_interaction_content' => [
        'classname' => mod_interactivevideo\external\get_interaction_content::class,
        'description' => 'Render one interaction\'s content for the player',
        'type' => 'read',
        'ajax' => true,
        /* With $CFG->enable_read_only_sessions the call never takes the session write lock; without it,
           core takes the lock and the write_close() in execute() releases it before the render. Not
           offered to any service: the player is the only caller. */
        'readonlysession' => true,
    ],
    'mod_interactivevideo_get_report_page' => [
        'classname' => mod_interactivevideo\external\get_report_page::class,
        'description' => 'One page of an interactive video report, for its server-side table',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:viewreport',
        /* It writes nothing, session included, so a teacher paging a large report holds no lock that their
           other tabs wait behind, and a site with read replicas can serve every page from one. Not offered
           to any service: the report page is the only caller. */
        'readonlysession' => true,
    ],
    'mod_interactivevideo_get_report_export_chunk' => [
        'classname' => mod_interactivevideo\external\get_report_export_chunk::class,
        'description' => 'One chunk of an interactive video report export that the browser tab builds itself',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:viewreport',
        /* A large export is one call per 5,000 learners while the teacher waits, so none of them may hold the
           lock their other tabs need. It writes nothing, and execute() closes the session for sites without
           read-only sessions. Not offered to any service: the report page is the only caller. */
        'readonlysession' => true,
    ],
    'mod_interactivevideo_check_video' => [
        'classname' => mod_interactivevideo\external\check_video::class,
        'description' => 'The verdict of the uploaded-video rules on a video the browser measured, before it is uploaded',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:addinstance',
        /* It writes nothing: the verdict it returns is advisory, and the one that counts is computed again on
           the server's own measurements after the upload. Not offered to any service: the upload page is the
           only caller. */
        'readonlysession' => true,
    ],
    'mod_interactivevideo_start_upload' => [
        'classname' => mod_interactivevideo\external\start_upload::class,
        'description' => 'Start a resumable video upload, or resume the caller\'s active one for the same file',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:addinstance',
    ],
    'mod_interactivevideo_upload_status' => [
        'classname' => mod_interactivevideo\external\upload_status::class,
        'description' => 'The state of one of the caller\'s video uploads, and the server\'s verdict once there is one',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:addinstance',
        /* Polled while the finalisation runs; it never writes the PHP session, so the polling never holds the lock
           the user's other tabs wait behind. Its one write is the session row's lastpolled, a database column. */
        'readonlysession' => true,
    ],
    'mod_interactivevideo_take_over_upload' => [
        'classname' => mod_interactivevideo\external\take_over_upload::class,
        'description' => 'Take over one of the caller\'s video uploads once the current writer\'s lease has expired',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:addinstance',
    ],
    'mod_interactivevideo_discard_upload' => [
        'classname' => mod_interactivevideo\external\discard_upload::class,
        'description' => 'Discard one of the caller\'s video uploads before an activity uses it',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:addinstance',
    ],
    'mod_interactivevideo_list_incomplete_uploads' => [
        'classname' => mod_interactivevideo\external\list_incomplete_uploads::class,
        'description' => 'The caller\'s unfinished video uploads in a course, and on request the ready ones not used yet',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:addinstance',
        // It writes nothing, session included.
        'readonlysession' => true,
    ],
    'mod_interactivevideo_acknowledge_upload' => [
        'classname' => mod_interactivevideo\external\acknowledge_upload::class,
        'description' => 'Record the caller\'s acknowledgement of a ready video upload outside the video standard',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:addinstance',
    ],
    'mod_interactivevideo_get_plugins_catalog' => [
        'classname' => mod_interactivevideo\external\get_plugins_catalog::class,
        'description' => 'Fetch available content type plugins catalog',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'moodle/site:config',
        /* A cold or refreshed catalog is fetched from GitHub, for up to fifteen seconds; declared so
           that, on a site with $CFG->enable_read_only_sessions, the admin's other pages do not queue
           behind that fetch, and execute() closes the session for the other sites. Nothing on its path
           writes the session: the catalog lives in an application cache. */
        'readonlysession' => true,
    ],
    'mod_interactivevideo_watch_beat' => [
        'classname' => mod_interactivevideo\external\watch_beat::class,
        'description' => 'Credit the ranges a viewer played since the last beat of a viewing session, within the server\'s cap',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/interactivevideo:view',
        /* Not a read-only session: the beat that reaches the activity's measured-percentage rule evaluates its
           completion, whose events another plugin's observer may answer by writing to the session. Not offered to
           any service: the player is the only caller. */
    ],
];
