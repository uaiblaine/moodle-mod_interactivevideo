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

namespace mod_interactivevideo\external;

use mod_interactivevideo\local\plugins_catalog;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The plugins catalog service's target check.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(get_plugins_catalog::class)]
final class get_plugins_catalog_test extends \advanced_testcase {
    /**
     * The flexbook catalog is refused as a parameter error on a site without mod_flexbook.
     *
     * @return void
     */
    public function test_the_flexbook_target_needs_mod_flexbook(): void {
        if (\core_component::get_component_directory('mod_flexbook')) {
            $this->markTestSkipped('mod_flexbook is installed');
        }
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->expectException(\invalid_parameter_exception::class);
        get_plugins_catalog::execute(plugins_catalog::TARGET_FLEXBOOK);
    }
}
