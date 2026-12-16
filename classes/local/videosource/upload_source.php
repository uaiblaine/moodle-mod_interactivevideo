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

namespace mod_interactivevideo\local\videosource;

/**
 * A video source that takes the activity form's uploads: its panel stands where this plugin's own would.
 *
 * Called through {@see upload} alone, for the source the uploaddestination setting names, while the administrator ticks
 * it in videosources and it says it is available in the course. Its upload_module() names the ES module that drives the
 * panel; docs/upload-interface.md describes what that module is handed and what it hands back. Who may open the panel is
 * decided before the source is asked, by {@see activity::require_add()} or {@see activity::require_edit()}; the upload
 * itself goes through the source's own services, which decide again.
 *
 * A provider that supports versions of this plugin from before this interface registers it only where
 * interface_exists() finds it. While the source registered for a type does not implement it, the activity keeps the
 * upload path it had for that type.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface upload_source extends activity_source {
    /**
     * The upload panel, as a row of the activity form.
     *
     * The panel's root is an element with data-region="interactivevideo-upload", the element the upload module is
     * given. Nothing in it carries a name, so nothing in it is submitted: the module puts the chosen video into the
     * form's own fields through the callbacks it is handed.
     *
     * @param \context_course $context The activity's course, which the current user may add to or edit in.
     * @return string The HTML.
     */
    public function upload_panel(\context_course $context): string;
}
