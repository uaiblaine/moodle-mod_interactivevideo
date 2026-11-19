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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The evaluator's verdicts over the default rows, with the modes each case sets.
 *
 * Every case that expects a pass under rules that are on also has a twin below it that fails, so a pass
 * is never the evaluator ignoring the rule.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(evaluator::class)]
#[CoversClass(verdict::class)]
#[CoversClass(measurement::class)]
final class evaluator_test extends \advanced_testcase {
    /** @var int The size cap the cases are judged against: 1 GB. */
    private const MAXBYTES = 1073741824;

    /**
     * A 10-minute 720p30 H.264 + AAC-LC stereo MP4 with the index first, at 2000 kbps: in the standard.
     *
     * @param array $overrides Fields to change.
     * @return array Measurement values.
     */
    private static function base(array $overrides = []): array {
        return array_merge([
            'container' => 'mp4',
            'videocodec' => 'h264',
            'profile' => 'high',
            'level' => 3.1,
            'bitdepth' => 8,
            'chroma' => '4:2:0',
            'codedwidth' => 1280,
            'codedheight' => 720,
            'displaywidth' => 1280,
            'displayheight' => 720,
            'rotation' => 0,
            'fps' => 30,
            'duration' => 600,
            'size' => self::size_at(2000, 600),
            'audiocodec' => 'aac-lc',
            'audiochannels' => 2,
            'audiobitrate' => 96000,
            'indexfirst' => true,
        ], $overrides);
    }

    /**
     * The size of a file at an average bitrate.
     *
     * @param int $kbps Kilobits per second.
     * @param int $seconds Duration.
     * @return int Bytes.
     */
    private static function size_at(int $kbps, int $seconds): int {
        return (int) ($kbps * 1000 / 8 * $seconds);
    }

    /**
     * The default rows under the given modes.
     *
     * @param string $all The mode of every rule.
     * @param array $overrides Rule => mode for the rules that differ.
     * @return rule_set
     */
    private static function rules(string $all, array $overrides = []): rule_set {
        $values = rule_set::defaults()->to_array();
        $values['modes'] = array_merge(array_fill_keys(rule_set::RULES, $all), $overrides);
        return rule_set::from_array($values);
    }

    /**
     * Cases: the measurement, the modes, and the outcome, reject reason, failed rules and compared row expected.
     *
     * @return array Name => [measurement overrides, mode of every rule, mode overrides, outcome, reason, failed, row].
     */
    public static function cases(): array {
        $req = rule_set::MODE_REQUIRED;
        $info = rule_set::MODE_INFORMATIVE;
        $off = rule_set::MODE_OFF;
        $hevc4k = [
            'videocodec' => 'hevc', 'codedwidth' => 3840, 'codedheight' => 2160, 'displaywidth' => 3840,
            'displayheight' => 2160, 'duration' => 300, 'size' => self::size_at(17000, 300),
        ];
        return [
            // Pass.
            'in the standard, every rule required' => [[], $req, [], verdict::PASS, '', [], '720p30'],
            '720p60 fits the 720p60 row' => [
                ['fps' => 60, 'size' => self::size_at(3500, 600)], $req, [], verdict::PASS, '', [], '720p60',
            ],
            'portrait is the same class' => [
                ['displaywidth' => 720, 'displayheight' => 1280, 'rotation' => 90], $req, [], verdict::PASS, '', [], '720p30',
            ],
            'no audio passes both audio rules' => [
                ['audiocodec' => '', 'audiochannels' => 0, 'audiobitrate' => 0], $req, [], verdict::PASS, '', [], '720p30',
            ],
            'every rule off lets a 4K HEVC file through' => [$hevc4k, $off, [], verdict::PASS, '', [], '1080p30'],
            '29.97 and a variable 30.2 fps are 30' => [['fps' => 30.2], $req, [], verdict::PASS, '', [], '720p30'],
            'High, Main and Constrained Baseline 8-bit 4:2:0 pass the video format' => [
                ['profile' => 'Constrained Baseline'], $req, [], verdict::PASS, '', [], '720p30',
            ],
            'an unmeasured profile, bit depth and chroma pass the video format' => [
                ['profile' => '', 'bitdepth' => 0, 'chroma' => ''], $off, ['videoformat' => $req], verdict::PASS, '', [], '720p30',
            ],
            // Informative only.
            'a heavy 1080p30 under an informative bitrate' => [
                ['displaywidth' => 1920, 'displayheight' => 1080, 'size' => self::size_at(9800, 600)],
                $req,
                ['bitrate' => $info],
                verdict::WARN,
                '',
                ['bitrate'],
                '1080p30',
            ],
            'HEVC under an informative video codec' => [
                ['videocodec' => 'hevc'], $req, ['videocodec' => $info], verdict::WARN, '', ['videocodec'], '720p30',
            ],
            'surround sound under informative audio channels' => [
                ['audiochannels' => 6], $off, ['audiochannels' => $info], verdict::WARN, '', ['audiochannels'], '720p30',
            ],
            // Required.
            'a heavy 1080p30 under a required bitrate' => [
                ['displaywidth' => 1920, 'displayheight' => 1080, 'size' => self::size_at(9800, 600)],
                $off,
                ['bitrate' => $req],
                verdict::BLOCK,
                '',
                ['bitrate'],
                '1080p30',
            ],
            'mdat first under a required index rule' => [
                ['indexfirst' => false], $off, ['indexfirst' => $req], verdict::BLOCK, '', ['indexfirst'], '720p30',
            ],
            'an unknown index position under a required index rule' => [
                ['indexfirst' => null], $off, ['indexfirst' => $req], verdict::BLOCK, '', ['indexfirst'], '720p30',
            ],
            '61 fps under a required frame rate' => [
                ['fps' => 61], $off, ['framerate' => $req], verdict::BLOCK, '', ['framerate'], '720p60',
            ],
            'a 1440p file under a required resolution' => [
                ['displaywidth' => 2560, 'displayheight' => 1440], $off, ['resolution' => $req],
                verdict::BLOCK, '', ['resolution'], '1080p30',
            ],
            'MOV and Opus under required container and audio codec' => [
                ['container' => 'mov', 'audiocodec' => 'opus'], $off, ['container' => $req, 'audiocodec' => $req],
                verdict::BLOCK, '', ['container', 'audiocodec'], '720p30',
            ],
            'a 10-bit High file under a required video format' => [
                ['bitdepth' => 10], $off, ['videoformat' => $req], verdict::BLOCK, '', ['videoformat'], '720p30',
            ],
            'a 4:2:2 file under a required video format' => [
                ['chroma' => '4:2:2'], $off, ['videoformat' => $req], verdict::BLOCK, '', ['videoformat'], '720p30',
            ],
            'Main 10 under an informative video format' => [
                ['profile' => 'Main 10'], $off, ['videoformat' => $info], verdict::WARN, '', ['videoformat'], '720p30',
            ],
            'a required failure beside an informative one blocks' => [
                ['videocodec' => 'hevc', 'size' => self::size_at(9000, 600)], $off,
                ['videocodec' => $info, 'bitrate' => $req], verdict::BLOCK, '', ['videocodec', 'bitrate'], '720p30',
            ],
            // Hard limits.
            'larger than the cap with every rule off' => [
                ['size' => self::MAXBYTES + 1, 'duration' => 3600], $off, [], verdict::REJECT, verdict::REASON_TOO_LARGE, [],
                '720p30',
            ],
            'larger than the cap in the standard' => [
                ['size' => self::MAXBYTES + 1, 'duration' => 7200], $req, [], verdict::REJECT, verdict::REASON_TOO_LARGE, [],
                '720p30',
            ],
            'no video track' => [
                ['videocodec' => '', 'displaywidth' => 0, 'displayheight' => 0, 'codedwidth' => 0, 'codedheight' => 0],
                $off, [], verdict::REJECT, verdict::REASON_UNREADABLE, [], '720p30',
            ],
            'no duration' => [['duration' => 0], $off, [], verdict::REJECT, verdict::REASON_UNREADABLE, [], '720p30'],
        ];
    }

    /**
     * Each case gets its outcome, its reject reason, its failed rules and its compared row.
     *
     * @param array $overrides Measurement fields that differ from the base.
     * @param string $all The mode of every rule.
     * @param array $modes Rule => mode for the rules that differ.
     * @param string $outcome The outcome expected.
     * @param string $reason The reject reason expected.
     * @param array $failed The rules expected to fail while on.
     * @param string $row The name of the row expected to be compared with.
     * @return void
     */
    #[DataProvider('cases')]
    public function test_verdicts(
        array $overrides,
        string $all,
        array $modes,
        string $outcome,
        string $reason,
        array $failed,
        string $row
    ): void {
        $verdict = evaluator::evaluate(
            measurement::from_array(self::base($overrides)),
            self::rules($all, $modes),
            self::MAXBYTES
        );

        $this->assertSame($outcome, $verdict->outcome);
        $this->assertSame($reason, $verdict->reason);
        $this->assertSame($failed, array_column($verdict->violations(), 'rule'));
        $this->assertSame($row, $verdict->rowname);
        $this->assertSame(rule_set::RULES, array_column($verdict->rules, 'rule'));
    }

    /**
     * The measurement keeps the profile as a token: lower case, "constrained" dropped, any other suffix kept.
     *
     * @return void
     */
    public function test_the_profile_is_normalised(): void {
        foreach (
            [
                'Constrained Baseline' => 'baseline', 'Baseline' => 'baseline', 'Main' => 'main', 'High' => 'high',
                'Constrained High' => 'high', 'Main 10' => 'main 10', 'High 4:2:2' => 'high 4:2:2', '' => '',
            ] as $name => $token
        ) {
            $this->assertSame($token, measurement::from_array(self::base(['profile' => $name]))->profile, $name);
        }
    }

    /**
     * The video format rule reports what it saw and what the row allows; the control is the 8-bit 4:2:0 file.
     *
     * @return void
     */
    public function test_the_video_format_rule_reports_actual_and_expected(): void {
        $rules = self::rules(rule_set::MODE_REQUIRED);
        $pick = fn(array $overrides): array => array_values(array_filter(
            evaluator::evaluate(measurement::from_array(self::base($overrides)), $rules, self::MAXBYTES)->rules,
            fn(array $result): bool => $result['rule'] === 'videoformat'
        ))[0];

        $ok = $pick([]);
        $this->assertTrue($ok['passed']);
        $this->assertSame('high 8-bit 4:2:0', $ok['actual']);
        $this->assertSame('baseline,main,high up to 8-bit 4:2:0', $ok['expected']);

        $bad = $pick(['bitdepth' => 10, 'chroma' => '4:4:4']);
        $this->assertFalse($bad['passed']);
        $this->assertSame('high 10-bit 4:4:4', $bad['actual']);
    }

    /**
     * A rule that is off is still compared and reported, and decides nothing.
     *
     * The precondition is that the bitrate does fail: off is what keeps it out of the outcome.
     *
     * @return void
     */
    public function test_an_off_rule_is_reported_but_never_decides(): void {
        $measurement = measurement::from_array(self::base(['size' => self::size_at(9800, 600)]));

        $off = evaluator::evaluate($measurement, self::rules(rule_set::MODE_OFF), self::MAXBYTES);
        $bitrate = array_values(array_filter($off->rules, fn($result) => $result['rule'] === 'bitrate'))[0];
        $this->assertFalse($bitrate['passed']);
        $this->assertSame('9800', $bitrate['actual']);
        $this->assertSame('2700', $bitrate['expected']);
        $this->assertSame(verdict::PASS, $off->outcome);
        $this->assertSame([], $off->violations());

        $on = evaluator::evaluate(
            $measurement,
            self::rules(rule_set::MODE_OFF, ['bitrate' => rule_set::MODE_INFORMATIVE]),
            self::MAXBYTES
        );
        $this->assertSame(verdict::WARN, $on->outcome);
    }

    /**
     * The estimated size is the duration at the compared row's ceiling, and the revision is the rules'.
     *
     * @return void
     */
    public function test_estimated_size_and_revision(): void {
        $values = rule_set::defaults()->to_array();
        $values['revision'] = 7;
        $verdict = evaluator::evaluate(
            measurement::from_array(self::base(['displaywidth' => 1920, 'displayheight' => 1080, 'duration' => 3600])),
            rule_set::from_array($values),
            self::MAXBYTES
        );

        $this->assertSame('1080p30', $verdict->rowname);
        $this->assertSame(4700 * 125 * 3600, $verdict->estimatedbytes);
        $this->assertSame(7, $verdict->rulesrevision);
    }

    /**
     * When the nearest row does not fit, a row further in class order that does is compared with.
     *
     * The control is the nearest row: a 720p30 HEVC file is nearest to 720p30, which takes H.264 only.
     *
     * @return void
     */
    public function test_a_further_row_that_fits_wins_over_the_nearest(): void {
        $values = rule_set::defaults()->to_array();
        $values['modes'] = array_fill_keys(rule_set::RULES, rule_set::MODE_REQUIRED);
        $values['rows'][] = array_merge($values['rows'][3], ['name' => 'HEVC 1080', 'videocodecs' => ['hevc']]);
        $rules = rule_set::from_array($values);
        $measurement = measurement::from_array(self::base(['videocodec' => 'hevc']));

        $this->assertSame('720p30', $rules->rows[evaluator::class_order($measurement, $rules->rows)[0]]['name']);
        $verdict = evaluator::evaluate($measurement, $rules, self::MAXBYTES);
        $this->assertSame(verdict::PASS, $verdict->outcome);
        $this->assertSame('HEVC 1080', $verdict->rowname);
    }

    /**
     * Class order: the smallest row holding the short side and frame rate first; above every row, the largest.
     *
     * @return void
     */
    public function test_class_order(): void {
        $rows = rule_set::defaults()->rows;
        $name = fn(array $overrides): string => $rows[evaluator::class_order(
            measurement::from_array(self::base($overrides)),
            $rows
        )[0]]['name'];

        $this->assertSame('720p30', $name([]));
        $this->assertSame('720p60', $name(['fps' => 50]));
        $this->assertSame('1080p30', $name(['displaywidth' => 1920, 'displayheight' => 1080]));
        $this->assertSame('1080p60', $name(['displaywidth' => 1080, 'displayheight' => 1920, 'fps' => 60]));
        $this->assertSame('1080p30', $name(['displaywidth' => 3840, 'displayheight' => 2160]));
        $this->assertSame('1080p60', $name(['displaywidth' => 3840, 'displayheight' => 2160, 'fps' => 120]));
        $this->assertSame('720p30', $name(['displaywidth' => 640, 'displayheight' => 360, 'fps' => 24]));
    }

    /**
     * Who needs to acknowledge: anyone on a warning, only a bypasser on a block, nobody on a pass or reject.
     *
     * @return void
     */
    public function test_needs_acknowledgement(): void {
        $make = fn(string $outcome): verdict => new verdict(['outcome' => $outcome]);

        $this->assertTrue($make(verdict::WARN)->needs_acknowledgement(false));
        $this->assertTrue($make(verdict::BLOCK)->needs_acknowledgement(true));
        $this->assertFalse($make(verdict::BLOCK)->needs_acknowledgement(false));
        $this->assertFalse($make(verdict::PASS)->needs_acknowledgement(true));
        $this->assertFalse($make(verdict::REJECT)->needs_acknowledgement(true));
    }

    /**
     * The total bitrate is derived from size and duration, never taken from the measurer.
     *
     * @return void
     */
    public function test_total_bitrate_is_derived(): void {
        $measurement = measurement::from_array(self::base(['totalbitrate' => 1]));

        $this->assertSame(2000000, $measurement->totalbitrate);
        $this->assertSame(0, measurement::from_array(self::base(['duration' => 0]))->totalbitrate);
    }
}
