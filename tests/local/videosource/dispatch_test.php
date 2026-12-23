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
use mod_interactivevideo\privacy\provider as privacyprovider;
use mod_interactivevideo\tests\fixtures\activity_source_fixture;
use mod_interactivevideo\tests\fixtures\videosource_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/videosource_fixture.php');
require_once(__DIR__ . '/../../fixtures/activity_source_fixture.php');

/**
 * What the activity asks of a video source that takes part in its form, save, restore and poster.
 *
 * Every path is entered through the activity's own door: its add and update, its form, core's backup and restore and
 * the course page's module information. A fixture source records what it was asked.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(dispatch::class)]
#[CoversMethod(activity::class, 'require_poster')]
final class dispatch_test extends \advanced_testcase {
    /** @var string A URL the fixture source claims. */
    private const MANAGED = 'https://videos.example.test/managed/one';

    /** @var string A URL the fixture source refuses. */
    private const REFUSED = 'https://videos.example.test/refused/one';

    /** @var string A URL no source claims. */
    private const PLAIN = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass Its editing teacher. */
    private \stdClass $teacher;

    /** @var \stdClass Its learner. */
    private \stdClass $student;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $gen->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $this->course = $gen->create_course();
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $this->setUser($this->teacher);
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
     * Register a fixture source that takes part.
     *
     * @param string[] $fails The methods that throw.
     * @return activity_source_fixture
     */
    private function fixture(array $fails = []): activity_source_fixture {
        $source = new activity_source_fixture(fails: $fails);
        $this->register($source);
        return $source;
    }

    /**
     * Add an interactive video through the activity's own add.
     *
     * @param string $videourl The URL it stores.
     * @return \stdClass The instance, with cmid.
     */
    private function add(string $videourl): \stdClass {
        return $this->getDataGenerator()->create_module(
            'interactivevideo',
            ['course' => $this->course->id, 'source' => 'url', 'type' => 'fixturetube', 'videourl' => $videourl]
        );
    }

    /**
     * Change fields of an activity through its own update.
     *
     * @param \stdClass $iv The activity, with cmid.
     * @param array $fields The fields that change.
     * @return void
     */
    private function update(\stdClass $iv, array $fields): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $data = $DB->get_record('interactivevideo', ['id' => $iv->id], '*', MUST_EXIST);
        $data->instance = $iv->id;
        $data->coursemodule = $iv->cmid;
        $data->endscreentext = ['itemid' => 0, 'text' => '', 'format' => FORMAT_HTML];
        $data->posterimagefile = 0;
        foreach ($fields as $name => $value) {
            $data->$name = $value;
        }
        interactivevideo_update_instance($data);
    }

    /**
     * The error code a call is refused with, or null when it is not refused.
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
     * A source's refusal of a new activity leaves no row; the accepted add is the control, and the source was given the
     * course's context, no stored row and the user saving.
     *
     * @return void
     */
    public function test_add_asks_the_source_before_the_row_is_written(): void {
        global $DB;
        $source = $this->fixture();
        $this->assertSame('videosource_unchecked', $this->refusal(fn() => $this->add(self::REFUSED)));
        $this->assertSame(0, $DB->count_records('interactivevideo', ['course' => $this->course->id]));

        $this->add(self::MANAGED);
        $this->assertSame(1, $DB->count_records('interactivevideo', ['course' => $this->course->id]));
        $calls = $source->calls_to('before_save');
        [$data, $context, $current, $userid] = end($calls);
        $this->assertSame(self::MANAGED, $data->videourl);
        $this->assertSame(\context_course::instance($this->course->id), $context);
        $this->assertNull($current);
        $this->assertSame((int) $this->teacher->id, $userid);
    }

    /**
     * An update asks before the row is written, and shows the source the row as it is stored.
     *
     * @return void
     */
    public function test_a_new_activity_is_handed_over_without_a_stored_row(): void {
        $source = $this->fixture();
        $iv = $this->add(self::PLAIN);

        $data = (object) [
            'coursemodule' => 0,
            'course' => $this->course->id,
            'instance' => $iv->id,
            'source' => 'url',
            'videourl' => self::REFUSED,
        ];
        $this->assertSame('videosource_unchecked', $this->refusal(fn() => interactivevideo_add_instance($data)));
        $calls = $source->calls_to('before_save');
        [, , $current, ] = end($calls);
        $this->assertNull($current, 'only an update has a stored row');
    }

    /**
     * The source is asked about an update with the row as it is stored.
     *
     * @return void
     */
    public function test_update_asks_the_source_before_the_row_is_written(): void {
        global $DB;
        $source = $this->fixture();
        $iv = $this->add(self::PLAIN);

        $this->assertSame('videosource_unchecked', $this->refusal(fn() => $this->update($iv, ['videourl' => self::REFUSED])));
        $this->assertSame(self::PLAIN, $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));

        $this->update($iv, ['videourl' => self::MANAGED]);
        $this->assertSame(self::MANAGED, $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $calls = $source->calls_to('before_save');
        [, , $current, ] = end($calls);
        $this->assertSame(self::PLAIN, $current->videourl);
        $this->assertSame((int) $iv->id, (int) $current->id);
        $this->assertSame((int) $this->course->id, (int) $current->course);
    }

    /**
     * A source that registered the plain interface is asked nothing, and the save is the activity's alone.
     *
     * @return void
     */
    public function test_a_source_without_the_interface_takes_no_part(): void {
        global $DB;
        $this->register(new videosource_fixture());
        $this->assertSame([], dispatch::sources());
        $iv = $this->add(self::REFUSED);
        $this->assertSame(self::REFUSED, $DB->get_field('interactivevideo', 'videourl', ['id' => $iv->id]));
        $this->assertArrayNotHasKey('bunnyposter', get_fast_modinfo($this->course)->get_cm((int) $iv->cmid)->customdata);
    }

    /**
     * The activity form of an existing activity or of a new one, as the current user.
     *
     * @param \stdClass|null $iv The activity, with cmid, or null for a new one.
     * @return \mod_interactivevideo_mod_form
     */
    private function form(?\stdClass $iv): \mod_interactivevideo_mod_form {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        if ($iv === null) {
            $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $this->course->id]);
            [, , $cw, $cm, $data] = prepare_new_moduleinfo_data($this->course, 'interactivevideo', 0);
            return new \mod_interactivevideo_mod_form($data, $cw->section, $cm, $this->course);
        }
        $PAGE->set_url('/course/modedit.php', ['update' => $iv->cmid]);
        $cm = get_coursemodule_from_id('interactivevideo', $iv->cmid, 0, false, MUST_EXIST);
        [, , , $data, $section] = get_moduleinfo_data($cm, $this->course);
        return new \mod_interactivevideo_mod_form($data, $section->section, $cm, $this->course);
    }

    /**
     * The errors the form answers for a submission.
     *
     * @param \stdClass|null $iv The activity edited, or null for a new one.
     * @param array $fields The video's fields of the submission.
     * @return array
     */
    private function errors(?\stdClass $iv, array $fields): array {
        return $this->form($iv)->validation($fields + [
            'name' => 'Lesson',
            'modulename' => 'interactivevideo',
            'course' => $this->course->id,
            'coursemodule' => $iv->cmid ?? 0,
            'instance' => $iv->id ?? 0,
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
            'videourl' => '',
            'type' => 'fixturetube',
            'source' => 'url',
            'grade' => 100,
            'gradepass' => 0,
            'usecustomposterimage' => 0,
        ], []);
    }

    /**
     * The form's validation carries what the source says of the submitted video, for a new activity and an edited one.
     *
     * @return void
     */
    public function test_the_form_validates_with_the_source(): void {
        $source = $this->fixture();
        $refused = 'The fixture source refuses this video.';
        $this->assertSame($refused, $this->errors(null, ['videourl' => self::REFUSED])['videourl'] ?? null);
        $this->assertArrayNotHasKey('videourl', $this->errors(null, ['videourl' => self::MANAGED]));
        $calls = $source->calls_to('validate');
        $this->assertNull(end($calls)[2]);

        $this->setAdminUser();
        $iv = $this->add(self::PLAIN);
        $this->setUser($this->teacher);
        $this->assertSame($refused, $this->errors($iv, ['videourl' => self::REFUSED])['videourl'] ?? null);
        $calls = $source->calls_to('validate');
        $this->assertSame(self::PLAIN, end($calls)[2]->videourl);
    }

    /**
     * A source that cannot answer refuses the submission rather than letting it through unchecked.
     *
     * @return void
     */
    public function test_a_source_that_cannot_validate_refuses_the_submission(): void {
        $this->fixture(['validate']);
        $errors = $this->errors(null, ['videourl' => self::MANAGED]);
        $this->assertSame(get_string('videosource_unchecked', 'mod_interactivevideo'), $errors['videourl'] ?? null);
        $this->assertDebuggingCalled();
    }

    /**
     * A video a source's panel posted stands in for both the file and the link, and is stored as a link of its type.
     *
     * @return void
     */
    public function test_a_posted_video_is_stored_as_a_link_of_the_sources_type(): void {
        $this->fixture();
        $fields = ['source' => 'file', 'type' => ''];
        $this->assertArrayHasKey('upload', $this->errors(null, $fields), 'control: no file and no posted video');
        $errors = $this->errors(null, $fields + ['fixturevideo' => 'two']);
        $this->assertArrayNotHasKey('upload', $errors);
        $this->assertArrayNotHasKey('videourl', $errors);

        $data = (object) ['source' => 'file', 'type' => 'html5video', 'video' => 7, 'fixturevideo' => 'two'];
        $this->form(null)->data_postprocessing($data);
        $this->assertSame('url', $data->source);
        $this->assertSame('fixturetube', $data->type);
        $this->assertSame(0, $data->video);
        $this->assertSame('https://videos.example.test/managed/two', $data->videourl);

        $typed = (object) ['source' => 'url', 'type' => 'yt', 'video' => 0, 'videourl' => self::PLAIN, 'fixturevideo' => 'two'];
        $this->form(null)->data_postprocessing($typed);
        $this->assertSame(self::PLAIN, $typed->videourl, 'a link typed after the upload wins');
    }

    /**
     * The source adds to the form, and is told the course's context and the stored row.
     *
     * @return void
     */
    public function test_the_source_adds_to_the_form(): void {
        $source = $this->fixture();
        $this->setAdminUser();
        $iv = $this->add(self::MANAGED);
        $form = $this->form($iv);
        ob_start();
        $form->display();
        $this->assertStringContainsString('data-region="fixture-source-notice"', ob_get_clean());
        $calls = $source->calls_to('form_elements');
        [$context, $current] = end($calls);
        $this->assertSame(\context_course::instance($this->course->id), $context);
        $this->assertSame(self::MANAGED, $current->videourl);

        $this->form(null);
        $calls = $source->calls_to('form_elements');
        $this->assertNull(end($calls)[1], 'a new activity has no stored row');
    }

    /**
     * A source that fails while it adds to the form leaves the form usable.
     *
     * @return void
     */
    public function test_a_source_that_fails_in_the_form_leaves_the_form(): void {
        $this->fixture(['form_elements']);
        $this->form(null);
        $this->assertDebuggingCalled();
    }

    /**
     * The form recognises the type of a source that claims the stored video, and of no other activity.
     *
     * @return void
     */
    public function test_the_stored_videos_source_is_recognised(): void {
        $this->fixture();
        $this->setAdminUser();
        $claimed = $this->add(self::MANAGED);
        $other = $this->add(self::PLAIN);
        $this->assertSame(['yt', 'fixturetube'], dispatch::types(['yt'], (int) $claimed->id));
        $this->assertSame(['yt'], dispatch::types(['yt'], (int) $other->id));
        $this->assertSame(['yt'], dispatch::types(['yt'], 0));
        $this->assertSame(['fixturetube'], dispatch::types(['fixturetube'], (int) $claimed->id));
    }

    /**
     * Back an activity up and restore it into another course as a user.
     *
     * @param \stdClass $iv The activity, with cmid.
     * @param \stdClass $target The target course.
     * @param int $userid The restore's user.
     * @return string The restored activity's stored URL.
     */
    private function restore(\stdClass $iv, \stdClass $target, int $userid): string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $this->setAdminUser();
        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $iv->cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            get_admin()->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        $rc = new \restore_controller(
            $backupid,
            $target->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $userid,
            \backup::TARGET_CURRENT_ADDING
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $restored = $DB->get_records('interactivevideo', ['course' => $target->id], 'id DESC', 'id, videourl', 0, 1);
        return (string) reset($restored)->videourl;
    }

    /**
     * A restore tells the source of the row about to be inserted, with the target course's context and the restoring
     * user; what the source does to what it was shown does not change the row.
     *
     * @return void
     */
    public function test_a_restore_tells_the_source(): void {
        $source = $this->fixture();
        $this->setAdminUser();
        $iv = $this->add(self::MANAGED);
        $gen = $this->getDataGenerator();
        $target = $gen->create_course();
        $restorer = $gen->create_and_enrol($target, 'editingteacher');

        $this->assertSame(self::MANAGED, $this->restore($iv, $target, (int) $restorer->id));
        $calls = $source->calls_to('restored');
        $this->assertCount(1, $calls);
        [$instance, $context, $userid, $restoreid] = $calls[0];
        $this->assertSame(self::MANAGED, $instance->videourl);
        $this->assertSame(\context_course::instance($target->id), $context);
        $this->assertSame((int) $restorer->id, $userid);
        $this->assertNotSame('', $restoreid);
    }

    /**
     * A source that throws does not end a restore.
     *
     * @return void
     */
    public function test_a_source_that_throws_does_not_end_the_restore(): void {
        $this->fixture(['restored']);
        $this->setAdminUser();
        $iv = $this->add(self::MANAGED);
        $target = $this->getDataGenerator()->create_course();
        $this->assertSame(self::MANAGED, $this->restore($iv, $target, get_admin()->id));
        $this->assertDebuggingCalled();
    }

    /**
     * The course page's module information carries the source's addresses for a video it has images of, and none for
     * another video or for an activity that plays a file.
     *
     * @return void
     */
    public function test_modinfo_carries_the_sources_addresses(): void {
        global $DB;
        $this->fixture();
        $this->setAdminUser();
        $iv = $this->add(self::MANAGED);
        $cmid = (int) $iv->cmid;
        $customdata = function () use ($cmid): array {
            rebuild_course_cache((int) $this->course->id, true);
            return get_fast_modinfo($this->course)->get_cm($cmid)->customdata;
        };
        $address = fn(string $kind) => (new \moodle_url('/fixture/image.php', ['id' => $cmid, 'kind' => $kind]))->out(false);

        $this->assertSame($address('thumbnail'), $customdata()['bunnyposter']);
        $this->assertSame($address('preview'), $customdata()['bunnypreview']);
        $this->assertSame($address('clip'), $customdata()['bunnyclip']);
        $this->assertSame($address('thumbnail'), dispatch::poster_or_thumbnail('', $cmid, self::MANAGED));
        $this->assertSame(
            'https://example.com/own.jpg',
            dispatch::poster_or_thumbnail('https://example.com/own.jpg', $cmid, self::MANAGED),
            'a stored poster wins'
        );

        $DB->set_field('interactivevideo', 'videourl', self::PLAIN, ['id' => $iv->id]);
        $this->assertArrayNotHasKey('bunnyposter', $customdata(), 'a video the source has no image of');
        $DB->update_record('interactivevideo', (object) ['id' => $iv->id, 'videourl' => self::MANAGED, 'source' => 'file']);
        $this->assertArrayNotHasKey('bunnyposter', $customdata(), 'an activity that plays a file');
        $this->assertArrayNotHasKey('bunnypreview', $customdata());
        $this->assertArrayNotHasKey('bunnyclip', $customdata());
    }

    /**
     * The card carries the source's clip, beside its animated image, only where the activity asks for the preview and shows
     * the source's own poster; the script plays what the card carries, silent, and paints the image when it cannot.
     *
     * @return void
     */
    public function test_the_card_carries_the_sources_clip_where_the_preview_is_asked_for(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $this->fixture();
        $this->setAdminUser();
        $iv = $this->add(self::MANAGED);
        $card = function (array $options, string $url = self::MANAGED) use ($iv, $DB): string {
            $options += ['showposterimage' => 1, 'cardsize' => 'large', 'launchinpopup' => 0, 'showcompletion' => 0];
            $DB->update_record('interactivevideo', (object) ['id' => $iv->id, 'videourl' => $url,
                'displayoptions' => json_encode($options)]);
            rebuild_course_cache((int) $this->course->id, true);
            return interactivevideo_displayinline(get_fast_modinfo($this->course)->get_cm((int) $iv->cmid));
        };
        $clip = 'data-iv-previewclip="' . s((new \moodle_url('/fixture/image.php', ['id' => $iv->cmid, 'kind' => 'clip']))
            ->out(false)) . '"';

        foreach ([['cardonly' => 0], ['cardonly' => 1]] as $layout) {
            $html = $card($layout + ['animatedposter' => 1]);
            $this->assertStringContainsString($clip, $html);
            $this->assertStringContainsString('iv-bunnypreview', $html);
            $this->assertStringNotContainsString('<video', $html, 'nothing is fetched before the hover');
            $this->assertStringNotContainsString('previewclip', $card($layout), 'the option off');
            $this->assertStringNotContainsString('previewclip', $card($layout + ['animatedposter' => 1], self::PLAIN));
        }

        $styles = file_get_contents($CFG->dirroot . '/mod/interactivevideo/styles.css');
        $this->assertSame(2, substr_count($styles, '.poster.iv-bunnypreview:not([data-iv-previewclip])::after'));
        $script = file_get_contents($CFG->dirroot . '/mod/interactivevideo/amd/src/local/preview_clip.js');
        $this->assertStringContainsString('siteHref(poster.dataset.ivPreviewclip)', $script);
        $this->assertStringContainsString('clip.muted = true;', $script);
    }

    /**
     * A source that fails for an image leaves the course page without the address.
     *
     * @return void
     */
    public function test_a_source_that_fails_for_an_image_leaves_none(): void {
        $this->fixture(['image_url']);
        $this->assertNull(dispatch::image_url(1, self::MANAGED, 'thumbnail'));
        $this->assertDebuggingCalled();
    }

    /**
     * The appearance option for animated previews is offered while a source has them.
     *
     * @return void
     */
    public function test_previews_are_offered_while_a_source_has_them(): void {
        $this->register(new activity_source_fixture(previews: true));
        $this->assertTrue(dispatch::has_previews());
        $this->register(new activity_source_fixture(previews: false));
        $this->assertFalse(dispatch::has_previews());
        $this->register();
        $this->assertFalse(dispatch::has_previews());
    }

    /**
     * This plugin declares the public Bunny Stream player's external location whatever sources are registered: a source
     * declares its own in its privacy provider.
     *
     * @return void
     */
    public function test_the_public_players_external_location_is_declared_whatever_sources_are_registered(): void {
        $declared = function (): array {
            $collection = privacyprovider::get_metadata(new \core_privacy\local\metadata\collection('mod_interactivevideo'));
            return array_map(fn($item) => $item->get_name(), $collection->get_collection());
        };
        $this->register(new activity_source_fixture(type: 'bunnystream'));
        $this->assertContains('bunnystream', $declared());
        $this->register();
        $this->assertContains('bunnystream', $declared());
        $this->assertContains('oembed', $declared(), 'control: the other locations stay');
    }

    /**
     * A source's image address is decided for whoever is shown the activity's card.
     *
     * @return void
     */
    public function test_require_poster_admits_whoever_is_shown_the_card(): void {
        global $PAGE;
        $this->setAdminUser();
        $this->fixture();
        $iv = $this->add(self::MANAGED);
        $cmid = (int) $iv->cmid;
        $ask = function (int $cmid) use ($PAGE): \stdClass|string {
            global $PAGE;
            $PAGE = new \moodle_page();
            try {
                return activity::require_poster($cmid);
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };

        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertIsString($ask($cmid), 'a user of another course');

        $this->setUser($this->student);
        $answer = $ask($cmid);
        $this->assertSame(self::MANAGED, $answer->videourl);
        $this->assertSame((int) $this->course->id, $answer->courseid);
        $this->assertSame('fixturetube', $answer->type);

        set_coursemodule_visible($cmid, 0);
        rebuild_course_cache((int) $this->course->id, true);
        $this->setUser($this->student);
        $this->assertIsString($ask($cmid), 'a learner, the activity hidden');
        $this->setUser($this->teacher);
        $this->assertIsObject($ask($cmid), 'control: the teacher still sees the hidden card');
    }

    /**
     * The poster of an activity shown with a restriction is refused while its section is closed to the learner: the
     * course page then draws no card, though the activity alone says it is on the page.
     *
     * @return void
     */
    public function test_require_poster_refuses_an_activity_of_a_closed_section(): void {
        global $DB;
        set_config('enableavailability', 1);
        $this->setAdminUser();
        $cmid = (int) $this->add(self::MANAGED)->cmid;
        $sectionid = (int) $DB->get_field('course_modules', 'section', ['id' => $cmid], MUST_EXIST);
        $restrict = function (string $table, int $id, bool $shown): void {
            global $DB;
            $tree = \core_availability\tree::get_root_json(
                [\availability_date\condition::get_json('>=', time() + DAYSECS)],
                \core_availability\tree::OP_AND,
                $shown
            );
            $DB->set_field($table, 'availability', json_encode($tree), ['id' => $id]);
            rebuild_course_cache((int) $this->course->id, true);
        };
        $ask = function () use ($cmid): \stdClass|string {
            global $PAGE;
            $PAGE = new \moodle_page();
            try {
                return activity::require_poster($cmid);
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };

        $restrict('course_modules', $cmid, true);
        $this->setUser($this->student);
        $this->assertIsObject($ask(), 'control: the card is drawn with its restriction');

        foreach ([true, false] as $shown) {
            $restrict('course_sections', $sectionid, $shown);
            $this->setUser($this->student);
            $cminfo = get_fast_modinfo($this->course)->get_cm($cmid);
            $this->assertTrue($cminfo->is_visible_on_course_page(), 'precondition: the activity alone says it is shown');
            $this->assertFalse($cminfo->get_section_info()->uservisible, 'precondition: its section is closed');
            $this->assertIsString($ask(), 'a learner, the section closed');
        }
        $this->setUser($this->teacher);
        $this->assertIsObject($ask(), 'control: the teacher opens the section');
    }

    /**
     * Run a form of the plugin over a submission it is handed whole.
     *
     * @param string $class The form's class.
     * @param array $args What the form is opened with.
     * @param array $data The submitted values.
     * @return mixed The form's answer.
     */
    private function submit(string $class, array $args, array $data): mixed {
        $form = $this->getMockBuilder($class)
            ->setConstructorArgs([null, null, 'post', '', null, true, $args, true])
            ->onlyMethods(['get_data'])
            ->getMock();
        $form->method('get_data')->willReturn((object) $data);
        return $form->process_dynamic_submission();
    }

    /**
     * The stored and the shown poster of an activity after a form was saved.
     *
     * @param \stdClass $iv The activity, with cmid.
     * @param string $shown What the form answered.
     * @return void
     */
    private function assert_source_poster_kept(\stdClass $iv, string $shown): void {
        global $DB;
        $address = (new \moodle_url('/fixture/image.php', ['id' => $iv->cmid, 'kind' => 'thumbnail']))->out(false);
        $this->assertSame($address, $shown);
        $this->assertSame('', (string) $DB->get_field('interactivevideo', 'posterimage', ['id' => $iv->id]));
    }

    /**
     * Resetting or changing the appearance answers the poster of the video's source and stores nothing in its place; a
     * video no source has an image of is answered with the generated image, as before, and a stored poster stays.
     *
     * @return void
     */
    public function test_the_bulk_forms_keep_the_poster_of_a_source(): void {
        global $DB, $OUTPUT;
        $this->fixture();
        $this->setAdminUser();
        $managed = $this->add(self::MANAGED);
        $plain = $this->add(self::PLAIN);
        $own = $this->add(self::MANAGED);
        $DB->set_field('interactivevideo', 'posterimage', 'https://example.com/own.jpg', ['id' => $own->id]);
        rebuild_course_cache((int) $this->course->id, true);
        // The defaults a reset applies: enough to see that it was written.
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');
        \cache::make('mod_interactivevideo', 'interactivevideo_settings')->set(
            (int) $this->course->id,
            (object) ['displayoptions' => json_encode(['theme' => 'fixturetheme', 'usecustomposterimage' => 0])]
        );

        $submissions = [
            'reset' => ['resetappearance' => 1, 'resetbehavior' => 0, 'resetintro' => 0, 'resetpasswordprotected' => 0,
                'showdescription' => 0, 'showdescriptiononheader' => 0, 'displayasstartscreen' => 0],
            'appearance' => ['theme' => 'othertheme', 'usecustomposterimage' => 0],
        ];
        $cmids = implode(',', [$managed->cmid, $plain->cmid, $own->cmid]);
        foreach ($submissions as $action => $values) {
            $args = [
                'contextid' => \context_course::instance($this->course->id)->id,
                'courseid' => $this->course->id,
                'cmids' => $cmids,
                'action' => $action,
            ];
            $rows = $this->submit(\mod_interactivevideo\form\reset_form::class, $args, $args + $values);
            $shown = array_column($rows, 'posterimage', 'id');
            $this->assertCount(3, $shown);
            $options = json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $managed->id]), true);
            $this->assertSame($values['theme'] ?? 'fixturetheme', $options['theme'], 'control: the form was saved');

            $this->assert_source_poster_kept($managed, $shown[$managed->cmid]);
            $this->assertSame($OUTPUT->get_generated_image_for_id($plain->cmid), $shown[$plain->cmid]);
            $this->assertSame('https://example.com/own.jpg', $shown[$own->cmid]);
            $this->assertSame(
                'https://example.com/own.jpg',
                $DB->get_field('interactivevideo', 'posterimage', ['id' => $own->id])
            );
        }
    }

    /**
     * The quick settings answer the poster of the video's source, the generated image for a video without one, and the
     * posted poster when there is one.
     *
     * @return void
     */
    public function test_the_quick_settings_answer_the_poster_of_a_source(): void {
        global $OUTPUT;
        $this->fixture();
        $this->setAdminUser();
        $managed = $this->add(self::MANAGED);
        $plain = $this->add(self::PLAIN);
        $save = function (\stdClass $iv, string $poster): string {
            $args = [
                'contextid' => \context_module::instance($iv->cmid)->id,
                'cmid' => $iv->cmid,
                'courseid' => $this->course->id,
                'interaction' => $iv->id,
            ];
            return $this->submit(\mod_interactivevideo\form\quicksettings_form::class, $args, $args + [
                'name' => 'Saved',
                'posterimagefile' => 0,
                'posterimage' => $poster,
                'displayinline' => 0,
                'displayasstartscreen' => 0,
                'showdescription' => 0,
                'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
                'endscreentext' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
                'origin' => 'view',
            ])->posterimage;
        };

        $this->assert_source_poster_kept($managed, $save($managed, ''));
        $this->assertSame($OUTPUT->get_generated_image_for_id($plain->cmid), $save($plain, ''));
        $this->assertSame('https://example.com/own.jpg', $save($managed, 'https://example.com/own.jpg'));
    }

    /**
     * A course module of another type and an id of nothing are refused, and so is a learner without :view.
     *
     * @return void
     */
    public function test_require_poster_refuses_other_modules_and_a_learner_without_view(): void {
        global $DB, $PAGE;
        $this->setAdminUser();
        $iv = $this->add(self::PLAIN);
        $cmid = (int) $iv->cmid;
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $ask = function (int $cmid): \stdClass|string {
            global $PAGE;
            $PAGE = new \moodle_page();
            try {
                return activity::require_poster($cmid);
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };

        $this->setUser($this->student);
        $this->assertIsString($ask((int) $page->cmid));
        $this->assertIsString($ask(0));
        $this->assertIsObject($ask($cmid), 'control');

        $context = \context_module::instance($cmid);
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/interactivevideo:view', CAP_PREVENT, $role, $context->id, true);
        $this->setUser($this->student);
        $this->assertIsString($ask($cmid), 'a learner without :view');
    }

    /**
     * The answer says whether the card asks for the animated preview, and names no URL for an activity that plays a file.
     *
     * @return void
     */
    public function test_require_poster_answers_the_stored_video_and_the_option(): void {
        global $DB;
        $this->setAdminUser();
        $iv = $this->add(self::MANAGED);
        $cmid = (int) $iv->cmid;
        $store = fn(array $options, string $source = 'url') => $DB->update_record('interactivevideo', (object) [
            'id' => $iv->id, 'source' => $source, 'displayoptions' => json_encode($options),
        ]);
        // Each call is a request of its own: the door logs into the course, which a page with a theme refuses.
        $ask = function () use ($cmid): \stdClass {
            global $PAGE;
            $PAGE = new \moodle_page();
            return activity::require_poster($cmid);
        };

        $store([]);
        $this->assertFalse($ask()->animated);
        $store(['animatedposter' => 1]);
        $this->assertTrue($ask()->animated);
        $store(['animatedposter' => 1, 'usecustomposterimage' => 1]);
        $this->assertFalse($ask()->animated);
        $store(['animatedposter' => 1], 'file');
        $this->assertSame('', $ask()->videourl);
    }
}
