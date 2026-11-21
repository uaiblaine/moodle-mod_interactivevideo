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

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

/**
 * Tests for how the file areas are served: which are refused outright and which are sent as an attachment.
 *
 * PHPUnit runs the CLI, where header() output cannot be read back, so the disposition decision is a function of its
 * own that is tested on the mimetypes real stored files carry, and a source check pins that interactivevideo_pluginfile()
 * passes its result to send_stored_file(). What is refused outright is read from the exception.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_pluginfile')]
#[CoversFunction('interactivevideo_pluginfile_forcedownload')]
final class pluginfile_disposition_test extends \advanced_testcase {
    /**
     * A real activity, with a student enrolled and logged in.
     *
     * @return \stdClass The activity, with its student as the property student.
     */
    private function activity_with_student(): \stdClass {
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
        ]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $instance->student = $student;
        return $instance;
    }

    /**
     * Store a file in one of the activity's areas.
     *
     * @param \stdClass $instance The activity.
     * @param string $filearea The area.
     * @param int $itemid The item id.
     * @param string $filepath The folder, with both slashes.
     * @param string $filename The file name; its extension decides the mimetype.
     * @return \stored_file
     */
    private function store(\stdClass $instance, string $filearea, int $itemid, string $filepath, string $filename): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance((int) $instance->cmid)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => $filepath,
            'filename' => $filename,
        ], 'bytes of ' . $filename);
    }

    /**
     * Request the stored file the way core would after resolving the module from the URL.
     *
     * @param \stdClass $instance The activity.
     * @param string $filearea The area.
     * @param array $args The path after the area: item id, folders, file name.
     * @return void A refusal throws.
     */
    private function request(\stdClass $instance, string $filearea, array $args): void {
        global $DB;
        $course = $DB->get_record('course', ['id' => $instance->course], '*', MUST_EXIST);
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance((int) $instance->cmid);

        // An ETag match makes a served file a 304, which returns before any output.
        $itemid = (int) $args[0];
        $filename = (string) end($args);
        $folders = array_slice($args, 1, -1);
        $filepath = $folders ? '/' . implode('/', $folders) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'mod_interactivevideo', $filearea, $itemid, $filepath, $filename);
        $_SERVER['HTTP_IF_NONE_MATCH'] = $file ? '"' . $file->get_contenthash() . '"' : '';
        try {
            @interactivevideo_pluginfile($course, $cm, $context, $filearea, $args, false, ['dontdie' => true]);
        } finally {
            unset($_SERVER['HTTP_IF_NONE_MATCH']);
        }
    }

    /**
     * Whether a request is refused as not found.
     *
     * @param \stdClass $instance The activity.
     * @param string $filearea The area.
     * @param array $args The path after the area.
     * @return bool
     */
    private function is_not_found(\stdClass $instance, string $filearea, array $args): bool {
        try {
            $this->request($instance, $filearea, $args);
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', $e->errorcode);
            return true;
        }
        return false;
    }

    /**
     * Files, by area and name, with whether the area sends them as an attachment.
     *
     * @return array
     */
    public static function dispositions(): array {
        return [
            'learner html in text1' => ['text1', 'answer.html', true],
            'learner html in attachments' => ['attachments', 'answer.html', true],
            'learner pdf in attachments' => ['attachments', 'answer.pdf', true],
            'learner image in text2' => ['text2', 'answer.png', true],
            'html in the public area' => ['public', 'page.html', true],
            'office file in the public area' => ['public', 'slides.pptx', true],
            'html in content is framed on purpose' => ['content', 'page.html', false],
            'html in the video area' => ['video', 'page.html', true],
            'svg in the video area' => ['video', 'page.svg', true],
            'video in the video area' => ['video', 'lesson.mp4', false],
            'audio in the video area' => ['video', 'lesson.mp3', false],
            'image in the poster area' => ['posterimage', 'poster.png', false],
        ];
    }

    /**
     * The mimetype a real stored file carries decides the disposition.
     *
     * @param string $filearea The area.
     * @param string $filename The file name.
     * @param bool $expected Whether it is sent as an attachment.
     * @return void
     */
    #[DataProvider('dispositions')]
    public function test_the_disposition_of_a_stored_file(string $filearea, string $filename, bool $expected): void {
        $this->resetAfterTest();
        $instance = $this->activity_with_student();
        $file = $this->store($instance, $filearea, 7, '/', $filename);

        $this->assertSame($expected, interactivevideo_pluginfile_forcedownload($filearea, $file->get_mimetype()), $filename);
    }

    /**
     * Interactivevideo_pluginfile() hands the decision to send_stored_file(); the CLI cannot read the header back.
     *
     * @return void
     */
    public function test_pluginfile_passes_the_decision_to_the_sender(): void {
        $function = new \ReflectionFunction('interactivevideo_pluginfile');
        $lines = file($function->getFileName());
        $source = implode('', array_slice(
            $lines,
            $function->getStartLine() - 1,
            $function->getEndLine() - $function->getStartLine() + 1
        ));

        $this->assertStringContainsString(
            '$forcedownload = $forcedownload || interactivevideo_pluginfile_forcedownload($filearea, $file->get_mimetype());',
            $source
        );
        $this->assertMatchesRegularExpression(
            '~\$forcedownload = [^\n]+\n\s+send_stored_file\(\$file, 0, 0, \$forcedownload,~',
            $source
        );
    }

    /**
     * The transient import area is not served; the same file in the content area is.
     *
     * @return void
     */
    public function test_the_unpacked_area_is_not_served(): void {
        $this->resetAfterTest();
        $instance = $this->activity_with_student();
        $this->store($instance, 'unpacked', 5, '/', 'annotations.json');
        $this->store($instance, 'content', 5, '/', 'annotations.json');

        $this->assertTrue($this->is_not_found($instance, 'unpacked', [5, 'annotations.json']));
        $this->assertFalse($this->is_not_found($instance, 'content', [5, 'annotations.json']), 'Control: served from content');
    }

    /**
     * A folder is not a file; the file inside it is.
     *
     * @return void
     */
    public function test_a_directory_is_not_served(): void {
        $this->resetAfterTest();
        $instance = $this->activity_with_student();
        $this->store($instance, 'content', 5, '/sub/', 'page.txt');

        $this->assertTrue($this->is_not_found($instance, 'content', [5, 'sub', '.']));
        $this->assertFalse($this->is_not_found($instance, 'content', [5, 'sub', 'page.txt']), 'Control: the file in the folder');
    }
}
