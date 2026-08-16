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

/**
 * Tests for the web service that renders one interaction for the player.
 *
 * It replaces core's get_fragment on that path. The reason is the session write lock, which that
 * service holds for the whole render, but the move also narrows what a caller may say: the fragment
 * API hands a callback whatever was posted, so the callback had to rebuild everything from the row,
 * whereas here the request is an id and a flag and the context that authorises it is derived.
 *
 * The tests below pin both halves. What is deliberately not asserted is the session close itself:
 * PHPUnit runs with no active session, so write_close() has nothing observable to do. The
 * declaration that goes with it is asserted instead, because that one does silently stop working if
 * the function is renamed.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\external\get_interaction_content
 * @covers     \interactivevideo_util::render_interaction
 * @covers     \interactivevideo_util::resolve_interaction_for_render
 */
final class interaction_content_ws_test extends \advanced_testcase {
    /**
     * Create a real interactive video activity with its course module.
     *
     * There is no mod_interactivevideo test generator, so create_module() cannot be used; this
     * mirrors testing_module_generator the same way fragment_getcontent_test does.
     *
     * @param int $courseid The course to create it in.
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(int $courseid): \stdClass {
        global $DB;

        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);
        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $courseid,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => 0,
        ]);
        course_add_cm_to_section($courseid, $cmid, 0, null, 'interactivevideo');

        $instance = (object) [
            'course' => $courseid,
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
        rebuild_course_cache($courseid, true);

        $instance->cmid = (int) $cmid;
        $instance->courseid = $courseid;
        return $instance;
    }

    /**
     * Insert an interaction belonging to an activity.
     *
     * annotationid is the interactivevideo INSTANCE id, not course_modules.id.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param string $type The interaction type, which selects the handler class.
     * @param array $overrides Column values to override.
     * @return int The new interactivevideo_items id.
     */
    private function create_item(\stdClass $video, string $type = 'richtext', array $overrides = []): int {
        global $DB;

        return (int) $DB->insert_record('interactivevideo_items', (object) array_merge([
            'timecreated' => time(),
            'timemodified' => time(),
            'courseid' => $video->courseid,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'timestamp' => 10.0,
            'title' => 'Interaction',
            'content' => '<p>Stored body</p>',
            'xp' => 0,
            'displayoptions' => 'popup',
            'type' => $type,
            'hascompletion' => 0,
            'completiontracking' => 'manual',
            'contentid' => 0,
            'contextid' => \context_module::instance($video->cmid)->id,
        ], $overrides));
    }

    /**
     * Call the endpoint the way lib/ajax/service.php does.
     *
     * call_external_function() rather than execute(), so the parameter cleaning, the return
     * validation and the exception handling of the real request are all in the picture.
     *
     * @param int $id The interaction id parameter.
     * @param bool|null $editmode The edit mode parameter, omitted entirely when null.
     * @return array The core web service result: error, data and exception.
     */
    private function call_endpoint(int $id, ?bool $editmode = null): array {
        $args = ['id' => $id];
        if ($editmode !== null) {
            $args['editmode'] = $editmode;
        }
        return \core_external\external_api::call_external_function(
            'mod_interactivevideo_get_interaction_content',
            $args,
            false
        );
    }

    /**
     * Enrol a fresh user in a course with a role and make them the acting user.
     *
     * @param int $courseid The course to enrol them in.
     * @param string $role The role shortname.
     * @return \stdClass The user.
     */
    private function login_enrolled(int $courseid, string $role = 'student'): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $courseid, $role);
        $this->setUser($user);
        $_POST['sesskey'] = sesskey();
        return $user;
    }

    /**
     * A learner renders an interaction in an activity they are enrolled in.
     *
     * The control for every other test here: without it they would all pass against an endpoint
     * that refused everything.
     *
     * @return void
     */
    public function test_enrolled_learner_gets_the_content(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $itemid = $this->create_item($video);
        $this->login_enrolled($video->courseid);

        $result = $this->call_endpoint($itemid);

        $this->assertFalse($result['error']);
        $this->assertStringContainsString('Stored body', $result['data']['html']);
    }

    /**
     * A learner enrolled elsewhere cannot render an interaction from another course.
     *
     * The endpoint takes no context, so this is what proves the one it uses comes from the row. The
     * actor is a student in their own course, so require_login() and validate_context() would both
     * succeed against anything they named -- what refuses them is the activity the id resolves to.
     *
     * @return void
     */
    public function test_learner_from_another_course_is_refused(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $target = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $itemid = $this->create_item($target);

        $other = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $this->login_enrolled($other->courseid);

        $result = $this->call_endpoint($itemid);

        $this->assertTrue($result['error']);
        /* Named rather than left as "some error": the refusal arrives from the require_login() inside
           validate_context(), not from the require_capability() after it, because that call is given
           the course module and cm_info::is_user_access_restricted_by_capability() consults
           mod/interactivevideo:view first. Asserting the code is what distinguishes a refusal for the
           right reason from an endpoint that has started refusing everything. */
        $this->assertSame('requireloginerror', $result['exception']->errorcode);
    }

    /**
     * The content type receives the stored row, not anything the caller can influence.
     *
     * An unmapped type is used so the render falls through to echoing its own arguments, which is
     * what makes them assertable. contentid is the one that mattered: contentbank's handler fetches
     * whatever id it is handed, with no regard for which course owns it.
     *
     * @return void
     */
    public function test_arguments_are_rebuilt_from_the_row(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $itemid = $this->create_item($video, 'nosuchtype', ['contentid' => 11]);
        $this->login_enrolled($video->courseid);
        $modulecontextid = (int) \context_module::instance($video->cmid)->id;

        $result = $this->call_endpoint($itemid);

        $decoded = json_decode($result['data']['html'], true);
        $this->assertSame(11, (int) $decoded['contentid']);
        $this->assertSame($modulecontextid, (int) $decoded['contextid']);
        $this->assertSame('<p>Stored body</p>', $decoded['content']);
    }

    /**
     * A learner asking for edit mode does not get it.
     *
     * editmode decides whether the content type prepares its draft file area or the permanent one,
     * so a learner asserting it would be choosing a server-side file path.
     *
     * @return void
     */
    public function test_editmode_is_refused_to_a_learner(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $itemid = $this->create_item($video, 'nosuchtype');
        $this->login_enrolled($video->courseid);

        $result = $this->call_endpoint($itemid, true);

        $decoded = json_decode($result['data']['html'], true);
        $this->assertFalse((bool) $decoded['editmode']);
    }

    /**
     * An editing teacher asking for edit mode gets it.
     *
     * The control for the test above, which would otherwise pass against a service that had dropped
     * the flag altogether -- and dropping it silently sends a legitimate edit at the wrong file area.
     *
     * @return void
     */
    public function test_editmode_is_honoured_for_an_editor(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $itemid = $this->create_item($video, 'nosuchtype');
        $this->login_enrolled($video->courseid, 'editingteacher');

        $result = $this->call_endpoint($itemid, true);

        $decoded = json_decode($result['data']['html'], true);
        $this->assertTrue((bool) $decoded['editmode']);
    }

    /**
     * Edit mode is off when the caller does not ask for it, even for someone who could have it.
     *
     * @return void
     */
    public function test_editmode_defaults_off_for_an_editor(): void {
        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $itemid = $this->create_item($video, 'nosuchtype');
        $this->login_enrolled($video->courseid, 'editingteacher');

        $result = $this->call_endpoint($itemid);

        $decoded = json_decode($result['data']['html'], true);
        $this->assertFalse((bool) $decoded['editmode']);
    }

    /**
     * A request naming no interaction is refused rather than reaching the row lookup.
     *
     * @return void
     */
    public function test_zero_id_is_refused(): void {
        $this->resetAfterTest();

        $video = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $this->login_enrolled($video->courseid);

        $result = $this->call_endpoint(0);

        $this->assertTrue($result['error']);
        $this->assertSame('invalidaccess', $result['exception']->errorcode);
    }

    /**
     * A request naming an interaction that does not exist is refused.
     *
     * @return void
     */
    public function test_unknown_interaction_is_refused(): void {
        $this->resetAfterTest();

        $video = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $itemid = $this->create_item($video);
        $this->login_enrolled($video->courseid);

        $result = $this->call_endpoint($itemid + 1000);

        $this->assertTrue($result['error']);
        /* A prefix rather than the whole code: dml_missing_record_exception drops the table name, and
           with it says invalidrecordunknown instead of invalidrecord, when debugging is off. */
        $this->assertStringStartsWith('invalidrecord', $result['exception']->errorcode);
    }

    /**
     * The endpoint is declared as a read-only-session service.
     *
     * The declaration is what stops core taking the session write lock at all on a site that sets
     * $CFG->enable_read_only_sessions, and nothing else observes it: drop the key, or rename the
     * function without moving the key with it, and the only symptom is that the lock comes back.
     *
     * @return void
     */
    public function test_the_service_is_declared_read_only(): void {
        global $CFG;

        $functions = [];
        require($CFG->dirroot . '/mod/interactivevideo/db/services.php');

        $this->assertArrayHasKey('mod_interactivevideo_get_interaction_content', $functions);
        $declaration = $functions['mod_interactivevideo_get_interaction_content'];
        $this->assertTrue($declaration['ajax']);
        $this->assertTrue($declaration['readonlysession']);
    }

    /**
     * The endpoint still closes the session before it renders.
     *
     * A source scan, because there is nothing to observe: PHPUnit runs with no active session, so
     * write_close() is a no-op there and deleting it leaves every other test in this file green. That
     * one line is the reason the class exists, so it gets the only control available to it.
     *
     * @return void
     */
    public function test_the_endpoint_closes_the_session_before_rendering(): void {
        global $CFG;

        $source = file_get_contents(
            $CFG->dirroot . '/mod/interactivevideo/classes/external/get_interaction_content.php'
        );

        $closes = strpos($source, '\core\session\manager::write_close();');
        $renders = strpos($source, 'render_interaction(');
        $this->assertNotFalse($closes, 'The endpoint no longer closes the session.');
        $this->assertNotFalse($renders);
        $this->assertLessThan($renders, $closes, 'The session is closed after the render, which frees nothing.');
    }

    /**
     * The JavaScript calls a web service this plugin actually declares.
     *
     * Nothing else pins the two together: rename the function in db/services.php and the player keeps
     * asking for the old name, which fails at runtime with every gate green.
     *
     * @return void
     */
    public function test_the_player_names_a_declared_web_service(): void {
        global $CFG;

        $functions = [];
        require($CFG->dirroot . '/mod/interactivevideo/db/services.php');
        $source = file_get_contents($CFG->dirroot . '/mod/interactivevideo/amd/src/displaycontent.js');

        $this->assertSame(
            1,
            preg_match("/methodname: '([a-z0-9_]+)'/", $source, $matches),
            'The render no longer names a web service.'
        );
        $this->assertArrayHasKey($matches[1], $functions);
    }

    /**
     * ajax.php asks for a lock-free session and writes to none of it.
     *
     * The declaration is what makes every action there lock-free on a site with
     * $CFG->enable_read_only_sessions, and the price is that a $SESSION write from any action other
     * than the two that take the lock back is silently dropped. Nothing in a test run observes either
     * half, so both are pinned by reading the file.
     *
     * @return void
     */
    public function test_the_ajax_script_declares_a_read_only_session(): void {
        global $CFG;

        $source = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');

        $this->assertStringContainsString("define('READ_ONLY_SESSION', true);", $source);
        $this->assertStringContainsString('restart_with_write_lock(false)', $source);
        // The lax arm of user_not_fully_set_up is the one that does not memoise itself into $SESSION.
        $this->assertStringContainsString('require_login(null, true, null, false, $hassession);', $source);
        // Anything reaching $SESSION from an action would need to join the list that takes the lock back.
        $this->assertSame(0, preg_match('/\$SESSION->\w+\s*=/', $source));
    }

    /**
     * Both entry points render the same interaction the same way.
     *
     * The fragment callback stays registered because other components may still reach it, and it now
     * shares its whole body with the endpoint. This is what would fail if the two drifted apart.
     *
     * The actor may edit and the type is unmapped on purpose, so the compared value is the whole
     * argument array including editmode. With a learner, or with a type that renders, the two sides
     * would agree even if the endpoint had stopped passing the flag through.
     *
     * @return void
     */
    public function test_the_fragment_callback_renders_the_same_content(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

        $this->resetAfterTest();
        set_config('enablecontenttypes', 'ivplugin_richtext', 'mod_interactivevideo');

        $video = $this->create_video((int) $this->getDataGenerator()->create_course()->id);
        $itemid = $this->create_item($video, 'nosuchtype');
        $this->login_enrolled($video->courseid, 'editingteacher');

        $result = $this->call_endpoint($itemid);

        $this->assertSame(
            interactivevideo_output_fragment_getcontent(['id' => $itemid]),
            $result['data']['html']
        );
    }
}
