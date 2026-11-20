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
 * Bootstrap major version marker for pages that render the plugin's markup.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * Tells the stylesheet which Bootstrap major version the current site runs.
 *
 * Moodle 4.5 ships Bootstrap 4 and 5.0+ ship Bootstrap 5. The plugin's markup uses only the
 * BS5 name `visually-hidden`, because 5.x's SCSS deprecation check fails a page that renders
 * BS4's `sr-only`; 4.5's forward bridge (theme/boost/scss/moodle/bs5-bridge.scss) does not
 * define `visually-hidden`, so styles.css polyfills it behind a body class only 4.5 receives.
 * The gate keeps 5.x on core's own definition alone.
 *
 * `$plugin->supported` no longer includes 4.5, so no supported site receives the class. This
 * class, its hook registration, the polyfill block in styles.css and the polyfill arm of
 * tests/bootstrap_compat_test.php can be removed together.
 *
 * The marker goes on every page, not only the activity's: the cards render on course pages and
 * the player opens in a modal over them. {@see \mod_interactivevideo\hook_callbacks::mark_bootstrap_version()}
 */
class bootstrap {
    /** @var string Body class added on sites running Bootstrap 4 (Moodle 4.5). */
    public const BODY_CLASS_BS4 = 'mod-interactivevideo-bs4';

    /** @var int First Moodle branch that ships Bootstrap 5. */
    private const FIRST_BS5_BRANCH = 500;

    /**
     * Whether the current site runs Bootstrap 4 rather than Bootstrap 5.
     *
     * `$CFG->branch` is unset during the initial install; no plugin markup renders then, so an
     * unknown branch reads as Bootstrap 5 and adds nothing.
     *
     * @return bool True on Moodle 4.5, false from Moodle 5.0 on.
     */
    public static function is_bs4(): bool {
        global $CFG;

        $branch = (int) ($CFG->branch ?? 0);
        return $branch > 0 && $branch < self::FIRST_BS5_BRANCH;
    }

    /**
     * Adds the Bootstrap 4 marker to the page when the site needs the polyfill.
     *
     * Must run before the header starts printing, which is when moodle_page stops accepting
     * body classes.
     *
     * @param \moodle_page $page The page about to print its header.
     * @return void
     */
    public static function mark_page(\moodle_page $page): void {
        if (self::is_bs4()) {
            $page->add_body_class(self::BODY_CLASS_BS4);
        }
    }
}
