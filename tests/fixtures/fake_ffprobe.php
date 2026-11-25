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

use mod_interactivevideo\local\video\ffprobe;
use mod_interactivevideo\local\video\ffprobe_status;
use mod_interactivevideo\local\video\measurement;
use mod_interactivevideo\local\video\upload_settings;

/**
 * A measurer that answers a fixed measurement, or fails the way the real binary does, without running anything.
 *
 * It replaces ffprobe through the finaliser's constructor and the finalise_upload task's probe() method, so
 * the production code reads no test switch. It records the paths it was asked to measure.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fake_ffprobe extends ffprobe {
    /** @var measurement|null What probe() answers; null when it fails. */
    protected ?measurement $answer;

    /** @var string The error code probe() fails with when there is no answer. */
    protected string $errorcode;

    /** @var array The paths probe() was called with. */
    public array $paths = [];

    /** @var array The timeout each probe() call ran with, in seconds. */
    public array $timeouts = [];

    /** @var int How many first calls fail with the error code before the answer is given. */
    protected int $failfirst;

    /**
     * A fake.
     *
     * @param measurement|null $answer What to answer; null to fail.
     * @param string $errorcode The mod_interactivevideo error code to fail with: ffprobefailed, ffprobemissing...
     * @param int $failfirst With an answer, how many first calls fail with the error code before it is given.
     */
    public function __construct(?measurement $answer, string $errorcode = 'ffprobefailed', int $failfirst = 0) {
        parent::__construct('/nonexistent/ffprobe');
        $this->answer = $answer;
        $this->errorcode = $errorcode;
        $this->failfirst = $failfirst;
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
     * What this node knows of the binary: found whenever the fake is available, missing otherwise, whatever this node
     * recorded. A test of a binary that exists but does not run uses the real runner on a file that is no ffprobe.
     *
     * @return string ffprobe_status::FOUND or ffprobe_status::MISSING.
     */
    public function status_here(): string {
        return $this->is_available() ? ffprobe_status::FOUND : ffprobe_status::MISSING;
    }

    /**
     * Answer the fixed measurement, or fail.
     *
     * @param string $path The file.
     * @return measurement
     * @throws \moodle_exception With the configured code when there is no answer.
     */
    public function probe(string $path): measurement {
        $this->paths[] = $path;
        $this->timeouts[] = $this->timeout;
        if ($this->answer === null || count($this->paths) <= $this->failfirst) {
            throw new \moodle_exception($this->errorcode, 'mod_interactivevideo', '', '/nonexistent/ffprobe');
        }
        return $this->answer;
    }

    /**
     * Make this node's detection answer for the configured path, as it would have recorded it, so a test does not depend on
     * whether the machine running it has ffprobe. Other nodes' entries stay as they are.
     *
     * @param string $status An ffprobe_status constant: FOUND, MISSING...
     * @return void
     */
    public static function detected(string $status = ffprobe_status::FOUND): void {
        ffprobe_status::record_for_tests(
            ffprobe_status::hostname(),
            $status,
            \core\di::get(\core\clock::class)->time(),
            $status === ffprobe_status::FOUND ? '9.9-test' : ''
        );
    }

    /**
     * Run this node's detection on the configured binary and record its answer, for a test that runs the real binary.
     *
     * The version run gets the probe's deadline ({@see ffprobe::DEFAULT_TIMEOUT}), not the detection's
     * ({@see ffprobe_status::TIMEOUT}, which bounds a settings page): such a test asserts what the binary measures, and
     * the detection's deadline has tests of its own. On a loaded machine a cold "-version" can outlast the shorter one,
     * and the task would then rightly fail to be retried, which the test would report as the binary missing.
     *
     * @return array The answer, as {@see ffprobe_status::detect()} gives it.
     */
    public static function detected_by_the_real_binary(): array {
        $answer = ffprobe_status::detect(ffprobe::from_config());
        ffprobe_status::record_for_tests(ffprobe_status::hostname(), $answer['status'], $answer['checked'], $answer['version']);
        return $answer;
    }

    /**
     * A 10-minute 720p30 H.264 High + AAC-LC stereo MP4 with the index first, in the standard's first class.
     *
     * @param array $overrides Fields to change.
     * @return measurement
     */
    public static function measurement(array $overrides = []): measurement {
        return measurement::from_array(array_merge([
            'container' => 'mp4',
            'videocodec' => 'h264',
            'profile' => 'high',
            'level' => 3.1,
            'bitdepth' => 8,
            'chroma' => '4:2:0',
            'codedwidth' => 1280,
            'codedheight' => 720,
            'displaywidth' => 1280,
            'displayheight' => 720,
            'fps' => 30,
            'duration' => 600,
            'size' => 1,
            'audiocodec' => 'aac-lc',
            'audiochannels' => 2,
            'audiobitrate' => 96000,
            'indexfirst' => true,
        ], $overrides));
    }
}
