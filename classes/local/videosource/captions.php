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

namespace mod_interactivevideo\local\videosource;

/**
 * The caption tracks of an activity's video, for an editor of the activity: what a transcript imports as its own copy.
 *
 * The one rule of every door that hands a track over ({@see \mod_interactivevideo\external\get_captions}): the activity is
 * entered as its editor ({@see activity::require_edit()}) before anything else is read, the source asked is the one
 * registered for the type the activity stores, a source that does not implement {@see caption_source} has no tracks, a
 * track is read only when the source listed its code in the same request, and what the source hands back is refused
 * unless it is a WebVTT document of bounded size.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class captions {
    /** @var int The most tracks answered for one video; the rest of a longer list is left out. */
    public const MAX_TRACKS = 100;

    /** @var int The largest document handed over, in bytes: what one language of a transcript may hold. */
    public const MAX_BYTES = 2097152;

    /** @var string What a track's code looks like: the characters PARAM_ALPHANUMEXT keeps, bounded. */
    private const CODE = '/^[A-Za-z0-9_-]{1,64}$/D';

    /** @var string A WebVTT document's signature, after an optional byte order mark. */
    private const SIGNATURE = '/^(?:\xEF\xBB\xBF)?WEBVTT(?:[ \t\r\n]|$)/D';

    /**
     * The tracks of an activity's video and, when a code is given, that track as WebVTT.
     *
     * @param int $cmid The course module id of an interactive video.
     * @param string $code A track's code, or '' to list the tracks only.
     * @param callable|null $entered Called with the activity's context once the user entered it as its editor, before the
     *     source is asked anything: a web service's validate_context(), whose refusal then ends the read.
     * @return array With tracks (a list of code and label) and vtt (the document, '' when no code was given).
     * @throws \require_login_exception When there is no such interactive video, or the user may not enter it as staff.
     * @throws \required_capability_exception Without mod/interactivevideo:view or mod/interactivevideo:edit there.
     * @throws \moodle_exception captiontracknotfound for a code the source did not list, captiontrackunreadable for an
     *     answer that is not a WebVTT document of at most MAX_BYTES, or the source's own refusal.
     */
    public static function read(int $cmid, string $code = '', ?callable $entered = null): array {
        global $USER;
        $activity = activity::require_edit($cmid);
        if ($entered !== null) {
            $entered($activity->context);
        }
        $source = self::source($activity);
        $tracks = $source === null ? [] : self::listed($source, $activity, (int) $USER->id);
        if ($code === '') {
            return ['tracks' => $tracks, 'vtt' => ''];
        }
        if (!in_array($code, array_column($tracks, 'code'), true)) {
            throw new \moodle_exception('captiontracknotfound', 'mod_interactivevideo');
        }
        $vtt = $source->caption_vtt($activity, (int) $USER->id, $code);
        if (!self::is_webvtt($vtt)) {
            throw new \moodle_exception('captiontrackunreadable', 'mod_interactivevideo');
        }
        return ['tracks' => $tracks, 'vtt' => $vtt];
    }

    /**
     * The source that answers for the video an activity plays, or null when none does.
     *
     * @param \stdClass $activity What {@see activity::require_edit()} answered.
     * @return caption_source|null
     */
    private static function source(\stdClass $activity): ?caption_source {
        if ($activity->source !== 'url') {
            // An activity that plays a file of its own has no source, whatever its row still holds from an earlier one.
            return null;
        }
        $source = registry::sources()[$activity->type] ?? null;
        if (!$source instanceof caption_source || !registry::claims($source, $activity->videourl)) {
            // A source is asked only about an address it manages, as a viewing session is opened only for one.
            return null;
        }
        return $source;
    }

    /**
     * The source's track list, keeping only entries of the contract's shape, each code once, at most MAX_TRACKS.
     *
     * @param caption_source $source The source.
     * @param \stdClass $activity What {@see activity::require_edit()} answered.
     * @param int $userid The user asking.
     * @return array A list of code and label (plain text, the code when the source gave none).
     */
    private static function listed(caption_source $source, \stdClass $activity, int $userid): array {
        $tracks = [];
        foreach ($source->caption_tracks($activity, $userid) as $track) {
            $code = is_array($track) ? ($track['code'] ?? null) : null;
            if (!is_string($code) || !preg_match(self::CODE, $code) || isset($tracks[$code])) {
                continue;
            }
            $label = is_string($track['label'] ?? null) ? self::plain($track['label']) : '';
            $tracks[$code] = ['code' => $code, 'label' => $label === '' ? $code : $label];
            if (count($tracks) >= self::MAX_TRACKS) {
                break;
            }
        }
        return array_values($tracks);
    }

    /**
     * A label as plain text of at most 255 characters, which the answer's own cleaning leaves as it is.
     *
     * PARAM_TEXT keeps multilang markup, and a pair cut at 255 characters would then change under the answer's
     * cleaning, which refuses the whole answer: every tag goes first, then the text is cut and cleaned.
     *
     * @param string $label The source's label.
     * @return string
     */
    private static function plain(string $label): string {
        $label = trim(strip_tags($label));
        return trim(clean_param(\core_text::substr($label, 0, 255), PARAM_TEXT));
    }

    /**
     * Whether a source's answer is a WebVTT document this plugin hands over.
     *
     * @param mixed $vtt The answer.
     * @return bool
     */
    private static function is_webvtt($vtt): bool {
        return is_string($vtt)
            && strlen($vtt) <= self::MAX_BYTES
            && preg_match(self::SIGNATURE, $vtt) === 1
            && mb_check_encoding($vtt, 'UTF-8');
    }
}
