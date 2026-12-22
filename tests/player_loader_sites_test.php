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
 * Every player module picked at run time is picked by one module, mod_interactivevideo/player/loader.
 *
 * The type a player is chosen by is stored data, so the check of what may become part of a module id lives in that
 * module alone. The members are read from the tree, sources and built bundles alike, subplugins included.
 *
 * Annotations rather than attributes: PHPUnit 9, which Moodle 4.5 runs, does not read attributes.
 *
 * @coversNothing
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class player_loader_sites_test extends \basic_testcase {
    /** @var string The one source that may build a player's module id. */
    private const LOADER = 'amd/src/player/loader.js';

    /** @var string[] The player modules a require() may name literally, each with its reason. */
    private const NAMED = [
        'hls', // A vendored library, asked whether the browser can play a stream.
        'dash', // The same, for DASH.
        'html5video', // The activity form plays a file of this plugin's own storage.
    ];

    /** @var array The other loads whose module is not a literal, by file: what each passes, and who writes it. */
    private const DYNAMIC = [
        // A helper this module calls with literal names of core modules.
        'amd/src/contenttypes_settings.js' => ['moduleName'],
        // A content type's own class names its module (get_property()); no stored value reaches it.
        'amd/src/editannotation.js' => ['\'\' + descriptor.amdmodule'],
        // Written as a literal by the server code that extends the form; cleaning drops the attribute from users' text.
        'amd/src/mod_form.js' => ['$this.data(\'plugin\')'],
        // A content type's class again: the server resolves it from the item's type (report_helper).
        'amd/src/report.js' => ['contentType.amdmodule', 'amdmodule', 'amdmodule', 'amdmodule'],
        // A content type's class again, from the list the server gives the page.
        'amd/src/viewannotation.js' => ['contentType.amdmodule', 'contentType.amdmodule'],
    ];

    /**
     * The plugin's own files under a directory of it and of its subplugins, relative to the plugin root.
     *
     * @param string $subdir 'amd/src' or 'amd/build'.
     * @param string $suffix The file suffix.
     * @return string[]
     */
    private static function files(string $subdir, string $suffix): array {
        $root = dirname(__DIR__);
        $files = [];
        foreach (array_merge([$root . '/' . $subdir], glob($root . '/plugins/*/' . $subdir)) as $base) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                $path = substr($file->getPathname(), strlen($root) + 1);
                if (str_ends_with($path, $suffix) && !preg_match('~/libraries/|-lazy\.(min\.)?js$~', $path)) {
                    $files[] = $path;
                }
            }
        }
        sort($files);
        return $files;
    }

    /**
     * The contents of a file of the plugin.
     *
     * @param string $path Path from the plugin's root.
     * @return string
     */
    private static function read(string $path): string {
        return file_get_contents(dirname(__DIR__) . '/' . $path);
    }

    /**
     * How many times a piece of code builds a player's module id instead of writing it whole.
     *
     * A string that opens with the players' namespace counts as built unless a whole module name and its closing quote
     * follow it. A mention outside a string, such as a module's own annotation, does not count.
     *
     * @param string $code The code.
     * @return int
     */
    private static function built_ids(string $code): int {
        return preg_match_all('~["\'\x60]mod_interactivevideo/player/(?![A-Za-z0-9_-]+["\'\x60])~', $code);
    }

    /**
     * The player modules a piece of code loads with require() by their literal name.
     *
     * @param string $code The code, source or built.
     * @return string[]
     */
    private static function named_loads(string $code): array {
        preg_match_all(
            '~\brequire\(\s*\[\s*["\'\x60]mod_interactivevideo/player/([A-Za-z0-9_-]+)["\'\x60]~',
            $code,
            $matches
        );
        return $matches[1];
    }

    /**
     * What a source passes to require(), requirejs() or import() when it is anything but whole literal names.
     *
     * @param string $source The source.
     * @return string[]
     */
    private static function dynamic_loads(string $source): array {
        preg_match_all(
            '~\b(?:require(?:js)?\(\s*(?:\[([^\]]*)\]|([^\[\s,)][^,)]*))|import\(([^)]*)\))~',
            $source,
            $matches,
            PREG_SET_ORDER
        );
        $found = [];
        foreach ($matches as $match) {
            $argument = trim(end($match));
            if (!preg_match('~^(["\'])[^"\']*\1(\s*,\s*(["\'])[^"\']*\3)*$~', $argument)) {
                $found[] = $argument;
            }
        }
        return $found;
    }

    /**
     * The readers see each shape a site can have, and leave whole names alone.
     */
    public function test_the_readers_see_what_they_should(): void {
        $tick = chr(96);
        $this->assertSame(1, self::built_ids("require(['mod_interactivevideo/player/' + type], cb);"));
        $this->assertSame(1, self::built_ids('require(["mod_interactivevideo/player/".concat(t)],cb)'));
        $this->assertSame(1, self::built_ids("import({$tick}mod_interactivevideo/player/\${type}{$tick})"));
        $this->assertSame(0, self::built_ids(' * @module     mod_interactivevideo/player/poster'));
        $this->assertSame(0, self::built_ids("import p from 'mod_interactivevideo/player/poster';"));

        $this->assertSame(['vimeo'], self::named_loads("require(['mod_interactivevideo/player/vimeo'], f)"));

        $this->assertSame(["'a/' + type"], self::dynamic_loads("require(['a/' + type], f)"));
        $this->assertSame(["'a/' + type"], self::dynamic_loads("requirejs(['a/' + type], f)"));
        $this->assertSame(['modules'], self::dynamic_loads('require(modules, f)'));
        $this->assertSame(['name'], self::dynamic_loads('await import(name)'));
        $this->assertSame(["{$tick}a/\${type}{$tick}"], self::dynamic_loads("import({$tick}a/\${type}{$tick})"));
        $this->assertSame([], self::dynamic_loads("require(['a/b', 'c/d'], f); await import('e/f');"));
    }

    /**
     * Every source file of the plugin and its subplugins, the loader apart.
     *
     * @return array
     */
    public static function sources(): array {
        $cases = [];
        foreach (array_diff(self::files('amd/src', '.js'), [self::LOADER]) as $file) {
            $cases[$file] = [$file];
        }
        return $cases;
    }

    /**
     * No source builds a player's module id, loads a player by name, or loads a module from a value not listed above.
     *
     * @dataProvider sources
     * @param string $file The file, relative to the plugin root.
     */
    public function test_a_source_leaves_the_choice_of_player_to_the_loader(string $file): void {
        $code = self::read($file);
        $this->assertSame(0, self::built_ids($code), "{$file} builds a player's module id: use " . self::LOADER);
        $this->assertSame(
            [],
            array_values(array_diff(self::named_loads($code), self::NAMED)),
            "{$file} loads a player by name: use " . self::LOADER
        );
        $this->assertSame(
            self::DYNAMIC[$file] ?? [],
            self::dynamic_loads($code),
            "{$file} loads a module named by a value: say who writes it, or use " . self::LOADER
        );
    }

    /**
     * Every built bundle, the loader's apart, says the same.
     */
    public function test_the_bundles_leave_the_choice_of_player_to_the_loader(): void {
        $bundles = array_diff(self::files('amd/build', '.min.js'), ['amd/build/player/loader.min.js']);
        $this->assertGreaterThanOrEqual(40, count($bundles));
        foreach ($bundles as $file) {
            $code = self::read($file);
            $this->assertSame(0, self::built_ids($code), "{$file} builds a player's module id.");
            $this->assertSame([], array_values(array_diff(self::named_loads($code), self::NAMED)), $file);
        }
    }

    /**
     * The modules that play a video by its stored or detected type, with the number of places in each that do.
     *
     * @return array
     */
    public static function loading_sites(): array {
        return [
            'the player page' => ['viewannotation', 1],
            'the interactions editor' => ['editannotation', 1],
            'the Flexbook content type' => ['fbmain', 1],
            'the Flexbook form' => ['fb_util', 1],
            'the activity form' => ['mod_form', 1],
        ];
    }

    /**
     * Each place that plays a video asks the loader, and the bundle the browser runs is built from that source.
     *
     * @dataProvider loading_sites
     * @param string $module The module name under amd/.
     * @param int $sites How many places in it play a video.
     */
    public function test_a_loading_site_asks_the_loader(string $module, int $sites): void {
        $source = self::read("amd/src/{$module}.js");
        $this->assertSame($sites, preg_match_all('~\bPlayerLoader\.load\(v?type, url, ~', $source));
        $this->assertStringContainsString('"mod_interactivevideo/player/loader"', self::read("amd/build/{$module}.min.js"));
        $this->assert_built_from_source($module);
    }

    /**
     * Only lower-case letters, digits and underscores make a type: any other character, anywhere in it, refuses it.
     */
    public function test_only_a_plain_name_becomes_part_of_an_id(): void {
        $this->assertSame(1, preg_match('~^const TYPE = /(.+)/;$~m', self::read(self::LOADER), $match));
        // The D modifier: an end of line is not the end of the value, as in JavaScript.
        $grammar = '~' . $match[1] . '~D';
        foreach (['yt', 'html5video', 'a_b'] as $type) {
            $this->assertSame(1, preg_match($grammar, $type), $type);
        }
        $this->assertSame(0, preg_match($grammar, ''));
        for ($code = 0; $code < 128; $code++) {
            $accepted = strpos('abcdefghijklmnopqrstuvwxyz0123456789_', chr($code)) !== false ? 1 : 0;
            foreach ([chr($code) . 'yt', 'y' . chr($code) . 't', 'yt' . chr($code)] as $type) {
                $this->assertSame($accepted, preg_match($grammar, $type), "character {$code}");
            }
        }
    }

    /**
     * The loader builds the id only behind that check, and loads nothing else.
     */
    public function test_the_loader_asks_the_grammar_before_it_builds(): void {
        $source = self::read(self::LOADER);
        $this->assertSame(1, substr_count($source, 'BUILT_IN +'));
        $this->assertStringContainsString(
            "=> typeof type === 'string' && TYPE.test(type) ? BUILT_IN + type : null;",
            $source
        );
        $this->assertSame(['module'], self::dynamic_loads($source));
        $this->assertStringContainsString("const module = moduleFor(type);\n    if (module === null) {", $source);
    }

    /**
     * The loader the browser runs is built from this source.
     */
    public function test_the_loader_bundle_is_built_from_its_source(): void {
        $this->assertStringContainsString('/^[a-z0-9_]+$/', self::read('amd/build/player/loader.min.js'));
        $this->assert_built_from_source('player/loader');
    }

    /**
     * A bundle's map embeds the source as it is now, so a source edited without its rebuild fails.
     *
     * @param string $module The module name under amd/.
     */
    private function assert_built_from_source(string $module): void {
        $map = json_decode(self::read("amd/build/{$module}.min.js.map"), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([self::read("amd/src/{$module}.js")], $map['sourcesContent'], "{$module}: run grunt");
    }
}
