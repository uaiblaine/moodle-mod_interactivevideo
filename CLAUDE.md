# mod_interactivevideo — working notes

Private fork of `sokunthearithmakara/moodle-mod_interactivevideo`, used for security remediation work.
Written in English to match the rest of the repository; the maintainer works in Portuguese, so answer in
Portuguese unless asked otherwise.

## Agent orchestration budget (fleet rule, repeated here on purpose)

Section 6 of `~/dev/CLAUDE.md` (`moodle-dev/CLAUDE.fleet.md`) is the authority and says why.
This short copy reaches sessions that do not load that file: cloud sessions and checkouts
outside `~/dev`. Every subagent gets the model and effort of its role from its agent
definition, and none runs on the session model.

| Role | model | effort | agent |
|---|---|---|---|
| Mechanical sweeps, greps, renames, counts, log reading | `haiku` | `medium` | `fleet-sweeper` |
| Checklists against evidence (handoff counts, spec lines against a sweep log, lang lockstep) | `haiku` | `high` | `fleet-checker` |
| Readers, measurers, graders | `sonnet` | `medium` | `fleet-reader` |
| Refuters and verifiers of a blocking finding | `sonnet` | `high` | `fleet-verifier` |
| Well-scoped implementation (established cause, settled design, written recipe) | `sonnet` | `medium` | `fleet-fixer` |
| Non-trivial implementation (open design, several files, long tasks) | `opus` | `medium`, `high` for tier 3 | `fleet-implementer` |
| Consolidators, critics, estimators, ADR and documentation drafters | `opus` | `medium` | `fleet-synthesist` |

- Launch the `Agent` tool with `subagent_type: "fleet-*"`; the definition carries the role's
  model and effort (`mdl claude-setup` installs them). Where they are not installed, pass
  `model` and `effort`. Aliases only; never `fable`; raise an implementer to `high` for a tier-3
  change (SQL, upgrade steps, privacy, web services, authentication, capabilities, file serving),
  to `xhigh` only for a long-horizon task whose prompt says why; never `xhigh`/`max` on Sonnet or
  Haiku.
- No long command inside a subagent: `mdl ci --matrix`, `mdl mutate` and Behat run from the
  main session in a background Bash command; a subagent runs the fast gate its prompt names and
  reports the command with its counts.
- Workflows only on the user's opt-in, every `agent()` with `agentType: 'fleet-*'`, under 10
  agents. Advisor off by default.
- Check once, in proportion: the tests of what you changed once, the tier's gate once on the
  final head, no benchmark or re-run of a passing test unless asked. Checks a rule requires
  (refusal tests, mutation sweep) stay, and a tier-3 change or a bug that is hard to reproduce
  gets as much checking as it needs.
- Do what was asked; list other work worth doing at the end and leave it alone. The same defect
  at a sibling is part of the fix.
- Think independently: another agent's finding or objection is a claim to check against the
  source, not an order, and only the owner authorises a commit, a push or a merge.

## Traps in this codebase

Read this section before changing any `ajax.php` action or anything that resolves an id.

**`cmid` is almost never `course_modules.id`.** In the columns `interactivevideo_completion.cmid`,
`interactivevideo_log.cmid` and `interactivevideo_items.annotationid`, and in most `cmid`/`id`
parameters of `ajax.php`, the value is the **interactivevideo instance id** (`interactivevideo.id`,
i.e. `$cm->instance`). `db/install.xml` documents this incorrectly, declaring foreign keys to
`course_modules`. The known exceptions, where the value really is `course_modules.id`:

| Site | Meaning |
|---|---|
| `get_cm_completion`, param `cmid` | `course_modules.id` |
| `download_annotations`, param `cmid` | `course_modules.id` |
| `import_annotations`, param `fromcm` (paste flow only) | `course_modules.id` |
| `interactivevideo_watchsession.cmid`, `interactivevideo_watchsummary.cmid` (watch analytics) | `course_modules.id` |

The import-modal flow sends an *instance* id in that same `fromcm` parameter, so the parameter is not
usable for authorisation at all. Verify each site before choosing between
`get_coursemodule_from_instance()` and `get_coursemodule_from_id()`.

**`prop` is not a database column.** It is attached client-side by the editor
(`amd/src/editannotation.js`). Never resolve a content type class from it — resolve from the row's own
`type` column via `interactivevideo_util::get_contenttype_class_map()`. Reading a class name from
request data also lets a caller instantiate arbitrary classes.

**The content-type class map is the admin's *enabled* list, not an inventory.**
`interactivevideo_util::get_contenttype_class_map()` is built from `get_all_activitytypes(true)`, which
reads the `enablecontenttypes` setting and additionally filters on `can_used()`. Upstream 1.9.3 turned
that setting into a one-click modal and put a licensing gate behind `can_used()` for the paid types, so
the map now shrinks at runtime for reasons unrelated to what is installed. `import_annotations_with_report()`
checks every row's type against it before the first insert, after the source's access check, and leaves a miss
out, naming it in the report the editor shows (owner's decision, 2026121306; from 2026112002 a miss refused the
whole import; before that the row was inserted, `copy()` never ran and its embedded files stayed in the source
context). Never insert a row whose type misses the map; any other lookup miss is an error to surface.

**This plugin has dependants, and they inherit from it.** `mod_flexbook` declares
`class util extends \interactivevideo_util` and redeclares **30 of its methods** (measured
2026-08-15; the figure was 18 when first written), adding 20 more of its own, and all nineteen
`local_iv*` content types extend `\mod_interactivevideo\form\base_form` or `\ivplugin_richtext\main`.
So **changing the signature of any public method in `interactivevideo_util` is a fatal error in
another plugin**, not a local one — PHP requires an override to accept everything the parent accepts,
so even adding an *optional* parameter breaks it, and the failure surfaces as
`Declaration of ... must be compatible with ...` while the admin settings tree loads, which takes the
whole site down rather than just this activity. Add a new method instead, as
`save_defaults_for_course()` does. None of flexbook's 30 overrides calls `parent::`, and this class
dispatches internally through `self::` 78 times against a single `static::`, so those overrides are
reached only when flexbook's own code enters at them — do not assume a change here propagates there,
in either direction.
The dependants live at `~/dev/moodle-local_iv*` and `~/dev/moodle-mod_flexbook`. They are mounted
through `plugins.conf`, so a stack that starts is some evidence they still load — but this repo's own
CI installs none of them, so grep them before touching anything public and do not expect a green
matrix to have noticed.

**Five dependants ship no `amd/src` at all** — `local_ivanalytics`, `ivaudiotrack`, `ivplaylist`,
`ivtranscript`, `ivvideotrack` carry only `amd/build`. Their bundles name
`mod_interactivevideo/type/base` in the AMD header, so anything inherited reaches them at runtime with
no rebuild; anything needing an edit on their side **cannot be made here at all**. That asymmetry is
the deciding constraint on every client-side change: a change to the *transport* inside
`renderContent()`/`Base.render()` is free across all nineteen, a change to the *shape* those return —
or to the `$arg` array `get_content()` receives — breaks all nineteen at once and is unfixable for
those five. The keys the fourteen overriding `get_content()` implementations actually read are
`id, content, contextid, title, xp, char1, char2, text1, text2, intg1, advanced, iframeurl` plus the
two synthesised ones, `plugin` and `editmode`.

**The paid content types arrive as zips, and since 2026-08-14 each has a local git repository.**
Eleven of them (`ivanalytics`, `ivaudiotrack`, `ivcourseactivity`, `ivform`, `ivplaylist`, `ivpoll`,
`ivquestion`, `ivquiz`, `ivreaction`, `ivtranscript`, `ivvideotrack`) are delivered as archives
rather than cloned, and a delivery used to replace the directory whole: on 2026-08-14 seven of them
changed and the only evidence was an mtime, which is why they were re-audited from scratch rather
than reviewed as a diff. Each now has a repository on `main` with no remote, whose first commit
records the release it arrived as. **After a delivery, read
`git -C ~/dev/moodle-local_<name> status` and review the diff before auditing anything** — and clear
the working tree (keeping `.git`) before extracting, because unpacking over the directory leaves
behind files the vendor removed. The free ones are clones of the author's public repos on `master`
and already had history.

**Not every key in the fragment `$arg` is a column.** The content types read `editmode` alongside the
real columns, and `plugin`, neither of which is stored — `local_ivannotation`, `local_ivform` and
`local_ivinlineannotation` set `editmode` in their own JS to ask for the draft file area while their
edit form is open. Anything that rebuilds `$arg` server-side has to supply both. `editmode` is now
also gated on `mod/interactivevideo:edit`, so it reflects what the caller may do rather than what they
asked for.

**Interaction rows reach a learner only through the projection.** A content type's `learner_item()`
strips what a viewer without `:edit` may not read, and `$servergraded` makes `save_progress` refuse the
browser for that type, whose grader records through `record_graded_completion()`. The contract, every
path that projects and what is left to the content types: `docs/server-graded-items.md`. A new path that
sends interaction rows or builds a `get_content()` `$arg` goes through `get_items_for_viewer()` or
`project_item_for_viewer()`, and `tests/server_graded_items_test.php` names each existing one.

**Moodle AJAX errors return HTTP 200.** `AJAX_SCRIPT` plus `core_renderer_ajax::fatal_error()` means a
thrown exception reaches jQuery's `success` handler. Any JS calling `ajax.php` must inspect the body
for the `error`/`errorcode` shape before treating a response as success. The interaction render is the
one player call that does **not** go through `ajax.php` any more — it is the web service
`mod_interactivevideo_get_interaction_content`, so `core/ajax` gives it the standard envelope and
`renderContent()` needs no sniffing.

**`ajax.php` declares `READ_ONLY_SESSION`, so two actions are special.** Anything reading or writing
`$SESSION` from an action other than `get_progress` and `save_progress` is silently dropped on a site
with `$CFG->enable_read_only_sessions`, and `error_log`ged as "defined READ_ONLY_SESSION but the
following SESSION attributes were changed". Those two call
`\core\session\manager::restart_with_write_lock(false)` at the top of the file — **before**
`require_login()`, because the restart re-reads the session and would otherwise discard what
`require_login()` put in `$USER`. A new action that needs `$SESSION` joins that list, which is the
same list the `write_close()` below already excludes. Nothing in PHPUnit observes any of this: sessions
are inactive there, so the two calls are unfalsifiable by the suite and only a real request tells you.

**The `$SESSION` write that breaks a read-only session is core's, in `require_login()` itself.** With
`$preventredirect` false it runs `user_not_fully_set_up($USER, true)` — the **strict** arm — which
memoises its own result as `$SESSION->fullysetupstrict = time()` (`lib/moodlelib.php:3057`, and the
branch that selects it at `:2407`). So a script declaring `READ_ONLY_SESSION` and calling
`require_login()` plainly writes the session on **every** request: an `error_log` line each time, and
a memo that can never persist, so the required-custom-fields query runs per request instead of hourly.
The declaration then makes the site slower, which is the opposite of the point. Core's own services
never meet it because `external_api::validate_context()` always passes `preventredirect`. Pass it here
too — but only when the caller already has a session, because without one `preventredirect` returns
before the `pre_loginpage_hook()` auth sequence, and that caller is reachable wherever guest access is
on. **A sweep of the plugin for `$SESSION` is not the check that matters; the check is what core does
between `config.php` and the `write_close()`.**

**Authorisation must come from the object.** `ajax.php` receives a `contextid` chosen by the caller.
Derive the course module and context from the instance, item or completion record being acted on, using
the helpers in `locallib.php`: `resolve_instance_context()`, `resolve_item_context()`,
`resolve_completion_context()`, `require_user_access()`. A handful of actions genuinely cannot derive a
context (`format_text`, `get_from_url`, `get_vdocipher`, `fragment_getcontent`); those constrain the
supplied context level and require a capability appropriate to it.

**Not every endpoint is authoring-only.** `get_from_url` sits on the learner playback path — roughly
nine providers resolve oEmbed metadata through it inside the player's `load()`. `format_text` renders
content-bank pass/fail feedback on a path that only runs for non-editors. `update_videotime` backfills a
duration on first view, often by a student. Raising these to an edit capability breaks learners.

**What follows the progress is written by `\mod_interactivevideo\local\learner_results`, never by the writer.** The
grade, the outcome ratings and core's activity completion come after the completion lock, because they can take seconds,
so two writers can reach them in the opposite order of their commits. `derive()` takes the learner's results lock, reads
the row again from the primary and writes the three from it (since 2026122300; `mod_flexbook` has its own `derive()` over
the same lock, and calls `serialise()`, so its signature is a public one). Take it with no completion lock held. A new
writer of a completion row calls it after its commit; `learner_results_test::test_the_writers_of_a_grade_are_the_ones_known`
fails on a `grade_update()` or `rate_user()` elsewhere. `grade_sync::MODE_RESCALE` takes the same lock and scales each raw
grade from the bounds its own row records, never by one factor for all (core's helper turned "no grade" into 0). The form
reaches it only while nobody has a grade: core locks the maximum after that, and offering
`interactivevideo_rescale_activity_grades()` would stop core standardising the raw grades that callback did not touch.
Both modes of `grade_sync` can run twice over the same activity, so the task is retried; a new mode has to keep that.

**An adhoc task queued because something changed carries what tells the change apart.** With `checkforexisting` core takes a
task that is already running for an identical one, and drops the change. `grade_sync::queue()` carries the time,
`outcome_mapping::queue_backfill()` the minute it is due (edits of one minute share a pass), `reevaluation::queue()` the
revision. A long pass also reads its inputs again for each learner: the pass of a later change can overtake it.

**The list in `iv_items_by_cmid` has no expiry, and a reader can set it after a writer dropped it.** So `get_cached_items()`
reads the table again after the set and drops a list that changed. That holds only while every writer invalidates after
its write is visible to others: after the commit, for a write inside a transaction.

**The XP on the row and the XP in the grade are two numbers since 2026122400.** The row keeps everything the learner
earned; `report_helper::gradable_xp()` takes out what details explain of interactions out of reach, for `derive()` and
`interactivevideo_get_user_grades()` alike (a difference between the two makes every whole-activity update derive everybody
again). Since 2026122401 it also takes out the part of a detail's XP above its `percent` of what the interaction is worth now, so a
save that keeps older XP keeps its share too (`share_of_worth()`, `overriddenPercent` in a tombstone); its last argument is
a map of id to XP. XP that equals the rounded share counts whole: `local_ivquiz` stored whole XP beside an exact percent before
2.0.0, and nothing on the row tells that from a small lowering, so the learner gets the half point of doubt. Never lower the stored XP for either: a disabled type, a widened window or a raised XP brings it back. No upgrade
computed the old grades again; they follow at the learner's next save.

**A teacher's XP outlives the learner's saves.** A detail with `xpOverridden` keeps its xp in `commit_item_completion()`, and
the tombstone of an un-mark or an own clear carries it as `overriddenXp`. Only a grader's `$replace` write, a grader's
withdrawal of a scored interaction (a failed retake), a teacher's clear or the deletion of the whole progress ends it. A
withdrawal under manual or view tracking is the learner's own un-mark. These keys are dropped from what the browser posts.

**An `.ivz` package is read by the version its rows carry.** `amd/src/package_rows.js` stamps `packversion` 2 and writes `<` and
`>` as JSON escapes, because `ajax.php` cleans the post as `PARAM_TEXT`. Packages without it have both as entities, which
`bulk_upload_form::decode_annotations()` undoes. A change of the escaping needs a new number on both sides. The import unpacks
into a draft item of the importer, with their id as the files' owner: core lets an H5P file of nobody install any library.

**The course cache is public to learners an activity is locked for.** `core_course_get_contents` publishes `customdata` of
every activity shown on the course page. Nothing a restriction protects goes into it: the video's address and the end
screen are read from the table, and `intro` (a key `format_mtube` reads) is emptied in `interactivevideo_cm_info_dynamic()`.

**One progress row per (cmid, userid), unique in the database since 2026122300.** `create_completion()` answers a refused
insert with the row that won, so a new insert into the table goes through it (the restore has its own rule: the row that
shows more progress). The upgrade step merges first and leaves the gradebook to `settle_merged_progress`, because core
refuses modinfo and grade writes during an upgrade; `index_exists()` compares columns and not uniqueness, so the step reads
`$DB->get_indexes()`. The merge has no other caller: the nightly search for duplicates went in 2026122303. A test that needs
two rows for a learner uses `tests/fixtures/duplicate_progress.php`, which puts the old index back for that test.

## Maintenance rules

- **No module calls Bootstrap's jQuery interface** (`.tooltip(`, `.modal(`, `.dropdown(`...): on 5.3 it is registered only
  when `window.jQuery` exists as Bootstrap evaluates, so on some page loads the call throws. Use
  `mod_interactivevideo/bsplugin`, which also registers the missing interface for the content types that still call it
  (five ship no source). An upstream sync brings such calls back; `bootstrap_plugin_calls_test` fails on them.
  `#annotation-modal` is a core modal: `closeInteractionPopup()` closes it, `.modal('hide')` never did.
- **`interactionclose` and `interactionrefresh` are sent before the message leaves the page, or after it when the interaction
  is completed.** Their listeners read it (the content bank saves the answers of the H5P frame), so a new path that removes a
  message sends the event first, once, and a deletion of a learner's data empties the body before it refreshes, or the refresh
  saves what was deleted. Completed work goes first because a listener of another plugin may ask only when it is bound whether
  the interaction is completed. A card at the side or below the video stays when the video plays on, so a type that saves
  checks it in the listener; Restart removes every message, so there a completed card goes first wherever it is
  (`announceClosing(..., true)`). Completed work here means work whose log a result wrote: `toggleCompletion()` sets
  `answerslogged` on the interaction, false for a completion by view or by hand, whose answers only the closing saves. On a later
  page load the player sets it from the stored detail's `hasDetails`; undefined (no detail, or an old one) counts as logged, so
  an H5P type listens to a completed interaction only where it is exactly `false`. The H5P types set it with a result as well.
- **A flexbook chapter that is no cover hands its direction on and leaves no history entry** (`leadTo()`): the player resets
  `state.direction` before it opens a queued page, and its `popstate` handler never sets it.
- **The AMD modules can be run in a test**: `js/esm/tests/amd_page.ts` reads `amd/src` and puts stand-ins in core's place, and
  the `jest` gate of `mdl ci` runs `player.test.ts` and `report.test.ts` on it. A mutation sweep runs PHPUnit alone, so a guard
  of a script also has its line in `tests/interface_access_test.php`. The sections below that say there is no JavaScript
  harness are older.
- Every `\curl` request passes `\mod_interactivevideo\local\outbound::options()`, which turns certificate verification on
  (core's default is off), and the VdoCipher secret is read by `\mod_interactivevideo\local\vdocipher_credential` alone.
  An upstream sync can bring back a bare `$curl->get()` or `get_config('mod_interactivevideo', 'auth_vdocipher')`:
  `outbound_test` and `vdocipher_credential_test` fail on either.

- `plugins/iframe/providers.json` is upstream's provider list and is also the allowlist of the iframe plugin's
  outbound fetch: prune the providers whose domain has lapsed from time to time, since a re-registered domain would
  become a fetch target and an embed source.
- The vendored libraries declared in `thirdpartylibs.xml` need periodic updates; check each one against its upstream
  release when touching the area that loads it.

## Environment

**The plugin directory must be named `interactivevideo`.** Moodle requires
`public/mod/interactivevideo` for the frankenstyle `mod_interactivevideo`. Cloning under the repository
name leaves the plugin unrecognised and untestable. Clone as:

```bash
git clone <repo-url> interactivevideo
```

**Grunt derives the component name from the directory name.** Running it against a differently-named
directory rewrites every AMD module to `mod_<directory-name>/...` and breaks the plugin. A symlink does
not help — grunt resolves it back to the real path. Mounting the checkout at a path whose last segment
is `interactivevideo` is enough, which is what lets a worktree be built without copying it:

```bash
docker run --rm -v ~/dev/moodle-501:/app \
  -v <checkout>:/app/public/mod/interactivevideo \
  -w /app node:22-bookworm bash -lc \
  "npx grunt amd --root=public/mod/interactivevideo --max-lint-warnings=-1"
```

Verify afterwards with `grep -oE 'define\("mod_[a-z0-9_]+/' amd/build/type/base.min.js`, which must
print `define("mod_interactivevideo/`.

**`--max-lint-warnings=-1` is not optional there.** Plain `npx grunt amd` runs eslint in **quiet
mode** and exits 0 having printed nothing — `.grunt/tasks/eslint.js` sets `quiet` whenever neither
`--show-lint-warnings` nor `--max-lint-warnings` is given. Measured: the bare command printed zero
eslint output while the identical task under `mdl ci` printed the warnings (27 then, 15 "File ignored"
notices since 2026111906). So its silence is evidence of nothing; `-1` displays them without failing the
build.

**`js/esm` (since 2026111903) cannot be built against a read-only core.** `grunt esm` ignores `--root`:
it deletes and rebuilds every component's `js/esm/build` in the tree, so it fails with `EROFS` on the
read-only mount above. Build against a copy-on-write clone of the 5.3 core instead
(`cp -cR ~/dev/moodle-503 <scratch>/core503`, seconds on APFS), mounted writable at `/app` with the
worktree over `public/mod/interactivevideo`, in `moodle-dev-ci:8.4` with `--entrypoint bash`:
`npx --no-install grunt esm --root=public/mod/interactivevideo`, then
`node <moodle-dev>/ci/esm-bundle.mjs public/mod/interactivevideo` (the Mediabunny subset,
`js/esm/bundle.json`), then `grunt amd` as above. `mdl ci`'s grunt step rebuilds `js/esm` and fails on any
byte of difference, so it is the check that the committed build is fresh. The vendored Mediabunny lives in
`js/esm/vendor`, never `js/esm/src`: see its `readme_moodle.txt` for why and how to update it.

**PHPUnit setup.** `admin/tool/phpunit/cli/init.php` fails at its composer step under PHP 8.5 (invalid
platform package `lib-curl-boringssl`). Use the utility directly, and note the required ini value:

```bash
php -d max_input_vars=5000 public/admin/tool/phpunit/cli/util.php --drop
php -d max_input_vars=5000 public/admin/tool/phpunit/cli/util.php --install
```

**Running the suite.** A `--filter` run loads every test suite and aborts on unrelated third-party
plugins, so run by path:

```bash
php -d max_input_vars=5000 vendor/bin/phpunit --no-configuration \
  --bootstrap public/lib/phpunit/bootstrap.php \
  public/mod/interactivevideo/tests/save_progress_test.php
```

**Supported range: Moodle 5.3.1 and later, the 5.3 branch only** (since version 2026111900, owner's
decision of 2026-11-19; the uploaded-video design in `docs/video-upload-pipeline.md` needs the 5.3 router,
and 5.3.0 fails in router scopes without Composer's `vendor/`). CI runs the one 5.3 job. Version 2026111100
is the last for 4.5 to 5.2.

**Test metadata is in attributes** (`#[CoversClass]`, `#[CoversMethod]`, `#[CoversFunction]`,
`#[DataProvider]`), PHPUnit 11.5 on 5.3. Covers attributes are class-level only in PHPUnit 11, so a
method-level `@covers` became a class attribute. The docblocks stayed only while the 4.05 leg ran, whose
moodle-cs could not see attributes.

**The `$CFG->branch` checks for 4.x and 5.0-5.2 are dead code now, and most are upstream's** (44 outside
`tests/`, `amd/build` excluded, counted 2026-11-19). They are left in place on purpose: removing them in
upstream's files adds a conflict to every sync for no behaviour change. The fork's Bootstrap 4 marker
(`classes/local/bootstrap.php`, its hook and polyfill) went in 2026112002; `classes/local/external_compat.php`
can go in a change of its own.

**Never import a `core\…` class name that the oldest supported branch lacks.** The rule outlived the
case that produced it, so keep both. `use core\exception\moodle_exception;` sat at the top of
`lib.php` from upstream `V1.1.0` and turned all seven `throw new moodle_exception(...)` in that file
into a fatal *class not found* on Moodle 4.01 through 4.04, where the `core\exception\` namespace does
not exist yet — it arrives in 4.5, which is why the 4.05+ legs were green while eight older jobs were
red. That particular import is safe now that the floor is 4.5, but the **global** name is still the
right habit: it is a `class_alias` on every supported branch and costs nothing.

With the floor at 5.3.1, `core\url`, `core\output\*` and the other 5.0 names are safe to import; the
habit is about the next floor, not this one.

The failure mode is nasty because **only a test that exercises the throw catches it**; every other
gate is happy, and the seven call sites include the drag-and-drop upload handler and the quick-edit
column guard, which had no coverage at all.

**The CI PHPDoc step is not phpcs.** `moodle-plugin-ci phpdoc` runs Moodle's `local_moodlecheck`, whose
rules phpcs does not cover; a clean `phpcs --standard=moodle` says nothing about it. Changing a function
signature without updating its `@param` list will pass phpcs and fail CI.

**CI is the fleet workflow through `uaiblaine/moodle-workflows`** (`.github/workflows/ci.yml`, one job
for 5.03 since 2026111900, a 4.05 job before; it replaced upstream's `gha.yml`): MAH's reusable workflow, whose leftover gate in the
fork skips the third-party code declared in `thirdpartylibs.xml`; the placeholder docblocks it used to
find are filled in. `mdl ci` reads the grunt cap from `ci.yml`, so the two agree on grunt.

**The eslint baseline is zero code warnings (since 2026111906), and the cap is 15**
(`grunt-max-lint-warnings: 15`). All fifteen are `File ignored because of a matching ignore pattern`
notices, one per `amd/src` file `thirdpartylibs.xml` declares: core's grunt passes every `amd/src` file
to eslint by name, and eslint 8 warns on a named file that its generated ignore list covers. They cannot
be cleared from the plugin without un-declaring vendored code or renaming modules the `local_iv*`
dependants load. Declaring another `amd/src` library adds one notice and is the only reason to raise the
cap; any other warning in the grunt output is a real one and fails CI.

The 27 warnings inherited from upstream until 2026111905 were the fifteen notices plus twelve in code:
`camelcase` in `amd/src/player/vimeo.js` (Vimeo's embed option names, now suppressed line by line),
`promise/no-return-wrap` in `amd/src/report.js`, and `consistent-return` / `array-callback-return` plus a
complexity-39 `handleCompletionDetailXpSave` in `amd/src/report_base.js` (now split into private
module-level helpers). **Upstream edits these three files, so an upstream sync must re-run
`mdl ci <repo> --only grunt` and re-apply those fixes where its merge brought the old code back.**
The paragraphs below that name `gha.yml`, a bare `--max-lint-warnings 0` or an inherited-red grunt
describe the old setup and are kept for its history. The stylelint leg is clean and must stay that way.

**When grunt was inherited-red, ignoring it hid a gate that is real, the one that catches a stale
bundle.** With the cap at the measured count, `mdl ci`'s grunt exits 0 and this comparison runs locally
too. Read `/opt/mci/src/Command/GruntCommand.php` in the runner image: the command deletes
`amd/build`, re-runs `npx grunt`, and **only when that exits 0** calls `validatePluginFiles()`, which
sha1-compares every rebuilt file against a backup and fails with `File is stale and needs to be
rebuilt: <path>`. `gha.yml` runs a bare `moodle-plugin-ci grunt`, so eslint runs quiet, exits 0, and
that comparison happens — **an `amd/src` edit pushed without its rebuilt bundle fails GitHub.**
`mdl ci` adds `--max-lint-warnings 0`, the 27 warnings make grunt exit 1, and `validatePluginFiles()`
is **skipped**. So the local runner is silent on exactly the failure the fleet standard singles out.
Rebuild the bundle and confirm it yourself (`grep -o 'get_interaction_content' amd/build/*.min.js`);
do not expect the local grunt line to tell you.

**`mdl ci` reports a second inherited failure, `leftover: FAILED`, and that is also not your
change.** The fleet runner adds the development-leftover gate; `gha.yml` has no such step, so
GitHub never sees it. Measured 2026-08-16 on the 4.05 leg, the baseline is **66 findings**, in two
groups. Thirty are unfilled docblock placeholders upstream shipped: twenty-seven
`templates/**.mustache` headers, plus `manage.php` and the two
`backup/moodle2/*_course_settings.php` file docblocks. The other thirty-six are matches inside
JavaScript — the vendored libraries under `amd/src/libraries/` (jquery-ui alone accounts for
thirteen), `amd/src/player/dash.js`, three of upstream's own modules, and the original source text
embedded in seven `amd/build/**.min.js.map` files.

**The gate does read the source maps.** A note here previously said it does not, and that note was
itself a correction of an earlier one that had it right — so the file has now been wrong in both
directions on the same question. Seven of the sixty-six come from `sourcesContent`; that is measured,
not reasoned.

Which is the argument for the method rather than the number: **never compare counts, diff the sorted
list.** Run the gate against the pristine checkout
(`mdl ci moodle-mod_interactivevideo --only leftover`), sort both lists and diff them, and expect
byte-identical. A count tells you nothing about which finding moved, and this figure has now been
recorded wrongly twice. Clearing the baseline would mean rewriting upstream's template headers and
editing vendored third-party libraries, so it stays. When adding gates to a verification run, use
`--only` with the list you care about and read each failure against that baseline.

## What CI does and does not prove

The matrix validates syntax, coding standards and the tests that exist. There is currently **no test
coverage for the import/paste flow, the video players, or the authoring endpoints**. Changes in those
areas have passed a fully green matrix while carrying a cross-course file exfiltration, four broken
learner paths, and a silent loss of interaction content on import — each found only by adversarial
review, never by the matrix. Treat green as "compiles and did not break what was already tested".

When touching those areas, verify callers across the whole tree, including `plugins/*/amd/src/`, and ask
for manual testing before merge.

## State as of 2026-08-11

Both security work streams came out of an audit of commit `6afcbf9`, and both are now on `main`,
which also carries upstream releases 1.9.3 and 1.9.4.

- **PR #3, merged.** Completion authorisation, locking and caching. Context derivation, IDOR fixes on
  the completion and log endpoints, SQL injection in `get_logs_by_userids`, server-authoritative grade
  and XP, nested-lock stall (the site's lock factory is the DB one, which is not reentrant), missing
  cache invalidation on privacy deletions, and a completion-percentage denominator that ignored trimmed
  videos. Ships 19 PHPUnit tests.
- **PR #4, merged.** SSRF in `get_from_url`, XSS surface in `format_text`, removal of the dead
  `get_content` action, VdoCipher OTP minting tied to the instance, and context derivation across
  roughly eleven authoring endpoints. Rebased onto 1.9.4 with no conflict — upstream never touched
  `ajax.php`, and its only `locallib.php` edit sits above the class.
- **Upstream sync, merged.** Releases 1.9.3-1.9.4 brought a paid content-type licensing subsystem
  (`classes/local/registration_client.php`, `contenttype_activation.php`, `plugins_catalog.php`), a
  `moodle/site:config`-gated web service, and a content-types management modal. None of it touches
  `ajax.php`, the players, the import path or the completion tables, so it neither fixed nor regressed
  any of our work.

**The manual testing PR #4 was waiting on was never done.** It is now a pre-release gate rather than a
pre-merge one: import an interaction with an embedded image and confirm the image renders at the
destination; paste into the same activity and check the "(copy)" title and shifted timestamp; import
while renaming and re-timing; play a SoundCloud, Rumble, Rutube, Spotify, Panopto, Bunny or DynTube
video as a student; view H5P pass/fail feedback as a student. Add two cases the original list did not
have: import a type that is **disabled** in the content-types modal (see the class-map trap above);
and drag a video link from each provider onto a course page and confirm the title, poster and
duration still resolve. That second one is new because the provider lookups used to run on
`file_get_contents`, which sends no user agent, and now run on Moodle's curl, which sends MoodleBot —
a provider that treats the two differently would fail silently, leaving the video with no metadata.

**That gate now lives in [`MANUAL-TEST-GATE.md`](MANUAL-TEST-GATE.md), which is the version to run** —
it carries the setup, the exact steps, what counts as a failure for each, and a table to record
results in. The list above is kept here only so this file still says what the gate is *for*. The
document is written in Portuguese, as `RACE-PERF-REVIEW.md` is, because it is executed by the
maintainer rather than read by a contributor; code, comments and commits stay English.

It grew seven cases from `security/subplugin-ws-and-escaping`, all of them things no test here can
reach — a skip segment added from the editor timeline, the course defaults it inherits, the content
bank preview in the edit modal, the report tooltip on both renderers, the poster image from a
provider thumbnail, the video upload, and the reaction cell. The tooltip and the poster are the two
worth running on **both** ends of the range: the Bootstrap attribute prefix differs across them, and
an over-eager escape shows up as a visible entity rather than as an error.

### Fixed since

- **`base_form`, the fifth and last of the family.** The class all nineteen `local_iv*` content types
  extend, fixed on branch `security/base-form-authorisation` after surveying every one of them. Same
  shape as the four below, with one thing that shape did not have: **where the forcing lives decides
  whether it works at all.** Five content types — `plugins/richtext` among them, which is the default
  one — reimplement `process_dynamic_submission()` and never call `parent`, so forcing the fields
  there protects everything except the most common case. All five begin at `get_data()`, so the
  override goes there; it is an added method, not a changed signature, so the dependants trap does
  not fire. `set_data_default()` derives the same four fields, because the content types prepare
  their draft file areas from that contextid on the display leg and the two legs must agree or a
  legitimate save loses its files. The capability moved to `:edit`, which `interactions.php` already
  demands of the page that leads there.
- **The four dynamic forms.** `quicksettings_form`, `reset_form`, `bulk_upload_form` and `settings_form` each
  checked a capability against a `contextid` the caller sent and then wrote to a different id the caller also
  sent. All four now derive the context from the object: the two module-scoped forms resolve their course
  module through `interactivevideo_util::resolve_cm_context()` — the new sibling of `resolve_instance_context()`,
  which also asserts the module really is an interactive video — and the two course-scoped ones take
  `context_course::instance($courseid)`. Every write target follows from that: `$cm->instance`, `$cm->id`,
  `$cm->course`, and for the settings row a lookup by course rather than by a row id in the payload.
  **On the submit leg core does not resend the JS `args`** — every value arrives as a hidden input the caller
  can edit — so a dynamic form has exactly one input it may treat as authority, and everything else must be
  derived from it. `reset_form` resolves its whole `cmids` list against the authorised course before the first
  write, refusing any module of another type and re-checking `mod/interactivevideo:edit` per module, because
  `get_fast_modinfo()` answers for whichever course it is handed and applies no access check of its own.
  Four latent bugs in the same lines went with it: a bulk "show description: no" only applied to the first
  module in the selection; the per-module poster image was read from one context for the whole batch;
  "reset to defaults" in the quick settings modal indexed the cached settings *record* as an array, so it
  was fatal on any course that had settings saved; and saving the course settings after a reset took the
  insert branch against the unique `courseid` index, so it failed instead of updating.
- **The bulk reset answers by course module id.** A fifth bug from the same review, fixed separately
  because it changes a web-service response shape. `reset_form`'s `reset` branch returned rows whose `id`
  was `$cm->instance`, since that object is also the `update_record` payload — but the list on
  `manage.php` is `rowId: 'id'` over `$cm->id` (`amd/src/manage.js:381`, `manage.php:185`), so the browser
  looked up a row that does not exist, threw, and left the table stale on a save that had succeeded. The
  ids are now split: the write keeps the instance id, and the answer carries `id` (course module) plus
  `instanceid`, matching what the appearance and behavior branch already returned. **The re-key has to
  happen after the write** — doing it before addresses whichever activity happens to carry that number,
  which is why the test asserts both halves.
- **SQL injection in `quick_edit_field`**, the worst of the batch. `ajax.php` read `field` as
  `PARAM_TEXT` and `set_field()` took it as a **column name**, which Moodle's DML interpolates while
  binding only the value — so the parameter was a statement fragment carrying a teacher's privileges.
  Confirmed by running it before fixing: the payload executed with no database error, and since the
  function returns the row it just wrote, the value came back in the response. `quick_edit_field()`
  now takes only `QUICK_EDIT_ALLOWED_COLUMNS`. **Adding an inline-editable field to the editor means
  adding it to that constant**, or the edit is refused with an exception naming the field.
- **SSRF, and it was far wider than the one endpoint on record.** `plugins/iframe/ajax.php` had the
  `file_get_contents` plus `curl(['ignoresecurity' => true])` pair PR #4 removed from the main
  `ajax.php`, and no `require_sesskey()`. Fixing it turned up twenty-four more outbound calls in
  `interactivevideo_dndupload_handle()` — sixteen `file_get_contents` and eight `ignoresecurity`
  curls — resolving provider metadata from the pasted link, with PeerTube building its request from
  the host captured out of that link. All now go through `interactivevideo_fetch_remote()`.
  **Every outbound request in this plugin must go through that helper or a plain `new curl()`.**
  `ignoresecurity` is never right here: Moodle ships the blocklist enabled, so it disables a live
  protection rather than an opt-in one. Still outstanding in upstream's code:
  `registration_client::post_json()` uses raw `curl_init()`.
- **The `getcontent` fragment callback.** `core_get_fragment` validates only the context the *caller*
  passed and then hands the arguments over untouched, so the callback has to derive everything itself.
  It now reads only `id` from the request: the row is loaded, the module resolved from it,
  `require_login` plus `mod/interactivevideo:view` checked against **that** module, the handler taken
  from the row's own `type`, and the arguments rebuilt from the row. That last part is what closed the
  real leak — contentbank's handler fetches whatever `contentid` it is handed, so a learner could read
  any content bank item on the site by naming it beside an interaction they were entitled to see.
  **This is the playback path**, so the capability has to stay one students hold. The dead
  `fragment_getcontent` action in `ajax.php` is gone; its guards protected nothing while the live path
  was open, which is exactly how it went unnoticed.
- **Attribute-injection XSS in the content types modal** (arrived with 1.9.3). `escapeHtml` was the
  `textContent` then `innerHTML` idiom, which does not escape quotes, and seven of its uses land inside
  double-quoted attributes fed by the remote catalog. It now escapes quotes as well; hrefs go through
  `safeUrl` (parse first, then keep only http/https — parsing is what defeats `java\nscript:`), and
  icons through `safeIconClass`. **Anything from the catalog that reaches an attribute has to keep
  going through these**; the catalog is a remote file, so it is untrusted input however official the
  URL looks.
- **The mobile token exchange.** `view.php` took a `token` before `require_login` and traded it for a
  full site session through a query that checked neither the token's validity nor the account behind
  it — and the token is permanent, so one leaked from a log or a history was worth the account. It is
  now a `user_private_key`, the credential core uses for this in `tool_mobile`'s autologin: single
  use, sixty seconds, bound to the requesting address and to one `cmid`, with administrators refused
  because the session it opens is site-wide. The sixty seconds bound the page load, not the activity.
- **The app embed around that key, which is where the rest of it went wrong.** Four defects, on
  branch `security/app-embed-authorisation`; the sibling `mod_flexbook` carries the same fixes, and
  three of the four were found there first.
  - **`mobile_module_view()` authorised nothing.** `tool_mobile` hands the callback a `cmid` straight
    out of the request and validates none of it — core's own docblock makes the callback responsible
    — and it minted an embed key for whatever it was named. It now resolves the course module, loads
    the course, calls `require_login()` with both and requires `mod/interactivevideo:view`. **That
    capability refusal arrives as `require_login_exception`, not `required_capability_exception`**:
    `cm_info::is_user_access_restricted_by_capability()` consults `mod/<modname>:view`, so
    `require_login` declines first. Keep the `require_capability` call anyway — it becomes
    load-bearing the moment the course module stops being passed to `require_login`.
  - **The key is spent even when the request already has a session.** The app auto-logins its own web
    view on the first activity opened in each six-minute window, so both states are routine and both
    have to work; without `discard_embed_key()` the key the same request carried stayed usable for
    the rest of its minute to anyone reading the access log. **What it spends is the session user's
    key, not the row the URL names** — the app's web view carries its own session beside its own key,
    so those are the same row, and keying on the session means it can never be pointed at anyone
    else's. Core is looser: `autologin.php` deletes by a `userid` taken straight from the request.
  - **A guest cookie is not a session here, which is core's own reading.** `autologin.php` guards its
    already-logged-in branch on `isloggedin() and !isguestuser()`. It matters because the
    fall-through below reaches `require_login($course, true, $cm)` — autologinguest on — so a site
    with `$CFG->autologinguests` set answers a refused key with a guest cookie, and counting that as
    a session would block every later key from opening the learner's real one while leaving each
    unspent. **That setting defaults to off, but the path does not need it**: the login page the
    fall-through lands on renders "Log in as a guest" whenever `$CFG->guestloginbutton` is set, which
    defaults to `'1'`, so one tap inside the app's web view is enough. Measured on 5.1 both ways —
    guest session and a live key: user stays guest and the key survives; guest admitted to
    redemption: user becomes the learner and the key is gone.
  - **A key the server refuses no longer answers with an exception page.** The app caches the HTML a
    key was minted into and reloads it, so the second visit presents a key the first already spent —
    the key working as designed. Measured on the sibling against the real app: same key three times,
    `200`, `500`, `500`. **Found by running the app, not by reading the code**, and the code here
    documented the opposite conclusion in a comment. Refusals now fall through to `require_login()`,
    and **silently**: `debugging()` means "a developer made a mistake" and both PHPUnit and Behat
    fail a test that triggers one, so reporting it that way turns every second visit into a red test.
  - **`optional_param`, not `required_param`, for the key.** Cached template HTML asks for this page
    with no key at all for a while after an upgrade; `missingparam` is a dead end for a learner and a
    login page is not.
  The decision logic lives in `\mod_interactivevideo\output\mobile::handle_embed_request()` rather
  than inline in `view.php`, which is where the sibling put it: **there is no Behat suite here**, so
  inline would have meant untestable. Mutation testing found the gap that mattered — deleting the
  `discard_embed_key()` call from the handler passed every test that existed until a test was added
  for the wiring rather than for the helper.
- **File serving.** `interactivevideo_pluginfile()` served every area on the same terms, but
  `attachments` and `text1..3` are keyed by log id and hold a learner's uploaded answer, so any
  classmate could read them. The areas are now split by what their item id means, and there is an
  allowlist. **Neither `public` nor `posterimage` is readable without a session any more** (since
  2026120403): the poster follows the course page's rule (`interactivevideo_require_poster_access()`, the card
  draws it for an activity shown with its restrictions; on the front page a visitor the site lets in gets it too), and `public` opens without a login only through a link
  signed by `\mod_interactivevideo\local\public_link`, which `local_ivofficeviewer` hands the external viewers and
  `mod_flexbook` verifies with its own component.
- **Four authorisation gaps of the same shape**, where the server established something and then acted
  on the caller's version of it. `save_defaults()` now takes the validated `courseid` and forces it
  onto every row, instead of keying on the one inside the JSON. `update_timeended` requires the
  completion record's instance to match the one that authorised the call — `require_user_access()`
  returns immediately for the caller's own record, so the module context alone constrained nothing.
  `import_annotations` now calls `require_login` on the source activity as well, because
  `require_capability` never evaluates `uservisible`. `get_vdocipher` compares whole video ids via
  `interactivevideo_util::extract_vdocipher_videoid()` — the old `strpos()` test passed on any prefix,
  and on an empty id, since `strpos` returns `0` for an empty needle and `0 !== false`.

### The 2026-08-11 surface audit

Everything above came from auditing `ajax.php` and the completion path. On 2026-08-11 the surfaces
nobody had looked at were swept as well — the page scripts, file serving, `db/mobile.php`,
backup/restore, the privacy provider, the four subplugins other than `iframe`, and the fifteen
`local_iv*` companions. It returned **54 confirmed findings**, which is more than everything found
before it. Full write-ups, with the verification for each, are at
`docs/security/SECURITY-AUDIT-mod_interactivevideo-2026-08-11.md` and
`docs/security/SECURITY-AUDIT-iv-companion-plugins-2026-08-11.md`; the second is for the original
author. The upstream-PR plan is `docs/security/PLANO-PR-UPSTREAM-mod_interactivevideo.md`. They are
kept in this PRIVATE repository, under `docs/`, which `.gitattributes` export-ignores: they list
unfixed vulnerabilities, so they must never reach a release zip, a public remote (the `public`
remote is the public mirror: never push this branch there) or an upstream pull request.

Closed and described above: the mobile token exchange, the file-serving gap, the four dynamic forms,
and `base_form` — which the audit raised only as a note beside the `bulk_upload_form` finding.
Branch `security/subplugin-ws-and-escaping` then closed the two web services, the `reportView` XSS,
the poster image and `video_upload_form`; branch `security/privacy-and-backup-robustness` then closed
the three medium ones (see below). **What is left is the low tail:**

- Privacy, both low: `export_user_data` exports the log's file *references* but never the files and
  never rewrites `@@PLUGINFILE@@`; `get_metadata` omits seven columns of `interactivevideo_log` and
  `lastviewed` on `interactivevideo_completion`. Core's privacy compliance test cannot see either —
  it validates at table level, never at column level.
- Backup/restore robustness, four: `process_completiondata()` fatals on a completed item with no
  matching `completiondetails` entry, aborting the whole restore; restore leaves `contentid` pointing
  at the source site's content bank when the source row is missing; content bank author ids are
  written as `0` when the backup excludes user data; an item stored outside the course context aborts
  with `unknown_context_mapping`.
- The rest: `report.php` group id on trust, `view.php` honouring `preview=1` before the capability,
  unescaped content-bank names, `interactions.php` dereferencing a missing file, `contentid` never
  proved to belong to the activity's course, and `manage.php` serialising every interaction of every
  activity in the course into the page.
- **Found while fixing the above, not in the audit:** `interactivevideo_reset_userdata()` builds a
  raw `'instanceid IN (' . implode(',', $ids) . ')'`, which is a SQL syntax error when the list is
  empty (`lib.php`, the course-reset file cleanup). Narrower than it looks: core skips a module with
  no instances in the course (`reset_course_userdata()` does `continue` on
  `count_records($modname, ['course' => …])`), so it needs an `interactivevideo` row whose
  `course_modules` row is gone. Latent, one line, `get_in_or_equal()`.

### What `security/subplugin-ws-and-escaping` closed, and what it left behind

- **`add_skip` and `getitem`.** The dynamic-form shape again, in web services, which are reachable
  site-wide from `lib/ajax/service.php` and by mobile token with no page in front of them. `add_skip`
  now resolves its course module from the `annotationid` inside `skipdata` and builds the row from an
  allowlist, with `type`, `hascompletion`, `xp` and the four location columns written from that
  resolution; `getitem` derives the context from the content bank record and honours
  `is_view_allowed()`, as core's own `contentbank/view.php` does. Both keep the `contextid` parameter
  in their signature — the editor and any mobile client still send it — and ignore it.
- **`reportView`.** Escaped at the interpolation, in all three in-repo renderers, plus the class
  segment reduced to class-name characters. **Not filtered on the way in, and that was measured, not
  assumed**: across the content types the stored value has three-, four-, five- and six-segment
  formats, with and without the `##` prefix, one that is a JSON object (`local_ivvideotrack`) and two
  that are spans of markup (`local_ivanalytics`, and the deleted-cell marker) — so anything that
  escapes, purifies or splits the whole value on the way in breaks a legitimate one. `clean_text()`
  is doubly wrong here: Moodle's purifier strips `data-*`, which is exactly what the tooltip markup
  needs.
- **The same interpolation lives in the dependants** — `local_ivh5pupload`, `local_ivquestion`,
  `local_ivquiz`, `local_ivpoll`, `local_ivreaction` and `mod_flexbook` all render `reportView`
  segments raw, several into a `class` attribute. They are handoff, and they are the reason the fix
  had to be at render rather than at the choke point.
- **The poster image.** `PARAM_URL` on both forms, normalised once in `view.php`, escaped at both
  sinks. Escaping alone would not have done it: the style attribute is a CSS context, where the HTML
  parser decodes the entity before the CSS parser sees it, so the server-side `PARAM_URL` is what
  actually closes it.
- **Left behind on purpose:** `lib.php`'s outline-report reaction cell was fixed in passing (the
  learner's key reached `get_string()`, and core returns `[[key]]` unescaped for a missing id outside
  developer debugging), but the `local_iv*` copies of every one of these sinks were not touched.

### Traps this work turned up

- **`lib/externallib.php` cannot be included under PHPUnit.** It opens with
  `require_phpunit_isolation()`, so a class that reaches for the global `external_api` alias by
  requiring it never finishes loading in a test — core then falls back to a
  `plugins/<name>/externallib.php` that does not exist and throws `Cannot find file …`. All four
  external classes here did that, which is why none of them had ever been unit tested. They now
  `use core_external\…`, which has existed since 4.2, well below the oldest branch the matrix runs.
  Removing the include means the `MOODLE_INTERNAL` guard has to go too — it was guarding the include,
  and phpcs fails the build on the resulting warning.
- **`call_external_function()` returns the exception as a `stdClass`, not the object.** Assert on
  `$result['exception']->errorcode`, not `assertInstanceOf`. And `$_POST['sesskey'] = sesskey();` has
  to be re-set after *every* `setUser()`, not once in `setUp()`.
- **`PARAM_TEXT` on a web service parameter rejects rather than cleans.** `validate_parameters()`
  throws `invalidparameter` when the value changes under cleaning, so markup never reaches `add_skip`
  at all. The 2026-08-11 audit assumed core passed the cleaned value through; it does not on 5.2. The
  integrity half of that finding needs no markup, so the finding stands.
- **`contenttype_h5p::is_view_allowed()` requires a deployed H5P package**, so a content bank item
  from the data generator is refused for reasons unrelated to authorisation. Use
  `contenttype_testable` — `require_once($CFG->dirroot . '/contentbank/tests/fixtures/…')`, the same
  two files core's own contentbank tests require, and `$CFG->dirroot` is the webroot on both layouts.
  The generator's `$userid` parameter is not null-coalesced, so passing `0` sets `usercreated = 0`
  rather than the current user, and `is_view_allowed()` answers on exactly that.
- **`$PAGE->set_url()` before `require_login()` rewrites every visitor's return URL.**
  `qualified_me()` answers from `$PAGE->url` as soon as one is set, and `require_login()` builds
  `$SESSION->wantsurl` from it — so an early `set_url` carrying only `id` drops `t`, `dm`, `df`,
  `embed`, `preview` and `forcetheme`, and a share link to a moment in a video comes back pointing at
  the start. `view.php` does it only inside `if ($iframe)`, where the query string can hold a
  credential, and carries the parameters that shape that render. `mod_flexbook` still does it
  unconditionally.
- **Raising `$CFG->referrerpolicy` needs an allowlist, not a test for "unset".** Six of the nine
  values `admin/settings/security.php` offers still send the whole URL to a **same-origin**
  subresource — which every asset on a Moodle page is — `strict-origin-when-cross-origin`,
  `same-origin` and `origin-when-cross-origin` included. Only `no-referrer`, `origin` and
  `strict-origin` withhold the path. A guard that only fires when nothing is configured leaves the
  leak in place on exactly the sites whose admin thought about it. On the embed this is defence in
  depth rather than a live leak — the key is spent before anything renders on most paths — but the
  exceptions are real: a session presenting somebody else's key, and a refusal raised before the key
  is validated at all.
- **An unexpected `debugging()` fails the build on the 4.05 leg only.** `advanced_testcase` reports
  it as an `E_USER_NOTICE`, and Moodle's `phpunit.xml.dist` sets `failOnDeprecation` and
  `failOnWarning` but not `failOnNotice` from 5.0 on; only 4.05 still carries
  `convertNoticesToExceptions`. So "this must stay silent" is not enforced by the runner where it
  matters most — assert it with `assertDebuggingNotCalled()`.
- **A test whose actor holds both sides of the thing under test cannot fail.** Two in one review of
  the embed branch. Minting an embed key for the same user who holds the session made "the request
  spent the key rather than redeeming it" unfalsifiable, because redeeming produces the same two
  observations — that user logged in, that key gone; the fix is to mint it for someone else, which
  also turns the test into the session-takeover assertion it should always have been. And a guest
  discard test that minted the key as a *learner* proved nothing, because `delete_user_key()` deletes
  by script and userid, so the learner's key survives whether the guest clause is there or not.
  Both passed against the mutation they were written for.
- **Never `git checkout -- <file>` to revert a mutation while the fix is uncommitted.** It restores
  from HEAD, which is the vulnerable version. Commit first; then mutation testing is safe.

### The race/performance stream, and where it stopped

P0 and P1 landed in PRs #7 and #8; `RACE-PERF-REVIEW.md` in the repo root maps every item to the
commit that carries it, and the "Estado da execução" table is the index — read it rather than the
commits. What P2 closed on `perf/fragment-and-external-functions`, and the traps in it:

- **The interaction render is a web service now, not `core_get_fragment`.** That service is declared
  in `lib/db/services.php` with `'ajax' => true` and **no** `'readonlysession'`, and it never passes
  through `ajax.php`, so it was the last player request holding the session write lock across real
  work. `mod_interactivevideo_get_interaction_content` takes an id and a flag; the fragment callback
  stays registered and both now share `interactivevideo_util::render_interaction()`.
- **Core's fragment recipe is not reproducible in a testable function, and does not need to be.**
  `$PAGE->start_collecting_javascript_requirements()` **throws** unless `$OUTPUT->header()` ran first,
  and core's `get_fragment` never calls the matching `end_` — so it cannot be invoked twice in one
  request, which also rules out ever batching two renders. `header()` on a non-AJAX renderer advances
  the page state, which is what makes the sequence untestable under PHPUnit. Skipping the collection
  costs nothing measurable: `Fragment.loadFragment` resolves its promise with **two** values and the
  player `await`ed it, which takes only the first, so no content type's JavaScript ever reached the
  browser — and none of the nineteen dependants calls `$PAGE->requires` inside `get_content()` anyway.
- **`write_close()` before the render gives up one thing.** `\core_h5p\framework` queues its
  deployment messages in `$SESSION` for display on a later page, and those are dropped. A site setting
  `$CFG->enable_read_only_sessions` drops them regardless, and under debugging the shutdown check
  `check_mutated_closed_session()` reports a post-close `$SESSION` write as a `debugging()` notice —
  worth remembering before adding a `write_close()` anywhere a package might deploy.
- **`readonlysession` is not something only a web service can have.** In core it resolves to the
  `READ_ONLY_SESSION` constant that `lib/ajax/service.php` defines before `config.php`, plus
  `restart_with_write_lock()` for every function that did not declare it. A plain script can do both,
  which is how `ajax.php` got the whole session half of the external-function migration without
  migrating anything. Both halves depend on `$CFG->enable_read_only_sessions`, commented out in
  `config-dist.php` — so does the web service declaration.
- **Declining an item is an outcome.** Two are recorded as refused with their measurements rather than
  half-built: migrating the rest of `ajax.php` (the batching it would fuse no longer exists, and the
  error envelope would cost 18 call sites here plus 7 in dependants that cannot all be rebuilt), and
  narrowing the modal's completion POST (the response refreshes the card's per-condition list, while
  every client-side signal reports only the overall flag).

### What `perf/replica-read-ownership` closed (2026-08-16)

The replica follow-up. A four-agent verification against the 4.5/5.1/5.2/5.3-dev checkouts found the
README's rationale for recommending `exclude_tables` was false: every statement core's completion
re-derivation runs against this plugin's tables lives in plugin code — `custom_completion::get_state()`
— so the defence moved to the read. `get_state()` now routes its whole derivation (subplugin dispatch
included) through `read_from_primary()`: a delegated transaction on 4.5/5.1, `mark_tables_for_primary()`
on 5.2+ (MDL-87703, first shipped 5.2.0, feature-detected). **A 5.2 pin lasts only the configured
replica latency (default 1 s), so it is re-armed before each decisive read** — the entry mark alone
was found insufficient by adversarial review, because the MUC round-trip in `get_cached_items()` can
outlive it; the pre-5.2 transaction needs no re-arming. The uncovered tail went in the second commit:
the two teacher RMWs that publish into the userprogress cache, the conditional deletes (a stale-empty
log list silently skips file+row removal — on the privacy erasure paths that is personal data
surviving an approved deletion), `save_log`'s no-lock fallback, the copy/import payload reads, the
bulk-delete ownership filter, and `course_modules_completion` pins before every remaining
`update_state`. Inventory tests count the wraps per file (14 in locallib.php, 3 in ajax.php, 2 in the
provider, 3 re-arms in `derive_state`) and go red when one is unwrapped. The README now demotes
`exclude_tables` to last resort — what still justifies it is the paid `local_iv*` companions
(statements of their own, unreachable from here). The reconciler no longer refuses pre-5.2 replica
sites: its four decisive reads (dupe-merge sources, per-pair log rows, create-or-update, backdate
gate) go through `read_from_primary()`, its scans stay replica-tolerant on purpose (a stale scan
postpones a repair, the acted-on rows are re-read from the primary under the lock), and the ABORT
path is gone. Verified facts worth keeping: replica routing is fully active under
cron; the written-table map is per-connection memory only; core documents no PgBouncer pooling
requirement (the README's old claim that it did was removed); `canuselocalstore` is advisory UI text,
not a gate. `mod_flexbook`'s parallel completion class still carries both defects this branch fixed —
spawned as its own task.

### What `security/privacy-and-backup-robustness` closed

- **A privacy erasure could delete another activity's data.** `delete_data_for_all_users_in_context`
  trusted the context it was handed, and core calls it for **every** registered component on **every**
  context it is asked to erase, with no filtering by level — `tool_dataprivacy`'s expired-contexts
  purge drives it with course contexts, with a user context and with every child of one. Both
  statements joined `{course_modules}` on nothing but raw id equality, so a context whose `instanceid`
  matched a course module id resolved to whichever activity carried that number and then to whichever
  interactive video shared that module's `instance`. **Measured against a live 5.1 database: nine
  context ids matched for instance 1, eight of them wrong**, including a forum's module context. Ids
  from separate sequences collide as a matter of course, so this was ordinary rather than exotic.
  It now refuses anything that is not a module context and resolves through
  `instance_ids_in_contexts()`, which already carried both restrictions. `export_user_data` got them
  too, as hardening — its contexts can only come from this provider's own filtered lookup, but an
  export and an erasure disagreeing about which rows are the user's is worse than either alone.
- **Every deletion path left the learner's files behind.** The three provider methods deleted the log
  rows and never the files keyed by those log ids — `local_ivform` writes uploads and editor images
  against the log id — and nothing in the plugin ever enumerates an orphaned itemid, so an approved
  erasure left them on disk for good, still fetchable through `pluginfile.php`. Every *other* deletion
  path already cleaned them: the provider was the fifth copy of a four-line loop and the one that
  missed it. There is now a `LOG_FILE_AREAS` constant and one helper pair, and all four call sites use
  it. **Files are deleted before rows** — rows without files can be retried from, files without rows
  cannot.
- **The backup/restore statics were process-lifetime, not operation-lifetime.** The course-settings
  step hangs off a per-activity task, so the plugin dedups it — correctly, or a course with two
  interactive videos would emit `interactivevideo_settings.xml` twice. But a plain function static
  outlives the controller, and **cron runs many adhoc backup, restore and copy tasks in one unforked
  PHP process**: the first course carried its settings and every course after it silently did not. The
  memoised controller *type* was worse, latching from whichever controller came first, so a process
  opening with an activity backup skipped the step for every course afterwards without even setting
  the flag. The two task-level flags are keyed by backupid/restoreid, which is core's own idiom
  (`restore_step::apply_date_offset`); the type comes from `$this->plan->get_type()` /
  `$this->get_info()->type` in memory rather than a `backup_controllers` query per activity; and the
  two step-level statics became instance properties, which is the scope they always wanted.
  **One guard the audit did not name**: an activity deselected in the backup form still defines its
  steps, claims the slot, and is then skipped whole by `backup_activity_task::execute()` — so a course
  with two interactive videos loses its settings while the second is backed up perfectly, and the
  backup ends `FINISHED_OK`. That failure needs one operation, not two.
  **A task's steps are defined at execute time, not when the controller is constructed**, and that is
  worth knowing before reasoning about any of this: `load_plan()` only builds the *plan*, and
  `backup_plan_builder` does nothing but `add_task()`; each task's own `build()` — and therefore
  `define_my_steps()` — runs inside `base_plan::execute()`, by which point the user has chosen. Read
  the wrong way round it looks as though settings there are always at their defaults, which led to
  this guard being written, removed as dead code, and restored.
- **This branch ships the repository's first backup coverage.** Three tests, each running two
  operations in one process, because that is the only way any of it is reachable. `MODE_IMPORT` so the
  package stays a directory (`get_plan()->get_basepath()` is only walkable before the archive step),
  and `$CFG->keeptempdirectoriesonbackup = true` before a second restore reads the same directory.
  **PHPUnit cannot reset a function static either**, so these statics leak between test *methods* as
  well as between the two controllers inside one — when repeating the mutation testing, run one method
  at a time or the kills attribute to the wrong test.

### Open findings, not yet fixed

An adversarial review of the consolidated tree confirmed these. All are pre-existing and inherited
from upstream; none was introduced by our work.

- **The destructive actions now emit events.** Five of them, in `classes/event/`, covering what is
  destructive or affects a mark: interaction created, updated and deleted, progress deleted, XP
  overridden. `xp_overridden` fires inside `override_completion_xp()` because the replaced value only
  exists there; the rest fire in `ajax.php`. Course defaults are deliberately not covered — recoverable
  configuration rather than learner data. A new mutating action should emit one too.
- **`video_upload_form` no longer reads `usercontextid` from the payload.** It was the fifth form with
  the caller-supplied-context shape and the last one left. It writes nothing, so there was no
  cross-object primitive, and it was harmless only by accident: core validates the required filemanager
  element against the caller's own user context before `process_dynamic_submission()` runs, so a foreign
  id happened to find no files. Its `contextid` is still the caller's, which is deliberate — the form
  opens from `course/modedit.php`, where at creation time there is no course module to derive from, and
  with the user context resolved there is nothing left for that parameter to reach.
- **`local_ivdecision` offers the learner destinations the player means to hide.** It filters its
  destination list client-side against `isSkipped()` — inside a skip segment, or outside the trimmed
  start/end — deep-clones the annotation, writes the filtered list into `content` and renders that.
  The server has rebuilt `$arg` from the row since the fragment was hardened, so the response carries
  **every** destination and a button is painted for each; clicking one seeks into a region the
  activity is configured to skip. Pre-existing, and the client-side re-send was never going to work:
  the filter has to move server-side, where the skip segments are rows in the same table reachable
  from `$item->annotationid`.
- **The fragment cache is never invalidated here, and it is in `mod_flexbook`.** `Base.cache` is a
  per-instance object keyed by annotation id, and nothing in this repo ever deletes an entry — the
  `#message #refresh` button removes the message and re-runs the interaction against the cached HTML,
  so a refresh does not refetch. `mod_flexbook` deletes the entry on the same button and after a
  progress deletion, as do `local_ivpoll` and `local_ivform`. The two products behave differently on
  the same control.
- **`report_base.js` builds its `action` from a variable, not a literal.** `action: ajaxAction` and
  `action: config.ajaxAction || 'delete_progress_by_id'`, fed from `report.js`. Any sweep of the
  client for `action: '<literal>'` — which is how the endpoint inventory was built — misses those two
  live callers of `delete_progress_by_id` and `delete_progress_by_ids`. Neither is student-reachable,
  so conclusions about the learner path survive; a dispatch table or an allowlist built from that
  grep would not.
- Admin-only, in the 1.9.3 licensing code, worth raising upstream rather than patching here
  (**half closed by upstream 2.0.0**, which moved `post_json()` onto Moodle's `\curl` with 5 s / 10 s
  timeouts; the privacy-provider half below is still open):
  `registration_client::post_json()` used raw `curl_init()` instead of Moodle's `\curl`, so it ignored
  the proxy settings and has no connect timeout; the site URL and purchase email are POSTed to
  `license.tmakara.com` with no `add_external_location_link()` in the privacy provider; and
  `admin_setting_ivpurchaseemail::validate()` makes that blocking call on every settings save, which is
  install-safe today only because the default is empty.

Next structural step is still test coverage for the import/paste and authoring paths. Without it, each
round of changes repeats the same cycle.

## The 2.0.0 sync (2026-09-03)

Upstream 2.0.0 is one squashed commit of ~9,500 lines plus six small follow-ups, and it fixed, on its
own, most of the defect classes this fork had closed — by different code. A `git merge upstream/main`
conflicted in 20 files; `locallib.php` alone had 17 hunks and 1,486 conflicted lines, and the two test
files both sides had created under the same name (`tests/save_progress_test.php`,
`tests/fragment_getcontent_test.php`) were interleaved by git at arbitrary anchors and had to be
rebuilt from our copy. The merge is `sync/upstream-2.0`; the shape that came out of it, and that the
next sync should keep, is **upstream's inputs feeding the fork's write path**:

- **Taken from upstream, because stronger.** `classes/local/remote_fetcher.php` (per-host allow list +
  `allowedfetchhosts` setting + scheme/port/credential checks + redirect cap + 200-only relay) replaces
  our `interactivevideo_fetch_remote()` everywhere; `fetch_remote_metadata()` keeps its MUC cache in
  front of it and `plugins/iframe/ajax.php` uses the oEmbed allow list on top of our sesskey and
  context ladder. `get_reachable_gradable_items()` is now the single reachability rule (completion,
  grade, course card, reconciler denominator) with our hardenings folded in: the instance read is
  routed to the primary, an unusable window means "not trimmed" (our fixtures never normalise
  `endtime`), and the items come from `get_cached_items()` — upstream's private `get_raw_items()`
  duplicate, with the `!$items` empty-set bug, was deleted. `constrain_completion_detail()` replaces our
  downward-only XP clamp (manual/view interactions are worth their configured XP whatever the client
  said). Decimal XP end to end. `require_own_progress_deletion_allowed()` is now enforced server-side
  in `delete_own_progress_by_id`; `update_videotime` also refuses a first write that would narrow the
  window (`videotime_change_is_widening()`) — but our rule that a viewer may only *establish* a window,
  never change one an author set, was kept on top of it. Upstream lets any viewer widen at will once
  `endtime` is set, which also undoes an author's start trim from a crafted request and enlarges the
  denominator for everyone; the one legitimate case that loses is the player's self-repair of a start
  that outlived a shortened video (it posts `start=0`), which an editor's visit now performs instead.
  The bulk progress delete validates every id before deleting anything. Six authorisation helpers upstream's tests call are kept defined even where our
  endpoints no longer call them.
- **Kept from the fork, because stronger or absent upstream.** Object-derived authorisation with
  `require_login($cm->course, false, $cm)` on every endpoint (upstream never evaluates `uservisible`);
  the completion lock, delegated transaction and thin write-backs; all sixteen primary-routed reads;
  the `userprogress` and `oembed_by_url` caches; the hardened fragment callback (upstream's still
  instantiates the client's class name, allow-listed); the content bank item read from its own
  context; `quick_edit_field`'s column allow list; the VdoCipher entitlement check; `import_annotations`
  re-read from rows; events; the mobile embed key; every privacy and backup fix. `save_log` excludes
  `completionid` from the writable columns instead of rejecting a foreign one (we resolve it under the
  lock), so upstream's `test_foreign_completionid_rejected` was retargeted to the stronger property.
- **Three defects the auto-merge produced without a conflict marker**, worth checking for on the next
  sync: upstream's `get_owned_completion_record()` landed *above* our zero-id guard in
  `update_watchedpoint` (guest and preview playback would have thrown on every pause); the `$cm` both
  `delete_progress_by_*` functions dereference had been deleted; `override_completion_xp()` lost its
  capability check because we had moved it into a conflicted region upstream left untouched.
- **Upstream's xp-widening upgrade step (`2026081002`) never ran on a fork site**, whose version was
  already `2026081604`, while `db/install.xml` declared the decimal column. It is repeated as
  `2026090300`, after upstream's last step (a renumbered block placed *before* later savepoints would
  raise `downgrade_exception` — `upgrade_plugin_savepoint()` re-reads the live version on every call).
  On the next sync, check every upstream savepoint against our shipped version number.
- **The committed `phpunit.xml` files were deleted and ignored.** Core regenerates them with a random
  `PHPUNIT_SEQUENCE_START` on every `phpunit-init`, so they dirtied the checkout on four stacks.
  **Since 2026-12-14 the root `phpunit.xml` is ours and committed** (`.gitignore` re-includes it): without it
  moodle-plugin-ci runs `mod_interactivevideo_testsuite`, which names `tests/` alone, so no test under
  `plugins/*/tests` ever ran in CI. Ours takes in `plugins/*/tests` by wildcard and carries a fixed sequence start;
  `phpunit-init` writes only core's root file (`util.php --buildconfig`), never a plugin's. Upstream commits a
  generated file at the same path, so a sync conflicts there: keep ours. The subplugins' own files stay deleted.
- **A fresh site's `enablecontenttypes` holds no bundled type, and the reachability rule filters by
  it.** `installed_contenttypes::get_default_enabled()` lists only the external content types, so a
  PHPUnit site (a fresh install) enables the nineteen `local_iv*` and none of `ivplugin_*`;
  `get_enabled_type_names()` then excludes `richtext` and every fixture of ours was "unknown or
  non-gradable". Upstream's generator works around it with `enable_bundled_contenttypes()`, and every
  `create_video()` fixture here now calls the same helper; fixtures also use a real type (`richtext`)
  because `require_usable_type()` refuses a name no content type declares. The live stacks have the
  bundled types in their config, but **check `enablecontenttypes` on any site before upgrading it**:
  a site whose list lacks them would drop every richtext, content bank and iframe interaction from the
  grade denominator on the learner's next save. Worth raising upstream as a default that fails open in
  the settings page and closed in the rule.
  **Since 2026120102 the module reads the list in one place**, `installed_contenttypes::get_enabled()`:
  unset or empty means every installed type (bundled and `local_iv*`) for the settings page, the editor,
  grading, the form, completion and the player alike, as `mod_flexbook` already did; a new direct
  `get_config()` of the setting fails `tests/local/installed_contenttypes_test.php`. A written list that
  lacks the bundled types still drops them, which is what the paragraph above warns about.

**Behaviour changes that ship with this sync**, all upstream's and deliberate: metadata is fetched only
from the allow-listed provider hosts (a Panopto server outside `panopto.com` / `panopto.eu` needs an
`allowedfetchhosts` entry); a paid content type without a confirmed activation is hidden from learners
and locked for editing, but its interactions **still count in the completion and grade denominator**
(upstream's choice, so a learner cannot reach 100 % until the type is activated or removed from
`enablecontenttypes`); an interaction whose content type is not in `enablecontenttypes` leaves the
denominator on the learner's next save. Eleven of the nineteen `local_iv*` content types on the fleet
stacks are paid (`purchaseemail` setting) and none holds an activation hash there — **activate them
with the purchase email before this version reaches a real site.**

**Admin pages on a server without internet access, measured 2026-09-03 after the sync:** 141 s per
admin page, the same freeze 1.9.x had. Not this plugin's own paths — those make zero requests since
2.0.0 — but `mod_flexbook`'s copy of `installed_contenttypes` still asked
`plugins_catalog::is_paid_component()` once per installed type, and a failed catalog fetch was never
remembered, so fourteen rows paid fourteen connect timeouts. Fixed twice: `plugins_catalog` now
remembers a failed fetch for 15 minutes (`FETCH_BACKOFF`, mirroring the licence server backoff),
`is_paid_component()` answers from the warm cache or the bundled file and never fetches, and
mod_flexbook uses `contenttype_activation::is_paid()`. Re-measured: 1.98 s cold, 0.26 s warm. The
technique that found it and pins it in tests: `$CFG->curlsecurityallowedport = '9'` blocks every
outbound URL at Moodle's curl security helper instantly, and each attempt surfaces as one
`url_blocked` debugging() call with a full backtrace — count the calls, do not time them.

Still open after the sync, in this repo (the licence-server privacy link and the silent `import_annotations`
miss have since been closed): VdoCipher is the only outbound call not behind the allow
list (it carries an `Authorization` header `remote_fetcher` has no parameter for); the `oembed_by_url`
cache wraps only `get_from_url`, not the iframe endpoint. In `mod_flexbook`: `activation_notice` calls
`\mod_flexbook\util::get_all_activitytypes_unfiltered()`, which that class does not override, so the
flexbook notice reads this plugin's `enablecontenttypes`.

Verified on the merged tree (2026-09-03): `mdl ci --only phplint,phpcs,phpdoc,validate,savepoints,mustache`
green; PHPUnit **279 tests, 873 assertions, green on m405 and on m502b** (169 of ours plus 110 of
upstream's, the pre-merge baseline being 169/657 on both); the leftover gate's 66 findings
byte-identical to the pre-merge list; grunt rebuilt exactly the three AMD bundles the merge combined.
Not run: Behat (none here) and the paid content types' behaviour with a real activation.

**`mdl ci --matrix` cannot run here** — it derives its legs from a MAH-style `ci.yml`, and this repo
carries upstream's own `gha.yml`. The eight legs that file declares were reproduced one by one
(`mdl ci moodle-mod_interactivevideo --branch <B> --php <P> --db <D> --only phplint,phpmd,phpcs,phpdoc,validate,savepoints,mustache,phpunit`,
two at a time). Result, 2026-09-03: **all eight legs green on every gate — phplint, phpcs, phpdoc,
validate, savepoints, mustache, phpunit (279 tests, 870 assertions, 2 skipped, on every leg)** — the
one red being grunt on the 4.5/8.1 leg. The grunt gate keeps its known inherited failure under the fleet's
`--max-lint-warnings 0`: **28 eslint warnings since 2.0.0, not 27** — the new one is upstream's
`amd/src/player/spotlightr.js:278` (`capitalized-comments`), left as upstream wrote it. GitHub's
`gha.yml` runs grunt without the cap, so it stays green there.

## The 2.0.1 sync (2026-09-10)

Upstream 2.0.1 (`9f894b5`, tag `v2.0.1`) is four commits and twelve inserted lines: `'itemnumber' => 0`
on the three XP-driven `grade_item::fetch()` lookups (`grade_sync::run()` rescale, `save_progress()`,
`override_completion_xp()`), one CSS line (`height: 100% !important` on the iframe inside a
flexbook-embedded `#video-wrapper.fb-interaction`) and the version bump. The reason is core's outcome
plumbing: ticking an outcome on the activity's settings form makes `edit_module_post_actions()` insert a
sibling `grade_items` row for the same instance (itemtype `mod`, same itemmodule and iteminstance,
itemnumber 1000 and up), and `grade_object::fetch_helper()` throws `morethanonerecordinfetch` on more
than one match — so from the moment an outcome was attached, the learner's save, the teacher's override
and the rescale on a changed maximum all died. `view.php` had pinned itemnumber 0 all along.

Merge `99efeef` on `sync/upstream-2.0.1`. The one conflict was `override_completion_xp()`, whose upstream
tail runs without the completion lock and outside our `try/finally`; the tail was kept as ours and only
our own fetch was pinned — the 2.0.0 shape, upstream's input on the fork's write path. Verified by a
second reader that each hunk landed in the intended function feeding the intended `grade_update()` /
`rescale_grades_keep_percentage()` call, that no un-locked duplicate of the override tail survived, and
that `db/` is untouched upstream: `db/upgrade.php` is byte-identical to `main`, so no savepoint had to be
checked against our shipped number (the 2.0.0 record asked for exactly that check).

**Version 2026091001 / `2.0.1+`, one above upstream's 2026091000**, because we ship something upstream
does not (the tests below) and the rule on this file is that our number stays above upstream's, or the
next sync has no resolution to fall back on. No upgrade step: nothing in the database changed.
`mod_flexbook`'s dependency floor (2026090300) is unaffected.

**Tests added, since upstream shipped the fix without one:** `tests/outcome_grade_item_test.php`
fabricates the outcome item the way core does, proves two siblings now exist on the instance, then
exercises the three writes. Run against the pre-merge tree it errored with `morethanonerecordinfetch`
at exactly the three sites (`locallib.php` save_progress and override_completion_xp,
`grade_sync.php`); after the merge it passes. A fourth, structural method scans every production PHP
file for `grade_item::fetch(` and asserts each call names `'itemnumber'` (four sites today), which is
the only thing that reaches `view.php` and any site added later. Mutation-checked by deleting the pin in
`grade_sync.php`: the rescale scenario and the scan both went red. The outcome-untouched control in the
behavioural scenarios is a sanity check, not the guard — both `grade_update()` paths address item
number 0 by literal — and its docblock says so.

**Verified**, the eight `gha.yml` legs reproduced locally two at a time as in the 2.0.0 sync
(`MOODLE_405_STABLE` 8.1/pgsql and 8.3/mariadb, `500` 8.2/pgsql and 8.3/mariadb, `501` 8.2/pgsql and
8.3/mariadb, `502` 8.3/mariadb and 8.3/pgsql): phplint, phpcs, phpdoc, validate, savepoints, mustache and
phpunit green on every leg, **312 tests, 928 assertions, 3 skipped**, and the m502 suite 312 / 933.
grunt stays red on the inherited baseline only — the same 28 eslint warnings, 0 errors, and stylelint
"Linted 1 files without errors" on both 4.5 and 5.2, which is the only gate that read the CSS hunk.
`amd/build` needs no rebuild: upstream touched no `amd/src`. GitHub Actions credit is still exhausted,
so this local run is the whole gate and every commit carries `[skip ci]`.

**The CSS hunk had no gate beyond stylelint and was not looked at in a browser.** Read against the
cascade instead: the pre-existing rule `.path-mod-flexbook #video-wrapper.fb-interaction
div.video-player iframe` already applied `height: 100%` to the player iframe, so the new rule only
raises that to `!important` (over an embed's own height attribute) and widens it to every iframe in the
wrapper. It renders only inside `mod_flexbook`; check a flexbook page carrying an interactive video on
m502 and m405 (`MANUAL-TEST-GATE.md` §0.1) before a release.

**Stacks.** Only m502 was running: `mdl upgrade m502` and `mdl phpunit-init m502` after the merge, with
`main` checked out — the mount is the working copy, so upgrading with the sync branch checked out and
then switching back would leave a site at 2026091001 over code at 2026090303, a downgrade that locks
every admin page. m405, m501 and m502b were stopped and still owe `mdl upgrade`, `mdl phpunit-init` and,
for m502b (created after the 2.0.0 note was written), the `enablecontenttypes` check from that note.
Worth knowing: a pending upgrade on a mounted stack **silences its cron sidecar** — `cron.php` exits
when `moodle_needs_upgrading()` — so a `version.php` bump in the checkout stops every scheduled and
adhoc task on that stack until the upgrade runs, `sync_grades` included.

**`mod_flexbook` has the same defect and its upstream fix does not cover it.** Upstream flexbook
v1.3.1 (`1932ce5`, not yet merged into our fork) pins `override_completion_xp()`'s fetch and scopes the
`flexbook_get_user_grades()` join to `itemtype = 'mod' AND itemnumber = 0`, but leaves
`classes/util.php` `save_progress()` (~:1690) and `push_grade_from_xp()` (~:2200) unpinned, so a
flexbook activity with an outcome attached still throws `morethanonerecordinfetch` on the learner's
save after that sync. Flexbook overrides both methods and calls no `parent::`, so nothing here reaches
it; a tester who hits that on a flexbook page will read it as this sync's regression, and it is not.
Its sync is queued as a separate task.

`MANUAL-TEST-GATE.md` was shipping in the install zip (written after `.gitattributes`, never added to
it); it is now `export-ignore` like the other two working documents.

## The 2.0.2 sync (2026-09-12)

Upstream 2.0.2 (`7687044`, tag `v2.0.2`) is one JavaScript fix and housekeeping: `amd/src/viewannotation.js`
persists the resume position synchronously when the tab is hidden or the page unloads
(`saveWatchedPoint()` over `fetch` with `keepalive`, a `pagehide` listener, `onPaused(savepoint, knownTime)`,
a save on every hide rather than only under `pauseonblur`, and `beforeunload` no longer calling
`$(document).off()`), its rebuilt bundle, the catalogue version of `local_ivanalytics` in `plugins.json`,
and the version bump. No PHP changed, so the PHP gates could not fail on it — which is what makes the
JavaScript the whole review.

Merge `f1395b9` on `sync/upstream-2.0.2`. Conflicts only in `version.php` (**2026091101 / `2.0.2+`**, one
above upstream's 2026091100, same rule as 2.0.1) and in the compiled bundle, which was rebuilt from the
merged source with `mdl grunt m502 mod/interactivevideo` (the rebuild changed only that bundle, so the
build is deterministic for the rest). The source auto-merged: the fork's own changes to that file
(`inlinePayload`/`applyInitialData`, the `toUpdatetime` block) sit in other regions, and a second reader
confirmed the merged file decomposes exactly into fork changes + upstream 2.0.2 + the fork commits below,
with every `onPaused` caller compatible with the new signature. `db/` untouched upstream; the last savepoint
stays 2026090300.

**Upstream's fix is single-fire, and the fork replaces the latch with a value guard.** `leaveWatchedPointPending`
is set to true on a forced save so that `pagehide` and `beforeunload` do not send the leave twice, and is
never cleared, so after the first hidden tab every later forced save returned early: a learner who looked
away once and watched on lost the position on close — the case the release exists to fix. The first fork
answer (`9134d09`) cleared the flag when the tab came back into view and on `pageshow`; an adversarial
review then found the case it still lost: with `pauseonblur` off, **fifteen of the twenty-one players keep
ticking in a hidden tab** (`player.useAnimationFrame` is false for them, so `lastKnownTime` advances on
every native `timeupdate`), and a close from the hidden state never passes through the visible branch that
cleared the flag. The manual scenario written for the fix had "return before close" in every step and
could not have seen it. So the latch is gone (`76ebd7d`): a forced save is skipped only when it
repeats the point already stored — which is exactly what the second unload event on one close does — or
when there is no completion row to store it in (a guest or a preview, completion id 0, which the server
only returns early for). The visibilitychange handler and the unload listeners are back to upstream's
shape, so the diff against upstream in that region is the guard and nothing else. Two things the review
named and left alone, both upstream's: `lastSaved` is set before the `keepalive` request is issued, so a
request that silently fails can never be resent with the same value; and the play-tooltip string promise
it stopped awaiting was left dangling — two new `promise/*` eslint warnings under the fleet's zero-warning
cap, kept as intended (a save on unload must not wait for a label) with the value returned and a rejection
absorbed (`13bca1b`), so the grunt baseline stays at its inherited 28.

**Pinned structurally, since there is no JavaScript harness here:** `tests/watchedpoint_leave_test.php`
(`basic_testcase`) reads the source and the source map — the latch is absent, the two guards are present,
the throttle stays behind the force check, and the map's embedded source carries the guard (the only
automated proof the bundle was rebuilt). Mutation-checked by putting the latch back in place of the value
guard: two of four red.
Upstream keeps editing that region, so this is what stops the next merge from bringing the flag back
cleanly. **The behaviour itself has no automated gate**; `MANUAL-TEST-GATE.md` §A.8 holds the scenario
(`pauseonblur` off, play, hide the tab and let it play on hidden, close without returning: `lastviewed`
must reach where the hidden tab got to — upstream and the first fork fix both freeze it at the hide; then
hide, return, watch on, close; then both again with `pauseonblur` on, where the hide is the right value). **Not measured on the Moodle app**,
where it matters most: in the app's web view `pagehide`/`beforeunload` do not fire when the OS kills a
suspended app, so `visibilitychange` is the only save path there, and `fetch` `keepalive` support in
WKWebView is unverified.

**Traps met on the way, worth keeping:**
- A mutation check that deletes a block and re-inserts it by hand can leave a duplicated or misplaced
  comment behind (it did, twice, before being caught by `git diff <prev> HEAD -- <file>`); copy the file
  aside and restore the saved bytes, then diff against the previous commit before committing.
- A fix reviewed only against the scenario it was written for passes its own review. The refuter that
  found the close-from-hidden case was given the *premise* to refute, not the fix to confirm; keep that
  shape for anything whose test is prose.
- The checkout is one working tree shared by every session and bind-mounted into m502/m502b. It was on
  another session's unpublished branch (`fix/close-string-admin-modal`, version 2026091002, which had
  been upgraded into m502's site) when this started; the branch was left intact and its owner (session
  "dev-24") rebases it above 2026091101 after this merge. **Which branch was checked out when a result
  was measured is now a variable in any number either session quotes.**
- `saveWatchedPoint` is the only client→`ajax.php` caller written as a raw `fetch` rather than
  `$.ajax`/`$.post` (`rg -n 'fetch\(' amd/src/*.js`), so an endpoint-inventory sweep keyed on jQuery
  calls misses it — the same way it misses `report_base.js`.
- `local_ivanalytics` 1.3.4 (vendor, imported 2026-09-12 by session dev-24) declares
  `'mod_interactivevideo' => 2026091100`; its floor was pinned down to 2026091000 while our main was
  2026091001, and that pin is reverted only after this sync lands and m502 is upgraded — an unsatisfiable
  floor on any installed plugin blocks the whole site's upgrade. Its own bundle (`amd/build/main.min.js`,
  no `amd/src`; source recoverable from the `.map`) carries the identical single-fire latch
  (`flushLeaveSave`/`leaveSavePending`): fixing it means owning a vendor-built file across every future
  import, which is the user's call, not ours.
- Upstream's `CHANGELOG.md` has no 2.0.1 or 2.0.2 heading; the file understates the release by two and
  that gap is upstream's to close, not ours (we own only the `[Unreleased]` block, which now carries the
  fork entry for the leave fix).

**Verified** (GitHub Actions credit still exhausted; every commit carries `[skip ci]`): the eight
`gha.yml` legs locally — phplint, phpcs, phpdoc, validate, savepoints, mustache, phpunit green on every
leg, **313 tests, 937 assertions, 3 skipped**; m502 suite on the final tree **317 tests, 957 assertions** after `phpunit-init`, and the new file green on its own; grunt red only on the inherited
baseline, re-confirmed at exactly the same 28 warnings after the tooltip fix (0 errors, none in
`viewannotation.js`), stylelint clean; leftover at the inherited 66, none in a touched file (the final 5.2 leg: phplint, phpcs, phpdoc, validate, savepoints green — phpcs caught one 138-column line in the new test on the way, wrapped). m502 upgraded to 2026091101 with `main`
checked out after the merge; m502b (running, at 2026091001, no test run in progress) upgraded and re-inited in the same step; m405 and m501 still stopped and owing `mdl upgrade`
+ `mdl phpunit-init`.

## The 2.2 sync (2026-10-03)

Upstream `dcbfb36` (release 2.2, version 2026100100) is ten commits over the 2.0.2 base, 78 files and
+5,522/-351 lines. 2.0.3 (`80de576`) mints the VdoCipher OTP for the viewer on every player load
(one-hour TTL instead of thirty years, stored in no URL any more) with an optional watermark
(`vdocipher_annotate`, `classes/local/vdocipher_otp.php`). Nearly everything else is one commit,
`0272162`, released as 2.2; upstream's CHANGELOG files the outcome work under a 2.1.0 heading that no
`version.php` ever carried. It rates learning outcomes from interactions
(`classes/local/outcome_mapping.php`, the mapping kept in the item's `advanced` JSON, the `rate_outcomes`
ad hoc task, outcome lists on the start and end screens, a report column), stores H5P recordings as
files of the learner's log (`recording_store`, the `upload_recording` action, mentioned in no CHANGELOG
entry), adds needs-grading content bank work and optional `local_ivpeerwork` hooks, and supports Moodle
5.3 (`completion_manual` on 5.3, dark-mode CSS).
**Nothing in `db/` changed**, so there is no upgrade step and no savepoint to check against ours; the last
savepoint stays 2026090300. The eight `local_iv*` content types now require 2026100100.

Merge `c66b2f2` on `sync/upstream-2.2`, done in the worktree `~/dev/moodle-mod_interactivevideo-sync` so
the mounted checkout never left `main`. 28 conflicted paths: 26 content conflicts and the two
`phpunit.xml` modify/delete (kept deleted). The shape is the earlier syncs' one, upstream's inputs on
the fork's write path:

- `locallib.php`, six hunks. `save_progress` keeps the fork's locked, transactional block; git had paired
  it with upstream's log block, which was ported into the fork's own log write instead (adopt a log made
  before the completion, `completionid IS NULL`; keep its file addresses as @@PLUGINFILE@@). The two
  progress deletes keep `delete_completion_row()`. `delete_completion_data` keeps the primary read and the
  helper, plus upstream's outcome re-rating and peer-review author resync. `override_completion_xp` keeps
  the locked tail; `mark_graded()` went inside the closure and `rate_user()` after the grade, still under
  the lock.
- `ajax.php`, three hunks. `delete_item` reads the item (type and mapping) before the row goes and queues
  upstream's outcome backfill. `get_vdocipher` builds upstream's payload behind the fork's entitlement
  check and keeps the curl timeouts.
- `classes/form/base_form.php`, three hunks: both sides' properties; upstream's spelling of the two
  equivalent `advanced` and course-default hunks.
- The four external class import blocks: ours (`core_external` imports, no `external_compat::load()`).
  `classes/local/external_compat.php` stays in the tree, unused, because the fork requires 4.5.
- `amd/src/viewannotation.js`: ours, the value guard; upstream still carries its latch, so the merge would
  have brought it back. `plugins/contentbank/amd/src/main.js`: ours plus upstream's `!needsGrading`.
- `styles.css`: upstream's dark-mode checkbox rule gained the `.form-switch` exclusion the other four
  rules carry; three of upstream's new selectors were wrapped for stylelint's 132 columns.
- `version.php`: **2026100101 / `2.2+`**, one above upstream as before; `requires` stays 2024100700 and
  `supported` stays `[405, 502]` (see below). `CHANGELOG.md`: both, ours above.
- The 12 conflicted bundles were rebuilt from the merged sources, not merged.

**Defects the auto-merge produced without a marker**, all fixed in the merge commit, and the class the
2.0.0 record warned about:

1. `save_progress`: upstream's `rate_user()` and `screen_rows()` landed after the fork's grade block
   naming `$items` and `$contextid`, neither of which exists in the fork's function. `rate_user()` types
   `array $items`, and argument coercion runs before its `is_enabled()` test, so **every learner save
   would have thrown a TypeError, outcomes on or off**. It now reads the reachable rows the completion
   was computed from, which `get_completion_inputs()` hands back as `rows`.
2. `save_log`: upstream's encoding rewrite landed after the lock was released, read `$record->id`, which
   the fork leaves unset when it gives up an insert, and could write an older text over a concurrent
   save's newer one. It now runs under the lock, for a row actually written.
3. `upload_recording` arrived whole and unconflicted: authorised against the posted `contextid`, no
   `require_login()`, a log row read and created without the completion lock
   (`recording_store::get_log_id()`), and guests, who are one account, sharing one log row and its
   files. Rewritten: the interaction decides activity and context, `require_login()`, guests refused,
   and `get_recording_log_id()` creates the row under the lock tied to the learner's completion, so the
   next `save_progress` updates it. That is a seventeenth primary-routed read; the inventory test counts
   17 now.
4. `quicksettings_form` read the stored display options from the posted `interaction` id, so a forged id
   copied another activity's three outcome options. It reads `$cm->instance`.
5. `base_form`'s new outcome section and its validation took the posted `annotationid` and `cmid`, which
   listed another activity's outcomes and linked to its settings. They follow `authoritative_fields()`.

Checked and clean: the three from the 2.0.0 record (the `update_watchedpoint` zero-id guard, the `$cm`
both `delete_progress_by_*` use, `override_completion_xp`'s capability check); the latch absent from the
source and the source map; the four `itemnumber` pins, with no new `grade_item::fetch(` site (the outcome
code uses `fetch_all`). The local_ivpeerwork copies are deleted in `delete_log_files_in_context()`, the
one helper every log deletion goes through, rather than inline at upstream's six sites, so un-marking
and privacy erasure now remove them too.

**Behaviour that ships and is worth knowing.** The VdoCipher entitlement check now runs on every player
load: a viewer of an activity's own video passes, anyone else needs `:edit`. The watermark sends the
viewer's name, email, username, id and address to VdoCipher, and the privacy provider still declares no
VdoCipher external location; that gap predates the sync and is now wider. Outcome ratings are written
through the gradebook after the save's lock is released, the same as `grade_update()`, so two overlapping
saves could leave the older one's ratings last, the race the grade had (closed in 2026122300, "What follows
the progress" below); `rate_all()` in the ad hoc
task reads every completion row without the lock or a primary pin. Guests get an error from the recording
upload. `interactivevideo_display_options()` gained an optional parameter; it is a global function, and
nothing in `mod_flexbook` or the `local_iv*` types calls it. No public `interactivevideo_util` signature
changed.

**Tests.** Upstream's six new test files run here, and two of them assumed upstream's code:
`outcome_form_test::test_set_data_default_prefills` opened a form for an invented item id 5, which the
fork's form refuses because an existing interaction takes its activity from its row (now a real item),
and both `outcome_screen_test` import cases called `import_annotations()` without the fork's source
context argument. Added: `tests/recording_upload_test.php` (the row created once under the lock and tied
to the completion, reused, then written by `save_progress` with its addresses encoded, plus a structural
check of the action), `tests/outcome_form_target_test.php` (section and validation, each with a control
naming the right activity), and a quick-settings case in `dynamic_form_context_test.php`.
Mutation-checked in one run with six mutations, one per guard (guest refusal, the completion tie, the
`interaction` read, the section's and the validation's instance, the encoding in the fork's log write):
exactly the six intended tests went red, and the files were restored from saved bytes.

**Bundles.** `mdl grunt` cannot build a worktree: it resolves the source through `plugins.conf` to the
mounted checkout. The `node:22-bookworm` image is no longer on the host either, and pulling one is a
download. What worked: the `moodle-dev-ci:8.4` image (node 22), the 5.2 core mounted **read-only** at
`/app` with the worktree at `/app/public/mod/interactivevideo`, `--entrypoint bash`, and
`npx --no-install grunt amd --root=… --max-lint-warnings=-1`. Two traps on the way: `grunt ignorefiles`
writes `.eslintignore`, `.stylelintignore` and `phpcs.xml` at the core root, so a read-only core fails
until scratch copies of those three files are bind-mounted over them (the core copies were checksummed
unchanged afterwards); and `--root=public/mod/interactivevideo` does not build the subplugins, so the
content bank needs a second run with `--root=public/mod/interactivevideo/plugins/contentbank`. The bundles
upstream built and the merge did not touch (`report_outcomes`, `player/vdocipher`, `fbmain`) came out
byte-identical, and a second full build reproduced every committed bundle, so the output is
deterministic for this toolchain.

**Verified** (GitHub Actions credit still exhausted; every commit carries `[skip ci]`):

- 5.2 / PHP 8.4 / pgsql, `--only phplint,phpcs,phpdoc,validate,savepoints,mustache`: all six OK on the
  final tree (phplint 175 files, phpcs 175/175, 34 templates), the same six OK on unmodified `main`
  (`60239be`, 158 files, 33 templates), so nothing inherited and nothing new.
- PHPUnit on that leg: **387 tests, 1209 assertions, 3 skipped**, green. The first run, before the two
  retargeted tests and the new ones, was 380 tests with 3 errors, all named above.
- 4.05 / PHP 8.3 / MariaDB, the same static gates plus PHPUnit: all OK, 387 / 1209 / 3 skipped.
- leftover: the sorted file:line lists of `main` and the merge are identical, 66 each.
- grunt: red only on the inherited eslint baseline, the same 14 warnings by file and rule (lines moved)
  inside the same "28 problems"; stylelint "Linted 1 files without errors" after the wrap, on the 5.2
  and the 4.05 legs.
- Not run: the other six `gha.yml` legs, Behat (none here), and anything in a browser: the outcome screens
  and report column, the dark-mode CSS, the needs-grading badge and the VdoCipher player.

**Owed before or after the merge into `main`.** The owner decides on `supported`: upstream declares
`[400, 503]`, we stay at `[405, 502]`, and reaching m53 means bumping `max` to 503 and adding a 5.3 leg to
`gha.yml`. After the merge, every running stack owes `mdl upgrade` (to 2026100101, with `main` checked out)
and `mdl phpunit-init`; until then the bump silences each stack's cron, and the eight `local_iv*` types
cannot be upgraded past their own 2026100100 floor.

## The 2.3 sync (2026-10-26)

Upstream `fbee8a0` (release 2.3, version 2026102600) is two commits over `dcbfb36`, 31 files. Nothing in `db/`
changed. What it brings:

- **`preventdevtools`**, a behaviour option (default off): in the learner's view `viewannotation.js` blocks the
  context menu and the devtools shortcuts, and once a second probes for open devtools three ways (window
  chrome size, `console.table` against `console.log` timing, a `toString` trap), then destroys the player and
  shows `devtoolsdetected`. It is a deterrent, not protection: anyone can fetch the media URL or disable
  JavaScript. Two costs worth knowing before recommending it: the probe logs and clears the console every
  second, and the size check reads `outerHeight - innerHeight > 260` in mixed units, so a learner who zooms
  the page in a narrow window can, by that arithmetic (not measured), trip it with one axis over its threshold and lose the player. Kept as upstream
  wrote it; no browser check was made.
- **Rich Text gains an audio track**: one file in the item's `itext1` area and an autoplay flag in `intg1`,
  played by a sticky bar (`plugins/richtext/amd/src/player.js`, `plugins/richtext/styles.css`), in this
  activity and in `mod_flexbook` (`fbmain.js`). The fork's existing paths already cover the area: both
  `pluginfile` allow lists, backup and restore, `copy()`, the item delete and the export. `intg1` reaches
  `get_content()` because `render_interaction()` passes the whole projected row.
- CSS for flexbook 1.6 (`#video-wrapper:not(.fb-interaction)`, the chapter title width, dark controller
  buttons), dark-mode `--ivwhite`/`--ivlight` lifted off near-black, bold at 500.

Merge on `sync/upstream-2.3`, done in the worktree `~/dev/moodle-mod_interactivevideo-sync`. Conflicts:
`version.php` (ours: **2026102601 / `2.3+`**, `requires` 2024100700, `supported` `[405, 503]`),
`CHANGELOG.md` (both, ours above), `styles.css` (both), the two `phpunit.xml` (kept deleted) and the
`viewannotation` bundle (rebuilt). Fork changes on top of upstream's code:

- The two new rules in `styles.css` and every selector of the new `plugins/richtext/styles.css` carry
  `:where(.path-mod-interactivevideo *)` on their subject, which the readiness test requires and which adds
  no specificity, so upstream's cascade is unchanged. Every page the bar renders on carries that body class
  (the course-page modal is an iframe of `view.php`, and flexbook adds the class itself).
- The devtools block lives in `guardAgainstDevtools()`, outside `init()`: inside it, it pushed `init`'s
  complexity to 22, a new eslint warning over the cap of 27. `probeFn` got a comment body, since upstream's
  empty function was another.
- `devtoolsdetected` and `preventdevtools` in `lang/pt_br`.

The bundles were built from the worktree with `node:22-bookworm`, the 5.2 core at `/app` and the worktree
bound over `public/mod/interactivevideo`, the command `mdl grunt` runs (once more with
`--root=public/mod/interactivevideo/plugins/richtext` for the subplugin). Tests and gates: see the pull request.

## The 2.4 sync (2026-11-10)

Upstream `4e0d95b` (release 2.4, version 2026111000) is two commits over `fbee8a0`, 58 files. Nothing in `db/`
changed. What it brings:

- **Generated sound effects.** `amd/src/sound.js` (2.6 KB built, so no `-lazy` treatment) plays short Web Audio
  tones: `pop`, `point`, `undo`, `shortalarm`, `alarm`. `viewannotation.js` sets `window.IVAudio = Sound.effects()`,
  objects with `play()` in the shape the content types call (`window.IVAudio?.pop.play()`), so every player page
  pulls the module. `type/base.js` plays `undo` on mark-undone, and the content bank imports `play`. The four MP3s
  in `sounds/` are deleted; `sounds/sample.mp4` stays (the autoplay probe). **Three dependants still name the
  deleted files** and lose those sounds (a 404 per page, no error): `local_ivh5pupload` (`pop.mp3`),
  `local_ivinlineannotation` (`short-alarm.mp3`, `alarm.mp3`) and `mod_flexbook` (`view.js`, `interactions.js`:
  `pop.mp3`, `point-awarded.mp3`). Nothing in this repository names them any more.
- **`startscreenonly`**, an appearance option (default off, hidden in the form under distraction-free mode): in
  default mode `view.php` renders `player/startscreenpage` (the start screen in a 16:9 frame), skips the view
  event, prints the footer and stops; `launch.js` opens `view.php?embed=1&autostart=1` in a full-viewport modal on
  play, and that embedded load, being distraction-free, logs the view and sets view completion. `autostart` only
  makes `viewannotation.js` autoplay past the intro; it reaches no server check. Off for preview, a moment link
  (`t`), the mobile app and the iframe mode, because each of those forces distraction-free or is excluded.
- The side-panel design system (`--iv-panel-*` tokens on `.iv-sidebar`, `iv-panel-*` components,
  `templates/sidepanel_head.mustache`, `docs/design-system.md`), the stylesheet scoped to
  `:where([role="main"], .modal)` so its form and badge rules leave the page chrome alone, the labelled toolbar
  on large screens, no rotate-on-hover, the import dialogue's Cancel button, `manage.php`'s heading, km strings,
  the `plugins.json` catalogue, and the general settings page's paid-content notice removed.

Merge on `sync/upstream-2.4`, in the worktree `~/dev/moodle-mod_interactivevideo-sync`. Conflicts: `version.php`
(ours: **2026111001 / `2.4+`**, `requires` 2024100700, `supported` `[405, 503]`; the content bank takes upstream's
2026110300), `CHANGELOG.md` (both, ours above), `gha.yml` and the two `phpunit.xml` (kept deleted), `styles.css`
(six hunks), `settings.php` and `lang/en` (the notice), `view.php` (the poster `<img>`), `launch.js` (both sides
made the same null-card fix; our comment kept), the imports of `viewannotation.js` and the content bank's
`util.js` (both sides), `lang/km`, and every bundle (rebuilt). Fork changes on top of upstream's code:

- `styles.css`: upstream's new main-region scope and our `:not(:where(.form-switch, .form-switch *))` and
  `.bg-primary:not(.navbar)` exclusions are combined, both at zero specificity, since a 5.x switch or a theme
  bar can still sit inside the scoped region. The light `--iv-panel-bg`, `-fg` and `-border` read
  `--bs-body-bg`, `--bs-body-color` and `--bs-border-color` first. The start frame's
  `max(0px, min(...))` radius moved into a custom property read through `var()`, which the stylelint length rule
  does not read. Every new selector is already scoped (`.path-mod-interactivevideo` or
  `#page-mod-interactivevideo-view`), so the inherited-unscoped list is unchanged at 200.
  **One new `!important` is kept**: `box-shadow: none !important` on the labelled toolbar buttons beats
  Bootstrap's `.shadow-sm`, itself `!important`, which `local_ivplaylist`, `local_ivreaction` and
  `local_ivtranscript` put on their toolbar buttons; two of those ship only `amd/build`.
- The paid-content notice: upstream's removal taken, so our development-site sentence and the three strings
  went with it (the class `admin_setting_infonotice` stays, as upstream keeps it). The per-type activation
  notice (`classes/local/activation_notice.php`) is unaffected.
- `view.php`: upstream computes the poster url earlier for the new page; the hidden `<img>` keeps `s()`. The new
  page's poster derives from the `PARAM_URL`-cleaned value or core's generated image.
- `viewannotation.js`: the autostart branch pushed the `annotationitemsrendered` handler to complexity 22, so the
  resume-and-autoplay block is `resumeOnFirstRender()`; the eslint warnings are again the inherited 27, the same
  by file and rule.
- `startscreenonly` in `lang/pt_br`. Upstream itself added the option to every list that names display options:
  `interactivevideo_display_options()`, the mod form section and its `moodleform_mod` list, `quicksettings_form`,
  `settings_form`, `reset_form` and the `defaultappearance` choices. Backup and the course defaults
  copy the `displayoptions` JSON whole, no web service or mobile output lists the options, and
  `quick_edit_field` writes item columns, not display options.

The bundles were built the 2.3 way (`node:22-bookworm`, the 5.2 core read-only at `/app` with scratch copies of
`.eslintignore`, `.stylelintignore` and `phpcs.xml` bound over it, the worktree over
`public/mod/interactivevideo`, `npx --no-install grunt amd --root=... --max-lint-warnings=-1`, once more with
`--root=public/mod/interactivevideo/plugins/contentbank`). The same run over an export of `380a6c5` reproduced
every committed bundle, and `sound.min.js` came out byte-identical to upstream's. Tests and gates: see the pull
request.

## The 2.5 sync (2026-11-29)

Upstream `a5f416f` (release 2.5, version 2026112701, tag `v2.5`) is five commits over `6f416e7`, 91 files. Nothing in
`db/` changed but `caches.php`, so there is no upgrade step. What it brings:

- **A site-wide video watermark** (`mod_interactivevideo/watermark`, an appearance setting validated by
  `admin_setting_watermark`, parsed by `classes/local/watermark.php`): `text|color|opacity|size%|position`, with the
  viewer's own `{fullname}`, `{email}`, `{idnumber}` and three more filled in server-side, drawn by
  `player/annotationcanvas` over the video and fitted to it through `--iv-ratio`. The colour is matched against a hex,
  name or `rgb()`/`hsl()` pattern before it reaches the `style` attribute, and the text is a double stash. It is a
  deterrent, not protection, and it renders only in this activity's player: `mod_flexbook` has its own canvas.
- **`getPoster(url)` on every provider player** and the shared `player/poster` module (`fetchThumbnail`, `fetchPage`,
  `fetchPageImage`). Nothing in this plugin calls `getPoster()`; it serves upstream's `filter_iv`, which embeds a
  player outside an activity.
- Playback speed for Bunny Stream and Rutube, caption menus for Rutube, Vidyard and Wistia (labels from the provider,
  which the menu already sets as text), PeerTube's aspect ratio from the API answer, Vimeo channel and showcase links,
  wider Panopto and Bunny Stream link patterns (`lib.php` and the players), inline activities kept in the course
  overview table (`interactivevideo_page_lists_activities()` reads `core_external::get_fragment()`'s arguments from
  the backtrace), `format_mtubeli` beside `format_mtube` in `quicksettings_form`, DynTube no longer playing on load,
  and upstream's own version of the fork's comment-placement clean-up (#113).

Merge on `sync/upstream-2.5`, in the worktree `~/dev/wt-iv-sync-2.5`. Conflicts: `version.php` (ours: **2026112900 /
`2.5+`**, one day above upstream's 2026112701; `requires` 2026100501, `supported` `[503, 503]`), the comment-placement
hunks in `lib.php`, `locallib.php`, `view.php` and `interactions.php` (ours, the same change), one `save_progress`
hunk in `locallib.php` (ours, the locked block), `classes/form/video_upload_form.php` (kept deleted), the template
docblock (ours), `db/caches.php` and `lang/en` (ours, see below), seven players and every bundle (rebuilt).

**Not taken: the widening of the provider lookups.** Upstream replaced the capability checks of `get_from_url` and
`get_vdocipher` with `interactivevideo_util::require_player_access()`, which admits any context of a course the caller
can access (`can_access_course()`, so guest access too), and put `get_from_url` behind
`remote_fetcher::fetch_cached()` and a new `iv_provider_responses` cache of raw answers. Taking it would have undone
two fork rules at once: a learner's lookup limited to the URLs the players build from the module's own videos
(`metadata_lookup`, with its cleaned, bounded cache, failure memory and per-caller ceiling), and a VdoCipher OTP minted
only for the activity's own video. All of it was left out: the method, `fetch_cached()`, the cache definition and its
string, and the two upstream test files that prove only the widening (`player_access_test`,
`provider_response_cache_test`). The consequence is that `getPoster()` answers with no poster outside an activity for
anyone not authoring there; inside an activity the posters come from `load()` as before. `videos.sproutvideo.com`
stays on the fetcher's host list, harmless here because a page answer from it is refused (`metadata_lookup::PAGE_TYPES`).

Fork changes on top of upstream's code:

- The seven conflicted players keep the fork's iframe construction (`embediframe`'s `iframeFromHtml()` and
  `buildIframe()`, PeerTube's `embedUrl()`), never the answer's markup. Upstream's Bunny Stream fix, rewriting
  `autoplay=true` in the answer's HTML, became the same rewrite on the embed address in `playerAddress()`; its
  SoundCloud and Spotify "several players on one page" fix is already what building the iframe per node does.
- Two of upstream's `getPoster()` went through the fork's own id handling, which `client_sinks_test` holds them to:
  SproutVideo's embed page address is `embedUrl(videoId)` (each segment encoded) instead of a template with the raw
  id, and Rutube's reads the id and key through `parseLink()` (the id checked against `VIDEO_ID`, the key encoded)
  instead of its own looser pattern, so its lookup is the one `load()` asks for.
- `viewannotation.js`: upstream's `--iv-ratio` block sat inside `onLoaded()` and raised it to complexity 22, a new
  eslint warning over the cap; it is the module-level `setRatioProperty()`.
- `tests/metadata_lookup_players_test.php`: `player/poster.js` is a shared helper beside `player/oembed.js`, with one
  `get_from_url` and one `fetchOembed()`, and no module of the plugin calls `getPoster()`; Gumlet's pinned
  `fetchMeta(parsed.assetId)` count is 3 (its `getPoster()` asks the same lookup as `load()`).
- `styles.css`: the watermark box's two `min()` moved into custom properties read through `var()`, for the stylelint
  length rule.
- The three watermark strings in `lang/pt_br`.
- `tests/watermark_test.php` carries its metadata in attributes (`#[CoversClass]`, `#[DataProvider]`): upstream
  writes docblocks for its 4.0 floor, which PHPUnit 11 on 5.3 reports as two deprecations.

Tests and gates: see the pull request.

## The 2.5.1 sync (2026-12-13)

Upstream `80fd715f` (release 2.5.1, version 2026121002) is seventeen commits over `a5f416f`, 25 files. Nothing in `db/`
changed but the skip segment's `services.php`, so there is no upgrade step and no savepoint to check against ours. What it
brings:

- **Security, three commits.** `13bae81b` ties interaction ids to the checked activity context: new
  `interactivevideo_util::get_context_cm()`, `require_item_in_context()` and `get_item_context()`; `get_item`,
  `get_items`, `copy_item`, `quick_edit_field` (which also refuses the id, context and type columns),
  `override_completion_xp`, `get_log`, `delete_item` and `get_report_data_by_group` scoped to the context;
  `import_annotations` re-reading each source row and requiring `:edit` in its activity; `base_form` and
  `bulk_upload_form` forcing their ids in `get_data()`. `68d33f15` restricts `ivplugin_skipsegment_add_skip` to editors
  and takes its ids from the activity (Skip Segment 1.2.1). `d873a4b1` resolves the activity context in `ajax.php` when a
  request names a course context and a `cmid`, because the editor and many `local_iv*` types send `get_item` that way.
  Every one of these is the shape the fork already closed by deriving the context from the row; upstream checks the
  posted context instead, and checks that the id belongs to it.
- Editor fixes: shortcuts after clicking the video or a control, Ctrl/Cmd + click selects, popovers stay open, the
  focus ring of an opened interaction, the video kept in bounds beside a bottom interaction, Paste clears the copied
  interactions, and Upload and Paste say which interactions they left out (`importskippedsingle`,
  `importskippedunavailable`, `interactionsnotimported`).
- JSZip no longer calls RequireJS's synchronous `require("stream")` (the factory shadows `require`), `plugins.json`
  catalogue versions, the CHANGELOG, and the committed `phpunit.xml` sequence starts.

Merge on `sync/upstream-2.5.1`, in the worktree `~/dev/wt-iv-sync-251`. Conflicts and their resolution:

- `ajax.php`, ten hunks, all **ours**: `format_text`, `get_items`, `copy_item`, `delete_item` (two),
  `get_report_data_by_group`, `get_log`, `get_taught_courses`, `get_cm_by_courseid`, `set_defaults`. The fork's actions
  derive the activity from the item, instance or completion row, call `require_login($cm->course, false, $cm)` and
  `coursestaff::require_staff()` or `course_entry::require_capability()` there; upstream's checks on the posted context
  add nothing to that and two of them read a fact the fork does not trust (`get_taught_courses` asking `:edit` in
  whatever context was posted, `get_cm_by_courseid` asking the capability without course entry).
  Two upstream hunks auto-merged and are kept: the course-context-plus-`cmid` resolution at the top (its comment
  rewritten to say what it does here: it names the context the caller could have posted, so it widens nothing, and only
  the actions that read the posted context, `format_text`, `get_from_url` and `get_vdocipher`,
  see it) and `delete_default`'s refusal of a `courseid` that is not the posted context's course, after the fork's
  course-entry check. Every in-tree caller that posts a course context with a `cmid` sends a real course module id of
  an interactive video in that course (`type/base.js`, `viewannotation.js`, the five `local_iv*` `get_item` calls).
- `locallib.php`, six hunks. `get_items`: upstream's `validate_module_instance()` in front of the fork's
  `get_cached_items()`. `copy_item`: upstream's `require_item_in_context()` inside the fork's `read_from_primary()`.
  `quick_edit_field`: upstream's (the type from the scoped row); the fork's `QUICK_EDIT_ALLOWED_COLUMNS` above it still
  refuses everything upstream's new list names. `import_annotations` (docblock, head and loop): rebuilt from both, see
  below.
- `classes/form/bulk_upload_form.php`: the fork's pre-check loop (content bank files judged before any row), with
  upstream's `$skipped` recording moved into the fork's write loop, where upstream had it. Upstream's `get_data()` there
  auto-merged and is kept: it forces the ids from the fork's own derived context.
- `amd/src/editannotation.js`, three hunks, both sides: `decorateWithProp()`, `prop || '{}'` and `parseAjaxReply()` kept,
  upstream's skipped report, empty-import notice and clipboard clear added (the clear after `parseAjaxReply()` succeeds,
  so a refused paste keeps the clipboard).
- `amd/src/libraries/jszip.js`: upstream's edit landed on the loader, as the `-lazy` note below predicts. The loader is
  ours; the comment and the shadowed `require` went into `jszip-lazy.js`, whose body is now upstream's.
- `plugins/skipsegment/classes/external/add_skip.php`, two hunks: **ours**, see below. `db/services.php`: upstream's
  `capabilities` line added. `version.php`: **2026121001 / `1.2.1+`**, one above upstream's 2026121000.
- `version.php`: **2026121304 / `2.5.1+`**, one above ours (2026121303) and upstream's (2026121002); `requires`
  2026100501 and `supported` `[503, 503]` as before.
- `lang/en`: both (three fork strings, two of upstream's); `lang/pt_br` gained the three new strings and the
  Ctrl/Cmd + click line of `keyboardshortcuts`.
- `plugins.json`: upstream's bump of `local_ivvideotrack`, written `2026121000`. Upstream wrote `20261210000`, the same
  extra digit the fork corrected in e56f77cf; eleven digits compare above every real version, so the catalogue would
  offer that update for ever.
- `phpunit.xml` and `plugins/contentbank/phpunit.xml`: kept deleted (the 2.0.0 rule).
- The bundles were rebuilt, not merged: `MDL_GRUNT_SRC=$HOME/dev/wt-iv-sync-251 mdl grunt m503 mod/interactivevideo`, and
  the same for `mod/interactivevideo/plugins/skipsegment` (upstream built its bundle from upstream's source).

**Defects the auto-merge produced without a marker**, all fixed in the merge commit:

1. `classes/form/base_form.php` gained upstream's `public function get_data()` beside the fork's own, a fatal
   "Cannot redeclare" on every page that loads any content type form. Upstream's copy is removed: the fork's forces the
   same four ids (and the id and type) from `authoritative_fields()`, which take the activity from the item's row or
   the posted `annotationid`, never from a posted `contextid`.
2. `override_completion_xp()`: upstream's `validate_module_instance($context, ...)` landed above the line where the fork
   first assigns `$context` (from the record's own activity), so every XP override would have thrown on an undefined
   variable. Its intent is kept after the derivation: the `contextid` the caller passes must be the record's activity's,
   or `invalidcoursemodule`, before the staff check and the lock.
3. `import_annotations()`: git kept the fork's signature and pre-check but took upstream's loop, which clones the stored
   row and keeps only the title and timestamp from the request. Fed by the fork's `ajax.php`, which passes the rows with
   the author's edits, that silently dropped the XP re-score the import dialogue and the paste flow offer. Rebuilt as
   both: the destination from the context (`get_context_cm()`), every source row re-read from the primary by id (a
   twentieth primary-routed read, `save_progress_test` counts 20), each source activity through the fork's
   `require_import_source_access()` (staff with `:edit`, entered, `uservisible`) rather than upstream's bare
   `require_capability()`, a row whose stored `contextid` is not its activity's refused (the files are copied from it),
   the unknown-type refusal, all before the first insert, then title, timestamp and XP from the request. The signature
   keeps its eighth parameter (now unused) because it is public.
4. `plugins/skipsegment/amd/src/main.js` arrived unconflicted and no longer sends `intg1`, `intg2` or `advanced`;
   upstream's server now sets `intg1 = intg2 = 1`. The fork's `add_skip` wrote them only when posted, so a skip added
   from the timeline would have stored the column default 0. It now defaults both to 1 (the form's value for a box
   nobody changed), still accepting a posted value through `CALLER_COLUMNS`; `advanced` was already normalised to the
   form's defaults.
5. `styles.css`: upstream's two `max-width: min(...)` (the video beside a bottom interaction) fail the fleet's stylelint
   length rule, and the focus ring read a bare `var(--bs-primary)`. The two values moved into `--iv-below-max-width`
   read through `var()`, the colour reads the fallback chain.

Checked and clean: the three from the 2.0.0 record (the `update_watchedpoint` zero-id guard, the `$cm` both
`delete_progress_by_*` use, `override_completion_xp`'s staff check, now after the context check); no
`grade_item::fetch(` site added; upstream's new `interactivevideo_util` methods collide with no method of `mod_flexbook`
or the `local_iv*` types, and flexbook overrides every changed method it calls (`get_items`, `get_item`, `copy_item`,
`override_completion_xp`, `get_report_data_by_group`, `save_defaults`); every caller of `get_items()` and
`get_items_for_viewer()` passes the instance's own module context, which upstream's new check requires.

**Not taken, and why.** Upstream's `add_skip` takes the activity from the posted `contextid` and compares the
`annotationid` with it, and takes `hascompletion` from the client. The fork's resolves the activity from the
`annotationid` row and ignores the posted context (documented since the 2026-08-11 audit), requires staff there rather
than the bare capability, writes only `CALLER_COLUMNS`, and forces `hascompletion` to 0, since skipsegment declares no
completion and a row claiming one joins every learner's denominator. In `ajax.php`, every per-action posted-context check
listed above. In `base_form`, the refusal of an item of "another activity": there is no posted activity to compare with,
the item's row decides and the edit capability is required there.

**Upstream tests retargeted to the fork's rules** (the 2.2 precedent), both files moved to attribute metadata
(`#[CoversMethod]`, `#[CoversClass]`) for PHPUnit 11: in `tests/scope_test.php` the import case calls with the eighth
argument, expects the posted XP kept, and asserts the refused import wrote nothing; the override case gained a control
through the right context; the three form cases became "the named activity decides" (`base_form` by `annotationid` or the
item's row, `bulk_upload_form` by the course module `id`). In `plugins/skipsegment/tests/external/add_skip_test.php`,
`hascompletion` is 0 and `intg1`/`intg2` are 1, another activity is refused by the capability there with a control in the
teacher's own, and a posted course context is ignored.

Tests and gates: see the pull request.

## Upstream and disclosure

`upstream` points at the original repository and still works for fetching. As of 2026-12-13 the fork is
merged up to upstream `80fd715f` (release 2.5.1, version 2026121002: upstream's own scoping of interaction ids and the
skip segment service, and editor fixes; see "The 2.5.1 sync" above), and before that `a5f416f` (release 2.5, the video
watermark and the players' `getPoster()`; see "The 2.5 sync", "The 2.4 sync" for generated sound effects and the start-screen-only page, "The 2.3 sync" for the devtools deterrent and the Rich
Text audio track, and "The 2.2 sync" for outcomes, VdoCipher OTPs, recordings and Moodle 5.3), and is ahead
of it by
the security, locking and replica work, the catalog backoff, the development-site bypass, the outcome
regression tests, the leave fix that replaces upstream's single-fire latch, and the hardened recording
upload. Our version number stays above
upstream's, so a plain merge keeps `version.php` as ours unless we ship something new. GitHub severed
the fork relationship when the repository became private, and only GitHub Support can restore it — which
matters only when opening a pull request upstream, since that would need a fresh public fork.

**Ask GitHub what the visibility is; do not read it here.** On 2026-08-16 this file said "private fork"
while `gh repo view` answered `PUBLIC` — the repository had been opened deliberately and temporarily to
test `mod_flexbook` against it, with the intent to close it again. Two things follow whenever it is
open. This file and `RACE-PERF-REVIEW.md` are readable by anyone, and between them they enumerate the
findings still unfixed here and upstream, which is the list the disclosure plan below exists to
sequence. And `.gitattributes` does **not** help with that: `export-ignore` governs `git archive`, so it
keeps both files out of the install zip and out of a tag's source archive, and leaves them in the tree
and in the history exactly as before. The commit that added it says otherwise — it was written against
this file's stale claim rather than against `gh`, and is left uncorrected because it is already pushed.

**The big vendored libraries live under `-lazy` names, which upstream does not have** (since version
2026102800): `player/dash-lazy.js`, `player/hls-lazy.js` and `libraries/{jquery-ui,jszip,jquery.dataTables,
select2,dataTables.buttons,buttons.html5,dataTables.select}-lazy.js`. Core leaves a `-lazy` module out of
`core/first.js`, the bundle every page of the site downloads. The file under the old name is a three-line
loader that `define`s the `-lazy` module, so every importer, here and in flexbook, the `local_iv*` types and
format_mtube, is unchanged. When upstream updates one of these libraries, git applies the edit to the loader
(or reports a modify/modify conflict there): move the new library text into the `-lazy` file, put the loader
back, and rebuild. `package_files_test::test_heavy_vendored_libraries_stay_out_of_first_js` fails while a
vendored module over 50 KB built is still bundled.

Syncing used to be a plain `git merge upstream/main` with conflicts only in the append-at-the-end
files. **That stopped being true with upstream 2.0.0** — see "The 2.0.0 sync" above for what a sync
now costs and how it was done. `CHANGELOG.md` is upstream's file, and fork entries live in one place
in it: the `## [Unreleased]` block at the top, added on 2026-09-03 and 2026-09-06 (the development-site
bypass, the primary colour, the navbar and switch fixes). Upstream inserts each release heading at that
same anchor, so expect a conflict there on every upstream release and resolve it by keeping both — our
block above, their new heading below. The record of a sync itself lives here, not in the changelog, and
a test-only or docs-only fork change gets no entry.

The SQL injection, the destructive IDOR endpoints, the SSRF and the import exfiltration are all
**pre-existing and inherited from upstream**, so they affect every installation of the plugin. So are
the open findings listed above, and so is the hard-coded HMAC secret upstream shipped in `locallib.php`
in 1.9.3 (`IV_REGISTRATION_PUBLICKEY`, used as the *secret* of the license-server HMAC while committed
in a public GPL repo — it authenticates nothing; the external audit of 2026-12-04 raised it again as
SEC-02, and the owner decided to record it, not change it: the protocol is the license server's, so a fork
cannot fix it alone). The maintainer intends to contact the original author
once this fork stabilises. Keep that in mind before suggesting the repository be made public, or before
writing an upstream pull request whose description enumerates the vulnerabilities.
