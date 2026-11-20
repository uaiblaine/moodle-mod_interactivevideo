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

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/db/upgradelib.php');

/**
 * The upgrade that gives the acknowledgement text back to each viewer's language.
 *
 * The setting used to default to the English lang string, so installs stored that literal; the upgrade empties
 * the setting when it still holds exactly that, and keeps a text the administrator changed.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_reset_default_ack_message')]
final class upgrade_ack_message_test extends \advanced_testcase {
    /**
     * The stored English default is reset; the control is the customised text beside it.
     *
     * @return void
     */
    public function test_the_stored_english_default_is_reset(): void {
        $this->resetAfterTest();
        $default = get_string_manager()->get_string('videoackmessage_default', 'mod_interactivevideo', null, 'en');
        $this->assertNotSame('', $default);

        set_config('videoackmessage', $default, 'mod_interactivevideo');
        $this->assertTrue(interactivevideo_reset_default_ack_message());
        $this->assertSame('', get_config('mod_interactivevideo', 'videoackmessage'));
    }

    /**
     * Whatever else is stored stays: a customised text, one that differs by a word, and an empty value.
     *
     * @return void
     */
    public function test_a_customised_text_is_kept(): void {
        $this->resetAfterTest();
        $default = get_string_manager()->get_string('videoackmessage_default', 'mod_interactivevideo', null, 'en');

        foreach (['Our own wording', $default . ' Really.', ''] as $stored) {
            set_config('videoackmessage', $stored, 'mod_interactivevideo');
            $this->assertFalse(interactivevideo_reset_default_ack_message());
            $this->assertSame($stored, get_config('mod_interactivevideo', 'videoackmessage'));
        }
    }
}
