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

namespace mod_interactivevideo\tests\fixtures;

use mod_interactivevideo\local\videosource\activity_source;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/video_source_fixture.php');

/**
 * A video source that takes part in the activity. It refuses a URL under /refused/ and has a poster under /managed/.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class activity_source_fixture extends video_source_fixture implements activity_source {
    /**
     * Add a marker to the form.
     *
     * @param \MoodleQuickForm $mform The form.
     * @param \context $context The course's context.
     * @param \stdClass|null $current The stored activity.
     * @return void
     */
    public function form_elements(\MoodleQuickForm $mform, \context $context, ?\stdClass $current): void {
        $this->asked('form_elements', [$context, $current]);
        $mform->addElement('html', '<div data-region="fixture-source"></div>');
    }

    /**
     * Refuse a URL under /refused/.
     *
     * @param array $data The submitted data.
     * @param \context $context The course's context.
     * @param \stdClass|null $current The stored activity.
     * @return array
     */
    public function validate(array $data, \context $context, ?\stdClass $current): array {
        $this->asked('validate', [$data, $context, $current]);
        return strpos($data['videourl'], '/refused/') ? ['videourl' => 'Refused by the fixture'] : [];
    }

    /**
     * Refuse a URL under /refused/.
     *
     * @param \stdClass $data The activity.
     * @param \context $context The course's context.
     * @param \stdClass|null $current The stored activity.
     * @param int $userid The user saving.
     * @return void
     */
    public function before_save(\stdClass $data, \context $context, ?\stdClass $current, int $userid): void {
        $this->asked('before_save', [clone $data, $context, $current, $userid]);
        if (strpos($data->videourl, '/refused/')) {
            throw new \moodle_exception('invalidvideourl', 'mod_interactivevideo');
        }
    }

    /**
     * Try to change the row, which must not reach the database.
     *
     * @param \stdClass $instance The row.
     * @param \context $context The course's context.
     * @param int $userid The user restoring.
     * @param string $restoreid The restore.
     * @return void
     */
    public function restored(\stdClass $instance, \context $context, int $userid, string $restoreid): void {
        $this->asked('restored', [clone $instance, $context, $userid, $restoreid]);
        $instance->videourl = 'https://videos.example.test/managed/changed';
    }

    /**
     * An image for a URL under /managed/.
     *
     * @param int $cmid The course module id.
     * @param string $videourl The stored URL.
     * @param string $kind What the image is for.
     * @return \moodle_url|null
     */
    public function image_url(int $cmid, string $videourl, string $kind): ?\moodle_url {
        $this->asked('image_url', [$cmid, $videourl, $kind]);
        if (!strpos($videourl, '/managed/')) {
            return null;
        }
        return new \moodle_url('/fixture/image.php', ['id' => $cmid, 'kind' => $kind]);
    }
}
