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

namespace mod_interactivevideo;

use mod_interactivevideo\hook\video_sources;
use mod_interactivevideo\local\videosource\registry;
use mod_interactivevideo\tests\fixtures\provides_video_sources;
use mod_interactivevideo\tests\fixtures\video_source_fixture;
use mod_interactivevideo\tests\fixtures\video_sources_callbacks;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/fixtures/provides_video_sources.php');
require_once(__DIR__ . '/fixtures/video_source_fixture.php');
require_once(__DIR__ . '/fixtures/video_sources_callbacks.php');

/**
 * Which video sources of other plugins can be used, which are offered and what a page is told of them.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\videosource\registry
 * @covers     \mod_interactivevideo\hook\video_sources
 * @covers     \mod_interactivevideo\hook_callbacks
 */
final class videosource_registry_test extends \advanced_testcase {
    use provides_video_sources;

    /** @var string A URL the fixture takes and does not claim. */
    private const TAKEN = 'https://videos.example.test/public/1';

    /** @var string A URL the fixture takes and claims. */
    private const CLAIMED = 'https://videos.example.test/managed/1';

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Tick these types in the videosources setting.
     *
     * @param string $types The types, separated by commas.
     * @return void
     */
    private function tick(string $types): void {
        set_config('videosources', $types, 'mod_interactivevideo');
    }

    /**
     * Before Moodle 4.4 there are no sources, and the hook class is not even loaded.
     */
    public function test_there_are_no_sources_without_the_hooks(): void {
        if (class_exists('\\core\\hook\\output\\before_footer_html_generation')) {
            $this->markTestSkipped('This Moodle has the hooks.');
        }
        $this->tick('yt,fixturetube');
        $this->assertSame([], registry::sources());
        $this->assertSame([], registry::names());
        $this->assertSame([], registry::page_data(\context_system::instance()));
        $this->assertSame('', interactivevideo_get_type_from_url(self::TAKEN));
        $this->assertSame('yt', interactivevideo_get_type_from_url('https://www.youtube.com/watch?v=abc123'));
        $this->assertFalse(class_exists('\\mod_interactivevideo\\hook\\video_sources', false));
    }

    /**
     * A source takes URLs only while it is ticked, by its whole type.
     */
    public function test_a_source_is_offered_while_it_is_ticked(): void {
        $this->provide(new video_source_fixture());
        $this->assertSame(['fixturetube'], array_keys(registry::sources()));

        foreach (['', 'yt', 'yt,fixturetubes', 'myfixturetube'] as $ticked) {
            $this->tick($ticked);
            $this->assertFalse(registry::is_ticked('fixturetube'), $ticked);
            $this->assertSame('', interactivevideo_get_type_from_url(self::TAKEN), $ticked);
            $this->assertSame([], registry::page_data(\context_system::instance()), $ticked);
        }
        $this->assertFalse(registry::is_ticked(''));

        $this->tick('yt,fixturetube');
        $this->assertTrue(registry::is_ticked('fixturetube'));
        $this->assertSame('fixturetube', interactivevideo_get_type_from_url(self::TAKEN));
    }

    /**
     * A page is told the type, the player, the two pattern lists and whether new videos are taken.
     */
    public function test_what_a_page_is_told(): void {
        $this->provide(new video_source_fixture());
        $this->tick('fixturetube');
        $this->assertSame([[
            'type' => 'fixturetube',
            'module' => 'mod_interactivevideo/fixture/player',
            'patterns' => ['^https://videos\.example\.test/'],
            'claims' => ['^https://videos\.example\.test/managed/'],
            'offered' => true,
        ]], registry::page_data(\context_system::instance()));
    }

    /**
     * An unavailable source takes no new video, and the page is still told of its player.
     */
    public function test_an_unavailable_source_keeps_playing(): void {
        $context = \context_system::instance();
        $this->tick('fixturetube');
        $this->provide(new video_source_fixture(['isavailable' => false]));
        $this->assertNull(registry::type_for_url(self::TAKEN, $context));
        $this->assertSame([false], array_column(registry::page_data($context), 'offered'));

        $this->provide(new video_source_fixture(['fails' => ['available']]));
        $this->assertNull(registry::type_for_url(self::TAKEN, $context));
        $this->assertDebuggingCalled();
        $this->assertSame([false], array_column(registry::page_data($context), 'offered'));
        $this->assertDebuggingCalled();
    }

    /**
     * Where a source does not play, it is neither offered nor told of.
     */
    public function test_a_source_is_left_out_where_it_does_not_play(): void {
        $context = \context_system::instance();
        $this->tick('fixturetube');
        $this->provide(new video_source_fixture(['plays' => false]));
        $this->assertNull(registry::type_for_url(self::TAKEN, $context));
        $this->assertSame([], registry::page_data($context));

        $this->provide(new video_source_fixture(['fails' => ['plays_in']]));
        $this->assertSame([], registry::page_data($context));
        $this->assertDebuggingCalled();
    }

    /**
     * A source may take a URL that a built-in type knows.
     */
    public function test_a_source_comes_before_the_built_in_types(): void {
        $this->provide(new video_source_fixture(['urlpatterns' => ['^https://www\.youtube\.com/watch\?v=mine$']]));
        $this->tick('yt');
        $this->assertSame('yt', interactivevideo_get_type_from_url('https://www.youtube.com/watch?v=mine'));
        $this->tick('yt,fixturetube');
        $this->assertSame('fixturetube', interactivevideo_get_type_from_url('https://www.youtube.com/watch?v=mine'));
        $this->assertSame('yt', interactivevideo_get_type_from_url('https://www.youtube.com/watch?v=other'));
    }

    /**
     * Only the claim patterns say which URLs a source plays, whatever the letter case.
     */
    public function test_which_urls_a_source_plays(): void {
        $source = new video_source_fixture();
        $this->assertTrue(registry::claims($source, self::CLAIMED));
        $this->assertTrue(registry::claims($source, strtoupper(self::CLAIMED)));
        $this->assertFalse(registry::claims($source, self::TAKEN));
    }

    /**
     * What a type is called.
     */
    public function test_what_a_type_is_called(): void {
        $this->provide(new video_source_fixture());
        $this->assertSame('YouTube', registry::type_name('yt'));
        $this->assertSame('Fixture <tube>', registry::type_name('fixturetube'));
        $this->assertSame('uninstalledtube', registry::type_name('uninstalledtube'));

        $this->provide(new video_source_fixture(['fails' => ['name']]));
        $this->assertSame('fixturetube', registry::type_name('fixturetube'));
    }

    /**
     * Sources that cannot be used.
     *
     * @return array
     */
    public static function unusable_sources(): array {
        $cases = [];
        $modules = [
            'local_other/player', 'core/ajax', 'mod_interactivevideox/player', 'mod_interactivevideo/../local_other/player',
            'https://cdn.example.test/player.js', '//cdn.example.test/player.js', 'mod_interactivevideo/player.js',
            'mod_interactivevideo', 'mod_interactivevideo/', "mod_interactivevideo/player\n", '',
        ];
        foreach ($modules as $module) {
            $cases['module ' . json_encode($module)] = [['module' => $module]];
        }
        foreach (['', '../x', 'a/b', 'FixtureTube', '1tube', 'a,b', "tube\n", 'a b'] as $type) {
            $cases['type ' . json_encode($type)] = [['type' => $type]];
        }
        foreach (['^https://(unclosed', '[z-a]', '', 42, null] as $pattern) {
            $cases['URL pattern ' . json_encode($pattern)] = [['urlpatterns' => [$pattern]]];
            $cases['claim pattern ' . json_encode($pattern)] = [['claimpatterns' => [$pattern]]];
        }
        $cases['a source that throws'] = [['fails' => ['type']]];
        return $cases;
    }

    /**
     * A source that cannot be used is left out, and the others are not.
     *
     * @dataProvider unusable_sources
     * @param array $answers What the source answers.
     */
    public function test_an_unusable_source_is_left_out(array $answers): void {
        $other = new video_source_fixture(['type' => 'othertube', 'module' => 'mod_interactivevideo/deeper/player_2']);
        $this->provide(new video_source_fixture($answers), $other);
        $this->assertSame(['othertube' => $other], registry::sources());
        $this->assertDebuggingCalled();
    }

    /**
     * A plugin whose hook callback throws loses its own source only: those that run before and after it are kept.
     *
     * So does one whose callback class does not load, and a callback the site turned off stays off. The callbacks are
     * registered with Moodle's own hook manager, because a redirected hook has one callback and would not show it.
     */
    public function test_a_failing_callback_loses_its_own_source_only(): void {
        global $CFG;
        $this->skip_without_video_sources();
        $CFG->hooks_callback_overrides = [
            video_sources::class => [video_sources_callbacks::class . '::disabled' => ['disabled' => true]],
        ];
        $loader = function (string $class): void {
            if ($class === 'mod_interactivevideo\tests\fixtures\video_sources_unloadable') {
                throw new \Error('The fixture class does not load');
            }
        };
        spl_autoload_register($loader);
        try {
            $manager = \core\hook\manager::phpunit_get_instance([
                'mod_interactivevideo' => __DIR__ . '/fixtures/video_sources_hooks.php',
            ]);
            \core\di::set(\core\hook\manager::class, $manager);
            $thrown = '';
            try {
                $manager->dispatch(new video_sources());
            } catch (\Error $e) {
                $thrown = $e->getMessage();
            }
            $this->assertSame('The fixture plugin is broken', $thrown);

            $this->assertSame(['firsttube', 'lasttube'], array_keys(registry::sources()));
        } finally {
            spl_autoload_unregister($loader);
        }
        $messages = array_column($this->getDebuggingMessages(), 'message');
        $this->resetDebugging();
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('video_sources_callbacks::broken', $messages[0]);
        $this->assertStringContainsString('video_sources_unloadable::add', $messages[1]);
    }

    /**
     * The first source of a type keeps it.
     */
    public function test_a_type_is_taken_once(): void {
        $first = new video_source_fixture();
        $this->provide($first, new video_source_fixture(['module' => 'mod_interactivevideo/second/player']));
        $this->assertSame(['fixturetube' => $first], registry::sources());
        $this->assertDebuggingCalled();
    }

    /**
     * The types an activity's own page is told of.
     *
     * @param int $cmid The course module.
     * @return string[]
     */
    private function told(int $cmid): array {
        return array_column(registry::page_data(\context_module::instance($cmid)), 'type');
    }

    /**
     * An unticked source is told of only on the page of an activity that plays it, so what is published keeps playing.
     */
    public function test_an_unticked_source_plays_what_is_published(): void {
        global $DB;
        $this->provide(new video_source_fixture());
        $this->tick('yt');
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $stored = $generator->create_module('interactivevideo', [
            'course' => $course->id, 'videourl' => self::CLAIMED, 'type' => 'fixturetube',
        ]);
        $other = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $page = $generator->create_module('page', ['course' => $course->id]);
        // A page with the same instance id as the activity, so that only the module's name tells them apart.
        $DB->set_field('course_modules', 'instance', $stored->id, ['id' => $page->cmid]);

        $this->assertSame(['fixturetube'], $this->told($stored->cmid));
        $this->assertSame([false], array_column(registry::page_data(\context_module::instance($stored->cmid)), 'offered'));
        $this->assertSame([], $this->told($other->cmid));
        $this->assertSame([], $this->told($page->cmid));
        $this->assertSame([], registry::page_data(\context_course::instance($course->id)));

        // The type left from before in an activity that now plays an uploaded file.
        $DB->set_field('interactivevideo', 'source', 'file', ['id' => $stored->id]);
        $this->assertSame([], $this->told($stored->cmid));
    }

    /**
     * The JavaScript variables a page gets for the video sources.
     *
     * @param string $pagetype The page type.
     * @return array
     */
    private function page_variables(string $pagetype): array {
        $page = new \moodle_page();
        $page->set_url('/');
        $page->set_context(\context_system::instance());
        $page->set_pagetype($pagetype);
        $renderer = new \core_renderer($page, RENDERER_TARGET_GENERAL);
        hook_callbacks::tell_page_of_video_sources(new \core\hook\output\before_footer_html_generation($renderer));
        $property = new \ReflectionProperty($page->requires, 'jsinitvariables');
        $property->setAccessible(true);
        return array_column($property->getValue($page->requires)['footer'], 1, 0);
    }

    /**
     * Only the pages that load a player are told of the sources, and only when there is one.
     */
    public function test_which_pages_are_told(): void {
        $this->tick('fixturetube');
        $this->provide(new video_source_fixture());
        foreach (['mod-interactivevideo-view', 'mod-interactivevideo-mod', 'mod-flexbook-view'] as $pagetype) {
            $this->assertArrayHasKey('mod_interactivevideo_videosources', $this->page_variables($pagetype), $pagetype);
        }
        foreach (['course-view-topics', 'mod-page-view', 'mod-interactivevideos-view'] as $pagetype) {
            $this->assertArrayNotHasKey('mod_interactivevideo_videosources', $this->page_variables($pagetype), $pagetype);
        }
        $this->provide();
        $this->assertArrayNotHasKey('mod_interactivevideo_videosources', $this->page_variables('mod-interactivevideo-view'));
    }

    /**
     * The callback that tells the pages is registered.
     */
    public function test_the_page_callback_is_registered(): void {
        $callbacks = [];
        require(__DIR__ . '/../db/hooks.php');
        $registered = array_column($callbacks, 'callback', 'hook');
        $this->assertSame(
            hook_callbacks::class . '::tell_page_of_video_sources',
            $registered['core\\hook\\output\\before_footer_html_generation']
        );
    }

    /**
     * The choices of the videosources setting.
     *
     * @return array
     */
    private function setting_choices(): array {
        foreach (admin_get_root(true, true)->locate('modsettinginteractivevideo')->settings as $setting) {
            if ($setting->name === 'videosources') {
                $setting->load_choices();
                return $setting->choices;
            }
        }
        return [];
    }

    /**
     * A source can be ticked in the settings, by a name that is escaped there. A built-in type keeps its name.
     */
    public function test_a_source_can_be_ticked(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->setAdminUser();
        $this->provide();
        $before = $this->setting_choices();
        $this->assertArrayNotHasKey('fixturetube', $before);

        $this->provide(new video_source_fixture(), new video_source_fixture(['type' => 'vimeo']));
        $choices = $this->setting_choices();
        $this->assertSame('Fixture &lt;tube&gt;', $choices['fixturetube']);
        unset($choices['fixturetube']);
        $this->assertSame($before, $choices);
    }
}
