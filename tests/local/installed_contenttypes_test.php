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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * One reading of the enabled content types: an unset or empty list means every installed type.
 *
 * The settings page used to fall back to every installed type while the editor, grading, the
 * module form, completion and the player exploded the raw value, so an admin who unticked every
 * type was told "25 of 25 enabled" and got no type anywhere else. mod_flexbook settled the same
 * split in favour of the settings page; these tests pin this module to the same reading.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(installed_contenttypes::class)]
final class installed_contenttypes_test extends \advanced_testcase {
    /**
     * Load the module's libraries.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        parent::setUpBeforeClass();
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/contenttype_list_probe.php');
    }

    /**
     * Write the setting, or remove it when null.
     *
     * @param string|null $value The stored list.
     * @return void
     */
    private function set_list(?string $value): void {
        if ($value === null) {
            unset_config('enablecontenttypes', 'mod_interactivevideo');
        } else {
            set_config('enablecontenttypes', $value, 'mod_interactivevideo');
        }
    }

    /**
     * The states that mean "nothing chosen": never written, and saved with every type unticked.
     *
     * @return array
     */
    public static function unchosen_provider(): array {
        return [
            'unset' => [null],
            'empty' => [''],
        ];
    }

    /**
     * An unset or empty list reads as every installed type.
     *
     * @param string|null $value The stored list.
     * @return void
     */
    #[DataProvider('unchosen_provider')]
    public function test_an_unchosen_list_reads_as_every_installed_type(?string $value): void {
        $this->resetAfterTest();
        $this->set_list($value);

        // The control: an empty installed list would make "every type" and "none" the same answer.
        $installed = installed_contenttypes::installed_components();
        $this->assertContains('ivplugin_richtext', $installed);

        $this->assertSame($installed, installed_contenttypes::get_enabled());
        $this->assertSame(implode(',', $installed), installed_contenttypes::get_default_enabled());
    }

    /**
     * The installed list names the same components the settings page lists.
     *
     * @return void
     */
    public function test_the_installed_list_matches_the_settings_rows(): void {
        $this->resetAfterTest();

        $rows = array_column(installed_contenttypes::get_all(), 'component');
        $installed = installed_contenttypes::installed_components();
        sort($rows);
        sort($installed);

        $this->assertSame($rows, $installed);
    }

    /**
     * Installing writes the whole list, so an add-on of the same run adds itself to it; a written list stays as it is.
     *
     * @return void
     */
    public function test_installing_writes_the_list_only_when_nothing_was_chosen(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/db/install.php');
        $this->resetAfterTest();

        $this->set_list('ivplugin_iframe');
        ob_start();
        xmldb_interactivevideo_install();
        ob_end_clean();
        $this->assertSame('ivplugin_iframe', get_config('mod_interactivevideo', 'enablecontenttypes'));

        $this->set_list(null);
        ob_start();
        xmldb_interactivevideo_install();
        ob_end_clean();
        $this->assertSame(
            installed_contenttypes::get_default_enabled(),
            get_config('mod_interactivevideo', 'enablecontenttypes')
        );
    }

    /**
     * A written list is used as written, trimmed and without blank entries.
     *
     * @return void
     */
    public function test_a_written_list_is_used_as_written(): void {
        $this->resetAfterTest();
        $this->set_list(' ivplugin_iframe , ,local_notinstalled');

        $this->assertSame(['ivplugin_iframe', 'local_notinstalled'], installed_contenttypes::get_enabled());
    }

    /**
     * The per-type classes the module, its form and completion look up follow the same reading.
     *
     * @param string|null $value The stored list.
     * @return void
     */
    #[DataProvider('unchosen_provider')]
    public function test_type_classes_are_found_when_nothing_was_chosen(?string $value): void {
        $this->resetAfterTest();

        // The control: a written list without the type leaves its class out.
        $this->set_list('ivplugin_iframe');
        $this->assertSame([], installed_contenttypes::get_enabled_classes('ivtestprobe'));
        $this->assertSame([], interactivevideo_get_subplugins('ivtestprobe'));

        $this->set_list($value);
        $this->assertSame(['ivplugin_richtext\\ivtestprobe'], installed_contenttypes::get_enabled_classes('ivtestprobe'));
        $this->assertSame(['ivplugin_richtext\\ivtestprobe'], interactivevideo_get_subplugins('ivtestprobe'));
    }

    /**
     * The editor's list and the grading rule offer the installed types when nothing was chosen.
     *
     * @param string|null $value The stored list.
     * @return void
     */
    #[DataProvider('unchosen_provider')]
    public function test_the_editor_and_grading_offer_every_type_when_nothing_was_chosen(?string $value): void {
        $this->resetAfterTest();

        // The control: richtext left out of a written list is left out of both.
        $this->set_list('ivplugin_iframe');
        $this->assertNotContains('richtext', \interactivevideo_util::get_enabled_type_names());
        $this->assertNotContains('richtext', array_column(\interactivevideo_util::get_all_activitytypes(), 'name'));

        $this->set_list($value);
        $this->assertContains('richtext', \interactivevideo_util::get_enabled_type_names());
        $this->assertContains('richtext', array_column(\interactivevideo_util::get_all_activitytypes(), 'name'));
    }

    /**
     * No code reads the stored setting except the one reader and the page that writes it.
     *
     * A new direct read would bring the split back: get_config() returns the raw value, and an
     * explode() of an empty one finds no type.
     *
     * @return void
     */
    public function test_only_the_reader_reads_the_stored_setting(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $allowed = ['classes/local/installed_contenttypes.php', 'settings.php'];
        $pattern = "/get_config\\(\\s*['\"]mod_interactivevideo['\"]\\s*,\\s*['\"]enablecontenttypes['\"]/";

        $readers = [];
        $scanned = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || str_starts_with($relative, 'tests/') || preg_match('~(^|/)\.~', $relative)) {
                continue;
            }
            $scanned++;
            if (preg_match($pattern, file_get_contents($file->getPathname()))) {
                $readers[] = $relative;
            }
        }
        sort($readers);

        // The control: the scan reached the tree, and the pattern finds the reader that must stay.
        $this->assertGreaterThan(50, $scanned);
        $this->assertContains('classes/local/installed_contenttypes.php', $readers);
        $this->assertSame([], array_values(array_diff($readers, $allowed)));
    }
}
