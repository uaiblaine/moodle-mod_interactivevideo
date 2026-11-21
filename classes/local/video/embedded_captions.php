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

namespace mod_interactivevideo\local\video;

/**
 * The captions embedded in an uploaded video, extracted to WebVTT for the player (docs/video-upload-pipeline.md, 4.12).
 *
 * An MP4 may carry subtitle tracks the browser cannot show from the file itself: a 3GPP timed text track (tx3g, which
 * ffprobe calls mov_text) renders natively in Safari only, and never under the player's own controls. So every subtitle
 * stream whose codec is mov_text or webvtt is read with ffprobe ({@see caption_probe}; the site has no ffmpeg), each
 * packet turned into a cue, and each stream written as one WebVTT file the player adds as a track.
 *
 * Storage is shared and decided from shared state alone: the files are in the file pool, in the system context, under
 * filearea {@see self::FILEAREA}, item 0, path "/<video content hash>/", one "<stream>-<lang>.vtt" per track, beside a
 * manifest ({@see self::MANIFEST}) written last. A manifest present means the extraction finished, on any node; a
 * manifest with no tracks is the marker "probed, none found" (or "could not be read"), so a video without captions is
 * not probed again on every view (an error marker, stamped with its time, stands for a day: the failure may have been
 * transient). The extraction runs under a core lock keyed by the content hash, and checks for the
 * manifest again under it, so two nodes never write the same tracks. The manifest is also kept in a MUC application
 * cache ({@see self::CACHE}), since with tool_objectfs reading it from the pool can mean a request to the bucket.
 *
 * Everything here is derived from the video and is rebuilt from it when deleted: the cleanup ({@see self::cleanup()})
 * removes what no activity video references any more, and the view queues an extraction for a video with no manifest
 * ({@see \mod_interactivevideo\task\extract_captions}). The files hold course content, never a user's data, so the
 * privacy provider has nothing to declare; and backup leaves them out, since the target site derives them again from
 * the video it restores.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class embedded_captions {
    /** @var array The ISO 639-2 codes (both the bibliographic and terminologic forms) ffprobe reports, as ISO 639-1. */
    private const ISO639_2_TO_1 = [
        'eng' => 'en', 'por' => 'pt', 'spa' => 'es', 'fra' => 'fr', 'fre' => 'fr', 'deu' => 'de', 'ger' => 'de',
        'ita' => 'it', 'jpn' => 'ja', 'zho' => 'zh', 'chi' => 'zh', 'rus' => 'ru', 'ara' => 'ar', 'nld' => 'nl',
        'dut' => 'nl', 'kor' => 'ko',
    ];

    /** @var string The file area, in the system context. */
    const FILEAREA = 'embeddedcaptions';

    /** @var string The manifest's file name, beside the tracks. */
    const MANIFEST = 'manifest.json';

    /** @var int The manifest format. */
    const MANIFEST_VERSION = 1;

    /** @var string The manifest of a video whose subtitle streams were read (possibly none). */
    const STATUS_OK = 'ok';

    /** @var string The manifest of a video ffprobe could not read, or whose file could not be fetched; read again after a day. */
    const STATUS_ERROR = 'error';

    /** @var int Seconds an error manifest stands before the video is extracted again: the failure may have been transient. */
    const ERROR_RETRY_AFTER = 86400;

    /** @var array The subtitle codecs, as ffprobe names them, that are turned into WebVTT. */
    const CODECS = ['mov_text', 'webvtt'];

    /** @var int The most tracks kept from one video. */
    const MAX_TRACKS = 16;

    /** @var int The most cues kept from one track. */
    const MAX_CUES = 50000;

    /** @var string The MUC definition holding manifests by content hash. */
    const CACHE = 'embeddedcaptions';

    /** @var string The lock type of the extraction. */
    const LOCK_TYPE = 'mod_interactivevideo_captions';

    /** @var int Seconds to wait for another node's extraction of the same video. */
    const LOCK_TIMEOUT = 10;

    /** @var int How long the cleanup leaves a manifest no activity video references, in seconds. */
    const GRACE = DAYSECS;

    /** @var int Manifests read per cleanup query. */
    const CLEANUP_CHUNK = 500;

    /** @var caption_probe The runner. */
    protected caption_probe $probe;

    /**
     * An extractor that reads with the given runner.
     *
     * @param caption_probe $probe The runner; the tasks pass the one the site configures.
     */
    public function __construct(caption_probe $probe) {
        $this->probe = $probe;
    }

    /**
     * An extractor for the binary the site's pathtoffprobe setting names.
     *
     * @return self
     */
    public static function from_config(): self {
        return new self(caption_probe::from_config());
    }

    /**
     * Whether a string is a content hash as the file pool writes it.
     *
     * @param string $contenthash The value.
     * @return bool
     */
    public static function is_hash(string $contenthash): bool {
        return (bool) preg_match('/^[0-9a-f]{40}$/', $contenthash);
    }

    /**
     * The file path of a video's captions.
     *
     * @param string $contenthash The video's content hash.
     * @return string
     */
    protected static function filepath(string $contenthash): string {
        return '/' . $contenthash . '/';
    }

    /**
     * The video an activity plays: the largest file of its video area, as view.php chooses it.
     *
     * @param \context_module $context The activity's context.
     * @return \stored_file|null None for an activity without an uploaded video.
     */
    public static function activity_video(\context_module $context): ?\stored_file {
        $files = get_file_storage()->get_area_files($context->id, 'mod_interactivevideo', 'video', 0, 'filesize DESC', false);
        $file = reset($files);
        return $file ?: null;
    }

    /**
     * The manifest of a video, when its captions have been extracted.
     *
     * @param string $contenthash The video's content hash.
     * @return array|null The manifest: version, status, time and tracks (stream, codec, lang, filename, cues); null when the
     *     video was never extracted, or only failed more than {@see self::ERROR_RETRY_AFTER} seconds ago.
     */
    public static function manifest(string $contenthash): ?array {
        if (!self::is_hash($contenthash)) {
            return null;
        }
        $cache = \cache::make('mod_interactivevideo', self::CACHE);
        $json = $cache->get($contenthash);
        if ($json === false) {
            $file = get_file_storage()->get_file(
                \context_system::instance()->id,
                'mod_interactivevideo',
                self::FILEAREA,
                0,
                self::filepath($contenthash),
                self::MANIFEST
            );
            if (!$file) {
                return null;
            }
            $json = $file->get_content();
            $cache->set($contenthash, $json);
        }
        $manifest = json_decode((string) $json, true);
        if (!is_array($manifest) || !isset($manifest['tracks']) || !is_array($manifest['tracks'])) {
            return null;
        }
        // An error manifest carries its time and stands for a day; one with no time (an older write) stands for none.
        if (
            ($manifest['status'] ?? '') === self::STATUS_ERROR
            && (int) ($manifest['time'] ?? 0) <= self::now() - self::ERROR_RETRY_AFTER
        ) {
            return null;
        }
        return $manifest;
    }

    /**
     * The WebVTT file of one stream of a video, as the manifest names it.
     *
     * @param string $contenthash The video's content hash.
     * @param int $stream The stream index.
     * @return \stored_file|null
     */
    public static function track_file(string $contenthash, int $stream): ?\stored_file {
        $manifest = self::manifest($contenthash);
        foreach ($manifest['tracks'] ?? [] as $track) {
            if ((int) ($track['stream'] ?? -1) === $stream) {
                $file = get_file_storage()->get_file(
                    \context_system::instance()->id,
                    'mod_interactivevideo',
                    self::FILEAREA,
                    0,
                    self::filepath($contenthash),
                    (string) $track['filename']
                );
                return $file ?: null;
            }
        }
        return null;
    }

    /**
     * Extract the captions of a stored video, reading it where the file system keeps it (with tool_objectfs, fetched
     * back from the bucket into the local pool first, as the measuring of videos does).
     *
     * @param \stored_file $video The video.
     * @return array|null The manifest, or null when nothing was recorded.
     * @throws \moodle_exception ffprobemissing or ffprobetimeout: nothing was recorded, the task is retried.
     */
    public function extract_stored_file(\stored_file $video): ?array {
        $contenthash = $video->get_contenthash();
        if (self::manifest($contenthash) !== null) {
            return self::manifest($contenthash);
        }
        try {
            $path = get_file_storage()->get_file_system()->get_local_path_from_storedfile($video, true);
        } catch (\Throwable $e) {
            $path = '';
        }
        if (!is_string($path) || $path === '' || !is_readable($path)) {
            // Recorded as an error for a day, so a view does not queue the task again on every page.
            return $this->extract($contenthash, '', true, true);
        }
        return $this->extract($contenthash, $path);
    }

    /**
     * Extract the captions of a video file into the pool, once per content hash.
     *
     * Under the content hash's lock the manifest is looked for again, so a second node waiting for the first finds its
     * work done. A file ffprobe cannot read gets a manifest with status error and no tracks when $recordfailure is set,
     * so it is not read again on every view; a missing binary or a timeout records nothing and is thrown, since either may
     * pass.
     *
     * @param string $contenthash The video's content hash, as the pool names it.
     * @param string $path A readable local path of the video.
     * @param bool $recordfailure Whether a file ffprobe cannot read gets an error manifest.
     * @param bool $unreadable Whether the file is known to be unreadable: an error manifest is stored without running ffprobe.
     * @return array|null The manifest, or null when nothing was recorded.
     * @throws \moodle_exception ffprobemissing, ffprobetimeout; captionsbusy when another node holds the lock too long.
     */
    public function extract(string $contenthash, string $path, bool $recordfailure = true, bool $unreadable = false): ?array {
        if (!self::is_hash($contenthash)) {
            return null;
        }
        $lock = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)->get_lock($contenthash, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('captionsbusy', 'mod_interactivevideo');
        }
        try {
            $existing = self::manifest($contenthash);
            if ($existing !== null) {
                return $existing;
            }
            if ($unreadable) {
                return $this->store($contenthash, self::STATUS_ERROR, []);
            }
            try {
                $data = $this->probe->run($path);
            } catch (\moodle_exception $e) {
                if (in_array($e->errorcode, ['ffprobemissing', 'ffprobetimeout'], true) || !$recordfailure) {
                    throw $e;
                }
                return $this->store($contenthash, self::STATUS_ERROR, []);
            }
            return $this->store($contenthash, self::STATUS_OK, self::tracks_from_probe($data));
        } finally {
            $lock->release();
        }
    }

    /**
     * Write the tracks, then the manifest, replacing whatever the path held.
     *
     * @param string $contenthash The video's content hash.
     * @param string $status STATUS_OK or STATUS_ERROR.
     * @param array $tracks From {@see self::tracks_from_probe()}.
     * @return array The manifest.
     */
    protected function store(string $contenthash, string $status, array $tracks): array {
        self::delete_files($contenthash);
        $fs = get_file_storage();
        $record = [
            'contextid' => \context_system::instance()->id,
            'component' => 'mod_interactivevideo',
            'filearea' => self::FILEAREA,
            'itemid' => 0,
            'filepath' => self::filepath($contenthash),
        ];
        $listed = [];
        foreach ($tracks as $track) {
            $filename = $track['stream'] . '-' . ($track['lang'] !== '' ? $track['lang'] : 'und') . '.vtt';
            $fs->create_file_from_string(
                $record + ['filename' => $filename, 'mimetype' => 'text/vtt'],
                self::webvtt($track['cues'])
            );
            $listed[] = [
                'stream' => $track['stream'],
                'codec' => $track['codec'],
                'lang' => $track['lang'],
                'filename' => $filename,
                'cues' => count($track['cues']),
            ];
        }
        $manifest = ['version' => self::MANIFEST_VERSION, 'status' => $status, 'time' => self::now(), 'tracks' => $listed];
        $json = json_encode($manifest);
        $fs->create_file_from_string($record + ['filename' => self::MANIFEST, 'mimetype' => 'application/json'], $json);
        \cache::make('mod_interactivevideo', self::CACHE)->set($contenthash, $json);
        return $manifest;
    }

    /**
     * The time, from core's clock so a test can set it.
     *
     * @return int
     */
    protected static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }

    /**
     * Delete every file of a video's captions, and its cached manifest.
     *
     * @param string $contenthash The video's content hash.
     * @return void
     */
    protected static function delete_files(string $contenthash): void {
        $fs = get_file_storage();
        $files = $fs->get_directory_files(
            \context_system::instance()->id,
            'mod_interactivevideo',
            self::FILEAREA,
            0,
            self::filepath($contenthash),
            true,
            true
        );
        foreach ($files as $file) {
            $file->delete();
        }
        $directory = $fs->get_file(
            \context_system::instance()->id,
            'mod_interactivevideo',
            self::FILEAREA,
            0,
            self::filepath($contenthash),
            '.'
        );
        if ($directory) {
            $directory->delete();
        }
        \cache::make('mod_interactivevideo', self::CACHE)->delete($contenthash);
    }

    /**
     * The tracks the player is given for an activity's video, or none; queues the extraction of a video never extracted.
     *
     * Nothing is probed here, in the page request: a video without a manifest gets an ad hoc task
     * ({@see \mod_interactivevideo\task\extract_captions}, deduplicated per content hash) and plays without captions
     * until it has run; on a site where no node has ffprobe ({@see ffprobe_status::site_has_ffprobe()}) nothing is queued
     * and it plays without.
     *
     * @param \stored_file $video The activity's video.
     * @param \context_module $context The activity's context, whose URLs serve the tracks.
     * @return array One entry per track: src (the pluginfile URL), srclang (empty when the file names no language)
     *     and label (empty when the language names it, else "Captions N").
     */
    public static function player_tracks(\stored_file $video, \context_module $context): array {
        $contenthash = $video->get_contenthash();
        $manifest = self::manifest($contenthash);
        if ($manifest === null) {
            if (ffprobe_status::site_has_ffprobe()) {
                \mod_interactivevideo\task\extract_captions::queue($contenthash);
            }
            return [];
        }
        $tracks = [];
        foreach (array_values($manifest['tracks']) as $i => $track) {
            $lang = self::language((string) ($track['lang'] ?? ''));
            $tracks[] = [
                'src' => \moodle_url::make_pluginfile_url(
                    $context->id,
                    'mod_interactivevideo',
                    self::FILEAREA,
                    null,
                    '/',
                    ((int) $track['stream']) . '.vtt'
                )->out(false),
                'srclang' => $lang,
                'label' => $lang === '' ? get_string('embeddedcaptions_label', 'mod_interactivevideo', $i + 1) : '',
            ];
        }
        return $tracks;
    }

    /**
     * Delete the captions of videos no activity plays any more, a day after they were written at the earliest.
     *
     * A video registered by an upload waits in a draft area until the form is saved, so a manifest is kept a day
     * ({@see self::GRACE}) whatever references it; after that it goes when no file of the activity video area has its
     * content hash. Each video is deleted under its lock, and skipped while another node extracts it.
     *
     * @return int How many videos' captions were deleted.
     */
    public static function cleanup(): int {
        global $DB;
        $deleted = 0;
        $lastid = 0;
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        do {
            $manifests = $DB->get_records_select(
                'files',
                'contextid = :contextid AND component = :component AND filearea = :filearea AND filename = :filename
                 AND timecreated < :before AND id > :lastid',
                [
                    'contextid' => \context_system::instance()->id,
                    'component' => 'mod_interactivevideo',
                    'filearea' => self::FILEAREA,
                    'filename' => self::MANIFEST,
                    'before' => time() - self::GRACE,
                    'lastid' => $lastid,
                ],
                'id',
                'id, filepath',
                0,
                self::CLEANUP_CHUNK
            );
            $hashes = [];
            foreach ($manifests as $manifest) {
                $lastid = (int) $manifest->id;
                $hash = trim((string) $manifest->filepath, '/');
                if (self::is_hash($hash)) {
                    $hashes[] = $hash;
                }
            }
            if (!$hashes) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal($hashes, SQL_PARAMS_NAMED, 'hash');
            $used = $DB->get_fieldset_sql(
                "SELECT DISTINCT contenthash FROM {files}
                  WHERE component = :component AND filearea = :filearea AND contenthash $insql",
                $params + ['component' => 'mod_interactivevideo', 'filearea' => 'video']
            );
            foreach (array_diff($hashes, $used) as $hash) {
                $lock = $factory->get_lock($hash, 0);
                if (!$lock) {
                    continue;
                }
                try {
                    self::delete_files($hash);
                    $deleted++;
                } finally {
                    $lock->release();
                }
            }
        } while (count($manifests) >= self::CLEANUP_CHUNK);
        return $deleted;
    }

    /**
     * The tracks of ffprobe's output: every subtitle stream of a readable codec, with its cues.
     *
     * Packets are grouped by stream; each cue starts at its packet's time and lasts its duration, or until the next
     * packet of the stream when the duration is missing. Empty cues (tx3g's gaps, wvtt's vtte) are dropped.
     *
     * @param array $data The decoded JSON of {@see caption_probe}.
     * @return array One entry per track: stream (index), codec, lang (normalised, empty when unknown) and cues (start,
     *     end in seconds, text already escaped for WebVTT).
     */
    public static function tracks_from_probe(array $data): array {
        $streams = [];
        foreach ((array) ($data['streams'] ?? []) as $stream) {
            if (!is_array($stream) || !isset($stream['index'])) {
                continue;
            }
            $codec = self::codec($stream);
            if ($codec === '' || count($streams) >= self::MAX_TRACKS) {
                continue;
            }
            $streams[(int) $stream['index']] = [
                'stream' => (int) $stream['index'],
                'codec' => $codec,
                'lang' => self::language((string) ($stream['tags']['language'] ?? '')),
                'packets' => [],
            ];
        }
        foreach ((array) ($data['packets'] ?? []) as $packet) {
            $index = is_array($packet) ? (int) ($packet['stream_index'] ?? -1) : -1;
            if (!isset($streams[$index]) || !is_numeric($packet['pts_time'] ?? null)) {
                continue;
            }
            $streams[$index]['packets'][] = [
                'start' => (float) $packet['pts_time'],
                'duration' => is_numeric($packet['duration_time'] ?? null) ? (float) $packet['duration_time'] : null,
                'data' => self::hex_data((string) ($packet['data'] ?? '')),
            ];
        }

        $tracks = [];
        foreach ($streams as $stream) {
            $packets = $stream['packets'];
            usort($packets, fn(array $a, array $b): int => $a['start'] <=> $b['start']);
            $cues = [];
            foreach ($packets as $i => $packet) {
                $end = $packet['duration'] !== null && $packet['duration'] > 0
                    ? $packet['start'] + $packet['duration']
                    : ($packets[$i + 1]['start'] ?? $packet['start']);
                if ($end <= $packet['start'] || $packet['start'] < 0) {
                    continue;
                }
                $texts = $stream['codec'] === 'mov_text'
                    ? [self::escape(self::tx3g_text($packet['data']))]
                    : array_map([self::class, 'clean_payload'], self::wvtt_texts($packet['data']));
                foreach ($texts as $text) {
                    if ($text !== '' && count($cues) < self::MAX_CUES) {
                        $cues[] = ['start' => $packet['start'], 'end' => $end, 'text' => $text];
                    }
                }
            }
            if ($cues) {
                $tracks[] = [
                    'stream' => $stream['stream'],
                    'codec' => $stream['codec'],
                    'lang' => $stream['lang'],
                    'cues' => $cues,
                ];
            }
        }
        return $tracks;
    }

    /**
     * The codec of a stream, when it is one read here: mov_text or webvtt by ffprobe's codec name, or a data stream whose
     * codec tag is wvtt or tx3g, which is how FFmpeg's MP4 demuxer lists a WebVTT track ({@see caption_probe}).
     *
     * @param array $stream ffprobe's stream.
     * @return string mov_text, webvtt, or empty for anything else.
     */
    protected static function codec(array $stream): string {
        $codec = strtolower((string) ($stream['codec_name'] ?? ''));
        if (in_array($codec, self::CODECS, true)) {
            return $codec;
        }
        if (($stream['codec_type'] ?? '') !== 'data') {
            return '';
        }
        return match (strtolower((string) ($stream['codec_tag_string'] ?? ''))) {
            'wvtt' => 'webvtt',
            'tx3g' => 'mov_text',
            default => '',
        };
    }

    /**
     * The bytes of ffprobe's -show_data hex dump.
     *
     * Each line is an 8-digit offset, a colon and a space, then up to 16 bytes as hex in pairs of bytes padded to 41
     * columns, then the printable characters; only the hex columns are read, so the text column can never be taken for
     * bytes.
     *
     * @param string $dump The packet's data field.
     * @return string The bytes; empty for a malformed dump.
     */
    public static function hex_data(string $dump): string {
        $bytes = '';
        foreach (preg_split('/\R/', $dump) as $line) {
            if (!preg_match('/^[0-9a-f]{8}: /i', $line)) {
                continue;
            }
            $hex = preg_replace('/\s+/', '', substr($line, 10, 41));
            if ($hex === '' || strlen($hex) % 2 !== 0 || !ctype_xdigit($hex)) {
                return '';
            }
            $bytes .= hex2bin($hex);
        }
        return $bytes;
    }

    /**
     * The text of a tx3g sample: a 16-bit big-endian length, then that many bytes of UTF-8 (or UTF-16 after its byte
     * order mark), then style boxes, which are not read. Line breaks are kept; a length of 0 is an empty gap.
     *
     * @param string $bytes The sample.
     * @return string The text, valid UTF-8, without blank lines; empty for a gap or a malformed sample.
     */
    public static function tx3g_text(string $bytes): string {
        if (strlen($bytes) < 2) {
            return '';
        }
        $length = unpack('n', $bytes)[1];
        $text = substr($bytes, 2, $length);
        if (strlen($text) !== $length) {
            return '';
        }
        if (str_starts_with($text, "\xFE\xFF")) {
            $text = (string) \core_text::convert(substr($text, 2), 'UTF-16BE', 'UTF-8');
        }
        return self::lines(fix_utf8($text));
    }

    /**
     * The cue payloads of a wvtt sample: each vttc box's payl box, nothing for a vtte box (an empty cue).
     *
     * @param string $bytes The sample, a sequence of ISO BMFF boxes (ISO/IEC 14496-30).
     * @return array The payloads, raw WebVTT cue text.
     */
    public static function wvtt_texts(string $bytes): array {
        $texts = [];
        foreach (self::boxes($bytes) as [$type, $body]) {
            if ($type !== 'vttc') {
                continue;
            }
            foreach (self::boxes($body) as [$innertype, $innerbody]) {
                if ($innertype === 'payl') {
                    $texts[] = $innerbody;
                }
            }
        }
        return $texts;
    }

    /**
     * The boxes of a byte string: type and body, in order; reading stops at the first malformed header.
     *
     * @param string $bytes The bytes.
     * @return array Pairs of type and body.
     */
    protected static function boxes(string $bytes): array {
        $boxes = [];
        $offset = 0;
        $total = strlen($bytes);
        while ($offset + 8 <= $total) {
            $size = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            if ($size < 8 || $offset + $size > $total || !preg_match('/^[\x20-\x7e]{4}$/', $type)) {
                break;
            }
            $boxes[] = [$type, substr($bytes, $offset + 8, $size - 8)];
            $offset += $size;
        }
        return $boxes;
    }

    /**
     * Plain text made safe as WebVTT cue text: tx3g is plain text, and WebVTT reads "<" as a tag and "&" as an entity.
     *
     * @param string $text The text.
     * @return string
     */
    public static function escape(string $text): string {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * A wvtt payload, already WebVTT cue text, made safe to write into a file: valid UTF-8, no blank line (which ends a
     * cue) and no "-->" (which starts one). Its markup (<i>, <v Speaker>) is kept; a browser renders cue markup as a
     * fixed set of inline styles, never as HTML.
     *
     * @param string $payload The payload.
     * @return string
     */
    public static function clean_payload(string $payload): string {
        return str_replace('-->', '--&gt;', self::lines(fix_utf8($payload)));
    }

    /**
     * Text with its line breaks normalised and its blank lines dropped, trimmed.
     *
     * @param string $text The text.
     * @return string
     */
    protected static function lines(string $text): string {
        $lines = preg_split('/\r\n|\r|\n|\x{2028}/u', $text) ?: [];
        $lines = array_filter(array_map('trim', $lines), fn(string $line): bool => $line !== '');
        return implode("\n", $lines);
    }

    /**
     * A WebVTT document of cues.
     *
     * @param array $cues Cues: start, end (seconds) and text (WebVTT cue text).
     * @return string
     */
    public static function webvtt(array $cues): string {
        $out = "WEBVTT\n";
        foreach ($cues as $cue) {
            $out .= "\n" . self::timestamp($cue['start']) . ' --> ' . self::timestamp($cue['end']) . "\n" . $cue['text'] . "\n";
        }
        return $out;
    }

    /**
     * A WebVTT timestamp, hh:mm:ss.ttt.
     *
     * @param float $seconds The time.
     * @return string
     */
    public static function timestamp(float $seconds): string {
        $ms = (int) round(max(0, $seconds) * 1000);
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }

    /**
     * A language tag as a file names it, kept only when it is a language: two or three letters, optionally a region,
     * lower case; "und" and the other codes that name no language are unknown. The common ISO 639-2 codes become their
     * ISO 639-1 form, which the player's Intl.DisplayNames can name; other codes stay as they are.
     *
     * @param string $tag The tag.
     * @return string The tag, or empty when unknown.
     */
    public static function language(string $tag): string {
        $tag = strtolower(trim($tag));
        if (!preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $tag) || in_array($tag, ['und', 'mul', 'zxx', 'mis'], true)) {
            return '';
        }
        [$primary, $region] = array_pad(explode('-', $tag, 2), 2, '');
        if (isset(self::ISO639_2_TO_1[$primary])) {
            $tag = self::ISO639_2_TO_1[$primary] . ($region !== '' ? '-' . $region : '');
        }
        return $tag;
    }
}
