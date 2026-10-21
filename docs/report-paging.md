# Report table paging for very large courses

Status: design and measurements only. No production code in this change.
Measured 2026-10-19 on m503 (Moodle 5.3, PostgreSQL 18.6, PHP 8.4), after PR #37.

## Why

The report page loads every learner's row in one request: `ajax.php?action=get_report_data_by_group`
→ `interactivevideo_util::get_report_data_by_group()` → one JSON array → DataTables in client mode.
With 200,000 learners the request needs 623 MB of PHP heap and 742 MB RSS. With `memory_limit` 512M
it dies while it builds the rows. The rows take 8-11 s to build, and the response is 102 MB
(about 7 MB gzipped). The browser needs about 180 MB of heap before DataTables starts. The owner
decided that courses of this size need server-side paging. This document gives the design, what it
breaks, and what it costs the whole infrastructure: web nodes behind a balancer with a 240 s network
timeout, possibly pgbouncer, and read replicas.

## Decisions proposed

| # | Decision |
|---|---|
| P1 | **Hybrid mode.** A population at or below `reportmaxlearners` (default 25,000) keeps today's client-side table unchanged. A larger population gets a server-side table. The server makes the choice from one count query (18-44 ms at 200k). |
| P2 | The paged rows come from a **new web service**, `mod_interactivevideo_get_report_page`, not from a new `ajax.php` action. It gets the `core/ajax` envelope and the fleet's web-service rules. `get_report_data_by_group` stays as it is, behind the guard (P8). |
| P3 | Columns sort by an **allowlisted name**, never by a client column index mapped into SQL. Server-side sort: name, identity fields that are `user` columns, `timecreated`, `timecompleted`, `completionpercentage`, `xp`. Global search: first name, last name, full name, and email only for a viewer who may read it (a report field, or an identity field under `moodle/site:viewuseridentity`). |
| P4 | **Interaction columns neither sort nor search on the server in v1.** They render from the page's `completiondetails` exactly as today. A normalised per-item table is a later, optional step (section 3.3). |
| P5 | The page query uses `get_records_sql($sql, $params, $start, $length)`: one statement and no cursor. `length` is capped at 100, and "All" (-1) is refused. A request past half the population runs in reverse order (section 4.3). |
| P6 | **No new index.** The ones that were measured go unused, because of the LEFT JOIN that keeps learners who have not started (section 4.4). |
| P7 | **Export moves to the server**, using `\core\dataformat`. Up to `reportexportsyncmax` rows (default 25,000) it streams synchronously. Above that, the export is bound to the tab that asks: the tab reads keyset chunks from a read-only web service and builds the file itself (owner's decision, superseding the adhoc task first built). The rows come in keyset chunks, not from a recordset (section 7). |
| P8 | **Interim guard**, shippable before paging: for a population above `reportmaxlearners`, "All participants" asks for a group, and the export (P7) ships with the guard (section 8). |
| P9 | Content types keep the `displayReportView(annotation, tabledata, ReportBase, root, groupid)` contract whenever the population they are given is at or below the threshold. Above it, only a type that opts in gets the page rows. Every other type shows a "choose a group" message (section 5). |

## 1. How it was measured

The harness has two parts, both in one transaction that is always rolled back. Only the sequences
keep the ids they handed out.

- **SQL**, `psql` inside `m503-db-1`. `BEGIN`, then 19 copies of each `ivload*` learner: the user, a
  user context, the course role assignment and the activity's completion row. That gives 200,002
  learners and 159,642 completion rows. The completion values are then spread
  (`completionpercentage`, `xp` and `timecompleted` derived from the user id) so that sorting is not
  a sort of ties, and the tables are ANALYZEd. Then `EXPLAIN (ANALYZE, BUFFERS)` or a plain timed
  `SELECT count(*) FROM (<query>)`, and `ROLLBACK`.
- **PHP**, a CLI script in `m503-webserver-1` running as admin. It uses the same seed through
  `start_delegated_transaction()`, then the page through Moodle's DML and `report_picture`, and the
  export through `\core\dataformat::write_data()`.

The scripts and raw outputs are kept outside the repository, in the session notes folder
`report-paging-harness/` (`seed.sql`, `paging.sql`, `paging2.sql`, `agg.sql`, `seed.php`,
`export.php`).

Caveats. The rows are uncommitted, so no visibility map is set and index-only scans fetch the heap.
The first query after the seed touches cold pages (one 1.39 s figure below is that). The site has
almost no users outside this course, so a sequential scan of `user` costs about what scanning the
course costs; on a site with more users than the course, the search figures (4.2) grow with the
site, not the course. The host load average was about 6 from other sessions. `work_mem` was 4 MB
and `shared_buffers` 128 MB, the stack defaults, not production's. MariaDB was not measured.
After the runs, `user`, `context`, `role_assignments`, `interactivevideo_completion`, `groups` and
`groups_members` were re-ANALYZEd. The 10k seed was checked intact: 10,000 `ivload*` users, 10,002
course role assignments, 7,984 completion rows, no leftover group or index.

## 2. Hybrid mode

Paging every report would change the contract for every content type on every course (section 5),
including the five vendor types whose code arrives as zips. A course of 300 learners gains nothing
from paging. So:

- `report.php` (or the first web-service call) counts the population once:
  `COUNT(DISTINCT userid)` over `role_assignments` in the course context with the gradebook roles,
  further restricted to `groups_members` when a group is selected. This took 18 ms serially and
  33 ms in parallel at 200k, and 53 ms for a 100k group.
- At or below `reportmaxlearners`, today's path runs unchanged: all rows, client-side DataTables,
  client-side export and filters, every content type as now.
- Above it, the table starts in `serverSide: true` with the web service from P2.
- The setting is `mod_interactivevideo/reportmaxlearners`, an `admin_setting_configtext` with
  `PARAM_INT`. The default is 25,000; 0 means no limit, which is today's behaviour. Why 25,000: at the
  measured 2.6 KB of heap per row that is about 65 MB of rows, about 2 s to build, and about 13 MB of
  response (under 1 MB gzipped). In the browser it is about 25 MB of parsed rows.

The cost is two client code paths in `report.js`. `report_base.js` gains an opt-in `serverSide`
argument for `getDataTableOptions()`. `mod_flexbook`'s own `report.js`, which imports it, adopted the
same server mode in its version `2026102100` (section 12).

## 3. DataTables request and response

### 3.1 The service

`mod_interactivevideo_get_report_page` lives in `classes/external/get_report_page.php` and follows the
fleet's web-service rules:

- `validate_parameters()`, then the context derived from the instance, never from the caller
  (`resolve_instance_context()`).
- `validate_context()`, then `require_capability('mod/interactivevideo:viewreport')`.
- The group goes through `resolve_report_group()`.
- `ajax => true` in `db/services.php`, `readonlysession => true`, and a `version.php` bump.
- It writes nothing, so a read replica can serve it (section 9).

The DataTables `ajax` option is a function that calls `core/ajax` and hands DataTables
`{draw, recordsTotal, recordsFiltered, data}`.

Parameters (DataTables' own names, flattened):

| Param | Type | Rule |
|---|---|---|
| `cmid` | int | The instance id, as everywhere in this plugin (see the `cmid` trap in `CLAUDE.md`). |
| `groupid` | int | Resolved by `resolve_report_group()`. 0 needs `accessallgroups` under separate groups. |
| `draw` | int | Echoed back unchanged. |
| `start` | int | ≥ 0. |
| `length` | int | 1-100. -1 ("All") is refused: the export covers that use. |
| `ordercolumn` | alphanumext | Must be a key of the allowlist below. Anything else falls back to the default order. |
| `orderdir` | alpha | `asc` or `desc` only. |
| `search` | text | Trimmed. Fewer than 2 characters means no search (see 4.2 for the cost). |
| `filters` | multiple structure | The filter region's values, typed one by one (section 6.3). |

The response rows have **the same shape as today's rows** (pictures as fields, `completiondetails`,
`completeditems`, `completionid`, `customfields`, `outcomes`). The cell renderers and
`report_picture.js` therefore work unchanged. A `returns` allowlist is mandatory. Today's
`ajax.php` action returns whatever the builder puts on the record, and a web service cannot do
that, so the row builder must be split into a shared method that both paths call. That method is
**new**: `mod_flexbook\util` overrides `interactivevideo_util` methods, so no public signature may
change (`CLAUDE.md`, "This plugin has dependants").

### 3.2 Columns

| Column | Server sort | Global search | Column filter | SQL |
|---|---|---|---|---|
| Name | yes (default) | yes | — | `u.lastname, u.firstname, u.id` (`m_user_las_ix`) |
| Identity fields that are `user` columns (email, idnumber, ...) | yes | email only | — | `u.<field>`, field validated against `fields::get_identity_fields()` |
| Custom profile fields | no | no | equality or text, one `EXISTS` on `user_info_data (userid, fieldid)` per active filter | not measured |
| `timecreated` | yes | — | date range, and "started / not started" | `COALESCE(ac.timecreated, 0)` |
| `timecompleted` | yes | — | date range, and "completed / not" | `COALESCE(ac.timecompleted, 0)` |
| `completionpercentage` | yes | — | threshold | `COALESCE(ac.completionpercentage, -1)` |
| `xp` | yes | — | range | `COALESCE(ac.xp, 0)` |
| Outcomes | no | — | no | rendered from the page's ratings |
| Interaction columns | no | no | no (v1) | rendered client-side from `completiondetails` |

Every sort ends in `u.id` so that pages are deterministic. `COALESCE` replaces `NULLS FIRST/LAST`,
which the fleet's SQL rules forbid. It also makes the two database families order learners who have
not started the same way: PostgreSQL puts NULLs first on `DESC`, MariaDB puts them last.

### 3.3 Interaction columns

`completiondetails` is a JSON array of JSON-encoded strings, each with `id`, `percentage`, `xp`,
`hasDetails` and `reportView` (HTML). No index can serve it, and Moodle's DML has no JSON
abstraction. Measured on PostgreSQL only, a filter "item 4 with percentage ≥ 50" through
`jsonb_array_elements_text(completiondetails::jsonb)` scans the 160k rows in 25 ms. That is cheap,
but there is no portable equivalent for MariaDB with the double encoding. The fleet rules allow
family-specific SQL only beside a portable path. `completeditems` holds ints or strings
(`array_map('strval', ...)` in `calculate_completion_percentage()`), so a portable `LIKE` on it is
fragile.

Proposal:

- **v1:** these columns render per page as today (`renderReportView()` per cell, from the row), with
  no server sort or search. The per-item drill-down is `displayReportView` (section 5).
- **Later, only if the owner asks for "filter by interaction":** a normalised table
  `interactivevideo_compitem (completionid, cmid, userid, itemid, percentage, xp, timecompleted)`,
  indexed `(cmid, itemid, percentage)`. It is written where `save_progress` and
  `record_graded_completion()` write `completiondetails`, and backfilled by an upgrade step or an
  adhoc task over the existing rows. Then "item X completed / score ≥ n" becomes an indexed `EXISTS`.
  The cost is a schema change, a backfill over every completion row on the site, and privacy-provider
  coverage of a new user-linked table.

## 4. SQL per page

### 4.1 Statement

The statement is today's `SELECT`, unchanged: user picture and identity fields, the completion
columns, `uctx.id AS contextid`, `LEFT JOIN` on completion and user context, and the population
through `u.id IN (SELECT userid FROM {role_assignments} WHERE contextid = :coursecontextid AND
roleid $in)`, plus `groups_members` for a group. Three things are added:

- `AND <search>` uses `$DB->sql_like(..., false)` on `u.firstname`, `u.lastname` and
  `$DB->sql_fullname()`, plus `u.email` when the rows carry it (`report_rows::email_shown()`), with
  each named placeholder used once.
- `AND <filters>`.
- `ORDER BY <allowlisted expression>, u.id`, then `get_records_sql(..., $start, $length)`.

The `recordsTotal` count has no search and no filters, so it reads `role_assignments` alone
(+ `groups_members`). This depends on every role assignment's user existing, which core guarantees
by deleting assignments when it deletes a user. `recordsFiltered` is the same as `recordsTotal` when
there is no search or filter. Otherwise it is `COUNT(1)` over the page statement without `ORDER BY`
and without the context join.

### 4.2 Measurements at 200,002 learners

Times are wall-clock in `psql` unless marked DML, which means through `get_records_sql()` in PHP.
"par" means PostgreSQL's default of 2 parallel workers; "serial" means
`max_parallel_workers_per_gather = 0`, one backend per request.

| Query | par | serial | Note |
|---|---|---|---|
| `recordsTotal` from `role_assignments` | 33 ms | 18 ms | |
| `recordsTotal` through the user table (EXISTS) | 44 ms | — | |
| Count through DML with the LEFT JOINs (what a naive count does) | 61-99 ms (DML) | — | Drop the joins in the count. |
| Page 1, name order, `LIMIT 50` | 2-5 ms | 1 ms | Walks `m_user_las_ix` with an incremental sort and nested loops on three indexes for 61 rows. |
| Page 1 through DML, with rows built (fullname, pictures) and JSON | 5 ms SQL + 2 ms PHP | | 27 KB, +0.15 MB heap, 2 queries. |
| Offset 1,000 / 10,000 / 50,000 / 100,000 (warm) | 17 / 69 / 122 / 223 ms | | Linear in the offset. |
| Offset 199,950, the last page (warm, ×3) | 215-287 ms | 408-427 ms | The first, cold run took 1,389 ms with 160k buffer reads. |
| Offset 100,000 / 199,950 through DML | 495-661 / 300-1,188 ms (DML) | | Variance from host load. |
| Keyset after row 199,950 (row-value comparison) | 0.7 ms | | For reference, see 4.3. |
| Percentage `DESC`, page 1 / last page | 160 / 253 ms | 207 ms | Full sort of 200k rows; 7-10 MB spilled to temp per worker (work_mem 4 MB). |
| `timecompleted DESC` / `timecreated DESC`, page 1 | 91 ms | 137 / 106 ms | Same shape. |
| Percentage `DESC` with an index on `(cmid, completionpercentage)` | 156 ms | | Index **unused** (4.4). |
| Same index, inner-join form (only learners with a row) | 5 ms | | Not today's semantics. |
| `recordsFiltered`, `ILIKE '%ana%'` on name, email and full name (9,560 hits) | 110 ms | 252 ms | Sequential scan of `user`. |
| Page 1 with that search, name order | 3.7 ms | | Finds 50 hits early in the index. |
| Page 1, rare term (0 hits), the worst case | 69 ms | 176 ms | Scans the whole user table. |
| 100k group: page 1 / last page / count | 1.4 / 160 / 53 ms | | |
| Footer aggregates over the whole population (count, started, completed, average %, average XP, min and max times) | 102 ms | 127 ms | One statement. |
| Status filter "completed", page 1 | 14 ms | | 0 hits in the seed, so the upper bound. |
| Today's unpaged statement, for reference | 265 ms | 402 ms | Plus the 8-11 s PHP build. |

### 4.3 Deep offsets

The cost grows linearly with `start`, because PostgreSQL produces and discards `start` rows. The worst
measured case was 0.2-0.4 s warm and 1.2 s through DML under load. DataTables' page buttons jump
anywhere, including "Last", so a keyset cursor (0.7 ms) cannot replace `OFFSET` behind the standard
pager. Proposal: **when `start > recordsFiltered / 2`, run the statement in reverse order with
`OFFSET recordsFiltered - start - length`, and reverse the rows in PHP.** This halves the worst case
(the "Last" page then costs about what page 1 costs) and needs `recordsFiltered`, which the response
carries anyway. No cap on `start` is needed.

### 4.4 Indexes

The completion table already has `(cmid, userid)`, which the joins use. Indexes on
`(cmid, completionpercentage)` and `(cmid, timecompleted)` were created in the transaction and
measured. The planner ignores them, for two reasons:

- The `ORDER BY` is on `COALESCE(...)` of a LEFT-JOINed column. Learners who have not started have no
  row, and they must still be listed.
- An index serves the order only in the inner-join form (5 ms), which drops those learners.

Splitting the query into "rows from the index, then the learners without a row" would make sorting
on the completion columns fast. But it doubles the code that must agree on counts and offsets, for a
sort that already costs 0.1-0.25 s. So: **no new index.** If the owner wants the completion sorts
cheaper, the better move is to change the **default order** from `timecreated DESC` (today's
`report.js` default, 106-137 ms per draw) to name (1-5 ms). Each sort on a completion column also
spills 7-10 MB to a temp file per worker under `work_mem` 4 MB. That is disk traffic on the database
that serves it (section 9).

`ILIKE '%term%'` cannot use a B-tree. `pg_trgm` would serve it, but it is a PostgreSQL extension
outside Moodle's install and unavailable on MariaDB. The mitigations are the 2-character minimum,
DataTables' `searchDelay` (400 ms), and counting only when the search changes.

## 5. The `displayReportView` contract

Today, clicking an interaction's column header opens a modal and calls
`module.displayReportView(annotation, tabledata.rows().data().toArray(), ReportBase, root, groupid)`.
The second argument is **every row** (`amd/src/report.js:603`, `:683`, `:695`). The base
implementation ignores the rows (`amd/src/type/base.js:1468`). `ReportBase.getLogs(annotation,
userids)` (`base.js:1476`) posts `get_logs_by_userids` with a comma-joined id list.

Inventory, read from source. Every `local_iv*` now carries `amd/src`; `CLAUDE.md`'s note that five of
them ship only `amd/build` is out of date.

| Consumer | Override | Reads from the rows | What one page of rows would break | Migration |
|---|---|---|---|---|
| `local_ivquestion` | `amd/src/main.js:46`, `fbmain.js:73`, `utils.js:484` `buildQuestionReportStats` | `id`, `length` as the cohort size, every row | **The aggregates are wrong.** Cohort size, correct, partial and no-answer counts, and option counts would cover only the page. | Server aggregate per item and group, like `local_ivanalytics_get_report`. A vendor change. |
| `local_ivquiz` | `main.js:194`, `fbmain.js:236`, `utils.js:507` | `completionid`, `completeditems`, `id` | The report would cover only the completers on the page. How `applyQuizContent` uses the ids was not read. | Server-side list of completers per item, paged. A vendor change. |
| `local_ivform` | `amd/src/reportview.js:131` (via `main.js:830`, `fbmain.js:163`) | `id`; `find()` to attach row data to each submission | Submissions, charts and exports would cover only the page's users. | Drive the report from the submissions, resolving names for the ids found. A vendor change. |
| `local_ivpoll` | `utils.js:345` | `id`, first name, last name, email, only for the CSV | The CSV would drop submitters not on the page. The poll results are unaffected (`local_ivpoll_get_results`). | Resolve names for the submitters' ids. A vendor change. |
| `local_ivanalytics` | `main.js:695` | `length`, `fullname`, `picture(only)`, `id` for the user dropdown | Only the dropdown: it would list the page's learners. The figures come from `local_ivanalytics_get_report` (cmid, groupid, userid, time range), whose population the server derives. | A user search for the dropdown. It can opt in to paged mode first. |
| `local_ivpdfviewer`, `ivcourseactivity`, `ivhtmlviewer`, `ivreaction`, `ivvideotrack` | override, rows unused | — | Nothing. | Can opt in. |
| `local_ivannotation`, `ivaudiotrack`, `ivdecision`, `ivh5pupload`, `ivinlineannotation`, `ivofficeviewer`, `ivplaylist`, `ivtranscript`, `ivxpreward` | none | — | Nothing. | Inherit the base. |
| `mod_flexbook` | own `amd/src/report.js`, with the same `serverReportRows()` rule as this plugin's | — | Same contract: within the limit its whole group through `mod_flexbook_get_report_data`, above it the page rows only for a type declaring `reportScope = 'server'`. | Shares the server-side classes (section 12). |

The contract is kept by **never giving a type more than the threshold, and never fewer rows than its
population**:

1. At or below the threshold (hybrid mode, client side), the call is as today.
2. Above it, with a group selected whose population is at or below the threshold, the header click
   fetches that group's full rows through the existing, guarded `get_report_data_by_group`, then
   calls `displayReportView` with them. The group is whatever the report selected, so the content
   type and its `groupid` agree.
3. Above it, with a population still too large, a content type that declares
   `static get reportScope() { return 'server'; }` (the base returns `'rows'`) gets the page rows and
   the `groupid`. It is expected to derive its own population on the server. Every other type gets a
   localised "choose a group of up to N learners to see this report" body instead of the call.

Because of (3), no installed type ever receives a truncated population silently. `ivquestion`'s
statistics would otherwise be wrong without any error. The five vendor types that read rows need
work on their side to serve (3); until then, they serve 1 and 2.

`get_logs_by_userids` takes an unbounded id list. At 200k it would be about 1.4 MB of ids in a POST
and a 200k-element `IN`. Cap it at the threshold on the server: it is reachable today only from (1)
and (2).

## 6. Client features that assume every row

### 6.1 Bulk selection and reset

There is no select-all checkbox. Rows are selected through `input.bulk` (`report_base.js:1100`), and
the delete button appears for 1-20 selected rows (`:1394`). In server mode, DataTables Select loses
the selection on every draw, so keep the selected `completionid`s in a `Set` across draws and re-check
them in `rowCallback`. The 20-row cap stays: there is no "select all matching", which on 200k would
be a mass delete through one click. After a reset, call `ajax.reload(null, false)` instead of
mutating rows in place (`:1455-1466`). The same goes for the right-click delete of one interaction
(`report.js:521-535`) and the XP save (`report_base.js:980-1009`).

### 6.2 Outcome column

The cell is per row (`report_outcomes.js:66`) and works from the page's `outcomes`. The **summary**
modal aggregates `rows({search:'applied'})` (`:298`). In server mode it needs a server aggregate.
`outcome_mapping::report_ratings()` already reads every rating of the instance in one query, so the
summary is a count by grade item and scale value, restricted to the population. It is one new
method, but its cost at 200k was not measured. The per-learner modal (`:306-313`) works from the row.

### 6.3 Filter region

`renderFilterBox()` (`report_base.js:75-135`) builds the select and checkbox options from
`data.map(x => x[name])`, the distinct values over every row. `applyFilter()` (`:158-187`) applies
column regex searches. `registerSearchFilters()` (`:197`) adds one `$.fn.dataTable.ext.search`
function for custom-field date ranges and percentage thresholds. In server mode:

- The options of a select filter come from the server: `SELECT DISTINCT data FROM {user_info_data}`
  for the field, limited to the population, capped at 100 values. Above the cap, the filter becomes a
  text input.
- The filter values are sent as `filters` and translated to SQL per type: a range on a completion
  column, `EXISTS` on `user_info_data` for a profile field, the status filters of 3.2.
- `ext.search` is not registered in server mode: DataTables ignores it there, and leaving it in
  would only confuse the next reader.

### 6.4 stateSave

`stateSaveParams` (`report_base.js:1102`) already clears the search, the column searches and `start`.
Keep it, and also drop `order` when the saved column is not in the server's allowlist. The saved
state is per table id and URL; in server mode, the saved `length` must be clamped to 100.

### 6.5 Footer, detail navigation, export buttons

- `footerCallback` (`:1145-1212`) computes min, max, averages and percentages over the filtered
  rows. In server mode, the first draw and each change of search or filters ask for `aggregates`:
  one statement, 102-127 ms at 200k. Paging through the same filter does not ask again.
- The completion-detail modal's previous and next (`getCompletionDetailNavUsers`, `:488-500`) walk
  the filtered rows. In server mode, at the page boundary it pages the table (`page('next')`) and
  opens the first row of the new page.
- The copy, CSV and Excel buttons (`:1114-1135`) export the DataTable's rows, which in server mode
  is one page. They are replaced by the server export in both modes. Keeping the client export at or
  below the threshold would mean two exports producing different files. Copy goes in server mode.

## 7. Export

### 7.1 Measured at 200,002 rows

The export used `\core\dataformat::write_data()` with a callback per row: `fullname()`, `userdate()`
twice, `json_decode` of `completiondetails` and its strings, and six item cells.

| Source → format | Time | File | PHP heap peak | RSS high-water |
|---|---|---|---|---|
| Recordset → CSV | 13.6-14.2 s | 15.9 MB | 20.8 MB (flat) | 104 MB |
| Recordset → Excel (OpenSpout) | 26.3 s | 4.0 MB | 21.5 MB (flat) | — |
| Recordset → JSON | 8.9 s | 52.0 MB | **125 MB** (not flat) | 209 MB |
| Keyset chunks of 5,000 through `get_records_sql` → CSV | 15.6 s | 15.9 MB | 46 MB (one chunk) | 85 MB |

That is about 70 µs per row for CSV and 130 µs for Excel on this host. Most of it is PHP work per row,
not the database.

### 7.2 Design

- **The iterator uses keyset chunks, not a recordset.** Moodle's pgsql recordset is a
  `DECLARE ... CURSOR WITH HOLD` when `fetchbuffersize > 0`, and in an autocommit request the backend
  materialises the whole result (about 42 MB here) at the statement's commit. Under pgbouncer in
  transaction mode, `fetchbuffersize` must be 0 (`config-dist.php`); the recordset then loads the
  whole result into libpq memory, which is RSS outside `memory_limit`. Chunks of 5,000 rows ordered
  `(lastname, firstname, id)`, each taken after the previous chunk's last key, are short statements:
  safe under pgbouncer, servable by a replica, bounded in RSS (85 MB measured), and the same on
  MariaDB. The price is 10 % more time.
- **Synchronous up to `reportexportsyncmax` rows (default 25,000).** The export uses
  `\core\dataformat::download_data()`, which streams and closes the session first. At the measured
  rates, 25k rows are about 1.8 s of CSV or 3.3 s of Excel. That is far from the balancer's 240 s, and
  it holds a web worker for seconds rather than minutes. The page fetches it as a blob
  (`amd/src/report_tab_export.js`) instead of posting the form, so it can show progress at once and
  re-enable the buttons when the file has arrived; the name comes from `Content-Disposition`.
  `report_export.php` refuses a population above the limit.
- **Above it, the export is bound to the tab** (owner's decision, 2026-10-19; it replaced an adhoc
  task that wrote a file, notified the requester and kept the file for 24 hours). The tab calls
  `mod_interactivevideo_get_report_export_chunk` (instance id, group, cursor = last user id, chunk size
  capped at 5,000) until it answers `done`, shows "N of M learners" from the first chunk's `total`, has
  a Cancel button that stops between chunks, writes the CSV (UTF-8 BOM) or XLSX (inline strings, zipped
  by the bundled JSZip) and downloads it through an object URL. The service checks the instance's
  context, `viewreport` and `resolve_report_group()` on every call, writes nothing, is declared
  `readonlysession` and closes the session itself, so the teacher's other tabs never wait on it. Its
  keyset is the user id alone (the tab carries one integer between calls); the streamed file keeps the
  name order. Nothing is stored on the server, so there is no file area, retention, notification or
  privacy declaration; a closed tab leaves nothing behind. The browser's memory is the cost: measured in
  Node 22 (V8), an XLSX of 200,000 learners and 15 columns peaked at 517 MB and a CSV at 139 MB, so the
  page estimates the peak from learners × columns and warns above 256 MB before it builds the file.
- **Columns** mirror today's exportable ones: name, identity fields, custom fields formatted,
  started, completed, %, XP, outcomes, one cell per interaction. The interaction cell is the
  `reportView` stored in `completiondetails`, run through `html_to_text()`. This is a **parity gap**:
  the client export today renders the cell through the content type's JavaScript `renderReportView()`,
  which can differ from the stored HTML. Types that need a richer export cell would need a PHP hook,
  for example `report_export_cell(stdClass $detail): string` on the content type's PHP class.
- **Formula escaping.** Every offered format, CSV included, extends `spout_base`, which runs
  `\core\dataformat::escape_spreadsheet_formula()` on each data cell (`spout_base.php:128`, 4.5 and
  5.3). The header row is written without it (`start_sheet()`), so the export escapes its headers,
  where interaction titles and profile field names can start a formula. The tab-bound export gets
  both escapes on the server (`report_export::chunk()` and `get_columns()`) and writes every cell
  verbatim.
- **Excluded formats.** The JSON and HTML formats are not offered: the JSON writer's heap grew to
  125 MB.
- **What the infrastructure needs.** A web service and its lang strings. The background design needed
  a message provider, a file area with its privacy declarations, an adhoc and a scheduled task; the
  upgrade to `2026101902` deletes the files and waiting tasks it left.

## 8. Interim guard (shippable first)

Until paging ships:

- `get_report_data_by_group` (the `ajax.php` action) counts the population first. Above
  `reportmaxlearners`, it throws a `moodle_exception` with a localised message, and the client shows
  it. It does not try to build 200k rows and die at `memory_limit` after 8 s of CPU.
- `report.php` uses the same count to disable "All participants" in the group selector, and selects
  the first allowed group when the population is too large. A course with no groups, or a group
  above the threshold, gets the message and the server export (section 7), so that the data is
  still reachable. That is why the export ships with the guard.
- `get_logs_by_userids` caps its id list at the threshold (section 5).

The count is 18-44 ms. The guard's only risk is a course just above the threshold losing its
"All participants" view until paging ships. The setting allows 0 (no limit) for a site that prefers
today's behaviour.

## 9. Load on the whole infrastructure

One report view of 200k learners:

| | Today | Paged (name order) | Paged (completion sort) |
|---|---|---|---|
| Database | 1.5 s, 2.56M buffer hits; 42 MB materialised by the WITH HOLD cursor | 1-5 ms page + 18-44 ms count | 0.1-0.25 s page with a 7-10 MB temp spill per worker + count |
| PHP | 8-11 s CPU, 623 MB heap, dies at 512M | ~2 ms, +0.15 MB | same |
| Network | 102 MB (≈7 MB gzipped) through the balancer | 27 KB per page | same |
| Browser | ~180 MB heap before DataTables | one page | one page |

- **Read replicas.** Moodle sends a request's `SELECT`s to the replica (`dboptions['readonly']`) until
  the request writes a table. The page service writes nothing, so pages and counts land on the
  replica. The DataTables search fires one count per change (after `searchDelay`), and paging fires
  one page query.
- **Parallel workers.** The deep-offset and sort queries use 2 parallel workers by default: three
  backends' CPU for one teacher click. On a busy primary, `max_parallel_workers_per_gather` is the
  site's lever. Serial figures are given in 4.2 for that case.
- **pgbouncer.** The page and count use `get_records_sql`: no cursor, safe in transaction mode. The
  export chunks are the same. Nothing in this design needs `fetchbuffersize > 0`.
- **Balancer timeout.** No synchronous request in this design approaches 240 s. The longest is a
  50k-row synchronous Excel export, about 6.5 s at the measured rate.
- **Cron nodes.** Not used by the export: above the limit the tab builds the file, from 40 chunk calls
  of about 0.4 s each at 200k learners (estimated from the 70 µs a row measured above).

## 10. Phases and stop points

1. **Guard + server export** (sections 7 and 8). Independent of the table. It makes 200k courses
   usable (per group, plus the export) and removes the out-of-memory risk. It needs the
   `security-diff-read` skill (file serving, capabilities) and an MDL Shield review if the owner
   asks for one.
2. **Paged table** (sections 3, 4 and 6) in hybrid mode, with the `reportScope` opt-in and the
   group-scoped `displayReportView` (section 5).
3. **Vendor content types** move to server aggregates (`ivquestion`, `ivquiz`, `ivform`, `ivpoll`;
   `ivanalytics` for its dropdown) and declare `reportScope = 'server'`. This work is outside this
   repository.
4. Optional: the per-item table of 3.3, if filtering by interaction is wanted.

## 11. Questions for the owner

1. The default threshold: 25,000 for the guard and the hybrid switch, and 50,000 for synchronous
   export. Are those right for production, given its `memory_limit` and worker count?
2. The default order on large courses: name (1-5 ms per page) instead of `timecreated DESC`
   (0.1-0.14 s per page)?
3. The copy button disappears in server mode. Is the server export (CSV or Excel) enough?
4. Is filtering by an interaction's result needed, which is the per-item table of 3.3?
5. Export retention of 24 hours? (Settled: nothing is stored; the export is bound to the tab.)

## 12. Shared with mod_flexbook

Since version `2026102100` the server-side table and the export serve `mod_flexbook`'s report as well.
The owner chose to share the classes rather than copy them into the sibling, whose `classes/util.php`
shares nothing with its parent and where every port has to be re-checked by hand against its id
convention.

**The module descriptor.** `classes/local/report_module.php` carries every fact the two modules do not
share, and the shared classes read nothing module-specific from anywhere else:

| Fact | mod_interactivevideo | mod_flexbook |
|---|---|---|
| Instance table, outcome `itemmodule` | `interactivevideo` | `flexbook` |
| Completion table | `interactivevideo_completion` | `flexbook_completion` |
| Its `cmid` column holds (`completion_cmid()`) | the **instance** id | the **course module** id |
| The id the report services take (`service_id()`) | the instance id (`cmid`, `instanceid`) | the course module id (`cmid`) |
| Page service | `mod_interactivevideo_get_report_page` | `mod_flexbook_get_report_page` |
| Export chunk service, id parameter | `mod_interactivevideo_get_report_export_chunk`, `instanceid` | `mod_flexbook_get_report_export_chunk`, `cmid` |
| Streamed export page | `/mod/interactivevideo/report_export.php` | `/mod/flexbook/report_export.php` |
| `reportfields` setting | `mod_interactivevideo` | `mod_flexbook` |
| Column header strings | its own | its own where it has them, else this plugin's (`get_string()`) |
| Interactions read through | `\interactivevideo_util` | `\mod_flexbook\util` |

Outcome grade items are keyed by instance id in both, so the module name and `$cm->instance` are all
`outcome_mapping` needs. `reportmaxlearners` and `reportexportsyncmax` stay this plugin's settings for
both: one limit per site, not one per module. `report_population` needs no descriptor; it counts by
course and group.

`report_page`, `report_rows`, `report_export` and `report_export::template_context()` take the
descriptor as their last, optional argument and default to `report_module::interactivevideo()`, so every
existing caller here is unchanged. `tests/report_module_test.php` builds a course-module-keyed descriptor
over this plugin's tables, on an activity whose course module id is not its instance id, and shows the
page, the footer and the export each read the row the declared key selects and not the other.

**The web services.** Each module has its own pair, because the access checks are the module's: its
`resolve_*` helper, its `viewreport` capability, `resolve_report_group()` (which flexbook's util
inherits). After those checks the flexbook services call `get_report_page::respond()` and
`get_report_export_chunk::respond()` with their own descriptor, and reuse this plugin's parameters
(`parameters()`, with their own id description), window checks (`require_window()`) and returns.
Both flexbook services are `readonlysession` and close the session after the checks.

**The JavaScript.** `report_base.js`, `report_picture.js` and `report_sort.js` needed nothing: the server
mode is opt-in through `getDataTableOptions({serverSide})`, the pictures are drawn from the fields any
row carries, and the interaction sort value already reads `completeditems` both as objects with an `id`
(this plugin) and as plain ids (flexbook). `report_tab_export.js` reads the chunk service, the name of
its id parameter and the id from the export form (`data-chunkservice`, `data-chunkidparam`,
`data-chunkid`, from `template_context()`), with this plugin's service as the fallback. Flexbook's own
`report.js` gets its page service from `report.php` and renders the `reportexport` template through its
`reporttable`.

**What differs between the two rows.** The shared shaper passes `completeditems` and `completiondetails`
as stored, so a flexbook row keeps flexbook's plain-id `completeditems`. Flexbook's client mode still
renders the picture markup on the server (`mod_flexbook\util::get_report_data_by_group()`); its server
mode gets picture fields and draws them through `report_picture.js`, which gives every row the same
`picture` and `pictureonly` strings either way, so the content types that read them see no difference.

## 13. Not measured

- MariaDB plans and timings.
- DataTables in a real browser, in server mode or at 25k rows in client mode (no login in the
  harness).
- Custom-profile-field filters (`EXISTS` on `user_info_data`) and the outcome summary aggregate at
  200k.
- Committed data: the WITH HOLD materialisation in autocommit is inferred from PostgreSQL semantics,
  as in the earlier note.
- Production's `work_mem`, `shared_buffers` and replica lag.
- `local_ivquiz`'s `applyQuizContent` use of the ids.
