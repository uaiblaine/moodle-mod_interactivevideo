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

/**
 * The player and the poster read only files, never the directory entry a file area keeps once it is empty.
 *
 * Saving an empty draft leaves the area with its "/." entry alone, and get_area_files() returns directories unless it
 * is told not to: the address built from that entry names no file.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_displayinline
 */
final class empty_area_files_test extends \advanced_testcase {
    /**
     * The card of an activity whose poster area holds only its directory entry draws the generated image.
     *
     * The control is the same activity once the area holds a picture, whose address the card then carries.
     *
     * @return void
     */
    public function test_an_empty_poster_area_gives_no_address(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'usecustomposterimage' => 1,
            'displayinline' => 1,
            'showposterimage' => 1,
        ]);
        $contextid = \context_module::instance($instance->cmid)->id;
        $PAGE->set_url('/course/view.php', ['id' => $course->id]);
        $PAGE->set_course($course);
        $PAGE->add_body_class('format-topics');
        $fs = get_file_storage();
        $fs->delete_area_files($contextid, 'mod_interactivevideo', 'posterimage');
        $fs->create_directory($contextid, 'mod_interactivevideo', 'posterimage', 0, '/');
        $this->assertCount(
            1,
            $fs->get_area_files($contextid, 'mod_interactivevideo', 'posterimage', 0),
            'precondition: the area holds its directory entry'
        );
        $address = '/' . $contextid . '/mod_interactivevideo/posterimage/0/';
        $card = function () use ($course, $instance): string {
            // The course page's own route: the view callback sets the card as the module's content.
            get_fast_modinfo(0, 0, true);
            return (string) get_fast_modinfo($course->id)->get_cm($instance->cmid)->get_formatted_content(['noclean' => true]);
        };

        $this->assertStringNotContainsString($address, $card());

        $fs->create_file_from_string([
            'contextid' => $contextid,
            'component' => 'mod_interactivevideo',
            'filearea' => 'posterimage',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'poster.png',
        ], 'poster bytes');
        $this->assertStringContainsString($address . 'poster.png', $card(), 'control: the picture is drawn');
    }

    /**
     * Every read of an activity's video or poster area leaves the directory entries out.
     *
     * The pages that read them end the request, so the calls are read from the source: each one that names either
     * area passes false as its includedirs argument.
     *
     * @return void
     */
    public function test_every_read_of_the_video_and_poster_areas_leaves_directories_out(): void {
        $root = dirname(__DIR__);
        $files = array_merge(glob($root . '/*.php'), glob($root . '/classes/*.php'), glob($root . '/classes/*/*.php'));
        $calls = [];
        foreach ($files as $file) {
            preg_match_all(
                "~->get_area_files\(\s*[^;]*?'mod_interactivevideo',\s*'(?:video|posterimage)',[^;]*;~",
                file_get_contents($file),
                $matches
            );
            foreach ($matches[0] as $call) {
                $name = substr($file, strlen($root) + 1);
                $calls[$name] = ($calls[$name] ?? 0) + 1;
                $this->assertMatchesRegularExpression('~,\s*false\s*,?\s*\);$~', $call, $name);
            }
        }
        $this->assertSame(2, $calls['view.php'] ?? 0, 'control: the player and the poster of the activity page are read');
        $this->assertArrayHasKey('interactions.php', $calls, 'control: the editor is read');
    }
}
