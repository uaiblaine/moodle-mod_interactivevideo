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

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/../../fixtures/fake_ffprobe.php');
require_once(__DIR__ . '/../../fixtures/pt_br_language.php');

use mod_interactivevideo\form\video_report_filter_form;
use mod_interactivevideo\output\video_report_table;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\pt_br_language;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * The query of the report of activity videos outside the standard (docs/video-upload-pipeline.md, 3.5).
 *
 * The activity videos are put in their file area directly, as a restore or an import puts them, and measured
 * through probe_store as the finalisation and the measuring task record them; the report reads only those.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(video_report::class)]
#[CoversClass(probe_store::class)]
#[CoversClass(video_report_filter_form::class)]
#[CoversClass(video_report_table::class)]
#[CoversFunction('mod_interactivevideo_myprofile_navigation')]
final class video_report_test extends \advanced_testcase {
    /** @var int Bytes of a 10-minute video at 9800 kbps: over every default row's bitrate ceiling. */
    const HEAVY = 735000000;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The teacher who uploaded the videos. */
    private $uploader;

    /**
     * A course and an uploader, the bitrate rule informative and the video codec rule required.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course();
        $this->uploader = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher', [
            'email' => 'uploader@example.com',
        ]);
        self::save_modes(['bitrate' => rule_set::MODE_INFORMATIVE, 'videocodec' => rule_set::MODE_REQUIRED]);
    }

    /**
     * Save the default rows with the given modes, every other rule off.
     *
     * @param array $modes Rule => mode.
     * @return void
     */
    private static function save_modes(array $modes): void {
        $values = rule_set::defaults()->to_array();
        $values['modes'] = array_merge($values['modes'], $modes);
        rule_set::from_array($values)->save();
    }

    /**
     * An activity, with a file of the given bytes in its video area when bytes are given.
     *
     * @param \stdClass $course The course.
     * @param string|null $bytes The video's bytes, or null for an activity with no uploaded video.
     * @return \stdClass The activity, with cmid.
     */
    private function activity(\stdClass $course, ?string $bytes): \stdClass {
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        if ($bytes !== null) {
            get_file_storage()->create_file_from_string([
                'contextid' => \context_module::instance($instance->cmid)->id,
                'component' => 'mod_interactivevideo',
                'filearea' => 'video',
                'itemid' => 0,
                'filepath' => '/',
                'filename' => 'lesson.mp4',
                'userid' => $this->uploader->id,
                'author' => fullname($this->uploader),
            ], $bytes);
        }
        return $instance;
    }

    /**
     * Record a measurement for some bytes under the rules in force.
     *
     * @param string $bytes The video's bytes.
     * @param array $overrides Measurement fields that differ from the standard 720p30 file.
     * @return void
     */
    private static function measure(string $bytes, array $overrides = []): void {
        $measurement = fake_ffprobe::measurement($overrides);
        probe_store::record(
            sha1($bytes),
            $measurement,
            evaluator::evaluate($measurement, rule_set::load(), upload_settings::max_bytes())
        );
    }

    /**
     * The report's rows as activity id => status, under the rules in force.
     *
     * @param video_report $report The report.
     * @return array
     */
    private static function statuses(video_report $report): array {
        $rules = rule_set::load();
        $statuses = [];
        foreach ($report->get_rows() as $row) {
            $statuses[(int) $row->instanceid] = video_report::status(
                video_report::current_verdict($row, $rules, upload_settings::max_bytes())
            );
        }
        ksort($statuses);
        return $statuses;
    }

    /**
     * A warning, a block, a reject and two videos never measured are listed; a pass and an activity with no
     * uploaded video are not.
     *
     * @return void
     */
    public function test_the_videos_outside_the_standard_are_listed(): void {
        $warn = $this->activity($this->course, 'heavy bytes');
        self::measure('heavy bytes', ['size' => self::HEAVY]);
        $block = $this->activity($this->course, 'hevc bytes');
        self::measure('hevc bytes', ['videocodec' => 'hevc']);
        $reject = $this->activity($this->course, 'huge bytes');
        self::measure('huge bytes', ['size' => upload_settings::max_bytes() + 1]);
        $pass = $this->activity($this->course, 'standard bytes');
        self::measure('standard bytes');
        $unmeasured = $this->activity($this->course, 'old bytes');
        $unreadable = $this->activity($this->course, 'unreadable bytes');
        probe_store::record_error(sha1('unreadable bytes'));
        $this->activity($this->course, null);

        $report = new video_report(\context_system::instance());

        $expected = [
            (int) $warn->id => verdict::WARN,
            (int) $block->id => verdict::BLOCK,
            (int) $reject->id => verdict::REJECT,
            (int) $unmeasured->id => video_report::NOT_MEASURED,
            (int) $unreadable->id => video_report::NOT_MEASURED,
        ];
        ksort($expected);
        $this->assertSame($expected, self::statuses($report));
        $this->assertSame(5, $report->count());
        $this->assertArrayNotHasKey((int) $pass->id, self::statuses($report), 'a video in the standard is not listed');

        $rows = [];
        foreach ($report->get_rows() as $row) {
            $rows[(int) $row->instanceid] = $row;
        }
        $this->assertSame(['The file could not be read for measuring.'], video_report::violation_lines(null, true));
        $lines = video_report::violation_lines(
            video_report::current_verdict($rows[(int) $warn->id], rule_set::load(), upload_settings::max_bytes())
        );
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('9800 kbps', $lines[0], 'the bitrate carries its unit');
        $this->assertStringContainsString(rule_set::mode_label(rule_set::MODE_INFORMATIVE), $lines[0]);
        $this->assertSame('10:00', video_report::clock(video_report::duration($rows[(int) $warn->id])));
        $this->assertNull(video_report::duration($rows[(int) $unmeasured->id]));
    }

    /**
     * The violations column reads in the viewer's language: the values, the rule, the mode and the unit.
     *
     * @return void
     */
    public function test_the_violation_lines_read_in_the_viewers_language(): void {
        $this->resetAfterTest();
        pt_br_language::activate();
        $stored = [
            [
                'rule' => 'indexfirst', 'mode' => rule_set::MODE_REQUIRED, 'passed' => false,
                'actual' => 'no', 'expected' => 'yes',
            ],
            [
                'rule' => 'videoformat', 'mode' => rule_set::MODE_INFORMATIVE, 'passed' => false,
                'actual' => 'high 10-bit 4:2:0', 'expected' => 'baseline,main,high up to 8-bit 4:2:0',
            ],
            [
                'rule' => 'bitrate', 'mode' => rule_set::MODE_INFORMATIVE, 'passed' => false,
                'actual' => '9800', 'expected' => '2700',
            ],
        ];
        $verdict = new verdict(['outcome' => verdict::BLOCK, 'rules' => $stored]);

        $lines = video_report::violation_lines($verdict);

        $this->assertCount(3, $lines);
        $this->assertStringContainsString(': Não; padrão Sim', $lines[0]);
        $this->assertStringContainsString('High 10 bits 4:2:0; padrão Baseline, Main, High até 8 bits 4:2:0', $lines[1]);
        $this->assertStringContainsString('9800 kbps', $lines[2]);
        $this->assertSame($stored, $verdict->rules, 'the stored verdict keeps its English tokens');
    }

    /**
     * The status filter keeps one status, and "not measured" both a missing row and an error row.
     *
     * @return void
     */
    public function test_the_status_filter(): void {
        $warn = $this->activity($this->course, 'heavy bytes');
        self::measure('heavy bytes', ['size' => self::HEAVY]);
        $block = $this->activity($this->course, 'hevc bytes');
        self::measure('hevc bytes', ['videocodec' => 'hevc']);
        $unmeasured = $this->activity($this->course, 'old bytes');
        $unreadable = $this->activity($this->course, 'unreadable bytes');
        probe_store::record_error(sha1('unreadable bytes'));
        $context = \context_system::instance();

        $this->assertSame([(int) $block->id], array_keys(self::statuses(new video_report($context, 0, verdict::BLOCK))));
        $this->assertSame([(int) $warn->id], array_keys(self::statuses(new video_report($context, 0, verdict::WARN))));
        $this->assertSame([], array_keys(self::statuses(new video_report($context, 0, verdict::REJECT))));
        $notmeasured = array_keys(self::statuses(new video_report($context, 0, video_report::NOT_MEASURED)));
        $this->assertEqualsCanonicalizing([(int) $unmeasured->id, (int) $unreadable->id], $notmeasured);
        $this->assertSame(2, (new video_report($context, 0, video_report::NOT_MEASURED))->count());
    }

    /**
     * A change of rules moves a video in and out of the report once the re-evaluation has run, and a row the task
     * has not reached yet already shows the new verdict.
     *
     * @return void
     */
    public function test_a_rule_change_moves_a_video_in_or_out(): void {
        $heavy = $this->activity($this->course, 'heavy bytes');
        self::measure('heavy bytes', ['size' => self::HEAVY]);
        $hevc = $this->activity($this->course, 'hevc bytes');
        self::measure('hevc bytes', ['videocodec' => 'hevc']);
        $context = \context_system::instance();
        $this->assertSame([(int) $heavy->id, (int) $hevc->id], array_keys(self::statuses(new video_report($context))));

        // The bitrate rule goes off, the codec rule becomes informative: before the task runs, the stale rows are
        // judged on read, so the heavy video, a pass now, is already out.
        self::save_modes(['bitrate' => rule_set::MODE_OFF, 'videocodec' => rule_set::MODE_INFORMATIVE]);
        $this->assertSame(
            [(int) $hevc->id => verdict::WARN],
            self::statuses(new video_report($context)),
            'evaluated on read before the task'
        );

        reevaluation::run();
        $this->assertSame([(int) $hevc->id => verdict::WARN], self::statuses(new video_report($context)), 'the pass went out');

        // The bitrate rule comes back, required: the heavy video comes back in, blocked.
        self::save_modes(['bitrate' => rule_set::MODE_REQUIRED]);
        reevaluation::run();
        $this->assertSame(
            [(int) $heavy->id => verdict::BLOCK],
            self::statuses(new video_report($context, 0, verdict::BLOCK)),
            'the heavy video came back in'
        );
    }

    /**
     * A video that passed under the old rules and warns under the new ones is listed, in the default view and under
     * the warning filter, before the re-evaluation has reached it; not under the block filter.
     *
     * @return void
     */
    public function test_a_stale_pass_that_now_warns_is_listed_before_the_task(): void {
        global $DB;
        self::save_modes(['bitrate' => rule_set::MODE_OFF, 'videocodec' => rule_set::MODE_OFF]);
        $heavy = $this->activity($this->course, 'heavy bytes');
        self::measure('heavy bytes', ['size' => self::HEAVY]);
        $context = \context_system::instance();
        $this->assertSame([], self::statuses(new video_report($context)), 'a pass under the rules it was judged by');

        self::save_modes(['bitrate' => rule_set::MODE_INFORMATIVE]);
        $this->assertSame(verdict::PASS, $DB->get_field(probe_store::TABLE, 'outcome', ['contenthash' => sha1('heavy bytes')]));

        $this->assertSame([(int) $heavy->id => verdict::WARN], self::statuses(new video_report($context)));
        $this->assertSame([(int) $heavy->id => verdict::WARN], self::statuses(new video_report($context, 0, verdict::WARN)));
        $this->assertSame([], self::statuses(new video_report($context, 0, verdict::BLOCK)), 'a candidate that does not match');
    }

    /**
     * The filters post with the session key and come back as the two URL parameters, nothing else.
     *
     * @return void
     */
    public function test_the_filters_redirect_to_a_plain_url(): void {
        video_report_filter_form::mock_submit(['courseid' => $this->course->id, 'outcome' => verdict::WARN]);
        $form = new video_report_filter_form(new \moodle_url('/mod/interactivevideo/videoreport.php'));
        $data = $form->get_data();

        $this->assertNotNull($data, 'a submission with the session key is accepted');
        $this->assertSame(
            ['courseid' => (int) $this->course->id, 'outcome' => verdict::WARN],
            video_report_filter_form::filter_params($data)
        );
        $this->assertSame([], video_report_filter_form::filter_params((object) ['courseid' => SITEID, 'outcome' => 'pass']));
    }

    /**
     * A manager without moodle/site:config opens the report and finds it on their profile; a teacher does neither.
     *
     * @return void
     */
    public function test_a_manager_opens_it_and_a_teacher_cannot(): void {
        global $DB;
        $system = \context_system::instance();
        $manager = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->role_assign($DB->get_field('role', 'id', ['shortname' => 'manager']), $manager->id, $system->id);

        $this->setUser($manager);
        $this->assertFalse(has_capability('moodle/site:config', $system), 'the manager does not administer the site');
        $this->assertSame((int) $system->id, (int) video_report::require_viewer()->id);
        $tree = new \core_user\output\myprofile\tree();
        mod_interactivevideo_myprofile_navigation($tree, $manager, true, null);
        $this->assertArrayHasKey('mod_interactivevideo_videoreport', $tree->nodes);

        $this->setUser($this->uploader);
        $tree = new \core_user\output\myprofile\tree();
        mod_interactivevideo_myprofile_navigation($tree, $this->uploader, true, null);
        $this->assertArrayNotHasKey('mod_interactivevideo_videoreport', $tree->nodes);
        $this->expectException(\required_capability_exception::class);
        video_report::require_viewer();
    }

    /**
     * An HTML download escapes a cell; a CSV download keeps the text as it is.
     *
     * @return void
     */
    public function test_html_downloads_escape_the_cells(): void {
        global $DB;
        $DB->set_field('user', 'firstname', '<b>Bold</b>', ['id' => $this->uploader->id]);
        $this->activity($this->course, 'old bytes');
        $report = new video_report(\context_system::instance());
        $rows = $report->get_rows();
        $row = reset($rows);
        $url = new \moodle_url('/mod/interactivevideo/videoreport.php');

        $html = new video_report_table($report, $url);
        ob_start();
        $html->is_downloading('html', 'videos', 'Videos');
        ob_end_clean();
        $cell = $html->col_uploader(clone $row);
        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt;', $cell);
        $this->assertStringNotContainsString('<b>', $cell);

        $csv = new video_report_table($report, $url);
        ob_start();
        $csv->is_downloading('csv', 'videos', 'Videos');
        ob_end_clean();
        $this->assertStringContainsString('<b>Bold</b>', $csv->col_uploader(clone $row));
    }

    /**
     * The origin column says "Converted in the browser" for bytes the uploader's browser converted, and nothing for
     * the rest, on the page and in a download (P4).
     *
     * @return void
     */
    public function test_the_origin_column(): void {
        $converted = $this->activity($this->course, 'converted bytes');
        self::measure('converted bytes', ['size' => self::HEAVY]);
        probe_store::record_origin(sha1('converted bytes'), probe_store::ORIGIN_BROWSER);
        $plain = $this->activity($this->course, 'heavy bytes');
        self::measure('heavy bytes', ['size' => self::HEAVY]);

        $report = new video_report(\context_system::instance());
        $rows = [];
        foreach ($report->get_rows() as $row) {
            $rows[(int) $row->instanceid] = $row;
        }
        $label = get_string('videoreport_origin_browser', 'mod_interactivevideo');
        $this->assertSame('Converted in the browser', $label);
        $this->assertSame($label, video_report::origin_label($rows[(int) $converted->id]));
        $this->assertSame('', video_report::origin_label($rows[(int) $plain->id]));

        $table = new video_report_table($report, new \moodle_url('/mod/interactivevideo/videoreport.php'));
        $this->assertArrayHasKey('origin', $table->columns);
        $this->assertContains(get_string('videoreport_origin', 'mod_interactivevideo'), $table->headers);
        $this->assertSame($label, $table->col_origin(clone $rows[(int) $converted->id]));
        $this->assertSame('', $table->col_origin(clone $rows[(int) $plain->id]));
    }

    /**
     * The course filter keeps that course's videos.
     *
     * @return void
     */
    public function test_the_course_filter(): void {
        $other = $this->getDataGenerator()->create_course();
        $here = $this->activity($this->course, 'old bytes');
        $there = $this->activity($other, 'other old bytes');
        $context = \context_system::instance();

        $this->assertSame([(int) $here->id], array_keys(self::statuses(new video_report($context, (int) $this->course->id))));
        $this->assertSame([(int) $there->id], array_keys(self::statuses(new video_report($context, (int) $other->id))));
        $this->assertEqualsCanonicalizing(
            [(int) $here->id, (int) $there->id],
            array_keys(self::statuses(new video_report($context)))
        );
    }

    /**
     * The uploader's identity fields follow the viewer's moodle/site:viewuseridentity; without a live account the
     * file's author text stands in.
     *
     * @return void
     */
    public function test_the_uploader_follows_the_viewers_permissions(): void {
        global $CFG;
        $CFG->showuseridentity = 'email';
        $this->activity($this->course, 'old bytes');
        $system = \context_system::instance();
        $generator = $this->getDataGenerator();
        $reportrole = $generator->create_role();
        assign_capability('mod/interactivevideo:viewvideoreport', CAP_ALLOW, $reportrole, $system->id);
        $identityrole = $generator->create_role();
        assign_capability('moodle/site:viewuseridentity', CAP_ALLOW, $identityrole, $system->id);
        $reader = $generator->create_user();
        $generator->role_assign($reportrole, $reader->id, $system->id);
        $identityreader = $generator->create_user();
        $generator->role_assign($reportrole, $identityreader->id, $system->id);
        $generator->role_assign($identityrole, $identityreader->id, $system->id);

        $this->setUser($identityreader);
        $report = new video_report($system);
        $this->assertSame(['email'], $report->identity_fields());
        $rows = array_values($report->get_rows());
        $this->assertSame('uploader@example.com', $rows[0]->email);
        $this->assertSame(fullname($this->uploader), $report->uploader_name($rows[0]));

        // The control: the same report for a viewer without the identity capability.
        $this->setUser($reader);
        $report = new video_report($system);
        $this->assertSame([], $report->identity_fields());
        $rows = array_values($report->get_rows());
        $this->assertObjectNotHasProperty('email', $rows[0]);
        $this->assertSame(fullname($this->uploader), $report->uploader_name($rows[0]));

        // A deleted uploader leaves the file's author text.
        $author = fullname($this->uploader);
        delete_user($this->uploader);
        $rows = array_values((new video_report($system))->get_rows());
        $this->assertEmpty($rows[0]->uploaderid);
        $this->assertSame($author, (new video_report($system))->uploader_name($rows[0]));
    }

    /**
     * An acknowledgement of the video in its course is reported; one of another video is not.
     *
     * @return void
     */
    public function test_the_acknowledgement_is_reported(): void {
        global $DB;
        $acked = $this->activity($this->course, 'heavy bytes');
        self::measure('heavy bytes', ['size' => self::HEAVY]);
        $notacked = $this->activity($this->course, 'other heavy bytes');
        self::measure('other heavy bytes', ['size' => self::HEAVY]);
        $DB->insert_record('interactivevideo_videoack', (object) [
            'userid' => $this->uploader->id,
            'contextid' => \context_course::instance($this->course->id)->id,
            'contenthash' => sha1('heavy bytes'),
            'violations' => '[]',
            'acktext' => 'I choose to upload it as it is.',
            'timecreated' => time(),
        ]);

        $acknowledged = [];
        foreach ((new video_report(\context_system::instance()))->get_rows() as $row) {
            $acknowledged[(int) $row->instanceid] = (int) $row->acknowledged;
        }
        $this->assertSame(1, $acknowledged[(int) $acked->id]);
        $this->assertSame(0, $acknowledged[(int) $notacked->id]);
    }

    /**
     * The bitrate unit string, which the upload panel uses too.
     *
     * @return void
     */
    public function test_the_kbps_string(): void {
        $this->assertSame('1177 kbps', get_string('videobitratekbps', 'mod_interactivevideo', '1177'));
        $this->assertSame('1:02:03', video_report::clock(3723));
        $this->assertSame('10:00.8', video_report::clock(600.8, true));
    }
}
