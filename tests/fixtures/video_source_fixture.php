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
 * A video source as a provider plugin would register one. A test sets what it answers.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class video_source_fixture implements source {
    /** @var string The type. */
    public string $type = 'fixturetube';

    /** @var string The player module. */
    public string $module = 'mod_interactivevideo/fixture/player';

    /** @var array The patterns of the URLs that get the type. */
    public array $urlpatterns = ['^https://videos\.example\.test/'];

    /** @var array The patterns of the URLs it plays. */
    public array $claimpatterns = ['^https://videos\.example\.test/managed/'];

    /** @var bool Whether new videos can be taken. */
    public bool $isavailable = true;

    /** @var bool Whether it plays in the context. */
    public bool $plays = true;

    /** @var string[] The methods that throw. */
    public array $fails = [];

    /** @var array What it was asked, as [method, arguments]. */
    public array $calls = [];

    /**
     * The fixture.
     *
     * @param array $answers Values for the properties above.
     */
    public function __construct(array $answers = []) {
        foreach ($answers as $name => $value) {
            $this->$name = $value;
        }
    }

    /**
     * Note a call, and throw when the test says that the method fails.
     *
     * @param string $method The method.
     * @param array $arguments Its arguments.
     * @return void
     */
    protected function asked(string $method, array $arguments = []): void {
        $this->calls[] = [$method, $arguments];
        if (in_array($method, $this->fails, true)) {
            throw new \RuntimeException("The fixture fails in {$method}");
        }
    }

    /**
     * The arguments of the last call of a method, or null when it was not called.
     *
     * @param string $method The method.
     * @return array|null
     */
    public function last_call(string $method): ?array {
        $arguments = null;
        foreach ($this->calls as $call) {
            $arguments = $call[0] === $method ? $call[1] : $arguments;
        }
        return $arguments;
    }

    /**
     * The type.
     *
     * @return string
     */
    public function type(): string {
        $this->asked('type');
        return $this->type;
    }

    /**
     * The name.
     *
     * @return string
     */
    public function name(): string {
        $this->asked('name');
        return 'Fixture <tube>';
    }

    /**
     * The patterns of the URLs that get the type.
     *
     * @return string[]
     */
    public function url_patterns(): array {
        return $this->urlpatterns;
    }

    /**
     * The patterns of the URLs it plays.
     *
     * @return string[]
     */
    public function claim_patterns(): array {
        return $this->claimpatterns;
    }

    /**
     * The player module.
     *
     * @return string
     */
    public function player_module(): string {
        return $this->module;
    }

    /**
     * Whether new videos can be taken.
     *
     * @param \context $context The context.
     * @return bool
     */
    public function available(\context $context): bool {
        $this->asked('available');
        return $this->isavailable;
    }

    /**
     * Whether it plays in the context.
     *
     * @param \context $context The context.
     * @return bool
     */
    public function plays_in(\context $context): bool {
        $this->asked('plays_in');
        return $this->plays;
    }
}
