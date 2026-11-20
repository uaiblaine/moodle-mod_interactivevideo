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

/**
 * Makes pt_br a language of the test site, so a test can show the plugin's own lang/pt_br strings.
 *
 * Moodle forces a language only when it is installed (a langconfig.php in the dataroot's lang folder), and the CI
 * site has no pt_br language pack. The plugin's strings load from its own lang/pt_br either way; a key the plugin
 * lacks in pt_br falls back to English as in production. The dataroot is the test's own and is reset with it.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pt_br_language {
    /**
     * Install a minimal pt_br language and show it for the rest of the test.
     *
     * The caller runs resetAfterTest() first: it restores the forced language, and the dataroot is the test's.
     *
     * @return void
     */
    public static function activate(): void {
        global $CFG;
        $folder = $CFG->dataroot . '/lang/pt_br';
        check_dir_exists($folder);
        file_put_contents(
            $folder . '/langconfig.php',
            "<?php\n\$string['thislanguage'] = 'Português - Brasil';\n\$string['parentlanguage'] = '';\n"
        );
        get_string_manager()->reset_caches(true);
        force_current_language('pt_br');
    }
}
