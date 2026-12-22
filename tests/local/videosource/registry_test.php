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

use mod_interactivevideo\hook\video_sources;
use mod_interactivevideo\tests\fixtures\video_sources_callbacks;
use mod_interactivevideo\tests\fixtures\videosource_fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/../../fixtures/videosource_fixture.php');
require_once(__DIR__ . '/../../fixtures/video_sources_callbacks.php');

/**
 * The registry of the video sources other plugins provide: what it admits, what it offers and what a page is told.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(registry::class)]
#[CoversClass(video_sources::class)]
final class registry_test extends \advanced_testcase {
    /** @var string A URL the fixture's URL pattern matches and its claim pattern does not. */
    private const PUBLIC_URL = 'https://videos.example.test/public/1';

    /** @var string A URL the fixture's claim pattern matches. */
    private const MANAGED_URL = 'https://videos.example.test/managed/1';

    /**
     * Register these sources as installed plugins would, through the hook.
     *
     * @param source ...$sources The sources.
     * @return void
     */
    private function provide(source ...$sources): void {
        $this->resetAfterTest();
        $this->redirectHook(video_sources::class, function (video_sources $hook) use ($sources): void {
            foreach ($sources as $source) {
                $hook->add_source($source);
            }
        });
    }

    /**
     * Offer these types in the videosources setting.
     *
     * @param string[] $types The ticked types.
     * @return void
     */
    private function tick(array $types): void {
        set_config('videosources', implode(',', $types), 'mod_interactivevideo');
    }

    /**
     * With no provider there is nothing: no source, nothing offered, nothing for a page.
     *
     * @return void
     */
    public function test_no_provider_means_nothing(): void {
        $this->provide();
        $this->tick(['yt', 'fixturetube']);
        $context = \context_system::instance();

        $this->assertSame([], registry::sources());
        $this->assertSame([], registry::offered($context));
        $this->assertSame([], registry::page_data($context));
        $this->assertNull(registry::type_for_url(self::PUBLIC_URL, $context));
    }

    /**
     * A source registered through the hook is found by its type.
     *
     * @return void
     */
    public function test_a_registered_source_is_found(): void {
        $fixture = new videosource_fixture();
        $this->provide($fixture);
        $this->assertSame(['fixturetube' => $fixture], registry::sources());
    }

    /**
     * A plugin whose hook callback throws loses its own source only: the ones that run before it and after it are kept.
     *
     * So does one whose callback class does not load, and a callback the site turned off stays off.
     *
     * The callbacks are registered with core's own hook manager, which ends a dispatch at the callback that throws; a
     * redirected hook has one callback and would not show it.
     *
     * @return void
     */
    public function test_a_callback_that_throws_loses_its_own_source_only(): void {
        global $CFG;
        $CFG->hooks_callback_overrides = [
            video_sources::class => [video_sources_callbacks::class . '::disabled' => ['disabled' => true]],
        ];
        $loader = function (string $class): void {
            if ($class === 'mod_interactivevideo\tests\fixtures\video_sources_unloadable') {
                throw new \Error('The fixture class does not load');
            }
        };
        spl_autoload_register($loader);
        $manager = \core\hook\manager::phpunit_get_instance([
            'mod_interactivevideo' => __DIR__ . '/../../fixtures/video_sources_hooks.php',
        ]);
        \core\di::set(\core\hook\manager::class, $manager);
        try {
            $manager->dispatch(new video_sources());
            $this->fail('precondition: the callback throws through core');
        } catch (\Error $e) {
            $this->assertSame('The fixture plugin is broken', $e->getMessage());
        }

        try {
            $this->assertSame(['firsttube', 'lasttube'], array_keys(registry::sources()));
        } finally {
            spl_autoload_unregister($loader);
        }
        $messages = array_column($this->getDebuggingMessages(), 'message');
        $this->resetDebugging();
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('video_sources_callbacks::broken', $messages[0]);
        $this->assertStringContainsString('The fixture plugin is broken', $messages[0]);
        $this->assertStringContainsString('video_sources_unloadable::register', $messages[1]);
    }

    /**
     * A source whose type is not ticked is not offered: no detection, no form, nothing in a page.
     *
     * @return void
     */
    public function test_a_source_not_ticked_is_not_offered(): void {
        $this->provide(new videosource_fixture());
        $context = \context_system::instance();

        $this->tick(['yt', 'vimeo']);
        $this->assertArrayHasKey('fixturetube', registry::sources());
        $this->assertSame([], registry::offered($context));
        $this->assertNull(registry::type_for_url(self::PUBLIC_URL, $context));
        $this->assertSame([], registry::page_data($context));
        $this->assertSame('', interactivevideo_get_type_from_url(self::PUBLIC_URL));

        $this->tick(['yt', 'fixturetube']);
        $this->assertSame(['fixturetube'], array_keys(registry::offered($context)));
        $this->assertSame('fixturetube', registry::type_for_url(self::PUBLIC_URL, $context));
        $this->assertCount(1, registry::page_data($context));
        $this->assertSame('fixturetube', interactivevideo_get_type_from_url(self::PUBLIC_URL));
    }

    /**
     * A type is matched whole against the setting, never as a part of another ticked name.
     *
     * @return void
     */
    public function test_a_ticked_name_containing_the_type_does_not_tick_it(): void {
        $this->provide(new videosource_fixture());
        $this->tick(['fixturetubes', 'myfixturetube']);
        $this->assertSame([], registry::offered(\context_system::instance()));
    }

    /**
     * A ticked source whose service is off is not offered, and keeps playing what is stored.
     *
     * @return void
     */
    public function test_an_unavailable_source_is_not_offered(): void {
        $this->provide(new videosource_fixture(isavailable: false));
        $this->tick(['fixturetube']);
        $context = \context_system::instance();

        $this->assertSame([], registry::offered($context));
        $this->assertNull(registry::type_for_url(self::PUBLIC_URL, $context));
        $data = registry::page_data($context);
        $this->assertCount(1, $data);
        $this->assertFalse($data[0]['offered']);
    }

    /**
     * An offered source's URL patterns come before the built-in list, so it can take a URL a built-in type knows.
     *
     * @return void
     */
    public function test_an_offered_pattern_is_tried_before_the_built_in_ones(): void {
        $url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
        $this->provide(new videosource_fixture(urlpatterns: ['^https://www\.youtube\.com/watch\?v=dQw4w9WgXcQ$']));
        $this->tick(['yt']);
        $this->assertSame('yt', interactivevideo_get_type_from_url($url));

        $this->tick(['yt', 'fixturetube']);
        $this->assertSame('fixturetube', interactivevideo_get_type_from_url($url));
        $this->assertSame('yt', interactivevideo_get_type_from_url('https://www.youtube.com/watch?v=aaaaaaaaaaa'));
    }

    /**
     * A page is told the type, the module, the two pattern lists and whether the source is offered: nothing else.
     *
     * @return void
     */
    public function test_what_a_page_is_told(): void {
        $this->provide(new videosource_fixture());
        $this->tick(['fixturetube']);
        $this->assertSame([[
            'type' => 'fixturetube',
            'module' => 'mod_interactivevideo/fixture/player',
            'patterns' => ['^https://videos\.example\.test/'],
            'claims' => ['^https://videos\.example\.test/managed/'],
            'offered' => true,
        ]], registry::page_data(\context_system::instance()));
    }

    /**
     * A source that cannot say whether it is available is not offered, and the page is still told of its player.
     *
     * @return void
     */
    public function test_a_source_that_cannot_answer_is_unavailable(): void {
        $this->provide(new videosource_fixture(fails: ['available']));
        $this->tick(['fixturetube']);
        $context = \context_system::instance();

        $this->assertSame([], registry::offered($context));
        $this->assertDebuggingCalled();
        $data = registry::page_data($context);
        $this->assertDebuggingCalled();
        $this->assertSame([false], array_column($data, 'offered'));
    }

    /**
     * A source that cannot say its name is listed by its type, so the settings page still draws.
     *
     * @return void
     */
    public function test_a_source_that_cannot_name_itself_is_listed_by_its_type(): void {
        $this->provide(new videosource_fixture());
        $this->assertSame(['fixturetube' => 'Fixture tube'], registry::names());

        $this->provide(new videosource_fixture(fails: ['name']));
        $this->assertSame(['fixturetube' => 'fixturetube'], registry::names());
    }

    /**
     * The type an activity stores is its author's to choose, so it admits no source: only the setting does.
     *
     * @return void
     */
    public function test_an_activity_that_stores_the_type_does_not_tick_it(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'videourl' => 'https://videos.example.test/managed/a',
            'type' => 'fixturetube',
        ]);
        $this->provide(new videosource_fixture());
        $context = \context_course::instance($course->id);

        set_config('videosources', 'yt', 'mod_interactivevideo');
        $this->assertSame([], registry::page_data($context));

        set_config('videosources', 'yt,fixturetube', 'mod_interactivevideo');
        $this->assertSame(['fixturetube'], array_column(registry::page_data($context), 'type'));
    }

    /**
     * A source whose player does not play in a context is neither offered nor told of there.
     *
     * @return void
     */
    public function test_a_source_that_does_not_play_in_a_context_is_left_out_of_it(): void {
        $context = \context_system::instance();
        $this->provide(new videosource_fixture(plays: false));
        $this->tick(['fixturetube']);
        $this->assertSame([], registry::offered($context));
        $this->assertNull(registry::type_for_url(self::PUBLIC_URL, $context));
        $this->assertSame([], registry::page_data($context));

        $this->provide(new videosource_fixture());
        $this->assertSame(['fixturetube'], array_keys(registry::offered($context)));
        $this->assertSame(['fixturetube'], array_column(registry::page_data($context), 'type'));
    }

    /**
     * A source that cannot say whether it plays in a context does not play there.
     *
     * @return void
     */
    public function test_a_source_that_cannot_say_where_it_plays_plays_nowhere(): void {
        $this->provide(new videosource_fixture(fails: ['plays_in']));
        $this->tick(['fixturetube']);
        $this->assertSame([], registry::page_data(\context_system::instance()));
        $this->assertDebuggingCalled();
    }

    /**
     * A source can ask whether its own type is ticked, by the whole name.
     *
     * @return void
     */
    public function test_whether_a_type_is_ticked(): void {
        $this->provide();
        $this->tick(['yt', 'fixturetubes']);
        $this->assertFalse(registry::is_ticked('fixturetube'));
        $this->assertFalse(registry::is_ticked(''));
        $this->assertTrue(registry::is_ticked('yt'));

        $this->tick(['yt', 'fixturetube']);
        $this->assertTrue(registry::is_ticked('fixturetube'));
    }

    /**
     * A stored type whose provider is no longer installed is in no page data, so the loader takes IV's own player.
     *
     * @return void
     */
    public function test_a_stored_type_without_its_provider_is_left_to_the_built_in_player(): void {
        $this->provide(new videosource_fixture(type: 'othertube'));
        $this->tick(['fixturetube']);
        $this->assertSame([], registry::page_data(\context_system::instance()));
    }

    /**
     * Claims are the source's claim patterns, whole list, case-insensitive.
     *
     * @return void
     */
    public function test_claims_reads_the_claim_patterns(): void {
        $fixture = new videosource_fixture();
        $this->assertTrue(registry::claims($fixture, self::MANAGED_URL));
        $this->assertTrue(registry::claims($fixture, strtoupper(self::MANAGED_URL)));
        $this->assertFalse(registry::claims($fixture, self::PUBLIC_URL));
        $this->assertFalse(registry::claims(new videosource_fixture(claimpatterns: []), self::MANAGED_URL));
    }

    /**
     * Player modules a source may not name.
     *
     * @return array
     */
    public static function foreign_modules(): array {
        return [
            'another plugin' => ['local_other/player'],
            'core' => ['core/ajax'],
            'its own name as a prefix of another' => ['mod_interactivevideox/player'],
            'a parent path' => ['mod_interactivevideo/../local_other/player'],
            'a dot segment' => ['mod_interactivevideo/./player'],
            'an absolute URL' => ['https://cdn.example.test/player.js'],
            'a protocol-relative URL' => ['//cdn.example.test/player.js'],
            'a root path' => ['/pluginfile.php/1/x/player.js'],
            'a .js file' => ['mod_interactivevideo/player.js'],
            'a query' => ['mod_interactivevideo/player?x=1'],
            'an empty segment' => ['mod_interactivevideo//player'],
            'the component alone' => ['mod_interactivevideo'],
            'a trailing slash' => ['mod_interactivevideo/player/'],
            'a trailing newline' => ["mod_interactivevideo/player\n"],
            'empty' => [''],
        ];
    }

    /**
     * A source naming a player module outside its own component is not registered.
     *
     * @param string $module The module the source names.
     * @return void
     */
    #[DataProvider('foreign_modules')]
    public function test_a_module_outside_the_providers_component_is_refused(string $module): void {
        $control = new videosource_fixture(type: 'othertube', module: 'mod_interactivevideo/deeper/player_2');
        $this->provide(new videosource_fixture(module: $module), $control);
        $this->assertSame(['othertube' => $control], registry::sources());
        $this->assertDebuggingCalled();
    }

    /**
     * Types a source may not register.
     *
     * @return array
     */
    public static function bad_types(): array {
        return [
            'empty' => [''],
            'a path' => ['../x'],
            'a slash' => ['a/b'],
            'upper case' => ['FixtureTube'],
            'a digit first' => ['1tube'],
            'a comma' => ['a,b'],
            'a trailing newline' => ["tube\n"],
            'a space' => ['a b'],
        ];
    }

    /**
     * A source whose type is not a plain lower-case name is not registered.
     *
     * @param string $type The type the source names.
     * @return void
     */
    #[DataProvider('bad_types')]
    public function test_a_type_that_is_not_a_plain_name_is_refused(string $type): void {
        $control = new videosource_fixture(type: 'othertube');
        $this->provide(new videosource_fixture(type: $type), $control);
        $this->assertSame(['othertube' => $control], registry::sources());
        $this->assertDebuggingCalled();
    }

    /**
     * Pattern lists a source may not register.
     *
     * @return array
     */
    public static function bad_patterns(): array {
        return [
            'a URL pattern that does not compile' => [['urlpatterns' => ['^https://(unclosed']]],
            'a claim pattern that does not compile' => [['claimpatterns' => ['[z-a]']]],
            'an empty URL pattern, which matches every URL' => [['urlpatterns' => ['']]],
            'an empty claim pattern, which matches every URL' => [['claimpatterns' => ['']]],
            'a URL pattern that is not a string' => [['urlpatterns' => [42]]],
            'a claim pattern that is not a string' => [['claimpatterns' => [null]]],
        ];
    }

    /**
     * A source with a pattern that cannot be used is not registered at all.
     *
     * @param array $arguments The fixture's arguments.
     * @return void
     */
    #[DataProvider('bad_patterns')]
    public function test_a_source_with_an_unusable_pattern_is_refused(array $arguments): void {
        $control = new videosource_fixture(type: 'othertube');
        $this->provide(new videosource_fixture(...$arguments), $control);
        $this->assertSame(['othertube' => $control], registry::sources());
        $this->assertDebuggingCalled();
    }

    /**
     * The first source to register a type keeps it.
     *
     * @return void
     */
    public function test_a_type_is_registered_once(): void {
        $first = new videosource_fixture();
        $this->provide($first, new videosource_fixture(module: 'mod_interactivevideo/second/player'));
        $this->assertSame(['fixturetube' => $first], registry::sources());
        $this->assertDebuggingCalled();
    }

    /**
     * A source that throws while it describes itself is left out, and the others still register.
     *
     * @return void
     */
    public function test_a_source_that_throws_is_left_out(): void {
        $control = new videosource_fixture(type: 'othertube');
        $this->provide(new videosource_fixture(broken: true), $control);
        $this->assertSame(['othertube' => $control], registry::sources());
        $this->assertDebuggingCalled();
    }

    /**
     * The player types IV ships, each with a module of its own, are not names a new pattern may break out of.
     *
     * A provider may register one of them on purpose (a plugin that plays its own library of a service IV also
     * plays in public), which is why the registry does not refuse them; the tick in videosources is the gate.
     *
     * @return void
     */
    public function test_a_built_in_type_takes_part_only_while_ticked(): void {
        $this->provide(new videosource_fixture(type: 'vimeo'));
        $context = \context_system::instance();
        $this->tick(['yt']);
        $this->assertSame([], registry::page_data($context));
        $this->tick(['yt', 'vimeo']);
        $this->assertSame(['vimeo'], array_column(registry::page_data($context), 'type'));
    }
}
