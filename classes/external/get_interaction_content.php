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
 * Class implementing WS mod_interactivevideo_get_interaction_content
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Render one interaction's content, without holding the session write lock across the render.
 *
 * This is the transport half of what core's get_fragment did for the player. That service is declared
 * in lib/db/services.php with 'ajax' => true and no 'readonlysession', and it never passes through the
 * plugin's own ajax.php, so the write_close() that frees every other player request could not reach
 * it: rendering an interaction was the last thing on the playback path still holding this user's
 * session for its whole duration, behind an H5P deploy or a filter run.
 *
 * The render itself is unchanged and still shared with the fragment callback, which stays registered
 * because other plugins may reach it. What changes is that the arguments are now three columns wide
 * instead of a whole annotation object: core's get_fragment hands the callback whatever the caller
 * posted, so the callback had to rebuild everything from the row to be safe. Here the caller can only
 * name an id, and the context that authorises the render is derived from that id rather than supplied
 * beside it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_interaction_content extends external_api {
    /**
     * Describes the parameters for mod_interactivevideo_get_interaction_content
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'id' => new external_value(PARAM_INT, 'The interactivevideo_items record id'),
            'editmode' => new external_value(
                PARAM_BOOL,
                'Whether the caller wants the draft file area; honoured only for someone who may edit here',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Render one interaction's content.
     *
     * @param int $id The interactivevideo_items record id.
     * @param bool $editmode Whether the caller asked for the draft file area.
     * @return array The rendered content.
     */
    public static function execute($id, $editmode = false) {
        global $CFG, $PAGE;

        $params = self::validate_parameters(self::execute_parameters(), [
            'id' => $id,
            'editmode' => $editmode,
        ]);

        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        /* The row decides which activity authorises the render, exactly as the fragment callback does.
           Reading it before any capability check is not a gap: nothing is returned until the checks
           below pass, and the id is the only way to learn which context to check against. */
        [$item, , $context] = \interactivevideo_util::resolve_interaction_for_render($params['id']);
        self::validate_context($context);
        require_capability('mod/interactivevideo:view', $context);

        /* Everything above reads the session; nothing below writes it. Closing here is what this class
           exists for — the render is the slow half, and holding the lock across it serialises every
           other request this learner's player makes.

           Nothing measurable is given up today: no content type in this repository or in the nineteen
           local_iv* dependants touches $SESSION inside get_content(), and the H5P path does not
           either — contenttype_h5p reaches the STATIC \core_h5p\player::display(), which only builds
           a /h5p/embed.php URL, so the deployment that queues messages in $SESSION belongs to that
           separate request.

           What it does mean is that a content type which starts writing $SESSION loses the write, and
           loses it quietly. write_close() registers check_mutated_closed_session() to report exactly
           that, but only when a session is active, and under PHPUnit there is none -- so no test can
           be made to fail on it here. A new content type arriving as a zip is the case to watch, and
           the check is to read its get_content() rather than to run anything.

           One more property this has and the declaration alone would not: write_close() marks the
           session inactive for the rest of the request, and restart_with_write_lock() early-returns
           on that, so a later function in the same core/ajax batch could not get a session back. The
           player sends one call per request, and core does the same thing in backup/externallib.php,
           so this is a note rather than a hazard -- but it is the reason not to batch this call with
           a writer. */
        \core\session\manager::write_close();

        /* Core's get_fragment brackets the callback with $OUTPUT->header() and
           start_collecting_javascript_requirements(), then returns the collected JavaScript beside
           the HTML. That is deliberately not reproduced here, and the reason it costs nothing is that
           the collected half never ran: Fragment.loadFragment resolves its promise with two values,
           and the player awaited it, which takes only the first. So no content type's JavaScript has
           ever reached the browser through this path.

           Not reproducing it buys two things back. start_collecting_javascript_requirements() throws
           unless header() was called, and core never calls the matching end_, so get_fragment cannot
           be invoked twice in one request -- which rules out ever batching two of these. And header()
           on a non-AJAX renderer advances the page state, which is what would otherwise make this
           function untestable. Any js_call_amd() a content type makes now lands in the page's own
           requirements manager and is discarded when the request ends, which is where it effectively
           went before.

           set_url is core's hack against the debug notice that reading an unset $PAGE->url raises;
           guarded so a caller that already set one keeps it. */
        if (!$PAGE->has_set_url()) {
            $PAGE->set_url('/');
        }

        return [
            'html' => \interactivevideo_util::render_interaction($item, $context, !empty($params['editmode'])),
        ];
    }

    /**
     * Describe the return structure for mod_interactivevideo_get_interaction_content
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'html' => new external_value(PARAM_RAW, 'The rendered interaction content'),
        ]);
    }
}
