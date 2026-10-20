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
 * The two payloads the interaction editor would otherwise ask ajax.php for, embedded in its page.
 *
 * The editor used to send get_items and get_all_contenttypes only once the video player was ready,
 * seconds after the page had arrived. interactions.php already runs in a request that knows both, so
 * it prints them and editannotation.js reads them at init; the ajax actions stay as the fallback.
 *
 * Each payload is what the matching ajax action returns to the same user, behind the same capability
 * check, and nothing more: {@see build()} must stay in step with the 'get_items' and
 * 'get_all_contenttypes' cases of ajax.php.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class editor_initial_data {
    /** @var string Id of the element holding the interactions. */
    public const ITEMS_ID = 'iveditinititems';

    /** @var string Id of the element holding the content types. */
    public const CONTENTTYPES_ID = 'iveditinitcontenttypes';

    /**
     * The interactions and the content types, as the ajax actions would return them to the current user.
     *
     * Null when the user may not view the activity: ajax.php refuses both actions then, and the page
     * prints nothing, so the editor falls back to asking and gets the same refusal it always did.
     *
     * @param int $instanceid The interactivevideo instance id, which ajax.php receives as 'id'.
     * @param \context_module $context The activity's module context.
     * @return array|null Keys 'items' (list of rows) and 'contenttypes' (list of descriptors), or null.
     */
    public static function build(int $instanceid, \context_module $context): ?array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        // Both actions require exactly this, in the activity's context.
        if (!has_capability('mod/interactivevideo:view', $context)) {
            return null;
        }
        return [
            // The 'get_items' action.
            'items' => \interactivevideo_util::get_items_for_viewer($instanceid, $context),
            // The 'get_all_contenttypes' action, as the editor calls it: without fromview.
            'contenttypes' => \interactivevideo_util::get_all_activitytypes(0),
        ];
    }

    /**
     * Encode a payload so that it cannot close the element it is printed in.
     *
     * The flags view.php uses for its own inline payloads: whatever an author put in an interaction,
     * no '<', '>', '&', quote or apostrophe survives as itself, so the JSON is safe inside a textarea.
     *
     * @param mixed $value The payload.
     * @return string The JSON text.
     */
    public static function encode($value): string {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /**
     * The markup interactions.php prints: one hidden textarea per payload, or nothing.
     *
     * @param array|null $data What {@see build()} returned.
     * @return string HTML.
     */
    public static function html(?array $data): string {
        if ($data === null) {
            return '';
        }
        return '<textarea id="' . self::ITEMS_ID . '" style="display: none;">'
            . self::encode($data['items']) . '</textarea>'
            . '<textarea id="' . self::CONTENTTYPES_ID . '" style="display: none;">'
            . self::encode($data['contenttypes']) . '</textarea>';
    }
}
