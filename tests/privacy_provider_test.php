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
require_once($CFG->dirroot . '/course/lib.php');

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use mod_interactivevideo\local\reconciler_state;
use mod_interactivevideo\privacy\provider;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * Tests for the privacy provider's deletion paths.
 *
 * Both concern what an erasure reaches. Core hands delete_data_for_all_users_in_context every
 * context it is asked to erase, for every component and with no filtering by level, so a method that
 * trusts the context it is given acts on whatever activity the join lands on. And every deletion path
 * must remove the files a log row owns along with the row, since nothing else ever collects them.
 *
 * The negative tests build their collisions by hand, because a collision between id sequences is
 * ordinary in production and unreproducible in a fixture: ids there are assigned in one order and
 * the test cannot choose them. What is built is the shape, not the odds.
 *
 * export_user_data applies the same two restrictions and is deliberately not tested here. Its
 * contexts can only come from this provider's own get_contexts_for_userid(), so the state a test
 * would have to build is one production cannot reach, and building it breaks core before the query
 * runs: pointing a course module at a foreign instance makes helper::get_context_data(), which the
 * export calls first, fail on modinfo.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\mod_interactivevideo\privacy\provider::class, 'delete_data_for_all_users_in_context')]
#[CoversMethod(\interactivevideo_util::class, 'delete_user_data_for_instance')]
#[CoversMethod(\interactivevideo_util::class, 'delete_log_files')]
#[CoversMethod(\interactivevideo_util::class, 'delete_log_files_in_context')]
#[CoversMethod(\mod_interactivevideo\privacy\provider::class, 'delete_data_for_user')]
#[CoversMethod(\mod_interactivevideo\privacy\provider::class, 'delete_data_for_users')]
#[CoversMethod(\mod_interactivevideo\hook_callbacks::class, 'delete_video_acknowledgements')]
#[CoversMethod(\mod_interactivevideo\privacy\provider::class, 'get_contexts_for_userid')]
#[CoversMethod(\mod_interactivevideo\privacy\provider::class, 'get_users_in_context')]
#[CoversMethod(\mod_interactivevideo\local\reconciler_state::class, 'forget_learners')]
final class privacy_provider_test extends \advanced_testcase {
    /**
     * The learner-owned file areas, named here rather than read from the code under test.
     *
     * @var array
     */
    private const EXPECTED_LOG_FILE_AREAS = ['attachments', 'text1', 'text2', 'text3'];

    /**
     * The constant the production code deletes by still names every learner-owned area.
     *
     * Dropping one from LOG_FILE_AREAS is otherwise invisible: the deletion stops reaching it and so
     * does every test that walks the same constant, while a learner's upload in that area survives
     * their own erasure.
     *
     * @return void
     */
    public function test_the_log_file_areas_are_the_four_learner_owned_ones(): void {
        $this->assertSame(self::EXPECTED_LOG_FILE_AREAS, \interactivevideo_util::LOG_FILE_AREAS);
    }

    /**
     * Create a real interactive video activity with its course module.
     *
     * Mirrors testing_module_generator the same way save_progress_test does, rather than going
     * through the module generator in tests/generator/lib.php: nothing here needs a grade item.
     *
     * @param \stdClass|null $course The course to create it in. A new one is made when null.
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(?\stdClass $course = null): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and the reachability rule drops
           interactions whose type is not enabled, so enable them as the plugin's generator does or
           every richtext fixture is unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $course = $course ?? $this->getDataGenerator()->create_course();
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);

        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $course->id,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => 0,
        ]);
        course_add_cm_to_section($course->id, $cmid, 0, null, 'interactivevideo');

        $instance = (object) [
            'course' => $course->id,
            'name' => 'Interactive video',
            'timecreated' => time(),
            'timemodified' => time(),
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
            'video' => '',
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'starttime' => 0,
            'endtime' => 0,
            'completionpercentage' => 0,
            'grade' => 0,
            'displayoptions' => '{}',
        ];
        $instance->id = $DB->insert_record('interactivevideo', $instance);

        $DB->set_field('course_modules', 'instance', $instance->id, ['id' => $cmid]);
        \context_module::instance($cmid);
        rebuild_course_cache($course->id, true);

        $instance->cmid = (int) $cmid;
        $instance->courseid = (int) $course->id;
        return $instance;
    }

    /**
     * Give a learner a completion record and a log row in an activity.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param int $userid The learner.
     * @return int The interactivevideo_log id.
     */
    private function seed_learner(\stdClass $video, int $userid): int {
        global $DB;

        $completionid = $DB->insert_record('interactivevideo_completion', (object) [
            'userid' => $userid,
            'cmid' => $video->id,
            'completeditems' => '[]',
            'completionpercentage' => 0,
            'xp' => 0,
            'completiondetails' => '[]',
            'timecreated' => time(),
            'timecompleted' => 0,
        ]);

        return (int) $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $video->id,
            'annotationid' => 0,
            'completionid' => $completionid,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Store a file the way a content type stores a learner's upload: keyed by the log row id.
     *
     * @param int $contextid The module context id.
     * @param int $logid The interactivevideo_log id that owns the file.
     * @param string $filename The file name.
     * @return void
     */
    private function store_submission_file(int $contextid, int $logid, string $filename): void {
        /* Spelled out rather than read from LOG_FILE_AREAS. Deriving both the writing and the counting
           from the constant makes the pair self-consistent: shrink it to ['text1'] and one file is
           written, one is counted, and every assertion still balances while the learner's attachment
           stays on disk. The literal list is what turns that shrink into a failure. */
        foreach (self::EXPECTED_LOG_FILE_AREAS as $area) {
            get_file_storage()->create_file_from_string([
                'contextid' => $contextid,
                'component' => 'mod_interactivevideo',
                'filearea' => $area,
                'itemid' => $logid,
                'filepath' => '/',
                'filename' => $filename,
            ], 'submitted content');
        }
    }

    /**
     * How many of the learner-submission areas still hold a file for one log row.
     *
     * @param int $contextid The module context id.
     * @param int $logid The interactivevideo_log id.
     * @return int The number of areas with at least one file, out of the four.
     */
    private function count_submission_areas(int $contextid, int $logid): int {
        $fs = get_file_storage();
        $found = 0;
        foreach (self::EXPECTED_LOG_FILE_AREAS as $area) {
            if (!empty($fs->get_area_files($contextid, 'mod_interactivevideo', $area, $logid, 'id', false))) {
                $found++;
            }
        }
        return $found;
    }

    /**
     * Whether any file remains in any learner-submission area of one log row.
     *
     * @param int $contextid The module context id.
     * @param int $logid The interactivevideo_log id.
     * @return bool
     */
    private function has_submission_files(int $contextid, int $logid): bool {
        return $this->count_submission_areas($contextid, $logid) > 0;
    }

    /**
     * Erasing an interactive video activity removes its learners' rows.
     *
     * The control for the two refusal tests below, which would both pass against a method that had
     * stopped deleting anything at all.
     *
     * @return void
     */
    public function test_erasing_the_activitys_own_context_deletes_its_data(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $learner = $this->getDataGenerator()->create_user();
        $this->seed_learner($video, (int) $learner->id);

        provider::delete_data_for_all_users_in_context(\context_module::instance($video->cmid));

        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['cmid' => $video->id]));
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['cmid' => $video->id]));
    }

    /**
     * A module context of another activity type does not erase an interactive video.
     *
     * A join on {course_modules} cm ON cm.instance = iv.id with no restriction on the module type
     * would resolve any activity whose instance id equals an interactivevideo id to that video and
     * delete every learner's progress and answers in it. The collision is forced here; in production
     * it is what two independent id sequences do.
     *
     * @return void
     */
    public function test_another_modules_context_does_not_delete_our_data(): void {
        global $DB;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $video = $this->create_video($course);
        $learner = $this->getDataGenerator()->create_user();
        $this->seed_learner($video, (int) $learner->id);

        // A page in the same course, made to carry the interactive video's instance id.
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $DB->set_field('course_modules', 'instance', $video->id, ['id' => $page->cmid]);
        rebuild_course_cache($course->id, true);

        /* The precondition, asserted rather than assumed: if the collision were not built the test
           would pass against the unfixed code and prove nothing. */
        $this->assertSame(
            (int) $video->id,
            (int) $DB->get_field('course_modules', 'instance', ['id' => $page->cmid]),
            'the collision this test needs was not built'
        );

        provider::delete_data_for_all_users_in_context(\context_module::instance($page->cmid));

        $this->assertTrue(
            $DB->record_exists('interactivevideo_completion', ['cmid' => $video->id]),
            'erasing a page deleted an interactive video\'s completion records'
        );
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['cmid' => $video->id]));
    }

    /**
     * A context that is not a module context erases nothing.
     *
     * tool_dataprivacy drives this method with course contexts, with a user context and with every
     * child of one, so the level has to be checked rather than assumed. The course context's
     * instanceid is pointed at the activity's course module here, the collision a missing level check
     * would turn into a deletion.
     *
     * @return void
     */
    public function test_a_course_context_deletes_nothing(): void {
        global $DB;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $video = $this->create_video($course);
        $learner = $this->getDataGenerator()->create_user();
        $this->seed_learner($video, (int) $learner->id);

        $coursecontext = \context_course::instance($course->id);
        $DB->set_field('context', 'instanceid', $video->cmid, ['id' => $coursecontext->id]);
        \context_helper::reset_caches();
        $crafted = \context::instance_by_id($coursecontext->id);

        // The precondition: a course context whose instanceid is the activity's course module id.
        $this->assertSame(CONTEXT_COURSE, (int) $crafted->contextlevel);
        $this->assertSame($video->cmid, (int) $crafted->instanceid, 'the collision this test needs was not built');

        provider::delete_data_for_all_users_in_context($crafted);

        $this->assertTrue(
            $DB->record_exists('interactivevideo_completion', ['cmid' => $video->id]),
            'a course context erased an activity\'s completion records'
        );
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['cmid' => $video->id]));
    }

    /**
     * Erasing an activity takes the learners' uploaded files with the rows.
     *
     * The files are keyed by the log row id, and nothing in the plugin ever enumerates an orphaned
     * itemid, so a row deleted without them leaves them on disk for good — still fetchable through
     * pluginfile.php by anyone who can enter the activity and reconstruct the URL.
     *
     * @return void
     */
    public function test_erasing_an_activity_deletes_the_submitted_files(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $contextid = (int) \context_module::instance($video->cmid)->id;
        $learner = $this->getDataGenerator()->create_user();
        $logid = $this->seed_learner($video, (int) $learner->id);
        $this->store_submission_file($contextid, $logid, 'cv.pdf');

        // A second activity, whose files must not be touched by the first one's erasure.
        $other = $this->create_video();
        $othercontextid = (int) \context_module::instance($other->cmid)->id;
        $otherlogid = $this->seed_learner($other, (int) $learner->id);
        $this->store_submission_file($othercontextid, $otherlogid, 'cv.pdf');

        // The literal count, so a shrunk LOG_FILE_AREAS fails here rather than balancing itself out.
        $areas = count(self::EXPECTED_LOG_FILE_AREAS);
        $this->assertSame($areas, $this->count_submission_areas($contextid, $logid));

        provider::delete_data_for_all_users_in_context(\context_module::instance($video->cmid));

        $this->assertSame(
            0,
            $this->count_submission_areas($contextid, $logid),
            'the log rows were erased and the learner\'s uploads were left on disk'
        );
        $this->assertSame(
            $areas,
            $this->count_submission_areas($othercontextid, $otherlogid),
            'the erasure reached another activity\'s files'
        );
    }

    /**
     * Un-marking an interaction takes the learner's files with the log row it drops.
     *
     * Not a privacy path, but the deletion a learner triggers most often: it drops a log row, so the
     * files keyed by it would accumulate faster here than anywhere else.
     *
     * @return void
     */
    public function test_unmarking_an_interaction_deletes_its_files(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $contextid = (int) \context_module::instance($video->cmid)->id;
        $learner = $this->getDataGenerator()->create_user();
        $this->setUser($learner);

        $itemid = (int) $DB->insert_record('interactivevideo_items', (object) [
            'timecreated' => time(),
            'timemodified' => time(),
            'courseid' => $video->courseid,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'timestamp' => 10.0,
            'title' => 'Interaction',
            'content' => '',
            'xp' => 5,
            'displayoptions' => 'popup',
            'type' => 'richtext',
            'hascompletion' => 1,
            'completiontracking' => 'manual',
            'contentid' => 0,
            'contextid' => $contextid,
        ]);

        /* hasDetails is what makes save_progress touch the log table at all, and the detail has to
           name a reachable gradable interaction of the activity, or save_progress refuses it. */
        $detail = json_encode(['id' => $itemid, 'hasDetails' => true]);

        // Mark it done, which writes the log row the learner's upload hangs off.
        \interactivevideo_util::save_progress(
            $video->id,
            $learner->id,
            json_encode([(string) $itemid]),
            $detail,
            true,
            'richtext',
            'answer text'
        );
        $logid = (int) $DB->get_field('interactivevideo_log', 'id', ['annotationid' => $itemid, 'userid' => $learner->id]);
        $this->assertGreaterThan(0, $logid, 'marking the interaction wrote no log row, so this test proves nothing');
        $this->store_submission_file($contextid, $logid, 'answer.pdf');

        // Un-mark it: the row goes, and the files must go with it.
        \interactivevideo_util::save_progress(
            $video->id,
            $learner->id,
            json_encode([]),
            $detail,
            false,
            'richtext',
            'answer text'
        );

        $this->assertFalse($DB->record_exists('interactivevideo_log', ['id' => $logid]));
        $this->assertSame(
            0,
            $this->count_submission_areas($contextid, $logid),
            'un-marking dropped the log row and left the learner\'s upload on disk'
        );
    }

    /**
     * Erasing one learner takes their files and nobody else's.
     *
     * The user-scoped paths share delete_user_data_for_instance(). The second learner is the
     * control: their file has a different log id in the same area of the same
     * context, so a deletion that swept the area rather than the itemid would take it too.
     *
     * @return void
     */
    public function test_erasing_one_learner_deletes_only_their_files(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $contextid = (int) \context_module::instance($video->cmid)->id;
        $erased = $this->getDataGenerator()->create_user();
        $kept = $this->getDataGenerator()->create_user();
        $erasedlog = $this->seed_learner($video, (int) $erased->id);
        $keptlog = $this->seed_learner($video, (int) $kept->id);
        $this->store_submission_file($contextid, $erasedlog, 'erased.pdf');
        $this->store_submission_file($contextid, $keptlog, 'kept.pdf');

        \interactivevideo_util::delete_user_data_for_instance($video->id, $erased->id);

        $this->assertFalse(
            $this->has_submission_files($contextid, $erasedlog),
            'the erased learner\'s uploads were left on disk'
        );
        $this->assertTrue(
            $this->has_submission_files($contextid, $keptlog),
            'another learner\'s uploads were deleted'
        );
    }

    /**
     * The approved-userlist path erases the named learner's files too.
     *
     * It reaches the same helper, but through the context rather than the instance id, so this is
     * what proves the two agree.
     *
     * @return void
     */
    public function test_the_userlist_path_deletes_the_submitted_files(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $context = \context_module::instance($video->cmid);
        $erased = $this->getDataGenerator()->create_user();
        $kept = $this->getDataGenerator()->create_user();
        $erasedlog = $this->seed_learner($video, (int) $erased->id);
        $keptlog = $this->seed_learner($video, (int) $kept->id);
        $this->store_submission_file((int) $context->id, $erasedlog, 'erased.pdf');
        $this->store_submission_file((int) $context->id, $keptlog, 'kept.pdf');

        provider::delete_data_for_users(new approved_userlist($context, 'mod_interactivevideo', [$erased->id]));

        $this->assertFalse($this->has_submission_files((int) $context->id, $erasedlog));
        $this->assertTrue($this->has_submission_files((int) $context->id, $keptlog));
    }

    /**
     * Store a video acknowledgement.
     *
     * @param int $userid The user who acknowledged.
     * @param \context $context Where.
     * @return int The row id.
     */
    private function acknowledge(int $userid, \context $context): int {
        global $DB;
        return (int) $DB->insert_record('interactivevideo_videoack', (object) [
            'userid' => $userid,
            'contextid' => $context->id,
            'contenthash' => sha1('video' . $userid . '/' . $context->id),
            'violations' => json_encode([['rule' => 'bitrate', 'mode' => 'informative']]),
            'acktext' => 'I have read the points above.',
            'timecreated' => time(),
        ]);
    }

    /**
     * Two users' acknowledgements in two course contexts.
     *
     * @return array [user a, user b, course context 1, course context 2, row ids keyed "a1", "b1", "a2"].
     */
    private function seed_acknowledgements(): array {
        $generator = $this->getDataGenerator();
        $a = $generator->create_user();
        $b = $generator->create_user();
        $one = \context_course::instance($generator->create_course()->id);
        $two = \context_course::instance($generator->create_course()->id);
        $rows = [
            'a1' => $this->acknowledge((int) $a->id, $one),
            'b1' => $this->acknowledge((int) $b->id, $one),
            'a2' => $this->acknowledge((int) $a->id, $two),
        ];
        return [$a, $b, $one, $two, $rows];
    }

    /**
     * The ids of the acknowledgements left, keyed as seeded.
     *
     * @param array $rows Key => row id.
     * @return array The keys whose rows still exist.
     */
    private function surviving(array $rows): array {
        global $DB;
        return array_keys(array_filter($rows, fn($id) => $DB->record_exists('interactivevideo_videoack', ['id' => $id])));
    }

    /**
     * Erasing a context removes every acknowledgement recorded there, a course context included, and no other.
     *
     * @return void
     */
    public function test_erasing_a_context_deletes_its_acknowledgements(): void {
        $this->resetAfterTest();
        [, , $one, , $rows] = $this->seed_acknowledgements();

        provider::delete_data_for_all_users_in_context($one);

        $this->assertSame(['a2'], $this->surviving($rows));
    }

    /**
     * Erasing a user in approved contexts removes their acknowledgements there only.
     *
     * @return void
     */
    public function test_erasing_a_user_deletes_their_acknowledgements(): void {
        $this->resetAfterTest();
        [$a, , $one, , $rows] = $this->seed_acknowledgements();

        provider::delete_data_for_user(new approved_contextlist($a, 'mod_interactivevideo', [$one->id]));

        $this->assertSame(['b1', 'a2'], $this->surviving($rows));
    }

    /**
     * The approved-userlist path removes the named users' acknowledgements in that context only.
     *
     * @return void
     */
    public function test_the_userlist_path_deletes_acknowledgements(): void {
        $this->resetAfterTest();
        [$a, , $one, , $rows] = $this->seed_acknowledgements();

        provider::delete_data_for_users(new approved_userlist($one, 'mod_interactivevideo', [$a->id]));

        $this->assertSame(['b1', 'a2'], $this->surviving($rows));
    }

    /**
     * Deleting the account deletes the user's acknowledgements everywhere, and nobody else's.
     *
     * @return void
     */
    public function test_deleting_the_account_deletes_acknowledgements(): void {
        $this->resetAfterTest();
        [$a, , , , $rows] = $this->seed_acknowledgements();

        delete_user($a);

        $this->assertSame(['b1'], $this->surviving($rows));
    }

    /**
     * The retry list of the progress repair names learners: each erasure path takes off its own learners'
     * entries and nobody else's, and a learner who is only on the list is still found.
     *
     * @return void
     */
    public function test_erasures_take_learners_off_the_retry_list(): void {
        $this->resetAfterTest();
        $one = $this->create_video();
        $two = $this->create_video();
        $alice = (int) $this->getDataGenerator()->create_user()->id;
        $bob = (int) $this->getDataGenerator()->create_user()->id;
        $store = reconciler_state::load();
        $store->set(reconciler_state::CURSOR, '{"pass":"repair"}');
        $entry = ['n' => 0, 'post' => false];
        $store->save_retry_list([
            "{$one->id}:{$alice}" => $entry,
            "{$one->id}:{$bob}" => $entry,
            "{$two->id}:{$alice}" => $entry,
            "{$two->id}:{$bob}" => $entry,
        ]);
        $onecontext = \context_module::instance($one->cmid);
        $twocontext = \context_module::instance($two->cmid);
        $listed = function () {
            return array_keys(reconciler_state::load()->retry_list());
        };

        // Bob has nothing in either activity but the retry entries, and is found by them.
        $this->assertEqualsCanonicalizing(
            [$onecontext->id, $twocontext->id],
            provider::get_contexts_for_userid($bob)->get_contextids()
        );
        $userlist = new \core_privacy\local\request\userlist($onecontext, 'mod_interactivevideo');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$alice, $bob], $userlist->get_userids());

        provider::delete_data_for_user(new approved_contextlist(
            \core_user::get_user($alice),
            'mod_interactivevideo',
            [$onecontext->id]
        ));
        $this->assertSame(["{$one->id}:{$bob}", "{$two->id}:{$alice}", "{$two->id}:{$bob}"], $listed());

        provider::delete_data_for_users(new approved_userlist($twocontext, 'mod_interactivevideo', [$bob]));
        $this->assertSame(["{$one->id}:{$bob}", "{$two->id}:{$alice}"], $listed());

        provider::delete_data_for_all_users_in_context($onecontext);
        $this->assertSame(["{$two->id}:{$alice}"], $listed());

        $this->assertSame('{"pass":"repair"}', reconciler_state::read(reconciler_state::CURSOR), 'an erasure took the cursor');
    }
}
