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
require_once($CFG->dirroot . '/course/modlib.php');

/**
 * The video address and the poster an activity stores are absolute http(s) addresses, whichever door wrote them.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_add_instance')]
#[CoversFunction('interactivevideo_update_instance')]
#[CoversFunction('interactivevideo_get_coursemodule_info')]
final class untrusted_urls_test extends \advanced_testcase {
    /**
     * The activity form's validation reports an address that is not http(s) and accepts one that is.
     *
     * Change that must make it fail: drop the external_url check from mod_form::validation().
     *
     * @return void
     */
    public function test_the_form_refuses_an_address_that_is_not_http(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 1);
        $PAGE = new \moodle_page();
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $course->id, 'section' => 1]);
        $form = new \mod_interactivevideo_mod_form($data, 1, null, $course);
        $submitted = fn(string $url): array => [
            'grade' => 0,
            'gradepass' => 0,
            'source' => 'url',
            'video' => 0,
            'videourl' => $url,
            'type' => 'yt',
            'starttime' => 0,
            'endtime' => 0,
            'startassist' => '00:00:00',
            'endassist' => '00:00:00',
            'usecustomposterimage' => 0,
        ];

        $refused = ['javascript:alert(1)', ' JaVaScRiPt:alert(1)', 'data:text/html;base64,PHNjcmlwdD4=', '//example.com/a.mp4'];
        foreach ($refused as $url) {
            $errors = $form->validation($submitted($url), []);
            $this->assertSame(get_string('videourlnothttp', 'mod_interactivevideo'), $errors['videourl'] ?? null, $url);
        }
        $this->assertArrayNotHasKey(
            'videourl',
            $form->validation($submitted('https://www.youtube.com/watch?v=dQw4w9WgXcQ'), []),
            'control: an https address passes'
        );
        $this->assertSame(
            get_string('novideourl', 'mod_interactivevideo'),
            $form->validation($submitted(''), [])['videourl'] ?? null,
            'control: an empty address keeps its own message'
        );
    }

    /**
     * Saving an activity cleans the address and the poster even when the form's validation was skipped.
     *
     * Change that must make it fail: drop the cleaning from interactivevideo_add_instance().
     *
     * @return void
     */
    public function test_a_saved_activity_keeps_only_http_addresses(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');

        $bad = $generator->create_instance([
            'course' => $course->id,
            'videourl' => 'javascript:alert(1)',
            'posterimage' => 'data:text/html;base64,PHNjcmlwdD4=',
        ]);
        $good = $generator->create_instance([
            'course' => $course->id,
            'videourl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'posterimage' => 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
        ]);

        $this->assertSame('', $DB->get_field('interactivevideo', 'videourl', ['id' => $bad->id]));
        $this->assertSame('', $DB->get_field('interactivevideo', 'posterimage', ['id' => $bad->id]));
        $this->assertSame(
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            $DB->get_field('interactivevideo', 'videourl', ['id' => $good->id]),
            'control: an https address is stored'
        );
        $this->assertSame(
            'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            $DB->get_field('interactivevideo', 'posterimage', ['id' => $good->id])
        );
    }

    /**
     * Updating an activity cleans the same two columns before the record is written.
     *
     * Structural: the update runs behind the form, with data PHPUnit cannot assemble without the editor.
     *
     * Change that must make it fail: drop the cleaning from interactivevideo_update_instance().
     *
     * @return void
     */
    public function test_the_update_cleans_before_it_writes(): void {
        $source = file_get_contents(__DIR__ . '/../lib.php');
        $start = strpos($source, 'function interactivevideo_update_instance(');
        $this->assertNotFalse($start);
        $end = strpos($source, "\nfunction ", $start + 10);
        $body = substr($source, $start, $end - $start);
        $clean = strpos($body, 'external_url::clean((string) $moduleinstance->$urlfield)');
        $write = strpos($body, "\$DB->update_record('interactivevideo', \$moduleinstance);");
        $this->assertNotFalse($clean, 'the update does not clean the addresses');
        $this->assertNotFalse($write);
        $this->assertLessThan($write, $clean, 'the addresses are cleaned after the record is written');
        $this->assertStringContainsString("['videourl', 'posterimage']", $body);
    }

    /**
     * The course and manage pages never hand out a stored address that is not http(s).
     *
     * A row written before the check, or restored from a backup that predates it, still holds whatever it held.
     *
     * Change that must make it fail: put the stored columns into customdata as they are.
     *
     * @return void
     */
    public function test_the_page_data_leaves_out_a_stored_address_that_is_not_http(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $bad = $generator->create_instance(['course' => $course->id]);
        $good = $generator->create_instance([
            'course' => $course->id,
            'posterimage' => 'https://example.com/poster.jpg',
        ]);
        $DB->set_field('interactivevideo', 'videourl', 'javascript:alert(1)', ['id' => $bad->id]);
        $DB->set_field('interactivevideo', 'posterimage', 'javascript:alert(2)', ['id' => $bad->id]);
        rebuild_course_cache($course->id, true);

        $modinfo = get_fast_modinfo($course);
        $this->assertSame('', $modinfo->get_cm($bad->cmid)->customdata['videourl']);
        $this->assertSame('', $modinfo->get_cm($bad->cmid)->customdata['posterimage']);
        $this->assertSame('https://example.com/poster.jpg', $modinfo->get_cm($good->cmid)->customdata['posterimage'], 'control');
        $this->assertNotSame('', $modinfo->get_cm($good->cmid)->customdata['videourl'], 'control');
    }
}
