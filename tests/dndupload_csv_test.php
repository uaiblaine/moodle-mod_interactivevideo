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

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');

/**
 * A list of videos dropped on a course page as CSV, run through the handler to the activities it creates.
 *
 * The course has defaults, which is the path every column of the row is read on without a missing one
 * raising a warning; PHPUnit fails a test on a warning, so a read of an undefined name fails here too.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_dndupload_handle')]
#[CoversFunction('interactivevideo_dndupload_csv_columns')]
final class dndupload_csv_test extends \advanced_testcase {
    /** @var string The columns every row of these lists carries. */
    const HEADER = 'videourl,type,name,endtime,completion,completionpercentage,grade,gradepass,showdescription,'
        . 'displayasstartscreen';

    /** @var \stdClass The course. */
    private $course;

    /**
     * A course with defaults, as a teacher who drops the list.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');

        $this->course = $this->getDataGenerator()->create_course();
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $this->course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'completion' => 0,
            'completionpercentage' => 0,
            'extendedcompletion' => '',
            'displayoptions' => json_encode(['usecustomposterimage' => 0, 'darkmode' => 1]),
        ]);
    }

    /**
     * Run the handler as core's drag-and-drop does: on a course module it created in the section.
     *
     * @param string $csv The list.
     * @param int $section The section number the list was dropped on.
     * @return array The created instances, oldest first.
     */
    private function drop(string $csv, int $section = 0): array {
        global $DB;
        [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'interactivevideo', $section);
        $data->coursemodule = $data->id = add_course_module($data);
        $uploadinfo = (object) ['course' => $this->course, 'coursemodule' => $data->coursemodule, 'draftitemid' => 0];

        $this->assertNotEmpty(interactivevideo_dndupload_handle($uploadinfo, $csv));
        return array_values($DB->get_records('interactivevideo', ['course' => $this->course->id], 'id'));
    }

    /**
     * A column the list does not define never reaches the activity; a defined one does.
     *
     * The early html5video branch leaves posterimage alone, so a posterimage column would be stored as
     * written. The name column is the control. Change that must make it fail: copy every header onto the
     * row again.
     *
     * @return void
     */
    public function test_unknown_columns_are_dropped(): void {
        $csv = self::HEADER . ",posterimage,bogus\n"
            . "https://example.com/media/lesson.mp4,html5video,Lesson one,60,0,0,0,0,0,0,https://example.com/x.png,y\n";

        [$instance] = $this->drop($csv);

        $this->assertSame('Lesson one', $instance->name, 'control: a defined column is stored');
        $this->assertEmpty($instance->posterimage, 'a column the list does not define was stored');
        $this->assertNotContains('posterimage', interactivevideo_dndupload_csv_columns());
        $this->assertContains('darkmode', interactivevideo_dndupload_csv_columns(), 'a display option may be set');
    }

    /**
     * Replace the course's default display options.
     *
     * @param array $options The display options.
     * @return void
     */
    private function set_course_display_options(array $options): void {
        global $DB;
        $DB->set_field('interactivevideo_settings', 'displayoptions', json_encode($options), ['courseid' => $this->course->id]);
        \cache::make('mod_interactivevideo', 'interactivevideo_settings')->delete($this->course->id);
    }

    /**
     * A Bunny Stream link keeps the list's end time when the provider reports no duration, and is cut to the
     * duration it reports, without a warning either way.
     *
     * Change that must make it fail: compare the end time with an undefined $duration again, which raises a
     * warning and empties every end time.
     *
     * @return void
     */
    public function test_a_bunny_link_takes_the_duration_the_provider_reports(): void {
        set_config('videosources', 'bunnystream', 'mod_interactivevideo');
        $row = "https://iframe.mediadelivery.net/embed/123/abc-def,,,60,0,0,0,0,0,0\n";
        // Taken from the end of the list, so the first row's answer is pushed last.
        \curl::mock_response(json_encode([
            'title' => 'Bunny long',
            'thumbnail_url' => 'https://example.com/b.jpg',
            'duration' => 30,
        ]));
        \curl::mock_response(json_encode(['title' => 'Bunny lesson', 'thumbnail_url' => 'https://example.com/a.jpg']));

        [$first, $second] = $this->drop(self::HEADER . "\n" . $row . $row);

        $this->assertSame('bunnystream', $first->type);
        $this->assertSame('Bunny lesson', $first->name, 'control: the provider answered');
        $this->assertSame('https://example.com/a.jpg', $first->posterimage);
        $this->assertEquals(60, $first->endtime, 'an end time was dropped for a duration nobody reported');
        $this->assertSame('Bunny long', $second->name);
        $this->assertEquals(30, $second->endtime, 'the end time runs past the reported duration');
    }

    /**
     * The grade completion rule follows the course default's "use grade", not its "view".
     *
     * Defaults with view on and no "use grade" leave the rule off; with "use grade" on, the rule is set on
     * both the first activity of the list and the ones created after it. Change that must make it fail: read
     * completionusegrade after testing completionview again, which also raises a warning here.
     *
     * @return void
     */
    public function test_the_grade_rule_follows_use_grade(): void {
        global $DB;
        $row = "https://example.com/media/a.mp4,html5video,A,60,0,0,0,0,0,0\n";

        $this->set_course_display_options(['usecustomposterimage' => 0, 'completionview' => 1]);
        [$first] = $this->drop(self::HEADER . "\n" . $row);
        $cm = get_coursemodule_from_instance('interactivevideo', $first->id, 0, false, MUST_EXIST);
        $this->assertNull($cm->completiongradeitemnumber, 'view alone set the grade rule');

        $this->set_course_display_options(['usecustomposterimage' => 0, 'completionusegrade' => 1]);
        $created = $this->drop(self::HEADER . "\n" . $row . str_replace(',A,', ',B,', $row));
        $this->assertCount(3, $created);
        foreach (array_slice($created, 1) as $instance) {
            $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
            $this->assertSame('0', (string) $cm->completiongradeitemnumber, "{$instance->name}: the grade rule is set");
        }
    }

    /**
     * Every activity of a list dropped on a hidden section is hidden, the later ones as well as the first.
     *
     * The section's visibility is read once for the list, and the course cache is cleared by core as each
     * activity is placed, not rebuilt by the handler for every row.
     *
     * @return void
     */
    public function test_a_list_on_a_hidden_section(): void {
        global $DB;
        $DB->set_field('course_sections', 'visible', 0, ['course' => $this->course->id, 'section' => 1]);
        rebuild_course_cache($this->course->id, true);
        $row = "https://example.com/media/a.mp4,html5video,A,60,0,0,0,0,0,0\n";

        $created = $this->drop(self::HEADER . "\n" . $row . str_replace(',A,', ',B,', $row), 1);

        $this->assertCount(2, $created);
        foreach ($created as $instance) {
            $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, true, MUST_EXIST);
            $this->assertEquals(0, $cm->visible, "{$instance->name} is visible in a hidden section");
            $this->assertEquals(1, $cm->visibleold, "{$instance->name} would not reappear with its section");
            $this->assertEquals(1, $cm->sectionnum);
        }

        $body = $this->handler_source();
        $this->assertStringNotContainsString('rebuild_course_cache(', $body, 'the handler rebuilds the course cache');
        $this->assertLessThan(
            strpos($body, 'foreach ($videoinfo as $video) {'),
            strpos($body, '->get_section_info($sectionid)->visible'),
            'the section visibility is read for every row'
        );
    }

    /**
     * The end screen's draft item id is an integer, never the boolean an `|| 0` makes of it.
     *
     * Structural: the drop flow submits no end screen draft, where the boolean happens to work.
     *
     * @return void
     */
    public function test_the_end_screen_draft_id_is_an_integer(): void {
        $body = $this->handler_source();
        $this->assertStringContainsString(
            "\$draftitemid = (int) file_get_submitted_draft_itemid('endscreentext');",
            $body
        );
        $this->assertDoesNotMatchRegularExpression('/file_get_submitted_draft_itemid\([^)]*\)\s*\|\|/', $body);
    }

    /**
     * The source of interactivevideo_dndupload_handle().
     *
     * @return string
     */
    private function handler_source(): string {
        $source = file_get_contents(__DIR__ . '/../lib.php');
        $start = strpos($source, 'function interactivevideo_dndupload_handle(');
        $this->assertNotFalse($start, 'the handler has been renamed; this test needs updating');
        $end = strpos($source, "\nfunction ", $start);
        return $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
    }
}
