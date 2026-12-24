<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo\local;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The VdoCipher secret is stored encrypted and read by one function, which refuses what it cannot decrypt.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(vdocipher_credential::class)]
final class vdocipher_credential_test extends \advanced_testcase {
    /**
     * The stored value.
     *
     * @return string
     */
    private function stored(): string {
        global $DB;
        return (string) $DB->get_field(
            'config_plugins',
            'value',
            ['plugin' => 'mod_interactivevideo', 'name' => 'auth_vdocipher']
        );
    }

    /**
     * What an administrator saves is not in the database in clear, and a request gets it back.
     */
    public function test_the_setting_stores_the_secret_encrypted(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $setting = admin_get_root(true)->locate('mod_interactivevideo_providerapis')->settings->auth_vdocipher
            ?? admin_get_root()->locate('mod_interactivevideo_providerapis')->settings->mod_interactivevideoauth_vdocipher;
        $this->assertSame('', $setting->write_setting('  the-secret '));
        $this->assertStringNotContainsString('the-secret', $this->stored());
        $this->assertSame('the-secret', vdocipher_credential::read());
        $this->assertStringNotContainsString('the-secret', $setting->output_html($setting->get_setting()));
    }

    /**
     * The upgrade encrypts a secret stored in clear, once, and leaves an empty one empty.
     */
    public function test_the_upgrade_encrypts_what_was_in_clear(): void {
        $this->resetAfterTest();
        vdocipher_credential::encrypt_stored();
        $this->assertSame('', $this->stored());

        set_config('auth_vdocipher', 'the-secret', 'mod_interactivevideo');
        $this->assertSame('the-secret', vdocipher_credential::read(), 'read before the upgrade too');
        vdocipher_credential::encrypt_stored();
        $first = $this->stored();
        $this->assertStringNotContainsString('the-secret', $first);
        vdocipher_credential::encrypt_stored();
        $this->assertSame($first, $this->stored());
        $this->assertSame('the-secret', vdocipher_credential::read());
    }

    /**
     * No secret, and one this site's key cannot open, are refused.
     *
     * @param string $stored The stored value.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusable_provider')]
    public function test_an_unusable_secret_is_refused(string $stored): void {
        $this->resetAfterTest();
        set_config('auth_vdocipher', $stored, 'mod_interactivevideo');
        try {
            vdocipher_credential::read();
            $this->fail('the value was answered');
        } catch (\moodle_exception $e) {
            $this->assertSame('vdociphercredential', $e->errorcode);
            $this->assertStringNotContainsString('sodium', $e->getMessage());
        }
    }

    /**
     * Values no request may carry.
     *
     * @return array
     */
    public static function unusable_provider(): array {
        return [
            'none' => [''],
            'another key' => ['sodium:' . base64_encode(str_repeat('x', 80))],
            'damaged' => ['sodium:abc'],
        ];
    }

    /**
     * Nothing else reads the setting.
     */
    public function test_nothing_else_reads_the_setting(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo/';
        foreach (['ajax.php', 'lib.php', 'locallib.php'] as $file) {
            $this->assertStringNotContainsString('auth_vdocipher', file_get_contents($root . $file), $file);
        }
        $this->assertStringContainsString('vdocipher_credential::read()', file_get_contents($root . 'ajax.php'));
        $this->assertStringContainsString('vdocipher_credential::read()', file_get_contents($root . 'lib.php'));
    }
}
