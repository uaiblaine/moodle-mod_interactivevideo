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

/**
 * The report's export, built on the server.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * The report's export, built on the server from the whole population rather than from the rows a browser holds.
 *
 * The rows come in keyset chunks through get_records_sql(), never from a recordset: on PostgreSQL a
 * recordset is a cursor WITH HOLD whose whole result the backend materialises at commit, and under
 * pgbouncer in transaction mode (fetchbuffersize 0) it is the whole result in libpq memory, outside
 * memory_limit. Each chunk is a short statement that a read replica can serve. Up to
 * reportexportsyncmax rows the file streams in the request; above it the export_report ad hoc task
 * writes it to the reportexport file area of the module, for the requester alone, for a day.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_export {
    /** @var int The synchronous limit while the reportexportsyncmax setting has never been saved. */
    const DEFAULT_SYNC_MAX = 25000;

    /** @var int Rows per keyset chunk. */
    const CHUNK_SIZE = 5000;

    /** @var array The dataformats offered. JSON and HTML are not: the JSON writer's heap grows with the rows. */
    const FORMATS = ['csv', 'excel'];

    /** @var string The file area a background export is written to. */
    const FILEAREA = 'reportexport';

    /** @var int How long a background export is kept and served, in seconds. */
    const RETENTION = DAYSECS;

    /** @var \stdClass|\cm_info The course module of the activity. */
    protected $cm;

    /** @var \context_module The module context. */
    protected $context;

    /** @var int The group exported, 0 for all participants. */
    protected $groupid;

    /** @var int Rows per keyset chunk. */
    protected $chunksize;

    /** @var \stdClass The interactivevideo record. */
    protected $instance;

    /** @var array Identity columns: field name => header. */
    protected $identity = [];

    /** @var array Custom profile fields among the identity columns: field name => profile_field_base. */
    protected $profilefields = [];

    /** @var array Interaction columns: item id => header. */
    protected $items = [];

    /** @var int The number of outcomes, 0 when the outcome column is off. */
    protected $outcometotal = 0;

    /** @var array The outcome ratings by user id, from outcome_mapping::report_ratings(). */
    protected $outcomeratings = [];

    /**
     * Prepare the export of one activity's report.
     *
     * The caller has authorised the viewer and resolved the group through
     * {@see \interactivevideo_util::resolve_report_group()}; nothing here checks either.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @param \context_module $context Its module context.
     * @param int $groupid The group to export, 0 for all participants.
     * @param int $chunksize Rows per keyset chunk.
     */
    public function __construct($cm, \context_module $context, int $groupid, int $chunksize = self::CHUNK_SIZE) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/profile/lib.php');

        $this->cm = $cm;
        $this->context = $context;
        $this->groupid = $groupid;
        $this->chunksize = max(1, $chunksize);
        $this->instance = $DB->get_record('interactivevideo', ['id' => $cm->instance], '*', MUST_EXIST);

        $this->load_identity();
        $this->load_items();
        $this->load_outcomes();
    }

    /**
     * The identity columns, as the report table's header lists them.
     *
     * Mirrors report_helper::get_identity_fields() for the headers and
     * {@see \interactivevideo_util::get_report_data_by_group()} for the profile field objects.
     *
     * @return void
     */
    protected function load_identity(): void {
        global $CFG, $DB;

        $fields = array_filter(array_map(
            fn($field) => strtolower(trim($field)),
            explode(',', (string) get_config('mod_interactivevideo', 'reportfields'))
        ));
        $shortnames = [];
        foreach ($fields as $field) {
            $this->identity[$field] = strpos($field, 'profile_field_') === 0
                ? \core_user\fields::get_display_name($field)
                : get_string($field);
            if (strpos($field, 'profile_field_') === 0) {
                $shortnames[$field] = substr($field, strlen('profile_field_'));
            }
        }
        if (!$shortnames) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values($shortnames), SQL_PARAMS_NAMED, 'pf');
        $metadata = $DB->get_records_select('user_info_field', "shortname $insql", $params, '', 'id, shortname, datatype');
        foreach ($metadata as $field) {
            $name = 'profile_field_' . strtolower($field->shortname);
            if (!isset($shortnames[$name])) {
                continue;
            }
            require_once($CFG->dirroot . '/user/profile/field/' . $field->datatype . '/field.class.php');
            $classname = 'profile_field_' . $field->datatype;
            $this->profilefields[$name] = new $classname($field->id);
        }
    }

    /**
     * The interaction columns, as the report table shows them.
     *
     * @return void
     */
    protected function load_items(): void {
        $report = \mod_interactivevideo\report_helper::get_standard_report_items(
            'mod_interactivevideo',
            $this->instance,
            '\\interactivevideo_util',
            $this->context,
            $this->cm
        );
        foreach ($report['items'] as $item) {
            $this->items[(int) $item['id']] = format_string(
                $item['title'],
                true,
                ['context' => $this->context, 'escape' => false]
            );
        }
    }

    /**
     * The outcome column, when the activity's report shows one.
     *
     * @return void
     */
    protected function load_outcomes(): void {
        $options = json_decode((string) $this->instance->displayoptions, true);
        if (empty($options['showoutcomesonreport'])) {
            return;
        }
        $definitions = outcome_mapping::report_definitions('interactivevideo', (int) $this->instance->id, $this->context);
        if (!$definitions) {
            return;
        }
        $this->outcometotal = count(outcome_mapping::get_outcome_grade_items('interactivevideo', (int) $this->instance->id));
        $this->outcomeratings = $this->outcometotal > 0
            ? outcome_mapping::report_ratings('interactivevideo', (int) $this->instance->id)
            : [];
    }

    /**
     * The largest export that streams in the request, 0 for no limit.
     *
     * @return int
     */
    public static function sync_max(): int {
        $value = get_config('mod_interactivevideo', 'reportexportsyncmax');
        if ($value === false || trim((string) $value) === '') {
            return self::DEFAULT_SYNC_MAX;
        }
        return max(0, (int) $value);
    }

    /**
     * Whether an export of this population goes to the background task.
     *
     * @param int $courseid The course of the activity.
     * @param int $groupid The group exported, 0 for all participants.
     * @return bool
     */
    public static function runs_in_background(int $courseid, int $groupid): bool {
        $max = self::sync_max();
        return $max > 0 && report_population::count($courseid, $groupid) > $max;
    }

    /**
     * The offered formats whose dataformat plugin is enabled on this site.
     *
     * @return array Format names, in the order of {@see self::FORMATS}.
     */
    public static function available_formats(): array {
        $enabled = \core_plugin_manager::instance()->get_enabled_plugins('dataformat') ?: [];
        return array_values(array_filter(self::FORMATS, fn($format) => isset($enabled[$format])));
    }

    /**
     * Refuse a format that is not offered.
     *
     * @param string $format The requested format.
     * @return string The format.
     * @throws \moodle_exception invalidparameter when it is not one of the available formats.
     */
    public static function require_format(string $format): string {
        if (!in_array($format, self::available_formats(), true)) {
            throw new \moodle_exception('invalidparameter', 'debug', '', null, 'format');
        }
        return $format;
    }

    /**
     * The export controls on the report page.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @param int $groupid The group the report shows.
     * @param bool $paged Whether the table pages on the server, its population being above reportmaxlearners.
     * @return array The context of the reportexport template.
     */
    public static function template_context($cm, int $groupid, bool $paged): array {
        $formats = array_map(fn($format) => [
            'value' => $format,
            'label' => get_string('dataformat', 'dataformat_' . $format),
        ], self::available_formats());
        return [
            'actionurl' => (new \moodle_url('/mod/interactivevideo/report_export.php'))->out(false),
            'cmid' => (int) $cm->id,
            'groupid' => $groupid,
            'sesskey' => sesskey(),
            'formats' => $formats,
            'hasformats' => !empty($formats),
            'paged' => $paged,
            'maxlearners' => report_population::max_learners(),
        ];
    }

    /**
     * The header row.
     *
     * @return array
     */
    public function get_columns(): array {
        $columns = [
            'id' => get_string('id', 'mod_interactivevideo'),
            'firstname' => get_string('firstname'),
            'lastname' => get_string('lastname'),
        ];
        foreach ($this->identity as $field => $label) {
            $columns['identity_' . $field] = $label;
        }
        $columns['timecreated'] = get_string('timestarted', 'mod_interactivevideo');
        $columns['timecompleted'] = get_string('timecompleted', 'mod_interactivevideo');
        $columns['completionpercentage'] = get_string('completionpercentage', 'mod_interactivevideo');
        $columns['xp'] = get_string('xp', 'mod_interactivevideo');
        if ($this->outcometotal > 0) {
            $columns['outcomes'] = get_string('outcomes', 'grades');
        }
        foreach ($this->items as $itemid => $title) {
            $columns['item_' . $itemid] = $title;
        }
        // Every format: core writes the header row without the formula escape it gives the data rows.
        return array_map(fn($header) => \core\dataformat::escape_spreadsheet_formula($header), $columns);
    }

    /**
     * One chunk's statement, taken after the previous chunk's last key.
     *
     * The population and the columns are those of {@see \interactivevideo_util::get_report_data_by_group()},
     * which this inlines: the users holding a gradebook role in the course context, narrowed to a
     * group's members. The order is (lastname, firstname, id) in the database's own collation, and the
     * key comparison uses the same collation, so chunks neither overlap nor skip on either family.
     *
     * @param \stdClass|null $after The last row of the previous chunk, null for the first chunk.
     * @return array|null [string $sql, array $params], or null when there is no population.
     */
    protected function chunk_sql(?\stdClass $after): ?array {
        global $DB;

        $roles = get_config('core', 'gradebookroles');
        if (empty($roles)) {
            return null;
        }
        $coursecontext = \context_course::instance($this->cm->course);
        $userfields = \core_user\fields::for_userpic()->with_identity($coursecontext)
            ->including(...array_keys($this->identity));
        $fieldsql = $userfields->get_sql('u', true, '', '', false);
        [$rolesql, $roleparams] = $DB->get_in_or_equal(explode(',', $roles), SQL_PARAMS_NAMED, 'exr');

        $where = "u.id IN (SELECT userid FROM {role_assignments} WHERE contextid = :excoursectx AND roleid $rolesql)";
        $params = array_merge($fieldsql->params, $roleparams, [
            'excmid' => (int) $this->instance->id,
            'excoursectx' => $coursecontext->id,
        ]);
        if ($this->groupid) {
            $where .= ' AND u.id IN (SELECT userid FROM {groups_members} WHERE groupid = :exgroup)';
            $params['exgroup'] = $this->groupid;
        }
        if ($after) {
            $where .= ' AND (u.lastname > :exln1'
                . ' OR (u.lastname = :exln2 AND u.firstname > :exfn1)'
                . ' OR (u.lastname = :exln3 AND u.firstname = :exfn2 AND u.id > :exid))';
            $params += [
                'exln1' => $after->lastname,
                'exln2' => $after->lastname,
                'exln3' => $after->lastname,
                'exfn1' => $after->firstname,
                'exfn2' => $after->firstname,
                'exid' => (int) $after->id,
            ];
        }

        // The first column keys the result, so it must be unique: the user id under its own alias.
        $sql = "SELECT u.id AS exportkey, {$fieldsql->selects}, ac.timecompleted, ac.timecreated,
                       ac.completionpercentage, ac.xp, ac.completiondetails
                  FROM {user} u
                  {$fieldsql->joins}
             LEFT JOIN {interactivevideo_completion} ac ON ac.userid = u.id AND ac.cmid = :excmid
                 WHERE $where
              ORDER BY u.lastname, u.firstname, u.id";
        return [$sql, $params];
    }

    /**
     * Every row of the population, in keyset chunks.
     *
     * @return \Generator Raw records, one per learner.
     */
    public function rows(): \Generator {
        global $DB;

        $after = null;
        do {
            $statement = $this->chunk_sql($after);
            if ($statement === null) {
                return;
            }
            $records = $DB->get_records_sql($statement[0], $statement[1], 0, $this->chunksize);
            $fetched = count($records);
            foreach ($records as $record) {
                yield $record;
            }
            $after = $fetched ? end($records) : null;
            unset($records);
        } while ($fetched === $this->chunksize);
    }

    /**
     * One learner's cells, in the order of {@see self::get_columns()}.
     *
     * An interaction cell is the reportView stored in completiondetails as text. The table renders that
     * cell through the content type's JavaScript renderReportView(), which can show more than the
     * stored string; a type needing the same in the export needs a server-side hook of its own.
     *
     * Formula escaping is core's: every dataformat offered here extends spout_base, which escapes each
     * data cell. It leaves the header row alone, which {@see self::get_columns()} escapes instead.
     *
     * @param \stdClass $record A row from {@see self::rows()}.
     * @return array
     */
    public function format_row(\stdClass $record): array {
        $cells = [
            'id' => (int) $record->id,
            'firstname' => (string) $record->firstname,
            'lastname' => (string) $record->lastname,
        ];
        foreach (array_keys($this->identity) as $field) {
            $cells['identity_' . $field] = $this->identity_cell($record, $field);
        }

        $started = (int) ($record->timecreated ?? 0);
        $completed = (int) ($record->timecompleted ?? 0);
        $cells['timecreated'] = $started ? userdate($started) : '';
        if ($completed) {
            $cells['timecompleted'] = userdate($completed);
        } else {
            $cells['timecompleted'] = $started ? get_string('inprogress', 'mod_interactivevideo') : '';
        }
        $cells['completionpercentage'] = !empty($record->completionpercentage) ? $record->completionpercentage . '%' : '';
        $cells['xp'] = !empty((float) ($record->xp ?? 0))
            ? \mod_interactivevideo\report_helper::format_xp_number($record->xp)
            : '';
        if ($this->outcometotal > 0) {
            $cells['outcomes'] = count($this->outcomeratings[$record->id] ?? []) . '/' . $this->outcometotal;
        }

        $details = $this->completion_details((string) ($record->completiondetails ?? ''));
        foreach (array_keys($this->items) as $itemid) {
            $detail = $details[$itemid] ?? null;
            if (!$detail || !empty($detail->deleted)) {
                $cells['item_' . $itemid] = '-';
                continue;
            }
            $cells['item_' . $itemid] = trim(html_to_text((string) ($detail->reportView ?? ''), 0, false));
        }

        return $cells;
    }

    /**
     * One identity cell: the raw column, or a custom profile field as the table displays it.
     *
     * @param \stdClass $record A row from {@see self::rows()}.
     * @param string $field The identity field name.
     * @return string
     */
    protected function identity_cell(\stdClass $record, string $field): string {
        $value = $record->{$field} ?? '';
        if ($value === null || $value === '') {
            return '';
        }
        if (!isset($this->profilefields[$field])) {
            return (string) $value;
        }
        $fieldobject = $this->profilefields[$field];
        $fieldobject->data = $value;
        return trim(html_to_text((string) $fieldobject->display_data(), 0, false));
    }

    /**
     * The completion details of a row, keyed by item id.
     *
     * @param string $json The completiondetails column: a JSON array of JSON-encoded objects.
     * @return array Item id => decoded detail.
     */
    protected function completion_details(string $json): array {
        $decoded = json_decode($json);
        if (!is_array($decoded)) {
            return [];
        }
        $details = [];
        foreach ($decoded as $entry) {
            $detail = is_string($entry) ? json_decode($entry) : $entry;
            if (is_object($detail) && isset($detail->id)) {
                $details[(int) $detail->id] = $detail;
            }
        }
        return $details;
    }

    /**
     * The file name, without the extension the dataformat adds.
     *
     * @return string
     */
    public function filename(): string {
        $parts = [
            format_string($this->instance->name, true, ['context' => $this->context, 'escape' => false]),
            get_string('report', 'mod_interactivevideo'),
        ];
        if ($this->groupid) {
            $parts[] = format_string(groups_get_group_name($this->groupid), true, ['context' => $this->context, 'escape' => false]);
        }
        $parts[] = userdate(time(), '%Y%m%d-%H%M', 99, false);
        return clean_filename(implode(' - ', $parts));
    }

    /**
     * The row callback.
     *
     * @return callable
     */
    protected function formatter(): callable {
        return fn($record) => $this->format_row($record);
    }

    /**
     * Stream the export to the browser.
     *
     * @param string $format One of the available formats.
     * @return void
     */
    public function download(string $format): void {
        \core\dataformat::download_data(
            $this->filename(),
            $format,
            $this->get_columns(),
            $this->rows(),
            $this->formatter()
        );
    }

    /**
     * Write the export to the module's reportexport file area, owned by the requester.
     *
     * Whatever the item already holds is replaced, so a retried task writes its file again rather than
     * failing on the one its previous attempt left.
     *
     * @param string $format One of the available formats.
     * @param int $itemid The item id: the export task's id.
     * @param int $userid The requester, recorded as the file's owner.
     * @return \stored_file
     */
    public function write_to_filearea(string $format, int $itemid, int $userid): \stored_file {
        get_file_storage()->delete_area_files($this->context->id, 'mod_interactivevideo', self::FILEAREA, $itemid);
        $filerecord = [
            'contextid' => $this->context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => self::FILEAREA,
            'itemid' => $itemid,
            // The group the requester was allowed when it was written, which the download decides on again.
            'filepath' => '/' . $this->groupid . '/',
            'filename' => $this->filename(),
            'userid' => $userid,
        ];
        return \core\dataformat::write_data_to_filearea(
            $filerecord,
            $format,
            $this->get_columns(),
            $this->rows(),
            $this->formatter()
        );
    }

    /**
     * Whether the current user may download a stored export.
     *
     * Only its requester, while they still hold viewreport in the activity, may still read the group
     * the file was written for (its path), and while the export is within its retention: the file
     * holds every learner's row of that group.
     *
     * @param \stored_file $file A file of the reportexport area.
     * @param \stdClass|\cm_info $cm The course module it belongs to.
     * @param \context_module $context The module context it lives in.
     * @return bool
     */
    public static function can_download(\stored_file $file, $cm, \context_module $context): bool {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        if ($file->get_filearea() !== self::FILEAREA || (int) $file->get_contextid() !== (int) $context->id) {
            return false;
        }
        if ((int) $file->get_userid() !== (int) $USER->id) {
            return false;
        }
        if ($file->get_timecreated() < time() - self::RETENTION) {
            return false;
        }
        if (!has_capability('mod/interactivevideo:viewreport', $context)) {
            return false;
        }
        $groupid = (int) trim($file->get_filepath(), '/');
        try {
            return \interactivevideo_util::resolve_report_group($cm, $context, $groupid) === $groupid;
        } catch (\moodle_exception $e) {
            return false;
        }
    }

    /**
     * Delete the stored exports older than the retention.
     *
     * @return int The number of exports deleted.
     */
    public static function delete_expired(): int {
        global $DB;

        $sql = "SELECT MIN(f.id) AS id, f.contextid, f.itemid
                  FROM {files} f
                 WHERE f.component = :component
                   AND f.filearea = :filearea
                   AND f.timecreated < :cutoff
              GROUP BY f.contextid, f.itemid";
        $exports = $DB->get_records_sql($sql, [
            'component' => 'mod_interactivevideo',
            'filearea' => self::FILEAREA,
            'cutoff' => time() - self::RETENTION,
        ]);
        $fs = get_file_storage();
        foreach ($exports as $export) {
            $fs->delete_area_files((int) $export->contextid, 'mod_interactivevideo', self::FILEAREA, (int) $export->itemid);
        }
        return count($exports);
    }

    /**
     * Delete the stored exports some users requested in one context.
     *
     * @param int $contextid The module context.
     * @param array $userids The requesters, as ints.
     * @return void
     */
    public static function delete_user_exports(int $contextid, array $userids): void {
        global $DB;

        if (!$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED, 'exu');
        $params += ['contextid' => $contextid, 'component' => 'mod_interactivevideo', 'filearea' => self::FILEAREA];
        $itemids = $DB->get_fieldset_sql(
            "SELECT DISTINCT itemid
               FROM {files}
              WHERE contextid = :contextid AND component = :component AND filearea = :filearea
                AND filename <> '.' AND userid $insql",
            $params
        );
        $fs = get_file_storage();
        foreach ($itemids as $itemid) {
            $fs->delete_area_files($contextid, 'mod_interactivevideo', self::FILEAREA, (int) $itemid);
        }
    }
}
