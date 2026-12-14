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

use mod_interactivevideo\local\course_entry;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * ajax.php's course context plus cmid: the course is entered first, and every refused cmid answers alike.
 *
 * ajax.php cannot run under PHPUnit; its remap is one call to {@see course_entry::require_activity_in_course()},
 * which these tests drive, and the last test holds ajax.php to that call.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(course_entry::class, 'require_activity_in_course')]
final class ajax_course_activity_test extends \advanced_testcase {
    /**
     * The answer a refused call gives, as a caller sees it.
     *
     * @param \context $context The posted context.
     * @param int $cmid The posted cmid.
     * @return array [exception class, error code, message]
     */
    private function refusal(\context $context, int $cmid): array {
        try {
            course_entry::require_activity_in_course($context, $cmid);
        } catch (\moodle_exception $e) {
            return [get_class($e), $e->errorcode, $e->getMessage()];
        }
        $this->fail("cmid {$cmid} was accepted");
    }

    /**
     * A cmid that names nothing, an activity of another course and one of another type give one answer, and an
     * activity of the course is the context the request works in.
     *
     * The teacher teaches both courses, so the other course's activity is refused for being elsewhere, not for
     * being out of reach.
     */
    public function test_every_refused_cmid_answers_alike(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $othervideo = $generator->create_module('interactivevideo', ['course' => $othercourse->id]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $generator->enrol_user($teacher->id, $othercourse->id, 'editingteacher');
        $this->setUser($teacher);
        $coursecontext = \context_course::instance($course->id);

        // Control: the course's own activity.
        $resolved = course_entry::require_activity_in_course($coursecontext, (int) $video->cmid);
        $this->assertSame((int) \context_module::instance($video->cmid)->id, (int) $resolved->id);

        $missing = $this->refusal($coursecontext, (int) $othervideo->cmid + 1000);
        $this->assertSame([\core\exception\moodle_exception::class, 'invalidcoursemodule'], array_slice($missing, 0, 2));
        $this->assertSame($missing, $this->refusal($coursecontext, (int) $othervideo->cmid), 'another course');
        $this->assertSame($missing, $this->refusal($coursecontext, (int) $page->cmid), 'another module type');
    }

    /**
     * A hidden activity answers as a missing one to a learner, who is not shown it; the visible one is the control.
     */
    public function test_a_hidden_activity_answers_as_a_missing_one(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $visible = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $hidden = $generator->create_module('interactivevideo', ['course' => $course->id, 'visible' => 0]);
        $this->setUser($generator->create_and_enrol($course, 'student'));
        $coursecontext = \context_course::instance($course->id);

        $resolved = course_entry::require_activity_in_course($coursecontext, (int) $visible->cmid);
        $this->assertSame((int) \context_module::instance($visible->cmid)->id, (int) $resolved->id, 'control');

        $this->assertSame(
            $this->refusal($coursecontext, (int) $hidden->cmid + 1000),
            $this->refusal($coursecontext, (int) $hidden->cmid)
        );
    }

    /**
     * A user who may not enter the course is refused by the entry, whatever the cmid, so an activity of the course
     * and a cmid that names nothing get the same answer. Enrolled, the same user is let through.
     */
    public function test_a_user_who_may_not_enter_is_refused_before_the_lookup(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $user = $generator->create_user();
        $this->setUser($user);
        $coursecontext = \context_course::instance($course->id);

        $real = $this->refusal($coursecontext, (int) $video->cmid);
        $this->assertSame(\core\exception\require_login_exception::class, $real[0]);
        $this->assertSame($real, $this->refusal($coursecontext, (int) $video->cmid + 1000));

        // Control: the same user, enrolled.
        $generator->enrol_user($user->id, $course->id, 'student');
        $this->setUser($user);
        $resolved = course_entry::require_activity_in_course($coursecontext, (int) $video->cmid);
        $this->assertSame((int) \context_module::instance($video->cmid)->id, (int) $resolved->id);
    }

    /**
     * ajax.php remaps a course context and a cmid through that call, and looks the cmid up nowhere else first.
     */
    public function test_ajax_remaps_through_the_entry_rule(): void {
        global $CFG;
        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $head = substr($ajax, 0, (int) strpos($ajax, 'switch ($action)'));
        $this->assertStringContainsString(
            'course_entry::require_activity_in_course($context, $cmid)',
            $head
        );
        $this->assertStringNotContainsString('get_coursemodule_from_id(', $head);
    }
}
