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
 * AJAX script for the iframe plugin.
 *
 * @package    ivplugin_iframe
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);
require_once('../../../../config.php');
require_once($CFG->libdir . '/filelib.php');

$action = required_param('action', PARAM_TEXT);
$contextid = required_param('contextid', PARAM_INT);
$context = context::instance_by_id($contextid);

require_sesskey();
require_login();

/* Neither action reads a plugin record, so there is no object to derive a context from. Constrain
   the level of the supplied one instead and require a capability that fits it, the way the main
   ajax.php does for get_from_url. Both actions are reached only from onEditFormLoaded(), so an
   authoring capability is right here and costs no learner anything. */
if (!in_array($context->contextlevel, [CONTEXT_MODULE, CONTEXT_COURSE, CONTEXT_COURSECAT], true)) {
    throw new moodle_exception('invalidcontext');
}
require_capability('mod/interactivevideo:edit', $context);

switch ($action) {
    case 'getoembedinfo':
        $url = required_param('url', PARAM_URL);
        // Fetch through Moodle's wrapper so $CFG->curlsecurityblockedhosts and the allowed-port list
        // apply, and so the blocklist is re-checked on each redirect hop. The file_get_contents and
        // ignoresecurity pair this replaces let any editing teacher aim the server at an internal
        // address and read the response back.
        $curl = new curl();
        $curl->setHeader('Content-Type: application/json');
        $response = $curl->get($url);
        if ($curl->get_errno()) {
            throw new moodle_exception('invalidurl', 'error');
        }
        echo $response;
        break;
    case 'getproviders':
        // Absolute path: the relative one resolved against the process working directory, which is
        // not guaranteed to be this one.
        echo file_get_contents($CFG->dirroot . '/mod/interactivevideo/plugins/iframe/providers.json');
        break;
    default:
        throw new moodle_exception('invalidaction', 'error', '', $action);
        break;
}
