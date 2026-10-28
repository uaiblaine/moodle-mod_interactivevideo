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
 * What the release package carries beyond what marketplace_readiness_test reads: the licence
 * files kept identical, every vendored library declared, and the subplugins' strings English only.
 *
 * Coverage is declared in this docblock rather than with a CoversNothing attribute: the plugin
 * still supports Moodle 4.5, whose moodle-cs cannot read PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class package_files_test extends \basic_testcase {
    /**
     * The plugin root.
     *
     * @return string Absolute path without a trailing slash.
     */
    private function root(): string {
        return dirname(__DIR__);
    }

    /**
     * The export-ignore patterns of .gitattributes, without a leading or trailing slash.
     *
     * Read the way marketplace_readiness_test reads them.
     *
     * @return array
     */
    private function export_ignored_patterns(): array {
        $patterns = [];
        foreach (file($this->root() . '/.gitattributes', FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = preg_split('/\s+/', $line);
            if (in_array('export-ignore', array_slice($parts, 1), true)) {
                $patterns[] = trim($parts[0], '/');
            }
        }
        return $patterns;
    }

    /**
     * Whether git archive leaves a path out of the package.
     *
     * @param string $path Path relative to the root.
     * @return bool
     */
    private function is_export_ignored(string $path): bool {
        foreach ($this->export_ignored_patterns() as $pattern) {
            if ($path === $pattern || str_starts_with($path, $pattern . '/') || fnmatch($pattern, $path)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The locations thirdpartylibs.xml declares.
     *
     * @return array Paths relative to the root, without a trailing slash.
     */
    private function declared_locations(): array {
        $locations = [];
        foreach (simplexml_load_file($this->root() . '/thirdpartylibs.xml')->library as $library) {
            $locations[] = trim((string) $library->location, '/');
        }
        return $locations;
    }

    /**
     * LICENSE is the same text as COPYING.txt, byte for byte: the directory reads one and MAH's
     * completeness checker the other, so the two must never say different things.
     *
     * @return void
     */
    public function test_the_licence_is_a_byte_copy_of_copying(): void {
        $this->assertFileEquals($this->root() . '/COPYING.txt', $this->root() . '/LICENSE');
    }

    /**
     * Every vendored library is declared in thirdpartylibs.xml, and every declaration names a
     * path that exists: the leftover gate and the boilerplate check skip exactly these paths.
     *
     * @return void
     */
    public function test_every_vendored_library_is_declared(): void {
        $declared = $this->declared_locations();
        $vendored = [];
        foreach (glob($this->root() . '/amd/src/libraries/*.js') as $file) {
            if (file_exists(substr($file, 0, -3) . '-lazy.js')) {
                // The loader in front of a lazy library is this plugin's code, not vendored.
                continue;
            }
            $vendored[] = 'amd/src/libraries/' . basename($file);
        }
        foreach (glob($this->root() . '/libraries/*', GLOB_ONLYDIR) as $dir) {
            $vendored[] = 'libraries/' . basename($dir);
        }
        $this->assertNotEmpty($vendored);
        foreach ($vendored as $path) {
            $this->assertContains($path, $declared, "$path is vendored but not declared in thirdpartylibs.xml.");
        }
        foreach ($declared as $location) {
            // A location is a file or a directory.
            $this->assertTrue(file_exists($this->root() . '/' . $location), "thirdpartylibs.xml declares a missing $location.");
        }
    }

    /**
     * Every vendored AMD library over 50 KB built is a -lazy module behind a loader that keeps its old name.
     *
     * Core concatenates every module whose name lacks -lazy into the first.js that each page of the
     * site downloads ({@see \core_requirejs::find_all_amd_modules()}), so a vendored library under
     * its plain name costs every page, IV or not. The loader under the old name keeps
     * mod_flexbook, the local_iv* types and format_mtube importing what they always imported. An
     * upstream sync that edits a library under its old name lands on the loader, and this test is
     * what reddens when the merge keeps the library there.
     *
     * @return void
     */
    public function test_heavy_vendored_libraries_stay_out_of_first_js(): void {
        $lazy = [];
        foreach ($this->declared_locations() as $location) {
            if (!preg_match('~^amd/src/(.+)\.js$~', $location, $match)) {
                continue;
            }
            $built = $this->root() . '/amd/build/' . $match[1] . '.min.js';
            $this->assertFileExists($built, "$location has no build.");
            if (!str_ends_with($match[1], '-lazy')) {
                $this->assertLessThan(50 * 1024, filesize($built), "$location is bundled into first.js; rename it -lazy.");
                continue;
            }
            $lazy[] = $match[1];
            $module = 'mod_interactivevideo/' . substr($match[1], 0, -strlen('-lazy'));
            $loader = 'amd/src/' . substr($match[1], 0, -strlen('-lazy')) . '.js';
            $this->assertNotContains($loader, $this->declared_locations(), "$loader is the plugin's own loader.");
            $this->assertStringContainsString(
                "define(['{$module}-lazy'], function(library) {",
                file_get_contents($this->root() . '/' . $loader),
                "$loader does not load {$module}-lazy."
            );
            $build = file_get_contents($this->root() . '/amd/build/' . substr($loader, strlen('amd/src/'), -3) . '.min.js');
            $this->assertStringContainsString("define(\"{$module}\",[\"{$module}-lazy\"]", $build, "$loader is not rebuilt.");
        }
        // Control: the two stream players, the biggest of them, are among the lazy ones.
        $this->assertContains('player/dash-lazy', $lazy);
        $this->assertContains('player/hls-lazy', $lazy);
    }

    /**
     * The bundled subplugins ship English strings only, like the main language pack.
     *
     * @return void
     */
    public function test_subplugin_language_packs_ship_english_only(): void {
        $others = 0;
        foreach (glob($this->root() . '/plugins/*/lang/*', GLOB_ONLYDIR) as $dir) {
            $path = substr($dir, strlen($this->root()) + 1);
            if (basename($dir) === 'en') {
                // Control: the English pack is the one that must ship.
                $this->assertFalse($this->is_export_ignored($path), "$path would be left out of the package.");
                continue;
            }
            $this->assertTrue($this->is_export_ignored($path), "$path would ship in the package.");
            $others++;
        }
        $this->assertGreaterThan(0, $others, 'No subplugin carries a non-English pack to check.');
    }
}
