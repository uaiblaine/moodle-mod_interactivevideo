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

namespace mod_interactivevideo\completion;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/completionlib.php');

/**
 * Tests for the custom completion rules, and for how their reads are routed.
 *
 * get_state() routes the whole derivation through read_from_primary(), for the reason its docblock
 * gives. The routing needs a read replica to be observable, so it is asserted structurally here, the
 * same way tests/save_progress_test.php counts the routed reads in locallib.php.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\completion\custom_completion::class)]
final class custom_completion_test extends \advanced_testcase {
    /**
     * Create an interactivevideo activity with automatic completion tracking.
     *
     * Mirrors the helper in tests/save_progress_test.php, with the completion pieces this file
     * needs: the course tracks completion and the course module is COMPLETION_TRACKING_AUTOMATIC,
     * so the custom rules report as available and
     * cm_info carries the customcompletionrules/startendtime customdata get_state() reads.
     *
     * @param array $overrides Field values to override on the {interactivevideo} record.
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(array $overrides = []): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and the reachability rule drops
           interactions whose type is not enabled, so without this every richtext fixture is
           unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);

        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $course->id,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
        ]);
        course_add_cm_to_section($course->id, $cmid, 0, null, 'interactivevideo');

        $instance = (object) array_merge([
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
            'endtime' => 100,
            'completionpercentage' => 0,
            'grade' => 0,
            'displayoptions' => '{}',
        ], $overrides);
        $instance->id = $DB->insert_record('interactivevideo', $instance);

        $DB->set_field('course_modules', 'instance', $instance->id, ['id' => $cmid]);
        \context_module::instance($cmid);
        rebuild_course_cache($course->id, true);

        $instance->cmid = $cmid;
        $instance->courseid = $course->id;
        return $instance;
    }

    /**
     * Insert a gradable interaction belonging to an activity.
     *
     * annotationid is the interactivevideo instance id, not course_modules.id.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param float $timestamp Position in the video, in seconds.
     * @return int The new interactivevideo_items id.
     */
    private function create_item(\stdClass $video, $timestamp): int {
        global $DB;

        return (int) $DB->insert_record('interactivevideo_items', (object) [
            'timecreated' => time(),
            'timemodified' => time(),
            'courseid' => $video->courseid,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'timestamp' => $timestamp,
            'title' => 'Interaction',
            'content' => '',
            'xp' => 10,
            'displayoptions' => 'popup',
            'type' => 'richtext',
            'hascompletion' => 1,
            'completiontracking' => 'manual',
            'contextid' => \context_module::instance($video->cmid)->id,
        ]);
    }

    /**
     * The cm_info the completion machinery hands to the class.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @return \cm_info
     */
    private function cm_info(\stdClass $video): \cm_info {
        return get_fast_modinfo($video->courseid)->get_cm($video->cmid);
    }

    /**
     * completionpercentage compares the learner's completed gradable items against the threshold.
     *
     * @return void
     */
    public function test_completionpercentage_state(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video(['completionpercentage' => 50]);
        $itemone = $this->create_item($video, 10);
        $this->create_item($video, 20);
        $user = $this->getDataGenerator()->create_user();
        $cm = $this->cm_info($video);

        // No completion row at all: incomplete.
        $completion = new custom_completion($cm, (int) $user->id);
        $this->assertSame(COMPLETION_INCOMPLETE, $completion->get_state('completionpercentage'));

        // One of two gradable items done is exactly the 50% threshold: complete.
        $DB->insert_record('interactivevideo_completion', (object) [
            'timecreated' => time(),
            'userid' => $user->id,
            'cmid' => $video->id,
            'completeditems' => json_encode([$itemone]),
        ]);
        $this->assertSame(COMPLETION_COMPLETE, $completion->get_state('completionpercentage'));
    }

    /**
     * Thresholds around two of three interactions, whose percentage the completion row stores as 67.
     *
     * @return array
     */
    public static function two_of_three_thresholds(): array {
        return [
            'below' => [66, true],
            'at the rounded value' => [67, true],
            'above' => [68, false],
        ];
    }

    /**
     * The rule and the completion row agree on whether two of three interactions meet a threshold.
     *
     * The row stores the rounded percentage and stamps its completion instant from it; the rule used to compare
     * the unrounded quotient, so at 67 the report said complete and the course said not.
     *
     * @param int $threshold The activity's completion percentage.
     * @param bool $complete Whether two of three meets it.
     * @return void
     */
    #[DataProvider('two_of_three_thresholds')]
    public function test_completionpercentage_rounds_as_the_row_does(int $threshold, bool $complete): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $this->resetAfterTest();

        $video = $this->create_video(['completionpercentage' => $threshold]);
        $one = $this->create_item($video, 10);
        $two = $this->create_item($video, 20);
        $this->create_item($video, 30);
        $user = $this->getDataGenerator()->create_user();
        $completed = [(string) $one, (string) $two];
        $DB->insert_record('interactivevideo_completion', (object) [
            'timecreated' => time(),
            'userid' => $user->id,
            'cmid' => $video->id,
            'completeditems' => json_encode($completed),
        ]);

        // What the completion row stores and stamps its completion instant from.
        $inputs = \interactivevideo_util::get_completion_inputs($video->id);
        $percentage = \interactivevideo_util::calculate_completion_percentage($completed, $inputs['items']);
        $this->assertSame(67, $percentage);
        $this->assertSame(
            $complete,
            \interactivevideo_util::is_progress_complete($completed, $inputs['items'], $threshold, $percentage)
        );

        $completion = new custom_completion($this->cm_info($video), (int) $user->id);
        $this->assertSame(
            $complete ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE,
            $completion->get_state('completionpercentage')
        );
    }

    /**
     * watchtillend reports complete only once a positive timeended is stored.
     *
     * @return void
     */
    public function test_watchtillend_state(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video(['extendedcompletion' => json_encode(['watchtillend' => 1])]);
        $user = $this->getDataGenerator()->create_user();
        $cm = $this->cm_info($video);
        $completion = new custom_completion($cm, (int) $user->id);

        // No row: incomplete.
        $this->assertSame(COMPLETION_INCOMPLETE, $completion->get_state('watchtillend'));

        // A row without timeended: still incomplete.
        $recordid = $DB->insert_record('interactivevideo_completion', (object) [
            'timecreated' => time(),
            'userid' => $user->id,
            'cmid' => $video->id,
        ]);
        $this->assertSame(COMPLETION_INCOMPLETE, $completion->get_state('watchtillend'));

        // Watched to the end: complete.
        $DB->set_field('interactivevideo_completion', 'timeended', time(), ['id' => $recordid]);
        $this->assertSame(COMPLETION_COMPLETE, $completion->get_state('watchtillend'));
    }

    /**
     * An activity with a percentage and an empty extendedcompletion, as the CSV import creates it, renders.
     *
     * @return void
     */
    public function test_empty_extended_completion_renders(): void {
        $this->resetAfterTest();

        $video = $this->create_video(['completionpercentage' => 50, 'extendedcompletion' => '']);
        $this->create_item($video, 10);
        $user = $this->getDataGenerator()->create_and_enrol(get_course($video->courseid), 'student');
        $cm = $this->cm_info($video);
        $completion = new custom_completion($cm, (int) $user->id);

        $this->assertArrayHasKey('completionpercentage', $completion->get_custom_rule_descriptions());
        $this->assertContains('completionpercentage', $completion->get_sort_order());
        // Core's completion display reaches both through the details it builds for the course page.
        $details = \core_completion\cm_completion_details::get_instance($cm, (int) $user->id)->get_details();
        $this->assertArrayHasKey('completionpercentage', $details);
    }

    /**
     * The whole derivation is routed to the primary, and cannot be reached around the routing.
     *
     * The behaviour needs a replica to be visible and this suite has one connection, so the wiring
     * is asserted structurally, like the count in save_progress_test: get_state() must hand its
     * body to read_from_primary() naming interactivevideo_completion, interactivevideo_log and
     * interactivevideo_items — the subplugin classes it dispatches to read the last two directly —
     * and the body must stay private so no caller can take the unrouted path.
     *
     * @return void
     */
    public function test_get_state_routes_through_read_from_primary(): void {
        $source = file_get_contents(__DIR__ . '/../../classes/completion/custom_completion.php');
        $this->assertNotEmpty($source);

        $start = strpos($source, 'function get_state(');
        $this->assertNotFalse($start, 'get_state() has been renamed; this test needs updating');
        // Bounded at the method's closing brace, so a later method naming the tables cannot stand in for it.
        $end = strpos($source, "\n    }\n", $start);
        $this->assertNotFalse($end, 'the end of get_state() was not found');
        $body = substr($source, $start, $end - $start);

        $this->assertStringContainsString(
            '\interactivevideo_util::read_from_primary(',
            $body,
            'the completion derivation is no longer routed to the primary'
        );
        foreach (['interactivevideo_completion', 'interactivevideo_log', 'interactivevideo_items'] as $table) {
            $this->assertStringContainsString(
                "'{$table}'",
                $body,
                "get_state() no longer names {$table} when routing to the primary"
            );
        }

        $derive = new \ReflectionMethod(custom_completion::class, 'derive_state');
        $this->assertTrue(
            $derive->isPrivate(),
            'derive_state() must stay private: a public derivation is an unrouted path around get_state()'
        );

        /* A mark_tables_for_primary() pin lasts only the configured replica latency, so each
           decisive read re-arms it: one per rule branch, one before the subplugin dispatch. */
        $derivestart = strpos($source, 'function derive_state(');
        $this->assertNotFalse($derivestart, 'derive_state() has been renamed; this test needs updating');
        $this->assertSame(
            3,
            substr_count(substr($source, $derivestart), '\interactivevideo_util::pin_tables_to_primary('),
            'a decisive read in derive_state() lost its pin re-arm, or one was added without updating this count'
        );
    }
}
