# Server-graded items: the contract for content types

Version `2026101500` of `mod_interactivevideo` (and `2026101500` of `mod_flexbook`) gives a content
type two things it needs to grade on the server instead of in the browser: a way to keep fields of
its interaction rows (an answer key, per-option feedback) away from learners, and a trusted way to
record the completion its own grader has judged. Nothing in either module uses them on its own: a
content type opts in. Written for the phase-B work in `local_ivquiz` and `local_ivquestion`.

## 1. Strip what a learner must not read: `learner_item()`

Declared on the base class every content type extends, `\ivplugin_richtext\main`
(`plugins/richtext/classes/main.php`):

```php
public function learner_item(\stdClass $item, \context $context): \stdClass
```

The default returns `$item` unchanged. Override it with this exact signature.

- **When it is called.** For every interaction row either module sends to a user who does **not**
  hold the module's edit capability (`mod/interactivevideo:edit`, `mod/flexbook:edit`). Holders of
  it get the stored row. The paths:

  | Module | Path | Where |
  |---|---|---|
  | interactivevideo | the player's inline payload (`#ivinititems`) | `view.php`, `get_items_for_viewer()` |
  | interactivevideo | `ajax.php` `get_items` (mobile web view, iframes, the import picker) | `ajax.php`, `get_items_for_viewer()` |
  | interactivevideo | the `$arg` handed to `get_content()` (web service `mod_interactivevideo_get_interaction_content` and the `getcontent` fragment) | `interactivevideo_util::render_interaction()` |
  | flexbook | the player's `annotations` block | `view.php`, `get_items_for_viewer()` |
  | flexbook | the embed page's `annotation` block | `embed.php`, `project_item_for_viewer()` |
  | flexbook | the `$arg` handed to `get_content()` (the `getcontent` fragment) | `flexbook_output_fragment_getcontent()` in `lib.php` |

- **What it receives.** A copy of the row (`clone`, or an object built from flexbook's array rows):
  every column of `interactivevideo_items` / `flexbook_items`, plus `formattedtitle` on the payload
  paths. Mutate it freely; the module's item cache is never written through and a projection is
  never cached. The module turns the result back into the shape its path uses (flexbook's payloads
  are arrays).
- **What it must return.** The row to send. `id`, `type`, `annotationid`, `cmid` and `contextid` are
  copied back from the stored row afterwards, so a projection cannot reroute it; everything else is
  the type's choice. On the render path the projected row becomes `$arg`, so `get_content()` sees the learner's
  view too: a `get_content()` that needs the key to render (it should not, for a learner) reads the
  row again by `$arg['id']`.
- **A server-graded type must declare it.** A type with `$servergraded` whose main class has no
  `learner_item()` (one that does not extend the base) makes the payload throw a `coding_exception`
  for such a viewer rather than send its rows whole.
- **Rows no handler can project are withheld.** For such a viewer, a row whose `type` no enabled
  content type declares is left out of the payloads, and the render returns an empty string. The
  player discards such rows anyway (`filterAnnotations()` in IV, the content-type filter in
  flexbook's `view.js`); before this change they reached the browser whole.
- **Who is not covered.** The report pages (`report.php`, `report_helper::get_standard_report_items()`)
  send the full rows, answer keys included, to every holder of `:viewreport` (manager and
  editingteacher by default). **Granting `:viewreport` without `:edit` to a learner-like role exposes the
  keys**; it is a site decision, not one this contract can enforce.
- **Import needs `:edit` on the source.** `ajax.php` `import_annotations` copies whole rows, so it
  requires `mod/interactivevideo:edit` on the source activity as well as the target
  (`interactivevideo_util::require_import_source_access()`); `mod_flexbook`'s `import_items` already
  did. Anything the content type itself sends —
  its own web services, its own `get_content()` output, its own AMD payloads — is the type's to
  project. See section 4.

Module side, for reference (all on `interactivevideo_util`, inherited by `\mod_flexbook\util`, which
overrides only the capability):

```php
public static function project_items_for_viewer(array $items, \context $context): array
public static function project_item_for_viewer($item, \context $context)        // ?row, same shape
public static function get_items_for_viewer($activityid, \context $context): array  // a list
public static function get_contenttype_handler(string $type): ?object
public static function is_server_graded_type(string $type): bool
protected static function item_edit_capability(): string
```

`get_contenttype_handler()` builds the type map from the enabled list **without** activation
enforcement (a lapsed licence still projects and still refuses), memoises it per class and enabled
list, and instantiates each type once per request: the instance is shared, so it must not carry
per-row state.

## 2. Declare the type server-graded: `$servergraded`

```php
public $servergraded = true;
```

A public property on the content type's main class (the base declares it `false`). Read through
`interactivevideo_util::is_server_graded_type($type)` / `\mod_flexbook\util::is_server_graded_type($type)`,
which use `empty()`, so a type that does not extend the base class reads as not server-graded.

For an interaction of such a type, both modules **refuse every browser write**, with
`moodle_exception('servergradeditem', 'mod_interactivevideo' | 'mod_flexbook')` (HTTP 200 with the
error body through `ajax.php`; an exception through flexbook's web services):

- `save_progress`, mark-done and un-mark alike;
- `save_log` (IV `ajax.php`, flexbook `mod_flexbook_save_log`), since the type's report reads that log
  row and a learner could otherwise forge it;
- `upload_recording`, which writes a file of the same log row.

All three go through `require_client_writable_type($type)`, which also refuses a type **no enabled
content type declares** (`moodle_exception('contenttypeunknown', 'mod_interactivevideo')`): a grading
type that is disabled or uninstalled has no handler to say it is server-graded, so it fails closed. The
type comes from the stored row, never from the posted `annotationtype`. Nothing is written: the checks
run before the lock. The type's grader writes its own log data through `record_graded_completion()`'s
`$logdetails`. There is no per-type opt-out for un-marking: a type that needs to withdraw a
completion (a retake) does it through `record_graded_completion(..., $markdone = false)`.

Not covered: the guest and preview branch of `save_progress` (userid 1, or a guest), which keeps
progress in the session (IV) or the `fb_progress` cache (flexbook) and writes no grade, is unchanged.
`record_graded_completion()` refuses guests.

## 3. Record what the grader judged: `record_graded_completion()`

```php
// mod_interactivevideo, keyed by the interactivevideo INSTANCE id (interactivevideo.id).
interactivevideo_util::record_graded_completion(
    int $instanceid, int $userid, int $itemid, array $detail, string $logdetails,
    bool $markdone = true, bool $replace = false
): \stdClass

// mod_flexbook, keyed by the COURSE MODULE id, as its save_progress is.
\mod_flexbook\util::record_graded_completion(
    int $cmid, int $userid, int $itemid, array $detail, string $logdetails,
    bool $markdone = true, bool $replace = false
): \stdClass
```

Call it positionally: the first parameter has a different name in each module. PHP only; it is not a
web service and must not become one. The caller is the type's own server grader, which has already
authorised the learner (login, capability, the item's activity) and scored the answer.

**What it trusts.** `$detail` as given — `reportView`, `duration`, `timecompleted`, `details`,
`pending` and any key of the type's own are stored in the completion detail verbatim; `$logdetails`
becomes the learner's log row `text1` for the interaction (with recording URLs encoded as
`@@PLUGINFILE@@`, as `save_progress` does).

**What it still checks or sets.**

- Not a guest (`$userid` > 1 and not the guest account): `coding_exception`.
- The interaction is a gradable interaction of this activity (IV: reachable — enabled type, inside
  the trim window, outside skip segments; flexbook: `hascompletion`), re-reading once past a stale
  item cache: `invalid_parameter_exception('unknown or non-gradable interaction id')`.
- Its stored type is server-graded: `coding_exception`.
- `id` is set to `$itemid` and `hasDetails` to true (so `$markdone = false` deletes the log row and its
  files); `xp` is clamped to `[0, the interaction's configured xp]` (a missing `xp` counts as 0),
  `percent` is recomputed as `xp / max`, and `reportView` is patched with the clamped XP when the
  clamp changed it.
- IV only: refuses to run through a subclass that has not overridden it (`coding_exception`), since its
  body writes IV's tables.

**What it does**, through the same private function as `save_progress` (no duplicated write path):
take the per-(activity, user) completion lock (IV `SAVE_LOCK_TIMEOUT`, flexbook `COMPLETION_LOCK_WAIT`;
`locktimeout` when it does not come), get or create the completion row from the primary, merge the
interaction into `completeditems`/`completiondetails` (replacing its previous entry), recompute `xp`,
the percentage and `timecompleted`, write only the owned columns, insert or update the log row (or
delete it on withdrawal) in the same transaction, refresh the progress cache (IV), then outside the
lock write the grade from the XP, rate outcomes, and update core's activity completion state
(`update_state`, which raises its events). Returns the progress record `save_progress` returns,
including `overallcomplete` and `outcomes`.

Behaviour inherited from `save_progress` that a grader should know:

- IV keeps a mark-done from lowering the stored XP total (`$earnedxp < $storedxp` keeps the stored
  value), so by default a retake scoring lower than before does not lower the total. **Pass
  `$replace = true` for "the last attempt counts"**: the interaction's new detail replaces its old one
  and the floor protects only the rest of the total (stored XP minus what the old detail carried),
  inside the same lock and transaction, so it is one write rather than withdraw-then-record. XP,
  percentage, grade and completion are recomputed as usual. Flexbook has no floor: every write there
  replaces the detail and recomputes, so `$replace` is accepted for the shared signature and changes
  nothing.
- In IV an XP the teacher set in the report (`xpOverridden`) stands against every later write but one with
  `$replace = true`: a retake that is not "the last attempt counts" keeps the teacher's XP, higher or lower,
  also after the learner withdrew the interaction. A withdrawal (`$markdone = false`) of an interaction whose
  tracking is neither `manual` nor `view` is a failed retake and ends it. A type whose last attempt counts passes
  `$replace = true` always, also when the interaction is not completed at that moment: the learner may have
  cleared it, and the teacher's XP is kept then.
- Flexbook without a completion threshold: the graded path counts the activity complete when every
  reachable interaction is completed (the client path still takes the client's flag).

## 4. What phase B still has to cover in the content types

- `get_content()` output for learners: render from the projected `$arg`; never print the key.
- The types' own payload paths: any web service, AJAX endpoint or AMD init payload of the type that
  returns the row or the key (`local_ivquiz`/`local_ivquestion` `get_content` and friends). The modules
  project only the paths in the table above.
- The grading endpoint itself: a web service of the type that takes the learner's answer, authorises
  it (login, `:view` on the item's module, the item's activity derived from the row), grades it
  against the stored key, then calls `record_graded_completion()`.
- Close dates, attempt limits and timers.
- The client: stop calling `save_progress` for these types (it now answers `servergradeditem`), and
  read the result the grading endpoint returns.
- What a learner can still do to their own graded work, on purpose: `delete_own_completion_data` and
  `delete_own_progress_by_id` (and flexbook's `delete_own_completion_data`), where the activity's
  settings offer them, still withdraw a server-graded completion and its log row. That can only lose
  the learner their own grade, never raise it, so it is left as the activity configures it.
- Teacher paths that already exist and remain client-free: `override_completion_xp` and
  `delete_completion_data` are teacher actions with their own capability checks and are unchanged.

## 5. Declare that the type keeps its own log rows: `$ownslog`

```php
public $ownslog = true;
```

`interactivevideo_log` is shared by every content type, and several keep their own records in it, told
apart by `char1`, and validate them in services of their own (votes in `local_ivpoll`, submissions in
`local_ivform`, posts and reactions in `local_ivreaction`). A public property on the content type's
main class (the base declares it `false`) says the type's log rows are its own. Read through
`interactivevideo_util::is_log_owned_type($type)`, which uses `empty()` as `is_server_graded_type()`
does and resolves through `static::get_contenttype_handler()`, so `\mod_flexbook\util` inherits it.

For an interaction of such a type (the type taken from the stored row, never from the posted
`annotationtype`), the module's generic log writes leave its rows alone:

- `ajax.php` `save_log` and `upload_recording` refuse it with
  `moodle_exception('ownedlogitem', static::lang_component())`, through
  `require_client_writable_log_type($type)`, which first applies everything
  `require_client_writable_type()` refuses (section 2). A module that inherits the class and words
  its refusals in its own component needs the same string id (`ownedlogitem`) in its language file.
- A client `save_progress` (mark-done or un-mark) saves the completion as usual (completed items,
  detail, XP, percentage, grade, state) and skips the log block whole: no row is inserted, none is
  overwritten with the client's `annotationtype` and details, and an un-mark deletes none.

Not changed, on purpose: `record_graded_completion()` still writes and withdraws the log row a
server-graded type's grader hands it; the teacher's clear (`delete_completion_data`), the progress
deletes (`delete_progress_by_*`) and privacy erasure still delete the rows and their files; and so does
a learner's own clear (`delete_own_completion_data`, `delete_own_progress_by_id`) where the activity
offers it, which goes through the teacher's helper. The type's own services are responsible for
everything they write.
