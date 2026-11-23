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

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once(__DIR__ . '/fixtures/ownslog_contenttype.php');

/**
 * Log rows a content type keeps for itself are written only through its own services.
 *
 * The fixture type ivtestfixture_ownslog declares $ownslog; richtext, which does not, is the control
 * throughout. ajax.php is a script, so its two actions are covered by the helper they call plus a
 * structural read of each action's case.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'is_log_owned_type')]
#[CoversMethod(\interactivevideo_util::class, 'require_client_writable_log_type')]
#[CoversMethod(\interactivevideo_util::class, 'save_progress')]
final class owned_log_rows_test extends \advanced_testcase {
    /**
     * An activity with one item of the fixture type and one richtext item, plus a learner.
     *
     * @return array [instance, owned item, richtext item, student]
     */
    private function setup_activity(): array {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $generator->enable_bundled_contenttypes();
        $enabled = array_filter(explode(',', (string) get_config('mod_interactivevideo', 'enablecontenttypes')));
        $enabled[] = 'ivtestfixture_ownslog';
        set_config('enablecontenttypes', implode(',', array_unique($enabled)), 'mod_interactivevideo');

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $generator->create_instance(['course' => $course->id]);
        $owned = $generator->create_item($instance, ['type' => 'testownslog', 'xp' => 10, 'timestamp' => 5]);
        $plain = $generator->create_item($instance, ['type' => 'richtext', 'xp' => 10, 'timestamp' => 6]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        return [$instance, $owned, $plain, $student];
    }

    /**
     * A log row of the learner's for an interaction, as a content type's own service writes it.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return \stdClass The stored row.
     */
    private function own_log_row(\stdClass $instance, \stdClass $item, int $userid): \stdClass {
        global $DB;
        $id = $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $instance->id,
            'annotationid' => $item->id,
            'char1' => 'vote',
            'text1' => '{"option":"A"}',
            'intg1' => 1,
            'timecreated' => 1000,
            'timemodified' => 1000,
        ]);
        return $DB->get_record('interactivevideo_log', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Save a completion the way ajax.php save_progress does, with details and a posted type of the client's choosing.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @param \stdClass $item The interaction.
     * @param bool $markdone Mark done or un-mark.
     * @return \stdClass The progress record.
     */
    private function client_save(\stdClass $instance, int $userid, \stdClass $item, bool $markdone): \stdClass {
        return \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            json_encode([(string) $item->id]),
            json_encode(['id' => (int) $item->id, 'xp' => 10, 'hasDetails' => true]),
            $markdone,
            'forged',
            'forged details',
            1,
            100,
            100,
            $instance->id,
            10,
            false,
            $instance->course
        );
    }

    /**
     * The learner's log rows for an interaction, by id.
     *
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return array
     */
    private function log_rows(\stdClass $item, int $userid): array {
        global $DB;
        return $DB->get_records('interactivevideo_log', ['annotationid' => $item->id, 'userid' => $userid], 'id');
    }

    /**
     * The learner's log rows for an interaction as arrays of their stored values, keyed by id, to compare exactly.
     *
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return array
     */
    private function rows_as_arrays(\stdClass $item, int $userid): array {
        return array_map(function ($row) {
            return (array) $row;
        }, $this->log_rows($item, $userid));
    }

    /**
     * save_log and upload_recording refuse a type that owns its log rows, and accept one that does not.
     */
    public function test_log_writes_from_the_browser_are_refused_for_owned_types(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setup_activity();

        $this->assertTrue(\interactivevideo_util::is_log_owned_type('testownslog'));
        $this->assertFalse(\interactivevideo_util::is_log_owned_type('richtext'));
        $this->assertFalse(\interactivevideo_util::is_log_owned_type('nosuchtype'));

        // Control: a type that does not own its rows passes, so the refusal below is the declaration's.
        \interactivevideo_util::require_client_writable_log_type('richtext');
        foreach (['testownslog' => 'ownedlogitem', 'nosuchtype' => 'contenttypeunknown'] as $type => $code) {
            try {
                \interactivevideo_util::require_client_writable_log_type($type);
                $this->fail("{$type} was writable from the browser");
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode);
            }
        }

        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        foreach (['save_log', 'upload_recording'] as $action) {
            $this->assertSame(1, preg_match("/case '{$action}':(.*?)\n    case '/s", $ajax, $case));
            $this->assertStringContainsString(
                'interactivevideo_util::require_client_writable_log_type((string) $item->type);',
                $case[1],
                "{$action} writes a log row a content type owns"
            );
        }
    }

    /**
     * A mark-done with details leaves the owned row of that learner untouched and creates none.
     */
    public function test_a_mark_done_leaves_an_owned_log_row_alone(): void {
        $this->resetAfterTest();
        [$instance, $owned, $plain, $student] = $this->setup_activity();
        $this->setUser($student);
        $userid = (int) $student->id;

        $before = $this->own_log_row($instance, $owned, $userid);
        $record = $this->client_save($instance, $userid, $owned, true);

        // The completion itself was saved: the save ran past the log block.
        $this->assertContains((string) $owned->id, json_decode($record->completeditems));
        $this->assertSame([(int) $before->id => (array) $before], $this->rows_as_arrays($owned, $userid));

        // Control: the same save of a richtext interaction overwrites the learner's row.
        $plainrow = $this->own_log_row($instance, $plain, $userid);
        $this->client_save($instance, $userid, $plain, true);
        $rows = $this->log_rows($plain, $userid);
        $this->assertCount(1, $rows);
        $this->assertSame('forged details', $rows[$plainrow->id]->text1);
    }

    /**
     * A mark-done with details creates no row for an owned type where the control gets one.
     */
    public function test_a_mark_done_creates_no_owned_log_row(): void {
        $this->resetAfterTest();
        [$instance, $owned, $plain, $student] = $this->setup_activity();
        $this->setUser($student);
        $userid = (int) $student->id;

        $record = $this->client_save($instance, $userid, $owned, true);
        $this->assertContains((string) $owned->id, json_decode($record->completeditems));
        $this->assertSame([], $this->log_rows($owned, $userid));

        // Control: a richtext interaction gets the row, labelled with the posted type.
        $this->client_save($instance, $userid, $plain, true);
        $rows = $this->log_rows($plain, $userid);
        $this->assertCount(1, $rows);
        $this->assertSame('forged', reset($rows)->char1);
    }

    /**
     * An un-mark deletes no owned log row, nor the control's; a clear takes the control's row.
     */
    public function test_an_unmark_deletes_no_owned_log_row(): void {
        $this->resetAfterTest();
        [$instance, $owned, $plain, $student] = $this->setup_activity();
        $this->setUser($student);
        $userid = (int) $student->id;

        $before = $this->own_log_row($instance, $owned, $userid);
        $this->client_save($instance, $userid, $owned, true);
        $record = $this->client_save($instance, $userid, $owned, false);

        // The un-mark itself was saved.
        $this->assertNotContains((string) $owned->id, json_decode($record->completeditems));
        $this->assertSame([(int) $before->id => (array) $before], $this->rows_as_arrays($owned, $userid));

        // The un-mark of a richtext interaction keeps the learner's row for it too; only a clear drops it.
        $this->own_log_row($instance, $plain, $userid);
        $this->client_save($instance, $userid, $plain, true);
        $record = $this->client_save($instance, $userid, $plain, false);
        $this->assertCount(1, $this->log_rows($plain, $userid));

        // Control: a clear of the interaction drops its rows, so this fixture can lose them.
        $contextid = \context_module::instance(get_coursemodule_from_instance('interactivevideo', $instance->id)->id)->id;
        \interactivevideo_util::delete_completion_data((int) $record->id, (int) $plain->id, $userid, $contextid);
        $this->assertSame([], $this->log_rows($plain, $userid));
    }
}
