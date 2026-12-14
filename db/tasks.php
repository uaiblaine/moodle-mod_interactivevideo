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
 * Scheduled tasks for mod_interactivevideo.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => 'mod_interactivevideo\task\reconcile_completion',
        'blocking' => 0,
        // Once a night, at a minute of the site's own choosing so that many sites sharing a database
        // server do not start the scan together.
        'minute' => 'R',
        'hour' => '3',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    [
        'classname' => 'mod_interactivevideo\task\refresh_licensing',
        // Overnight, at a minute of the site's own choosing so many sites do not hit the license
        // server together.
        'blocking' => 0,
        'minute' => 'R',
        'hour' => '3',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    [
        'classname' => 'mod_interactivevideo\task\cleanup_uploads',
        'blocking' => 0,
        // Once a day: an upload idles for days before it expires, so an hour either way changes nothing.
        'minute' => 'R',
        'hour' => '4',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    [
        'classname' => 'mod_interactivevideo\task\cleanup_videoprobe',
        'blocking' => 0,
        // Once a day: a measurement no file uses costs a row, and a lost re-evaluation waits a day at most.
        'minute' => 'R',
        'hour' => '5',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    [
        'classname' => 'mod_interactivevideo\task\record_ffprobe_status',
        'blocking' => 0,
        // Hourly: a node's answer counts for the site for a day, so each node that runs cron keeps itself on the record.
        'minute' => '0',
        'hour' => '*',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
    [
        'classname' => 'mod_interactivevideo\task\measure_unmeasured_videos',
        'blocking' => 0,
        // Optional, so shipped disabled: each batch may fetch videos back from an object store to measure them.
        'minute' => 'R',
        'hour' => '*/2',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
        'disabled' => 1,
    ],
    [
        'classname' => 'mod_interactivevideo\task\cleanup_watch_sessions',
        'blocking' => 0,
        // Once a day: a viewing session is kept for days, so an hour either way changes nothing.
        'minute' => 'R',
        'hour' => '5',
        'day' => '*',
        'dayofweek' => '*',
        'month' => '*',
    ],
];
