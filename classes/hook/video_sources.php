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

namespace mod_interactivevideo\hook;

use mod_interactivevideo\local\videosource\source;

/**
 * Dispatched to collect the video sources that other plugins provide to the interactive video activity.
 *
 * A plugin registers a callback for it in its db/hooks.php and calls {@see self::add_source()} once per source. What
 * the registry then admits and offers is {@see \mod_interactivevideo\local\videosource\registry}'s decision.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\core\attribute\label('Collects the video sources that other plugins provide to the interactive video activity')]
#[\core\attribute\tags('interactivevideo')]
final class video_sources {
    /** @var source[] The sources added so far, in the order the callbacks ran. */
    private array $sources = [];

    /**
     * Add a video source.
     *
     * @param source $source The source.
     * @return void
     */
    public function add_source(source $source): void {
        $this->sources[] = $source;
    }

    /**
     * The sources the callbacks added, unvalidated.
     *
     * @return source[]
     */
    public function get_sources(): array {
        return $this->sources;
    }
}
