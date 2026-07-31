# mod_interactivevideo — working notes

Private fork of `sokunthearithmakara/moodle-mod_interactivevideo`, used for security remediation work.
Written in English to match the rest of the repository; the maintainer works in Portuguese, so answer in
Portuguese unless asked otherwise.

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

The import-modal flow sends an *instance* id in that same `fromcm` parameter, so the parameter is not
usable for authorisation at all. Verify each site before choosing between
`get_coursemodule_from_instance()` and `get_coursemodule_from_id()`.

**`prop` is not a database column.** It is attached client-side by the editor
(`amd/src/editannotation.js`). Never resolve a content type class from it — resolve from the row's own
`type` column via `interactivevideo_util::get_contenttype_class_map()`. Reading a class name from
request data also lets a caller instantiate arbitrary classes.

**Moodle AJAX errors return HTTP 200.** `AJAX_SCRIPT` plus `core_renderer_ajax::fatal_error()` means a
thrown exception reaches jQuery's `success` handler. Any JS calling `ajax.php` must inspect the body
for the `error`/`errorcode` shape before treating a response as success.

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

## Environment

**The plugin directory must be named `interactivevideo`.** Moodle requires
`public/mod/interactivevideo` for the frankenstyle `mod_interactivevideo`. Cloning under the repository
name leaves the plugin unrecognised and untestable. Clone as:

```bash
git clone <repo-url> interactivevideo
```

**Grunt derives the component name from the directory name.** Running it against a differently-named
directory rewrites every AMD module to `mod_<directory-name>/...` and breaks the plugin. A symlink does
not help — grunt resolves it back to the real path. To rebuild, copy the plugin to a directory named
`interactivevideo`, run grunt there, and copy back only the changed build files.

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

**Test portability.** CI covers Moodle 4.01 through 5.02, which spans PHPUnit 9 to 11 and PHP 7.4 to
8.3. Assertions added in PHPUnit 10.1 (`assertObjectHasProperty` and friends) fail on the older
branches — use `property_exists()` with `assertTrue`/`assertFalse`.

**The CI PHPDoc step is not phpcs.** `moodle-plugin-ci phpdoc` runs Moodle's `local_moodlecheck`, whose
rules phpcs does not cover; a clean `phpcs --standard=moodle` says nothing about it. Changing a function
signature without updating its `@param` list will pass phpcs and fail CI.

**CI triggers on both `push` and `pull_request`,** so each push to a PR branch runs the matrix twice.

## What CI does and does not prove

The matrix validates syntax, coding standards and the tests that exist. There is currently **no test
coverage for the import/paste flow, the video players, or the authoring endpoints**. Changes in those
areas have passed a fully green matrix while carrying a cross-course file exfiltration, four broken
learner paths, and a silent loss of interaction content on import — each found only by adversarial
review, never by the matrix. Treat green as "compiles and did not break what was already tested".

When touching those areas, verify callers across the whole tree, including `plugins/*/amd/src/`, and ask
for manual testing before merge.

## State as of 2026-07-31

Both work streams came out of an audit of commit `6afcbf9`.

- **PR #3, merged.** Completion authorisation, locking and caching. Context derivation, IDOR fixes on
  the completion and log endpoints, SQL injection in `get_logs_by_userids`, server-authoritative grade
  and XP, nested-lock stall (the site's lock factory is the DB one, which is not reentrant), missing
  cache invalidation on privacy deletions, and a completion-percentage denominator that ignored trimmed
  videos. Ships 19 PHPUnit tests.
- **PR #4, open and green, not merged.** Branch `security/ajax-hardening-batch2`. SSRF in
  `get_from_url`, XSS surface in `format_text`, removal of the dead `get_content` action, VdoCipher OTP
  minting tied to the instance, and context derivation across roughly eleven authoring endpoints.
  Awaiting manual testing: import an interaction with an embedded image and confirm the image renders at
  the destination; paste into the same activity and check the "(copy)" title and shifted timestamp;
  import while renaming and re-timing; play a SoundCloud, Rumble, Rutube, Spotify, Panopto, Bunny or
  DynTube video as a student; view H5P pass/fail feedback as a student.

Next structural step: test coverage for the import/paste and authoring paths. Without it, each round of
changes repeats the same cycle.

## Upstream and disclosure

`upstream` points at the original repository and still works for fetching; the content is aligned, with
this fork simply ahead. GitHub severed the fork relationship when the repository became private, and
only GitHub Support can restore it — which matters only when opening a pull request upstream, since that
would need a fresh public fork.

The SQL injection, the destructive IDOR endpoints, the SSRF and the import exfiltration are all
**pre-existing and inherited from upstream**, so they affect every installation of the plugin. The
maintainer intends to contact the original author once this fork stabilises. Keep that in mind before
suggesting the repository be made public, or before writing an upstream pull request whose description
enumerates the vulnerabilities.
