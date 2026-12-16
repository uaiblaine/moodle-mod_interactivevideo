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

namespace mod_interactivevideo\local\videosource;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every player module picked at run time is picked by one module, player/loader.
 *
 * The type a player is chosen by is stored data, so the check of what may become part of a module id lives in the
 * loader alone, and so does the choice of a video source's player. The members are read from the tree, sources and
 * built bundles alike; what the loader itself accepts is covered by js/esm/tests/player_loader.test.ts.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class loader_sites_test extends \basic_testcase {
    /** @var string The one module that may build a player's module id. */
    private const LOADER = 'amd/src/player/loader.js';

    /**
     * The player modules a require() may name literally, outside the loader, each with its reason.
     *
     * @var string[]
     */
    private const NAMED = [
        'hls', // A vendored library, asked whether the browser can play a stream.
        'dash', // The same, for DASH.
        'html5video', // The activity form plays a file of this plugin's own storage, which no source takes over.
    ];

    /**
     * The files of the plugin and its subplugins under a directory pattern, relative to the plugin root.
     *
     * @param string $subdir 'amd/src' or 'amd/build'.
     * @param string $suffix The file suffix.
     * @return string[]
     */
    private static function files(string $subdir, string $suffix): array {
        $root = dirname(__DIR__, 3);
        $files = [];
        foreach (array_merge([$root . '/' . $subdir], glob($root . '/plugins/*/' . $subdir)) as $base) {
            if (!is_dir($base)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (str_ends_with($file->getFilename(), $suffix)) {
                    $files[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($files);
        return $files;
    }

    /**
     * The places in a piece of JavaScript where a player's module id is built rather than written.
     *
     * A string that opens with the players' namespace counts as built unless a whole module name and its closing quote
     * follow it. A mention outside a string, such as a module's own @module tag, does not count.
     *
     * @param string $code The JavaScript.
     * @return int How many.
     */
    private static function built_ids(string $code): int {
        return preg_match_all('~["\'\x60]mod_interactivevideo/player/(?![A-Za-z0-9_-]+["\'\x60])~', $code);
    }

    /**
     * The player modules a piece of JavaScript loads with require() by their literal name.
     *
     * @param string $code The JavaScript, source or built.
     * @return string[]
     */
    private static function named_requires(string $code): array {
        preg_match_all(
            '~\brequire\(\s*\[\s*["\'\x60]mod_interactivevideo/player/([A-Za-z0-9_-]+)["\'\x60]~',
            $code,
            $matches
        );
        return $matches[1];
    }

    /**
     * The readers above see each shape a site has had, and leave imports and templates of a fixed name alone.
     *
     * @return void
     */
    public function test_the_readers_see_what_they_should(): void {
        $this->assertSame(1, self::built_ids("require(['mod_interactivevideo/player/' + type], cb);"));
        $this->assertSame(1, self::built_ids('require(["mod_interactivevideo/player/".concat(t)],cb)'));
        $this->assertSame(1, self::built_ids('import(' . chr(96) . 'mod_interactivevideo/player/${type}' . chr(96) . ')'));
        $this->assertSame(0, self::built_ids(' * @module     mod_interactivevideo/player/poster'));
        $this->assertSame(0, self::built_ids("import p from 'mod_interactivevideo/player/poster';"));
        $this->assertSame(['bunnystream'], self::named_requires("require(['mod_interactivevideo/player/bunnystream'], f)"));
        $this->assertSame([], self::named_requires("await import('mod_interactivevideo/player/hls')"));
    }

    /**
     * Every source file of the plugin and its subplugins, the loader apart.
     *
     * @return array
     */
    public static function sources(): array {
        $cases = [];
        foreach (self::files('amd/src', '.js') as $file) {
            if ($file !== self::LOADER && !str_contains($file, '/libraries/') && !str_ends_with($file, '-lazy.js')) {
                $cases[$file] = [$file];
            }
        }
        return $cases;
    }

    /**
     * No source file builds a player's module id, and none requires a player by name beyond the three named above.
     *
     * @param string $file The file, relative to the plugin root.
     * @return void
     */
    #[DataProvider('sources')]
    public function test_a_source_leaves_the_choice_of_player_to_the_loader(string $file): void {
        $code = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        $this->assertSame(0, self::built_ids($code), "{$file} builds a player's module id: use player/loader.");
        $this->assertSame(
            [],
            array_values(array_diff(self::named_requires($code), self::NAMED)),
            "{$file} loads a player by name: use player/loader."
        );
    }

    /**
     * Every built bundle, the loader's apart, says the same: a source edited without its rebuild fails here.
     *
     * @return void
     */
    public function test_the_bundles_leave_the_choice_of_player_to_the_loader(): void {
        $root = dirname(__DIR__, 3);
        $checked = 0;
        foreach (self::files('amd/build', '.min.js') as $file) {
            if (
                $file === 'amd/build/player/loader.min.js'
                || str_contains($file, '/libraries/')
                || str_ends_with($file, '-lazy.min.js')
            ) {
                continue;
            }
            $code = file_get_contents($root . '/' . $file);
            $this->assertSame(0, self::built_ids($code), "{$file} builds a player's module id.");
            $this->assertSame([], array_values(array_diff(self::named_requires($code), self::NAMED)), $file);
            $checked++;
        }
        $this->assertGreaterThan(30, $checked);
    }

    /**
     * The places that play a video by its stored or detected type, each asking the loader.
     *
     * @return array
     */
    public static function loading_sites(): array {
        return [
            'the player page' => ['amd/src/viewannotation.js'],
            'the interactions editor' => ['amd/src/editannotation.js'],
            'the flexbook content type' => ['amd/src/fbmain.js'],
            'the flexbook form' => ['amd/src/fb_util.js'],
            'the activity form' => ['amd/src/mod_form.js'],
        ];
    }

    /**
     * Each place that plays a video asks the loader for its player.
     *
     * @param string $file The file, relative to the plugin root.
     * @return void
     */
    #[DataProvider('loading_sites')]
    public function test_a_loading_site_asks_the_loader(string $file): void {
        $code = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        $this->assertStringContainsString('mod_interactivevideo/player/loader', $code);
        $this->assertMatchesRegularExpression('~\bPlayerLoader\.load\(~', $code);
    }
}
