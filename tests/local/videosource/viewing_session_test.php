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
use mod_interactivevideo\local\watch\recorder;
use mod_interactivevideo\tests\fixtures\videosource_fixture;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/videosource_fixture.php');

/**
 * The viewing session a video source opens for the video an activity stores.
 *
 * The source decides that the viewer's course may play the video and gives the viewer what plays it; what is decided
 * here is whether the activity stores that video and a source claims it. Every refusal sits beside the same call
 * accepted, in the same method.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(activity::class)]
#[CoversClass(registry::class)]
final class viewing_session_test extends \advanced_testcase {
    /** @var string The video the activity stores. */
    private const OWN = '3f2a6c1e-0b7d-4c55-9a10-6d1e8f2b7c01';

    /** @var string Another video of the same library. */
    private const OTHER = '9d4e7b20-1c3a-4f6e-8b52-0a7c5e1d9f33';

    /**
     * The address of a video in the fixture library.
     *
     * @param string $guid The video.
     * @param string $suffix What follows the id.
     * @return string
     */
    private static function url(string $guid, string $suffix = ''): string {
        return 'https://player.example.test/embed/12345/' . $guid . $suffix;
    }

    /**
     * Declare the fixture source that claims the library's player addresses, or none.
     *
     * @param bool $declared Whether it is declared.
     * @return void
     */
    private function declare_source(bool $declared): void {
        $this->redirectHook(video_sources::class, function (video_sources $hook) use ($declared): void {
            if ($declared) {
                $hook->add_source(new videosource_fixture(
                    type: 'viewable',
                    urlpatterns: ['^https://player\.example\.test/embed/12345/'],
                    claimpatterns: ['^https://player\.example\.test/embed/12345/[0-9a-f-]{36}/?(?:[?#].*)?$'],
                ));
            }
        });
        set_config('videosources', 'html5video,viewable', 'mod_interactivevideo');
    }

    /**
     * An activity of a course that stores a video's address, written past the save rules.
     *
     * @param string $url The stored address.
     * @param string $type The stored type.
     * @return array The course and the course module id.
     */
    private function activity(string $url, string $type = 'viewable'): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        $DB->update_record('interactivevideo', (object) ['id' => $instance->id, 'videourl' => $url, 'type' => $type]);
        return [$course, (int) $instance->cmid];
    }

    /**
     * How many viewing sessions are recorded.
     *
     * @return int
     */
    private function sessions(): int {
        global $DB;
        return $DB->count_records(recorder::SESSIONS);
    }

    /**
     * Run a call that may be refused.
     *
     * @param callable $call The call.
     * @return string The class of the exception, or 'allowed'.
     */
    private function answer(callable $call): string {
        try {
            $call();
            return 'allowed';
        } catch (\moodle_exception $e) {
            return get_class($e);
        }
    }

    public function test_a_session_opens_for_the_stored_video_only(): void {
        [$course, $cmid] = $this->activity(self::url(self::OWN));
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $this->declare_source(true);
        $open = fn(string $guid): ?array => activity::open_viewing_session($cmid, '12345', $guid, 600, time() + 3600);

        $this->assertNull($open(self::OTHER), 'a video the activity does not store');
        $this->assertNull($open(''), 'no video');
        $this->assertSame(0, $this->sessions());

        $opened = $open(strtoupper(self::OWN));
        $this->assertSame(['session', 'interval'], array_keys($opened));
        $this->assertSame(recorder::BEAT_SECONDS, $opened['interval']);
        $this->assertSame(1, $this->sessions());
    }

    public function test_a_session_needs_a_source_of_the_stored_type_that_claims_the_stored_address(): void {
        [$course, $cmid] = $this->activity(self::url(self::OWN));
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $open = fn(): ?array => activity::open_viewing_session($cmid, '12345', self::OWN, 600, time() + 3600);

        $this->declare_source(false);
        $this->assertNull($open(), 'a type no source provides');
        $this->redirectHook(video_sources::class, function (video_sources $hook): void {
            $hook->add_source(new videosource_fixture(type: 'viewable', claimpatterns: ['^https://elsewhere\.test/']));
        });
        $this->assertNull($open(), 'a source that claims other addresses');
        $this->assertSame(0, $this->sessions());

        // Another source claims the address, but the activity's own type does not: the stored type's source decides.
        $this->redirectHook(video_sources::class, function (video_sources $hook): void {
            $hook->add_source(new videosource_fixture(type: 'viewable', claimpatterns: ['^https://elsewhere\.test/']));
            $hook->add_source(new videosource_fixture(
                type: 'neighbour',
                claimpatterns: ['^https://player\.example\.test/embed/12345/[0-9a-f-]{36}/?(?:[?#].*)?$'],
            ));
        });
        set_config('videosources', 'html5video,viewable,neighbour', 'mod_interactivevideo');
        $this->assertNull($open(), 'an address another type claims');
        $this->assertSame(0, $this->sessions());

        $this->declare_source(true);
        $this->assertNotNull($open());
        $this->assertSame(1, $this->sessions());
    }

    public function test_a_session_is_refused_without_view(): void {
        global $DB;
        [$course, $cmid] = $this->activity(self::url(self::OWN));
        $context = \context_module::instance($cmid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/interactivevideo:view', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->setUser($student);
        $this->declare_source(true);
        $open = fn() => activity::open_viewing_session($cmid, '12345', self::OWN, 600, time() + 3600);
        $this->assertNotSame('allowed', $this->answer($open));
        $this->assertSame(0, $this->sessions());

        unassign_capability('mod/interactivevideo:view', $roleid, $context->id);
        \course_modinfo::clear_instance_cache();
        $this->setUser(null);
        $this->setUser($student);
        $this->assertSame('allowed', $this->answer($open));
        $this->assertSame(1, $this->sessions());
    }

    public function test_the_stored_address_names_the_video_by_a_segment_of_its_path(): void {
        $this->declare_source(true);
        $this->resetAfterTest();
        $this->assertTrue(activity::stores_video(self::url(self::OWN), self::OWN));
        $this->assertTrue(activity::stores_video(self::url(self::OWN, '/?autoplay=1#t=3'), strtoupper(self::OWN)), 'case and tail');
        // Another video whose query or fragment carries this one's id is not this video.
        $this->assertFalse(activity::stores_video(self::url(self::OTHER, '?v=' . self::OWN), self::OWN));
        $this->assertFalse(activity::stores_video(self::url(self::OTHER, '#' . self::OWN), self::OWN));
        $this->assertFalse(activity::stores_video(self::url(self::OWN), self::OTHER));
        $this->assertFalse(activity::stores_video(self::url(self::OWN), ''));
        $this->assertTrue(activity::stores_video(self::url(self::OWN) . ' ', self::OWN), 'a trailing blank the claim allows');
        // An address no source claims names no video, whatever its path holds.
        $this->assertFalse(activity::stores_video('https://elsewhere.test/embed/12345/' . self::OWN, self::OWN));
        $this->declare_source(false);
        $this->assertFalse(activity::stores_video(self::url(self::OWN), self::OWN), 'no source registered');
    }

    public function test_a_source_claims_an_address_only_while_it_is_registered(): void {
        $this->resetAfterTest();
        $this->declare_source(true);
        $this->assertTrue(registry::claimed(self::url(self::OWN)));
        $this->assertFalse(registry::claimed(self::url(self::OWN) . '/extra/segment'));
        $this->assertFalse(registry::claimed('https://elsewhere.test/'));
        $this->declare_source(false);
        $this->assertFalse(registry::claimed(self::url(self::OWN)));
    }
}
