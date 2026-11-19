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

use mod_interactivevideo\local\plugins_catalog;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The plugins catalog on a server that cannot reach GitHub.
 *
 * Every remote attempt costs the connect timeout on such a server, and nothing here waits on it but
 * an admin page. These tests block every outbound URL at Moodle's curl security helper, which
 * refuses instantly and reports each attempt through debugging(), so the number of debugging calls
 * is the number of network attempts. That makes "no request was made" a measured fact rather than a
 * timing assumption.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\local\plugins_catalog::class)]
final class plugins_catalog_offline_test extends \advanced_testcase {
    /**
     * Refuse every outbound URL at the security helper and start from a cold catalog cache.
     *
     * @return void
     */
    private function go_offline(): void {
        global $CFG;

        $this->resetAfterTest();
        // No URL is allowed on this port, so the helper blocks before any socket is opened.
        $CFG->curlsecurityallowedport = '9';
        \cache::make('mod_interactivevideo', 'iv_plugins_catalog')->purge();
    }

    /**
     * One failed fetch is remembered: the next caller gets the bundled catalog without a request.
     *
     * @return void
     */
    public function test_a_failed_fetch_is_not_repeated(): void {
        $this->go_offline();

        $first = plugins_catalog::ensure_catalog(true);
        $this->assertDebuggingCalledCount(1, [], [], 'the first call must try the network once');
        $this->assertSame('bundled', $first['source']);
        $this->assertNotEmpty($first['subplugins']);
        $this->assertTrue(plugins_catalog::fetch_is_backed_off());

        plugins_catalog::ensure_catalog(false);
        plugins_catalog::ensure_catalog(true);
        $this->assertDebuggingNotCalled('a fetch that just failed must not be retried for every caller');
    }

    /**
     * Asking whether a component is paid never goes to the network, cold cache or not.
     *
     * The control is the bundled file's own answer: a paid and a free component must still be told
     * apart, or the test would pass against a helper that answers false for everything.
     *
     * @return void
     */
    public function test_is_paid_component_answers_offline(): void {
        $this->go_offline();

        $this->assertTrue(plugins_catalog::is_paid_component('local_ivquiz'));
        $this->assertFalse(plugins_catalog::is_paid_component('local_ivh5pupload'));
        $this->assertFalse(plugins_catalog::is_paid_component('ivplugin_richtext'));
        $this->assertDebuggingNotCalled('the paid lookup must not fetch the remote catalog');
        $this->assertFalse(plugins_catalog::fetch_is_backed_off(), 'nothing was attempted, so nothing failed');
    }

    /**
     * The scheduled refresh tries regardless of the backoff, which is what keeps the cache warm.
     *
     * @return void
     */
    public function test_the_scheduled_refresh_ignores_the_backoff(): void {
        $this->go_offline();

        plugins_catalog::ensure_catalog(true);
        $this->assertDebuggingCalledCount(1);
        $this->assertTrue(plugins_catalog::fetch_is_backed_off());

        plugins_catalog::refresh_catalog();
        $this->assertDebuggingCalledCount(1, [], [], 'cron is nobody\'s page: an explicit refresh always tries');
        $this->assertTrue(plugins_catalog::fetch_is_backed_off(), 'and its failure is remembered again');
    }
}
