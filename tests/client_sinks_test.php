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
}
