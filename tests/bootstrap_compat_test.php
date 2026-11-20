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

use core\hook\output\before_http_headers;
use mod_interactivevideo\local\bootstrap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Guards the plugin's screen-reader-only class across Bootstrap 4 and Bootstrap 5.
 *
 * With Behat's SCSS deprecation check on (admin/tool/behat/cli/init.php --scss-deprecations), Moodle 5.x
 * fails any page that renders Bootstrap 4's sr-only, so the markup uses Bootstrap 5's visually-hidden
 * alone; 4.5 does not define visually-hidden, so styles.css polyfills it behind a body class the
 * before_http_headers callback adds there.
 * No other gate reads a class name out of a Mustache or JS file.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\local\bootstrap::class)]
#[CoversMethod(\mod_interactivevideo\hook_callbacks::class, 'mark_bootstrap_version')]
final class bootstrap_compat_test extends \advanced_testcase {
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
     * The plugin's templates and AMD sources, and those of its subplugins. amd/build is
     * generated from amd/src and is not read.
     *
     * @return array List of absolute file paths.
     */
    private function markup_files(): array {
        $root = $this->plugin_root();
        $dirs = array_merge(
            [$root . '/templates', $root . '/amd/src'],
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
                if ($file->isFile() && in_array($file->getExtension(), ['mustache', 'js'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);
        return $files;
    }

    /**
     * The rules of styles.css, comments removed, as selector => declaration block.
     *
     * @return array Trimmed selector => trimmed declarations; a repeated selector keeps the last.
     */
    private function css_rules(): array {
        $css = file_get_contents($this->plugin_root() . '/styles.css');
        // The polyfill's own prose names classes it does not define.
        $css = preg_replace('~/\*.*?\*/~s', '', $css);
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER);
        $rules = [];
        foreach ($matches as $match) {
            $selector = preg_replace('/\s+/', ' ', trim($match[1]));
            $rules[$selector] = trim($match[2]);
        }
        return $rules;
    }

    /**
     * No template or JS source renders Bootstrap 4's sr-only.
     *
     * Change that must make it fail: put sr-only back into any template's class attribute.
     *
     * @return void
     */
    public function test_no_sr_only_in_markup(): void {
        $files = $this->markup_files();
        // The scan proves nothing if the directories moved and it read no file.
        $this->assertGreaterThan(30, count($files));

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
                . 'alone, which styles.css polyfills for 4.5: ' . implode(', ', $found)
        );
    }

    /**
     * The markup this guard protects still uses visually-hidden, so the polyfill has a caller.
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
     * styles.css defines visually-hidden under the 4.5 body gate, and only there.
     *
     * Change that must make it fail: delete the polyfill rule, or drop its body gate.
     *
     * @return void
     */
    public function test_polyfill_rule_is_gated(): void {
        $rules = $this->css_rules();
        $selector = 'body.' . bootstrap::BODY_CLASS_BS4 . ' .visually-hidden';
        $this->assertArrayHasKey($selector, $rules, 'The 4.5 visually-hidden polyfill is missing from styles.css.');

        $declarations = preg_replace('/\s+/', ' ', $rules[$selector]);
        $required = [
            'position: absolute;',
            'width: 1px;',
            'height: 1px;',
            'overflow: hidden;',
            'clip: rect(0, 0, 0, 0);',
            'white-space: nowrap;',
        ];
        foreach ($required as $declaration) {
            $this->assertStringContainsString($declaration, $declarations);
        }

        // An ungated definition would sit beside core's own on 5.x.
        $gate = 'body.' . bootstrap::BODY_CLASS_BS4;
        $ungated = [];
        foreach (array_keys($rules) as $rule) {
            foreach (explode(',', $rule) as $part) {
                if (preg_match('/\.visually-hidden\b/', $part) && !str_contains($part, $gate)) {
                    $ungated[] = trim($part);
                }
            }
        }
        $this->assertSame([], $ungated);
    }

    /**
     * db/hooks.php registers the marker on before_http_headers.
     *
     * Change that must make it fail: remove the mark_bootstrap_version entry from db/hooks.php.
     *
     * @return void
     */
    public function test_hook_is_registered(): void {
        $manager = \core\hook\manager::phpunit_get_instance([
            'mod_interactivevideo' => $this->plugin_root() . '/db/hooks.php',
        ]);
        $callbacks = array_map(
            fn(array $definition): string => ltrim($definition['callback'], '\\'),
            $manager->get_callbacks_for_hook(before_http_headers::class)
        );
        $this->assertContains(hook_callbacks::class . '::mark_bootstrap_version', $callbacks);
    }

    /**
     * Branches with and without the 4.5 marker.
     *
     * @return array Case name => [$CFG->branch value, whether the marker is expected].
     */
    public static function branch_provider(): array {
        return [
            'Moodle 4.5' => ['405', true],
            'Moodle 5.0' => ['500', false],
            'Moodle 5.3' => ['503', false],
            'branch unset during install' => [null, false],
        ];
    }

    /**
     * The before_http_headers callback adds the body class on 4.5 and nowhere else.
     *
     * Dispatched through a hook manager that knows only this plugin's db/hooks.php, so the test
     * also proves the registered callback is the one that marks the page.
     *
     * Change that must make it fail: invert or remove the branch check in bootstrap::is_bs4().
     *
     * @param string|null $branch Value given to $CFG->branch, null to unset it.
     * @param bool $expected Whether the page must carry the marker.
     * @return void
     */
    #[DataProvider('branch_provider')]
    public function test_marker_follows_branch(?string $branch, bool $expected): void {
        global $CFG, $PAGE;
        $this->resetAfterTest();

        if ($branch === null) {
            unset($CFG->branch);
        } else {
            $CFG->branch = $branch;
        }
        $this->assertSame($expected, bootstrap::is_bs4());

        // The plugin's other before_http_headers callback reads the global page type.
        $PAGE->set_pagetype('site-index');
        $page = new \moodle_page();
        $page->set_context(\context_system::instance());
        $page->set_url(new \moodle_url('/'));
        $manager = \core\hook\manager::phpunit_get_instance([
            'mod_interactivevideo' => $this->plugin_root() . '/db/hooks.php',
        ]);
        $manager->dispatch(new before_http_headers($page->get_renderer('core')));

        $classes = explode(' ', $page->bodyclasses);
        $this->assertSame($expected, in_array(bootstrap::BODY_CLASS_BS4, $classes, true));
    }
}
