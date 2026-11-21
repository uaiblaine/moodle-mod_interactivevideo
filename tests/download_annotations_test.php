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

use core_contentbank\content;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_contenttype.php');
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_content.php');

/**
 * Exporting interactions as a package (.ivz) carries only the content bank files the activity uses.
 *
 * The editor posts the rows to export, contentid included. The package takes each content bank
 * item from the activity's own row and only when the exporting user may see it.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'download_annotations')]
final class download_annotations_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $instance;

    /** @var \stdClass */
    private $teacher;

    /**
     * An activity in a course, and its editing teacher.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->instance = $generator->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $this->course->id]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Create a content bank item in the course's bank, with a file of its own.
     *
     * @param string $filename The name of its file.
     * @param int $visibility One of content's VISIBILITY_* constants.
     * @param int $userid Its author.
     * @return int The item id.
     */
    private function create_content(string $filename, int $visibility, int $userid): int {
        $context = \context_course::instance($this->course->id);
        $records = $this->getDataGenerator()->get_plugin_generator('core_contentbank')->generate_contentbank_data(
            'contenttype_testable',
            1,
            $userid,
            $context,
            false,
            'contentfile.h5p',
            'Item ' . $filename,
            $visibility
        );
        $id = (int) reset($records)->id;
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'contentbank', 'public', $id);
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'contentbank',
            'filearea' => 'public',
            'itemid' => $id,
            'filepath' => '/',
            'filename' => $filename,
        ], 'content of ' . $filename);
        return $id;
    }

    /**
     * Add a content bank interaction to the activity.
     *
     * @param int $contentid The item it points at.
     * @return \stdClass The row.
     */
    private function create_item(int $contentid): \stdClass {
        return $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item(
            $this->instance,
            ['type' => 'contentbank', 'contentid' => $contentid, 'completiontracking' => 'complete']
        );
    }

    /**
     * Export the given rows, as the editor posts them, and list the package's entries.
     *
     * @param array $rows The posted rows.
     * @return array The archive's file names.
     */
    private function export(array $rows): array {
        global $USER;
        $cm = get_coursemodule_from_instance('interactivevideo', $this->instance->id, 0, false, MUST_EXIST);
        $url = \interactivevideo_util::download_annotations(
            json_encode($rows),
            (int) $cm->id,
            (int) $cm->course,
            \context_module::instance($cm->id)->id
        );
        $this->assertSame(1, preg_match('~/user/draft/(\d+)/~', $url, $matches), $url);
        $package = get_file_storage()->get_file(
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            (int) $matches[1],
            '/',
            $cm->id . '.ivz'
        );
        $this->assertNotFalse($package, 'the package is in the draft area');
        $names = array_map(fn($entry) => $entry->pathname, $package->list_files(get_file_packer('application/zip')));
        sort($names);
        return $names;
    }

    /**
     * The archive name of a content bank item's file.
     *
     * @param int $contentid The item.
     * @param string $filename Its file's name.
     * @return string
     */
    private function entry(int $contentid, string $filename): string {
        return '$$' . $contentid . '$$' . $filename;
    }

    /**
     * A posted contentid naming another item of the course's bank decides nothing.
     *
     * @return void
     */
    public function test_a_posted_contentid_does_not_choose_the_exported_item(): void {
        $this->setUser($this->teacher);
        $used = $this->create_content('used.h5p', content::VISIBILITY_PUBLIC, (int) $this->teacher->id);
        $other = $this->create_content('other.h5p', content::VISIBILITY_PUBLIC, (int) $this->teacher->id);
        $item = $this->create_item($used);

        $names = $this->export([['id' => $item->id, 'type' => 'contentbank', 'contentid' => $other]]);

        $this->assertContains($this->entry($used, 'used.h5p'), $names, 'control: the item the row names is exported');
        $this->assertNotContains($this->entry($other, 'other.h5p'), $names);
    }

    /**
     * A posted contentid of false, which get_area_files() reads as every item, exports only the activity's own.
     *
     * @return void
     */
    public function test_a_false_contentid_does_not_export_the_whole_bank(): void {
        $this->setUser($this->teacher);
        $used = $this->create_content('used.h5p', content::VISIBILITY_PUBLIC, (int) $this->teacher->id);
        $other = $this->create_content('other.h5p', content::VISIBILITY_PUBLIC, (int) $this->teacher->id);
        $item = $this->create_item($used);

        $names = $this->export([['id' => $item->id, 'type' => 'contentbank', 'contentid' => false]]);

        $this->assertSame([$this->entry($used, 'used.h5p'), 'annotations.json'], $names);
        $this->assertNotContains($this->entry($other, 'other.h5p'), $names);
    }

    /**
     * A row the activity does not have exports no content bank file, whatever it names.
     *
     * @return void
     */
    public function test_a_row_of_no_interaction_exports_no_content_bank_file(): void {
        $this->setUser($this->teacher);
        $used = $this->create_content('used.h5p', content::VISIBILITY_PUBLIC, (int) $this->teacher->id);
        $item = $this->create_item($used);

        $names = $this->export([
            ['id' => $item->id + 1000, 'type' => 'contentbank', 'contentid' => $used],
            ['id' => $item->id, 'type' => 'contentbank', 'contentid' => $used],
        ]);
        $this->assertSame([$this->entry($used, 'used.h5p'), 'annotations.json'], $names, 'control: the real row exports it');

        $names = $this->export([['id' => $item->id + 1000, 'type' => 'contentbank', 'contentid' => $used]]);
        $this->assertSame(['annotations.json'], $names);
    }

    /**
     * An unlisted item the exporting teacher may not see stays out; its author exports it.
     *
     * @return void
     */
    public function test_an_item_the_exporter_may_not_see_stays_out(): void {
        $author = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $unlisted = $this->create_content('unlisted.h5p', content::VISIBILITY_UNLISTED, (int) $author->id);
        $item = $this->create_item($unlisted);
        $rows = [['id' => $item->id, 'type' => 'contentbank', 'contentid' => $unlisted]];

        $this->setUser($author);
        $this->assertContains($this->entry($unlisted, 'unlisted.h5p'), $this->export($rows), 'control: the author exports it');

        $this->setUser($this->teacher);
        $this->assertSame(['annotations.json'], $this->export($rows));
    }

    /**
     * An export leaves nothing behind in the temp directory.
     *
     * @return void
     */
    public function test_an_export_leaves_no_file_in_tempdir(): void {
        global $CFG;
        $this->setUser($this->teacher);
        $used = $this->create_content('used.h5p', content::VISIBILITY_PUBLIC, (int) $this->teacher->id);
        $item = $this->create_item($used);
        $cm = get_coursemodule_from_instance('interactivevideo', $this->instance->id, 0, false, MUST_EXIST);
        $pattern = $CFG->tempdir . '/' . $cm->id . '*';
        $before = glob($pattern);

        $names = $this->export([['id' => $item->id, 'type' => 'contentbank']]);

        $this->assertContains($this->entry($used, 'used.h5p'), $names, 'control: the package was built from a temp file');
        $this->assertSame($before, glob($pattern));
    }
}
