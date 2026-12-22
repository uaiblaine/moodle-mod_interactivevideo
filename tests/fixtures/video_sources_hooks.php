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
 * Hook callbacks of three plugins that provide video sources, the second of them broken, in the order they run.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook' => \mod_interactivevideo\hook\video_sources::class,
        'callback' => [\mod_interactivevideo\tests\fixtures\video_sources_callbacks::class, 'first'],
        'priority' => 300,
    ],
    [
        'hook' => \mod_interactivevideo\hook\video_sources::class,
        'callback' => [\mod_interactivevideo\tests\fixtures\video_sources_callbacks::class, 'broken'],
        'priority' => 200,
    ],
    [
        'hook' => \mod_interactivevideo\hook\video_sources::class,
        'callback' => 'mod_interactivevideo\tests\fixtures\video_sources_unloadable::register',
        'priority' => 180,
    ],
    [
        'hook' => \mod_interactivevideo\hook\video_sources::class,
        'callback' => [\mod_interactivevideo\tests\fixtures\video_sources_callbacks::class, 'disabled'],
        'priority' => 160,
    ],
    [
        'hook' => \mod_interactivevideo\hook\video_sources::class,
        'callback' => [\mod_interactivevideo\tests\fixtures\video_sources_callbacks::class, 'last'],
        'priority' => 100,
    ],
];
