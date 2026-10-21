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
 * The export buttons keep the owner's promises: feedback at once, one export at a time, a file built in
 * the tab above the limit, and nothing left behind.
 *
 * Structural, because the plugin has no JavaScript harness: each test reads amd/src/report_tab_export.js
 * for the line that keeps one promise, and the source map for proof that the bundle Moodle serves was
 * built from it. What it pins: the buttons lock and the progress shows before any request; a second click
 * is dropped; the server's file is fetched rather than posted; the tab asks for chunks until the last one,
 * stops between chunks on Cancel, and warns before a file that needs a lot of memory; the CSV carries a
 * byte order mark; the object URL is revoked; the cells are written as the server escaped them.
 *
 * The metadata stays in the class docblock because the plugin still supports 4.5, whose moodle-cs cannot
 * see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class report_tab_export_client_test extends \basic_testcase {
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
     * The module's source.
     *
     * @return string
     */
    private function source(): string {
        return $this->read('amd/src/report_tab_export.js');
    }

    /**
     * A click locks the buttons and shows the progress before anything is asked of the server, and a
     * second click while an export runs is dropped; the buttons come back however the export ends.
     *
     * @return void
     */
    public function test_a_click_shows_feedback_at_once_and_only_once(): void {
        $source = $this->source();
        $this->assertMatchesRegularExpression(
            '/if \(state\.busy\) \{\s*return;\s*\}\s*state\.busy = true;\s*state\.cancelled = false;\s*'
                . '(\/\/[^\n]*\n\s*)*setBusy\(ui, true\);\s*try \{/',
            $source
        );
        $this->assertMatchesRegularExpression(
            '/\} finally \{\s*state\.busy = false;\s*state\.controller = null;\s*setBusy\(ui, false\);\s*\}/',
            $source
        );
        $this->assertStringContainsString('button.disabled = busy;', $source);
        $this->assertStringContainsString("ui.progress.classList.toggle('d-none', !busy);", $source);
        // Every submission goes through the module, never a plain post.
        $this->assertStringContainsString("form.addEventListener('submit', (e) => e.preventDefault());", $source);
    }

    /**
     * Up to the limit the server's file is fetched as a blob and saved under the name the server gives;
     * a page in place of an attachment is an error, not a download.
     *
     * @return void
     */
    public function test_the_servers_file_is_fetched_not_posted(): void {
        $source = $this->source();
        $this->assertStringContainsString("const response = await fetch(form.action, {", $source);
        $this->assertStringContainsString("if (!response.ok || !/^\\s*attachment/i.test(disposition)) {", $source);
        $this->assertStringContainsString(
            "save(blob, filenameFromDisposition(disposition) || 'report' + EXTENSION[format]);",
            $source
        );
        $this->assertStringContainsString("if (form.dataset.tabexport === '1') {", $source);
    }

    /**
     * Above the limit the tab asks for chunks after the last id it has until the server says done, stops
     * between chunks on Cancel, and warns before a file whose estimate is above the named threshold.
     *
     * @return void
     */
    public function test_the_tab_reads_every_chunk_and_stops_on_cancel(): void {
        $source = $this->source();
        foreach (
            [
                "const CHUNK_SERVICE = 'mod_interactivevideo_get_report_export_chunk';",
                // Each module's page names its own service and the id it takes (report_module).
                'const service = form.dataset.chunkservice || CHUNK_SERVICE;',
                "[form.dataset.chunkidparam || 'instanceid']: Number(form.dataset.chunkid || form.dataset.instanceid),",
                'export const CHUNK_SIZE = 5000;',
                'while (!done) {',
                'args.cursor = chunk.nextcursor;',
                'done = chunk.done;',
                'if (bytes > MEMORY_WARNING_BYTES && !(await confirmLarge(ui, state, total, bytes))) {',
                'export const MEMORY_WARNING_BYTES = 256 * 1024 * 1024;',
            ] as $line
        ) {
            $this->assertStringContainsString($line, $source);
        }
        $this->assertMatchesRegularExpression(
            '/const chunk = await Ajax\.call\(\[\{methodname: service, args\}\]\)\[0\];\s*'
                . '(\/\/[^\n]*\n\s*)*if \(state\.cancelled\) \{\s*return;\s*\}/',
            $source
        );
        $this->assertMatchesRegularExpression(
            '/const cancel = \(state\) => \{\s*state\.cancelled = true;\s*'
                . 'if \(state\.controller\) \{\s*state\.controller\.abort\(\);/',
            $source
        );
        // The service's cap and the client's chunk agree.
        $this->assertSame(5000, \mod_interactivevideo\local\report_export::CHUNK_SIZE);
    }

    /**
     * The CSV starts with a byte order mark, the cells are written as the server escaped them, and the
     * object URL is revoked once the download has it.
     *
     * @return void
     */
    public function test_the_file_is_written_verbatim_and_its_url_revoked(): void {
        $source = $this->source();
        $this->assertStringContainsString("this.parts = ['\\uFEFF' + csvLine(columns)];", $source);
        $this->assertStringContainsString('setTimeout(() => URL.revokeObjectURL(url), REVOKE_DELAY_MS);', $source);
        // The server escapes formulas; the client must neither escape again nor import the browser-side escape.
        $this->assertStringNotContainsString('neutraliseFormula', $source);
        $this->assertStringNotContainsString('spreadsheet_export', $source);
    }

    /**
     * The report page starts the module, the template carries what it reads, and the bundle was rebuilt.
     *
     * @return void
     */
    public function test_the_page_wires_the_module_and_the_bundle_is_current(): void {
        $this->assertStringContainsString(
            "initExport(document.querySelector('[data-region=\"reportexport\"]'));",
            $this->read('amd/src/report.js')
        );
        $template = $this->read('templates/reportexport.mustache');
        foreach (
            [
                'data-region="reportexport-form"',
                'data-instanceid="{{instanceid}}"',
                'data-chunkservice="{{chunkservice}}" data-chunkidparam="{{chunkidparam}}" data-chunkid="{{chunkid}}"',
                'data-tabexport="{{#tabexport}}1{{/tabexport}}{{^tabexport}}0{{/tabexport}}"',
                'data-region="reportexport-progress"',
                'data-action="reportexport-cancel"',
                'data-action="reportexport-continue"',
            ] as $fragment
        ) {
            $this->assertStringContainsString($fragment, $template);
        }
        $this->assertSame($this->source(), $this->built('amd/build/report_tab_export.min.js.map'));
        $this->assertStringContainsString('initExport(', $this->built('amd/build/report.min.js.map'));
    }
}
