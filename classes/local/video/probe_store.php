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
 * The interactivevideo_videoprobe rows: what the server measured per content hash, and the verdict on it
 * (docs/video-upload-pipeline.md, 3.4 and 3.5).
 *
 * One row per content hash, shared by every file of those bytes in any area (an activity's video, a draft, a
 * flexbook item). The outcome is stored beside the verdict's JSON so the report filters on it in SQL; it is one of
 * the verdict's outcomes, or {@see self::OUTCOME_ERROR} for a file whose content could not be read for measuring,
 * which holds no measurement and is never re-evaluated ({@see reevaluation}). The writers are the finalisation of
 * an upload ({@see upload_finaliser}) and the measuring of existing videos ({@see video_measurer}); the rows go
 * when no file references their hash any more ({@see \mod_interactivevideo\task\cleanup_videoprobe}).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class probe_store {
    /** @var string The table. */
    const TABLE = 'interactivevideo_videoprobe';

    /** @var string Outcome of a row whose file could not be read: nothing was measured. */
    const OUTCOME_ERROR = 'error';

    /** @var string Key of the stored measurements of a file judged on its size alone: it was never read. */
    const UNREAD = 'unread';

    /** @var string Origin of bytes the uploading browser said it converted to the standard (P4). */
    const ORIGIN_BROWSER = 'browser';

    /**
     * Record a measurement and its verdict for a content hash, replacing an earlier row for it.
     *
     * @param string $contenthash The file's SHA-1.
     * @param measurement $measurement What was measured.
     * @param verdict $verdict The verdict.
     * @return void
     */
    public static function record(string $contenthash, measurement $measurement, verdict $verdict): void {
        self::write($contenthash, [
            'measurements' => json_encode($measurement->to_array()),
            'verdict' => json_encode($verdict->to_array()),
            'outcome' => $verdict->outcome,
            'rulesrevision' => $verdict->rulesrevision,
        ]);
    }

    /**
     * Record how a content hash's bytes were made, unless its row already says.
     *
     * The first origin recorded stays: the row is shared by every file of those bytes, and a later upload of the same
     * bytes that does not say how they were made tells nothing new. Only the report reads it; the browser's word is
     * never trusted for a decision. A hash without a row is left alone.
     *
     * @param string $contenthash The file's SHA-1.
     * @param string $origin One of the ORIGIN_ constants.
     * @return void
     */
    public static function record_origin(string $contenthash, string $origin): void {
        global $DB;
        $DB->set_field_select(
            self::TABLE,
            'origin',
            $origin,
            'contenthash = :contenthash AND origin IS NULL',
            ['contenthash' => $contenthash]
        );
    }

    /**
     * Record that a content hash could not be read for measuring, so a batch does not pick it again at once.
     *
     * Never replaces a measurement: a file read once is not unmeasured because a later read failed.
     *
     * @param string $contenthash The file's SHA-1.
     * @return void
     */
    public static function record_error(string $contenthash): void {
        global $DB;
        $existing = $DB->get_record(self::TABLE, ['contenthash' => $contenthash], 'id, outcome');
        if ($existing && $existing->outcome !== self::OUTCOME_ERROR) {
            return;
        }
        self::write($contenthash, [
            'measurements' => '{}',
            'verdict' => '{}',
            'outcome' => self::OUTCOME_ERROR,
            'rulesrevision' => 0,
        ]);
    }

    /**
     * Record a file larger than the size cap as rejected on its size alone, without reading it.
     *
     * The measurements hold the size and the {@see self::UNREAD} marker, so a re-evaluation judges the size again
     * and hands the file to the measuring once the cap lets it through ({@see self::verdict_for()}).
     *
     * @param string $contenthash The file's SHA-1.
     * @param int $size The file's size, from the file pool.
     * @param rule_set $rules The rules in force.
     * @param int $maxbytes The size cap.
     * @return void
     */
    public static function record_too_large(string $contenthash, int $size, rule_set $rules, int $maxbytes): void {
        $verdict = self::too_large($size, $rules, $maxbytes);
        self::write($contenthash, [
            'measurements' => json_encode([self::UNREAD => true, 'size' => $size]),
            'verdict' => json_encode($verdict->to_array()),
            'outcome' => $verdict->outcome,
            'rulesrevision' => $verdict->rulesrevision,
        ]);
    }

    /**
     * The verdict stored measurements have under the given rules, for the re-evaluation and the report alike.
     *
     * @param array $values The stored measurements, decoded.
     * @param rule_set $rules The rules in force.
     * @param int $maxbytes The size cap.
     * @return verdict|null Null when the file must be measured first: nothing usable is stored, or it was judged on
     *     its size alone and the cap now lets it through.
     */
    public static function verdict_for(array $values, rule_set $rules, int $maxbytes): ?verdict {
        if (!$values) {
            return null;
        }
        if (!empty($values[self::UNREAD])) {
            $size = (int) ($values['size'] ?? 0);
            return $size > $maxbytes ? self::too_large($size, $rules, $maxbytes) : null;
        }
        return evaluator::evaluate(measurement::from_array($values), $rules, $maxbytes);
    }

    /**
     * A reject for a file over the size cap, judged on its size alone.
     *
     * @param int $size The file's size.
     * @param rule_set $rules The rules in force.
     * @param int $maxbytes The size cap.
     * @return verdict
     */
    private static function too_large(int $size, rule_set $rules, int $maxbytes): verdict {
        return new verdict([
            'outcome' => verdict::REJECT,
            'reason' => verdict::REASON_TOO_LARGE,
            'rules' => [],
            'rowindex' => -1,
            'size' => $size,
            'maxbytes' => $maxbytes,
            'rulesrevision' => $rules->revision,
        ]);
    }

    /**
     * The stored measurement of a content hash, or null when it was never measured or could not be read.
     *
     * @param string $contenthash The file's SHA-1.
     * @return measurement|null
     */
    public static function measurement(string $contenthash): ?measurement {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['contenthash' => $contenthash], 'id, measurements, outcome');
        if (!$row || $row->outcome === self::OUTCOME_ERROR) {
            return null;
        }
        $values = json_decode((string) $row->measurements, true);
        return is_array($values) && $values && empty($values[self::UNREAD]) ? measurement::from_array($values) : null;
    }

    /**
     * Insert or update the row of a content hash.
     *
     * @param string $contenthash The file's SHA-1.
     * @param array $values measurements, verdict, outcome and rulesrevision.
     * @return void
     */
    private static function write(string $contenthash, array $values): void {
        global $DB;
        $now = time();
        $values['timemodified'] = $now;
        $existing = $DB->get_record(self::TABLE, ['contenthash' => $contenthash], 'id');
        if ($existing) {
            $DB->update_record(self::TABLE, (object) (['id' => $existing->id] + $values));
            return;
        }
        try {
            $DB->insert_record(self::TABLE, (object) (['contenthash' => $contenthash, 'timecreated' => $now] + $values));
        } catch (\dml_write_exception $e) {
            // Another writer recorded the same file meanwhile (the hash is unique); its row takes these values.
            $existing = $DB->get_record(self::TABLE, ['contenthash' => $contenthash], 'id', MUST_EXIST);
            $DB->update_record(self::TABLE, (object) (['id' => $existing->id] + $values));
        }
    }
}
