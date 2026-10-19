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

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\subsystem_link;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_interactivevideo\local\report_export;
use mod_interactivevideo\privacy\provider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * A report export is a file of the teacher who asked for it, and the privacy API treats it as theirs.
 *
 * Each deletion test keeps a second teacher's export as its control, so a method that deletes the
 * whole area for one user fails as surely as one that deletes nothing. The metadata stays in the
 * class docblock because the plugin still supports 4.5, whose moodle-cs cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\privacy\provider
 */
final class report_export_privacy_test extends \core_privacy\tests\provider_testcase {
    /** @var \context_module The activity's context. */
    private $context;

    /** @var \stdClass The teacher whose export is erased. */
    private $requester;

    /** @var \stdClass Another teacher, whose export must survive. */
    private $colleague;

    /**
     * An activity with one export by each of two teachers.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $course = $generator->create_course();
        $instance = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $this->context = \context_module::instance($cm->id);
        $this->requester = $generator->create_and_enrol($course, 'editingteacher');
        $this->colleague = $generator->create_and_enrol($course, 'editingteacher');
        $generator->create_and_enrol($course, 'student');

        $export = new report_export($cm, $this->context, 0);
        $export->write_to_filearea('csv', 1, (int) $this->requester->id);
        $export->write_to_filearea('csv', 2, (int) $this->colleague->id);
    }

    /**
     * Whether an export item still holds a file.
     *
     * @param int $itemid The export's item id.
     * @return bool
     */
    private function export_exists(int $itemid): bool {
        return !get_file_storage()->is_area_empty($this->context->id, 'mod_interactivevideo', report_export::FILEAREA, $itemid);
    }

    /**
     * The file area and the notification are declared.
     *
     * @return void
     */
    public function test_the_exports_and_the_notification_are_declared(): void {
        $links = [];
        foreach (provider::get_metadata(new collection('mod_interactivevideo'))->get_collection() as $item) {
            if ($item instanceof subsystem_link) {
                $links[$item->get_name()] = $item->get_summary();
            }
        }
        $this->assertSame('privacy:metadata:reportexport', $links['core_files'] ?? null);
        $this->assertSame('privacy:metadata:core_message', $links['core_message'] ?? null);
    }

    /**
     * The requester's context and the requester are found from the export alone.
     *
     * @return void
     */
    public function test_the_requester_is_found_from_the_export(): void {
        $contexts = provider::get_contexts_for_userid((int) $this->requester->id)->get_contextids();
        $this->assertContains((int) $this->context->id, array_map('intval', $contexts));

        $userlist = new userlist($this->context, 'mod_interactivevideo');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing(
            [(int) $this->requester->id, (int) $this->colleague->id],
            array_map('intval', $userlist->get_userids())
        );
    }

    /**
     * The requester's export is exported to them, and the colleague's is not.
     *
     * @return void
     */
    public function test_the_export_reaches_its_requester(): void {
        $this->export_context_data_for_user((int) $this->requester->id, $this->context, 'mod_interactivevideo');

        $subcontext = [get_string('privacy:path:reportexports', 'mod_interactivevideo')];
        $files = writer::with_context($this->context)->get_files($subcontext);
        $this->assertCount(1, $files);
        $this->assertSame((int) $this->requester->id, (int) reset($files)->get_userid());
    }

    /**
     * Erasing the requester in their context deletes their export only.
     *
     * @return void
     */
    public function test_erasing_the_requester_deletes_their_export(): void {
        provider::delete_data_for_user(new approved_contextlist(
            $this->requester,
            'mod_interactivevideo',
            [$this->context->id]
        ));

        $this->assertFalse($this->export_exists(1));
        $this->assertTrue($this->export_exists(2), 'the colleague keeps theirs');
    }

    /**
     * The userlist path deletes the listed requesters' exports only.
     *
     * @return void
     */
    public function test_the_userlist_path_deletes_the_listed_exports(): void {
        provider::delete_data_for_users(new approved_userlist(
            $this->context,
            'mod_interactivevideo',
            [(int) $this->requester->id]
        ));

        $this->assertFalse($this->export_exists(1));
        $this->assertTrue($this->export_exists(2), 'the colleague keeps theirs');
    }

    /**
     * Erasing the activity's context deletes every export in it.
     *
     * @return void
     */
    public function test_erasing_the_context_deletes_every_export(): void {
        provider::delete_data_for_all_users_in_context($this->context);

        $this->assertFalse($this->export_exists(1));
        $this->assertFalse($this->export_exists(2));
    }
}
