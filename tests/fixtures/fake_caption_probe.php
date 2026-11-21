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
 * It replaces the runner through embedded_captions' constructor, in the style of {@see fake_ffprobe}, and records the
 * paths it was asked to read.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fake_caption_probe extends caption_probe {
    /** @var array|null What run() answers; null when it fails. */
    protected ?array $answer;

    /** @var string The error code run() fails with when there is no answer. */
    protected string $errorcode;

    /** @var array The paths run() was called with. */
    public array $paths = [];

    /**
     * A fake.
     *
     * @param array|null $answer The decoded JSON to answer; null to fail.
     * @param string $errorcode The mod_interactivevideo error code to fail with.
     */
    public function __construct(?array $answer, string $errorcode = 'ffprobefailed') {
        parent::__construct('/nonexistent/ffprobe');
        $this->answer = $answer;
        $this->errorcode = $errorcode;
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
     * Answer the recorded output, or fail.
     *
     * @param string $path The file.
     * @return array
     * @throws \moodle_exception With the configured code when there is no answer.
     */
    public function run(string $path): array {
        $this->paths[] = $path;
        if ($this->answer === null) {
            throw new \moodle_exception($this->errorcode, 'mod_interactivevideo', '', '/nonexistent/ffprobe');
        }
        return $this->answer;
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
