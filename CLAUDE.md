# Claude instructions for `mod_interactivevideo`

This file is auto-loaded as context whenever Claude works in this plugin's
directory tree. It captures the **Moodle development standards** this plugin
follows so future edits stay in the same style and pass CI on the first try.
The conventions are largely shared with the sibling plugins
`block_feedback_tracker` and `local_dimensions`; this file keeps only what is
true here and the gotchas specific to this activity module.

Plugin context: a Moodle **activity module** ("Interactive Video") that plays a
video and overlays timed **interactions** (items) authored on a timeline.
Learners' progress is tracked per interaction. It defines **six tables**
(`interactivevideo`, `interactivevideo_items`, `interactivevideo_completion`,
`interactivevideo_log`, `interactivevideo_settings`, `interactivevideo_defaults`)
and a **subplugin type `ivplugin`** (content types live in `plugins/`). It
supports Moodle **4.0 through 5.2** (`$plugin->requires = 2021112800`,
`$plugin->supported = [400, 502]`). Development happens on Moodle 5.1.

> **PHP 7.4 compatibility is mandatory.** CI runs PHP **7.4** on Moodle 4.0/4.1.
> Do **not** use 8.0+ syntax: no `match`, no nullsafe `?->`, no named arguments,
> no enums, no constructor property promotion, no `str_contains`/`str_starts_with`
> assumed (avoid or guard). Arrow functions (`fn() =>`), `??`, nullable params
> (`?type`) and spread are fine (7.4). When in doubt, match the surrounding code.

## Commands

Run from the dev Moodle root (`/Volumes/N1TB/dev/github/moodle`; 5.x split
layout: webroot under `public/`). This plugin's repo lives **inside** the tree at
`public/mod/interactivevideo`, with a convenience symlink at
`/Volumes/N1TB/dev/github/moodle-mod_interactivevideo` pointing here. Core CLI
scripts live in `admin/cli/` at the repo root, **outside** `public/`; plugin CLIs
resolve `public/config.php` via `__DIR__/../../../config.php`.

| Command | What it does |
|---------|--------------|
| `npx grunt amd --root=public/mod/interactivevideo` | Rebuild `amd/build/**/*.min.js` (+ `.map`) from `amd/src/`. Required before committing JS. This version's Gruntfile uses **rollup**. |
| `npx eslint public/mod/interactivevideo/amd/src` | Lint JS (the only local-verifiable gate besides grunt). |
| `xmllint --noout --schema public/lib/xmldb/xmldb.xsd public/mod/interactivevideo/db/install.xml` | Validate XMLDB. |
| `php admin/cli/purge_caches.php` | Purge caches (core CLI at repo root, outside `public/`). |

**Do not use a symlink path as `--root`** — the Moodle Gruntfile resolves real
paths (`fs.realpathSync`), so a symlinked plugin resolves outside the tree and
component detection fails. The plugin must be a **real directory** under
`public/mod/`. Grunt auto-detects the component by scanning `public/mod/*`
(via `.grunt/components.js`), so no manual registration is needed.

`amd/build/**` is **tracked in git** (96 artefacts) — Moodle serves the compiled
output, not `amd/src`. Every `amd/src` edit must ship its rebuilt `.min.js` +
`.map` in the same commit, plus a `version.php` bump so the JS cache revision
changes. For the JS dev loop, set *Site admin → Development → Debug = DEVELOPER*
and *cachejs = off* to serve `amd/src` directly.

## Testing & CI

CI is the **moodle-an-hochschulen/moodle-workflows** reusable workflow, called once
per supported Moodle branch in [`.github/workflows/ci.yml`](.github/workflows/ci.yml)
(`ci-401` … `ci-502`; 4.01 is the oldest the MAH matrix supports and the only one
still covering PHP 7.4). The highest branch (5.02) runs the full PHP × DB matrix; the
rest pass `one-db-only: true` (PostgreSQL). **Update those calls when `version.php`
`$plugin->supported` changes.** Each job runs `moodle-plugin-ci`: `phplint`, `phpmd`,
`phpcs`, `phpdoc`, `validate`, `savepoints`, `mustache`, `grunt` (incl. stylelint),
then `phpunit` + `behat`. Treat phpcs/phpdoc warnings as failures — eyeball them
against the rules below.

There is **no local PHPUnit/phpcs/behat runner** here (no test DB, no moodle-plugin-ci
checkout) — verify those by pushing. Only `grunt`/`eslint` are checkable locally.

## Code layout

```
view.php                     Learner player page
interactions.php             Author/edit interactions on the timeline (edit UI)
report.php / manage.php      Teacher report + management
ajax.php                     AJAX endpoint (save_progress, get/save_log, deletes, …)
lib.php                      Mod API hooks (add/update/delete instance, completion, reset, …)
locallib.php                 interactivevideo_util — NON-namespaced util class (DB/progress/log)
mod_form.php                 Activity settings form
settings.php                 Admin settings (enablecontenttypes, reportfields, …)
classes/
  completion/                custom_completion (completionpercentage + watchtillend rules)
  courseformat/              overview integration
  event/                     plugin events
  form/ output/ privacy/     forms, renderables, GDPR provider
  plugininfo/                ivplugin subplugin-type manager
plugins/                     ivplugin SUBPLUGINS (content types): chapter, contentbank,
                             iframe, richtext, skipsegment (each its own subplugin)
cli/                         maintenance scripts (e.g. reconcile_completion.php)
db/                          install.xml, upgrade.php, access, caches, subplugins.json, …
amd/src/                     AMD modules (rollup); amd/build/ committed minified output
templates/                   Mustache (server-rendered UI)
lang/{en,km,pt_br}/          English (canonical) + Khmer + Brazilian Portuguese
backup/                      backup/restore (moodle2)
tests/                       PHPUnit (advanced_testcase)
```

## Progress / completion data model (read before touching `save_progress`)

This is the core of the plugin and the source of the subtlest bugs. Three
tables interact, written by `interactivevideo_util::save_progress()`
([locallib.php](locallib.php)), driven by `toggleCompletion()` in
[amd/src/type/base.js](amd/src/type/base.js):

- **`interactivevideo_completion`** — one row per `(cmid, userid)`. Stores
  `completeditems` (JSON array of completed annotation ids), `completiondetails`
  (JSON array of per-item JSON strings, each `{id, hasDetails, xp, timecompleted(ms), …}`),
  `completionpercentage`, `xp`, `timecompleted`.
- **`interactivevideo_log`** — one row per logged interaction (only written when
  the item has `hasDetails`), keyed by `annotationid + userid + completionid`.
- Core **`course_modules_completion`** — the activity completion checkmark,
  computed by `classes/completion/custom_completion.php` from `completeditems`.

**Order of writes:** completion first, then log (both wrapped in a
`start_delegated_transaction()`). The two must never diverge.

### Invariants / gotchas (hard-won)

- **Never overwrite `completeditems` with the client's full array.** `save_progress`
  merges **server-side** per toggled id (remove-then-add by `$completion->id`),
  mirroring the `completiondetails` and log handling. Trusting the client's
  snapshot caused a last-write-wins race that left **orphan log rows** (item in
  `log`, missing from `completion`). Keep all three (completeditems, completiondetails,
  log) updated together and idempotently.
- **`xp`/`completionpercentage` are recomputed server-side** (xp = sum of
  `completiondetails[].xp`; percentage rescaled from the client's self-consistent
  `count/percentage` pair so the gradable denominator cancels — no extra query).
  The gradebook **grade** is rescaled by the same xp ratio.
- **`get_or_create_completion()`** is the single create path (used by
  `get_progress` and `save_progress`). The create is serialised by a
  `\core\lock\lock_factory` lock per `(cmid, userid)` (only on the create path —
  zero cost when the row exists). There is **intentionally no UNIQUE index on
  `(cmid, userid)`** (would need a heavy dedupe migration on large sites).
- **`cli/reconcile_completion.php`** rebuilds drifted completions from the log and
  **merges duplicate completion rows**. Flags: `--dry-run`, `--cmid=N`,
  `--update-completion-state` (refreshes `course_modules_completion`; fires
  completion events), `--backdate-completion` (sets the historical completion date).
  It is idempotent; scope with `--cmid` on large tables.
- **Activity completion date is `course_modules_completion.timemodified`.**
  `update_state()` always stamps `time()`; to backdate you must `set_field` it
  afterwards. Only the activity row is backdatable — course-level aggregation and
  events still use the current time.
- **`mark-undone` deletes the log row** for that item — so a surviving log row
  means the item is currently completed (the assumption the reconcile relies on).

## Completion model (`classes/completion/custom_completion.php`)

Custom rules: **`completionpercentage`** (complete when completed *relevant* items
÷ relevant items × 100 ≥ the configured percentage; relevant = `hascompletion=1`,
within the video's start/end, excluding `skipsegment` ranges) and **`watchtillend`**
(`interactivevideo_completion.timeended > 0`). Subplugins can add rules via their
`ivcompletion` class. Enabled content types come from
`get_config('mod_interactivevideo', 'enablecontenttypes')`.

## Subplugins (`ivplugin`)

`db/subplugins.json` declares type `ivplugin` → `mod/interactivevideo/plugins`.
Each content type (chapter, contentbank, iframe, richtext, skipsegment, plus
external `ivplugin_*` repos) is its own subplugin with its own `version.php`,
`lang`, optional `classes/ivcompletion.php` (completion rule) and AMD. The host
catalogue is `plugins.json`.

## Coding style

### File header & MOODLE_INTERNAL
GPL block, then a file docblock with `@package mod_interactivevideo`,
`@copyright`, `@license` (no `@author`). Use
`defined('MOODLE_INTERNAL') || die();` in every file **with side-effects**
(procedural files, `db/*.php`, files using globals/`require_once`). **Omit** it in
pure namespaced single-class files (the `moodle.Files.MoodleInternal.MoodleInternalNotNeeded`
sniff fails otherwise). Match the surrounding files (no `declare(strict_types=1)`).

### Naming
- Namespaced classes under `classes/` are `mod_interactivevideo\<sub>\…`,
  `lower_snake_case`. `locallib.php` deliberately keeps the **non-namespaced**
  `interactivevideo_util` util class — extend it there, don't namespace it.
- **PHP variables are lowercase only** (`$completeditems`, `$gradeiteminstance`) —
  no camelCase (`...VariableNameLowerCase` sniff). JS uses camelCase (JS convention).
- Frankenstyle prefix on globals/functions: `mod_interactivevideo_*` /
  `interactivevideo_*`. Constants `UPPER_SNAKE_CASE`.

### CodeSniffer / PHPDoc rules that routinely bite (pre-empt at write time)
1. Every class/method/property/constant has a `/** */` docblock; `@param`,
   `@return`, `@throws` explicit. `@param` array types must be plain `array`
   (a shape/generic breaks var-pairing → "incomplete parameters list"). Properties
   need `@var`.
2. PSR-2 multi-line calls: `(` last on its line, one arg per line, `)` on its own
   line at call indent.
3. Inline `//` comments: one space, capital first letter, terminal punctuation.
   Lowercase/multi-line commentary → `/* … */`. **Never write to-do or
   merge-conflict tokens literally** — the leftover checker scans every file (docs
   included).
4. Exactly one space around `===`/`!==`/`?`/`:`; no column alignment.
5. Multi-line `if`: first expression on the line after `(`, `)` on its own line.
6. Line length: hard max **180** (error), soft max **132** (warning → fails
   `phpdoc --max-warnings 0`).
7. Drop trailing `//` comments containing `=`/PHP-looking text (`CommentedOutCode`).
8. **Dynamic string keys**: don't `get_string('foo_' . $x, …)` — the checker
   can't verify constructed ids; use a literal `switch`/`match`→fixed key.

## Database (XMLDB)
- Every `<FIELD>` needs explicit `SEQUENCE="true|false"` (XSD fails otherwise).
- Upgrade steps end with
  `upgrade_mod_savepoint(true, <version>, 'interactivevideo');` — match `<version>`
  to the `version.php` bump.
- **Cross-DB (CI runs PostgreSQL + MariaDB):** `get_records()` returns **string**
  ids/numerics under both drivers — cast `(int)`/`(float)` when typing matters.
  Avoid `SELECT :literal FROM t` (PG infers text) and `ORDER BY … NULLS FIRST`
  (use `COALESCE(col, 0)`). For `get_records_sql` with `GROUP BY`, the first
  column becomes the array key and **collides on non-unique keys** — use
  `get_recordset_sql` (materialise then `close()`) when the group key isn't unique.

## Lang strings
`lang/en/interactivevideo.php` is canonical; `lang/km` and `lang/pt_br` mirror it.
When adding a string, add the English key and keep the others in sync. Capability
lang keys drop the `mod/` prefix (`interactivevideo:<capname>`); cache defs need
`cachedef_<name>`.

## AJAX / progress endpoints
`ajax.php` is the single AJAX router (`action` switch), each case
`require_capability` then calls an `interactivevideo_util::*` method and echoes
JSON. `save_progress` reads only `res.overallcomplete` on the client, so changing
the returned completion record server-side is safe. Params use `required_param`
with strict `PARAM_*` types.

## PHPUnit tests
`tests/<thing>_test.php`; namespace `mod_interactivevideo`; class extends
`\advanced_testcase`; `@covers` on the class docblock; `$this->resetAfterTest()`
in any DB test; `$this->setUser($user)` so `isguestuser()`/`$userid==1` paths
don't divert into the session branch. Cast `get_records()`/generator ids to
`(int)` for typed signatures. No local runner — tests are validated in CI.

## Git / version.php
The plugin is its **own git repo** (`main`) nested inside the Moodle checkout —
run git from the plugin dir or `git -C public/mod/interactivevideo …` (`cd`
doesn't persist between Bash calls; the shell cwd resets each call). Bump
`$plugin->version` for any change that ships JS or alters behaviour (purges
caches). When resolving conflicts on the `$plugin->version` line, keep the
**higher** number.

## When in doubt
Follow the patterns in existing files. The codebase is internally consistent — if
a new file feels like it matches no existing shape, re-examine the approach.
