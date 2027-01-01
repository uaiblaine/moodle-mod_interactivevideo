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

/**
 * Tests that the four dynamic forms authorise against the object they write to.
 *
 * All four repeated one shape: the capability was checked against a contextid the caller sent, and
 * the write then targeted a different id the caller also sent. Each pair of tests below sends the
 * two apart on purpose. The negative one alone would pass against a form that refused everything,
 * so the positive one is its control: it points the contextid at a course the actor holds nothing
 * in and still expects success, which is only possible if that parameter has stopped being read.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\form\base_form
 * @covers     \mod_interactivevideo\form\quicksettings_form
 * @covers     \mod_interactivevideo\form\reset_form
 * @covers     \mod_interactivevideo\form\bulk_upload_form
 * @covers     \mod_interactivevideo\form\settings_form
 * @covers     \interactivevideo_util::resolve_cm_context
 */
final class dynamic_form_context_test extends \advanced_testcase {
    /** @var \stdClass The course the actor may edit in. */
    private $owncourse;

    /** @var \stdClass An interactive video in the course the actor may edit in. */
    private $ownvideo;

    /** @var \stdClass The course the actor is only a student in. */
    private $othercourse;

    /** @var \stdClass An interactive video in the course the actor is only a student in. */
    private $othervideo;

    /**
     * Two courses, an interactive video in each, and one user who may edit in the first only.
     *
     * The actor is enrolled in both. Being a student in the second is deliberate: it lets
     * require_login() succeed there, so what the negative tests observe is the capability check on
     * the derived context rather than a bare enrolment failure.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->owncourse = $generator->create_course();
        $this->othercourse = $generator->create_course();
        $this->ownvideo = $this->create_video((int) $this->owncourse->id);
        $this->othervideo = $this->create_video((int) $this->othercourse->id);

        $actor = $generator->create_user();
        $generator->enrol_user($actor->id, $this->owncourse->id, 'editingteacher');
        $generator->enrol_user($actor->id, $this->othercourse->id, 'student');
        $this->setUser($actor);
    }

    /**
     * Create a real interactive video activity with its course module.
     *
     * Mirrors testing_module_generator the same way save_progress_test does, rather than going
     * through the module generator in tests/generator/lib.php: nothing here needs a grade item.
     *
     * @param int $courseid The course to create it in.
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(int $courseid): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and since 2.0 the reachability
           rule drops interactions whose type is not enabled, so enable them the way upstream's own
           generator does or every richtext fixture is unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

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
     * Build one of the four forms the way core_form_dynamic_form does.
     *
     * The last argument is what makes the constructor validate the context and check access, which
     * is the whole authorisation of these classes.
     *
     * @param string $class The form class to build.
     * @param array $data The submitted form data.
     * @return \core_form\dynamic_form The constructed form.
     */
    private function build(string $class, array $data): \core_form\dynamic_form {
        return new $class(null, null, 'post', '', null, true, $data, true);
    }

    /**
     * Read the context a form resolved for itself.
     *
     * @param \core_form\dynamic_form $form The constructed form.
     * @return \context The context it authorised against.
     */
    private function resolved_context(\core_form\dynamic_form $form): \context {
        $method = new \ReflectionMethod($form, 'get_context_for_dynamic_submission');
        $method->setAccessible(true);
        return $method->invoke($form);
    }

    /**
     * quicksettings_form ignores the contextid it is sent.
     *
     * The control for the test below. It points contextid at a module the actor may not edit while
     * naming their own activity, so it can only succeed if that parameter no longer decides
     * anything.
     *
     * @return void
     */
    public function test_quicksettings_authorises_the_named_course_module_not_the_named_context(): void {
        $form = $this->build(\mod_interactivevideo\form\quicksettings_form::class, [
            'contextid' => \context_module::instance($this->othervideo->cmid)->id,
            'cmid' => $this->ownvideo->cmid,
            'courseid' => $this->othercourse->id,
            'interaction' => $this->othervideo->id,
        ]);

        $this->assertSame(
            \context_module::instance($this->ownvideo->cmid)->id,
            $this->resolved_context($form)->id
        );
    }

    /**
     * quicksettings_form refuses a course module in a course the actor may not edit in.
     *
     * @return void
     */
    public function test_quicksettings_refuses_a_course_module_the_actor_cannot_edit(): void {
        $this->expectException(\required_capability_exception::class);
        $this->build(\mod_interactivevideo\form\quicksettings_form::class, [
            'contextid' => \context_module::instance($this->ownvideo->cmid)->id,
            'cmid' => $this->othervideo->cmid,
            'courseid' => $this->owncourse->id,
            'interaction' => $this->ownvideo->id,
        ]);
    }

    /**
     * Quick settings keep the outcome screen options of the activity they write, not of the one named.
     *
     * The form does not offer those three options, so it carries the stored ones forward. It used to
     * read them from the posted interaction id, which let a forged id copy another activity's choices
     * onto this one. The control is the authorised activity's own stored option surviving the save:
     * without it, a save that dropped the stored options altogether would pass the first assertion.
     *
     * @return void
     */
    public function test_quicksettings_keeps_the_stored_options_of_the_authorised_activity(): void {
        global $DB;

        $DB->set_field('interactivevideo', 'displayoptions', json_encode(['showoutcomesonreport' => 1]), [
            'id' => $this->ownvideo->id,
        ]);
        $DB->set_field('interactivevideo', 'displayoptions', json_encode(['showoutcomesonstartscreen' => 1]), [
            'id' => $this->othervideo->id,
        ]);

        $form = new class (null, null, 'post', '', null, true, [
            'contextid' => \context_module::instance($this->ownvideo->cmid)->id,
            'cmid' => $this->ownvideo->cmid,
            'courseid' => $this->owncourse->id,
            'interaction' => $this->othervideo->id,
        ], true) extends \mod_interactivevideo\form\quicksettings_form {
            /** @var \stdClass Stands in for the submitted values. */
            public $stubbeddata;

            /**
             * Return the stubbed submission instead of parsing a real one.
             *
             * @return \stdClass The stubbed submitted values.
             */
            public function get_data() {
                return $this->stubbeddata;
            }
        };

        $form->stubbeddata = (object) [
            'interaction' => $this->othervideo->id,
            'name' => 'Renamed',
            'posterimagefile' => 0,
            'posterimage' => '',
            'displayinline' => 0,
            'displayasstartscreen' => 0,
            'showdescription' => 0,
            'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'endscreentext' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'origin' => 'view',
        ];

        $form->process_dynamic_submission();

        $stored = json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $this->ownvideo->id]), true);
        $this->assertSame(0, $stored['showoutcomesonstartscreen'], 'the option was copied from the activity named in the request');
        $this->assertSame(1, $stored['showoutcomesonreport'], 'the authorised activity lost its own stored option');
        $this->assertSame('Renamed', $DB->get_field('interactivevideo', 'name', ['id' => $this->ownvideo->id]));
    }

    /**
     * The poster address of a quick settings save is stored only as an absolute http(s) address.
     *
     * PARAM_URL passes a relative address and an ftp:// one, which the activity page would later use as an image
     * source. Change that must make it fail: store $fromform->posterimage as it is posted again. The https row is
     * the control: the same call keeps a good address.
     *
     * @param string $posted The posted address.
     * @param string $stored What the column holds afterwards.
     * @dataProvider poster_addresses
     */
    public function test_quicksettings_stores_only_an_absolute_poster_address(string $posted, string $stored): void {
        global $DB;
        $form = new class (null, null, 'post', '', null, true, [
            'contextid' => \context_module::instance($this->ownvideo->cmid)->id,
            'cmid' => $this->ownvideo->cmid,
            'courseid' => $this->owncourse->id,
            'interaction' => $this->ownvideo->id,
        ], true) extends \mod_interactivevideo\form\quicksettings_form {
            /** @var \stdClass Stands in for the submitted values. */
            public $stubbeddata;

            /**
             * Return the stubbed submission instead of parsing a real one.
             *
             * @return \stdClass The stubbed submitted values.
             */
            public function get_data() {
                return $this->stubbeddata;
            }
        };
        $form->stubbeddata = (object) [
            'interaction' => $this->ownvideo->id,
            'name' => 'Poster test',
            'posterimagefile' => 0,
            'posterimage' => $posted,
            'displayinline' => 0,
            'displayasstartscreen' => 0,
            'showdescription' => 0,
            'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'endscreentext' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'origin' => 'view',
        ];

        $form->process_dynamic_submission();

        $this->assertSame($stored, $DB->get_field('interactivevideo', 'posterimage', ['id' => $this->ownvideo->id]));
    }

    /**
     * Posted poster addresses and what is stored.
     *
     * @return array[] Posted, stored.
     */
    public static function poster_addresses(): array {
        return [
            'ftp' => ['ftp://example.com/y.png', ''],
            'relative with a slash' => ['/pluginfile.php/1/mod_interactivevideo/posterimage/0/a.png', ''],
            'protocol relative' => ['//example.com/a.png', ''],
            'https control' => ['https://example.com/a.png', 'https://example.com/a.png'],
        ];
    }

    /**
     * bulk_upload_form ignores the contextid it is sent.
     *
     * @return void
     */
    public function test_bulk_upload_authorises_the_named_course_module_not_the_named_context(): void {
        $form = $this->build(\mod_interactivevideo\form\bulk_upload_form::class, [
            'contextid' => \context_module::instance($this->othervideo->cmid)->id,
            'id' => $this->ownvideo->cmid,
            'courseid' => $this->othercourse->id,
            'annotationid' => $this->othervideo->id,
            'prevent' => '',
        ]);

        $this->assertSame(
            \context_module::instance($this->ownvideo->cmid)->id,
            $this->resolved_context($form)->id
        );
    }

    /**
     * bulk_upload_form refuses to import into an activity the actor may not edit.
     *
     * @return void
     */
    public function test_bulk_upload_refuses_a_course_module_the_actor_cannot_edit(): void {
        $this->expectException(\required_capability_exception::class);
        $this->build(\mod_interactivevideo\form\bulk_upload_form::class, [
            'contextid' => \context_module::instance($this->ownvideo->cmid)->id,
            'id' => $this->othervideo->cmid,
            'courseid' => $this->owncourse->id,
            'annotationid' => $this->ownvideo->id,
            'prevent' => '',
        ]);
    }

    /**
     * reset_form ignores the contextid it is sent.
     *
     * @return void
     */
    public function test_reset_authorises_the_named_course_not_the_named_context(): void {
        $form = $this->build(\mod_interactivevideo\form\reset_form::class, [
            'contextid' => \context_course::instance($this->othercourse->id)->id,
            'courseid' => $this->owncourse->id,
            'cmids' => (string) $this->ownvideo->cmid,
            'action' => 'reset',
        ]);

        $this->assertSame(
            \context_course::instance($this->owncourse->id)->id,
            $this->resolved_context($form)->id
        );
    }

    /**
     * reset_form refuses a course the actor may not edit in.
     *
     * @return void
     */
    public function test_reset_refuses_a_course_the_actor_cannot_edit(): void {
        $this->expectException(\required_capability_exception::class);
        $this->build(\mod_interactivevideo\form\reset_form::class, [
            'contextid' => \context_course::instance($this->owncourse->id)->id,
            'courseid' => $this->othercourse->id,
            'cmids' => (string) $this->othervideo->cmid,
            'action' => 'reset',
        ]);
    }

    /**
     * settings_form ignores the contextid it is sent.
     *
     * @return void
     */
    public function test_settings_authorises_the_named_course_not_the_named_context(): void {
        $form = $this->build(\mod_interactivevideo\form\settings_form::class, [
            'contextid' => \context_course::instance($this->othercourse->id)->id,
            'courseid' => $this->owncourse->id,
            'id' => 0,
        ]);

        $this->assertSame(
            \context_course::instance($this->owncourse->id)->id,
            $this->resolved_context($form)->id
        );
    }

    /**
     * settings_form refuses a course the actor does not manage.
     *
     * @return void
     */
    public function test_settings_refuses_a_course_the_actor_cannot_manage(): void {
        $this->expectException(\required_capability_exception::class);
        $this->build(\mod_interactivevideo\form\settings_form::class, [
            'contextid' => \context_course::instance($this->owncourse->id)->id,
            'courseid' => $this->othercourse->id,
            'id' => 0,
        ]);
    }

    /**
     * A bulk reset only touches course modules inside the authorised course.
     *
     * get_fast_modinfo() answers for whichever course it is given and applies no access check, so
     * the list of ids has to be resolved against the course that passed the capability test.
     *
     * @return void
     */
    public function test_reset_targets_must_live_in_the_authorised_course(): void {
        $form = $this->build(\mod_interactivevideo\form\reset_form::class, [
            'contextid' => \context_course::instance($this->owncourse->id)->id,
            'courseid' => $this->owncourse->id,
            'cmids' => (string) $this->ownvideo->cmid,
            'action' => 'reset',
        ]);

        $method = new \ReflectionMethod($form, 'resolve_target_cms');
        $method->setAccessible(true);
        $modinfo = get_fast_modinfo($this->owncourse->id);

        // The control: an id from this course resolves to the right instance.
        $targets = $method->invoke($form, $modinfo, (string) $this->ownvideo->cmid);
        $this->assertCount(1, $targets);
        $this->assertSame((int) $this->ownvideo->id, (int) reset($targets)->instance);

        // An id from the other course is not in this modinfo at all.
        $this->expectException(\moodle_exception::class);
        $method->invoke($form, $modinfo, (string) $this->othervideo->cmid);
    }

    /**
     * A bulk reset refuses a course module that is not an interactive video.
     *
     * Without the module type test, the instance id of some other activity addresses whichever
     * interactive video happens to carry that number, and its row is rewritten instead.
     *
     * @return void
     */
    public function test_reset_targets_must_be_interactive_videos(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->owncourse->id]);

        $form = $this->build(\mod_interactivevideo\form\reset_form::class, [
            'contextid' => \context_course::instance($this->owncourse->id)->id,
            'courseid' => $this->owncourse->id,
            'cmids' => (string) $this->ownvideo->cmid,
            'action' => 'reset',
        ]);

        $method = new \ReflectionMethod($form, 'resolve_target_cms');
        $method->setAccessible(true);
        $modinfo = get_fast_modinfo($this->owncourse->id);

        $this->expectException(\moodle_exception::class);
        $method->invoke($form, $modinfo, $this->ownvideo->cmid . ',' . $page->cmid);
    }

    /**
     * A bulk reset is checked per course module, not only once for the course.
     *
     * The capability the form opened with was evaluated on the course, but the writes happen one
     * activity at a time and a module can deny what the course allows.
     *
     * @return void
     */
    public function test_reset_targets_are_checked_per_course_module(): void {
        global $DB;

        $form = $this->build(\mod_interactivevideo\form\reset_form::class, [
            'contextid' => \context_course::instance($this->owncourse->id)->id,
            'courseid' => $this->owncourse->id,
            'cmids' => (string) $this->ownvideo->cmid,
            'action' => 'reset',
        ]);
        $method = new \ReflectionMethod($form, 'resolve_target_cms');
        $method->setAccessible(true);

        // The control: with nothing denied, this same call resolves the activity.
        $this->assertCount(
            1,
            $method->invoke($form, get_fast_modinfo($this->owncourse->id), (string) $this->ownvideo->cmid)
        );

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability(
            'mod/interactivevideo:edit',
            CAP_PROHIBIT,
            $roleid,
            \context_module::instance($this->ownvideo->cmid)->id,
            true
        );
        accesslib_clear_all_caches_for_unit_testing();

        $this->expectException(\required_capability_exception::class);
        $method->invoke($form, get_fast_modinfo($this->owncourse->id), (string) $this->ownvideo->cmid);
    }

    /**
     * resolve_cm_context() answers for interactive videos and refuses anything else.
     *
     * @return void
     */
    public function test_resolve_cm_context_is_confined_to_this_module_type(): void {
        [$cm, $context] = \interactivevideo_util::resolve_cm_context($this->ownvideo->cmid);
        $this->assertSame((int) $this->ownvideo->id, (int) $cm->instance);
        $this->assertSame((int) $this->owncourse->id, (int) $cm->course);
        $this->assertSame(\context_module::instance($this->ownvideo->cmid)->id, $context->id);

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->owncourse->id]);
        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::resolve_cm_context($page->cmid);
    }

    /**
     * A bulk reset writes by instance id and answers by course module id.
     *
     * The two ids are different and both are needed: `update_record` addresses the interactivevideo
     * row, while the list the answer feeds is keyed by course module id. Returning the instance id
     * made the browser look up a row that does not exist and throw, so a save that had succeeded
     * left the table stale. The assertions below are a pair on purpose — re-keying before the write
     * instead of after it would satisfy the response half and silently write to the wrong activity.
     *
     * @return void
     */
    public function test_bulk_reset_writes_by_instance_and_answers_by_course_module(): void {
        global $DB;

        $DB->set_field('interactivevideo', 'intro', '<p>Original</p>', ['id' => $this->ownvideo->id]);
        $DB->set_field('interactivevideo', 'intro', '<p>Untouched</p>', ['id' => $this->othervideo->id]);

        // Skipping the site-default rebuild keeps this test about the ids it is named for.
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');
        \cache::make('mod_interactivevideo', 'interactivevideo_settings')
            ->set((int) $this->owncourse->id, (object) ['displayoptions' => json_encode([])]);

        $form = new class (null, null, 'post', '', null, true, [
            'contextid' => \context_course::instance($this->owncourse->id)->id,
            'courseid' => $this->owncourse->id,
            'cmids' => (string) $this->ownvideo->cmid,
            'action' => 'reset',
        ], true) extends \mod_interactivevideo\form\reset_form {
            /** @var \stdClass Stands in for the submitted values. */
            public $stubbeddata;

            /**
             * Return the stubbed submission instead of parsing a real one.
             *
             * @return \stdClass The stubbed submitted values.
             */
            public function get_data() {
                return $this->stubbeddata;
            }
        };

        $form->stubbeddata = (object) [
            'action' => 'reset',
            'cmids' => (string) $this->ownvideo->cmid,
            'resetintro' => 1,
            'resetappearance' => 0,
            'resetbehavior' => 0,
            'resetpasswordprotected' => 0,
            'showdescription' => 0,
            'showdescriptiononheader' => 0,
            'displayasstartscreen' => 0,
        ];

        $updated = $form->process_dynamic_submission();

        $this->assertCount(1, $updated);
        $row = reset($updated);

        // What the browser keys its table on.
        $this->assertSame((int) $this->ownvideo->cmid, (int) $row->id);
        $this->assertSame((int) $this->ownvideo->id, (int) $row->instanceid);

        /* The control: the write still landed on the activity. Re-keying before update_record would
           address the row whose id equals the course module id instead, leaving this one intact. */
        $this->assertSame(
            '',
            $DB->get_field('interactivevideo', 'intro', ['id' => $this->ownvideo->id]),
            'The reset did not reach the interactive video it was aimed at'
        );
        $this->assertSame(
            '<p>Untouched</p>',
            $DB->get_field('interactivevideo', 'intro', ['id' => $this->othervideo->id]),
            'The reset reached an interactive video that was not in the batch'
        );
    }

    /**
     * Course settings are written to the authorised course's row, not to a row id in the payload.
     *
     * The write used to be keyed on both a courseid and a settings row id taken from the
     * submission, so naming another course's row overwrote it and reattributed it. get_data() is
     * stubbed here because driving the full mform submission machinery is not portable across the
     * PHPUnit versions this plugin is built on; everything the write depends on is real.
     *
     * @return void
     */
    public function test_settings_are_written_to_the_authorised_course(): void {
        global $DB;

        $victimrow = (int) $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $this->othercourse->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'endscreentext' => 'Belongs to the other course',
            'displayasstartscreen' => 0,
            'completionpercentage' => 0,
            'displayoptions' => '{}',
            'extendedcompletion' => '',
        ]);

        $form = new class (null, null, 'post', '', null, true, [
            'contextid' => \context_course::instance($this->owncourse->id)->id,
            'courseid' => $this->owncourse->id,
            'id' => 0,
        ], true) extends \mod_interactivevideo\form\settings_form {
            /** @var \stdClass Stands in for the submitted values. */
            public $stubbeddata;

            /**
             * Return the stubbed submission instead of parsing a real one.
             *
             * @return \stdClass The stubbed submitted values.
             */
            public function get_data() {
                return $this->stubbeddata;
            }
        };

        // Everything a caller could choose points at the other course's row.
        $form->stubbeddata = (object) [
            'id' => $victimrow,
            'courseid' => $this->othercourse->id,
            'contextid' => \context_course::instance($this->othercourse->id)->id,
            'posterimagefile' => 0,
            'endscreentext' => ['text' => 'Written by the actor', 'format' => FORMAT_HTML, 'itemid' => 0],
            'displayasstartscreen' => 0,
            'completionpercentage' => 0,
            'watchtillend' => 0,
            'showdescription' => 0,
            'source' => 'url',
            'completionview' => 0,
            'grade' => 100,
            'gradepass' => 0,
            'gradecat' => 0,
            'completionusegrade' => 0,
        ];

        $saved = $form->process_dynamic_submission();

        $this->assertSame((int) $this->owncourse->id, (int) $saved->courseid);
        $this->assertNotSame($victimrow, (int) $saved->id);

        $victim = $DB->get_record('interactivevideo_settings', ['id' => $victimrow]);
        $this->assertSame((int) $this->othercourse->id, (int) $victim->courseid);
        $this->assertSame('Belongs to the other course', $victim->endscreentext);

        $own = $DB->get_record('interactivevideo_settings', ['courseid' => $this->owncourse->id]);
        $this->assertSame('Written by the actor', $own->endscreentext);
    }

    /**
     * Insert an interaction directly.
     *
     * @param \stdClass $video The activity it belongs to, as create_video() returned it.
     * @return int The interaction id.
     */
    private function create_item(\stdClass $video): int {
        global $DB;

        return (int) $DB->insert_record('interactivevideo_items', (object) [
            'timecreated' => time(),
            'timemodified' => time(),
            'courseid' => $video->courseid,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'timestamp' => 10.0,
            'title' => 'Interaction',
            'content' => '',
            'xp' => 0,
            'displayoptions' => 'popup',
            'type' => 'richtext',
            'hascompletion' => 0,
            'completiontracking' => 'none',
            'advanced' => '{}',
            'contextid' => \context_module::instance($video->cmid)->id,
            'requiremintime' => 0,
        ]);
    }

    /**
     * base_form ignores the contextid it is sent, and authorises the activity it writes into.
     *
     * The control for the tests below: it points contextid at an activity the actor may not edit
     * while naming their own, so it can only pass if that parameter stopped deciding anything.
     *
     * These tests build the richtext form, the default content type's, which inherits all of this:
     * base_form itself is refused (base_form_registered_form_test).
     *
     * @return void
     */
    public function test_base_form_authorises_the_named_activity_not_the_named_context(): void {
        $form = $this->build(\ivplugin_richtext\form::class, [
            'contextid' => \context_module::instance($this->othervideo->cmid)->id,
            'id' => 0,
            'annotationid' => $this->ownvideo->id,
            'cmid' => $this->othervideo->cmid,
            'courseid' => $this->othercourse->id,
        ]);

        $this->assertSame(
            \context_module::instance($this->ownvideo->cmid)->id,
            $this->resolved_context($form)->id
        );
    }

    /**
     * base_form refuses to create an interaction in an activity the actor may not edit.
     *
     * The shape the finding was about: every value here except the annotationid points at the
     * actor's own course, and the annotationid is what actually decides where the row lands.
     *
     * @return void
     */
    public function test_base_form_refuses_an_activity_the_actor_cannot_edit(): void {
        $this->expectException(\required_capability_exception::class);
        $this->build(\ivplugin_richtext\form::class, [
            'contextid' => \context_module::instance($this->ownvideo->cmid)->id,
            'id' => 0,
            'annotationid' => $this->othervideo->id,
            'cmid' => $this->ownvideo->cmid,
            'courseid' => $this->owncourse->id,
        ]);
    }

    /**
     * Editing an interaction, the row decides where it lives, not the request.
     *
     * On the edit leg the posted annotationid is not consulted at all: an actor who may edit their
     * own activity cannot retarget an existing interaction into another one by editing the hidden
     * input, and cannot reach someone else's interaction by naming their own activity beside it.
     *
     * @return void
     */
    public function test_base_form_editing_takes_its_target_from_the_row(): void {
        $ownitem = $this->create_item($this->ownvideo);

        $form = $this->build(\ivplugin_richtext\form::class, [
            'contextid' => \context_module::instance($this->othervideo->cmid)->id,
            'id' => $ownitem,
            'annotationid' => $this->othervideo->id,
            'cmid' => $this->othervideo->cmid,
            'courseid' => $this->othercourse->id,
        ]);

        $this->assertSame(
            \context_module::instance($this->ownvideo->cmid)->id,
            $this->resolved_context($form)->id
        );

        // And the other way round: the row is in the activity the actor may not edit.
        $otheritem = $this->create_item($this->othervideo);
        $this->expectException(\required_capability_exception::class);
        $this->build(\ivplugin_richtext\form::class, [
            'contextid' => \context_module::instance($this->ownvideo->cmid)->id,
            'id' => $otheritem,
            'annotationid' => $this->ownvideo->id,
            'cmid' => $this->ownvideo->cmid,
            'courseid' => $this->owncourse->id,
        ]);
    }

    /**
     * The capability asked for is the one the editor page already demands.
     *
     * :addinstance is a course-level capability about creating activities, and asking for it at a
     * module context meant every module context on the site answered yes. The page that leads here
     * gates on :edit, so requiring anything less was the form disagreeing with its own entry point.
     *
     * @return void
     */
    public function test_base_form_requires_edit_and_not_addinstance(): void {
        $context = \context_module::instance($this->ownvideo->cmid);
        $roleid = $this->getDataGenerator()->create_role();
        role_assign($roleid, $GLOBALS['USER']->id, $context->id);

        /* Granted the capability the form used to ask for, and refused the one it asks for now.
           A form still checking :addinstance would build; this one must not. */
        assign_capability('mod/interactivevideo:addinstance', CAP_ALLOW, $roleid, $context->id, true);
        assign_capability('mod/interactivevideo:edit', CAP_PROHIBIT, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        $this->assertTrue(has_capability('mod/interactivevideo:addinstance', $context));
        $this->assertFalse(has_capability('mod/interactivevideo:edit', $context));

        $this->expectException(\required_capability_exception::class);
        $this->build(\ivplugin_richtext\form::class, [
            'contextid' => $context->id,
            'id' => 0,
            'annotationid' => $this->ownvideo->id,
            'cmid' => $this->ownvideo->cmid,
            'courseid' => $this->owncourse->id,
        ]);
    }

    /**
     * The four fields that decide where a row lands come from the activity, on both legs.
     *
     * The display leg matters as much as the save: the content types prepare their draft file areas
     * from the contextid this returns, so a display leg that kept the posted value while the save
     * leg used the derived one would write a legitimate author's files into one context and look for
     * them in another.
     *
     * @return void
     */
    public function test_base_form_derives_the_fields_that_decide_where_the_row_lands(): void {
        $form = $this->build(\ivplugin_richtext\form::class, [
            'contextid' => \context_module::instance($this->othervideo->cmid)->id,
            'id' => 0,
            'annotationid' => $this->ownvideo->id,
            'cmid' => $this->othervideo->cmid,
            'courseid' => $this->othercourse->id,
            'type' => 'richtext',
        ]);

        $data = $form->set_data_default();

        $this->assertSame((int) $this->ownvideo->id, (int) $data->annotationid, 'annotationid was not derived');
        $this->assertSame((int) $this->ownvideo->cmid, (int) $data->cmid, 'cmid came from the request');
        $this->assertSame((int) $this->owncourse->id, (int) $data->courseid, 'courseid came from the request');
        $this->assertSame(
            (int) \context_module::instance($this->ownvideo->cmid)->id,
            (int) $data->contextid,
            'contextid came from the request'
        );

        /* Control: the values that were posted really are different from the derived ones, so the
           assertions above distinguish the two rather than agreeing by construction. */
        $this->assertNotSame((int) $this->ownvideo->cmid, (int) $this->othervideo->cmid);
        $this->assertNotSame((int) $this->owncourse->id, (int) $this->othercourse->id);

        /* And again on the edit leg, which is the one that proves this. Creating an interaction runs
           the course-defaults merge, and that merge writes a record over the data and so has to
           re-derive afterwards — which means the create path is covered twice and would still pass
           if the derivation at the top of this method were removed. Editing skips the merge, so
           there the derivation at the top is the only thing standing between a posted cmid and the
           file areas prepared from it. Mutation testing is what found that; the create case alone
           was green against exactly that defect. */
        $ownitem = $this->create_item($this->ownvideo);
        $editform = $this->build(\ivplugin_richtext\form::class, [
            'contextid' => \context_module::instance($this->othervideo->cmid)->id,
            'id' => $ownitem,
            'annotationid' => $this->othervideo->id,
            'cmid' => $this->othervideo->cmid,
            'courseid' => $this->othercourse->id,
            'type' => 'richtext',
        ]);

        $editdata = $editform->set_data_default();

        $this->assertSame((int) $this->ownvideo->id, (int) $editdata->annotationid, 'annotationid was not derived on edit');
        $this->assertSame((int) $this->ownvideo->cmid, (int) $editdata->cmid, 'cmid came from the request on edit');
        $this->assertSame((int) $this->owncourse->id, (int) $editdata->courseid, 'courseid came from the request on edit');
        $this->assertSame(
            (int) \context_module::instance($this->ownvideo->cmid)->id,
            (int) $editdata->contextid,
            'contextid came from the request on edit'
        );
    }

    /**
     * The submitted data carries the derived fields, whoever ends up writing it.
     *
     * This is the assertion that covers the content types the fix would otherwise have missed. Five
     * of them — including richtext, this plugin's default — reimplement process_dynamic_submission()
     * and never call parent, so forcing the fields there would have protected everything except the
     * most common case. All five begin with get_data(), so that is where the forcing lives, and this
     * is what proves it survives the route they take.
     *
     * @return void
     */
    public function test_base_form_submitted_data_carries_the_derived_fields(): void {
        require_once(__DIR__ . '/fixtures/base_form_probe.php');

        $submitted = [
            'contextid' => \context_module::instance($this->othervideo->cmid)->id,
            'id' => 0,
            'annotationid' => $this->ownvideo->id,
            'cmid' => $this->othervideo->cmid,
            'courseid' => $this->othercourse->id,
            'type' => 'richtext',
            'timestamp' => 10.0,
            'hascompletion' => 0,
            'start' => '00:00:00.00',
            'end' => '00:00:10.00',
            'timestampassist' => '00:00:05.00',
        ];

        /* Two things are needed before get_data() returns anything, and neither is the data.
           _process_submission() takes the ajax form data as the submission when it is present, and
           discards the whole thing unless it carries the _qf__<formname> marker — so the marker has
           to be in that array, not only in $_POST. mock_submit(), which is what core's own formslib
           tests use, is what supplies the sesskey that the marker then makes it check. */
        $class = \mod_interactivevideo\tests\fixtures\base_form_probe::class;
        $submitted['_qf__' . str_replace('\\', '_', $class)] = 1;
        $class::mock_submit($submitted);
        $form = $this->build($class, $submitted);

        $data = $form->get_data();

        /* Control: the form really did submit and validate. Without this the four assertions below
           would pass vacuously against a get_data() that had started returning null. */
        $this->assertNotNull($data, 'the probe form did not submit, so nothing below was checked');

        $this->assertSame((int) $this->ownvideo->id, (int) $data->annotationid, 'annotationid was not forced');
        $this->assertSame((int) $this->ownvideo->cmid, (int) $data->cmid, 'cmid was not forced');
        $this->assertSame((int) $this->owncourse->id, (int) $data->courseid, 'courseid was not forced');
        $this->assertSame(
            (int) \context_module::instance($this->ownvideo->cmid)->id,
            (int) $data->contextid,
            'contextid was not forced'
        );
    }
}
