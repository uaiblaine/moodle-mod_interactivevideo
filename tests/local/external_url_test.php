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

namespace mod_interactivevideo\local;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The address of a video or poster image is kept only as an absolute http(s) URL.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(external_url::class)]
final class external_url_test extends \advanced_testcase {
    /**
     * Values that must come back empty.
     *
     * @return array
     */
    public static function refused_provider(): array {
        return [
            'javascript' => ['javascript:alert(1)'],
            'javascript mixed case with a space' => [' JaVaScRiPt:alert(1)'],
            'javascript with a tab inside' => ["java\tscript:alert(1)"],
            'javascript after a control character' => ["\x01javascript:alert(1)"],
            'data' => ['data:text/html;base64,PHNjcmlwdD4='],
            'vbscript' => ['vbscript:msgbox(1)'],
            'ftp' => ['ftp://example.com/a.mp4'],
            'file' => ['file:///etc/passwd'],
            'protocol relative' => ['//example.com/a.mp4'],
            'relative' => ['/media/a.mp4'],
            'bare relative' => ['a.mp4'],
            'no host' => ['http:///a.mp4'],
            'scheme only' => ['https:'],
            'a quote that ends an attribute' => ['https://example.com/a" onerror="x'],
            'a space inside' => ['https://example.com/a b.mp4'],
            'a newline inside' => ["https://example.com/a\nb.mp4"],
            'empty' => [''],
            'blank' => ['   '],
        ];
    }

    /**
     * A value that is not an absolute http(s) address is emptied.
     *
     * @param string $value The value.
     * @return void
     */
    #[DataProvider('refused_provider')]
    public function test_a_value_that_is_not_http_is_emptied(string $value): void {
        $this->assertSame('', external_url::clean($value));
    }

    /**
     * A non-empty refused value is reported as refused; an empty one is not, and neither is an accepted one.
     *
     * @return void
     */
    public function test_is_refused_names_only_a_value_with_content(): void {
        $this->assertTrue(external_url::is_refused('javascript:alert(1)'));
        $this->assertFalse(external_url::is_refused(''));
        $this->assertFalse(external_url::is_refused(null));
        $this->assertFalse(external_url::is_refused('https://example.com/a.mp4'));
    }

    /**
     * Addresses that stay, with the control that the refusals above are not a function that empties everything.
     *
     * @return void
     */
    public function test_an_http_or_https_address_is_kept(): void {
        $this->assertSame('https://example.com/a.mp4', external_url::clean('https://example.com/a.mp4'));
        $this->assertSame('http://example.com/a.mp4?x=1&y=2', external_url::clean('http://example.com/a.mp4?x=1&y=2'));
        $this->assertSame('https://www.youtube.com/watch?v=abc', external_url::clean('  https://www.youtube.com/watch?v=abc  '));
        $this->assertSame('', external_url::clean(null));
    }
}
