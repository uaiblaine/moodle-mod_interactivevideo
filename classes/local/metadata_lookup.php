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
 * The provider metadata lookup behind ajax.php's get_from_url action: which URL a caller may have fetched, and what of
 * the answer is cached and relayed.
 *
 * Several players resolve their metadata from inside load(), so the action is open to learners. Three rules bound it.
 *
 * 1. Which URL. A caller who is authoring (mod/interactivevideo:edit in the module context, or
 *    mod/interactivevideo:addinstance in the course or category where an activity is being created) may look up any
 *    URL the provider allow list accepts: the activity form looks up whatever link is typed. Anyone else, in a module
 *    context, gets a lookup only for a URL the players build from a video that module plays: the owning module lists
 *    its videos through {@see video_source_provider} and {@see self::expected_urls()} rebuilds, in PHP, the URLs each
 *    player's JavaScript builds. Before they are compared, both URLs have their scheme and host lower-cased
 *    ({@see self::normalise()}) and any fragment dropped; every other byte must match, because the players build each
 *    URL in one fixed order. In a module that lists no videos (no `\mod_<modname>\local\video_sources`), such a
 *    caller gets no lookup at all: nothing that module plays can need one.
 * 2. What is kept. A JSON answer is cached and relayed only when it decodes as an object of at most
 *    {@see self::JSON_MAX_BYTES} bytes; Rutube's is first cut to what its player reads
 *    ({@see self::RUTUBE_MEMBERS}). A page (a body whose first character after white space is "<",
 *    {@see oembed_html::is_page_shaped()}) is accepted only from the hosts of the two players that read one,
 *    {@see self::PAGE_TYPES}; from any other host it is a failed lookup. The fetcher's
 *    {@see remote_fetcher::MAX_BYTES} stays the outer limit for both.
 * 3. How often. A failed lookup, for any reason, is remembered for {@see self::FAILURE_TTL} seconds in a cache of its
 *    own, so it is neither refetched on every call nor ever taken for a success or kept for the hour a success lives.
 *    And each caller may cause at most {@see self::VIEWER_RATE_LIMIT} uncached lookups in {@see self::RATE_WINDOW}
 *    seconds ({@see self::AUTHOR_RATE_LIMIT} for an author); over it the lookup fails closed, answered as any failed
 *    lookup, without being remembered as a failure, so one caller's ceiling never refuses anybody else.
 *
 * Every store here is shared: the MUC application caches oembed_by_url (successes, an hour), oembed_failures (failures)
 * and oembed_lookup_rate (the ceiling's counters), which the target deployment keeps in Redis. A cold node holds
 * nothing of its own: it reads the same three caches, so it neither refetches a cached answer nor resets a caller's
 * count. The only node-local copy is MUC's per-request static acceleration of oembed_by_url, rebuilt from the shared
 * entry on the next request. The two time-bound stores carry their own clock (each value records when it was written)
 * and are read against the constants here, so their behaviour does not depend on a store honouring the definition's
 * ttl, which only bounds how long the entry occupies the store.
 *
 * The URL constructions mirror amd/src/player/*.js; tests/metadata_lookup_players_test.php reads those files and fails
 * when a player adds or changes one without this class following ({@see self::expected_urls()}).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class metadata_lookup {
    /** @var int Largest JSON answer cached and relayed, in bytes; an oEmbed answer is a few kilobytes. */
    const JSON_MAX_BYTES = 65536;

    /**
     * @var string[] What amd/src/player/rutube.js reads of its answer. The rest, over a hundred kilobytes of viewing
     *     statistics addresses and advertising, would put every answer over the cap.
     */
    const RUTUBE_MEMBERS = ['title', 'duration', 'thumbnail_url', 'html', 'captions'];

    /** @var int Seconds a failed lookup is remembered and answered as failed without a new request. */
    const FAILURE_TTL = 60;

    /** @var int Length of the window the per-caller ceiling counts in, in seconds. */
    const RATE_WINDOW = 60;

    /** @var int Uncached lookups a caller who is not authoring may cause in one window. */
    const VIEWER_RATE_LIMIT = 10;

    /**
     * @var int Uncached lookups an author may cause in one window. Higher than a viewer's because the activity form looks
     *     the link up on every input event, so typing a link by hand asks for a new, uncached URL on each keystroke once
     *     it matches a provider's pattern.
     */
    const AUTHOR_RATE_LIMIT = 60;

    /** @var string[] The players whose lookup returns the provider's page, read for its meta tags, rather than JSON. */
    const PAGE_TYPES = ['panopto', 'viostream'];

    /**
     * @var string[] Every player that calls get_from_url, directly or through player/oembed.js. A type outside this
     *     list builds no lookup URL; the players test compares it with the files that do.
     */
    const LOOKUP_TYPES = [
        'bunnystream', 'dyntube', 'gumlet', 'panopto', 'rumble', 'rutube', 'soundcloud', 'spotify', 'spotlightr',
        'sproutvideo', 'vimeo', 'viostream', 'wistia',
    ];

    /**
     * The answer to one get_from_url request: the body to clean and relay, or an empty string for a refused or failed
     * lookup.
     *
     * The caller has already authorised the context as ajax.php does (require_login on the module and :view, or
     * :addinstance in a course or category); this decides only which URL that caller may have fetched.
     *
     * @param \context $context The context the request named, already authorised.
     * @param string $url The URL asked for, cleaned as PARAM_URL.
     * @return string The provider's answer, or an empty string.
     */
    public static function answer(\context $context, string $url): string {
        $author = self::is_author($context);
        if (!$author) {
            if (!$context instanceof \context_module) {
                return '';
            }
            $cm = get_coursemodule_from_id('', $context->instanceid, 0, false, MUST_EXIST);
            $expected = self::expected_for_cm($cm);
            // Null: the owning module lists no videos, so it vouches for no lookup.
            if ($expected === null || !in_array(self::normalise($url), $expected, true)) {
                return '';
            }
        }
        // Normalised, so the request and its cache entry are the ones the comparison above accepted.
        return self::fetch(self::normalise($url), self::rate_key(), $author ? self::AUTHOR_RATE_LIMIT : self::VIEWER_RATE_LIMIT);
    }

    /**
     * Whether the caller is authoring in a context: free to look up any allow-listed URL.
     *
     * @param \context $context The context.
     * @return bool
     */
    public static function is_author(\context $context): bool {
        if ($context instanceof \context_module) {
            return coursestaff::is_staff($context, 'mod/interactivevideo:edit');
        }
        if ($context instanceof \context_course || $context instanceof \context_coursecat) {
            return coursestaff::is_staff($context, 'mod/interactivevideo:addinstance');
        }
        return false;
    }

    /**
     * The normalised lookup URLs a learner of a course module may ask for, or null when its module lists no videos
     * (then such a caller may ask for none).
     *
     * @param \stdClass $cm The course module row, with modname.
     * @return string[]|null
     */
    public static function expected_for_cm(\stdClass $cm): ?array {
        $sources = self::sources_for($cm);
        if ($sources === null) {
            return null;
        }
        $urls = [];
        foreach ($sources as $source) {
            foreach (self::expected_urls((string) ($source['type'] ?? ''), (string) ($source['url'] ?? '')) as $url) {
                $urls[self::normalise($url)] = true;
            }
        }
        return array_keys($urls);
    }

    /**
     * The videos the owning module of a course module lists, through `\mod_<modname>\local\video_sources`.
     *
     * Keyed on the module name, as {@see outcome_mapping::source_for()} is, so another module opts in by declaring the
     * class. Flexbook's video page is this plugin's own content type, so a Flexbook without the class is answered from
     * {@see flexbook_video_sources}. Any other module without it returns null, and its learners get no lookup.
     *
     * @param \stdClass $cm The course module row, with modname.
     * @return array|null A list of ['type' => ..., 'url' => ...], or null.
     */
    public static function sources_for(\stdClass $cm): ?array {
        $modname = clean_param((string) ($cm->modname ?? ''), PARAM_PLUGIN);
        if ($modname === '') {
            return null;
        }
        $class = '\\mod_' . $modname . '\\local\\video_sources';
        if ($modname === 'flexbook' && !class_exists($class)) {
            // Its video page is this plugin's content type, so its videos are listed here.
            $class = flexbook_video_sources::class;
        }
        if (!class_exists($class) || !is_subclass_of($class, video_source_provider::class)) {
            return null;
        }
        return $class::videos_for_cm($cm);
    }

    /**
     * The URLs the player of a type asks get_from_url for, given the video URL it was loaded with.
     *
     * Each branch is a copy of the JavaScript in amd/src/player/<type>.js, load() and getInfo() alike (where they
     * differ, the union). tests/metadata_lookup_players_test.php pins those expressions, so a change to one of them
     * fails there until the branch here follows. Where the player would refuse the video (a pattern that does not
     * match), the branch still returns what it would have built, or nothing: either way only a URL derived from the
     * stored video can be asked for.
     *
     * @param string $type The player type, as stored.
     * @param string $videourl The video URL, as stored.
     * @return string[] The lookup URLs, possibly none.
     */
    public static function expected_urls(string $type, string $videourl): array {
        $url = $videourl;
        switch ($type) {
            case 'bunnystream':
                return ['https://video.bunnycdn.com/OEmbed?url=' . self::encode_uri_component($url)];
            case 'dyntube':
                // Not anchored: the first match anywhere in the link; a link that does not match builds "null".
                $match = [];
                preg_match('~(?:https?://)?(?:videos\.dyntube\.com|dyntube\.com)/(?:videos|iframes)/([^/]+)~', $url, $match);
                $videoid = $match[1] ?? 'null';
                $canonical = 'https://videos.dyntube.com/videos/' . $videoid;
                return ['https://videos.dyntube.com/oembed/oembed.json?url=' . self::encode_uri_component($canonical)];
            case 'gumlet':
                if (!preg_match('~(?:https?://)?(?:play\.gumlet\.io/embed|gumlet\.tv/watch)/([A-Za-z0-9]+)~i', $url, $match)) {
                    return [];
                }
                return ['https://api.gumlet.com/v1/oembed?url='
                    . self::encode_uri_component('https://gumlet.tv/watch/' . $match[1])];
            case 'panopto':
            case 'viostream':
                // The page itself, read for its meta tags.
                return [$url];
            case 'rumble':
                return ['https://rumble.com/api/Media/oembed.json?url=' . self::encode_uri_component($url)];
            case 'rutube':
                return self::rutube_urls($url);
            case 'soundcloud':
                return ['https://soundcloud.com/oembed?format=json&url=' . self::encode_uri_component($url)];
            case 'spotify':
                return ['https://open.spotify.com/oembed?url=' . self::encode_uri_component($url)];
            case 'spotlightr':
                if (!preg_match('~(?:https?://)?((?:[a-z0-9-]+\.)?cdn\.spotlightr\.com)/watch/([A-Za-z0-9=]+)~i', $url, $match)) {
                    return [];
                }
                return ['https://api.spotlightr.com/getOEmbed?format=json&url='
                    . self::encode_uri_component('https://' . $match[1] . '/watch/' . $match[2])];
            case 'sproutvideo':
                $pattern = '~(?:https?://)?(?:[^.]+\.)*(?:sproutvideo\.com/(?:videos|embed)|vids\.io/videos)/(.+)~';
                if (!preg_match($pattern, $url, $match)) {
                    return [];
                }
                $videoid = $match[1];
                if (!str_contains($url, 'embed')) {
                    $videoid = explode('/', $videoid)[0];
                }
                // Not encoded: the player interpolates the id as it is.
                return ['https://sproutvideo.com/oembed.json?url=https://sproutvideo.com/videos/' . $videoid];
            case 'vimeo':
                return ['https://vimeo.com/api/oembed.json?url=' . self::encode_uri_component($url)];
            case 'wistia':
                return ['https://fast.wistia.com/oembed.json?url=' . self::encode_uri_component($url)];
        }
        return [];
    }

    /**
     * Rutube's lookup: the play options of the video id, with the private key when the link carries one.
     *
     * getInfo() matches the wider pattern (optional scheme and www) and load() the narrower; both capture the same
     * remainder where both match, so the wider one gives the union. parseLink() then cuts the id at "?", requires it to
     * be an id, and reads the key from what follows the first "/?p=" up to "&", encoded.
     *
     * @param string $url The video URL.
     * @return string[]
     */
    private static function rutube_urls(string $url): array {
        if (!preg_match('~(?:https?://)?(?:www\.)?(?:rutube\.ru/video/(?:private/)?)(.+)~', $url, $match)) {
            return [];
        }
        $videoid = explode('?', $match[1])[0];
        if (!preg_match('~^[A-Za-z0-9_-]+/?$~D', $videoid)) {
            return [];
        }
        $keys = explode('/?p=', $url);
        $key = count($keys) > 1 ? self::encode_uri_component(explode('&', $keys[1])[0]) : '';
        return ['https://rutube.ru/api/play/options/' . $videoid . ($key !== '' ? '?p=' . $key : '')];
    }

    /**
     * JavaScript's encodeURIComponent(): rawurlencode() also escapes "!", "*", "'", "(" and ")", which it leaves.
     *
     * @param string $value The value, UTF-8.
     * @return string
     */
    public static function encode_uri_component(string $value): string {
        return strtr(rawurlencode($value), ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')']);
    }

    /**
     * A URL with its scheme and host lower-cased and its fragment dropped, the rest as it is.
     *
     * The fragment never reaches the provider, so keeping it would only make one lookup many cache entries, each fetched
     * and counted anew.
     *
     * @param string $url The URL.
     * @return string
     */
    public static function normalise(string $url): string {
        $url = explode('#', $url, 2)[0];
        if (preg_match('~^([A-Za-z][A-Za-z0-9+.\-]*)://([^/?#]*)(.*)$~s', $url, $match)) {
            return strtolower($match[1]) . '://' . strtolower($match[2]) . $match[3];
        }
        return $url;
    }

    /**
     * Whether a URL's host is one whose answer may be a page: Viostream's share host, or a Panopto server as the
     * Panopto player recognises one (a host containing "panopto.", which an administrator may also have added to
     * allowedfetchhosts for a custom domain). The provider allow list still applies on top.
     *
     * Decided on the URL asked for: a redirect the fetcher follows does not change what kind of answer is accepted.
     *
     * @param string $url The URL asked for.
     * @return bool
     */
    public static function page_allowed(string $url): bool {
        $host = rtrim(strtolower((string) parse_url($url, PHP_URL_HOST)), '.');
        return $host === 'share.viostream.com' || preg_match('~panopto\.[^.]~', $host) === 1;
    }

    /**
     * Whether a fetched body may be cached and relayed for the URL it came from (rule 2).
     *
     * @param string $url The URL asked for.
     * @param string $body The body the fetcher returned.
     * @return bool
     */
    public static function body_accepted(string $url, string $body): bool {
        if ($body === '') {
            return false;
        }
        if (oembed_html::is_page_shaped($body)) {
            return self::page_allowed($url);
        }
        return strlen($body) <= self::JSON_MAX_BYTES && oembed_html::clean_response($body) !== '';
    }

    /**
     * A Rutube answer with only the members its player reads; any other body as it is.
     *
     * @param string $url The URL asked for.
     * @param string $body The body the fetcher returned.
     * @return string The body to judge, cache and relay.
     */
    private static function cut_to_player(string $url, string $body): string {
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== 'rutube.ru') {
            return $body;
        }
        $answer = json_decode($body);
        // A refusal by Rutube carries none of them: it goes on as it came, for the player to report.
        if (!is_object($answer) || !isset($answer->html)) {
            return $body;
        }
        $cut = array_intersect_key(get_object_vars($answer), array_flip(self::RUTUBE_MEMBERS));
        return (string) json_encode($cut, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The bounded, cached fetch: a cached success, a remembered failure, or one request under the caller's ceiling.
     *
     * @param string $url The URL to fetch.
     * @param string|null $ratekey The caller's key in the ceiling's cache, or null for no ceiling (a server-side caller).
     * @param int $limit The caller's ceiling, when there is a key.
     * @return string The body, or an empty string for any failure or refusal.
     */
    public static function fetch(string $url, ?string $ratekey = null, int $limit = 0): string {
        $hosts = remote_fetcher::get_provider_hosts();
        // Refused before anything is counted or stored: no request would be made.
        if (!remote_fetcher::url_is_allowed($url, $hosts)) {
            return '';
        }
        // Hashed because a URL carries characters a cache key may not, ':' among them.
        $key = sha1($url);
        $cache = \cache::make('mod_interactivevideo', 'oembed_by_url');
        $cached = $cache->get($key);
        if ($cached !== false) {
            return (string) $cached;
        }
        $failures = \cache::make('mod_interactivevideo', 'oembed_failures');
        $failed = $failures->get($key);
        if ($failed !== false && time() - (int) $failed < self::FAILURE_TTL) {
            return '';
        }
        if ($ratekey !== null && !self::take_slot($ratekey, $limit)) {
            return '';
        }

        try {
            $body = remote_fetcher::fetch($url, $hosts);
        } catch (\moodle_exception $e) {
            $body = '';
        }
        $body = self::cut_to_player($url, $body);
        if (!self::body_accepted($url, $body)) {
            $failures->set($key, time());
            return '';
        }
        $cache->set($key, $body);
        return $body;
    }

    /**
     * The key the ceiling counts a caller under.
     *
     * A user by id. The guest account is one user for every guest, so a guest is counted by address instead
     * (getremoteaddr(), which honours the site's reverse proxy settings): one guest at the ceiling does not refuse
     * every other guest, and guests behind one address share one count. Hashed to fit a simple key.
     *
     * @return string
     */
    public static function rate_key(): string {
        global $USER;
        if (isguestuser() || empty($USER->id)) {
            return 'g' . sha1((string) getremoteaddr());
        }
        return 'u' . (int) $USER->id;
    }

    /**
     * Count one uncached lookup against a caller's ceiling, or refuse it when the window is full.
     *
     * A fixed window opened by the first lookup. Read then written without a lock, so concurrent requests of one caller
     * can each pass on the same count: the ceiling may be overshot by the number of requests a browser runs at once,
     * which bounds it no less.
     *
     * @param string $ratekey The caller's key.
     * @param int $limit The ceiling.
     * @return bool True when the lookup may go out.
     */
    private static function take_slot(string $ratekey, int $limit): bool {
        $cache = \cache::make('mod_interactivevideo', 'oembed_lookup_rate');
        $now = time();
        $state = $cache->get($ratekey);
        if (!is_array($state) || $now - (int) ($state['start'] ?? 0) >= self::RATE_WINDOW) {
            $state = ['start' => $now, 'count' => 0];
        }
        if ((int) $state['count'] >= $limit) {
            return false;
        }
        $state['count'] = (int) $state['count'] + 1;
        $cache->set($ratekey, $state);
        return true;
    }
}
