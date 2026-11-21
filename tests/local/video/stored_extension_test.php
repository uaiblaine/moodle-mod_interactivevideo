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

namespace mod_interactivevideo\local\video;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/video_upload_fixtures.php');
require_once(__DIR__ . '/../../fixtures/fake_ffprobe.php');

use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A finalised upload is stored with the extension of the container the server measured, not the uploader's.
 *
 * The stored file's mimetype follows its extension, so a file named page.html would otherwise be served as HTML. None of
 * these tests needs the ffprobe binary: the measured runs use a fake, and the unchecked one has none on purpose.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_finaliser::class)]
final class stored_extension_test extends \advanced_testcase {
    use video_upload_fixtures;

    /**
     * Finalise a session whose file the uploader named, and return the stored draft file's name and mimetype.
     *
     * @param string $filename The uploader's file name.
     * @param fake_ffprobe $probe The measurer.
     * @return array The stored name and mimetype.
     */
    private function finalise_named(string $filename, fake_ffprobe $probe): array {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $row = $this->received_session($teacher, $course, 'bytes of ' . $filename);
        $DB->set_field(upload_session::TABLE, 'filename', $filename, ['id' => $row->id]);

        $this->assertSame(upload_session::STATE_READY, (new upload_finaliser($probe))->finalise((int) $row->id));
        $row = upload_session::get((int) $row->id);
        $files = get_file_storage()->get_area_files(
            \context_user::instance((int) $teacher->id)->id,
            'user',
            'draft',
            (int) $row->draftitemid,
            'id',
            false
        );
        $file = reset($files);
        return [$file->get_filename(), $file->get_mimetype()];
    }

    /**
     * An MP4 named page.html is stored as page.mp4, a video; the control is an MP4 named lesson.mp4, kept as it is.
     *
     * @return void
     */
    public function test_a_measured_file_takes_the_containers_extension(): void {
        $probe = new fake_ffprobe(fake_ffprobe::measurement(['container' => 'mp4']));
        $this->assertSame(['page.mp4', 'video/mp4'], $this->finalise_named('page.html', $probe));
        $this->assertSame('lesson.mp4', $this->finalise_named('lesson.mp4', $probe)[0]);
    }

    /**
     * Without ffprobe nothing was measured, so the uploader's name is kept, as before.
     *
     * @return void
     */
    public function test_an_unchecked_file_keeps_its_name(): void {
        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        ffprobe_status::purge();
        $this->assertSame('page.html', $this->finalise_named('page.html', new fake_ffprobe(null, 'ffprobemissing'))[0]);
    }

    /**
     * A name that fills the file pool's 255 characters is cut in its base, never its extension, counting characters: a
     * 255-character name whose extension is replaced by a longer one is stored, at 255.
     *
     * @return void
     */
    public function test_a_long_name_is_cut_to_fit(): void {
        $name = upload_finaliser::stored_name(str_repeat('ç', 253) . '.h', 'matroska');
        $this->assertSame(str_repeat('ç', 251) . '.mkv', $name);
        $this->assertSame(255, \core_text::strlen($name));
        // The control: a name that fits is not cut.
        $this->assertSame(str_repeat('ç', 200) . '.mkv', upload_finaliser::stored_name(str_repeat('ç', 200) . '.h', 'matroska'));

        $probe = new fake_ffprobe(fake_ffprobe::measurement(['container' => 'mp4']));
        $this->assertSame(str_repeat('x', 251) . '.mp4', $this->finalise_named(str_repeat('x', 253) . '.h', $probe)[0]);
    }

    /**
     * The name for each container: the uploader's extension when it is one of the container's, else the container's first.
     *
     * @return void
     */
    public function test_the_stored_name(): void {
        $this->assertSame('a.m4v', upload_finaliser::stored_name('a.m4v', 'mp4'));
        $this->assertSame('a.MP4', upload_finaliser::stored_name('a.MP4', 'mp4'));
        $this->assertSame('a.mov', upload_finaliser::stored_name('a.mp4', 'mov'));
        $this->assertSame('a.webm', upload_finaliser::stored_name('a.webm', 'matroska'));
        $this->assertSame('a.mkv', upload_finaliser::stored_name('a.mp4', 'matroska'));
        $this->assertSame('a.b.mp4', upload_finaliser::stored_name('a.b.svg', 'mp4'));
        $this->assertSame('video.mp4', upload_finaliser::stored_name('.htaccess', 'mp4'));
        $this->assertSame('a.bin', upload_finaliser::stored_name('a.html', 'avi'));
    }
}
