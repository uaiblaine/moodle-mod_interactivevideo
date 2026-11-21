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

/**
 * The iframe content type's padding (char1), which the editor fills from a provider's answer and both renderers print
 * inside a style attribute.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\ivplugin_iframe\helper::class)]
#[CoversClass(\ivplugin_iframe\main::class)]
#[CoversClass(\ivplugin_iframe\form::class)]
#[CoversClass(\ivplugin_iframe\fbform::class)]
final class iframe_padding_test extends \advanced_testcase {
    /** @var string A padding that closes the style attribute and opens a handler. */
    const BREAKOUT = '1" onmouseover="steal()';

    /**
     * The values the editor writes are kept, and anything else becomes the renderer's default.
     *
     * @return void
     */
    public function test_only_a_measure_is_kept(): void {
        foreach (['56.25%', '360px', '177.77777777777777%', '0px', '', 'calc(90dvh - 60px)'] as $value) {
            $this->assertSame($value, \ivplugin_iframe\helper::clean_padding($value), $value);
        }
        $this->assertSame('56.25%', \ivplugin_iframe\helper::clean_padding(' 56.25% '));
        foreach ([self::BREAKOUT, '1px; position: fixed', '-5px', '1e-7%', 'NaN%', '0', 'null', '10em'] as $value) {
            $this->assertSame(\ivplugin_iframe\helper::DEFAULT_PADDING, \ivplugin_iframe\helper::clean_padding($value), $value);
        }
    }

    /**
     * A stored padding with a quote stays inside the style attribute of the learner's render.
     *
     * The row may predate the check on save, or arrive by import or restore.
     *
     * @return void
     */
    public function test_the_render_escapes_the_padding(): void {
        $html = (new \ivplugin_iframe\main())->get_content(['content' => '<iframe></iframe>', 'char1' => self::BREAKOUT]);
        $this->assertStringNotContainsString('onmouseover="', $html);
        $this->assertStringContainsString('style="padding-bottom: 1&quot; onmouseover=&quot;steal()', $html);

        $html = (new \ivplugin_iframe\main())->get_content(['content' => '<iframe></iframe>', 'char1' => '56.25%']);
        $this->assertStringContainsString('style="padding-bottom: 56.25%;"', $html, 'control');
        $html = (new \ivplugin_iframe\main())->get_content(['content' => '<iframe></iframe>', 'char1' => '']);
        $this->assertStringContainsString('style="padding-bottom: calc(90dvh - 60px);"', $html, 'the default');
    }

    /**
     * A posted padding with a quote stays inside the style attribute of the edit form's preview.
     *
     * @return void
     */
    public function test_the_edit_form_escapes_the_padding(): void {
        $mform = new \MoodleQuickForm('iframeform', 'post', '');
        $forminstance = new class {
            /**
             * The posted value of a field.
             *
             * @param string $name The field.
             * @param mixed $default Unused.
             * @param string $type Unused.
             * @return string
             */
            public function optional_param($name, $default, $type) {
                return $name === 'content' ? '<iframe src="https://example.com/"></iframe>' : iframe_padding_test::BREAKOUT;
            }
        };
        \ivplugin_iframe\helper::add_iframe_elements($mform, $forminstance);

        $preview = end($mform->_elements)->toHtml();
        $this->assertStringContainsString('<div class="preview-iframe', $preview);
        $this->assertStringNotContainsString('onmouseover="', $preview);
        $this->assertStringContainsString('style="padding-bottom: 1&quot; onmouseover=&quot;steal();"', $preview);
    }

    /**
     * Saving an iframe interaction stores the padding only when it is a measure.
     *
     * @return void
     */
    public function test_the_save_checks_the_padding(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->get_plugin_generator('mod_interactivevideo')->create_instance(['course' => $course->id]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $item = $generator->get_plugin_generator('mod_interactivevideo')->create_item(
            $instance,
            ['type' => 'iframe', 'completiontracking' => 'none', 'xp' => 0]
        );
        $this->setUser($generator->create_and_enrol($course, 'editingteacher'));

        $save = function (string $char1) use ($instance, $cm, $item, $DB): string {
            $submitted = [
                'id' => (int) $item->id,
                'annotationid' => (int) $instance->id,
                'contextid' => (int) \context_module::instance($cm->id)->id,
                'cmid' => (int) $cm->id,
                'courseid' => (int) $instance->course,
                'type' => 'iframe',
                'title' => 'Embed',
                'iframeurl' => 'https://example.com/',
                'char1' => $char1,
                'content' => '<iframe src="https://example.com/"></iframe>',
                'completiontracking' => 'none',
                'xp' => 0,
                'displayoptions' => 'popup',
                'timestamp' => 5.0,
                'hascompletion' => 0,
                'start' => '00:00:00.00',
                'end' => '00:00:10.00',
                'timestampassist' => '00:00:05.00',
                '_qf__ivplugin_iframe_form' => 1,
            ];
            \ivplugin_iframe\form::mock_submit($submitted);
            (new \ivplugin_iframe\form(null, null, 'post', '', null, true, $submitted, true))->process_dynamic_submission();
            return (string) $DB->get_field('interactivevideo_items', 'char1', ['id' => $item->id], MUST_EXIST);
        };

        $this->assertSame('56.25%', $save('56.25%'), 'control: a measure is stored');
        $this->assertSame(\ivplugin_iframe\helper::DEFAULT_PADDING, $save(self::BREAKOUT));
        $this->assertSame(\ivplugin_iframe\helper::DEFAULT_PADDING, $save('1px; position: fixed'));
    }

    /**
     * The flexbook form checks the padding on save too.
     *
     * @return void
     */
    public function test_the_flexbook_form_checks_the_padding(): void {
        if (!class_exists(\mod_flexbook\form\base_form::class)) {
            $this->markTestSkipped('mod_flexbook is not installed');
        }
        $form = (new \ReflectionClass(\ivplugin_iframe\fbform::class))->newInstanceWithoutConstructor();

        $data = $form->pre_processing_data((object) ['char1' => self::BREAKOUT, 'completiontracking' => 'none']);
        $this->assertSame(\ivplugin_iframe\helper::DEFAULT_PADDING, $data->char1);

        $data = $form->pre_processing_data((object) ['char1' => '360px', 'completiontracking' => 'none']);
        $this->assertSame('360px', $data->char1, 'control');
    }
}
