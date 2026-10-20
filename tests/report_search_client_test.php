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
 * The report table's search folds case and accents in the browser, as the learner search of
 * local_ivanalytics does.
 *
 * Structural, because the plugin has no JavaScript harness: each test reads amd/src/report_base.js for
 * the line that keeps one promise, and the source map for proof that the bundle Moodle serves was built
 * from it. What it pins: the same NFD folding of the cell data (both DataTables search types) and of the
 * typed term; the two-character minimum; the 300 ms debounce with the loading state shown at once in
 * server mode; the column text filters folded too. The behaviour itself (typing "joao" finds "Joao" with
 * a tilde) was not run in a browser by this change.
 *
 * The metadata stays in the class docblock because the plugin still supports 4.5, whose moodle-cs cannot
 * see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class report_search_client_test extends \basic_testcase {
    /**
     * The module's source.
     *
     * @return string
     */
    private function source(): string {
        $source = file_get_contents(__DIR__ . '/../amd/src/report_base.js');
        $this->assertNotFalse($source);
        return $source;
    }

    /**
     * The source the served bundle was built from, from its source map.
     *
     * @return string
     */
    private function built(): string {
        $map = json_decode(file_get_contents(__DIR__ . '/../amd/build/report_base.min.js.map'));
        return implode('', $map->sourcesContent);
    }

    /**
     * Cell data and typed term go through the same NFD fold, and both search types are wrapped.
     *
     * @return void
     */
    public function test_cell_data_and_term_are_folded_alike(): void {
        $source = $this->source();
        $this->assertStringContainsString(
            ".normalize('NFD').replace(/[\\u0300-\\u036f]/g, '').toLowerCase()",
            $source
        );
        $this->assertStringContainsString("['string', 'html'].forEach((type) => {", $source);
        $this->assertStringContainsString(
            '$.fn.dataTable.ext.type.search[type] = (data) => normalise(previous ? previous(data) : data);',
            $source
        );
        $this->assertStringContainsString('api.search(server ? term : normalise(term)).draw();', $source);
        $this->assertStringContainsString('foldSearchTypes();', $source);
    }

    /**
     * One character applies no search; two do.
     *
     * @return void
     */
    public function test_the_two_character_minimum(): void {
        $source = $this->source();
        $this->assertStringContainsString('const SEARCH_MIN_LENGTH = 2;', $source);
        $this->assertStringContainsString(
            'const term = typed.length >= SEARCH_MIN_LENGTH ? typed : \'\';',
            $source
        );
    }

    /**
     * Server mode shows the loading state on the key and waits 300 ms; DataTables' draw counter drops late answers.
     *
     * @return void
     */
    public function test_server_mode_shows_feedback_and_debounces(): void {
        $source = $this->source();
        $this->assertStringContainsString('const SEARCH_DEBOUNCE = 300;', $source);
        $this->assertMatchesRegularExpression(
            '/waiting = true;\s*ReportBase\.setProcessing\(api, true\);\s*timer = setTimeout\(apply, SEARCH_DEBOUNCE\);/',
            $source
        );
        // The bundled DataTables is 1.13, which has no processing() API: calling it threw before the search was
        // scheduled, so typing in a server-side table searched nothing. Only the helper may call it, behind a check.
        $this->assertSame(1, preg_match_all('/\bapi\.processing\(/', $source));
        // Without an "r" in the dom string DataTables 1.13 never creates the processing element to show.
        $this->assertStringContainsString("options.dom = options.dom.replace('>t<', '>rt<');", $source);
        $this->assertStringContainsString("'>t<'row mt-2'", $source);
        $this->assertMatchesRegularExpression(
            "/if \(typeof api\.processing === 'function'\) \{\s*api\.processing\(show\);\s*return;\s*\}\s*"
                . "\\\$\.fn\.dataTable\.ext\.internal\._fnProcessingDisplay\(api\.settings\(\)\[0\], show\);/",
            $source
        );
        $this->assertStringContainsString('searchDelay: SEARCH_DEBOUNCE,', $source);
        $this->assertStringContainsString("input.off('.DT').on('input.ivSearch search.ivSearch'", $source);
        $this->assertStringContainsString('draw: request.draw', file_get_contents(__DIR__ . '/../amd/src/report.js'));
    }

    /**
     * The column text filters fold their terms, for a typed filter and for a select.
     *
     * @return void
     */
    public function test_the_column_filters_fold_their_terms(): void {
        $source = $this->source();
        $this->assertStringContainsString('escapeRegex(normalise(term))', $source);
        $this->assertStringContainsString('regex = terms.map(normalise).join(\'|\');', $source);
    }

    /**
     * The bundle Moodle serves was built from this source.
     *
     * @return void
     */
    public function test_the_bundle_was_built_from_the_source(): void {
        $this->assertSame($this->source(), $this->built());
    }
}
