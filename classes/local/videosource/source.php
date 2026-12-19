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
 * A video source provided by another plugin, registered through {@see \mod_interactivevideo\hook\video_sources}.
 *
 * Every method answers from the provider's own state. A source that implements this interface alone is called for
 * type(), name(), url_patterns(), claim_patterns(), player_module(), available() and plays_in(); the form, the save, the
 * restore and the poster are asked of a source that implements {@see activity_source}, and upload_module() of one that
 * implements {@see upload_source}, and the caption tracks of one that implements {@see caption_source}. poster() and
 * uses_embedly() are not called yet. docs/player-interface.md describes
 * the player, docs/upload-interface.md the upload panel.
 *
 * Patterns are regular expression sources without delimiters or flags, matched case-insensitively both by PHP (PCRE)
 * and by the browser (JavaScript's RegExp), so they use only the syntax the two share.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface source {
    /**
     * The stored type of an activity that plays this source, and the source's key in the videosources setting.
     *
     * @return string Lower-case letters, digits and underscores, starting with a letter.
     */
    public function type(): string;

    /**
     * The source's name in the list of video sources an administrator offers, as plain text.
     *
     * @return string
     */
    public function name(): string;

    /**
     * The patterns that give a URL this source's type, tried before the built-in list while the source is offered.
     *
     * @return string[]
     */
    public function url_patterns(): array;

    /**
     * The patterns of the URLs this source plays with its own player module.
     *
     * An activity of this type whose URL matches none of them is played by the module the activity would use
     * without this source, `mod_interactivevideo/player/<type>`.
     *
     * @return string[]
     */
    public function claim_patterns(): array;

    /**
     * The AMD module of the source's player, which must belong to the plugin the source's class belongs to.
     *
     * @return string A module id such as `local_example/iv_player`.
     */
    public function player_module(): string;

    /**
     * Whether the service can take a new video in this context.
     *
     * A source that answers false is not offered; activities that already store its type keep its player.
     *
     * @param \context $context The context a form or a detection runs in.
     * @return bool
     */
    public function available(\context $context): bool;

    /**
     * Whether the source's player plays videos in this context.
     *
     * In a context where it answers false the source takes no part: it is not offered, a page there is not told of
     * it, and its type is played by the module the activity would use without it. A source whose player and services
     * know interactive videos alone answers false for another activity module that loads players from this plugin.
     *
     * @param \context $context The page's context, or the one a detection runs in.
     * @return bool
     */
    public function plays_in(\context $context): bool;

    /**
     * Add the source's own options to the activity form.
     *
     * @param \MoodleQuickForm $mform The form.
     * @param \context $context The activity's context, or the course's while the activity does not exist.
     * @param \stdClass|null $current The stored activity, or null while it does not exist.
     * @return void
     */
    public function form_elements(\MoodleQuickForm $mform, \context $context, ?\stdClass $current): void;

    /**
     * Validate the source's part of a submitted activity form.
     *
     * @param array $data The submitted data.
     * @param \context $context The activity's context, or the course's while the activity does not exist.
     * @param \stdClass|null $current The stored activity, or null while it does not exist.
     * @return array Error messages keyed by element name, empty when there is none.
     */
    public function validate(array $data, \context $context, ?\stdClass $current): array;

    /**
     * Run before an activity of this source is saved: refuse a video the course may not use.
     *
     * @param \stdClass $data The data about to be saved.
     * @param \context $context The activity's context, or the course's while the activity does not exist.
     * @return void
     * @throws \moodle_exception When the save must not happen.
     */
    public function before_save(\stdClass $data, \context $context): void;

    /**
     * The poster of an activity of this source.
     *
     * @param \stdClass $instance The stored activity.
     * @param \cm_info $cm Its course module.
     * @return \moodle_url|null The poster's address, or null to leave the poster to the activity.
     */
    public function poster(\stdClass $instance, \cm_info $cm): ?\moodle_url;

    /**
     * Run after an activity of this source was restored or copied.
     *
     * @param \stdClass $instance The restored activity.
     * @param \context $context Its module context.
     * @return void
     */
    public function restored(\stdClass $instance, \context $context): void;

    /**
     * The ES module that drives the source's upload panel, asked of a source that implements {@see upload_source}.
     *
     * @return string|null `<component>/<path>` of a module under the source's plugin's js/esm/src, served by the import
     *     map as `@moodle/lms/<component>/<path>`; null when the source takes no uploads.
     */
    public function upload_module(): ?string;

    /**
     * Whether the source's player needs Embedly's player.js loaded in the page.
     *
     * @return bool
     */
    public function uses_embedly(): bool;
}
