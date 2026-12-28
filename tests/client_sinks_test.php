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
            'amd/src/player/bunnystream.js' => [],
            'amd/src/player/soundcloud.js' => [],
            'amd/src/player/rumble.js' => [],
            'amd/src/player/dyntube.js' => [],
            'amd/src/player/sproutvideo.js' => [],
            'amd/src/player/wistia.js' => [],
            'amd/src/player/embediframe.js' => [],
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

        // The server's copy, which classifies a dropped link.
        $lib = $this->source('lib.php');
        $this->assertStringNotContainsString('\/\/iframe|player\.', $lib);
        $this->assertSame(1, substr_count($lib, '\/\/(?:iframe|player)\.mediadelivery\.net'));
    }

    /**
     * The managed Bunny Stream path lives in the companion plugin: no Bunny address pattern is left here but upstream's
     * public adapter and the pages that classify a dropped link.
     *
     * Change that must make it fail: add a Bunny player address to any other file of the plugin's own code.
     *
     * @return void
     */
    public function test_bunny_addresses_are_read_only_where_the_public_adapter_reads_them(): void {
        $root = dirname(__DIR__);
        $allowed = [
            'amd/src/player/bunnystream.js',
            'amd/src/mod_form.js',
            'amd/src/fb_util.js',
            'lib.php',
        ];
        $skipped = '#^(tests|amd/build|js/esm/build|js/esm/vendor|node_modules|vendor|docs)/#';
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if (
                !preg_match('/\.(php|js|ts|mustache)$/', $relative)
                || preg_match($skipped, $relative)
                || str_contains($relative, '/tests/')
                || str_contains($relative, '/amd/build/')
            ) {
                continue;
            }
            if (str_contains(file_get_contents($file->getPathname()), 'mediadelivery.net')) {
                $found[] = $relative;
            }
        }
        $this->assertSame([], array_values(array_diff($found, $allowed)), 'a Bunny address read outside the public adapter');
        // Control: the scan sees the public adapter.
        $this->assertContains('amd/src/player/bunnystream.js', $found);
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

    /**
     * The course page's report modal escapes the activity name before the title.
     *
     * The link's data-title is the raw name through s(), which keeps a numeric entity; the attribute
     * decodes it into a tag, and core/modal's title is HTML.
     *
     * Change that must make it fail: pass `$(this).data('title')` to the language string unescaped again, or read the
     * name with `.data('title')`, which coerces `123`, `null` and `{"a":1}`.
     *
     * @return void
     */
    public function test_report_modal_title_is_escaped(): void {
        $source = $this->source('amd/src/launch.js');
        $this->assertStringNotContainsString("getString('reportfor', 'mod_interactivevideo', \$(this).data('title'))", $source);
        $this->assertDoesNotMatchRegularExpression("/\\.data\\('title'\\)/", $source);
        $this->assertStringContainsString("let activitytitle = \$card.attr('data-title');", $source);
        $this->assertSame(1, substr_count(
            $source,
            "getString('reportfor', 'mod_interactivevideo', \$('<div>')\n"
                . "                    .text(String(\$(this).attr('data-title') ?? '')).html())"
        ));
    }

    /**
     * The import dialogue puts titles and course names into its fields through the DOM.
     *
     * The interaction titles and the course names belong to other activities and courses, and a quote
     * in either ended the attribute it was interpolated into.
     *
     * Change that must make it fail: build the title field with `value="${int.title}"`, or a course option
     * as `<option value="${course.id}">` markup, again.
     *
     * @return void
     */
    public function test_import_dialogue_sets_names_through_the_dom(): void {
        $source = $this->source('amd/src/editannotation.js');
        $this->assertDoesNotMatchRegularExpression('/value="\$\{\s*int\.title\s*\}"/', $source);
        $this->assertSame(1, substr_count($source, "\$inputgroup.find('.name').val(int.title);"));
        $this->assertDoesNotMatchRegularExpression('/<option[^>]*\$\{\s*course\./', $source);
        $this->assertSame(
            1,
            substr_count($source, "\$courseSelect.append(new Option(\x60\${fullname} (\${course.shortname})\x60, course.id));")
        );
    }

    /**
     * The import dialogue asks for no activity's preview while its field is on the placeholder option.
     *
     * The placeholder's value is empty, and the preview page answers an empty id with an error page. The list itself is
     * tested in js/esm/tests/import_rows.test.ts.
     *
     * Change that must make it fail: remove the check of the empty value, or move it below the preview.
     *
     * @return void
     */
    public function test_import_dialogue_opens_no_preview_for_the_placeholder(): void {
        $source = $this->source('amd/src/editannotation.js');
        $start = strpos($source, "root.on('change', '#importcm'");
        $this->assertNotFalse($start);
        $preview = strpos($source, 'view.php?i=', $start);
        $this->assertNotFalse($preview);
        $before = substr($source, $start, $preview - $start);
        $this->assertMatchesRegularExpression('/if \(!\$\(this\)\.val\(\)\) \{\s*return;/', $before);
        $this->assertStringContainsString('describeRows(interactions,', substr($source, $preview, 3000));
    }

    /**
     * The report's filter box escapes its option values, its option labels and its label.
     *
     * The options are learners' profile values and the label a column heading, interpolated into an HTML
     * string; a quote in a value ended the attribute, and a `<` became markup.
     *
     * Change that must make it fail: interpolate `${x}`, `${label}` or `${element.text}` unescaped again.
     *
     * @return void
     */
    public function test_filter_box_escapes_its_text(): void {
        $source = $this->source('amd/src/report_base.js');
        $start = strpos($source, 'static renderFilterBox(element, data, isBS5) {');
        $end = strpos($source, 'static setProcessing(api, show) {', (int) $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $block = substr($source, $start, $end - $start);
        $this->assertDoesNotMatchRegularExpression('/\$\{\s*(x|label|element\.text)\s*\}/', $block);
        $this->assertSame(5, substr_count($block, '${escapeHtml('), 'control: the escaped interpolations');
        $this->assertStringContainsString("import {escapeHtml} from 'mod_interactivevideo/sink_text';", $source);
    }

    /**
     * The sidebar's tooltip HTML is set as an attribute value, not written inside a quoted attribute.
     *
     * format_string() keeps quotes, so a quote in an interaction's title ended the title attribute.
     *
     * Change that must make it fail: write `title="<i class='${prop.icon} ...` into the item's markup again, or
     * join `annotation.formattedtitle` to the icon markup without decoding it to text and escaping it: the
     * tooltip is HTML, and a title stored as `&#60;img ...&#62;` decodes into a tag there.
     *
     * @return void
     */
    public function test_sidebar_tooltip_title_is_an_attribute_value(): void {
        $source = $this->source('amd/src/displaycontent.js');
        $this->assertDoesNotMatchRegularExpression('/title="[^"]*\$\{\s*annotation\.formattedtitle/', $source);
        $this->assertSame(1, substr_count(
            $source,
            "\$navitem.attr('title', \x60<i class='\${prop.icon} iv-mr-2'></i>"
                . "\${escapeHtml(plainText(annotation.formattedtitle))}\x60);"
        ));
    }

    /**
     * The manage page's table builds its cells from the activity name as escaped plain text.
     *
     * format_string() keeps quotes and numeric entities: raw in `data-title`, `title` or `alt` a quote ends
     * the attribute, and in a cell, a numeric entity decodes into a tag. The name is decoded to text, then
     * escaped, wherever it, or another author-set field of the row, reaches markup.
     *
     * Change that must make it fail: interpolate `${row.title}` again in any cell, drop the escaping from the
     * `alt`, or group the rows on the raw `sectionname`.
     *
     * @return void
     */
    public function test_manage_table_escapes_the_name(): void {
        $source = $this->source('amd/src/manage.js');
        $this->assertDoesNotMatchRegularExpression('/\$\{\s*row\.title\s*\}/', $source);
        $this->assertSame(5, substr_count($source, '${escapeHtml(plainText(row.title))}'), 'control: the escaped cells');
        $this->assertSame(1, substr_count($source, "return plainText(row.title);"));
        $this->assertStringContainsString('alt="${escapeHtml(plainText(row.title))}"', $source);
        $this->assertStringContainsString('data-title="${escapeHtml(plainText(row.title))}"', $source);
        $this->assertStringContainsString("dataSrc: (row) => escapeHtml(plainText(row.sectionname)),", $source);
        $this->assertDoesNotMatchRegularExpression(
            '/\$\{\s*(section|type|data|row\.posterimage|row\.editurl)\s*\}/',
            $source
        );
        $this->assertStringContainsString(
            "import {escapeHtml, plainText} from 'mod_interactivevideo/sink_text';",
            $this->source('amd/src/displaycontent.js')
        );
    }

    /**
     * The shared text helpers escape the five markup characters and decode through an inert document.
     *
     * Change that must make it fail: drop the quote replacements from escapeHtml(), or decode with innerHTML
     * on a live element, which loads an image and runs its handler.
     *
     * @return void
     */
    public function test_sink_text_helpers(): void {
        $source = $this->source('amd/src/sink_text.js');
        $this->assertMatchesRegularExpression("/export const escapeHtml = \\(text\\) => String\\(text \\?\\? ''\\)\\s*"
            . "\\.replace\\(\\/&\\/g, '&amp;'\\)\\s*\\.replace\\(\\/<\\/g, '&lt;'\\)\\s*\\.replace\\(\\/>\\/g, '&gt;'\\)\\s*"
            . "\\.replace\\(\\/\"\\/g, '&quot;'\\)\\s*\\.replace\\(\\/'\\/g, '&#39;'\\);/", $source);
        $this->assertStringContainsString(
            "new DOMParser().parseFromString(String(html ?? ''), 'text/html').body.textContent",
            $source
        );
        $this->assertStringNotContainsString('innerHTML', $source);
    }

    /**
     * The remembered caption language is compared with each item, not put into a selector.
     *
     * The codes come from the video provider; a quote in one threw in the selector and aborted the
     * player's onLoaded.
     *
     * Change that must make it fail: find the item with `[data-lang="${lang}"]` again.
     *
     * @return void
     */
    public function test_caption_language_is_not_a_selector(): void {
        $source = $this->source('amd/src/viewannotation.js');
        $this->assertDoesNotMatchRegularExpression('/\[data-lang="\$\{/', $source);
        $this->assertSame(
            1,
            substr_count($source, ".find('[data-lang]').filter((_, el) => el.getAttribute('data-lang') === lang)")
        );
    }

    /**
     * The activity card prints its name into attributes as plain text, through double stashes.
     *
     * format_string() keeps quotes, so `{{{formattedname}}}` inside an attribute, or as a {{#str}}
     * parameter inside one, let a quote in the name end the attribute. Element content keeps the formatted
     * name; the control counts those.
     *
     * Change that must make it fail: put `{{{formattedname}}}` back into an `alt`, `aria-label` or
     * `data-title`, in either design.
     *
     * @return void
     */
    public function test_card_attributes_take_the_plain_name(): void {
        $content = ['templates/card.mustache' => 2, 'templates/cardonly.mustache' => 3];
        foreach ($content as $path => $elements) {
            $source = $this->source($path);
            // An attribute value holding the triple stash, directly or through a {{#str}} parameter.
            $this->assertDoesNotMatchRegularExpression('/=\s*"[^"]*\{\{\{formattedname\}\}\}/', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/\{\{#str\}\}[^{]*\{\{\{formattedname/', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/=\s*"[^"]*\{\{formattedname\}\}/', $source, $path);
            $this->assertSame($elements, substr_count($source, '{{{formattedname}}}'), $path . ': element content');
            $this->assertGreaterThanOrEqual(3, substr_count($source, '{{plainname}}'), $path);
        }
        $this->assertStringNotContainsString('{{formattedname}}', $this->source('templates/activitycard.mustache'));
        $wiring = "'plainname' => \\mod_interactivevideo\\local\\sink_text::plain_name(\$cm->name),";
        $this->assertSame(1, substr_count($this->source('lib.php'), $wiring));
    }

    /**
     * Every JSON block printed into a textarea uses the HEX flags, and the hidden title is escaped.
     *
     * A textarea decodes entities, so a `&lt;` that format_string() kept in a title came out of it as a
     * `<`, which the report then inserted as markup. With JSON_HEX_AMP no `&` reaches the textarea.
     *
     * Change that must make it fail: drop `$inlineflags` from any of these json_encode() calls, or print
     * the title into its textarea without s().
     *
     * @return void
     */
    public function test_textarea_json_uses_the_hex_flags(): void {
        $expected = ['view.php' => 5, 'interactions.php' => 1, 'report.php' => 1, 'manage.php' => 1];
        foreach ($expected as $path => $blocks) {
            $source = $this->source($path);
            $this->assertSame(
                1,
                substr_count($source, '$inlineflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;'),
                $path
            );
            // Each textarea statement, up to its closing tag.
            preg_match_all('/echo \'<textarea\b.*?<\/textarea>\';/s', $source, $matches);
            $json = array_values(array_filter($matches[0], fn($block) => str_contains($block, 'json_encode(')));
            $this->assertCount($blocks, $json, $path . ': control, the JSON blocks');
            foreach ($json as $block) {
                $this->assertMatchesRegularExpression('/json_encode\([^;]*, \$inlineflags\)/', $block, $path);
            }
        }
        $this->assertStringContainsString(
            "'<textarea id=\"titlehidden\" style=\"display: none;\">'\n"
                . '    . s(\mod_interactivevideo\local\sink_text::plain_name($moduleinstance->name))',
            $this->source('view.php')
        );
    }

    /**
     * The start screen's poster is a quoted url() over a value that cannot end it.
     *
     * PARAM_URL keeps parentheses and quotes, and the unquoted url() ended at the first `)`, after
     * which the rest of the value was CSS.
     *
     * Change that must make it fail: unquote the url() in the template, or stop percent-encoding the
     * value in view.php.
     *
     * @return void
     */
    public function test_start_screen_poster_url_is_quoted(): void {
        $template = $this->source('templates/player/startscreen.mustache');
        $this->assertDoesNotMatchRegularExpression('/url\(\{\{/', $template);
        $this->assertSame(1, substr_count($template, "url('{{posterimage}}')"));
        $this->assertSame(1, substr_count(
            $this->source('view.php'),
            "\$moduleinstance->posterimage = \\mod_interactivevideo\\local\\sink_text::css_url(\n"
                . "    clean_param(\$moduleinstance->posterimage ?? '', PARAM_URL)\n);"
        ));
    }

    /**
     * The players that embed from a provider's answer read it inertly and build their iframe through the DOM.
     *
     * The answer of get_from_url is the provider's; its html went to jQuery, which builds markup in the live document
     * (an img with a handler runs even detached), or straight into replaceWith().
     *
     * Change that must make it fail: give `data.html` or `json.html` to `$()` or `replaceWith()` again, or build an
     * iframe in a template, in any of the six players.
     *
     * @return void
     */
    public function test_provider_embeds_are_read_inertly(): void {
        $players = [
            'bunnystream' => 2,
            'soundcloud' => 2,
            'rumble' => 2,
            'dyntube' => 2,
            'sproutvideo' => 2,
            'rutube' => 1,
        ];
        foreach ($players as $name => $reads) {
            $path = "amd/src/player/{$name}.js";
            $source = $this->source($path);
            $this->assertDoesNotMatchRegularExpression('/\$\(\s*(data|json)\.html\s*\)/', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/replaceWith\(\s*(data|json)\.html/', $source, $path);
            // A template literal opening an iframe; \x60 is the backtick.
            $this->assertDoesNotMatchRegularExpression('/replaceWith\(\s*\x60[^\x60]*<iframe/', $source, $path);
            $this->assertSame($reads, preg_match_all('/iframeFromHtml\((data|json)\.html, EMBED_HOSTS\)/', $source), $path);
            $this->assertMatchesRegularExpression(
                "/^import \\{[^}]*\\biframeFromHtml\\b[^}]*\\} from 'mod_interactivevideo\\/player\\/embediframe';$/m",
                $source,
                $path
            );
        }

        // The bundles carry the change: the map of each embeds its rebuilt source.
        foreach (array_merge(array_keys($players), ['embediframe']) as $name) {
            $map = json_decode($this->source("amd/build/player/{$name}.min.js.map"), true);
            $this->assertStringContainsString('iframeFromHtml', $map['sourcesContent'][0] ?? '', "{$name} was not rebuilt");
        }
    }

    /**
     * The shared reader parses with DOMParser and accepts only an https iframe address.
     *
     * Change that must make it fail: drop the https check, or parse with jQuery or innerHTML instead.
     *
     * @return void
     */
    public function test_the_embed_reader_is_inert_and_https_only(): void {
        $source = $this->source('amd/src/player/embediframe.js');
        $this->assertStringContainsString(
            "const source = new DOMParser().parseFromString(html, 'text/html').querySelector('iframe');",
            $source
        );
        $this->assertMatchesRegularExpression("/if \\(url\\.protocol !== 'https:'\\) \\{\\s*return null;/", $source);
        $this->assertStringNotContainsString("from 'jquery'", $source);
        $this->assertStringNotContainsString('innerHTML', $source);
        // The iframe is made by the DOM, its address set as a property.
        $this->assertStringContainsString("const iframe = document.createElement('iframe');", $source);
        $this->assertStringContainsString('iframe.src = src;', $source);
    }

    /**
     * Video ids taken from the author's link are checked or encoded, and reach no markup.
     *
     * Change that must make it fail: drop the id pattern of Rutube or Wistia, or the segment encoding of SproutVideo,
     * or put `${videoId}` into a template again.
     *
     * @return void
     */
    public function test_author_video_ids_are_checked(): void {
        $rutube = $this->source('amd/src/player/rutube.js');
        $this->assertStringContainsString('const VIDEO_ID = /^[A-Za-z0-9_-]+\/?$/;', $rutube);
        $this->assertMatchesRegularExpression('/if \(!VIDEO_ID\.test\(videoId\)\) \{\s*return null;/', $rutube);
        $this->assertStringContainsString("? encodeURIComponent(keys[1].split('&')[0]) : ''", $rutube);
        $this->assertSame(2, substr_count($rutube, 'const link = match ? parseLink(match[1], url) : null;'));

        $wistia = $this->source('amd/src/player/wistia.js');
        $this->assertStringContainsString('return /^[A-Za-z0-9]+$/.test(id) ? id : null;', $wistia);
        $this->assertSame(2, substr_count($wistia, 'const videoId = mediaId(url);'));
        $this->assertStringNotContainsString('wistia_async_${', $wistia);

        $sprout = $this->source('amd/src/player/sproutvideo.js');
        $this->assertStringContainsString(
            "const embedUrl = (videoId) => 'https://videos.sproutvideo.com/embed/' + videoId.split('/').map(encodeURIComponent)",
            $sprout
        );
        $this->assertSame(2, substr_count($sprout, 'iframeurl = embedUrl(videoId);'));
        $this->assertStringNotContainsString('sproutvideo.com/embed/${videoId}', $sprout);

        foreach (['rutube', 'wistia', 'sproutvideo'] as $name) {
            $source = $this->source("amd/src/player/{$name}.js");
            // A template literal holding markup; \x60 is the backtick.
            $this->assertDoesNotMatchRegularExpression('/\x60[^\x60]*<(iframe|div)\b[^\x60]*\x60/', $source, $name);
        }
    }

    /**
     * The iframe content type's editor takes the provider's width and height only as numbers.
     *
     * They become the padding printed inside a style attribute; the server checks it again on save.
     *
     * Change that must make it fail: read `data.width` or `data.height` into the ratio without `measure()`, or write the
     * ratio without a fixed number of decimals.
     *
     * @return void
     */
    public function test_the_iframe_editor_reads_numeric_sizes(): void {
        $source = $this->source('plugins/iframe/amd/src/utils.js');
        $this->assertStringContainsString("const width = data.width === '100%' ? null : measure(data.width);", $source);
        $this->assertStringContainsString('const height = measure(data.height);', $source);
        $this->assertStringContainsString('return Number.isFinite(number) && number >= 0 ? number : null;', $source);
        $this->assertDoesNotMatchRegularExpression('/data\.(height|width)\s*[+\/*]/', $source);
        // A number is written with a fixed number of decimals: String(1e-7) is "1e-7", which the server replaces.
        $this->assertStringContainsString('const text = number.toFixed(4);', $source);
        $this->assertStringContainsString("ratio = toLength(height, 'px') || ratio;", $source);
        $this->assertStringContainsString("ratio = toLength(height / width * 100, '%') || ratio;", $source);
        $this->assertDoesNotMatchRegularExpression("/ratio = [^;]*\+ '(px|%)'/", $source);
        $map = json_decode($this->source('plugins/iframe/amd/build/utils.min.js.map'), true);
        $this->assertStringContainsString('measure(data.height)', $map['sourcesContent'][0] ?? '', 'the bundle was not rebuilt');
    }

    /**
     * The speed and quality a player reports are compared with the menu entries, never put into a selector.
     *
     * The value comes from the player's own events; a quote in it made the interpolated selector throw.
     *
     * Change that must make it fail: build `.changerate[data-rate="${...}"]` or `.changequality[data-quality="${...}"]`
     * again in the player or the editor.
     *
     * @return void
     */
    public function test_player_menu_values_never_reach_a_selector(): void {
        $rate = "$('.changerate').filter((_, el) => el.getAttribute('data-rate') === rate)";
        $quality = "$('.changequality').filter((_, el) => el.getAttribute('data-quality') === quality)";
        foreach (['viewannotation' => [1, 1], 'editannotation' => [1, 0]] as $name => [$rates, $qualities]) {
            $source = $this->source("amd/src/{$name}.js");
            $this->assertDoesNotMatchRegularExpression('/\[data-(rate|quality)="\$\{/', $source, $name);
            $this->assertSame($rates, substr_count($source, $rate), $name);
            $this->assertSame($qualities, substr_count($source, $quality), $name);
            $map = json_decode($this->source("amd/build/{$name}.min.js.map"), true);
            $this->assertStringContainsString($rate, $map['sourcesContent'][0] ?? '', "{$name}: the bundle was not rebuilt");
        }
    }

    /**
     * The import dialogue lists the activities of a course as option text, never as markup.
     *
     * Change that must make it fail: concatenate `${cm.name}` into an `<option>` again.
     *
     * @return void
     */
    public function test_the_import_dialogue_lists_activity_names_as_text(): void {
        $source = $this->source('amd/src/editannotation.js');
        $this->assertDoesNotMatchRegularExpression('/\$\{cm\.name\}/', $source);
        $this->assertDoesNotMatchRegularExpression('/<option value="\$\{cm\.id\}"/', $source);
        $this->assertSame(1, substr_count($source, 'const option = new Option(name, cm.id);'));
        $map = json_decode($this->source('amd/build/editannotation.min.js.map'), true);
        $this->assertStringContainsString('new Option(name, cm.id)', $map['sourcesContent'][0] ?? '', 'the bundle was not rebuilt');
    }

    /**
     * The manage table links an external address only when it is http(s), and loads a poster only from one.
     *
     * Change that must make it fail: print `href="${escapeHtml(data)}"` or the poster's `src` as stored, or drop the
     * rel attribute.
     *
     * @return void
     */
    public function test_manage_table_links_only_external_http_addresses(): void {
        $source = $this->source('amd/src/manage.js');
        $this->assertDoesNotMatchRegularExpression('/href="\$\{escapeHtml\(data\)\}"/', $source);
        $this->assertDoesNotMatchRegularExpression('/<img src="\$\{escapeHtml\(row\.posterimage\)\}"/', $source);
        $this->assertSame(1, substr_count($source, 'const href = externalHref(data);'));
        $this->assertSame(1, substr_count($source, 'target="_blank" rel="noopener noreferrer"'));
        $this->assertSame(1, substr_count($source, '<img src="${escapeHtml(imageSrc(row.posterimage))}"'));

        $helper = $this->source('amd/src/local/safe_href.js');
        $this->assertSame(1, preg_match(
            "/export const externalHref = .*?return url\.protocol === 'http:' \|\| url\.protocol === 'https:'"
                . " \? url\.href : null;/s",
            $helper
        ));
        $this->assertStringContainsString('export const imageSrc', $helper);
        foreach (['manage', 'local/safe_href'] as $name) {
            $map = json_decode($this->source("amd/build/{$name}.min.js.map"), true);
            $this->assertStringContainsString('externalHref', $map['sourcesContent'][0] ?? '', "{$name} was not rebuilt");
        }
    }

    /**
     * The editor's timeline poster is a quoted url(), and view.php's cleaning also applies to interactions.php.
     *
     * Change that must make it fail: build `'url(' + posterimage + ')'` again, or pass the raw column to the editor.
     *
     * @return void
     */
    public function test_the_editor_poster_is_quoted_and_cleaned(): void {
        $source = $this->source('amd/src/editannotation.js');
        $this->assertStringNotContainsString("'url(' + posterimage + ')'", $source);
        $this->assertStringContainsString("'url(\"' + String(posterimage).replace(", $source);
        $map = json_decode($this->source('amd/build/editannotation.min.js.map'), true);
        $this->assertStringContainsString("String(posterimage).replace(", $map['sourcesContent'][0] ?? '', 'not rebuilt');

        $page = $this->source('interactions.php');
        $this->assertStringContainsString(
            "\\mod_interactivevideo\\local\\sink_text::css_url(clean_param(\$moduleinstance->posterimage ?? '', PARAM_URL)),",
            $page
        );
        $this->assertDoesNotMatchRegularExpression('/^\s*\$moduleinstance->posterimage,$/m', $page);
    }

    /**
     * The VdoCipher player encodes the OTP it puts into an address and builds its iframe through the DOM.
     *
     * Change that must make it fail: interpolate `${this.otp}` or `${this.playbackInfo}` raw, or write the iframe as a
     * template string again.
     *
     * @return void
     */
    public function test_the_vdocipher_iframe_is_built_through_the_dom(): void {
        $source = $this->source('amd/src/player/vdocipher.js');
        $this->assertStringContainsString('encodeURIComponent(this.otp)', $source);
        $this->assertStringContainsString('encodeURIComponent(this.playbackInfo)', $source);
        $this->assertDoesNotMatchRegularExpression('/\$\{this\.(otp|playbackInfo)\}/', $source);
        $this->assertDoesNotMatchRegularExpression('/replaceWith\(\s*\x60[^\x60]*<iframe/', $source);
        $this->assertSame(2, substr_count($source, 'buildIframe('));
        $map = json_decode($this->source('amd/build/player/vdocipher.min.js.map'), true);
        $this->assertStringContainsString('buildIframe', $map['sourcesContent'][0] ?? '', 'not rebuilt');
    }

    /**
     * The Viostream player encodes the id it puts into an address and builds its iframe through the DOM.
     *
     * Change that must make it fail: interpolate `${videoId}` raw, or write the iframe as a template string again.
     *
     * @return void
     */
    public function test_the_viostream_iframe_is_built_through_the_dom(): void {
        $source = $this->source('amd/src/player/viostream.js');
        $this->assertSame(2, substr_count($source, 'encodeURIComponent(videoId)'));
        $this->assertSame(2, substr_count($source, 'buildIframe('));
        $this->assertDoesNotMatchRegularExpression('/<iframe/', $source);
        $this->assertStringContainsString("referrerpolicy: 'strict-origin-when-cross-origin'", $source);
        $map = json_decode($this->source('amd/build/player/viostream.min.js.map'), true);
        $this->assertStringContainsString('buildIframe', $map['sourcesContent'][0] ?? '', 'not rebuilt');
    }
}
