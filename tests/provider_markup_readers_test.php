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
 * Pins the page code that reads addresses out of the DOM or out of a provider's markup.
 *
 * There is no JavaScript harness here, so each method reads the AMD sources, and the built source maps to prove the
 * bundles were rebuilt from them.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class provider_markup_readers_test extends \basic_testcase {
    /** @var string[] The players that embed from a provider's answer, each with its hosts. */
    const PLAYERS = [
        'bunnystream' => "const EMBED_HOSTS = ['iframe.mediadelivery.net', 'player.mediadelivery.net'];",
        'dyntube' => "const EMBED_HOSTS = ['dyntube.com'];",
        'soundcloud' => "const EMBED_HOSTS = ['soundcloud.com'];",
        'rutube' => "const EMBED_HOSTS = ['rutube.ru'];",
        'rumble' => "const EMBED_HOSTS = ['rumble.com'];",
        'sproutvideo' => "const EMBED_HOSTS = ['sproutvideo.com', 'vids.io'];",
    ];

    /**
     * Read a file of the plugin.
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
     * The source a built bundle was made from, as its source map embeds it.
     *
     * @param string $path The bundle's map, relative to the plugin root.
     * @return string The embedded source.
     */
    private function built(string $path): string {
        $map = json_decode($this->source($path), true);
        return $map['sourcesContent'][0] ?? '';
    }

    /**
     * Every AMD source of the plugin and its subplugins, vendored libraries left out.
     *
     * @return string[] Paths relative to the plugin root.
     */
    private function sources(): array {
        $root = dirname(__DIR__);
        $paths = [];
        foreach (array_merge([$root . '/amd/src'], glob($root . '/plugins/*/amd/src')) as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = substr($file->getPathname(), strlen($root) + 1);
                if (str_ends_with($path, '.js') && !str_contains($path, '/libraries/')) {
                    $paths[] = $path;
                }
            }
        }
        sort($paths);
        return $paths;
    }

    /**
     * No source reads data-href through jQuery's .data(), which parses a value that looks like JSON.
     *
     * Change that must make it fail: read `$(this).data('href')` in any module again.
     *
     * @return void
     */
    public function test_no_data_href_is_read_through_jquery_data(): void {
        $sources = $this->sources();
        $this->assertContains('amd/src/quickform.js', $sources, 'the scan reaches the readers');
        foreach ($sources as $path) {
            $this->assertDoesNotMatchRegularExpression('/\.data\(\s*[\'"]href[\'"]\s*\)/', $this->source($path), $path);
        }
    }

    /**
     * Each reader of data-href navigates only through the shared check, and that check keeps http(s) of this origin.
     *
     * Change that must make it fail: navigate to the raw attribute at any of the five readers, or drop the protocol or
     * the origin test from the shared check, or give the address parser a base again.
     *
     * @return void
     */
    public function test_each_data_href_reader_goes_through_the_site_check(): void {
        $readers = [
            'amd/src/quickform.js' => 1,
            'amd/src/launch.js' => 3,
            'amd/src/manage.js' => 1,
        ];
        foreach ($readers as $path => $count) {
            $source = $this->source($path);
            $this->assertSame($count, substr_count($source, "attr('data-href')"), $path);
            $this->assertSame(
                $count,
                preg_match_all("/= siteHref\\(\\$(\\(this\\)|this)\\.attr\\('data-href'\\)\\);/", $source),
                $path
            );
            // Every navigation in these files goes to the checked value.
            preg_match_all('/window\.location\.href = ([^;]+);/', $source, $assigned);
            preg_match_all('/window\.open\(([^,)]+)/', $source, $opened);
            foreach (array_merge($assigned[1], $opened[1]) as $target) {
                $this->assertContains($target, ['href', 'currentUrl'], "{$path}: {$target}");
            }
            $this->assertStringContainsString('siteHref', $this->built(str_replace(
                ['amd/src/', '.js'],
                ['amd/build/', '.min.js.map'],
                $path
            )), "{$path} was not rebuilt");
        }
        $this->assertStringContainsString("import {siteHref} from 'mod_interactivevideo/local/safe_href';", $this->source(
            'amd/src/quickform.js'
        ));
        $this->assertStringContainsString("'mod_interactivevideo/local/safe_href',", $this->source('amd/src/manage.js'));

        $check = $this->source('amd/src/local/safe_href.js');
        $this->assertStringContainsString('url = new URL(value.trim());', $check);
        // Parsed without a base: a relative value must throw, not resolve against the page.
        $this->assertDoesNotMatchRegularExpression('/new URL\([^)]*,/', $check);
        $this->assertStringNotContainsString('window.location.href', $check);
        $this->assertMatchesRegularExpression(
            "/if \\(url\\.protocol !== 'http:' && url\\.protocol !== 'https:'\\) \\{\\s*return null;/",
            $check
        );
        $this->assertMatchesRegularExpression('/if \(url\.origin !== window\.location\.origin\) \{\s*return null;/', $check);
        $this->assertStringContainsString('return url.href;', $check);
        $this->assertSame($check, $this->built('amd/build/local/safe_href.min.js.map'), 'the check was not rebuilt');
    }

    /**
     * The embed reader takes the provider's hosts, and every caller passes them.
     *
     * Change that must make it fail: call iframeFromHtml() with the html alone, drop a test of the reader (hosts given,
     * credentials, host, https), or return the address as the provider wrote it.
     *
     * @return void
     */
    public function test_the_embed_reader_takes_the_providers_hosts(): void {
        foreach ($this->sources() as $path) {
            $source = $this->source($path);
            $this->assertDoesNotMatchRegularExpression('/iframeFromHtml\([^(),]+\)/', $source, "{$path}: one argument");
        }
        foreach (self::PLAYERS as $name => $hosts) {
            $source = $this->source("amd/src/player/{$name}.js");
            $this->assertSame(1, substr_count($source, $hosts), $name);
            $this->assertMatchesRegularExpression('/iframeFromHtml\((data|json)\.html, EMBED_HOSTS\)/', $source, $name);
            $this->assertStringContainsString(
                $hosts,
                $this->built("amd/build/player/{$name}.min.js.map"),
                "{$name} was not rebuilt"
            );
        }

        $reader = $this->source('amd/src/player/embediframe.js');
        $this->assertStringContainsString('export const iframeFromHtml = (html, allowedHosts) => {', $reader);
        $this->assertMatchesRegularExpression(
            '/if \(!Array\.isArray\(allowedHosts\) \|\| allowedHosts\.length === 0\) \{\s*return null;/',
            $reader
        );
        $this->assertMatchesRegularExpression("/if \\(url\\.protocol !== 'https:'\\) \\{\\s*return null;/", $reader);
        $this->assertMatchesRegularExpression(
            "/if \\(url\\.username !== '' \\|\\| url\\.password !== ''\\) \\{\\s*return null;/",
            $reader
        );
        $this->assertMatchesRegularExpression('/if \(!servedBy\(url\.hostname, allowedHosts\)\) \{\s*return null;/', $reader);
        $this->assertStringContainsString("return name !== '' && (hostname === name || hostname.endsWith('.' + name));", $reader);
        $this->assertStringContainsString("return {src: url.href, width: size('width'), height: size('height')};", $reader);
        $this->assertSame($reader, $this->built('amd/build/player/embediframe.min.js.map'), 'the reader was not rebuilt');
    }

    /**
     * Bunny's player moves the address to its player host in the hostname, not anywhere in the string.
     *
     * Change that must make it fail: replace "iframe." in the whole address again.
     *
     * @return void
     */
    public function test_bunny_changes_only_the_hostname(): void {
        $source = $this->source('amd/src/player/bunnystream.js');
        $this->assertStringContainsString("url.hostname = url.hostname.replace(/^iframe\\./, 'player.');", $source);
        $this->assertSame(2, substr_count($source, 'buildIframe(node, playerAddress(embed.src), IFRAME_ATTRIBUTES)'));
        $this->assertStringNotContainsString('embed.src.replace(', $source);
    }

    /**
     * SproutVideo's probe of the embed address asks for text, so jQuery evaluates nothing it is sent back.
     *
     * Change that must make it fail: probe with `$.get(iframeurl)` again, or drop the data type.
     *
     * @return void
     */
    public function test_the_sproutvideo_probe_names_a_data_type(): void {
        $source = $this->source('amd/src/player/sproutvideo.js');
        $this->assertSame(1, substr_count($source, "$.ajax({url: iframeurl, dataType: 'text'}).catch("));
        $this->assertDoesNotMatchRegularExpression('/\$\.(get|getScript|ajax)\(\s*iframeurl\b/', $source);
        $this->assertStringContainsString(
            "dataType: 'text'}).catch(",
            $this->built('amd/build/player/sproutvideo.min.js.map'),
            'the bundle was not rebuilt'
        );
    }

    /**
     * Rutube's ratio comes from plain positive sizes only, so a missing, zero or percentage size keeps the default.
     *
     * Change that must make it fail: divide the embed's width by its height directly again, or let aspectRatio()
     * return a non-positive or non-finite number.
     *
     * @return void
     */
    public function test_rutube_never_takes_a_ratio_that_is_not_a_number(): void {
        $rutube = $this->source('amd/src/player/rutube.js');
        $this->assertDoesNotMatchRegularExpression('/embed\.width\s*\//', $rutube);
        $this->assertMatchesRegularExpression(
            '/const ratio = aspectRatio\(iframeFromHtml\(data\.html, EMBED_HOSTS\)\);\s*if \(ratio !== null\) \{\s*'
                . 'self\.aspectratio = ratio;/',
            $rutube
        );
        $this->assertStringContainsString('this.aspectratio = 16 / 9;', $rutube, 'the default the check falls back to');

        $reader = $this->source('amd/src/player/embediframe.js');
        $this->assertStringContainsString(
            "const number = (value) => (typeof value === 'string' && /^\\d+(\\.\\d+)?$/.test(value) ? Number(value) : 0);",
            $reader
        );
        $this->assertMatchesRegularExpression('/if \(width <= 0 \|\| height <= 0\) \{\s*return null;/', $reader);
        $this->assertStringContainsString('return Number.isFinite(ratio) && ratio > 0 ? ratio : null;', $reader);
        $this->assertStringContainsString('aspectRatio(', $this->built('amd/build/player/rutube.min.js.map'));
    }

    /**
     * The iframe editor builds the provider's html as markup, never through $(), where a string with no tag is a
     * selector.
     *
     * Change that must make it fail: build the preview with `$(data.html)` again.
     *
     * @return void
     */
    public function test_the_iframe_editor_parses_the_html_as_markup(): void {
        $source = $this->source('plugins/iframe/amd/src/utils.js');
        $this->assertDoesNotMatchRegularExpression('/\$\(\s*data\.html\s*\)/', $source);
        $this->assertSame(1, substr_count($source, 'let embed = $.parseHTML(data.html);'));
        $this->assertStringContainsString(
            '$.parseHTML(data.html)',
            $this->built('plugins/iframe/amd/build/utils.min.js.map'),
            'the bundle was not rebuilt'
        );
    }
}
