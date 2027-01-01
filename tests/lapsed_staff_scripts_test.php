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

use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;
use mod_interactivevideo\tests\fixtures\runs_entry_scripts;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once(__DIR__ . '/fixtures/lapsed_staff_fixtures.php');
require_once(__DIR__ . '/fixtures/runs_entry_scripts.php');

/**
 * The entry scripts refuse a teacher whose own enrolment lapsed, in a course with password-less guest access.
 *
 * Each script is run for real, from its first line: ajax.php and the iframe type's ajax.php once per staff action, and
 * the pages. Every refusal starts from the convenient facts answering yes (the capability, can_access_course()) and ends
 * with the stored rows unchanged; its control is the same request answered once the enrolment is active again. The other
 * readers a staff action serves or refuses (a manager with no enrolment, a learner, a guest) run the same actions.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\coursestaff
 * @covers     \mod_interactivevideo\local\course_entry
 * @covers     \interactivevideo_util::require_user_access
 */
final class lapsed_staff_scripts_test extends \advanced_testcase {
    use lapsed_staff_fixtures;
    use runs_entry_scripts;

    /** @var string The authoring capability of an activity. */
    private const EDIT = 'mod/interactivevideo:edit';

    /** @var string[] The tables a staff action of ajax.php writes. */
    private const TABLES = [
        'interactivevideo', 'interactivevideo_items', 'interactivevideo_completion', 'interactivevideo_log',
        'interactivevideo_defaults',
    ];

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass Its interactive video. */
    private $video;

    /** @var \stdClass Another course, whose interactive video an import takes its interaction from. */
    private $source;

    /** @var array What each placeholder of a request stands for. */
    private $ids;

    /**
     * A course with one interactive video, one interaction, a learner's progress and log, and a saved default.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $generator->enable_bundled_contenttypes();
        $this->course = $this->getDataGenerator()->create_course();
        $this->video = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $item = $generator->create_item($this->video);
        $this->source = $this->getDataGenerator()->create_course();
        $sourceitem = $generator->create_item(
            $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->source->id])
        );
        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $record = $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $this->video->id,
            'userid' => $learner->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'completeditems' => json_encode([(string) $item->id]),
            'completiondetails' => json_encode([json_encode(['id' => $item->id, 'xp' => 10])]),
            'completionpercentage' => 100,
            'xp' => 10,
        ]);
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $learner->id,
            'cmid' => $this->video->id,
            'annotationid' => $item->id,
            'completionid' => $record,
            'text1' => 'the learner answer',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $this->setAdminUser();
        \interactivevideo_util::save_defaults_for_course([['type' => 'richtext', 'xp' => 5]], (int) $this->course->id);
        $this->setUser(null);

        $this->ids = [
            '{course}' => $this->course->id,
            '{coursecontext}' => \context_course::instance($this->course->id)->id,
            '{cm}' => $this->video->cmid,
            '{context}' => \context_module::instance($this->video->cmid)->id,
            '{video}' => $this->video->id,
            '{item}' => $item->id,
            '{sourceitem}' => $sourceitem->id,
            '{learner}' => $learner->id,
            '{record}' => $record,
        ];
    }

    /**
     * Every action of ajax.php that decides on a staff capability, with the request its client sends.
     *
     * The third value is how the request ends for an active teacher: 'allowed', or 'missingparam' for the two lookups
     * that would go on to ask a provider, whose next parameter is left out so that the test sends no request. The
     * fourth says that the accepted request changes the stored rows.
     *
     * @return array [string action, array parameters, string answer to an active teacher, bool writes]
     */
    public static function staff_actions(): array {
        $item = json_encode([['id' => '{sourceitem}', 'title' => 'Copied', 'timestamp' => 2, 'xp' => 1]]);
        $defaults = json_encode([['type' => 'richtext', 'xp' => 99]]);
        return [
            'get_item' => ['get_item', ['id' => '{item}'], 'allowed', false],
            'copy_item' => ['copy_item', ['id' => '{item}', 'timestamp' => 3], 'allowed', true],
            'delete_item' => ['delete_item', ['id' => '{item}'], 'allowed', true],
            'quick_edit_field' => [
                'quick_edit_field',
                ['id' => '{item}', 'field' => 'title', 'value' => 'Renamed'],
                'allowed',
                true,
            ],
            'import_annotations' => ['import_annotations', ['tocm' => '{video}', 'annotations' => $item], 'allowed', true],
            'download_annotations' => ['download_annotations', ['cmid' => '{cm}', 'annotations' => '[]'], 'allowed', false],
            'update_ivitems_cache' => ['update_ivitems_cache', ['cmid' => '{video}'], 'allowed', false],
            'get_report_data_by_group' => [
                'get_report_data_by_group',
                ['cmid' => '{video}', 'groupid' => 0],
                'allowed',
                false,
            ],
            'delete_progress_by_id' => ['delete_progress_by_id', ['recordid' => '{record}'], 'allowed', true],
            'delete_progress_by_ids' => ['delete_progress_by_ids', ['completionids' => '{record}'], 'allowed', true],
            'delete_completion_data' => [
                'delete_completion_data',
                ['id' => '{record}', 'itemid' => '{item}'],
                'allowed',
                true,
            ],
            'override_completion_xp' => [
                'override_completion_xp',
                ['id' => '{record}', 'itemid' => '{item}', 'xp' => 3],
                'allowed',
                true,
            ],
            'get_progress of a learner' => [
                'get_progress',
                ['id' => '{video}', 'uid' => '{learner}', 'previewmode' => 0],
                'allowed',
                false,
            ],
            'get_log of a learner' => [
                'get_log',
                ['annotationid' => '{item}', 'userid' => '{learner}'],
                'allowed',
                false,
            ],
            'save_log of a learner' => [
                'save_log',
                ['annotationid' => '{item}', 'userid' => '{learner}', 'data' => '{"text1":"changed"}', 'replaceexisting' => 1],
                'allowed',
                true,
            ],
            'get_cm_completion of a learner' => [
                'get_cm_completion',
                ['cmid' => '{cm}', 'userid' => '{learner}'],
                'allowed',
                false,
            ],
            'update_watchedpoint of a learner' => [
                'update_watchedpoint',
                ['completionid' => '{record}', 'watchedpoint' => 7],
                'allowed',
                true,
            ],
            'get_cm_by_courseid' => ['get_cm_by_courseid', ['courseid' => '{course}'], 'allowed', false],
            'set_defaults' => ['set_defaults', ['courseid' => '{course}', 'defaults' => $defaults], 'allowed', true],
            'delete_default' => ['delete_default', ['courseid' => '{course}', 'type' => 'richtext'], 'allowed', true],
            'get_from_url for a new activity' => [
                'get_from_url',
                ['contextid' => '{coursecontext}'],
                'missingparam',
                false,
            ],
            'get_vdocipher for a new activity' => [
                'get_vdocipher',
                ['contextid' => '{coursecontext}', 'videoid' => 'abc123'],
                'missingparam',
                false,
            ],
            'get_vdocipher for another video' => ['get_vdocipher', ['videoid' => 'abc123'], 'missingparam', false],
        ];
    }

    /**
     * Send a request to ajax.php, its placeholders replaced by the fixture's ids.
     *
     * @param string $action The action.
     * @param array $params The parameters, without the action; the context is the activity's unless they name one.
     * @return array [string answer, string output]
     */
    private function ajax(string $action, array $params): array {
        $params = array_map(fn($value) => strtr((string) $value, $this->ids), $params);
        $answer = $this->run_script('ajax.php', ['action' => $action] + $params + ['contextid' => $this->ids['{context}']]);
        if ($action === 'get_report_data_by_group') {
            // Its helper narrows the page's context to the course, which core reports to developers only.
            $this->resetDebugging();
        }
        return $answer;
    }

    /**
     * Everything the staff actions write, as stored.
     *
     * @return string
     */
    private function stored(): string {
        global $DB;
        return json_encode(array_map(fn($table) => $DB->get_records($table, null, 'id'), self::TABLES));
    }

    /**
     * A staff action of ajax.php refuses a lapsed teacher and changes nothing; active again, it answers them.
     *
     * Changes that must make it fail: the action deciding on the capability alone.
     *
     * @dataProvider staff_actions
     * @param string $action The action.
     * @param array $params Its parameters.
     * @param string $accepted How the request ends for an active teacher.
     * @param bool $writes Whether the accepted request changes the stored rows.
     * @return void
     */
    public function test_a_staff_action_refuses_a_lapsed_teacher(
        string $action,
        array $params,
        string $accepted,
        bool $writes
    ): void {
        $teacher = $this->lapsed_teacher($this->course, self::EDIT, \context_module::instance($this->video->cmid));
        // Active in the source of the import, so that only the course the action writes to can refuse them.
        $this->getDataGenerator()->enrol_user($teacher->id, $this->source->id, 'editingteacher');
        $before = $this->stored();

        $this->assertSame(['requireloginerror', ''], $this->ajax($action, $params));
        $this->assertSame($before, $this->stored(), 'the refused request wrote');

        $this->reactivate($teacher, $this->course);
        $this->assertSame($accepted, $this->ajax($action, $params)[0], 'the control: the same teacher, active again');
        $this->assertSame($writes, $before !== $this->stored(), 'the control changes the rows, or only reads them');
    }

    /**
     * A staff action answers a manager of the category who is not enrolled, and refuses a learner and a guest as before.
     *
     * Changes that must make it fail: the rule asking for an enrolment, or standing in for the capability.
     *
     * @dataProvider staff_actions
     * @param string $action The action.
     * @param array $params Its parameters.
     * @param string $accepted How the request ends for a reader it serves.
     * @return void
     */
    public function test_a_staff_action_keeps_its_other_readers(string $action, array $params, string $accepted): void {
        global $DB;
        $this->open_guest_access($this->course);
        $before = $this->stored();

        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $this->assertSame(['nopermissions', ''], $this->ajax($action, $params), 'a learner lacks the capability');
        $this->setGuestUser();
        $this->assertSame(['nopermissions', ''], $this->ajax($action, $params), 'so does the guest the course admits');
        $this->assertSame($before, $this->stored());

        $manager = $this->getDataGenerator()->create_user();
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($managerrole, $manager->id, \context_coursecat::instance((int) $this->course->category)->id);
        $this->setUser($manager);
        $this->assertSame($accepted, $this->ajax($action, $params)[0]);
    }

    /**
     * get_items gives a lapsed teacher the learner's list, and an active one the stored rows.
     *
     * A learner is never sent an interaction whose type no enabled content type declares, and an editor is, so that
     * row tells the two lists apart. Changes that must make it fail: the projection asking the capability alone.
     *
     * @return void
     */
    public function test_get_items_projects_the_rows_for_a_lapsed_teacher(): void {
        $undeclared = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($this->video, ['type' => 'nolongerinstalled']);
        $ids = fn() => array_map('intval', array_column(json_decode($this->ajax('get_items', ['id' => '{video}'])[1], true), 'id'));
        $teacher = $this->lapsed_teacher($this->course, self::EDIT, \context_module::instance($this->video->cmid));

        $this->assertSame([(int) $this->ids['{item}']], $ids());

        $this->reactivate($teacher, $this->course);
        $this->assertEqualsCanonicalizing([(int) $this->ids['{item}'], (int) $undeclared->id], $ids());
    }

    /**
     * A lapsed teacher is told no other learner's logs, and an active one is.
     *
     * Changes that must make it fail: resolve_log_userids() asking the capability alone.
     *
     * @return void
     */
    public function test_get_logs_answers_a_lapsed_teacher_with_their_own_only(): void {
        $request = ['annotationid' => '{item}', 'userids' => '{learner}'];
        $teacher = $this->lapsed_teacher($this->course, 'mod/interactivevideo:viewreport');

        $this->assertSame(['allowed', '[]'], $this->ajax('get_logs_by_userids', $request));

        $this->reactivate($teacher, $this->course);
        [$answer, $output] = $this->ajax('get_logs_by_userids', $request);
        $this->assertSame('allowed', $answer);
        $this->assertStringContainsString('the learner answer', $output);
    }

    /**
     * The player's report of the video's length does not move the window for a lapsed teacher.
     *
     * They are a viewer there, who may only fill an end that was never set. Changes that must make it fail:
     * store_video_window() asking the capability alone.
     *
     * @return void
     */
    public function test_update_videotime_keeps_the_window_from_a_lapsed_teacher(): void {
        global $DB;
        $DB->set_field('interactivevideo', 'endtime', 100, ['id' => $this->video->id]);
        $window = fn() => array_map('floatval', (array) $DB->get_record(
            'interactivevideo',
            ['id' => $this->video->id],
            'starttime, endtime',
            MUST_EXIST
        ));
        $before = $window();
        $teacher = $this->lapsed_teacher($this->course, self::EDIT, \context_module::instance($this->video->cmid));

        $this->assertSame('allowed', $this->ajax('update_videotime', ['id' => '{video}', 'start' => 5, 'end' => 50])[0]);
        $this->assertSame($before, $window());

        $this->reactivate($teacher, $this->course);
        $this->assertSame('allowed', $this->ajax('update_videotime', ['id' => '{video}', 'start' => 5, 'end' => 50])[0]);
        $this->assertSame(['starttime' => 5.0, 'endtime' => 50.0], $window());
    }

    /**
     * A lapsed teacher who asks get_progress for preview is given their stored progress, not the session's.
     *
     * Changes that must make it fail: the preview flag asking the capability alone.
     *
     * @return void
     */
    public function test_get_progress_grants_no_preview_to_a_lapsed_teacher(): void {
        $teacher = $this->lapsed_teacher($this->course, self::EDIT, \context_module::instance($this->video->cmid));
        $progress = fn() => json_decode(
            $this->ajax('get_progress', ['id' => '{video}', 'uid' => $teacher->id, 'previewmode' => 1])[1]
        );

        $this->assertObjectNotHasProperty('completionid', $progress(), 'only the session copy carries completionid');

        $this->reactivate($teacher, $this->course);
        $this->assertObjectHasProperty('completionid', $progress());
    }

    /**
     * The content type list is answered for an activity its reader enters, and for nothing else.
     *
     * Learners ask it, so the capability is theirs too; what it refuses is a context that is no activity's, and an
     * activity the reader may not open. Changes that must make it fail: the list answered on the posted context alone.
     *
     * @return void
     */
    public function test_the_content_type_list_enters_the_activity(): void {
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $this->assertSame('allowed', $this->ajax('get_all_contenttypes', [])[0], 'the control: a learner of the activity');
        $this->assertSame('invalidcontext', $this->ajax('get_all_contenttypes', ['contextid' => '{coursecontext}'])[0]);

        // Core sends the reader of a hidden activity back to the course, which PHPUnit reports as a redirect.
        set_coursemodule_visible($this->video->cmid, 0);
        $this->assertSame('redirecterrordetected', $this->ajax('get_all_contenttypes', [])[0], 'a hidden activity');
    }

    /**
     * The iframe type's lookups refuse a lapsed teacher in the activity and in the course they name.
     *
     * Changes that must make it fail: the script deciding on the capability alone.
     *
     * @return void
     */
    public function test_the_iframe_lookups_refuse_a_lapsed_teacher(): void {
        $teacher = $this->lapsed_teacher($this->course, self::EDIT, \context_module::instance($this->video->cmid));
        $ask = fn(string $context) => $this->run_script(
            'plugins/iframe/ajax.php',
            ['action' => 'getproviders', 'contextid' => $this->ids[$context]]
        );

        $this->assertSame(['requireloginerror', ''], $ask('{context}'));
        $this->assertSame(['requireloginerror', ''], $ask('{coursecontext}'));

        $this->reactivate($teacher, $this->course);
        foreach (['{context}', '{coursecontext}'] as $context) {
            [$answer, $output] = $ask($context);
            $this->assertSame('allowed', $answer);
            $this->assertStringContainsString('provider_name', $output);
        }
    }

    /**
     * The staff pages, with the request that opens each and how they refuse and answer.
     *
     * The editor sends whoever may not edit back to the course, which PHPUnit reports as a redirect. The export's
     * control is asked with a wrong session key, the check after the capability, so that no file is sent.
     *
     * @return array [string script, array parameters, string capability, string refusal, string answer to a teacher]
     */
    public static function staff_pages(): array {
        return [
            'manage' => [
                'manage.php', ['courseid' => '{course}'], 'mod/interactivevideo:manage', 'requireloginerror', 'allowed',
            ],
            'interactions' => ['interactions.php', ['id' => '{cm}'], self::EDIT, 'redirecterrordetected', 'allowed'],
            'report' => [
                'report.php', ['id' => '{cm}'], 'mod/interactivevideo:viewreport', 'requireloginerror', 'allowed',
            ],
            'report export' => [
                'report_export.php',
                ['id' => '{cm}', 'group' => '0', 'format' => 'csv', 'sesskey' => 'wrong'],
                'mod/interactivevideo:viewreport',
                'requireloginerror',
                'invalidsesskey',
            ],
        ];
    }

    /**
     * A staff page is not opened for a lapsed teacher, and prints nothing.
     *
     * Changes that must make it fail: the page deciding on the capability alone.
     *
     * @dataProvider staff_pages
     * @param string $script The page.
     * @param array $params Its parameters.
     * @param string $capability The capability it asks.
     * @param string $refused How it ends for the lapsed teacher.
     * @param string $accepted How it ends for the same teacher, active again.
     * @return void
     */
    public function test_a_staff_page_refuses_a_lapsed_teacher(
        string $script,
        array $params,
        string $capability,
        string $refused,
        string $accepted
    ): void {
        $teacher = $this->lapsed_teacher($this->course, $capability);
        $params = array_map(fn($value) => strtr($value, $this->ids), $params);

        $this->assertSame([$refused, ''], $this->run_script($script, $params));

        $this->reactivate($teacher, $this->course);
        $this->assertSame($accepted, $this->run_script($script, $params)[0]);
    }

    /**
     * The activity page is a learner's page for a lapsed teacher: no editor class, and no link to a staff page.
     *
     * Changes that must make it fail: either flag of view.php asking the capability alone.
     *
     * @return void
     */
    public function test_the_activity_page_shows_a_lapsed_teacher_no_staff_control(): void {
        global $DB, $PAGE;
        // The page's own navigation bar, which carries the staff links, is drawn in distraction free mode only.
        $options = json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $this->video->id]), true);
        $options['distractionfreemode'] = 1;
        $DB->set_field('interactivevideo', 'displayoptions', json_encode($options), ['id' => $this->video->id]);
        $teacher = $this->lapsed_teacher($this->course, self::EDIT, \context_module::instance($this->video->cmid));
        $staff = function () use (&$PAGE): array {
            [$answer, $output] = $this->run_script('view.php', ['id' => $this->video->cmid]);
            $this->assertSame('allowed', $answer);
            return [
                'body' => in_array('editorview', explode(' ', $PAGE->bodyclasses), true),
                'editor' => str_contains($output, '/mod/interactivevideo/interactions.php'),
                'report' => str_contains($output, '/mod/interactivevideo/report.php'),
                'settings' => str_contains($output, '/course/modedit.php'),
            ];
        };

        $this->assertSame(['body' => false, 'editor' => false, 'report' => false, 'settings' => false], $staff());

        $this->reactivate($teacher, $this->course);
        $this->assertSame(['body' => true, 'editor' => true, 'report' => true, 'settings' => true], $staff());
    }
}
