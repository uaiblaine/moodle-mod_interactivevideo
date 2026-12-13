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
 * The stable address of the poster or the animated preview of an activity's video of the site's Bunny Stream library.
 *
 * Pages print this address instead of a signed one, so nothing signed is stored or cached. Each request is decided by
 * \mod_interactivevideo\local\bunnystream::poster_target(): who may see the activity's card, then the video of the
 * activity's stored URL and the course's grant. The answer is a short-lived redirect to the image's own signed address,
 * or core's generated image of the activity when there is none.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// An image answer: a debugging notice printed into it would only break the image.
define('NO_DEBUG_DISPLAY', true);

// Login is the poster rule's, asked first in bunnystream::poster_target() (interactivevideo_require_poster_access()).
// phpcs:ignore moodle.Files.RequireLogin.Missing
require(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$kind = optional_param('kind', 'thumbnail', PARAM_ALPHA);

$target = \mod_interactivevideo\local\bunnystream::poster_target($id, $kind);
\core\session\manager::write_close();

if ($target !== null) {
    // Not core's redirect(): it cleans the address through the HTML purifier and prints a page after the header.
    header('Cache-Control: private, max-age=' . $target['maxage']);
    header('Location: ' . $target['url'], true, 302);
    die;
}

header('X-Content-Type-Options: nosniff');
send_file(
    $OUTPUT->get_generated_svg_for_id($id),
    'poster.svg',
    60,
    0,
    true,
    false,
    'image/svg+xml',
    false,
    ['cacheability' => 'private']
);
