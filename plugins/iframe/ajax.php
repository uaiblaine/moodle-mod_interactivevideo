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
// Core's setup sends a JSON content type for every AJAX_SCRIPT; nosniff keeps the browser to it.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
}
$action = required_param('action', PARAM_TEXT);
$contextid = required_param('contextid', PARAM_INT);
$context = context::instance_by_id($contextid);

require_sesskey();
require_login();

/* Neither action reads a plugin record, so there is no object to derive a context from. The level of
   the supplied one is constrained instead (a module, a course or a category), its activity or course is
   entered, and the authoring capability is asked through the staff rule, the way the main ajax.php does
   for get_from_url. Both actions are called only from the edit form (utils.js setupEditForm()). */
\mod_interactivevideo\local\coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:edit');
// Neither action writes the session, and a provider that is slow to answer would keep the author's other requests waiting.
\core\session\manager::write_close();

switch ($action) {
    case 'getoembedinfo':
        $url = required_param('url', PARAM_URL);
        // Only the oEmbed endpoints named in providers.json may be fetched, through Moodle's curl
        // wrapper, so $CFG->curlsecurityblockedhosts and the allowed-port list apply on top of the
        // allowlist.
        $response = \mod_interactivevideo\local\remote_fetcher::fetch(
            $url,
            \mod_interactivevideo\local\remote_fetcher::get_oembed_provider_hosts()
        );
        // The editor stores the answer's html as the interaction's embed code, so what runs script goes here.
        echo \mod_interactivevideo\local\oembed_html::clean_response($response);
        break;
    case 'getproviders':
        // Absolute path: a relative one resolves against the process working directory, which need not
        // be this script's directory.
        echo file_get_contents($CFG->dirroot . '/mod/interactivevideo/plugins/iframe/providers.json');
        break;
    default:
        throw new moodle_exception('invalidaction', 'error', '', $action);
        break;
}
