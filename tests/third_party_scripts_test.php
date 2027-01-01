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
 * Every vendor script loaded from a versioned CDN address is pinned to one version and carries an integrity hash.
 *
 * The files are found from the tree, so a new script tag or a new player that loads an SDK from such an address is held
 * without being listed here. Vendors that serve their library under an address that does not change per version are
 * the accepted risk the README names, and are not on these hosts.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class third_party_scripts_test extends \basic_testcase {
    /** @var string The hosts that serve a file per version, where a hash can be pinned. */
    private const VERSIONED_HOSTS = '(?:cdn\.jsdelivr\.net|cdn\.embed\.ly|unpkg\.com|cdnjs\.cloudflare\.com)';

    /**
     * The plugin's own source files of one extension, without vendored code, builds and tests.
     *
     * @param string $extension The extension, without the dot.
     * @return string[] Paths relative to the plugin root.
     */
    private function own_files(string $extension): array {
        $root = dirname(__DIR__);
        $vendored = [];
        $xml = (string) file_get_contents($root . '/thirdpartylibs.xml');
        preg_match_all('~<location>([^<]+)</location>~', $xml, $matches);
        foreach ($matches[1] as $location) {
            $vendored[] = trim($location);
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== $extension || preg_match('~(^|/)(tests|build|node_modules|vendor)/~', $path)) {
                continue;
            }
            foreach ($vendored as $location) {
                if ($path === $location || str_starts_with($path, rtrim($location, '/') . '/')) {
                    continue 2;
                }
            }
            $files[] = $path;
        }
        sort($files);
        return $files;
    }

    /**
     * Every script tag that loads from a versioned host names an exact version, a sha384 hash and anonymous CORS.
     *
     * Change that must make it fail: drop the integrity or crossorigin attribute of any such tag, or load a version range.
     *
     * @return void
     */
    public function test_every_script_tag_is_pinned_and_hashed(): void {
        $root = dirname(__DIR__);
        $tags = 0;
        foreach (array_merge($this->own_files('mustache'), $this->own_files('php')) as $path) {
            // PHP may build the tag over concatenated lines: join them before reading it.
            $source = preg_replace("~'\s*\.\s*'~", '', (string) file_get_contents($root . '/' . $path));
            preg_match_all('~<script\b[^>]*\bsrc="https://' . self::VERSIONED_HOSTS . '/[^"]*"[^>]*>~', $source, $found);
            foreach ($found[0] as $tag) {
                $tags++;
                $this->assertMatchesRegularExpression('~src="[^"]*\d+\.\d+\.\d+[^"]*"~', $tag, "{$path}: no exact version");
                $this->assertMatchesRegularExpression('~\bintegrity="sha384-[A-Za-z0-9+/]{64}"~', $tag, "{$path}: no hash");
                $this->assertStringContainsString('crossorigin="anonymous"', $tag, "{$path}: no anonymous CORS");
            }
        }
        // The two player templates and the activity form load the embed.ly bridge.
        $this->assertGreaterThanOrEqual(3, $tags, 'the control: the scan found the known tags');
    }

    /**
     * Every module that loads an SDK from a versioned host pins its version, sets the hash and anonymous CORS.
     *
     * Change that must make it fail: remove `tag.integrity = SDK_INTEGRITY;` or the crossOrigin line from a player, or
     * point its SDK_SRC at a major version only.
     *
     * @return void
     */
    public function test_every_loaded_sdk_is_pinned_and_hashed(): void {
        $root = dirname(__DIR__);
        $modules = 0;
        foreach ($this->own_files('js') as $path) {
            $source = (string) file_get_contents($root . '/' . $path);
            if (!preg_match_all('~https://' . self::VERSIONED_HOSTS . '/[^\'"\x60\s]+~', $source, $found)) {
                continue;
            }
            $modules++;
            foreach ($found[0] as $address) {
                $this->assertMatchesRegularExpression('~@\d+\.\d+\.\d+/|-\d+\.\d+\.\d+\.~', $address, "{$path}: {$address}");
            }
            $this->assertMatchesRegularExpression("~const SDK_INTEGRITY = 'sha384-[A-Za-z0-9+/]{64}';~", $source, $path);
            $this->assertStringContainsString('.integrity = SDK_INTEGRITY;', $source, $path);
            $this->assertStringContainsString(".crossOrigin = 'anonymous';", $source, $path);

            $build = preg_replace('~^amd/src/(.*)\.js$~', 'amd/build/$1.min.js', $path);
            $this->assertFileExists($root . '/' . $build);
            preg_match("~const SDK_INTEGRITY = '([^']+)';~", $source, $hash);
            $this->assertStringContainsString($hash[1], (string) file_get_contents($root . '/' . $build), "{$build} not rebuilt");
        }
        // Mux, Gumlet, and the embed.ly bridge of a page that does not print its tag.
        $this->assertGreaterThanOrEqual(3, $modules, 'the control: the scan found the known players');
    }
}
