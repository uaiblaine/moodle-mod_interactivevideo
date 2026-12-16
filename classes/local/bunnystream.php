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
 * Every decision about who may upload, play, pick or attach is here, called by every door: ajax.php's get_bunnystream
 * and list_bunnystream, mod_form's validation(), lib.php's add and update, and the restore step.
 *
 * The recorded fact is the companion's grant ("this course may use this video", local_bunnystream's grants): an
 * activity plays a video of the library only while its course holds the grant, whatever its videourl says, so a
 * restore, a duplication or a course copy that wrote the URL without the save rule plays nothing it was not given.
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

    /** @var string The video type of Bunny Stream, as the videosources setting lists it. */
    public const SOURCE = 'bunnystream';

    /** @var string[] The outcomes the player may be told about; anything else reads as unknown. */
    private const OUTCOMES = ['processing', 'ready', 'readywitherrors', 'failed', 'missing', 'unknown'];

    /** @var string The outcome of a video the activity's course was not given: the player shows it as unavailable. */
    public const OUTCOME_NOTGRANTED = 'notgranted';

    /** @var int How many videos one restore may ask the companion to grant; each attempt is a call to Bunny. */
    public const RESTORE_GRANT_ATTEMPTS = 50;

    /** @var int[] Grant attempts per restore id, in this process: a restore runs in one. */
    private static array $restoreattempts = [];

    /** @var string[] The companion's methods this stage needs; without any of them, every grant decision refuses. */
    private const GRANT_METHODS = ['is_granted', 'can_grant', 'grant', 'list_library'];

    /** @var string[] The images of a video bunnyposter.php answers: the poster and the animated preview. */
    public const POSTER_KINDS = ['thumbnail', 'preview'];

    /** @var string[] The companion's image methods; an older companion without them has no image, never an error. */
    private const IMAGE_METHODS = ['get_image_url', 'get_image_lifetime'];

    /** @var int The longest a browser keeps bunnyposter.php's answer, in seconds. */
    private const POSTER_MAXAGE = 60;

    /**
     * Whether the companion is installed, switched on and configured.
     *
     * @return bool
     */
    public static function available(): bool {
        return class_exists(self::API) && \local_bunnystream\api::is_available();
    }

    /**
     * Whether the activity form draws its own play button and progress bar under a video of Bunny Stream.
     *
     * The companion is asked whether Bunny's player shows a control that plays the video, and only a yes leaves the bar
     * out: a companion that cannot tell, an older one without the question and an absent one all get the bar, since
     * without it the teacher may have no way to play the video.
     *
     * @param string $api The companion's API class; tests name their own.
     * @return bool
     */
    public static function preview_bar_needed(string $api = self::API): bool {
        if (!class_exists($api) || !method_exists($api, 'player_shows_play')) {
            return true;
        }
        return $api::player_shows_play() !== true;
    }

    /**
     * Whether the administrator lists Bunny Stream among the video sources (the videosources setting).
     *
     * Out of the list, no new video of the site's library is stored, picked or listed; an activity that holds one keeps
     * it and plays it ({@see self::video_refusal()}).
     *
     * @return bool
     */
    public static function listed_as_source(): bool {
        $sources = array_map('trim', explode(',', (string) get_config('mod_interactivevideo', 'videosources')));
        return in_array(self::SOURCE, $sources, true);
    }

    /**
     * Whether another plugin provides Bunny Stream as a video source.
     *
     * Its player and services then take the site's library over, and this class's playback and library doors are
     * closed for it. The public player, the form, the save and the restore stay here.
     *
     * @return bool
     */
    public static function source_declared(): bool {
        return isset(videosource\registry::sources()[self::SOURCE]);
    }

    /**
     * Whether the source another plugin provides for Bunny Stream also takes the form, the save, the restore and the
     * poster ({@see videosource\activity_source}).
     *
     * That part of this class then does nothing: the source is called for it ({@see videosource\dispatch}). A provider
     * from before that interface leaves it here.
     *
     * @return bool
     */
    public static function handed_over(): bool {
        return isset(videosource\dispatch::sources()[self::SOURCE]);
    }

    /**
     * Whether the appearance option for animated previews is offered: a video source has them, or this plugin draws
     * them itself for the site's library.
     *
     * @return bool
     */
    public static function previews_offered(): bool {
        return videosource\dispatch::has_previews() || (!self::handed_over() && self::available());
    }

    /**
     * Refuse a door of this class that the declared source has taken over.
     *
     * @return void
     * @throws \moodle_exception While a source is declared.
     */
    private static function require_no_source(): void {
        if (self::source_declared()) {
            throw new \moodle_exception('bunnystream_sourcedeclared', 'mod_interactivevideo');
        }
    }

    /**
     * Whether the activity form uploads to Bunny with this plugin's own panel: the administrator chose it, lists Bunny
     * Stream among the video sources, and the companion is available but does not take the uploads itself.
     *
     * A companion whose source implements {@see videosource\upload_source} draws the panel instead
     * ({@see videosource\upload}), so this one stands down exactly then.
     *
     * @return bool
     */
    public static function uploads_to_bunny(): bool {
        return get_config('mod_interactivevideo', 'uploaddestination') === self::DESTINATION_BUNNY
            && self::listed_as_source()
            && self::available()
            && !videosource\upload::handed_over(self::SOURCE);
    }

    /**
     * The video sources the activity form recognises: the site's videosources setting, plus Bunny Stream for an
     * activity whose stored row holds a video of the site's library.
     *
     * Such an activity stays editable when the administrator left Bunny Stream out of videosources: without this the
     * form's script would not recognise its type and would show its URL field disabled, which a browser does not post.
     * Its video is kept and any other video of the library refused by {@see self::video_refusal()}, which alone decides.
     *
     * @param array $types The videosources setting, split.
     * @param int $instanceid The activity being edited, 0 for a new one; from the server, never the post.
     * @return array
     */
    public static function video_types(array $types, int $instanceid = 0): array {
        $types = array_values(array_filter($types, fn($type): bool => $type !== ''));
        if (!self::handed_over() && !in_array(self::SOURCE, $types, true) && self::holds_library_video($instanceid)) {
            $types[] = self::SOURCE;
        }
        return $types;
    }

    /**
     * Whether the activity's stored row holds a video of the site's library.
     *
     * @param int $instanceid The activity, 0 for a new one.
     * @return bool
     */
    private static function holds_library_video(int $instanceid): bool {
        global $DB;
        if ($instanceid <= 0) {
            return false;
        }
        $stored = $DB->get_field('interactivevideo', 'videourl', ['id' => $instanceid]);
        return $stored !== false && self::own_guid((string) $stored) !== null;
    }

    /**
     * Whether the companion can record and read grants and list its library; an older one is refused, never assumed.
     *
     * @return bool
     */
    public static function library_available(): bool {
        if (!self::available()) {
            return false;
        }
        foreach (self::GRANT_METHODS as $method) {
            if (!method_exists(self::API, $method)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the course holds the grant of a video of the library.
     *
     * @param string $guid Video guid.
     * @param int $courseid The course.
     * @return bool
     */
    public static function is_granted(string $guid, int $courseid): bool {
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        return $context && self::library_available() && \local_bunnystream\api::is_granted($guid, $context) === true;
    }

    /**
     * Whether the course holds the grant of a video, or the user may give it now; writes nothing.
     *
     * @param string $guid Video guid.
     * @param int $courseid The course.
     * @param int $userid The user.
     * @return bool
     */
    private static function is_grantable(string $guid, int $courseid, int $userid): bool {
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        return $context && self::library_available() && \local_bunnystream\api::can_grant($guid, $context, $userid) === true;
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
     * A module context is a viewer of that activity: the guid must be the one in the activity's stored URL, and the
     * activity's course must hold its grant; another guid is an author's preview (the rule of get_vdocipher), which
     * needs that guid granted to the course or grantable by the author there, so a teacher of this course cannot play
     * another course's collection by its guid. A course context is a teacher creating an activity, entered as staff,
     * under the same grant rule. A category context has no course to grant to: no library video plays there. A module
     * of another type (mod_flexbook shares the players) and a URL of another library are not this path: the answer
     * says so and the player takes the public one, as before.
     *
     * @param \context $context The context the player posted.
     * @param string $url The video URL the player is about to show.
     * @return array managed (bool); when managed: playable, outcome and, only when playable, embedurl, params (list
     *     of name and value), tracks (the caption tracks: code and label), referrerpolicy, expires and, for a viewer
     *     of the activity's own video, watch (the viewing session's key and the beat interval in seconds).
     * @throws \moodle_exception|\require_login_exception|\required_capability_exception When the caller may not.
     */
    public static function playback(\context $context, string $url): array {
        global $DB, $USER;
        $unmanaged = ['managed' => false];
        // The activity whose own stored video this pair plays to a viewer: the only pair a viewing session measures.
        $viewed = null;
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
            self::require_no_source();
            $stored = (string) $DB->get_field('interactivevideo', 'videourl', ['id' => $cm->instance]);
            if (self::own_guid($stored) !== $guid) {
                coursestaff::require_staff($context, 'mod/interactivevideo:edit');
                self::require_previewable($guid, (int) $cm->course, (int) $USER->id);
            } else if (!self::is_granted($guid, (int) $cm->course)) {
                // Written by a restore, a duplication or a copy the course was not given: shown as unavailable.
                return ['managed' => true, 'playable' => false, 'outcome' => self::OUTCOME_NOTGRANTED];
            } else {
                $viewed = $cm;
            }
        } else if (in_array($context->contextlevel, [CONTEXT_COURSE, CONTEXT_COURSECAT], true)) {
            coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');
            $guid = self::own_guid($url);
            if ($guid === null) {
                return $unmanaged;
            }
            self::require_no_source();
            $coursecontext = $context->get_course_context(false);
            if (!$coursecontext) {
                throw new \moodle_exception('bunnylibrary_notgranted', 'mod_interactivevideo');
            }
            self::require_previewable($guid, (int) $coursecontext->instanceid, (int) $USER->id);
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
        $answer = [
            'managed' => true,
            'playable' => true,
            'outcome' => $outcome,
            'tracks' => self::tracks($grant['tracks'] ?? []),
            'embedurl' => (string) $grant['embedurl'],
            'params' => $params,
            'referrerpolicy' => (string) $grant['referrerpolicy'],
            'expires' => (int) $grant['expires'],
        ];
        // The length is Bunny's, through the companion; an older companion answers none and nothing is measured.
        $length = is_numeric($grant['length'] ?? null) ? (int) $grant['length'] : 0;
        $session = $viewed === null ? null : watch\recorder::open(
            $viewed,
            (int) $USER->id,
            (string) ($grant['libraryid'] ?? ''),
            $guid,
            $length,
            (int) $grant['expires']
        );
        if ($session !== null) {
            $answer['watch'] = ['session' => $session, 'interval' => watch\recorder::BEAT_SECONDS];
        }
        return $answer;
    }

    /**
     * The caption tracks of a grant, typed for the player: a code that can go in an address and a plain name.
     *
     * An older companion answers none.
     *
     * @param mixed $tracks The tracks the companion answered.
     * @return array List with code and label.
     */
    private static function tracks(mixed $tracks): array {
        $list = [];
        foreach (is_array($tracks) ? $tracks : [] as $track) {
            $code = is_array($track) ? (string) ($track['code'] ?? '') : '';
            if (preg_match('/^[A-Za-z]{1,3}(-auto)?$/D', $code) === 1) {
                $list[] = ['code' => $code, 'label' => clean_param((string) ($track['label'] ?? $code), PARAM_TEXT)];
            }
        }
        return $list;
    }

    /**
     * The stable address of an image of the activity's video, or null when the video is not one of the site's library.
     *
     * Nothing signed is stored or cached anywhere: this address names the course module and the kind, and
     * bunnyposter.php decides on each request ({@see self::poster_target()}). Null while the companion is absent or off.
     *
     * @param int $cmid The activity's course module id.
     * @param string $videourl The activity's stored video URL.
     * @param string $kind One of {@see self::POSTER_KINDS}.
     * @return string|null The absolute address, unescaped.
     * @throws \coding_exception For a kind outside the two.
     */
    public static function poster_address(int $cmid, string $videourl, string $kind): ?string {
        if (!in_array($kind, self::POSTER_KINDS, true)) {
            throw new \coding_exception('Unknown poster kind: ' . $kind);
        }
        if (self::own_guid($videourl) === null || self::handed_over()) {
            return null;
        }
        return (new \moodle_url('/mod/interactivevideo/bunnyposter.php', ['id' => $cmid, 'kind' => $kind]))->out(false);
    }

    /**
     * The poster a page prints: the stored one when it is an address, else the library's thumbnail address of a video
     * of the site's library, else the stored value as it was.
     *
     * The value handed back still goes through each page's own cleaning and escaping, as the stored one always did; an
     * uploaded custom poster is decided by the caller before or after, and wins.
     *
     * @param string $poster The stored poster.
     * @param int $cmid The activity's course module id.
     * @param string $videourl The activity's stored video URL.
     * @return string
     */
    public static function poster_or_library_thumbnail(string $poster, int $cmid, string $videourl): string {
        if (external_url::clean($poster) !== '') {
            return $poster;
        }
        return videosource\dispatch::image_url($cmid, $videourl, 'thumbnail')
            ?? self::poster_address($cmid, $videourl, 'thumbnail')
            ?? $poster;
    }

    /**
     * Where bunnyposter.php sends a request for an image of an activity's video, or null for the generated image.
     *
     * The access is the course page's poster rule ({@see interactivevideo_require_poster_access()}): whoever is shown the
     * activity's card, and its refusal is core's exception, thrown before the video, the grant or the companion is read.
     * The video is the one in the activity's stored URL, never one the request names; it answers only while the course
     * holds its grant (the fact playback reads) and the companion has the image. Every "no" after the access check
     * (not the library's video, not granted, the companion absent, off or older, Bunny silent) is null. The preview
     * answers only for an activity whose card asks for it ({@see self::animated_poster_wanted()}).
     *
     * @param int $cmid The course module id the request names.
     * @param string $kind The kind the request names, one of {@see self::POSTER_KINDS}.
     * @return array|null url (the companion's per-file signed address) and maxage (seconds a browser may keep the
     *     answer: half the address's life, at most a minute), or null.
     * @throws \invalid_parameter_exception For a kind outside the two.
     * @throws \moodle_exception|\require_login_exception|\required_capability_exception When the caller is not shown the
     *     card, or the course module is not an interactive video.
     */
    public static function poster_target(int $cmid, string $kind): ?array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        if (!in_array($kind, self::POSTER_KINDS, true)) {
            throw new \invalid_parameter_exception('kind');
        }
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'interactivevideo');
        interactivevideo_require_poster_access($course, $cm, \context_module::instance($cm->id));
        if (self::handed_over()) {
            return null;
        }

        $guid = self::own_guid((string) $DB->get_field('interactivevideo', 'videourl', ['id' => $cm->instance], MUST_EXIST));
        if ($guid === null || !self::is_granted($guid, (int) $course->id)) {
            return null;
        }
        if ($kind === 'preview' && !self::animated_poster_wanted((int) $cm->instance)) {
            return null;
        }
        foreach (self::IMAGE_METHODS as $method) {
            if (!method_exists(self::API, $method)) {
                return null;
            }
        }
        try {
            $url = \local_bunnystream\api::get_image_url($guid, $kind);
            $lifetime = (int) \local_bunnystream\api::get_image_lifetime();
        } catch (\moodle_exception $e) {
            return null;
        }
        // Only an absolute http(s) address reaches the Location header; anything else is no image.
        if (!is_string($url) || external_url::clean($url) !== $url) {
            return null;
        }
        return ['url' => $url, 'maxage' => min(self::POSTER_MAXAGE, intdiv(max(0, $lifetime), 2))];
    }

    /**
     * Whether the activity's card asks for the animated preview: the `animatedposter` option on and no custom poster.
     *
     * The same condition {@see interactivevideo_displayinline()} paints the card by, read from the stored row; a value
     * that does not decode to an array, or a missing key, is off.
     *
     * @param int $instanceid The interactivevideo instance id.
     * @return bool
     */
    private static function animated_poster_wanted(int $instanceid): bool {
        global $DB;
        $options = json_decode((string) $DB->get_field('interactivevideo', 'displayoptions', ['id' => $instanceid]), true);
        return is_array($options) && !empty($options['animatedposter']) && empty($options['usecustomposterimage']);
    }

    /**
     * Refuse an author's preview of a video the course neither holds nor may be given by the author.
     *
     * @param string $guid Video guid.
     * @param int $courseid The course.
     * @param int $userid The author.
     * @return void
     * @throws \moodle_exception bunnylibrary_notgranted.
     */
    private static function require_previewable(string $guid, int $courseid, int $userid): void {
        if (!self::is_grantable($guid, $courseid, $userid)) {
            throw new \moodle_exception('bunnylibrary_notgranted', 'mod_interactivevideo');
        }
    }

    /**
     * Why an activity may not store this video, or null when it may.
     *
     * A URL of the site's library is stored when its course may use the video: the course holds the grant, or the user
     * may give it the grant now (a video of the course's collection or of its categories', the companion's visibility
     * rule), or it is the user's own upload in this course whose file has arrived and whose conversion has not failed
     * (attaching it grants the course). The video the activity already stores stays acceptable, granted or not: keeping
     * it gives nothing, since playing it still needs the grant. Any other URL, including one of another Bunny library,
     * is not this rule's.
     *
     * While the administrator leaves Bunny Stream out of the video sources ({@see self::listed_as_source()}), only the
     * video the activity already stores, typed back as its address, is accepted: a guid the panel posted and any other
     * video of the library are refused.
     *
     * @param string|null $posted The guid the panel put in the form, uploaded or picked from the library
     *     ({@see self::posted_upload()}), or null for a URL typed or pasted.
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
        if (self::handed_over()) {
            return null;
        }
        $guid = self::own_guid($videourl);
        if ($posted !== null) {
            if (!self::available()) {
                return 'bunnyupload_unavailable';
            }
            if (!self::listed_as_source()) {
                // The panel is not offered: whatever it posted, even the video the activity holds, is not taken.
                return 'bunnylibrary_sourceoff';
            }
            if ($guid === null || $guid !== strtolower(trim($posted))) {
                return 'bunnyupload_notfound';
            }
            $notallowed = 'bunnylibrary_notgranted';
        } else {
            if ($guid === null) {
                return null;
            }
            $notallowed = 'bunnyupload_notyours';
        }
        if (self::is_kept($guid, $instanceid)) {
            return null;
        }
        if (!self::listed_as_source()) {
            return 'bunnylibrary_sourceoff';
        }
        if (self::is_users_upload_in_course($guid, $courseid, $userid)) {
            return self::upload_refusal($guid, $userid, $notallowed);
        }
        if (self::is_grantable($guid, $courseid, $userid)) {
            return null;
        }
        return $notallowed;
    }

    /**
     * Why the user's own upload may not be stored yet, or null when it may.
     *
     * @param string $guid Video guid.
     * @param int $userid The uploader.
     * @param string $notallowed The refusal when the companion does not answer.
     * @return string|null
     */
    private static function upload_refusal(string $guid, int $userid, string $notallowed): ?string {
        try {
            $status = \local_bunnystream\api::get_upload_status($guid, $userid);
        } catch (\moodle_exception $e) {
            return $notallowed;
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
     * The guid of a video the panel put in the form, uploaded or picked from the library, or null when the form saves
     * something else.
     *
     * It counts only from the upload stage (source "file"): a link typed afterwards replaces it.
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
        if (self::handed_over()) {
            return;
        }
        $data->source = 'url';
        $data->type = 'bunnystream';
        $data->video = 0;
        $data->videourl = self::upload_url($guid);
    }

    /**
     * Refuse storing a video of the library the user may not store, then record that the activity's course uses it,
     * before anything is written.
     *
     * Validation can be skipped by other routes (the course page's drop and CSV, the generator), so add and update ask
     * again. The user's own upload is attached (which grants the course); any other video is granted by the companion,
     * which reads Bunny again and asks its visibility rule. Both run before the activity's row is written, so their
     * refusals leave nothing behind; both are idempotent.
     *
     * @param \stdClass $moduleinstance The data being saved: videourl, course, instance on an update, and bunnyupload
     *     for a video the panel sent.
     * @param int $userid The user saving.
     * @param bool $new Whether the activity is being added: it stores no video yet, whatever instance its data names.
     * @return void
     * @throws \moodle_exception
     */
    public static function require_video_allowed(\stdClass $moduleinstance, int $userid, bool $new = false): void {
        if (self::handed_over()) {
            return;
        }
        $posted = strtolower(trim((string) ($moduleinstance->bunnyupload ?? '')));
        if ($posted !== '') {
            // A panel's video is stored under the address the companion gives, whatever the caller sent.
            $moduleinstance->videourl = self::upload_url($posted);
        }
        $videourl = (string) ($moduleinstance->videourl ?? '');
        $courseid = (int) $moduleinstance->course;
        $instanceid = $new ? 0 : (int) ($moduleinstance->instance ?? 0);
        $refusal = self::video_refusal($posted === '' ? null : $posted, $videourl, $courseid, $userid, $instanceid);
        if ($refusal !== null) {
            throw new \moodle_exception($refusal, 'mod_interactivevideo');
        }
        $guid = self::own_guid($videourl);
        if ($guid === null || self::is_kept($guid, $instanceid)) {
            // Not the library's, or the video the activity already holds: nothing is given.
            return;
        }
        $coursecontext = \context_course::instance($courseid);
        if (self::is_users_upload_in_course($guid, $courseid, $userid)) {
            \local_bunnystream\api::attach_upload($guid, $coursecontext, $userid);
            return;
        }
        \local_bunnystream\api::grant($guid, $coursecontext, $userid, 'picked');
    }

    /**
     * Keep a restored activity's video of the library playable only where the target course may use it.
     *
     * The course already holding the grant (a duplication in the same course, a restore into a course that was given the
     * video) changes nothing. Otherwise the restoring user gives the grant if the companion lets them (how restored);
     * if not, the URL is kept as it was written and the activity shows the video as unavailable: playing needs the
     * grant, and the edit form says why ({@see self::unavailable_notice()}). A URL of another library, or any URL while
     * the companion is absent, is not this rule's: it keeps the public path, which a library with token
     * authentication refuses. Never throws: a refusal here must not abandon the restore.
     *
     * Each attempt reads Bunny afresh, and a backup can name any number of guids: past {@see self::RESTORE_GRANT_ATTEMPTS}
     * attempts in one restore the rest are restored unavailable without asking.
     *
     * @param string $videourl The restored videourl, already cleaned.
     * @param int $courseid The target course.
     * @param int $userid The user restoring.
     * @param string $restoreid The restore, which the attempts are counted for.
     * @return bool Whether the course may play it now (true for anything that is not the library's).
     */
    public static function grant_on_restore(string $videourl, int $courseid, int $userid, string $restoreid = ''): bool {
        $guid = self::own_guid($videourl);
        if ($guid === null) {
            return true;
        }
        if (self::is_granted($guid, $courseid)) {
            return true;
        }
        if (self::handed_over() || !self::library_available()) {
            return false;
        }
        self::$restoreattempts[$restoreid] = (self::$restoreattempts[$restoreid] ?? 0) + 1;
        if (self::$restoreattempts[$restoreid] > self::RESTORE_GRANT_ATTEMPTS) {
            return false;
        }
        try {
            \local_bunnystream\api::grant($guid, \context_course::instance($courseid), $userid, 'restored');
        } catch (\moodle_exception $e) {
            return false;
        }
        return self::is_granted($guid, $courseid);
    }

    /**
     * The companion's captions page of a course, without the video: the form adds `guid` for the link in the field.
     *
     * Null when the companion has no such page or the user may not open it. The page decides again, for the video.
     *
     * @param int $courseid The course.
     * @param int $userid The user.
     * @return string|null
     */
    public static function captions_url(int $courseid, int $userid): ?string {
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$context || self::handed_over() || !self::available() || !method_exists(self::API, 'get_captions_url')) {
            return null;
        }
        $url = \local_bunnystream\api::get_captions_url($context, $userid);
        return $url === null ? null : $url->out(false);
    }

    /**
     * The sentence the edit form shows when the activity's video of the library cannot be played by its course.
     *
     * Two reasons, in this order: the course was not given the video (a restore or a copy brought it), or the
     * course holds the grant and the library no longer has the video. The second is read from the companion's record
     * of a removal it confirmed, never from Bunny, and only after the grant: a course that was not given the video
     * learns nothing of its removal. Only the activity form asks, whose page core opens to the activity's editors.
     *
     * @param string $videourl The stored videourl.
     * @param int $courseid The activity's course.
     * @return string|null Plain text, or null when the video is not the library's, or is played by its course.
     */
    public static function unavailable_notice(string $videourl, int $courseid): ?string {
        $guid = self::own_guid($videourl);
        if ($guid === null || self::handed_over()) {
            return null;
        }
        if (!self::is_granted($guid, $courseid)) {
            return get_string('bunnylibrary_unavailable', 'mod_interactivevideo');
        }
        // An older companion cannot say: the form stays as it was.
        if (!method_exists(self::API, 'video_missing_since')) {
            return null;
        }
        $since = \local_bunnystream\api::video_missing_since($guid);
        if ($since === null) {
            return null;
        }
        return get_string(
            'bunnylibrary_removed',
            'mod_interactivevideo',
            userdate($since, get_string('strftimedatefullshort', 'langconfig'))
        );
    }

    /**
     * One page of the library for the activity form's picker, after the caller's right to author there.
     *
     * The context is the one the form's page posts: the activity's module context when editing, its course context when
     * adding. The companion asks its own capability and visibility rule; this decides who reaches it, as playback does.
     * Nothing is listed while the administrator leaves Bunny Stream out of the video sources.
     *
     * Hidden categories are the companion's to decide per category; this passes the request on and reports what the
     * companion answers, false where an older companion does not say.
     *
     * @param \context $context The context the picker posted.
     * @param string $search Text searched in titles.
     * @param string $collection A collection guid, '' for the default.
     * @param int $page Page, from 1.
     * @param bool $showhidden Whether the picker's "Show hidden categories" switch is on.
     * @return array libraryid, collection, collections (guid and name), canshowhidden (offer the switch), showhidden (as
     *     the companion listed), whole, page, perpage, totalitems and items (guid, title, status, outcome, length,
     *     thumbnail, granted, pickable).
     * @throws \moodle_exception|\require_login_exception|\required_capability_exception When the caller may not.
     */
    public static function library(
        \context $context,
        string $search,
        string $collection,
        int $page,
        bool $showhidden = false
    ): array {
        global $USER;
        if ($context->contextlevel == CONTEXT_MODULE) {
            $cm = get_coursemodule_from_id('interactivevideo', $context->instanceid, 0, false, MUST_EXIST);
            require_login($cm->course, false, $cm);
            coursestaff::require_staff($context, 'mod/interactivevideo:edit');
        } else if ($context->contextlevel == CONTEXT_COURSE) {
            coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');
        } else {
            throw new \moodle_exception('invalidcontext');
        }
        self::require_no_source();
        if (!self::library_available()) {
            throw new \moodle_exception('bunnyupload_unavailable', 'mod_interactivevideo');
        }
        if (!self::listed_as_source()) {
            throw new \moodle_exception('bunnylibrary_sourceoff', 'mod_interactivevideo');
        }
        $answer = \local_bunnystream\api::list_library(
            $context,
            (int) $USER->id,
            ['search' => $search, 'collection' => $collection, 'showhidden' => $showhidden],
            $page
        );
        $collections = [];
        foreach ($answer['collections'] as $one) {
            $collections[] = ['guid' => (string) $one['guid'], 'name' => (string) $one['name']];
        }
        $items = [];
        foreach ($answer['items'] as $video) {
            $items[] = [
                'guid' => (string) $video['guid'],
                'title' => (string) $video['title'],
                'status' => (int) $video['status'],
                'outcome' => (string) $video['outcome'],
                'length' => (int) $video['length'],
                'thumbnail' => (string) $video['thumbnail'],
                'granted' => (bool) $video['granted'],
                'pickable' => (bool) $video['pickable'],
            ];
        }
        return [
            'libraryid' => (string) get_config('local_bunnystream', 'libraryid'),
            'collection' => (string) $answer['collection'],
            'collections' => $collections,
            'canshowhidden' => !empty($answer['canshowhidden']),
            'showhidden' => !empty($answer['showhidden']),
            'whole' => (bool) $answer['whole'],
            'page' => (int) $answer['page'],
            'perpage' => (int) $answer['perpage'],
            'totalitems' => (int) $answer['totalitems'],
            'items' => $items,
        ];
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
