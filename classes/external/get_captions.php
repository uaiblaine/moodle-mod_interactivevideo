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

namespace mod_interactivevideo\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_interactivevideo\local\videosource\captions;

/**
 * The caption tracks of an interactive video's video, and one of them as WebVTT, for an editor of the activity.
 *
 * The activity's source answers ({@see captions::read()}); a source that has no caption tracks answers none.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_captions extends external_api {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id of the interactive video'),
            'code' => new external_value(
                PARAM_ALPHANUMEXT,
                'A track\'s code, as the list names it; empty to list only',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * List the tracks, and read one.
     *
     * {@see captions::read()} enters the activity as its editor, then the activity's context is validated (a token
     * restricted to another context is refused there), and only then is the source asked anything.
     *
     * @param int $cmid Course module id.
     * @param string $code A track's code, or ''.
     * @return array
     * @throws \require_login_exception When there is no such interactive video, or the user may not enter it as staff.
     * @throws \required_capability_exception Without mod/interactivevideo:edit there.
     * @throws \moodle_exception captiontracknotfound, captiontrackunreadable, restrictedcontextexception, or the source's
     *     own refusal.
     */
    public static function execute(int $cmid, string $code = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'code' => $code]);
        return captions::read(
            (int) $params['cmid'],
            (string) $params['code'],
            static function (\context $context): void {
                self::validate_context($context);
                // The source reads its service next, which may be slow to answer: the editor's other requests must not
                // wait for it. readonlysession alone releases the session only where the site set
                // enable_read_only_sessions.
                \core\session\manager::write_close();
            }
        );
    }

    /**
     * Describe the answer.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'tracks' => new external_multiple_structure(new external_single_structure([
                'code' => new external_value(PARAM_ALPHANUMEXT, 'The track\'s code'),
                'label' => new external_value(PARAM_TEXT, 'The track\'s name, plain text'),
            ]), 'The tracks of the activity\'s video, none when its source has none to hand over'),
            'vtt' => new external_value(PARAM_RAW, 'The asked track as a WebVTT document, empty when no code was given'),
        ]);
    }
}
