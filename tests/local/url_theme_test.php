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

namespace mod_interactivevideo\local;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A theme named in the player's URL is honoured only where core would honour it, or as the activity's own.
 *
 * Core 5.3 ships boost alone, and boost is honoured on its own account, so the other cases use a theme mocked
 * into the plugin list. Mocking a plugin needs an isolated process, hence the class attribute.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(url_theme::class)]
#[RunTestsInSeparateProcesses]
final class url_theme_test extends \advanced_testcase {
    /** @var string An installed theme other than boost, mocked for these tests. */
    private const OTHER = 'ivtestother';

    /**
     * Install the mocked theme.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->add_mocked_plugin('theme', self::OTHER, dirname(__DIR__) . '/fixtures');
        $this->assertArrayHasKey(self::OTHER, \core_component::get_plugin_list('theme'), 'the mocked theme is installed');
    }

    /**
     * An installed theme other than boost, so a test can tell a refused request from boost, which is always honoured.
     *
     * @return string
     */
    private function other_installed_theme(): string {
        return self::OTHER;
    }

    /**
     * With the site setting on, an installed theme the URL names is forced.
     */
    public function test_the_site_setting_lets_the_url_choose(): void {
        $this->resetAfterTest();
        $other = $this->other_installed_theme();
        set_config('allowthemechangeonurl', 1);
        $this->assertSame($other, url_theme::page_theme($other, ''));
        $this->assertSame($other, url_theme::page_theme($other, 'boost'));

        // Control: the same requests with the setting off are refused.
        set_config('allowthemechangeonurl', 0);
        $this->assertSame('', url_theme::page_theme($other, ''));
        $this->assertSame('boost', url_theme::page_theme($other, 'boost'));
    }

    /**
     * With the site setting off, the URL may still name the theme the activity forces anyway.
     */
    public function test_the_activitys_own_theme_is_honoured(): void {
        $this->resetAfterTest();
        $other = $this->other_installed_theme();
        set_config('allowthemechangeonurl', 0);
        $this->assertSame($other, url_theme::page_theme($other, $other));
    }

    /**
     * With the site setting off, forcetheme=boost, which format_mtube sends, is still honoured.
     */
    public function test_boost_is_honoured_without_the_site_setting(): void {
        $this->resetAfterTest();
        set_config('allowthemechangeonurl', 0);
        $this->assertSame('boost', url_theme::page_theme('boost', ''));
        // Over the activity's own theme too, as the site setting would let it.
        $this->assertSame('boost', url_theme::page_theme('boost', 'nosuchtheme'));
    }

    /**
     * With the site setting off, any other theme is ignored and the page keeps the activity's theme or none.
     */
    public function test_another_theme_is_refused_without_the_site_setting(): void {
        $this->resetAfterTest();
        $other = $this->other_installed_theme();
        set_config('allowthemechangeonurl', 0);
        $this->assertSame('', url_theme::page_theme($other, ''));
        $this->assertSame('boost', url_theme::page_theme($other, 'boost'));
        $this->assertSame('', url_theme::page_theme('', ''));
    }

    /**
     * A name that is not an installed theme is refused even where the URL may choose.
     */
    public function test_a_theme_that_is_not_installed_is_refused(): void {
        $this->resetAfterTest();
        set_config('allowthemechangeonurl', 1);
        $this->assertSame('', url_theme::page_theme('nosuchtheme', ''));
        $this->assertSame('boost', url_theme::page_theme('nosuchtheme', 'boost'));

        // Control: an installed name under the same setting is forced.
        $this->assertSame('boost', url_theme::page_theme('boost', ''));
    }

    /**
     * The activity's own stored theme is forced only while it is installed.
     */
    public function test_a_stored_theme_that_is_not_installed_is_not_forced(): void {
        $this->resetAfterTest();
        set_config('allowthemechangeonurl', 0);
        $this->assertSame('', url_theme::page_theme('', 'nosuchtheme'));
        $this->assertSame('', url_theme::page_theme('', ''));
        $this->assertSame(self::OTHER, url_theme::page_theme('', self::OTHER), 'control: an installed one is');
    }
}
