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

use mod_interactivevideo\local\metadata_lookup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The lookup URLs the players build in JavaScript and the copy of them in PHP stay in step.
 *
 * A learner gets a metadata lookup only for a URL {@see metadata_lookup::expected_urls()} rebuilds from the stored video,
 * so a player that builds its URL differently breaks that learner's playback, and a player that starts calling
 * get_from_url is refused for every learner. There is no JavaScript harness here, so the player sources are read: every
 * call site of get_from_url (direct, or through player/oembed.js) is counted per file, and the expressions that build
 * each lookup URL are pinned by substring. Changing one of those expressions, or adding a call site, fails here until
 * the PHP side and these pins follow. The PHP side is then checked against a sample link per player, worked out by
 * hand from the pinned JavaScript.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(metadata_lookup::class)]
final class metadata_lookup_players_test extends \advanced_testcase {
    /**
     * @var array Per player file: the number of get_from_url call sites, and each expression of the lookup URL with how
     *     many times it appears. Copied from amd/src/player/<type>.js, with each backtick written {bt} (the coding style
     *     warns on a backtick in a PHP string); {@see self::pin()} puts them back.
     */
    const PINS = [
        'bunnystream' => [2, [
            'let oembedUrl = {bt}https://video.bunnycdn.com/OEmbed?url=${encodeURIComponent(url)}{bt};' => 2,
            'url: oembedUrl,' => 2,
        ]],
        'dyntube' => [2, [
            'let regex = /(?:https?:\/\/)?(?:videos\.dyntube\.com|dyntube\.com)\/(?:videos|iframes)\/([^/]+)/;' => 2,
            'var videoId = match ? match[1] : null;' => 2,
            'url = {bt}https://videos.dyntube.com/videos/${videoId}{bt};' => 2,
            'let oembedUrl = {bt}https://videos.dyntube.com/oembed/oembed.json?url=${encodeURIComponent(url)}{bt};' => 2,
            'return await fetchOembed(oembedUrl);' => 2,
        ]],
        'gumlet' => [1, [
            'const URL_REGEX = /(?:https?:\/\/)?(?:play\.gumlet\.io\/embed|gumlet\.tv\/watch)\/([A-Za-z0-9]+)/i;' => 1,
            'const watchUrl = (assetId) => {bt}https://gumlet.tv/watch/${assetId}{bt};' => 1,
            "const oembedUrl = 'https://api.gumlet.com/v1/oembed?url='\n        + encodeURIComponent(watchUrl(assetId));" => 1,
            'return await fetchOembed(oembedUrl);' => 1,
            // Two in load() and getInfo(), one in getPoster(), all the same lookup.
            'await fetchMeta(parsed.assetId);' => 3,
        ]],
        'panopto' => [2, [
            'url: url,' => 2,
        ]],
        'rumble' => [2, [
            "let oEmbed = 'https://rumble.com/api/Media/oembed.json?url=' + encodeURIComponent(url);" => 2,
            'url: oEmbed, // The URL to get the oEmbed data from.' => 2,
        ]],
        'rutube' => [2, [
            'const VIDEO_ID = /^[A-Za-z0-9_-]+\/?$/;' => 1,
            "const videoId = link.split('?')[0];" => 1,
            "const keys = url.split('/?p=');" => 1,
            "const key = keys.length > 1 ? encodeURIComponent(keys[1].split('&')[0]) : '';" => 1,
            'let regex = /(?:https?:\/\/)?(?:www\.)?(?:rutube\.ru\/video\/(?:private\/)?)(.+)/;' => 1,
            'const regex = /https:\/\/rutube\.ru\/video\/(?:private\/)?(.+)/;' => 1,
            'const link = match ? parseLink(match[1], url) : null;' => 2,
            'url: {bt}https://rutube.ru/api/play/options/${videoId}'
                . '${privateKey != \'\' ? {bt}?p=${privateKey}{bt} : \'\'}{bt},' => 2,
        ]],
        'soundcloud' => [2, [
            "url: 'https://soundcloud.com/oembed?format=json&url=' + encodeURIComponent(url)," => 2,
        ]],
        'spotify' => [2, [
            "url: 'https://open.spotify.com/oembed?url=' + encodeURIComponent(url)," => 2,
        ]],
        'spotlightr' => [1, [
            'const URL_REGEX = /(?:https?:\/\/)?((?:[a-z0-9-]+\.)?cdn\.spotlightr\.com)\/watch\/([A-Za-z0-9=]+)/i;' => 1,
            'const watchUrl = (cdnHost, videoId) => {bt}https://${cdnHost}/watch/${videoId}{bt};' => 1,
            "const oembedUrl = 'https://api.spotlightr.com/getOEmbed?format=json&url='\n                + encodeURIComponent(url);"
                => 1,
            'const canonical = watchUrl(this.cdnHost, this.videoId);' => 2,
            'await this.fetchMeta(canonical);' => 2,
        ]],
        'sproutvideo' => [2, [
            'let regex = /(?:https?:\/\/)?(?:[^.]+\.)*(?:sproutvideo\.com\/(?:videos|embed)|vids\.io\/videos)\/(.+)/;' => 2,
            "if (!url.includes('embed')) {\n            videoId = videoId.split('/')[0];" => 2,
            'const oembedUrl = {bt}https://sproutvideo.com/oembed.json?url=https://sproutvideo.com/videos/${videoId}{bt};' => 2,
            'return await fetchOembed(oembedUrl);' => 2,
        ]],
        'vimeo' => [2, [
            "var posterUrl = 'https://vimeo.com/api/oembed.json?url=' + encodeURIComponent(url);" => 2,
            'await fetchOembed(posterUrl);' => 2,
        ]],
        'viostream' => [2, [
            'url: url,' => 2,
        ]],
        'wistia' => [2, [
            "fetchOembed('https://fast.wistia.com/oembed.json?url=' + encodeURIComponent(url))" => 2,
        ]],
    ];

    /**
     * A pinned expression as the JavaScript spells it: {bt} back to a backtick.
     *
     * @param string $expression The pin.
     * @return string
     */
    private static function pin(string $expression): string {
        return str_replace('{bt}', chr(96), $expression);
    }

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
     * The get_from_url call sites of one source: direct requests plus calls of the shared helper.
     *
     * @param string $source The file contents.
     * @return int
     */
    private function call_sites(string $source): int {
        return substr_count($source, "action: 'get_from_url'") + preg_match_all('/\bfetchOembed\(/', $source);
    }

    /**
     * Every player that calls get_from_url is one the PHP side knows, with the pinned number of call sites, and the
     * shared helper is the one other file that names the action.
     *
     * Change that must make it fail: add a get_from_url call or a fetchOembed() call to any player, or remove one.
     *
     * @return void
     */
    public function test_every_lookup_site_is_known(): void {
        $found = [];
        foreach (glob(dirname(__DIR__) . '/amd/src/player/*.js') as $file) {
            $name = basename($file, '.js');
            // The two shared helpers, checked below.
            if ($name === 'oembed' || $name === 'poster') {
                continue;
            }
            $sites = $this->call_sites(file_get_contents($file));
            if ($sites > 0) {
                $found[$name] = $sites;
            }
        }
        ksort($found);
        $pinned = array_map(fn(array $pin): int => $pin[0], self::PINS);
        ksort($pinned);
        $this->assertSame($pinned, $found);
        $this->assertSame(array_keys($pinned), metadata_lookup::LOOKUP_TYPES, 'the PHP side lists the same players');

        $helper = $this->source('amd/src/player/oembed.js');
        $this->assertSame(1, substr_count($helper, "action: 'get_from_url'"));
        $this->assertStringContainsString("            url,\n", $helper, 'the helper sends the URL it is given');

        // The poster helper looks up only what a player's getPoster() hands it, and nothing in the plugin calls
        // getPoster(): it serves embeds outside an activity (upstream's filter_iv), where a caller who is not authoring
        // gets no lookup, so those URLs need no copy on the PHP side.
        $poster = $this->source('amd/src/player/poster.js');
        $this->assertSame(1, substr_count($poster, "action: 'get_from_url'"));
        $this->assertSame(1, preg_match_all('/\bfetchOembed\(/', $poster));
        $callers = array_merge(
            glob(dirname(__DIR__) . '/amd/src/*.js'),
            glob(dirname(__DIR__) . '/amd/src/*/*.js'),
            glob(dirname(__DIR__) . '/plugins/*/amd/src/*.js')
        );
        foreach ($callers as $file) {
            $this->assertDoesNotMatchRegularExpression('/(?<!async )\bgetPoster\(/', file_get_contents($file), $file);
        }

        // No other module of the plugin, its subplugins included, asks the action anything.
        $sources = array_merge(
            glob(dirname(__DIR__) . '/amd/src/*.js'),
            glob(dirname(__DIR__) . '/amd/src/*/*.js'),
            glob(dirname(__DIR__) . '/plugins/*/amd/src/*.js')
        );
        foreach ($sources as $file) {
            if (str_contains($file, '/amd/src/player/')) {
                continue;
            }
            $this->assertStringNotContainsString('get_from_url', file_get_contents($file), $file);
        }
    }

    /**
     * The expressions that build each player's lookup URL are the ones {@see metadata_lookup::expected_urls()} copies.
     *
     * Change that must make it fail: edit how any player builds its lookup URL (the endpoint, the parameter order, the
     * encoding, the pattern that extracts an id).
     *
     * @return void
     */
    public function test_the_lookup_expressions_are_pinned(): void {
        foreach (self::PINS as $name => [, $expressions]) {
            $source = $this->source("amd/src/player/{$name}.js");
            foreach ($expressions as $expression => $count) {
                $this->assertSame($count, substr_count($source, self::pin($expression)), "{$name}: {$expression}");
            }
        }
    }

    /**
     * A sample link per player, and the lookup URL its JavaScript builds from it, worked out by hand.
     *
     * @return array
     */
    public static function sample_provider(): array {
        $rutubeid = 'c6cc4d620b1d4338901770a44b3e82f4';
        return [
            'bunnystream' => ['bunnystream', 'https://iframe.mediadelivery.net/embed/397733/9ab497c4-557a-4ed1-b2b8-a0693fdff84f',
                ['https://video.bunnycdn.com/OEmbed?url='
                    . 'https%3A%2F%2Fiframe.mediadelivery.net%2Fembed%2F397733%2F9ab497c4-557a-4ed1-b2b8-a0693fdff84f']],
            'dyntube' => ['dyntube', 'https://videos.dyntube.com/iframes/rbUeUuHky0qQhOIbsPNrzQ',
                ['https://videos.dyntube.com/oembed/oembed.json?url='
                    . 'https%3A%2F%2Fvideos.dyntube.com%2Fvideos%2FrbUeUuHky0qQhOIbsPNrzQ']],
            'gumlet' => ['gumlet', 'https://play.gumlet.io/embed/64bfb0913ed6e5096d66dc1e?preload=true',
                ['https://api.gumlet.com/v1/oembed?url=https%3A%2F%2Fgumlet.tv%2Fwatch%2F64bfb0913ed6e5096d66dc1e']],
            'panopto' => ['panopto', 'https://demo.hosted.panopto.com/Panopto/Pages/Viewer.aspx?id=abc-123',
                ['https://demo.hosted.panopto.com/Panopto/Pages/Viewer.aspx?id=abc-123']],
            'rumble' => ['rumble', 'https://rumble.com/v4abc-title.html',
                ['https://rumble.com/api/Media/oembed.json?url=https%3A%2F%2Frumble.com%2Fv4abc-title.html']],
            'rutube public' => ['rutube', "https://rutube.ru/video/{$rutubeid}/",
                ["https://rutube.ru/api/play/options/{$rutubeid}/"]],
            'rutube private' => ['rutube', "https://rutube.ru/video/private/{$rutubeid}/?p=AbC_d-1&x=1",
                ["https://rutube.ru/api/play/options/{$rutubeid}/?p=AbC_d-1"]],
            'rutube not an id' => ['rutube', 'https://rutube.ru/video/a.b/', []],
            'soundcloud' => ['soundcloud', 'https://soundcloud.com/forss/flickermood',
                ['https://soundcloud.com/oembed?format=json&url=https%3A%2F%2Fsoundcloud.com%2Fforss%2Fflickermood']],
            'spotify' => ['spotify', 'https://open.spotify.com/episode/7makk4oTQel546B0PZlDM5?si=x',
                ['https://open.spotify.com/oembed?url=https%3A%2F%2Fopen.spotify.com%2Fepisode%2F7makk4oTQel546B0PZlDM5%3Fsi%3Dx']],
            'spotlightr' => ['spotlightr', 'https://acme.cdn.spotlightr.com/watch/MTIzNA==?fallback=1',
                ['https://api.spotlightr.com/getOEmbed?format=json&url='
                    . 'https%3A%2F%2Facme.cdn.spotlightr.com%2Fwatch%2FMTIzNA%3D%3D']],
            'sproutvideo watch' => ['sproutvideo', 'https://sproutvideo.com/videos/ac91d7b31a1ee6c125/extra',
                ['https://sproutvideo.com/oembed.json?url=https://sproutvideo.com/videos/ac91d7b31a1ee6c125']],
            'sproutvideo embed' => ['sproutvideo', 'https://videos.sproutvideo.com/embed/ac91d7b31a1ee6c125/0f9a8e7d6c5b4a39',
                ['https://sproutvideo.com/oembed.json?url=https://sproutvideo.com/videos/ac91d7b31a1ee6c125/0f9a8e7d6c5b4a39']],
            'vimeo' => ['vimeo', 'https://vimeo.com/76979871',
                ['https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F76979871']],
            'viostream' => ['viostream', 'https://share.viostream.com/ritie6zritioc1',
                ['https://share.viostream.com/ritie6zritioc1']],
            'wistia' => ['wistia', 'https://home.wistia.com/medias/e4a27b971d',
                ['https://fast.wistia.com/oembed.json?url=https%3A%2F%2Fhome.wistia.com%2Fmedias%2Fe4a27b971d']],
            'youtube looks nothing up' => ['yt', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', []],
        ];
    }

    /**
     * The PHP side builds what the player builds, and the URL survives the action's PARAM_URL unchanged.
     *
     * @param string $type The player type.
     * @param string $videourl The stored video link.
     * @param array $expected The lookup URLs.
     * @return void
     */
    #[DataProvider('sample_provider')]
    public function test_the_php_side_builds_what_the_player_builds(string $type, string $videourl, array $expected): void {
        $built = metadata_lookup::expected_urls($type, $videourl);
        $this->assertSame($expected, $built);
        foreach ($built as $url) {
            $this->assertSame($url, clean_param($url, PARAM_URL), 'ajax.php reads the URL as PARAM_URL');
        }
    }

    /**
     * encodeURIComponent() leaves "!", "*", "'", "(", ")" and "~" as they are and escapes everything else rawurlencode()
     * escapes.
     *
     * @return void
     */
    public function test_the_component_encoding_is_javascripts(): void {
        $this->assertSame("a%20b!*'()~-_.%2F%3F%26%3D%C3%A9", metadata_lookup::encode_uri_component("a b!*'()~-_./?&=é"));
    }
}
