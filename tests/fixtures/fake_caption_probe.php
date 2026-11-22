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

namespace mod_interactivevideo\tests\fixtures;

use mod_interactivevideo\local\video\caption_probe;

/**
 * A caption reader that answers recorded ffprobe output, or fails the way the real binary does, without running anything.
 *
 * It replaces the runner through embedded_captions' constructor, in the style of {@see fake_ffprobe}: the stream listing
 * answers the fixture's streams, and each stream's packets the fixture's packets of that stream. It records the paths
 * listed and the streams whose packets were read.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fake_caption_probe extends caption_probe {
    /** @var array|null What the runs answer: streams and packets; null when the listing fails. */
    protected ?array $answer;

    /** @var string The error code the listing fails with when there is no answer. */
    protected string $errorcode;

    /** @var array Stream index => the error code reading its packets fails with. */
    protected array $failing;

    /** @var array The paths whose streams were listed. */
    public array $paths = [];

    /** @var array The stream indexes whose packets were read, in order. */
    public array $streamsread = [];

    /** @var array The timeout each packets() call ran with, in seconds, in order. */
    public array $timeouts = [];

    /**
     * A fake.
     *
     * @param array|null $answer The decoded JSON to answer, streams and packets; null to fail the listing.
     * @param string $errorcode The mod_interactivevideo error code the listing fails with.
     * @param array $failing Stream index => the error code reading that stream's packets fails with.
     */
    public function __construct(?array $answer, string $errorcode = 'ffprobefailed', array $failing = []) {
        parent::__construct('/nonexistent/ffprobe');
        $this->answer = $answer;
        $this->errorcode = $errorcode;
        $this->failing = $failing;
    }

    /**
     * The fake itself with the new timeout, so its record of calls stays in one place.
     *
     * @param float $timeout Seconds before the process would be killed.
     * @return static
     */
    public function with_timeout(float $timeout): static {
        $this->timeout = $timeout;
        return $this;
    }

    /**
     * Whether the binary is there: the fake is, unless it fails the way a missing binary does.
     *
     * @return bool
     */
    public function is_available(): bool {
        return $this->answer !== null || $this->errorcode !== 'ffprobemissing';
    }

    /**
     * Answer the recorded streams, or fail.
     *
     * @param string $path The file.
     * @return array
     * @throws \moodle_exception With the configured code when there is no answer.
     */
    public function streams(string $path): array {
        $this->paths[] = $path;
        if ($this->answer === null) {
            throw new \moodle_exception($this->errorcode, 'mod_interactivevideo', '', '/nonexistent/ffprobe');
        }
        return array_values((array) ($this->answer['streams'] ?? []));
    }

    /**
     * Answer the recorded packets of one stream, or fail as configured for it.
     *
     * @param string $path The file.
     * @param int $index The stream.
     * @return array
     * @throws \moodle_exception With the code configured for the stream.
     */
    public function packets(string $path, int $index): array {
        $this->streamsread[] = $index;
        $this->timeouts[] = $this->timeout;
        if (isset($this->failing[$index])) {
            throw new \moodle_exception($this->failing[$index], 'mod_interactivevideo', '', '/nonexistent/ffprobe');
        }
        return array_values(array_filter(
            (array) ($this->answer['packets'] ?? []),
            fn($packet): bool => is_array($packet) && (int) ($packet['stream_index'] ?? -1) === $index
        ));
    }

    /**
     * A recorded fixture of tests/fixtures/ffprobe, decoded.
     *
     * @param string $name captions_tx3g (two tx3g tracks, por and und) or captions_wvtt (the same as a browser copy).
     * @return array
     */
    public static function fixture(string $name): array {
        return json_decode(file_get_contents(__DIR__ . '/ffprobe/' . $name . '.json'), true);
    }
}
