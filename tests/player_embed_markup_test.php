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
 * Provider players read the embed address from the oEmbed answer through one helper, never by building its markup.
 *
 * The plugin has no JavaScript test harness, so this reads the AMD sources, and the built source maps to show that the
 * bundles were rebuilt from them.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class player_embed_markup_test extends \basic_testcase {
    /**
     * Read a file of the plugin.
     *
     * @param string $path The path, relative to the plugin.
     * @return string
     */
    private function read_file(string $path): string {
        $file = dirname(__DIR__) . '/' . $path;
        $this->assertFileExists($file);
        return file_get_contents($file);
    }

    /**
     * The players that embed from an answer, with the hosts each one accepts.
     *
     * @return array[]
     */
    public static function player_provider(): array {
        return [
            'bunnystream' => ['bunnystream', "['iframe.mediadelivery.net', 'player.mediadelivery.net']"],
            'dyntube' => ['dyntube', "['dyntube.com']"],
            'rumble' => ['rumble', "['rumble.com']"],
            'rutube' => ['rutube', "['rutube.ru']"],
            'soundcloud' => ['soundcloud', "['soundcloud.com']"],
            'sproutvideo' => ['sproutvideo', "['sproutvideo.com', 'vids.io']"],
        ];
    }

    /**
     * Each of these players names its hosts and passes them to the helper every time it reads an answer.
     *
     * @dataProvider player_provider
     * @param string $player The player's module name.
     * @param string $hosts The hosts, as the source writes them.
     */
    public function test_player_reads_the_answer_through_the_helper(string $player, string $hosts): void {
        $source = $this->read_file("amd/src/player/{$player}.js");
        $this->assertStringContainsString("const EMBED_HOSTS = {$hosts};", $source);
        $this->assertMatchesRegularExpression('/iframeFromHtml\((data|json)\.html, EMBED_HOSTS\)/', $source);

        $map = json_decode($this->read_file("amd/build/player/{$player}.min.js.map"), true);
        $this->assertSame($source, $map['sourcesContent'][0], "Run grunt: the {$player} bundle is not built from its source.");
    }

    /**
     * No player hands an answer's html to jQuery, or calls the helper without the provider's hosts.
     */
    public function test_no_player_builds_the_answer_markup(): void {
        $files = glob(dirname(__DIR__) . '/amd/src/player/*.js');
        $this->assertGreaterThan(20, count($files));
        foreach ($files as $file) {
            $source = file_get_contents($file);
            $name = basename($file);
            $this->assertDoesNotMatchRegularExpression('/(\$|replaceWith|\.html|append)\(\s*\w+\.html\s*\)/', $source, $name);
            $this->assertDoesNotMatchRegularExpression('/iframeFromHtml\([^(),]+\)/', $source, $name);
        }
    }

    /**
     * The helper accepts an https address on one of the given hosts, and returns the address as it was parsed.
     */
    public function test_helper_checks_the_address(): void {
        $source = $this->read_file('amd/src/player/embediframe.js');
        $checks = [
            '!Array.isArray(allowedHosts) || allowedHosts.length === 0',
            "url.protocol !== 'https:'",
            "url.username !== '' || url.password !== ''",
            '!servedBy(url.hostname, allowedHosts)',
        ];
        foreach ($checks as $check) {
            $this->assertMatchesRegularExpression('/if \(' . preg_quote($check, '/') . '\) \{\s*return null;/', $source, $check);
        }
        $this->assertStringContainsString("return name !== '' && (hostname === name || hostname.endsWith('.' + name));", $source);
        $this->assertStringContainsString("return {src: url.href, width: size('width'), height: size('height')};", $source);

        $map = json_decode($this->read_file('amd/build/player/embediframe.min.js.map'), true);
        $this->assertSame($source, $map['sourcesContent'][0], 'Run grunt: the helper bundle is not built from its source.');
    }
}
