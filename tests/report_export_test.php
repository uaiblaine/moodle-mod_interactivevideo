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
 * Every CSV and Excel export neutralises formula cells, in source and in the bundles served.
 *
 * Structural, because there is no JavaScript runner in this repository: what is pinned is the rule
 * in spreadsheet_export.js, that each spreadsheet button hands its options through it, that the
 * table on screen does not, and that the rebuilt bundles carry all of it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class report_export_test extends \basic_testcase {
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
     * The rule quotes every OWASP formula trigger and leaves plain numbers alone.
     *
     * @return void
     */
    public function test_the_rule_quotes_every_formula_trigger(): void {
        $source = $this->read('amd/src/spreadsheet_export.js');

        // A tab or carriage return first, or a formula character after any leading whitespace.
        $this->assertStringContainsString('const FORMULA_START = /^[\t\r]|^\s*[=+\-@]/;', $source);
        $this->assertStringContainsString(
            "if (typeof value !== 'string' || !FORMULA_START.test(value) || PLAIN_NUMBER.test(value)) {",
            $source
        );
        $this->assertMatchesRegularExpression('/return \x60\'\$\{value\}\x60;/', $source);
        // The hook covers the header, the footer and every body cell.
        $this->assertStringContainsString('data.header = data.header.map(neutraliseFormula);', $source);
        $this->assertStringContainsString('data.footer = data.footer.map(neutraliseFormula);', $source);
        $this->assertStringContainsString('data.body = data.body.map((row) => row.map(neutraliseFormula));', $source);
        $this->assertStringContainsString('{customizeData: neutraliseExportData}', $source);
    }

    /**
     * Each copy, CSV and Excel button of the report and of the course list goes through the rule.
     *
     * @return void
     */
    public function test_every_spreadsheet_button_is_neutralised(): void {
        foreach (['amd/src/report_base.js' => 6, 'amd/src/manage.js' => 3] as $file => $expected) {
            $source = $this->read($file);
            preg_match_all('/extend: "(?:copyHtml5|csvHtml5|excelHtml5)",(.*?)exportOptions: ([^\n]*)/s', $source, $buttons);
            $this->assertCount($expected, $buttons[0], "{$file}: an export button was added or removed");
            foreach ($buttons[2] as $index => $options) {
                $this->assertMatchesRegularExpression(
                    '/^(?:SpreadsheetExport\.)?spreadsheetSafe\(/',
                    $options,
                    "{$file}: spreadsheet button {$index} exports its cells as they came"
                );
            }
        }
        // The table on screen is not touched: only the export path quotes.
        $this->assertStringNotContainsString('spreadsheet_export', $this->read('amd/src/report.js'));
        $this->assertStringNotContainsString('neutraliseFormula', $this->read('amd/src/report_view.js'));
    }

    /**
     * The bundles Moodle serves carry the rule and its callers.
     *
     * @return void
     */
    public function test_the_bundles_carry_the_rule(): void {
        $bundle = $this->read('amd/build/spreadsheet_export.min.js');
        $this->assertStringContainsString('define("mod_interactivevideo/spreadsheet_export"', $bundle);
        $this->assertStringContainsString('const FORMULA_START=/^[\t\r]|^\s*[=+\-@]/', $bundle);
        $this->assertStringContainsString('{customizeData:neutraliseExportData}', $bundle);

        $report = $this->read('amd/build/report_base.min.js');
        $this->assertStringContainsString('"mod_interactivevideo/spreadsheet_export"', $report);
        $this->assertSame(6, substr_count($report, 'spreadsheetSafe)('), 'the report bundle predates the source');
        $manage = $this->read('amd/build/manage.min.js');
        $this->assertStringContainsString('"mod_interactivevideo/spreadsheet_export"', $manage);
        $this->assertSame(3, substr_count($manage, 'SpreadsheetExport.spreadsheetSafe({'), 'the list bundle predates the source');
    }
}
