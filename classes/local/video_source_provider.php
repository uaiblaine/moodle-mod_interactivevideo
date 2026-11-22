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

namespace mod_interactivevideo\local;

/**
 * The videos a module plays to its learners, which decide what provider lookups a learner may ask for in its context.
 *
 * The players of this plugin are shared: another module (mod_flexbook) loads them on its own pages, and they post that
 * module's context to ajax.php's get_from_url action. {@see metadata_lookup::sources_for()} looks for a class named
 * `\mod_<modname>\local\video_sources` implementing this interface; when it finds one, a caller who is not authoring in
 * that context gets a lookup only for the URLs the players build from the videos it lists. A module that implements
 * nothing keeps the bounded fallback described on {@see metadata_lookup}.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface video_source_provider {
    /**
     * Every video a learner of this course module may be shown, as the stored player type and the stored video URL.
     *
     * Read from what the module stored, never from the request: this list is what the lookup is checked against.
     *
     * @param \stdClass $cm The course module row, with modname (as get_coursemodule_from_id() returns it).
     * @return array A list of ['type' => player type (the name of a module under amd/src/player), 'url' => video URL].
     */
    public static function videos_for_cm(\stdClass $cm): array;
}
