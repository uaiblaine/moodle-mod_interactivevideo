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

use core_courseformat\local\overview\overviewfactory;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The counts on core's activity overview follow separate groups and the reachable interactions.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\courseformat\overview::class)]
final class overview_groups_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass A tutor in group A without moodle/site:accessallgroups. */
    private $tutor;

    /** @var \stdClass A viewer holding moodle/site:accessallgroups, in no group. */
    private $manager;

    /** @var \stdClass[] Learners: two in group A, one in group B, one in none. */
    private $learners;

    /**
     * A course with groups A and B, a group tutor, a manager and four learners.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $groupa = $generator->create_group(['courseid' => $this->course->id]);
        $groupb = $generator->create_group(['courseid' => $this->course->id]);

        $system = \context_system::instance()->id;
        $tutorrole = (int) create_role('Overview tutor', 'ivoverviewtutor', '');
        $managerrole = (int) create_role('Overview manager', 'ivoverviewmanager', '');
        foreach ([$tutorrole, $managerrole] as $roleid) {
            assign_capability('mod/interactivevideo:view', CAP_ALLOW, $roleid, $system);
            assign_capability('mod/interactivevideo:viewreport', CAP_ALLOW, $roleid, $system);
        }
        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $managerrole, $system);

        $this->tutor = $generator->create_user();
        $this->manager = $generator->create_user();
        $generator->enrol_user($this->tutor->id, $this->course->id, $tutorrole);
        $generator->enrol_user($this->manager->id, $this->course->id, $managerrole);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $this->tutor->id]);

        $this->learners = [];
        foreach (['a1', 'a2', 'b1', 'none'] as $key) {
            $this->learners[$key] = $generator->create_and_enrol($this->course, 'student');
        }
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $this->learners['a1']->id]);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $this->learners['a2']->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $this->learners['b1']->id]);
    }

    /**
     * An activity in a group mode whose four learners have each started, three of them completed and ended.
     *
     * @param int $groupmode SEPARATEGROUPS, VISIBLEGROUPS or NOGROUPS.
     * @param array $extra Further instance fields.
     * @return \cm_info
     */
    private function activity(int $groupmode, array $extra = []): \cm_info {
        global $DB;
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'groupmode' => $groupmode,
        ] + $extra);
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item($instance, ['timestamp' => 5.0]);
        foreach (['a1' => true, 'a2' => true, 'b1' => true, 'none' => false] as $key => $done) {
            $DB->insert_record('interactivevideo_completion', (object) [
                'cmid' => $instance->id,
                'userid' => $this->learners[$key]->id,
                'timecreated' => time(),
                'timecompleted' => $done ? time() : 0,
                'timeended' => $done ? time() : 0,
                'completeditems' => '[]',
                'completiondetails' => '[]',
                'completionpercentage' => 0,
                'xp' => 0,
            ]);
        }
        return get_fast_modinfo($this->course)->get_cm($instance->cmid);
    }

    /**
     * The three student counts the overview shows a viewer, as "n / total" strings.
     *
     * @param \cm_info $cm The activity.
     * @param \stdClass $viewer The viewer.
     * @return string[] Keyed started, completed, ended.
     */
    private function counts(\cm_info $cm, \stdClass $viewer): array {
        $this->setUser($viewer);
        $items = overviewfactory::create($cm)->get_extra_overview_items();
        return [
            'started' => $items['studentstarted']->get_content(),
            'completed' => $items['studentcompleted']->get_content(),
            'ended' => $items['studentended']->get_content(),
        ];
    }

    /**
     * A tutor under separate groups counts their group's learners, against their group's denominator.
     *
     * @return void
     */
    public function test_separate_groups_narrow_the_counts(): void {
        $cm = $this->activity(SEPARATEGROUPS);
        // Group A holds the tutor and two learners; the tutor is enrolled, so the denominator is three.
        $this->assertSame(
            ['started' => '2 / 3', 'completed' => '2 / 3', 'ended' => '2 / 3'],
            $this->counts($cm, $this->tutor)
        );
    }

    /**
     * Controls: visible groups, and a viewer with accessallgroups, count every learner.
     *
     * @return void
     */
    public function test_open_viewers_count_everyone(): void {
        $visible = $this->activity(VISIBLEGROUPS);
        // Six enrolled: the tutor, the manager and four learners.
        $everyone = ['started' => '4 / 6', 'completed' => '3 / 6', 'ended' => '3 / 6'];
        $this->assertSame($everyone, $this->counts($visible, $this->tutor));

        $separate = $this->activity(SEPARATEGROUPS);
        $this->assertSame($everyone, $this->counts($separate, $this->manager));

        $none = $this->activity(NOGROUPS);
        $this->assertSame($everyone, $this->counts($none, $this->tutor));
    }

    /**
     * A user with a completion row who is not enrolled is not counted, as the denominator does not count them.
     *
     * @return void
     */
    public function test_users_not_enrolled_are_not_counted(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $cm = $this->activity(SEPARATEGROUPS);
        $groupa = $DB->get_record('groups_members', ['userid' => $this->tutor->id], 'groupid', MUST_EXIST)->groupid;

        // A member of the tutor's group whose enrolment is gone, and a never-enrolled user, both with rows.
        $leaver = $generator->create_user();
        $generator->enrol_user($leaver->id, $this->course->id);
        $generator->create_group_member(['groupid' => $groupa, 'userid' => $leaver->id]);
        $stranger = $generator->create_user();
        foreach ([$leaver, $stranger] as $user) {
            $DB->insert_record('interactivevideo_completion', (object) [
                'cmid' => $cm->instance,
                'userid' => $user->id,
                'timecreated' => time(),
                'timecompleted' => time(),
                'timeended' => time(),
                'completeditems' => '[]',
                'completiondetails' => '[]',
                'completionpercentage' => 0,
                'xp' => 0,
            ]);
        }
        $plugin = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $plugin->unenrol_user($instance, $leaver->id);
        // Unenrolling removes the group membership too; put it back so the row is a member without an enrolment.
        $generator->create_group_member(['groupid' => $groupa, 'userid' => $leaver->id]);

        $this->assertSame(
            ['started' => '2 / 3', 'completed' => '2 / 3', 'ended' => '2 / 3'],
            $this->counts($cm, $this->tutor)
        );
        $this->assertSame(
            ['started' => '4 / 6', 'completed' => '3 / 6', 'ended' => '3 / 6'],
            $this->counts($cm, $this->manager)
        );
    }

    /**
     * A tutor in no group sees zero, not everyone.
     *
     * @return void
     */
    public function test_tutor_in_no_group_sees_zero(): void {
        global $DB;
        $cm = $this->activity(SEPARATEGROUPS);
        $DB->delete_records('groups_members', ['userid' => $this->tutor->id]);
        $this->assertSame(
            ['started' => '0 / 0', 'completed' => '0 / 0', 'ended' => '0 / 0'],
            $this->counts($cm, $this->tutor)
        );
    }

    /**
     * An end of 0 means untrimmed, so the interaction still counts; a real window still excludes it.
     *
     * @return void
     */
    public function test_untrimmed_window_keeps_the_interactions(): void {
        $this->setUser($this->learners['a1']);
        $untrimmed = $this->activity(NOGROUPS, ['starttime' => 0, 'endtime' => 0]);
        $items = overviewfactory::create($untrimmed)->get_extra_overview_items();
        $this->assertSame(1, $items['interactions']->get_value());

        // The item sits at 5 s; a window that ends at 3 s leaves it out.
        $trimmed = $this->activity(NOGROUPS, ['starttime' => 0, 'endtime' => 3]);
        $items = overviewfactory::create($trimmed)->get_extra_overview_items();
        $this->assertSame(0, $items['interactions']->get_value());
    }

    /**
     * Content types match exactly, so a type whose name is a substring of an enabled one is not reachable.
     *
     * @return void
     */
    public function test_type_match_is_exact(): void {
        $cm = $this->activity(NOGROUPS);
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item((object) ['id' => $cm->instance, 'course' => $this->course->id], ['type' => 'rich']);
        $this->setUser($this->learners['a1']);
        $items = overviewfactory::create($cm)->get_extra_overview_items();
        $this->assertSame(1, $items['interactions']->get_value());
    }

    /**
     * The activity card's analytics window treats an end that is not after the start as untrimmed.
     *
     * The card is drawn by lib.php's course-page callback, which needs a page to render; the rule is
     * pinned by reading it, as the window the card shares with {@see \interactivevideo_util::get_reachable_gradable_items()}.
     *
     * @return void
     */
    public function test_the_card_window_has_an_untrimmed_case(): void {
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $this->assertMatchesRegularExpression(
            '/\$trimmed = \(float\) \$interactivevideo->endtime > \(float\) \$interactivevideo->starttime;\s+'
                . 'return \$item->type === \'analytics\'\s+&& \(!\$trimmed\s+\|\|/',
            $source
        );
    }
}
