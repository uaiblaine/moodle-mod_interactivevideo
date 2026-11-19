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

/**
 * The one evaluator of the uploaded-video rules (docs/video-upload-pipeline.md, 3.3).
 *
 * The browser's measurements reach it through mod_interactivevideo_check_video, and the server's
 * through the finalisation that follows an upload; there is no second evaluator to keep in step.
 *
 * How a verdict is reached:
 *
 * 1. The rows are put in class order for this file: first the rows whose short side holds the file's,
 *    smallest first, then the others, largest first; within that, the same by frame rate. The first row
 *    in that order is the nearest one.
 * 2. A row fits when every rule that is on passes against it. The file is compared with the first row
 *    that fits, and with the nearest row when none does; that row's results are the verdict's.
 * 3. The outcome is block when a required rule failed, warn when only informative ones did, pass
 *    otherwise; then reject overrides it when a hard limit fails (larger than the size cap, or no
 *    readable video), which no mode turns off.
 *
 * A file without audio passes the two audio rules: there is nothing to play badly. A profile, bit depth or
 * chroma subsampling the measurer could not read is unknown, and the video format rule passes what it
 * cannot see, as the other rules pass what is absent. A frame rate passes
 * up to 1 % above the row's (29.97 and a variable 30.2 are 30). The estimated size is the duration at
 * the compared row's bitrate ceiling.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class evaluator {
    /** @var float How far above a row's frame rate a file may be and still pass, as a fraction. */
    const FPS_TOLERANCE = 0.01;

    /**
     * Decide on one measurement.
     *
     * @param measurement $measurement What was measured.
     * @param rule_set $rules The rules in force.
     * @param int $maxbytes The size cap, in bytes.
     * @return verdict
     */
    public static function evaluate(measurement $measurement, rule_set $rules, int $maxbytes): verdict {
        $order = self::class_order($measurement, $rules->rows);
        $compared = $order[0];
        foreach ($order as $index) {
            if (self::fits($measurement, $rules->rows[$index], $rules->modes)) {
                $compared = $index;
                break;
            }
        }
        $row = $rules->rows[$compared];
        $results = self::compare($measurement, $row, $rules->modes);

        $modesfailed = array_column(array_filter($results, fn(array $result): bool => !$result['passed']), 'mode');
        $outcome = verdict::PASS;
        if (in_array(rule_set::MODE_REQUIRED, $modesfailed, true)) {
            $outcome = verdict::BLOCK;
        } else if (in_array(rule_set::MODE_INFORMATIVE, $modesfailed, true)) {
            $outcome = verdict::WARN;
        }

        $reason = '';
        if (!$measurement->is_readable()) {
            $reason = verdict::REASON_UNREADABLE;
        } else if ($measurement->size > $maxbytes) {
            $reason = verdict::REASON_TOO_LARGE;
        }
        if ($reason !== '') {
            $outcome = verdict::REJECT;
        }

        return new verdict([
            'outcome' => $outcome,
            'reason' => $reason,
            'rules' => $results,
            'rowindex' => $compared,
            'rowname' => $row['name'],
            'estimatedbytes' => (int) round($row['maxbitrate'] * 1000 / 8 * $measurement->duration),
            'size' => $measurement->size,
            'maxbytes' => $maxbytes,
            'rulesrevision' => $rules->revision,
        ]);
    }

    /**
     * The row indexes in class order for this file (step 1 of the class docblock).
     *
     * @param measurement $measurement What was measured.
     * @param array $rows The rule set's rows.
     * @return array Row indexes, nearest first.
     */
    public static function class_order(measurement $measurement, array $rows): array {
        $short = $measurement->short_side();
        $fps = $measurement->fps;
        $key = function (array $row, int $index) use ($short, $fps): array {
            $holdsside = $row['maxshortside'] >= $short;
            $holdsfps = self::fps_within($fps, $row['maxfps']);
            return [
                $holdsside ? 0 : 1,
                $holdsside ? $row['maxshortside'] : -$row['maxshortside'],
                $holdsfps ? 0 : 1,
                $holdsfps ? $row['maxfps'] : -$row['maxfps'],
                $index,
            ];
        };
        $keys = [];
        foreach ($rows as $index => $row) {
            $keys[$index] = $key($row, $index);
        }
        uasort($keys, fn(array $a, array $b): int => $a <=> $b);
        return array_keys($keys);
    }

    /**
     * Whether a file fits a row: every rule that is on passes against it.
     *
     * @param measurement $measurement What was measured.
     * @param array $row One row of the rule set.
     * @param array $modes Rule name => mode.
     * @return bool
     */
    private static function fits(measurement $measurement, array $row, array $modes): bool {
        foreach (self::compare($measurement, $row, $modes) as $result) {
            if (!$result['passed'] && $result['mode'] !== rule_set::MODE_OFF) {
                return false;
            }
        }
        return true;
    }

    /**
     * Compare a file with one row, rule by rule.
     *
     * @param measurement $measurement What was measured.
     * @param array $row One row of the rule set.
     * @param array $modes Rule name => mode.
     * @return array The rule results, in the order of {@see rule_set::RULES}, as {@see verdict} describes them.
     */
    public static function compare(measurement $measurement, array $row, array $modes): array {
        $m = $measurement;
        $portrait = $m->displayheight > $m->displaywidth;
        $kbps = (int) round($m->totalbitrate / 1000);
        $indexfirst = $m->indexfirst === null ? 'unknown' : ($m->indexfirst ? 'yes' : 'no');

        $checks = [
            'container' => [in_array($m->container, $row['containers'], true), $m->container, implode(',', $row['containers'])],
            'videocodec' => [
                in_array($m->videocodec, $row['videocodecs'], true),
                $m->videocodec,
                implode(',', $row['videocodecs']),
            ],
            'audiocodec' => [
                !$m->has_audio() || in_array($m->audiocodec, $row['audiocodecs'], true),
                $m->has_audio() ? $m->audiocodec : 'none',
                implode(',', $row['audiocodecs']),
            ],
            'resolution' => [
                $m->short_side() <= $row['maxshortside'] && $m->long_side() <= $row['maxlongside'],
                $m->displaywidth . 'x' . $m->displayheight,
                $portrait ? $row['maxshortside'] . 'x' . $row['maxlongside'] : $row['maxlongside'] . 'x' . $row['maxshortside'],
            ],
            'framerate' => [self::fps_within($m->fps, $row['maxfps']), self::number($m->fps), (string) $row['maxfps']],
            'bitrate' => [$kbps <= $row['maxbitrate'], (string) $kbps, (string) $row['maxbitrate']],
            'indexfirst' => [!$row['indexfirst'] || $m->indexfirst === true, $indexfirst, $row['indexfirst'] ? 'yes' : 'any'],
            'audiochannels' => [
                !$m->has_audio() || $m->audiochannels <= $row['maxaudiochannels'],
                $m->has_audio() ? (string) $m->audiochannels : 'none',
                (string) $row['maxaudiochannels'],
            ],
            'videoformat' => [
                ($m->profile === '' || in_array($m->profile, $row['videoprofiles'], true))
                    && ($m->bitdepth === 0 || $m->bitdepth <= $row['maxbitdepth'])
                    && ($m->chroma === ''
                        || in_array(str_replace(':', '', $m->chroma), array_map('strval', $row['chromas']), true)),
                ($m->profile ?: 'unknown') . ' ' . ($m->bitdepth ? $m->bitdepth . '-bit' : 'unknown') . ' '
                    . ($m->chroma ?: 'unknown'),
                implode(',', $row['videoprofiles']) . ' up to ' . $row['maxbitdepth'] . '-bit '
                    . implode(',', array_map(fn(string $token): string => rule_set::CHROMAS[$token], $row['chromas'])),
            ],
        ];

        $results = [];
        foreach (rule_set::RULES as $rule) {
            [$passed, $actual, $expected] = $checks[$rule];
            $results[] = [
                'rule' => $rule,
                'mode' => $modes[$rule] ?? rule_set::MODE_OFF,
                'passed' => $passed,
                'actual' => $actual,
                'expected' => $expected,
            ];
        }
        return $results;
    }

    /**
     * Whether a frame rate is within a row's maximum, with the tolerance.
     *
     * @param float $fps The file's frame rate.
     * @param int $maxfps The row's maximum.
     * @return bool
     */
    private static function fps_within(float $fps, int $maxfps): bool {
        return $fps <= $maxfps * (1 + self::FPS_TOLERANCE);
    }

    /**
     * A number with at most two decimals and no trailing zeros ("29.97", "30").
     *
     * @param float $value The number.
     * @return string
     */
    private static function number(float $value): string {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
