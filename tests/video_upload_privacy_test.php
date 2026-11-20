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

require_once(__DIR__ . '/fixtures/video_upload_fixtures.php');

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\upload_store;
use mod_interactivevideo\privacy\provider;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The video upload sessions under the Privacy API and the account and course deletion hooks.
 *
 * Every deletion removes the session's part file with its row; each has a control, another user's or another
 * course's session that stays.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
#[CoversClass(hook_callbacks::class)]
final class video_upload_privacy_test extends \core_privacy\tests\provider_testcase {
    use video_upload_fixtures;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass Another course. */
    private $othercourse;

    /** @var \stdClass The subject. */
    private $teacher;

    /** @var \stdClass Another uploader in the same course. */
    private $colleague;

    /**
     * Two courses and two uploaders.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->othercourse = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->colleague = $generator->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * A session with a part file.
     *
     * @param \stdClass $user The uploader.
     * @param \stdClass $course The course.
     * @param string $fingerprint Its fingerprint.
     * @return int The session id.
     */
    private function session_with_part(\stdClass $user, \stdClass $course, string $fingerprint): int {
        $row = $this->start_session($user, $course, 100, $fingerprint);
        file_put_contents(upload_store::writable_part_path((int) $row->id), 'part of ' . $fingerprint);
        return (int) $row->id;
    }

    /**
     * Whether a session and its part file are both still there; fails when only one of them is.
     *
     * @param int $uploadid The session.
     * @return bool
     */
    private function session_exists(int $uploadid): bool {
        $row = upload_session::get($uploadid) !== null;
        $file = is_file(upload_store::part_path($uploadid));
        $this->assertSame($row, $file, "session $uploadid: the row and the part file go together");
        return $row;
    }

    /**
     * Every column of the upload table is declared, except the row id, each with a string.
     *
     * @return void
     */
    public function test_every_upload_column_is_declared(): void {
        global $DB;
        $declared = null;
        foreach (provider::get_metadata(new collection('mod_interactivevideo'))->get_collection() as $item) {
            if ($item instanceof database_table && $item->get_name() === 'interactivevideo_upload') {
                $declared = $item->get_privacy_fields();
            }
        }
        $this->assertNotNull($declared, 'interactivevideo_upload is declared');
        $columns = array_diff(array_keys($DB->get_columns('interactivevideo_upload')), ['id']);
        $this->assertEqualsCanonicalizing($columns, array_keys($declared));
        foreach ($declared as $stringid) {
            $this->assertTrue(get_string_manager()->string_exists($stringid, 'mod_interactivevideo'), $stringid);
        }
    }

    /**
     * The subject's sessions are found in their course context, and exported there.
     *
     * @return void
     */
    public function test_contexts_users_and_export(): void {
        global $DB;
        $converted = $this->session_with_part($this->teacher, $this->course, 'one');
        $DB->set_field('interactivevideo_upload', 'converted', 1, ['id' => $converted]);
        $this->session_with_part($this->colleague, $this->othercourse, 'theirs');
        $context = \context_course::instance($this->course->id);

        $contexts = provider::get_contexts_for_userid((int) $this->teacher->id)->get_contextids();
        $this->assertContains($context->id, array_map('intval', $contexts));
        $this->assertNotContains(\context_course::instance($this->othercourse->id)->id, array_map('intval', $contexts));

        $userlist = new userlist($context, 'mod_interactivevideo');
        provider::get_users_in_context($userlist);
        $this->assertSame([(int) $this->teacher->id], array_map('intval', $userlist->get_userids()));

        provider::export_user_data(new approved_contextlist($this->teacher, 'mod_interactivevideo', [$context->id]));
        $data = writer::with_context($context)->get_data([get_string('privacy:videouploads', 'mod_interactivevideo')]);
        $this->assertCount(1, $data->uploads);
        $this->assertSame('lesson.mp4', $data->uploads[0]->filename);
        $this->assertSame('one', $data->uploads[0]->fingerprint);
        $this->assertSame(get_string('yes'), $data->uploads[0]->converted, 'whether the browser converted the file');
        $this->assertObjectNotHasProperty('leasetoken', $data->uploads[0]);
    }

    /**
     * Deleting for one user removes their sessions and part files in the approved contexts only.
     *
     * @return void
     */
    public function test_delete_data_for_user(): void {
        $mine = $this->session_with_part($this->teacher, $this->course, 'mine');
        $theirs = $this->session_with_part($this->colleague, $this->course, 'theirs');
        $elsewhere = $this->session_with_part($this->teacher, $this->othercourse, 'elsewhere');

        provider::delete_data_for_user(new approved_contextlist(
            $this->teacher,
            'mod_interactivevideo',
            [\context_course::instance($this->course->id)->id]
        ));

        $this->assertFalse($this->session_exists($mine));
        $this->assertTrue($this->session_exists($theirs), 'control: another user');
        $this->assertTrue($this->session_exists($elsewhere), 'control: another context');
    }

    /**
     * Deleting for a list of users in a context removes theirs only.
     *
     * @return void
     */
    public function test_delete_data_for_users(): void {
        $mine = $this->session_with_part($this->teacher, $this->course, 'mine');
        $theirs = $this->session_with_part($this->colleague, $this->course, 'theirs');
        $context = \context_course::instance($this->course->id);

        provider::delete_data_for_users(new approved_userlist($context, 'mod_interactivevideo', [(int) $this->teacher->id]));

        $this->assertFalse($this->session_exists($mine));
        $this->assertTrue($this->session_exists($theirs), 'control: not in the list');
    }

    /**
     * Deleting a whole context removes every session in it, and none in another.
     *
     * @return void
     */
    public function test_delete_data_for_all_users_in_context(): void {
        $mine = $this->session_with_part($this->teacher, $this->course, 'mine');
        $theirs = $this->session_with_part($this->colleague, $this->course, 'theirs');
        $elsewhere = $this->session_with_part($this->teacher, $this->othercourse, 'elsewhere');

        provider::delete_data_for_all_users_in_context(\context_course::instance($this->course->id));

        $this->assertFalse($this->session_exists($mine));
        $this->assertFalse($this->session_exists($theirs));
        $this->assertTrue($this->session_exists($elsewhere), 'control: another context');
    }

    /**
     * Deleting the account or the course removes the sessions and their part files through the hooks.
     *
     * @return void
     */
    public function test_account_and_course_deletion(): void {
        $mine = $this->session_with_part($this->teacher, $this->course, 'mine');
        $theirs = $this->session_with_part($this->colleague, $this->course, 'theirs');
        $elsewhere = $this->session_with_part($this->colleague, $this->othercourse, 'elsewhere');

        delete_user($this->teacher);
        $this->assertFalse($this->session_exists($mine));
        $this->assertTrue($this->session_exists($theirs), 'control: another account');

        delete_course($this->course, false);
        $this->assertFalse($this->session_exists($theirs));
        $this->assertTrue($this->session_exists($elsewhere), 'control: another course');
    }
}
