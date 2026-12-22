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

use mod_interactivevideo\local\videosource\activity;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

/**
 * Whom the activity lets in when the script or web service of a video source asks. Each refusal has its accepted call.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\videosource\activity
 */
final class videosource_activity_test extends \advanced_testcase {
    /** @var string The URL the activity stores. */
    private const STORED = 'https://videos.example.test/managed/stored';

    /** @var \stdClass The course. */
    private $course;

    /** @var int The course module id. */
    private $cmid;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course();
        $this->cmid = (int) $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id, 'videourl' => self::STORED, 'type' => 'fixturetube',
        ])->cmid;
    }

    /**
     * What a call answers: 'allowed', 'login' or 'capability'. Each call is a request of its own.
     *
     * @param string $method The method of the activity class.
     * @param int $id Its argument.
     * @return string
     */
    private function ask(string $method, int $id): string {
        global $PAGE;
        $PAGE = new \moodle_page();
        \course_modinfo::clear_instance_cache();
        try {
            activity::$method($id);
            return 'allowed';
        } catch (\require_login_exception $e) {
            return 'login';
        } catch (\required_capability_exception $e) {
            return 'capability';
        }
    }

    /**
     * Log in as a new user of the course.
     *
     * @param string $role The role.
     * @return \stdClass
     */
    private function login_as(string $role): \stdClass {
        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role);
        $this->setUser($user);
        return $user;
    }

    /**
     * Set a permission of a role in the course.
     *
     * @param string $role The role.
     * @param string $capability The capability.
     * @param int $permission The permission.
     * @return void
     */
    private function permit(string $role, string $capability, int $permission): void {
        global $DB;
        $roleid = $DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
        assign_capability($capability, $permission, $roleid, \context_course::instance($this->course->id)->id, true);
    }

    /**
     * The answer is what the activity stores, whatever the request carries.
     */
    public function test_the_answer_is_what_is_stored(): void {
        global $DB;
        $this->login_as('editingteacher');
        $_POST['videourl'] = $_GET['videourl'] = 'https://videos.example.test/managed/other';
        foreach (['require_playback', 'require_edit', 'require_poster'] as $method) {
            $this->assertSame('allowed', $this->ask($method, $this->cmid));
            $answer = activity::$method($this->cmid);
            $this->assertSame(self::STORED, $answer->videourl, $method);
            $this->assertSame('fixturetube', $answer->type, $method);
            $this->assertSame($this->cmid, $answer->cmid, $method);
            $this->assertSame((int) $this->course->id, $answer->courseid, $method);
            $this->assertEquals(\context_module::instance($this->cmid)->id, $answer->context->id, $method);
        }
        unset($_POST['videourl'], $_GET['videourl']);

        $DB->set_field('interactivevideo', 'source', 'file', ['course' => $this->course->id]);
        $answer = activity::require_playback($this->cmid);
        $this->assertSame('html5video', $answer->type);
        $this->assertSame('', $answer->videourl);
    }

    /**
     * An id that is not an interactive video's is refused as one the user may not enter.
     */
    public function test_an_unknown_id_is_refused(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->login_as('editingteacher');
        foreach (['require_playback', 'require_edit', 'require_poster'] as $method) {
            foreach ([(int) $page->cmid, $this->cmid + 100000, 0, -1] as $id) {
                $this->assertSame('login', $this->ask($method, $id), "$method $id");
            }
            $this->assertSame('allowed', $this->ask($method, $this->cmid), $method);
        }
    }

    /**
     * A user outside the course is refused.
     */
    public function test_a_user_outside_the_course_is_refused(): void {
        // The capability alone, given here to every user of the site, does not let anyone into the course.
        $this->permit('user', 'mod/interactivevideo:view', CAP_ALLOW);
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertTrue(has_capability('mod/interactivevideo:view', \context_module::instance($this->cmid)));
        $this->assertSame('login', $this->ask('require_playback', $this->cmid));
        $this->assertSame('login', $this->ask('require_poster', $this->cmid));
        $this->login_as('student');
        $this->assertSame('allowed', $this->ask('require_playback', $this->cmid));
        $this->assertSame('allowed', $this->ask('require_poster', $this->cmid));
    }

    /**
     * A user without the view capability is refused.
     */
    public function test_a_user_without_the_view_capability_is_refused(): void {
        $this->permit('student', 'mod/interactivevideo:view', CAP_PROHIBIT);
        $student = $this->login_as('student');
        $this->assertNotSame('allowed', $this->ask('require_playback', $this->cmid));
        $this->assertNotSame('allowed', $this->ask('require_poster', $this->cmid));

        $this->permit('student', 'mod/interactivevideo:view', CAP_ALLOW);
        $this->setUser($student);
        $this->assertSame('allowed', $this->ask('require_playback', $this->cmid));
        $this->assertSame('allowed', $this->ask('require_poster', $this->cmid));
    }

    /**
     * A learner may not watch a hidden activity, nor see its poster.
     */
    public function test_a_hidden_activity_is_refused(): void {
        set_coursemodule_visible($this->cmid, 0);
        $this->login_as('student');
        $this->assertSame('login', $this->ask('require_playback', $this->cmid));
        $this->assertSame('login', $this->ask('require_poster', $this->cmid));
        $this->login_as('editingteacher');
        $this->assertSame('allowed', $this->ask('require_playback', $this->cmid));
        $this->assertSame('allowed', $this->ask('require_poster', $this->cmid));
    }

    /**
     * A learner sees the poster of an activity shown with a restriction, and may not watch it yet.
     */
    public function test_the_poster_of_a_restricted_activity(): void {
        global $CFG, $DB;
        $CFG->enableavailability = 1;
        $restrict = function (bool $shown): void {
            global $DB;
            $tree = ['op' => '&', 'showc' => [$shown], 'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]]];
            $DB->set_field('course_modules', 'availability', json_encode($tree), ['id' => $this->cmid]);
            rebuild_course_cache($this->course->id, true);
        };
        $this->login_as('student');
        $restrict(true);
        $this->assertSame('allowed', $this->ask('require_poster', $this->cmid));
        $this->assertSame('login', $this->ask('require_playback', $this->cmid));
        $restrict(false);
        $this->assertSame('login', $this->ask('require_poster', $this->cmid));

        // The activity is shown with its restriction, in a section that is not shown at all.
        $restrict(true);
        $this->assertSame('allowed', $this->ask('require_poster', $this->cmid));
        $tree = ['op' => '&', 'showc' => [false], 'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]]];
        $section = $DB->get_field('course_modules', 'section', ['id' => $this->cmid]);
        $DB->set_field('course_sections', 'availability', json_encode($tree), ['id' => $section]);
        rebuild_course_cache($this->course->id, true);
        $this->assertTrue(get_fast_modinfo($this->course)->get_cm($this->cmid)->is_visible_on_course_page());
        $this->assertSame('login', $this->ask('require_poster', $this->cmid));
    }

    /**
     * Editing and adding each need their own capability.
     */
    public function test_editing_and_adding_need_their_capabilities(): void {
        $this->login_as('student');
        $this->assertSame('capability', $this->ask('require_edit', $this->cmid));
        $this->assertSame('capability', $this->ask('require_add', $this->course->id));

        $teacher = $this->login_as('editingteacher');
        $this->assertSame('allowed', $this->ask('require_edit', $this->cmid));
        $this->assertSame('allowed', $this->ask('require_add', $this->course->id));
        $this->assertEquals(
            \context_course::instance($this->course->id)->id,
            activity::require_add($this->course->id)->id
        );

        foreach (['mod/interactivevideo:addinstance', 'moodle/course:manageactivities'] as $capability) {
            $this->permit('editingteacher', $capability, CAP_PROHIBIT);
            $this->setUser($teacher);
            $this->assertSame('allowed', $this->ask('require_edit', $this->cmid));
            $this->assertSame('capability', $this->ask('require_add', $this->course->id), $capability);
            $this->permit('editingteacher', $capability, CAP_ALLOW);
            $this->setUser($teacher);
            $this->assertSame('allowed', $this->ask('require_add', $this->course->id));
        }
    }

    /**
     * A teacher whose enrolment was suspended is refused, even where guests may enter the course.
     */
    public function test_a_suspended_teacher_is_refused(): void {
        global $DB;
        $teacher = $this->login_as('editingteacher');
        $guest = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        enrol_get_plugin('guest')->update_status($guest, ENROL_INSTANCE_ENABLED);
        $manual = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($manual, $teacher->id, ENROL_USER_SUSPENDED);

        $this->setUser($teacher);
        $this->assertSame('allowed', $this->ask('require_playback', $this->cmid));
        $this->assertTrue(has_capability('mod/interactivevideo:edit', \context_module::instance($this->cmid)));
        $this->assertTrue(has_capability('mod/interactivevideo:addinstance', \context_course::instance($this->course->id)));
        $this->assertSame('login', $this->ask('require_edit', $this->cmid));
        $this->assertSame('login', $this->ask('require_add', $this->course->id));

        enrol_get_plugin('manual')->update_user_enrol($manual, $teacher->id, ENROL_USER_ACTIVE);
        $this->setUser($teacher);
        $this->assertSame('allowed', $this->ask('require_edit', $this->cmid));
        $this->assertSame('allowed', $this->ask('require_add', $this->course->id));
    }

    /**
     * A course that does not exist is refused as one the user may not enter.
     */
    public function test_an_unknown_course_is_refused(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        foreach ([(int) $this->course->id, (int) $this->course->id + 100000, 0, -1] as $id) {
            $this->assertSame('login', $this->ask('require_add', $id), (string) $id);
        }
    }
}
