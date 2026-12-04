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

use mod_interactivevideo\local\editor_initial_data;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The payloads interactions.php embeds are what the ajax actions return, to the same user, escaped.
 *
 * The editor reads them instead of calling get_items and get_all_contenttypes, so they must carry exactly
 * what those actions answer to the same user and nothing more: the same functions, the same capability
 * check, and an encoding that no interaction can break out of.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\local\editor_initial_data::class)]
final class editor_initial_data_test extends \advanced_testcase {
    /**
     * A plugin file's contents.
     *
     * @param string $path Relative to the plugin root.
     * @return string
     */
    private function read(string $path): string {
        $source = file_get_contents(__DIR__ . '/../' . $path);
        $this->assertNotFalse($source, $path);
        return $source;
    }

    /**
     * The JSON inside one of the printed textareas, decoded.
     *
     * @param string $html What editor_initial_data::html() printed.
     * @param string $id The textarea's id.
     * @return mixed
     */
    private function payload(string $html, string $id) {
        $this->assertMatchesRegularExpression('~<textarea id="' . $id . '" style="display: none;">([^<]*)</textarea>~', $html);
        preg_match('~<textarea id="' . $id . '" style="display: none;">([^<]*)</textarea>~', $html, $match);
        return json_decode($match[1], true);
    }

    /**
     * An activity with two interactions and an editing teacher.
     *
     * @return array [stdClass $instance, \context_module $context, stdClass $teacher]
     */
    private function activity(): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $plugingenerator->create_item($instance, ['title' => 'First', 'timestamp' => 5.0, 'content' => '<p>One</p>']);
        $plugingenerator->create_item($instance, ['title' => 'Second', 'timestamp' => 9.0, 'content' => '<p>Two</p>']);
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        return [$instance, \context_module::instance($instance->cmid), $teacher];
    }

    /**
     * For an editor, the two payloads are the answers of get_items and of get_all_contenttypes without fromview.
     *
     * @return void
     */
    public function test_the_payloads_are_what_the_ajax_actions_return_to_an_editor(): void {
        $this->resetAfterTest();
        [$instance, $context, $teacher] = $this->activity();
        $this->setUser($teacher);

        $html = editor_initial_data::html(editor_initial_data::build((int) $instance->id, $context));

        // What ajax.php echoes for the two actions, decoded the way the browser decodes it.
        $items = json_decode(json_encode(\interactivevideo_util::get_items_for_viewer($instance->id, $context)), true);
        $types = json_decode(json_encode(\interactivevideo_util::get_all_activitytypes(0)), true);
        $this->assertSame($items, $this->payload($html, editor_initial_data::ITEMS_ID));
        $this->assertSame($types, $this->payload($html, editor_initial_data::CONTENTTYPES_ID));

        // An editor gets the rows whole, as the projection leaves them for :edit. Installed content types may
        // add rows of their own to a new activity, so only the fixture's two are named.
        $printed = array_column($this->payload($html, editor_initial_data::ITEMS_ID), 'content', 'title');
        $this->assertSame('<p>One</p>', $printed['First'] ?? null);
        $this->assertSame('<p>Two</p>', $printed['Second'] ?? null);
    }

    /**
     * The functions build() calls are the ones ajax.php answers the two actions with, behind the same check.
     *
     * Structural: ajax.php is a script. What it pins is that the two stay in step, so a change to one
     * action's answer reddens this rather than letting the page and the action disagree.
     *
     * @return void
     */
    public function test_the_ajax_actions_still_answer_with_the_same_functions(): void {
        $ajax = $this->read('ajax.php');
        $items = substr($ajax, strpos($ajax, "case 'get_items':"), 600);
        $this->assertStringContainsString("require_capability('mod/interactivevideo:view', \$modulecontext);", $items);
        $this->assertStringContainsString('json_encode(interactivevideo_util::get_items_for_viewer($id, $modulecontext))', $items);
        $types = substr($ajax, strpos($ajax, "case 'get_all_contenttypes':"), 1200);
        $this->assertStringContainsString("require_capability('mod/interactivevideo:view', \$context);", $types);
        $this->assertStringContainsString("get_all_activitytypes(optional_param('fromview', 0, PARAM_INT))", $types);

        // The editor's own fallback request sends no fromview, which is what build() mirrors with 0.
        $editor = $this->read('amd/src/editannotation.js');
        $request = substr($editor, strpos($editor, "action: 'get_all_contenttypes'"), 300);
        $this->assertStringNotContainsString('fromview', substr($request, 0, strpos($request, '}')));

        $class = $this->read('classes/local/editor_initial_data.php');
        $this->assertStringContainsString("has_capability('mod/interactivevideo:view', \$context)", $class);
        $this->assertStringContainsString('get_items_for_viewer($instanceid, $context)', $class);
        $this->assertStringContainsString('get_all_activitytypes(0)', $class);
    }

    /**
     * Without mod/interactivevideo:view the page prints nothing, as both actions refuse that user.
     *
     * @return void
     */
    public function test_nothing_is_printed_without_the_view_capability(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, $context, $teacher] = $this->activity();
        $this->setUser($teacher);

        // Control: the same user, before the prohibition, gets both payloads.
        $this->assertNotNull(editor_initial_data::build((int) $instance->id, $context));

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('mod/interactivevideo:view', CAP_PROHIBIT, $roleid, $context->id);
        $this->assertFalse(has_capability('mod/interactivevideo:view', $context));

        $this->assertNull(editor_initial_data::build((int) $instance->id, $context));
        $this->assertSame('', editor_initial_data::html(null));
    }

    /**
     * No interaction can close the textarea it is printed in, and the browser reads back what was stored.
     *
     * @return void
     */
    public function test_an_interaction_cannot_close_its_textarea(): void {
        $this->resetAfterTest();
        [$instance, $context, $teacher] = $this->activity();
        $hostile = '</textarea><script>alert("x")</script> & \'q\'';
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($instance, ['title' => $hostile, 'timestamp' => 12.0, 'content' => $hostile]);
        $this->setUser($teacher);

        $html = editor_initial_data::html(editor_initial_data::build((int) $instance->id, $context));

        $this->assertSame(2, substr_count($html, '</textarea>'), 'only the two textareas close');
        $this->assertStringNotContainsString('<script', $html);
        // A raw '&' or apostrophe would be read back through the textarea's entity decoding.
        $this->assertStringNotContainsString('&', $html);
        $this->assertStringNotContainsString("'q'", $html);
        $printed = $this->payload($html, editor_initial_data::ITEMS_ID);
        $this->assertContains($hostile, array_column($printed, 'title'));
        $this->assertContains($hostile, array_column($printed, 'content'));
    }

    /**
     * The editor page prints the payloads for the activity it edits, after it has refused a non-editor.
     *
     * Structural: interactions.php is a page script.
     *
     * @return void
     */
    public function test_the_editor_page_prints_the_payloads_after_its_edit_check(): void {
        $page = $this->read('interactions.php');
        $check = strpos($page, "if (!coursestaff::is_staff(\$modulecontext, 'mod/interactivevideo:edit')) {");
        $print = strpos($page, 'editor_initial_data::build((int) $cm->instance, $modulecontext)');
        $footer = strrpos($page, '$OUTPUT->footer();');
        $this->assertNotFalse($check);
        $this->assertNotFalse($print);
        $this->assertTrue($check < $print && $print < $footer);
        $this->assertStringContainsString('echo \mod_interactivevideo\local\editor_initial_data::html(', $page);
    }
}
