# Changelog

All notable changes to this project will be documented in this file.
## [Unreleased]

### Fixed (version `2026111112`)
- **A list of videos dropped on a course page creates every activity or none.** A refused list left an empty activity record in the
  course, and one that failed half way left the first activities behind. The course now stays as it was: a teacher whose list is
  refused reads why, and any other failure is a general message. A title longer than 255 characters is shortened. Empty records
  left by earlier failures are not removed.

### Fixed (version `2026111111`)
- **Restarting a Rutube video from its end screen works.** The player ignored a move to zero, so the video stayed at its last second.

### Fixed (version `2026111110`)
- **A Rutube video keeps its poster, title, duration and subtitles.** Version `2026111107` limited the size of a provider's
  answer, and Rutube's is larger than the limit, so it was refused to everybody. Only what the player reads of it is kept now.
- **A Bunny Stream or Viostream video in a flexbook is controlled by the page.** The video showed, but the page did not know
  when it started or ended: its player needs a library only Interactive Video's own pages loaded. The player now loads it
  where it is missing.

### Security (version `2026111109`)
- **The "Report fields" setting limits the report and no longer grants anything.** Choosing email or another identity field
  used to show it to every teacher who opens the report. Each person now sees a chosen field only when Moodle shows it to
  them elsewhere: identity fields need to be in "Show user identity" and the person needs `moodle/site:viewuseridentity`, and
  custom profile fields follow their own visibility. The table, its search, sorting and filters, and the exports all follow it.
  **Check the report after the update:** a chosen field that is not in "Show user identity" disappears for everybody.
- **The report's search no longer reads a learner's text as HTML.**

### Security (version `2026111108`)
- **The poster image and the public copy of a document are no longer served to anyone without a login.** The poster
  follows the course page: whoever sees the activity there gets it, a visitor to the front page included. The public
  copies, which the Office 365 and Google Drive viewers fetch without a session, open only through a signed link that
  lasts up to two hours. **Update Office viewer (`local_ivofficeviewer`) to `2026120400` or later together with this
  version:** an older one hands those viewers an unsigned link, which they can no longer open.

### Security (version `2026111107`)
- **A video provider's answer can no longer run script in the activity.** The embed code the iframe type fetches is cleaned
  before it is stored, the players build their own frames and take only an address on the provider's own hosts, and caption
  and quality names are written as text. The PeerTube player built its frame from whatever the instance answered, and the
  Rutube player accepted messages from any window.
- **Activity and interaction names stay text** on the course card, the manage table, the sidebar, the report's dialogues,
  filters and exports, and the data a page hands to its scripts.
- **Video and poster addresses are kept only when they are absolute http(s) addresses,** in every place that saves them: the
  activity form, a restore, a dropped list and the quick settings.
- **The server follows a provider's redirects only to hosts on the list,** refuses answers that are too large or compressed,
  and asks over https. A viewer gets lookups only for the videos of the activity they are in, a Flexbook's
  video pages included, with a limit per minute.
- **Mux, Gumlet and embed.ly scripts load at an exact version with an integrity hash.** The README lists every external
  script and which ones cannot be pinned.
- An interactions package above 500 entries or 500 MB, or one that cannot be listed, is refused before it is unpacked. A
  dropped list takes at most 200 videos.
- The VdoCipher key is a masked setting, and its watermark writes the viewer's details in one pass.
- The editor, the report and the player page force only an installed theme, and only after the access checks. Answers of the
  AJAX scripts are never read as HTML, and a posted percentage is stored as a number from 0 to 100.

### Security (version `2026111106`)
- **A teacher whose own enrolment is suspended or has ended is refused at every staff door.** Moodle keeps the role when an
  enrolment lapses, and in a course open to guests without a password it lets that person back in as a guest, so the
  interaction editor, the reports and their exports, progress deletion, XP overrides, the course defaults, the manage page,
  the forms, the content bank picker, the skip segment service, the dropped list of videos and the lookups of a new activity
  still worked for them. Each now asks for an active way into the course besides the capability. Managers who reach a course
  without an enrolment are unaffected, except while they use "Switch role to": the role they switch to has no way of its own
  into the course.
- **The import dialogue lists only courses where the person's enrolment is active** and lets them edit interactive videos, and
  an import from a course they can no longer enter is refused.
- A category hidden from the person refuses the lookups of a new activity, and the list of content types is answered only to
  who may enter the activity.

### Security (version `2026111105`)

These rules were already in force on the 5.3 line. Update as soon as possible.

- **A file a learner uploaded is always sent as a download.** An HTML file in an answer used to open as a page of the site
  for the teacher who looked at it. The copies made for the online document viewers are downloads too, and the video area
  shows only video and audio. The files of an unfinished import, folders and addresses whose item is not a number are not
  found. The default poster and end screen of a course are served only to those who may author them.
- **Separate groups apply to every action on one learner's data.** A tutor without access to all groups can no longer read,
  change or delete the progress, answers, XP or files of a learner they share no group with.
- **Clearing an interaction reaches only the learner's data in that activity,** and takes away all the XP it was worth.
- **A learner clears or un-marks an interaction only where its delete settings offer it.** An un-mark keeps the learner's
  answers and files. A content type that keeps its own records (a vote, a submission) is never cleared this way.
- **The interaction form takes nothing that decides where it writes from the browser.** A posted setting could name another
  activity and copy its files. An interaction opens and saves only in the form of its own type, and only for a type the
  site may use.
- **An interactions package writes only to an interaction's own file areas,** is refused whole when it is incomplete, and
  leaves no files behind. Creating a content bank item from it needs the right to upload to the course's content bank.
- **An export, a copy to another course and a restore use a content bank item only when the person may use it.** A restore
  writes the course's Interactive Video settings only for somebody who may manage them.
- **A viewer can no longer shorten the playback window** of an activity whose end was never set, which took later
  interactions out of everybody's grade.
- **Saved progress no longer records what only the server decides:** a deletion mark, a completion time in the future or an
  interaction id that is not a whole number. The guest account stores no answers.
- **The report decides the alternative full name in the activity,** refuses more filters than it offers, and its capability
  declares the personal data risk.
- **The nightly repair forgets learners with their activity, course and account,** and no longer undoes a clear.

### Fixed (version `2026111105`)
- The completion percentage rule completes the activity exactly when the report says it does.
- Deleting a learner's progress removes its grade.
- A dropped list of videos sets only the columns the importer knows, and two content bank items with one file name import.
- The player's delete button follows the activity's state after a save, and a deletion the server refuses says why instead
  of reporting success.

### Security (version `2026111104`)
- **The import dialogue writes titles and course names as text.** An interaction's title and a course's short name were
  written into the page as HTML, so a teacher's text could run a script in the browser of a colleague who opened the
  dialogue on that course or activity. Update as soon as possible.

### Fixed (version `2026111104`)
- **An interaction of an unavailable type no longer empties the import list.** When the chosen activity held a single
  interaction of a type the site does not enable, the import dialogue listed nothing at all, so the others could not be
  imported either. It is now listed with the reason and cannot be chosen, as is one of a paid type that is not activated.
- Going back to "Select..." in the import dialogue's activity field no longer shows an error page.
- The notice on an interaction of a type that is not activated now says to ask a site administrator. It told the teacher to
  activate the type under Content types, a page only an administrator can open.
- On a phone the import dialogue's list shows each interaction on two lines, so its title and time can be read. A title that
  still does not fit ends in an ellipsis.
- In Brazilian Portuguese the time of an interaction is called "Tempo". The previous label was cut off in the import
  dialogue's header.

### Security (version `2026111103`)
- **A video's stored type can no longer choose which script a page loads.** The player page, the interactions
  editor, the activity form and the Flexbook content type and form turned the type into a module name themselves.
  They now ask one module, `mod_interactivevideo/player/loader`, which accepts only lower-case letters, digits and
  underscores and otherwise loads nothing. Every built-in player works as before. Update as soon as possible.

### Fixed
- **A learner's own clear no longer tells which interaction ids exist.** `require_own_clearable_item()` refused an
  id of another activity with `nopermission` but let a missing id surface as a missing-record error; both now get
  `nopermission`. mod_flexbook inherits the rule for its own clear.

### Changed (version `2026111102`, upstream 2.5.1 merged)
- **Upstream 2.5.1 is merged** (see its entry below), with two differences from what that entry says. Import and
  Paste keep the title, the timestamp and the XP an author gives each interaction in the dialogue, as before; every
  other field still comes from the stored original. A skip segment added from the editor timeline still never counts
  towards completion: Skip Segment `1.2.1+` (2026121000) keeps completion off whatever the editor sends.
- **An import is refused whole when one of its interactions is of a type not enabled on this site**, before anything
  is written. Before, such an interaction was copied without its files.

### Changed (version `2026111101`)
- **Merged upstream 2.5.** The site-wide video watermark (a new appearance setting), `getPoster()` on the provider
  players and the shared `player/poster` module, playback speed for Bunny Stream and Rutube, caption menus for
  Rutube, Vidyard and Wistia, inline activities back in the course overview table, wider Panopto and Bunny Stream
  link recognition, PeerTube's aspect ratio from its API answer, `format_mtubeli` in the quick settings, and
  `filter_` components accepted by the purchase email setting.
- **Not taken from upstream 2.5: opening the provider lookups to anyone who can access the course.** Upstream lets
  any context of the course (a page or forum post embedding a player through filter_iv) use `get_from_url` and
  `get_vdocipher`, and caches the raw answers in a new `iv_provider_responses` cache. Here `get_from_url` still
  answers only in a module context the caller may view (`mod/interactivevideo:view`, after `require_login()` on
  that module) or to someone who may add an interactive video in the course or category, and a VdoCipher OTP is
  minted only for the activity's own video; the lookups keep their `oembed_by_url` cache, and `videos.sproutvideo.com` stays off the list of hosts Moodle may
  fetch from. So `getPoster()` answers with no poster when it runs outside an activity for someone who is not
  authoring. Upstream's CHANGELOG lines below about the new cache, the course-wide access and the SproutVideo host
  describe upstream, not this branch.

### Fixed (version `2026110100`)
- **A field in an interaction stays reachable when a phone keyboard opens in fullscreen.** The keyboard
  shrinks only the visual viewport, so the fullscreen layout, sized from `100dvh`, kept its height and the
  lower half of the interaction sat under the keyboard, where scrolling the interaction could not bring a
  field into view (worst in landscape, where the keyboard covers more than half the screen). While the
  keyboard is up, the wrapper now takes the height the keyboard leaves and follows the offset iOS pans to,
  the interaction takes the controller's strip (the controller is under the keyboard), and the focused field
  is scrolled into view. A pinch zoom is not mistaken for a keyboard.

### Fixed (version `2026103100`)
- **Fullscreen works on the iPhone and wherever the browser refuses it.** The iPhone's WebKit grants
  fullscreen to a video element only, never to the player wrapper, so the button answered "Fullscreen is not
  supported on this device" and removed itself; in the Moodle App and the embed mode, where the player asks
  for fullscreen on every play, that message came up on the first play. The same refusal reached Android in
  an iframe without the fullscreen permission (an embed, a web view that does not implement it), silently,
  with the button left out of step. The wrapper is now pinned over the viewport instead (`iv-pseudo-fullscreen`,
  `amd/src/fullscreen.js`), with the same `fullscreen` class, so the interactions, the controller, the
  chapters and the progress tracking behave as in real fullscreen; Esc and the button leave it, and turning
  the phone keeps it. Real fullscreen also follows the iPadOS prefixed events now, and a landscape video
  locks an Android phone to landscape while it lasts.

### Added (version `2026102900`)
- **`\mod_interactivevideo\event\progress_updated`**, triggered once per committed save of a learner's progress
  on one interaction (save_progress and server-graded completions alike), after the row is written and its lock
  released. It names the completion row, the learner, the interaction and the XP left on the row, so a plugin
  that caches figures derived from progress (block_rajabsgames' leaderboards) can drop them when they change.
  The reconciler's bulk repairs do not trigger it; `progress_deleted` and `xp_overridden` cover the rest.

### Fixed
- **An activity's outcomes always come in the order core numbers them** (item number 1000 up). They used to
  come in whatever order the database returned their grade items, so the outcome screens, the report's
  columns and its export could swap two outcomes between sites, or between two requests on the same site.
  No version bump: PHP-only, no schema, service or cache change.

### Performance (version `2026102800`)
- **The vendored libraries no longer ride in `core/first.js`, the bundle every page of the site downloads.**
  The dash.js and hls.js players, jQuery UI, JSZip, DataTables with its Buttons, HTML5 export and Select
  extensions, and Select2 moved to `*-lazy` modules, which core leaves out of the bundle and fetches on
  their own the first time a page needs them. Each keeps a loader under its old name, so nothing that
  imports `mod_interactivevideo/libraries/...` or `mod_interactivevideo/player/dash|hls` changes:
  mod_flexbook, the `local_iv*` types and format_mtube load what they loaded before. On a Moodle 5.3 site
  with the whole IV family the bundle drops from 10.78 MB to 8.84 MB, and from 2.43 MB to 1.87 MB gzipped.
  The pages that use them pay one request each instead: jQuery UI on an interactive video page, the player
  on an HLS or DASH video, the table libraries on the report and manage pages. Each is cached like the
  bundle itself.
  `package_files_test` keeps every vendored module over 50 KB lazy.

### Security
- **A public hostname is no longer a development site because it starts with `dev.`, `staging.` or `test.`.**
  Anyone can register such a subdomain, so the prefixes let a public site skip the paid content types'
  activation. The rule keeps `localhost`, loopback, private and link-local addresses, bare hostnames and
  the reserved local and intranet top-level domains. No version bump: PHP-only, no schema, service or
  cache change.

### Plugins directory guidelines (version `2026102300`)
- **The privacy provider declares the two services outside the site that receive data.** VdoCipher, whose
  OTP request carries the viewer's details the watermark statement names (full name, email, username,
  user id, IP address), and the licence server of the paid content types, which receives the site
  address, the content type and the purchase email.
- **The package ships English strings only.** `lang/pt_br`, `lang/km` and the subplugins' `lang/km` are
  export-ignored; the repository keeps them, and translations reach sites through AMOS.
- **`LICENSE` is now the same text as `COPYING.txt`**, byte for byte, and `thirdpartylibs.xml` declares
  the DataTables Bootstrap 4 integration (`amd/src/libraries/dataTables.bootstrap4.js`), which it missed.
- **`amd/src/fbmain.js` carries the GPL boilerplate**, with its bundle's source map rebuilt.
- **The README documents** every table, what it keeps and what removes it, the settings, the
  capabilities, the paid content types and every external service, and how translations work for this
  fork.
- New tests: `marketplace_readiness_test` (the fleet's file checks, with the stylesheet's inherited
  unscoped selectors held by a list that can only shrink), `package_files_test` and
  `privacy_external_locations_test`.

### Security
- **The report sends a learner's email address only to a viewer who may read it.** Every row used to
  carry it, because core's picture fields include it, whatever the report's columns and the viewer's
  capabilities. A row now keeps it only when email is one of the report fields or an identity field the
  viewer may see (`showuseridentity`, read under `moodle/site:viewuseridentity`); otherwise the
  client-side rows omit it and the server-side page sends `null`. The picture is still drawn on the
  server from the address (a Gravatar URL carries only its hash, as core's own pictures do), and the
  server-side search matches email under the same condition, so `recordsFiltered` cannot confirm a
  hidden address. The rule is `report_rows::email_shown()`; mod_flexbook's client-side report applies
  the same one.

### Changed
- **The report's server-side classes serve mod_flexbook too** (version `2026102100`). `report_page`,
  `report_rows` and `report_export` take a module descriptor, `classes/local/report_module.php`, that
  carries every fact the two modules do not share: the instance and completion tables, which id keys the
  completion rows (the instance id here, the course module id in mod_flexbook), the id each module's report
  services take, its report fields setting, its strings, its util class and its export page. Without one
  they describe this module, so its report behaves as before. The two web services expose their access-free
  halves (`respond()`, `parameters()`, `require_window()`) for mod_flexbook's own services, and the
  tab-bound export reads the chunk service and the id it takes from the export form
  (`data-chunkservice`, `data-chunkidparam`, `data-chunkid`) instead of naming this module's.
- **The interaction editor and the player load their data and content types alongside the video player**
  (version `2026101904`). Both used to wait for the video player to report ready (about 3.5 s for a
  YouTube video) before asking for the interactions, and the editor then required and initialised every
  enabled content type, used or not. Now `interactions.php` prints the interactions and the content types
  into the page, exactly what `get_items` and `get_all_contenttypes` return to the same user behind the
  same `:view` check (`classes/local/editor_initial_data.php`), with the ajax actions as the fallback; the
  editor reads them at init, requires only the modules of the types the activity uses, and lists the
  interactions from the start and end the server stored while the player loads. Renderers are still
  constructed with the player, start, end and duration it settles, once it is ready, which is also when
  the timeline is drawn and the list becomes clickable; any other type's module is required on first use
  (adding one, an import, a paste). The learner player starts its data (inline, or the three ajax
  requests) at init and requires the modules of the types in use at once; the renderers are still
  constructed and initialised after the player is ready.
- **Content types can start work before the player is ready.** A type whose class defines
  `static prefetch(context)` has it called by the learner player right after its module loads, with the
  instance, course module, course, user and context ids, a copy of the interactions and the edit, preview
  and editor flags. Optional, fire and forget, must not touch the player; the contract is in
  `amd/src/type/base.js`. `local_ivanalytics` uses it to start its `get_last` request.
- **The report table's search follows the learner search of local_ivanalytics** (version `2026101903`).
  It ignores case and accents in both modes: "joao" finds "João". In the browser the cell data and the
  typed term are folded with the same NFD normalisation; on the server the global search (first name,
  last name, full name, email) and the text filters of the columns and profile fields use `unaccent()` on
  PostgreSQL when the extension exists, and the collation of MariaDB and MySQL otherwise. The extension is
  created by the install and upgrade steps (`classes/local/search_sql.php`, the technique of local_aise);
  a database account that cannot create extensions keeps PostgreSQL accent-sensitive, still
  case-insensitive. One character applies no search in either mode, the loading state shows on the key
  in server mode, and the request waits 300 ms (was 400) after the last key.

### Added
- **Very large reports page on the server instead of being refused** (version `2026101901`). Up to
  `reportmaxlearners` learners (default now 10,000, was 25,000) the report table loads every row in the
  browser as before; above it, the table runs DataTables' server-side processing against a new web
  service, `mod_interactivevideo_get_report_page` (read-only session, `viewreport`, the report's group
  rule), one page of at most 100 rows at a time, so "All participants" and every group stay in the menu
  whatever their size. The server sorts by name (the default in that mode), first or last name, the report
  fields that are user columns, start and completion time, percentage and XP, through an allowlist;
  searches first name, last name, full name and email; applies the filter region's and the column
  headers' filters, the outcome column's included; counts the footer's figures and the outcome summary
  over the filtered learners; and offers select filters the values the population holds, up to 100. A
  page past the middle runs in reverse order, so the last page costs what the first does. The selection
  for bulk delete survives paging (still at most 20 rows), every reset, delete or XP change reloads the
  page, the completion detail's previous and next continue across pages, and every request shows a
  loading indicator at once. Interaction columns do not sort or filter on the server. A content type's
  report (`displayReportView`) is handed every row of a population within the limit, or, above it, only
  when the type declares `static get reportScope() { return 'server'; }`; otherwise the viewer is asked
  for a group of up to the limit. In the browser, interaction columns now sort by the learner's
  percentage, XP or completion on that interaction rather than by the cell's markup, and the copy button
  is back (it copies the rows in the browser; it is not offered in server mode). `reportexportsyncmax`
  now defaults to 25,000 (was 50,000). Sites keep the values they saved for both settings.
- **Very large reports are guarded, and the report exports on the server** (version `2026101900`). The
  report table loads every learner in one request, which at 200,000 learners needed 623 MB of PHP heap
  and died under `memory_limit` 512M. A new setting, `reportmaxlearners` (default 25,000, 0 for no
  limit), bounds it: `get_report_data_by_group` counts the population first and refuses a larger one
  with a localised message, the report page then hides "All participants" and opens on the first
  group the viewer may choose, and `get_logs_by_userids` refuses a longer id list rather than cutting
  it. The copy, CSV and Excel buttons, which exported only the rows in the browser, are replaced by an
  export built on the server from the whole population (CSV or Excel), in keyset chunks of 5,000
  rows: up to `reportexportsyncmax` learners (default 50,000) it downloads at once, and above that an
  ad hoc task writes the file, checks the requester's access again when it runs, and notifies them
  (new message provider); the file is served only to that requester while they hold `viewreport` and
  may still read its group, and deleted after a day by a new scheduled task. Header cells are neutralised
  against spreadsheet formulas, which core's writers do for the data cells only. An interaction's cell is the text of the stored
  `reportView`, which can be less than what the content type's JavaScript shows in the table.
  `mod_flexbook`'s report keeps its own buttons.

### Fixed
- **Report cells show the markup a content type stores instead of its tags** (version `2026101505`): the
  Analytics column of `local_ivanalytics` printed `<span>2%</span>` as text, because the report escaped
  every `reportView` that is not in the `##` format. Those values are now sanitised (the same allowlist
  the report applies to the whole cell) rather than escaped, in the shared content type renderer and in
  the fallback for a column with no content type module; the `##` segments stay escaped.

### Changed
- **A report export above `reportexportsyncmax` is built in the browser tab that asks for it**
  (version `2026101902`), replacing the background export of `2026101900`. Up to the limit (default
  25,000 learners) the server still streams the file; above it the report page reads the learners from a
  new read-only web service, `mod_interactivevideo_get_report_export_chunk` (`viewreport`, the report's
  group rule, at most 5,000 learners a call, keyed by the last user id), shows "Preparing the export: N of
  M learners" with a Cancel button, writes the CSV (with a UTF-8 byte order mark) or XLSX itself and
  downloads it. Nothing is stored on the server, and a closed tab leaves nothing behind; the service
  releases the session at once, so other tabs keep working while the export runs. Every export click now
  disables the buttons and shows progress immediately, and the file streamed by the server is fetched in
  the page rather than posted, so the buttons come back when it has downloaded. Before building an XLSX
  or CSV large enough to need a lot of memory in the browser (estimated from the learners and columns;
  about 520 MB for an XLSX of 200,000 learners and 15 columns, measured), the page warns and asks to go
  on. Header and data cells reach the browser already neutralised against spreadsheet formulas. Removed
  with the background path: the `export_report` ad hoc task, the `cleanup_report_exports` scheduled task,
  the report export notification (message provider), the `reportexport` file area and its privacy
  declarations; the upgrade deletes the files that area still holds and the exports still waiting for
  cron. `report_export.php` now refuses a population above the limit.
- **The report's data request sends the participant pictures' fields instead of their markup** (version
  `2026101507`): `get_report_data_by_group` rendered core's user picture twice for every learner of the
  course (`picture` and `pictureonly`), which was four fifths of the request. A row now carries
  `pictureurl` (only when core draws an image), `initials` (otherwise), `picturedefault` and, when it
  differs from `fullname`, `picturename`; the user's context id comes with the row, so a learner with a
  picture costs no query. The report's JavaScript (`mod_interactivevideo/report_picture`) draws the same
  two strings core rendered before anything reads the rows, so content types still find `picture` and
  `pictureonly` in what `displayReportView()` receives. The one difference is deliberate: a name is
  escaped in the text beside the picture, where core prints it raw. Measured on 5.3 with 10,000
  learners, warm, from the CLI: the action's PHP time fell from 3.3 s to 0.9 s and its response from
  9.7 MB to 5.3 MB; drawing the pictures in the browser takes about 15 ms.
- **The report's pictures load lazily, and a content type's report view learns the group** (version
  `2026101506`): the participant pictures in the report table carry `loading="lazy"`, and
  `displayReportView()` receives the report's group as a fifth argument, which `local_ivanalytics`
  uses to aggregate its report on the server instead of being handed every learner id. Content types
  that ignore the argument are unaffected.
- **Teachers are warned about what the learner reset erases** (version `2026101504`): the activity form now says,
  under the behaviour options, that "Allow deleting own progress data" also erases the results recorded by
  server-graded quizzes and questions (attempts, scores, points, completion) and lets the learner answer them
  again regardless of the retry settings. The behaviour itself is unchanged.
- **The grunt cap is 27** (version `2026101503`): the one eslint warning in this fork's own code, a
  `space-before-function-paren` in `amd/src/fbmain.js`, is fixed and its build regenerated; the 27 left
  are upstream's.
- **CI runs the fleet's reusable workflow** (`.github/workflows/ci.yml`, one job per supported Moodle
  branch, 4.5 and 5.3) in place of upstream's `gha.yml`, whose `mariadb:11` service no longer started
  and which ran every push twice. Unfilled placeholder docblocks in templates, `manage.php`, the two backup/restore step
  files and three AMD sources now carry real descriptions (the workflow's leftover gate fails on that
  word); the three AMD builds are regenerated (version `2026101502`). The workflow is the uaiblaine fork
  of MAH's, whose leftover gate skips the third-party code declared in `thirdpartylibs.xml`, and the repo
  now ships `COPYING.txt` for the completeness gate.

### Added
- **Server-graded interactions** (version `2026101500`). A content type can now keep fields of its
  interactions away from learners and grade them on the server. Its `learner_item()` decides what of
  each interaction a viewer without `mod/interactivevideo:edit` receives, on the player's inline
  payload, the `get_items` request and the arguments its `get_content()` is rendered with; editors
  still receive the whole interaction. A type that declares `$servergraded` has every completion
  save from the browser refused, marking done and un-marking alike, and records completions through
  `interactivevideo_util::record_graded_completion()`, which writes the completion, the XP (clamped
  to the interaction's), the log row, the grade, the outcomes and the completion state exactly as a
  save does; with `$replace` a retake's lower result replaces the previous one in the same write. No
  bundled type uses either yet. Developer contract: `docs/server-graded-items.md`.

### Changed
- **A learner no longer receives interactions whose content type is not enabled.** The player
  discarded them already; the payloads now leave them out instead of sending them whole.
- **Importing interactions needs the edit capability on the source activity too.** Import copies
  every field of an interaction, so an author of one activity who is only a learner in another can
  no longer copy its interactions out.
- **The browser can no longer write a log row or a recording for a server-graded interaction, or for
  one whose content type is not enabled**; nor save its completion. The content type's grader writes
  them.

### Fixed
- **The completion repair merges duplicate rows without losing what either row held** (version
  `2026101401`). A learner with two completion rows for one activity keeps "watched to the end"
  when only the removed row had it (the earliest instant survives), gets a completion instant when
  the merged progress meets the activity's threshold, and keeps, for an interaction both rows
  record, the detail showing more progress (the later finished attempt, else the higher watched
  percentage, else the higher XP). After the merge the grade is written from the merged XP, the
  outcomes are rated and activity completion is re-derived, so an activity the merged progress
  completes is marked complete. The resume point is the surviving row's, or the removed row's when
  the survivor has none.
- **The scheduled completion repair reads only what changed.** Each run looks at learners with
  activity since the last completed run (less a day), reads the log and completion tables in
  windows of 1000 rows by (time, id), stops after 15 minutes or 500 windows and resumes where it
  stopped, also after a crash, since the position is saved after every window; a full sweep still
  runs weekly. Learners whose repair failed or was skipped are retried first by the next runs (up to
  five times, at most 500 learners). The grade, outcomes and completion state are updated after a
  repair as after a merge, outside the learner's lock. Two indexes support it,
  `interactivevideo_log (timemodified, id)` and `interactivevideo_completion (timecreated, id)`:
  **the upgrade builds them on what can be large tables, and PostgreSQL blocks writes to a table
  while an index is created on it, so run this upgrade in a maintenance window.** The CLI script
  gains `--instanceid` (the correct name of `--cmid`, which stays as an alias), `--courseid`,
  `--since`, `--full` and `--time-limit`, and by default is incremental too.
- **One learner whose repair fails no longer stops the scheduled repair for everyone after them.**
  The failure is reported as `[FAIL]`, counted, and the run carries on; the task and the CLI script
  print the count.
- **A learner with two log rows for one interaction no longer hits a database warning.** The repair
  keeps every log, and the save, resume and recording paths read and update the most recently
  written one.
- **Exported report cells can no longer run as spreadsheet formulas.** In the CSV and Excel exports
  of the report and of the course activity list, and in what their copy buttons put on the
  clipboard, a cell starting with `=`, `+`, `-`, `@` (after any leading spaces), a tab or a carriage
  return is prefixed with a single quote. Plain numbers and the table on screen are unchanged.
- **The delete icon in a report cell sits in the cell's corner again**, for content types that mark
  it with the new `iv-report-cell-action` class and, on the Flexbook report too, for those still
  drawing the plain trash icon. It is now a link a keyboard can reach: focusing it shows it, and on
  touch screens it is always shown.
- **The activity report cleans what each content type draws into it** (version `2026101300`). A
  report cell is built by the interaction's content type from a summary the learner's own browser
  stored, and several content types outside this plugin put that summary into the page as it came.
  The report now passes every cell through one allowlist before it is shown or exported: the
  spans, icons, badges, emoji images and tooltips the content types draw survive; scripts, frames,
  event handlers, styles, foreign images and script links do not.
- **The report respects separate groups.** The group shown, and the one the data request asks for,
  are now checked against the activity's group mode: a teacher without "Access all groups" sees
  only their own groups and can no longer ask for everyone, and a group of another course is
  refused.
- **`preview=1` in the address only previews for staff.** A learner adding it skipped the view
  log entry, view completion and the saving of their progress. It counts for holders of the edit
  or report capability on the activity or the manage capability in the course, which keeps the
  manage page's poster modal and the report iframe of local_ivreaction working.
- **The report also drops title and popover markup, and layout classes, from cell content.**
  Tooltip and popover text is cleaned whatever spelling of the HTML flag the cell uses, and class
  tokens that position, size or stack an element (`position-*`, `fixed-*`, `z-*`, `vh-*`,
  `modal*`, `stretched-link`, ...) are removed so a learner's cell cannot cover the report.
- **A content bank upload that is refused no longer leaves an item behind.** The access and upload
  checks run before the file is imported from the draft area, not after.
- **Restoring on the same site keeps a content bank link only if the restoring user may use the
  item**, with the same access and visibility rules as the interaction editor.
- **The interactions editor no longer breaks when the video file is missing**; it shows the same
  "no video" notice as the activity page.
- **Restoring a course no longer stops on interactive video data it cannot place.** A completed
  interaction without its completion detail, a content bank item stored outside the course, a
  content bank item the backup does not carry (its interaction keeps no link to another site's or
  course's content), and authors that cannot be matched (the restoring user, or the original author
  on the same site, as core's content bank restore does).
- **A data export now includes the learner's files** for each interaction answer, with the links in
  the exported text pointing at them, and the privacy declaration lists every stored column,
  including where the learner last stopped watching.
- **A content bank interaction can only use content the course can reach**: the course's own bank
  or the category's or site's above it, and only content the author may view. Content bank names
  and icons in the picker are escaped.
- **The course's interactive video list no longer carries the interactions** of activities the
  viewer cannot edit.

### Changed
- **Screen-reader-only text uses Bootstrap 5's `visually-hidden` alone** (version `2026101501`).
  The player, the activity cards, the manage list and the content bank picker rendered
  Bootstrap 4's `sr-only` 27 times, and Moodle 5.x's Behat SCSS deprecation check fails any page
  that renders it, which blocked the JavaScript Behat suites of plugins that show these pages.
  Moodle 4.5 has no `visually-hidden`, so on 4.5 only a `before_http_headers` callback adds the
  body class `mod-interactivevideo-bs4` and `styles.css` defines the class under it.
  `tests/bootstrap_compat_test.php` fails if `sr-only` comes back in the templates or the
  JavaScript sources, or if the polyfill or its hook registration goes.
- **The plugins catalog no longer holds the admin's session while it fetches** (version
  `2026101402`). `mod_interactivevideo_get_plugins_catalog` is declared `readonlysession`, the
  second of the plugin's two read services after the interaction render, so on a site with
  `$CFG->enable_read_only_sessions` the admin's other pages no longer wait behind a cold or
  refreshed catalog, which is fetched from GitHub for up to fifteen seconds. Nothing changes while
  the setting is off, which is the default. `tests/external/readonly_session_test.php` fails if
  either read changes `$SESSION`, and four mutation gates hold it.
- **Moodle 5.3 is supported** (`$plugin->supported = [405, 503]`, version `2026100102`): the PHPUnit
  suite (387 tests) passes on MOODLE_503_STABLE with PHP 8.4 and PostgreSQL, and the CI workflow
  gains two 5.3 legs (PostgreSQL 17 and MariaDB 11 services, which 5.3 requires).

### Added
- **Development, staging and intranet sites need no activation:** paid content types work without
  a licence activation when the site URL is not reachable from the internet, following the rule
  site builders such as Bricks apply to their licences: `localhost`, loopback and private
  addresses, the `.localhost`, `.local`, `.test` and `.wip` domains, the intranet domains
  `.intranet`, `.internal`, `.private`, `.corp`, `.home` and `.lan`, a bare hostname, and the
  `dev.`, `staging.` and `test.` subdomain prefixes. Nothing to configure: the decision is taken
  from `$CFG->wwwroot`. The content types list shows "Development site" instead of an activation
  badge, and the plugin settings page says so. A public site is unchanged.

### Changed
- **The plugin's primary colour follows the site's.** `--ivprimary` was the literal `#0f6cbf`,
  so on a site with its own brand colour every control this plugin paints with it stayed in
  another blue. It now reads Bootstrap 5's `--bs-primary` on Moodle 5.x, Bootstrap 4's
  `--primary` on 4.5, and falls back to the old literal where neither exists; the light tint
  `--ivprimaryalt` follows through `--bs-primary-bg-subtle` on 5.x. A stock Boost site sees no
  difference, because those tokens hold the same blue there.
- **Recordings from H5P content are kept for signed-in learners only.** Upstream 2.2 stores a
  spoken answer as a file of the learner's log for the interaction. Here the upload takes the
  activity from the interaction rather than from the request, needs the learner to be able to
  enter the activity, and creates the log under the same lock as a progress save, tied to the
  learner's attempt, so the save that follows updates that row instead of adding a second one. A
  guest gets an error instead: every guest is the same account, so a guest's log row and its
  recordings would be shared by all of them.
- **Peer review copies go with the learner's log.** When `local_ivpeerwork` is installed, the copies
  it keeps of a learner's files are removed on every path that removes the log itself: deleting an
  interaction, deleting progress, un-marking an interaction, a course reset and a privacy erasure.
  Upstream 2.2 removes them on some of those paths only.

### Fixed
- **The resume position is recorded on every leave that moved it, not only the first.** Upstream
  2.0.2 saves it synchronously when the tab is hidden or the page unloads, behind a once-only latch
  meant to stop the two unload events from sending it twice — a latch it never cleared, so after the
  first hidden tab every later leave was skipped: a learner who looked away once lost the position on
  close, and so did one who let the video play on in a hidden tab and closed it from there. The latch
  is gone; a leave is skipped only when it repeats the point already stored (which is what the second
  unload event does) or when there is no completion row to store it in (a guest or a preview).
- The close button of the content-types admin modal asked core for the string id `close`,
  which core does not define, so its accessible label rendered as a raw placeholder. The key
  for a close button is `closebuttontitle`.
- **Core's edit-mode switch is no longer restyled as a plugin checkbox.** The checkbox and radio
  skinning exempted the Bootstrap 4 switch (`.custom-control-input`) and anything carrying
  `role="switch"`, but on Moodle 5.x core renders its navbar edit-mode switch as a plain
  `.form-switch > input.form-check-input[type="checkbox"]` with neither marker. It therefore lost
  its pill shape and border, was overdrawn with the plugin's own checkbox glyph and sat 3px low,
  on every page carrying the `path-mod-interactivevideo` body class. The four rules responsible
  now exclude Bootstrap 5 switches, so core's own appearance — theme palette included — applies
  untouched. Moodle 4.5 is unaffected: its switch was already exempt.
- **The site navbar keeps the theme's colour.** The plugin repaints Bootstrap's `bg-primary`
  utility with its own blue on every page carrying the `path-mod-interactivevideo` body class,
  and Boost Union paints a coloured navbar with exactly that utility - so the navbar of an
  Interactive Video page (and of a Flexbook page, which borrows the class) came out in the
  plugin's `#0f6cbf` instead of the site's primary colour, on Boost Union's own "colored"
  navbar settings and on the institutional theme's navy alike. The repaint now excludes `.navbar`;
  everything else it colours is unchanged.

## [2.5.1] - 2026-12-10
### Added
- Editor: Ctrl/Cmd + click on an interaction in the list selects it, switching bulk editing on if it is off. It no longer opens or plays the interaction.

### Fixed
- Editor: keyboard shortcuts stopped working after clicking the video, a button or a checkbox, until you clicked an empty area.
- Editor: after copying interactions, reopening the editor of the same activity left the keyboard shortcuts, Paste and the clean-up after deleting interactions not working.
- Opened interactions at the bottom, in the drawer or over the video showed a stray browser focus line, cut off by their container. Keyboard focus now shows a ring inside the interaction that follows its rounded corners.
- Showing an interaction below the video could make the video wider, so it ran under the floating toolbar or past the page edge. The video now only narrows to the interaction's width, and the interaction keeps clear of the toolbar too.
- Editor: copied interactions stayed stored after Paste, so Paste stayed on and pasted them again. Pasting now clears them and turns Paste off, in other open editor tabs too.
- Editor: uploading or pasting interactions said they were imported even when every one was skipped, because its type is not enabled on the site or the video already has the one allowed. The editor now says nothing was imported when that happens, and names the skipped interactions and why.

### Security
- Editor requests are tied to the activity they were authorised for. Getting, copying, quick-editing and deleting interactions, their logs, the XP override and the report only reach records of that activity, and groups of its course. Copying needs the edit capability; listing another activity's interactions (the Import dialog) needs it in that activity.
- The interaction form and Upload take the activity, course and context from the page, so they can no longer save into, or overwrite an interaction of, another activity.
- Import and Paste copy the stored originals, need edit rights in the activity they come from, and keep only the title and timestamp from the request.
- Course defaults are saved and deleted for the course of the page only; the Import dialog lists the current user's courses, and only activities of courses they can edit.

### Interaction types
Released alongside 2.5.1. Update these too.

- **Skip Segment 1.2.1** (`ivplugin_skipsegment`, 2026121000), security: adding a skip segment saves into the activity of the page only. The activity, course and context come from the server, and only the start, end and completion setting from the request.
- **Annotations 1.8.1** (`local_ivannotation`, 2026120900), security: adding an annotation canvas needs `mod/interactivevideo:edit` in the activity. Before, any logged-in user could add one to any activity and set any of its fields.
- **Playlist 1.6.1** (`local_ivplaylist`, 2026121000), security: adding a playlist needs `mod/interactivevideo:edit` in the activity. The item's fields are set on the server.
- **Analytics 1.4.2** (`local_ivanalytics`, 2026121001), security:
  - Adding an analytics item needs `mod/interactivevideo:edit` in the activity.
  - Viewing progress is saved for the current user and activity only.
  - Reading another user's latest progress needs `mod/interactivevideo:viewreport`.
- **Form 1.7.2** (`local_ivform`, 2026121002), security: downloading submission files needs access to the activity. Another user's submission needs `mod/interactivevideo:viewreport`. Folder and zip names are cleaned.
- **PDF viewer 1.5.1** (`local_ivpdfviewer`, 2026121000), fixed: editing a PDF viewer opens with its stored PDF and audio files, so saving no longer fails with "Required" unless the PDF is uploaded again. Also in Flexbook.
- **Audio track 1.2.1** (`local_ivaudiotrack`, 2026121000), **Quiz 1.3.1** (`local_ivquiz`, 2026121000) and **Video track 1.4.1** (`local_ivvideotrack`, 20261210000), fixed:
  - Saving one of these went through the user's draft area 0. Its files stayed there and were copied onto the next Audio track, Quiz or Video track saved within about 4 days.
  - Each save now uses its own empty draft area, so an item keeps exactly the files its content links to. The Quiz fix also covers Flexbook.
  - Items saved before this update may still hold extra files that nothing displays.

## [2.5] - 2026-11-27
### Added
- New appearance setting: Video watermark. Shows text over the video in a corner, in the format `text|color|opacity|size%|position`. The text scales with the video width, stays on the picture when the video is letterboxed (including fullscreen), lets clicks through, and can include the viewer's details with {fullname}, {firstname}, {lastname}, {username}, {email} and {idnumber}.
- New `getPoster(url)` method on every provider player (all except HTML5 video). It returns the video's poster URL without building a player, so embeds outside the activity (filter_iv) can show a poster before the video loads. Most providers answer through oEmbed or their API; Kinescope and Viostream read the image from the video page, and private SproutVideo videos read it from their embed page.
- New `mod_interactivevideo/player/poster` module with the shared lookups: `fetchThumbnail()` (oEmbed thumbnail), `fetchPage()` (a provider page fetched through Moodle) and `fetchPageImage()` (the page's preview image).
- Bunny Stream and Rutube: playback speed control. A speed picked in the provider's own menu is kept in sync.
- Rutube, Vidyard and Wistia: the captions menu lists the video's caption tracks, and picking one (or none) switches the player's captions.
- Course format support: mTube LI (`format_mtubeli`), alongside mTube.

### Changed
- Interaction forms show the Learning outcomes section only when the activity has outcomes attached.
- Provider metadata fetched through Moodle (`get_from_url`) is cached for an hour in the new `iv_provider_responses` cache, so videos embedded outside the activity are not refetched for every viewer. Failed fetches are not cached.
- Players embedded outside an Interactive Video activity (for example in a page or forum post) can fetch provider metadata and VdoCipher playback details for anyone who can access the course.
- `videos.sproutvideo.com` is on the list of provider hosts Moodle may fetch from.
- PeerTube reads the aspect ratio from the video's API answer (also for HLS-only videos) instead of downloading the video's metadata.
- The search box in the interaction type picker is focused and selected once the dialog has opened.
- Activity cards on the course page lift slightly on hover instead of zooming.

### Fixed
- Inline Interactive Videos appear in the course overview table again, also when the course format shows a course index.
- Bunny Stream: `iframe.mediadelivery.net` and `player.mediadelivery.net` watch, embed and play links are recognised in the activity form and by the plugin's link-type detection. The video no longer autoplays before the player reports ready.
- Panopto: links where `id` is not the first parameter, e.g. `?start=5&id=...`, are recognised.
- Vimeo: channel, group, showcase and unlisted links resolve to the right video, and the player works on pages without the activity's video wrapper (e.g. filter_iv embeds).
- Vidyard and Rutube: caption tracks that share a language can be told apart. Rutube keeps the chosen track when the player applies its own remembered one.
- PeerTube: the video's real aspect ratio is known before the player is ready, so the activity sizes the video correctly.
- SoundCloud and Spotify: several players can share a page; each finds its own iframe.
- DynTube: the video no longer starts playing on load just to read its duration.
- The side panel stays above Moodle's sticky footer.

## [2.4] - 2026-11-10
### Added
- New appearance setting: Show start screen only, open video on play. Outside distraction-free mode, the activity page shows the start screen in a 16:9 frame without loading the video. Play opens the video in a full-viewport popup, and the view is recorded when the popup opens.
- Design system for side panels: colour and size tokens, `iv-panel-*` components and the `mod_interactivevideo/sidepanel_head` template, documented in `docs/design-system.md`. Works with Bootstrap 4 and 5, light, dark and distraction-free modes.

### Changed
- Sound effects are short tones generated in the browser by the new `mod_interactivevideo/sound` module, replacing the alarm, points-awarded and pop audio files. Marking an interaction as not done plays its own sound. The content bank uses the same module.
- Icons and toolbar buttons no longer spin on hover.

### Fixed
- Closing the "Launch in popup" player no longer throws an error when it was opened from the activity name link.
- Dark mode: the user name next to the user picture in the activity header is white.
- Dark mode (Bootstrap 5): the highlighted and deleted rows in the interactions list have dark-mode colours.
- Distraction-free mode on large screens: the video no longer runs under the toolbar buttons when the window is tall for its width. The controller keeps the full width.
- The Cancel button in the Import contents dialog closes it.
- Interactive Video's and Flexbook's styles for buttons, form fields, checkboxes, badges, headings, lists,
  dropdowns and background colours no longer reach Moodle's own page chrome (navbar, drawers, message
  drawer, notifications, footer). They now apply only to the activity's content and its dialogs.
- Side panel segmented controls: an icon and its count or label sit on one centre line.

## [2.3.0] - 2026-10-26
### Added
- New behavior setting: Disable right-clicking and devTools detection to safeguard the video.
- New setting on Richtext interaction type: Upload an audio file to accompany the text.

## [2.2.0] - 2026-10-01
### Added
- **Moodle 5.3 compatibility:** The plugin now supports Moodle 5.3 including BS5's dark mode. The plugin is now compatible with Moodle 5.3's new external plugins API.

## [2.1.0] - 2026-09-22

### Added
- **Outcome links survive copying safely:** An interaction copied or imported into a course
  keeps only the outcome links that course can honour, so a pack from another site cannot
  attach an interaction to an unrelated outcome. Backup and restore continue to remap links
  properly. Attaching an outcome to an activity now queues a rating pass, so learners who
  already have progress are rated without having to attempt the activity again.
- **Outcomes on the report:** A third setting adds an outcome column to the report, showing
  how many of the activity's outcomes each learner has been rated on. Selecting the column
  heading opens a summary of how the learners currently in the table are spread across each
  outcome's scale, and selecting a cell shows that learner's rating on every outcome with
  their result on each interaction feeding it. Both modals name the interactions each
  outcome is rated from. The heading also filters the table by rated or unrated, and the
  footer gives the share of learners rated. Outcome short names are shown in brackets
  throughout. The column costs one extra query for the whole report, whatever the
  number of learners.
- **Outcomes on the start and end screens:** Two new activity settings, in the Outcomes
  section of the activity form, list the outcomes attached to the activity and the learner's
  current rating on each. Where the description (start screen) or the end screen text is
  shown, the list follows it; otherwise the screen shows the list on its own. The list is
  redrawn as the learner completes interactions, so the end screen reflects what they just
  earned.
- **Outcome rating from interactions:** When the site has outcomes enabled, every scored
  interaction form gains an "Outcomes" section listing the outcomes attached to the activity.
  Tick one to rate it from the interaction, either from the learner's score through per-level
  percentage thresholds or as a fixed level awarded on completion (for interactions that only
  track completion). Several interactions may feed one outcome; their levels are averaged,
  weighted by XP. Ratings are written to the outcome grade items whenever progress is saved,
  overridden or deleted, so teachers no longer rate outcomes by hand. Editing a mapping queues
  an ad hoc task (`rate_outcomes`) that re-rates everyone with existing progress. Mappings
  survive backup and restore, and course reset clears the ratings with the completion data.
  The score used is the learner's share of the interaction's XP (the detail's `percent`),
  so an H5P needs "Award partial points" on to be rated from its actual result; without it,
  completing counts as 100 %, as it does for XP.

## [2.0.3] - 2026-09-21

### Added
- **VdoCipher watermark:** New site setting "VdoCipher watermark statement" under Provider APIs.
  The statement is sent as the `annotate` field of every OTP request, so VdoCipher burns the
  viewer's name, email, username, id, address or the date into playback. Same syntax and
  placeholders as the official filter_vdocipher plugin, so one statement serves both.

### Updated
- **VdoCipher playback authorisation:** The OTP is now minted for the viewer on every player load,
  from the same `ajax.php` action the edit form already used, instead of once at authoring time.
  The OTP that used to be stored in the activity URL with a 30 year lifetime is no longer written
  or read, and the TTL is now one hour. Existing activities keep working: the stored dashboard URL
  is all the player needs.

### Fixed
- Use `core_external\*` web service classes (with Moodle 4.0/4.1 aliases) to clear deprecation debugging on Moodle 4.2+.
- Fixed report page crash when disabled or unknown types still appear in allitems; keep prop JSON-parseable.

## [2.0.0] - 2026-09-01

### Added
- **Mux:** New video source driven by the Mux Player web component, so playback keeps Mux Data
  analytics, DRM, signed thumbnails/storyboards, rendition limits and the generated poster image.
  Paste the watch URL (`https://player.mux.com/{playbackId}`); raw HLS links are unchanged.
- **Gumlet:** New video source driven through Gumlet's own player.js fork, which adds playback
  rate control on top of the base Player.js spec. Paste the embed URL
  (`https://play.gumlet.io/embed/{assetId}`) or the watch URL
  (`https://gumlet.tv/watch/{id}`).
- **Spotlightr:** New video source. Paste the account watch URL
  (`https://{account}.cdn.spotlightr.com/watch/{id}`).
- **Additional provider hosts:** Site administration setting for extra hostnames the plugin may
  fetch video metadata from (one per line, `*.` prefix for subdomains). Needed for self-hosted
  providers on a custom domain, such as a Panopto server that is not on panopto.com or panopto.eu.
- **Grade sync:** When grading is switched on, existing XP is written to the gradebook in the
  background. When the grade maximum changes, existing grades are rescaled to keep each learner's
  percentage. Adding or removing interactions still leaves grades alone until the learner next
  attempts the activity.
- **License re-enforcement:** License activation is now required to continue using the paid interaction types. Existing interactions created using the paid interaction types will be gracefully excluded (not removed) until the activation is confirmed.

### Updated
- **Pause on tab inactive:** this option now also protects playback position, which means users cannot seek the video from outside the Interactive Video tab.
- **Partial-credit XP:** earned XP is stored as a decimal, so a scored interaction that awards
  a fraction of its maximum is no longer rounded to an integer.
- **Progress, completion and grade:** XP, completion percentage, completion state and the
  gradebook grade are computed on the server from reachable interactions, not from values the
  player posts. Manual/view interactions always award their configured XP; scored interactions
  are clamped to that maximum. Completion and the activity card use the same reachable-item
  rule (enabled types, start/end window, skip segments), so the three can no longer disagree.
- **Inline activity card:** cards were styled strictly with .path-course-view, which means the visual broke when the cards were added elsewhere like site home. Now, card style no longer binds with .path-course-view.
- **Paid content type activation:** license-server calls use Moodle's HTTP client with short
  timeouts. A failed background repair is not retried on every admin page load; an explicit
  activate/deactivate still contacts the server immediately.
- **Grade scale:** Removed unsupported "Scale" grade type.

### Fixed
- **Video metadata fetches** no longer retrieve arbitrary URLs. Only supported provider hosts
  (plus any extra hosts the administrator has listed) are requested, through Moodle's HTTP
  client and site egress policy. The same constraint applies to iframe oEmbed lookups.
- **Progress and reports:** a learner can only read or write their own progress. Acting on
  another user requires the matching report capability. The instance in the request must be
  the activity the capability was checked against.
- **Start and end times:** a learner viewing the activity can still capture the video duration
  into an empty end time, but cannot narrow the window (which would change completion and
  grade for everyone).
- **Delete own progress:** the server now enforces the "allow deleting own progress" setting,
  rather than only hiding the button.
- **Learner submission files** (log attachments and text areas) are served only to the owner
  or to someone who can view the report.
- **Content bank items** are authorised against the context the item actually lives in, so an
  item from another course cannot be loaded by guessing its id.
- **Interaction import** only instantiates classes a content type actually declares.
- **Signed and tokenised direct links** are detected from the URL path, so a query string no
  longer breaks file-type detection. Example: https://myvideo.com/photosynthesis.m3u8?token=xyz321

## [1.9.4] - 2026-08-11
### Fixed
- Videos were paused on start due to recent changed behavior to prevent learners from playing videos outside the video tab.

### Improved
- Removed empty folders that might cause errors on new installs on some Moodle versions.
- Swapped plugin urls to our new shop page.

## [1.9.3] - 2026-08-01
https://buymeacoffee.com/tsmakara/interactive-video-1-9-3
### Added
- **Pro content type activation:** Establish a shared helper to activate/deactivate paid content types. You can use the paid plugins without activation until Interactive video 2.0 (September 2026).

### Improved
- **Content type manager:** A single modal to enable/disable installed content types and explore available content types.

## [1.9.2] - 2026-07-12
### Updated
- **Play guard:** Prevent video from playing using browser or OS media controls when the tab is invisible. **Previous behavior:** when learners switched the Interactive Video tab in the browser to a different tab, the video was paused automatically if the "Pause video when tab is inactive" was checked. Learners could still use the media controls, such as those on Chrome, to play the video in the background. **New behavior:** When the play event is triggered, the player will first check if the tab is active; if not, the video is paused (still contingent upon the "Pause video when tab is inactive" setting). **Require stronger guards?** Check out the Analytics extension. 😉

### Fixed
- **PeerTube:** Addressed PeerTube video's new requirement for non-zero width wrapper when embedded.

## [1.9.1] - 2026-06-25

### Fixed

- **Report — completion cell clicks:** Restored the pre-1.9 click handler on `.completion-detail` cells (removed the `.cursor-pointer` requirement that blocked Form and other interaction types from opening submission/detail modals).
- **Report — completion detail nav:** The modal opens immediately; the Previous/Next user list is built afterward from row data instead of re-rendering every table cell, so large reports feel much faster.
- **Report — completion detail modal layout:** Max-height spacing for the nav bar applies only when the modal is not fullscreen.

## [1.9] - 2026-06-24

### Added

- **Report — completion detail modal:** When you open a learner’s completion cell, the modal now includes a navigation bar with the participant’s photo/name (opens their Moodle profile in a new tab), **Previous / Next** buttons, and a position counter (e.g. 3/12). Previous/Next follows the learners currently shown in the report (respects filters and sorting).
- **Report — XP override:** Teachers with report edit permission can change earned XP for a completed interaction from that navigation bar. Overridden scores are **highlighted in the report table**, the learner’s **row total XP** updates, and the **gradebook grade** for the activity is recalculated.
- **Course manage — Interaction defaults:** New tab on the course Interactive Video manage page lists saved per-interaction-type defaults for the course and lets you delete individual defaults.
- **Flexbook video segments:** On the segment replay screen, learners get a **Next** button (as well as Replay) to continue to the next interaction according to jump settings.
- **Flexbook drag-and-drop:** Rich text and Content bank interactions created by drag-and-drop now use **course-saved interaction defaults** (XP, completion, display options, etc.) when available.

### Fixed

- The **main video** no longer reacts to play, pause, seek, or end events fired by **embedded interaction players** inside the page.
- **Chapters (Flexbook):** Global interactions are excluded when gathering interactions inside a chapter, so chapter boundaries and gradable counts stay correct.
- **Backup & restore:** Placeholder text in interaction items is decoded after restore (e.g. model viewer “go to interaction” links), so internal navigation works again.
- **Content bank (Flexbook):** New items from drag-and-drop respect course defaults for completion settings instead of always forcing completion on.

## [1.8.3] - 2026-06-16

### Added

- Shared `player/oembed` AMD module for server-side oEmbed fetches through `ajax.php`.
- Exported `getVideoType` from `fb_util` for Flexbook video URL detection.

### Fixed

- Require `mod/interactivevideo:view` capability on the `get_from_url` ajax action.
- Flexbook segment replay now seeks to the segment start and pauses correctly after replay.
- Flexbook `interactionclose` replay handler now targets the correct annotation and guards missing event detail.
- Improved video URL regex coverage (YouTube Shorts/Live, Wistia embed domains, Vimeo player URLs, and more).
- HTML5 video type detection no longer leaves stray `<video>` elements and times out after 3 seconds.
- Video info preview creates a temporary wrapper when `#video-info-wrapper` is absent.
- DynTube, SproutVideo, Vimeo, and Wistia players use the shared oEmbed helper.
- Flexbook interaction iframe width in the editor preview.

## [1.8.2] - 2026-06-10

### Fixed

- Interaction item files were saved to `text1`/`text2`/`text3` file areas instead of `itext1`/`itext2`/`itext3`. Item embedded files belong in `itext*` (backup, copy, and delete already used those areas); `text*` file areas are reserved for learner log payloads. Updated compatible interaction plugins: `local_ivggb`, `local_ivh5pupload`, `local_ivquiz`, `local_ivvrtour`, and `ivplugin_richtext` annotation import copy. Re-upload item files that were saved under the old areas if needed.

## [1.8.1+] - 2026-06-08
- Fixed: duplicate `@param` in `quick_edit_field` phpdoc (CI phpdoc check).

## [1.8.1] - 2026-06-08
- Added a fullscreen toggle for popup interactions.
- Improved Flexbook replay screen behaviour and styling.
- Added Ctrl/Cmd + click shortcuts on custom segment fields to reset start (0) and end (full duration) times.
- Improved report modal titles with interaction type icons.
- Fixed Bootstrap 5 modal detection when `window.M` is unavailable.
- Fixed SCORM teardown when deleting completion data.
- Fixed quick-edit content field draft file handling.
- Updated `plugins.json` subplugin versions.

## [1.8] - 2026-05-26
- Improvement to the report page.
- Fixed: player classes returned `totaltime` inconsistently.
- Refactored content types for flexbook compatibility with shared utilities.

## [1.7.6] - 2026-05-20
- Improve report page performance.
- Fix issue with content bank item where saved state was not restored correctly (on 1.7.5).

## [1.7.5] - 2026-05-15

- Standardize event dispatcher for player classes and set node as target element.
- Add iframe and richtext plugins with utility functions and form elements
- Introduced iframe plugin with utility functions for handling iframe URLs and embedding.
- Added helper class for iframe plugin to manage form elements and preview functionality.
- Created SVG icons for iframe and richtext plugins.
- Implemented richtext plugin with editor support and helper functions for form integration.
- Added Mustache template for flexbook add form to handle video URL input and preview.

## [1.7.4] - 2026-04-26

- Fixed an issue with the "content" text editor where images/media with the same name were not saved correctly.
- Integrated with Flexbook.

## [1.7.3] - 2026-04-22

- Fixed an issue where runInteraction is fired twice when preventskipping is enabled.
- Updated ivplugin_chapter, ivplugin_contentbank, and ivplugin_iframe for Flexbook compatibility.

## [1.7.2] - 2026-04-03

https://buymeacoffee.com/tsmakara/interactive-video-1-7-2

## [1.7.1] - 2026-03-18

- Fixed an issue on BunnyStream player where the getDuration method returned 0 (caused by recent changes to their API).
- Added an option to display the video controls on the editor page.

## [1.7] - 2026-03-13

https://buymeacoffee.com/tsmakara/interactive-video-release-1-7-2026031300

## [1.6.2] - 2026-02-22

https://mod-interactive-video.canny.io/changelog/interactive-video-v162

## [1.6.1] - 2026-02-11

https://mod-interactive-video.canny.io/changelog/interactive-video-16-1

## [1.6.0] - 2026-01-18

https://mod-interactive-video.canny.io/changelog/interactive-video-16-1

## [1.5.4] - 2026-01-06

https://mod-interactive-video.canny.io/changelog/interactive-video-154

## [1.5.3] - 2025-12-15

https://mod-interactive-video.canny.io/changelog/interactive-video-153

## [1.5.2] - 2025-11-27

### Updated

- Improved support for SproutVideo, VioStream, and BunnyStream.

## [1.5.1] - 2025-11-02

https://mod-interactive-video.canny.io/changelog/interactive-video-16

## [1.5.0+] - 2025-10-13

### Fixed

- In Moodle 4.3 and lower, the section parameter takes the section number instead of the section id.

## [1.5.0] - 2025-10-12

https://mod-interactive-video.canny.io/changelog/interactive-video-150

## [1.4.5] - 2025-09-29

https://mod-interactive-video.canny.io/changelog/interactive-video-145

## [1.4.4] - 2025-09-18

https://mod-interactive-video.canny.io/changelog/interactive-video-144

## [1.4.3] - 2025-07-16

https://mod-interactive-video.canny.io/changelog/interactive-video-143

## [1.4.2] - 2025-07-12

https://mod-interactive-video.canny.io/changelog/interactive-video-142

## [1.4.1] - 2025-06-29

https://mod-interactive-video.canny.io/changelog/interactive-video-141

## [1.4.0+] - 2025-06-18

## Fixed

- Minor UI fixes
- Issue when duplicate an interactive video activity

## [1.4.0] - 2025-06-15

https://mod-interactive-video.canny.io/changelog/interactive-video-140

## [1.3.2] - 2025-05-28

## Fixed

- Active interaction on the drawer did not show.
- Content bank item popup was not correctly dismissed.
- Minor UI fixes

## Updated

- Add `setCaption` method to all player types.
- UI and performance/memory improvement.

## [1.3.0] - 2025-05-10

https://mod-interactive-video.canny.io/changelog/interactive-video-130

## [1.2.4] - 2025-04-28

- Minor UI improvements
- Installed interaction types can be downloaded directly from GitHub repos.
- New interaction types: Poll and Form

## [1.2.3] - 2025-04-27

https://mod-interactive-video.canny.io/changelog/interactive-video-123

## [1.2.2] - 2025-04-18

https://mod-interactive-video.canny.io/changelog/interactive-video-v122

## [1.2.1] - 2025-04-12

## Added

- Backward support for Moodle 4.0 for the main plugin and all interaction plugins.

## [1.2.0] - 2025-04-11

## Added

- Support for Moodle 5.0 for main plugin and all interaction plugins.
- Bulk-delete interactions from the editor page.
- PDF Viewer: Ability to set specific pages to display in the viewer, and ability to resume from the last viewed page.
- H5P Upload: Ability to set text direction for H5P content (LTR/RTL). It is still up to the H5P content type to support RTL. The H5P Upload interaction plugin supports custom CSS file in the site settings. Administrators can add custom CSS to target RTL mode. For example: [dir=rtl] .h5p-content {margin-right: 1rem;}.

## Fixed

- When Moodle is installed in subdirectory, the stylesheets are not loaded correctly.

## [1.1.6] - 2025-04-03

### Added

- Implemented `State Saving` for H5P contents. The state will be saved in the database and restored when the user reopens the content.
- Chapters can now be locked.
  See more details in https://mod-interactive-video.canny.io/changelog/interactive-video-v116

### Updated

- Dropping usermodified column from interactivevideo_settings table. This column is not used anymore.

## [1.1.5] - 2025-03-30

https://mod-interactive-video.canny.io/changelog/interactive-video-v115

## [1.1.4] - 2025-03-11

### Updated

- Initial support for RTL.
- Generalize advanced field for interactivevideo_items, allowing plugins to add any field to the advanced object.

## [1.1.3] - 2025-03-07

### Fixed

- Content bank item form missed fields for setting actions after passing grade.

## [1.1.2] - 2025-03-01

https://mod-interactive-video.canny.io/changelog/interactive-video-v112

## [1.1.1] - 2025-02-15

### Fixed

- The action menu was hidden on the activity card in Moodle 4.1.
- Update thirdpartylibs.xml

## [1.1.0] - 2025-02-15

https://mod-interactive-video.canny.io/changelog/interactive-video-v11

## [1.0.3] - 2025-01-25

### Fixed

- Player didn't fire `ivplayerReady` event if the browser blocked autoplay.
- Share-moment link included `embed=1` if the link was created from the modal.
- `onPaused` method was not implemented on `beforeunload` event, resulting in the watched time not being saved.

### Updated

- Spotify player sometimes shows the preview version of the music tracks depending on the browser and user login. In this case, the interactions might be cut off. So, when the player is in preview mode, users will now get an error message before the player is destroyed.
- Kill all client-side background processes and event listener if the video is invisible and paused for 30 minutes on view page and 10 minutes on interactions page. If the video already ends, the processes will be killed after 5 minutes of inactivity.
- Get processed data from server only once for each interaction. Processed data will be saved to this.cache object with the annotation id. When the interaction is relaunched in the same session, the cached version will be used; therefore, releasing some burden from the server. This applies to view page only. One interaction page, a new data is fetched everytime the interaction is launched.
- Notify user if the browser blocks autoplay and encourage them to allow it on the current site.
- Kill the interactive video if on Brave browser with autoplay blocked. (We'll re-enable it in the future when Brave browser stops overly blocking the `play` method.)
- Improve ability for other plugins to extend the mod_form and completion conditions/states, and more importantly, make sure removing or disabling the related plugins does not caused any completion issues.
- Improve accuracy in calculting the time spent on interaction. For instance, resume counting when interaction is relaunched and pause counting when interaction is no longer active (e.g. activity closed or video playing).
- Right-click on timestamp on the interaction list to quick-edit the interaction's timestamp. Right-click on the input to set value to the current time.
- Minor accessiblity/UI/UX improvements

### Added

- Two url parameters to control the player appearance: `dm` for dark mode and `df` for distraction-free mode. Example: `https://yourmoodlesite.com/mod/interactivevideo/view.php?id=1&dm=1&df=1`;
- Allow extension plugins to include js methods on the mod_form. To enable this, the plugin must add an element on the mod_form with the class '.requirejs' and the data attribute `data-plugin` value as the amd module name. Example: `<div class="requirejs" data-plugin="local_ivanalytics/main"></div>`. The plugin must implement the method `mform` to add the required js code.
- `convertHMSToSeconds` in the base class to convert HH:MM:SS/MM:SS/SS to seconds.
- Ability to lock the top navigation when watching the video on a modal on the course page.
- `checkautoplay` to pre-check if the browser allows autoplay video on mute. Use `player.allowAutoplay` to check.
- New events: `interactionrefresh` (after the refresh button is clicked), `iv:autoplayBlocked` (as soon as the player method `load` runs.)
- `active` class to `#message` element of the current/visible interaction.

## [1.0.2] - 2025-01-17

### Fixed

- Custom start time for Spotify episode
- Timestamp column width is not respected on Safari.
- `Totaltime` is undefined in some circumstances.
- When the video restarts, the annotation that has `timestamp=starttime` is skipped.
- Individual completion record is not deleted from the report page on Moodle 4.1.
- Rumble's `isPlaying` method always returns true.

### Updated

- Improve error handling: remove/hide elements above the video to show the error screen (e.g. YouTube video no longer available)
- Only get `posterImage` and title when on editing form (`opts.editform`)
- If the video is already paused, do not pause again if not necessary.
- Reset `viewAnno` when the video restarts.
- Increase frequency for Spotify and PeerTube since their time update interval is longer than others.
- PeerTube: use `playbackStatusChange` to check/dispatch the pause state.
- PeerTube: ensure video resets to start time before dispatching `iv:playerReady`.
- Wistia: get annotation data from the database only after the password is validated.

## [1.0.1] - 2025-01-14

### Fixed

- Dailymotion video and SoundCloud audio played from the start after ended.
- iv:playerReady fired twice for Wistia video when password-protected.
- Destroy method didn't work correctly on SoundCloud/Spotify.

### Updated

- Resize player iframe for SoundCloud/Spotify.
- Add player type to body class.
- Add a key icon to the poster image on the card if video is password-protected
- Only auto update the video end time if it is 0 or undefined.

## [1.0] - 2025-01-13 - First Stable

### Added

- Support for Panopto, Spotify, PeerTube, Kinescope, SproutVideo, Rutube, and Rumble (Site admin must select them in the site settings to enable them.)
- Support for different video visibility options including unlisted, private, and password protected (subject to video providers).
- New appearance setting: Square poster image. If your poster image is a square, check this option to display it nicely on the activity card.
- Tutorial video for each interaction type.
- Quality change, fast-forward and rewind buttons on editor timeline.
- Full Privacy API implementation.
- New placeholder columns in interactivevideo_items table: intg1, intg2 and intg3.
- New column in interactivevideo_completion: lastviewed for last watched timestamp.
- New site settings: defaulttheme, disablecustomtime and videosharinginstructions

### Fixed

- Column names "start" and "end" are reserved keywords in mySQL, Oracle, and postgreSQL. Changed to "starttime" and "endtime" respectively.
- Fixed SQL in backup API for postgreSQL support.
- Skipped segment at the end of the video prevents displaying end screen and onEnded event.
- "requiremintime" column not backed up.
- When "enabled video types" setting is set to html5video and videolink, the URL input on the mod_form is hidden.
- Endscreen is not shown on some occassion.
- Interactions repeatedly open if they are put too close to one another (e.g. 0.1s).
- Many minor fixes

### Updated

- Add title attribute to buttons for accessibility improvement
- Use "gradebookroles" for report. Previously, it was set to roleid=5.
- Update query for group report to include only users in "gradebookroles".
- Prevent autoplaying if start screen has content.
- Interaction drawer is removed when video is replayed.
- Save lastviewed time in interactivevideo_completion rather than browser's cache.
- On activity editing form, right-click on start time or end time to set the value to the current video time.
- On activity editing form, when changing the start time or end time, the video will seek to the specified timestamp.
- Update player scripts to ensure video state is updated (e.g. isEnded,isPaused,isPlaying) as quickly as possible.
- Ensure video is paused before launching interaction. Player must return isPaused = true or isPlaying = false;
- Performance/memory improvement on playback.
- Set component=mod_interactivevideo on H5P player to enable H5PIntegration.reportingIsEnabled.
- Change vimeo regex to allow more URL variations such as custom URL (e.g. vimeo.com/{username}/{customtext}).

## [RC0.2] - 2024-11-12

### Added

- Closed caption/subtitle for Vimeo, Dailymotion, and YouTube.
- Set video quality for Vimeo (only works with videos from PRO+).
- Bulk create interactive video activities by drag-n-dropping a CSV file on course page. CSV file must contain at least the videourl column.
- Support for left sidebar if plugin implements it. (hassidebar class to the body)
- New language (PT_BR) contributed by @eduardokraus

### Fixed

- If grade set to 0, update_grade method will create an endless loop until memory runs out.
- Dailymotion autoplay behavior.
- Other bugs fix.

### Update

- When saving progress, only update grade if grademax isn't 0 and gradeinstance exists.
- When video start and end time are incorrect for some reason (e.g. < 0, > duration, start >= end, end == 0), update start and end columns in the interactivevideo table on first access.
- Styling improvements.

## [RC0.1] - 2024-11-01

### First release
