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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/fixtures/fake_caption_probe.php');

use mod_interactivevideo\local\video\embedded_captions;
use mod_interactivevideo\tests\fixtures\fake_caption_probe;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * Serving the captions extracted from an activity's video: to whoever may view the activity, and only the activity's own.
 *
 * A served file returns from send_stored_file() (dontdie, answered as a 304 because the request carries its ETag, so
 * nothing is written to the output); a refusal throws, as pluginfile_test explains.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_pluginfile')]
#[CoversFunction('interactivevideo_embedded_captions_file')]
final class embedded_captions_pluginfile_test extends \advanced_testcase {
    /**
     * An activity in a course whose video area holds the given bytes.
     *
     * @param \stdClass $course The course.
     * @param string $bytes The video.
     * @return array The activity and its video.
     */
    private function activity(\stdClass $course, string $bytes): array {
        $this->setAdminUser();
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
        ]);
        $video = get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance((int) $instance->cmid)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'video',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'lesson.mp4',
        ], $bytes);
        return [$instance, $video];
    }

    /**
     * Ask for a caption track the way core would after resolving the module from the URL.
     *
     * @param \stdClass $instance The activity.
     * @param array $args The path after the file area.
     * @return void A refusal throws.
     */
    private function request(\stdClass $instance, array $args): void {
        global $DB;
        $course = $DB->get_record('course', ['id' => $instance->course], '*', MUST_EXIST);
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance((int) $instance->cmid);
        $file = interactivevideo_embedded_captions_file($context, $args);
        $_SERVER['HTTP_IF_NONE_MATCH'] = $file ? '"' . $file->get_contenthash() . '"' : '';
        try {
            @interactivevideo_pluginfile($course, $cm, $context, embedded_captions::FILEAREA, $args, false, ['dontdie' => true]);
        } finally {
            unset($_SERVER['HTTP_IF_NONE_MATCH']);
        }
    }

    /**
     * A learner of the course reaches the track of the activity's video; a user outside the course is refused; a stream the
     * video does not have is not found.
     *
     * @return void
     */
    public function test_who_reaches_the_track(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$instance, $video] = $this->activity($course, 'captioned bytes');
        (new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'))))
            ->extract($video->get_contenthash(), '/f');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $stranger = $this->getDataGenerator()->create_user();

        $this->setUser($student);
        $this->request($instance, ['1.vtt']);
        $this->addToAssertionCount(1);

        $this->setUser($stranger);
        try {
            $this->request($instance, ['1.vtt']);
            $this->fail('a user outside the course read the captions');
        } catch (\moodle_exception $e) {
            // Refused by require_login(), which sends a stranger to the enrolment page (a redirect under PHPUnit).
            $this->assertNotSame('filenotfound', $e->errorcode);
        }

        $this->setUser($student);
        try {
            $this->request($instance, ['7.vtt']);
            $this->fail('a stream the video does not have was served');
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', $e->errorcode);
        }
    }

    /**
     * Viewing the activity is a capability of its own: a learner enrolled in the course, whose role may not view this
     * activity, is refused the track by the capability check (require_login() lets an enrolled learner through).
     *
     * @return void
     */
    public function test_the_view_capability_is_required(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$instance, $video] = $this->activity($course, 'captioned bytes');
        (new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'))))
            ->extract($video->get_contenthash(), '/f');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $context = \context_module::instance((int) $instance->cmid);

        $this->setUser($student);
        $this->request($instance, ['1.vtt']);
        $this->addToAssertionCount(1);

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/interactivevideo:view', CAP_PROHIBIT, $roleid, $context->id, true);
        $context->mark_dirty();
        try {
            $this->request($instance, ['1.vtt']);
            $this->fail('a learner who may not view the activity read its captions');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
    }

    /**
     * The video is the activity's own: a path cannot name another activity's video, by its content hash or otherwise, and
     * an activity without captions serves none, whatever another one has.
     *
     * @return void
     */
    public function test_only_the_activitys_own_captions(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$captioned, $video] = $this->activity($course, 'captioned bytes');
        [$plain] = $this->activity($course, 'plain bytes');
        (new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'))))
            ->extract($video->get_contenthash(), '/f');
        $hash = $video->get_contenthash();
        $plaincontext = \context_module::instance((int) $plain->cmid);
        $captionedcontext = \context_module::instance((int) $captioned->cmid);

        $this->assertNotNull(interactivevideo_embedded_captions_file($captionedcontext, ['1.vtt']), 'the control');
        $this->assertNull(interactivevideo_embedded_captions_file($plaincontext, ['1.vtt']));
        $this->assertNull(interactivevideo_embedded_captions_file($plaincontext, [$hash, '1.vtt']));
        $this->assertNull(interactivevideo_embedded_captions_file($plaincontext, ['..', $hash, '1-por.vtt']));
        $this->assertNull(interactivevideo_embedded_captions_file($captionedcontext, ['1-por.vtt']));
        $this->assertNull(interactivevideo_embedded_captions_file($captionedcontext, ['1.vtt', 'more']));

        $this->setAdminUser();
        try {
            $this->request($plain, ['1.vtt']);
            $this->fail('another activity\'s captions were served');
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', $e->errorcode);
        }
    }
}
