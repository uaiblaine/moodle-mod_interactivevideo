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

namespace mod_interactivevideo\local\watch;

/**
 * Lists of watched ranges: what a beat claims, and what the server keeps.
 *
 * A range is [start, end] in seconds of the video, start < end, rounded to a tenth of a second. A kept list is sorted
 * and merged (ranges that touch or overlap are one); a claim keeps the order the player sent, since the server's cap
 * takes from it in that order ({@see self::take()}). Nothing here trusts its input: a stored value is read as any
 * writer may have left it, and an element that does not read as two finite numbers is dropped.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ranges {
    /** @var float Two ranges closer than this are one. */
    private const EPSILON = 0.0001;

    /**
     * The ranges of a claim, in the order sent: each clipped to [0, length] and rounded; empty ones and those past
     * the first $max are left out.
     *
     * @param array $claimed List of arrays with start and end (the web service's shape) or of [start, end].
     * @param float $length The video's length in seconds, from the server.
     * @param int $max The most ranges read.
     * @return array List of [start, end].
     */
    public static function claim(array $claimed, float $length, int $max): array {
        $list = [];
        foreach (array_slice(array_values($claimed), 0, max(0, $max)) as $one) {
            $range = self::read_one($one, $length);
            if ($range !== null) {
                $list[] = $range;
            }
        }
        return $list;
    }

    /**
     * A kept list read from its JSON, as any writer may have left it: clipped to [0, length], sorted and merged.
     *
     * @param string|null $json The stored value.
     * @param float $length The video's length in seconds.
     * @return array List of [start, end].
     */
    public static function from_json(?string $json, float $length): array {
        $decoded = json_decode((string) $json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $list = [];
        foreach ($decoded as $one) {
            $range = self::read_one($one, $length);
            if ($range !== null) {
                $list[] = $range;
            }
        }
        return self::merge([], $list, PHP_INT_MAX);
    }

    /**
     * The JSON a list is stored as.
     *
     * @param array $ranges List of [start, end].
     * @return string
     */
    public static function to_json(array $ranges): string {
        return json_encode(array_map(fn($r) => [round($r[0], 1), round($r[1], 1)], array_values($ranges)));
    }

    /**
     * Take ranges from a claim, in order, until the budget is spent: the range that crosses it is cut there.
     *
     * @param array $claimed List of [start, end], as {@see self::claim()} returned it.
     * @param float $budget Seconds that may be credited.
     * @return array The ranges taken, the seconds taken and the seconds left out.
     */
    public static function take(array $claimed, float $budget): array {
        $taken = [];
        $seconds = 0.0;
        $left = max(0.0, $budget);
        $claimedseconds = self::length($claimed);
        foreach ($claimed as [$start, $end]) {
            if ($left <= self::EPSILON) {
                break;
            }
            // Floored, so rounding never credits beyond the budget.
            $end = min($end, floor(($start + $left) * 10 + 0.000001) / 10);
            if ($end - $start <= self::EPSILON) {
                break;
            }
            $taken[] = [$start, $end];
            $seconds += $end - $start;
            $left -= $end - $start;
        }
        return [$taken, round($seconds, 1), round(max(0.0, $claimedseconds - $seconds), 1)];
    }

    /**
     * The union of a kept list and new ranges, sorted and merged.
     *
     * A new range that would make the list longer than $cap intervals, by touching none of them, is left out; ranges
     * already kept are never dropped, so coverage only grows.
     *
     * @param array $kept List of [start, end], merged.
     * @param array $new List of [start, end].
     * @param int $cap The most intervals the list may hold.
     * @return array List of [start, end].
     */
    public static function merge(array $kept, array $new, int $cap): array {
        $list = array_values($kept);
        foreach ($new as $range) {
            $next = self::insert($list, $range);
            if (count($next) <= $cap || count($next) <= count($list)) {
                $list = $next;
            }
        }
        return $list;
    }

    /**
     * Seconds covered by a list, each range counted once as given.
     *
     * @param array $ranges List of [start, end].
     * @return float
     */
    public static function length(array $ranges): float {
        $total = 0.0;
        foreach ($ranges as [$start, $end]) {
            $total += $end - $start;
        }
        return round($total, 1);
    }

    /**
     * Seconds of a merged list that fall inside [from, to].
     *
     * @param array $ranges List of [start, end], merged.
     * @param float $from Start of the window.
     * @param float $to End of the window.
     * @return float
     */
    public static function covered(array $ranges, float $from, float $to): float {
        $total = 0.0;
        foreach ($ranges as [$start, $end]) {
            $total += max(0.0, min($end, $to) - max($start, $from));
        }
        return round($total, 1);
    }

    /**
     * One range read from a claim or a stored list, or null when it is not one.
     *
     * @param mixed $one An array with start and end, or a list of two numbers.
     * @param float $length The video's length in seconds.
     * @return array|null [start, end].
     */
    private static function read_one(mixed $one, float $length): ?array {
        if (!is_array($one)) {
            return null;
        }
        $start = $one['start'] ?? ($one[0] ?? null);
        $end = $one['end'] ?? ($one[1] ?? null);
        if (!is_int($start) && !is_float($start) || !is_int($end) && !is_float($end)) {
            return null;
        }
        if (!is_finite((float) $start) || !is_finite((float) $end)) {
            return null;
        }
        $start = round(max(0.0, (float) $start), 1);
        $end = round(min($length, (float) $end), 1);
        if ($end - $start <= self::EPSILON) {
            return null;
        }
        return [$start, $end];
    }

    /**
     * A merged list with one range added.
     *
     * @param array $list List of [start, end], sorted and merged.
     * @param array $range [start, end].
     * @return array
     */
    private static function insert(array $list, array $range): array {
        [$start, $end] = $range;
        $result = [];
        $placed = false;
        foreach ($list as [$a, $b]) {
            if ($b < $start - self::EPSILON) {
                $result[] = [$a, $b];
            } else if ($a > $end + self::EPSILON) {
                if (!$placed) {
                    $result[] = [$start, $end];
                    $placed = true;
                }
                $result[] = [$a, $b];
            } else {
                $start = min($start, $a);
                $end = max($end, $b);
            }
        }
        if (!$placed) {
            $result[] = [$start, $end];
        }
        return $result;
    }
}
