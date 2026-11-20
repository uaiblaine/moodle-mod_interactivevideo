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
require_once(__DIR__ . '/../../fixtures/video_upload_fixtures.php');

use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * The upload panel as the server renders it, and what the client module relies on the page to carry.
 *
 * There is no JavaScript harness for the page module (js/esm/tests covers its pure functions), so the contract
 * between the module and the page is read here: every string the module formats is sent with the page and exists
 * in English, the panel states the plugin's facts, and the old upload modal is opened by nothing.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(upload_page::class)]
#[CoversClass(upload_settings::class)]
#[CoversFunction('interactivevideo_output_fragment_upload_panel')]
final class upload_page_test extends \advanced_testcase {
    use video_upload_fixtures;

    /**
     * The plugin's root.
     *
     * @return string
     */
    private function root(): string {
        return dirname(__DIR__, 3);
    }

    /**
     * Every string js/esm/src/video_upload.ts reads from M.str is in upload_page::STRINGS, which lists nothing
     * else, and every one exists in lang/en.
     *
     * @return void
     */
    public function test_the_strings_the_module_reads_are_sent(): void {
        $source = file_get_contents($this->root() . '/js/esm/src/video_upload.ts');
        preg_match_all("/\\bstr\\('([a-z0-9_]+)'/", $source, $matches);
        $used = array_values(array_unique($matches[1]));
        sort($used);
        $sent = upload_page::STRINGS;
        sort($sent);
        $this->assertNotEmpty($used);
        $this->assertSame($used, $sent);

        $manager = get_string_manager();
        foreach ($sent as $key) {
            $this->assertTrue($manager->string_exists($key, 'mod_interactivevideo'), "Missing string $key.");
        }
    }

    /**
     * The bitrate of a rule row, the value read and the standard's, carries its unit: the verdict holds bare kbps.
     *
     * @return void
     */
    public function test_the_bitrate_carries_its_unit(): void {
        $source = file_get_contents($this->root() . '/js/esm/src/video_upload.ts');
        $this->assertMatchesRegularExpression(
            "/rule === 'bitrate' && value !== '' \\? str\\('videobitratekbps', value\\)/",
            $source
        );
        $this->assertStringContainsString("this.withUnit(rule.rule, rule.actual)", $source);
        $this->assertStringContainsString("this.withUnit(rule.rule, rule.expected)", $source);
        $this->assertSame('1177 kbps', get_string('videobitratekbps', 'mod_interactivevideo', 1177));
    }

    /**
     * In the activity form the panel sits in the field column of a form row; in the flexbook dialogue it does not.
     *
     * @return void
     */
    public function test_the_form_row_layout(): void {
        $this->resetAfterTest();
        $row = upload_page::render(7, true);
        $this->assertMatchesRegularExpression(
            '/class="col-md-3 col-form-label[^"]*"><\/div>\s*<div class="col-md-9 felement">/',
            $row
        );
        $this->assertStringContainsString('data-region="interactivevideo-upload"', $row);
        $alone = upload_page::render(7);
        $this->assertStringContainsString('data-region="interactivevideo-upload"', $alone);
        $this->assertStringNotContainsString('col-md-9', $alone);
    }

    /**
     * The panel states the size limit and the retention, and the formats only while a rule is on.
     *
     * @return void
     */
    public function test_the_panel_states_the_facts(): void {
        $this->resetAfterTest();
        set_config('videomaxbytes', 52428800, 'mod_interactivevideo');
        set_config('uploadretentiondays', 5, 'mod_interactivevideo');

        $context = upload_page::context(7);
        $this->assertSame(7, $context['courseid']);
        $this->assertSame(52428800, $context['maxbytes']);
        $this->assertSame(display_size(52428800), $context['maxsize']);
        $this->assertSame(5, $context['retentiondays']);
        $this->assertFalse($context['rulesactive'], 'every rule ships off');
        $this->assertSame((new \moodle_url('/mod/interactivevideo/videopresets.php'))->out(false), $context['presetsurl']);
        $this->assertSame('https://handbrake.fr/downloads.php', $context['handbrakeurl']);
        $this->assertStringNotContainsString(
            get_string('uploadpanel_handbrakehelp', 'mod_interactivevideo'),
            upload_page::render(7),
            'the HandBrake line is for a site with a rule on'
        );

        self::set_rule_mode('bitrate', rule_set::MODE_INFORMATIVE);
        $context = upload_page::context(7);
        $this->assertTrue($context['rulesactive']);
        $this->assertSame('720p30, 720p60, 1080p30, 1080p60', $context['formats']);

        $html = upload_page::render(7);
        $this->assertStringContainsString('data-region="interactivevideo-upload"', $html);
        $size = get_string('uploadpanel_factsize', 'mod_interactivevideo', display_size(52428800));
        $this->assertStringContainsString($size, $html);
        $this->assertStringContainsString(get_string('uploadpanel_factretention', 'mod_interactivevideo', 5), $html);
        $this->assertStringContainsString('data-presetsurl="' . s($context['presetsurl']) . '"', $html);
        $this->assertStringContainsString(get_string('uploadpanel_handbrakehelp', 'mod_interactivevideo'), $html);
    }

    /**
     * The conversion in the browser is on unless the site setting is an explicit '0', as a default-on checkbox
     * reads, and the page carries it.
     *
     * @return void
     */
    public function test_the_browser_conversion_setting(): void {
        $this->resetAfterTest();
        unset_config('browserconvert', 'mod_interactivevideo');
        $this->assertTrue(upload_settings::browser_convert(), 'on when never saved');
        $this->assertTrue(upload_page::context(7)['browserconvert']);
        $this->assertStringContainsString('data-browserconvert="1"', upload_page::render(7));

        set_config('browserconvert', '1', 'mod_interactivevideo');
        $this->assertTrue(upload_settings::browser_convert());

        set_config('browserconvert', '0', 'mod_interactivevideo');
        $this->assertFalse(upload_settings::browser_convert(), 'an explicit 0 turns it off');
        $this->assertFalse(upload_page::context(7)['browserconvert']);
        $this->assertStringContainsString('data-browserconvert="0"', upload_page::render(7));
    }

    /**
     * The page carries the accepted-format rows the conversion plans with, in the rule set's order and with its
     * indexes, as js/esm/src/upload_logic.ts reads them, the H.264 profiles included.
     *
     * @return void
     */
    public function test_the_page_carries_the_rows(): void {
        $this->resetAfterTest();
        $values = rule_set::defaults()->to_array();
        $values['rows'][1]['name'] = 'HD & fast';
        $values['rows'][1]['videocodecs'] = ['h264', 'hevc'];
        $values['rows'][2]['videoprofiles'] = ['main'];
        rule_set::from_array($values)->save();

        $context = upload_page::context(7);
        $rows = json_decode($context['rowsjson'], true);
        $this->assertCount(4, $rows);
        $this->assertSame([0, 1, 2, 3], array_column($rows, 'index'));
        $this->assertSame([
            'index' => 0,
            'name' => '720p30',
            'label' => '720p30',
            'maxlongside' => 1280,
            'maxshortside' => 720,
            'maxfps' => 30,
            'maxbitrate' => 2700,
            'maxaudiochannels' => 2,
            'containers' => ['mp4'],
            'videocodecs' => ['h264'],
            'audiocodecs' => ['aac-lc'],
            'videoprofiles' => ['baseline', 'main', 'high'],
        ], $rows[0]);
        $this->assertSame('HD & fast', $rows[1]['name'], 'the stored name, which the preset address takes');
        $this->assertSame(['h264', 'hevc'], $rows[1]['videocodecs']);
        $this->assertSame(6200, $rows[3]['maxbitrate']);
        $this->assertSame(['main'], $rows[2]['videoprofiles'], 'the profiles the encoder may be asked for');

        $html = upload_page::render(7);
        $this->assertStringContainsString('data-rows="' . s($context['rowsjson']) . '"', $html);
        $this->assertStringContainsString('data-region="convertoffer"', $html);
    }

    /**
     * The flexbook editor's fragment renders the panel for who may add an interactive video in the course only.
     *
     * @return void
     */
    public function test_the_fragment_needs_addinstance(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $student = $generator->create_and_enrol($course, 'student');
        $context = \context_course::instance($course->id);

        $this->setUser($teacher);
        $html = interactivevideo_output_fragment_upload_panel(['context' => $context]);
        $this->assertStringContainsString('data-courseid="' . $course->id . '"', $html);

        $this->setUser($student);
        $this->expectException(\required_capability_exception::class);
        interactivevideo_output_fragment_upload_panel(['context' => $context]);
    }

    /**
     * The panel carries the form it is in for start_upload: the course module and the section the page gives it, and
     * from the flexbook editor's fragment the module of the page's context; a course page's fragment names none.
     *
     * @return void
     */
    public function test_the_panel_carries_its_origin(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);

        $html = upload_page::render((int) $course->id, true, 42, 3);
        $this->assertStringContainsString('data-cmid="42" data-section="3"', $html);
        $html = upload_page::render((int) $course->id);
        $this->assertStringContainsString('data-cmid="0" data-section="-1"', $html);

        $this->setUser($teacher);
        $html = interactivevideo_output_fragment_upload_panel(['context' => \context_module::instance($video->cmid)]);
        $this->assertStringContainsString('data-cmid="' . $video->cmid . '"', $html);
        $html = interactivevideo_output_fragment_upload_panel(['context' => \context_course::instance($course->id)]);
        $this->assertStringContainsString('data-cmid="0"', $html);
    }

    /**
     * The old upload dialogues are gone: every video goes through the resumable upload, and a dynamic form
     * nothing opens would still accept a video into a draft from any request that names it.
     *
     * @return void
     */
    public function test_the_old_upload_modal_is_not_opened(): void {
        $this->assertFalse(class_exists(\mod_interactivevideo\form\video_upload_form::class));
        $this->assertFalse(class_exists(\mod_interactivevideo\form\flexbook_upload::class));
        $sources = array_merge(glob($this->root() . '/amd/src/*.js'), glob($this->root() . '/amd/build/*.min.js'));
        $this->assertNotEmpty($sources);
        foreach ($sources as $file) {
            $this->assertStringNotContainsString('video_upload_form', file_get_contents($file), basename($file));
            $this->assertStringNotContainsString('form\\\\flexbook_upload', file_get_contents($file), basename($file));
        }
        foreach (['mod_form.js', 'fbmain.js'] as $module) {
            $this->assertStringContainsString(
                'core/esm!@moodle/lms/mod_interactivevideo/video_upload',
                file_get_contents($this->root() . '/amd/build/' . str_replace('.js', '.min.js', $module)),
                "$module is not rebuilt with the upload panel"
            );
        }
    }
}
