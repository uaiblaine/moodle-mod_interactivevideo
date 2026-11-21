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

/**
 * The cleaning of a provider's oEmbed html before the editor stores it.
 *
 * The embed shapes below follow the providers' published oEmbed formats (an iframe for YouTube, Vimeo, Spotify and
 * SoundCloud; a blockquote plus a script for X and Instagram; a video element; object and embed); the repository holds no
 * recorded provider answers to read them from.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(oembed_html::class)]
final class oembed_html_test extends \advanced_testcase {
    /**
     * A script loses its element and an iframe its event handler, while the iframe and its other attributes stay.
     *
     * @return void
     */
    public function test_a_script_goes_and_the_iframe_stays(): void {
        $body = json_encode([
            'type' => 'video',
            'title' => 'Aula de revisão',
            'width' => 640,
            'height' => 360,
            'html' => '<iframe src="https://www.youtube.com/embed/abc" width="640" height="360" allow="autoplay; fullscreen"'
                . ' title="Revisão" allowfullscreen onload="steal()"></iframe><script>steal()</script>',
        ]);

        $data = json_decode(oembed_html::clean_response($body), true);

        $this->assertStringNotContainsString('<script', $data['html']);
        $this->assertStringNotContainsString('steal', $data['html']);
        $this->assertStringContainsString('<iframe src="https://www.youtube.com/embed/abc"', $data['html']);
        $this->assertStringContainsString('allow="autoplay; fullscreen"', $data['html']);
        $this->assertStringContainsString('allowfullscreen', $data['html']);
        $this->assertStringContainsString('title="Revisão"', $data['html'], 'UTF-8 kept as it is');
        $this->assertSame('Aula de revisão', $data['title']);
        $this->assertSame(640, $data['width']);
    }

    /**
     * Every vector the class docblock names is removed.
     *
     * @return void
     */
    public function test_what_runs_script_is_removed(): void {
        $html = '<a href=" java&#9;script:steal()">x</a>'
            . '<iframe srcdoc="&lt;script&gt;steal()&lt;/script&gt;" src="https://player.vimeo.com/video/1"></iframe>'
            . '<object data="javascript:steal()"></object><embed src="VBScript:steal"><base href="https://evil.example/">'
            . '<meta http-equiv="refresh" content="0;url=https://evil.example/"><svg><a xlink:href="javascript:steal()">y</a></svg>'
            . '<img src="https://example.com/a.png" ONERROR="steal()">';

        $clean = oembed_html::clean($html);

        $this->assertStringNotContainsString('steal', $clean);
        $this->assertStringNotContainsString('evil.example', $clean);
        $this->assertStringNotContainsString('srcdoc', $clean);
        $this->assertStringContainsString('src="https://player.vimeo.com/video/1"', $clean);
        $this->assertStringContainsString('<img src="https://example.com/a.png">', $clean);
    }

    /**
     * Raw text and foreign content, which libxml and a browser read differently, go with their content: an img that
     * libxml takes for the text of a style inside svg or math never reaches the output; and so do link and style.
     *
     * @return void
     */
    public function test_containers_the_parsers_read_differently_go(): void {
        foreach (
            [
                '<svg><style><img src=x onerror=alert(1)></style></svg>',
                '<math><mtext><style><img src=x onerror=alert(1)></style></mtext></math>',
                '<noscript><img src=x onerror=alert(1)></noscript>',
                '<template><img src=x onerror=alert(1)></template>',
                '<title><img src=x onerror=alert(1)></title>',
                '<textarea><img src=x onerror=alert(1)></textarea>',
                '<xmp><img src=x onerror=alert(1)></xmp>',
                '<noembed><img src=x onerror=alert(1)></noembed>',
                '<noframes><img src=x onerror=alert(1)></noframes>',
                '<plaintext><img src=x onerror=alert(1)>',
            ] as $payload
        ) {
            $clean = oembed_html::clean('<p>before</p>' . $payload);
            $this->assertStringNotContainsString('onerror', $clean, $payload);
            $this->assertStringNotContainsString('<img', $clean, $payload);
            $this->assertStringContainsString('<p>before</p>', $clean, 'the rest stays: ' . $payload);
        }

        $clean = oembed_html::clean('<link rel="import" href="https://evil.example/x.html">'
            . '<style>@import url(https://evil.example/x.css);</style><iframe src="https://player.vimeo.com/video/1"></iframe>');
        $this->assertStringNotContainsString('evil.example', $clean);
        $this->assertStringNotContainsString('<link', $clean);
        $this->assertStringNotContainsString('<style', $clean);
        $this->assertStringContainsString('<iframe src="https://player.vimeo.com/video/1"></iframe>', $clean);
    }

    /**
     * The embeds that are not a lone iframe come through: a blockquote (its loader script goes), a video with its
     * sources, and object and embed.
     *
     * @return void
     */
    public function test_other_embed_shapes_are_kept(): void {
        $blockquote = '<blockquote class="instagram-media" style="max-width:540px; min-width:326px;">'
            . '<a href="https://www.instagram.com/p/abc/">A post</a></blockquote>'
            . '<script async src="//www.instagram.com/embed.js"></script>';
        $clean = oembed_html::clean($blockquote);
        $this->assertStringContainsString(
            '<blockquote class="instagram-media" style="max-width:540px; min-width:326px;">',
            $clean,
            'an inline style attribute stays'
        );
        $this->assertStringNotContainsString('<script', $clean);

        $blockquote = '<blockquote class="twitter-tweet"><p lang="en">Hello</p>&mdash; Someone '
            . '<a href="https://twitter.com/x/status/1">May 1, 2026</a></blockquote>'
            . '<script async src="https://platform.twitter.com/widgets.js" charset="utf-8"></script>';
        $clean = oembed_html::clean($blockquote);
        $this->assertStringContainsString('<blockquote class="twitter-tweet">', $clean);
        $this->assertStringContainsString('href="https://twitter.com/x/status/1"', $clean);
        $this->assertStringNotContainsString('<script', $clean);

        $video = '<video controls width="640" poster="https://cdn.example/p.jpg">'
            . '<source src="https://cdn.example/v.mp4" type="video/mp4"></video>';
        $clean = oembed_html::clean($video);
        $this->assertStringContainsString('<video controls width="640" poster="https://cdn.example/p.jpg">', $clean);
        $this->assertStringContainsString('<source src="https://cdn.example/v.mp4" type="video/mp4">', $clean);

        $object = '<object data="https://cdn.example/a.swf" type="application/x-shockwave-flash">'
            . '<embed src="https://cdn.example/a.swf"></object>';
        $clean = oembed_html::clean($object);
        $this->assertStringContainsString('<object data="https://cdn.example/a.swf"', $clean);
        $this->assertStringContainsString('<embed src="https://cdn.example/a.swf">', $clean);
    }

    /**
     * An answer that is not a JSON object is no answer, and one without html is passed on as it is.
     *
     * @return void
     */
    public function test_answers_without_html(): void {
        $this->assertSame('', oembed_html::clean_response('<html>not json</html>'));
        $this->assertSame('', oembed_html::clean_response(''));
        $this->assertSame(['type' => 'photo', 'url' => 'https://example.com/a.jpg'], json_decode(oembed_html::clean_response(
            '{"type":"photo","url":"https://example.com/a.jpg"}'
        ), true));
    }

    /**
     * The iframe content type's oEmbed action cleans what it relays.
     *
     * @return void
     */
    public function test_the_oembed_action_cleans_the_answer(): void {
        global $CFG;
        $source = file_get_contents($CFG->dirroot . '/mod/interactivevideo/plugins/iframe/ajax.php');
        $case = substr($source, strpos($source, "case 'getoembedinfo':"));
        $case = substr($case, 0, strpos($case, 'break;'));
        $this->assertMatchesRegularExpression('/echo\s+\\\\mod_interactivevideo\\\\local\\\\oembed_html::clean_response\(/', $case);
        $this->assertStringNotContainsString('echo \mod_interactivevideo\local\remote_fetcher::fetch(', $case);
    }
}
