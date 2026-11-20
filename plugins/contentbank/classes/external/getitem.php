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
 * Class implementing WS ivplugin_contentbank_getitem
 *
 * @package    ivplugin_contentbank
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace ivplugin_contentbank\external;

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_api;
use core_external\external_value;

/**
 * Implementation of web service ivplugin_contentbank_getitem
 *
 * @package    ivplugin_contentbank
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class getitem extends external_api {
    /**
     * Describes the parameters for ivplugin_contentbank_getitem
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'id' => new external_value(PARAM_INT, 'Content bank item id'),
            'contextid' => new external_value(PARAM_INT, 'Deprecated and ignored; the item is read from its own context'),
        ]);
    }

    /**
     * Implementation of web service ivplugin_contentbank_getitem
     *
     * Authorisation comes from the item, which core resolves by id with no context predicate: its own
     * context carries the capability check, is_view_allowed() is honoured as core's contentbank/view.php
     * does, and the same context renders it. The contextid parameter is kept for existing callers and
     * ignored. {@see \ivplugin_contentbank\main::get_item_context()}
     *
     * @param int $id Content bank item id
     * @param int $contextid Ignored. Authorisation is derived from the item being read.
     * @return array
     */
    public static function execute($id, $contextid) {
        // Parameter validation.
        $params = self::validate_parameters(self::execute_parameters(), [
            'id' => $id,
            'contextid' => $contextid,
        ]);

        require_login();

        // Perform security checks in the item's own context, not in the one the caller named.
        [$content, $context] = \ivplugin_contentbank\main::get_item_context($params['id']);
        self::validate_context($context);
        \ivplugin_contentbank\main::require_view_access($content);

        $item = \ivplugin_contentbank\main::get_contentbank_content($params['id'], $context->id);
        return [
            'item' => $item,
        ];
    }

    /**
     * Describe the return structure for ivplugin_contentbank_getitem
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'item' => new external_value(PARAM_RAW, 'The content of the content bank item'),
        ]);
    }
}
