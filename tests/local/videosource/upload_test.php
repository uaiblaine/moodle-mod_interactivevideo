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

namespace mod_interactivevideo\local\videosource;

use mod_interactivevideo\hook\video_sources;
use mod_interactivevideo\local\bunnystream;
use mod_interactivevideo\tests\fixtures\activity_source_fixture;
use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;
use mod_interactivevideo\tests\fixtures\upload_source_fixture;
use mod_interactivevideo\tests\fixtures\videosource_fixture;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/videosource_fixture.php');
require_once(__DIR__ . '/../../fixtures/activity_source_fixture.php');
require_once(__DIR__ . '/../../fixtures/upload_source_fixture.php');
require_once(__DIR__ . '/../../fixtures/lapsed_staff_fixtures.php');

/**
 * The activity form's upload panel when a video source takes the uploads.
 *
 * The panels are read from the activity form itself, rendered for a new activity and an edited one, as the current
 * user; the setting from the admin tree. A fixture source records what it was asked.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload::class)]
final class upload_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /** @var string The marker of the fixture source's panel. */
    private const SOURCEPANEL = 'data-fixture="source-panel"';

    /** @var string The marker of this plugin's own upload panel. */
    private const OWNPANEL = 'data-region="interactivevideo-upload" data-courseid=';

    /** @var string The holder the client loads the module from. */
    private const HOLDER = 'data-region="interactivevideo-uploadsource" data-type="fixturetube" '
        . 'data-module="@moodle/lms/mod_interactivevideo/fixture/upload"';

    /** @var \stdClass The course. */
    private \stdClass $course;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $gen->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $this->course = $gen->create_course();
        $this->setUser($gen->create_and_enrol($this->course, 'editingteacher'));
        set_config('videosources', 'html5video,yt,fixturetube', 'mod_interactivevideo');
        set_config('uploaddestination', 'fixturetube', 'mod_interactivevideo');
    }

    /**
     * Register the given sources and no other.
     *
     * @param source ...$sources The sources.
     * @return void
     */
    private function register(source ...$sources): void {
        $this->redirectHook(video_sources::class, function (video_sources $hook) use ($sources): void {
            foreach ($sources as $source) {
                $hook->add_source($source);
            }
        });
    }

    /**
     * The activity form of a new activity, or of an existing one, rendered as the current user.
     *
     * @param \stdClass|null $iv The activity, with cmid, or null for a new one.
     * @return string The HTML.
     */
    private function form(?\stdClass $iv = null): string {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        if ($iv === null) {
            $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $this->course->id]);
            [, , $cw, $cm, $data] = prepare_new_moduleinfo_data($this->course, 'interactivevideo', 0);
            return (new \mod_interactivevideo_mod_form($data, $cw->section, $cm, $this->course))->render();
        }
        $PAGE->set_url('/course/modedit.php', ['update' => $iv->cmid]);
        $cm = get_coursemodule_from_id('interactivevideo', $iv->cmid, 0, false, MUST_EXIST);
        [, , , $data, $section] = get_moduleinfo_data($cm, $this->course);
        return (new \mod_interactivevideo_mod_form($data, $section->section, $cm, $this->course))->render();
    }

    /**
     * The destination's source draws the panel in a new activity's form and an edited one's, handed the course's
     * context; with this plugin's storage chosen, the form draws its own panel and the source is not asked.
     *
     * @return void
     */
    public function test_the_destinations_source_draws_the_panel(): void {
        $source = new upload_source_fixture();
        $this->register($source);

        $html = $this->form();
        $this->assertStringContainsString(self::SOURCEPANEL, $html);
        $this->assertStringContainsString(self::HOLDER, $html);
        $this->assertStringNotContainsString(self::OWNPANEL, $html);
        $iv = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $html = $this->form($iv);
        $this->assertStringContainsString(self::SOURCEPANEL, $html);
        $calls = $source->calls_to('upload_panel');
        $this->assertCount(2, $calls);
        foreach ($calls as [$context]) {
            $this->assertSame(\context_course::instance($this->course->id)->id, $context->id);
        }

        // The control: the site's own storage.
        set_config('uploaddestination', upload::OWN, 'mod_interactivevideo');
        $html = $this->form();
        $this->assertStringNotContainsString(self::SOURCEPANEL, $html);
        $this->assertStringContainsString(self::OWNPANEL, $html);
        $this->assertCount(2, $source->calls_to('upload_panel'));
    }

    /**
     * A source the administrator has not ticked in videosources offers no upload module, installed and named as the
     * destination; ticking it is the control.
     *
     * @return void
     */
    public function test_an_unticked_source_offers_no_upload_module(): void {
        $source = new upload_source_fixture();
        $this->register($source);
        set_config('videosources', 'html5video,yt', 'mod_interactivevideo');

        $this->assertSame([], upload::destinations());
        $this->assertNull(upload::destination(\context_course::instance($this->course->id)));
        $html = $this->form();
        $this->assertStringNotContainsString(self::SOURCEPANEL, $html);
        $this->assertStringNotContainsString('interactivevideo-uploadsource', $html);
        $this->assertStringContainsString(self::OWNPANEL, $html);
        $this->assertSame([], $source->calls_to('upload_panel'));
        // The old path of the same type stands down all the same: the source still takes the uploads when ticked.
        $this->assertTrue(upload::handed_over('fixturetube'));

        set_config('videosources', 'html5video,yt,fixturetube', 'mod_interactivevideo');
        $this->assertSame(['fixturetube' => 'Fixture tube'], upload::destinations());
        $this->assertStringContainsString(self::SOURCEPANEL, $this->form());
    }

    /**
     * A teacher whose enrolment lapsed, let into the course as a guest, keeps the capability and is drawn no source
     * panel for a new activity or an edited one; reactivating the enrolment is the control.
     *
     * @return void
     */
    public function test_a_lapsed_teacher_is_drawn_no_source_panel(): void {
        $source = new upload_source_fixture();
        $this->register($source);
        $iv = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $cmcontext = \context_module::instance($iv->cmid);
        $teacher = $this->lapsed_teacher($this->course, 'mod/interactivevideo:addinstance');
        $this->assertTrue(has_capability('mod/interactivevideo:edit', $cmcontext));

        $this->assertNull(upload::panel((int) $this->course->id, 0));
        $this->assertNull(upload::panel((int) $this->course->id, (int) $iv->cmid));
        $this->assertSame([], $source->calls_to('upload_panel'));

        $this->reactivate($teacher, $this->course);
        $this->assertStringContainsString(self::SOURCEPANEL, (string) upload::panel((int) $this->course->id, 0));
        $this->assertStringContainsString(self::SOURCEPANEL, (string) upload::panel((int) $this->course->id, (int) $iv->cmid));
        $this->assertCount(2, $source->calls_to('upload_panel'));
    }

    /**
     * A learner of the course is drawn no source panel; the editing teacher is the control.
     *
     * @return void
     */
    public function test_a_learner_is_drawn_no_source_panel(): void {
        global $USER;
        $source = new upload_source_fixture();
        $this->register($source);
        $iv = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $teacher = clone $USER;
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));

        $this->assertNull(upload::panel((int) $this->course->id, 0));
        $this->assertNull(upload::panel((int) $this->course->id, (int) $iv->cmid));
        $this->assertSame([], $source->calls_to('upload_panel'));

        $this->setUser($teacher);
        $this->assertNotNull(upload::panel((int) $this->course->id, (int) $iv->cmid));
    }

    /**
     * The course the panel is drawn for is the edited activity's, whatever course the caller names.
     *
     * @return void
     */
    public function test_an_edited_activity_names_its_own_course(): void {
        $source = new upload_source_fixture();
        $this->register($source);
        $iv = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $other = $this->getDataGenerator()->create_course();
        $this->assertNotNull(upload::panel((int) $other->id, (int) $iv->cmid));
        [[$context]] = $source->calls_to('upload_panel');
        $this->assertSame(\context_course::instance($this->course->id)->id, $context->id);
    }

    /**
     * A source that says it is unavailable, or that names a module of another plugin or none, draws no panel and is
     * no destination; the control is the same source with its own module, available.
     *
     * @return void
     */
    public function test_a_source_draws_only_with_a_module_of_its_own_while_available(): void {
        $cases = [
            'unavailable' => new upload_source_fixture(isavailable: false),
            'another plugin' => new upload_source_fixture(module: 'local_other/upload'),
            'no plugin' => new upload_source_fixture(module: '@moodle/lms/mod_interactivevideo/fixture/upload'),
            'no module' => new upload_source_fixture(module: null),
        ];
        foreach ($cases as $case => $source) {
            $this->register($source);
            $this->assertStringNotContainsString(self::SOURCEPANEL, $this->form(), $case);
            $this->assertStringContainsString(self::OWNPANEL, $this->form(), $case);
            if ($case !== 'unavailable') {
                $this->assertSame([], upload::destinations(), $case);
                $this->assertFalse(upload::handed_over('fixturetube'), $case);
            }
        }

        $this->register(new upload_source_fixture());
        $this->assertStringContainsString(self::SOURCEPANEL, $this->form());
        $this->assertTrue(upload::handed_over('fixturetube'));
    }

    /**
     * A source that fails while it draws its panel leaves the form with the activity's own panel.
     *
     * @return void
     */
    public function test_a_source_that_fails_in_its_panel_leaves_the_form(): void {
        $this->register(new upload_source_fixture(fails: ['upload_panel']));
        $html = $this->form();
        $this->assertDebuggingCalled();
        $this->assertStringNotContainsString(self::SOURCEPANEL, $html);
        $this->assertStringContainsString(self::OWNPANEL, $html);
    }

    /**
     * A source from before uploads (a plain source, or one that only takes the form) leaves the type's upload path
     * where it was; one that takes the uploads takes it over.
     *
     * @return void
     */
    public function test_only_a_source_that_takes_uploads_takes_the_old_path_over(): void {
        $this->register(new videosource_fixture(type: 'bunnystream'));
        $this->assertFalse(upload::handed_over(bunnystream::SOURCE));
        // A source that names a module but does not implement upload_source takes nothing over.
        $this->register(new videosource_fixture(type: 'bunnystream', uploadmodule: 'mod_interactivevideo/fixture/upload'));
        $this->assertFalse(upload::handed_over(bunnystream::SOURCE));
        $this->assertSame([], upload::destinations());
        $this->register(new activity_source_fixture(type: 'bunnystream'));
        $this->assertFalse(upload::handed_over(bunnystream::SOURCE));
        $this->register(new upload_source_fixture());
        $this->assertFalse(upload::handed_over(bunnystream::SOURCE), 'another type');
        $this->register(new upload_source_fixture(type: 'bunnystream', module: 'mod_interactivevideo/fixture/upload'));
        $this->assertTrue(upload::handed_over(bunnystream::SOURCE));
    }

    /**
     * The administrator is offered the source as a destination, by its name, while it is ticked; without one there
     * is no choice and no setting.
     *
     * @return void
     */
    public function test_the_setting_offers_the_ticked_sources(): void {
        $this->setAdminUser();
        $this->register(new upload_source_fixture());
        $settings = \admin_get_root(true, false)->locate('modsettinginteractivevideo')->settings;
        $this->assertObjectHasProperty('mod_interactivevideouploaddestination', $settings);
        $setting = $settings->mod_interactivevideouploaddestination;
        $setting->load_choices();
        $this->assertSame([upload::OWN, 'fixturetube'], array_keys($setting->choices));
        $this->assertSame('Fixture tube', $setting->choices['fixturetube']);

        set_config('videosources', 'html5video,yt', 'mod_interactivevideo');
        $settings = \admin_get_root(true, false)->locate('modsettinginteractivevideo')->settings;
        $this->assertObjectNotHasProperty('mod_interactivevideouploaddestination', $settings);
    }
}
