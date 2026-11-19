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

namespace mod_interactivevideo\local\video;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/video_upload_fixtures.php');

use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The upload session API checks what it acts on by itself, whatever its callers checked.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_session::class)]
#[CoversClass(upload_store::class)]
final class upload_session_test extends \advanced_testcase {
    use video_upload_fixtures;

    /**
     * take_over() and discard() refuse another user's session as a missing one, and act for its owner.
     *
     * @return void
     */
    public function test_take_over_and_discard_check_the_owner(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $owner = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $other = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $row = $this->start_session($owner, $course, 100);
        $this->expire_lease((int) $row->id);

        foreach (['take_over', 'discard'] as $method) {
            try {
                upload_session::$method((int) $row->id, (int) $other->id);
                $this->fail("$method() acted on another user's session.");
            } catch (\moodle_exception $e) {
                $this->assertSame('uploadnotfound', $e->errorcode, $method);
            }
        }
        $row = upload_session::get((int) $row->id);
        $this->assertSame('created', $row->state);
        $this->assertLessThanOrEqual(time(), (int) $row->leaseexpires, 'the lease was not taken');

        $this->assertNotSame($row->leasetoken, upload_session::take_over((int) $row->id, (int) $owner->id)->leasetoken);
        $this->assertSame('discarded', upload_session::discard((int) $row->id, (int) $owner->id)->state);
    }

    /**
     * Reading and deleting a part file creates nothing on the shared disk; only the write path does.
     *
     * @return void
     */
    public function test_only_the_write_path_creates_the_directory(): void {
        $this->resetAfterTest();
        $directory = upload_store::directory();
        if (is_dir($directory)) {
            remove_dir($directory);
        }

        upload_store::part_path(42);
        upload_store::delete_part(42);
        $this->assertSame([], upload_store::part_ids());
        $this->assertDirectoryDoesNotExist($directory);

        $this->assertSame(upload_store::part_path(42), upload_store::writable_part_path(42));
        $this->assertDirectoryExists($directory, 'control: the write path creates it');
    }
}
