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
     * The page of an activity that stores an unticked source's type is told nothing: its author does not tick it.
     *
     * @return void
     */
    public function test_the_activity_of_the_page_does_not_tick_its_stored_type(): void {
        $this->provide('yt');
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $stored = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'videourl' => 'https://videos.example.test/managed/1',
            'type' => 'fixturetube',
        ]);

        $this->assertSame([], $this->variables('mod-interactivevideo-view', (int) $stored->cmid));

        set_config('videosources', 'yt,fixturetube', 'mod_interactivevideo');
        $variables = $this->variables('mod-interactivevideo-view', (int) $stored->cmid);
        $this->assertSame(['fixturetube'], array_column($variables['mod_interactivevideo_videosources'] ?? [], 'type'));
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
