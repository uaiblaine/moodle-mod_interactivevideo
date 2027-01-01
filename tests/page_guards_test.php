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
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Guards on three page scripts: the player's preview mode, the editor's video file, the course list.
 *
 * Each decision lives in a helper that is tested here, and each page is checked to use it, since a
 * page script cannot be run from a unit test.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_util::resolve_preview
 * @covers     \interactivevideo_util::manage_list_items
 * @covers     \mod_interactivevideo\report_helper::validate_access
 */
final class page_guards_test extends \advanced_testcase {
    /**
     * Read a page script of this plugin.
     *
     * @param string $name The file name, relative to the plugin root.
     * @return string
     */
    private function source(string $name): string {
        $source = file_get_contents(__DIR__ . '/../' . $name);
        $this->assertNotFalse($source, "Could not read {$name}");
        return $source;
    }

    /**
     * Preview is granted to staff who edit, manage or read reports, and to nobody else.
     *
     * The learner's refusal is the finding: preview skips the view event, view completion and the
     * saving of progress, so a learner adding preview=1 to the address opted out of all three. Each
     * staff capability is held alone by its own role, so one cannot be standing in for another.
     *
     * @return void
     */
    public function test_preview_needs_the_edit_capability(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $context = \context_module::instance($instance->cmid);

        $this->setUser($generator->create_and_enrol($course, 'editingteacher'));
        $this->assertTrue(\interactivevideo_util::resolve_preview(true, $context), 'control: an editor previews');
        $this->assertFalse(\interactivevideo_util::resolve_preview(false, $context), 'an editor not asking does not');

        foreach (['edit', 'manage', 'viewreport'] as $capability) {
            $shortname = 'only' . $capability;
            $roleid = $generator->create_role(['shortname' => $shortname]);
            assign_capability('mod/interactivevideo:' . $capability, CAP_ALLOW, $roleid, \context_system::instance()->id);
            $user = $generator->create_and_enrol($course, $shortname);
            $this->setUser($user);
            $this->assertTrue(
                \interactivevideo_util::resolve_preview(true, $context),
                "a holder of only {$capability} previews"
            );
            $this->assertFalse(\interactivevideo_util::resolve_preview(false, $context));
        }

        $this->setUser($generator->create_and_enrol($course, 'student'));
        $this->assertFalse(\interactivevideo_util::resolve_preview(true, $context));
    }

    /**
     * view.php decides preview once, through the helper, after the login and before the view event.
     *
     * @return void
     */
    public function test_view_decides_preview_before_the_view_event(): void {
        $view = $this->source('view.php');

        $decided = strpos($view, '$preview = interactivevideo_util::resolve_preview($previewrequested, $modulecontext);');
        $this->assertNotFalse($decided, 'view.php must take preview from resolve_preview()');
        $this->assertGreaterThan(strpos($view, 'require_login($course, true, $cm);'), $decided);
        $this->assertLessThan(
            strpos($view, '\\mod_interactivevideo\\event\\course_module_viewed::create('),
            $decided,
            'preview is decided before the view event'
        );
        // Nothing else assigns the variable, so no use of it can reach the raw request.
        $this->assertSame(1, preg_match_all('/\$preview\s*=[^=]/', $view));
    }

    /**
     * The report page asks for the login before the capability, so a visitor who may not enter the activity
     * meets core's login handling rather than a capability error.
     *
     * Outside the course and without the capability, the visitor fails both checks: which one answers shows
     * the order. Under PHPUnit the login's redirect to the enrolment page surfaces as redirecterrordetected.
     * The control is the course's teacher, who passes both.
     *
     * @return void
     */
    public function test_the_report_asks_for_the_login_first(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);

        $this->setUser($generator->create_and_enrol($course, 'editingteacher'));
        \mod_interactivevideo\report_helper::validate_access('mod_interactivevideo', $context, $course, $cm);

        $this->setUser($generator->create_user());
        try {
            \mod_interactivevideo\report_helper::validate_access('mod_interactivevideo', $context, $course, $cm);
            $this->fail('a visitor outside the course reached the report');
        } catch (\required_capability_exception $e) {
            $this->fail('the capability was checked before the login');
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode);
        }
    }

    /**
     * The editor page refuses to dereference a video file that is not there.
     *
     * Structural: interactions.php is a page script. What it pins is that the empty-area check sits
     * between reading the area and the first method call on the file.
     *
     * @return void
     */
    public function test_interactions_checks_the_video_file_before_using_it(): void {
        $source = $this->source('interactions.php');

        $read = strpos($source, '$file = reset($files);');
        $guard = strpos($source, 'if (!$file) {');
        $use = strpos($source, '$file->get_contextid()');
        $this->assertNotFalse($read);
        $this->assertNotFalse($guard, 'interactions.php must check the file exists');
        $this->assertNotFalse($use);
        $this->assertTrue($read < $guard && $guard < $use, 'the check must come between reading the file and using it');
        $this->assertStringContainsString("get_string('novideourl', 'mod_interactivevideo')", $source);
    }

    /**
     * The course list carries an activity's interactions only for a viewer who may edit it.
     *
     * The viewer holds mod/interactivevideo:manage on the course, which is all the list asks for,
     * and is denied :edit on one of the two activities; the other is the control.
     *
     * @return void
     */
    public function test_the_course_list_withholds_interactions_the_viewer_cannot_edit(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $course = $generator->create_course();
        $editable = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $locked = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $plugingenerator->create_item($editable);
        $plugingenerator->create_item($locked);

        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('mod/interactivevideo:edit', CAP_PROHIBIT, $roleid, \context_module::instance($locked->cmid)->id);
        $this->setUser($teacher);

        $modinfo = get_fast_modinfo($course);
        foreach ([$editable, $locked] as $instance) {
            $cm = $modinfo->get_cm($instance->cmid);
            $items = array_values(\interactivevideo_util::get_cached_items($cm->instance));
            $this->assertNotEmpty($items, 'fixture: the activity has interactions');
            $listed = \interactivevideo_util::manage_list_items($cm, $items);
            if ($instance === $editable) {
                $this->assertSame($items, $listed, 'control: the editable activity lists its interactions');
            } else {
                $this->assertSame([], $listed);
            }
        }

        $this->assertStringContainsString(
            "\$item['items'] = interactivevideo_util::manage_list_items(\$cm, \$items);",
            $this->source('manage.php')
        );
    }

    /**
     * view.php takes a forced theme only by the name of an installed theme, and only through url_theme.
     *
     * Structural: view.php is a page script. Change that must make it fail: read forcetheme as text again.
     *
     * @return void
     */
    public function test_view_reads_the_forced_theme_as_a_theme_name(): void {
        $view = $this->source('view.php');

        $this->assertStringContainsString("\$ft = optional_param('forcetheme', '', PARAM_THEME);", $view);
        $this->assertSame(1, preg_match_all("/optional_param\\('forcetheme'/", $view), 'forcetheme is read once');
        // Whether the URL may choose the theme at all is url_theme's decision (tests/local/url_theme_test.php).
        $this->assertStringContainsString('\mod_interactivevideo\local\url_theme::page_theme($ft, ', $view);
        $this->assertSame(2, preg_match_all('/\$ft\b/', $view), 'the requested theme is assigned once and read only by url_theme');
        $this->assertSame('', clean_param('../../evil', PARAM_THEME), 'control: a path is not a theme name');
        $this->assertSame('boost', clean_param('boost', PARAM_THEME), 'control: an installed theme is');
    }

    /**
     * The interaction editor and the report force the activity's theme only through url_theme, the editor only after its
     * capability check.
     *
     * Structural: interactions.php is a page script. Change that must make it fail: force the stored name as it is, or
     * move the editor's force_theme() back above the check.
     *
     * @return void
     */
    public function test_the_editor_and_the_report_force_only_an_installed_theme(): void {
        $rule = "\\mod_interactivevideo\\local\\url_theme::page_theme('', ";
        foreach (['interactions.php', 'classes/report_helper.php'] as $path) {
            $source = $this->source($path);
            $this->assertSame(1, substr_count($source, $rule), $path);
            $this->assertSame(1, substr_count($source, '->force_theme('), $path . ': control, the theme is forced once');
            $this->assertStringContainsString('->force_theme($theme)', $source, $path);
        }
        $editor = $this->source('interactions.php');
        $this->assertLessThan(
            strpos($editor, '->force_theme('),
            strpos($editor, "has_capability('mod/interactivevideo:edit', \$modulecontext)"),
            'the theme is forced before the visitor is known to be allowed here'
        );
    }
}
