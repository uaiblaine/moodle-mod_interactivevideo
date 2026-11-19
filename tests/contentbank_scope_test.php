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
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
/* contenttype_h5p::is_view_allowed() needs a deployed package, so these use the testable type, the
   fixture core's own contentbank tests use. */
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_contenttype.php');
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_content.php');

use core_contentbank\content;
use ivplugin_contentbank\form;
use ivplugin_contentbank\helper;
use ivplugin_contentbank\main;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * A content bank interaction points only at content its course can reach, and the picker escapes.
 *
 * The content id is a hidden field. The picker lists the course's own bank, but the form saved
 * whatever id was posted, and the playback path renders the stored id without asking where the
 * item lives — so an author could bind an interaction to a category's or another course's item.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\ivplugin_contentbank\main::class, 'content_in_course_scope')]
#[CoversMethod(\ivplugin_contentbank\main::class, 'can_use_content')]
#[CoversMethod(\ivplugin_contentbank\main::class, 'create_instance')]
#[CoversMethod(\ivplugin_contentbank\form::class, 'validation')]
#[CoversMethod(\ivplugin_contentbank\helper::class, 'picker_icon_style')]
#[CoversMethod(\ivplugin_contentbank\helper::class, 'picker_name')]
final class contentbank_scope_test extends \advanced_testcase {
    /** @var \stdClass The category of the course. */
    private $category;

    /** @var \stdClass The course the interaction belongs to. */
    private $course;

    /** @var \stdClass Another course in the same category. */
    private $othercourse;

    /** @var \stdClass Another category. */
    private $othercategory;

    /**
     * Two courses in one category, and a second category.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $this->category = $generator->create_category();
        $this->othercategory = $generator->create_category();
        $this->course = $generator->create_course(['category' => $this->category->id]);
        $this->othercourse = $generator->create_course(['category' => $this->category->id]);
    }

    /**
     * Create a content bank item.
     *
     * @param \context $context Where it lives.
     * @param int $visibility One of content's VISIBILITY_* constants.
     * @param int $userid Its author; named, since the generator does not read 0 as "current user".
     * @return int The item id.
     */
    private function create_content(\context $context, int $visibility, int $userid): int {
        $records = $this->getDataGenerator()->get_plugin_generator('core_contentbank')->generate_contentbank_data(
            'contenttype_testable',
            1,
            $userid,
            $context,
            false,
            'contentfile.h5p',
            'Item',
            $visibility
        );
        return (int) reset($records)->id;
    }

    /**
     * The course's own bank and the banks above it are in scope; a sibling's and a stranger's are not.
     *
     * @return void
     */
    public function test_scope_is_the_course_and_its_parents(): void {
        global $USER;
        $public = content::VISIBILITY_PUBLIC;
        $courseid = (int) $this->course->id;
        $cases = [
            'own course' => [\context_course::instance($courseid), true],
            'its category' => [\context_coursecat::instance($this->category->id), true],
            'the site' => [\context_system::instance(), true],
            'another course of the category' => [\context_course::instance($this->othercourse->id), false],
            'another category' => [\context_coursecat::instance($this->othercategory->id), false],
        ];
        foreach ($cases as $name => [$context, $expected]) {
            $id = $this->create_content($context, $public, (int) $USER->id);
            $this->assertSame($expected, main::content_in_course_scope($id, $courseid), $name);
        }
        $this->assertFalse(main::content_in_course_scope(-1, $courseid), 'an item that does not exist');
    }

    /**
     * Using an item also needs the author to be allowed to see it, as core's content bank page asks.
     *
     * @return void
     */
    public function test_use_needs_the_item_to_be_visible_to_the_author(): void {
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $owner = $generator->create_and_enrol($this->course, 'editingteacher');
        $coursecontext = \context_course::instance($this->course->id);
        $courseid = (int) $this->course->id;

        $public = $this->create_content($coursecontext, content::VISIBILITY_PUBLIC, (int) $owner->id);
        $unlisted = $this->create_content($coursecontext, content::VISIBILITY_UNLISTED, (int) $owner->id);
        $sibling = $this->create_content(
            \context_course::instance($this->othercourse->id),
            content::VISIBILITY_PUBLIC,
            (int) $owner->id
        );

        $this->setUser($teacher);
        $this->assertTrue(main::can_use_content($public, $courseid), 'control: a listed item of the course');
        $this->assertFalse(main::can_use_content($sibling, $courseid), 'an item of another course');
        $this->assertFalse(main::can_use_content($unlisted, $courseid), 'somebody else\'s unlisted item');

        $this->setUser($owner);
        $this->assertTrue(main::can_use_content($unlisted, $courseid), 'control: the author\'s own unlisted item');
    }

    /**
     * The interaction form refuses an item outside the course, whatever the hidden field says.
     *
     * @return void
     */
    public function test_the_form_refuses_an_item_outside_the_course(): void {
        global $USER;
        $video = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $item = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item(
            $video,
            ['type' => 'contentbank']
        );
        $own = $this->create_content(\context_course::instance($this->course->id), content::VISIBILITY_PUBLIC, (int) $USER->id);
        $sibling = $this->create_content(
            \context_course::instance($this->othercourse->id),
            content::VISIBILITY_PUBLIC,
            (int) $USER->id
        );

        $form = new form(null, null, 'post', '', [], true, [
            'id' => $item->id,
            'annotationid' => $video->id,
            'contextid' => \context_module::instance($video->cmid)->id,
        ]);
        $submitted = ['completiontracking' => 'complete'];

        $this->assertArrayNotHasKey(
            'contentvalidation',
            $form->validation($submitted + ['contentid' => $own], []),
            'control: the course\'s own item is accepted'
        );
        $errors = $form->validation($submitted + ['contentid' => $sibling], []);
        $this->assertSame(get_string('invalidcontentid', 'ivplugin_contentbank'), $errors['contentvalidation'] ?? null);
    }

    /**
     * The programmatic create path applies the same rule as the form.
     *
     * @return void
     */
    public function test_create_instance_refuses_an_item_outside_the_course(): void {
        global $USER;
        $video = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $record = [
            'courseid' => $this->course->id,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'contextid' => \context_module::instance($video->cmid)->id,
            'type' => 'contentbank',
            'title' => 'Created',
            'timestamp' => 1,
            'xp' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ];
        $own = $this->create_content(\context_course::instance($this->course->id), content::VISIBILITY_PUBLIC, (int) $USER->id);
        $sibling = $this->create_content(
            \context_course::instance($this->othercourse->id),
            content::VISIBILITY_PUBLIC,
            (int) $USER->id
        );

        $created = (new main())->create_instance($record + ['contentid' => $own]);
        $this->assertEquals($own, $created->contentid, 'control: the course\'s own item is accepted');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidcontentid', 'ivplugin_contentbank'));
        (new main())->create_instance($record + ['contentid' => $sibling]);
    }

    /**
     * A refused draft upload leaves nothing behind in the content bank.
     *
     * The use check in create_instance() runs after the item is created from the draft file, so a
     * user who may not use the content bank must be refused before it exists. The editing teacher is
     * the control: the same draft is imported for them.
     *
     * @return void
     */
    public function test_a_refused_draft_upload_creates_no_content_bank_item(): void {
        global $CFG, $DB;
        $generator = $this->getDataGenerator();
        $video = $generator->create_module('interactivevideo', ['course' => $this->course->id]);
        $record = [
            'courseid' => $this->course->id,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'contextid' => \context_module::instance($video->cmid)->id,
            'type' => 'contentbank',
            'title' => 'Uploaded',
            'timestamp' => 1,
            'xp' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ];
        $draft = function (\stdClass $user) use ($CFG): int {
            $itemid = file_get_unused_draft_itemid();
            get_file_storage()->create_file_from_pathname([
                'contextid' => \context_user::instance($user->id)->id,
                'component' => 'user',
                'filearea' => 'draft',
                'itemid' => $itemid,
                'filepath' => '/',
                'filename' => 'greeting-card.h5p',
            ], $CFG->dirroot . '/h5p/tests/fixtures/greeting-card.h5p');
            return $itemid;
        };

        $teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);
        $before = $DB->count_records('contentbank_content');
        $created = (new main())->create_instance($record + ['draftitemid' => $draft($teacher)]);
        $this->assertEquals($before + 1, $DB->count_records('contentbank_content'), 'control: the teacher\'s draft is imported');
        $this->assertNotEmpty($created->contentid);

        $student = $generator->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $before = $DB->count_records('contentbank_content');
        $itemid = $draft($student);
        try {
            (new main())->create_instance($record + ['draftitemid' => $itemid]);
            $this->fail('A user without content bank access must be refused');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidcontentid', $e->errorcode);
        }
        $this->assertEquals($before, $DB->count_records('contentbank_content'), 'no orphan item is left behind');
    }

    /**
     * The picker escapes an item's name and keeps its icon inside the url().
     *
     * @return void
     */
    public function test_the_picker_escapes_the_name_and_the_icon(): void {
        $context = \context_course::instance($this->course->id);

        $this->assertStringNotContainsString('<', helper::picker_name('Quiz <img src=x onerror=alert(1)> more', $context));
        $this->assertSame('A &lt; B &amp; C', helper::picker_name('A < B & C', $context), 'control: the text is kept, escaped');

        $icon = 'https://example.com/icon.png?a=1&b=2';
        $style = helper::picker_icon_style($icon);
        $this->assertSame(' style="background-image: url(&#039;https://example.com/icon.png?a=1&amp;b=2&#039;)"', $style);

        // PARAM_URL lets a quote and a bracket through, so this one reaches the encoding.
        $hostile = "https://example.com/a.png');x(";
        $value = html_entity_decode(substr(helper::picker_icon_style($hostile), 8, -1), ENT_QUOTES);
        $this->assertStringStartsWith("background-image: url('https://example.com/a.png", $value, 'control: the icon is drawn');
        $this->assertSame(1, substr_count($value, "')"), "the url() closes once, at its end: {$value}");
        $this->assertStringEndsWith("')", $value);
        $this->assertStringNotContainsString('"', $value);
        $this->assertSame('', helper::picker_icon_style('javascript:alert(1)'));
    }
}
