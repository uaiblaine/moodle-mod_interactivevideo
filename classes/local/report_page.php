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
 * One page of the report, read on the server.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * The report's server-side table: its counts, one page of its rows, its footer and its filter options.
 *
 * The population is the one {@see \interactivevideo_util::get_report_data_by_group()} loads and
 * {@see report_population::count()} counts: the users holding a gradebook role in the course context,
 * narrowed to a group's members when a group is named. Keep the three in step. On top of it come the
 * global search (first name, last name, full name, and email for a viewer who may read it) and the
 * filters of the report's filter region and column headers, each translated to SQL here.
 *
 * Nothing the caller sends is interpolated into SQL. A sort is a name looked up in {@see self::sortable()}
 * and an unknown name falls back to the default order; a filter is a name looked up in the fixed
 * vocabulary below or among the report fields, and an unknown one is ignored; every value is a bound
 * parameter. Every order ends in u.id, so pages are deterministic, and completion columns sort through
 * COALESCE rather than NULLS FIRST, which also makes both database families agree on where learners who
 * have not started go.
 *
 * The page is one get_records_sql() statement with limits, never a recordset: on PostgreSQL a recordset
 * is a cursor WITH HOLD whose whole result is materialised at commit, and under pgbouncer in transaction
 * mode it is the whole result in libpq memory. A page past half the filtered population runs in reverse
 * order, so the last page costs what the first does (docs/report-paging.md, section 4.3).
 *
 * The caller has authorised the viewer and resolved the group through
 * {@see \interactivevideo_util::resolve_report_group()}; nothing here checks either. The module whose
 * report it is comes as a {@see report_module}, which decides the instance and completion tables and the
 * id the completion rows are keyed by; mod_interactivevideo is the default.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_page {
    /** @var int The largest page. "All" (-1) is never served: the server export covers that use. */
    const MAX_LENGTH = 100;

    /** @var int The shortest search that is applied: a one-letter term scans the user table for little. */
    const MIN_SEARCH = 2;

    /** @var int The most options a select filter offers; a field with more becomes a text filter. */
    const MAX_OPTIONS = 100;

    /** @var int The most values one filter may carry, and the longest a value or the search may be. */
    const MAX_VALUES = 100;

    /** @var array The filters every report offers, by name, besides the report fields. */
    const FIXED_FILTERS = ['started', 'completed', 'percentage', 'rated', 'timecreated', 'timecompleted'];

    /** @var int The longest search term or filter value, in characters. */
    const MAX_TERM_LENGTH = 255;

    /** @var string The order used when none, or one outside the allowlist, is asked for. */
    const DEFAULT_ORDER = 'name';

    /**
     * @var array The user table columns the report fields setting offers (settings.php), the only ones
     *     that sort and filter as user columns.
     */
    const USER_COLUMNS = ['username', 'idnumber', 'email', 'phone1', 'phone2', 'department', 'institution', 'city', 'country'];

    /** @var array Completion columns: sort and range filter name => column of the module's completion table. */
    const COMPLETION_COLUMNS = [
        'timecreated' => 'timecreated',
        'timecompleted' => 'timecompleted',
        'completionpercentage' => 'completionpercentage',
        'xp' => 'xp',
    ];

    /** @var \stdClass|\cm_info The course module of the activity. */
    protected $cm;

    /** @var \context_course The course context the population is read in. */
    protected $coursecontext;

    /** @var \context_module The module context what the viewer may see of a learner is decided in. */
    protected $context;

    /** @var int The group, 0 for all participants. */
    protected $groupid;

    /** @var \stdClass The activity's instance record. */
    protected $instance;

    /** @var report_module The module whose report this is. */
    protected $module;

    /** @var report_rows Shapes each row as the client-side report does. */
    protected $rows;

    /** @var bool Whether the site has gradebook roles at all; without them there is no population. */
    protected $haspopulation = true;

    /** @var string The population's WHERE fragment over u. */
    protected $populationsql = '';

    /** @var array Its parameters. */
    protected $populationparams = [];

    /** @var array The search and filter conditions over u and ac, each ANDed to the population. */
    protected $conditions = [];

    /** @var array Their parameters. */
    protected $conditionparams = [];

    /** @var int Numbers the named placeholders, so that each appears once in a statement. */
    protected $paramcount = 0;

    /** @var int|null The population count, once read. */
    protected $total = null;

    /** @var int|null The filtered count, once read. */
    protected $filtered = null;

    /**
     * Prepare one request's view of the report.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @param \context_module $context Its module context.
     * @param int $groupid The resolved group, 0 for all participants.
     * @param string $search The global search; fewer than {@see self::MIN_SEARCH} characters means none.
     * @param array $filters Filters, each an array with name, values, exact, from and to.
     * @param \moodle_page|null $page The page the pictures are drawn for; the global one by default.
     * @param report_module|null $module The module whose report this is; mod_interactivevideo by default.
     * @throws \invalid_parameter_exception When the search or a filter value is too long, a filter
     *     carries too many values, or there are more filters than the report has to filter on.
     */
    public function __construct(
        $cm,
        \context_module $context,
        int $groupid,
        string $search = '',
        array $filters = [],
        ?\moodle_page $page = null,
        ?report_module $module = null
    ) {
        global $DB, $PAGE;

        $this->cm = $cm;
        $this->groupid = $groupid;
        $this->module = $module ?? report_module::interactivevideo();
        $this->module->require_own_cm($cm);
        $this->coursecontext = $context->get_course_context();
        $this->context = $context;
        $this->instance = $DB->get_record($this->module->instance_table(), ['id' => $cm->instance], '*', MUST_EXIST);
        $this->rows = new report_rows($page ?? $PAGE, (int) $this->instance->id, $this->module, $this->context);

        $this->build_population();
        $this->add_search($search);
        $this->require_filter_count(count($filters));
        foreach ($filters as $filter) {
            $this->add_filter((array) $filter);
        }
    }

    /**
     * A new named placeholder holding a value.
     *
     * @param mixed $value The value.
     * @param array $params The parameters it is added to.
     * @return string The placeholder, with its colon.
     */
    protected function param($value, array &$params): string {
        $name = 'rpg' . (++$this->paramcount);
        $params[$name] = $value;
        return ':' . $name;
    }

    /**
     * The population, mirrored from get_report_data_by_group().
     *
     * @return void
     */
    protected function build_population(): void {
        global $DB;

        $roles = get_config('core', 'gradebookroles');
        if (empty($roles)) {
            $this->haspopulation = false;
            return;
        }
        $roleids = array_map('intval', explode(',', $roles));
        [$rolesql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'rpgrole');
        $context = $this->param($this->coursecontext->id, $params);
        $sql = "u.id IN (SELECT ra.userid FROM {role_assignments} ra WHERE ra.contextid = $context AND ra.roleid $rolesql)";
        if ($this->groupid) {
            $group = $this->param($this->groupid, $params);
            $sql .= " AND u.id IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = $group)";
        }
        $this->populationsql = $sql;
        $this->populationparams = $params;
    }

    /**
     * Refuse more filters than the report has things to filter on.
     *
     * The page sends at most one filter per name (ReportBase.getServerFilters() in amd/src/report_base.js):
     * the fixed ones, and one per report field, which is a user column or a custom profile field. Every
     * filter binds parameters and adds a condition to each count and page query, so a longer list is
     * refused rather than run.
     *
     * @param int $count The number of filters in the request.
     * @return void
     * @throws \invalid_parameter_exception When there are more.
     */
    protected function require_filter_count(int $count): void {
        $max = count(self::FIXED_FILTERS) + count(self::USER_COLUMNS) + count($this->rows->get_custom_fields());
        if ($count > $max) {
            throw new \invalid_parameter_exception('A report takes at most ' . $max . ' filters');
        }
    }

    /**
     * Refuse a search term or filter value longer than any name or email.
     *
     * @param string $value The value.
     * @return void
     * @throws \invalid_parameter_exception When it is too long.
     */
    protected static function require_term_length(string $value): void {
        if (\core_text::strlen($value) > self::MAX_TERM_LENGTH) {
            throw new \invalid_parameter_exception('A search term or filter value is longer than ' . self::MAX_TERM_LENGTH);
        }
    }

    /**
     * The global search: first name, last name, full name and email, case- and accent-insensitive, anywhere in them.
     *
     * Email only when the rows carry it ({@see report_rows::email_shown()}): a match counted in recordsFiltered
     * would confirm an address the viewer may not read, one guessed character at a time.
     *
     * @param string $search The search.
     * @return void
     * @throws \invalid_parameter_exception When it is too long.
     */
    protected function add_search(string $search): void {
        global $DB;

        $search = trim($search);
        self::require_term_length($search);
        if (\core_text::strlen($search) < self::MIN_SEARCH) {
            return;
        }
        $like = '%' . $DB->sql_like_escape($search) . '%';
        $fields = ['u.firstname', 'u.lastname', $DB->sql_fullname('u.firstname', 'u.lastname')];
        if ($this->rows->shows_email()) {
            $fields[] = 'u.email';
        }
        $any = [];
        foreach ($fields as $field) {
            // One placeholder per field: a named placeholder appears once in a statement.
            $any[] = search_sql::sql_like_ai($field, $this->param($like, $this->conditionparams));
        }
        $this->conditions[] = '(' . implode(' OR ', $any) . ')';
    }

    /**
     * The non-empty values of a filter, each checked for length, refused when there are too many.
     *
     * @param array $filter The filter.
     * @return array
     * @throws \invalid_parameter_exception When a value is too long or there are too many.
     */
    protected static function filter_values(array $filter): array {
        $values = [];
        foreach ((array) ($filter['values'] ?? []) as $value) {
            $value = trim((string) $value);
            self::require_term_length($value);
            if ($value !== '') {
                $values[] = $value;
            }
        }
        if (count($values) > self::MAX_VALUES) {
            throw new \invalid_parameter_exception('A filter carries more than ' . self::MAX_VALUES . ' values');
        }
        return $values;
    }

    /**
     * Translate one filter of the report's filter region or column headers.
     *
     * Names: started and completed (the status checkboxes of the two time columns), percentage (the
     * checkboxes either side of the activity's completion threshold), rated (the outcome column's),
     * timecreated and timecompleted (the date ranges), firstname, lastname, the user columns and the
     * custom profile fields among the report fields. Any other name is ignored.
     *
     * @param array $filter The filter: name, values, exact, from, to.
     * @return void
     * @throws \invalid_parameter_exception When a value is too long or there are too many.
     */
    protected function add_filter(array $filter): void {
        $name = (string) ($filter['name'] ?? '');
        $values = self::filter_values($filter);
        $from = (int) ($filter['from'] ?? 0);
        $to = (int) ($filter['to'] ?? 0);
        $exact = !empty($filter['exact']);

        switch ($name) {
            case 'started':
                $this->add_choice($values, [
                    'started' => fn() => 'COALESCE(ac.timecreated, 0) > 0',
                    'notstarted' => fn() => 'COALESCE(ac.timecreated, 0) = 0',
                ]);
                return;
            case 'completed':
                $this->add_choice($values, [
                    'completed' => fn() => 'COALESCE(ac.timecompleted, 0) > 0',
                    'inprogress' => fn() => 'COALESCE(ac.timecompleted, 0) = 0',
                ]);
                return;
            case 'percentage':
                // The threshold is the activity's, never the request's.
                $threshold = (int) $this->instance->completionpercentage;
                if ($threshold <= 0) {
                    return;
                }
                $this->add_choice($values, [
                    'less' => fn() => 'COALESCE(ac.completionpercentage, 0) < ' . $this->param($threshold, $this->conditionparams),
                    'more' => fn() => 'COALESCE(ac.completionpercentage, 0) >= ' . $this->param($threshold, $this->conditionparams),
                ]);
                return;
            case 'rated':
                $this->add_rated($values);
                return;
            case 'timecreated':
            case 'timecompleted':
                $this->add_range('COALESCE(ac.' . self::COMPLETION_COLUMNS[$name] . ', 0)', $from, $to);
                return;
        }

        $usercolumn = $this->user_column($name);
        if ($usercolumn !== null) {
            if ($values) {
                $this->conditions[] = $this->match_sql($usercolumn, $values, $exact);
            }
            return;
        }

        $customfields = $this->rows->get_custom_fields();
        if (isset($customfields[$name])) {
            $this->add_profile_filter($customfields[$name], $values, $exact, $from, $to);
        }
    }

    /**
     * A filter of checkboxes: no condition when every box is ticked, nothing at all when none is.
     *
     * Each condition is built only when it is used, because building one binds its parameters, and the
     * database layer refuses a statement handed a parameter it does not name.
     *
     * @param array $values The ticked boxes.
     * @param array $choices Box name => callable returning that box's condition.
     * @return void
     */
    protected function add_choice(array $values, array $choices): void {
        $chosen = array_intersect_key($choices, array_flip($values));
        if (count($chosen) === count($choices)) {
            return;
        }
        if (!$chosen) {
            $this->conditions[] = '1 = 0';
            return;
        }
        $this->conditions[] = '(' . implode(' OR ', array_map(fn($condition) => $condition(), array_values($chosen))) . ')';
    }

    /**
     * The outcome column's filter: learners rated on at least one outcome, or on none.
     *
     * Rated means what the column counts: a rating of 1 or more on one of the activity's outcome items
     * ({@see outcome_mapping::report_ratings()}).
     *
     * @param array $values The ticked boxes: rated, unrated.
     * @return void
     */
    protected function add_rated(array $values): void {
        global $DB;

        $itemids = $this->outcome_itemids();
        if (!$itemids) {
            return;
        }
        $exists = function (bool $not) use ($DB, $itemids): string {
            [$insql, $inparams] = $DB->get_in_or_equal(array_keys($itemids), SQL_PARAMS_NAMED, 'rpgri');
            $this->conditionparams += $inparams;
            return ($not ? 'NOT ' : '') . "EXISTS (SELECT 1 FROM {grade_grades} gg
                    WHERE gg.userid = u.id AND gg.itemid $insql AND gg.finalgrade >= 1)";
        };
        $this->add_choice($values, ['rated' => fn() => $exists(false), 'unrated' => fn() => $exists(true)]);
    }

    /**
     * A date range over a timestamp expression; a learner without that time never matches one.
     *
     * @param string $expression The SQL expression, from a fixed map.
     * @param int $from The first second, 0 for no lower bound.
     * @param int $to The last second, 0 for no upper bound.
     * @return void
     */
    protected function add_range(string $expression, int $from, int $to): void {
        if ($from <= 0 && $to <= 0) {
            return;
        }
        $this->conditions[] = $this->range_sql($expression, $from, $to);
    }

    /**
     * The SQL of a date range.
     *
     * @param string $expression The SQL expression, from a fixed map.
     * @param int $from The first second, 0 for no lower bound.
     * @param int $to The last second, 0 for no upper bound.
     * @return string
     */
    protected function range_sql(string $expression, int $from, int $to): string {
        $sql = "$expression > 0";
        if ($from > 0) {
            $sql .= " AND $expression >= " . $this->param($from, $this->conditionparams);
        }
        if ($to > 0) {
            $sql .= " AND $expression <= " . $this->param($to, $this->conditionparams);
        }
        return "($sql)";
    }

    /**
     * Values against a column: one of them exactly, or any of them as a case- and accent-insensitive substring.
     *
     * @param string $column The SQL column, from a fixed map.
     * @param array $values The values or search terms.
     * @param bool $exact Whether a select sent them.
     * @return string
     */
    protected function match_sql(string $column, array $values, bool $exact): string {
        global $DB;

        if ($exact) {
            [$insql, $inparams] = $DB->get_in_or_equal($values, SQL_PARAMS_NAMED, 'rpgin');
            $this->conditionparams += $inparams;
            return "$column $insql";
        }
        $any = [];
        foreach ($values as $value) {
            $like = '%' . $DB->sql_like_escape($value) . '%';
            $any[] = search_sql::sql_like_ai($column, $this->param($like, $this->conditionparams));
        }
        return '(' . implode(' OR ', $any) . ')';
    }

    /**
     * A custom profile field's filter, one EXISTS on user_info_data.
     *
     * A datetime field takes a range over its stored timestamp, cast the way core's report builder casts
     * it (reportbuilder/classes/local/helpers/user_profile_fields.php); every other type takes values.
     *
     * @param array $field The field: shortname, type, id.
     * @param array $values The values or search terms.
     * @param bool $exact Whether a select sent them.
     * @param int $from The first second of a datetime range, 0 for none.
     * @param int $to The last second of a datetime range, 0 for none.
     * @return void
     */
    protected function add_profile_filter(array $field, array $values, bool $exact, int $from, int $to): void {
        global $DB;

        if ($field['type'] === 'datetime') {
            if ($from <= 0 && $to <= 0) {
                return;
            }
            $condition = $this->range_sql($DB->sql_cast_char2int('d.data', true), $from, $to);
        } else {
            if (!$values) {
                return;
            }
            $condition = $this->match_sql($DB->sql_compare_text('d.data', self::MAX_TERM_LENGTH), $values, $exact);
        }
        $fieldid = $this->param($field['id'], $this->conditionparams);
        $this->conditions[] = "EXISTS (SELECT 1 FROM {user_info_data} d
                WHERE d.userid = u.id AND d.fieldid = $fieldid AND $condition)";
    }

    /**
     * The SQL column a name sorts and filters as a user column, null when it is not one.
     *
     * The column name comes from {@see self::USER_COLUMNS}, never from the request.
     *
     * @param string $name The requested name.
     * @return string|null
     */
    protected function user_column(string $name): ?string {
        if ($name === 'firstname' || $name === 'lastname') {
            return 'u.' . ($name === 'firstname' ? 'firstname' : 'lastname');
        }
        $index = array_search($name, self::USER_COLUMNS, true);
        if ($index === false || !in_array($name, $this->rows->get_report_fields(), true)) {
            return null;
        }
        return 'u.' . self::USER_COLUMNS[$index];
    }

    /**
     * The activity's outcome grade items.
     *
     * @return array Grade item id => outcome id.
     */
    protected function outcome_itemids(): array {
        $itemids = [];
        $items = outcome_mapping::get_outcome_grade_items($this->module->modname(), (int) $this->instance->id);
        foreach ($items as $outcomeid => $item) {
            $itemids[(int) $item->id] = (int) $outcomeid;
        }
        return $itemids;
    }

    /**
     * The sorts the server applies: name => SQL expressions, each from a fixed map.
     *
     * Name, first and last name, the report fields that are user columns, and the four completion
     * columns. Custom profile fields, outcomes and interactions do not sort on the server.
     *
     * @param array $reportfields The report fields, as {@see report_rows::report_fields()} reads them.
     * @return array
     */
    public static function sort_expressions(array $reportfields): array {
        $orders = [
            'name' => ['u.lastname', 'u.firstname'],
            'firstname' => ['u.firstname'],
            'lastname' => ['u.lastname'],
        ];
        foreach (self::USER_COLUMNS as $column) {
            if (in_array($column, $reportfields, true)) {
                $orders[$column] = ['u.' . $column];
            }
        }
        $orders['timecreated'] = ['COALESCE(ac.timecreated, 0)'];
        $orders['timecompleted'] = ['COALESCE(ac.timecompleted, 0)'];
        // Not started below 0 %, as the client-side table ranks an empty cell.
        $orders['completionpercentage'] = ['COALESCE(ac.completionpercentage, -1)'];
        $orders['xp'] = ['COALESCE(ac.xp, 0)'];
        return $orders;
    }

    /**
     * The sorts this report applies: {@see self::sort_expressions()} for its report fields.
     *
     * @return array
     */
    public function sortable(): array {
        return self::sort_expressions($this->rows->get_report_fields());
    }

    /**
     * The ORDER BY of a page.
     *
     * @param string $column A name from {@see self::sortable()}; anything else gives the default order.
     * @param string $direction asc or desc; anything else is asc.
     * @param bool $reverse Whether to run the order backwards, for a page past the middle.
     * @return string
     */
    public function order_sql(string $column, string $direction, bool $reverse = false): string {
        $sortable = $this->sortable();
        $terms = $sortable[$column] ?? $sortable[self::DEFAULT_ORDER];
        $descending = strtolower($direction) === 'desc';
        if ($reverse) {
            $descending = !$descending;
        }
        $direction = $descending ? 'DESC' : 'ASC';
        $terms[] = 'u.id';
        return implode(', ', array_map(fn($term) => "$term $direction", $terms));
    }

    /**
     * The WHERE of the filtered population, and its parameters.
     *
     * @return array [string $sql, array $params]
     */
    protected function where(): array {
        $sql = implode(' AND ', array_merge([$this->populationsql], $this->conditions));
        return [$sql, array_merge($this->populationparams, $this->conditionparams)];
    }

    /**
     * The FROM of the counts and aggregates: no user field join and no context join, which the rows need
     * and a count does not.
     *
     * @param array $params The parameters the activity's id is added to.
     * @return string
     */
    protected function count_from(array &$params): string {
        $cmid = $this->param($this->module->completion_cmid($this->cm), $params);
        $table = $this->module->completion_table();
        return "{user} u
                LEFT JOIN {{$table}} ac ON ac.userid = u.id AND ac.cmid = $cmid";
    }

    /**
     * Whether a search or a filter narrows the population.
     *
     * @return bool
     */
    public function is_filtered(): bool {
        return !empty($this->conditions);
    }

    /**
     * recordsTotal: the population, from role_assignments alone (18-44 ms at 200,000 learners).
     *
     * @return int
     */
    public function total(): int {
        if ($this->total === null) {
            $this->total = $this->haspopulation ? report_population::count((int) $this->cm->course, $this->groupid) : 0;
        }
        return $this->total;
    }

    /**
     * recordsFiltered: the population that the search and the filters leave.
     *
     * @return int
     */
    public function filtered(): int {
        global $DB;

        if ($this->filtered === null) {
            if (!$this->haspopulation) {
                $this->filtered = 0;
            } else if (!$this->is_filtered()) {
                $this->filtered = $this->total();
            } else {
                [$where, $params] = $this->where();
                $from = $this->count_from($params);
                $this->filtered = (int) $DB->count_records_sql("SELECT COUNT(1) FROM $from WHERE $where", $params);
            }
        }
        return $this->filtered;
    }

    /**
     * One page of rows, shaped as get_report_data_by_group() shapes them.
     *
     * @param int $start The offset of the first row, 0 or more.
     * @param int $length How many rows, 1 to {@see self::MAX_LENGTH}; more is cut to it.
     * @param string $column The sort name.
     * @param string $direction asc or desc.
     * @return array The rows, in order.
     */
    public function rows(int $start, int $length, string $column, string $direction): array {
        global $DB;

        $length = max(1, min($length, self::MAX_LENGTH));
        $start = max(0, $start);
        $filtered = $this->filtered();
        if ($start >= $filtered) {
            return [];
        }

        // Past the middle the database discards fewer rows walking from the other end.
        $reverse = $start > $filtered / 2;
        if ($reverse) {
            $offset = max(0, $filtered - $start - $length);
            $limit = min($length, $filtered - $start);
        } else {
            $offset = $start;
            $limit = $length;
        }

        $fieldsql = $this->rows->user_fields($this->context)->get_sql('u', true, '', '', false);
        [$where, $params] = $this->where();
        $params = array_merge($fieldsql->params, $params);
        // Instance id or course module id, whichever keys this module's completion rows (report_module).
        $cmid = $this->param($this->module->completion_cmid($this->cm), $params);
        $table = $this->module->completion_table();
        $userlevel = $this->param(CONTEXT_USER, $params);
        $order = $this->order_sql($column, $direction, $reverse);
        // The first column keys the result: the user id, which for_userpic() selects first.
        $sql = "SELECT {$fieldsql->selects}, ac.timecompleted, ac.timecreated,
                       ac.completionpercentage, ac.completeditems, ac.xp, ac.completiondetails, ac.id AS completionid,
                       uctx.id AS contextid
                  FROM {user} u
                  {$fieldsql->joins}
             LEFT JOIN {{$table}} ac ON ac.userid = u.id AND ac.cmid = $cmid
             LEFT JOIN {context} uctx ON uctx.instanceid = u.id AND uctx.contextlevel = $userlevel
                 WHERE $where
              ORDER BY $order";
        $records = $DB->get_records_sql($sql, $params, $offset, $limit);
        if ($reverse) {
            $records = array_reverse($records, true);
        }

        $ratings = $this->rows->get_outcome_total() > 0 ? $this->page_ratings(array_keys($records)) : [];
        $page = [];
        foreach ($records as $record) {
            $page[] = $this->rows->shape($record, $ratings[(int) $record->id] ?? []);
        }
        return $page;
    }

    /**
     * The outcome ratings of one page's learners.
     *
     * Mirrors {@see outcome_mapping::report_ratings()}, which reads every learner of the activity, for
     * the page alone.
     *
     * @param array $userids The page's user ids.
     * @return array User id => outcome id => level.
     */
    protected function page_ratings(array $userids): array {
        global $DB;

        $itemids = $this->outcome_itemids();
        if (!$itemids || !$userids) {
            return [];
        }
        [$itemsql, $params] = $DB->get_in_or_equal(array_keys($itemids), SQL_PARAMS_NAMED, 'rpgpi');
        [$usersql, $userparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED, 'rpgpu');
        $grades = $DB->get_records_sql(
            "SELECT gg.id, gg.itemid, gg.userid, gg.finalgrade
               FROM {grade_grades} gg
              WHERE gg.itemid $itemsql AND gg.userid $usersql AND gg.finalgrade IS NOT NULL",
            $params + $userparams
        );
        $ratings = [];
        foreach ($grades as $grade) {
            $level = (int) $grade->finalgrade;
            if ($level < 1) {
                continue;
            }
            $ratings[(int) $grade->userid][$itemids[(int) $grade->itemid]] = $level;
        }
        return $ratings;
    }

    /**
     * The footer's figures over the filtered population, in one statement (102-127 ms at 200,000).
     *
     * A learner who has not started counts as 0 % and 0 XP, as the client-side footer counts an empty
     * cell. With outcomes, the outcome column's count of rated learners and the summary's count of
     * learners at each level of each outcome come too.
     *
     * @return array learners, started, completed, avg/min/max percentage and XP, and when the activity
     *     has outcomes, outcomesrated and outcomes (outcomeid, levels of level and learners).
     */
    public function aggregates(): array {
        global $DB;

        $result = [
            'learners' => 0,
            'started' => 0,
            'completed' => 0,
            'avgpercentage' => 0.0,
            'minpercentage' => 0.0,
            'maxpercentage' => 0.0,
            'avgxp' => 0.0,
            'minxp' => 0.0,
            'maxxp' => 0.0,
        ];
        if (!$this->haspopulation) {
            return $result;
        }

        [$where, $params] = $this->where();
        $from = $this->count_from($params);
        $record = $DB->get_record_sql(
            "SELECT COUNT(1) AS learners,
                    SUM(CASE WHEN COALESCE(ac.timecreated, 0) > 0 THEN 1 ELSE 0 END) AS started,
                    SUM(CASE WHEN COALESCE(ac.timecompleted, 0) > 0 THEN 1 ELSE 0 END) AS completed,
                    AVG(COALESCE(ac.completionpercentage, 0)) AS avgpercentage,
                    MIN(COALESCE(ac.completionpercentage, 0)) AS minpercentage,
                    MAX(COALESCE(ac.completionpercentage, 0)) AS maxpercentage,
                    AVG(COALESCE(ac.xp, 0)) AS avgxp,
                    MIN(COALESCE(ac.xp, 0)) AS minxp,
                    MAX(COALESCE(ac.xp, 0)) AS maxxp
               FROM $from
              WHERE $where",
            $params
        );
        foreach ($result as $key => $default) {
            $value = $record->$key ?? null;
            $result[$key] = is_int($default) ? (int) $value : round((float) $value, 2);
        }

        if ($this->rows->get_outcome_total() > 0) {
            $result += $this->outcome_aggregates();
        }
        return $result;
    }

    /**
     * How the filtered population spreads across each outcome's scale, and how many are rated at all.
     *
     * The summary's counts, grouped in the database by grade item and grade. The group-by result is a
     * few rows per outcome, so it is read through a recordset: its first column is not unique.
     *
     * @return array outcomesrated and outcomes.
     */
    protected function outcome_aggregates(): array {
        global $DB;

        $itemids = $this->outcome_itemids();
        if (!$itemids) {
            return ['outcomesrated' => 0, 'outcomes' => []];
        }

        [$where, $params] = $this->where();
        $from = $this->count_from($params);
        [$itemsql, $itemparams] = $DB->get_in_or_equal(array_keys($itemids), SQL_PARAMS_NAMED, 'rpgoi');
        $counts = [];
        $rs = $DB->get_recordset_sql(
            "SELECT gg.itemid, gg.finalgrade, COUNT(1) AS learners
               FROM {grade_grades} gg
              WHERE gg.itemid $itemsql AND gg.finalgrade >= 1
                AND gg.userid IN (SELECT u.id FROM $from WHERE $where)
           GROUP BY gg.itemid, gg.finalgrade",
            $params + $itemparams
        );
        foreach ($rs as $row) {
            $outcomeid = $itemids[(int) $row->itemid];
            $level = (int) $row->finalgrade;
            $counts[$outcomeid][$level] = ($counts[$outcomeid][$level] ?? 0) + (int) $row->learners;
        }
        $rs->close();

        [$where, $params] = $this->where();
        $from = $this->count_from($params);
        [$itemsql, $itemparams] = $DB->get_in_or_equal(array_keys($itemids), SQL_PARAMS_NAMED, 'rpgor');
        $rated = $DB->count_records_sql(
            "SELECT COUNT(DISTINCT gg.userid)
               FROM {grade_grades} gg
              WHERE gg.itemid $itemsql AND gg.finalgrade >= 1
                AND gg.userid IN (SELECT u.id FROM $from WHERE $where)",
            $params + $itemparams
        );

        $outcomes = [];
        foreach (array_unique(array_values($itemids)) as $outcomeid) {
            $levels = [];
            foreach ($counts[$outcomeid] ?? [] as $level => $learners) {
                $levels[] = ['level' => (int) $level, 'learners' => (int) $learners];
            }
            $outcomes[] = ['outcomeid' => (int) $outcomeid, 'levels' => $levels];
        }
        return ['outcomesrated' => (int) $rated, 'outcomes' => $outcomes];
    }

    /**
     * The custom profile fields among the report fields, with the options of their select filters.
     *
     * A menu or checkbox field offers the distinct values its learners hold, read from the population
     * rather than from a page, up to {@see self::MAX_OPTIONS}; with more, capped is set and the filter
     * becomes a text filter.
     *
     * @return array One entry per field: name, type, values, capped.
     */
    public function filter_options(): array {
        global $DB;

        $options = [];
        foreach ($this->rows->get_custom_fields() as $name => $field) {
            $entry = ['name' => $name, 'type' => $field['type'], 'values' => [], 'capped' => false];
            if ($this->haspopulation && in_array($field['type'], ['menu', 'checkbox'], true)) {
                $params = $this->populationparams;
                $fieldid = $this->param($field['id'], $params);
                $value = $DB->sql_compare_text('d.data', self::MAX_TERM_LENGTH);
                $records = $DB->get_records_sql(
                    "SELECT DISTINCT $value AS value
                       FROM {user_info_data} d
                       JOIN {user} u ON u.id = d.userid
                      WHERE d.fieldid = $fieldid AND {$this->populationsql}",
                    $params,
                    0,
                    self::MAX_OPTIONS + 1
                );
                $values = array_values(array_filter(
                    array_map(fn($record) => (string) $record->value, $records),
                    fn($value) => $value !== ''
                ));
                if (count($records) > self::MAX_OPTIONS) {
                    $entry['capped'] = true;
                } else {
                    sort($values);
                    $entry['values'] = $values;
                }
            }
            $options[] = $entry;
        }
        return $options;
    }

    /**
     * The fields a row carries beyond its fixed ones: the report fields and the viewer's identity fields.
     *
     * @return array Field names.
     */
    public function row_fields(): array {
        $fields = array_merge(
            $this->rows->get_report_fields(),
            \core_user\fields::get_identity_fields($this->context, true)
        );
        return array_values(array_unique(array_map('strtolower', $fields)));
    }
}
