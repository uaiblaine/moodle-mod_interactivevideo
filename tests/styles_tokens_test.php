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
 * The plugin's colour tokens in styles.css.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class styles_tokens_test extends \basic_testcase {
    /**
     * Every declaration of the primary token follows the theme's primary, in dark mode too.
     *
     * @return void
     */
    public function test_the_primary_token_follows_the_theme(): void {
        global $CFG;
        $css = file_get_contents($CFG->dirroot . '/mod/interactivevideo/styles.css');
        $this->assertGreaterThan(0, preg_match_all('/--ivprimary\s*:\s*([^;]+);/', $css, $matches));
        foreach ($matches[1] as $value) {
            $this->assertStringStartsWith('var(--bs-primary', trim($value));
        }
    }
}
