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

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Tests that a value the server established wins over the one the caller supplied.
 *
 * Two cases with logic of their own: the course a default is written to, and the video a VdoCipher
 * OTP is minted for.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'save_defaults_for_course')]
#[CoversMethod(\interactivevideo_util::class, 'extract_vdocipher_videoid')]
#[CoversMethod(\interactivevideo_util::class, 'is_activity_vdocipher_video')]
final class authorisation_gaps_test extends \advanced_testcase {
    /**
     * A default is written to the authorised course, whatever the payload says.
     *
     * ajax.php checks mod/interactivevideo:manage against the courseid parameter only, so a courseid
     * inside the JSON payload must not let a teacher overwrite another course's defaults.
     *
     * @return void
     */
    public function test_defaults_land_in_the_authorised_course(): void {
        global $DB;
        $this->resetAfterTest();

        $authorised = $this->getDataGenerator()->create_course();
        $victim = $this->getDataGenerator()->create_course();

        $saved = \interactivevideo_util::save_defaults_for_course([
            [
                'type' => 'richtext',
                'courseid' => (int) $victim->id,
                'content' => '<p>Injected default</p>',
                'xp' => 0,
                'displayoptions' => 'popup',
                'completiontracking' => 'manual',
                'hascompletion' => 0,
                'timestamp' => 0,
            ],
        ], (int) $authorised->id);

        $this->assertCount(1, $saved);
        $this->assertSame((int) $authorised->id, (int) $saved[0]->courseid);

        $this->assertTrue($DB->record_exists('interactivevideo_defaults', ['courseid' => $authorised->id]));
        $this->assertFalse(
            $DB->record_exists('interactivevideo_defaults', ['courseid' => $victim->id]),
            'A default was written to the course named in the payload rather than the authorised one'
        );
    }

    /**
     * Saving twice for the same course and type updates rather than duplicating.
     *
     * The control for the test above: forcing the course must not break the lookup that decides
     * between an insert and an update, or every save would pile up a new row.
     *
     * @return void
     */
    public function test_saving_the_same_type_twice_updates_in_place(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $row = [
            'type' => 'richtext',
            'courseid' => (int) $course->id,
            'content' => '<p>First</p>',
            'xp' => 0,
            'displayoptions' => 'popup',
            'completiontracking' => 'manual',
            'hascompletion' => 0,
            'timestamp' => 0,
        ];

        \interactivevideo_util::save_defaults_for_course([$row], (int) $course->id);
        $row['content'] = '<p>Second</p>';
        \interactivevideo_util::save_defaults_for_course([$row], (int) $course->id);

        $records = $DB->get_records('interactivevideo_defaults', ['courseid' => $course->id, 'type' => 'richtext']);
        $this->assertCount(1, $records);
        $this->assertSame('<p>Second</p>', reset($records)->content);
    }

    /**
     * The VdoCipher id is matched whole, not as a substring.
     *
     * Minting an OTP hands out playback rights, so get_vdocipher in ajax.php compares the requested id
     * with the whole id of the activity's video: a prefix of the real id, or an empty one, must not
     * match.
     *
     * @return void
     */
    public function test_vdocipher_id_is_extracted_whole(): void {
        $this->resetAfterTest();

        $url = 'https://www.vdocipher.com/dashboard/video/embed/abc123def456';
        $this->assertSame('abc123def456', \interactivevideo_util::extract_vdocipher_videoid($url));

        // The form without embed/, and a url with a pipe suffix, which is stripped before matching.
        $this->assertSame(
            'abc123def456',
            \interactivevideo_util::extract_vdocipher_videoid('https://www.vdocipher.com/dashboard/video/abc123def456')
        );
        $this->assertSame(
            'abc123def456',
            \interactivevideo_util::extract_vdocipher_videoid($url . '|something')
        );

        // Nothing to match against when the activity's video is not on VdoCipher, or there is none.
        $this->assertSame('', \interactivevideo_util::extract_vdocipher_videoid('https://youtu.be/abc123def456'));
        $this->assertSame('', \interactivevideo_util::extract_vdocipher_videoid(''));
    }

    /**
     * Only the activity's own whole VdoCipher id is an entitlement; a prefix, an empty id or a video
     * on another provider sends get_vdocipher to the authoring capability.
     *
     * @return void
     */
    public function test_only_the_activitys_own_vdocipher_id_is_entitled(): void {
        $url = 'https://www.vdocipher.com/dashboard/video/embed/abc123def456';
        $this->assertTrue(\interactivevideo_util::is_activity_vdocipher_video('abc123def456', $url), 'the control');
        $this->assertFalse(\interactivevideo_util::is_activity_vdocipher_video('abc123', $url), 'a prefix');
        $this->assertFalse(\interactivevideo_util::is_activity_vdocipher_video('', $url), 'an empty id');
        $this->assertFalse(\interactivevideo_util::is_activity_vdocipher_video('abc123def4567', $url), 'a longer id');
        $this->assertFalse(\interactivevideo_util::is_activity_vdocipher_video('', 'https://youtu.be/x'), 'another provider');

        // And get_vdocipher decides with it.
        global $CFG;
        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $this->assertSame(1, preg_match("/case 'get_vdocipher':(.*?)\n}/s", $ajax, $case));
        $this->assertStringContainsString(
            'if (!interactivevideo_util::is_activity_vdocipher_video($videoid, $videourl)) {' . "\n"
                . '                \\mod_interactivevideo\\local\\coursestaff::require_staff('
                . '$context, \'mod/interactivevideo:edit\');',
            $case[1]
        );
    }
}
