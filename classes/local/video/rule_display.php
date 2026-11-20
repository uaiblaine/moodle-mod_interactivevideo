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
 * A rule's actual and expected values, as a person reads them in the current language.
 *
 * {@see evaluator::compare()} writes the values as English tokens (yes, no, unknown, any, none, "high 8-bit 4:2:0"), and
 * a verdict stores them so. This class never touches what is stored: it turns the tokens into display text where they
 * reach a person, the web services' verdict rows and the report's violations column.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class rule_display {
    /**
     * Display text for a rule's value.
     *
     * @param string $rule One of {@see rule_set::RULES}.
     * @param string $value The stored actual or expected value of the rule.
     * @param bool $expected Whether it is the expected side (a list of accepted values), not the value read.
     * @return string Plain text; a value of no known shape comes back as it was.
     */
    public static function value(string $rule, string $value, bool $expected): string {
        $words = self::word($value);
        if ($words !== null) {
            return $words;
        }
        return match ($rule) {
            'container' => self::labels($value, rule_set::CONTAINERS),
            'videocodec' => self::labels($value, rule_set::VIDEO_CODECS),
            'audiocodec' => self::labels($value, rule_set::AUDIO_CODECS),
            'videoformat' => $expected ? self::format_expected($value) : self::format_actual($value),
            default => $value,
        };
    }

    /**
     * The rules of a verdict with their values turned into display text; the verdict itself is not changed.
     *
     * @param array $rules The rule results, as {@see verdict} describes them.
     * @return array The same results, with actual and expected as display text.
     */
    public static function results(array $rules): array {
        return array_map(static function (array $result): array {
            $result['actual'] = self::value((string) $result['rule'], (string) $result['actual'], false);
            $result['expected'] = self::value((string) $result['rule'], (string) $result['expected'], true);
            return $result;
        }, $rules);
    }

    /**
     * The lang string of one of the evaluator's word tokens.
     *
     * @param string $value The value.
     * @return string|null The text, or null when the value is not one of the tokens.
     */
    private static function word(string $value): ?string {
        return match ($value) {
            'yes' => get_string('videovalue_yes', 'mod_interactivevideo'),
            'no' => get_string('videovalue_no', 'mod_interactivevideo'),
            'unknown' => get_string('videovalue_unknown', 'mod_interactivevideo'),
            'any' => get_string('videovalue_any', 'mod_interactivevideo'),
            'none' => get_string('videovalue_none', 'mod_interactivevideo'),
            default => null,
        };
    }

    /**
     * A comma-separated list of tokens as their labels, the rules form's vocabulary.
     *
     * @param string $value One token, or several separated by commas.
     * @param array $vocabulary Token => label.
     * @return string The labels separated by a comma and a space; a token outside the vocabulary stays as it is.
     */
    private static function labels(string $value, array $vocabulary): string {
        return implode(', ', array_map(
            fn(string $token): string => $vocabulary[$token] ?? $token,
            explode(',', $value)
        ));
    }

    /**
     * The format read from the file: "profile N-bit chroma", each part possibly "unknown".
     *
     * @param string $value The stored value.
     * @return string
     */
    private static function format_actual(string $value): string {
        // The profile can be several words ("high 4:2:2", "high 10" from the browser's codec string), so the bit
        // depth and the chroma are read from the end.
        $parts = explode(' ', $value);
        if (count($parts) < 3) {
            return $value;
        }
        $chroma = array_pop($parts);
        $bitdepth = array_pop($parts);
        $profile = implode(' ', $parts);
        if (!preg_match('/^(\d+)-bit$/', $bitdepth, $match) && $bitdepth !== 'unknown') {
            return $value;
        }
        if ($profile === 'unknown' && $bitdepth === 'unknown' && $chroma === 'unknown') {
            return self::word('unknown');
        }
        $profilelabel = $profile === 'unknown' ? self::word($profile)
            : (rule_set::PROFILES[$profile] ?? ucfirst($profile));
        $words = [$profilelabel];
        // A depth that could not be read is left out rather than spelled "unknown" mid-phrase.
        if (isset($match[1])) {
            $words[] = get_string('videovalue_bitdepth', 'mod_interactivevideo', $match[1]);
        }
        // A profile named after its chroma ("High 4:2:2") already says it.
        if ($chroma !== 'unknown' && !str_contains($profilelabel, $chroma)) {
            $words[] = $chroma;
        }
        return implode(' ', $words);
    }

    /**
     * The format a row accepts: "profiles up to N-bit chromas".
     *
     * @param string $value The stored value.
     * @return string
     */
    private static function format_expected(string $value): string {
        if (!preg_match('/^(.*) up to (\d+)-bit (.*)$/', $value, $match)) {
            return $value;
        }
        return get_string('videoformat_expected', 'mod_interactivevideo', (object) [
            'profiles' => self::labels($match[1], rule_set::PROFILES),
            'bitdepth' => $match[2],
            'chroma' => implode(', ', explode(',', $match[3])),
        ]);
    }
}
