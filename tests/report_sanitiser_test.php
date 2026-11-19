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
 * The report passes every content type's cell markup through the sanitiser, source and bundle.
 *
 * The cell is built by the interaction's content type from a summary the learner's browser stored,
 * and most of those renderers live outside this repository, several interpolating the summary raw.
 * The sanitiser in report_view.js is the one place that covers them all, so what is pinned here is
 * that the report calls it on what every renderer returns, that the bundle Moodle serves does too,
 * and that the lists the sanitiser decides by still hold the entries that matter. There is no
 * JavaScript runner in this repository: the sanitiser's behaviour itself is not exercised by CI.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class report_sanitiser_test extends \basic_testcase {
    /**
     * Read a file of this plugin.
     *
     * @param string $relative Path relative to the plugin root.
     * @return string
     */
    private function read(string $relative): string {
        $source = file_get_contents(__DIR__ . '/../' . $relative);
        $this->assertNotFalse($source, "Could not read {$relative}");
        return $source;
    }

    /**
     * The report's cell renderer returns only sanitised markup, and renderReportView has no other caller.
     *
     * @return void
     */
    public function test_the_report_sanitises_what_every_content_type_returns(): void {
        $report = $this->read('amd/src/report.js');

        $this->assertSame(1, substr_count($report, '.renderReportView('), 'one call site, the one checked below');
        $call = strpos($report, 'module.renderReportView(');
        $sanitised = strpos($report, 'return sanitiseReportHtml(res);', (int) $call);
        $this->assertNotFalse($sanitised, 'the cell must be returned through sanitiseReportHtml()');
        // Nothing between the call and the sanitised return hands res back unsanitised.
        $between = substr($report, (int) $call, $sanitised - (int) $call);
        $this->assertDoesNotMatchRegularExpression('/return\s+res\s*;/', $between);

        $this->assertStringContainsString(
            "import {sanitiseReportHtml} from 'mod_interactivevideo/report_view';",
            $report
        );
    }

    /**
     * The bundles a browser loads carry the sanitiser and its call.
     *
     * @return void
     */
    public function test_the_built_bundles_carry_the_sanitiser(): void {
        $this->assertStringContainsString('sanitiseReportHtml', $this->read('amd/build/report.min.js'));
        $view = $this->read('amd/build/report_view.min.js');
        $this->assertStringContainsString('sanitiseReportHtml', $view);
        $this->assertStringContainsString('DOMParser', $view);
    }

    /**
     * The sanitiser's lists still drop what runs code and keep handlers and styles off the allowlist.
     *
     * @return void
     */
    public function test_the_sanitiser_lists_hold_their_entries(): void {
        $source = $this->read('amd/src/report_view.js');

        $this->assertMatchesRegularExpression('/const DROPPED_ELEMENTS = new Set\(\[(.*?)\]\);/s', $source);
        preg_match('/const DROPPED_ELEMENTS = new Set\(\[(.*?)\]\);/s', $source, $dropped);
        foreach (['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta', 'form', 'svg', 'math', 'template'] as $tag) {
            $this->assertStringContainsString("'{$tag}'", $dropped[1], "{$tag} is dropped with its content");
        }

        preg_match('/const ALLOWED_ATTRIBUTES = new Set\(\[(.*?)\]\);/s', $source, $allowed);
        $this->assertNotEmpty($allowed, 'the attribute allowlist is where it was');
        foreach (['style', 'id', 'srcdoc', 'srcset', 'action', 'formaction'] as $attribute) {
            $this->assertStringNotContainsString("'{$attribute}'", $allowed[1], "{$attribute} is not allowed");
        }
        $this->assertDoesNotMatchRegularExpression("/'on[a-z]+'/", $allowed[1], 'no event handler is allowed');

        // Images only from this site or inline, so a learner cannot learn when a teacher opened the report.
        $this->assertStringContainsString('url.origin === window.location.origin', $source);
    }

    /**
     * Every attribute Bootstrap renders as markup is cleaned, whatever the html flag says.
     *
     * @return void
     */
    public function test_markup_attributes_are_cleaned_whatever_the_html_flag_says(): void {
        $source = $this->read('amd/src/report_view.js');

        preg_match('/const MARKUP_ATTRIBUTES = \[(.*?)\];/s', $source, $list);
        $this->assertNotEmpty($list, 'the markup attribute list is where it was');
        foreach (
            ['title', 'data-title', 'data-bs-title', 'data-content', 'data-bs-content', 'data-original-title'] as $attribute
        ) {
            $this->assertStringContainsString("'{$attribute}'", $list[1], "{$attribute} is cleaned as markup");
        }

        // The loop runs for every element: a flag test in front of it is the bypass (data-html="1").
        $this->assertMatchesRegularExpression(
            '/MARKUP_ATTRIBUTES\.forEach\(\(name\) => \{\s+const value = element\.getAttribute\(name\);\s+'
            . 'if \(value !== null && value\.includes\(\'<\'\)\) \{\s+element\.setAttribute\(name, sanitiseReportHtml\(value\)\);/',
            $source
        );
        $this->assertStringNotContainsString("getAttribute(name)?.trim().toLowerCase() === 'true'", $source);
    }

    /**
     * The layout and overlay class tokens a learner could use to cover the report are dropped.
     *
     * @return void
     */
    public function test_layout_and_overlay_classes_are_dropped(): void {
        $source = $this->read('amd/src/report_view.js');

        preg_match('/const LAYOUT_CLASS = new RegExp\((.*?)\n\);/s', $source, $pattern);
        $this->assertNotEmpty($pattern, 'the class deny pattern is where it was');
        $prefixes = [
            'position', 'fixed', 'sticky', 'top', 'bottom', 'start', 'end', 'translate', 'z', 'vh', 'vw', 'min-vh', 'min-vw',
        ];
        foreach ($prefixes as $prefix) {
            $this->assertMatchesRegularExpression('/[:|]' . preg_quote($prefix, '/') . '[|)]/', $pattern[1], "{$prefix}-*");
        }
        foreach (['modal', 'offcanvas', 'popover', 'tooltip', 'w-100', 'h-100', 'mw-100', 'mh-100', 'stretched-link'] as $token) {
            $this->assertStringContainsString($token, $pattern[1], $token);
        }

        // Applied to the class attribute of every allowed element, and present in the bundle.
        $this->assertStringContainsString('!LAYOUT_CLASS.test(token)', $source);
        $this->assertStringContainsString('stretched-link', $this->read('amd/build/report_view.min.js'));
    }

    /**
     * A cell action is placed by a plugin class the sanitiser keeps, inside a cell that contains it.
     *
     * position-absolute stays dropped; the delete icon this plugin draws carries iv-report-cell-action
     * instead, and the report's stylesheet places that class within the cell.
     *
     * @return void
     */
    public function test_cell_actions_are_placed_by_a_kept_plugin_class(): void {
        $source = $this->read('amd/src/report_view.js');
        preg_match('/const LAYOUT_CLASS = new RegExp\((.*?)\n\);/s', $source, $pattern);
        $this->assertNotEmpty($pattern, 'the class deny pattern is where it was');
        preg_match_all("/'([^']*)'/", $pattern[1], $parts);
        $deny = '/' . implode('', $parts[1]) . '/';
        $this->assertSame(1, preg_match($deny, 'position-absolute'), 'position-absolute is no longer dropped');
        $this->assertSame(0, preg_match($deny, 'iv-report-cell-action'), 'the cell action class is dropped');

        foreach (['amd/src/type/base.js', 'amd/src/report.js', 'plugins/contentbank/amd/src/util.js'] as $file) {
            $emitter = $this->read($file);
            $this->assertDoesNotMatchRegularExpression('/position-absolute\s+delete-cell/', $emitter, $file);
            $this->assertMatchesRegularExpression('/iv-report-cell-action\s+delete-cell/', $emitter, $file);
            // Focusable and named, so a keyboard or screen reader user can reach it.
            $this->assertMatchesRegularExpression('/<a href="#" role="button"[^>]*aria-label="\$\{label\}"/s', $emitter, $file);
            $this->assertDoesNotMatchRegularExpression('/<i class="bi bi-trash3[^>]*delete-cell/', $emitter, $file);
        }
        $this->assertStringContainsString(
            'className: "text-center exportable data-cell iv-report-cell"',
            $this->read('amd/src/report.js')
        );
        $bundles = ['amd/build/type/base.min.js', 'amd/build/report.min.js', 'plugins/contentbank/amd/build/util.min.js'];
        foreach ($bundles as $file) {
            $this->assertStringContainsString('iv-report-cell-action', $this->read($file), "{$file} predates the source");
        }

        $css = $this->read('styles.css');
        foreach (['interactivevideo', 'flexbook'] as $module) {
            $this->assertMatchesRegularExpression(
                "/#page-mod-{$module}-report #completiontable td\.iv-report-cell(?:,\n[^{]*| )\{\s+position: relative;/",
                $css,
                "{$module}: the cell is not the action's containing block"
            );
            $this->assertMatchesRegularExpression(
                "/#page-mod-{$module}-report #completiontable td\.iv-report-cell \.iv-report-cell-action(?:,\n[^{]*| )\{\s+"
                    . "position: absolute;/",
                $css,
                "{$module}: the action is not placed"
            );
            // Revealed by opacity, never display: a hidden element cannot take the focus that reveals it.
            $this->assertMatchesRegularExpression(
                "/#page-mod-{$module}-report #completiontable tr:focus-within td\.iv-report-cell \.iv-report-cell-action"
                    . "(?:,\n[^{]*| )\{\s+opacity: 1;/",
                $css,
                "{$module}: keyboard focus does not show the action"
            );
        }
        preg_match('/td\.iv-report-cell \.iv-report-cell-action \{(.*?)\}/s', $css, $base);
        $this->assertStringContainsString('opacity: 0;', $base[1]);
        $this->assertStringNotContainsString('display: none', $base[1]);
    }
}
