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

use mod_interactivevideo\local\videosource\caption_source;

/**
 * A video source that lists caption tracks and hands their WebVTT, and records what it was asked.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class caption_source_fixture implements caption_source {
    /** @var array What the source was asked, in order: each entry is [method, arguments]. */
    public array $calls = [];

    /** @var bool[] Whether core's session was open, one entry per call. */
    public array $held = [];

    /**
     * The fixture.
     *
     * @param string $type The stored type.
     * @param array $tracks What caption_tracks() answers.
     * @param array $files What caption_vtt() answers, by track code.
     * @param string[] $fails The methods that throw a moodle_exception.
     * @param string[] $claims The addresses it claims, as patterns.
     */
    public function __construct(
        /** @var string The stored type. */
        private string $type = 'fixturetube',
        /** @var array What caption_tracks() answers. */
        private array $tracks = [['code' => 'en', 'label' => 'English']],
        /** @var array What caption_vtt() answers, by track code. */
        private array $files = ['en' => "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n"],
        /** @var string[] The methods that throw a moodle_exception. */
        private array $fails = [],
        /** @var string[] The addresses it claims, as patterns. */
        private array $claims = ['^https://videos\.example\.test/managed/'],
    ) {
    }

    /**
     * Record a call, and throw when the test said this method fails.
     *
     * @param string $method The method.
     * @param array $arguments Its arguments.
     * @return void
     * @throws \moodle_exception When the test said this method fails.
     */
    private function asked(string $method, array $arguments): void {
        $this->calls[] = [$method, $arguments];
        $this->held[] = (bool) \core\session\manager::is_session_active();
        if (in_array($method, $this->fails, true)) {
            throw new \moodle_exception('captiontracknotfound', 'mod_interactivevideo');
        }
    }

    /**
     * The arguments of each call to a method, in order.
     *
     * @param string $method The method.
     * @return array
     */
    public function calls_to(string $method): array {
        $calls = array_filter($this->calls, fn(array $call): bool => $call[0] === $method);
        return array_values(array_column($calls, 1));
    }

    #[\Override]
    public function caption_tracks(\stdClass $activity, int $userid): array {
        $this->asked('caption_tracks', [$activity, $userid]);
        return $this->tracks;
    }

    #[\Override]
    public function caption_vtt(\stdClass $activity, int $userid, string $code): string {
        $this->asked('caption_vtt', [$activity, $userid, $code]);
        return $this->files[$code] ?? '';
    }

    #[\Override]
    public function type(): string {
        return $this->type;
    }

    #[\Override]
    public function name(): string {
        return 'Fixture tube';
    }

    #[\Override]
    public function url_patterns(): array {
        return ['^https://videos\.example\.test/'];
    }

    #[\Override]
    public function claim_patterns(): array {
        return $this->claims;
    }

    #[\Override]
    public function player_module(): string {
        return 'mod_interactivevideo/fixture/player';
    }

    #[\Override]
    public function available(\context $context): bool {
        return true;
    }

    #[\Override]
    public function plays_in(\context $context): bool {
        return true;
    }

    #[\Override]
    public function form_elements(\MoodleQuickForm $mform, \context $context, ?\stdClass $current): void {
    }

    #[\Override]
    public function validate(array $data, \context $context, ?\stdClass $current): array {
        return [];
    }

    #[\Override]
    public function before_save(\stdClass $data, \context $context): void {
    }

    #[\Override]
    public function poster(\stdClass $instance, \cm_info $cm): ?\moodle_url {
        return null;
    }

    #[\Override]
    public function restored(\stdClass $instance, \context $context): void {
    }

    #[\Override]
    public function upload_module(): ?string {
        return null;
    }

    #[\Override]
    public function uses_embedly(): bool {
        return false;
    }
}
