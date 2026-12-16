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

use mod_interactivevideo\local\videosource\upload_source;

/**
 * A video source that also takes the activity form's uploads, and records what it was asked.
 *
 * Like {@see activity_source_fixture}, and its panel is a form row with a marker the tests look for.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload_source_fixture implements upload_source {
    /** @var array What the source was asked, in order: each entry is [method, arguments]. */
    public array $calls = [];

    /**
     * The fixture.
     *
     * @param string $type The stored type.
     * @param string[] $fails The methods that throw.
     * @param bool $previews Whether the source says it has animated previews.
     * @param string|null $module What upload_module() answers.
     * @param bool $isavailable What available() answers.
     */
    public function __construct(
        /** @var string The stored type. */
        private string $type = 'fixturetube',
        /** @var string[] The methods that throw. */
        private array $fails = [],
        /** @var bool Whether the source says it has animated previews. */
        private bool $previews = true,
        /** @var string|null What upload_module() answers. */
        private ?string $module = 'mod_interactivevideo/fixture/upload',
        /** @var bool What available() answers. */
        private bool $isavailable = true,
    ) {
    }

    /**
     * Record a call, and throw when the test said this method fails.
     *
     * @param string $method The method.
     * @param array $arguments Its arguments.
     * @return void
     */
    private function asked(string $method, array $arguments): void {
        $this->calls[] = [$method, $arguments];
        if (in_array($method, $this->fails, true)) {
            throw new \RuntimeException("The fixture source fails in {$method}");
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
        return ['^https://videos\.example\.test/managed/'];
    }

    #[\Override]
    public function player_module(): string {
        return 'mod_interactivevideo/fixture/player';
    }

    #[\Override]
    public function available(\context $context): bool {
        return $this->isavailable;
    }

    #[\Override]
    public function plays_in(\context $context): bool {
        return true;
    }

    #[\Override]
    public function form_elements(\MoodleQuickForm $mform, \context $context, ?\stdClass $current): void {
        $this->asked('form_elements', [$context, $current]);
        $mform->addElement('html', '<div data-region="fixture-source-notice"></div>');
    }

    #[\Override]
    public function validate(array $data, \context $context, ?\stdClass $current): array {
        $this->asked('validate', [$data, $context, $current]);
        if (str_contains((string) ($data['videourl'] ?? ''), '/refused/')) {
            return ['videourl' => 'The fixture source refuses this video.'];
        }
        return [];
    }

    #[\Override]
    public function before_save(\stdClass $data, \context $context, ?\stdClass $current = null, int $userid = 0): void {
        $this->asked('before_save', [clone $data, $context, $current, $userid]);
        if (str_contains((string) ($data->videourl ?? ''), '/refused/')) {
            throw new \moodle_exception('videosource_unchecked', 'mod_interactivevideo');
        }
    }

    #[\Override]
    public function poster(\stdClass $instance, \cm_info $cm): ?\moodle_url {
        return null;
    }

    #[\Override]
    public function restored(\stdClass $instance, \context $context, int $userid = 0, string $restoreid = ''): void {
        $this->asked('restored', [clone $instance, $context, $userid, $restoreid]);
        // What a source does to the row it is shown does not reach the row that is inserted.
        $instance->videourl = 'https://videos.example.test/managed/changed-by-the-source';
    }

    #[\Override]
    public function posted_video(array $data): ?string {
        $posted = (string) ($data['fixturevideo'] ?? '');
        if ($posted === '' || ($data['source'] ?? '') !== 'file') {
            return null;
        }
        return 'https://videos.example.test/managed/' . $posted;
    }

    #[\Override]
    public function image_url(int $cmid, string $videourl, string $kind): ?\moodle_url {
        $this->asked('image_url', [$cmid, $videourl, $kind]);
        if (!str_starts_with($videourl, 'https://videos.example.test/managed/')) {
            return null;
        }
        return new \moodle_url('/fixture/image.php', ['id' => $cmid, 'kind' => $kind]);
    }

    #[\Override]
    public function has_previews(): bool {
        $this->asked('has_previews', []);
        return $this->previews;
    }

    #[\Override]
    public function upload_module(): ?string {
        $this->asked('upload_module', []);
        return $this->module;
    }

    #[\Override]
    public function upload_panel(\context_course $context): string {
        $this->asked('upload_panel', [$context]);
        return '<div class="row fitem" data-fixture="source-panel"><div data-region="interactivevideo-upload"></div></div>';
    }

    #[\Override]
    public function uses_embedly(): bool {
        return false;
    }
}
