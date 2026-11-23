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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/fake_caption_probe.php');
require_once(__DIR__ . '/../../fixtures/fake_ffprobe.php');
require_once(__DIR__ . '/../../fixtures/recording_lock_factory.php');
require_once(__DIR__ . '/../../fixtures/unavailable_lock_factory.php');

use mod_interactivevideo\tests\fixtures\fake_caption_probe;
use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\recording_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The captions embedded in an uploaded video: the streams listed then read one at a time and the bounds on each,
 * parsing ffprobe's packets, the WebVTT written, the manifest, its "none found" and error markers, the lock, the
 * cleanup and the real binary.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(embedded_captions::class)]
#[CoversClass(caption_probe::class)]
final class embedded_captions_test extends \advanced_testcase {
    /** @var string A content hash. */
    const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /**
     * A tx3g sample: the 16-bit length, the text and a style box after it.
     *
     * @param string $text The text.
     * @return string
     */
    private static function tx3g(string $text): string {
        return pack('n', strlen($text)) . $text . pack('N', 10) . 'styl' . "\x00\x00";
    }

    /**
     * An ISO BMFF box.
     *
     * @param string $type The four characters.
     * @param string $body Its body.
     * @return string
     */
    private static function box(string $type, string $body = ''): string {
        return pack('N', 8 + strlen($body)) . $type . $body;
    }

    /**
     * ffprobe's -show_data hex dump of bytes: 16 a line, hex in pairs padded to 41 columns, then the printable text.
     *
     * @param string $bytes The bytes.
     * @return string
     */
    private static function dump(string $bytes): string {
        $out = "\n";
        foreach (str_split($bytes, 16) as $i => $line) {
            $hex = implode(' ', str_split(bin2hex($line), 4));
            $text = preg_replace('/[^\x20-\x7e]/', '.', $line);
            $out .= sprintf('%08x: ', $i * 16) . str_pad($hex . ' ', 41) . $text . "\n";
        }
        return $out;
    }

    /**
     * The hex dump is read from its hex columns only, across lines, with a partial last line; a malformed one gives nothing.
     *
     * @return void
     */
    public function test_the_hex_dump(): void {
        $bytes = "\x00\x31Boas-vindas ao treinamento do Programa Olho Vivo.";
        $this->assertSame($bytes, embedded_captions::hex_data(self::dump($bytes)));
        // The text column holds hex-looking characters that must not be taken for bytes.
        $this->assertSame("\x00\x04beef", embedded_captions::hex_data(self::dump("\x00\x04beef")));
        $this->assertSame('', embedded_captions::hex_data("\n00000000: 0g0f  ..\n"));
    }

    /**
     * A tx3g sample's text: UTF-8 accents and line breaks kept, the style box after it not read, a zero length an empty gap.
     *
     * @return void
     */
    public function test_tx3g_text(): void {
        $this->assertSame("Olá, câmera\nação", embedded_captions::tx3g_text(self::tx3g("Olá, câmera\nação")));
        $this->assertSame('', embedded_captions::tx3g_text("\x00\x00"));
        $this->assertSame('', embedded_captions::tx3g_text(pack('n', 50) . 'short'));
        $this->assertSame("one\ntwo", embedded_captions::tx3g_text(self::tx3g("one\n\n\r\ntwo")));
        $this->assertSame('Oá', embedded_captions::tx3g_text(pack('n', 6) . "\xFE\xFF\x00\x4F\x00\xE1"));
    }

    /**
     * A wvtt sample: each vttc's payl, a settings box beside it ignored, a vtte (an empty cue) giving nothing.
     *
     * @return void
     */
    public function test_wvtt_texts(): void {
        $cue = self::box('vttc', self::box('sttg') . self::box('payl', 'Olá <i>x</i>'));
        $this->assertSame(['Olá <i>x</i>'], embedded_captions::wvtt_texts($cue . self::box('vtte')));
        $this->assertSame([], embedded_captions::wvtt_texts(self::box('vtte')));
        $this->assertSame('a --&gt; b' . "\n" . 'c', embedded_captions::clean_payload("a --> b\n\nc"));
    }

    /**
     * Plain text is escaped for WebVTT: the three characters it reads as markup.
     *
     * @return void
     */
    public function test_escaping(): void {
        $this->assertSame('a &lt;b&gt; &amp; c', embedded_captions::escape('a <b> & c'));
    }

    /**
     * The recorded tx3g output: two tracks, the gaps left out, the accents kept, the ampersand escaped, und unknown.
     *
     * @return void
     */
    public function test_the_tx3g_fixture(): void {
        $tracks = embedded_captions::tracks_from_probe(fake_caption_probe::fixture('captions_tx3g'));

        $this->assertCount(2, $tracks);
        [$first, $second] = $tracks;
        $this->assertSame([1, 'mov_text', 'pt'], [$first['stream'], $first['codec'], $first['lang']]);
        $this->assertSame([
            ['start' => 0.5, 'end' => 1.5, 'text' => 'Olá, ação &amp; reação'],
            ['start' => 2.0, 'end' => 3.0, 'text' => "Linha um\nLinha dois"],
        ], $first['cues']);
        $this->assertSame([2, ''], [$second['stream'], $second['lang']]);
        $this->assertSame(
            "WEBVTT\n\n00:00:00.500 --> 00:00:01.500\nOlá, ação &amp; reação\n\n"
                . "00:00:02.000 --> 00:00:03.000\nLinha um\nLinha dois\n",
            embedded_captions::webvtt($first['cues'])
        );
    }

    /**
     * The recorded output of a copy converted in the browser: ffprobe lists its WebVTT tracks as data streams tagged wvtt,
     * whose payloads are cue text already, kept as they are.
     *
     * @return void
     */
    public function test_the_wvtt_fixture(): void {
        $data = fake_caption_probe::fixture('captions_wvtt');
        $tracks = embedded_captions::tracks_from_probe($data);

        $this->assertSame([1, 'webvtt', 'pt'], [$tracks[0]['stream'], $tracks[0]['codec'], $tracks[0]['lang']]);
        $this->assertSame('Olá, ação &amp; reação', $tracks[0]['cues'][0]['text']);

        // The control: a data stream with another tag (a timecode track) is no caption track.
        foreach ($data['streams'] as $i => $stream) {
            $data['streams'][$i]['codec_tag_string'] = 'tmcd';
        }
        $this->assertSame([], embedded_captions::tracks_from_probe($data));
    }

    /**
     * Language tags: kept when they name a language, empty for und, nonsense or markup.
     *
     * @return void
     */
    public function test_language(): void {
        $this->assertSame('en', embedded_captions::language('ENG'));
        $this->assertSame('en-us', embedded_captions::language('eng-US'));
        $this->assertSame('zh', embedded_captions::language('chi'));
        $this->assertSame('nl', embedded_captions::language('dut'));
        $this->assertSame('ja', embedded_captions::language('jpn'));
        $this->assertSame('cat', embedded_captions::language('cat'), 'an unmapped three-letter code stays');
        $this->assertSame('en', embedded_captions::language('en'));
        $this->assertSame('pt-br', embedded_captions::language('pt-BR'));
        $this->assertSame('', embedded_captions::language('und'));
        $this->assertSame('', embedded_captions::language('"><script>'));
    }

    /**
     * An extraction writes one WebVTT file per track and the manifest, under the content hash; a second one reads nothing.
     *
     * @return void
     */
    public function test_an_extraction_is_stored_once(): void {
        $this->resetAfterTest();
        $probe = new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'));
        $extractor = new embedded_captions($probe);

        $manifest = $extractor->extract(self::HASH, '/the/part/file');

        $this->assertSame(embedded_captions::STATUS_OK, $manifest['status']);
        $this->assertSame(['1-pt.vtt', '2-und.vtt'], array_column($manifest['tracks'], 'filename'));
        $file = embedded_captions::track_file(self::HASH, 1);
        $this->assertSame('text/vtt', $file->get_mimetype());
        $this->assertStringContainsString('Olá, ação &amp; reação', $file->get_content());
        $this->assertSame('/' . self::HASH . '/', $file->get_filepath());
        $this->assertSame(\context_system::instance()->id, (int) $file->get_contextid());

        $this->assertSame($manifest, $extractor->extract(self::HASH, '/the/part/file'));
        $this->assertSame(['/the/part/file'], $probe->paths, 'the manifest stops a second read');
        $this->assertNull(embedded_captions::track_file(self::HASH, 9));
    }

    /**
     * A video without captions gets the "none found" marker, so the next view does not have it read again.
     *
     * @return void
     */
    public function test_none_found_is_recorded(): void {
        $this->resetAfterTest();
        $probe = new fake_caption_probe(['streams' => [], 'packets' => []]);

        $manifest = (new embedded_captions($probe))->extract(self::HASH, '/file');

        $this->assertEqualsWithDelta(time(), $manifest['time'], 5);
        $this->assertSame(
            ['version' => 1, 'status' => embedded_captions::STATUS_OK, 'tracks' => []],
            array_diff_key($manifest, ['time' => 0])
        );
        $this->assertSame($manifest, embedded_captions::manifest(self::HASH));
        // From the pool, not only the cache another node would not share.
        \cache::make('mod_interactivevideo', embedded_captions::CACHE)->purge();
        $this->assertSame($manifest, embedded_captions::manifest(self::HASH));
    }

    /**
     * A file ffprobe cannot read: an error marker when asked to record it, nothing otherwise; a missing binary records
     * nothing and is thrown, so the task is retried.
     *
     * @return void
     */
    public function test_failures(): void {
        $this->resetAfterTest();
        $unreadable = new embedded_captions(new fake_caption_probe(null, 'ffprobefailed'));
        try {
            $unreadable->extract(self::HASH, '/file', false);
            $this->fail('an unreadable file was let through silently');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobefailed', $e->errorcode);
        }
        $this->assertNull(embedded_captions::manifest(self::HASH));

        $this->assertSame(embedded_captions::STATUS_ERROR, $unreadable->extract(self::HASH, '/file')['status']);
        $this->assertSame(embedded_captions::STATUS_ERROR, embedded_captions::manifest(self::HASH)['status']);

        $other = sha1('other');
        try {
            (new embedded_captions(new fake_caption_probe(null, 'ffprobemissing')))->extract($other, '/file');
            $this->fail('a missing binary was recorded as an unreadable file');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $this->assertNull(embedded_captions::manifest($other));
    }

    /**
     * An error manifest stands for a day, stamped with its time, and the video is extracted again after: the failure may
     * have been transient.
     *
     * @return void
     */
    public function test_an_error_manifest_is_retried_after_a_day(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        $failprobe = new fake_caption_probe(null, 'ffprobefailed');
        $failing = new embedded_captions($failprobe);
        $this->assertSame(embedded_captions::STATUS_ERROR, $failing->extract(self::HASH, '/file')['status']);

        $clock->bump(embedded_captions::ERROR_RETRY_AFTER - 1);
        $this->assertSame(embedded_captions::STATUS_ERROR, embedded_captions::manifest(self::HASH)['status'], 'stands');
        $this->assertSame(['/file'], $failprobe->paths, 'read once so far');

        $clock->bump(1);
        $this->assertNull(embedded_captions::manifest(self::HASH), 'a day on, the video is due again');
        $reader = new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'));
        $this->assertSame(embedded_captions::STATUS_OK, (new embedded_captions($reader))->extract(self::HASH, '/file')['status']);
        $this->assertSame(embedded_captions::STATUS_OK, embedded_captions::manifest(self::HASH)['status']);
        $this->assertSame(['/file'], $reader->paths);

        // The control: a good manifest never expires.
        $clock->bump(10 * embedded_captions::ERROR_RETRY_AFTER);
        $this->assertNotNull(embedded_captions::manifest(self::HASH));
    }

    /**
     * A file that cannot be read from the pool gets an error manifest too, without running ffprobe, so a view does not queue
     * the extraction again on every page.
     *
     * @return void
     */
    public function test_an_unreadable_file_is_a_negative_cache(): void {
        $this->resetAfterTest();
        fake_ffprobe::detected();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = \context_module::instance((int) $page->cmid);
        $video = get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_interactivevideo', 'filearea' => 'video',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'gone.mp4',
        ], 'bytes that vanish');
        unlink(get_file_storage()->get_file_system()->get_local_path_from_storedfile($video));
        $reader = new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'));

        $manifest = (new embedded_captions($reader))->extract_stored_file($video);

        $this->assertSame(embedded_captions::STATUS_ERROR, $manifest['status']);
        $this->assertSame([], $reader->paths, 'ffprobe was not run');
        $this->assertSame([], embedded_captions::player_tracks($video, $context));
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(\mod_interactivevideo\task\extract_captions::class));
    }

    /**
     * The extraction runs under the content hash's lock, and reads nothing while another node holds it.
     *
     * @return void
     */
    public function test_the_lock(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\\mod_interactivevideo\\tests\\fixtures\\recording_lock_factory';
        recording_lock_factory::reset();
        (new embedded_captions(new fake_caption_probe(['streams' => [], 'packets' => []])))->extract(self::HASH, '/file');
        $this->assertNotEmpty(recording_lock_factory::timeouts_for(self::HASH), 'locked on the content hash');

        $CFG->lock_factory = '\\mod_interactivevideo\\tests\\fixtures\\unavailable_lock_factory';
        $probe = new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'));
        try {
            (new embedded_captions($probe))->extract(sha1('busy'), '/file');
            $this->fail('the extraction ran without the lock');
        } catch (\moodle_exception $e) {
            $this->assertSame('captionsbusy', $e->errorcode);
        }
        $this->assertSame([], $probe->paths);
    }

    /**
     * The player's tracks: a known language passes as srclang with no label, an unknown one gets "Captions N"; a video
     * with no manifest queues its extraction while ffprobe is usable, and nothing when it is not.
     *
     * @return void
     */
    public function test_player_tracks(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = \context_module::instance((int) $page->cmid);
        $video = get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_interactivevideo', 'filearea' => 'video',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'lesson.mp4',
        ], 'lesson bytes');

        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        ffprobe_status::purge();
        $this->assertSame([], embedded_captions::player_tracks($video, $context));
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(\mod_interactivevideo\task\extract_captions::class));

        fake_ffprobe::detected();
        $this->assertSame([], embedded_captions::player_tracks($video, $context));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(\mod_interactivevideo\task\extract_captions::class));

        (new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'))))
            ->extract($video->get_contenthash(), '/file');
        $tracks = embedded_captions::player_tracks($video, $context);
        $this->assertSame(['pt', ''], array_column($tracks, 'srclang'));
        $this->assertSame(['', get_string('embeddedcaptions_label', 'mod_interactivevideo', 2)], array_column($tracks, 'label'));
        $this->assertStringEndsWith("/{$context->id}/mod_interactivevideo/embeddedcaptions/1.vtt", $tracks[0]['src']);
    }

    /**
     * The cleanup deletes the captions of a video no activity plays, a day after they were written; it keeps a younger
     * one and one an activity still plays.
     *
     * @return void
     */
    public function test_cleanup(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $video = get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance((int) $page->cmid)->id, 'component' => 'mod_interactivevideo',
            'filearea' => 'video', 'itemid' => 0, 'filepath' => '/', 'filename' => 'lesson.mp4',
        ], 'played bytes');
        $played = $video->get_contenthash();
        $orphan = sha1('orphan');
        $young = sha1('young');
        foreach ([$played, $orphan, $young] as $hash) {
            (new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'))))->extract($hash, '/f');
        }
        $old = time() - embedded_captions::GRACE - 10;
        foreach ([$played, $orphan] as $hash) {
            $DB->set_field_select('files', 'timecreated', $old, 'filearea = ? AND filepath = ?', [
                embedded_captions::FILEAREA, '/' . $hash . '/',
            ]);
        }

        $this->assertSame(1, embedded_captions::cleanup());

        $this->assertNull(embedded_captions::manifest($orphan));
        $this->assertNull(embedded_captions::track_file($orphan, 1));
        $this->assertSame(0, $DB->count_records('files', ['filearea' => embedded_captions::FILEAREA, 'filepath' => "/$orphan/"]));
        $this->assertNotNull(embedded_captions::manifest($played));
        $this->assertNotNull(embedded_captions::manifest($young));
    }

    /**
     * The listing reads no packet and dumps nothing; a stream's run selects that stream alone, caps its packets and dumps
     * them; each has its own output cap. Both keep the restrictions of the stream measurement.
     *
     * @return void
     */
    public function test_the_commands(): void {
        $runner = new class ('/usr/bin/ffprobe') extends caption_probe {
            /**
             * Expose the protected builder for a run.
             *
             * @param int|null $stream The stream whose packets are read; null for the listing.
             * @return array
             */
            public function build(?int $stream): array {
                $this->stream = $stream;
                return $this->command('/tmp/upload.mp4');
            }

            /**
             * Expose the output cap of a run.
             *
             * @param int|null $stream The stream whose packets are read; null for the listing.
             * @return int
             */
            public function limit(?int $stream): int {
                $this->stream = $stream;
                return $this->output_limit();
            }
        };
        $value = fn(array $command, string $flag) => $command[array_search($flag, $command, true) + 1] ?? null;

        $list = $runner->build(null);
        $this->assertNotContains('-show_data', $list);
        $this->assertNotContains('-select_streams', $list);
        $this->assertNotContains('-read_intervals', $list);
        $this->assertStringNotContainsString('packet', $value($list, '-show_entries'));
        $this->assertSame(caption_probe::MAX_LIST_OUTPUT, $runner->limit(null));

        $one = $runner->build(3);
        $this->assertSame('3', $value($one, '-select_streams'));
        $this->assertSame('%+#' . caption_probe::MAX_PACKETS, $value($one, '-read_intervals'));
        $this->assertSame(2 * embedded_captions::MAX_CUES, caption_probe::MAX_PACKETS);
        $this->assertContains('-show_data', $one);
        $this->assertSame('packet=stream_index,pts_time,duration_time,size,data', $value($one, '-show_entries'));
        $this->assertSame(caption_probe::MAX_OUTPUT, $runner->limit(3));

        foreach ([$list, $one] as $command) {
            $this->assertSame('file', $value($command, '-protocol_whitelist'));
            $this->assertSame('mov,matroska', $value($command, '-format_whitelist'));
            $this->assertSame('file:/tmp/upload.mp4', $value($command, '-i'));
        }
    }

    /**
     * The streams are listed first, then each caption stream is read alone: a tx3g subtitle stream and a data stream
     * tagged wvtt are, and the video, a camera's telemetry (gpmd, mebx) and a timecode track (tmcd) never are.
     *
     * @return void
     */
    public function test_only_caption_streams_are_read(): void {
        $this->resetAfterTest();
        $runner = new class ('/bin/sh') extends caption_probe {
            /** @var array The commands run, in order. */
            public array $commands = [];

            /** @var array Stream index => the hex dump of its one packet. */
            public array $payloads = [];

            /**
             * Answer the listing, or a stream's one packet, instead of running anything.
             *
             * @param array $command The command.
             * @return string
             */
            protected function capture(array $command): string {
                $this->commands[] = $command;
                $at = array_search('-select_streams', $command, true);
                if ($at === false) {
                    $data = fn(string $tag) => ['codec_type' => 'data', 'codec_name' => 'none', 'codec_tag_string' => $tag];
                    return json_encode(['streams' => [
                        ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'codec_tag_string' => 'avc1'],
                        ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'por']],
                        ['index' => 2] + $data('gpmd'),
                        ['index' => 3] + $data('tmcd'),
                        ['index' => 4] + $data('mebx'),
                        ['index' => 5] + $data('wvtt'),
                    ]]);
                }
                $index = (int) $command[$at + 1];
                return json_encode(['packets' => [
                    [
                        'stream_index' => $index,
                        'pts_time' => '0.5',
                        'duration_time' => '1',
                        'data' => $this->payloads[$index] ?? '',
                    ],
                ]]);
            }
        };
        $runner->payloads = [1 => self::dump(self::tx3g('Olá')), 5 => self::dump(self::box('vttc', self::box('payl', 'Oi')))];

        $manifest = (new embedded_captions($runner))->extract(self::HASH, '/tmp/upload.mp4');

        $selected = array_map(function (array $command): ?string {
            $at = array_search('-select_streams', $command, true);
            return $at === false ? null : $command[$at + 1];
        }, $runner->commands);
        $this->assertSame([null, '1', '5'], $selected, 'listed once, then the two caption streams alone');
        $this->assertSame([[1, 'mov_text'], [5, 'webvtt']], array_map(
            fn(array $track) => [$track['stream'], $track['codec']],
            $manifest['tracks']
        ));
    }

    /**
     * At most MAX_TRACKS caption streams are read, the first ones by index.
     *
     * @return void
     */
    public function test_at_most_max_tracks_are_read(): void {
        $this->resetAfterTest();
        $streams = [];
        $packets = [];
        for ($i = 1; $i <= embedded_captions::MAX_TRACKS + 4; $i++) {
            $streams[] = ['index' => $i, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text'];
            $packets[] = [
                'stream_index' => $i, 'pts_time' => '0', 'duration_time' => '1', 'data' => self::dump(self::tx3g("c$i")),
            ];
        }
        $probe = new fake_caption_probe(['streams' => $streams, 'packets' => $packets]);

        $manifest = (new embedded_captions($probe))->extract(self::HASH, '/file');

        $this->assertSame(range(1, embedded_captions::MAX_TRACKS), $probe->streamsread);
        $this->assertCount(embedded_captions::MAX_TRACKS, $manifest['tracks']);
    }

    /**
     * A caption stream that cannot be read is left out and the others are kept; the manifest then says error, so the
     * video is read again after a day. A binary missing on a stream's run records nothing and is thrown.
     *
     * @return void
     */
    public function test_a_failing_stream_keeps_the_others(): void {
        $this->resetAfterTest();
        $probe = new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'), 'ffprobefailed', [2 => 'ffprobefailed']);

        $manifest = (new embedded_captions($probe))->extract(self::HASH, '/file');

        $this->assertSame([1, 2], $probe->streamsread);
        $this->assertSame(embedded_captions::STATUS_ERROR, $manifest['status']);
        $this->assertSame([1], array_column($manifest['tracks'], 'stream'));
        $vtt = embedded_captions::track_file(self::HASH, 1)->get_content();
        $this->assertStringContainsString('Olá, ação &amp; reação', $vtt);

        // The control: the same file with both streams readable is ok with both tracks.
        $both = (new embedded_captions(new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'))))
            ->extract(sha1('both'), '/file');
        $this->assertSame([embedded_captions::STATUS_OK, [1, 2]], [$both['status'], array_column($both['tracks'], 'stream')]);

        $other = sha1('other');
        $missing = new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'), 'ffprobefailed', [2 => 'ffprobemissing']);
        try {
            (new embedded_captions($missing))->extract($other, '/file');
            $this->fail('a binary missing on a stream was recorded');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        $this->assertNull(embedded_captions::manifest($other));
        $this->assertSame(0, (int) $this->count_caption_files($other), 'the track written before it went too');
    }

    /**
     * The number of caption files a video's path holds, directories aside.
     *
     * @param string $contenthash The video's content hash.
     * @return int
     */
    private function count_caption_files(string $contenthash): int {
        global $DB;
        return $DB->count_records_select(
            'files',
            'filearea = :filearea AND filepath = :filepath AND filename <> :dot',
            ['filearea' => embedded_captions::FILEAREA, 'filepath' => "/$contenthash/", 'dot' => '.']
        );
    }

    /**
     * A packet larger than the browser reads gives no cue: by the size ffprobe printed, before its dump is decoded, and by
     * its decoded bytes when no size was printed. The controls are packets within the limit.
     *
     * @return void
     */
    public function test_a_packet_over_the_sample_limit_gives_no_cue(): void {
        $stream = ['stream' => 1, 'codec' => 'mov_text', 'lang' => ''];
        $packet = fn(string $text, float $start, ?int $size = null) => [
            'stream_index' => 1,
            'pts_time' => (string) $start,
            'duration_time' => '1',
            'data' => self::dump(self::tx3g($text)),
        ] + ($size === null ? [] : ['size' => (string) $size]);

        $cues = embedded_captions::track_cues($stream, [
            $packet('said too big', 0, embedded_captions::MAX_SAMPLE_BYTES + 1),
            $packet('said small', 2, embedded_captions::MAX_SAMPLE_BYTES),
        ]);
        $this->assertSame(['said small'], array_column($cues, 'text'));

        $huge = self::tx3g(str_repeat('a', 65535)) . str_repeat("\x00", 100);
        $this->assertGreaterThan(embedded_captions::MAX_SAMPLE_BYTES, strlen($huge));
        $cues = embedded_captions::track_cues($stream, [
            ['stream_index' => 1, 'pts_time' => '0', 'duration_time' => '1', 'data' => self::dump($huge)],
            $packet('small', 2),
        ]);
        $this->assertSame(['small'], array_column($cues, 'text'));
    }

    /**
     * The error marker is written before ffprobe runs, so a process that dies reading the video leaves it: the view does
     * not queue the video again until the marker's day has passed.
     *
     * @return void
     */
    public function test_a_read_that_dies_leaves_its_marker(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        fake_ffprobe::detected();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = \context_module::instance((int) $page->cmid);
        $video = get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_interactivevideo', 'filearea' => 'video',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'lesson.mp4',
        ], 'bytes that kill the reader');
        $probe = new class (null) extends fake_caption_probe {
            /** @var array|null The manifest while ffprobe ran. */
            public ?array $during = null;

            /** @var string The video's content hash. */
            public string $hash = '';

            /**
             * Die the way an exhausted memory limit does, after noting what the pool holds.
             *
             * @param string $path The file.
             * @return array
             * @throws \Error Always.
             */
            public function streams(string $path): array {
                $this->during = embedded_captions::manifest($this->hash);
                throw new \Error('Allowed memory size exhausted');
            }
        };
        $probe->hash = $video->get_contenthash();

        try {
            (new embedded_captions($probe))->extract($video->get_contenthash(), '/file');
            $this->fail('the reader did not die');
        } catch (\Error $e) {
            $this->assertSame('Allowed memory size exhausted', $e->getMessage());
        }

        $this->assertSame(embedded_captions::STATUS_ERROR, $probe->during['status'] ?? null, 'written before ffprobe ran');
        $this->assertSame([], embedded_captions::player_tracks($video, $context));
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(\mod_interactivevideo\task\extract_captions::class));

        $clock->bump(embedded_captions::ERROR_RETRY_AFTER);
        $this->assertSame([], embedded_captions::player_tracks($video, $context));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(\mod_interactivevideo\task\extract_captions::class));
    }

    /**
     * A video read again after an error keeps the tracks the earlier read wrote until its new manifest is written: the
     * marker lists them while ffprobe runs, so a read that dies leaves them listed and served; a listing that fails
     * leaves them listed under the new error manifest; a stream that fails keeps its earlier track; and a missing binary
     * puts the earlier manifest back as it was, its files kept.
     *
     * @return void
     */
    public function test_a_failed_reread_keeps_the_earlier_tracks(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        $fixture = fake_caption_probe::fixture('captions_tx3g');
        $first = (new embedded_captions(new fake_caption_probe($fixture, 'ffprobefailed', [2 => 'ffprobefailed'])))
            ->extract(self::HASH, '/file');
        $this->assertSame([embedded_captions::STATUS_ERROR, [1]], [$first['status'], array_column($first['tracks'], 'stream')]);
        $vtt = embedded_captions::track_file(self::HASH, 1)->get_content();

        // The read dies: the marker written before it lists the earlier track, whose file is still there.
        $clock->bump(embedded_captions::ERROR_RETRY_AFTER);
        $this->assertNull(embedded_captions::manifest(self::HASH), 'due again');
        $dying = new class (null) extends fake_caption_probe {
            /**
             * Die the way an exhausted memory limit does.
             *
             * @param string $path The file.
             * @return array
             * @throws \Error Always.
             */
            public function streams(string $path): array {
                throw new \Error('Allowed memory size exhausted');
            }
        };
        try {
            (new embedded_captions($dying))->extract(self::HASH, '/file');
            $this->fail('the reader did not die');
        } catch (\Error $e) {
            $this->assertSame('Allowed memory size exhausted', $e->getMessage());
        }
        \cache::make('mod_interactivevideo', embedded_captions::CACHE)->purge();
        $marker = embedded_captions::manifest(self::HASH);
        $this->assertSame([embedded_captions::STATUS_ERROR, [1]], [$marker['status'], array_column($marker['tracks'], 'stream')]);
        $this->assertSame($vtt, embedded_captions::track_file(self::HASH, 1)->get_content(), 'served from the pool');

        // The listing fails: the error manifest still lists the earlier track.
        $clock->bump(embedded_captions::ERROR_RETRY_AFTER);
        $failed = (new embedded_captions(new fake_caption_probe(null, 'ffprobefailed')))->extract(self::HASH, '/file');
        $this->assertSame([embedded_captions::STATUS_ERROR, [1]], [$failed['status'], array_column($failed['tracks'], 'stream')]);
        $this->assertSame($vtt, embedded_captions::track_file(self::HASH, 1)->get_content());

        // The stream that worked fails this time and the other is read: both are listed, the first from the earlier read.
        $clock->bump(embedded_captions::ERROR_RETRY_AFTER);
        $swapped = (new embedded_captions(new fake_caption_probe($fixture, 'ffprobefailed', [1 => 'ffprobefailed'])))
            ->extract(self::HASH, '/file');
        $this->assertSame([1, 2], array_column($swapped['tracks'], 'stream'));
        $this->assertSame($vtt, embedded_captions::track_file(self::HASH, 1)->get_content());
        $this->assertSame(3, $this->count_caption_files(self::HASH), 'the manifest and two tracks');

        // A missing binary records nothing: the earlier manifest is back as it was, still due, and its files stay.
        $clock->bump(embedded_captions::ERROR_RETRY_AFTER);
        try {
            (new embedded_captions(new fake_caption_probe(null, 'ffprobemissing')))->extract(self::HASH, '/file');
            $this->fail('a missing binary was recorded');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
        \cache::make('mod_interactivevideo', embedded_captions::CACHE)->purge();
        $this->assertNull(embedded_captions::manifest(self::HASH), 'still due, as before the attempt');
        $this->assertSame(3, $this->count_caption_files(self::HASH), 'nothing deleted');
        $clock->bump(-1);
        $this->assertSame([1, 2], array_column(embedded_captions::manifest(self::HASH)['tracks'], 'stream'), 'the same manifest');
    }

    /**
     * A read after an error that finds fewer tracks deletes the files its manifest does not name, once it is written.
     *
     * @return void
     */
    public function test_a_reread_with_fewer_tracks_deletes_the_orphan(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        $fixture = fake_caption_probe::fixture('captions_tx3g');
        $three = $fixture;
        $three['streams'][] = ['index' => 3, 'codec_name' => 'mov_text', 'tags' => ['language' => 'eng']];
        $first = (new embedded_captions(new fake_caption_probe($three, 'ffprobefailed', [3 => 'ffprobefailed'])))
            ->extract(self::HASH, '/file');
        $this->assertSame([1, 2], array_column($first['tracks'], 'stream'));
        $this->assertSame(3, $this->count_caption_files(self::HASH));

        $clock->bump(embedded_captions::ERROR_RETRY_AFTER);
        $one = $fixture;
        $one['streams'] = [$fixture['streams'][0]];
        $second = (new embedded_captions(new fake_caption_probe($one)))->extract(self::HASH, '/file');

        $this->assertSame([embedded_captions::STATUS_OK, [1]], [$second['status'], array_column($second['tracks'], 'stream')]);
        $this->assertSame(2, $this->count_caption_files(self::HASH), 'the manifest and the one track');
        $this->assertFalse(get_file_storage()->get_file(
            \context_system::instance()->id,
            'mod_interactivevideo',
            embedded_captions::FILEAREA,
            0,
            '/' . self::HASH . '/',
            '2-und.vtt'
        ), 'the orphan is gone');
        $this->assertNotNull(embedded_captions::track_file(self::HASH, 1));
    }

    /**
     * One deadline holds the whole extraction: each stream's read gets at most the time left, and once it has passed no
     * further stream is read and the manifest says error with the tracks read. Each read here takes 280 seconds of the
     * clock; the control is the first read, which keeps the runner's own timeout.
     *
     * @return void
     */
    public function test_the_extraction_has_one_deadline(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen();
        $data = fake_caption_probe::fixture('captions_tx3g');
        $data['streams'][] = ['index' => 3, 'codec_name' => 'mov_text', 'tags' => ['language' => 'eng']];
        $probe = new class ($data) extends fake_caption_probe {
            /**
             * Read the stream's packets, taking 280 seconds of the clock.
             *
             * @param string $path The file.
             * @param int $index The stream.
             * @return array
             */
            public function packets(string $path, int $index): array {
                \core\di::get(\core\clock::class)->bump(280);
                return parent::packets($path, $index);
            }
        };
        $this->assertLessThan(embedded_captions::DEADLINE, 280);
        $own = $probe->get_timeout();

        $manifest = (new embedded_captions($probe))->extract(self::HASH, '/file');

        $this->assertSame([1, 2], $probe->streamsread, 'the third stream is never read');
        $this->assertSame([$own, (float) (embedded_captions::DEADLINE - 280)], $probe->timeouts);
        $this->assertSame(embedded_captions::STATUS_ERROR, $manifest['status']);
        $this->assertSame([1, 2], array_column($manifest['tracks'], 'stream'));
    }

    /**
     * A stream the deadline leaves unread keeps the track an earlier read wrote for it, listed and on disk, as a stream
     * that fails does; the control is the stream read before the deadline, listed from this read.
     *
     * @return void
     */
    public function test_streams_past_the_deadline_keep_their_earlier_tracks(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        $fixture = fake_caption_probe::fixture('captions_tx3g');
        $first = (new embedded_captions(new fake_caption_probe($fixture, 'ffprobefailed', [1 => 'ffprobefailed'])))
            ->extract(self::HASH, '/file');
        $this->assertSame([embedded_captions::STATUS_ERROR, [2]], [$first['status'], array_column($first['tracks'], 'stream')]);
        $vtt = embedded_captions::track_file(self::HASH, 2)->get_content();

        $clock->bump(embedded_captions::ERROR_RETRY_AFTER);
        $slow = new class ($fixture) extends fake_caption_probe {
            /**
             * Read the stream's packets, taking the whole deadline of the clock.
             *
             * @param string $path The file.
             * @param int $index The stream.
             * @return array
             */
            public function packets(string $path, int $index): array {
                \core\di::get(\core\clock::class)->bump(embedded_captions::DEADLINE);
                return parent::packets($path, $index);
            }
        };
        $second = (new embedded_captions($slow))->extract(self::HASH, '/file');

        $this->assertSame([1], $slow->streamsread, 'the second stream is not read');
        $this->assertSame(
            [embedded_captions::STATUS_ERROR, [1, 2]],
            [$second['status'], array_column($second['tracks'], 'stream')]
        );
        $this->assertSame($vtt, embedded_captions::track_file(self::HASH, 2)->get_content(), 'its earlier track is served');
        $this->assertSame(3, $this->count_caption_files(self::HASH), 'the manifest and two tracks');
    }

    /**
     * Under the lock the manifest is read from its file: a manifest another node wrote while this process waited is
     * found, though this process's cache entry still holds the error manifest it read before, and nothing is read again
     * and no error marker written over it.
     *
     * @return void
     */
    public function test_the_lock_holder_finds_what_another_node_wrote(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        (new embedded_captions(new fake_caption_probe(null, 'ffprobefailed')))->extract(self::HASH, '/file');
        $clock->bump(embedded_captions::ERROR_RETRY_AFTER);
        $this->assertNull(embedded_captions::manifest(self::HASH), 'this process read the error manifest, due again');

        // Another node writes its manifest to the pool; this process's cache is not told.
        $ok = ['version' => 1, 'status' => embedded_captions::STATUS_OK, 'time' => $clock->time(), 'tracks' => []];
        $record = [
            'contextid' => \context_system::instance()->id,
            'component' => 'mod_interactivevideo',
            'filearea' => embedded_captions::FILEAREA,
            'itemid' => 0,
            'filepath' => '/' . self::HASH . '/',
            'filename' => embedded_captions::MANIFEST,
        ];
        $fs = get_file_storage();
        $fs->get_file(...array_values($record))->delete();
        $fs->create_file_from_string($record, json_encode($ok));
        $this->assertNull(embedded_captions::manifest(self::HASH), 'the cached copy is still the error manifest');

        $probe = new fake_caption_probe(fake_caption_probe::fixture('captions_tx3g'));
        $this->assertSame($ok, (new embedded_captions($probe))->extract(self::HASH, '/file'));
        $this->assertSame([], $probe->paths, 'nothing read again');
        $this->assertSame($ok, json_decode($fs->get_file(...array_values($record))->get_content(), true), 'no marker written');
        $this->assertSame($ok, embedded_captions::manifest(self::HASH), 'and the cache follows the file');
    }

    /**
     * The manifest cache keeps no copy in the process: a long cron run would otherwise go on reading its own copy after
     * another node wrote a newer manifest. The control is a definition of the plugin that does keep one.
     *
     * @return void
     */
    public function test_the_manifest_cache_has_no_static_acceleration(): void {
        global $CFG;
        $definitions = [];
        require($CFG->dirroot . '/mod/interactivevideo/db/caches.php');
        $this->assertArrayHasKey(embedded_captions::CACHE, $definitions);
        $this->assertEmpty($definitions[embedded_captions::CACHE]['staticacceleration'] ?? false);
        $this->assertTrue($definitions['oembed_by_url']['staticacceleration']);
    }

    /**
     * The player's tracks never run ffprobe's "-version" in the page: with nothing recorded, nothing is detected and
     * nothing queued; another node's recorded answer queues the extraction, still without detecting this node.
     *
     * @return void
     */
    public function test_the_page_never_detects(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = \context_module::instance((int) $page->cmid);
        $video = get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_interactivevideo', 'filearea' => 'video',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'lesson.mp4',
        ], 'lesson bytes');
        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        ffprobe_status::purge();
        ffprobe_status::use_hostname_for_tests('node-web');
        $cache = \cache::make('mod_interactivevideo', ffprobe_status::CACHE);
        try {
            $this->assertSame([], embedded_captions::player_tracks($video, $context));
            $this->assertFalse($cache->get(sha1('/nonexistent/ffprobe')), 'no detection ran in the page');
            $this->assertCount(0, \core\task\manager::get_adhoc_tasks(\mod_interactivevideo\task\extract_captions::class));

            ffprobe_status::record_for_tests('node-cron', ffprobe_status::FOUND, time(), '6.1');
            $this->assertSame([], embedded_captions::player_tracks($video, $context));
            $this->assertCount(1, \core\task\manager::get_adhoc_tasks(\mod_interactivevideo\task\extract_captions::class));
            $this->assertSame(['node-cron'], array_keys($cache->get(sha1('/nonexistent/ffprobe'))));
        } finally {
            ffprobe_status::use_hostname_for_tests(null);
        }
    }

    /**
     * A timestamp is held between 0 and 99:59:59.999, whatever time the file gave: no overflow, no negative time.
     *
     * @return void
     */
    public function test_timestamps_are_clamped(): void {
        $this->assertSame('99:59:59.999', embedded_captions::timestamp(1e300));
        $this->assertSame('99:59:59.999', embedded_captions::timestamp(INF));
        $this->assertSame('00:00:00.000', embedded_captions::timestamp(NAN));
        $this->assertSame('00:00:00.000', embedded_captions::timestamp(-5.0));
        $this->assertSame('01:02:03.500', embedded_captions::timestamp(3723.5));
    }

    /**
     * The real binaries: ffmpeg writes an MP4 with a Portuguese mov_text track, and the extraction reads it back.
     *
     * Skipped without ffprobe, or without ffmpeg beside it; the site itself needs only ffprobe.
     *
     * @return void
     */
    public function test_the_real_binary(): void {
        $this->resetAfterTest();
        $ffprobe = caption_probe::from_config();
        $ffmpeg = dirname(upload_settings::ffprobe_path()) . '/ffmpeg';
        if (!$ffprobe->is_available() || !is_executable($ffmpeg)) {
            $this->markTestSkipped('ffprobe and ffmpeg are not both executable beside ' . upload_settings::ffprobe_path());
        }
        $dir = make_request_directory();
        file_put_contents("$dir/c.srt", "1\n00:00:00,500 --> 00:00:01,500\nOlá, ação & <b>reação</b>\n");
        $command = [$ffmpeg, '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=black:s=64x64:d=2:r=10', '-i', "$dir/c.srt",
            '-map', '0', '-map', '1', '-c:v', 'mpeg4', '-c:s', 'mov_text', '-metadata:s:s:0', 'language=por', "$dir/c.mp4"];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0 || !is_file("$dir/c.mp4")) {
            $this->markTestSkipped('ffmpeg could not write the fixture');
        }

        $manifest = (new embedded_captions($ffprobe))->extract(sha1_file("$dir/c.mp4"), "$dir/c.mp4");

        $this->assertCount(1, $manifest['tracks']);
        $this->assertSame(['mov_text', 'pt'], [$manifest['tracks'][0]['codec'], $manifest['tracks'][0]['lang']]);
        $vtt = embedded_captions::track_file(sha1_file("$dir/c.mp4"), (int) $manifest['tracks'][0]['stream'])->get_content();
        $this->assertStringContainsString("00:00:00.500 --> 00:00:01.500\nOlá, ação &amp; reação", $vtt);
    }
}
