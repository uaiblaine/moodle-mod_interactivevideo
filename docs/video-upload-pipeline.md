# Uploaded video: standard, rules and resumable upload

Status: design; phase P1 (server side, section 10) is implemented from version 2026111901, phase P2a
(the server side of the resumable upload, section 4) from version 2026111902, and phase P2b (the browser
side, the form and flexbook wiring and the save guard) from version 2026111903, and phase P3 (the report, the
re-evaluation, the measuring of existing videos, the measurements' deletion and the duration rule, section 4.9)
from version 2026111904, and phase P4 (the optional conversion in the browser, section 4.10) from version 2026112000.
Written 2026-11-19 from a design conversation with the owner; the facts about the current code were read on
`main` of this fork and on core 5.3 (`~/dev/moodle-503`), and the library facts on Mediabunny 1.61.3. The
owner's answers to the open questions, given the same day, are in section 9 and folded into the sections
they change. The fork was checked against upstream that day: `main` contains upstream's tip `6f416e7`
(release 2.4, tag `v2.4`) and its `Dev` and `fix-outcome-grade-item-collision` branches, 0 commits behind.

## Why

Course videos are to be uploaded into Moodle itself, moved to a bucket by `tool_objectfs` and delivered
through a CDN. Uploads are capped at 1 GB. Two problems follow:

- **The upload breaks on slow or intermittent connections.** Today a video goes up in one POST through the
  core file picker, so a long upload hits the gateway, nginx or PHP timeouts. Teachers lose power or
  connection for minutes, and retry from other tabs and other browsers.
- **Nothing controls what is uploaded.** A 4K phone recording at 17 Mbps costs storage once and traffic on
  every view, and a single-rendition file (no HLS) also sets the minimum connection a student needs.

The fork supports Moodle 5.3 only from this change on (owner, 2026-11-19), which opens ESM and the 5.3
router to this work.

## Decisions proposed

| # | Decision |
|---|---|
| V1 | **A video standard defined by the file's properties, not by a tool.** Four classes by the short side and frame rate, H.264 + AAC in MP4 with the index first (section 2). Any tool that produces such a file passes. |
| V2 | **Accepted formats are admin-editable rows**, seeded with the four classes. A file is in the standard when it fits at least one row (section 3.1). |
| V3 | **Each rule has a mode: off, informative or required, and every rule ships off.** Informative failures warn and ask for an acknowledgement; required failures block, except for holders of `mod/interactivevideo:bypassvideorules` (manager archetype only), who acknowledge too. The size cap and "ffprobe can read it" are always required (section 3.2). |
| V4 | **One evaluator, in PHP.** The browser measures and asks a web service for the verdict; after the upload the server measures again with `ffprobe` and records what it measured. The acknowledgement binds to the server's measurements (section 3.3). |
| V5 | **The measurements and the acknowledgement are two records.** The measurements are keyed by content hash and hold no user; the acknowledgement holds the user and is deleted with them. An admin report lists the videos outside the current standard (sections 3.4, 3.5). |
| V6 | **A resumable upload built into the fork**, not `local_chunkupload` as it is: idempotent writes at an offset, a server-side upload session that outlives the tab, the browser and the PHP session, one writer at a time. Chunks arrive on a 5.3 router route (section 4). |
| V7 | **The upload replaces every video entry point of the fork**: the activity form's modal, the flexbook upload. None of them keeps the core file picker for video, or a 4 MB 4K clip would skip the rules (section 1). |
| V8 | **Finalisation runs in an adhoc task**: `ffprobe`, registration in the file pool, verdict. The last chunk request only queues it, so no request carries the 2 GB of I/O a 1 GB file costs (section 4.5). |
| V9 | **The video limit is the plugin's own setting** (`videomaxbytes`, default 1 GB). The course limit can then be small; PHP and nginx body limits become the hard line for every other path (section 6). |
| V10 | **ESM and TypeScript in `js/esm/src`**, a read-only Mediabunny subset registered in the import map through `before_import_map_config`, loaded from the AMD `mod_form.js` through `core/esm!` (section 5). |
| V11 | **Phase 1 reads only.** In-browser conversion with Mediabunny is a later, optional fallback; the recommended paths are configuring the recording tool and the HandBrake presets (section 7). |

## 1. What the code does today

**This fork.**

- The activity form keeps the video as a draft item id in the hidden `video` field and the draft URL in
  `videofile` (`mod_form.php:100`, `:161`). The "Upload video" button is a hidden form button wired in JS.
- `amd/src/mod_form.js:642` handles the click with a handler delegated on `document`. It opens a
  `core_form/modalform` on `mod_interactivevideo\form\video_upload_form`, and on `FORM_SUBMITTED` sets
  `videofile`, the activity name when empty, `video`, the type `html5video`, swaps the upload and delete
  buttons, and loads the preview player.
- `classes/form/video_upload_form.php` is a plain `filemanager` with `maxbytes => $PAGE->course->maxbytes`
  and `accepted_types => ['html_video', 'html_audio']`: one POST through the core upload repository.
- `lib.php:216` moves the draft to the `video` file area with `file_save_draft_area_files()` and **no
  options**, so no size limit applies there: a 1 GB draft is saved whole.
- `classes/form/flexbook_upload.php` uploads video the same way, with `$COURSE->maxbytes`.
  `classes/form/bulk_upload_form.php` takes `.ivz` annotation packages, also under the course limit.

**`local_chunkupload`** (the Opencast-Moodle upstream at `~/dev/moodle-local_chunkupload`, v5.2-r1).

- A moodleform element, not a file picker replacement: a plugin must use it and then move the file from
  `$CFG->dataroot/chunkupload/` into the file pool itself.
- Each chunk is appended to one file with `file_put_contents(..., FILE_APPEND)`
  (`proceedupload_ajax.php:113`); there is no separate join step.
- **No resume.** A network error calls `reset()` and the upload starts again from zero
  (`amd/src/chunkupload.js:155`); a non-200 answer (a 502 or 504 from the gateway) has no branch, so the
  progress bar stops and nothing tells the user.
- **Not idempotent.** If a chunk is written and the request dies before `currentpos` is saved, a retry
  appends the same bytes again and the file is silently corrupt.
- `$plugin->supported = [500, 502]`.

The fork takes the idea, not the plugin (V6).

**Core 5.3.**

- Every `filepicker` and `filemanager` takes the course limit:
  `get_user_max_upload_file_size($PAGE->context, $CFG->maxbytes, $coursemaxbytes, $fpmaxbytes)`
  (`lib/form/filepicker.php:86`). That includes the `.mbz` upload of a course restore and SCORM packages.
- `webservice/upload.php` checks the site limit and the user's limit in the user context, not the course
  limit (`:107`, `:130`). The Moodle App uploads through it.
- The content bank caps uploads at `$CFG->userquota` unless the user holds `moodle/user:ignoreuserquota`
  (`contentbank/classes/form/upload_files.php:114`). An H5P package can carry an MP4.
- `moodle/course:ignorefilesizelimits` has no archetypes; site admins hold it, so only the PHP limit binds
  them.

## 2. The video standard

The class is the **short side** of the displayed frame, so 1280×720 and 720×1280 (vertical, for phones)
are the same class, and a phone's rotation flag does not change the verdict.

| Class | fps | H.264 level | `vbv-maxrate` / `vbv-bufsize` (kbps) | Average ceiling, video + audio | 1 GB lasts |
|---|---|---|---|---|---|
| 720 | ≤ 30 | 3.1 | 2500 / 5000 | 2700 kbps | ~49 min |
| 720 | ≤ 60 | 3.2 | 3500 / 7000 | 3700 kbps | ~36 min |
| 1080 | ≤ 30 | 4.0 | 4500 / 9000 | 4700 kbps | ~28 min |
| 1080 | ≤ 60 | 4.2 | 6000 / 12000 | 6200 kbps | ~21 min |

Common to all four:

- MP4 with the `moov` box before `mdat` (HandBrake's "Web optimized"): the player starts without first
  fetching the end of the file, and works behind a proxy that refuses range requests.
- H.264 High profile, 8-bit 4:2:0. High compresses about 10 % better than Main and every phone since about
  2012 plays it.
- AAC-LC, stereo, 96 kbps, 48 kHz.
- A keyframe every 4 s (`keyint` 120 at 30 fps, 240 at 60 fps). x264's default is about 8 s, and the
  player seeks constantly to interaction timestamps; the closer keyframes make a seek decode less.

The ceiling is the VBV `maxrate` plus the audio and a margin, so a file made with the preset passes by
construction. Rule of thumb for budgets: every 1000 kbps is about 450 MB per hour, of storage and of
traffic per full view. 720p30 is the default; 1080 earns its place for screen recordings with small text,
60 fps for demonstrations with fast motion.

**HandBrake presets** (one per row): MP4, "Web optimized" and "Align A/V start" on; x264, encoder preset
`slow`, profile High, level per row; constant quality RF 22; frame rate "Same as source" with a peak of 30
or 60 (never convert 25 to 30); advanced options `vbv-maxrate=…:vbv-bufsize=…:keyint=…`; AAC (CoreAudio on
a Mac) stereo 96 kbps. The x264 strings the owner used before set `8x8dct=0` (which drops to Main), level
3.1 and 4.0 (which forbid 720p60 and 1080p60), and VBV caps of 14000 and 20000 kbps, the levels' maxima
rather than targets.

Measured on the owner's lessons on 2026-11-20 (1080p30 screen recordings at 817 and 1450 kbps): they use 17 to 31 % of
the 1080p30 ceiling, so the four ceilings stay as maxima, not targets; a file below them passes the bitrate rule as it
is. The presets never scale the picture up (`PictureAllowUpscaling` off) nor raise the frame rate (a peak, not a
constant rate). Constant quality has no notion of the source's bitrate, though: RF 22 made one lesson 7 % larger
(351 to 377 MB per hour). HandBrake is offered for a file that must be re-encoded anyway (codec, profile, chroma, bit
depth, picture or frame rate); a file failing only the container or the index is remuxed in the browser, losslessly.

## 3. Rules

### 3.1 Accepted formats

An admin-editable list of rows. Each row: name; container; video codecs; audio codecs; maximum short side;
maximum long side; maximum fps; maximum average bitrate; whether the index must come first; allowed video profiles
(seeded `baseline`, `main`, `high`); maximum bit depth (seeded 8); allowed chroma subsampling (seeded
`420`). Seeded with the
four classes of section 2; an admin adds rows such as "1440p screen recordings" or "HEVC 720p".

A file is in the standard when it fits at least one row. When it fits none, the verdict compares it with
the nearest row (same class by short side) and names what exceeds it.

The rows and the modes live in the plugin's config (database, cached by MUC on every node) under one JSON
value with a revision number that changes on every save (section 3.5 uses it).

### 3.2 Modes

Each rule (container, video codec, audio codec, resolution, frame rate, bitrate, index first, audio
channels, video format) has a mode: **off**, **informative** or **required**.

The video format rule checks the profile, the bit depth and the chroma subsampling against the row: H.264
Baseline, Main and High ("Constrained Baseline" counts as Baseline; "Main 10" does not count as Main),
8-bit, 4:2:0 are what plays everywhere. A value the measurer could not read passes.

| The file | The user |
|---|---|
| Passes every rule | Uploads normally |
| Fails informative rules only | Sees a concrete warning and ticks an acknowledgement to go on |
| Fails a required rule | Is blocked; a holder of `mod/interactivevideo:bypassvideorules` may go on with the acknowledgement |

A concrete warning names the values and the consequence, for example "1080p at 9.8 Mbps; the standard is
up to 4.7 Mbps" or "HEVC may not play in Firefox and on part of Windows".

Not configurable: the size cap (`videomaxbytes`, the infrastructure's limit) and the file being a video
`ffprobe` can read.

**Every rule ships off** (owner, 2026-11-19). A fresh install accepts any readable video up to the size cap
and still measures and records it, so the report (section 3.5) shows what is being uploaded before an
admin decides which rules to switch on and how hard.

Every warning also states the cost in the units that matter here, computed from the duration and the
ceiling of the nearest row: "this video is 1.2 GB; in the standard it would be at most 410 MB, and each
full view uses that much of a student's data plan".

### 3.3 One evaluator

The rules are applied in PHP only. The browser measures the file with Mediabunny and sends the measurements
to a web service (`mod_interactivevideo_check_video`, read-only) that returns the verdict per rule; the page
shows it before the first byte is uploaded. After the upload, the finalisation task (section 4.5) measures
the assembled file with `ffprobe`, applies the same rules and records what it measured. There is no second
evaluator in JavaScript to keep in step.

What the browser reports is never trusted: a request can skip the page. The verdict that counts, and the
one the acknowledgement binds to, is the server's.

### 3.4 What is recorded

Two tables, split on purpose by whether they hold a user:

- **Measurements** (`interactivevideo_videoprobe` or similar), one row per content hash: the server's
  measurements (JSON), the verdict per rule and the rules revision it was computed under, the time. No
  user, so not personal data: it survives the uploader's deletion, and the report and the re-evaluation
  (section 3.5) keep working.
- **Acknowledgements** (`interactivevideo_videoack` or similar), one row per acknowledged upload: user,
  context, content hash, time, the violated rules with the mode each had then, and the text shown.

The acknowledgement table holds a `userid`, so the plugin's privacy provider gains its metadata, export
and delete paths for it. **On user deletion the rows are deleted** (owner, 2026-11-19), not anonymised: the
video stays in the course and its measurements stay, and only "who accepted the warning" goes. The README
names both tables, what each keeps and for how long.

**The acknowledgement text** is an admin setting with a lang-string default. The owner ruled out any line
saying the video may be removed or replaced; the text is about responsible use of shared resources and
the students' experience. Proposed default:

- en: "This video is outside the platform's video standard. Video is the largest share of what the
  platform spends on storage and delivery, and a heavier file is harder to play for students on slow or
  mobile connections. I have read the points above and choose to upload it as it is."
- pt_br: "Este vídeo está fora do padrão de vídeo da plataforma. O vídeo é a maior parte do que a
  plataforma gasta com armazenamento e entrega, e um arquivo mais pesado é mais difícil de assistir para
  alunos com conexão lenta ou móvel. Li os pontos acima e escolho enviá-lo como está."

On activity save, `lib.php` accepts a draft video only when its content hash has a ready upload session of
this user in this course whose verdict (snapshotted on the session, section 4.7) passes, or, for a verdict that
needed one, an acknowledgement row from this user for the course's context; or when it is the file the
activity already holds. A draft assembled any other way is refused (section 4.8). The measurements row is not
the authority: it is shared by every upload of the same bytes and replaced under other rules.

Backup and restore, course import and copy, and activity duplication copy the video an activity already holds,
file area to file area, without the guard, by design: that video was accepted when it entered, the copy costs no
storage (the same content hash), and the report of section 3.5 still lists it if it is outside the standard. The
guard is about a new file entering through a draft area, which none of those paths uses.

### 3.5 Report and re-evaluation

An admin report lists the videos outside the current standard: course, activity, uploader, violations,
size, duration, date, acknowledged or not, and the activity videos never measured as a status of their own.
Because the measurements are stored, a change of rules re-evaluates the whole collection from the table without
running `ffprobe` again. **Built (P3) as a stored current verdict, kept by a task**, not evaluated on read: the
report filters by outcome in SQL and pages, so the outcome must be a column that is current. Every save of the
rules (and every change of `videomaxbytes`, which bumps the revision) queues an ad hoc task that re-evaluates
the rows of another revision in chunks; the report evaluates on read only the rows of its page the task has not
reached yet. Rows of another revision are candidates whatever their stored outcome, evaluated on read and kept only
when the current verdict matches the view, so while the task runs a page may hold fewer rows than its size; the
page says so (section 4.9).

**Replacing a video later** must keep its duration (within 1 s): the activity's interactions are bound to
timestamps. A re-encode of the same source keeps them; a re-edited video breaks the annotations. **Built (P3)
in `save_guard`**, on the same calls the upload guard runs (the form's validation, `interactivevideo_update_instance()`
before anything is written, and again in `save_draft()` before the move): when the activity's video area
already holds a video and the activity has an interaction with a timestamp of 0 or more, a new file needs the
old one's measured duration within 1 s. Both durations come from `interactivevideo_videoprobe`. **An old video
never measured is not measured at save time**: ffprobe is required only where cron runs (4.5), and with
`tool_objectfs` the file may first have to be fetched whole from the bucket inside a web request. The fallback is
the activity's own window: the new video must reach `endtime` and the last interaction's timestamp, within the
same second. That fallback cannot tell a re-encode from a longer re-edit; the measuring task (4.9) makes the
unmeasured case rare. The rule applies whatever the area holds: switching the activity to a URL source empties the
area and keeps the interactions, so a later file falls back to the window too. An activity without interactions
changes its video freely. **Switching an uploaded video to a URL source is not checked**: the server cannot know the
duration of a linked video.

## 4. Resumable upload

### 4.1 The upload session lives on the server

A session is keyed by user, context and a file fingerprint: name, size, `lastModified`, and a SHA-256 of
the first and the last MB. A new table holds: the fingerprint, the file name and size, received bytes, the
SHA-256 of every chunk, the state, the lease holder and its expiry, and times.

States: `created` → `uploading` → `received` → `processing` → `ready` | `rejected`; and `discarded` or
`expired` from any state before `ready`. From version 2026113002 a `ready` session no saved activity has used
(`usedtime` 0) may be `discarded` by its uploader too, which deletes its draft area: a video uploaded twice (each
conversion in the browser gives new bytes, so a new content hash) leaves one copy the person drops from the ready
banner instead of waiting for core's purge. The banner shows when it was uploaded, its size, duration
and resolution (the server's measurement), when core purges the draft (`draftexpires`: the draft root's creation
plus four days, `file_storage::cron()`) and a note when another ready upload has the same file name; "Watch video"
opens the draft in a player inside the banner, loaded only then, one at a time; Discard asks for confirmation in
place. A save that names a draft holding no file where one is needed (the activity form, add and update, the
drag-and-drop row, a flexbook page whose content points at the draft) is refused with `videodraftempty`
(`save_guard::EMPTY_DRAFT`), so a discarded or purged upload never empties an activity's video area.

The session belongs to the user, not to the PHP session, so it survives a closed browser, a new login and
the concurrent-login limit ending the older session.

### 4.2 Writing a chunk

- The chunk endpoint takes a binary body (`application/octet-stream`) with `start`, `end` and the chunk's
  SHA-256. It cannot be a `core/ajax` web service, whose body is JSON. **It is a route on the 5.3 router**
  (owner, 2026-11-19), a `#[route]` method on a class in `classes/route/controller/`, in the page group
  (not `/api/rest/v2`). Read on core 5.3, what that buys over a plain script:
  - typed path parameters checked before the controller runs (`path_parameter(type: INT)` answers 404 to
    `abc`), and the route's own `requirelogin` (`core\router\require_login`), so the boilerplate a script
    repeats is declared once;
  - the body as a PSR-7 stream (`$request->getBody()`), copied to the chunk file without holding the chunk
    in a PHP string, where `local_chunkupload` reads it whole with `file_get_contents('php://input')`;
  - errors through the router's error middleware, with real HTTP status codes, which the retry logic needs
    (`ajax.php` answers errors with HTTP 200, see `CLAUDE.md`).

  What it does not do for us, and the route must: **`requirelogin` must be declared**, or an anonymous
  request reaches the controller even under `forcelogin`; **the sesskey is checked explicitly** with
  `core\router\util::confirm_sesskey($request)`; `POST` must be listed in `method`. The URL is
  `/mod_interactivevideo/...` (a plugin route always carries its frankenstyle prefix), or
  `/r.php/mod_interactivevideo/...` on a site without `$CFG->routerconfigured`, and the JS must take it
  from the server (`get_path_for_callable`) rather than build it. The route table is cached in MUC and in
  `cachedir`; on a stack, `mdl cron` before `mdl purge` after adding the class. `mdl ci --behat` serves
  with `php -S`, so only the `/r.php/` spelling works there.
- The session's owner checked against `$USER`, the lease checked.
- Under a core lock per upload session (`\core\lock\lock_config`, never `flock()` on NFS): open the file,
  `fseek` to `start`, write, `ftruncate` at `end`, close, then save `receivedbytes`. A `start` below
  `receivedbytes` rewrites the same range, so a retry after a lost answer is harmless.
- The chunk's hash is checked before it is written.
- The chunk size adapts to the measured throughput, from 1 to 16 MB, so each request stays far below the
  timeouts, and always below `post_max_size`.

### 4.3 One writer: tabs, browsers, devices

- **Tabs of one browser:** the Web Locks API (`navigator.locks`) lets one tab upload a session; the others
  follow its progress through a `BroadcastChannel` and say "uploading in another tab".
- **Other browsers and devices:** the lease expires about 60 s after the last chunk, and every chunk renews
  it. Another browser sees "in progress in another browser, last activity 12 s ago" and, once the lease has
  expired, offers "continue here". Taking over ends the old lease; the old tab gets a 409 on its next chunk
  and says "the upload continued in another window".
- **The concurrent-login limit** ends the older PHP session: the old tab's next chunk fails the login
  check, and the page says the session was opened in another browser and the upload can go on there,
  instead of a generic error.

### 4.4 What the user sees

The components (progress bar, status label, panel, empty and loading states) come from the fleet Design
System.

1. **Checking the video** (seconds): one line per rule with a pass or fail mark and the value read
   ("1280×720 · 30 fps · H.264 High · 1.8 Mbps"). A failing rule says how to fix it and links the preset.
2. **Uploading:** "412 of 980 MB · 3.1 Mbps · about 25 min left", and "you can use other tabs; do not
   close this one". A Screen Wake Lock is held while uploading, and `beforeunload` warns.
3. **No connection:** amber status, the bar stays where it was, "trying again in 12 s" with "try now";
   after a few minutes, "nothing is lost: 412 MB are already on the server". Retries back off with jitter,
   resume on the `online` event, and never give up while the page is open.
4. **Processing on the server:** "Checking and storing the video on the server. Save becomes available when it is
   done." No time is promised, since it depends on how often cron runs, and nothing invites leaving the page, since
   the activity is not saved yet. A progress line shows where the finalisation stands, with a bar while the file is
   read (4.11). Someone who leaves anyway finds the video offered by the form's banner when they come back, and a
   notification tells them, a minute after the video is ready at the latest (4.11).
5. **Ready:** the preview in the activity's player. Until then the form's save button is disabled, with
   the reason shown.

**Coming back after a power cut or a closed browser.** The browser has lost the file handle. The form
shows "incomplete upload: lesson3.mp4, 412 of 980 MB, stopped 2 h ago; select the same file to continue",
and when it will be discarded. A file whose fingerprint matches resumes at `receivedbytes`; another file is
refused with the reason; "discard" ends the session.

### 4.5 Finalisation

The request that completes the last chunk sets `received` and queues an adhoc task. The task, under the
session's lock:

1. runs `ffprobe` on the assembled file (headers and index only, milliseconds);
2. applies the rules (section 3.3) and records the row of section 3.4;
3. registers the file in the user's draft area with `create_file_from_pathname()`. This reads 1 GB for the
   SHA-1 and copies 1 GB into `filedir` (core copies, it does not move): about 2 GB of I/O, which on NFS at
   100-200 MB/s is 10-20 s or more, and the reason it is not done in a request;
4. deletes the chunk file and sets `ready` or `rejected`.

The page polls the session's state. `tool_objectfs` pushes the file to the bucket later, in its own task.

### 4.6 Cluster

- **Shared:** the session and lease rows (database), the chunk file (the plugin's directory under
  `$CFG->dataroot`, on NFS), the file pool, the rules (config through MUC). Nothing is node-local.
- **A cold web node** serves any chunk of any session: it reads the row, takes the lock and writes at the
  offset. Successive chunks of one session may land on different nodes; each request closes the file
  before the next opens it, which NFS close-to-open consistency supports.
- **A fresh cron container** runs the finalisation: idempotent (a session already `ready` is skipped),
  under the session's lock. `ffprobe` must be in the cron image; the web nodes do not need it.
- **Cleanup:** a scheduled task discards sessions idle for longer than the retention (3 days, owner
  2026-11-19, as a setting) and deletes their chunk files; a query when there is nothing to do.
- **Disk:** during finalisation one upload holds about 2 GB on the shared volume (chunk file plus pool
  copy), then 1 GB until objectfs has pushed it and released the local copy. Size the volume by concurrent
  uploads.

To be checked on the mini cluster (`mdl cluster`) before calling it done: chunks of one session across two
nodes, a takeover, a finalisation in a new cron container.

### 4.7 What P2a settled

Written when P2a was built (version 2026111902), for P2b to build against.

- **The lease token is handed out only when it is granted**: by `start_upload` for a new session or for a
  resumed one whose lease has expired, and by `take_over_upload`. A second tab or browser resuming a
  session with a live lease gets no token and `leaseheld`, polls `upload_status` (which reports
  `leaserenewed`), and takes over once the lease has expired. A token that matches but has expired is
  refused too (409 `leaseexpired`): the writer takes over like anyone, there is no silent renewal.
- **409 has three codes**: `leaseheld` (another writer's lease is live; `leaserenewed` says since when),
  `leaselost` (the token is not the current one and nobody holds a live lease: take over), `leaseexpired`,
  plus `notwritable` with the state once the session is past its last chunk or discarded. 503 `busy` is
  the session's lock held by another request: retry. A login lost mid-upload (concurrent-login limit) is a
  redirect to the login page, not a JSON answer: the page must post with `redirect: 'manual'` and read an
  opaque redirect as "the session was opened elsewhere".
- **A rewrite truncates.** A chunk whose start is below the received bytes is written and the file cut at
  its end, so received bytes go back to that end; the answer's `receivedbytes` is always where to go on
  from. Resending the last chunk after its answer was lost is answered 200 with the session's state and
  writes nothing, so it never queues a second finalisation.
- **The chunk route's query**: `start`, `end` (exclusive), `sha256` (lower-case hex), `lease` and
  `sesskey`, all declared, because the router drops undeclared query parameters before the controller
  sees them, and all raw, because a typed parameter that fails its type answers 500 in the page group.
  The body is never parsed (no request body is declared), so the session key cannot be in it.
- **Each chunk's SHA-256 is checked, not stored** (section 4.1 listed it as a column): a rewrite is
  checked against the hash the browser sends with it, and the whole file is identified by its SHA-1 at
  finalisation.
- **The body is read and hashed before the lock is taken**, and every check is repeated on the row read
  under the lock; the lock is held for the disk write only.
- **The chunk request closes the PHP session** after the login and session key checks, so a 16 MB chunk
  never holds the lock the user's other tabs wait behind.
- **The chunk route decides course access on the same fact as the services**, without calling
  `require_login()` on the course: the route's own login requirement has checked the account, and
  `\mod_interactivevideo\local\coursestaff::enters()` (plus the real user in a login-as session) checks the
  course, then the capability. A bare `has_capability()` let a suspended enrolment or a hidden course keep
  writing, and `can_access_course(..., true)` let the suspended enrolment back in through temporary guest access
  wherever a guest method has no password; the services ask the same predicate after `validate_context()`, which
  admits that guest too. `require_login($course)` was tried and dropped: it sets the course on the process's `$PAGE`,
  which throws once the page's theme is initialised, and a catch around it turned that into a 403.
- **Another user's session answers as a missing one** (route: 404 `nosession`; services: `uploadnotfound`),
  checked before anything about its course, so ids cannot be probed.
- **At most three active sessions per user, site-wide** (`uploadtoomany`): each can hold up to
  `videomaxbytes` of shared disk for the retention. Resuming one is never refused.
- **The verdict is snapshotted on the session row** at finalisation; `upload_status` and
  `acknowledge_upload` read it there. The `interactivevideo_videoprobe` row stays the shared measurement
  record of the content hash, which another upload of the same bytes under other rules replaces.
- **A part file of the wrong size is never final.** The finaliser opens the file and reads its size with
  `fstat()` on the handle (a path stat may answer from a stale NFS attribute cache on a fresh cron
  container); a size other than the announced one puts the session back to `uploading` with the bytes the
  file holds, deleting nothing. A failure to record ready deletes the draft it had just registered.
- **Finished sessions are deleted** by the cleanup task after the retention plus four days (core's draft
  area lifetime), so a ready session outlives its draft file by at most the retention.
- **Not measured yet**: two nodes of the mini cluster writing chunks of one session, a takeover across
  them, a finalisation in a fresh cron container (section 4.6). That check belongs to P2b, once a page
  can drive it.

### 4.8 What P2b settled

Written when P2b was built (version 2026111903).

- **The client is six TypeScript modules** in `js/esm/src`: `video_upload` (the panel), `upload_transport`
  (services, chunks, Web Locks, BroadcastChannel, wake lock), `video_measure` (Mediabunny), `box_reader`
  (index first), `upload_logic` (every pure decision: fingerprint input, chunk planning, backoff, the chunk
  answer's meaning, codec strings, verdict steps), and `mediabunny_subset` (the bundle's entry). The pure
  ones are covered by Jest in `js/esm/tests`, which `mdl ci`'s `jest` step runs.
- **The panel is a Mustache template** (`templates/video_upload_panel.mustache`) rendered by the server with
  every word a lang string; the module only shows stages and writes values with `textContent`. The strings
  it formats are sent with the page (`upload_page::STRINGS`), and a PHPUnit test keeps that list equal to
  the `str('...')` calls in the module.
- **Chunks:** 4 MiB to start (or the server's maximum when smaller), then sized to take about 8 s, at most
  doubling or halving each time, never below 1 MiB (or the server's maximum) and never above
  `maxchunkbytes`. A 413 adopts the maximum it names; a 400 `badrange` resyncs to `receivedbytes`. Retries
  wait between half and all of 1, 2, 4 ... 60 s, for ever, and end early on `online` or "try now". After
  3 minutes without a written chunk the page says that nothing is lost.
- **Leases:** a 409 `leaseexpired` on the page's own chunk (a long time offline) takes the lease over
  silently, as anyone may; `leaseheld` and `leaselost` stop with "the upload continued in another window"
  and offer "continue here". Another tab of the same browser is told apart from another browser by
  `navigator.locks.query()`.
- **The acknowledgement** is asked before the upload against the browser's verdict, and the server's verdict
  is acknowledged without asking again only when it names no violation the page did not show; otherwise the
  ready stage shows the server's rows and asks.
- **Coming back:** `list_incomplete_uploads` returns each session's fingerprint, so another file is refused
  before anything starts, and with `includeready` also the ready sessions whose draft still holds the video:
  the "ready" notification sends the uploader back to the form, which must offer the video. Once an activity
  is saved with it, `lib.php` deletes the draft and the session drops out of that list.
- **The save guard, after the P2b security read.** It decides on the most recent ready session of that user,
  course and content hash only, so an older pass never covers a newer warning or block; an acknowledgement
  counts only when it was recorded no earlier than that session's last change (`acknowledge_upload` writes both
  with one timestamp), and a block also needs `bypassvideorules` at save time (`videoblocked`). It runs on the
  consumer's own predicates (any source but a URL; a non-positive draft item moves nothing) and, through
  `save_guard::save_draft()`, decides again, moves, then checks every file that landed in the area against the
  accepted hashes, deleting the area and refusing when the draft changed between the decision and the move. The
  flexbook item type (`classes/main.php`, `classes/fbform.php`) takes the same path, its course derived from the
  item's flexbook context and its exemption the item's own `mod_flexbook`/`content` files. A drag-and-drop list
  is decided whole before its first activity is created.
- **The save guard** reads the upload session, not the measurements row (section 3.4), in `mod_form::validation()`
  for a form error and again at the top of `interactivevideo_add_instance()` and `interactivevideo_update_instance()`,
  before anything is written, because the drag-and-drop list import reaches them without the form. An update
  whose video field is the draft item the activity already names is not checked (nothing moves).
- **The flexbook editor** opens the same panel in a dialogue, through the `upload_panel` fragment (the course
  is the page context's course, `mod/interactivevideo:addinstance` required). It fills the editor's video URL
  and draft item fields as the old dialogue did. The draft is saved by this plugin's own flexbook item type, which
  the save guard covers (above); dropping a video file into the flexbook editor now needs the upload as well.
- **Not measured yet:** anything in a browser. The mini cluster check of section 4.7 is still owed.

### 4.9 What P3 settled

Written when P3 was built (version 2026111904).

- **The report is a `sql_table`, not a report builder system report**: one query class
  (`local\video\video_report`) the tests call directly, a table class that only lays it out, downloads through
  sql_table's dataformat export, no entity, datasource or report strings to keep in step for one admin page.
  It starts from `{files}` on its component and file area index, joins the probe row on `contenthash`, the
  module context, `course_modules`, the activity, the course and its context, the uploader and the custom
  profile fields the identity list needs; whether an acknowledgement exists is an `EXISTS` on the
  acknowledgement's content hash index. Paged, sortable by course, activity, size and date. The capability is
  `mod/interactivevideo:viewvideoreport` (system context, manager, `RISK_PERSONAL`), not `moodle/site:config`:
  a platform manager can read it without administering the site, and the identity columns then follow that
  viewer's `moodle/site:viewuseridentity`. Queuing the measuring from it needs `moodle/site:config`.
- **The stored verdict is kept current** (3.5). `interactivevideo_videoprobe.outcome` (pass, warn, block,
  reject, or `error` for a file that could not be read) sits beside the verdict JSON. `rule_set::save()` queues
  `reevaluate_videos` with the saved revision in its custom data, so a save made while a run is going gets a run
  of its own instead of being folded into the running one by core's duplicate detection. The task reads the rules
  and the size cap from the database, not through the config cache (a long-running cron process may hold a stale
  static copy), takes 500 rows a chunk and writes each with a compare-and-set on the revision it read, so a run
  that read older rules never overwrites a newer verdict; it stops after two minutes and queues the rest. The
  daily cleanup queues a run when stale rows are left, the catch-up for a run lost to a dying node.
- **Measuring existing videos** (`local\video\video_measurer`): the content hashes in the activity video area
  with no probe row, or an error row older than a cut-off, 20 per batch, one file per hash. Each file is made
  local with `get_local_path_from_storedfile($file, true)`, which with objectfs copies the object back to the
  local pool (objectfs deletes it again in its own task); ffprobe runs on that pool path, never on a name a user
  gave. A file that cannot be made readable gets an error row and the batch goes on; a file ffprobe cannot read
  is recorded as the finalisation records it, a reject for an unreadable video. Ad hoc on demand from the report
  (its click time is the cut-off, so a file failing again is not picked twice in one sequence), and a scheduled
  task shipped disabled (a cut-off of one day). Both under one core lock, so two nodes never measure the same
  batch.
- **The probe rows are deleted** by the daily `cleanup_videoprobe` when no `{files}` row in any area has their
  hash and they were last written more than a day ago, so the row a finalisation writes just before it registers
  the draft file is never caught in between. The delete repeats both conditions; 1000 rows a statement.
- **After the P3 security read** (same version):
  - The filter form posts with its session key and the page answers with a redirect to its own URL carrying only
    the course and the status (post/redirect/get); a moodleform cannot drop its session key, since
    `_process_submission()` confirms it whenever the form marker arrives.
  - A holder of the report capability without `moodle/site:config` never gets the admin page, because core loads a
    plugin's `settings.php` only with that capability (`core\plugininfo\mod::load_settings()`). `videoreport.php`
    therefore stands alone (`require_login()`, the capability in the system context, admin layout) and is linked
    under _Reports_ on the holder's own profile (`mod_interactivevideo_myprofile_navigation()`, the profile tree core
    offers every plugin); administrators keep the admin-tree entry.
  - The report reads stale rows as candidates (above), and a size cap changed without the settings callback
    (`admin/cli/cfg.php`, a forced setting) is caught by the daily cleanup, which compares the cap in force with
    `videomaxbytesseen` and bumps the revision when they differ.
  - The measurer records a file over the size cap as a reject from its pool size, without fetching it (its row
    holds the size and an `unread` marker; a re-evaluation under a larger cap turns it into an error row, so it is
    measured); bounds a batch by 2 GB fetched past its first file; and stops the sequence, without fetching, when
    the pool's file system has less than the next file plus 5 GB free.
  - HTML and PDF downloads escape the text cells, as core's `flexible_table` does for email and idnumber.
  - "Acknowledged" in the report means an acknowledgement of these bytes exists in the course or the activity; it
    does not say it covers the current verdict.
- **Not measured yet:** anything in a browser (the report page, the filters, the download, the panel's new
  layout), a run of the tasks on the mini cluster, and a measuring batch against a real objectfs bucket.

### 4.10 P4 (2026-11-20): conversion in the browser

Written when P4 was built (version 2026112000). It is offered beside HandBrake, never in its place (section 7).

- **When it is offered** (`conversionOffered()` in `upload_logic.ts`): the site's `browserconvert` is not an explicit
  `0`; the browser's verdict is a warning or a block every one of whose failing rules is in `CONVERTIBLE_RULES`
  (audio channels and codec, bitrate, container, frame rate, index first, resolution, video codec and format: what the
  encoder chooses), or a reject for the size limit alone whose first-try estimate fits under it; the duration is known;
  and a row is offered. An unreadable file never is, nor a converted copy. With the setting on, a file over the limit
  is measured and checked instead of being stopped at once, so this case can be reached.
- **The rows** reach the page as a `data-rows` JSON attribute (`upload_page::client_rows()`): index, stored name, label,
  the limits and the three code lists. The select lists the rows the browser's output (MP4, H.264, AAC-LC, or no audio)
  can fit that ask for no more than the file has (short side and frame rate, the latter within the evaluator's 1 %),
  plus the verdict's closest row, on which it starts ("the video's own").
- **The target** mirrors `handbrake_preset.php` where it applies: H.264 with a keyframe every 4 s; scaled down only,
  into the row's long and short sides, `fit: 'contain'`, both sides even; the frame rate divided by the smallest whole
  k that brings it within the row (50 becomes 25, 60 becomes 30), and named even when k is 1: the track's frame rate is
  the only rate the WebCodecs encoder is told, and without it Chromium's rate control assumed 30, so a 60 fps copy came
  out at twice its target (measured on m503: 9,114 kbps for a 4,550 target, 4,567 with the rate named). A
  variable-rate phone video is therefore paced to its average rate; AAC at 48 kHz, stereo at 96 kbps or mono at 64; video at 0.75 of the row's ceiling
  less the audio, never below 300 kbps, and never above the source's own video bitrate (the average of its packets,
  `videobitrate` in the measurement, kept in the browser and not sent to the check), that floor included: a source
  below 300 kbps is aimed at its own rate, since a copy at the floor would grow without looking better (version
  2026112015; before it the floor won). The cap holds when the frame is scaled down too: a smaller frame needs fewer
  bits, so the source's rate is an upper bound, never a target to reach. When the packets were not measured, the
  whole file's rate less the audio's stands in for it, an upper bound of the video's; only a file of unknown size or
  duration leaves the target uncapped. The picture is never scaled up and the frame rate never raised, so no copy is
  made bigger for nothing. The estimate is the two bitrates over the duration, so it
  follows the capped target. A copy whose server verdict still fails the bitrate rule while on, or is still over the
  limit, is converted once more at 0.60 of the ceiling and at most 0.80 of the source's rate; a copy that fails again
  is shown with a notice pointing to HandBrake.
- **Availability** (`probeConversion()`, run only when the block shows, again on a change of row):
  `canEncodeVideo('avc', ...)` and `canEncodeAudio('aac', ...)` at the plan's size, channels, rate and bitrate (passed
  as a `Quality`, the non-deprecated spelling of the same bitrate); `canDecode()` on the primary video and audio
  tracks; OPFS writable streams (`navigator.storage.getDirectory` and `FileSystemFileHandle.prototype.createWritable`);
  and `navigator.storage.estimate()` leaving 1.2 times the estimate. Four reasons, not the three proposed: a browser
  that encodes but cannot decode the source gets a sentence of its own.
- **Index first without holding the file: `fastStart: 'reserve'`, no relocation pass.** Read in
  `vendor/mediabunny/src/isobmff/isobmff-muxer.js`: with `'reserve'` the muxer's root writer is not monotonic, it
  seeks past a room sized from each track's `maximumPacketCount` (`computeSampleTableSizeUpperBound()`), writes the
  media after it, and at the end seeks back to write the `moov` and a `free` box over the rest of the room.
  `StreamTarget` (`target.js`) turns every flush into `{type: 'write', data, position}` chunks on the stream's writer,
  which is the write-parameters form a `FileSystemWritableFileStream` accepts, and fills a forward gap with zeros;
  it closes the stream on finalise. So the copy goes to OPFS as it is produced, `chunked: true` so it is written in
  16 MiB pieces. `Conversion` never sets `maximumPacketCount`, so `withPacketBounds()` wraps the Output instance's
  `addVideoTrack` and `addAudioTrack` to add `ceil(duration × fps × 1.05) + 64` and
  `ceil(duration × 48000 / 1024 × 1.05) + 64`.
- **The copy** is `<original name without extension>-<row name>.mp4`, cleaned of what `PARAM_FILE` drops, in the OPFS
  directory `mod_interactivevideo-converted`. Its `File` goes through the same measuring and `check_video` as a chosen
  file, and the converted stage shows the "Converted" tag, the original and the copy as two bars with the share saved
  and the per-view sentence, a `<video>` preview and the download from one object URL (revoked when the stage is left
  and on `pagehide`), the checks, and the three actions. It is deleted when its upload is ready, on discard, on "Back to
  the original" and on cancel; when the panel first lists its banners, copies older than the retention days go. A
  `list_incomplete_uploads` session whose name and size match a stored copy gets "Continue with the converted copy" on
  its banner, which resumes with that file (the fingerprint, which reads its `lastModified`, still has to match).
- **During the conversion**: "Converting"; the bar from `onProgress`, read as "3 min 22 s of 8 min of the video" and a
  percentage; the time left from the rate kept since the start, once 5 s have passed; the expected size; the hint for
  a computer or a phone. No time is shown before the conversion starts (the card says it depends on the device). The
  wake lock and the leave warning are the upload's, now one `PageGuard` class in `upload_transport.ts` both use; the
  save guard keeps Save disabled with the upload's reason. "Cancel the conversion" calls `conversion.cancel()`, which
  rejects `execute()` with `ConversionCanceledError`. The conversion runs on the main thread: WebCodecs does the
  decoding and encoding off it, and a worker would need a second bundle entry.
- **A phone** is a coarse pointer on a screen whose shorter side is under 600 CSS pixels (`isPhoneLike()`), so a phone
  in landscape is one and a narrow desktop window or a tablet is not; the popover's sheet keeps its own width query.
  On a phone the HandBrake card is "On a computer: HandBrake" with the same links, the camera tip shows, and over
  20 minutes the browser card advises a computer while still converting.
- **The origin** (P4-5): `start_upload` takes `converted` (default false) into `interactivevideo_upload.converted`;
  the finaliser copies it into `interactivevideo_videoprobe.origin` as `browser` when the row has no origin yet
  (`probe_store::record_origin()`, one conditional `UPDATE`); the report's "Origin" column reads it. No decision depends
  on it: a request can claim anything.
- **Measured:** the bundle (section 5), the 82 Jest tests of `js/esm/tests` (the new `conversion_logic.test.ts` covers
  row reachability, the frame-rate divisor, scaling, the bitrate targets, the size estimate, the fixable-rules
  predicate, the packet bounds and the copy name) and the PHPUnit cases named in the change.
- **Not measured yet:** anything in a browser. The encoder and decoder probes, the OPFS writes with the `'reserve'`
  layout, the copy's server measurement (index first, bitrate against the target), the preview, the download, the
  resume of a copy after a reload, the phone layout and the wake lock all need a real Chrome, Safari and Firefox, and
  two or three real lessons converted in both ways (P4-3).
- **The remux (version 2026112006, the owner's follow-up to the approved design).** A file that fails only
  "container" or "index first" with a video already in the standard is fixed by copying its packets, losslessly and in
  seconds, instead of being re-encoded:
  - *When* (`remuxOffered()` in `upload_logic.ts`): the conversion is offered at all (`conversionOffered()`, so the
    setting, the duration and a reachable MP4/H.264 row); the verdict is a warning or a block; every rule it fails is
    in `REMUX_RULES` (`container`, `indexfirst`, both in `CONVERTIBLE_RULES`); the measured video is `h264` and the
    audio `aac-lc` or absent, checked explicitly though other codecs would fail other rules anyway; and the frame
    rate is known. A file over the size limit never is: the same packets do not shrink.
  - *The card*: in place of the intro, the format select and the two cards (browser and HandBrake), one explanation
    and "Fix the file without re-encoding", styled as "Convert here" is (`conversionPrimary()`). No row: the copy keeps
    the video's own format. No encoder or decoder probe: `probeRemux()` asks only for OPFS writable streams and
    `navigator.storage.estimate()` leaving 1.05 times the file (`REMUX_SPACE_MARGIN`). When that fails the re-encode
    card is shown instead, whose own probe then names the reason or finds a smaller copy fits.
  - *How* (`ConversionRun` with a `{kind: 'remux'}` job, `video_convert.ts`): the same `Conversion`, with
    `copy: {mode: 'forced'}` (`vendor/mediabunny/src/conversion.js`, `_copyMode`: a video or audio track that would
    need a transcode is pushed to `discardedTracks` as `cannot_copy` instead, around lines 982 and 1360) and no video
    or audio options, which would themselves force a transcode. Forced mode still calls a conversion valid when it
    dropped a track, so a video whose sound cannot be copied would come out silent: `remuxComplete()` fails the remux
    on any discarded track. The output is the conversion's: an MP4 with `fastStart: 'reserve'` through `StreamTarget`
    to the same OPFS directory, with `withPacketBounds()` from `packetBounds(duration, fps, sampleRate)`, the audio
    counted at the source's own sample rate since the copy keeps it. The name is `remuxName()`: the original's without
    its extension plus `.mp4`, no row, cleaned as `copyName()` cleans.
  - *After it*: "Reorganising the file" as the status, the same progress bar; then the same measuring and
    `check_video`, and the converted stage with "Adjusted, no re-encoding" as its tag and the copy's bar label, the
    two bars, preview, download and the three actions; the data-plan sentence is left out, since the copy is about
    the original's size. `start_upload` gets `converted=true` as for any copy, so the origin is `browser`. A setup or
    copy error, a failed measurement, or a server verdict that still holds anything against the copy
    (`remuxStillFails()`) deletes the copy and shows the original's check again with the re-encode card and "This
    file could not be adjusted without re-encoding. Convert it instead."; the re-encode starts from the original,
    whose packets the copy only repeated, so the row select and both tries work as for any file.
  - *Not measured yet:* anything in a browser, as for the rest of P4: a real MOV and an MP4 with its index at the end
    remuxed in Chrome, Safari and Firefox, on a phone, and the server's measurement of the copy.
- **The H.264 profile (version 2026112006).** Mediabunny's `buildVideoCodecString()` (`vendor/mediabunny/src/codec.js`)
  always asks for High (`avc1.64xxxx`). Measured by the owner with `VideoEncoder.isConfigSupported` on Chrome 133 for
  Android: `avc1.640028` refused at 720p30, 1080p30 and 1080p60; `avc1.4d401f` and `avc1.42001f` accepted at 720p30;
  neither Main nor Baseline at 1080. So `encodableCodec()` (`video_convert.ts`) takes Mediabunny's string for the plan's
  size and bitrate, keeps its level byte, and tries the profiles the row's `videoprofiles` list (sent by
  `upload_page::client_rows()`) in the order High (`6400`), Main (`4d40`), Baseline (`4200`, then `42e0`)
  (`rowAvcProfiles()`, `avcCodecStrings()`, `firstSupported()` in `upload_logic.ts`), each through `canEncodeVideo()`
  with `fullCodecString` and the output frame rate. The string that worked is handed to the run, which gives it to the
  Conversion as `video.fullCodecString`. **Upstream's Conversion dropped that option** (its encoder config at
  `conversion.js` ~1101 names only codec, quality, keyframes, fit, alpha and acceleration, and its codec choice
  ~1084 probes High), so the vendored `conversion.js` and `conversion.d.ts` carry a three-line patch, recorded in
  `readme_moodle.txt`; `canEncodeVideo()` and the encoder (`buildVideoEncoderConfigs()`) already read it. A row none
  of whose profiles is one of the three is not offered (`rowProducible()`). The level byte is Mediabunny's, from
  macroblocks and bitrate only; it does not account for the frame rate (1080p60 needs level 4.2 where Mediabunny
  writes 4.0), which a device may also refuse, and was not measured.
- **A smaller row (version 2026112006).** When the selected row's probe fails on the encoder, the rows below it that
  the select offers (`smallerRows()`: no larger long or short side, no higher frame rate, heaviest pixel rate first)
  are probed in turn and the first that works is named: "This device cannot convert to {row}. It can convert to
  {other}." with "Use {other}", which selects it. The encoder's own reason no longer names browsers ("This device
  cannot produce the H.264 video and AAC audio the standard asks for. Use HandBrake on a computer."), nor do the
  decoder's and the storage's, which can show in Chrome or Safari themselves.
- **The audio copy (version 2026112006).** Measured by the owner on Firefox 160 for macOS: no AAC encoder
  (`mp4a.40.2` refused at 48 kHz stereo 96 kbps), every H.264 profile accepted. The source's audio is therefore copied
  when `audioCopied()` holds: AAC-LC, 1 to the row's channels, a measured average bitrate (`computePacketStats()`) known
  and at most 160 kbps. The plan then records `copy`, the video aims at the share of the ceiling less that bitrate
  (rounded up to whole kbps), and the estimate uses it; the probe skips `canEncodeAudio()` and the audio decoder. The
  run passes the audio with no codec, quality, channels or rate, any of which makes Mediabunny transcode
  (`conversion.js` ~1280); since a track it cannot copy is transcoded at a bitrate of its own without a word,
  `withPacketBounds()` records whether the Output got an `EncodedAudioPacketSource` (a copy) and the run stops when the
  audio was dropped or handled otherwise than planned (`audioAsPlanned()`). The AAC packet bound is then counted at the
  track's own sample rate. Audio that does not qualify is encoded as before, or makes the card unavailable when the
  browser has no AAC encoder.

### 4.11 Processing progress and the notifications (version 2026112003)

The owner's test on m503 found four problems with the processing stage and the message sent at its end: the text
promised "up to a minute" and invited leaving an unsaved activity, the stage had no progress, the "ready" message was
sent even to someone who had waited on the page and saved, and it came in the profile language with a link to the
course page. What was settled:

- **Progress.** `finalise_upload` uses core's `stored_progress_task_trait`. Its record (`stored_progress`, in the
  database, so every node reads the same) is named after the upload session, not the task id, so `upload_status`
  finds it from the session alone: `finalise_upload::queue()`, called by the last chunk in the transaction that sets
  `received`, initialises it pending; the running task stores the stage in the record's message and the percentage in
  its value: `assembling` while the part file is read whole for its SHA-1 (the bytes read, written when the whole
  percentage changes), `checking` while ffprobe measures and the rules judge, `storing` while the file is copied into
  the pool. The record is deleted when the finalisation ends and set back to pending when a run fails and waits for its
  retry. `upload_status` returns `progressstage` (queued, assembling, checking, storing, or empty) and
  `progresspercent` (0 to 100 while assembling, -1 otherwise) while the session is received or processing; the panel
  maps each stage to a literal string (`processingView()` in `upload_logic.ts`) beside core's spinner, with the
  share read after it while assembling and, while queued, a hint that the next cron run starts it (Design System
  D160: a bar is the transfer's alone, and a skeleton or a second bar read as a stalled upload). The chunks are already one file when the task runs, so "assembling"
  is the read of that file, the one step whose length is proportional to its bytes; the copy into the pool has no
  callback, so "storing" has no percentage.
- **Watching or left.** `upload_status` writes `lastpolled`, at most every 10 s, and only that column, outside the
  session's lock and without touching `timemodified`. When the finaliser reaches ready it reads `lastpolled` from the
  database (never from the row it read at the start, which it no longer writes back): a poll within 30 s means someone
  is watching the panel, so nothing is sent and `remind_upload` is queued in its confirm phase for 60 s later, with
  the time the video became ready (`readyat`); otherwise the ready message is sent at once. A refusal is always sent at
  once. The 30 s window can still be wrong, since cron may finalise just after the person left, so the first poll that
  returns ready or rejected is written to `lastpolled` even inside the 10 s throttle (the recorded fact "the panel saw
  the outcome": `lastpolled` at or after `readyat`). The confirm phase reads it: seen, it requeues the reminder for
  `readyat` plus 15 minutes; not seen, the person left first and the ready message is sent now, once, under the lock.
- **Used.** `save_guard::save_draft()`, once the files are in the target area, sets `usedtime` on the uploader's ready
  sessions in that course with those content hashes, where it is still 0 (`upload_session::mark_used()`); the form's
  validation, which only decides, records nothing. `timemodified` is left alone, since the acknowledgement check reads
  it.
- **The reminder and the confirm phase** (a task with no phase in its custom data is a reminder) run on any node and
  read one row when nothing is due. Both send only while the session is ready, `usedtime` and `notifiedtime` are 0,
  and the reminder also needs the draft to hold the file; under the session's lock it records
  `notifiedtime` before sending, so a second run, on any node, sends nothing (a failure between the two loses one
  reminder rather than sending two). "It is kept for N days" is core's draft lifetime, 4 days.
- **Language and link.** `start_upload` records `current_language()` and, from the page, the course module whose form
  the panel is in and the section a new activity is added to (`cmid`, `section`; a module of another course or a
  section the course lacks is recorded as unknown; old clients send neither). A resumed session takes the new values,
  so the message follows the form last used. The notification is written under `force_current_language()` with that
  language when it is still installed, otherwise the profile's. Its link (`upload_notice::form_url()`) is
  `course/modedit.php?update=<cmid>` for an interactive video, `mod/flexbook/interactions.php?id=<cmid>` for a flexbook
  (the `upload_panel` fragment takes the module of the editor page's context), `course/modedit.php?add=interactivevideo`
  with the course and section for a new activity, and the course page otherwise; the link is named "Use the video"
  ("Open the form" on a refusal).
- **Cold node, fresh cron:** every decision reads the session row and the stored progress record; nothing is kept in
  a node's memory or local disk, so a poll on one node, the finalisation on a fresh cron container and the reminder on
  a third agree.
- **Not measured yet:** anything in a browser (the processing line and bar, the three paths a teacher can take), and
  the mini cluster (polls on two web nodes, the finalisation and the reminder in fresh cron containers).

### 4.12 Embedded captions (version 2026112008)

The owner's lessons are 1080p30 screen recordings with a `mov_text` (tx3g) subtitle track tagged "eng" and holding
Portuguese. The player showed nothing (`html5video.js` reported tracks for DASH and HLS only, and only Safari renders an
in-band tx3g track, under native controls the player hides), and every path of the upload dropped the track. What was
built:

- **Extraction on the server, with ffprobe only** (`local\video\embedded_captions`, `local\video\caption_probe`). The
  runner is `ffprobe`'s, with its process discipline (argument array, file protocol and the `mov,matroska` demuxers
  only, a timeout of 60 s since packets are read). It first lists the streams (`-show_entries stream=index,codec_type,
  codec_name,codec_tag_string:stream_tags=language`, no packet read, output up to 1 MB) and keeps the caption streams,
  at most 16: FFmpeg 5.1 lists a tx3g track as a `mov_text` subtitle stream, but a WebVTT track (what a browser copy
  carries, below) as a **data** stream of unknown codec tagged `wvtt` (measured on a copy Mediabunny wrote); a data
  stream of anything else (GoPro `gpmd`, `mebx`, a `tmcd` timecode) is never read. Then each kept stream is read
  alone, `-select_streams <index> -read_intervals %+#40000 -show_entries packet=stream_index,pts_time,duration_time,
  size,data -show_data`, its output capped at 16 MB (a 20,000-cue track printed 10.9 MB), decoded, written as its
  WebVTT file and freed before the next. A packet over 64 KB gives no cue, as in the browser. A stream that fails is
  left out and the manifest says `error` with the tracks that were read, so the video is read again after a day. One
  deadline holds the whole extraction, `embedded_captions::DEADLINE` (300 s, listing included): each stream's read gets
  at most the time left, and once it has passed no further stream is read and the manifest says `error` with what was
  read (sixteen streams at 60 s each would otherwise hold a cron task and the content hash's lock for sixteen minutes). A
  3.1 KB file whose sample table repeats one 2-byte sample 150,000 times made the old two-run read print 31.5 MB and
  peak at 179 MiB in PHP; the new read prints 6.7 MB and peaks at 50 MiB (measured with ffprobe 5.1.9, PHP 8.4). Each packet's hex dump is read from its hex columns; a tx3g sample is a 16-bit length and UTF-8 text (UTF-16
  after a byte order mark), line breaks kept, a length of 0 a gap; a wvtt sample is `vttc` boxes whose `payl` is the cue
  text, `vtte` an empty cue. A cue runs from `pts_time` for `duration_time`. tx3g text is escaped (`&`, `<`, `>`); a wvtt
  payload is already cue text and keeps its markup, with blank lines and `-->` neutralised.
- **Storage, decided from shared state.** The file pool, system context, filearea `embeddedcaptions`, item 0, path
  `/<video content hash>/`: `<stream>-<lang or und>.vtt` per track, then `manifest.json` (version, status `ok` or
  `error`, the tracks with stream, codec, language, file name and cue count), written last, so a manifest present means a
  finished extraction on any node. A manifest with no tracks is the "probed, none found" marker; an error manifest marks
  a file ffprobe could not read. The extraction runs under a core lock keyed by the content hash
  (`mod_interactivevideo_captions`) and looks for the manifest again under it, in its file rather than the cache, so a
  manifest another node wrote while this one waited is seen. The manifest is cached in the `embeddedcaptions`
  application cache (set when written, deleted with the files, no static acceleration), since reading it from the pool
  may be a request to an objectfs bucket.
- **When.** The finaliser queues the ad hoc `extract_captions` for a ready, measured upload, after marking it ready,
  deleting the part file and telling the uploader (step 9 of its docblock); the task finds the video in the uploader's
  draft area by its content hash, so it runs on any node. A view of a video with no manifest queues the same task
  (deduplicated on the content hash) and plays without captions; the page runs neither ffprobe nor its `-version`, and
  reads only the recorded ffprobe status (`ffprobe_status::site_has_ffprobe_recorded()`). The two measuring tasks
  extract from each file they measure while it is local. Every extraction writes an error manifest before ffprobe runs
  and replaces it when the read ends, so a process that dies reading a video leaves it standing for a day and the video
  is not queued again meanwhile. That marker replaces the manifest alone: a video read again after an error keeps the
  tracks the earlier read wrote, listed in the marker and served while ffprobe runs or after it dies; a stream that
  fails this time, or is not read before the deadline, keeps its earlier track; only once the new manifest is written
  are the files it does not name deleted. A missing binary or a listing that timed out puts the earlier manifest back as
  it was (still due), or empties the path when there was none. All of it under the content hash's lock, from the pool
  and the `embeddedcaptions` cache alone, so a cold node reads the earlier manifest the same way.
- **Cleanup.** The daily `cleanup_videoprobe` calls `embedded_captions::cleanup()`: manifests older than a day whose
  content hash no file of the `mod_interactivevideo`/`video` area has lose their whole path, each under its lock (one
  held elsewhere is skipped). The day covers a ready upload whose video still waits in a draft area.
- **Privacy and backup.** Course content, no user data: no provider change. Not backed up: derived, and rebuilt on the
  target site from the video on its first view.
- **Serving.** `interactivevideo_pluginfile()` serves `/pluginfile.php/<module context>/mod_interactivevideo/
  embeddedcaptions/<stream>.vtt` after `require_login($course, true, $cm)` and the view capability: it takes the
  activity's own video (the largest file of its area, as `view.php` plays it) and serves the manifest's file for that
  content hash and stream with `send_stored_file()`. The request names a stream, never a hash.
- **Player.** `view.php` prints the tracks (`src`, `srclang`, `label`) in `#ivinitcaptions`; `viewannotation.js` passes
  them in `load()`'s options; `html5video.js` adds a `<track kind="subtitles">` per track for a plain source (its
  `crossorigin` as the video's), labels it with `Intl.DisplayNames` for its language or the server's "Captions N" when
  the file names none (the tag is not trusted further: the owner's files say "eng" and hold Portuguese), reports
  `{label, code}` in `iv:playerLoaded` as DASH and HLS do, and `setCaption()` shows one track and disables the others,
  or all for `''`/`off`. An in-band track the browser lists itself is disabled.
- **The upload keeps them.** The HandBrake presets set `SubtitleTrackSelectionBehavior` `all` with an empty
  `SubtitleLanguageList` (read in HandBrake's `libhb/preset.c`, `hb_preset_job_add_subtitles()`: an empty list is
  "any"), no burn-in; `hb_subtitle_can_pass()` (`libhb/common.c`) lets a tx3g track pass to MP4. HandBrake burns in a
  track MP4 cannot carry (PGS, DVB), the first one only, whatever the burn settings. In the browser, `js/esm/src/
  captions.ts` reads the source's tx3g or wvtt track from its sample tables (the moov box read once, then only the
  samples through `File.slice()`), and `attachCaptions()` (`video_convert.ts`) adds one Mediabunny `TextSubtitleSource`
  per track to the Output after the Conversion added its own, feeding the cues once the Conversion has started it; the
  packet bound is twice the cues plus two. The remux and the re-encode both do it. A track that cannot be read, added or
  fed leaves the copy without it and the converted stage says so; `remuxComplete()` is unchanged, since a track the
  copy carries on the side is no track the Conversion discarded.
- **Cold node, fresh cron.** Nothing is node-local: the files, the manifest and the lock are shared, the cache is MUC.
  A fresh cron container extracts by content hash from the video wherever the file system keeps it; a cold web node
  serves the files from the pool and, on a miss, the manifest from the pool too.
- **Measured:** the parser on the owner's lesson (40 packets, 35 cues, accents and line breaks kept), on a two-track tx3g
  file ffmpeg wrote, and on Mediabunny's own output: `01 intro.mp4` remuxed in Node with the shipped `attachCaptions()`
  kept its video, audio and a `wvtt` track ffprobe reads back as 35 cues.
- **Not measured yet:** anything in a browser (the cue rendering in Chrome, Firefox and Safari and over the control bar,
  on iOS inline; the copy keeping the track in a real conversion and remux), a HandBrake import of the preset, and the
  mini cluster.

### 4.13 Without ffprobe (version 2026112008)

ffprobe is optional, and a binary is node-local. `local\video\ffprobe_status` keeps **one fact per node, never one for
the site**: the `ffprobestatus` application cache holds, by path, a map from host name (`gethostname()`, as core's task
manager reads it) to that node's own answer (state `found`, `missing`, `notexecutable` or `failed`, version, time). A
node writes only its own entry, read-modify-write under a short core lock (`mod_interactivevideo_ffprobe`, 8 s): a cold
miss takes the lock, looks again, and runs `ffprobe -version` once; a node that cannot get the lock answers from its own
detection without recording it. The path is part of the key. Nodes must have distinct host names: a node whose `gethostname()` and `php_uname('n')` are
both empty answers from its own detection, never records, and never reads the record for itself.

Two questions have two answers:

- `available_here()`: this node's own entry if fresh, else the detection now. A found answer is fresh for a day, any
  other for ten minutes, after which the node detects again. It says whether this node can probe.
- `site_has_ffprobe()`: whether any node reported `found` within the last 24 h (entries older than that are dropped),
  **or** the durable stamp `ffprobeseen` (plugin config, the time a node last found the binary) is under 7 days old.
  A node whose own `found` entry is older than 12 h detects again, so the hourly task renews the evidence long before
  it lapses; the stamp is written at most every 12 h (a config write invalidates the config cache of every node) and
  survives _Purge all caches_ and upgrades, which empty the application cache. Saving _Path to ffprobe_ clears both:
  a new path is new evidence to gather. A site that never had ffprobe, or has had it on no node for 7 days, degrades.
  This is the recorded fact the degraded mode decides from, never this node's lack alone: a node without the binary, or a
  `-version` that timed out once, cannot make the site look as if it had none.

- **Finalisation.** Accepted unmeasured (a pass with reason `unchecked`, `verdict::unchecked()`, only the size cap applied
  from the file's own size, no acknowledgement, no measurements row) only when this node's recorded answer says the
  binary is absent, `missing` or `notexecutable` (`ffprobe_status::is_absence()`), **and** `site_has_ffprobe()` is false.
  On a node without the binary while another node has it, the run throws `ffprobemissing`, no verdict is written, the
  upload stays in processing and core retries the task, possibly on a node that has it. A binary that is there but
  answered `failed` (`-version` timed out under load, crashed, printed no version; the answer stands ten minutes) is a
  fault, not an absence: the run throws `ffprobemissing` whatever the record and the stamp say, so a single-node site
  whose binary hiccups never lets a file past a required rule unmeasured. On the task's last run (core allows 12, the
  waits doubling from a minute) an ffprobe that still cannot be run refuses the upload with `notchecked` ("the server
  could not check it with ffprobe; upload it again later"), deletes the part file and tells the uploader, instead of
  leaving it "waiting in the queue" until the cleanup expires it silently after `uploadretentiondays`. The save guard reads an unchecked pass as any pass; the report lists the video as not measured, and the measuring task
  reads it once ffprobe is installed. Replacing the video of an activity with interactions still needs a measured
  duration, so it is refused meanwhile.
- **The browser's check** (`check_video`) turns the rules that are on into informative ones and gives the reason
  `unchecked` (a size reject stays): the outcome is a warning when a rule that is on fails and a pass otherwise, neither
  asking for an acknowledgement, and the panel says the server cannot check videos, only when
  `site_has_ffprobe_recorded()` is false: the record and the durable stamp, so the request runs no `-version`. Without
  ffprobe the panel therefore shows a failing file as "Outside the standard", with the failing chips as information and
  the plain upload action, never as "In the standard" (version 2026112009). It is advisory either way: the finalisation
  decides again from the same record, so a teacher without `mod/interactivevideo:bypassvideorules` gets no video past a
  required rule on a site that has ffprobe.
- **Recording.** The scheduled task `record_ffprobe_status` (hourly) calls `ffprobe_status::get()` and nothing else, so
  every node that runs cron keeps its own entry on the record: a cache read while it is fresh, one `-version` under the
  lock when not. The finaliser also reads this node's own answer first, and accepts unmeasured only when that entry
  says `missing` or `notexecutable` and no node has `found`.
- **Tasks.** `measure_videos`, `measure_unmeasured_videos` and `extract_captions` call `ffprobe_status::can_run_here()`:
  true on a node with the binary; false, with one `mtrace` line, no exception and no next run, when it is absent here
  (`missing` or `notexecutable`) and no node of the site has it; and an `ffprobemissing` exception, which core retries,
  on a node without it while another node has it, and on a node whose binary answered `failed`, whatever the site's
  record says, as the finaliser reads it (version 2026112036: before, a `-version` that timed out under load on a site
  with no other evidence ended the task as if the site had no ffprobe). The exception's debug information names this
  node's answer and, for `failed`, the error the version run failed with.
  `reevaluate_videos` and the reevaluation read the database only and run no ffprobe. A view queues a caption extraction
  when `site_has_ffprobe_recorded()`: the record and the durable stamp, never this node's detection.
- **Failed extractions are not permanent.** An `error` captions manifest (ffprobe could not read the file, or the file
  could not be fetched from the pool) carries its time and stands for 24 h; `embedded_captions::manifest()` then reports
  none, so the next view queues the extraction again. While it stands a view does not queue it on every page.
- **Shown** on the uploaded-video settings page and in _Reports > System status_ (check `ffprobe`): the nodes seen in the
  last 24 h with their state and version; OK when every one has ffprobe; a warning "ffprobe is missing on <host>: install
  it on every web and cron node" when some lack it; and the install advice and what stays off when none has it. A node
  that lacks it stays listed for 24 h, or until its next answer or a save of the path.
- **The rules page** says the same at the top (when no node has it) and labels the modes as not enforced; they stay
  editable.
- **Cold node, fresh cron.** Nothing here is read from a file or a static: the record is shared MUC state with its own
  stamps, so a new web node or a cron in a new container needs one `-version` (under the lock) and then sees what every
  other node reported. What it cannot know is a node that has not answered in the last day: that is now bounded by
  the hourly recording task on every cron node, so only a cluster just built, before its first cron, can show "none"
  to a node without the binary; install it on every web and cron node (the check names the ones that
  lack it) rather than lean on one.

### 4.14 Antivirus and the chunk ceiling (versions 2026112013 and 2026112014)

**Antivirus.** Core scans every other upload before the file reaches the pool (`repository/upload`,
`webservice/upload.php`, `h5p/ajax.php` call `\core\antivirus\manager::scan_file()`); a resumable upload assembles its
file outside them, so until this version it was the one way onto the site that no antivirus saw. The finaliser now scans
the part file right after hashing it and before ffprobe reads it (`local\video\upload_antivirus`), since ffprobe parsing a
hostile file is itself an attack surface. With no antivirus enabled (`$CFG->antiviruses` empty) nothing changes.

- **A threat** refuses the upload with the error code `virusfound`: nothing is kept, the uploader is told at once, and
  core records the incident (`virus_infected_file_detected`, the quarantine when it is on, the administrators' message).
  Threats are told apart from failures by the virus-found message each enabled scanner declares
  (`scanner::get_virus_found_message()`), so a third-party scanner is read the same way as ClamAV.
- **The uploader is `$USER` for the scan.** The finaliser runs in cron, whose user is the administrator; core names
  `$USER` in the incident and the event's `relateduserid`, so the scan runs with the uploader set and the process's user
  put back after it.
- **A failed scan keeps the video.** Core's ClamAV deletes the file it was given when a scan fails under its default
  failure setting ("try again"), whatever the caller asked. The scanner is therefore given a hard link to the part file
  (`<id>.part.scan`, beside it on the shared dataroot), which it may delete; the part file stays, the exception is let
  through and core retries the task, as for a node without ffprobe. Where the file system refuses a hard link the part
  file itself is scanned, and a failure that deletes it refuses the upload with `scanfailed` ("upload it again later").
  ClamAV's "act like a virus" setting reports a failure as a threat, which it is meant to; "do nothing" passes it.
  Core reads the deleted file's size for the incident after ClamAV removed it, so a failed scan also logs one PHP
  warning from core's `scanner::get_incident_details()`; the test fixture overrides that method, so the suite stays clean.
  The link is removed after the scan and by `upload_store::delete_part()`, so a run cut short leaves nothing behind;
  its name does not end in `.part`, so the cleanup never reads it as a session.
- **A failure that repeats is refused after an hour** (version 2026112014). A failed scan that kept the file is retried,
  but some failures come back on every run: a video above clamd's `StreamMaxLength`, say. Core gives an ad hoc task 12
  runs, the delays doubling from one minute to a day, so such a video was sent whole to the scanner twelve times over
  about 2.4 days; the task then stopped and the session stayed processing, its file on the dataroot, until the cleanup
  expired it three days later, and the uploader was never told why. `finalise_upload` now counts the scan failures in
  its custom data, which core writes back with a failed run, and passes "last scan" to the finaliser on the
  `SCAN_ATTEMPTS`th (7, about an hour after the first, the waits being 1, 2, 4, 8, 16 and 32 minutes) and on the task's
  own last run: a failed last scan refuses the upload with `scanfailed`, deletes the file and tells the uploader. A busy
  lock or a missing ffprobe counts no scan.
- **Large files and a remote clamd.** In production clamd usually runs on a server of its own (`runningmethod` _TCP
  socket_), for its memory and to keep the scan off the NFS dataroot. Core then streams the whole file to it (`INSTREAM`),
  and clamd refuses a stream above `StreamMaxLength` (100 MB by default) with `INSTREAM size limit exceeded`, which core
  reports as a failed scan: with that default every video over 100 MB is refused after its hour of retries. Past
  `MaxFileSize` and `MaxScanSize` clamd stops scanning and answers clean. A site that scans uploaded videos sets all three
  to at least `videomaxbytes`. With the _Unix socket_ or _command line_ methods clamd runs on every cron node instead.
  Measured on the mini cluster (2026-11-21, ClamAV 1.4.7 in its own container on the cluster network, the scan in a new
  cron container each time): a clean video was ready; the EICAR test file was refused as `virusfound`, the incident
  naming the uploader; a 110 MB file under the default limit failed the scan with its part file kept and the task left
  for a retry; with `StreamMaxLength 300M` a real 120 MB video was ready, the whole cron run taking 10 seconds.
  Again with version 2026112014 under the default limit: the same 120 MB video failed six scans (`scanfailures` 1 to
  6 in the task's custom data, core's waits of 1 to 32 minutes cut short by hand), and the seventh refused it as
  `scanfailed`: the part file deleted, the task complete and the uploader told to try later or tell the administrator.

**Chunk ceiling.** `maxchunkbytes` (_Largest upload chunk_: 1, 2, 4, 8 or 16 MiB, 16 by default) caps the chunk below
the PHP limits, for a proxy, load balancer or firewall in front of the site that refuses larger bodies (nginx refuses
bodies over 1 MB unless configured otherwise). The browser already shrinks on a 413 that names no maximum, but only for
that upload, so every upload paid the refused requests again; with the ceiling set, the session's `maxchunkbytes` starts
below the proxy's limit and the chunk route refuses anything above it with the same 413. A value written outside the page
is kept between 256 KiB and 16 MiB. The settings page shows, beside the ffprobe status, the size this web server accepts
and what sets it (`admin_setting_chunkstatus`): information when the ceiling does, a warning naming `post_max_size` and
`upload_max_filesize` when the PHP limits do. The PHP limits are the rendering node's own; each node answers a chunk by
its own limits.

## 5. Front-end packaging

Read on core 5.3:

- `js/esm/src` is compiled by esbuild with `bundle: false` (`.esbuild/plugin/plugincomponents.mjs:279`):
  file by file, nothing bundled. Bare specifiers resolve in the browser through the import map.
- A plugin adds a specifier through `core\hook\output\before_import_map_config::add_import()`; core serves
  the file through its `/esm/{revision}/...` route (`lib/classes/route/controller/esm_controller.php`),
  cached by revision.
- AMD code imports an ES module through the RequireJS plugin `core/esm!`
  (`lib/amd/src/esm.js`), as `lib/amd/src/ajax.js:31` does.

So the new code (measuring, evaluation call, upload, the page) is TypeScript in `js/esm/src`, under the
`tsc --noEmit` gate, and `amd/src/mod_form.js` keeps its role and loads it with
`core/esm!@moodle/lms/mod_interactivevideo/video_upload`. No `before_import_map_config` callback is needed:
core maps every `@moodle/lms/<component>/<path>` to that component's `js/esm/build/<path>.js` itself.

**Mediabunny** (MPL-2.0, no dependencies; vendored and declared in `thirdpartylibs.xml`, pinned):

- The full `dist/bundles/mediabunny.min.mjs` of 1.61.3 is 691,220 bytes, 176,869 gzipped. With core not
  bundling, tree-shaking is lost. **A read-only subset is built** (owner, 2026-11-19): one entry file that
  re-exports only the reading calls below and the MP4/MOV demuxer, bundled and minified by esbuild from
  the pinned npm package, by a script kept in the repository so an update is a re-run with a new version.
  Its size is measured and recorded when it is first built. It is still loaded only when a file is
  selected.
- **Built (P2b):** `js/esm/src/mediabunny_subset.ts` exports `Input`, `BlobSource`, `MP4` and `QTFF`; the
  rest of what section 5 lists are methods of those classes. `js/esm/bundle.json` makes moodle-dev's
  `ci/esm-bundle.mjs` bundle it into `js/esm/build/mediabunny/bundle.js`, served as
  `@moodle/lms/mod_interactivevideo/mediabunny/bundle` and declared in `thirdpartylibs.xml` beside the
  vendored sources (its source map carries Mediabunny's own text, which the leftover gate would otherwise read): **147,025 bytes minified, 42,319 gzipped** (`gzip -9`), against
  691,220 and 176,869 for the full bundle. The script is the fleet's, so an update is a new vendored copy
  and a re-run (`js/esm/vendor/mediabunny/readme_moodle.txt`).
- **Built (P4):** the same entry adds `Output`, `Mp4OutputFormat`, `StreamTarget`, `Conversion`,
  `ConversionCanceledError`, `canEncodeVideo`, `canEncodeAudio` and `Quality`: **395,747 bytes minified, 102,069
  gzipped** (`gzip -9`), measured on the committed build. It stays one bundle because the fleet's bundler
  (`ci/esm-bundle.mjs`, `js/esm/bundle.json`) takes one entry, and a second, conversion-only bundle would carry the
  demuxer and the shared code again; the whole is still loaded only when a file is chosen, never with the form.
- **Version 2026112006** adds `buildVideoCodecString` and `EncodedAudioPacketSource` to the entry (the profile
  fallback and the audio copy, section 4.10) and the patched `conversion.js`: **396,234 bytes minified, 102,199
  gzipped** (`gzip -9`). Measured the same way, the build before it was 395,735 and 102,056.
- **The vendored sources live in `js/esm/vendor/mediabunny`, outside `js/esm/src`.** Core's ESM build compiles
  every `.ts` under `js/esm/src` one by one, `.d.ts` included: inside `src` the 71 declaration files became
  212 empty build outputs. Core's tsconfig also includes all of `js/esm/src`, where the package's
  `index.d.ts` names two `@types` packages core does not install. Outside `src`, tsc reads only the
  declarations the entry imports, and only the bundle reads the JavaScript.
- **One vendored file is replaced:** `src/node.js`, which re-exports `node:fs/promises`, is an empty module,
  as the package's own `browser` field maps it to `false`; bundled from a path rather than through the
  package, esbuild cannot resolve the Node module.
- The `.d.ts` files are vendored with it for `tsc`.
- Calls used: `Input` with `BlobSource` and `ALL_FORMATS`, `computeDuration()`, `getPrimaryVideoTrack()`,
  `getCodec()`, `getCodecParameterString()` (`avc1.64001F` gives profile and level), `getDisplayWidth()`,
  `getRotation()`, `computePacketStats()` (average packet rate and bitrate per track), `canDecode()`.
- It reads the container without decoding, so an HEVC file in Firefox gets "HEVC is not accepted" instead
  of a media error.
- It does not report whether `moov` comes before `mdat`; a short scan of the first box headers through
  `File.slice()` does.

## 6. Size limits on every other path

With the video on its own path (V9), the course limit no longer has to carry videos:

| Path | Limit that applies | Action |
|---|---|---|
| Any file picker or file manager in a course | the course's | the new, smaller course limit |
| `webservice/upload.php` (Moodle App, integrations) | the site's and the user's, not the course's | lower the site limit too |
| Content bank (H5P can carry an MP4) | `userquota` | lower it, or limit who creates content |
| Site admins | none but PHP's | PHP and nginx limits |
| Import or duplicate an activity with a video | none | costs no storage: same content hash |

The hard line for every path, admins included, is the request body: PHP `upload_max_filesize` and
`post_max_size`, nginx `client_max_body_size`. Chunks are smaller, so only the video path can assemble
large files, and the gateway timeouts are protected too.

**The course limit is 50 MB** (owner, 2026-11-19); a 5 MB limit would also have bound the `.mbz` upload of
a restore, SCORM packages, slide decks and students' assignment files. The body limits then sit just
above it, **64 MB** (derived, not decided: they must exceed the course limit plus the multipart overhead),
with the site limit (`$CFG->maxbytes`) at 50 MB too, since a course cannot exceed it. The default in
"Course default settings" applies to new courses only; existing courses need a bulk update.

The rules cover this plugin only: a 50 MB MP4 can still go into a File resource or a Page. At the
standard's ceilings that is 1.5 to 2.5 minutes of video, small enough to leave alone.

## 7. Encoding: recording tool, HandBrake, or the browser

| | HandBrake (x264, software) | Mediabunny (WebCodecs, hardware) |
|---|---|---|
| Quality per bit | Better: x264 `slow` beats hardware encoders | Worse: needs clearly more bitrate for the same quality |
| Rate control | Constant quality with a VBV cap: adapts to the content, which is where the storage saving comes from | Mostly a bitrate target; the quantizer mode exists only on some browsers and codecs |
| Speed | Slower | Fast |
| Install | Yes, and a learning curve | None |
| Power cut | The encoded file stays on disk; the upload resumes | The encode starts over; hardware output is not byte-identical, so the fingerprint no longer matches (resuming needs the output kept in OPFS first) |
| Availability | Any desktop | Depends on browser and OS, AAC encoding above all; probe with `isConfigSupported()` |

Order of benefit:

1. **Configure the recording tool**, so no re-encode is needed: on an iPhone, Formats → "Most compatible"
   and 720p30; the output settings of OBS or Zoom. Most out-of-standard files come from phones and meeting
   recordings.
2. **HandBrake with the presets** for files already recorded out of standard: the best storage and traffic.
3. **"Convert here" with Mediabunny, later and optional**, when the check fails and the person will not
   install anything. The output goes through the same rules, with a target in the lower part of the class
   ceiling. Worse per bit, but a 4 GB phone video becomes about 500 MB before it goes up.

Server-side transcoding (`ffmpeg` in a task) would make every file uniform at the best efficiency, but puts
the CPU cost on the cluster and does not shrink the upload, which is the constraint here.

## 8. Consequences

- `$plugin->supported = [503, 503]` and `requires` at **5.3.1** (`2026100501`), not 5.3.0: the router's
  scope middleware is added app-wide (`lib/classes/router.php:191`), and 5.3.0 fatals in router scopes
  when `vendor/league/oauth2-server` is absent, which MDL-90494 fixed in 5.3.1; moodle.org packages carry
  no `vendor/`. Whether a page-group route on 5.3.0 actually hits it was not measured; the floor removes
  the question. A tier-3 change (full matrix), the `ci.yml` job list and the README follow, the stacks 405/501/502 stop mounting the plugin, and the content types and
  companions that extend it (`ivplugin_*`, `local_iv*`, flexbook) must follow.
- New tables (upload session, measurements, acknowledgements), a capability, settings, a web service, a route, an adhoc and a
  scheduled task: version bump, `db/services.php`, lang strings in `en` and `pt_br`, privacy provider, and
  README entries for each, plus `ffprobe` as an external dependency of the cron image and a post-install
  note.
- The upstream sync cost grows: `mod_form.js`, `video_upload_form`, `flexbook_upload` and `lib.php` all
  change on paths upstream also edits.

## 9. Owner decisions (2026-11-19)

| # | Question | Decision | Where |
|---|---|---|---|
| 1 | User deletion and the acknowledgement rows | Delete them; the measurements, which hold no user, stay | 3.4 |
| 2 | Chunk endpoint | A 5.3 router route | 4.2 |
| 3 | Mediabunny packaging | A read-only subset built in the repository | 5 |
| 4 | Retention of incomplete upload sessions | 3 days, as a setting | 4.6 |
| 5 | Course limit | 50 MB (body limits 64 MB, derived) | 6 |
| 6 | Archetypes of `mod/interactivevideo:bypassvideorules` | Manager only | 3.2 |
| 7 | Acknowledgement text | About responsible use and the students' experience, no removal or replacement line; default proposed | 3.4 |
| 8 | Default mode of each rule | Off | 3.2 |
| P4-1 | A site setting turns the conversion in the browser on? | Yes, `browserconvert`, a checkbox on by default; only an explicit `0` turns it off | 4.10 |
| P4-2 | Can the target format be chosen? | Yes, among the rows that do not raise the resolution or the frame rate, starting on the verdict's closest row | 4.10 |
| P4-3 | Bitrate target | 75 % of the row's ceiling less the audio, and never above the source's own video bitrate; one automatic second try at 60 % and at most 80 % of the source's; then HandBrake. The owner refined it on 2026-11-20: on real 1080p30 screen recordings (677 and 1310 kbps of video) the 75 % target made copies 1.7 to 2.9 times the original at the same SSIM | 4.10 |
| P4-4 | Offered on a phone? | Yes, with the screen-on hint and the HandBrake card as a line for the computer; over 20 min, a computer is recommended and converting still allowed | 4.10 |
| P4-5 | Record in the report that the video was converted in the browser? | Yes, an "Origin" column; the browser's word, no decision on it, no personal data | 4.10 |
| P4-6 | "Download a copy" of the converted video | Yes: who converted it can keep the file and reuse it in another course | 4.10 |

Still open: the final wording of the acknowledgement text, and the bitrate ceilings, until two or three real
lessons have been encoded with the presets and measured (section 2); the same measurement settles P4-3.

## 10. Phases

| Phase | Content |
|---|---|
| P0 | Moodle 5.3.1 and later only: `requires`, `supported`, `ci.yml`, README, the family's plugins |
| P1 | Server side only: rules and settings (all off), the evaluator and its web service, the ffprobe runner and the MP4 box reader, the measurements and acknowledgement tables and privacy |
| P2a | Server side of the resumable upload, nothing user-visible: the session table, the chunk route, leases, the six web services, the finalisation and cleanup tasks, the message provider, privacy. **Not** the `lib.php` save guard of section 3.4: with it the old upload modal would stop working before P2b replaces it, so it ships with P2b |
| P2b | Mediabunny measuring in the browser and the ESM upload page that uses it (the five stages of 4.4), the mod_form and flexbook wiring (every video entry point moved to the new upload), and the `lib.php` save guard, all together |
| P3 | Admin report and re-evaluation on rule changes; replacement with the duration check. **Built** (2026111904): the report page and its capability, the stored outcome kept by `reevaluate_videos`, the measuring of existing videos (`measure_videos`, `measure_unmeasured_videos`), the deletion of unused measurements (`cleanup_videoprobe`), the duration rule in `save_guard`, the panel's kbps unit and form-column layout (4.9) |
| P4 | Optional: in-browser conversion with Mediabunny. **Built** (2026112000): the offer beside HandBrake, the target and its two tries, the OPFS copy with the index first, the converted stage, the resume of a copy, the phone layout, `browserconvert`, the report's origin (4.10) |
