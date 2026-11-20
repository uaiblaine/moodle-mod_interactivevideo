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

namespace mod_interactivevideo\local\video;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/pt_br_language.php');

use mod_interactivevideo\tests\fixtures\pt_br_language;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A rule's values as a person reads them: the evaluator's English tokens become lang strings, stored data stays.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(rule_display::class)]
final class rule_display_test extends \advanced_testcase {
    /**
     * Show the pt_br strings.
     *
     * @return void
     */
    private function use_pt_br(): void {
        $this->resetAfterTest();
        pt_br_language::activate();
    }

    /**
     * Every token family in each language: rule, stored value, expected side, English text, pt_br text.
     *
     * @return array
     */
    public static function tokens(): array {
        return [
            'index first, no' => ['indexfirst', 'no', false, 'No', 'Não'],
            'index first, yes' => ['indexfirst', 'yes', false, 'Yes', 'Sim'],
            'index first, unknown' => ['indexfirst', 'unknown', false, 'Unknown', 'Desconhecido'],
            'index first required' => ['indexfirst', 'yes', true, 'Yes', 'Sim'],
            'index first any' => ['indexfirst', 'any', true, 'Any', 'Qualquer'],
            'no audio codec' => ['audiocodec', 'none', false, 'None', 'Nenhum'],
            'no audio channels' => ['audiochannels', 'none', false, 'None', 'Nenhum'],
            'container' => ['container', 'matroska', false, 'Matroska / WebM', 'Matroska / WebM'],
            'container list' => ['container', 'mp4,mov', true, 'MP4, QuickTime (MOV)', 'MP4, QuickTime (MOV)'],
            'video codec' => ['videocodec', 'h264', false, 'H.264 (AVC)', 'H.264 (AVC)'],
            'video codec list' => ['videocodec', 'h264,hevc', true, 'H.264 (AVC), H.265 (HEVC)', 'H.264 (AVC), H.265 (HEVC)'],
            'audio codec' => ['audiocodec', 'aac-lc', false, 'AAC-LC', 'AAC-LC'],
            'audio codec list' => ['audiocodec', 'aac-lc,aac-he,mp3', true, 'AAC-LC, HE-AAC, MP3', 'AAC-LC, HE-AAC, MP3'],
            'format read' => ['videoformat', 'high 8-bit 4:2:0', false, 'High 8-bit 4:2:0', 'High 8 bits 4:2:0'],
            'format unknown' => ['videoformat', 'unknown unknown unknown', false, 'Unknown', 'Desconhecido'],
            'format of a two-word profile, depth not read' => [
                'videoformat', 'high 4:2:2 unknown 4:2:2', false, 'High 4:2:2', 'High 4:2:2',
            ],
            'format of a two-word profile, depth read' => [
                'videoformat', 'high 10 10-bit 4:2:0', false, 'High 10 10-bit 4:2:0', 'High 10 10 bits 4:2:0',
            ],
            'format with only the depth unknown' => ['videoformat', 'main unknown 4:2:0', false, 'Main 4:2:0', 'Main 4:2:0'],
            'format expected' => [
                'videoformat', 'baseline,main,high up to 8-bit 4:2:0,4:2:2', true,
                'Baseline, Main, High up to 8-bit 4:2:0, 4:2:2', 'Baseline, Main, High até 8 bits 4:2:0, 4:2:2',
            ],
            'resolution untouched' => ['resolution', '1280x720', false, '1280x720', '1280x720'],
            'bitrate untouched' => ['bitrate', '9800', false, '9800', '9800'],
            'frame rate untouched' => ['framerate', '29.97', true, '29.97', '29.97'],
        ];
    }

    /**
     * Each token family reads in English.
     *
     * @param string $rule The rule.
     * @param string $value The stored value.
     * @param bool $expected Whether it is the expected side.
     * @param string $english The English text.
     * @return void
     */
    #[DataProvider('tokens')]
    public function test_values_in_english(string $rule, string $value, bool $expected, string $english): void {
        $this->resetAfterTest();
        $this->assertSame($english, rule_display::value($rule, $value, $expected));
    }

    /**
     * Each token family reads in Brazilian Portuguese.
     *
     * @param string $rule The rule.
     * @param string $value The stored value.
     * @param bool $expected Whether it is the expected side.
     * @param string $english The English text.
     * @param string $portuguese The pt_br text.
     * @return void
     */
    #[DataProvider('tokens')]
    public function test_values_in_portuguese(
        string $rule,
        string $value,
        bool $expected,
        string $english,
        string $portuguese
    ): void {
        $this->use_pt_br();
        $this->assertSame($portuguese, rule_display::value($rule, $value, $expected));
    }

    /**
     * A token outside the vocabularies, or a format of another shape, comes back as it was.
     *
     * @return void
     */
    public function test_an_unknown_value_stays(): void {
        $this->resetAfterTest();
        $this->assertSame('newcodec', rule_display::value('videocodec', 'newcodec', false));
        $this->assertSame('MP4, odd', rule_display::value('container', 'mp4,odd', true));
        $this->assertSame('something else', rule_display::value('videoformat', 'something else', false));
        $this->assertSame('something else', rule_display::value('videoformat', 'something else', true));
    }

    /**
     * The presentation never changes the verdict: the stored tokens stay English in every language.
     *
     * @return void
     */
    public function test_the_stored_verdict_is_unchanged(): void {
        $this->use_pt_br();
        $rules = [
            ['rule' => 'indexfirst', 'mode' => 'required', 'passed' => false, 'actual' => 'no', 'expected' => 'yes'],
            [
                'rule' => 'videoformat', 'mode' => 'required', 'passed' => false, 'actual' => 'high 8-bit 4:2:0',
                'expected' => 'baseline,main,high up to 8-bit 4:2:0',
            ],
        ];
        $verdict = new verdict(['outcome' => verdict::BLOCK, 'rules' => $rules]);

        $shown = rule_display::results($verdict->rules);
        $this->assertSame('Não', $shown[0]['actual']);
        $this->assertSame('Sim', $shown[0]['expected']);
        $this->assertSame($rules, $verdict->rules);
        $this->assertSame($rules, $verdict->to_array()['rules']);
        $this->assertSame($rules, (new verdict($verdict->to_array()))->rules);
    }
}
