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

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A content bank item must be authorised against the context it actually lives in.
 *
 * Content bank resolves an item by id regardless of context, so the endpoint ignores the contextid
 * the caller supplies: it derives the item's own context, validates it, and requires the capability
 * plus is_view_allowed() there. Each test runs in its own process because the endpoint loads core's
 * content bank and its H5P content type, and no test here needs to share that state.
 *
 * @package    ivplugin_contentbank
 * @category   test
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @runTestsInSeparateProcesses
 */
#[CoversClass(\ivplugin_contentbank\external\getitem::class)]
final class getitem_access_test extends \advanced_testcase {
    /**
     * Create a content bank item in a course.
     *
     * @param \stdClass $course The course.
     * @return array [contextid, contentid]
     */
    private function make_item(\stdClass $course): array {
        global $CFG;
        $context = \context_course::instance($course->id);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_contentbank');
        // A real package: the H5P content type shows an item only once it is deployed, and the generator's default
        // file is a few bytes of text that never unzips, so no teacher could ever be allowed to view it.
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

        /* Authorisation is decided in the item's own course, where validate_context() refuses a teacher
           with no role. The common ancestor is asserted because which guard speaks is an implementation
           detail: required_capability_exception and require_login_exception both extend it. */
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
}
