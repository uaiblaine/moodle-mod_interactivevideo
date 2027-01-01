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
 * reportexportsyncmax rows the file streams in the request ({@see self::download()}); above it the tab
 * that asked builds the file itself from {@see self::chunk()}, one web service call per chunk
 * ({@see \mod_interactivevideo\external\get_report_export_chunk}), and nothing is stored on the server.
 * It serves either module's report: the module comes as a {@see report_module}, mod_interactivevideo by
 * default, and decides the tables, the completion key, the report fields, the column headers' strings and
 * where the page posts.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_export {
    /** @var int The synchronous limit while the reportexportsyncmax setting has never been saved. */
    const DEFAULT_SYNC_MAX = 25000;

    /** @var int Rows per keyset chunk, and the most one call of the tab-bound export may ask for. */
    const CHUNK_SIZE = 5000;

    /** @var array The dataformats offered. JSON and HTML are not: the JSON writer's heap grows with the rows. */
    const FORMATS = ['csv', 'excel'];

    /** @var \stdClass|\cm_info The course module of the activity. */
    protected $cm;

    /** @var \context_module The module context. */
    protected $context;

    /** @var int The group exported, 0 for all participants. */
    protected $groupid;

    /** @var int Rows per keyset chunk. */
    protected $chunksize;

    /** @var \stdClass The activity's instance record. */
    protected $instance;

    /** @var report_module The module whose report this is. */
    protected $module;

    /** @var array Identity columns: field name => header. */
    protected $identity = [];

    /** @var array Custom profile fields among the identity columns: field name => profile_field_base. */
    protected $profilefields = [];

    /** @var array Interaction columns: item id => header. */
    protected $items = [];

    /** @var int The number of outcomes, 0 when the outcome column is off. */
    protected $outcometotal = 0;

    /** @var array|null The outcome ratings by user id, from outcome_mapping::report_ratings(); null until read. */
    protected $outcomeratings = null;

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
     * @param report_module|null $module The module whose report this is; mod_interactivevideo by default.
     */
    public function __construct(
        $cm,
        \context_module $context,
        int $groupid,
        int $chunksize = self::CHUNK_SIZE,
        ?report_module $module = null
    ) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/profile/lib.php');

        $this->cm = $cm;
        $this->context = $context;
        $this->groupid = $groupid;
        $this->chunksize = max(1, $chunksize);
        $this->module = $module ?? report_module::interactivevideo();
        $this->module->require_own_cm($cm);
        $this->instance = $DB->get_record($this->module->instance_table(), ['id' => $cm->instance], '*', MUST_EXIST);

        $this->load_identity();
        $this->load_items();
        $this->load_outcomes();
    }

    /**
     * The identity columns, as the report table's header lists them.
     *
     * Mirrors report_helper::get_identity_fields() for the headers and
     * {@see \interactivevideo_util::get_report_data_by_group()} for the profile field objects: the report
     * fields the viewer may see ({@see report_field_visibility}), so the file carries no column the table
     * would not show them.
     *
     * @return void
     */
    protected function load_identity(): void {
        global $CFG;

        $fields = report_field_visibility::filter($this->module->report_fields(), $this->context);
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
        require_once($CFG->dirroot . '/user/profile/lib.php');
        foreach ($shortnames as $name => $shortname) {
            // The setting is lower-cased; the field is found as core finds it, ignoring case.
            $field = profile_get_custom_field_data_by_shortname($shortname, false);
            if (!$field) {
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
            $this->module->component(),
            $this->instance,
            $this->module->util_class(),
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
        $modname = $this->module->modname();
        $definitions = outcome_mapping::report_definitions($modname, (int) $this->instance->id, $this->context);
        if (!$definitions) {
            return;
        }
        $this->outcometotal = count(outcome_mapping::get_outcome_grade_items($modname, (int) $this->instance->id));
    }

    /**
     * Read the outcome ratings the next rows need: the whole activity's, or one chunk's learners'.
     *
     * Read on demand rather than in the constructor: the tab-bound export builds this object once per
     * chunk, and the whole activity's ratings at 200,000 learners would be read forty times.
     *
     * @param array|null $userids The chunk's learners, or null for every learner of the activity.
     * @return void
     */
    protected function load_ratings(?array $userids): void {
        $this->outcomeratings = $this->outcometotal > 0
            ? outcome_mapping::report_ratings($this->module->modname(), (int) $this->instance->id, $userids)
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
     * Whether an export of this population is built in the tab that asks for it rather than streamed.
     *
     * @param int $courseid The course of the activity.
     * @param int $groupid The group exported, 0 for all participants.
     * @return bool
     */
    public static function is_tab_export(int $courseid, int $groupid): bool {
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
     * The chunk service, the name of its id parameter and that id come from the module, so that
     * report_tab_export.js asks the module's own service with the id that service takes.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @param int $groupid The group the report shows.
     * @param bool $paged Whether the table pages on the server, its population being above reportmaxlearners.
     * @param report_module|null $module The module whose report this is; mod_interactivevideo by default.
     * @return array The context of the reportexport template.
     */
    public static function template_context($cm, int $groupid, bool $paged, ?report_module $module = null): array {
        $module = $module ?? report_module::interactivevideo();
        $formats = array_map(fn($format) => [
            'value' => $format,
            'label' => get_string('dataformat', 'dataformat_' . $format),
        ], self::available_formats());
        return [
            'actionurl' => $module->export_url()->out(false),
            'cmid' => (int) $cm->id,
            'instanceid' => (int) $cm->instance,
            'chunkservice' => $module->chunk_service(),
            'chunkidparam' => $module->chunk_id_param(),
            'chunkid' => $module->service_id($cm),
            'groupid' => $groupid,
            // Decided again by report_export.php, which refuses to stream a population above the limit.
            'tabexport' => !empty($formats) && self::is_tab_export((int) $cm->course, $groupid),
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
            'id' => $this->module->get_string('id'),
            'firstname' => get_string('firstname'),
            'lastname' => get_string('lastname'),
        ];
        foreach ($this->identity as $field => $label) {
            $columns['identity_' . $field] = $label;
        }
        $columns['timecreated'] = $this->module->get_string('timestarted');
        $columns['timecompleted'] = $this->module->get_string('timecompleted');
        $columns['completionpercentage'] = $this->module->get_string('completionpercentage');
        $columns['xp'] = $this->module->get_string('xp');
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
     * The population's statement, without its keyset condition and its order.
     *
     * The population and the columns are those of {@see \interactivevideo_util::get_report_data_by_group()},
     * which this inlines: the users holding a gradebook role in the course context, narrowed to a
     * group's members.
     *
     * @return array|null [string $select, string $where, array $params], or null when there is no population.
     */
    protected function population_sql(): ?array {
        global $DB;

        $roles = get_config('core', 'gradebookroles');
        if (empty($roles)) {
            return null;
        }
        $coursecontext = \context_course::instance($this->cm->course);
        // The identity columns in the module context load_identity() decided the report fields in.
        $userfields = \core_user\fields::for_userpic()->with_identity($this->context)
            ->including(...array_keys($this->identity));
        $fieldsql = $userfields->get_sql('u', true, '', '', false);
        [$rolesql, $roleparams] = $DB->get_in_or_equal(explode(',', $roles), SQL_PARAMS_NAMED, 'exr');

        $where = "u.id IN (SELECT userid FROM {role_assignments} WHERE contextid = :excoursectx AND roleid $rolesql)";
        // Instance id or course module id, whichever keys this module's completion rows (report_module).
        $params = array_merge($fieldsql->params, $roleparams, [
            'excmid' => $this->module->completion_cmid($this->cm),
            'excoursectx' => $coursecontext->id,
        ]);
        if ($this->groupid) {
            $where .= ' AND u.id IN (SELECT userid FROM {groups_members} WHERE groupid = :exgroup)';
            $params['exgroup'] = $this->groupid;
        }

        // The first column keys the result, so it must be unique: the user id under its own alias.
        $table = $this->module->completion_table();
        $select = "SELECT u.id AS exportkey, {$fieldsql->selects}, ac.timecompleted, ac.timecreated,
                          ac.completionpercentage, ac.xp, ac.completiondetails
                     FROM {user} u
                     {$fieldsql->joins}
                LEFT JOIN {{$table}} ac ON ac.userid = u.id AND ac.cmid = :excmid";
        return [$select, $where, $params];
    }

    /**
     * One chunk's statement, taken after the previous chunk's last key.
     *
     * The order is (lastname, firstname, id) in the database's own collation, and the key comparison
     * uses the same collation, so chunks neither overlap nor skip on either family.
     *
     * @param \stdClass|null $after The last row of the previous chunk, null for the first chunk.
     * @return array|null [string $sql, array $params], or null when there is no population.
     */
    protected function chunk_sql(?\stdClass $after): ?array {
        $population = $this->population_sql();
        if ($population === null) {
            return null;
        }
        [$select, $where, $params] = $population;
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
        return ["$select WHERE $where ORDER BY u.lastname, u.firstname, u.id", $params];
    }

    /**
     * One chunk's statement for the tab-bound export, keyed on the user id alone.
     *
     * The tab carries its place between calls as one integer, so this keyset is the primary key: the
     * chunks neither overlap nor skip whatever the names, and the client cannot steer the statement
     * with anything but a number.
     *
     * @param int $afterid The last user id of the previous chunk, 0 for the first chunk.
     * @return array|null [string $sql, array $params], or null when there is no population.
     */
    protected function id_chunk_sql(int $afterid): ?array {
        $population = $this->population_sql();
        if ($population === null) {
            return null;
        }
        [$select, $where, $params] = $population;
        $params['exafterid'] = $afterid;
        return ["$select WHERE $where AND u.id > :exafterid ORDER BY u.id", $params];
    }

    /**
     * Every row of the population, in keyset chunks.
     *
     * @return \Generator Raw records, one per learner.
     */
    public function rows(): \Generator {
        global $DB;

        $this->load_ratings(null);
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
     * One chunk of the export built in the browser tab, after the given user id.
     *
     * The cells are those {@see self::download()} writes, in the same column order and formatting, with
     * the formula escape applied here: the streamed file gets it from core's writer (spout_base escapes
     * every data cell), while the tab writes these strings verbatim into its CSV or XLSX
     * (amd/src/report_tab_export.js), so the escape must already be in them. The headers are escaped by
     * {@see self::get_columns()} on both paths.
     *
     * @param int $afterid The last user id of the previous chunk, 0 for the first chunk.
     * @param int $size Rows in the chunk, 1 or more; the caller caps it.
     * @return array columns and filename (on the first chunk only, else empty), total (the population,
     *     counted on the first chunk only, else 0), rows (lists of cell strings), nextcursor and done.
     */
    public function chunk(int $afterid, int $size): array {
        global $DB;

        $size = max(1, $size);
        $records = [];
        $statement = $this->id_chunk_sql($afterid);
        if ($statement !== null) {
            // One row past the chunk says whether another chunk follows, so the last call is never an empty one.
            $records = array_values($DB->get_records_sql($statement[0], $statement[1], 0, $size + 1));
        }
        $done = count($records) <= $size;
        $records = array_slice($records, 0, $size);
        $this->load_ratings(array_map(fn($record) => (int) $record->id, $records));

        $first = $afterid === 0;
        return [
            'columns' => $first ? array_values($this->get_columns()) : [],
            'filename' => $first ? $this->filename() : '',
            'total' => $first ? report_population::count((int) $this->cm->course, $this->groupid) : 0,
            'rows' => array_map(fn($record) => $this->escaped_cells($this->format_row($record)), $records),
            'nextcursor' => $records ? (int) end($records)->id : $afterid,
            'done' => $done,
        ];
    }

    /**
     * One row's cells as the tab writes them: strings, in column order, with formulas escaped.
     *
     * @param array $cells A row from {@see self::format_row()}.
     * @return array The cell strings.
     */
    protected function escaped_cells(array $cells): array {
        return array_map(fn($cell) => (string) \core\dataformat::escape_spreadsheet_formula($cell), array_values($cells));
    }

    /**
     * One learner's cells, in the order of {@see self::get_columns()}.
     *
     * An interaction cell is the reportView stored in completiondetails as text. The table renders that
     * cell through the content type's JavaScript renderReportView(), which can show more than the
     * stored string; a type needing the same in the export needs a server-side hook of its own.
     *
     * Formula escaping is not done here. In the streamed file it is core's: every dataformat offered here
     * extends spout_base, which escapes each data cell. The tab-bound export gets the same escape from
     * {@see self::chunk()}. Core leaves the header row alone, which {@see self::get_columns()} escapes instead.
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
            $cells['timecompleted'] = $started ? $this->module->get_string('inprogress') : '';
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
            $this->module->get_string('report'),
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
}
