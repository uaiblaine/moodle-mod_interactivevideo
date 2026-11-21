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

/**
 * Scanning tests for the client-side HTML sinks of the player, the editor and the report.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Pins the closed client-side HTML sinks, since there is no JavaScript harness here.
 *
 * Each method reads the AMD sources and looks for the one construct that put untrusted text into
 * markup: a third-party answer (a PeerTube instance, a Rutube message, an HLS or Mux manifest) in the
 * player, or a learner's own fields in the report and its exports. Each regex is scoped to its sink,
 * so the rest of a file can change freely.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class client_sinks_test extends \advanced_testcase {
    /**
     * Read a source file of the plugin.
     *
     * @param string $path Path relative to the plugin root.
     * @return string The file contents.
     */
    private function source(string $path): string {
        $file = dirname(__DIR__) . '/' . $path;
        $this->assertFileExists($file);
        return file_get_contents($file);
    }

    /**
     * The line number of a byte offset.
     *
     * @param string $source The file contents.
     * @param int $offset The byte offset.
     * @return int The 1-based line number.
     */
    private function line_of(string $source, int $offset): int {
        return substr_count(substr($source, 0, $offset), "\n") + 1;
    }

    /**
     * The PeerTube iframe is built from a checked embed path, through the DOM.
     *
     * The instance is not allowlisted, so its API answer is attacker data; its embedPath went into the
     * src of an iframe built as a string.
     *
     * Change that must make it fail: interpolate `${videoInfo.embedPath}` into the iframe address again.
     *
     * @return void
     */
    public function test_peertube_embed_path_is_checked(): void {
        $source = $this->source('amd/src/player/peertube.js');
        $this->assertDoesNotMatchRegularExpression('/\$\{\s*videoInfo\.embedPath\s*\}/', $source);
        // A template literal opening an iframe; \x60 is the backtick.
        $this->assertDoesNotMatchRegularExpression('/replaceWith\(\s*\x60[^\x60]*<iframe/', $source);
        $this->assertSame(2, preg_match_all('/=\s*embedUrl\(domain,\s*videoInfo\.embedPath\)/', $source));
        $this->assertSame(2, substr_count($source, "startsWith('/videos/embed/')"));
    }

    /**
     * Every Rutube message listener checks the sender before reading the message.
     *
     * Change that must make it fail: delete the `fromPlayer()` guard from either listener, or the origin
     * test from `fromPlayer()`.
     *
     * @return void
     */
    public function test_rutube_listeners_check_sender(): void {
        $source = $this->source('amd/src/player/rutube.js');
        $listeners = preg_match_all("/addEventListener\('message'/", $source);
        $guarded = preg_match_all(
            "/addEventListener\('message', function\(event\) \{\s*if \(!fromPlayer\(event, self\.player\)\) \{\s*return;/",
            $source
        );
        $this->assertSame(2, $listeners);
        $this->assertSame($listeners, $guarded);
        $this->assertMatchesRegularExpression(
            "/const fromPlayer = \(event, iframe\) => event\.origin === 'https:\/\/rutube\.ru'\s*"
                . "&& Boolean\(iframe\) && event\.source === iframe\.contentWindow;/",
            $source
        );
    }

    /**
     * Provider caption and quality values reach the menus as text and attribute values only.
     *
     * Change that must make it fail: build a menu entry with `${qualitiesLabel[i]}`, `${caption.label}`
     * or a `data-quality="${...}"` attribute in a template again.
     *
     * @return void
     */
    public function test_provider_labels_are_not_interpolated(): void {
        foreach (['amd/src/viewannotation.js', 'amd/src/editannotation.js'] as $path) {
            $source = $this->source($path);
            $this->assertDoesNotMatchRegularExpression('/\$\{\s*qualitiesLabel\b/', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/\$\{\s*caption\.(label|code)\b/', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/<a\b[^>]*data-(quality|lang)="\$\{/', $source, $path);
            $this->assertMatchesRegularExpression(
                '/\.append\(document\.createTextNode\(qualitiesLabel\[i\]\)\)/',
                $source,
                $path
            );
        }
        $this->assertMatchesRegularExpression(
            '/\.append\(document\.createTextNode\(caption\.label\)\)/',
            $this->source('amd/src/viewannotation.js')
        );
    }

    /**
     * No named file assigns innerHTML, outside the allowlist.
     *
     * Assigning innerHTML parses the value in the live document, so an image or handler in it runs even
     * on a detached element: the export formatters did that with every report cell. The allowlist holds
     * receivers whose value is built from language strings and numbers only.
     *
     * Change that must make it fail: put `div.innerHTML = data;` back into any export formatter.
     *
     * @return void
     */
    public function test_no_inner_html_assignment(): void {
        $files = [
            'amd/src/player/peertube.js' => [],
            'amd/src/player/rutube.js' => [],
            'amd/src/viewannotation.js' => [],
            'amd/src/editannotation.js' => [],
            'amd/src/report.js' => [],
            'amd/src/manage.js' => [],
            'amd/src/report_outcomes.js' => [],
            // The footer cells: language strings, counts and percentages computed in the browser or
            // cast with Number() from the server's aggregates.
            'amd/src/report_base.js' => ['/\.footer\(\)$/', '/^cell$/'],
        ];
        $found = [];
        foreach ($files as $path => $allowed) {
            $source = $this->source($path);
            preg_match_all('/([^\s=;]+)\.innerHTML\s*=(?!=)/', $source, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$receiver, $offset]) {
                foreach ($allowed as $pattern) {
                    if (preg_match($pattern, $receiver)) {
                        continue 2;
                    }
                }
                $found[] = $path . ':' . $this->line_of($source, $offset) . ' ' . $receiver;
            }
        }
        $this->assertSame([], $found, 'innerHTML assigned outside the allowlist');
    }

    /**
     * The report's plain identity columns display their value as text.
     *
     * A user field such as idnumber can be edited by the learner when the auth plugin allows it, and the
     * column returned it as the cell's HTML. A custom profile field's formatted value stays HTML: the
     * server renders it with the field's own display_data().
     *
     * Change that must make it fail: return `data` unescaped from the identity column's renderer.
     *
     * @return void
     */
    public function test_identity_columns_render_text(): void {
        $source = $this->source('amd/src/report.js');
        $start = strpos($source, "\$identitycolumn.each(function() {");
        $end = strpos($source, 'columns = columns.concat([', (int) $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $block = substr($source, $start, $end - $start);
        $this->assertDoesNotMatchRegularExpression('/return data;/', $block);
        $this->assertSame(2, substr_count($block, 'return plainText(data, type);'));
        $this->assertStringContainsString(
            "type === 'display' ? \$.fn.dataTable.render.text().display(data) : data",
            $block
        );
    }

    /**
     * Learner and activity names are escaped before a confirmation, a toast or a modal title.
     *
     * core/modal's setTitle() and setBody(), the confirmation dialogues and core/toast all insert HTML,
     * and these names are plain text.
     *
     * Change that must make it fail: pass the row's fullname or the header text to the language string
     * unescaped again, in any of the three files.
     *
     * @return void
     */
    public function test_names_are_escaped_for_dialogues(): void {
        $report = $this->source('amd/src/report.js');
        $this->assertMatchesRegularExpression(
            "/let userfullname = escapeText\(\(tabledata\.row\(\\\$this\.closest\('tr'\)\)\.data\(\) \|\| \{\}\)\.fullname\);/",
            $report
        );
        $this->assertMatchesRegularExpression(
            "/let title = escapeText\(\\\$this\.closest\('table'\)\.find\('th'\)\.eq\(cellIndex\)\.text\(\)\);/",
            $report
        );
        $this->assertDoesNotMatchRegularExpression(
            "/'reportfor', 'mod_interactivevideo', \\\$this\.data\('title'\)\)/",
            $this->source('amd/src/manage.js')
        );
        $this->assertDoesNotMatchRegularExpression(
            '/const title = row\.fullname \|\|/',
            $this->source('amd/src/report_outcomes.js')
        );
    }

    /**
     * The Bunny URL pattern groups its two hosts, so the video id is always the first group.
     *
     * Ungrouped, the alternation matched any "https://iframe" prefix with no capture at all.
     *
     * Change that must make it fail: drop the `(?:...)` around `iframe|player` in any of the three copies.
     *
     * @return void
     */
    public function test_bunny_pattern_groups_its_hosts(): void {
        $count = 0;
        foreach (['amd/src/player/bunnystream.js', 'amd/src/mod_form.js'] as $path) {
            $source = $this->source($path);
            $this->assertStringNotContainsString('\/\/iframe|player\.', $source, $path);
            $count += substr_count($source, '\/\/(?:iframe|player)\.mediadelivery\.net');
        }
        $this->assertSame(3, $count);
    }

    /**
     * The tooltip titles escape ampersands before the entities the other replacements write.
     *
     * Escaped last, the ampersand step re-escaped those entities, so a formatted title that carries
     * markup showed it as text.
     *
     * Change that must make it fail: move `.replace(/&/g, '&amp;')` back to the end of either chain.
     *
     * @return void
     */
    public function test_tooltip_titles_escape_ampersands_first(): void {
        foreach (['amd/src/type/base.js', 'plugins/chapter/amd/src/main.js'] as $path) {
            $source = $this->source($path);
            preg_match_all('/title = title\.replace\(\/(.)\/g/', $source, $matches);
            $this->assertSame(['&'], $matches[1], $path);
            $this->assertDoesNotMatchRegularExpression("/\.replace\(\/&\/g, '&amp;'\);/", $source, $path);
        }
    }

    /**
     * The report's interaction cell rewrites a detail's reportView only when the detail has one.
     *
     * A completion detail without reportView (a game's progress entry, for one) threw on the first
     * replace() and the table never finished loading. The guard is pinned in the source and in the
     * rebuilt bundle's embedded source; the control is that the rewrites themselves are still there.
     * Change that must make it fail: drop the empty-text default, or move it below a renderer.
     *
     * @return void
     */
    public function test_a_detail_without_report_view_renders(): void {
        $guard = "if (typeof details.reportView !== 'string') {\n                            details.reportView = '';";
        $source = $this->source('amd/src/report.js');
        $at = strpos($source, $guard);
        $this->assertNotFalse($at, 'a detail without a reportView reaches the renderers as undefined');
        $this->assertSame(5, substr_count($source, 'details.reportView = details.reportView.replace('), 'control');
        // Before the Bootstrap rewrite and before a content type's own renderer, which read it as a string too.
        $this->assertGreaterThan($at, strpos($source, 'details.reportView = details.reportView.replace('));
        $this->assertGreaterThan($at, strpos($source, 'module.renderReportView('));

        $map = json_decode($this->source('amd/build/report.min.js.map'), true);
        $this->assertStringContainsString($guard, $map['sourcesContent'][0] ?? '', 'the bundle was not rebuilt');
    }
}
