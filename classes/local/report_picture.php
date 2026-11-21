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
 * The facts a report row needs for its participant picture, without the picture's markup.
 *
 * The client-side report sends every learner of the course at once, and rendering core's user_picture
 * for each of them is most of the cost of that request. The rows carry these fields instead, and the
 * report's JavaScript builds the markup core would have rendered: amd/src/report_picture.js, which must
 * stay in step with this class and with {@see \core_renderer::render_user_picture()}.
 *
 * Fields set on a row:
 * - pictureurl: the image core would draw, from {@see \user_picture::get_url()}; absent when core
 *   draws the user's initials instead.
 * - picturedefault: true when that image stands in for a user without a picture of their own
 *   (core's defaultuserpic class); absent otherwise.
 * - initials: the initials core would draw; absent when there is a pictureurl.
 * - picturename: the name shown beside the picture, only when it differs from the row's fullname
 *   (core renders it with the viewer's moodle/site:viewfullnames, the row's fullname without).
 *
 * The user table's picture and contextid columns are removed from the row: the client sets picture
 * to the markup, which is the shape the row had when the server rendered it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_picture {
    /** @var \moodle_page The page the pictures are drawn for. */
    private $page;

    /** @var \renderer_base The renderer core's picture URLs resolve their default image with. */
    private $output;

    /** @var bool Whether the viewer sees full names in the alternative format. */
    private $canviewfullnames;

    /** @var bool Whether a user without a picture is drawn as initials rather than as an image. */
    private $initialsfornopicture;

    /** @var array The name fields whose first letters make the initials, in display order. */
    private $initialfields;

    /**
     * Read once what core reads again for every picture.
     *
     * @param \moodle_page $page The page the pictures are drawn for, with its context set.
     * @param \context_module $context The activity's context, where the viewer's full-name capability is read: the
     *     page's is the course's on the client-side report and the module's on the server-side one.
     */
    public function __construct(\moodle_page $page, \context_module $context) {
        global $CFG;
        $this->page = $page;
        // The page's renderer, not $OUTPUT, which is still the bootstrap renderer until something prints.
        $this->output = $page->get_renderer('core');
        $this->canviewfullnames = has_capability('moodle/site:viewfullnames', $context);
        // The condition render_user_picture() draws initials under.
        $this->initialsfornopicture = empty($CFG->enablegravatar) && !defined('BEHAT_SITE_RUNNING');

        // The name format does not change between users: \core_user::get_initials() derives it per call.
        $fields = order_in_string(\core_user\fields::get_name_fields(), \core_user::get_dummy_fullname());
        if (count($fields) >= 2) {
            $fields = [reset($fields), end($fields)];
        }
        $this->initialfields = $fields;
    }

    /**
     * Replace a user row's picture columns with the picture fields described on the class.
     *
     * @param \stdClass $user A row with the user picture fields, contextid among them when known.
     * @param string $fullname The row's fullname, as fullname($user) returns it.
     * @return void
     */
    public function add_to(\stdClass $user, string $fullname): void {
        if ($user->picture == 0 && $this->initialsfornopicture) {
            $user->initials = $this->initials($user);
        } else {
            $user->pictureurl = (new \user_picture($user))->get_url($this->page, $this->output)->out(false);
            if ($user->picture == 0) {
                $user->picturedefault = true;
            }
        }

        if ($this->canviewfullnames) {
            $picturename = fullname($user, true);
            if ($picturename !== $fullname) {
                $user->picturename = $picturename;
            }
        }

        unset($user->picture, $user->contextid);
    }

    /**
     * The initials of a user, as {@see \core_user::get_initials()} returns them.
     *
     * @param \stdClass $user The user.
     * @return string
     */
    private function initials(\stdClass $user): string {
        $initials = '';
        foreach ($this->initialfields as $field) {
            if (!empty($user->$field)) {
                $initials .= mb_substr($user->$field, 0, 1);
            }
        }
        return $initials;
    }
}
