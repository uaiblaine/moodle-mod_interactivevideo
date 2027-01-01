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
 * The theme the player page forces, given the forcetheme its URL names.
 *
 * Core lets a URL choose the theme only when $CFG->allowthemechangeonurl is on. A theme the URL names
 * is honoured on the same terms, or when it is the theme the activity itself is configured to force,
 * or when it is boost, and only when it is installed; anything else is ignored and the page keeps its
 * normal theme.
 *
 * Boost is the exception because format_mtube opens activities in an iframe with forcetheme=boost when
 * its course option "Force Boost theme" is on (its amd main.js and features/preview_embed.js), and that
 * has to keep working on a site that does not allow a theme in the URL. Boost is core's base theme, which
 * every other core theme builds on, so letting any link ask for it chooses nothing an author could not.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class url_theme {
    /** @var string The theme any URL may ask for, the one format_mtube's "Force Boost theme" sends. */
    const BASE_THEME = 'boost';

    /**
     * The theme to force on the page: the requested one when it may be honoured, else the activity's.
     *
     * @param string $requested The theme the URL names, '' when it names none.
     * @param string $activitytheme The theme the activity's display options force, '' when they force none.
     * @return string The theme to force, '' for none.
     */
    public static function page_theme(string $requested, string $activitytheme): string {
        global $CFG;
        if (
            $requested !== ''
            && array_key_exists($requested, \core_component::get_plugin_list('theme'))
            && (!empty($CFG->allowthemechangeonurl) || $requested === $activitytheme || $requested === self::BASE_THEME)
        ) {
            return $requested;
        }
        // The activity's theme is a stored name: it is forced only while it is an installed theme.
        return array_key_exists($activitytheme, \core_component::get_plugin_list('theme')) ? $activitytheme : '';
    }
}
