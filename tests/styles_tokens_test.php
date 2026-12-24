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
 * The plugin's colour tokens in styles.css.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class styles_tokens_test extends \basic_testcase {
    /**
     * Every declaration of the primary token follows the theme's primary, in dark mode too.
     *
     * @return void
     */
    public function test_the_primary_token_follows_the_theme(): void {
        global $CFG;
        $css = file_get_contents($CFG->dirroot . '/mod/interactivevideo/styles.css');
        $this->assertGreaterThan(0, preg_match_all('/--ivprimary\s*:\s*([^;]+);/', $css, $matches));
        foreach ($matches[1] as $value) {
            $this->assertStringStartsWith('var(--bs-primary', trim($value));
        }
    }

    /**
     * The contrast between two colours, as WCAG 2 defines it.
     *
     * @param string $one A hex colour.
     * @param string $other Another.
     * @return float
     */
    private static function contrast(string $one, string $other): float {
        $luminance = function (string $hex): float {
            $hex = ltrim($hex, '#');
            if (strlen($hex) === 3) {
                $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
            }
            $channels = array_map(function (string $part): float {
                $value = hexdec($part) / 255;
                return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            }, str_split($hex, 2));
            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        $values = [$luminance($one), $luminance($other)];
        return (max($values) + 0.05) / (min($values) + 0.05);
    }

    /**
     * Every badge can be read, in both modes and in every rule that colours it.
     *
     * @return void
     */
    public function test_the_badges_can_be_read(): void {
        global $CFG;
        $this->assertEqualsWithDelta(21.0, self::contrast('#000', '#ffffff'), 0.01);
        $css = file_get_contents($CFG->dirroot . '/mod/interactivevideo/styles.css');
        $modes = [];
        foreach (['light' => ':root', 'dark' => '[data-bs-theme="dark"]'] as $mode => $selector) {
            $this->assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{(.*?)\n\}/ms', $css, $block));
            preg_match_all('/(--[\w-]+):\s*([^;]+);/', $block[1], $tokens, PREG_SET_ORDER);
            // What dark mode does not set keeps its value.
            $modes[$mode] = array_column($tokens, 2, 1) + ($modes['light'] ?? []);
        }
        $resolve = function (string $value, array $tokens): string {
            while (!str_starts_with($value, '#')) {
                $this->assertSame(1, preg_match('/^var\((--[\w-]+)(?:, (.*))?\)$/', $value, $match), $value);
                $value = $tokens[$match[1]] ?? $match[2];
            }
            return $value;
        };

        preg_match_all('/([^{}]*\.iv-badge-(\w+))\s*\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
        $read = [];
        foreach ($rules as [, , $name, $body]) {
            if (
                !preg_match('/(?<!-)color:\s*([^;]+?)\s*!important/', $body, $text)
                    || !preg_match('/background-color:\s*([^;]+?)\s*!important/', $body, $fill)
            ) {
                continue;
            }
            foreach ($modes as $mode => $tokens) {
                $ratio = self::contrast($resolve($text[1], $tokens), $resolve($fill[1], $tokens));
                $this->assertGreaterThanOrEqual(4.5, $ratio, "{$name} in {$mode} mode");
            }
            $read[$name] = ($read[$name] ?? 0) + 1;
        }
        // The rows of the content type manager colour four of them again.
        $this->assertSame(2, $read['secondary']);
        $this->assertSame(2, $read['warning']);
        $this->assertCount(6, $read);
    }

    /**
     * The colours a dark appearance gives the header stay off the editor, whose header is light.
     *
     * The editor's page is marked page-interactions. A book's editor carries the body class darkmode for its stage
     * too, while the header is drawn without it.
     *
     * @return void
     */
    public function test_the_editors_light_header_keeps_its_own_colours(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $editor = file_get_contents($root . '/interactions.php');
        $this->assertMatchesRegularExpression('/add_body_class\(\'page-interactions /', $editor);
        $this->assertStringNotContainsString('darkmode', $editor);

        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents($root . '/styles.css'));
        preg_match_all('/([^{}]+)\{[^{}]*\}/', $css, $rules);
        // The parts of the header that the editor shows too.
        $parts = ['.dropdown-toggle::after', '.btn-outline-secondary', '#user-action-menu', '.usertext', '.viewingas',
            '#user-menu-toggle'];
        foreach ($parts as $part) {
            $found = 0;
            foreach ($rules[1] as $list) {
                // A comma inside :where(...) or :not(...) separates no selectors.
                foreach (preg_split('/,(?![^()]*\))/', $list) as $selector) {
                    $selector = trim($selector);
                    // The rules of a dark theme only take the dark appearance's own back.
                    if (
                        !str_contains($selector, '.darkmode') || !str_ends_with($selector, $part)
                            || str_starts_with($selector, '[data-bs-theme="dark"]')
                    ) {
                        continue;
                    }
                    $found++;
                    $this->assertStringContainsString(':not(.page-interactions)', $selector);
                }
            }
            $this->assertSame(1, $found, $part);
        }
    }
}
