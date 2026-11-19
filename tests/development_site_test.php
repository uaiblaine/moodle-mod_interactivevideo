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

use mod_interactivevideo\local\activation_notice;
use mod_interactivevideo\local\contenttype_activation;
use mod_interactivevideo\local\development_site;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Paid content types need no activation on a development, staging or intranet site.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\local\development_site::class)]
#[CoversMethod(\mod_interactivevideo\local\contenttype_activation::class, 'is_usable')]
final class development_site_test extends \advanced_testcase {
    /**
     * Site URLs and whether they are development sites.
     *
     * @return array
     */
    public static function wwwroot_provider(): array {
        return [
            'localhost' => ['http://localhost', true],
            'localhost with port and path' => ['https://localhost:8443/moodle', true],
            'loopback address' => ['http://127.0.0.1/moodle', true],
            'loopback range' => ['http://127.0.0.2', true],
            'ipv6 loopback' => ['http://[::1]:8080', true],
            'private 192.168' => ['http://192.168.1.10', true],
            'private 10' => ['https://10.15.54.244', true],
            'private 172.16' => ['http://172.20.0.5', true],
            'public address' => ['https://203.0.113.10', false],
            '.local' => ['https://m502.local', true],
            '.test' => ['https://moodle.test', true],
            '.wip' => ['https://client.wip', true],
            '.localhost' => ['https://m502.localhost', true],
            'intranet tlds' => ['https://lms.corp', true],
            '.lan' => ['http://moodle.lan', true],
            'dev. prefix on a public host' => ['https://dev.example.edu', false],
            'staging. prefix on a public host' => ['https://staging.example.edu', false],
            'test. prefix on a public host' => ['https://test.example.edu', false],
            'dev. prefix under a local tld' => ['https://dev.example.test', true],
            'private address, no prefix needed' => ['http://10.0.0.5', true],
            'bare hostname' => ['http://moodle', true],
            'prefix must lead' => ['https://example.dev.edu', false],
            'production' => ['https://moodle.example.edu', false],
            'production with dev in the name' => ['https://devtools.example.edu', false],
            'production .development tld lookalike' => ['https://example.dev', false],
            'no host' => ['not a url', false],
        ];
    }

    /**
     * The rule as published, host by host.
     *
     * @param string $wwwroot The site URL.
     * @param bool $expected Whether it is a development site.
     * @return void
     */
    #[DataProvider('wwwroot_provider')]
    public function test_the_host_decides(string $wwwroot, bool $expected): void {
        $this->assertSame($expected, development_site::is_development_site($wwwroot), $wwwroot);
    }

    /**
     * The current site is judged by $CFG->wwwroot.
     *
     * @return void
     */
    public function test_the_current_site_is_read_from_wwwroot(): void {
        global $CFG;

        $this->resetAfterTest();
        $CFG->wwwroot = 'https://moodle.example.edu';
        $this->assertFalse(development_site::is_development_site());
        $CFG->wwwroot = 'https://moodle.test';
        $this->assertTrue(development_site::is_development_site());
    }

    /**
     * On a development site a paid, unactivated content type is usable; on a public one it is not.
     *
     * The public-site half is the control: without it the test would pass against an is_usable()
     * that answers true for everything.
     *
     * @return void
     */
    public function test_a_paid_type_needs_no_activation_on_a_development_site(): void {
        global $CFG;

        $this->resetAfterTest();
        $component = 'local_ivquiz';
        // Known paid through the registry a purchase-email setting writes, with no activation at all.
        set_config(contenttype_activation::CONFIG_PAIDCOMPONENTS, $component, 'mod_interactivevideo');
        unset_config(contenttype_activation::CONFIG_HASHKEY, $component);
        unset_config(contenttype_activation::CONFIG_CONFIRMED, $component);
        \cache::make('mod_interactivevideo', 'iv_activation')->purge();

        $CFG->wwwroot = 'https://moodle.example.edu';
        $this->assertTrue(contenttype_activation::is_paid($component));
        $this->assertFalse(contenttype_activation::is_usable($component), 'a public site still needs the activation');
        $this->assertFalse(contenttype_activation::is_active($component));

        $CFG->wwwroot = 'https://moodle.test';
        $this->assertTrue(contenttype_activation::is_usable($component), 'a development site does not');
        $this->assertFalse(contenttype_activation::is_active($component), 'usable is not the same as activated');
    }

    /**
     * The upgrade and install notice has nothing to report on a development site.
     *
     * @return void
     */
    public function test_the_activation_notice_is_silent_on_a_development_site(): void {
        global $CFG;

        $this->resetAfterTest();
        $component = 'local_ivquiz';
        if (\core_component::get_component_directory($component) === null) {
            $this->markTestSkipped('The paid content type the notice would name is not installed.');
        }
        set_config(contenttype_activation::CONFIG_PAIDCOMPONENTS, $component, 'mod_interactivevideo');
        unset_config(contenttype_activation::CONFIG_HASHKEY, $component);
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();
        $enabled = (string) get_config('mod_interactivevideo', 'enablecontenttypes');
        set_config('enablecontenttypes', $enabled . ',' . $component, 'mod_interactivevideo');
        \cache::make('mod_interactivevideo', 'iv_activation')->purge();

        $CFG->wwwroot = 'https://moodle.example.edu';
        $this->assertNotNull(activation_notice::message(activation_notice::MODULE_INTERACTIVEVIDEO), 'the control');

        $CFG->wwwroot = 'https://moodle.test';
        $this->assertNull(activation_notice::message(activation_notice::MODULE_INTERACTIVEVIDEO));
    }
}
