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
use mod_interactivevideo\hook_callbacks;
use mod_interactivevideo\tests\fixtures\videosource_fixture;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/videosource_fixture.php');

/**
 * What the pages that load a player are told about the registered video sources.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(hook_callbacks::class, 'video_sources_for_page')]
final class page_data_test extends \advanced_testcase {
    /**
     * The variables the callback leaves for a page's scripts.
     *
     * @param string $pagetype The page type.
     * @param int $cmid The course module of the page, or 0 for none.
     * @return array Variable name => value.
     */
    private function variables(string $pagetype, int $cmid = 0): array {
        $page = new \moodle_page();
        $page->set_url('/');
        if ($cmid) {
            [$course, $cm] = get_course_and_cm_from_cmid($cmid);
            $page->set_cm($cm, $course);
        } else {
            $page->set_context(\context_system::instance());
        }
        $page->set_pagetype($pagetype);

        $renderer = new \core\output\core_renderer($page, RENDERER_TARGET_GENERAL);
        hook_callbacks::video_sources_for_page(new \core\hook\output\before_footer_html_generation($renderer));

        $stored = (new \ReflectionProperty($page->requires, 'jsinitvariables'))->getValue($page->requires);
        $variables = [];
        foreach ($stored['footer'] as [$name, $value]) {
            $variables[$name] = $value;
        }
        return array_intersect_key($variables, ['mod_interactivevideo_videosources' => true]);
    }

    /**
     * Register the fixture source and offer the given types.
     *
     * @param string $ticked The videosources setting.
     * @return void
     */
    private function provide(string $ticked): void {
        $this->resetAfterTest();
        $this->redirectHook(video_sources::class, function (video_sources $hook): void {
            $hook->add_source(new videosource_fixture());
        });
        set_config('videosources', $ticked, 'mod_interactivevideo');
    }

    /**
     * The pages that load a player: this activity's and mod_flexbook's. No other page is told anything.
     *
     * @return void
     */
    public function test_only_the_pages_that_load_a_player_are_told(): void {
        $this->provide('yt,fixturetube');
        foreach (['mod-interactivevideo-view', 'mod-interactivevideo-mod', 'mod-flexbook-view', 'mod-flexbook-mod'] as $pagetype) {
            $variables = $this->variables($pagetype);
            $this->assertSame(
                ['fixturetube'],
                array_column($variables['mod_interactivevideo_videosources'] ?? [], 'type'),
                $pagetype
            );
        }
        foreach (['course-view-topics', 'mod-page-view', 'site-index', 'mod-interactivevideos-view'] as $pagetype) {
            $this->assertSame([], $this->variables($pagetype), $pagetype);
        }
    }

    /**
     * With nothing to tell, the page is left exactly as it was.
     *
     * @return void
     */
    public function test_nothing_is_added_without_a_source_to_tell_of(): void {
        $this->provide('yt');
        $this->assertSame([], $this->variables('mod-interactivevideo-view'));
    }

    /**
     * The page of an activity is told of the source that activity stores, ticked or not: unticking a source stops new
     * videos from it and leaves the published ones playing. Nothing else about the page admits an unticked source.
     *
     * @return void
     */
    public function test_an_unticked_source_is_told_only_to_the_activity_that_stores_its_type(): void {
        global $DB;
        $this->provide('yt');
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $module = fn(string $url, string $type): \stdClass => $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'videourl' => $url,
            'type' => $type,
        ]);
        $stored = $module('https://videos.example.test/managed/1', 'fixturetube');
        $other = $module('https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'yt');
        $told = fn(int $cmid): array => $this->variables('mod-interactivevideo-view', $cmid);

        $variables = $told((int) $stored->cmid);
        $this->assertSame(['fixturetube'], array_column($variables['mod_interactivevideo_videosources'] ?? [], 'type'));
        $this->assertSame([false], array_column($variables['mod_interactivevideo_videosources'], 'offered'));

        // Another activity of the same course, and a page that is no activity's.
        $this->assertSame([], $told((int) $other->cmid));
        $this->assertSame([], $told(0));

        // The type left in the row of an activity that plays an uploaded file is not a stored video.
        $DB->set_field('interactivevideo', 'source', 'file', ['id' => $stored->id]);
        $this->assertSame([], $told((int) $stored->cmid));
        $DB->set_field('interactivevideo', 'source', 'url', ['id' => $stored->id]);
        $this->assertCount(1, $told((int) $stored->cmid));

        set_config('videosources', 'yt,fixturetube', 'mod_interactivevideo');
        $variables = $told((int) $stored->cmid);
        $this->assertSame([true], array_column($variables['mod_interactivevideo_videosources'] ?? [], 'offered'));
    }

    /**
     * Only an interactive video's own page admits an unticked source: another module's page does not.
     *
     * @return void
     */
    public function test_another_modules_page_is_not_told_of_an_unticked_source(): void {
        global $DB;
        $this->provide('yt');
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $stored = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'videourl' => 'https://videos.example.test/managed/1',
            'type' => 'fixturetube',
        ]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        // A page whose instance id is the interactive video's, so only the module's name tells them apart.
        $DB->set_field('course_modules', 'instance', $stored->id, ['id' => $page->cmid]);
        $moodlepage = new \moodle_page();
        $moodlepage->set_url('/');
        $moodlepage->set_context(\context_module::instance($page->cmid));

        $this->assertSame([], registry::page_data($moodlepage->context));
        $this->assertCount(1, registry::page_data(\context_module::instance($stored->cmid)));
    }

    /**
     * Core reaches the callback through its registration.
     *
     * @return void
     */
    public function test_the_callback_is_registered(): void {
        $callbacks = [];
        require(__DIR__ . '/../../../db/hooks.php');
        $registered = [];
        foreach ($callbacks as $callback) {
            if ($callback['hook'] === \core\hook\output\before_footer_html_generation::class) {
                $registered[] = $callback['callback'];
            }
        }
        $this->assertContains(hook_callbacks::class . '::video_sources_for_page', $registered);
    }

    /**
     * A registered source is one of the choices of the videosources setting, which is where it gets ticked.
     *
     * @return void
     */
    public function test_a_source_can_be_ticked_in_the_settings(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        $choices = function (): array {
            $settings = (array) admin_get_root(true, true)->locate('modsettinginteractivevideo')->settings;
            $named = array_values(array_filter($settings, fn($setting): bool => $setting->name === 'videosources'));
            $this->assertCount(1, $named);
            $setting = $named[0];
            $setting->load_choices();
            return $setting->choices;
        };
        $this->redirectHook(video_sources::class, function (): void {
        });
        $this->assertArrayNotHasKey('fixturetube', $choices());

        $this->redirectHook(video_sources::class, function (video_sources $hook): void {
            $hook->add_source(new videosource_fixture());
        });
        $this->assertSame('Fixture tube', $choices()['fixturetube'] ?? null);
    }
}
