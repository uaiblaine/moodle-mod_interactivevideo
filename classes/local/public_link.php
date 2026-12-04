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
 * Signed, expiring links to a file of a host's public area, for the document viewers that fetch it without a session.
 *
 * Both sides live here: {@see self::url()} signs, {@see self::verify_request()} is what the hosts' pluginfile callbacks
 * ask. The signature travels as two query parameters, so the path still ends in the file name and the link survives
 * the URL encoding the Office and Google viewers put around it. It covers the context, the component, the area, the
 * item, the path, the name and the expiry, so a link opens one file of one host and nothing else.
 *
 * The secret is a per-site random value in this plugin's configuration (shared database state, the same on every
 * node), created once under a core lock and never shown in the settings.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class public_link {
    /** @var string The file area the links open. */
    public const FILEAREA = 'public';

    /** @var string The query parameter carrying the expiry, a Unix time. */
    public const PARAM_EXPIRES = 'expires';

    /** @var string The query parameter carrying the MAC, 64 lowercase hex digits. */
    public const PARAM_SIGNATURE = 'signature';

    /** @var string The config_plugins name of the secret. */
    public const SECRET_CONFIG = 'publiclinksecret';

    /** @var int Seconds in the window an expiry is rounded to. */
    public const WINDOW = HOURSECS;

    /** @var string[] The components whose public area is served by a signed link. */
    private const COMPONENTS = ['mod_interactivevideo', 'mod_flexbook'];

    /** @var string The lock type the secret is created under. */
    private const LOCK_TYPE = 'mod_interactivevideo_public_link';

    /** @var int Seconds a request waits for another to finish creating the secret. */
    private const LOCK_TIMEOUT = 10;

    /** @var int The shortest secret accepted as one; anything shorter is replaced. */
    private const MIN_SECRET_LENGTH = 32;

    /**
     * The signed link to a file of a public area.
     *
     * The expiry is the end of the next whole hour, so every link made within one hour is the same URL (the viewers
     * cache per URL) and a link lives between one and two hours.
     *
     * @param \stored_file $file A file of the public area of mod_interactivevideo or mod_flexbook.
     * @return \moodle_url
     * @throws \coding_exception When the file is of another area or component.
     * @throws \moodle_exception When the secret is missing and its lock cannot be taken.
     */
    public static function url(\stored_file $file): \moodle_url {
        if ($file->get_filearea() !== self::FILEAREA || !in_array($file->get_component(), self::COMPONENTS, true)) {
            throw new \coding_exception('Only a file of a host\'s public area has a signed link.');
        }
        $expires = (intdiv(self::now(), self::WINDOW) + 2) * self::WINDOW;
        $signature = self::mac(
            self::ensure_secret(),
            (int) $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            (int) $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename(),
            $expires
        );
        $url = \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        );
        $url->param(self::PARAM_EXPIRES, $expires);
        $url->param(self::PARAM_SIGNATURE, $signature);
        return $url;
    }

    /**
     * What the current request's signature says about a file of a public area.
     *
     * A request with neither parameter carries no signature, and the caller treats it as any other request (login and
     * the view capability). A request with either is answered here and nowhere else: one parameter alone, an empty or
     * malformed value, an unparsable path, an expired link and a wrong MAC are all false, so the caller gives every one
     * of them the not-found answer a missing file gets.
     *
     * @param \context $context The context core resolved from the URL.
     * @param string $component The host whose callback asks: its own component, never one read from the request.
     * @param array $args The path after the file area, as core hands it to the callback: item id, folders, file name.
     * @return bool|null Null without a signature, true for a valid one, false otherwise.
     */
    public static function verify_request(\context $context, string $component, array $args): ?bool {
        try {
            $expires = optional_param(self::PARAM_EXPIRES, null, PARAM_RAW);
            $signature = optional_param(self::PARAM_SIGNATURE, null, PARAM_RAW);
        } catch (\coding_exception $e) {
            // An array in either parameter: a signature was sent, and it is not one.
            return false;
        }
        if ($expires === null && $signature === null) {
            return null;
        }
        if (!is_string($expires) || !is_string($signature) || count($args) < 2) {
            return false;
        }
        $itemid = array_shift($args);
        $filename = array_pop($args);
        if (!is_string($itemid) && !is_int($itemid) || !ctype_digit((string) $itemid) || !is_string($filename)) {
            return false;
        }
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        return self::verify(
            (int) $context->id,
            $component,
            self::FILEAREA,
            (int) $itemid,
            $filepath,
            $filename,
            $expires,
            $signature
        );
    }

    /**
     * Whether a signature opens one file now.
     *
     * Refuses before any comparison an expiry or a MAC that is not of the shape {@see self::url()} writes, an expiry
     * already reached or later than any link this site issues, and a site that has no secret yet (nothing was ever
     * signed, so nothing can be valid, and a visitor never makes one).
     *
     * @param int $contextid The file's context.
     * @param string $component The file's component.
     * @param string $filearea The file's area.
     * @param int $itemid The file's item id.
     * @param string $filepath The file's path, with both slashes.
     * @param string $filename The file's name.
     * @param string $expires The expiry as the request carried it.
     * @param string $signature The MAC as the request carried it.
     * @return bool
     */
    public static function verify(
        int $contextid,
        string $component,
        string $filearea,
        int $itemid,
        string $filepath,
        string $filename,
        string $expires,
        string $signature
    ): bool {
        if ($filearea !== self::FILEAREA || !in_array($component, self::COMPONENTS, true)) {
            return false;
        }
        if (!preg_match('/^[1-9]\d{0,11}$/D', $expires) || !preg_match('/^[0-9a-f]{64}$/D', $signature)) {
            return false;
        }
        $now = self::now();
        $expiry = (int) $expires;
        if ($expiry <= $now || $expiry > $now + 2 * self::WINDOW) {
            return false;
        }
        $secret = self::stored_secret();
        if ($secret === null) {
            return false;
        }
        $expected = self::mac($secret, $contextid, $component, $filearea, $itemid, $filepath, $filename, $expiry);
        return hash_equals($expected, $signature);
    }

    /**
     * The site's secret, created when there is none.
     *
     * Check, lock, check again: two requests that both find no secret must not each write one, or the links the first
     * handed out would stop verifying. The second read goes to the database, not the config cache, so it sees what a
     * request on another node wrote while this one waited for the lock.
     *
     * @return string
     * @throws \moodle_exception When the lock cannot be taken in time.
     */
    public static function ensure_secret(): string {
        global $DB;
        $secret = self::stored_secret();
        if ($secret !== null) {
            return $secret;
        }
        $lock = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)->get_lock('secret', self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('publiclinkbusy', 'mod_interactivevideo');
        }
        try {
            $stored = $DB->get_field('config_plugins', 'value', [
                'plugin' => 'mod_interactivevideo',
                'name' => self::SECRET_CONFIG,
            ]);
            if (is_string($stored) && strlen($stored) >= self::MIN_SECRET_LENGTH) {
                return $stored;
            }
            $secret = bin2hex(random_bytes(32));
            set_config(self::SECRET_CONFIG, $secret, 'mod_interactivevideo');
            return $secret;
        } finally {
            $lock->release();
        }
    }

    /**
     * The secret as stored, or null when there is none worth the name.
     *
     * @return string|null
     */
    private static function stored_secret(): ?string {
        $secret = get_config('mod_interactivevideo', self::SECRET_CONFIG);
        return is_string($secret) && strlen($secret) >= self::MIN_SECRET_LENGTH ? $secret : null;
    }

    /**
     * The MAC of one file and expiry.
     *
     * Every field is length-prefixed, so no file name or path can shift a boundary and pass for another file.
     *
     * @param string $secret The site's secret.
     * @param int $contextid The file's context.
     * @param string $component The file's component.
     * @param string $filearea The file's area.
     * @param int $itemid The file's item id.
     * @param string $filepath The file's path.
     * @param string $filename The file's name.
     * @param int $expires The expiry.
     * @return string 64 lowercase hex digits.
     */
    private static function mac(
        string $secret,
        int $contextid,
        string $component,
        string $filearea,
        int $itemid,
        string $filepath,
        string $filename,
        int $expires
    ): string {
        $fields = [(string) $contextid, $component, $filearea, (string) $itemid, $filepath, $filename, (string) $expires];
        $message = implode('|', array_map(fn(string $field): string => strlen($field) . ':' . $field, $fields));
        return hash_hmac('sha256', $message, $secret);
    }

    /**
     * The current time, from core's clock so tests can freeze it.
     *
     * @return int
     */
    private static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }
}
