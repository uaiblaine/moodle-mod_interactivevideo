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

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The modules the activity form loads for the plugins that extend it are named by server code only.
 *
 * amd/src/mod_form.js loads the module each `.requirejs` element of the page names in its `data-plugin`
 * attribute, so that attribute must never carry a value somebody stored or posted. Two halves hold it:
 * every plugin that can add markup to this form (this plugin and its subplugins, an `ivmform` class of an
 * installed content type, a `coursemodule_standard_elements` or `coursemodule_definition_after_data`
 * callback) writes the attribute only as a literal module name; and text that users write reaches the
 * form's page without the attribute (format_text() cleans it away, an editor holds it as escaped text).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class form_extension_modules_test extends \advanced_testcase {
    /** @var string An AMD module name, the shape amd/src/player/loader.js accepts (its MODULE). */
    private const MODULE = '~^[a-z][a-z0-9_]*(?:/[A-Za-z0-9_]+)+$~';

    /** @var string A module name no installed plugin provides, planted in the fixtures. */
    private const PLANTED = 'mod_plantedmodule/main';

    /** @var string[] Directories of a plugin that hold no markup of its own. */
    private const SKIPPED = ['amd/build', 'node_modules', 'tests', 'docs', 'mutations', 'vendor', 'amd/src/libraries'];

    /**
     * The plugins that can add markup to this activity form, by component, each with its directory.
     *
     * @return array Directory by component.
     */
    private static function form_writers(): array {
        $writers = ['mod_interactivevideo' => \core_component::get_component_directory('mod_interactivevideo')];
        foreach (\core_component::get_component_list() as $components) {
            foreach ($components as $component => $directory) {
                if ($directory !== null && class_exists($component . '\\ivmform')) {
                    $writers[$component] = $directory;
                }
            }
        }
        foreach (['coursemodule_standard_elements', 'coursemodule_definition_after_data'] as $callback) {
            foreach (get_plugins_with_function($callback, 'lib.php') as $type => $plugins) {
                foreach (array_keys($plugins) as $name) {
                    $component = $type . '_' . $name;
                    $writers[$component] = \core_component::get_component_directory($component);
                }
            }
        }
        return $writers;
    }

    /**
     * The files of a plugin that can hold markup: PHP, templates and AMD sources.
     *
     * @param string $directory The plugin's directory.
     * @return string[] Absolute paths.
     */
    private static function markup_files(string $directory): array {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) use ($directory): bool {
                    $relative = ltrim(substr($file->getPathname(), strlen($directory)), '/');
                    return !$file->isDir() || !in_array($relative, self::SKIPPED, true);
                }
            )
        );
        foreach ($iterator as $file) {
            if (preg_match('/\.(php|mustache|js)$/', $file->getFilename())) {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    /**
     * Every writer of the attribute, in this plugin and in every plugin that extends its form, writes a literal module.
     *
     * @return void
     */
    public function test_every_form_writer_names_a_literal_module(): void {
        $writers = self::form_writers();
        $this->assertArrayHasKey('mod_interactivevideo', $writers);

        foreach ($writers as $component => $directory) {
            foreach (self::markup_files($directory) as $path) {
                $source = file_get_contents($path);
                $total = preg_match_all('/data-plugin/', $source);
                if ($total === 0) {
                    continue;
                }
                preg_match_all('/data-plugin=(["\'])([^"\'{}$]*)\1/', $source, $literal);
                $where = $component . ': ' . substr($path, strlen($directory) + 1);
                $this->assertSame($total, count($literal[2]), $where . ' writes data-plugin from something not a literal');
                foreach ($literal[2] as $module) {
                    $this->assertMatchesRegularExpression(self::MODULE, $module, $where);
                }
            }
        }
        // Control: the reader of a writer refuses a value built from a variable or a template.
        $this->assertSame(0, preg_match('/data-plugin=(["\'])([^"\'{}$]*)\1/', '<div data-plugin="{{module}}">'));
        $this->assertSame(0, preg_match('/data-plugin=(["\'])([^"\'{}$]*)\1/', '"<div data-plugin=\"$module\">"'));
    }

    /**
     * Text written by an administrator, a teacher or a stored activity reaches the form's page without the attribute.
     *
     * The site's sharing instructions, the activity's name and its description are planted with an element the
     * form's script would read; the rendered form of an existing activity shows the instructions and carries no
     * such attribute.
     *
     * @return void
     */
    public function test_written_text_reaches_the_form_without_a_module(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        $planted = '<div class="requirejs" data-plugin="' . self::PLANTED . '">Planted extension</div>';
        set_config('videosharinginstructions', 'Share it this way. ' . $planted, 'mod_interactivevideo');
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'name' => 'Planted ' . $planted,
            'intro' => $planted,
            'introformat' => FORMAT_HTML,
            'videourl' => 'https://www.youtube.com/watch?v=abcdefghijk',
            'type' => 'yt',
        ]);
        [$cm, , , $data, $section] = get_moduleinfo_data(get_coursemodule_from_id('interactivevideo', $module->cmid), $course);
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['update' => $cm->id]);
        // As course/modedit.php opens it.
        $form = new \mod_interactivevideo_mod_form($data, $section->section, $cm, $course);
        $form->set_data($data);
        $html = $form->render();

        $this->assertStringContainsString('Share it this way.', $html, 'the instructions are on the page');
        $this->assertSame(3, substr_count($html, 'Planted extension'), 'the instructions, the name and the description');
        $this->assertStringNotContainsString('data-plugin="' . self::PLANTED, $html);
        preg_match_all('/data-plugin=(["\'])(.*?)\1/', $html, $found);
        foreach ($found[2] as $module) {
            $this->assertMatchesRegularExpression(self::MODULE, $module);
            $this->assertNotSame(self::PLANTED, $module);
        }

        // Control: the planted element keeps its attribute where nothing cleans it, so the absence above is the cleaning's.
        $this->assertStringContainsString(
            'data-plugin="' . self::PLANTED . '"',
            format_text($planted, FORMAT_HTML, ['noclean' => true])
        );
    }
}
