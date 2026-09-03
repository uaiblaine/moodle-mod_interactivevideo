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
 * Whether this site is a development, staging or intranet installation.
 *
 * Paid content types do not need a licence activation on such a site, the way a licence for a
 * site builder is not consumed by the local copy it was developed on. The decision is taken from
 * the host of $CFG->wwwroot alone, with no setting to flip: a public site cannot pretend to be a
 * development one without running under a hostname that is not reachable from the internet.
 *
 * The rules follow the ones Bricks Builder publishes for its licence
 * (https://academy.bricksbuilder.io/builder/license/license-and-updates/#local): loopback and
 * private addresses, the local and testing top-level domains, intranet top-level domains, and
 * the dev., staging. and test. subdomain prefixes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class development_site {
    /** @var string[] Hostnames that are a development site on their own. */
    private const HOSTS = ['localhost', '127.0.0.1', '::1'];

    /**
     * @var string[] Top-level domains that only resolve locally or inside an organisation.
     *
     * .localhost, .local, .test and .wip are the local and testing ones; the rest are the intranet
     * names Bricks lists. None of them is delegated on the public internet.
     */
    private const TLDS = ['localhost', 'local', 'test', 'wip', 'intranet', 'internal', 'private', 'corp', 'home', 'lan'];

    /** @var string[] Leading labels that mark a copy of a site rather than the site itself. */
    private const PREFIXES = ['dev', 'staging', 'test'];

    /**
     * Whether the site at $wwwroot is a development, staging or intranet installation.
     *
     * @param string|null $wwwroot The site URL to judge; the current site's when null.
     * @return bool
     */
    public static function is_development_site(?string $wwwroot = null): bool {
        global $CFG;

        $host = self::host($wwwroot ?? (string) $CFG->wwwroot);
        if ($host === '') {
            return false;
        }

        if (in_array($host, self::HOSTS, true)) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::is_private_address($host);
        }

        $labels = explode('.', $host);
        if (count($labels) === 1) {
            // A bare hostname resolves only inside its own network.
            return true;
        }

        if (in_array(end($labels), self::TLDS, true)) {
            return true;
        }

        return in_array($labels[0], self::PREFIXES, true);
    }

    /**
     * The lower-case host of a URL, without an IPv6 address's brackets.
     *
     * @param string $url The URL.
     * @return string Empty when the URL has no host.
     */
    private static function host(string $url): string {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return strtolower(trim($host, '[]'));
    }

    /**
     * Whether an IP address is a loopback or private (RFC 1918 / RFC 4193) address.
     *
     * @param string $ip A valid IPv4 or IPv6 address.
     * @return bool
     */
    private static function is_private_address(string $ip): bool {
        // The public-range check of filter_var() refuses exactly the private and reserved ranges,
        // which is the question here: is this address reachable from the internet.
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

        return $public === false;
    }
}
