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

namespace mod_interactivevideo\external;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/caption_source_fixture.php');

use core\session\manager;
use core_external\external_api;
use mod_interactivevideo\hook\video_sources;
use mod_interactivevideo\tests\fixtures\caption_source_fixture;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The caption service does not hold the editor's session while the video's source reads its own service.
 *
 * Its readonlysession declaration releases the session only where the site set enable_read_only_sessions: elsewhere core
 * keeps the lock until the answer, and a slow provider holds every other page of the same editor. PHPUnit has no session,
 * so the test tells core's manager that one is open, and the source records what the manager says when it is asked.
 *
 * The services that ask another server themselves are held by outbound_test, which reads their code.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(get_captions::class)]
final class session_release_test extends \advanced_testcase {
    /**
     * Drops the sesskey the call plants in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * The session is given back before the source lists its tracks and before it reads one; the source asked with a
     * session nobody gave back is the control.
     *
     * @return void
     */
    public function test_the_source_is_asked_with_the_session_given_back(): void {
        $this->resetAfterTest();
        $source = new caption_source_fixture();
        $this->redirectHook(video_sources::class, static function (video_sources $hook) use ($source): void {
            $hook->add_source($source);
        });
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'videourl' => 'https://videos.example.test/managed/stored',
            'type' => 'fixturetube',
        ]);
        $this->setUser($teacher);
        $_POST['sesskey'] = sesskey();
        $args = ['cmid' => (int) $instance->cmid, 'code' => 'en'];

        $answer = $this->with_a_session(
            static fn(): array => external_api::call_external_function('mod_interactivevideo_get_captions', $args, true)
        );

        $this->assertFalse($answer['error'], json_encode($answer['exception'] ?? null));
        $this->assertStringStartsWith('WEBVTT', $answer['data']['vtt']);
        $this->assertSame(['caption_tracks', 'caption_vtt'], array_column($source->calls, 0));
        $this->assertSame([false, false], $source->held);

        $this->with_a_session(static fn() => $source->caption_tracks(new \stdClass(), 0));
        $this->assertSame([false, false, true], $source->held, 'control');
    }

    /**
     * Run code while core's session manager believes that a session is open and holds its lock.
     *
     * @param callable $code The code.
     * @return mixed What it returns.
     */
    private function with_a_session(callable $code): mixed {
        global $CFG;
        $handler = $this->createStub(\core\session\handler::class);
        $handler->method('requires_write_lock')->willReturn(true);
        $manager = new \ReflectionClass(manager::class);
        $before = [];
        foreach (['handler' => $handler, 'sessionactive' => true, 'requireslockdebug' => true] as $property => $value) {
            $before[$property] = $manager->getStaticPropertyValue($property);
            $manager->setStaticPropertyValue($property, $value);
        }
        // With debugging on, the release leaves a shutdown function that would compare this session with the last test's.
        $debug = $CFG->debug;
        $CFG->debug = 0;
        try {
            return $code();
        } finally {
            $CFG->debug = $debug;
            foreach ($before as $property => $value) {
                $manager->setStaticPropertyValue($property, $value);
            }
        }
    }
}
