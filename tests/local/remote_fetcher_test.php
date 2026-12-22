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
 * The provider fetcher's limits: the allow list on every redirect hop, the body cap, and host names only.
 *
 * Nothing here touches the network. Core's \curl::mock_response() answers a plain 200 and never runs a curl option, so
 * the redirect and progress cases go through a fetcher whose \curl is scripted ({@see self::fetcher()}), and the
 * progress callback is also called directly.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(remote_fetcher::class)]
final class remote_fetcher_test extends \advanced_testcase {
    /**
     * A fetcher whose \curl answers from a script, one answer per request, recording each URL requested and its options.
     *
     * An answer is an array: http code, redirect target (or ''), body, and the downloaded byte count to report to the
     * progress callback (or null to report nothing). A callback that asks to abort leaves errno 42, as cURL does.
     *
     * @param array $answers The answers, in order.
     * @return string The fetcher's class name, to call its static methods on.
     */
    private function fetcher(array $answers): string {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $fetcher = new class extends remote_fetcher {
            /** @var array The answers still to give. */
            public static array $answers = [];

            /** @var array The URLs requested, in order. */
            public static array $requested = [];

            /** @var array The curl options of each request, in order. */
            public static array $options = [];

            /** @var array The request headers of each request, in order. */
            public static array $headers = [];

            /**
             * A \curl that gives the next scripted answer.
             *
             * @return \curl
             */
            protected static function new_curl(): \curl {
                $answer = array_shift(static::$answers);
                $record = function (string $url, array $options, array $headers): void {
                    static::$requested[] = $url;
                    static::$options[] = $options;
                    static::$headers[] = $headers;
                };
                return new class ($answer, $record) extends \curl {
                    /** @var array The answer. */
                    private array $answer;

                    /** @var \Closure Told each URL requested. */
                    private \Closure $record;

                    /**
                     * A scripted \curl.
                     *
                     * @param array $answer The answer.
                     * @param \Closure $record Told each URL requested.
                     */
                    public function __construct(array $answer, \Closure $record) {
                        parent::__construct();
                        $this->answer = $answer;
                        $this->record = $record;
                    }

                    /**
                     * Answer from the script, running the progress callback the request was given.
                     *
                     * @param string $url The URL.
                     * @param array $params Unused.
                     * @param array $options The curl options.
                     * @return string
                     */
                    public function get($url, $params = [], $options = []) {
                        ($this->record)($url, $options, $this->header);
                        [$code, $location, $body, $downloaded] = $this->answer;
                        $this->errno = 0;
                        $this->info = ['http_code' => $code];
                        if ($location !== '') {
                            $this->info['redirect_url'] = $location;
                        }
                        if ($downloaded !== null && ($options['CURLOPT_NOPROGRESS'] ?? true) === false) {
                            $callback = $options['CURLOPT_PROGRESSFUNCTION'] ?? null;
                            if ($callback && call_user_func($callback, null, 0, $downloaded, 0, 0)) {
                                $this->errno = 42;
                            }
                        }
                        return $body;
                    }
                };
            }
        };
        $class = get_class($fetcher);
        $class::$answers = $answers;
        $class::$requested = [];
        $class::$options = [];
        $class::$headers = [];
        return $class;
    }

    /**
     * A redirect from an allowed host to one off the list is refused, and the second host is never requested; the
     * control is the same redirect within the list, which is followed to its body.
     *
     * @return void
     */
    public function test_a_redirect_off_the_allow_list_is_refused(): void {
        $start = 'https://vimeo.com/api/oembed.json?url=x';

        $fetcher = $this->fetcher([
            [302, 'https://evil.example/latest/meta-data', '', null],
            [200, '', 'secret', null],
        ]);
        $this->assertSame('', $fetcher::fetch($start, ['vimeo.com']));
        $this->assertSame([$start], $fetcher::$requested, 'the host off the list is never requested');

        $fetcher = $this->fetcher([
            [302, 'https://vimeo.com/api/oembed.json?url=y', '', null],
            [200, '', '{"title":"ok"}', null],
        ]);
        $this->assertSame('{"title":"ok"}', $fetcher::fetch($start, ['vimeo.com']));
        $this->assertSame([$start, 'https://vimeo.com/api/oembed.json?url=y'], $fetcher::$requested);
    }

    /**
     * An http address is requested over https, for the first URL and for a redirect; the control is an https address,
     * which is requested as it is. A host that answers only over http gives no answer, since there is no fallback.
     *
     * @return void
     */
    public function test_an_http_endpoint_is_requested_over_https(): void {
        $fetcher = $this->fetcher([[200, '', '{"title":"ok"}', null]]);
        $this->assertSame('{"title":"ok"}', $fetcher::fetch('http://coub.com/api/oembed.json?url=x', ['coub.com']));
        $this->assertSame(['https://coub.com/api/oembed.json?url=x'], $fetcher::$requested);

        $fetcher = $this->fetcher([[200, '', 'ok', null]]);
        $fetcher::fetch('HTTP://coub.com:80/api?url=x', ['coub.com']);
        $this->assertSame(['https://coub.com/api?url=x'], $fetcher::$requested, 'an explicit port 80 goes with the scheme');

        $fetcher = $this->fetcher([
            [302, 'http://coub.com/moved', '', null],
            [200, '', 'ok', null],
        ]);
        $this->assertSame('ok', $fetcher::fetch('https://coub.com/api', ['coub.com']));
        $this->assertSame(
            ['https://coub.com/api', 'https://coub.com/moved'],
            $fetcher::$requested,
            'a redirect to http is upgraded'
        );

        $fetcher = $this->fetcher([[200, '', 'ok', null]]);
        $fetcher::fetch('https://coub.com/api', ['coub.com']);
        $this->assertSame(['https://coub.com/api'], $fetcher::$requested, 'the control: https is left as it is');

        $fetcher = $this->fetcher([[0, '', '', null]]);
        $this->assertSame('', $fetcher::fetch('http://coub.com/api', ['coub.com']));
        $this->assertSame(['https://coub.com/api'], $fetcher::$requested, 'no second request over http');
    }

    /**
     * A relative redirect is resolved against the URL that answered it, and a chain longer than the limit is given up.
     *
     * @return void
     */
    public function test_relative_redirects_resolve_and_a_long_chain_stops(): void {
        $fetcher = $this->fetcher([
            [301, '/other?x=1', '', null],
            [200, '', 'body', null],
        ]);
        $this->assertSame('body', $fetcher::fetch('https://vimeo.com/a/b', ['vimeo.com']));
        $this->assertSame('https://vimeo.com/other?x=1', $fetcher::$requested[1]);

        $loop = array_fill(0, 10, [302, 'https://vimeo.com/again', '', null]);
        $fetcher = $this->fetcher($loop);
        $this->assertSame('', $fetcher::fetch('https://vimeo.com/a', ['vimeo.com']));
        $this->assertCount(4, $fetcher::$requested, 'the first request and three redirects');
    }

    /**
     * A transfer whose body grows past the cap is aborted by the progress callback the request carries; the control is
     * a body under the cap, returned whole.
     *
     * @return void
     */
    public function test_an_oversized_body_is_aborted(): void {
        $url = 'https://vimeo.com/api/oembed.json?url=x';

        $fetcher = $this->fetcher([[200, '', 'partial', remote_fetcher::MAX_BYTES + 1]]);
        $this->assertSame('', $fetcher::fetch($url, ['vimeo.com']));

        $fetcher = $this->fetcher([[200, '', 'whole', remote_fetcher::MAX_BYTES]]);
        $this->assertSame('whole', $fetcher::fetch($url, ['vimeo.com']));
    }

    /**
     * Every hop asks for an identity transfer and turns content decoding off, so the bytes the progress callback counts are
     * the bytes the body holds;
     * the after-the-fact length check stays for what arrives anyway.
     *
     * @return void
     */
    public function test_every_hop_asks_for_an_identity_transfer(): void {
        $fetcher = $this->fetcher([
            [302, 'https://vimeo.com/api/oembed.json?url=y', '', null],
            [200, '', '{"title":"ok"}', 10],
        ]);
        $this->assertSame('{"title":"ok"}', $fetcher::fetch('https://vimeo.com/api/oembed.json?url=x', ['vimeo.com']));
        $this->assertCount(2, $fetcher::$options);
        foreach ($fetcher::$options as $options) {
            $this->assertSame('identity', $options['CURLOPT_ENCODING'] ?? null);
            $this->assertSame(0, $options['CURLOPT_HTTP_CONTENT_DECODING'] ?? null, 'a gzip answer is not inflated');
        }
    }

    /**
     * Every hop names the site as its referrer: a provider that answers only for the sites its owner allowed, as Vimeo does
     * for a domain-restricted video, refuses a request without one.
     *
     * @return void
     */
    public function test_every_hop_names_the_site_as_referrer(): void {
        global $CFG;
        $fetcher = $this->fetcher([
            [302, 'https://vimeo.com/api/oembed.json?url=y', '', null],
            [200, '', '{"title":"ok"}', 10],
        ]);
        $this->assertSame('{"title":"ok"}', $fetcher::fetch('https://vimeo.com/api/oembed.json?url=x', ['vimeo.com']));
        $this->assertCount(2, $fetcher::$headers);
        foreach ($fetcher::$headers as $headers) {
            $this->assertContains('Referer: ' . $CFG->wwwroot, $headers);
        }
    }

    /**
     * The progress callback itself: it aborts past the cap, on the bytes received or on the size the server announced.
     *
     * @return void
     */
    public function test_the_progress_callback(): void {
        $this->assertSame(0, remote_fetcher::progress(null, 0, remote_fetcher::MAX_BYTES, 0, 0));
        $this->assertSame(1, remote_fetcher::progress(null, 0, remote_fetcher::MAX_BYTES + 1, 0, 0));
        $this->assertSame(1, remote_fetcher::progress(null, remote_fetcher::MAX_BYTES + 1, 10, 0, 0));
    }

    /**
     * Through core's own \curl and its mocked answer, which skips every curl option: a body over the cap is still not
     * relayed, and one under it is.
     *
     * @return void
     */
    public function test_an_oversized_mocked_body_is_not_relayed(): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $url = 'https://vimeo.com/api/oembed.json?url=x';

        \curl::mock_response(str_repeat('a', remote_fetcher::MAX_BYTES + 1));
        $this->assertSame('', remote_fetcher::fetch($url, ['vimeo.com']));

        \curl::mock_response('{"title":"ok"}');
        $this->assertSame('{"title":"ok"}', remote_fetcher::fetch($url, ['vimeo.com']));
    }

    /**
     * A host carrying a backslash is not a host name, so no wildcard matches it; the control is a real subdomain.
     *
     * @return void
     */
    public function test_a_host_that_is_not_a_name_is_refused(): void {
        $this->assertFalse(remote_fetcher::url_is_allowed('http://evil.com\.panopto.com/x', ['*.panopto.com']));
        $this->assertTrue(remote_fetcher::url_is_allowed('https://myorg.hosted.panopto.com/x', ['*.panopto.com']));
        $this->assertTrue(remote_fetcher::url_is_allowed('https://panopto.com/x', ['*.panopto.com']));
    }

    /**
     * A host name without a dot is refused, as a first URL and as a redirect target, allow-listed or federated; the
     * controls are a dotted name and a fully qualified one with its trailing dot.
     *
     * @return void
     */
    public function test_a_dotless_host_is_refused(): void {
        foreach (['http://metadata/computeMetadata/v1/', 'http://redis/', 'http://localhost/', 'http://metadata./'] as $url) {
            $this->assertFalse(remote_fetcher::url_is_fetchable($url), $url);
            $this->assertFalse(remote_fetcher::url_is_allowed($url, ['metadata', 'redis', 'localhost']), $url);
            $fetcher = $this->fetcher([[200, '', 'secret', null]]);
            $this->assertSame('', $fetcher::fetch_federated($url), $url);
            $this->assertSame([], $fetcher::$requested, $url);
        }
        $this->assertTrue(remote_fetcher::url_is_fetchable('https://peertube.example/x'));
        $this->assertTrue(remote_fetcher::url_is_fetchable('https://vimeo.com./x'));

        foreach (['vimeo', 'federated'] as $kind) {
            $start = $kind === 'vimeo' ? 'https://vimeo.com/api/oembed.json?url=x' : 'https://peertube.example/api/v1/videos/a';
            $fetcher = $this->fetcher([
                [302, 'http://metadata/computeMetadata/v1/', '', null],
                [200, '', 'secret', null],
            ]);
            $answer = $kind === 'vimeo' ? $fetcher::fetch($start, ['vimeo.com', 'metadata']) : $fetcher::fetch_federated($start);
            $this->assertSame('', $answer, $kind);
            $this->assertSame([$start], $fetcher::$requested, "{$kind}: the dotless host is never requested");
        }
    }

    /**
     * A federated fetch refuses a redirect to an IP literal, whatever the address, and requests nothing further; the
     * control is the same redirect to an ordinary https domain, which is followed.
     *
     * @return void
     */
    public function test_a_federated_redirect_to_an_ip_literal_is_refused(): void {
        $start = 'https://peertube.example/api/v1/videos/abc';
        foreach (['http://[::]/', 'http://169.254.170.2/', 'http://[fd00:ec2::254]/'] as $target) {
            $fetcher = $this->fetcher([
                [302, $target, '', null],
                [200, '', 'secret', null],
            ]);
            $this->assertSame('', $fetcher::fetch_federated($start), $target);
            $this->assertSame([$start], $fetcher::$requested, $target . ' is never requested');
        }

        $fetcher = $this->fetcher([
            [302, 'https://other.example/api/v1/videos/abc', '', null],
            [200, '', '{"name":"ok"}', null],
        ]);
        $this->assertSame('{"name":"ok"}', $fetcher::fetch_federated($start));
        $this->assertSame([$start, 'https://other.example/api/v1/videos/abc'], $fetcher::$requested);
    }

    /**
     * A federated fetch refuses an IP literal as its first URL, and a port, credentials or a scheme outside the web.
     *
     * @return void
     */
    public function test_a_federated_first_url_must_be_fetchable(): void {
        foreach (
            [
                'https://169.254.170.2/x',
                'https://[::1]/x',
                'https://peertube.example:8080/x',
                'https://user@peertube.example/x',
                'ftp://peertube.example/x',
            ] as $url
        ) {
            $fetcher = $this->fetcher([[200, '', 'body', null]]);
            $this->assertSame('', $fetcher::fetch_federated($url), $url);
            $this->assertSame([], $fetcher::$requested, $url);
        }
        $fetcher = $this->fetcher([[200, '', 'body', null]]);
        $this->assertSame('body', $fetcher::fetch_federated('https://peertube.example/x'));
    }

    /**
     * A redirect to an IP literal is refused on an allow-listed fetch as well, even when the list holds the address.
     *
     * @return void
     */
    public function test_an_allow_listed_redirect_to_an_ip_literal_is_refused(): void {
        $start = 'https://vimeo.com/api/oembed.json?url=x';
        $fetcher = $this->fetcher([
            [302, 'http://169.254.170.2/', '', null],
            [200, '', 'secret', null],
        ]);
        $this->assertSame('', $fetcher::fetch($start, ['vimeo.com', '169.254.170.2']));
        $this->assertSame([$start], $fetcher::$requested);
    }

    /**
     * A Location Guzzle cannot parse ends the fetch with an empty string instead of throwing; the control is a
     * well-formed one.
     *
     * @return void
     */
    public function test_a_malformed_location_returns_an_empty_string(): void {
        $start = 'https://peertube.example/api/v1/videos/abc';
        $fetcher = $this->fetcher([
            [302, 'http://:80', '', null],
            [200, '', 'secret', null],
        ]);
        $this->assertSame('', $fetcher::fetch_federated($start));
        $this->assertSame([$start], $fetcher::$requested);

        $fetcher = $this->fetcher([
            [302, 'http://:80', '', null],
            [200, '', 'secret', null],
        ]);
        $this->assertSame('', $fetcher::fetch('https://vimeo.com/a', ['vimeo.com']));
    }

    /**
     * A body that starts with the gzip magic bytes is refused with a developer notice naming the host, not relayed or
     * inflated; the control is an ordinary body.
     *
     * @return void
     */
    public function test_a_compressed_answer_is_refused_loudly(): void {
        $fetcher = $this->fetcher([[200, '', "\x1f\x8b\x08\x00compressed", null]]);
        $this->assertSame('', $fetcher::fetch('https://vimeo.com/a', ['vimeo.com']));
        $this->assertDebuggingCalled('mod_interactivevideo refused a compressed answer from vimeo.com', DEBUG_DEVELOPER);

        $fetcher = $this->fetcher([[200, '', '{"title":"ok"}', null]]);
        $this->assertSame('{"title":"ok"}', $fetcher::fetch('https://vimeo.com/a', ['vimeo.com']));
        $this->assertDebuggingNotCalled();
    }

    /**
     * A URL with a backslash, whitespace or a control character is refused before it is parsed, on both fetch paths;
     * the control is a plain URL.
     *
     * @return void
     */
    public function test_a_url_with_a_backslash_whitespace_or_control_character_is_refused(): void {
        foreach (
            [
                'https://good.example\\@evil.example/',
                "https://good.example/a b",
                "https://good.example/a\tb",
                "https://good.example/a\nb",
                "https://good.example/a\x00b",
            ] as $url
        ) {
            $this->assertFalse(remote_fetcher::url_is_fetchable($url), json_encode($url));
            $this->assertFalse(remote_fetcher::url_is_allowed($url, ['good.example']), json_encode($url));
            $fetcher = $this->fetcher([[200, '', 'body', null]]);
            $this->assertSame('', $fetcher::fetch_federated($url), json_encode($url));
            $this->assertSame([], $fetcher::$requested, json_encode($url));
        }
        $this->assertTrue(remote_fetcher::url_is_fetchable('https://good.example/a?b=c'));
    }
}
