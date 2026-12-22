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

namespace mod_interactivevideo\tests\fixtures;

use mod_interactivevideo\hook\video_sources;

/**
 * Callbacks of the video sources hook, as three plugins would register them: see video_sources_hooks.php.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class video_sources_callbacks {
    /**
     * The first plugin: adds a source.
     *
     * @param video_sources $hook The hook.
     * @return void
     */
    public static function first(video_sources $hook): void {
        $hook->add_source(new videosource_fixture(type: 'firsttube'));
    }

    /**
     * The second plugin: fails once it has added a source.
     *
     * @param video_sources $hook The hook.
     * @return void
     */
    public static function broken(video_sources $hook): void {
        $hook->add_source(new videosource_fixture(type: 'brokentube'));
        throw new \Error('The fixture plugin is broken');
    }

    /**
     * A plugin whose callback the site turns off: adds a source when asked all the same.
     *
     * @param video_sources $hook The hook.
     * @return void
     */
    public static function disabled(video_sources $hook): void {
        $hook->add_source(new videosource_fixture(type: 'disabledtube'));
    }

    /**
     * The third plugin: adds a source.
     *
     * @param video_sources $hook The hook.
     * @return void
     */
    public static function last(video_sources $hook): void {
        $hook->add_source(new videosource_fixture(type: 'lasttube'));
    }
}
