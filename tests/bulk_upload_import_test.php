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
use mod_interactivevideo\form\interrupted_upload_form;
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
#[CoversMethod(\ivplugin_contentbank\main::class, 'may_create_from_filename')]
final class bulk_upload_import_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $instance;

    /** @var \stdClass */
    private $teacher;

    /** @var int The role that lets the teacher install H5P libraries. */
    private $h5proleid;

    /** @var array Ids of the rows the activity had before any import. */
    private $existing;

    /**
     * An activity in a course, with its editing teacher logged in.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $generator->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $this->course = $generator->create_course();
        $this->instance = $generator->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $this->course->id]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        // The fixtures' H5P libraries are not installed, and only who may install them can add such a package.
        $this->h5proleid = $generator->create_role(['shortname' => 'h5plibraries']);
        assign_capability('moodle/h5p:updatelibraries', CAP_ALLOW, $this->h5proleid, \context_system::instance());
        role_assign($this->h5proleid, $this->teacher->id, \context_system::instance());
        $this->setUser($this->teacher);
        // Content types installed beside this plugin may give a new activity rows of their own.
        $this->existing = $DB->get_fieldset_select(
            'interactivevideo_items',
            'id',
            'annotationid = :instance',
            ['instance' => $this->instance->id]
        );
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
     * @param string $class The form's class.
     * @return \stdClass What the form returns.
     */
    private function submit(int $draftitemid, string $class = bulk_upload_form::class): \stdClass {
        $submitted = $class::mock_ajax_submit([
            'id' => $this->instance->cmid,
            'annotations' => $draftitemid,
            'prevent' => '',
        ]);
        $form = new $class(null, null, 'post', '', null, true, $submitted, true);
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
        return array_values(array_map(fn($row) => $row->contentid, $this->imported_rows()));
    }

    /**
     * The rows the imports added to the activity.
     *
     * @return array Rows keyed by id.
     */
    private function imported_rows(): array {
        global $DB;
        return array_diff_key(
            $DB->get_records('interactivevideo_items', ['annotationid' => $this->instance->id], 'id'),
            array_flip($this->existing)
        );
    }

    /**
     * A file with no annotations.json is refused with a message, and the unpacked files do not stay.
     *
     * @return void
     */
    public function test_a_package_without_annotations_is_refused_and_cleaned_up(): void {
        $upload = $this->package(['readme.txt' => 'not a package']);
        try {
            $this->submit($upload);
            $this->fail('A file without annotations.json was imported.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importnotapackage', $e->errorcode);
        }
        $this->assertSame([$upload], $this->draft_items());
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

    /**
     * A bundled H5P package whose libraries the site lacks is refused to a teacher who may not install libraries.
     *
     * Core asks the owner of the file, and takes a file of nobody for one of the site's own. The control imports the
     * same package as a teacher who may.
     *
     * @return void
     */
    public function test_a_bundled_h5p_package_installs_no_library_for_a_teacher_who_may_not(): void {
        global $CFG, $DB;
        $package = [
            'annotations.json' => json_encode([$this->contentbank_row(null, [
                (object) ['formattedfilename' => '1_filltheblanks.h5p', 'filename' => 'filltheblanks.h5p'],
            ])]),
            '1_filltheblanks.h5p' => file_get_contents($CFG->dirroot . '/h5p/tests/fixtures/filltheblanks.h5p'),
        ];
        $this->submit($this->package($package));
        $this->assertSame(1, $DB->count_records('contentbank_content'), 'control');

        role_unassign($this->h5proleid, $this->teacher->id, \context_system::instance()->id);
        $this->preventResetByRollback();
        try {
            $this->submit($this->package($package));
            $this->fail('A teacher who may not install H5P libraries imported a package that brings some.');
        } catch (\moodle_exception $e) {
            $this->assertSame('notvalidpackage', $e->errorcode);
        }
        \core\notification::fetch();
        $this->assertCount(1, $this->imported_rows());
        $this->assertSame(1, $DB->count_records('contentbank_content'));
    }

    /**
     * The upload check reads the name the item is created under, not the name it travels under.
     *
     * The control is the package of the test above, whose two names agree: it creates the item. Here the
     * archive entry ends in .h5p and the item would be created as a file no content type takes, so the
     * whole import is refused before any row is written.
     *
     * @return void
     */
    public function test_the_upload_check_reads_the_final_file_name(): void {
        global $CFG, $DB;
        $h5p = file_get_contents($CFG->dirroot . '/h5p/tests/fixtures/filltheblanks.h5p');
        $package = function (string $filename) use ($h5p): int {
            $files = [(object) ['formattedfilename' => '1_filltheblanks.h5p', 'filename' => $filename]];
            return $this->package([
                'annotations.json' => json_encode([
                    ['type' => 'richtext', 'title' => 'Text', 'timestamp' => 1, 'xp' => 0, 'content' => 'x', 'files' => []],
                    $this->contentbank_row(null, $files),
                ]),
                '1_filltheblanks.h5p' => $h5p,
            ]);
        };
        $coursecontext = \context_course::instance($this->course->id);

        $this->submit($package('filltheblanks.h5p'));
        $this->assertSame(1, $DB->count_records('contentbank_content', ['contextid' => $coursecontext->id]), 'control');
        $imported = count($this->imported_rows());

        try {
            $this->submit($package('filltheblanks.notatype'));
            $this->fail('A package renaming its item to a type nobody may upload was imported.');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertCount($imported, $this->imported_rows(), 'rows were written before the refusal');
        $this->assertSame(1, $DB->count_records('contentbank_content', ['contextid' => $coursecontext->id]));
    }

    /**
     * A content bank interaction whose packed file the package does not hold refuses the whole import.
     *
     * The second interaction names, as its packed file, the name the first one is created under, which the package
     * does not hold, so the check before any row is written cannot judge it. The control imports the first
     * interaction alone, which creates its item.
     *
     * @return void
     */
    public function test_a_missing_packed_file_refuses_the_import(): void {
        global $CFG, $DB;
        $h5p = file_get_contents($CFG->dirroot . '/h5p/tests/fixtures/filltheblanks.h5p');
        $first = $this->contentbank_row(null, [
            (object) ['formattedfilename' => '1_filltheblanks.h5p', 'filename' => 'renamed.h5p'],
        ]);
        $second = $this->contentbank_row(null, [
            (object) ['formattedfilename' => 'renamed.h5p', 'filename' => 'renamed.notatype'],
        ]);
        $coursecontext = \context_course::instance($this->course->id);

        try {
            $this->submit($this->package([
                'annotations.json' => json_encode([$first, $second]),
                '1_filltheblanks.h5p' => $h5p,
            ]));
            $this->fail('A package naming a packed file it does not hold was imported.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importmissingfile', $e->errorcode);
        }
        $this->assertSame([], $this->imported_rows(), 'rows were written before the refusal');
        $this->assertSame(0, $DB->count_records('contentbank_content', ['contextid' => $coursecontext->id]));

        $this->submit($this->package([
            'annotations.json' => json_encode([$first]),
            '1_filltheblanks.h5p' => $h5p,
        ]));
        $this->assertSame(1, $DB->count_records('contentbank_content', ['contextid' => $coursecontext->id]), 'control');
    }

    /**
     * Two content bank interactions of one package whose items share a file name are both imported.
     *
     * The export keeps each packed file apart by a prefix and names the item it re-creates by its own file name, so
     * two items exported from one activity can share it.
     *
     * @return void
     */
    public function test_two_items_sharing_a_file_name_are_both_imported(): void {
        global $CFG, $DB;
        $h5p = file_get_contents($CFG->dirroot . '/h5p/tests/fixtures/filltheblanks.h5p');
        $first = $this->contentbank_row(null, [
            (object) ['formattedfilename' => '$$1$$filltheblanks.h5p', 'filename' => 'filltheblanks.h5p'],
        ]);
        $second = $this->contentbank_row(null, [
            (object) ['formattedfilename' => '$$2$$filltheblanks.h5p', 'filename' => 'filltheblanks.h5p'],
        ]);

        $this->submit($this->package([
            'annotations.json' => json_encode([$first, $second]),
            '$$1$$filltheblanks.h5p' => $h5p,
            '$$2$$filltheblanks.h5p' => $h5p,
        ]));

        $coursecontext = \context_course::instance($this->course->id);
        $this->assertSame(2, $DB->count_records('contentbank_content', ['contextid' => $coursecontext->id]));
        $contentids = array_filter($this->imported_contentids());
        $this->assertCount(2, array_unique($contentids), 'each interaction names an item of its own');
    }

    /**
     * A content bank interaction the import would skip does not refuse the package for its missing packed file.
     *
     * The interaction names a file the package does not hold, once with its type left out by the editor and once
     * with the content type switched off on the site; the control is the same package with both allowed, refused.
     *
     * @return void
     */
    public function test_a_skipped_interaction_with_a_missing_packed_file_does_not_refuse_the_import(): void {
        $row = $this->contentbank_row(null, [
            (object) ['formattedfilename' => 'absent.h5p', 'filename' => 'absent.h5p'],
        ]);
        $package = fn() => $this->package(['annotations.json' => json_encode([$row])]);

        try {
            $this->submit($package());
            $this->fail('control: a created interaction naming a missing file was imported.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importmissingfile', $e->errorcode);
        }

        $submitted = \mod_interactivevideo\form\bulk_upload_form::mock_ajax_submit([
            'id' => $this->instance->cmid,
            'annotations' => $package(),
            'prevent' => 'contentbank',
        ]);
        $form = new bulk_upload_form(null, null, 'post', '', null, true, $submitted, true);
        $form->set_data_for_dynamic_submission();
        $this->assertTrue($form->is_validated());
        $form->process_dynamic_submission();
        $this->assertSame([], $this->imported_rows(), 'a left-out type was created');

        $current = explode(',', (string) get_config('mod_interactivevideo', 'enablecontenttypes'));
        $enabled = array_diff($current, ['ivplugin_contentbank']);
        set_config('enablecontenttypes', implode(',', $enabled), 'mod_interactivevideo');
        $this->submit($package());
        $this->assertSame([], $this->imported_rows(), 'an unusable type was created');
    }

    /**
     * A package places files only in an interaction's own areas.
     *
     * The public and video areas are the activity's, served and listed apart from any interaction, so a
     * file the package files there is skipped; the content and itext1 ones are the control.
     *
     * @return void
     */
    public function test_a_package_cannot_place_files_outside_the_interaction_areas(): void {
        $files = [];
        $entries = [];
        foreach (['content', 'itext1', 'public', 'video', 'unpacked', 'posterimage'] as $index => $area) {
            $packed = '$$' . $index . '$$' . $area . '.txt';
            $files[] = (object) ['formattedfilename' => $packed, 'filename' => $area . '.txt', 'area' => $area];
            $entries[$packed] = 'file for ' . $area;
        }
        $this->submit($this->package([
            'annotations.json' => json_encode([
                ['type' => 'richtext', 'title' => 'Text', 'timestamp' => 1, 'xp' => 0, 'content' => 'x', 'files' => $files],
            ]),
        ] + $entries));

        $rows = $this->imported_rows();
        $this->assertCount(1, $rows);
        $itemid = (int) array_key_first($rows);
        $contextid = \context_module::instance($this->instance->cmid)->id;
        $fs = get_file_storage();
        $names = fn(string $area) => array_values(array_map(
            fn($file) => $file->get_filename(),
            $fs->get_area_files($contextid, 'mod_interactivevideo', $area, false, 'filename', false)
        ));
        $this->assertSame(['content.txt'], $names('content'), 'control: the content file lands');
        $this->assertSame(['itext1.txt'], $names('itext1'), 'control: the itext1 file lands');
        $this->assertCount(1, $fs->get_area_files($contextid, 'mod_interactivevideo', 'content', $itemid, 'id', false));
        foreach (['public', 'video', 'unpacked', 'posterimage'] as $area) {
            $this->assertSame([], $names($area), $area);
        }
    }

    /**
     * An imported interaction keeps only the outcome links its new course can honour.
     *
     * @return void
     */
    public function test_imported_outcome_links_are_restricted_to_the_course(): void {
        set_config('enableoutcomes', 1);
        $generator = $this->getDataGenerator();
        $scale = $generator->create_scale(['scale' => 'Low,Mid,High', 'courseid' => $this->course->id]);
        $outcome = $generator->create_grade_outcome([
            'courseid' => $this->course->id,
            'shortname' => 'o1',
            'fullname' => 'Outcome o1',
            'scaleid' => $scale->id,
        ]);
        $entry = ['mode' => 'fixed', 'level' => 2];
        $row = fn(string $title, int $outcomeid) => [
            'type' => 'richtext',
            'title' => $title,
            'timestamp' => 1,
            'xp' => 0,
            'content' => 'x',
            'advanced' => json_encode(['autolaunch' => 1, 'outcomes' => [$outcomeid => $entry]]),
            'files' => [],
        ];

        $this->submit($this->package([
            'annotations.json' => json_encode([$row('mine', (int) $outcome->id), $row('foreign', (int) $outcome->id + 500)]),
        ]));

        $advanced = [];
        foreach ($this->imported_rows() as $imported) {
            $advanced[$imported->title] = \mod_interactivevideo\local\outcome_mapping::parse_advanced($imported->advanced);
        }
        $this->assertSame([(int) $outcome->id => $entry], $advanced['mine'], 'control: an outcome of this course is kept');
        $this->assertSame([], $advanced['foreign']);
    }

    /**
     * A package listing more entries than the cap is refused before anything is unpacked.
     *
     * The same package one entry under the cap is imported, so the refusal is the cap and not the package.
     *
     * Change that must make it fail: remove the call to require_package_within_limits() before extraction.
     *
     * @return void
     */
    public function test_a_package_with_too_many_entries_is_refused_before_unpacking(): void {
        $files = ['annotations.json' => '[]'];
        for ($i = 0; $i < 500; $i++) {
            $files["f{$i}.txt"] = 'x';
        }
        // 501 entries.
        $upload = $this->package($files);
        try {
            $this->submit($upload);
            $this->fail('A package of 501 entries was imported.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importpackagetoolarge', $e->errorcode);
        }
        $this->assertSame([$upload], $this->draft_items());

        // Control: 500 entries pass the cap and fail only on what they hold, which is nothing readable.
        array_pop($files);
        try {
            $this->submit($this->package($files));
        } catch (\moodle_exception $e) {
            $this->assertNotSame('importpackagetoolarge', $e->errorcode);
        }
    }

    /**
     * A package whose entries add up to more bytes than the cap is refused.
     *
     * Change that must make it fail: stop adding the entries' sizes.
     *
     * @return void
     */
    public function test_a_package_with_too_many_bytes_is_refused(): void {
        require_once(__DIR__ . '/fixtures/byte_limited_upload_form.php');
        // The form's constructor needs a request; the size rule does not.
        $form = (new \ReflectionClass(\mod_interactivevideo\form\byte_limited_upload_form::class))
            ->newInstanceWithoutConstructor();
        $draftitemid = $this->package(['annotations.json' => str_repeat('x', 11)]);
        $files = get_file_storage()->get_area_files(
            \context_user::instance($this->teacher->id)->id,
            'user',
            'draft',
            $draftitemid,
            'id',
            false
        );
        try {
            $form->check(reset($files));
            $this->fail('A package over the byte cap was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importpackagetoolarge', $e->errorcode);
        }
    }

    /**
     * A package whose directory cannot be listed is refused, where it used to count as holding nothing.
     *
     * The size rule is asked directly: an import of the same file fails later anyway, so only the rule itself shows
     * that nothing is unpacked on a directory nobody could read. The valid package is the control.
     *
     * Change that must make it fail: iterate `[]` for a listing that is not an array again.
     *
     * @return void
     */
    public function test_a_package_that_cannot_be_listed_is_refused_before_unpacking(): void {
        require_once(__DIR__ . '/fixtures/byte_limited_upload_form.php');
        $form = (new \ReflectionClass(\mod_interactivevideo\form\byte_limited_upload_form::class))
            ->newInstanceWithoutConstructor();
        $usercontextid = \context_user::instance($this->teacher->id)->id;
        $draftitemid = file_get_unused_draft_itemid();
        $corrupt = get_file_storage()->create_file_from_string([
            'contextid' => $usercontextid,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'package.ivz',
        ], 'this is not a zip archive');
        $this->assertFalse($corrupt->list_files(get_file_packer('application/zip')), 'precondition: the directory is unreadable');
        try {
            $form->check($corrupt);
            $this->fail('A package that cannot be listed was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importnotapackage', $e->errorcode);
        }
    }

    /**
     * A list another request cached while the import was not yet committed does not outlive the commit.
     *
     * @return void
     */
    public function test_an_import_drops_the_list_cached_before_its_commit(): void {
        $before = \interactivevideo_util::get_cached_items($this->instance->id);
        $cache = \cache::make('mod_interactivevideo', 'iv_items_by_cmid');
        $stale = 0;
        // Another request misses the cache here, and reads the table without the rows of the open transaction.
        $this->redirectHook(\core_files\hook\after_file_created::class, function () use ($cache, $before, &$stale): void {
            $cache->set($this->instance->id, $before);
            $stale++;
        });
        $row = ['type' => 'richtext', 'title' => 'Text', 'timestamp' => 1, 'xp' => 0, 'content' => 'x'];
        $row['files'] = [['formattedfilename' => '1_a.txt', 'filename' => 'a.txt', 'area' => 'content']];

        $this->submit($this->package(['annotations.json' => json_encode([$row]), '1_a.txt' => 'a']));
        $this->stopHookRedirections();

        $this->assertGreaterThan(0, $stale, 'control: the older list was cached during the import');
        $imported = array_keys($this->imported_rows());
        $this->assertCount(1, $imported);
        $this->assertArrayHasKey($imported[0], \interactivevideo_util::get_cached_items($this->instance->id));
    }

    /**
     * The author's own entities survive an export and an import, and the packages of older versions are read as before.
     *
     * The rows go through the parameter type the editor posts them as, the export and the import form.
     *
     * @return void
     */
    public function test_a_package_keeps_the_entities_the_author_wrote(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $content = '<p>Write &lt;h1&gt;Title&lt;/h1&gt; &amp; close it</p>';
        $context = \context_module::instance($this->instance->cmid);
        $import = function (string $posted) use ($context): \stdClass {
            $before = array_keys($this->imported_rows());
            $url = \interactivevideo_util::download_annotations(
                clean_param($posted, PARAM_TEXT),
                $this->instance->cmid,
                $this->course->id,
                $context->id
            );
            $this->assertSame(1, preg_match('~/user/draft/(\d+)/~', $url, $matches), $url);
            $this->submit((int) $matches[1]);
            $new = array_diff_key($this->imported_rows(), array_flip($before));
            $this->assertCount(1, $new);
            return reset($new);
        };
        $row = ['id' => 0, 'type' => 'richtext', 'title' => 'Text', 'timestamp' => 1, 'xp' => 0, 'content' => $content];

        // What amd/src/package_rows.js posts: js/esm/tests/package_rows.test.ts.
        $this->assertSame($content, $import(json_encode([$row + ['packversion' => 2]], JSON_HEX_TAG))->content);
        // A text whose only tags are the ones it writes about has no < to tell the two kinds of package apart.
        $plain = ['content' => '&lt;br&gt;', 'packversion' => 2] + $row;
        $this->assertSame('&lt;br&gt;', $import(json_encode([$plain], JSON_HEX_TAG))->content);

        // What the editor posted before: every < and > as an entity, the author's own ones alike.
        $old = str_replace(['<', '>'], ['&lt;', '&gt;'], json_encode([['content' => '<p>Fish &amp; <b>chips</b></p>'] + $row]));
        $this->assertSame('<p>Fish &amp; <b>chips</b></p>', $import($old)->content, 'control: an older package');

        // Made by hand: neither the version nor the escaping of the older ones, so it is read as written too.
        $before = array_keys($this->imported_rows());
        $this->submit($this->package(['annotations.json' => json_encode([$row + ['files' => []]])]));
        $this->assertSame([$content], array_column(array_diff_key($this->imported_rows(), array_flip($before)), 'content'));
    }

    /**
     * Two imports into one activity at the same time read their own files.
     *
     * The second import runs from its first step to its last between the unpacking and the reading of the first.
     *
     * @return void
     */
    public function test_an_import_does_not_touch_the_files_of_another(): void {
        $package = fn(string $name) => $this->package([
            'annotations.json' => json_encode([[
                'type' => 'richtext', 'title' => $name, 'timestamp' => 1, 'xp' => 0, 'content' => 'x',
                'files' => [['formattedfilename' => '$$1$$a.txt', 'filename' => 'a.txt', 'area' => 'content']],
            ]]),
            '$$1$$a.txt' => "file of {$name}",
        ]);
        $second = $package('second');
        require_once(__DIR__ . '/fixtures/interrupted_upload_form.php');
        interrupted_upload_form::$meanwhile = fn() => $this->submit($second);
        $this->submit($package('first'), interrupted_upload_form::class);

        $context = \context_module::instance($this->instance->cmid);
        $fs = get_file_storage();
        $found = [];
        foreach ($this->imported_rows() as $row) {
            $file = $fs->get_file($context->id, 'mod_interactivevideo', 'content', $row->id, '/', 'a.txt');
            $found[$row->title] = $file ? $file->get_content() : null;
        }
        $this->assertEquals(['first' => 'file of first', 'second' => 'file of second'], $found);
        $this->assertCount(2, $this->draft_items(), 'the two uploads are left, and nothing that was unpacked');
    }

    /**
     * The draft items the teacher has.
     *
     * @return array
     */
    private function draft_items(): array {
        $contextid = \context_user::instance($this->teacher->id)->id;
        $files = get_file_storage()->get_area_files($contextid, 'user', 'draft', false, 'id', false);
        return array_unique(array_map(fn($file) => (int) $file->get_itemid(), array_values($files)));
    }
}
