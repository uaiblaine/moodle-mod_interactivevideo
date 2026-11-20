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
 * Download the HandBrake presets of the video standard in force, built from the rules on every request.
 *
 * The rules are site configuration that the upload panel already shows to whoever opens it, so any logged-in user
 * other than the guest may fetch them. With row the file holds that row's preset only; a name no producible row
 * carries gives an empty preset list rather than an error, since HandBrake reports that itself.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_interactivevideo\local\video\handbrake_preset;
use mod_interactivevideo\local\video\rule_set;

$rowname = optional_param('row', '', PARAM_TEXT);

require_login(null, false);
if (isguestuser()) {
    throw new \require_login_exception('guestsarenotallowed');
}

$rules = rule_set::load();
$site = format_string($SITE->shortname, true, ['context' => \context_system::instance(), 'escape' => false]);
$package = handbrake_preset::package($rules, $site, $rowname === '' ? null : $rowname);

$stem = get_string('handbrakepresetsfile', 'mod_interactivevideo');
$suffix = $rowname === '' ? '' : '-' . $rowname;
$filename = clean_param($stem . $suffix . '-r' . $rules->revision . '.json', PARAM_FILE);

// Keep 22.0 and -1.0 written as HandBrake's own exports write them.
$json = json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
send_file($json, $filename, 0, 0, true, true, 'application/json');
