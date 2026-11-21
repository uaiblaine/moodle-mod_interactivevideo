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
 * What the evaluator decided about one measurement under one rule set ({@see evaluator::evaluate()}).
 *
 * Each rule result is an array: rule (one of {@see rule_set::RULES}), mode (its mode then), passed
 * (bool), actual and expected (the values compared, as short strings: "1280x720", "2700" in kbps,
 * "h264", "yes"/"no"/"unknown"/"any", "none" without audio). A rule that is off is still compared, so
 * the page can show the value read, but it never decides the outcome.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class verdict {
    /** @var string Every rule that is on passes. */
    const PASS = 'pass';

    /** @var string Only informative rules fail: the user may go on after an acknowledgement. */
    const WARN = 'warn';

    /** @var string A required rule fails: only a holder of mod/interactivevideo:bypassvideorules may go on. */
    const BLOCK = 'block';

    /** @var string A hard limit fails (the size cap, or no readable video): nobody may go on. */
    const REJECT = 'reject';

    /** @var string Reject reason: the file is larger than videomaxbytes. */
    const REASON_TOO_LARGE = 'toolarge';

    /** @var string Reject reason: no video track with a size and a duration was read. */
    const REASON_UNREADABLE = 'unreadable';

    /**
     * @var string Reason of a pass, or of a warning that is information only: the server has no ffprobe
     *     ({@see ffprobe_status}), so no rule was enforced on what it cannot measure. The size cap, read from the file
     *     itself, still is.
     */
    const REASON_UNCHECKED = 'unchecked';

    /** @var string One of PASS, WARN, BLOCK, REJECT. */
    public readonly string $outcome;

    /** @var string Why a REJECT was given, one of the REASON_ constants; REASON_UNCHECKED on a pass; empty otherwise. */
    public readonly string $reason;

    /** @var array The rule results, one per rule of {@see rule_set::RULES}, in that order. */
    public readonly array $rules;

    /** @var int Index in the rule set of the row the file was compared with, -1 when none was. */
    public readonly int $rowindex;

    /** @var string The name of that row, empty when none. */
    public readonly string $rowname;

    /** @var int The size the video would have at that row's bitrate ceiling, in bytes; 0 when no row. */
    public readonly int $estimatedbytes;

    /** @var int The size the file has, in bytes. */
    public readonly int $size;

    /** @var int The size cap it was judged against, in bytes. */
    public readonly int $maxbytes;

    /** @var int The rule set revision the verdict was computed under. */
    public readonly int $rulesrevision;

    /**
     * Build a verdict; {@see evaluator::evaluate()} does.
     *
     * @param array $values outcome, reason, rules, rowindex, rowname, estimatedbytes, size, maxbytes, rulesrevision.
     */
    public function __construct(array $values) {
        $this->outcome = (string) $values['outcome'];
        $this->reason = (string) ($values['reason'] ?? '');
        $this->rules = array_values((array) ($values['rules'] ?? []));
        $this->rowindex = (int) ($values['rowindex'] ?? -1);
        $this->rowname = (string) ($values['rowname'] ?? '');
        $this->estimatedbytes = (int) ($values['estimatedbytes'] ?? 0);
        $this->size = (int) ($values['size'] ?? 0);
        $this->maxbytes = (int) ($values['maxbytes'] ?? 0);
        $this->rulesrevision = (int) ($values['rulesrevision'] ?? 0);
    }

    /**
     * The verdict of a file the server could not measure because it has no ffprobe: a reject over the size cap, which the
     * file's own size decides, else a pass "not checked" with no rule results, which needs no acknowledgement.
     *
     * @param int $size The file's size, in bytes.
     * @param int $maxbytes The size cap.
     * @param int $rulesrevision The rules revision in force.
     * @return self
     */
    public static function unchecked(int $size, int $maxbytes, int $rulesrevision): self {
        return new self([
            'outcome' => $size > $maxbytes ? self::REJECT : self::PASS,
            'reason' => $size > $maxbytes ? self::REASON_TOO_LARGE : self::REASON_UNCHECKED,
            'size' => $size,
            'maxbytes' => $maxbytes,
            'rulesrevision' => $rulesrevision,
        ]);
    }

    /**
     * This verdict as the browser's check shows it while the server has no ffprobe: the rules still compared and shown,
     * each that is on as informative only. The outcome is a warning when a rule that is on failed, so the page shows the
     * file as outside the standard, else a pass; the reason is "not checked" either way, and that reason needs no
     * acknowledgement ({@see self::needs_acknowledgement()}), since nothing the browser measured may block alone. A reject
     * for the size cap stays: the finalisation applies the same cap to the file's own size.
     *
     * @return self
     */
    public function informative(): self {
        if ($this->outcome === self::REJECT && $this->reason === self::REASON_TOO_LARGE) {
            return $this;
        }
        $values = $this->to_array();
        $failed = false;
        foreach ($values['rules'] as $i => $result) {
            if ($result['mode'] !== rule_set::MODE_OFF) {
                $values['rules'][$i]['mode'] = rule_set::MODE_INFORMATIVE;
                $failed = $failed || !$result['passed'];
            }
        }
        $values['outcome'] = $failed ? self::WARN : self::PASS;
        $values['reason'] = self::REASON_UNCHECKED;
        return new self($values);
    }

    /**
     * The verdict as an array, for JSON storage and the web service.
     *
     * @return array
     */
    public function to_array(): array {
        return [
            'outcome' => $this->outcome,
            'reason' => $this->reason,
            'rules' => $this->rules,
            'rowindex' => $this->rowindex,
            'rowname' => $this->rowname,
            'estimatedbytes' => $this->estimatedbytes,
            'size' => $this->size,
            'maxbytes' => $this->maxbytes,
            'rulesrevision' => $this->rulesrevision,
        ];
    }

    /**
     * The rules that failed while on, with the mode each had: what an acknowledgement records.
     *
     * @return array Each an array of rule and mode.
     */
    public function violations(): array {
        $violations = [];
        foreach ($this->rules as $result) {
            if (!$result['passed'] && $result['mode'] !== rule_set::MODE_OFF) {
                $violations[] = ['rule' => $result['rule'], 'mode' => $result['mode']];
            }
        }
        return $violations;
    }

    /**
     * Whether going on with this file needs the user to acknowledge the warning.
     *
     * A warning always does; a block does for a user who may bypass it, since nobody else may go on; a
     * pass and a reject never do. Neither does an "unchecked" verdict ({@see self::REASON_UNCHECKED}), whatever its outcome:
     * the server could not measure the file, so there is nothing to acknowledge.
     *
     * @param bool $canbypass Whether the user holds mod/interactivevideo:bypassvideorules where the video goes.
     * @return bool
     */
    public function needs_acknowledgement(bool $canbypass): bool {
        if ($this->reason === self::REASON_UNCHECKED) {
            return false;
        }
        return $this->outcome === self::WARN || ($this->outcome === self::BLOCK && $canbypass);
    }
}
