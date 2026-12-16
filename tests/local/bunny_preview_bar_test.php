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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/preview_bar_companion.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/preview_bar_older_companion.php');

/**
 * When the activity form draws its own play button and progress bar under a Bunny Stream video.
 *
 * The companion is stood in for by fixture classes, so the rule is tested where the companion is not installed too.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(bunnystream::class)]
final class bunny_preview_bar_test extends \advanced_testcase {
    /**
     * What the companion answers, and whether the form draws the bar.
     *
     * @return array
     */
    public static function answers(): array {
        return [
            'Bunny shows a play control' => [true, false],
            'Bunny shows no play control' => [false, true],
            'the companion cannot tell' => [null, true],
        ];
    }

    /**
     * Only a yes leaves the bar out.
     *
     * @param bool|null $answer The companion's answer.
     * @param bool $drawn Whether the bar is drawn.
     * @return void
     */
    #[DataProvider('answers')]
    public function test_only_a_play_control_of_bunnys_leaves_the_bar_out(?bool $answer, bool $drawn): void {
        \mod_interactivevideo\fixtures\preview_bar_companion::$answer = $answer;
        $this->assertSame(
            $drawn,
            bunnystream::preview_bar_needed(\mod_interactivevideo\fixtures\preview_bar_companion::class)
        );
    }

    public function test_an_older_companion_without_the_question_gets_the_bar(): void {
        $older = \mod_interactivevideo\fixtures\preview_bar_older_companion::class;
        $this->assertTrue(class_exists($older));
        $this->assertFalse(method_exists($older, 'player_shows_play'));
        $this->assertTrue(bunnystream::preview_bar_needed($older));
    }

    public function test_an_absent_companion_gets_the_bar(): void {
        $absent = '\mod_interactivevideo\fixtures\preview_bar_no_companion';
        $this->assertFalse(class_exists($absent));
        $this->assertTrue(bunnystream::preview_bar_needed($absent));
    }

    public function test_the_real_companion_is_the_one_asked_by_default(): void {
        $parameter = (new \ReflectionMethod(bunnystream::class, 'preview_bar_needed'))->getParameters()[0];
        $this->assertSame('\local_bunnystream\api', $parameter->getDefaultValue());
    }

    public function test_the_form_passes_the_answer_to_its_script(): void {
        global $CFG;
        $form = file_get_contents($CFG->dirroot . '/mod/interactivevideo/mod_form.php');
        $this->assertStringContainsString("in_array('bunnystream', \$videotypes) && ", $form);
        $this->assertStringContainsString(
            "js_call_amd('mod_interactivevideo/mod_form', 'init', [\$videotypes, \$previewbar]);",
            $form
        );
    }

    public function test_the_script_draws_the_bar_only_when_asked_to_and_only_for_bunny(): void {
        global $CFG;
        foreach (['src/mod_form.js'] as $file) {
            $script = file_get_contents($CFG->dirroot . '/mod/interactivevideo/amd/' . $file);
            $this->assertStringContainsString("if (player.type === 'bunnystream') {", $script);
            $this->assertStringContainsString(
                "if (typeof playcontrol === 'boolean' ? !playcontrol : previewbar) {",
                $script
            );
            $this->assertSame(1, substr_count($script, 'PreviewBar.attach('));
        }
    }

    public function test_the_players_own_answer_comes_before_the_pages(): void {
        global $CFG;
        $script = file_get_contents($CFG->dirroot . '/mod/interactivevideo/amd/src/mod_form.js');
        $this->assertStringContainsString(
            "const playcontrol = player.support ? player.support.playcontrol : undefined;",
            $script
        );
        $this->assertStringContainsString("if (typeof playcontrol === 'boolean' ? !playcontrol : previewbar) {", $script);
    }

    public function test_the_bar_is_operable_by_name_and_neither_submits_nor_dirties_the_form(): void {
        global $OUTPUT;
        $html = $OUTPUT->render_from_template('mod_interactivevideo/form_preview_bar', []);
        $this->assertMatchesRegularExpression('/<button type="button"[^>]*aria-label="Play"/', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*data-pause-label="Pause"/', $html);
        preg_match('/<input[^>]*>/', $html, $input);
        $this->assertStringContainsString('type="range"', $input[0]);
        $this->assertStringContainsString('aria-label="Move to another moment of the video"', $input[0]);
        $this->assertStringContainsString('data-formchangechecker-ignore-dirty', $input[0]);
        $this->assertStringNotContainsString(' name=', $input[0]);
    }
}
