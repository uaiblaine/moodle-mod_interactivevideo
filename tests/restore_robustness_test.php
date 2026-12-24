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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_contenttype.php');
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_content.php');

/**
 * A restore places what it can of an interactive video and never stops on what it cannot.
 *
 * Each case is a state a real course reaches: a completion row listing an item with no detail for
 * it, an interaction whose content bank item was deleted, one whose item lives in a category's bank,
 * one pointing at another course's item, and a backup taken without users. None of them may abort
 * the course restore or restore silently wrong.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\restore_interactivevideo_activity_structure_step::class)]
#[CoversMethod(\ivplugin_contentbank\main::class, 'content_in_course_scope')]
#[CoversMethod(\ivplugin_contentbank\main::class, 'can_use_content')]
final class restore_robustness_test extends \advanced_testcase {
    /**
     * Reset, act as admin, and silence the backup logger.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
    }

    /**
     * Back a course up with its users and unpack it where a restore controller looks for it.
     *
     * @param int $courseid The course.
     * @return string The backup id to restore from.
     */
    private function backup_course_with_users(int $courseid): string {
        global $USER;

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $courseid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();

        $backupid = 'iv_restore_' . random_string(8);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($backupid));
        return $backupid;
    }

    /**
     * Back one activity up without users, left as a directory.
     *
     * @param int $courseid The course.
     * @param int $cmid The activity.
     * @return string The backup id to restore from.
     */
    private function backup_activity_without_users(int $courseid, int $cmid): string {
        global $USER;

        $bc = new \backup_controller(
            \backup::TYPE_1ACTIVITY,
            $cmid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        return $backupid;
    }

    /**
     * Restore a backup into an existing course.
     *
     * @param string $backupid The backup.
     * @param int $courseid The target course.
     * @return \stdClass The restored interactive video instance.
     */
    private function restore_into(string $backupid, int $courseid): \stdClass {
        global $DB, $USER;

        $rc = new \restore_controller(
            $backupid,
            $courseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_CURRENT_ADDING
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $DB->get_record('interactivevideo', ['course' => $courseid], '*', MUST_EXIST);
    }

    /**
     * Create a content bank item with a file of its own.
     *
     * The generator writes the same dummy bytes for every item, and the restore matches files by
     * content hash, so without distinct bytes one item's file is found under another's name.
     *
     * @param \context $context Where the item lives.
     * @param int $userid Its author.
     * @return int The item id.
     */
    private function create_content(\context $context, int $userid): int {
        $records = $this->getDataGenerator()->get_plugin_generator('core_contentbank')->generate_contentbank_data(
            'contenttype_testable',
            1,
            $userid,
            $context,
            false,
            'contentfile.h5p',
            'Item in ' . $context->get_context_name(false)
        );
        $id = (int) reset($records)->id;
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'contentbank', 'public', $id);
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'contentbank',
            'filearea' => 'public',
            'itemid' => $id,
            'filepath' => '/',
            'filename' => 'content.h5p',
        ], 'content of item ' . $id);
        return $id;
    }

    /**
     * Rewrite the content bank file hash every interaction of an unpacked backup carries.
     *
     * @param string $backupid The unpacked backup.
     * @param string $hash The hash to write.
     * @return void
     */
    private function rewrite_content_hash(string $backupid, string $hash): void {
        global $CFG;
        $paths = glob($CFG->backuptempdir . '/' . $backupid . '/activities/interactivevideo_*/interactivevideo.xml');
        $this->assertCount(1, $paths);
        $xml = file_get_contents($paths[0]);
        $xml = preg_replace(
            '~<cbfilecontenthash>[^<]*</cbfilecontenthash>~',
            '<cbfilecontenthash>' . $hash . '</cbfilecontenthash>',
            $xml,
            -1,
            $count
        );
        $this->assertGreaterThan(0, $count, 'the backup carries the hash');
        file_put_contents($paths[0], $xml);
    }

    /**
     * Write content bank metadata into the interaction titled $title of an unpacked backup.
     *
     * @param string $backupid The unpacked backup.
     * @param string $title The interaction's title.
     * @param array $fields The cb* columns to write, by name.
     * @return void
     */
    private function rewrite_item_content_fields(string $backupid, string $title, array $fields): void {
        global $CFG;
        $paths = glob($CFG->backuptempdir . '/' . $backupid . '/activities/interactivevideo_*/interactivevideo.xml');
        $this->assertCount(1, $paths);
        $dom = new \DOMDocument();
        $dom->load($paths[0]);
        $written = 0;
        foreach ($dom->getElementsByTagName('item') as $item) {
            if ($item->getElementsByTagName('title')->item(0)?->textContent !== $title) {
                continue;
            }
            foreach ($fields as $name => $value) {
                $item->getElementsByTagName($name)->item(0)->textContent = (string) $value;
                $written++;
            }
        }
        $this->assertSame(count($fields), $written, 'the backup carries the interaction once');
        $dom->save($paths[0]);
    }

    /**
     * The content bank item a restored interaction titled $title points at.
     *
     * @param \stdClass $restored The restored instance.
     * @param string $title The interaction's title.
     * @return string|null
     */
    private function restored_link(\stdClass $restored, string $title): ?string {
        global $DB;
        $link = $DB->get_field(
            'interactivevideo_items',
            'contentid',
            ['annotationid' => $restored->id, 'title' => $title],
            MUST_EXIST
        );
        return $link === null ? null : (string) $link;
    }

    /**
     * The empty string's hash, which every directory entry carries, binds no item of the target course.
     *
     * The interaction points at another course's item, which the restore must clear. The target course
     * has an item of its own, so its bank holds a directory entry under that hash, and an item whose
     * file is empty. The control rewrites the hash to the first item's real file, which binds it.
     *
     * @return void
     */
    public function test_the_empty_string_hash_binds_nothing(): void {
        global $USER;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $target = $generator->create_course();
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $foreign = $this->create_content(\context_course::instance($othercourse->id), (int) $USER->id);
        $generator->get_plugin_generator('mod_interactivevideo')->create_item(
            $video,
            ['type' => 'contentbank', 'title' => 'linked', 'contentid' => $foreign]
        );
        $resident = $this->create_content(\context_course::instance($target->id), (int) $USER->id);
        $realhash = get_file_storage()->get_file(
            \context_course::instance($target->id)->id,
            'contentbank',
            'public',
            $resident,
            '/',
            'content.h5p'
        )->get_contenthash();
        $emptyhash = sha1('');
        $this->assertTrue(
            get_file_storage()->file_exists_by_hash(\file_storage::get_pathname_hash(
                \context_course::instance($target->id)->id,
                'contentbank',
                'public',
                $resident,
                '/',
                '.'
            )),
            'precondition: the target bank holds a directory entry under the empty string\'s hash'
        );

        $backupid = $this->backup_course_with_users((int) $course->id);
        $this->rewrite_content_hash($backupid, $realhash);
        $restored = $this->restore_into($backupid, (int) $target->id);
        $this->assertSame((string) $resident, $this->restored_link($restored, 'linked'), 'control: a real hash binds');

        foreach (['' => 'the empty string', $emptyhash => 'the empty string\'s hash'] as $hash => $name) {
            $second = $generator->create_course();
            $secondcontext = \context_course::instance($second->id);
            $resident = $this->create_content($secondcontext, (int) $USER->id);
            // An item whose file is empty carries the same hash in a file record rather than a directory.
            $emptyitem = $this->create_content($secondcontext, (int) $USER->id);
            $fs = get_file_storage();
            $fs->delete_area_files($secondcontext->id, 'contentbank', 'public', $emptyitem);
            $fs->create_file_from_string([
                'contextid' => $secondcontext->id,
                'component' => 'contentbank',
                'filearea' => 'public',
                'itemid' => $emptyitem,
                'filepath' => '/',
                'filename' => 'empty.h5p',
            ], '');
            $backupid = $this->backup_course_with_users((int) $course->id);
            $this->rewrite_content_hash($backupid, (string) $hash);
            $restored = $this->restore_into($backupid, (int) $second->id);
            $this->assertNull($this->restored_link($restored, 'linked'), $name);
        }
    }

    /**
     * An item found by its file's hash is bound only for a restoring user who may use it.
     *
     * @return void
     */
    public function test_an_item_found_by_hash_is_bound_only_for_a_restorer_who_may_use_it(): void {
        global $DB, $USER;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $foreign = $this->create_content(\context_course::instance($othercourse->id), (int) $USER->id);
        $generator->get_plugin_generator('mod_interactivevideo')->create_item(
            $video,
            ['type' => 'contentbank', 'title' => 'linked', 'contentid' => $foreign]
        );
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        $manager = $generator->create_user();
        $generator->role_assign($managerrole, $manager->id, \context_system::instance()->id);

        $restore = function (\stdClass $user) use ($course, $generator, $managerrole): array {
            $this->setAdminUser();
            $target = $generator->create_course();
            $targetcontext = \context_course::instance($target->id);
            $resident = $this->create_content($targetcontext, (int) get_admin()->id);
            assign_capability('moodle/contentbank:access', CAP_PROHIBIT, $managerrole, $targetcontext->id, true);
            $hash = get_file_storage()->get_file($targetcontext->id, 'contentbank', 'public', $resident, '/', 'content.h5p')
                ->get_contenthash();
            $backupid = $this->backup_course_with_users((int) $course->id);
            $this->rewrite_content_hash($backupid, $hash);
            $this->setUser($user);
            return [$resident, $this->restored_link($this->restore_into($backupid, (int) $target->id), 'linked')];
        };

        [$resident, $link] = $restore(get_admin());
        $this->assertSame((string) $resident, $link, 'control: the admin binds the item the hash finds');

        [, $link] = $restore($manager);
        $this->assertNull($link, 'a restorer without content bank access in the target course binds nothing');
    }

    /**
     * A learner's two progress rows in a backup become one, the one that shows more progress, whichever comes first,
     * and the logs of both belong to it; the row of a user the restore cannot map is left out.
     *
     * The backup is one a site took before (cmid, userid) was unique: its second row is given to the first's user.
     *
     * @return void
     */
    public function test_two_progress_rows_of_one_learner_restore_as_one(): void {
        global $CFG, $DB;
        $generator = $this->getDataGenerator();
        foreach (['the further row second' => [40, 80], 'the further row first' => [80, 40]] as $order => $percentages) {
            $course = $generator->create_course();
            $module = $generator->create_module('interactivevideo', ['course' => $course->id]);
            $item = $generator->get_plugin_generator('mod_interactivevideo')->create_item($module, ['title' => 'One']);
            $users = [];
            foreach ([...$percentages, 100] as $percentage) {
                $user = $generator->create_and_enrol($course, 'student');
                $users[] = (int) $user->id;
                $row = $DB->insert_record('interactivevideo_completion', (object) [
                    'userid' => $user->id,
                    'cmid' => $module->id,
                    'completeditems' => json_encode([(string) $item->id]),
                    'completiondetails' => '[]',
                    'completionpercentage' => $percentage,
                    'xp' => $percentage,
                    'timecreated' => time(),
                ]);
                $DB->insert_record('interactivevideo_log', (object) [
                    'userid' => $user->id,
                    'cmid' => $module->id,
                    'annotationid' => $item->id,
                    'completionid' => $row,
                    'text1' => "log of {$percentage}",
                    'timecreated' => time(),
                    'timemodified' => time(),
                ]);
            }
            $backupid = $this->backup_course_with_users((int) $course->id);
            $paths = glob($CFG->backuptempdir . '/' . $backupid . '/activities/interactivevideo_*/interactivevideo.xml');
            $this->assertCount(1, $paths);
            $xml = str_replace(
                ["<userid>{$users[1]}</userid>", "<userid>{$users[2]}</userid>"],
                ["<userid>{$users[0]}</userid>", '<userid>999999999</userid>'],
                file_get_contents($paths[0]),
                $count
            );
            $this->assertGreaterThanOrEqual(4, $count, 'the backup carries both rows and both logs');
            file_put_contents($paths[0], $xml);

            $target = $generator->create_course();
            $restored = $this->restore_into($backupid, (int) $target->id);
            $rows = $DB->get_records('interactivevideo_completion', ['cmid' => $restored->id]);

            $this->assertCount(1, $rows, $order);
            $row = reset($rows);
            $this->assertEquals($users[0], $row->userid, $order);
            $this->assertEquals(80, $row->completionpercentage, $order);
            $this->assertEquals(80, $row->xp, $order);
            $logs = $DB->get_records_menu(
                'interactivevideo_log',
                ['cmid' => $restored->id, 'userid' => $users[0]],
                '',
                'text1, completionid'
            );
            $this->assertEquals(['log of 40' => $row->id, 'log of 80' => $row->id], $logs, $order);
            $this->assertSame(
                2,
                $DB->count_records('interactivevideo_log', ['cmid' => $restored->id]),
                'what a user the restore cannot map wrote was stored for nobody: ' . $order
            );
        }
    }

    /**
     * A completed item with no detail, an undecodable detail and a NULL column restore cleanly.
     *
     * The learner with an intact row is the control: their detail arrives re-keyed to the restored
     * interaction, so the restore is shown to carry details at all.
     *
     * @return void
     */
    public function test_completion_rows_without_matching_details_restore(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $item = $generator->get_plugin_generator('mod_interactivevideo')->create_item($video, ['title' => 'Completed one']);

        $rows = [
            'intact' => [
                json_encode([(string) $item->id]),
                // The second detail names an interaction this backup does not carry, and is left behind.
                json_encode([json_encode(['id' => $item->id, 'xp' => 7]), json_encode(['id' => -5, 'xp' => 1])]),
            ],
            'nodetail' => [json_encode([(string) $item->id]), json_encode(['not json', json_encode(['xp' => 3])])],
            'nulldetails' => [json_encode([(string) $item->id]), null],
        ];
        $users = [];
        foreach ($rows as $name => [$completeditems, $completiondetails]) {
            $users[$name] = $generator->create_and_enrol($course, 'student');
            $DB->insert_record('interactivevideo_completion', (object) [
                'userid' => $users[$name]->id,
                'cmid' => $video->id,
                'completeditems' => $completeditems,
                'completiondetails' => $completiondetails,
                'completionpercentage' => 100,
                'xp' => 7,
                'timecreated' => time(),
                'timecompleted' => time(),
            ]);
        }

        $target = $generator->create_course();
        $restored = $this->restore_into($this->backup_course_with_users((int) $course->id), (int) $target->id);
        $newitemid = (int) $DB->get_field(
            'interactivevideo_items',
            'id',
            ['annotationid' => $restored->id, 'title' => 'Completed one'],
            MUST_EXIST
        );

        $intact = $DB->get_record('interactivevideo_completion', ['cmid' => $restored->id, 'userid' => $users['intact']->id]);
        $this->assertSame([(string) $newitemid], json_decode($intact->completeditems, true));
        $details = array_map('json_decode', json_decode($intact->completiondetails, true));
        $this->assertCount(1, $details, 'control: an intact detail is restored');
        $this->assertEquals($newitemid, $details[0]->id);
        $this->assertEquals(7, $details[0]->xp);

        foreach (['nodetail', 'nulldetails'] as $name) {
            $row = $DB->get_record('interactivevideo_completion', ['cmid' => $restored->id, 'userid' => $users[$name]->id]);
            $this->assertNotFalse($row, "{$name}: the row was restored");
            $this->assertSame([(string) $newitemid], json_decode($row->completeditems, true), "{$name}: completion kept");
            $this->assertSame([], json_decode($row->completiondetails, true), "{$name}: no detail invented");
        }
    }

    /**
     * Each content bank link is rebuilt, kept or cleared, and none of them stops the restore.
     *
     * The item in the course's own bank is the control for the rebuild: it still arrives as a new
     * item in the target course. The category one is kept because the target course sits in that
     * category and can use it. The other course's, the other category's and the deleted one are
     * cleared: the id names nothing the target course can reach.
     *
     * @return void
     */
    public function test_content_bank_links_are_rebuilt_kept_or_cleared(): void {
        global $DB, $USER;
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $othercategory = $generator->create_category();
        $course = $generator->create_course(['category' => $category->id]);
        $othercourse = $generator->create_course(['category' => $category->id]);
        $target = $generator->create_course(['category' => $category->id]);
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');

        $contents = [
            'course' => $this->create_content(\context_course::instance($course->id), (int) $USER->id),
            'category' => $this->create_content(\context_coursecat::instance($category->id), (int) $USER->id),
            'othercategory' => $this->create_content(\context_coursecat::instance($othercategory->id), (int) $USER->id),
            'othercourse' => $this->create_content(\context_course::instance($othercourse->id), (int) $USER->id),
            'deleted' => $this->create_content(\context_course::instance($course->id), (int) $USER->id),
        ];
        foreach ($contents as $name => $contentid) {
            $plugingenerator->create_item($video, ['type' => 'contentbank', 'title' => $name, 'contentid' => $contentid]);
        }
        $DB->delete_records('contentbank_content', ['id' => $contents['deleted']]);

        $restored = $this->restore_into($this->backup_course_with_users((int) $course->id), (int) $target->id);
        $links = $DB->get_records_menu(
            'interactivevideo_items',
            ['annotationid' => $restored->id, 'type' => 'contentbank'],
            '',
            'title, contentid'
        );

        $rebuilt = $DB->get_record('contentbank_content', ['id' => $links['course']]);
        $this->assertNotFalse($rebuilt, 'control: the course item is rebuilt');
        $this->assertEquals(\context_course::instance($target->id)->id, $rebuilt->contextid);

        $this->assertEquals($contents['category'], $links['category'], 'the category item is still reachable');
        $this->assertNull($links['othercategory']);
        $this->assertNull($links['othercourse']);
        $this->assertNull($links['deleted']);
    }

    /**
     * An item of another context is never rebuilt, even where the backup carries its metadata.
     *
     * The backup joins the metadata of the course's own items only, but a package made by an older
     * release or by upstream carries it for a category item too, without that context's files. The
     * restore keeps the original item, which the target course and the admin may use, and creates
     * nothing in the target course's bank; rebuilding it would ask for files the package lacks.
     *
     * @return void
     */
    public function test_an_item_of_another_context_is_not_rebuilt_from_an_older_backup(): void {
        global $DB, $USER;
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $course = $generator->create_course(['category' => $category->id]);
        $target = $generator->create_course(['category' => $category->id]);
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $categorycontext = \context_coursecat::instance($category->id);
        $contentid = $this->create_content($categorycontext, (int) $USER->id);
        $generator->get_plugin_generator('mod_interactivevideo')->create_item(
            $video,
            ['type' => 'contentbank', 'title' => 'category', 'contentid' => $contentid]
        );
        $hash = $DB->get_field_select(
            'files',
            'contenthash',
            "contextid = :contextid AND component = 'contentbank' AND filearea = 'public' AND itemid = :itemid
                AND filename <> '.'",
            ['contextid' => $categorycontext->id, 'itemid' => $contentid],
            MUST_EXIST
        );

        $backupid = $this->backup_course_with_users((int) $course->id);
        $this->rewrite_item_content_fields($backupid, 'category', [
            'cbname' => 'Carried by an older backup',
            'cbcontextid' => $categorycontext->id,
            'cbcontenttype' => 'contenttype_testable',
            'cbusercreated' => $USER->id,
            'cbusermodified' => $USER->id,
            'cbfilecontenthash' => $hash,
        ]);
        $restored = $this->restore_into($backupid, (int) $target->id);

        $this->assertSame((string) $contentid, $this->restored_link($restored, 'category'), 'the original item is kept');
        $this->assertFalse(
            $DB->record_exists('contentbank_content', ['name' => 'Carried by an older backup']),
            'no item is rebuilt from metadata whose files the backup does not carry'
        );
    }

    /**
     * Without users in the backup, a rebuilt item keeps its author on the same site.
     *
     * Mirrors core's content bank restore, rather than writing an author id of 0.
     *
     * @return void
     */
    public function test_a_rebuilt_item_keeps_its_author_without_users_in_the_backup(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $target = $generator->create_course();
        $author = $generator->create_and_enrol($course, 'editingteacher');
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $contentid = $this->create_content(\context_course::instance($course->id), (int) $author->id);
        $generator->get_plugin_generator('mod_interactivevideo')->create_item(
            $video,
            ['type' => 'contentbank', 'contentid' => $contentid]
        );

        $restored = $this->restore_into(
            $this->backup_activity_without_users((int) $course->id, (int) $video->cmid),
            (int) $target->id
        );
        $newcontentid = $DB->get_field(
            'interactivevideo_items',
            'contentid',
            ['annotationid' => $restored->id, 'type' => 'contentbank'],
            MUST_EXIST
        );
        $rebuilt = $DB->get_record('contentbank_content', ['id' => $newcontentid], '*', MUST_EXIST);

        $this->assertNotEquals($contentid, (int) $rebuilt->id, 'control: the item was rebuilt, not linked');
        $this->assertEquals($author->id, $rebuilt->usercreated);
        $this->assertEquals($author->id, $rebuilt->usermodified);
    }

    /**
     * A category item is kept only for a restoring user who may use the content bank there.
     *
     * Scope says the target course can reach the item; the restoring user's own access to it is a
     * separate question. A manager with the access prohibited in that category gets the link
     * cleared, and the admin restoring the same course keeps it.
     *
     * @return void
     */
    public function test_a_category_item_is_kept_only_for_a_restorer_who_may_use_it(): void {
        global $DB, $USER;
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $course = $generator->create_course(['category' => $category->id]);
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');

        $blocked = $this->create_content(\context_coursecat::instance($category->id), (int) $USER->id);
        $plugingenerator->create_item($video, ['type' => 'contentbank', 'title' => 'blocked', 'contentid' => $blocked]);
        $firstbackup = $this->backup_course_with_users((int) $course->id);
        $secondbackup = $this->backup_course_with_users((int) $course->id);

        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        $manager = $generator->create_user();
        $generator->role_assign($managerrole, $manager->id, \context_system::instance()->id);
        assign_capability(
            'moodle/contentbank:access',
            CAP_PROHIBIT,
            $managerrole,
            \context_coursecat::instance($category->id)->id,
            true
        );

        $target = $generator->create_course(['category' => $category->id]);
        $this->setUser($manager);
        $restored = $this->restore_into($firstbackup, (int) $target->id);
        $link = $DB->get_field('interactivevideo_items', 'contentid', ['annotationid' => $restored->id, 'title' => 'blocked']);
        $this->assertNull($link, 'the restoring user may not use the category bank, so the link is cleared');

        // Control: the unrestricted admin restoring the same course keeps the very same item.
        $this->setAdminUser();
        $second = $generator->create_course(['category' => $category->id]);
        $keep = $this->restore_into($secondbackup, (int) $second->id);
        $this->assertEquals(
            $blocked,
            $DB->get_field('interactivevideo_items', 'contentid', ['annotationid' => $keep->id, 'title' => 'blocked'])
        );
    }

    /**
     * A restored interaction keeps its empty text columns NULL, and a reference to something the backup did not
     * carry becomes 0 rather than an id with no number.
     *
     * The reference to the interaction itself is the control: it arrives re-keyed to the restored interaction.
     * Changes that must make it fail: return '' for a NULL text again, or concatenate the mapping without a cast.
     *
     * @return void
     */
    public function test_restored_texts_keep_null_and_name_nothing_unmapped(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $outsider = $generator->create_user();
        $item = $generator->get_plugin_generator('mod_interactivevideo')->create_item($video, ['title' => 'Linked']);
        $DB->update_record('interactivevideo_items', (object) [
            'id' => $item->id,
            'content' => '<p>Go to @@ANNOID#' . $item->id . '@@</p>',
            'char1' => '{mention}@@UID#' . $outsider->id . '{/mention}',
        ]);
        $this->assertNull($DB->get_field('interactivevideo_items', 'text2', ['id' => $item->id]), 'the fixture has a NULL text');

        $target = $generator->create_course();
        $restored = $this->restore_into($this->backup_course_with_users((int) $course->id), (int) $target->id);
        $new = $DB->get_record('interactivevideo_items', ['annotationid' => $restored->id, 'title' => 'Linked'], '*', MUST_EXIST);

        $this->assertSame('<p>Go to @@ANNOID#' . $new->id . '@@</p>', $new->content, 'control: a carried reference is re-keyed');
        $this->assertSame('{mention}@@UID#0{/mention}', $new->char1);
        $this->assertNull($new->text2, 'a NULL text became an empty string');
        $this->assertNull($new->advanced);
    }
}
