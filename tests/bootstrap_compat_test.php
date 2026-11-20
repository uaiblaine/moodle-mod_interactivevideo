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
 * Guards the plugin's screen-reader-only class.
 *
 * With Behat's SCSS deprecation check on (admin/tool/behat/cli/init.php --scss-deprecations), Moodle 5.x
 * fails any page that renders Bootstrap 4's sr-only, so the markup uses Bootstrap 5's visually-hidden
 * alone, which core defines. No other gate reads a class name out of a Mustache, JS or TS file.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class bootstrap_compat_test extends \basic_testcase {
    /**
     * Absolute path to the plugin root.
     *
     * @return string Plugin directory without a trailing separator.
     */
    private function plugin_root(): string {
        return dirname(__DIR__);
    }

    /**
     * Every source file that can put a class name in front of a user.
     *
     * The plugin's templates, AMD sources and TypeScript sources, and those of its subplugins.
     * amd/build and js/esm/build are generated from them and are not read.
     *
     * @return array List of absolute file paths.
     */
    private function markup_files(): array {
        $root = $this->plugin_root();
        $dirs = array_merge(
            [$root . '/templates', $root . '/amd/src', $root . '/js/esm/src'],
            glob($root . '/plugins/*/templates', GLOB_ONLYDIR) ?: [],
            glob($root . '/plugins/*/amd/src', GLOB_ONLYDIR) ?: []
        );
        $files = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if ($file->isFile() && in_array($file->getExtension(), ['mustache', 'js', 'ts', 'tsx'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);
        return $files;
    }

    /**
     * No template, JS or TS source renders Bootstrap 4's sr-only.
     *
     * Change that must make it fail: put sr-only back into any template's class attribute.
     *
     * @return void
     */
    public function test_no_sr_only_in_markup(): void {
        $files = $this->markup_files();
        // The scan proves nothing if the directories moved and it read no file.
        $this->assertGreaterThan(30, count($files));
        $this->assertNotEmpty(
            array_filter($files, fn(string $path): bool => str_ends_with($path, '.ts')),
            'the scan reads no TypeScript source'
        );

        $found = [];
        $prefix = strlen($this->plugin_root()) + 1;
        foreach ($files as $path) {
            foreach (file($path) as $number => $line) {
                if (preg_match('/\bsr-only\b/', $line)) {
                    $found[] = substr($path, $prefix) . ':' . ($number + 1);
                }
            }
        }
        $this->assertSame(
            [],
            $found,
            'Bootstrap 4\'s sr-only fails Moodle 5.x\'s SCSS deprecation check in Behat. Use visually-hidden '
                . 'alone: ' . implode(', ', $found)
        );
    }

    /**
     * The markup this guard protects still uses visually-hidden.
     *
     * @return void
     */
    public function test_markup_uses_visually_hidden(): void {
        $users = 0;
        foreach ($this->markup_files() as $path) {
            $users += preg_match_all('/\bvisually-hidden\b/', file_get_contents($path));
        }
        $this->assertGreaterThan(0, $users);
    }

    /**
     * styles.css leaves visually-hidden to core: a definition of its own would sit beside core's.
     *
     * @return void
     */
    public function test_styles_do_not_redefine_visually_hidden(): void {
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents($this->plugin_root() . '/styles.css'));
        preg_match_all('/([^{}]+)\{[^{}]*\}/', $css, $matches);
        $defining = array_values(array_filter($matches[1], fn(string $selector): bool =>
            (bool) preg_match('/\.visually-hidden\b/', $selector)));
        $this->assertSame([], $defining);
    }
}
