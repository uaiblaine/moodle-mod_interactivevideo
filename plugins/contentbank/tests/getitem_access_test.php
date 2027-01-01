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

namespace ivplugin_contentbank;

use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/lapsed_staff_fixtures.php');

/**
 * A content bank item must be authorised against the context it actually lives in.
 *
 * Content bank resolves an item by id regardless of context, so a capability proven against the
 * contextid the caller supplied said nothing about the item they then read. The endpoint now
 * ignores that parameter: it derives the item's own context, validates it, and requires the
 * capability plus is_view_allowed() there.
 *
 * @package    ivplugin_contentbank
 * @category   test
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \ivplugin_contentbank\external\getitem
 *
 * Kept isolated as it arrived: the endpoint drags core's content bank machinery and its H5P
 * content type into the process, and nothing here needs to share it with another test.
 *
 * @runTestsInSeparateProcesses
 */
final class getitem_access_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /**
     * Create a content bank item in a course.
     *
     * @param \stdClass $course The course.
     * @return array [contextid, contentid]
     */
    private function make_item(\stdClass $course): array {
        global $CFG;
        $context = \context_course::instance($course->id);
        // A real package: the H5P content type shows an item only once it is deployed, and the generator's default
        // file is a few bytes of text that never unzips, so no teacher could ever be allowed to view it.
        $generator = $this->getDataGenerator()->get_plugin_generator('core_contentbank');
        $contents = $generator->generate_contentbank_data(
            'contenttype_h5p',
            1,
            (int) get_admin()->id,
            $context,
            true,
            $CFG->dirroot . '/h5p/tests/fixtures/filltheblanks.h5p'
        );
        $content = reset($contents);
        // Deploy it, as core's content_h5p_test does, so its H5P entry exists; the player wants a logged-in user, and
        // every caller sets its own one afterwards.
        $this->setAdminUser();
        new \core_h5p\player($content->get_file_url(), new \stdClass(), true);

        return [$context->id, $content->get_id()];
    }

    /**
     * A teacher may render an item that lives in their own course.
     */
    public function test_item_in_own_course_is_allowed(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$contextid, $contentid] = $this->make_item($course);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $result = \ivplugin_contentbank\external\getitem::execute($contentid, $contextid);

        $this->assertArrayHasKey('item', $result);
    }

    /**
     * A teacher may not render an item belonging to a course they have no access to.
     */
    public function test_item_from_another_course_is_refused(): void {
        $this->resetAfterTest();
        $mycourse = $this->getDataGenerator()->create_course();
        $othercourse = $this->getDataGenerator()->create_course();
        [, $foreigncontentid] = $this->make_item($othercourse);
        $mycontextid = \context_course::instance($mycourse->id)->id;

        $teacher = $this->getDataGenerator()->create_and_enrol($mycourse, 'editingteacher');
        $this->setUser($teacher);

        /* The supplied context is ignored, so authorisation is decided in the item's own course:
           validate_context() gets there first and refuses a teacher with no role in it. The common
           ancestor is asserted because which of the two guards speaks is an implementation detail
           -- required_capability_exception and require_login_exception both extend it. */
        $this->expectException(\moodle_exception::class);
        \ivplugin_contentbank\external\getitem::execute($foreigncontentid, $mycontextid);
    }

    /**
     * A teacher in both courses may still reach the item.
     */
    public function test_item_is_allowed_when_teacher_has_access_in_both(): void {
        $this->resetAfterTest();
        $mycourse = $this->getDataGenerator()->create_course();
        $othercourse = $this->getDataGenerator()->create_course();
        [, $foreigncontentid] = $this->make_item($othercourse);
        $mycontextid = \context_course::instance($mycourse->id)->id;

        $teacher = $this->getDataGenerator()->create_and_enrol($mycourse, 'editingteacher');
        $this->getDataGenerator()->enrol_user($teacher->id, $othercourse->id, 'editingteacher');
        $this->setUser($teacher);

        $result = \ivplugin_contentbank\external\getitem::execute($foreigncontentid, $mycontextid);

        $this->assertArrayHasKey('item', $result);
    }

    /**
     * An unknown item id is refused rather than silently rendering nothing.
     */
    public function test_unknown_item_is_refused(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $contextid = \context_course::instance($course->id)->id;
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $this->expectException(\dml_missing_record_exception::class);
        \ivplugin_contentbank\external\getitem::execute(-1, $contextid);
    }

    /**
     * The picker's list and preview refuse a teacher whose enrolment lapsed in a guest-open course.
     *
     * Both serve the authoring form only (learners render an item through the activity's getcontent fragment), so
     * they are staff doors: the role the lapsed enrolment left still holds moodle/contentbank:access, and
     * validate_context() lets the teacher in as a temporary guest. The control is the same calls accepted once the
     * enrolment is active again.
     *
     * Changes that must make it fail: either endpoint deciding on the capability alone.
     */
    public function test_the_picker_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$contextid, $contentid] = $this->make_item($course);
        $teacher = $this->lapsed_teacher($course, 'moodle/contentbank:access');

        $this->assertSame(
            'requireloginerror',
            $this->answer(fn() => \ivplugin_contentbank\external\getitems::execute($contextid))
        );
        $this->assertSame(
            'requireloginerror',
            $this->answer(fn() => \ivplugin_contentbank\external\getitem::execute($contentid, $contextid))
        );

        $this->reactivate($teacher, $course);
        $list = \ivplugin_contentbank\external\getitems::execute($contextid);
        $this->assertSame([$contentid], array_map('intval', array_column(json_decode($list['contents'], true), 'id')));
        $this->assertArrayHasKey('item', \ivplugin_contentbank\external\getitem::execute($contentid, $contextid));
    }
}
