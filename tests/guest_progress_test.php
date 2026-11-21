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

/**
 * Tests for the progress a guest keeps in the session.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * A guest's progress lives in $SESSION, seeded by get_progress() with an empty details string.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'save_progress')]
final class guest_progress_test extends \advanced_testcase {
    /**
     * Mark one interaction done as a guest.
     *
     * @param int $instanceid The instance id.
     * @param int $itemid The interaction id.
     * @return array The session progress save_progress() returns.
     */
    private function save_as_guest(int $instanceid, int $itemid): array {
        return \interactivevideo_util::save_progress(
            $instanceid,
            $this->get_guest_id(),
            json_encode([(string) $itemid]),
            json_encode(['id' => $itemid, 'hasDetails' => true]),
            true,
            'richtext'
        );
    }

    /**
     * The ids of the details a session progress holds.
     *
     * @param array $progress What save_progress() returned.
     * @return array
     */
    private function detail_ids(array $progress): array {
        return array_map(fn($entry) => (int) json_decode($entry)->id, json_decode($progress['completiondetails']));
    }

    /**
     * The first save after the player's get_progress() records the detail, and the next save keeps it.
     */
    public function test_a_guests_first_save_succeeds(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $course->id]);
        $one = $generator->create_item($instance, ['timestamp' => 5]);
        $two = $generator->create_item($instance, ['timestamp' => 10]);
        $this->setGuestUser();

        \interactivevideo_util::get_progress($instance->id, $this->get_guest_id());
        $progress = $this->save_as_guest($instance->id, $one->id);
        $this->assertSame([(int) $one->id], $this->detail_ids($progress));

        $progress = $this->save_as_guest($instance->id, $two->id);
        $this->assertSame([(int) $one->id, (int) $two->id], $this->detail_ids($progress));
    }

    /**
     * The guest user's id.
     *
     * @return int
     */
    private function get_guest_id(): int {
        global $USER;

        return (int) $USER->id;
    }
}
