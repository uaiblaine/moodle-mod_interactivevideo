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

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The player modal template, which launch.js renders with the page's decoded document.title.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class playermodal_template_test extends \advanced_testcase {
    /**
     * A quote in the title cannot end the iframe's title attribute.
     *
     * @return void
     */
    public function test_the_title_cannot_leave_its_attribute(): void {
        global $OUTPUT;
        $this->resetAfterTest();
        $title = 'Course x" onload="alert(1)';

        $html = $OUTPUT->render_from_template('mod_interactivevideo/playermodal', ['id' => 1, 'title' => $title]);

        $this->assertStringContainsString('title="Course x&quot; onload=&quot;alert(1)"', $html);
        $this->assertStringNotContainsString('onload="alert', $html);
    }
}
