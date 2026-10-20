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

/**
 * The editor and the player load their data and content types alongside the video player, not after it.
 *
 * Structural, because the plugin has no JavaScript harness: each test reads amd/src for the lines that keep
 * one promise, and the source maps for proof that the bundles Moodle serves were built from them. What it
 * pins: the editor starts loading at init and onReady only releases the renderers; only the types in use
 * are required at start, and every renderer access goes through the lazy getter; the player starts its
 * data at init, requires the used types as soon as they are known, and calls a type's static prefetch()
 * when it has one, while the renderers are still constructed after the player is ready.
 *
 * The metadata stays in the class docblock because the plugin still supports 4.5, whose moodle-cs cannot
 * see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class early_load_client_test extends \basic_testcase {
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
     * The source a bundle was built from, as its source map embeds it.
     *
     * @param string $path The map, relative to the plugin root.
     * @return string
     */
    private function built(string $path): string {
        $map = json_decode($this->read($path));
        return implode('', $map->sourcesContent);
    }

    /**
     * The text of an arrow function assigned to a const, from its declaration to its closing brace.
     *
     * @param string $source The module source.
     * @param string $declaration The declaration line's start, e.g. 'const onReady = async('.
     * @param string $indent The indentation of the declaration.
     * @return string
     */
    private function body(string $source, string $declaration, string $indent): string {
        $start = strpos($source, $indent . $declaration);
        $this->assertNotFalse($start, $declaration);
        $end = strpos($source, "\n" . $indent . "};\n", $start);
        $this->assertNotFalse($end, $declaration);
        return substr($source, $start, $end - $start);
    }

    /**
     * The editor starts reading its data at init; onReady only releases the renderers and shows the list.
     *
     * @return void
     */
    public function test_the_editor_loads_its_data_at_init_not_in_onready(): void {
        $source = $this->read('amd/src/editannotation.js');
        $indent = str_repeat(' ', 8);

        $onready = $this->body($source, 'const onReady = async() => {', $indent);
        foreach (['get_items', 'get_all_contenttypes', 'fetchInitialData(', 'loadAnnotations(', 'getAnnotations('] as $call) {
            $this->assertStringNotContainsString($call, $onready, "onReady must not start the data load ($call)");
        }
        $this->assertMatchesRegularExpression('/resolvePlayerReady\(\);\s*showAnnotations\(\);\s*$/', $onready);

        // The load is started in init's own body, before onReady is even declared.
        $kickoff = strpos($source, "\n" . $indent . 'const earlyLoad = loadAnnotations();');
        $this->assertNotFalse($kickoff);
        $this->assertLessThan(strpos($source, 'const onReady = async() => {'), $kickoff);

        // The page's payload first, the ajax actions only as the fallback.
        $fetch = $this->body($source, 'const fetchInitialData = async() => {', $indent);
        $this->assertLessThan(strpos($fetch, "action: 'get_items'"), strpos($fetch, "inlinePayload('iveditinititems')"));
        $this->assertStringContainsString("inlinePayload('iveditinitcontenttypes')", $fetch);
        $this->assertSame($source, $this->built('amd/build/editannotation.min.js.map'));
    }

    /**
     * Only the types the interactions use are required at start, and every renderer is reached lazily.
     *
     * @return void
     */
    public function test_the_editor_requires_only_the_types_in_use(): void {
        $source = $this->read('amd/src/editannotation.js');
        $indent = str_repeat(' ', 8);

        $load = $this->body($source, 'const loadAnnotations = async() => {', $indent);
        $this->assertMatchesRegularExpression(
            '/const used = \[\.\.\.new Set\(annotations\.map\(x => x\.type\)\)\];\s*'
            . 'await Promise\.all\(used\.map\(name => loadTypeModule\(name\)/',
            $load
        );
        $this->assertStringNotContainsString('contentTypes.forEach', $source, 'no loop over every enabled type');

        // The one require of a content type module, memoised.
        $this->assertSame(1, substr_count($source, "require(['' + descriptor.amdmodule]"));
        $loader = $this->body($source, 'const loadTypeModule = (name) => {', $indent);
        $this->assertStringContainsString('if (!ctModules[name]) {', $loader);

        // Construction waits for the player and uses the arguments the editor always passed.
        $getter = $this->body($source, 'const getRenderer = async(name) => {', $indent);
        $this->assertStringContainsString('await Promise.all([loadTypeModule(name), playerReadyPromise])', $getter);
        $this->assertMatchesRegularExpression(
            '/new Type\(player, annotations, interaction,\s*course, 0, 0, 0, 0, type, 0, totaltime, start, end, x, coursemodule,'
            . '\s*null, displayoptions, null, extendedcompletion, \{\s*isEditMode: true,\s*\}\);\s*ctRenderer\[name\]\.init\(\);/',
            $getter
        );

        // No handler reaches into a renderer map entry that may not exist yet.
        foreach (['ctype', 'contenttype', 'annotation.type', 'type', 'int.type'] as $key) {
            $this->assertStringNotContainsString("ctRenderer[$key].", $source, "ctRenderer[$key] goes through the getter");
        }
        $this->assertStringContainsString('withRenderer(ctype, renderer => renderer.addAnnotation(', $source);
        $this->assertSame(2, substr_count($source, 'reinitRenderer(int.type);'));
    }

    /**
     * The list drawn before the player is inert until the player is ready.
     *
     * @return void
     */
    public function test_the_early_list_waits_for_the_player(): void {
        $source = $this->read('amd/src/editannotation.js');
        foreach (['.edit', '.copy', '.delete', '.title', '.timestamp'] as $button) {
            $declaration = "\$(document).on('click', 'tr.annotation $button', async function(e) {";
            $handler = substr($source, strpos($source, $declaration), 200);
            $this->assertMatchesRegularExpression('/e\.preventDefault\(\);\s*if \(!playerReady\) \{\s*return;/', $handler, $button);
        }
        $early = $this->body($source, 'const renderListBeforePlayer = async() => {', str_repeat(' ', 8));
        $this->assertStringContainsString('if (playerReady || !end || end <= start', $early);
        $this->assertStringContainsString('new Type(null, annotations, interaction,', $early);
        $this->assertStringNotContainsString('.init()', $early);
    }

    /**
     * The player starts its data and the modules of the used types at init, and calls prefetch() when defined.
     *
     * @return void
     */
    public function test_the_player_preloads_types_and_calls_prefetch(): void {
        $source = $this->read('amd/src/viewannotation.js');
        $indent = str_repeat(' ', 12);

        $onready = $this->body($source, 'const onReady = async(reloaded = false, main = false) => {', $indent);
        $this->assertStringNotContainsString('fetchInitialData(', $onready);
        $this->assertStringNotContainsString('preloadContentTypes(', $onready);
        $initial = strpos($source, "\n" . $indent . 'const initialData = fetchInitialData();');
        $preload = strpos($source, "\n" . $indent . 'preloadContentTypes().catch(() => null);');
        $this->assertNotFalse($initial);
        $this->assertNotFalse($preload);
        $this->assertLessThan(strpos($source, 'const onReady = async('), $preload);

        $call = $this->body($source, 'const callPrefetch = (Type, context) => {', $indent);
        $this->assertStringContainsString("if (!Type || typeof Type.prefetch !== 'function') {", $call);
        $this->assertMatchesRegularExpression('/try \{\s*const started = Type\.prefetch\(context\);/', $call);
        $this->assertStringContainsString('started.catch(() => null);', $call);

        $preloader = $this->body($source, 'const preloadContentTypes = async() => {', $indent);
        $this->assertStringContainsString('types.filter(x => used.has(x.name))', $preloader);
        $this->assertMatchesRegularExpression(
            '/require\(\[contentType\.amdmodule\], function\(Type\) \{\s*callPrefetch\(Type, context\);/',
            $preloader
        );
        $keys = [
            'instanceid: interaction',
            'cmid: cmid',
            'userid: userid',
            'contextid: M.cfg.contextid',
            'annotations:',
            'isEditMode: false',
            'isPreviewMode:',
        ];
        foreach ($keys as $key) {
            $this->assertStringContainsString($key, $preloader);
        }

        // The renderers are still constructed and initialised once the player is ready.
        $this->assertMatchesRegularExpression(
            '/ctRenderer\[contentType\.name\] = new Type\(player, releventAnnotations,/',
            $source
        );
        $this->assertStringContainsString('await ctRenderer[contentType.name].init();', $source);
        $this->assertSame($source, $this->built('amd/build/viewannotation.min.js.map'));
    }

    /**
     * The hook's contract is written where content types read it, and Base does not define the hook.
     *
     * @return void
     */
    public function test_base_documents_the_prefetch_contract(): void {
        $source = $this->read('amd/src/type/base.js');
        $this->assertStringContainsString('static prefetch(context)', $source);
        $this->assertStringContainsString('fire and forget', $source);
        $this->assertStringContainsString('must not touch the player', $source);
        $this->assertStringContainsString('must not throw', $source);
        $this->assertDoesNotMatchRegularExpression('/^\s*static prefetch\(/m', $source);
        $this->assertSame($source, $this->built('amd/build/type/base.min.js.map'));
    }
}
