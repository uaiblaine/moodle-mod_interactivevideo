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

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Tests for the pass/fail feedback the interaction fragment now carries.
 *
 * The player used to fetch this string in a request of its own the moment a learner answered. It is
 * an author's text, stored on the interaction and the same for every attempt, so it is formatted
 * once when the interaction renders instead — which means this helper reads a column that most
 * content types use for something else entirely, and has to treat anything unexpected as "nothing
 * configured" rather than as an error.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'format_passfail_feedback')]
final class passfail_feedback_test extends \advanced_testcase {
    /**
     * A context to format against.
     *
     * @return int The context id.
     */
    private function contextid(): int {
        return (int) \context_course::instance($this->getDataGenerator()->create_course()->id)->id;
    }

    /**
     * Build the settings blob the content type stores in text1.
     *
     * @param array $overrides Keys to override on the default "both sides configured" shape.
     * @return string The JSON as the column holds it.
     */
    private function settings(array $overrides = []): string {
        return json_encode((object) array_merge([
            'showtextonpassing' => 1,
            'textonpassing' => ['text' => '<p>Well done</p>'],
            'showtextonfailed' => 1,
            'textonfailed' => ['text' => '<p>Try again</p>'],
        ], $overrides));
    }

    /**
     * Configured feedback is formatted, and only the side that was configured.
     *
     * @return void
     */
    public function test_configured_feedback_is_returned(): void {
        $this->resetAfterTest();
        $contextid = $this->contextid();

        $both = \interactivevideo_util::format_passfail_feedback($this->settings(), $contextid);
        $this->assertStringContainsString('Well done', $both['onpassing']);
        $this->assertStringContainsString('Try again', $both['onfailed']);

        // One side off leaves that side empty and does not disturb the other.
        $passingonly = \interactivevideo_util::format_passfail_feedback(
            $this->settings(['showtextonfailed' => 0]),
            $contextid
        );
        $this->assertStringContainsString('Well done', $passingonly['onpassing']);
        $this->assertSame('', $passingonly['onfailed']);
    }

    /**
     * The show flags are what decide it, not the presence of the text.
     *
     * An author can turn the feedback off without clearing what they wrote, so the text stays in the
     * column. Reading it out anyway would put a message on screen that the author had switched off.
     *
     * @return void
     */
    public function test_the_flags_decide_and_not_the_text(): void {
        $this->resetAfterTest();
        $contextid = $this->contextid();

        $off = \interactivevideo_util::format_passfail_feedback(
            $this->settings(['showtextonpassing' => 0, 'showtextonfailed' => 0]),
            $contextid
        );
        $this->assertSame('', $off['onpassing'], 'feedback the author switched off was formatted anyway');
        $this->assertSame('', $off['onfailed'], 'feedback the author switched off was formatted anyway');

        /* Control: the identical text with the flags on does come back, so the two assertions above
           mean "the flag was honoured" and not "this helper returns nothing". */
        $on = \interactivevideo_util::format_passfail_feedback($this->settings(), $contextid);
        $this->assertNotSame('', $on['onpassing']);
        $this->assertNotSame('', $on['onfailed']);
    }

    /**
     * A column holding something else is not an error, it is an interaction with no feedback.
     *
     * text1 is a general-purpose column: most content types store something entirely different in
     * it, and some store nothing. This runs on the render path of every content-bank interaction, so
     * anything it cannot read has to come back empty rather than throw.
     *
     * @return void
     */
    public function test_anything_unreadable_is_treated_as_no_feedback(): void {
        $this->resetAfterTest();
        $contextid = $this->contextid();

        $unreadable = [
            'empty string' => '',
            'not json' => 'a plain sentence an author typed',
            'json but a list' => json_encode([1, 2, 3]),
            'json but a scalar' => json_encode('just a string'),
            'right shape, no text' => $this->settings(['textonpassing' => [], 'textonfailed' => []]),
            'text is a string not an object' => json_encode((object) [
                'showtextonpassing' => 1,
                'textonpassing' => 'not the expected shape',
            ]),
            'null' => 'null',
        ];

        foreach ($unreadable as $label => $text1) {
            $feedback = \interactivevideo_util::format_passfail_feedback($text1, $contextid);
            $this->assertSame(['onpassing' => '', 'onfailed' => ''], $feedback, "{$label} was not treated as empty");
        }
    }
}
