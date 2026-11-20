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
 * The query behind the report of the activity videos outside the current standard (docs/video-upload-pipeline.md, 3.5).
 *
 * One row per file in an activity's mod_interactivevideo/video area that is not in the standard: its stored
 * verdict is a warning, a block or a reject, or it has no measurement (no interactivevideo_videoprobe row, or an
 * error row: a video uploaded before the pipeline, or restored, copied or imported). One query, driven from
 * {files} through its component and file area index, joined to the probe row on the content hash, the module,
 * the activity, the course and the uploader; paged by the caller. The query selects on the stored outcome, which
 * {@see reevaluation} keeps current, and also takes every measured row whose verdict is of another revision than the
 * rules in force, whatever its stored outcome: until the task reaches such a row, its verdict is evaluated on read
 * ({@see self::current_verdict()}) and the row is kept only when that verdict matches ({@see self::matches()}). So
 * what the report lists and shows is always the current rules' verdict; while stale rows exist, a page may hold fewer
 * rows than its size and the count is an upper bound, which the page says.
 *
 * "Acknowledged" means that an acknowledgement exists for these bytes in the activity's course or the activity, by
 * anyone and under any rules then in force; it does not mean that it covers the current verdict.
 *
 * The uploader is the file's user, with the name fields and the identity fields the viewer may see in the system
 * context ({@see \core_user\fields::for_identity()}); a file without a live user shows the file's author text.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class video_report {
    /** @var string The status of a file with no usable measurement. */
    const NOT_MEASURED = 'notmeasured';

    /** @var array The outcome filter's values, in the order the form offers them; '' is every status. */
    const FILTERS = [verdict::BLOCK, verdict::WARN, verdict::REJECT, self::NOT_MEASURED];

    /** @var \context The viewer's context: the system context. */
    private \context $context;

    /** @var int The course filter, 0 for every course. */
    private int $courseid;

    /** @var string The outcome filter, one of {@see self::FILTERS} or '' for all. */
    private string $outcome;

    /** @var \core_user\fields The uploader fields the viewer may see. */
    private \core_user\fields $userfields;

    /** @var rule_set The rules in force. */
    private rule_set $rules;

    /** @var int The size cap in force. */
    private int $maxbytes;

    /**
     * A report as one viewer sees it.
     *
     * @param \context $context The viewer's context (the system context).
     * @param int $courseid A course to restrict to, 0 for all.
     * @param string $outcome One of {@see self::FILTERS}, or '' for every status outside the standard.
     * @throws \coding_exception On an unknown outcome.
     */
    public function __construct(\context $context, int $courseid = 0, string $outcome = '') {
        if ($outcome !== '' && !in_array($outcome, self::FILTERS, true)) {
            throw new \coding_exception('Unknown video report outcome: ' . $outcome);
        }
        $this->context = $context;
        $this->courseid = $courseid;
        $this->outcome = $outcome;
        $this->userfields = \core_user\fields::for_identity($context)->with_name();
        $this->rules = rule_set::load();
        $this->maxbytes = upload_settings::max_bytes();
    }

    /**
     * The rules the report judges by.
     *
     * @return rule_set
     */
    public function rules(): rule_set {
        return $this->rules;
    }

    /**
     * The size cap the report judges by.
     *
     * @return int Bytes.
     */
    public function max_bytes(): int {
        return $this->maxbytes;
    }

    /**
     * Require the viewer: logged in, holding mod/interactivevideo:viewvideoreport in the system context.
     *
     * The page stands alone (videoreport.php): a plugin's settings.php, where its admin page is registered, is loaded
     * only for holders of moodle/site:config, so a manager holding the report capability alone reaches it from the
     * link on their profile ({@see \mod_interactivevideo_myprofile_navigation()}).
     *
     * @return \context_system
     * @throws \require_login_exception When not logged in.
     * @throws \required_capability_exception Without the capability.
     */
    public static function require_viewer(): \context_system {
        require_login(null, false);
        $context = \context_system::instance();
        require_capability('mod/interactivevideo:viewvideoreport', $context);
        return $context;
    }

    /**
     * The identity fields the viewer may see, in the order the site configures them.
     *
     * @return array Field names, as {@see \core_user\fields::get_identity_fields()} gives them.
     */
    public function identity_fields(): array {
        return \core_user\fields::get_identity_fields($this->context);
    }

    /**
     * The query, in the parts sql_table takes.
     *
     * @return array fields, from, where (strings) and params (array).
     */
    public function get_sql(): array {
        global $DB;
        $user = $this->userfields->get_sql('u', true, '', '', true);
        $ackcontexts = 'a.contextid = cctx.id OR a.contextid = ctx.id';
        $fields = "f.id AS fileid, f.contenthash, f.filesize, f.timecreated AS filetime, f.author AS fileauthor,
                   cm.id AS cmid, i.id AS instanceid, i.name AS activityname, c.id AS courseid, c.fullname AS coursename,
                   p.id AS probeid, p.outcome, p.verdict, p.measurements, p.rulesrevision, p.origin,
                   u.id AS uploaderid{$user->selects},
                   CASE WHEN EXISTS (SELECT 1 FROM {interactivevideo_videoack} a
                                      WHERE a.contenthash = f.contenthash AND ($ackcontexts)) THEN 1 ELSE 0 END AS acknowledged,
                   " . \context_helper::get_preload_record_columns_sql('ctx');
        $from = "{files} f
                 JOIN {context} ctx ON ctx.id = f.contextid AND ctx.contextlevel = :modulelevel
                 JOIN {course_modules} cm ON cm.id = ctx.instanceid AND cm.module = :moduleid
                 JOIN {interactivevideo} i ON i.id = cm.instance
                 JOIN {course} c ON c.id = cm.course
                 JOIN {context} cctx ON cctx.instanceid = c.id AND cctx.contextlevel = :courselevel
            LEFT JOIN {" . probe_store::TABLE . "} p ON p.contenthash = f.contenthash
            LEFT JOIN {user} u ON u.id = f.userid AND u.deleted = 0
                      {$user->joins}";
        $params = [
            'modulelevel' => CONTEXT_MODULE,
            'courselevel' => CONTEXT_COURSE,
            'moduleid' => (int) $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST),
            'component' => 'mod_interactivevideo',
            'filearea' => 'video',
            'dot' => '.',
        ] + $user->params;
        $where = 'f.component = :component AND f.filearea = :filearea AND f.filename <> :dot';

        $notmeasured = '(p.id IS NULL OR p.outcome IS NULL OR p.outcome = :errorout)';
        $params['errorout'] = probe_store::OUTCOME_ERROR;
        // A measured row of older rules is a candidate whatever it stored; matches() decides on read.
        $stale = '(p.rulesrevision <> :revision AND p.outcome IS NOT NULL AND p.outcome <> :staleerror)';
        if ($this->outcome === self::NOT_MEASURED) {
            $where .= " AND $notmeasured";
        } else if ($this->outcome !== '') {
            $where .= " AND (p.outcome = :outcome OR $stale)";
            $params += [
                'outcome' => $this->outcome,
                'revision' => $this->rules->revision,
                'staleerror' => probe_store::OUTCOME_ERROR,
            ];
        } else {
            [$insql, $inparams] = $DB->get_in_or_equal(
                [verdict::WARN, verdict::BLOCK, verdict::REJECT],
                SQL_PARAMS_NAMED,
                'outside'
            );
            $where .= " AND ($notmeasured OR p.outcome $insql OR $stale)";
            $params += $inparams + ['revision' => $this->rules->revision, 'staleerror' => probe_store::OUTCOME_ERROR];
        }
        if ($this->courseid > 0) {
            $where .= ' AND c.id = :courseid';
            $params['courseid'] = $this->courseid;
        }
        return ['fields' => $fields, 'from' => $from, 'where' => $where, 'params' => $params];
    }

    /**
     * How many rows the report may have: exact once no row is stale, an upper bound before.
     *
     * @return int
     */
    public function count(): int {
        global $DB;
        $sql = $this->get_sql();
        return $DB->count_records_sql("SELECT COUNT(1) FROM {$sql['from']} WHERE {$sql['where']}", $sql['params']);
    }

    /**
     * One page of rows, newest file first, without the candidates whose current verdict does not match.
     *
     * @param int $limitfrom The first candidate.
     * @param int $limitnum How many candidates; 0 for all.
     * @return array File id => row.
     */
    public function get_rows(int $limitfrom = 0, int $limitnum = 0): array {
        global $DB;
        $sql = $this->get_sql();
        $rows = $DB->get_records_sql(
            "SELECT {$sql['fields']} FROM {$sql['from']} WHERE {$sql['where']} ORDER BY f.timecreated DESC, f.id DESC",
            $sql['params'],
            $limitfrom,
            $limitnum
        );
        return array_filter($rows, fn(\stdClass $row): bool => $this->matches($row));
    }

    /**
     * Whether a candidate row belongs in the report under the rules in force and the status filter.
     *
     * @param \stdClass $row A row of the query.
     * @return bool
     */
    public function matches(\stdClass $row): bool {
        $status = self::status(self::current_verdict($row, $this->rules, $this->maxbytes));
        if ($this->outcome !== '') {
            return $status === $this->outcome;
        }
        return $status !== verdict::PASS;
    }

    /**
     * The verdict a row has under the rules in force: the stored one when it was computed under them, else
     * evaluated now from the stored measurement.
     *
     * @param \stdClass $row A row of {@see self::get_rows()}.
     * @param rule_set $rules The rules in force.
     * @param int $maxbytes The size cap.
     * @return verdict|null Null when the file has no usable measurement.
     */
    public static function current_verdict(\stdClass $row, rule_set $rules, int $maxbytes): ?verdict {
        if (empty($row->probeid) || $row->outcome === null || $row->outcome === probe_store::OUTCOME_ERROR) {
            return null;
        }
        if ((int) $row->rulesrevision === $rules->revision) {
            $values = json_decode((string) $row->verdict, true);
            if (is_array($values) && isset($values['outcome'])) {
                return new verdict($values);
            }
        }
        $values = json_decode((string) $row->measurements, true);
        return is_array($values) ? probe_store::verdict_for($values, $rules, $maxbytes) : null;
    }

    /**
     * The measured duration of a row's file.
     *
     * @param \stdClass $row A row of {@see self::get_rows()}.
     * @return float|null Seconds, or null without a measurement.
     */
    public static function duration(\stdClass $row): ?float {
        if (empty($row->probeid) || $row->outcome === probe_store::OUTCOME_ERROR) {
            return null;
        }
        $values = json_decode((string) $row->measurements, true);
        $duration = is_array($values) && empty($values[probe_store::UNREAD]) ? (float) ($values['duration'] ?? 0) : 0.0;
        return $duration > 0 ? $duration : null;
    }

    /**
     * A row's status: the current verdict's outcome, or not measured.
     *
     * @param verdict|null $verdict {@see self::current_verdict()} of the row.
     * @return string One of the verdict outcomes, or {@see self::NOT_MEASURED}.
     */
    public static function status(?verdict $verdict): string {
        return $verdict ? $verdict->outcome : self::NOT_MEASURED;
    }

    /**
     * How a row's bytes were made, in words: converted in the browser, or nothing when the uploader's browser did not
     * say (an upload sent as it was, a video measured from the activity).
     *
     * @param \stdClass $row A row of {@see self::get_rows()}.
     * @return string Plain text, possibly empty.
     */
    public static function origin_label(\stdClass $row): string {
        return ($row->origin ?? null) === probe_store::ORIGIN_BROWSER
            ? get_string('videoreport_origin_browser', 'mod_interactivevideo')
            : '';
    }

    /**
     * A status, in words.
     *
     * @param string $status One of the verdict outcomes, or {@see self::NOT_MEASURED}.
     * @return string
     */
    public static function status_label(string $status): string {
        return match ($status) {
            verdict::PASS => get_string('videoreport_status_pass', 'mod_interactivevideo'),
            verdict::WARN => get_string('videoreport_status_warn', 'mod_interactivevideo'),
            verdict::BLOCK => get_string('videoreport_status_block', 'mod_interactivevideo'),
            verdict::REJECT => get_string('videoreport_status_reject', 'mod_interactivevideo'),
            default => get_string('videoreport_status_notmeasured', 'mod_interactivevideo'),
        };
    }

    /**
     * The tone of a status label: the modifier of the status chip in templates/video_report_status.mustache.
     *
     * @param string $status One of the verdict outcomes, or {@see self::NOT_MEASURED}.
     * @return string success, warning, danger or neutral.
     */
    public static function status_tone(string $status): string {
        return match ($status) {
            verdict::PASS => 'success',
            verdict::WARN => 'warning',
            verdict::BLOCK, verdict::REJECT => 'danger',
            default => 'neutral',
        };
    }

    /**
     * What a row breaks, one line per failed rule that is on, or the hard limit a reject failed.
     *
     * @param verdict|null $verdict {@see self::current_verdict()} of the row.
     * @param bool $unreadable Whether the row is an error row: its file could not be read for measuring.
     * @return array Lines of plain text.
     */
    public static function violation_lines(?verdict $verdict, bool $unreadable = false): array {
        if (!$verdict) {
            return $unreadable ? [get_string('videoreport_unavailable', 'mod_interactivevideo')] : [];
        }
        $lines = [];
        if ($verdict->outcome === verdict::REJECT) {
            $lines[] = $verdict->reason === verdict::REASON_TOO_LARGE
                ? get_string('videoreport_toolarge', 'mod_interactivevideo', display_size($verdict->maxbytes))
                : get_string('videoreport_unreadable', 'mod_interactivevideo');
        }
        foreach (rule_display::results($verdict->rules) as $result) {
            if ($result['passed'] || $result['mode'] === rule_set::MODE_OFF) {
                continue;
            }
            $actual = (string) $result['actual'];
            $expected = (string) $result['expected'];
            if ($result['rule'] === 'bitrate') {
                $actual = get_string('videobitratekbps', 'mod_interactivevideo', $actual);
                $expected = get_string('videobitratekbps', 'mod_interactivevideo', $expected);
            }
            $lines[] = get_string('videoreport_rule', 'mod_interactivevideo', (object) [
                'rule' => rule_set::rule_label($result['rule']),
                'mode' => rule_set::mode_label($result['mode']),
                'actual' => $actual,
                'expected' => $expected,
            ]);
        }
        return $lines;
    }

    /**
     * The uploader's name for a row, as the viewer may see it, or the file's author text without a live user.
     *
     * @param \stdClass $row A row of {@see self::get_rows()}.
     * @return string Plain text.
     */
    public function uploader_name(\stdClass $row): string {
        if (!empty($row->uploaderid)) {
            return fullname($row, has_capability('moodle/site:viewfullnames', $this->context));
        }
        return (string) ($row->fileauthor ?? '');
    }

    /**
     * A duration as a clock: 1:02:03 or 4:05, or with tenths of a second, 4:05.3.
     *
     * @param float $seconds The duration.
     * @param bool $tenths Whether to show tenths of a second, where a difference of one second must be visible.
     * @return string
     */
    public static function clock(float $seconds, bool $tenths = false): string {
        $scale = $tenths ? 10 : 1;
        $units = (int) round($seconds * $scale);
        $total = intdiv($units, $scale);
        $hours = intdiv($total, 3600);
        $minutes = intdiv($total % 3600, 60);
        $secs = sprintf('%02d', $total % 60) . ($tenths ? '.' . ($units % $scale) : '');
        return $hours > 0 ? sprintf('%d:%02d:%s', $hours, $minutes, $secs) : sprintf('%d:%s', $minutes, $secs);
    }
}
