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
 * The seam to local_bunnystream: uploads to the site's Bunny Stream library and tokenised playback of its videos.
 *
 * The companion is optional and never named in version.php: every method answers as if it were absent when its
 * API class does not exist or the companion is switched off, and the plugin then behaves exactly as without it.
 * Only URLs of the configured library take this path; a Bunny URL of another library keeps the public oEmbed one.
 *
 * Every decision about who may upload, play or attach is here, called by every door: ajax.php's
 * get_bunnystream, mod_form's validation() and lib.php's add and update.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class bunnystream {
    /** @var string The companion's API class. */
    private const API = '\local_bunnystream\api';

    /** @var string The upload destination setting's value for Moodle's own files (the default). */
    public const DESTINATION_MOODLE = 'moodle';

    /** @var string The upload destination setting's value for the Bunny Stream library. */
    public const DESTINATION_BUNNY = 'bunnystream';

    /** @var string[] The outcomes the player may be told about; anything else reads as unknown. */
    private const OUTCOMES = ['processing', 'ready', 'readywitherrors', 'failed', 'unknown'];

    /**
     * Whether the companion is installed, switched on and configured.
     *
     * @return bool
     */
    public static function available(): bool {
        return class_exists(self::API) && \local_bunnystream\api::is_available();
    }

    /**
     * Whether the activity form uploads to Bunny: the administrator chose it and the companion is available.
     *
     * @return bool
     */
    public static function uploads_to_bunny(): bool {
        return get_config('mod_interactivevideo', 'uploaddestination') === self::DESTINATION_BUNNY && self::available();
    }

    /**
     * The video guid of a URL of the configured library.
     *
     * @param string $url Any URL.
     * @return string|null Lower-case guid, or null when the URL is not a player URL of the site's library.
     */
    public static function own_guid(string $url): ?string {
        if ($url === '' || !self::available()) {
            return null;
        }
        $parsed = \local_bunnystream\api::parse_embed_url($url);
        if ($parsed === null || empty($parsed['ownlibrary'])) {
            return null;
        }
        return strtolower((string) $parsed['videoguid']);
    }

    /**
     * Authorise one iframe of a video of the site's library, after the caller's right to it.
     *
     * A module context is a viewer of that activity: the guid must be the one in the activity's stored URL, or the
     * caller must author there (the rule of get_vdocipher). A course or category context is a teacher creating an
     * activity, entered as staff. A module of another type (mod_flexbook shares the players) and a URL of another
     * library are not this path: the answer says so and the player takes the public one, as before.
     *
     * @param \context $context The context the player posted.
     * @param string $url The video URL the player is about to show.
     * @return array managed (bool); when managed: playable, outcome and, only when playable, embedurl, params (list
     *     of name and value), referrerpolicy and expires.
     * @throws \moodle_exception|\require_login_exception|\required_capability_exception When the caller may not.
     */
    public static function playback(\context $context, string $url): array {
        global $DB;
        $unmanaged = ['managed' => false];
        if ($context->contextlevel == CONTEXT_MODULE) {
            $cm = get_coursemodule_from_id('', $context->instanceid, 0, false, MUST_EXIST);
            if ($cm->modname !== 'interactivevideo') {
                return $unmanaged;
            }
            require_login($cm->course, false, $cm);
            require_capability('mod/interactivevideo:view', $context);
            $guid = self::own_guid($url);
            if ($guid === null) {
                return $unmanaged;
            }
            $stored = (string) $DB->get_field('interactivevideo', 'videourl', ['id' => $cm->instance]);
            if (self::own_guid($stored) !== $guid) {
                coursestaff::require_staff($context, 'mod/interactivevideo:edit');
            }
        } else if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT], true)) {
            coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');
            $guid = self::own_guid($url);
            if ($guid === null) {
                return $unmanaged;
            }
        } else {
            throw new \moodle_exception('invalidcontext');
        }

        try {
            $grant = \local_bunnystream\api::get_playback($guid);
        } catch (\moodle_exception $e) {
            return ['managed' => true, 'playable' => false, 'outcome' => 'unknown'];
        }
        $outcome = in_array($grant['outcome'] ?? '', self::OUTCOMES, true) ? $grant['outcome'] : 'unknown';
        if (empty($grant['playable'])) {
            // No token for an iframe that is not mounted.
            return ['managed' => true, 'playable' => false, 'outcome' => $outcome];
        }
        $params = [];
        foreach ((array) $grant['params'] as $name => $value) {
            $params[] = ['name' => (string) $name, 'value' => (string) $value];
        }
        return [
            'managed' => true,
            'playable' => true,
            'outcome' => $outcome,
            'embedurl' => (string) $grant['embedurl'],
            'params' => $params,
            'referrerpolicy' => (string) $grant['referrerpolicy'],
            'expires' => (int) $grant['expires'],
        ];
    }

    /**
     * Why an activity may not store this video, or null when it may.
     *
     * A URL of the site's library is stored only for an upload the companion records as the user's in this course
     * (is_upload_of()), whose file has arrived and whose conversion has not failed, or when it is the video the activity
     * already holds: is_upload_of() says who uploaded a video, not who may keep it, and a colleague editing the
     * activity is not its uploader. Any other URL, including one of another Bunny library, is not this rule's.
     *
     * @param string|null $posted The guid the upload panel put in the form ({@see self::posted_upload()}), or null
     *     for a URL typed or pasted.
     * @param string $videourl The URL the activity stores.
     * @param int $courseid The activity's course.
     * @param int $userid The user saving.
     * @param int $instanceid The activity being updated, 0 for a new one; from the server, never the post.
     * @return string|null A string id of mod_interactivevideo, or null.
     */
    public static function video_refusal(
        ?string $posted,
        string $videourl,
        int $courseid,
        int $userid,
        int $instanceid = 0
    ): ?string {
        $guid = self::own_guid($videourl);
        if ($posted !== null) {
            if (!self::available()) {
                return 'bunnyupload_unavailable';
            }
            if ($guid === null || $guid !== strtolower(trim($posted))) {
                return 'bunnyupload_notfound';
            }
            $notyours = 'bunnyupload_notfound';
        } else {
            if ($guid === null) {
                return null;
            }
            $notyours = 'bunnyupload_notyours';
        }
        if (self::is_kept($guid, $instanceid)) {
            return null;
        }
        if (!self::is_users_upload_in_course($guid, $courseid, $userid)) {
            return $notyours;
        }
        try {
            $status = \local_bunnystream\api::get_upload_status($guid, $userid);
        } catch (\moodle_exception $e) {
            return $notyours;
        }
        if (!in_array($status['state'] ?? '', ['uploaded', 'attached'], true)) {
            return 'bunnyupload_notarrived';
        }
        if (($status['outcome'] ?? '') === 'failed') {
            return 'bunnyupload_failed';
        }
        return null;
    }

    /**
     * Whether the activity already stores this video of the library.
     *
     * @param string $guid Video guid, lower case.
     * @param int $instanceid The activity, 0 for a new one.
     * @return bool
     */
    private static function is_kept(string $guid, int $instanceid): bool {
        global $DB;
        if ($instanceid <= 0) {
            return false;
        }
        $stored = $DB->get_field('interactivevideo', 'videourl', ['id' => $instanceid]);
        return $stored !== false && self::own_guid((string) $stored) === $guid;
    }

    /**
     * Whether the companion records the upload as the user's, in the course.
     *
     * Its status service answers any user who may upload in the session's course, so it cannot say this; the
     * companion's is_upload_of() reads the session row. A companion without that method is refused, never assumed.
     *
     * @param string $guid Video guid.
     * @param int $courseid The activity's course.
     * @param int $userid The user saving.
     * @return bool
     */
    private static function is_users_upload_in_course(string $guid, int $courseid, int $userid): bool {
        $coursecontext = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$coursecontext || !method_exists(self::API, 'is_upload_of')) {
            return false;
        }
        return \local_bunnystream\api::is_upload_of($guid, $coursecontext, $userid) === true;
    }

    /**
     * The address an upload is stored under, built by the companion from the guid alone.
     *
     * A posted upload never takes the address from the post: the browser's URL field can be hidden, disabled or
     * cleared by the form's own scripts, and a second posted field naming the video is one more thing to check.
     *
     * @param string $guid The upload's guid.
     * @return string The embed URL, or '' when the companion cannot name it (off, not configured, not a guid).
     */
    public static function upload_url(string $guid): string {
        if (!self::available()) {
            return '';
        }
        try {
            $url = (string) \local_bunnystream\api::get_playback($guid)['embedurl'];
        } catch (\moodle_exception $e) {
            return '';
        }
        return self::own_guid($url) === strtolower(trim($guid)) ? $url : '';
    }

    /**
     * The guid of a Bunny upload the form is saving, or null when it saves something else.
     *
     * An upload counts only from the upload stage (source "file"): a link typed afterwards replaces it.
     *
     * @param \stdClass|array $data The form's data.
     * @return string|null
     */
    public static function posted_upload(\stdClass|array $data): ?string {
        $data = (array) $data;
        $guid = strtolower(trim((string) ($data['bunnyupload'] ?? '')));
        if ($guid === '' || ($data['source'] ?? '') !== 'file') {
            return null;
        }
        return $guid;
    }

    /**
     * Turn a Bunny upload into the record the activity stores: a URL source of type bunnystream.
     *
     * @param \stdClass $data The form's data, changed in place.
     * @return void
     */
    public static function store_as_link(\stdClass $data): void {
        $guid = self::posted_upload($data);
        if ($guid === null) {
            unset($data->bunnyupload);
            return;
        }
        $data->source = 'url';
        $data->type = 'bunnystream';
        $data->video = 0;
        $data->videourl = self::upload_url($guid);
    }

    /**
     * Refuse storing a video of the library the user may not store, then record that the activity uses it, before
     * anything is written.
     *
     * Validation can be skipped by other routes (the course page's drop and CSV, the generator), so add and update ask
     * again. The attach runs before the activity's row is written, so its own refusals leave nothing behind; it is
     * idempotent, and an attached session is never signed again, cleaned up or discarded.
     *
     * @param \stdClass $moduleinstance The data being saved: videourl, course, instance on an update, and bunnyupload
     *     for a video the upload panel sent.
     * @param int $userid The user saving.
     * @return void
     * @throws \moodle_exception
     */
    public static function require_video_allowed(\stdClass $moduleinstance, int $userid): void {
        $posted = strtolower(trim((string) ($moduleinstance->bunnyupload ?? '')));
        if ($posted !== '') {
            // An upload is stored under the address the companion gives, whatever the caller sent.
            $moduleinstance->videourl = self::upload_url($posted);
        }
        $videourl = (string) ($moduleinstance->videourl ?? '');
        $courseid = (int) $moduleinstance->course;
        $instanceid = (int) ($moduleinstance->instance ?? 0);
        $refusal = self::video_refusal($posted === '' ? null : $posted, $videourl, $courseid, $userid, $instanceid);
        if ($refusal !== null) {
            throw new \moodle_exception($refusal, 'mod_interactivevideo');
        }
        $guid = self::own_guid($videourl);
        if ($guid === null || self::is_kept($guid, $instanceid)) {
            // Not the library's, or attached when it was first saved.
            return;
        }
        \local_bunnystream\api::attach_upload($guid, \context_course::instance($courseid), $userid);
    }

    /**
     * What the upload panel needs to know: the companion's limits, as the browser checks them before starting.
     *
     * @return array maxbytes and maxduration (seconds), 0 for no limit.
     */
    public static function limits(): array {
        return [
            'maxbytes' => max(0, (int) get_config('local_bunnystream', 'maxbytes')),
            'maxduration' => max(0, (int) get_config('local_bunnystream', 'maxduration')),
        ];
    }
}
