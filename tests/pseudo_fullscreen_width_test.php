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
 * The simulated fullscreen spans the viewport, whatever width the page layout gave the player.
 *
 * viewannotation.js sets an inline width on #wrapper for the page (the video's ratio times the viewport
 * height). An inline width beats the stylesheet's width: 100% for the pinned wrapper, and the same rule
 * releases max-width, so on an iPhone or in the app's web view, where fullscreen is simulated, the player
 * came out 1164 px wide on a 375 px portrait screen and 414 px wide on an 844 px landscape one. The fix
 * lives in amd/src/fullscreen.js: entering the simulated mode keeps that width aside and removes it, and
 * leaving puts it back. There is no JavaScript test harness here, so these assertions read the source and
 * the bundle's source map, which is also the proof that the bundle was rebuilt.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class pseudo_fullscreen_width_test extends \basic_testcase {
    /**
     * The body of simulate() in a fullscreen module source.
     *
     * @param string $source The module source.
     * @return string
     */
    private function simulate_body(string $source): string {
        $start = strpos($source, 'const simulate = (on) => {');
        $this->assertNotFalse($start, 'simulate() has moved or been renamed');
        $end = strpos($source, 'report();', $start);
        $this->assertNotFalse($end);

        return substr($source, $start, $end - $start);
    }

    /**
     * The sources to check: the module itself and the copy embedded in its rebuilt bundle's map.
     *
     * @return array Label => source text.
     */
    private function sources(): array {
        $source = file_get_contents(__DIR__ . '/../amd/src/fullscreen.js');
        $this->assertNotEmpty($source);
        $map = json_decode(file_get_contents(__DIR__ . '/../amd/build/fullscreen.min.js.map'), true);
        $this->assertIsArray($map);
        $this->assertNotEmpty($map['sourcesContent'][0] ?? '', 'the bundle map carries no source');

        return ['amd/src' => $source, 'amd/build map' => $map['sourcesContent'][0]];
    }

    /**
     * Entering the simulated mode keeps the page width aside and removes it from the wrapper.
     *
     * Change that must make it fail: delete the removeProperty('width') line, or stop keeping the width.
     *
     * @return void
     */
    public function test_entering_removes_the_page_width(): void {
        foreach ($this->sources() as $label => $source) {
            $body = $this->simulate_body($source);
            $this->assertMatchesRegularExpression(
                "/if \\(on\\) \\{\\s*pageWidth = wrapper\\.style\\.width;\\s*wrapper\\.style\\.removeProperty\\('width'\\);/",
                $body,
                "$label: the pinned wrapper keeps the page's inline width and does not span the screen"
            );
        }
    }

    /**
     * Leaving the simulated mode gives the page layout its width back.
     *
     * Change that must make it fail: delete the line that writes the kept width back.
     *
     * @return void
     */
    public function test_leaving_restores_the_page_width(): void {
        foreach ($this->sources() as $label => $source) {
            $body = $this->simulate_body($source);
            $this->assertMatchesRegularExpression(
                "/else if \\(pageWidth !== null\\) \\{\\s*wrapper\\.style\\.width = pageWidth;\\s*pageWidth = null;/",
                $body,
                "$label: after the simulated fullscreen the player loses the width the page layout gave it"
            );
        }
    }
}
