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

/**
 * Fetches video provider metadata over HTTP on behalf of the player.
 *
 * The endpoints that relay provider metadata back to the browser must never act as a
 * general purpose HTTP proxy, so every request made here is constrained twice: the
 * target host must appear on a caller-supplied allow list, on the first URL and on every
 * redirect hop (a federated fetch has no list but is held to the URL shape, with no IP literal, on every
 * hop), and
 * the request itself goes through Moodle's \curl wrapper with curl_security_helper left enabled, which re-checks
 * the site blocked-hosts and allowed-ports policy on the initial URL and on every
 * redirect hop.
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remote_fetcher {
    /** @var int Request and connection timeout in seconds. */
    private const TIMEOUT = 10;

    /** @var int Maximum number of redirects to follow. */
    private const MAXREDIRS = 3;

    /**
     * @var int Largest response body relayed, in bytes. The callers fetch oEmbed JSON (a few kilobytes) and the HTML of
     *     a provider's video page scraped for its meta tags (Panopto, Vidyard, Viostream: tens to a few hundred
     *     kilobytes), so 2 MiB leaves a wide margin while bounding what one fetch reads and what one cache entry holds.
     */
    public const MAX_BYTES = 2097152;

    /** @var int[] The redirect statuses followed by {@see self::request()}. */
    private const REDIRECT_CODES = [301, 302, 303, 307, 308];

    /** @var array|null Memoised oEmbed provider host list. */
    private static $oembedhosts = null;

    /**
     * Hosts the plugin is allowed to fetch video metadata from.
     *
     * Every entry corresponds to a provider the plugin supports, either through the
     * player modules (ajax.php's get_from_url action) or through the drag and drop
     * importer in interactivevideo_dndupload_read_list(). Entries beginning with '*.' match
     * any subdomain of the remainder; all other entries must match the host exactly.
     *
     * PeerTube is deliberately absent: it is a federated network with no fixed host set,
     * so its fetches go through {@see self::fetch_federated()} instead.
     *
     * @return array List of allowed host patterns.
     */
    public static function get_provider_hosts(): array {
        $hosts = [
            'www.youtube.com',
            'vimeo.com',
            'api.dailymotion.com',
            'fast.wistia.com',
            'sproutvideo.com',
            // Embed pages, read for the poster of a private video.
            'videos.sproutvideo.com',
            'rumble.com',
            'kinescope.io',
            'rutube.ru',
            'soundcloud.com',
            'open.spotify.com',
            'video.bunnycdn.com',
            'videos.dyntube.com',
            'www.vdocipher.com',
            'share.vidyard.com',
            'share.viostream.com',
            'api.spotlightr.com',
            'api.gumlet.com',
            // Spotlightr watch/CDN hosts are per-account, e.g. acme.cdn.spotlightr.com.
            '*.cdn.spotlightr.com',
            // Panopto is deployed per institution, e.g. myorg.hosted.panopto.com.
            '*.panopto.com',
            '*.panopto.eu',
        ];
        return array_merge($hosts, self::get_extra_hosts());
    }

    /**
     * Additional hosts an administrator has allowed.
     *
     * Sites running a self-hosted provider on a custom domain (most commonly Panopto)
     * need to name it explicitly rather than have the plugin fetch arbitrary URLs.
     *
     * @return array List of allowed host patterns.
     */
    public static function get_extra_hosts(): array {
        $config = trim((string) get_config('mod_interactivevideo', 'allowedfetchhosts'));
        if ($config === '') {
            return [];
        }
        $hosts = preg_split('/[\s,]+/', $config, -1, PREG_SPLIT_NO_EMPTY);
        return array_map(function ($host) {
            return \core_text::strtolower(trim($host));
        }, $hosts);
    }

    /**
     * Hosts named as oEmbed endpoints by the bundled providers list.
     *
     * The iframe plugin builds its request URL from an entry in providers.json, so that
     * file is the natural allow list for the endpoint that performs the fetch.
     *
     * @return array List of allowed host patterns.
     */
    public static function get_oembed_provider_hosts(): array {
        if (self::$oembedhosts !== null) {
            return self::$oembedhosts;
        }

        self::$oembedhosts = [];
        $path = __DIR__ . '/../../plugins/iframe/providers.json';
        if (!is_readable($path)) {
            return self::$oembedhosts;
        }

        $providers = json_decode((string) file_get_contents($path), true);
        if (!is_array($providers)) {
            return self::$oembedhosts;
        }

        $hosts = [];
        foreach ($providers as $provider) {
            foreach ($provider['endpoints'] ?? [] as $endpoint) {
                if (empty($endpoint['url'])) {
                    continue;
                }
                // Endpoint templates may carry a {format} placeholder, which parse_url copes with.
                $host = parse_url($endpoint['url'], PHP_URL_HOST);
                if ($host) {
                    $hosts[\core_text::strtolower($host)] = true;
                }
            }
        }

        self::$oembedhosts = array_keys($hosts);
        return self::$oembedhosts;
    }

    /**
     * Whether a URL has the shape of a fetchable one: an http(s) URL for a dotted host name, with no credentials and no
     * port other than 80 and 443.
     *
     * Holds on every hop of every fetch, the federated ones included; it says nothing about which host may be asked.
     * A URL containing a backslash, whitespace or a control character is refused first, because parse_url() and libcurl
     * read such forms differently.
     *
     * What is refused is an IP literal (IPv4 or bracketed IPv6), because core's blocked-hosts default lets addresses
     * such as `::`, `fd00:ec2::254` and `169.254.170.2` through. A NAME that resolves to such an address still
     * passes here: only the site's `curlsecurityblockedhosts` stops that, so a site should add `::`, `fe80::/10`,
     * `fc00::/7`, `169.254.0.0/16` and `100.64.0.0/10` to it.
     *
     * A name without a dot (`metadata`, `redis`, `localhost`) is refused as well: no provider is served from one, and
     * inside a cluster such a name is a neighbouring service resolved through the local search domain.
     *
     * @param string $url The URL to test.
     * @return bool
     */
    public static function url_is_fetchable(string $url): bool {
        if (preg_match('/[\\\\\s\x00-\x1f\x7f]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (empty($parts['host']) || empty($parts['scheme'])) {
            return false;
        }
        if (!in_array(\core_text::strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }
        // A host with credentials attached is never legitimate here and confuses host comparisons.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        // No provider is served off a non-standard port, so refuse to be pointed at one.
        if (isset($parts['port']) && !in_array((int) $parts['port'], [80, 443], true)) {
            return false;
        }

        // Strip the trailing dot of a fully qualified name so it cannot dodge the comparison.
        $host = rtrim(\core_text::strtolower($parts['host']), '.');
        // Only a host name may match a pattern: parse_url() keeps characters such as a backslash in the host, and
        // "evil.com\.panopto.com" ends with ".panopto.com" while a client resolves it to evil.com.
        return str_contains($host, '.') && \core\ip_utils::is_domain_name($host);
    }

    /**
     * Whether a URL may be fetched from the allow list.
     *
     * @param string $url The URL to test.
     * @param array $allowedhosts Allowed host patterns.
     * @return bool
     */
    public static function url_is_allowed(string $url, array $allowedhosts): bool {
        if (!self::url_is_fetchable($url)) {
            return false;
        }

        $host = rtrim(\core_text::strtolower((string) parse_url($url, PHP_URL_HOST)), '.');

        foreach ($allowedhosts as $pattern) {
            $pattern = \core_text::strtolower(trim($pattern));
            if ($pattern === '') {
                continue;
            }
            if (strpos($pattern, '*.') === 0) {
                $suffix = substr($pattern, 1);
                if ($host === substr($suffix, 1) || substr($host, -strlen($suffix)) === $suffix) {
                    return true;
                }
            } else if ($host === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fetch a provider URL and return its body.
     *
     * @param string $url The URL to fetch.
     * @param array $allowedhosts Allowed host patterns.
     * @return string The response body, or an empty string if the request failed.
     * @throws \moodle_exception If the URL is not on the allow list.
     */
    public static function fetch(string $url, array $allowedhosts): string {
        if (!self::url_is_allowed($url, $allowedhosts)) {
            throw new \moodle_exception('fetchurlnotallowed', 'mod_interactivevideo');
        }

        return self::request($url, $allowedhosts);
    }

    /**
     * Fetch a provider URL, returning an empty string rather than throwing.
     *
     * Used where the fetch only enriches a record with a title, poster image or duration.
     * A provider that cannot be reached should leave those fields unset rather than abort
     * the whole operation, which is how these paths behaved before the allow list existed.
     *
     * @param string $url The URL to fetch.
     * @param array $allowedhosts Allowed host patterns.
     * @return string The response body, or an empty string if disallowed or unreachable.
     */
    public static function try_fetch(string $url, array $allowedhosts): string {
        if (!self::url_is_allowed($url, $allowedhosts)) {
            debugging(
                'mod_interactivevideo refused to fetch a URL outside the provider allow list: '
                    . (string) parse_url($url, PHP_URL_HOST),
                DEBUG_DEVELOPER
            );
            return '';
        }

        return self::request($url, $allowedhosts);
    }

    /**
     * Fetch provider metadata from one of the supported provider hosts.
     *
     * Convenience wrapper over {@see self::try_fetch()} for the common case of a fetch
     * aimed at {@see self::get_provider_hosts()}.
     *
     * @param string $url The URL to fetch.
     * @return string The response body, or an empty string if disallowed or unreachable.
     */
    public static function fetch_provider(string $url): string {
        return self::try_fetch($url, self::get_provider_hosts());
    }

    /**
     * Fetch a URL from a federated provider whose host set cannot be enumerated.
     *
     * PeerTube instances are self-hosted across arbitrary domains, so an allow list is not
     * workable. The request still goes through Moodle's \curl wrapper with the security
     * helper active, which is what keeps a supplied host from resolving to a loopback,
     * link-local or private address, or to a non-web port.
     *
     * @param string $url The URL to fetch.
     * @return string The response body, or an empty string if the request failed.
     */
    public static function fetch_federated(string $url): string {
        if (!self::url_is_fetchable($url)) {
            return '';
        }

        return self::request($url);
    }

    /**
     * Perform the HTTP request itself, following redirects one hop at a time.
     *
     * Core's \curl re-checks only the site's blocked hosts and ports on a redirect, so a provider on the allow list
     * that redirects elsewhere would take the request off the list. Each hop is therefore a request of its own: the
     * allow list is checked on its URL, and \curl checks the blocked hosts and ports on it as on any first URL.
     *
     * @param string $url The URL to fetch, already checked against the allow list.
     * @param array|null $allowedhosts Allowed host patterns each redirect must match; null for a federated fetch,
     *     which has no list and keeps only core's checks.
     * @return string The response body, or an empty string if the request failed, was redirected off the allow
     *     list, redirected too often, or its body exceeded {@see self::MAX_BYTES}.
     */
    private static function request(string $url, ?array $allowedhosts = null): string {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        for ($hop = 0; $hop <= self::MAXREDIRS; $hop++) {
            // An endpoint that is only offered over http (a fifth of the providers list) is asked over https, and a redirect
            // to http is followed over https: there is no fallback, so a provider without TLS gives no answer.
            $url = self::upgrade_to_https($url);
            if ($hop > 0) {
                // The shape on every hop, federated or not; the allow list too where there is one.
                $allowed = $allowedhosts === null ? self::url_is_fetchable($url) : self::url_is_allowed($url, $allowedhosts);
                if (!$allowed) {
                    return '';
                }
            }
            // No 'ignoresecurity' here: curl_security_helper must stay active so the site's
            // blocked hosts and allowed ports apply to every hop.
            $curl = static::new_curl();
            // Some providers return oEmbed JSON while others are scraped for their og: meta
            // tags, so the request must not insist on JSON: doing so makes the HTML providers
            // content-negotiate down to a short error document instead of the page.
            $curl->setHeader('Accept: application/json, text/html;q=0.9, */*;q=0.8');
            // A provider may answer only for the sites its owner allowed, Vimeo's domain-restricted videos among them.
            $curl->setHeader('Referer: ' . $CFG->wwwroot);
            // A write callback would leave \curl with no body to return, so the body is capped by
            // aborting from the progress callback instead.
            // Core asks for any encoding and libcurl inflates it, so the progress callback would count compressed bytes
            // while the inflated body grew past the cap. 'identity' only stops this request offering an encoding: a
            // server may still answer gzip, which libcurl inflates in memory unless content decoding is off, so both
            // are set and the bytes counted are the bytes kept.
            $response = $curl->get($url, [], outbound::options([
                'CURLOPT_TIMEOUT' => self::TIMEOUT,
                'CURLOPT_CONNECTTIMEOUT' => self::TIMEOUT,
                'CURLOPT_FOLLOWLOCATION' => 0,
                'CURLOPT_ENCODING' => 'identity',
                'CURLOPT_HTTP_CONTENT_DECODING' => 0,
                'CURLOPT_NOPROGRESS' => false,
                'CURLOPT_PROGRESSFUNCTION' => [self::class, 'progress'],
            ]));

            // A URL rejected by the security helper returns the block message as the body with
            // an empty info array, so require a real 200 before relaying anything to the browser.
            $code = (int) ($curl->info['http_code'] ?? 0);
            if ($curl->get_errno() || !$code) {
                return '';
            }
            if ($code === 200) {
                $body = (string) $response;
                if (strlen($body) > self::MAX_BYTES) {
                    return '';
                }
                // The request offers 'identity' and keeps content decoding off, so a gzip body comes from a server that
                // ignored the header. It is refused, never inflated here.
                if (strncmp($body, "\x1f\x8b", 2) === 0) {
                    debugging(
                        'mod_interactivevideo refused a compressed answer from ' . (string) parse_url($url, PHP_URL_HOST),
                        DEBUG_DEVELOPER
                    );
                    return '';
                }
                return $body;
            }
            if (!in_array($code, self::REDIRECT_CODES, true)) {
                return '';
            }
            $url = self::redirect_target($curl, $url);
            if ($url === '') {
                return '';
            }
        }
        return '';
    }

    /**
     * The same address over https: an http scheme becomes https, and an explicit port 80 goes with it.
     *
     * Any other address, a malformed one included, is returned as it is for the callers' own checks to refuse.
     *
     * @param string $url The URL.
     * @return string
     */
    public static function upgrade_to_https(string $url): string {
        if (!preg_match('~^http://~i', $url)) {
            return $url;
        }
        $url = 'https://' . substr($url, 7);
        return (string) preg_replace('~^(https://[^/?#@]*?):80(?=[/?#]|$)~i', '$1', $url);
    }

    /**
     * A new \curl for one hop; a seam for the tests, which script the answers.
     *
     * @return \curl
     */
    protected static function new_curl(): \curl {
        return new \curl();
    }

    /**
     * The progress callback: abort a transfer whose body has grown past {@see self::MAX_BYTES}.
     *
     * @param mixed $handle The cURL handle.
     * @param int|float $downloadtotal The announced body size, 0 when unknown.
     * @param int|float $downloaded The bytes received so far.
     * @param int|float $uploadtotal The bytes to upload.
     * @param int|float $uploaded The bytes uploaded.
     * @return int Non-zero to abort the transfer.
     */
    public static function progress($handle, $downloadtotal, $downloaded, $uploadtotal, $uploaded): int {
        return ($downloadtotal > self::MAX_BYTES || $downloaded > self::MAX_BYTES) ? 1 : 0;
    }

    /**
     * The absolute URL a redirect answer points at.
     *
     * @param \curl $curl The request that answered with a redirect.
     * @param string $current The URL that was requested.
     * @return string The target, or an empty string when the answer names none.
     */
    private static function redirect_target(\curl $curl, string $current): string {
        $location = (string) ($curl->info['redirect_url'] ?? '');
        if ($location === '') {
            foreach ((array) $curl->getResponse() as $name => $value) {
                if (\core_text::strtolower((string) $name) === 'location') {
                    $location = is_array($value) ? (string) end($value) : (string) $value;
                    break;
                }
            }
        }
        if ($location === '') {
            return '';
        }
        try {
            return (string) \GuzzleHttp\Psr7\UriResolver::resolve(
                \GuzzleHttp\Psr7\Utils::uriFor($current),
                \GuzzleHttp\Psr7\Utils::uriFor($location)
            );
        } catch (\InvalidArgumentException $e) {
            // A Location Guzzle cannot parse, such as "http://:80", is a failed redirect, not an error to the caller.
            return '';
        }
    }
}
