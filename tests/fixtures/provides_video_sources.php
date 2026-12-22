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
use mod_interactivevideo\local\videosource\source;

/**
 * Registers video sources in a test the way installed plugins do, through the hook.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait provides_video_sources {
    /**
     * Skip the test before Moodle 4.4, where there are no video sources.
     *
     * @return void
     */
    private function skip_without_video_sources(): void {
        if (!class_exists('\\core\\hook\\output\\before_footer_html_generation')) {
            $this->markTestSkipped('Video sources of other plugins need Moodle 4.4.');
        }
    }

    /**
     * Register these sources, and no other. Skips the test before Moodle 4.4, where there are no video sources.
     *
     * @param source ...$sources The sources.
     * @return void
     */
    private function provide(source ...$sources): void {
        $this->skip_without_video_sources();
        $this->redirectHook(video_sources::class, function (video_sources $hook) use ($sources): void {
            foreach ($sources as $source) {
                $hook->add_source($source);
            }
        });
    }
}
