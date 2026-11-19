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

namespace mod_interactivevideo\task;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/video_upload_fixtures.php');

use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\upload_store;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The daily cleanup of video uploads: idle sessions expire, finished ones go, orphan part files go.
 *
 * Every deletion has a control beside it that stays: the same kind of session, recently active.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(cleanup_uploads::class)]
#[CoversClass(upload_store::class)]
final class cleanup_uploads_test extends \advanced_testcase {
    use video_upload_fixtures;

    /**
     * Expiring, deleting and sweeping, each against a control that must stay.
     *
     * @return void
     */
    public function test_idle_sessions_finished_sessions_and_orphans_go(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('uploadretentiondays', 3, 'mod_interactivevideo');
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        // An upload idle for four days, and one active an hour ago.
        $idle = $this->start_session($teacher, $course, 100, 'idle');
        file_put_contents(upload_store::writable_part_path((int) $idle->id), 'some bytes');
        $this->age_session((int) $idle->id, 4 * DAYSECS);
        $live = $this->start_session($teacher, $course, 100, 'live');
        file_put_contents(upload_store::writable_part_path((int) $live->id), 'some bytes');
        $this->age_session((int) $live->id, HOURSECS);

        // A finished session older than the retention and the draft lifetime together, and a recent one.
        $old = $this->received_session($teacher, $course, 'old', upload_session::STATE_REJECTED);
        upload_store::delete_part((int) $old->id);
        $this->age_session((int) $old->id, 8 * DAYSECS);
        $recent = $this->received_session($teacher, $course, 'recent', upload_session::STATE_READY);
        upload_store::delete_part((int) $recent->id);
        $this->age_session((int) $recent->id, 4 * DAYSECS);

        // A part file nobody owns, and one left behind by a finished session.
        $orphan = upload_store::writable_part_path((int) $live->id + 1000);
        file_put_contents($orphan, 'orphan');
        file_put_contents(upload_store::writable_part_path((int) $recent->id), 'left behind');

        (new cleanup_uploads())->execute();

        $this->assertSame('expired', upload_session::get((int) $idle->id)->state);
        $this->assertSame('', upload_session::get((int) $idle->id)->leasetoken);
        $this->assertFileDoesNotExist(upload_store::part_path((int) $idle->id));
        $this->assertSame('created', upload_session::get((int) $live->id)->state, 'control: active an hour ago');
        $this->assertFileExists(upload_store::part_path((int) $live->id));

        $this->assertNull(upload_session::get((int) $old->id));
        $this->assertNotNull(upload_session::get((int) $recent->id), 'control: finished four days ago');

        $this->assertFileDoesNotExist($orphan);
        $this->assertFileDoesNotExist(upload_store::part_path((int) $recent->id));
        $this->assertSame(3, $DB->count_records(upload_session::TABLE), 'idle, live and recent remain');
    }
}
