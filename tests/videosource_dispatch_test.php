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

use mod_interactivevideo\local\videosource\dispatch;
use mod_interactivevideo\tests\fixtures\activity_source_fixture;
use mod_interactivevideo\tests\fixtures\provides_video_sources;
use mod_interactivevideo\tests\fixtures\video_source_fixture;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/fixtures/provides_video_sources.php');
require_once(__DIR__ . '/fixtures/activity_source_fixture.php');

/**
 * What the activity's form, save, restore and poster ask of the video sources of other plugins.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\videosource\dispatch
 */
final class videosource_dispatch_test extends \advanced_testcase {
    use provides_video_sources;

    /** @var string A URL the fixture claims. */
    private const CLAIMED = 'https://videos.example.test/managed/one';

    /** @var string A URL the fixture refuses. */
    private const REFUSED = 'https://videos.example.test/refused/one';

    /** @var string A URL that is not the fixture's. */
    private const PLAIN = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

    /** @var \stdClass The course. */
    private $course;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course();
    }

    /**
     * Register a source that takes part.
     *
     * @param string[] $fails The methods that throw.
     * @return activity_source_fixture
     */
    private function provide_fixture(array $fails = []): activity_source_fixture {
        $source = new activity_source_fixture(['fails' => $fails]);
        $this->provide($source);
        return $source;
    }

    /**
     * Add an interactive video.
     *
     * @param string $videourl Its URL.
     * @return \stdClass The instance, with cmid.
     */
    private function add(string $videourl): \stdClass {
        return $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id, 'type' => 'fixturetube', 'videourl' => $videourl,
        ]);
    }

    /**
     * Change the URL of an interactive video.
     *
     * @param \stdClass $iv The instance, with cmid.
     * @param string $videourl The new URL.
     * @return void
     */
    private function update(\stdClass $iv, string $videourl): void {
        global $DB;
        $data = $DB->get_record('interactivevideo', ['id' => $iv->id], '*', MUST_EXIST);
        $data->instance = $iv->id;
        $data->coursemodule = $iv->cmid;
        $data->endscreentext = ['itemid' => 0, 'text' => '', 'format' => FORMAT_HTML];
        $data->posterimagefile = 0;
        $data->videourl = $videourl;
        interactivevideo_update_instance($data);
    }

    /**
     * The activity form.
     *
     * @param \stdClass|null $iv The activity to edit, null for a new one.
     * @return \mod_interactivevideo_mod_form
     */
    private function form(?\stdClass $iv): \mod_interactivevideo_mod_form {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        $PAGE->set_url('/course/modedit.php');
        if ($iv === null) {
            [, , $cw, $cm, $data] = prepare_new_moduleinfo_data($this->course, 'interactivevideo', 0);
            return new \mod_interactivevideo_mod_form($data, $cw->section, $cm, $this->course);
        }
        $cm = get_coursemodule_from_id('interactivevideo', $iv->cmid, 0, false, MUST_EXIST);
        [, , , $data, $cw] = get_moduleinfo_data($cm, $this->course);
        return new \mod_interactivevideo_mod_form($data, $cw->section, $cm, $this->course);
    }

    /**
     * The errors of a submitted form.
     *
     * @param \stdClass|null $iv The activity edited, null for a new one.
     * @param string $videourl The submitted URL.
     * @return array
     */
    private function errors(?\stdClass $iv, string $videourl): array {
        return $this->form($iv)->validation([
            'name' => 'Lesson',
            'modulename' => 'interactivevideo',
            'course' => $this->course->id,
            'coursemodule' => $iv ? $iv->cmid : 0,
            'instance' => $iv ? $iv->id : 0,
            'cmidnumber' => '',
            'completion' => 0,
            'completionexpected' => 0,
            'completionpassgrade' => 0,
            'completionunlocked' => 0,
            'availabilityconditionsjson' => '',
            'starttime' => 0,
            'endtime' => 10,
            'startassist' => '00:00:00',
            'endassist' => '00:00:10',
            'video' => 0,
            'videourl' => $videourl,
            'type' => 'fixturetube',
            'source' => 'url',
            'grade' => 100,
            'gradepass' => 0,
            'usecustomposterimage' => 0,
        ], []);
    }

    /**
     * The cached course module information of an activity.
     *
     * @param \stdClass $iv The instance, with cmid.
     * @return array
     */
    private function customdata(\stdClass $iv): array {
        rebuild_course_cache($this->course->id, true);
        return get_fast_modinfo($this->course)->get_cm($iv->cmid)->customdata;
    }

    /**
     * With no source of another plugin nothing is asked, read or changed. This runs on every version of Moodle.
     */
    public function test_nothing_changes_without_a_source(): void {
        global $DB;
        if (class_exists('\\core\\hook\\output\\before_footer_html_generation')) {
            $this->provide();
        }
        $iv = $this->add(self::PLAIN);
        $row = $DB->get_record('interactivevideo', ['id' => $iv->id], '*', MUST_EXIST);

        $reads = $DB->perf_get_queries();
        $this->assertSame(['yt', ''], dispatch::types(['yt', ''], $iv->id));
        $this->assertSame([], dispatch::validate(['videourl' => self::REFUSED], $this->course->id, $iv->id));
        $this->assertNull(dispatch::missing_poster($row, $iv->cmid));
        $data = clone $row;
        dispatch::before_save($data, $iv->id);
        dispatch::restored($data, 2, 'restore');
        $this->assertEquals($row, $data);
        $this->assertSame($reads, $DB->perf_get_queries());

        $this->assertArrayNotHasKey('sourceposter', $this->customdata($iv));
        $this->update($iv, self::REFUSED);
        $this->assertSame(self::REFUSED, $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
    }

    /**
     * A source that implements the plain interface is not asked.
     */
    public function test_a_plain_source_takes_no_part(): void {
        global $DB;
        $this->provide(new video_source_fixture());
        $iv = $this->add(self::REFUSED);
        $this->assertSame(self::REFUSED, $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertArrayNotHasKey('sourceposter', $this->customdata($iv));
        $this->assertSame(['yt'], dispatch::types(['yt'], $iv->id));
    }

    /**
     * A new activity a source refuses is not written.
     */
    public function test_a_source_can_refuse_a_new_activity(): void {
        global $DB, $USER;
        $source = $this->provide_fixture();
        try {
            $this->add(self::REFUSED);
            $this->fail('The source refuses this video.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidvideourl', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('interactivevideo'));

        $this->add(self::CLAIMED);
        $this->assertSame(1, $DB->count_records('interactivevideo'));
        [$data, $context, $current, $userid] = $source->last_call('before_save');
        $this->assertSame(self::CLAIMED, $data->videourl);
        $this->assertEquals(\context_course::instance($this->course->id)->id, $context->id);
        $this->assertNull($current);
        $this->assertEquals($USER->id, $userid);
    }

    /**
     * A new activity has no stored row, whatever instance its data names.
     */
    public function test_a_new_activity_has_no_stored_row(): void {
        $source = $this->provide_fixture();
        $iv = $this->add(self::PLAIN);
        $data = (object) [
            'coursemodule' => 0, 'course' => $this->course->id, 'instance' => $iv->id, 'videourl' => self::REFUSED,
        ];
        try {
            interactivevideo_add_instance($data);
            $this->fail('The source refuses this video.');
        } catch (\moodle_exception $e) {
            $this->assertNull($source->last_call('before_save')[2]);
        }
    }

    /**
     * An update a source refuses is not written, and the source is shown the activity as it is stored.
     */
    public function test_a_source_can_refuse_an_update(): void {
        global $DB;
        $source = $this->provide_fixture();
        $iv = $this->add(self::PLAIN);
        try {
            $this->update($iv, self::REFUSED);
            $this->fail('The source refuses this video.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidvideourl', $e->errorcode);
        }
        $this->assertSame(self::PLAIN, $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertSame(self::PLAIN, $source->last_call('before_save')[2]->videourl);

        $this->update($iv, self::CLAIMED);
        $this->assertSame(self::CLAIMED, $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
    }

    /**
     * The form shows what a source says is wrong.
     */
    public function test_the_form_asks_the_source(): void {
        $source = $this->provide_fixture();
        $this->assertSame('Refused by the fixture', $this->errors(null, self::REFUSED)['videourl']);
        $this->assertArrayNotHasKey('videourl', $this->errors(null, self::CLAIMED));
        $this->assertNull($source->last_call('validate')[2]);

        $iv = $this->add(self::PLAIN);
        $this->assertSame('Refused by the fixture', $this->errors($iv, self::REFUSED)['videourl']);
        $this->assertSame(self::PLAIN, $source->last_call('validate')[2]->videourl);
    }

    /**
     * A source that fails to validate refuses the submission.
     */
    public function test_a_source_that_fails_to_validate_refuses(): void {
        $this->provide_fixture(['validate']);
        $expected = get_string('videosourceunchecked', 'mod_interactivevideo');
        $this->assertSame($expected, $this->errors(null, self::CLAIMED)['videourl']);
        $this->assertDebuggingCalled();
    }

    /**
     * A source adds to the form, and the form of its activity stays usable after it was unticked.
     */
    public function test_a_source_adds_to_the_form(): void {
        set_config('videosources', 'yt', 'mod_interactivevideo');
        $source = $this->provide_fixture();
        $iv = $this->add(self::CLAIMED);
        $form = $this->form($iv);
        ob_start();
        $form->display();
        $html = ob_get_clean();
        $this->assertStringContainsString('data-region="fixture-source"', $html);
        $this->assertStringContainsString('Fixture &lt;tube&gt;', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="videourl"[^>]*disabled/', $html);
        [$context, $current] = $source->last_call('form_elements');
        $this->assertEquals(\context_course::instance($this->course->id)->id, $context->id);
        $this->assertSame(self::CLAIMED, $current->videourl);

        $this->form(null);
        $this->assertNull($source->last_call('form_elements')[1]);

        $this->provide_fixture(['form_elements']);
        $this->form(null);
        $this->assertDebuggingCalled();
    }

    /**
     * The form accepts the type of the source that plays the stored video, and of no other activity.
     */
    public function test_the_types_the_form_accepts(): void {
        global $DB;
        $this->provide_fixture();
        $claimed = $this->add(self::CLAIMED);
        $plain = $this->add(self::PLAIN);
        $this->assertSame(['yt', 'fixturetube'], dispatch::types(['yt'], $claimed->id));
        $this->assertSame(['fixturetube'], dispatch::types(['fixturetube'], $claimed->id));
        $this->assertSame(['yt'], dispatch::types(['yt'], $plain->id));
        $this->assertSame(['yt'], dispatch::types(['yt'], 0));
        $DB->set_field('interactivevideo', 'source', 'file', ['id' => $claimed->id]);
        $this->assertSame(['yt'], dispatch::types(['yt'], $claimed->id));
    }

    /**
     * Copy an activity into another course.
     *
     * @param \stdClass $iv The instance, with cmid.
     * @param \stdClass $target The target course.
     * @return string The URL of the copy.
     */
    private function copy(\stdClass $iv, \stdClass $target): string {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $backup = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $iv->cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $backup->get_backupid();
        $backup->execute_plan();
        $backup->destroy();
        $restore = new \restore_controller(
            $backupid,
            $target->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id,
            \backup::TARGET_CURRENT_ADDING
        );
        $restore->execute_precheck();
        $restore->execute_plan();
        $restore->destroy();
        return $DB->get_field('interactivevideo', 'videourl', ['course' => $target->id], MUST_EXIST);
    }

    /**
     * A source is told of a restored activity and cannot change it or stop the restore.
     */
    public function test_a_source_is_told_of_a_restore(): void {
        global $USER;
        $source = $this->provide_fixture();
        $iv = $this->add(self::CLAIMED);
        $target = $this->getDataGenerator()->create_course();
        $this->assertSame(self::CLAIMED, $this->copy($iv, $target));
        [$instance, $context, $userid, $restoreid] = $source->last_call('restored');
        $this->assertSame(self::CLAIMED, $instance->videourl);
        $this->assertEquals(\context_course::instance($target->id)->id, $context->id);
        $this->assertEquals($USER->id, $userid);
        $this->assertNotSame('', $restoreid);

        $this->provide_fixture(['restored']);
        $this->assertSame(self::CLAIMED, $this->copy($iv, $this->getDataGenerator()->create_course()));
        $this->assertDebuggingCalled();
    }

    /**
     * The poster a source has is shown while the activity has none of its own.
     */
    public function test_a_source_gives_a_missing_poster(): void {
        global $DB;
        $this->provide_fixture();
        $iv = $this->add(self::CLAIMED);
        $address = (new \moodle_url('/fixture/image.php', ['id' => $iv->cmid, 'kind' => 'thumbnail']))->out(false);
        $this->assertSame($address, $this->customdata($iv)['sourceposter']);
        $this->assertSame('', (string) $this->customdata($iv)['posterimage']);
        $this->assertStringContainsString(s($address), $this->card($iv));

        $DB->set_field('interactivevideo', 'posterimage', 'https://example.com/own.jpg', ['id' => $iv->id]);
        $this->assertArrayNotHasKey('sourceposter', $this->customdata($iv));
        $this->assertStringContainsString('https://example.com/own.jpg', $this->card($iv));

        $DB->set_field('interactivevideo', 'posterimage', '', ['id' => $iv->id]);
        $DB->set_field('interactivevideo', 'source', 'file', ['id' => $iv->id]);
        $this->assertArrayNotHasKey('sourceposter', $this->customdata($iv));

        $DB->set_field('interactivevideo', 'source', 'url', ['id' => $iv->id]);
        $DB->set_field('interactivevideo', 'videourl', self::PLAIN, ['id' => $iv->id]);
        $this->assertArrayNotHasKey('sourceposter', $this->customdata($iv));

        $this->provide_fixture(['image_url']);
        $this->assertArrayNotHasKey('sourceposter', $this->customdata($iv));
        $this->assertDebuggingCalled();
    }

    /**
     * Resetting or changing the appearance shows the poster of a source and stores no other in its place.
     */
    public function test_the_forms_keep_the_poster_of_a_source(): void {
        global $DB;
        $this->provide_fixture();
        $iv = $this->add(self::CLAIMED);
        $address = $this->customdata($iv)['sourceposter'];
        $options = array_fill_keys([
            'courseindex', 'theme', 'displayinline', 'launchinpopup', 'aligncenter', 'cardsize', 'cardonly', 'columnlayout',
            'showprogressbar', 'showcompletionrequirements', 'showposterimage', 'showname', 'showposterimageright',
            'usecustomdescription', 'customdescription', 'distractionfreemode', 'startscreenonly', 'darkmode', 'usefixedratio',
            'autohidecontrols', 'alignindicator', 'disablechapternavigation', 'useoriginalvideocontrols',
            'hidemainvideocontrols', 'hideinteractions', 'beforecompletion', 'aftercompletion', 'usecustomposterimage',
        ], 0);
        $options['theme'] = 'fixturetheme';
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');
        $defaults = (object) ['displayoptions' => json_encode($options)];
        \cache::make('mod_interactivevideo', 'interactivevideo_settings')->set($this->course->id, $defaults);

        $submit = function (array $data) use ($iv): array {
            $data = \mod_interactivevideo\form\reset_form::mock_ajax_submit($data + [
                'contextid' => \context_module::instance($iv->cmid)->id,
                'courseid' => $this->course->id,
                'cmids' => $iv->cmid,
            ]);
            $form = new \mod_interactivevideo\form\reset_form(null, null, 'post', '', [], true, $data, true);
            return $form->process_dynamic_submission();
        };
        $rows = $submit([
            'action' => 'reset', 'resetappearance' => 1, 'resetbehavior' => 0, 'resetintro' => 0,
            'resetpasswordprotected' => 0, 'showdescription' => 0, 'showdescriptiononheader' => 0, 'displayasstartscreen' => 0,
        ]);
        $this->assertSame($address, $rows[0]->posterimage);
        $stored = $DB->get_record('interactivevideo', ['id' => $iv->id], '*', MUST_EXIST);
        $this->assertSame('fixturetheme', json_decode($stored->displayoptions, true)['theme']);
        $this->assertSame('', (string) $stored->posterimage);
        $this->assertSame($address, $this->customdata($iv)['sourceposter']);

        $rows = $submit(['action' => 'appearance', 'posterimagefile' => 0] + $options);
        $this->assertSame($address, $rows[0]->posterimage);
    }

    /**
     * The activity's card on the course page.
     *
     * @param \stdClass $iv The instance, with cmid.
     * @return string
     */
    private function card(\stdClass $iv): string {
        global $PAGE, $DB;
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        $PAGE->set_url('/course/view.php', ['id' => $this->course->id]);
        $options = json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $iv->id]), true);
        $options = ['showposterimage' => 1, 'displayinline' => 1, 'usecustomposterimage' => 0] + $options;
        $DB->set_field('interactivevideo', 'displayoptions', json_encode($options), ['id' => $iv->id]);
        rebuild_course_cache($this->course->id, true);
        return (string) get_fast_modinfo($this->course)->get_cm($iv->cmid)->get_formatted_content();
    }
}
