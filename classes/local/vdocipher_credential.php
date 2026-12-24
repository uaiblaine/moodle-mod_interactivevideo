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

/**
 * The site's VdoCipher API secret, which opens its whole VdoCipher account.
 *
 * Stored encrypted by the setting; the key is a file of the site, never in the database.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class vdocipher_credential {
    /** @var string The setting. */
    private const SETTING = 'auth_vdocipher';

    /**
     * The secret in clear, for the Authorization header of a request.
     *
     * A value that is not encrypted is used as it is: one forced in config.php, or one from before the upgrade.
     *
     * @return string
     * @throws \moodle_exception vdociphercredential when there is none, or it cannot be decrypted with this site's key
     *      (a database restored without it). The caller sends no request.
     */
    public static function read(): string {
        $stored = trim((string) get_config('mod_interactivevideo', self::SETTING));
        if (self::is_encrypted($stored)) {
            try {
                $stored = trim(\core\encryption::decrypt($stored));
            } catch (\moodle_exception $e) {
                $stored = '';
            }
        }
        if ($stored === '') {
            throw new \moodle_exception('vdociphercredential', 'mod_interactivevideo');
        }
        return $stored;
    }

    /**
     * Encrypt a secret stored in clear, once.
     *
     * @return void
     */
    public static function encrypt_stored(): void {
        global $DB;
        // From the table and not get_config(), which answers a value forced in config.php.
        $stored = trim((string) $DB->get_field(
            'config_plugins',
            'value',
            ['plugin' => 'mod_interactivevideo', 'name' => self::SETTING]
        ));
        if ($stored !== '' && !self::is_encrypted($stored)) {
            try {
                $encrypted = \core\encryption::encrypt($stored);
            } catch (\moodle_exception $e) {
                // No key, on a site set not to make one ($CFG->nokeygeneration): no reason to stop the upgrade. The
                // reader takes the value as it is, and the setting encrypts it when it is next saved.
                return;
            }
            set_config(self::SETTING, $encrypted, 'mod_interactivevideo');
        }
    }

    /**
     * Whether a stored value is one core's encryption wrote.
     *
     * @param string $value The stored value.
     * @return bool
     */
    private static function is_encrypted(string $value): bool {
        return str_starts_with($value, \core\encryption::METHOD_SODIUM . ':');
    }
}
