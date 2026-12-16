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

use mod_interactivevideo\local\videosource\source;

/**
 * A video source that plays nothing: what a provider plugin would register, with every answer set by the test.
 *
 * Its namespace puts it in mod_interactivevideo, so a player module of that component is its own and any other is not.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class videosource_fixture implements source {
    /**
     * The fixture, answering as a well-formed source unless told otherwise.
     *
     * @param string $type The stored type.
     * @param string $module The AMD module of the player.
     * @param array $urlpatterns The patterns that give a posted URL this type.
     * @param array $claimpatterns The patterns of the URLs the module plays.
     * @param bool $isavailable Whether the service is usable.
     * @param bool $broken Whether asking for the type throws.
     * @param string[] $fails The methods among name, available and plays_in that throw.
     * @param bool $plays Whether the source's player plays in the context it is asked about.
     * @param string|null $uploadmodule What upload_module() answers, though the source does not take uploads.
     */
    public function __construct(
        /** @var string The stored type. */
        private string $type = 'fixturetube',
        /** @var string The AMD module of the player. */
        private string $module = 'mod_interactivevideo/fixture/player',
        /** @var array The patterns that give a posted URL this type. */
        private array $urlpatterns = ['^https://videos\.example\.test/'],
        /** @var array The patterns of the URLs the module plays. */
        private array $claimpatterns = ['^https://videos\.example\.test/managed/'],
        /** @var bool Whether the service is usable. */
        private bool $isavailable = true,
        /** @var bool Whether asking for the type throws. */
        private bool $broken = false,
        /** @var string[] The methods among name and available that throw. */
        private array $fails = [],
        /** @var bool Whether the source's player plays in the context it is asked about. */
        private bool $plays = true,
        /** @var string|null What upload_module() answers, though the source does not take uploads. */
        private ?string $uploadmodule = null,
    ) {
    }

    #[\Override]
    public function type(): string {
        if ($this->broken) {
            throw new \RuntimeException('The fixture source is broken');
        }
        return $this->type;
    }

    #[\Override]
    public function name(): string {
        if (in_array('name', $this->fails, true)) {
            throw new \RuntimeException('The fixture source has no name');
        }
        return 'Fixture tube';
    }

    #[\Override]
    public function url_patterns(): array {
        return $this->urlpatterns;
    }

    #[\Override]
    public function claim_patterns(): array {
        return $this->claimpatterns;
    }

    #[\Override]
    public function player_module(): string {
        return $this->module;
    }

    #[\Override]
    public function available(\context $context): bool {
        if (in_array('available', $this->fails, true)) {
            throw new \RuntimeException('The fixture service does not answer');
        }
        return $this->isavailable;
    }

    #[\Override]
    public function plays_in(\context $context): bool {
        if (in_array('plays_in', $this->fails, true)) {
            throw new \RuntimeException('The fixture source cannot say where it plays');
        }
        return $this->plays;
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
        return $this->uploadmodule;
    }

    #[\Override]
    public function uses_embedly(): bool {
        return false;
    }
}
