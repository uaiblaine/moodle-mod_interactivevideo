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
 * The save guard on this plugin's own flexbook item type: a video page of a mod_flexbook book takes the same path
 * as an activity's video (docs/video-upload-pipeline.md, 4.8).
 *
 * Both writers are covered: main::create_instance(), reached from mod_flexbook's create action and its
 * drag-and-drop, and fbform::process_dynamic_submission(), the item's edit form. The course is the course of the
 * item's flexbook context. Skipped where mod_flexbook is not installed, which is the case in this repository's own
 * CI.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\main::class)]
#[CoversClass(\mod_interactivevideo\fbform::class)]
#[CoversClass(save_guard::class)]
final class flexbook_save_guard_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher. */
    private $teacher;

    /** @var \stdClass The flexbook activity. */
    private $book;

    /** @var \context_module Its context. */
    private $bookcontext;

    /**
     * A course with a teacher and a flexbook, or a skip without mod_flexbook.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        if (!\core_component::get_component_directory('mod_flexbook') || !class_exists(\mod_flexbook\util::class)) {
            $this->markTestSkipped('mod_flexbook is not installed');
        }
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($this->teacher);
        $this->book = $generator->create_module('flexbook', ['course' => $this->course->id]);
        $this->bookcontext = \context_module::instance((int) $this->book->cmid);
    }

    /**
     * A ready, passing upload of the teacher's in the course.
     *
     * @param string $bytes The content.
     * @return \stdClass The session.
     */
    private function ready_upload(string $bytes): \stdClass {
        $row = $this->received_session($this->teacher, $this->course, $bytes);
        (new upload_finaliser(new fake_ffprobe(fake_ffprobe::measurement())))->finalise((int) $row->id);
        $this->setUser($this->teacher);
        return upload_session::get((int) $row->id);
    }

    /**
     * A draft of the teacher's that did not come through the upload.
     *
     * @param string $bytes The content.
     * @return int The draft item id.
     */
    private function picker_draft(string $bytes): int {
        $this->setUser($this->teacher);
        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance((int) $this->teacher->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'page.mp4',
        ], $bytes);
        return $draftitemid;
    }

    /**
     * Create a video page through the item type, as mod_flexbook's create action does.
     *
     * @param int $draftitemid The draft.
     * @return \stdClass The item.
     */
    private function create_item(int $draftitemid): \stdClass {
        return (new \mod_interactivevideo\main())->create_instance([
            'contextid' => $this->bookcontext->id,
            'courseid' => $this->course->id,
            'cmid' => $this->book->cmid,
            'annotationid' => $this->book->id,
            'type' => 'interactivevideo',
            'title' => 'Video page',
            'draftitemid' => $draftitemid,
            'timestamp' => 0,
            'xp' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Save an existing video page through its edit form, with a draft.
     *
     * @param \stdClass $item The item.
     * @param int $draftitemid The form's draftitemid field.
     * @param string $content The form's content field.
     * @return void
     */
    private function edit_item(\stdClass $item, int $draftitemid, string $content = ''): void {
        $form = new class (null, null, 'post', '', null, true, [
            'id' => (int) $item->id,
        ]) extends \mod_interactivevideo\fbform {
            /** @var \stdClass Stands in for the submitted values. */
            public $stubbeddata;

            /**
             * Return the stubbed submission instead of parsing a real one.
             *
             * @return \stdClass The stubbed submitted values.
             */
            public function get_data() {
                return $this->stubbeddata;
            }
        };
        $form->stubbeddata = (object) [
            'id' => (int) $item->id,
            'contextid' => $this->bookcontext->id,
            'courseid' => (int) $this->course->id,
            'cmid' => (int) $this->book->cmid,
            'annotationid' => (int) $this->book->id,
            'type' => 'interactivevideo',
            'title' => 'Video page',
            'content' => $content,
            'draftitemid' => $draftitemid,
            'completiontracking' => 'complete',
            'xp' => 0,
            'char1' => 'html5video',
            'char2' => 0,
            'char3' => 0,
            'intg1' => 0,
            'timestamp' => 0,
        ];
        $form->process_dynamic_submission();
    }

    /**
     * The content hashes of an item's file area.
     *
     * @param int $itemid The item.
     * @return array
     */
    private function content_hashes(int $itemid): array {
        $files = get_file_storage()->get_area_files($this->bookcontext->id, 'mod_flexbook', 'content', $itemid, 'id', false);
        return array_values(array_map(fn(\stored_file $file): string => $file->get_contenthash(), $files));
    }

    /**
     * Creating a video page refuses a draft the upload did not vouch for, writes no row, and saves an uploaded one.
     *
     * @return void
     */
    public function test_create_is_guarded(): void {
        global $DB;
        $draftitemid = $this->picker_draft('picked page bytes');
        try {
            $this->create_item($draftitemid);
            $this->fail('the item was created from a file picker draft');
        } catch (\moodle_exception $e) {
            $this->assertSame(save_guard::NOT_UPLOADED, $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('flexbook_items', ['type' => 'interactivevideo']));

        // The control: an uploaded video.
        $session = $this->ready_upload('uploaded page bytes');
        $item = $this->create_item((int) $session->draftitemid);
        $this->assertSame([sha1('uploaded page bytes')], $this->content_hashes((int) $item->id));
    }

    /**
     * Editing a video page keeps its own video, refuses a picked file and takes an uploaded one.
     *
     * @return void
     */
    public function test_edit_is_guarded(): void {
        $session = $this->ready_upload('first page bytes');
        $item = $this->create_item((int) $session->draftitemid);

        // The form prepares a new draft of the page's own video: that is the exemption.
        $draftitemid = 0;
        file_prepare_draft_area($draftitemid, $this->bookcontext->id, 'mod_flexbook', 'content', (int) $item->id);
        $this->edit_item($item, $draftitemid);
        $this->assertSame([sha1('first page bytes')], $this->content_hashes((int) $item->id));

        try {
            $this->edit_item($item, $this->picker_draft('picked replacement bytes'));
            $this->fail('the item was saved with a file picker draft');
        } catch (\moodle_exception $e) {
            $this->assertSame(save_guard::NOT_UPLOADED, $e->errorcode);
        }
        $this->assertSame([sha1('first page bytes')], $this->content_hashes((int) $item->id), 'the refusal moved nothing');

        // The control: an uploaded replacement.
        $replacement = $this->ready_upload('uploaded replacement bytes');
        $this->edit_item($item, (int) $replacement->draftitemid);
        $this->assertSame([sha1('uploaded replacement bytes')], $this->content_hashes((int) $item->id));
    }

    /**
     * A file item whose content names an empty draft is refused and keeps its video; a URL item that carries the
     * empty draft every open of the form allocates is saved.
     *
     * @return void
     */
    public function test_edit_with_an_empty_draft(): void {
        global $DB;
        $session = $this->ready_upload('page video bytes');
        $item = $this->create_item((int) $session->draftitemid);

        $empty = file_get_unused_draft_itemid();
        $content = 'https://www.example.com/draftfile.php/5/user/draft/' . $empty . '/page.mp4';
        try {
            $this->edit_item($item, $empty, $content);
            $this->fail('the item was saved with an empty draft its content points at');
        } catch (\moodle_exception $e) {
            $this->assertSame(save_guard::EMPTY_DRAFT, $e->errorcode);
        }
        $this->assertSame([sha1('page video bytes')], $this->content_hashes((int) $item->id), 'the video was deleted');

        // The control: a URL item with an empty draft that its content does not name is saved.
        $other = $this->create_item((int) $this->ready_upload('second page bytes')->draftitemid);
        $this->edit_item($other, file_get_unused_draft_itemid(), 'https://www.youtube.com/watch?v=dQw4w9WgXcQ');
        $this->assertSame(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            $DB->get_field('flexbook_items', 'content', ['id' => $other->id])
        );
    }
}
