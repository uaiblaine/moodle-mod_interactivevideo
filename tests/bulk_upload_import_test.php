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
use mod_interactivevideo\form\bulk_upload_form;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_contenttype.php');
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_content.php');

/**
 * Importing an interactions package (.ivz) through the upload form.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(bulk_upload_form::class)]
#[CoversMethod(\ivplugin_contentbank\main::class, 'may_create_from_file')]
final class bulk_upload_import_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $instance;

    /** @var \stdClass */
    private $teacher;

    /**
     * An activity in a course, with its editing teacher logged in.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $generator->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $this->course = $generator->create_course();
        $this->instance = $generator->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $this->course->id]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($this->teacher);
    }

    /**
     * Put a package in the teacher's draft area.
     *
     * @param array $files Archive path => content.
     * @return int The draft item id.
     */
    private function package(array $files): int {
        $draftitemid = file_get_unused_draft_itemid();
        get_file_packer('application/zip')->archive_to_storage(
            array_map(fn($content) => [$content], $files),
            \context_user::instance($this->teacher->id)->id,
            'user',
            'draft',
            $draftitemid,
            '/',
            'package.ivz',
            $this->teacher->id
        );
        return $draftitemid;
    }

    /**
     * Submit the upload form with a package.
     *
     * @param int $draftitemid The draft holding the package.
     * @return \stdClass What the form returns.
     */
    private function submit(int $draftitemid): \stdClass {
        $submitted = bulk_upload_form::mock_ajax_submit([
            'id' => $this->instance->cmid,
            'annotations' => $draftitemid,
            'prevent' => '',
        ]);
        $form = new bulk_upload_form(null, null, 'post', '', null, true, $submitted, true);
        $form->set_data_for_dynamic_submission();
        $this->assertTrue($form->is_validated());
        return $form->process_dynamic_submission();
    }

    /**
     * A content bank interaction as the export writes it.
     *
     * @param int|null $contentid The item it names.
     * @param array $files Its bundled files.
     * @return array
     */
    private function contentbank_row(?int $contentid, array $files = []): array {
        return [
            'type' => 'contentbank',
            'title' => 'Item',
            'timestamp' => 5,
            'xp' => 0,
            'contentid' => $contentid,
            'content' => json_encode(['contentid' => $contentid]),
            'files' => $files,
        ];
    }

    /**
     * The ids of the content bank items the activity's interactions point at.
     *
     * @return array
     */
    private function imported_contentids(): array {
        global $DB;
        return array_values($DB->get_fieldset_select(
            'interactivevideo_items',
            'contentid',
            'annotationid = :instance',
            ['instance' => $this->instance->id]
        ));
    }

    /**
     * A file with no annotations.json is refused with a message, and the unpacked files do not stay.
     *
     * @return void
     */
    public function test_a_package_without_annotations_is_refused_and_cleaned_up(): void {
        $context = \context_module::instance($this->instance->cmid);
        try {
            $this->submit($this->package(['readme.txt' => 'not a package']));
            $this->fail('A file without annotations.json was imported.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importnotapackage', $e->errorcode);
        }
        $this->assertTrue(get_file_storage()->is_area_empty(
            $context->id,
            'mod_interactivevideo',
            'unpacked',
            $this->instance->cmid
        ));
    }

    /**
     * A content bank interaction keeps the item it names only when that item is usable in this course.
     *
     * @return void
     */
    public function test_an_imported_content_bank_row_keeps_only_an_item_of_this_course(): void {
        $cbgenerator = $this->getDataGenerator()->get_plugin_generator('core_contentbank');
        $own = $cbgenerator->generate_contentbank_data(
            'contenttype_testable',
            1,
            (int) $this->teacher->id,
            \context_course::instance($this->course->id),
            false,
            'contentfile.h5p',
            'Own',
            content::VISIBILITY_PUBLIC
        );
        $foreign = $cbgenerator->generate_contentbank_data(
            'contenttype_testable',
            1,
            (int) get_admin()->id,
            \context_course::instance($this->getDataGenerator()->create_course()->id),
            false,
            'contentfile.h5p',
            'Foreign',
            content::VISIBILITY_PUBLIC
        );
        $ownid = (int) reset($own)->id;
        $foreignid = (int) reset($foreign)->id;

        $this->submit($this->package([
            'annotations.json' => json_encode([$this->contentbank_row($ownid), $this->contentbank_row($foreignid)]),
        ]));

        $this->assertEqualsCanonicalizing([(string) $ownid, null], $this->imported_contentids());
    }

    /**
     * A bundled content bank item is refused, before any row is written, to a teacher who may not upload to the bank.
     *
     * The control imports the same package with the capability, which creates the item.
     *
     * @return void
     */
    public function test_a_bundled_item_needs_the_content_bank_upload_capability(): void {
        global $CFG, $DB;
        $h5p = file_get_contents($CFG->dirroot . '/h5p/tests/fixtures/filltheblanks.h5p');
        $files = [(object) ['formattedfilename' => '1_filltheblanks.h5p', 'filename' => 'filltheblanks.h5p']];
        $package = [
            'annotations.json' => json_encode([
                ['type' => 'richtext', 'title' => 'Text', 'timestamp' => 1, 'xp' => 0, 'content' => 'x', 'files' => []],
                $this->contentbank_row(null, $files),
            ]),
            '1_filltheblanks.h5p' => $h5p,
        ];
        $coursecontext = \context_course::instance($this->course->id);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/contentbank:upload', CAP_PROHIBIT, $roleid, $coursecontext->id);

        try {
            $this->submit($this->package($package));
            $this->fail('A teacher without moodle/contentbank:upload added an item to the content bank.');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame([], $this->imported_contentids(), 'rows were written before the refusal');
        $this->assertSame(0, $DB->count_records('contentbank_content', ['contextid' => $coursecontext->id]));

        assign_capability('moodle/contentbank:upload', CAP_INHERIT, $roleid, $coursecontext->id);
        // Core memoises the uploadable extensions per context for the request, whoever asked.
        \cache::make('core', 'contentbank_context_extensions')->purge();
        $this->submit($this->package($package));
        $this->assertSame(1, $DB->count_records('contentbank_content', ['contextid' => $coursecontext->id]));
    }
}
