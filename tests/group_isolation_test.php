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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

/**
 * Under separate groups, another learner's data is reached only across a shared group.
 *
 * The actor is a group tutor: a role holding viewreport and editreport but not
 * moodle/site:accessallgroups, a member of group A. Each endpoint is refused for the learner of group B
 * and answered for the learner of group A, which is the control. The ajax.php actions are exercised
 * through the sequence of calls each one makes, and test_ajax_actions_keep_the_checks() ties each action
 * to that sequence.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\local\group_visibility::class)]
#[CoversMethod(\interactivevideo_util::class, 'require_user_in_visible_group')]
#[CoversMethod(\interactivevideo_util::class, 'require_user_access')]
#[CoversMethod(\interactivevideo_util::class, 'resolve_log_userids')]
#[CoversMethod(\interactivevideo_util::class, 'get_owned_completion_record')]
#[CoversMethod(\interactivevideo_util::class, 'override_completion_xp')]
#[CoversFunction('interactivevideo_can_access_log_file')]
final class group_isolation_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The tutor, a member of group A, without moodle/site:accessallgroups. */
    private $tutor;

    /** @var \stdClass A learner in group A. */
    private $learnera;

    /** @var \stdClass A learner in group B. */
    private $learnerb;

    /** @var \stdClass A learner in no group. */
    private $learnern;

    /** @var int The tutor's role. */
    private $tutorroleid;

    /**
     * Two groups, a tutor and a learner in A, a learner in B, a learner in none.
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

        // A role built for the purpose, so nothing but these three capabilities is held.
        $this->tutorroleid = (int) create_role('Group tutor', 'ivgrouptutor', '');
        $system = \context_system::instance()->id;
        foreach (['view', 'viewreport', 'editreport'] as $cap) {
            assign_capability('mod/interactivevideo:' . $cap, CAP_ALLOW, $this->tutorroleid, $system);
        }

        $this->tutor = $generator->create_user();
        $generator->enrol_user($this->tutor->id, $this->course->id, $this->tutorroleid);
        $this->learnera = $generator->create_and_enrol($this->course, 'student');
        $this->learnerb = $generator->create_and_enrol($this->course, 'student');
        $this->learnern = $generator->create_and_enrol($this->course, 'student');

        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $this->tutor->id]);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $this->learnera->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $this->learnerb->id]);
    }

    /**
     * An activity in a group mode, with one interaction.
     *
     * @param int $groupmode SEPARATEGROUPS, VISIBLEGROUPS or NOGROUPS.
     * @return array [\stdClass instance, \stdClass cm, \context_module context, \stdClass item]
     */
    private function activity(int $groupmode = SEPARATEGROUPS): array {
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'groupmode' => $groupmode,
        ]);
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $item = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($instance, ['xp' => 10]);
        return [$instance, $cm, \context_module::instance($cm->id), $item];
    }

    /**
     * A completion row with the interaction done, and one log row of it with an attached file.
     *
     * @param \stdClass $instance The activity.
     * @param \context_module $context Its context.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return array [int completion id, int log id]
     */
    private function seed(\stdClass $instance, \context_module $context, \stdClass $item, int $userid): array {
        global $DB;
        $completionid = (int) $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instance->id,
            'userid' => $userid,
            'timecreated' => time(),
            'timecompleted' => 0,
            'completeditems' => json_encode([(string) $item->id]),
            'completiondetails' => json_encode([json_encode(['id' => $item->id, 'xp' => 10])]),
            'completionpercentage' => 100,
            'xp' => 10,
        ]);
        $logid = (int) $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $instance->id,
            'annotationid' => $item->id,
            'completionid' => $completionid,
            'char1' => 'richtext',
            'text1' => 'answer',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'attachments',
            'itemid' => $logid,
            'filepath' => '/',
            'filename' => 'answer.txt',
        ], 'answer');
        return [$completionid, $logid];
    }

    /**
     * Run a call and return the error code it was refused with, or null when it was answered.
     *
     * @param callable $call The call.
     * @return string|null
     */
    private function refusal(callable $call): ?string {
        try {
            $call();
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
        return null;
    }

    /**
     * The row of a completion record, for comparing before and after a refused write.
     *
     * @param int $completionid The record.
     * @return \stdClass
     */
    private function completion_row(int $completionid): \stdClass {
        global $DB;
        return $DB->get_record('interactivevideo_completion', ['id' => $completionid], '*', MUST_EXIST);
    }

    /**
     * Save one interaction's progress the way ajax.php's save_progress action does.
     *
     * @param \stdClass $instance The activity.
     * @param \context_module $context Its context.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner named by the request.
     * @return void
     */
    private function save_progress(\stdClass $instance, \context_module $context, \stdClass $item, int $userid): void {
        \interactivevideo_util::require_user_access($userid, $context, 'mod/interactivevideo:editreport');
        \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            json_encode([]),
            json_encode(['id' => $item->id, 'hasDetails' => true]),
            true,
            'richtext',
            'log detail text',
            0,
            0,
            0,
            0,
            0,
            true,
            0
        );
    }

    /**
     * get_progress: the tutor reads a learner of their group and not one of the other.
     *
     * @return void
     */
    public function test_get_progress(): void {
        [$instance, , $context] = $this->activity();
        $this->setUser($this->tutor);
        $read = function (int $userid) use ($instance, $context) {
            \interactivevideo_util::require_user_access($userid, $context);
            return \interactivevideo_util::get_progress($instance->id, $userid);
        };

        $this->assertNull($this->refusal(fn() => $read((int) $this->learnera->id)), 'control: own group');
        $this->assertSame('groupnotamember', $this->refusal(fn() => $read((int) $this->learnerb->id)));
    }

    /**
     * get_log: the tutor reads a log of their group and not one of the other.
     *
     * @return void
     */
    public function test_get_log(): void {
        [$instance, , $context, $item] = $this->activity();
        $this->seed($instance, $context, $item, (int) $this->learnera->id);
        $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $this->setUser($this->tutor);
        $read = function (int $userid) use ($instance, $context, $item) {
            \interactivevideo_util::require_user_access($userid, $context);
            return \interactivevideo_util::get_log($userid, $instance->id, $item->id, $context->id);
        };

        $this->assertSame('answer', $read((int) $this->learnera->id)->text1, 'control: own group');
        $this->assertSame('groupnotamember', $this->refusal(fn() => $read((int) $this->learnerb->id)));
    }

    /**
     * get_cm_completion: the tutor reads the completion of their group and not of the other.
     *
     * @return void
     */
    public function test_get_cm_completion(): void {
        [, $cm, $context] = $this->activity();
        $this->setUser($this->tutor);
        $read = function (int $userid) use ($cm, $context) {
            \interactivevideo_util::require_user_access($userid, $context);
            return \interactivevideo_util::get_cm_completion($cm->id, $userid, $this->course->id, $context->id);
        };

        $this->assertNull($this->refusal(fn() => $read((int) $this->learnera->id)), 'control: own group');
        $this->assertSame('groupnotamember', $this->refusal(fn() => $read((int) $this->learnerb->id)));
    }

    /**
     * save_progress for another learner: refused across groups, and the other learner's row is intact.
     *
     * @return void
     */
    public function test_save_progress_for_another_learner(): void {
        global $DB;
        [$instance, , $context] = $this->activity();
        $second = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($instance, ['xp' => 10]);
        [$completionb] = $this->seed($instance, $context, $second, (int) $this->learnerb->id);
        $before = $this->completion_row($completionb);
        $this->setUser($this->tutor);

        $this->assertSame(
            'groupnotamember',
            $this->refusal(fn() => $this->save_progress($instance, $context, $second, (int) $this->learnerb->id))
        );
        $this->assertEquals($before, $this->completion_row($completionb));

        $this->save_progress($instance, $context, $second, (int) $this->learnera->id);
        $this->assertTrue(
            $DB->record_exists('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $this->learnera->id]),
            'control: own group'
        );
    }

    /**
     * save_log for another learner: refused across groups, and nothing is written for them.
     *
     * @return void
     */
    public function test_save_log_for_another_learner(): void {
        global $DB;
        [$instance, , $context, $item] = $this->activity();
        $this->setUser($this->tutor);
        $write = function (int $userid) use ($instance, $context, $item) {
            \interactivevideo_util::require_user_access($userid, $context, 'mod/interactivevideo:editreport');
            return \interactivevideo_util::save_log(
                $userid,
                $item->id,
                $instance->id,
                json_encode(['text1' => 'written by the tutor', 'char1' => 'richtext']),
                $context->id,
                0
            );
        };

        $this->assertSame('groupnotamember', $this->refusal(fn() => $write((int) $this->learnerb->id)));
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['userid' => $this->learnerb->id]));

        $write((int) $this->learnera->id);
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['userid' => $this->learnera->id]), 'control');
    }

    /**
     * get_logs_by_userids: a list naming a learner of another group is refused whole.
     *
     * @return void
     */
    public function test_get_logs_by_userids(): void {
        [$instance, , $context, $item] = $this->activity();
        $this->seed($instance, $context, $item, (int) $this->learnera->id);
        $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $this->setUser($this->tutor);
        $read = function (array $userids) use ($instance, $context, $item) {
            $userids = \interactivevideo_util::resolve_log_userids($context, $userids);
            return \interactivevideo_util::get_logs_by_userids($userids, $item->id, $context->id, '', $instance->id);
        };

        $logs = $read([(int) $this->learnera->id]);
        $this->assertSame([(int) $this->learnera->id], array_map(fn($log) => (int) $log->userid, $logs), 'control');
        $this->assertSame(
            'groupnotamember',
            $this->refusal(fn() => $read([(int) $this->learnera->id, (int) $this->learnerb->id]))
        );
    }

    /**
     * delete_progress_by_id: refused across groups, and the other learner's row is intact.
     *
     * @return void
     */
    public function test_delete_progress_by_id(): void {
        global $DB;
        [$instance, , $context, $item] = $this->activity();
        [$completiona] = $this->seed($instance, $context, $item, (int) $this->learnera->id);
        [$completionb, $logb] = $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $this->setUser($this->tutor);
        $delete = fn(int $id) => \interactivevideo_util::delete_progress_by_id($context->id, $id, $this->course->id, $instance->id);

        $this->assertSame('groupnotamember', $this->refusal(fn() => $delete($completionb)));
        $this->assertTrue($DB->record_exists('interactivevideo_completion', ['id' => $completionb]));
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['id' => $logb]));

        $this->assertSame('deleted', $delete($completiona), 'control: own group');
        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['id' => $completiona]));
    }

    /**
     * delete_progress_by_ids: a batch naming a learner of another group deletes nothing.
     *
     * @return void
     */
    public function test_delete_progress_by_ids(): void {
        global $DB;
        [$instance, , $context, $item] = $this->activity();
        [$completiona] = $this->seed($instance, $context, $item, (int) $this->learnera->id);
        [$completionb] = $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $this->setUser($this->tutor);
        $delete = fn(array $ids) => \interactivevideo_util::delete_progress_by_ids(
            $context->id,
            $ids,
            $this->course->id,
            $instance->id
        );

        $this->assertSame('groupnotamember', $this->refusal(fn() => $delete([$completiona, $completionb])));
        $this->assertTrue($DB->record_exists('interactivevideo_completion', ['id' => $completiona]));
        $this->assertTrue($DB->record_exists('interactivevideo_completion', ['id' => $completionb]));

        $this->assertSame('deleted', $delete([$completiona]), 'control: own group');
        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['id' => $completiona]));
    }

    /**
     * delete_completion_data: refused across groups, and the other learner's row is intact.
     *
     * @return void
     */
    public function test_delete_completion_data(): void {
        global $DB;
        [$instance, , $context, $item] = $this->activity();
        [$completiona, $loga] = $this->seed($instance, $context, $item, (int) $this->learnera->id);
        [$completionb, $logb] = $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $before = $this->completion_row($completionb);
        $this->setUser($this->tutor);
        $clear = fn(int $id, int $userid) => \interactivevideo_util::delete_completion_data($id, $item->id, $userid, $context->id);

        $this->assertSame('groupnotamember', $this->refusal(fn() => $clear($completionb, (int) $this->learnerb->id)));
        $this->assertEquals($before, $this->completion_row($completionb));
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['id' => $logb]));

        $clear($completiona, (int) $this->learnera->id);
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['id' => $loga]), 'control: own group');
    }

    /**
     * override_completion_xp: refused across groups, and the other learner's XP is intact.
     *
     * @return void
     */
    public function test_override_completion_xp(): void {
        [$instance, , $context, $item] = $this->activity();
        [$completiona] = $this->seed($instance, $context, $item, (int) $this->learnera->id);
        [$completionb] = $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $before = $this->completion_row($completionb);
        $this->setUser($this->tutor);
        $override = fn(int $id, int $userid) => \interactivevideo_util::override_completion_xp(
            $id,
            $item->id,
            $userid,
            $context->id,
            4
        );

        $this->assertSame('groupnotamember', $this->refusal(fn() => $override($completionb, (int) $this->learnerb->id)));
        $this->assertEquals($before, $this->completion_row($completionb));

        $override($completiona, (int) $this->learnera->id);
        $this->assertEquals(4, (float) $this->completion_row($completiona)->xp, 'control: own group');
    }

    /**
     * The log file gate: the tutor downloads the files of their group's learner and not the other's.
     *
     * @return void
     */
    public function test_log_files(): void {
        [$instance, , $context, $item] = $this->activity();
        [, $loga] = $this->seed($instance, $context, $item, (int) $this->learnera->id);
        [, $logb] = $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $this->setUser($this->tutor);

        $this->assertTrue(interactivevideo_can_access_log_file($loga, $context, (int) $instance->id), 'control');
        $this->assertFalse(interactivevideo_can_access_log_file($logb, $context, (int) $instance->id));
    }

    /**
     * Under visible groups the same tutor reaches the other group's learner everywhere.
     *
     * @return void
     */
    public function test_visible_groups_restrict_nothing(): void {
        [$instance, , $context, $item] = $this->activity(VISIBLEGROUPS);
        [$completionb, $logb] = $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $this->setUser($this->tutor);
        $learnerb = (int) $this->learnerb->id;

        $this->assertNull($this->refusal(fn() => \interactivevideo_util::require_user_access($learnerb, $context)));
        $this->assertSame([$learnerb], \interactivevideo_util::resolve_log_userids($context, [$learnerb]));
        $this->assertNull($this->refusal(fn() => \interactivevideo_util::get_owned_completion_record($completionb, $context)));
        $this->assertTrue(interactivevideo_can_access_log_file($logb, $context, (int) $instance->id));
        \interactivevideo_util::override_completion_xp($completionb, $item->id, $learnerb, $context->id, 4);
        $this->assertEquals(4, (float) $this->completion_row($completionb)->xp);
    }

    /**
     * Under separate groups a learner still reads and writes their own data.
     *
     * @return void
     */
    public function test_learner_keeps_their_own_data(): void {
        [$instance, , $context, $item] = $this->activity();
        [$completionb, $logb] = $this->seed($instance, $context, $item, (int) $this->learnerb->id);
        $this->setUser($this->learnerb);
        $own = (int) $this->learnerb->id;

        // The precondition: a learner cannot see across groups either.
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $context));
        \interactivevideo_util::require_user_access($own, $context, 'mod/interactivevideo:editreport');
        $this->assertSame('answer', \interactivevideo_util::get_log($own, $instance->id, $item->id, $context->id)->text1);
        $this->assertSame([$own], \interactivevideo_util::resolve_log_userids($context, [(int) $this->learnera->id, $own]));
        $this->assertNull(
            $this->refusal(fn() => \interactivevideo_util::get_owned_completion_record($completionb, $context, $own))
        );
        $this->assertTrue(interactivevideo_can_access_log_file($logb, $context, (int) $instance->id));
    }

    /**
     * A learner in no group is out of a tutor's reach, and within reach of one with access to all groups.
     *
     * @return void
     */
    public function test_learner_in_no_group(): void {
        [$instance, , $context, $item] = $this->activity();
        [$completionn, $logn] = $this->seed($instance, $context, $item, (int) $this->learnern->id);
        $this->setUser($this->tutor);
        $learnern = (int) $this->learnern->id;

        $this->assertSame(
            'groupnotamember',
            $this->refusal(fn() => \interactivevideo_util::require_user_access($learnern, $context))
        );
        $this->assertSame(
            'groupnotamember',
            $this->refusal(fn() => \interactivevideo_util::get_owned_completion_record($completionn, $context))
        );
        $this->assertFalse(interactivevideo_can_access_log_file($logn, $context, (int) $instance->id));

        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $this->tutorroleid, $context->id, true);
        $this->assertNull($this->refusal(fn() => \interactivevideo_util::require_user_access($learnern, $context)), 'control');
        $this->assertTrue(interactivevideo_can_access_log_file($logn, $context, (int) $instance->id), 'control');
    }

    /**
     * A learner in no group still clears their own progress, which is checked against the record's owner.
     *
     * @return void
     */
    public function test_learner_in_no_group_keeps_their_own_data(): void {
        global $DB;
        [$instance, , $context, $item] = $this->activity();
        [$completionn] = $this->seed($instance, $context, $item, (int) $this->learnern->id);
        $own = (int) $this->learnern->id;
        $cm = get_fast_modinfo($this->course)->get_cm($context->instanceid);

        // The precondition: core hides this learner even from themselves, sharing no group with anyone.
        $this->setUser($this->learnern);
        $this->assertFalse(groups_user_groups_visible($this->course, $own, $cm));

        \interactivevideo_util::get_owned_completion_record($completionn, $context, $own);
        \interactivevideo_util::delete_progress_by_id($context->id, $completionn, $this->course->id, $instance->id);
        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['id' => $completionn]));
    }

    /**
     * An activity restricted to a grouping counts only the groups of that grouping, whatever else is shared.
     *
     * What the rule gets from core and companions must match: the tutor and learner A share group A, yet
     * where the grouping holds only group B they are out of each other's reach.
     *
     * @return void
     */
    public function test_a_group_outside_the_activitys_grouping_makes_nobody_visible(): void {
        $generator = $this->getDataGenerator();
        $groupsa = groups_get_all_groups($this->course->id, (int) $this->tutor->id);
        $groupsb = groups_get_all_groups($this->course->id, (int) $this->learnerb->id);
        $groupa = reset($groupsa);
        $groupb = reset($groupsb);
        $activity = function (\stdClass $group) use ($generator): \context_module {
            $grouping = $generator->create_grouping(['courseid' => $this->course->id]);
            $generator->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $group->id]);
            $instance = $generator->create_module('interactivevideo', [
                'course' => $this->course->id,
                'groupmode' => SEPARATEGROUPS,
                'groupingid' => $grouping->id,
            ]);
            return \context_module::instance($instance->cmid);
        };
        $this->setUser($this->tutor);
        $learnera = (int) $this->learnera->id;

        $this->assertNull(
            $this->refusal(fn() => \interactivevideo_util::require_user_access($learnera, $activity($groupa))),
            'control: the shared group is in the grouping'
        );
        $this->assertSame(
            'groupnotamember',
            $this->refusal(fn() => \interactivevideo_util::require_user_access($learnera, $activity($groupb)))
        );
    }

    /**
     * A group that does not take part in the activity makes nobody visible, only a participating one does.
     *
     * Core's rule counts participation groups only; the tutor shares such a group with a learner who is in no
     * other group, so the learner is out of reach until they also share a participating one.
     *
     * @return void
     */
    public function test_a_non_participation_group_makes_nobody_visible(): void {
        $generator = $this->getDataGenerator();
        [, , $context] = $this->activity();
        $learnern = (int) $this->learnern->id;
        $hidden = $generator->create_group(['courseid' => $this->course->id, 'participation' => 0]);
        $generator->create_group_member(['groupid' => $hidden->id, 'userid' => $this->tutor->id]);
        $generator->create_group_member(['groupid' => $hidden->id, 'userid' => $learnern]);
        $this->setUser($this->tutor);

        $this->assertSame(
            'groupnotamember',
            $this->refusal(fn() => \interactivevideo_util::require_user_access($learnern, $context))
        );

        $shown = $generator->create_group(['courseid' => $this->course->id]);
        $generator->create_group_member(['groupid' => $shown->id, 'userid' => $this->tutor->id]);
        $generator->create_group_member(['groupid' => $shown->id, 'userid' => $learnern]);
        $this->assertNull($this->refusal(fn() => \interactivevideo_util::require_user_access($learnern, $context)), 'control');
    }

    /**
     * Preview acts as the guest account, which is nobody's learner and stays reachable.
     *
     * @return void
     */
    public function test_preview_guest_is_not_restricted(): void {
        global $CFG;
        [, , $context] = $this->activity();
        $this->setUser($this->tutor);

        $this->assertNull($this->refusal(fn() => \interactivevideo_util::require_user_access((int) $CFG->siteguest, $context)));
        $this->assertSame([(int) $CFG->siteguest], \interactivevideo_util::resolve_log_userids($context, [(int) $CFG->siteguest]));
    }

    /**
     * Each ajax.php action that acts on another user's data still runs the checked sequence above.
     *
     * @return void
     */
    public function test_ajax_actions_keep_the_checks(): void {
        global $CFG;
        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $cases = [];
        foreach (array_slice(preg_split("/\n    case '/", $ajax), 1) as $case) {
            $cases[strstr($case, "'", true)] = $case;
        }
        $write = "interactivevideo_util::require_user_access(\$userid, \$modulecontext, 'mod/interactivevideo:editreport');";
        $expected = [
            'get_progress' => 'interactivevideo_util::require_user_access($userid, $modulecontext);',
            'save_progress' => $write,
            'get_log' => 'interactivevideo_util::require_user_access($userid, $modulecontext);',
            'save_log' => $write,
            'get_cm_completion' => 'interactivevideo_util::require_user_access($userid, $modulecontext);',
            'get_logs_by_userids' => '$userids = interactivevideo_util::resolve_log_userids($modulecontext, $userids);',
            'delete_progress_by_id' => 'interactivevideo_util::delete_progress_by_id(',
            'delete_progress_by_ids' => 'interactivevideo_util::delete_progress_by_ids(',
            'delete_completion_data' => 'interactivevideo_util::delete_completion_data(',
            'override_completion_xp' => 'interactivevideo_util::override_completion_xp(',
        ];
        foreach ($expected as $action => $call) {
            $this->assertArrayHasKey($action, $cases);
            $this->assertStringContainsString($call, $cases[$action], $action);
        }
    }
}
