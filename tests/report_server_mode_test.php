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
 * The report's JavaScript in server mode keeps the promises docs/report-paging.md makes for it.
 *
 * Structural, because the plugin has no JavaScript harness: each test reads the source for the line
 * that keeps one promise, and the source map for proof that the bundle Moodle serves was built from it.
 * What it pins: a content type is never handed one page as if it were its population (section 5); the
 * selection survives a draw and stays capped at 20; a write reloads the page rather than patching it;
 * the filters reach the server, not ext.search; a saved state stays within the server's limits; copy
 * exists in client mode only; and an interaction column sorts by a number, in the browser only.
 *
 * The metadata stays in the class docblock because the plugin still supports 4.5, whose moodle-cs
 * cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class report_server_mode_test extends \basic_testcase {
    /**
     * A plugin file's contents.
     *
     * @param string $path Relative to the plugin root.
     * @return string
     */
    private function read(string $path): string {
        $source = file_get_contents(__DIR__ . '/../' . $path);
        $this->assertNotFalse($source, $path);
        return $source;
    }

    /**
     * The source a bundle was built from, as its source map embeds it.
     *
     * @param string $path The map, relative to the plugin root.
     * @return string
     */
    private function built(string $path): string {
        $map = json_decode($this->read($path));
        return implode('', $map->sourcesContent);
    }

    /**
     * A content type gets every row of its population or none: whole up to the limit, the page only when
     * it declares reportScope 'server', and otherwise a "choose a group" notice instead of the call.
     *
     * @return void
     */
    public function test_a_content_type_is_never_handed_one_page_as_its_population(): void {
        $base = $this->read('amd/src/type/base.js');
        $this->assertMatchesRegularExpression("/static get reportScope\(\) \{\s*return 'rows';\s*\}/", $base);

        $report = $this->read('amd/src/report.js');
        foreach (
            [
                'if (max > 0 && tabledata.page.info().recordsTotal <= max) {',
                'const rows = await requestAllRows();',
                "if (instance.constructor && instance.constructor.reportScope === 'server') {",
                "const message = await getString('reportchoosegroup', 'mod_interactivevideo', access.maxlearners);",
                'let tabledatajson = serverMode ? null : tabledata.rows().data().toArray();',
                'showReportView(module, theAnnotation, tabledatajson, root);',
            ] as $line
        ) {
            $this->assertStringContainsString($line, $report);
        }
        // The two call sites both go through the helper; no direct call with the table's rows is left.
        $this->assertSame(2, substr_count($report, '.displayReportView('), 'the helper\'s two calls');
        $this->assertStringContainsString("reportScope === 'server'", $this->built('amd/build/report.min.js.map'));
        $this->assertStringContainsString("return 'rows';", $this->built('amd/build/type/base.min.js.map'));
    }

    /**
     * In server mode nothing loads every row up front, and the filters go to the server, not ext.search.
     *
     * @return void
     */
    public function test_server_mode_pages_and_filters_on_the_server(): void {
        $report = $this->read('amd/src/report.js');
        $this->assertStringContainsString("methodname: 'mod_interactivevideo_get_report_page',", $report);
        $server = strpos($report, 'if (serverMode) {' . "\n" . '            // The server applies the filters');
        $this->assertNotFalse($server, 'the server branch of the filter wiring');
        $else = strpos($report, '} else {', $server);
        $branch = substr($report, $server, $else - $server);
        $this->assertStringContainsString('ReportBase.registerServerFilters(tabledata);', $branch);
        $this->assertStringNotContainsString('registerSearchFilters', $branch);
        $this->assertStringContainsString('ReportBase.registerSearchFilters(tabledata, columns);', substr($report, $else, 600));

        $base = $this->read('amd/src/report_base.js');
        $this->assertStringContainsString('serverSide: true,', $base);
        $this->assertStringContainsString('processing: true,', $base, 'every request shows at once that it runs');
        // The search waits as the analytics learner search does: 300 ms after the last key.
        $this->assertStringContainsString('const SEARCH_DEBOUNCE = 300;', $base);
        $this->assertStringContainsString('searchDelay: SEARCH_DEBOUNCE,', $base);
    }

    /**
     * The selection is kept across draws, still capped at 20, and a write reloads the server's page.
     *
     * @return void
     */
    public function test_the_selection_and_the_writes_in_server_mode(): void {
        $base = $this->read('amd/src/report_base.js');
        foreach (
            [
                'const selection = new Map();',
                'selection.set(String(row.id), row.completionid);',
                'tabledata.rows((index, row) => selection.has(String(row.id))).every(function() {',
                'const count = serverSide ? selection.size : selectedRows.count();',
                'if (count > 0 && count <= 20) {',
                'let selectedIds = serverSide ? [...selection.values()] : selectedData.map(x => x.completionid);',
                'tabledata.ajax.reload(null, false);',
            ] as $line
        ) {
            $this->assertStringContainsString($line, $base);
        }
        // Single reset, bulk delete and XP save each reload rather than patch the row.
        $this->assertSame(3, substr_count($base, 'ReportBase.reloadServerTable(tabledata);'));
        $this->assertStringContainsString('ReportBase.reloadServerTable(tabledata);', $this->read('amd/src/report.js'));
        $this->assertStringContainsString('selection.size', $this->built('amd/build/report_base.min.js.map'));
    }

    /**
     * A state saved by the client-side table cannot ask the server for an unsorted column or for "All".
     *
     * @return void
     */
    public function test_a_saved_state_stays_within_the_servers_limits(): void {
        $base = $this->read('amd/src/report_base.js');
        $this->assertStringContainsString(
            'state.order = (state.order || []).filter((entry) => serverSide.isOrderable(entry[0]));',
            $base
        );
        $this->assertStringContainsString(
            'state.length = length > 0 ? Math.min(length, ReportBase.SERVER_MAX_LENGTH) : 25;',
            $base
        );
        $this->assertStringContainsString('static SERVER_MAX_LENGTH = 100;', $base);
    }

    /**
     * Copy is offered in client mode only, where the browser holds every row it copies.
     *
     * @return void
     */
    public function test_copy_is_offered_in_client_mode_only(): void {
        $this->assertStringContainsString(
            "button => button.extend === 'colvis' || (!serverMode && button.extend === 'copyHtml5')",
            $this->read('amd/src/report.js')
        );
    }

    /**
     * An interaction column sorts by a number from the completion detail, in the browser only.
     *
     * @return void
     */
    public function test_an_interaction_column_sorts_by_a_number(): void {
        $sort = $this->read('amd/src/report_sort.js');
        foreach (
            [
                "if (!detail || detail.deleted) {\n        return -1;",
                'const percentage = numberOrNull(detail.percentage);',
                'const xp = numberOrNull(detail.xp);',
                'return completed.indexOf(String(itemid)) >= 0 ? 1 : 0;',
            ] as $line
        ) {
            $this->assertStringContainsString($line, $sort);
        }
        $this->assertLessThan(strpos($sort, 'numberOrNull(detail.xp)'), strpos($sort, 'numberOrNull(detail.percentage)'));

        $report = $this->read('amd/src/report.js');
        $this->assertStringContainsString('orderable: !serverMode && Boolean(access.interactionsort),', $report);
        $this->assertMatchesRegularExpression(
            "/if \(rtype === 'sort' \|\| rtype === 'type'\) \{\s*return interactionSortValue\(row, itemid\);/",
            $report
        );
        // The sort value comes before the content type's renderer, which it never calls.
        $this->assertLessThan(strpos($report, 'module.renderReportView('), strpos($report, 'interactionSortValue(row, itemid)'));
        $this->assertStringContainsString('interactionSortValue', $this->built('amd/build/report.min.js.map'));
    }
}
