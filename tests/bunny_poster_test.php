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

use mod_interactivevideo\local\bunnystream;
use mod_interactivevideo\local\sink_text;
use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/fixtures/lapsed_staff_fixtures.php');
if (file_exists($CFG->dirroot . '/local/bunnystream/tests/fixtures/fake_bunny.php')) {
    require_once($CFG->dirroot . '/local/bunnystream/tests/fixtures/fake_bunny.php');
}

/**
 * The poster of a video of the site's Bunny Stream library: the stable address and what bunnyposter.php answers.
 *
 * bunnyposter.php decides nothing; bunnystream::poster_target() does, so the refusals are entered there, each beside
 * the same request accepted. The access refusal is the course page's poster rule (interactivevideo_require_poster_access())
 * and comes before anything about the video is read; every later "no" is the generated image (null), never an error.
 *
 * The companion is a private plugin: the cases that need it skip where it is not installed, and those that need its
 * image API (get_image_url(), get_image_lifetime(), local_bunnystream's stage H) skip on an older one. The access cases
 * and the "without the companion" case run everywhere.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(bunnystream::class)]
#[CoversFunction('interactivevideo_get_coursemodule_info')]
#[CoversFunction('interactivevideo_displayinline')]
#[CoversFunction('interactivevideo_appearanceandbehavior_form')]
final class bunny_poster_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /** @var string The library the tests configure. */
    private const LIBRARY = '12345';

    /** @var \local_bunnystream\fake_bunny|null The fake library. */
    private ?\local_bunnystream\fake_bunny $fake = null;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
    }

    #[\Override]
    protected function tearDown(): void {
        if ($this->fake) {
            \local_bunnystream\local\api\client::set_transport_for_testing(null);
            $this->fake = null;
        }
        parent::tearDown();
    }

    /**
     * Switch the companion on against a fresh fake library, or skip without it.
     *
     * @return \local_bunnystream\fake_bunny
     */
    private function configure_bunny(): \local_bunnystream\fake_bunny {
        if (!class_exists('\local_bunnystream\api') || !class_exists('\local_bunnystream\fake_bunny')) {
            $this->markTestSkipped('local_bunnystream is not installed.');
        }
        set_config('enabled', 1, 'local_bunnystream');
        set_config('libraryid', self::LIBRARY, 'local_bunnystream');
        set_config('apikey', \core\encryption::encrypt('library-api-key-secret'), 'local_bunnystream');
        set_config('tokenkey', \core\encryption::encrypt('token-auth-key-secret'), 'local_bunnystream');
        set_config('cdnhostname', 'vz-test.b-cdn.net', 'local_bunnystream');
        set_config('playbackauth', 'embedtoken', 'local_bunnystream');
        set_config('videosources', 'html5video,videolink,vimeo,yt,bunnystream', 'mod_interactivevideo');
        // These cases are this plugin's own path, which a companion without a video source leaves to it.
        $this->redirectHook(\mod_interactivevideo\hook\video_sources::class, function (): void {
        });
        $this->fake = new \local_bunnystream\fake_bunny(self::LIBRARY);
        \local_bunnystream\local\api\client::set_transport_for_testing($this->fake);
        \cache::make('local_bunnystream', 'videostate')->purge();
        if (!bunnystream::library_available()) {
            $this->markTestSkipped('This local_bunnystream records no grants.');
        }
        return $this->fake;
    }

    /**
     * Skip on a companion without the image API of stage H.
     *
     * @return void
     */
    private function require_images(): void {
        if (
            !method_exists('\local_bunnystream\api', 'get_image_url')
            || !method_exists('\local_bunnystream\api', 'get_image_lifetime')
        ) {
            $this->markTestSkipped('This local_bunnystream has no image API (get_image_url, get_image_lifetime).');
        }
    }

    /**
     * The player URL of a video of a library.
     *
     * @param string $guid Video guid.
     * @param string $library Library id.
     * @return string
     */
    private static function embed(string $guid, string $library = self::LIBRARY): string {
        return "https://player.mediadelivery.net/embed/{$library}/{$guid}";
    }

    /**
     * An activity of a course, its video stored as a restore writes it (past the save rule this test is not about).
     *
     * @param \stdClass $course The course.
     * @param string $videourl The stored video URL.
     * @param array $options Module options (display options among them).
     * @return \stdClass The instance, with cmid.
     */
    private function activity(\stdClass $course, string $videourl, array $options = []): \stdClass {
        global $DB;
        $iv = $this->getDataGenerator()->create_module('interactivevideo', $options + ['course' => $course->id]);
        $DB->update_record('interactivevideo', (object) ['id' => $iv->id, 'videourl' => $videourl, 'type' => 'bunnystream']);
        rebuild_course_cache((int) $course->id, true);
        return $iv;
    }

    /**
     * Record that a course holds a video's grant, as the companion writes it.
     *
     * @param string $guid Video guid.
     * @param \stdClass $course The course.
     * @return void
     */
    private function grant_row(string $guid, \stdClass $course): void {
        global $DB;
        $DB->insert_record('local_bunnystream_grant', (object) [
            'videoguid' => $guid,
            'contextid' => \context_course::instance($course->id)->id,
            'userid' => get_admin()->id,
            // The companion reads a grant of no recorded library as a video of none, which no course door plays.
            'libraryid' => self::LIBRARY,
            'how' => 'picked',
            'timecreated' => time(),
        ]);
    }

    /**
     * Ask what bunnyposter.php would answer, in a request of its own.
     *
     * @param int $cmid The course module the request names.
     * @param string $kind The kind the request names.
     * @return array|string|null The answer, null for the generated image, or the error code of the refusal.
     */
    private function target(int $cmid, string $kind = 'thumbnail'): array|string|null {
        global $PAGE;
        // Each request has its own page: a page whose theme an earlier call set up refuses the next require_login().
        $PAGE = new \moodle_page();
        try {
            return bunnystream::poster_target($cmid, $kind);
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * An answer reduced to what does not depend on the second it was signed in: the address without its token.
     *
     * @param array|string|null $answer What target() returned.
     * @return array|string|null
     */
    private static function shape(array|string|null $answer): array|string|null {
        if (!is_array($answer)) {
            return $answer;
        }
        return ['url' => strtok($answer['url'], '?'), 'maxage' => $answer['maxage']];
    }

    /**
     * What a granted video's request answers: the companion's own per-file address, cached for half its life.
     *
     * @param string $guid Video guid.
     * @param string $kind thumbnail or preview.
     * @return array
     */
    private function expected(string $guid, string $kind): array {
        $url = \local_bunnystream\api::get_image_url($guid, $kind);
        $this->assertNotNull($url, "precondition: the library has the video's {$kind}");
        $lifetime = \local_bunnystream\api::get_image_lifetime();
        return self::shape(['url' => $url, 'maxage' => min(60, intdiv(max(0, $lifetime), 2))]);
    }

    /**
     * The card the course page draws for an activity, as its viewer.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $iv The activity.
     * @return string
     */
    private function card(\stdClass $course, \stdClass $iv): string {
        global $PAGE;
        // A fresh page per card, as displayinline_analytics_test explains.
        $PAGE = new \moodle_page();
        $PAGE->set_url('/course/view.php', ['id' => $course->id]);
        return interactivevideo_displayinline(get_fast_modinfo($course)->get_cm((int) $iv->cmid));
    }

    /**
     * A kind other than the two is refused; the same request with each of the two is accepted.
     *
     * Runs without the companion: the accepted requests answer the generated image.
     *
     * @return void
     */
    public function test_a_kind_outside_the_two_is_refused(): void {
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $iv = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        $this->setUser($student);

        $this->assertSame('invalidparameter', $this->target((int) $iv->cmid, 'storyboard'));
        $this->assertSame('invalidparameter', $this->target((int) $iv->cmid, 'Thumbnail'));
        $this->assertSame('invalidparameter', $this->target((int) $iv->cmid, ''));
        $this->assertNull($this->target((int) $iv->cmid, 'thumbnail'), 'control: the thumbnail');
        $this->assertNull($this->target((int) $iv->cmid, 'preview'), 'control: the preview');
    }

    /**
     * A course module of another type is refused; an interactive video of the same course is the control.
     *
     * @return void
     */
    public function test_a_module_of_another_type_is_refused(): void {
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $iv = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        $this->setUser($student);

        $this->assertSame('invalidcoursemoduleid', $this->target((int) $page->cmid));
        $this->assertNull($this->target((int) $iv->cmid), 'control: an interactive video');
    }

    /**
     * A user of another course and a learner kept out of a hidden activity are refused; a learner of the course and
     * a teacher of the hidden activity are the controls. The refusal comes before the companion is asked anything.
     *
     * Runs without the companion; with it, the activity plays a granted video of the library, so that the only
     * thing left to refuse is the access.
     *
     * @return void
     */
    public function test_whoever_is_not_shown_the_card_is_refused(): void {
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $outsider = $gen->create_user();
        $fake = class_exists('\local_bunnystream\fake_bunny') ? $this->configure_bunny() : null;
        if ($fake) {
            $guid = $fake->add_video(4);
            $iv = $this->activity($course, self::embed($guid));
            $this->grant_row($guid, $course);
        } else {
            $iv = $gen->create_module('interactivevideo', ['course' => $course->id]);
        }
        $cmid = (int) $iv->cmid;

        $this->setUser($outsider);
        $before = $fake ? count($fake->requests) : 0;
        $this->assertIsString($this->target($cmid), 'a user of another course');
        $this->assertSame($before, $fake ? count($fake->requests) : 0, 'nothing asked of Bunny before the refusal');
        $this->setUser($student);
        $this->assertIsNotString($this->target($cmid), 'control: a learner of the course');

        set_coursemodule_visible($cmid, 0);
        rebuild_course_cache((int) $course->id, true);
        $this->setUser($student);
        $this->assertFalse(get_fast_modinfo($course)->get_cm($cmid)->is_visible_on_course_page(), 'precondition: no card');
        $this->assertIsString($this->target($cmid), 'a learner, the activity hidden');
        $this->setUser($teacher);
        $this->assertIsNotString($this->target($cmid), 'control: the teacher still sees the hidden card');
    }

    /**
     * A teacher whose enrolment lapsed, in a course whose guest access needs no password, is shown the card as every
     * guest is, so the poster answers them as it answers the guest; without guest access they are refused, and the
     * reactivated enrolment is the control.
     *
     * The poster follows the course page (the card), not the staff rule: a guest of such a course sees the card.
     *
     * @return void
     */
    public function test_a_lapsed_teacher_is_shown_what_a_guest_is_shown(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $iv = $gen->create_module('interactivevideo', ['course' => $course->id]);
        $cmid = (int) $iv->cmid;
        $context = \context_module::instance($cmid);

        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:view', $context);
        $this->assertIsNotString($this->target($cmid), 'the lapsed teacher, as a guest');
        $this->setGuestUser();
        $this->assertIsNotString($this->target($cmid), 'the guest account, the same answer');

        $guest = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        enrol_get_plugin('guest')->update_status($guest, ENROL_INSTANCE_DISABLED);
        $this->setUser(null);
        $this->setUser($teacher);
        $this->assertTrue(has_capability('mod/interactivevideo:view', $context), 'precondition: the role still holds :view');
        $this->assertIsString($this->target($cmid), 'the lapsed teacher, no guest access');

        $this->reactivate($teacher, $course);
        $this->assertIsNotString($this->target($cmid), 'control: the enrolment active again');
    }

    /**
     * A granted video of the library answers the companion's per-file address to a learner of the course; the same
     * video in a course that was not given it answers the generated image, and the grant is the control.
     *
     * @return void
     */
    public function test_only_a_granted_video_answers_its_image(): void {
        $fake = $this->configure_bunny();
        $this->require_images();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $iv = $this->activity($course, self::embed($guid), ['animatedposter' => 1]);
        $this->setUser($student);

        $this->assertNull($this->target((int) $iv->cmid), 'not granted: the generated image');

        $this->grant_row($guid, $course);
        $this->assertSame($this->expected($guid, 'thumbnail'), self::shape($this->target((int) $iv->cmid)));
        $this->assertSame(
            $this->expected($guid, 'preview'),
            self::shape($this->target((int) $iv->cmid, 'preview'))
        );
        $answer = $this->target((int) $iv->cmid);
        $this->assertLessThanOrEqual(60, $answer['maxage']);
        $this->assertStringContainsString($guid, $answer['url'], 'the image of the stored video');
    }

    /**
     * An address the companion signs that is not a web address answers the generated image, never a redirect; the same
     * video on a CDN hostname that is one is the control. The companion's hostname setting accepts a name whose last
     * label is a number, which PARAM_URL does not keep.
     *
     * @return void
     */
    public function test_an_address_that_is_no_web_address_answers_the_generated_image(): void {
        $fake = $this->configure_bunny();
        $this->require_images();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $iv = $this->activity($course, self::embed($guid));
        $this->grant_row($guid, $course);
        $this->setUser($student);

        $this->assertSame($this->expected($guid, 'thumbnail'), self::shape($this->target((int) $iv->cmid)), 'control');

        set_config('cdnhostname', 'vz.123', 'local_bunnystream');
        $this->assertStringStartsWith(
            'https://vz.123/',
            (string) \local_bunnystream\api::get_image_url($guid, 'thumbnail'),
            'precondition: the companion still signs an address'
        );
        $this->assertNull($this->target((int) $iv->cmid));
    }

    /**
     * The video comes from the activity's stored URL: one of another library answers the generated image, though the
     * course holds a grant for the very same guid; the library's own URL is the control.
     *
     * @return void
     */
    public function test_a_stored_url_of_another_library_answers_the_generated_image(): void {
        global $DB;
        $fake = $this->configure_bunny();
        $this->require_images();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $iv = $this->activity($course, self::embed($guid, '99999'));
        $this->grant_row($guid, $course);
        $this->setUser($student);

        $this->assertNull(bunnystream::own_guid(self::embed($guid, '99999')), 'precondition: not the site\'s library');
        $this->assertNull($this->target((int) $iv->cmid));

        $DB->set_field('interactivevideo', 'videourl', self::embed($guid), ['id' => $iv->id]);
        $this->assertSame($this->expected($guid, 'thumbnail'), self::shape($this->target((int) $iv->cmid)), 'control');
    }

    /**
     * The companion switched off answers the generated image; switched on again is the control.
     *
     * @return void
     */
    public function test_the_companion_off_answers_the_generated_image(): void {
        $fake = $this->configure_bunny();
        $this->require_images();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $iv = $this->activity($course, self::embed($guid));
        $this->grant_row($guid, $course);
        $this->setUser($student);

        set_config('enabled', 0, 'local_bunnystream');
        $this->assertFalse(bunnystream::available(), 'precondition: off');
        $this->assertNull($this->target((int) $iv->cmid));

        set_config('enabled', 1, 'local_bunnystream');
        $this->assertSame($this->expected($guid, 'thumbnail'), self::shape($this->target((int) $iv->cmid)), 'control');
    }

    /**
     * The preview answers only for an activity whose card asks for it: the option off, or a custom poster in use,
     * answers the generated image; the option on with no custom poster is the control, in the same test.
     *
     * @return void
     */
    public function test_the_preview_answers_only_when_the_card_asks_for_it(): void {
        global $DB;
        $fake = $this->configure_bunny();
        $this->require_images();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $iv = $this->activity($course, self::embed($guid), ['animatedposter' => 0]);
        $this->grant_row($guid, $course);
        $this->setUser($student);
        $cmid = (int) $iv->cmid;
        $stored = json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $iv->id]), true);
        $set = fn(array $options) => $DB->set_field(
            'interactivevideo',
            'displayoptions',
            json_encode($options + $stored),
            ['id' => $iv->id]
        );

        $this->assertNull($this->target($cmid, 'preview'), 'the option off');
        $this->assertSame($this->expected($guid, 'thumbnail'), self::shape($this->target($cmid)), 'the thumbnail is not asked');

        $set(['animatedposter' => 1, 'usecustomposterimage' => 1]);
        $this->assertNull($this->target($cmid, 'preview'), 'a custom poster in use');

        $DB->set_field('interactivevideo', 'displayoptions', 'not json', ['id' => $iv->id]);
        $this->assertNull($this->target($cmid, 'preview'), 'a value that does not decode is off');
        $DB->set_field('interactivevideo', 'displayoptions', '"animatedposter"', ['id' => $iv->id]);
        $this->assertNull($this->target($cmid, 'preview'), 'a value that is not an array is off');

        $set(['animatedposter' => 1, 'usecustomposterimage' => 0]);
        $this->assertSame($this->expected($guid, 'preview'), self::shape($this->target($cmid, 'preview')), 'control');
    }

    /**
     * The value the quick-settings form's hidden poster field holds when it opens for an activity: what the browser
     * posts back on save.
     *
     * @param \stdClass $iv The activity.
     * @return string
     */
    private function quicksettings_posterimage(\stdClass $iv): string {
        $form = new class (null, null, 'post', '', null, true, [
            'cmid' => $iv->cmid,
            'courseid' => $iv->course,
            'interaction' => $iv->id,
        ], true) extends \mod_interactivevideo\form\quicksettings_form {
            /**
             * The hidden poster field's value once the form is filled for the activity.
             *
             * @return string
             */
            public function hidden_posterimage(): string {
                $this->set_data_for_dynamic_submission();
                return (string) $this->_form->exportValue('posterimage');
            }
        };
        return $form->hidden_posterimage();
    }

    /**
     * A quick-settings save, and a reset-form save, of a library video leave the posterimage column empty: the forms
     * read the stored poster from customdata, never the address of the thumbnail, which would be wrong after a restore
     * or a duplication. A video with a stored poster keeps it, beside it as the control.
     *
     * @return void
     */
    public function test_a_form_save_does_not_store_the_library_address(): void {
        global $DB;
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $iv = $this->activity($course, self::embed($guid));
        $iv->cmid = (int) $iv->cmid;
        $this->setUser($teacher);
        $column = fn() => (string) $DB->get_field('interactivevideo', 'posterimage', ['id' => $iv->id]);
        $this->assertStringContainsString(
            'bunnyposter.php',
            get_fast_modinfo($course)->get_cm($iv->cmid)->customdata['bunnyposter'],
            'precondition: the library address is in modinfo'
        );

        $quicksave = function () use ($iv, $course): void {
            $form = new class (null, null, 'post', '', null, true, [
                'cmid' => $iv->cmid,
                'courseid' => $course->id,
                'interaction' => $iv->id,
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
                'interaction' => $iv->id,
                'name' => 'Quick save',
                'posterimagefile' => 0,
                'posterimage' => $this->quicksettings_posterimage($iv),
                'displayinline' => 0,
                'displayasstartscreen' => 0,
                'showdescription' => 0,
                'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
                'endscreentext' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
                'origin' => 'view',
            ];
            $form->process_dynamic_submission();
        };
        $resetsave = function () use ($iv, $course): void {
            $form = new class (null, null, 'post', '', null, true, [
                'courseid' => $course->id,
                'cmids' => (string) $iv->cmid,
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
                'cmids' => (string) $iv->cmid,
                'resetintro' => 1,
                'resetappearance' => 0,
                'resetbehavior' => 0,
                'resetpasswordprotected' => 0,
                'showdescription' => 0,
                'showdescriptiononheader' => 0,
                'displayasstartscreen' => 0,
            ];
            $form->process_dynamic_submission();
        };

        $quicksave();
        $this->assertSame('', $column(), 'a quick-settings save');
        $resetsave();
        $this->assertSame('', $column(), 'a reset-form save');

        $DB->set_field('interactivevideo', 'posterimage', 'https://example.com/own.jpg', ['id' => $iv->id]);
        rebuild_course_cache((int) $course->id, true);
        $quicksave();
        $this->assertSame('https://example.com/own.jpg', $column(), 'control: a stored poster survives a quick save');
        $resetsave();
        $this->assertSame('https://example.com/own.jpg', $column(), 'control: a stored poster survives a reset');
    }

    /**
     * bunnyposter.php reads the course module and the kind, and nothing else of the request: the guid can only come
     * from the activity's stored URL. It decides nothing itself and sends no image it read from anywhere but core.
     *
     * @return void
     */
    public function test_the_entry_script_reads_only_id_and_kind(): void {
        global $CFG;
        $code = file_get_contents($CFG->dirroot . '/mod/interactivevideo/bunnyposter.php');
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            fn(\PhpToken $token) => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG])
        ));
        $params = [];
        foreach ($tokens as $i => $token) {
            $this->assertNotContains(
                $token->text,
                ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_FILES', '$_SERVER', '$DB'],
                'bunnyposter.php reads the request or the database itself'
            );
            if (!$token->is(T_STRING) || !preg_match('/^(?:optional|required)_param(?:_array)?$/', $token->text)) {
                continue;
            }
            $this->assertSame('(', $tokens[$i + 1]->text);
            $this->assertTrue($tokens[$i + 2]->is(T_CONSTANT_ENCAPSED_STRING), 'a parameter named by a literal');
            $params[] = substr($tokens[$i + 2]->text, 1, -1);
        }
        $this->assertSame(['id', 'kind'], $params);
        $this->assertSame(1, substr_count($code, 'bunnystream::poster_target($id, $kind)'), 'the decision is the seam\'s');
        $this->assertStringContainsString("'image/svg+xml'", $code);
        $this->assertStringContainsString("header('X-Content-Type-Options: nosniff')", $code);
        // The code without its comments and whitespace, which name what it must not call.
        $calls = implode('', array_map(fn(\PhpToken $token) => $token->text, $tokens));
        $this->assertStringNotContainsString('readfile(', $calls);
        $this->assertStringNotContainsString('redirect(', $calls, 'core\'s redirect() cleans the address and prints a page');
        $this->assertStringContainsString('send_file(', $calls, 'control: the scan reads the calls');
    }

    /**
     * The page scripts that print the poster ask the same default as the course page's modinfo.
     *
     * @return void
     */
    public function test_the_pages_print_the_library_poster_default(): void {
        global $CFG;
        foreach (['view.php', 'interactions.php'] as $script) {
            $code = file_get_contents($CFG->dirroot . '/mod/interactivevideo/' . $script);
            $this->assertSame(
                1,
                substr_count($code, 'bunnystream::poster_or_library_thumbnail('),
                "{$script} prints the poster without the library's default"
            );
        }
    }

    /**
     * The course page's modinfo carries the stable address as the poster of a library video with no stored poster,
     * and the preview address beside it; a stored poster wins; a video of another source carries neither.
     *
     * @return void
     */
    public function test_modinfo_carries_the_stable_addresses(): void {
        global $DB;
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $course = $this->getDataGenerator()->create_course();
        $iv = $this->activity($course, self::embed($guid));
        $cmid = (int) $iv->cmid;
        $thumbnail = (new \moodle_url('/mod/interactivevideo/bunnyposter.php', ['id' => $cmid, 'kind' => 'thumbnail']))
            ->out(false);
        $preview = (new \moodle_url('/mod/interactivevideo/bunnyposter.php', ['id' => $cmid, 'kind' => 'preview']))->out(false);
        $customdata = fn() => get_fast_modinfo($course)->get_cm($cmid)->customdata;

        $this->assertSame('', (string) $DB->get_field('interactivevideo', 'posterimage', ['id' => $iv->id]));
        $this->assertSame('', $customdata()['posterimage'], 'the stored poster only: forms save this key back');
        $this->assertSame($thumbnail, $customdata()['bunnyposter']);
        $this->assertSame(
            'https://example.com/own.jpg',
            bunnystream::poster_or_library_thumbnail('https://example.com/own.jpg', $cmid, self::embed($guid)),
            'a stored poster wins over the library address'
        );
        $this->assertSame($preview, $customdata()['bunnypreview']);
        $this->assertSame($thumbnail, bunnystream::poster_address($cmid, self::embed($guid), 'thumbnail'));
        $this->assertSame(
            $thumbnail,
            bunnystream::poster_or_library_thumbnail('', $cmid, self::embed($guid)),
            'the page scripts print the address while there is no stored poster'
        );

        $DB->set_field('interactivevideo', 'posterimage', 'https://example.com/own.jpg', ['id' => $iv->id]);
        rebuild_course_cache((int) $course->id, true);
        $this->assertSame('https://example.com/own.jpg', $customdata()['posterimage'], 'a stored poster wins');
        $this->assertSame($thumbnail, $customdata()['bunnyposter']);
        $this->assertSame($preview, $customdata()['bunnypreview']);

        $DB->set_field('interactivevideo', 'posterimage', '', ['id' => $iv->id]);
        $DB->set_field('interactivevideo', 'videourl', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', ['id' => $iv->id]);
        rebuild_course_cache((int) $course->id, true);
        $this->assertSame('', $customdata()['posterimage'], 'control: another source');
        $this->assertArrayNotHasKey('bunnypreview', $customdata());
        $this->assertArrayNotHasKey('bunnyposter', $customdata());
    }

    /**
     * The card carries the preview only when the activity asks for it: with the option off, or a custom poster
     * uploaded, it does not. The address reaches the style attribute through sink_text::css_url() and escaped.
     *
     * @return void
     */
    public function test_the_card_carries_the_preview_only_when_asked(): void {
        global $DB;
        $fake = $this->configure_bunny();
        $guid = $fake->add_video(4);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $options = ['displayinline' => 1, 'showposterimage' => 1, 'animatedposter' => 1];
        $iv = $this->activity($course, self::embed($guid), $options);
        $preview = (new \moodle_url('/mod/interactivevideo/bunnyposter.php', ['id' => $iv->cmid, 'kind' => 'preview']))
            ->out(false);
        $style = "--iv-bunny-preview: url('" . s(sink_text::css_url($preview)) . "')";
        $this->setUser($student);

        $html = $this->card($course, $iv);
        $this->assertStringContainsString('iv-bunnypreview', $html);
        $this->assertStringContainsString($style, $html);
        $this->assertStringContainsString('&amp;kind=preview', $html, 'the address escaped for the attribute');
        $this->assertStringContainsString('&amp;kind=thumbnail', $html, 'the poster is the library thumbnail address');

        $displayoptions = json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $iv->id]), true);
        $DB->set_field(
            'interactivevideo',
            'displayoptions',
            json_encode(['animatedposter' => 0] + $displayoptions),
            ['id' => $iv->id]
        );
        rebuild_course_cache((int) $course->id, true);
        $this->assertStringNotContainsString('iv-bunnypreview', $this->card($course, $iv), 'the option off');

        $DB->set_field(
            'interactivevideo',
            'displayoptions',
            json_encode(['usecustomposterimage' => 1] + $displayoptions),
            ['id' => $iv->id]
        );
        rebuild_course_cache((int) $course->id, true);
        $this->assertStringContainsString('iv-bunnypreview', $this->card($course, $iv), 'precondition: no file uploaded yet');
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance((int) $iv->cmid)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'posterimage',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'poster.png',
        ], 'poster');
        $html = $this->card($course, $iv);
        $this->assertStringNotContainsString('iv-bunnypreview', $html, 'a custom poster uploaded');
        $this->assertStringContainsString('/posterimage/0/poster.png', $html, 'precondition: the custom poster drawn');
    }

    /**
     * Without the companion, or with it switched off, nothing changes: no address in modinfo, the stored (empty) poster,
     * and the same card whether the option is on or off. With it on, the same activity carries the addresses.
     *
     * @return void
     */
    public function test_without_the_companion_nothing_changes(): void {
        global $DB;
        $guid = '0000abcd-0000-4000-8000-000000000001';
        if (class_exists('\local_bunnystream\api')) {
            set_config('libraryid', self::LIBRARY, 'local_bunnystream');
            set_config('enabled', 0, 'local_bunnystream');
        }
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $on = $this->activity($course, self::embed($guid), ['displayinline' => 1, 'showposterimage' => 1, 'animatedposter' => 1]);
        $this->setUser($student);

        $this->assertFalse(bunnystream::available());
        $this->assertNull(bunnystream::poster_address((int) $on->cmid, self::embed($guid), 'thumbnail'));
        $this->assertSame('', bunnystream::poster_or_library_thumbnail('', (int) $on->cmid, self::embed($guid)));
        $this->assertSame(
            'javascript:alert(1)',
            bunnystream::poster_or_library_thumbnail('javascript:alert(1)', (int) $on->cmid, self::embed($guid)),
            'the stored value handed back as it was, for the page\'s own cleaning'
        );
        $customdata = get_fast_modinfo($course)->get_cm((int) $on->cmid)->customdata;
        $this->assertSame('', $customdata['posterimage']);
        $this->assertArrayNotHasKey('bunnypreview', $customdata, 'core_course_get_contents publishes customdata');
        $this->assertArrayNotHasKey('bunnyposter', $customdata);
        $card = $this->card($course, $on);
        $this->assertStringNotContainsString('iv-bunnypreview', $card);
        $this->assertStringNotContainsString('bunnyposter.php', $card);

        $displayoptions = json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $on->id]), true);
        $this->assertSame(1, (int) $displayoptions['animatedposter'], 'precondition: the option is stored on');
        $displayoptions['animatedposter'] = 0;
        $DB->set_field('interactivevideo', 'displayoptions', json_encode($displayoptions), ['id' => $on->id]);
        rebuild_course_cache((int) $course->id, true);
        $this->assertSame($card, $this->card($course, $on), 'the option changes nothing');
        $displayoptions['animatedposter'] = 1;
        $DB->set_field('interactivevideo', 'displayoptions', json_encode($displayoptions), ['id' => $on->id]);

        if (class_exists('\local_bunnystream\fake_bunny')) {
            $this->configure_bunny();
            rebuild_course_cache((int) $course->id, true);
            $this->setUser($student);
            $customdata = get_fast_modinfo($course)->get_cm((int) $on->cmid)->customdata;
            $this->assertSame('', $customdata['posterimage'], 'control: the stored poster is untouched');
            $this->assertStringContainsString('/mod/interactivevideo/bunnyposter.php', $customdata['bunnyposter'], 'control');
            $this->assertStringContainsString('iv-bunnypreview', $this->card($course, $on), 'control');
        }
    }

    /**
     * The activity form offers the animated poster only while the companion is available; without it the other card
     * options are still there.
     *
     * @return void
     */
    public function test_the_form_offers_the_animated_poster_only_with_the_companion(): void {
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        if (class_exists('\local_bunnystream\api')) {
            set_config('enabled', 0, 'local_bunnystream');
        }

        $options = $this->card_options($course);
        $this->assertContains('showposterimage', $options, 'control: the card options are read');
        $this->assertNotContains('animatedposter', $options);

        if (class_exists('\local_bunnystream\fake_bunny')) {
            $this->configure_bunny();
            $this->assertContains('animatedposter', $this->card_options($course), 'control: with the companion');
        }
    }

    /**
     * The names of the card checkboxes of the form for a new activity in a course.
     *
     * @param \stdClass $course The course.
     * @return string[]
     */
    private function card_options(\stdClass $course): array {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');

        // A fresh page per form, and the global course the form reads.
        $PAGE = new \moodle_page();
        [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 1);
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $course->id, 'section' => 1]);
        $form = new \mod_interactivevideo_mod_form($data, 1, null, $course);
        $quickform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
        return array_map(
            static fn($element): string => (string) $element->getName(),
            $quickform->getElement('cardoptiongroup')->getElements()
        );
    }
}
