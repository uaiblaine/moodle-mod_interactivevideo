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
 * @covers     \interactivevideo_dndupload_handle
 * @covers     \interactivevideo_dndupload_csv_columns
 */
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
     * @return array The created instances, oldest first.
     */
    private function drop(string $csv): array {
        global $DB;
        [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'interactivevideo', 0);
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
     * A row whose address is not an absolute http(s) URL creates nothing; an https one does.
     *
     * Change that must make it fail: accept any scheme FILTER_VALIDATE_URL accepts again.
     *
     * @return void
     */
    public function test_a_row_with_another_scheme_is_refused(): void {
        global $DB;
        $uploadinfo = (object) ['course' => $this->course, 'coursemodule' => 0, 'draftitemid' => 0];
        $urls = ['javascript:alert(1)', 'data:text/html;base64,PHNjcmlwdD4=', 'ftp://example.com/a.mp4', 'file:///a.mp4'];
        foreach ($urls as $url) {
            try {
                interactivevideo_dndupload_handle($uploadinfo, self::HEADER . "\n{$url},html5video,Bad,60,0,0,0,0,0,0\n");
                $this->fail("{$url}: the row was read as a video");
            } catch (\moodle_exception $e) {
                $this->assertSame('novalidvideoinfo', $e->errorcode, $url);
            }
            $this->assertSame(0, $DB->count_records('interactivevideo'), "{$url}: a row was created");
        }

        [$good] = $this->drop(self::HEADER . "\nhttps://example.com/media/a.mp4,html5video,Good,60,0,0,0,0,0,0\n");
        $this->assertSame('Good', $good->name, 'control: an https row is created');
        $this->assertSame('https://example.com/media/a.mp4', $good->videourl);
    }

    /**
     * A list without a type column is read on the early html5video path without an undefined property.
     *
     * @return void
     */
    public function test_a_list_without_a_type_column_is_read(): void {
        set_config('videosources', 'videolink', 'mod_interactivevideo');
        $csv = "videourl,name,endtime,completion,completionpercentage,grade,gradepass,showdescription,displayasstartscreen\n"
            . "https://example.com/media/a.mp4,Plain,60,0,0,0,0,0,0\n";

        [$instance] = $this->drop($csv);

        $this->assertSame('html5video', $instance->type);
        $this->assertSame('Plain', $instance->name);
    }

    /**
     * A poster a provider answers with is kept only as an http(s) address, whatever branch took it.
     *
     * Every row becomes an activity through interactivevideo_add_instance(), whose cleaning decides this.
     *
     * Change that must make it fail: drop the cleaning of the addresses in interactivevideo_add_instance().
     *
     * @return void
     */
    public function test_a_poster_from_a_provider_must_be_http(): void {
        set_config('videosources', 'dailymotion', 'mod_interactivevideo');
        $row = self::HEADER . "\nhttps://www.dailymotion.com/video/x8abc,,,60,0,0,0,0,0,0\n";
        $answer = ['title' => 'Good poster', 'thumbnail_720_url' => 'https://example.com/ok.jpg', 'duration' => 90];
        \curl::mock_response(json_encode($answer));
        $this->drop($row);
        \curl::mock_response(json_encode(['title' => 'Bad poster', 'thumbnail_720_url' => 'javascript:alert(1)'] + $answer));
        [$first, $second] = $this->drop($row);

        $this->assertSame('Good poster', $first->name);
        $this->assertSame('https://example.com/ok.jpg', $first->posterimage, 'control: an http poster is kept');
        $this->assertSame('Bad poster', $second->name);
        $this->assertSame('', $second->posterimage, 'a javascript: poster was stored');
    }

    /**
     * A list of more than 200 rows is refused before any row is read; 200 are not.
     *
     * The control rows are not addresses, so the list passes the cap and fails on holding nothing valid, which is a
     * different refusal and creates nothing either.
     *
     * Change that must make it fail: remove the cap, or count after the provider lookups.
     *
     * @return void
     */
    public function test_a_list_is_capped_at_two_hundred_rows(): void {
        global $DB;
        $uploadinfo = (object) ['course' => $this->course, 'coursemodule' => 0, 'draftitemid' => 0];
        $before = $DB->count_records('course_modules', ['course' => $this->course->id]);

        $control = self::HEADER . "\n" . str_repeat("not an address,,x,60,0,0,0,0,0,0\n", 200);
        try {
            interactivevideo_dndupload_handle($uploadinfo, $control);
            $this->fail('A list without an address was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('novalidvideoinfo', $e->errorcode, 'control: 200 rows pass the cap');
        }

        $toomany = self::HEADER . "\n" . str_repeat("https://example.com/media/a.mp4,html5video,A,60,0,0,0,0,0,0\n", 201);
        try {
            interactivevideo_dndupload_handle($uploadinfo, $toomany);
            $this->fail('A list of 201 rows was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('dnduploadtoomanyrows', $e->errorcode);
        }
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $this->course->id]));
        $this->assertSame(0, $DB->count_records('interactivevideo'));
    }

    /**
     * The provider lookups encode the address they put into a query.
     *
     * @return void
     */
    public function test_lookups_encode_the_address_they_send(): void {
        $body = $this->handler_source();
        $this->assertStringContainsString("'https://fast.wistia.com/oembed?url=' . rawurlencode(\$video->videourl)", $body);
        $this->assertStringContainsString("'https://soundcloud.com/oembed?url=' . rawurlencode(\$video->videourl)", $body);
        $this->assertStringContainsString("'https://www.youtube.com/oembed?url=' . urlencode(", $body);
    }

    /**
     * A Dailymotion address keeps only its id: a path, query or fragment after it never reaches the lookup or the stored link.
     *
     * Change that must make it fail: capture [^_]+ again in the Dailymotion expression of the handler.
     *
     * @return void
     */
    public function test_a_dailymotion_link_keeps_only_its_id(): void {
        set_config('videosources', 'dailymotion', 'mod_interactivevideo');
        $reply = json_encode(['title' => 'Daily', 'thumbnail_720_url' => 'https://example.com/d.jpg', 'duration' => 30]);
        \curl::mock_response($reply);
        $this->drop(self::HEADER . "\nhttps://www.dailymotion.com/video/x8abc/../../user/x?y=1#z,,,0,0,0,0,0,0,0\n");
        \curl::mock_response($reply);
        [$first, $second] = $this->drop(self::HEADER . "\nhttps://dai.ly/k3uOm6Zw7_slug,,,0,0,0,0,0,0,0\n");

        $this->assertSame(
            'https://www.dailymotion.com/video/k3uOm6Zw7',
            $second->videourl,
            'control: the id ends at the underscore'
        );
        $this->assertSame('https://www.dailymotion.com/video/x8abc', $first->videourl);
        $this->assertSame('dailymotion', $first->type);
    }

    /**
     * The source of interactivevideo_dndupload_read_list().
     *
     * @return string
     */
    private function handler_source(): string {
        $source = file_get_contents(__DIR__ . '/../lib.php');
        $start = strpos($source, 'function interactivevideo_dndupload_read_list(');
        $this->assertNotFalse($start, 'the handler has been renamed; this test needs updating');
        $end = strpos($source, "\nfunction ", $start);
        return $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
    }
}
