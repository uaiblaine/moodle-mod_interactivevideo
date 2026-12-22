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
 * A video source another plugin provides: what it is called, which URLs are its own and which module plays them.
 *
 * It is registered through {@see \mod_interactivevideo\hook\video_sources}. A source that also takes part in the
 * activity's form, save, restore and poster implements {@see activity_source}. docs/video-sources.md is the guide and
 * docs/player-interface.md describes the player.
 *
 * Patterns are regular expressions without delimiters or flags. PHP and the browser both match them, ignoring case, so
 * they use only the syntax the two share.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface source {
    /**
     * The type stored with an activity that plays this source, and its key in the videosources setting.
     *
     * It may be one of the built-in types: the source then plays the URLs it claims and the built-in player the rest.
     *
     * @return string Lower-case letters, digits and underscores, starting with a letter.
     */
    public function type(): string;

    /**
     * The source's name, as plain text.
     *
     * @return string
     */
    public function name(): string;

    /**
     * The patterns of the URLs that get this source's type. They are tried before the built-in ones.
     *
     * @return string[]
     */
    public function url_patterns(): array;

    /**
     * The patterns of the URLs this source plays with its own player.
     *
     * A URL of this type that matches none of them is played by mod_interactivevideo/player/<type>.
     *
     * @return string[]
     */
    public function claim_patterns(): array;

    /**
     * The AMD module of the player. It must belong to the plugin the source's class belongs to.
     *
     * @return string For example local_example/player.
     */
    public function player_module(): string;

    /**
     * Whether new videos can be taken from the source in a context.
     *
     * Activities that already use the source keep its player when this is false.
     *
     * @param \context $context The context of the form, or of the page.
     * @return bool
     */
    public function available(\context $context): bool;

    /**
     * Whether the source plays in a context. Where it does not, the page is not told of it.
     *
     * Other activity modules load players from this plugin too. A source that knows interactive videos alone answers
     * false for their contexts.
     *
     * @param \context $context The context of the form, or of the page.
     * @return bool
     */
    public function plays_in(\context $context): bool;
}
