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
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once(__DIR__ . '/fixtures/servergraded_contenttype.php');
require_once(__DIR__ . '/fixtures/servergraded_bare_contenttype.php');

/**
 * The server-graded item contract: the learner projection and the trusted completion entry point.
 *
 * The fixture type ivtestfixture_graded keeps its answer key in text2 and strips it in learner_item();
 * richtext, which strips nothing and is not server-graded, is the control throughout.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'project_items_for_viewer')]
#[CoversMethod(\interactivevideo_util::class, 'project_item_for_viewer')]
#[CoversMethod(\interactivevideo_util::class, 'get_items_for_viewer')]
#[CoversMethod(\interactivevideo_util::class, 'get_contenttype_handler')]
#[CoversMethod(\interactivevideo_util::class, 'is_server_graded_type')]
#[CoversMethod(\interactivevideo_util::class, 'render_interaction')]
#[CoversMethod(\interactivevideo_util::class, 'save_progress')]
#[CoversMethod(\interactivevideo_util::class, 'record_graded_completion')]
#[CoversMethod(\interactivevideo_util::class, 'require_client_writable_type')]
#[CoversMethod(\interactivevideo_util::class, 'require_import_source_access')]
final class server_graded_items_test extends \advanced_testcase {
    /** @var string The answer key the fixture type keeps in text2. */
    private const KEY = 'the correct answer is B';

    /**
     * An activity with one fixture item and one richtext item, plus a learner and an editor.
     *
     * @param array $instanceoverrides Field overrides for the instance.
     * @return array [course, instance, cm, context, graded item, richtext item, student, editor]
     */
    private function setup_activity(array $instanceoverrides = []): array {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $generator->enable_bundled_contenttypes();
        $enabled = array_filter(explode(',', (string) get_config('mod_interactivevideo', 'enablecontenttypes')));
        $enabled[] = 'ivtestfixture_graded';
        set_config('enablecontenttypes', implode(',', array_unique($enabled)), 'mod_interactivevideo');

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $generator->create_instance(['course' => $course->id] + $instanceoverrides);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);

        $graded = $generator->create_item($instance, [
            'type' => 'testgraded',
            'xp' => 10,
            'timestamp' => 5,
            'text2' => self::KEY,
            'completiontracking' => 'complete',
        ]);
        $plain = $generator->create_item($instance, ['type' => 'richtext', 'xp' => 10, 'timestamp' => 6, 'text2' => 'kept']);

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $editor = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        return [$course, $instance, $cm, $context, $graded, $plain, $student, $editor];
    }

    /**
     * The row of the given id from a list of rows.
     *
     * @param array $rows Rows as objects or arrays.
     * @param int $id The id to find.
     * @return \stdClass|null
     */
    private function row(array $rows, int $id): ?\stdClass {
        foreach ($rows as $row) {
            $row = (object) $row;
            if ((int) $row->id === $id) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Save a completion the way ajax.php does.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @param \stdClass $item The interaction.
     * @param bool $markdone Mark done or un-mark.
     * @param string|null $postedtype The annotationtype the client posts, the item's own when null.
     * @return \stdClass
     */
    private function client_save(
        \stdClass $instance,
        int $userid,
        \stdClass $item,
        bool $markdone,
        ?string $postedtype = null
    ): \stdClass {
        return \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            json_encode([(string) $item->id]),
            json_encode(['id' => (int) $item->id, 'xp' => 10, 'hasDetails' => true]),
            $markdone,
            $postedtype ?? $item->type,
            'details',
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
     * The learner's payload carries the projection; the editor's carries the row as stored.
     */
    public function test_the_learner_payload_is_projected_and_the_editors_is_not(): void {
        $this->resetAfterTest();
        [, $instance, , $context, $graded, $plain, $student, $editor] = $this->setup_activity();

        $this->setUser($student);
        $items = \interactivevideo_util::get_items_for_viewer($instance->id, $context);
        $this->assertFalse(property_exists($this->row($items, (int) $graded->id), 'text2'), 'the key reached the learner');
        // The fixture's learner_item() also rewrites the routing fields; the module puts them back.
        $projected = $this->row($items, (int) $graded->id);
        $this->assertSame('testgraded', $projected->type, 'the projection rerouted the type');
        $this->assertEquals($instance->id, $projected->annotationid, 'the projection rerouted the activity');
        $this->assertEquals($graded->cmid, $projected->cmid, 'the projection rerouted the course module');
        $this->assertSame('kept', $this->row($items, (int) $plain->id)->text2, 'a type that strips nothing lost a field');
        $this->assertSame(array_keys($items), range(0, count($items) - 1), 'the payload is a list');

        // The projection is made on a copy: the shared cache still holds the key for the next editor.
        $cached = \interactivevideo_util::get_cached_items($instance->id);
        $this->assertSame(self::KEY, $cached[$graded->id]->text2, 'the projection was written through the cache');

        $this->setUser($editor);
        $items = \interactivevideo_util::get_items_for_viewer($instance->id, $context);
        $this->assertSame(self::KEY, $this->row($items, (int) $graded->id)->text2, 'the editor lost the key');
    }

    /**
     * A row whose type no enabled content type declares is withheld from the learner, not sent raw.
     */
    public function test_a_row_of_an_undeclared_type_is_withheld_from_the_learner(): void {
        $this->resetAfterTest();
        [, $instance, , $context, , , $student, $editor] = $this->setup_activity();
        $orphan = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($instance, ['type' => 'nosuchtype', 'text2' => self::KEY]);

        $this->setUser($student);
        $this->assertNull(
            $this->row(\interactivevideo_util::get_items_for_viewer($instance->id, $context), (int) $orphan->id),
            'a row no handler can project reached the learner'
        );

        $this->setUser($editor);
        $this->assertNotNull(
            $this->row(\interactivevideo_util::get_items_for_viewer($instance->id, $context), (int) $orphan->id),
            'the editor lost a row'
        );
    }

    /**
     * A row of an undeclared type renders as nothing, for an editor too, rather than as the row's JSON.
     *
     * The control is the editor's render of a declared type, which reaches its content type.
     * Change that must make it fail: return the arguments as JSON again when no class answers.
     */
    public function test_a_row_of_an_undeclared_type_renders_empty(): void {
        $this->resetAfterTest();
        [, $instance, , $context, $graded, , $student, $editor] = $this->setup_activity();
        $orphan = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($instance, ['type' => 'nosuchtype', 'text2' => self::KEY]);
        [$orphanrow] = \interactivevideo_util::resolve_interaction_for_render($orphan->id);
        [$gradedrow] = \interactivevideo_util::resolve_interaction_for_render($graded->id);

        $this->setUser($editor);
        $this->assertNotSame('', \interactivevideo_util::render_interaction(clone $gradedrow, $context), 'control');
        $this->assertSame('', \interactivevideo_util::render_interaction(clone $orphanrow, $context));

        $this->setUser($student);
        $this->assertSame('', \interactivevideo_util::render_interaction(clone $orphanrow, $context));
    }

    /**
     * The content type's get_content() receives the projection when a learner renders, the row for an editor.
     */
    public function test_the_render_arguments_are_projected_for_the_learner(): void {
        $this->resetAfterTest();
        [, , , $context, $graded, , $student, $editor] = $this->setup_activity();
        [$row] = \interactivevideo_util::resolve_interaction_for_render($graded->id);

        $this->setUser($student);
        $arg = json_decode(\interactivevideo_util::render_interaction(clone $row, $context), true);
        $this->assertSame((int) $graded->id, (int) $arg['id'], 'the fixture did not render');
        $this->assertSame('testgraded', $arg['type'], 'get_content() was handed a rerouted type');
        $this->assertEquals($row->annotationid, $arg['annotationid'], 'get_content() was handed a rerouted activity');
        $this->assertArrayNotHasKey('text2', $arg, 'get_content() was handed the key for a learner');

        $this->setUser($editor);
        $arg = json_decode(\interactivevideo_util::render_interaction(clone $row, $context), true);
        $this->assertSame(self::KEY, $arg['text2'], 'get_content() lost the key for an editor');
    }

    /**
     * Both learner payload pages send what get_items_for_viewer() returns, not the raw rows.
     */
    public function test_the_payload_pages_send_the_projection(): void {
        global $CFG;
        $view = file_get_contents($CFG->dirroot . '/mod/interactivevideo/view.php');
        $this->assertMatchesRegularExpression(
            '/\$inlineitems = interactivevideo_util::get_items_for_viewer\(\$cm->instance, \$modulecontext\);/',
            $view,
            'view.php embeds the raw rows'
        );

        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $this->assertSame(1, preg_match("/case 'get_items':(.*?)\n    case '/s", $ajax, $case));
        $this->assertStringContainsString('get_items_for_viewer($id, $modulecontext)', $case[1], 'get_items sends the raw rows');
        $this->assertStringNotContainsString('::get_items(', $case[1], 'get_items still reads the raw rows');
    }

    /**
     * The client may neither mark a server-graded interaction done nor un-mark it; a normal one it may.
     */
    public function test_save_progress_refuses_the_client_for_a_server_graded_item(): void {
        $this->resetAfterTest();
        [, $instance, , , $graded, $plain, $student] = $this->setup_activity();
        $this->setUser($student);

        // Un-marking is refused as well, and posting another type's name changes nothing.
        foreach ([[true, null], [false, null], [true, 'richtext']] as [$markdone, $postedtype]) {
            try {
                $this->client_save($instance, (int) $student->id, $graded, $markdone, $postedtype);
                $this->fail('the client saved a server-graded interaction, markdone ' . (int) $markdone);
            } catch (\moodle_exception $e) {
                $this->assertSame('servergradeditem', $e->errorcode);
            }
        }
        global $DB;
        $this->assertFalse(
            $DB->record_exists('interactivevideo_log', ['annotationid' => $graded->id, 'userid' => $student->id]),
            'a refused save left a log row'
        );

        // Control: the same request for a type that is not server-graded is accepted.
        $record = $this->client_save($instance, (int) $student->id, $plain, true);
        $this->assertSame([(string) $plain->id], json_decode($record->completeditems));
        $this->assertTrue(\interactivevideo_util::is_server_graded_type('testgraded'));
        $this->assertFalse(\interactivevideo_util::is_server_graded_type('richtext'));
    }

    /**
     * The trusted entry point writes the completion, the clamped XP, the log row, the grade and the state.
     */
    public function test_record_graded_completion_writes_the_completion_through_the_lock(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [, $instance, $cm, , $graded, , $student] = $this->setup_activity([
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionpercentage' => 50,
        ]);

        require_once(__DIR__ . '/fixtures/recording_lock_factory.php');
        $factory = '\\mod_interactivevideo\\tests\\fixtures\\recording_lock_factory';
        $CFG->lock_factory = $factory;
        $factory::reset();

        $record = \interactivevideo_util::record_graded_completion(
            (int) $instance->id,
            (int) $student->id,
            (int) $graded->id,
            ['xp' => 25, 'reportView' => '##now|1s|25', 'details' => ['answer' => 'B']],
            '{"answer":"B"}'
        );

        $this->assertSame(
            [\interactivevideo_util::SAVE_LOCK_TIMEOUT],
            $factory::timeouts_for("completion_{$instance->id}_{$student->id}"),
            'the write did not take the learner\'s completion lock'
        );

        $stored = $DB->get_record('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $student->id]);
        $this->assertSame([(string) $graded->id], json_decode($stored->completeditems));
        $this->assertEquals(10, (float) $stored->xp, 'the XP was not clamped to the interaction');
        $detail = json_decode(json_decode($stored->completiondetails)[0]);
        $this->assertEquals(10, $detail->xp);
        $this->assertEquals(1, $detail->percent);
        $this->assertSame('##now|1s|10', $detail->reportView, 'the report view still shows the unclamped XP');
        $this->assertSame('B', $detail->details->answer, 'the trusted detail was not kept');

        $log = $DB->get_record('interactivevideo_log', ['annotationid' => $graded->id, 'userid' => $student->id]);
        $this->assertSame('{"answer":"B"}', $log->text1);
        $this->assertSame('testgraded', $log->char1);
        $this->assertEquals($stored->id, $log->completionid);

        // One of two interactions worth 10 each: half the grade.
        $grades = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $student->id);
        $this->assertEquals(50, (float) $grades->items[0]->grades[$student->id]->grade);

        $completion = new \completion_info(get_course($instance->course));
        $this->assertEquals(
            COMPLETION_COMPLETE,
            $completion->get_data(get_fast_modinfo($instance->course)->get_cm($cm->id), false, $student->id)->completionstate
        );
        $this->assertEquals(COMPLETION_COMPLETE, $record->overallcomplete);

        // Withdrawing it removes the log row with the completion.
        \interactivevideo_util::record_graded_completion(
            (int) $instance->id,
            (int) $student->id,
            (int) $graded->id,
            [],
            '',
            false
        );
        $stored = $DB->get_record('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $student->id]);
        $this->assertSame([], json_decode($stored->completeditems));
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['annotationid' => $graded->id, 'userid' => $student->id]));
    }

    /**
     * No completion lock, no write.
     */
    public function test_record_graded_completion_writes_nothing_without_the_lock(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [, $instance, , , $graded, , $student] = $this->setup_activity();

        require_once(__DIR__ . '/fixtures/unavailable_lock_factory.php');
        $CFG->lock_factory = '\\mod_interactivevideo\\tests\\fixtures\\unavailable_lock_factory';
        try {
            \interactivevideo_util::record_graded_completion((int) $instance->id, (int) $student->id, (int) $graded->id, [], '');
            $this->fail('the completion was written without its lock');
        } catch (\moodle_exception $e) {
            $this->assertSame('locktimeout', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['annotationid' => $graded->id]));
    }

    /**
     * The trusted entry point refuses an interaction of another activity and one of a type that is not server-graded.
     */
    public function test_record_graded_completion_refuses_what_it_may_not_write(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , , , $plain, $student] = $this->setup_activity();
        [, $other, , , $othergraded] = $this->setup_activity();

        try {
            \interactivevideo_util::record_graded_completion(
                (int) $instance->id,
                (int) $student->id,
                (int) $othergraded->id,
                [],
                ''
            );
            $this->fail('an interaction of another activity was recorded');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('unknown or non-gradable', $e->getMessage());
        }

        try {
            \interactivevideo_util::record_graded_completion((int) $instance->id, (int) $student->id, (int) $plain->id, [], '');
            $this->fail('an interaction of a client-graded type was recorded');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('not of a server-graded content type', $e->getMessage());
        }
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['userid' => $student->id]));

        try {
            $guestid = (int) guest_user()->id;
            \interactivevideo_util::record_graded_completion((int) $other->id, $guestid, (int) $othergraded->id, [], '');
            $this->fail('a guest\'s completion was recorded');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('real user', $e->getMessage());
        }

        // A subclass, such as mod_flexbook's, keeps its progress in its own tables and must not reach these.
        $subclass = new class extends \interactivevideo_util {
        };
        try {
            $subclass::record_graded_completion((int) $other->id, (int) $student->id, (int) $othergraded->id, [], '');
            $this->fail('a subclass wrote through the parent\'s tables');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('must override', $e->getMessage());
        }
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['userid' => $student->id]));

        // Control: the interaction of the activity, of the server-graded type, is recorded.
        $record = \interactivevideo_util::record_graded_completion(
            (int) $other->id,
            (int) $student->id,
            (int) $othergraded->id,
            ['xp' => 4],
            ''
        );
        $this->assertSame([(string) $othergraded->id], json_decode($record->completeditems));
    }

    /**
     * A server-graded type that declares no learner_item() stops the payload rather than sending its rows whole.
     */
    public function test_a_server_graded_type_without_a_projection_fails_closed(): void {
        $this->resetAfterTest();
        [, $instance, , $context, , , $student, $editor] = $this->setup_activity();
        set_config(
            'enablecontenttypes',
            get_config('mod_interactivevideo', 'enablecontenttypes') . ',ivtestfixture_bare',
            'mod_interactivevideo'
        );
        $bare = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($instance, ['type' => 'testbare', 'text2' => self::KEY]);

        $this->setUser($editor);
        $this->assertNotNull(
            $this->row(\interactivevideo_util::get_items_for_viewer($instance->id, $context), (int) $bare->id),
            'control: the editor'
        );

        $this->setUser($student);
        $this->expectException(\coding_exception::class);
        \interactivevideo_util::get_items_for_viewer($instance->id, $context);
    }

    /**
     * A row whose type has no handler cannot be saved from the browser, even where the reachability rule fails open.
     */
    public function test_save_progress_refuses_a_type_with_no_handler(): void {
        $this->resetAfterTest();
        [, $instance, , , $graded, , $student] = $this->setup_activity();
        $this->setUser($student);

        // An enabled list naming nothing installed makes every interaction reachable, handler or not.
        set_config('enablecontenttypes', 'local_nosuchcontenttype', 'mod_interactivevideo');
        try {
            $this->client_save($instance, (int) $student->id, $graded, true);
            $this->fail('a type nothing declares was saved from the browser');
        } catch (\moodle_exception $e) {
            $this->assertSame('contenttypeunknown', $e->errorcode);
        }

        // Disabled the ordinary way, the interaction is not even gradable.
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');
        $this->expectException(\invalid_parameter_exception::class);
        $this->client_save($instance, (int) $student->id, $graded, true);
    }

    /**
     * The browser may not write the log row of a server-graded or undeclared type, through save_log or a recording.
     */
    public function test_log_writes_from_the_browser_are_refused_for_server_graded_types(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setup_activity();

        \interactivevideo_util::require_client_writable_type('richtext');
        foreach (['testgraded' => 'servergradeditem', 'nosuchtype' => 'contenttypeunknown'] as $type => $code) {
            try {
                \interactivevideo_util::require_client_writable_type($type);
                $this->fail("{$type} was writable from the browser");
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode);
            }
        }

        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        foreach (['save_log', 'upload_recording'] as $action) {
            $this->assertSame(1, preg_match("/case '{$action}':(.*?)\n    case '/s", $ajax, $case));
            $this->assertStringContainsString(
                // The log helper starts with require_client_writable_type(); owned_log_rows_test covers it.
                'interactivevideo_util::require_client_writable_log_type((string) $item->type);',
                $case[1],
                "{$action} writes the log row of any type"
            );
        }
    }

    /**
     * Importing copies whole rows, so the source activity has to be one the caller may edit.
     */
    public function test_an_import_needs_the_edit_capability_on_the_source(): void {
        global $CFG, $PAGE;
        $this->resetAfterTest();
        [$coursea, $source] = $this->setup_activity();
        [$courseb] = $this->setup_activity();
        $author = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($author->id, $courseb->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($author->id, $coursea->id, 'student');
        $this->setUser($author);

        // Reading the theme sets it up, as the target's require_login() has done by the time ajax.php gets
        // here: the helper must not touch $PAGE, whose course can no longer change.
        $this->assertNotEmpty($PAGE->theme->name);
        $pagecourse = (int) $PAGE->course->id;

        try {
            \interactivevideo_util::require_import_source_access($source->id);
            $this->fail('a learner of the source copied its interactions');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }

        // Control: an editor of both may.
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $coursea->id, 'editingteacher');
        $this->setUser($teacher);
        [$cm] = \interactivevideo_util::require_import_source_access($source->id);
        $this->assertEquals($source->id, $cm->instance);
        $this->assertSame($pagecourse, (int) $PAGE->course->id, 'the helper moved $PAGE to the source course');

        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $this->assertSame(1, preg_match("/case 'import_annotations':(.*?)\n    case '/s", $ajax, $case));
        $this->assertStringContainsString('require_import_source_access($sourceinstance)', $case[1]);
        $this->assertStringNotContainsString("'mod/interactivevideo:view', \$sourcecontext", $case[1]);
    }

    /**
     * Holding the edit capability is not enough: a source hidden from the caller, or behind a restriction
     * the caller does not meet, is refused, and the control without either is allowed.
     */
    public function test_an_import_refuses_a_hidden_or_restricted_source_even_with_the_edit_capability(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $source, $cm] = $this->setup_activity();
        // A student role that may edit, so that only visibility can stop it: editing teachers also
        // hold viewhiddenactivities and ignoreavailabilityrestrictions.
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/interactivevideo:edit', CAP_ALLOW, $studentrole, \context_system::instance()->id, true);
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($user);

        // Control: visible and unrestricted.
        [$resolved] = \interactivevideo_util::require_import_source_access($source->id);
        $this->assertEquals($source->id, $resolved->instance);

        // Restricted until a date that has not come.
        $DB->set_field('course_modules', 'availability', json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]],
            'showc' => [false],
        ]), ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);
        try {
            \interactivevideo_util::require_import_source_access($source->id);
            $this->fail('a source behind an unmet restriction was importable');
        } catch (\moodle_exception $e) {
            $this->assertSame('activityiscurrentlyhidden', $e->errorcode);
        }

        // Hidden outright.
        $DB->set_field('course_modules', 'availability', null, ['id' => $cm->id]);
        set_coursemodule_visible($cm->id, 0);
        rebuild_course_cache($course->id, true);
        try {
            \interactivevideo_util::require_import_source_access($source->id);
            $this->fail('a hidden source was importable');
        } catch (\moodle_exception $e) {
            $this->assertSame('activityiscurrentlyhidden', $e->errorcode);
        }
    }

    /**
     * A replacing record lowers this interaction's XP in one write; without it the stored total never drops.
     */
    public function test_record_graded_completion_replaces_a_lower_retake_in_one_write(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [, $instance, , , $graded, $plain, $student] = $this->setup_activity();
        $this->setUser($student);
        $this->client_save($instance, (int) $student->id, $plain, true);
        $studentid = (int) $student->id;
        \interactivevideo_util::record_graded_completion((int) $instance->id, $studentid, (int) $graded->id, ['xp' => 10], '');

        require_once(__DIR__ . '/fixtures/recording_lock_factory.php');
        $factory = '\\mod_interactivevideo\\tests\\fixtures\\recording_lock_factory';
        $CFG->lock_factory = $factory;
        $factory::reset();
        $record = \interactivevideo_util::record_graded_completion(
            (int) $instance->id,
            (int) $student->id,
            (int) $graded->id,
            ['xp' => 4],
            '',
            true,
            true
        );
        $this->assertSame(
            [\interactivevideo_util::SAVE_LOCK_TIMEOUT],
            $factory::timeouts_for("completion_{$instance->id}_{$student->id}"),
            'the replace took more than one write'
        );
        $this->assertEquals(14, (float) $record->xp, 'the other interaction\'s XP was not kept, or the retake not taken');
        $details = array_map('json_decode', json_decode($record->completiondetails));
        $mine = array_values(array_filter($details, fn($d) => (int) $d->id === (int) $graded->id));
        $this->assertCount(1, $mine);
        $this->assertEquals(4, $mine[0]->xp);
        $grades = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $student->id);
        $this->assertEquals(70, (float) $grades->items[0]->grades[$student->id]->grade);

        // Control: the same lower result recorded without replace leaves the stored total where it was.
        [, $other, , , $othergraded, $otherplain] = $this->setup_activity();
        $this->client_save($other, (int) $student->id, $otherplain, true);
        \interactivevideo_util::record_graded_completion((int) $other->id, $studentid, (int) $othergraded->id, ['xp' => 10], '');
        $record = \interactivevideo_util::record_graded_completion(
            (int) $other->id,
            $studentid,
            (int) $othergraded->id,
            ['xp' => 4],
            ''
        );
        $this->assertEquals(20, (float) $record->xp, 'the floor no longer holds without replace');
        // And the detail keeps the XP the floor keeps, so a later clear takes all of it off.
        $details = array_map('json_decode', json_decode($record->completiondetails));
        $theirs = array_values(array_filter($details, fn($d) => (int) $d->id === (int) $othergraded->id));
        $this->assertEquals(10, $theirs[0]->xp);
        $this->assertTrue($DB->record_exists('interactivevideo_completion', ['cmid' => $other->id, 'userid' => $student->id]));
    }
}
