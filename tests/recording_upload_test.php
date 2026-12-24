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

/**
 * Recordings from H5P content land in the learner's one log row for the interaction.
 *
 * The upload endpoint stores a recording as a file of the learner's log for the interaction, and
 * the progress save that follows writes the same row. These tests pin that the row is created
 * under the completion lock, tied to the learner's completion, and then reused by save_progress,
 * and that the endpoint takes the activity and the context from the interaction itself.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'get_recording_log_id')]
#[CoversMethod(\interactivevideo_util::class, 'save_progress')]
#[CoversMethod(\mod_interactivevideo\local\recording_store::class, 'save')]
final class recording_upload_test extends \advanced_testcase {
    /**
     * A course, an activity with one gradable interaction, and an enrolled learner.
     *
     * @return array [instance, cm, context, item, student]
     */
    private function setup_activity(): array {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $instance = $plugingenerator->create_instance(['course' => $course->id]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $item = $plugingenerator->create_item($instance, ['xp' => 10, 'completiontracking' => 'complete']);
        $student = $generator->create_and_enrol($course, 'student');
        return [$instance, $cm, $context, $item, $student];
    }

    /**
     * The log rows one learner has for one interaction.
     *
     * @param int $userid The learner.
     * @param int $itemid The interaction.
     * @return array The rows, keyed by id.
     */
    private function logs(int $userid, int $itemid): array {
        global $DB;
        return $DB->get_records('interactivevideo_log', ['userid' => $userid, 'annotationid' => $itemid]);
    }

    /**
     * A first recording creates the learner's log, tied to their completion row, and only once.
     *
     * @return void
     */
    public function test_recording_log_is_created_once_and_tied_to_the_completion(): void {
        global $DB;
        [$instance, , , $item, $student] = $this->setup_activity();
        $this->assertFalse(
            $DB->record_exists('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $student->id]),
            'precondition: the learner starts without a completion row'
        );

        $logid = \interactivevideo_util::get_recording_log_id($instance->id, $student->id, $item->id);

        $completion = $DB->get_record(
            'interactivevideo_completion',
            ['cmid' => $instance->id, 'userid' => $student->id],
            '*',
            MUST_EXIST
        );
        $logs = $this->logs((int) $student->id, (int) $item->id);
        $this->assertSame([$logid], array_map('intval', array_keys($logs)));
        $this->assertSame((int) $completion->id, (int) $logs[$logid]->completionid);
        $this->assertSame((int) $instance->id, (int) $logs[$logid]->cmid);

        // A second recording for the same interaction goes into the same row.
        $this->assertSame($logid, \interactivevideo_util::get_recording_log_id($instance->id, $student->id, $item->id));
        $this->assertCount(1, $this->logs((int) $student->id, (int) $item->id));
    }

    /**
     * A learner who already has a log for the interaction keeps that row.
     *
     * @return void
     */
    public function test_recording_log_reuses_the_existing_row(): void {
        [$instance, , $context, $item, $student] = $this->setup_activity();
        $this->setUser($student);
        $saved = \interactivevideo_util::save_log(
            $student->id,
            $item->id,
            $instance->id,
            json_encode(['text1' => 'draft']),
            $context->id,
            1
        );
        $this->assertNotEmpty($saved->id, 'precondition: save_log wrote a row');

        $this->assertSame(
            (int) $saved->id,
            \interactivevideo_util::get_recording_log_id($instance->id, $student->id, $item->id)
        );
        $this->assertCount(1, $this->logs((int) $student->id, (int) $item->id));
    }

    /**
     * The progress save that follows a recording updates the recording's row instead of adding one.
     *
     * The control is the text: the save must have written to that row, or the count alone could
     * hold because the save wrote nothing at all. Its file address is kept as @@PLUGINFILE@@, so it
     * survives a restore into another context.
     *
     * @return void
     */
    public function test_save_progress_writes_into_the_recording_log(): void {
        [$instance, , $context, $item, $student] = $this->setup_activity();
        $this->setUser($student);
        $logid = \interactivevideo_util::get_recording_log_id($instance->id, $student->id, $item->id);

        $fileurl = \moodle_url::make_pluginfile_url(
            $context->id,
            'mod_interactivevideo',
            'text1',
            $logid,
            '/',
            'recording-1.webm'
        )->out(false);
        $details = json_encode(['state' => ['audio' => $fileurl]]);

        \interactivevideo_util::save_progress(
            $instance->id,
            $student->id,
            json_encode([(string) $item->id]),
            json_encode(['id' => $item->id, 'hasDetails' => true, 'xp' => 10]),
            true,
            'contentbank',
            $details,
            0,
            0,
            0,
            0,
            0,
            false,
            0
        );

        $logs = $this->logs((int) $student->id, (int) $item->id);
        $this->assertSame([$logid], array_map('intval', array_keys($logs)), 'the save added a second log row');
        $text = (string) $logs[$logid]->text1;
        $this->assertStringContainsString('@@PLUGINFILE@@', $text, 'the save did not write into the recording log');
        $this->assertStringNotContainsString($fileurl, str_replace('\/', '/', $text));
    }

    /**
     * The upload action takes the activity, the context and the user from the interaction and the session.
     *
     * Structural, because ajax.php is a script and not callable from a test. Changes that must make it
     * fail: authorising against the posted contextid, skipping require_login() or the guest refusal, or
     * creating the log row anywhere but get_recording_log_id(), which holds the completion lock.
     *
     * @return void
     */
    public function test_upload_action_derives_its_target_from_the_interaction(): void {
        $source = file_get_contents(__DIR__ . '/../ajax.php');
        $start = strpos($source, "case 'upload_recording':");
        $this->assertNotFalse($start, 'the upload_recording action has been renamed; this test needs updating');
        $end = strpos($source, "    case '", $start + 1);
        $body = substr($source, $start, $end - $start);

        $this->assertStringContainsString('interactivevideo_util::resolve_item_context($annotationid)', $body);
        $this->assertStringContainsString('require_login($cm->course, false, $cm)', $body);
        $this->assertStringContainsString("require_capability('mod/interactivevideo:view', \$modulecontext)", $body);
        $this->assertStringContainsString('isguestuser()', $body);
        $this->assertStringContainsString('interactivevideo_util::get_recording_log_id(', $body);
        $this->assertDoesNotMatchRegularExpression('/\$context\b/', $body, 'the posted context is consulted');
        $this->assertStringNotContainsString("required_param('cmid'", $body);
        $this->assertStringNotContainsString('recording_store::get_log_id(', $body);
    }

    /**
     * Two recordings saved in the same second get two addresses, and the second replaces the first.
     *
     * Change that must make it fail: name the file by the second alone again, which gives the second save
     * the first one's address.
     *
     * @return void
     */
    public function test_recordings_in_one_second_get_their_own_address(): void {
        [$instance, , $context, $item, $student] = $this->setup_activity();
        $this->setUser($student);
        $logid = \interactivevideo_util::get_recording_log_id($instance->id, $student->id, $item->id);
        $webm = base64_encode("\x1A\x45\xDF\xA3" . 'recorded audio');

        $first = \mod_interactivevideo\local\recording_store::save($context, 'mod_interactivevideo', $logid, 'webm', $webm);
        $second = \mod_interactivevideo\local\recording_store::save($context, 'mod_interactivevideo', $logid, 'webm', $webm);

        $this->assertNotSame($first, $second);
        $files = get_file_storage()->get_area_files($context->id, 'mod_interactivevideo', 'text1', $logid, 'id', false);
        $this->assertCount(1, $files, 'control: the second recording replaced the first');
        $this->assertStringEndsWith('/' . reset($files)->get_filename(), $second);
    }

    /**
     * A recording a scanner refuses, or could not scan, is not stored, and the earlier one stays.
     *
     * @return void
     */
    public function test_a_refused_recording_leaves_the_earlier_one(): void {
        global $CFG;
        require_once(__DIR__ . '/fixtures/failing_antivirus.php');
        [$instance, , $context, $item, $student] = $this->setup_activity();
        $this->setUser($student);
        $logid = \interactivevideo_util::get_recording_log_id($instance->id, $student->id, $item->id);
        $webm = base64_encode("\x1A\x45\xDF\xA3" . 'recorded audio');
        $save = fn() => \mod_interactivevideo\local\recording_store::save($context, 'mod_interactivevideo', $logid, 'webm', $webm);
        $names = fn() => array_values(array_map(
            fn($file) => $file->get_filename(),
            get_file_storage()->get_area_files($context->id, 'mod_interactivevideo', 'text1', $logid, 'id', false)
        ));
        $save();
        $before = $names();
        $this->assertCount(1, $before, 'precondition');

        $CFG->antiviruses = 'ivfailing';
        try {
            $save();
            $this->fail('a recording nobody could scan was stored');
        } catch (\core\antivirus\scanner_exception $e) {
            $this->assertSame('antivirusfailed', $e->errorcode);
        }
        $this->assertSame($before, $names());

        // Control: without a scanner the next one replaces it.
        $CFG->antiviruses = '';
        $save();
        $this->assertCount(1, $names());
        $this->assertNotSame($before, $names());
    }

    /**
     * The scan comes before the file is stored, and the deletion after.
     *
     * A file pool that refuses the new file cannot be staged here, so the order is read in the source.
     *
     * @return void
     */
    public function test_the_new_recording_is_stored_before_the_earlier_one_goes(): void {
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/mod/interactivevideo/classes/local/recording_store.php');
        $save = substr($source, strpos($source, 'function save('));
        $scan = strpos($save, 'self::scan(');
        $create = strpos($save, 'create_file_from_string(');
        $delete = strpos($save, '->delete()');
        $this->assertTrue(0 < $scan && $scan < $create && $create < $delete);
    }
}
