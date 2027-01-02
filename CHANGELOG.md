# Changelog

All notable changes to this project will be documented in this file.
## [Unreleased]

### Fixed (version `2027010103`)
- **A list of videos dropped on a course page creates every activity or none.** A refused list left an empty activity record in the
  course, and one that failed half way left the first activities behind. The course now stays as it was: a teacher whose list is
  refused reads why, and any other failure is a general message. A title longer than 255 characters is shortened. Empty records
  left by earlier failures are not removed.

### Security (version `2027010102`)
- **The report's search no longer reads a learner's text as HTML.** A custom profile field a learner can edit was handed to the
  search as written.
- **A list of videos dropped on a course page is refused to a teacher whose own enrolment is suspended or has ended,** as every
  other staff action already was.

### Fixed (version `2027010102`)
- **Restarting a Rutube video from its end screen works.** The player ignored a move to zero, so the video stayed at its last second.
- A visitor sees the poster of an activity on the front page when the site asks for no login there.
- A section name with `&` is shown as written on the activity's card. It read `&amp;`.
- A refused action, such as clearing a completion the interaction does not let a learner clear, says so in a sentence. It showed
  `error/nopermission`.

### Fixed (version `2027010101`)
- **A Rutube video gets its poster, its title, its duration and its subtitles again.** Rutube's answer grew past the size
  accepted from a provider, so it was refused to everybody. Only what the player reads of it is kept now.
- **A Bunny Stream or Viostream video played outside an activity of its own type is controlled again.** In a flexbook the video
  showed, but the page did not know when it started or ended: its player needs a library only Interactive Video's own pages
  loaded. The player now loads it where it is missing.

### Fixed (version `2027010100`)
- On a phone the import dialogue's list shows each interaction on two lines, so its title and time can be read. They were
  cut off, and two similar titles looked the same. A title that still does not fit ends in an ellipsis.

### Fixed (version `2026122801`)
- The notice on an interaction of a type that is not activated now says to ask a site administrator. It told the teacher to
  activate the type under Content types, a page only an administrator can open.
- In Brazilian Portuguese the time of an interaction is called "Tempo". The previous label was cut off in the import
  dialogue's header.

### Fixed (version `2026122800`)
- **An interaction of an unavailable type no longer empties the import list.** When the chosen activity held a single
  interaction of a type the site does not enable, the import dialogue listed nothing at all, so the others could not be
  imported either. It is now listed with the reason and cannot be chosen, as is one of a paid type that is not activated.
- Going back to "Select..." in the import dialogue's activity field no longer shows an error page.

### Fixed (version `2026122403`)
- Opening the plugins catalog no longer holds the administrator's other pages while GitHub or the license server answers.
- **A paid content type's activation changes one request at a time.** The email and the activation were read and written
  around a call to the license server with nothing held, so an activation being repaired or confirmed in the background
  could come back after an administrator had removed its email, and two pages opened together registered the site twice.
  A change that finds another one under way waits up to fifteen seconds, then asks to save again.

### Fixed (version `2026122402`)
- A slow provider no longer holds the editor's other pages. Listing or importing a video's caption tracks kept the
  person's session locked until the provider answered, on every site without `$CFG->enable_read_only_sessions`, so the
  next page they opened waited too.

### Security (version `2026122401`)
- **Importing a package no longer installs H5P libraries for a teacher who may not install them.** The files of an imported
  package belonged to nobody, which core reads as the site's own, so a content bank item in it could bring any library. They
  belong to the teacher who imports them now, and such a package is refused, as an upload to the content bank is.

### Fixed (version `2026122401`)
- **Lowering the XP of an interaction no longer raises grades.** What learners had earned on it before still counted in
  full against the smaller maximum. It counts for the learner's share of what the interaction is worth now, as the player
  showed: half the answers stay half, also after the learner's next save. The stored XP is
  not changed, so raising the XP again gives it back. A grade already written follows at the learner's next save, or when
  the activity's grades are updated as a whole, and can then be lower. XP that a quiz rounded to a whole number, as quizzes
  did before version 2.0.0, keeps its rounding.
- **Exporting and importing interactions keeps `&lt;` and `&gt;` in their text.** An interaction that explains HTML came out
  of the import with its samples turned into real tags. New packages say how they were written; the ones made before are
  read as they were, and an older version of the plugin still reads the new ones.
- **The user's name can be read in the editor of a flexbook with a dark appearance.** It was white on the editor's light
  header, as the arrow beside it was, and the menu it opens had its colours inverted.
- Two packages imported into one activity at the same time no longer mix or delete each other's files.
- **An interaction at the side opens again after a restart.** With the side panel closed at that moment, its strips stayed
  without their cards, and an interaction opened as an empty panel until the page was reloaded.
- **In a flexbook, a chapter that is not shown as a cover leads on.** "Jump to" and "Back to" left an empty stage, and so did
  a chapter that is the last page, where the end screen opens now. "Previously viewed" goes back to the page before the
  chapter, because the page last viewed is the one being left. Back passes two such chapters in a row, and none of them stays
  in the browser's history, where its Back button would only be sent forward again.
- **An H5P completed by view or by hand saves the answers given after that.** Such a completion carries no answers, so they
  are saved when the learner leaves the H5P, in a popup too, and in later visits. Answers a result brought with it are still
  not written over. `local_ivh5pupload` does the same from its version `2026122400`. In a flexbook, later visits also need a
  Flexbook that tells which stored completions brought no answers.
- In a flexbook, the chapter list no longer offers a page that was removed after its completion. It opened another page. The
  chapter's progress still counts it.

### Security and privacy (version `2026122400`)
- **A locked activity no longer gives its video away.** Core's course contents service, which the Moodle App uses, answers
  what the course cache holds of every activity a learner sees on the course page, one still closed by an access
  restriction included. The video's address (with a PeerTube password in it) and the end screen left the cache, and the
  description is empty for a learner the activity is closed for, unless the restriction shows it on the course page. Code
  outside this plugin that read `customdata['videourl']` or `customdata['endscreentext']` has to read the activity's row.
- **A teacher's XP stands.** After a teacher changed the XP of an interaction, the learner's next save of it put their own
  score back. It is kept now, also when the learner takes the completion back or clears it and does the interaction again.
  A server-graded retake that replaces the score still replaces it, a server-graded retake that fails ends it, and a
  teacher's own clear removes it. The mark that shows an override in the report can no longer be sent by the browser.
- Every request the server sends verifies the certificate of the server it talks to. Core accepts any certificate unless
  asked. A provider with a self-signed or incomplete chain gives no title, poster or duration from now on.
- The VdoCipher API secret is stored encrypted, and the upgrade encrypts the one a site has. A database restored on a site
  without the original's key file needs the secret typed again.
- A learner's recording is scanned by the site's antivirus before it is stored, and the earlier recording is deleted only
  once the new one is. A scanner that is down, on a site set to refuse files then, now refuses recordings too.
- Restoring a backup leaves out the log rows and files of a user it cannot map, as it already did their progress.
- The privacy registry names every video provider the viewer's browser loads a player from. It named Bunny Stream alone.

### Fixed (version `2026122400`)
- **The grade counts only the XP of interactions still within reach.** The XP of an interaction a learner completed before
  it was deleted, trimmed away, skipped or disabled counted against a maximum without it, so a grade could reach 100 %
  with work still undone. The learner's stored XP is not changed, and an interaction that comes back counts again. A grade
  already written stays as it is until it is computed again: at the learner's next save, or when an activity is renamed
  on the course page or its grades are updated as a whole. It can then be lower.
- **The quick settings form keeps the files of the end screen.** Saving it deleted them and stored addresses of the
  deleted files. An image lost this way has to be uploaded again. The course defaults form no longer deletes a file its
  text does not name.
- Renaming an activity in the quick settings form also renames its grade item and its calendar events, and the form
  raises the event of an updated activity.
- Changing the XP of one interaction in the report no longer removes the XP of interactions whose details carry none.
- When the maximum grade of an activity changes, a learner without a grade keeps none (they got 0), and a grade earned
  after the change is not scaled a second time. A maximum changed away and back while the first change is still being
  applied is applied too, and the background task that brings grades into step is tried again when it fails. The form changes the maximum only while nobody has a grade: core locks
  the field after that.
- Deleting or unlinking the last interaction that feeds an outcome removes the ratings it left. A rating a teacher gave
  since, and an outcome another interaction still feeds, are left alone. Ratings left behind before this version stay.
- Resetting the appearance of activities no longer stores the address of the uploaded poster over the video's own. An
  activity it already happened to gets the video's poster back when its full form is saved.
- A course backup carries the files of the course defaults (end screen and poster), and a restore brings them along when
  it writes the defaults. Older backups do not have them.
- Links to pages of the site in an interaction's address and short fields, and in the course defaults, work after a
  duplicate or a restore. A copy made before keeps the unreadable address until it is edited.
- The management page counts the learners of each activity in the database instead of loading every progress row, and
  under separate groups counts only those of the viewer's groups.
- Looking up an address in the external content form no longer holds up the author's other requests.
- Resetting a course without "Delete all grades" no longer raises a PHP warning.
- Deleting the progress of several learners in the report finishes each learner before the next. When it stopped at one who
  was saving at that moment, the learners already deleted kept their grade, outcome ratings and completion for good, and
  their deletion was in no log. The same selection can be sent again. Learners left with a grade this way before this
  version keep it.
- A change to an interaction's outcomes made while the learners are being rated again counts for all of them. It was
  dropped, and learners who did not come back kept ratings of the old mapping. Ratings now follow a change after one to
  two minutes instead of one.
- An interaction added, imported or edited reaches learners who have the activity open at that moment. The shared list of
  interactions could keep the state from before the edit until the next one.
- Writing the grades of a whole activity reads the learners in groups of 100, so a large activity no longer needs all of
  their progress in memory.
- The card of a video of exactly one hour shows 01:00:00 instead of 00:00.
- **Play, mute, refresh and the interactions work on every page load.** They called Bootstrap's jQuery interface, which
  Moodle 5.3 does not always register: on such a load the video paused at an interaction that never opened. Every module
  now uses Bootstrap directly (`mod_interactivevideo/bsplugin`), and the interface is registered for the content types
  of other plugins that still call it.
- **Escape closes a popup interaction as its close button does.** It skipped the rule that an interaction may not be
  dismissed before completion, left the controls locked and let the time on it run on. Closing or refreshing a content
  bank interaction also saves its unfinished answers now: the content was gone before they were read. For that,
  `interactionclose` and `interactionrefresh` are sent while the interaction is still on the page. A completed one that is
  removed then leaves the page first, so a content type that saves on these events (`local_ivh5pupload` does) cannot write
  over its answers. One at the side or below the video that stays on the page when the video plays on, or when the side
  panel is closed or shows another one, is still there at the event, as before. A completed content bank page of a flexbook
  keeps its answers too.
- An interaction whose content type does not load is left out, with a notice, instead of holding the player on its
  spinner. The report says so when its data does not come, and is shown without a content type that does not load.
- Clearing the completion of an interaction is reported as done only when the server did it, in the report and in the
  player.
- An interaction whose content cannot be fetched says so and offers to try again, and can be closed. It shows a loader
  until then.
- A video that cannot be played says so until it plays, with a button to reload the page. It was a picture with the word
  "Error" in English, or a message that went away.
- An interaction that is not available yet no longer leaves the loading overlay over the video.
- "Not clickable" and "not dismissible before completion" hold for the keyboard, the shortcuts and the chapter list as
  they do for the mouse. An interaction that is not clickable no longer opens from the chapter list.

### Accessibility (version `2026122400`)
- The chapter panel, the switcher of the side panel, the report's titles and completion marks, the editor's list of
  content types and its speed, quality and controls menus work from the keyboard. Opening the chapter panel moves the
  focus into it.
- The marks on the progress bar, the strips of the side panel, the player's play, mute, completion and menu buttons, the
  progress bar and the report's boxes, paging and export buttons say what they are and what state they are in.
- Popup interactions, the player popup, an interaction's report, the editor's list of types and the content type manager
  open as dialogs with a name.
- Controls that hide themselves come back while the keyboard is in them. The start button and the end screen take the
  focus when nothing else has it.
- On a touch screen the marks, the bar and the position handle have a target of 24 pixels, and the handle can be dragged.
- The XP badge in dark mode and the "warning" badges can be read.
- The upload panel keeps the focus when its stage changes, and announces an upload running elsewhere once instead of at
  every step.

### Removed (version `2026122303`)
- **The nightly task no longer searches for duplicate progress rows.** Version `2026122300` made one row per learner and
  activity a rule of the database, so there is nothing left to find. The upgrade to it still merges what a site has, from
  any older version. The task keeps its repair and its completion pass, and so does `cli/reconcile_completion.php`; both
  lose the duplicates line of their summary. The upgrade drops the index on `(timecreated, id)` of
  `interactivevideo_completion`, which only that search used.
- An upgrade that stops because a learner's rows cannot be merged now says why.

### Added (version `2026122302`)
- **Animated preview on hover** plays a video source's clip where it has one: `activity_source::image_url()` is also asked
  for the kind `clip`, a short silent video in the video's own shape, and the card plays it over the poster while it is
  hovered or holds focus. The animated image was the only preview before, and showed a portrait video enlarged from about
  a hundred pixels. A clip that does not load falls back to the image, except under a portrait poster, which stays still.
  Nothing is fetched before the first hover, on a touch screen or with reduced motion.

### Fixed (version `2026122300`)
- **The grade follows the stored progress when two requests of one learner cross.** The grade was written after the
  completion lock was released, from the XP the request had computed: two saves from two devices, or a save during a
  teacher's XP override, clear or progress deletion, could leave the older grade, and with it the outcome ratings and the
  activity completion. Every writer now goes through `\mod_interactivevideo\local\learner_results`, which reads the stored
  row again under a lock of its own and writes the three from it. The gradebook work of an XP override and the outcome
  ratings of a clear no longer run while the learner's completion lock is held. A grade that is already wrong is put right
  by the learner's next save, or by an update of the activity's grades.
- Updating the grades of a whole activity, and rating its outcomes after a mapping changes, no longer put back what a save
  made in the meantime had written.
- **One progress row per learner and activity, held by the database.** `(cmid, userid)` is unique on `interactivevideo_completion`.
  The upgrade first merges the duplicate rows a site still has, as the nightly task does, and leaves their grades, outcomes
  and activity completion to an ad hoc task (`settle_merged_progress`). A learner whose rows cannot be merged stops the
  upgrade with nothing lost, and running it again continues. When two requests create the row at the same moment, even
  without the lock, the second goes on with the first's row.
- Restoring a backup that holds two progress rows for one learner keeps the one that shows more progress, with the logs of
  both, and the progress of a user the restore cannot map is left out instead of being stored for nobody.
- **Verified viewing**: an activity is completed by any later beat when the one that reached the required percentage failed
  before core recorded the completion. It stayed incomplete before.

### Fixed (version `2026122202`)
- **Management table**: the edit icon opens the quick settings form and the report icon opens the report over the table.
  A click used to leave for the full page instead, and a Ctrl or Cmd click opened the form or the report twice.

### Fixed (version `2026122201`)
- **Video sources**: a plugin whose `video_sources` callback fails loses its own source only. It used to break every page
  that asks for the sources: the course page, the activity form and the settings.
- Adding an activity through a video source (`videosource\activity::require_add()`, and the source's panel in the form of a
  new activity) also needs `moodle/course:manageactivities`, as core's own form does.
- The poster of an activity is refused while the activity's section is closed to the viewer, even when the activity's own
  restriction is one that is displayed.
- Resetting the appearance of activities, changing it in bulk and saving the quick settings answer the poster the video's
  source gives, instead of the generated image, and a reset no longer stores the generated image as the activity's poster.

### Merged from upstream 2.5.3 (version `2026122200`)
- Vimeo previews start at 360p instead of being locked to it (`initial_quality`).
- Thumbnail and oEmbed requests name the site in a `Referer` header, on every redirect hop, so a Vimeo video restricted
  to the site's domain answers.
- A new installation writes the list of enabled content types itself, before the add-ons of the same run add theirs.

### Removed (version `2026121900`)
- **The managed Bunny Stream path moved to `local_bunnystream` for good.** The plugin's own code for the site's Bunny
  Stream library is gone: the player's grant client (`bunnystream_grant`), the `get_bunnystream` and `list_bunnystream`
  actions, the poster door (`bunnyposter.php`), the upload and library panel with its TUS client, the save, restore and
  privacy rules for the library's videos, and their strings, styles and tests. The video-source extension point
  (`\mod_interactivevideo\hook\video_sources`) now carries all of it, and the companion's source plays, uploads, posts
  and restores the library's videos. What stays is upstream's public Bunny Stream player, which plays a link to a video
  anyone can open, the watch recording, and the extension point. An activity that stores a link to a video of the
  library on a site without the companion plays through the public player, and a stored `uploaddestination` of
  `bunnystream` offers the plugin's own upload panel until the companion is installed. Needs `local_bunnystream`
  from the release that adds the form's `bunnyupload` field itself (the activity form no longer declares it).
- The privacy metadata keeps declaring Bunny Stream as an external location, now for the public player alone (every
  viewer's browser loads it from Bunny), whatever plugin provides the library.
- The viewing session now asks only that a registered source claims the activity's stored address and that the video's
  id is a segment of that address's path (`videosource\activity::stores_video()`, `registry::claimed()`); whether the
  viewer may play the video is the source's to decide before it asks.

### Added (version `2026121800`)
- **A video source can hand over the caption tracks of an activity's video.** A source that implements
  `videosource\caption_source` lists the tracks of the video an activity plays and gives one of them as a WebVTT
  document. The new web service `mod_interactivevideo_get_captions` answers both for an editor of the activity: it
  enters the activity as its editor first, asks only the source registered for the activity's stored type and only
  about an address it claims, reads only a track that source listed, keeps labels as plain text, and refuses an answer
  that is not a WebVTT document of at most 2 MiB. A source without the
  two methods, and an activity that plays a file of its own, have no tracks. What is handed over is a copy: a later
  change of the track on the service does not reach it. With `local_bunnystream` 2026100559 or later, Bunny Stream
  videos of the site's library answer with their tracks; `local_ivtranscript` imports a language from this service.

### Fixed (version `2026121602`)
- **A Bunny Stream upload that cannot be signed again stops with the reason.** When the site refused a new signature
  during an upload, the panel waited and retried as if the network had failed; it now stops the upload and shows the
  site's message. A new signature that failed because the site was not reached is still waited out and retried. A
  paused upload is told apart from a stopped one by the upload client's `aborted` flag.
- **A stalled Bunny Stream request no longer holds the upload.** Every request of the upload has a timeout (ten
  minutes for a chunk, thirty seconds otherwise), after which it is retried as a network failure.

### Added (version `2026121601`)
- **A video source can take the activity form's uploads.** A source that implements `videosource\upload_source` draws
  the upload panel in the form while the _Upload destination_ setting names it, the administrator ticks it under
  _Video sources_ and it is available in the course; its ES module (`upload_module()`) drives the panel and is handed
  this plugin's measurement of the file and its page guard (`docs/upload-interface.md`). Only a user who may add an
  interactive video to the course, or edit the one the form is for, is drawn a source's panel. _Upload destination_
  offers this site's storage and the ticked sources that take uploads. With `local_bunnystream` 2026100544 or later,
  that plugin draws the panel for the site's Bunny Stream library and this plugin's own Bunny Stream panel stands
  aside; with an older companion, or none, nothing changes, and the stored value `bunnystream` keeps its meaning.
  A source's panel fills only the hidden fields its own form part added, never core's or this plugin's.

### Fixed (version `2026121601`)
- The form's list of supported links names a registered video source by its own name; it asked this plugin's
  language file for the source's type and showed a missing string.

### Added (version `2026121600`)
- **A video source can own its part of an activity's form, save, restore and poster.** A source that implements
  `videosource\activity_source` adds to the activity form and validates it, takes or refuses the video before every
  save, is told of every restored activity, and gives the activity's card its poster and animated preview;
  `videosource\activity::require_poster()` decides who a poster is served to. With `local_bunnystream` 2026100543 or
  later, that plugin does these for the site's Bunny Stream library and this plugin's own code for them stands aside;
  with an older companion, or none, nothing changes.

### Changed (version `2026121502`)
- **The site's Bunny Stream library can be played by `local_bunnystream` itself** (2026100541 or later), through the
  extension point for video sources. While that plugin provides the source, its player and its web services play and
  list the library's videos, and this plugin's own player and `ajax.php` actions for the library stand aside. With an
  older companion, or none, nothing changes. _Verified viewing_ is measured as before.
- **A video source's tick decides what may be chosen, not what is published**: an activity that already stores a
  source's type keeps playing while the source is installed, after an administrator unticks it.
- **For video sources:** the interface has `plays_in()`, which says on which pages a source's player works, and
  `videosource\activity` has `require_add()` and `open_viewing_session()`. A player may answer `support.playcontrol`
  for the activity form's preview bar.

### Added (version `2026121501`)
- **An extension point for video sources.** Another plugin can provide a video source (its URL patterns and its player)
  by registering it for the hook `\mod_interactivevideo\hook\video_sources`, and ask what an activity plays through
  `\mod_interactivevideo\local\videosource\activity`. Players are now loaded through one module,
  `player/loader`, on the activity page, the interactions editor, the activity form and in mod_flexbook. No source
  ships with this version, and with none registered every video plays as before. See _Video sources from other
  plugins_ in the README.

### Changed
- **A player is loaded only for a type that is a plain name** (lower-case letters, digits and underscores), which every
  type this plugin and its sources store is.

### Added (version `2026121500`)
- **Play, pause and seek under a Bunny Stream video in the activity form**, when Bunny's own player shows no control
  that plays the video. The controls Bunny draws belong to the video library (`local_bunnystream` 2026100540 sets them,
  under _Player controls_), and with none of them a teacher editing the activity could not watch what they chose. The
  form asks the companion whether Bunny shows a play control and leaves the bar out only when it says yes: it is drawn
  when the answer is no, when the companion cannot tell, and with an older companion or none.

### Added (version `2026121401`)
- **A video removed from the Bunny library is named as removed** (`local_bunnystream` 2026100538 or later, which
  confirms the removal with a second read). A learner whose course holds the video reads _This video was removed from
  the video library._ instead of _This video is not available._; the grant is still asked first, so a viewer the course
  did not give the video to reads the generic sentence whether the video is there or gone. The activity form, for a
  course that holds the video, says _The video of this activity was removed from the Bunny library on <date>. Choose
  another video._, with the date read from the companion's record in the editor's own time zone and no call to Bunny.
  With an older companion, or none, both stay as they were.

### Changed
- **The server-measured completion rule is now labelled _Verified viewing: at least this percentage of the video
  (%)_** (_Visualização verificada_ in Brazilian Portuguese), so it no longer reads like _Watch at least (%)_, the
  browser-reported rule Interactive Video analytics adds; its help says how the two differ.

### Fixed
- **A learner's own clear no longer tells which interaction ids exist.** `require_own_clearable_item()` refused an
  id of another activity with `nopermission` but let a missing id surface as a missing-record error; both now get
  `nopermission`. mod_flexbook inherits the rule for its own clear.

### Added (version `2026121400`)
- **Watch analytics for videos of the site's Bunny Stream library** (`local_bunnystream` 2026100529 or later, which
  reports the video's length). The server opens a viewing when it gives the player its playback pair; the player
  reports what it played every 20 seconds and on pause, end, seek and leaving the page. The server credits at most
  the real time elapsed, only to the viewing's own user, only while the activity still stores that video, clipped
  to the length Bunny reports, and keeps one summary per user and activity. New tables
  `interactivevideo_watchsession` and `interactivevideo_watchsummary`; web service
  `mod_interactivevideo_watch_beat`.
- **Completion rule _Watch at least this percentage of the video, measured by the server_**, offered for a video
  of the library and read from the summary only. It is never a grade; _Watch till the end_ is unchanged.
- **Task _Delete expired video viewings_** (daily) and setting `watchretentiondays` (90 days by default). The
  summaries are kept until the activity or the user is deleted; a course reset with _Delete completion data_,
  deleting a learner's progress, the privacy API and the activity's deletion remove both tables' rows; a backup
  with users carries the summaries.
- `amd/src/player/watch_beats.js` sends the reports; `amd/src/player/bunnystream.js` starts it.

### Changed (version `2026121306`)
- **Import and Paste leave out an interaction whose type the site does not enable or may not use**, import the
  rest and name what they left out. Before, the whole import was refused with an error the editor did not show.
- **An interaction belongs to the activity its `annotationid` names.** A `contextid` an older copy, import or
  restore left pointing elsewhere no longer locks the interaction out of its own activity, nor lets it be reached
  from the activity it names. The upgrade rewrites such a `contextid` to the activity's context, and a copy writes
  its own.
- **A request naming a course context and a `cmid` enters the course first**, and a `cmid` that names nothing,
  an activity of another course or type, or one the caller is not shown gets one answer (`invalidcoursemodule`).
- **Skip Segment**: adding one from the editor timeline is refused while the skip segment type is not enabled.

### Where this fork differs from upstream's 2.5.1 entry (below)
- **The activity comes from the stored row** (the interaction, activity or completion acted on) or from the
  activity the request names, entered as staff whose own enrolment is active. A posted `contextid` is never adopted:
  most actions ignore it, and the XP override and the course default deletion only compare it. Upstream checks the
  posted context and refuses an id outside it.
- **Skip Segment** ignores the posted `contextid`: the activity comes from the `annotationid` in the data, and a
  skip segment never counts towards completion, whatever the request says.
- **The interaction form and Upload** take the activity from the interaction's row or the activity they name, not
  from the page's context.
- **Listing another activity's interactions** (the Import dialog) needs the view capability there, and a reader
  without the edit capability gets them as a learner does; copying them needs the edit capability.
- **Course defaults** are saved and deleted for the course the request names, entered, with the manage capability;
  the Import dialog lists the courses where the user's enrolment is active and they can edit.

### Added (version `2026121305`)
- **Captions of a Bunny Stream video.** The player's caption menu lists the video's tracks (with `local_bunnystream`
  2026100524 or later) and switches them: Bunny's player only takes the track when it loads, so choosing one reloads it
  at the same moment, paused or playing as it was, at the same speed. The activity form links to the page where an
  author adds, replaces or deletes the tracks.

### Changed (version `2026121304`, upstream 2.5.1 merged)
- **Upstream 2.5.1 is merged** (see its entry below), with two differences from what that entry says. Import and
  Paste keep the title, the timestamp and the XP an author gives each interaction in the dialogue, as before; every
  other field still comes from the stored original. A skip segment added from the editor timeline still never counts
  towards completion: Skip Segment `1.2.1+` (2026121001) keeps completion off whatever the editor sends.

### Fixed (version `2026121303`)
- **The start screen keeps its play button until the video plays.** With autoplay on, the player pressed the button
  for the learner and hid the start screen at once, and the seek to a resume point hid it too; when the browser then
  refused the play, the video sat paused with no button over it. The start screen now goes when the learner presses
  the button or when the video reports that it plays.

### Fixed (version `2026121302`)
- **The animated preview fills the card for a video that is not 16:9.** Bunny draws every preview on a 16:9 canvas
  and fills the rest with black, so the card of a square or portrait video showed black bars on hover. The preview
  is now enlarged, from the shape of the poster, until the video covers the card as the poster does.

### Added (version `2026121301`)
- **A video of the site's Bunny Stream library shows its own thumbnail as the poster** (with `local_bunnystream` on and
  its image API): an activity with no poster of its own draws the video's thumbnail on the course page card, the
  manage page, the player and the editor, through the stable address `mod/interactivevideo/bunnyposter.php`, which
  answers whoever is shown the activity's card with a short-lived per-file address of the image, and core's generated
  image when the course was not given the video, the companion is off or the image is not ready yet. Nothing signed
  is stored. An uploaded custom poster and a poster address the teacher typed still win.
- **"Animated preview on hover"**, a card option offered while `local_bunnystream` is available (off by default, and a
  choice of the site's default appearance): on a device that hovers, with reduced motion not asked for, the card of
  a library video plays the video's animated preview while the pointer is over it or it has the focus. The preview
  is fetched on the first hover only. An uploaded custom poster turns it off.

### Fixed (version `2026121300`)
- **A Bunny Stream video resumes where the learner stopped.** The stored resume point reached Bunny's player as text,
  which that player answers by going to the start; it is sent as a number now.
- **A Bunny Stream video no longer plays by itself while the page loads.** The player was started muted for three
  seconds to learn the duration, which looked like the video beginning. The player is asked to preload the video's
  metadata instead and tells the duration at rest; the muted start remains only as the fallback for a player that
  never tells it.

### Changed (version `2026121200`)
- **"Enabled video/audio sources" can hide Bunny Stream.** With Bunny Stream left out of that setting, the activity form
  offers neither the Bunny Stream upload panel nor the library picker (the ordinary upload panel, or none, as when
  Moodle files are the destination), and no new video of the site's library is saved: a picked or uploaded video and a
  typed library address are refused on the server, by the form and by every other save. Activities
  that already hold a library video keep playing it and stay editable: the video they hold is kept, and choosing
  another one of the library is refused. Before this version Bunny Stream was offered whenever `local_bunnystream`
  was available, ticked or not, so **a site uploading to Bunny Stream must tick it in "Enabled video/audio sources"
  to keep the panel**.
- **A restored, duplicated or copied activity keeps a video in use on this site, whoever restores it** (with
  `local_bunnystream` 2026100506 on), as core keeps a content-bank alias on a restore within the site: the destination
  course is granted the video when some course of this site already holds it and the library still has it. A video
  no course here holds (a backup from another site) still needs a restorer who could choose it; otherwise the
  activity is restored with the video unavailable, as before. This holds with Bunny Stream left out of "Enabled
  video/audio sources" too: restoring is not choosing a new video.

### Added (version `2026121200`)
- **"Show hidden categories" in the library picker.** When `local_bunnystream` reports that a hidden category holds
  a collection the teacher may show, the picker offers a switch that lists those collections too; the companion
  decides per category. An older companion that does not report it shows no switch.

### Added (version `2026121101`, needs `local_bunnystream` 2026100505)
- **Choose a video from the site's library.** The upload panel gains a "Choose from the library" tab listing the
  videos of the site's Bunny Stream library this course may use (the course's collection and those of its
  categories; the whole library for holders of `local/bunnystream:viewwholelibrary`), searched and paged on the
  server. A converting video can be chosen; the form posts only the video's id, and saving grants the video to the
  course.
- **Restored and duplicated activities keep their video only where it may play.** A restore or duplication grants
  the video to the new course when the restoring user may use it there; otherwise the activity is restored with the
  video unavailable (learners see a message, never a player) and the edit form says why.

### Changed (version `2026121101`)
- **A library video plays only where it is granted.** Playback asks `local_bunnystream` whether the activity's
  course holds a grant for the stored video, so an activity copied by any route before this version stops playing
  until its video is chosen again. A teacher may now use a colleague's upload in the same course, and a teacher's
  preview of another video asks the same rule.
- The Bunny Stream video type is offered whenever `local_bunnystream` is available, so a typed library address
  reaches the server's rule.

### Added (version `2026121100`)
- **Uploads to a Bunny Stream library.** With the optional `local_bunnystream` plugin enabled and configured, the new
  "Upload destination" setting can send videos uploaded from the activity form straight from the teacher's browser to
  the site's Bunny Stream library (resumable, in 5 MiB chunks). The panel keeps its five stages: the check reads the
  file in the browser against the library's limits, the upload can be paused and resumed after a reload, and the
  conversion's progress is shown; the activity can be saved while the video converts. The activity stores the
  library's player address, and saving it records the upload as used. Without the plugin, or with it switched off,
  nothing changes.
- **Tokenised playback of the library's videos.** A video of the site's library is shown with a short-lived token
  asked for every time the player is built, and only to a viewer of the activity whose video it is (or a teacher who
  authors there); a video still converting or broken shows a message instead of the player.
- The privacy metadata declares Bunny Stream as an external location.

### Security (version `2026120404`)
- **The oEmbed cleaner is stricter.** An iframe keeps its provider's `referrerpolicy` only when it is `no-referrer`,
  `same-origin`, `strict-origin` or `strict-origin-when-cross-origin`; `unsafe-url` and the like are replaced by the
  default, on an image or a link as well. `dialog`, `fencedframe`, `map` and `area` go with their content; `popover`,
  `popovertarget`, `popovertargetaction`, `command`, `commandfor`, `contenteditable`, `autofocus`, `for` and `form` are
  removed from every element; an
  `href` must be an absolute or protocol-relative http(s) address, so a link to a path of this site loses it.
- **A Dailymotion address keeps only its id** (letters and digits), dropped on the course page or typed in the
  editor, and the id is encoded where it is put into the lookup address; a path, query or fragment after it no longer
  reaches the lookup or the stored link.
- **The quick settings form stores the poster address only when it is an absolute http(s) address,** as saving the
  activity does.
- **The Viostream player builds its iframe through the DOM** with an encoded id, like the other players.
- **A package whose directory cannot be listed is refused** with the "not a package" message before anything is
  unpacked.
- **Entering a category to author is refused when the category is hidden from the reader,** even for a role that
  holds the capability there; a reader without the capability gets the same refusal for a hidden category and a
  visible one.
- Comments on the AJAX scripts now state what holds the answer to its JSON type (core's content type plus `nosniff`).

### Security (version `2026120403`)
- **The poster image and the public copy of a document are no longer served to anyone without a session.** The
  poster now follows the course page's rule: whoever sees the activity there (including an activity shown with its
  access restrictions) gets it, a visitor without a login or a user kept out of the activity does not. The `public`
  area, which local_ivofficeviewer fills for the Office 365 and Google Drive viewers, is served without a login only
  through a signed link (`\mod_interactivevideo\local\public_link`): an HMAC of the file and an expiry at the end of
  the next whole hour, under a per-site secret created at install or upgrade. A bad, expired or partial signature is
  answered as a missing file; a request without one needs the login and the view capability like every other area.
  `mod_flexbook` calls the same class for its own public area.

### Security (version `2026120402`)
- **Third-party player scripts are pinned.** Mux Player and `@gumlet/player.js` load an exact version and file with a
  Subresource Integrity hash, and the embed.ly bridge carries one too; the README lists every external script and which
  vendor SDKs run unpinned as an accepted risk.
- **The oEmbed cleaner drops more.** Forms, inputs, buttons, plug-ins and frames go with their content; `action`,
  `formaction`, `poster`, `srcset`, `ping`, `background`, `cite` and `longdesc` must be absolute http(s) addresses;
  `name` attributes go; an iframe keeps only the `allow` directives of an allowlist and gets a strict referrer policy.
- **oEmbed endpoints offered over http are fetched over https**, with no fallback.

### Security (version `2026120401`)
- **Video and poster addresses are kept only when they are absolute http(s) URLs.** The activity form, saving an
  activity, restoring a backup, a drag-and-dropped list of videos (the address and every poster a provider answered
  with) and the course and manage pages all go through `external_url::clean()`, so a `javascript:` or `data:` value
  never reaches an `href`, `src` or `style`. The manage table links an address only when it parses as http(s), with
  `rel="noopener noreferrer"`, and the interaction editor quotes its poster in `url("...")`.
  A dropped list takes at most 200 rows, counted before any provider is asked; the Wistia, SoundCloud, YouTube,
  SproutVideo and Rutube lookups encode what they put into a query or path.
- **The analytics progress bar prints only a number from 0 to 100,** and a posted completion detail's `percentage`
  is clamped the same way when it is stored.
- **The VdoCipher API key is a masked setting.**
- **`ajax.php` and the iframe plugin's `ajax.php` send `X-Content-Type-Options: nosniff`.**
- **The VdoCipher watermark statement resolves its dates first, then writes the viewer's values in one pass,** each
  as the body of a JSON string with control characters dropped, so a name that reads `{email}` stays as typed.
- **An interactions package is refused above 500 entries or 500 MB unpacked, before anything is unpacked.** The
  interaction editor and the report force only an installed theme, and the editor only after its capability check.
  The VdoCipher player passes the OTP encoded and builds its iframe through the DOM.

### Security (version `2026120400`)
- **Every staff door now asks one rule, so a teacher whose own enrolment has lapsed is refused everywhere, not only at
  the upload and import doors.** In a course whose guest access needs no password, core lets that teacher in as a
  temporary guest and the role left behind still holds `:edit`, `:manage`, `:viewreport`, `:editreport` and
  `:addinstance`, so the interaction editor and its actions, the reports and their exports, progress deletion and XP
  overrides, the course defaults, the manage page, the dynamic forms, the report services, the skip segment service,
  the iframe editor's lookups and the provider lookups of a new activity (which asked the course capability with no
  course entry at all) admitted them. Each now asks `coursestaff::require_staff()` (or its twin `is_staff()` for what
  a page shows): the capability, then an active way into the course (an active enrolment or `moodle/course:view`); a
  category context asks the capability alone. `get_all_contenttypes` now accepts only an activity's context and enters
  it. The content bank picker's list and preview (`ivplugin_contentbank_getitems` and `_getitem`), which serve the
  interaction form only, ask `moodle/contentbank:access` through the same rule. A test reads every call of those five
  capabilities in the plugin and its subplugins from the tree and fails on a bare one.

### Security (version `2026120103`)
- **A teacher whose own enrolment has lapsed no longer imports interactions or uploads videos in a course open to
  guests.** The role a suspended or ended enrolment leaves behind still holds the capabilities, and in a course whose
  guest access needs no password core lets that teacher in as a temporary guest, so the import source rule, the video
  upload services, the video check, the chunk route and the upload panel all admitted them. Each now asks for an active way into the
  course as staff (an active enrolment, or `moodle/course:view`), with the course's visibility, before the capability.

### Fixed (version `2026120102`)
- **An unset or empty list of enabled content types now means every installed type everywhere, as the settings page
  already said.** An administrator who unticked every type in "Enabled content types" and saved was told
  "25 of 25 content types enabled", while the interaction editor, grading and completion, the activity form, the
  course page and the player found no type at all. Every reader now goes through
  `installed_contenttypes::get_enabled()`, so switching every type off is not expressible, the reading
  `mod_flexbook` already has. A written list is unchanged.

### Changed (version `2026120101`)
- **Synced with upstream `2026120100`.** The "purchase email" site setting now also accepts a filter plugin's
  component name (`filter_...`), with its test. The fork keeps its own `requires` (5.3.1) and `supported` (5.3 only),
  and its version stays one above upstream's.
- Release zips and GitHub downloads now carry `lang/pt_br`, with every other language in the
  repository: many sites install straight from GitHub. The package for the Moodle plugins
  directory stays English-only and is built apart.

### Fixed (version `2026113002`)
- **Saving a form whose uploaded video is gone no longer removes the activity's video.** A form that names an
  uploaded video's draft after the draft was emptied (the upload discarded in another tab, or deleted by core four
  days after it finished) was accepted: a new activity was created without a video, an edited one lost the video it
  had, and a flexbook video page lost its video. The activity form, the add and update of an activity, the course
  page's drag-and-drop and the flexbook page form now refuse the save with "The uploaded video is no longer here",
  and nothing is deleted.

- **The activity form's end time is never negative.** A video shorter than the player's 0.4 s polling step (a test
  clip) gave a negative total time, which the form showed as "0-1:59:59.71" and then refused as an invalid time. The
  HTML5 player keeps such a clip's whole length, and the form shows a negative or unknown time as zero.

### Added (version `2026113002`)
- **An uploaded video that no activity uses can be watched and discarded from its banner.** The banner of a ready
  upload ("… is uploaded and ready to use") shows when it was uploaded, its size, duration and resolution, and when
  it is deleted if no activity uses it (core purges an unused draft four days after the upload finished). "Watch
  video" opens a player inside the banner, loading the video only then and one at a time, so two uploads of one name
  can be told apart; a note says when another ready upload has the same name. Discard is red with the trash icon
  and asks for confirmation in place; it deletes the draft at once. An upload already saved in an activity cannot
  be discarded. `discard_upload` accepts such a ready session, and `upload_status` and `list_incomplete_uploads`
  return `draftexpires`, `videoduration`, `videowidth` and `videoheight`.

### Changed (version `2026113000`)
- **The server's processing of an uploaded video shows a spinner.** Once the last chunk is sent, the panel showed a
  grey block that pulsed faintly while the upload waited for a cron run and was checked and stored, and a second bar
  while the file was read; both read as an upload that had stalled. It now shows core's spinner beside the stage
  ("Waiting in the queue", "Reading the uploaded file" with the share read, "Checking the video", "Storing the
  video"), and while queued it says the next scheduled run starts it, usually within a minute. The progress bar is
  the transfer's alone.

### Fixed (version `2026112901`)
- **Fullscreen on an iPhone and in the Moodle App fills the screen.** Where the browser refuses real fullscreen
  and the player pins itself over the viewport instead, it kept the width the page layout gives it (the video's
  ratio times the screen height): wider than the screen in portrait, with the video cut off, and less than half
  the screen in landscape. It now spans the screen while pinned and gets the page width back on exit.

### Changed (version `2026112900`)
- **Merged upstream 2.5.** The site-wide video watermark (a new appearance setting), `getPoster()` on the provider
  players and the shared `player/poster` module, playback speed for Bunny Stream and Rutube, caption menus for
  Rutube, Vidyard and Wistia, inline activities back in the course overview table, wider Panopto and Bunny Stream
  link recognition, PeerTube's aspect ratio from its API answer and `format_mtubeli` in the quick settings.
- **Not taken from upstream 2.5: opening the provider lookups to anyone who can access the course.** Upstream lets
  any context of the course (a page or forum post embedding a player through filter_iv) use `get_from_url` and
  `get_vdocipher`, and caches the raw answers in a new `iv_provider_responses` cache. Here a learner still gets a
  lookup only for a URL the players build from the videos of the module being viewed, and a VdoCipher OTP only for
  that activity's own video; the lookups keep their own cache, failure memory and per-caller ceiling. So
  `getPoster()` answers with no poster when it runs outside an activity for someone who is not authoring.
- Bunny Stream's embed address has its autoplay turned off by the player, as upstream does to the answer's markup,
  since the fork builds that iframe itself rather than inserting the answer.

### Fixed (version `2026112038`)
- **Deleting a course removes the activity's configuration of that course.** The course settings (the defaults new
  interactive videos in the course start from), their cached copy and the course's interaction defaults stayed in
  the database after the course was deleted, since they belong to the course rather than to any activity. They now
  go with the course, as its files already did. The upgrade removes those left by courses deleted before.

### Security (version `2026112037`)
- **A teacher whose enrolment in a course is suspended or has ended no longer changes that course's interaction
  defaults or lists its interactive videos.** Moodle keeps a teacher's role when their enrolment is suspended or
  ends, and three background requests (saving a default, deleting one, and listing a course's interactive videos in
  the import dialogue) checked only the role. They now ask first whether the person may enter the course, as the
  "Manage interactive videos" page already did. Managers who reach a course without being enrolled are unaffected.
- **The import dialogue's course list shows only courses the person can still enter and edit in.** It was built from
  role assignments, so it named courses, hidden ones included, where the person's enrolment had lapsed. It now
  lists the courses where their enrolment is active and lets them edit interactive videos, so a custom role with
  that permission is listed too.

### Security (version `2026112036`)
- **A file address whose item id is not a number is not found.** The activity's files are addressed by a number after
  the file area; a text there was read as item 0, which the course defaults, the poster image and the end screen use,
  and digits followed by text as that number. Every address the activity and its content types build is unchanged.

### Fixed (version `2026112036`)
- **An ffprobe that did not answer its version check is retried by the measuring and caption tasks too.** On a site
  with no other evidence of ffprobe, a version check that timed out on a busy cron node ended those tasks as if the site
  had none, and the captions of that video were not extracted until it was viewed again. Now they fail and core runs
  them again, as the upload's finalisation already did.
- **The ffprobe error no longer says the binary was not found when it was there and did not answer.** It now says the
  binary is missing, may not be executed or did not answer its version check, and the task log names which.

### Security (version `2026112035`)
- **A learner's own un-mark no longer deletes their saved answers.** Taking back a completed interaction from the
  player withdraws the completion only; the answer the learner gave (a vote, a form submission, a recording) and its
  files stay, and leave only through the interaction's delete button, which follows the delete settings, or a
  teacher's clear. Before, a crafted request could remove them past those settings.

### Security (version `2026112034`)
- **A learner can take back an interaction they completed only where the interaction lets them delete it.** Un-marking
  a completed interaction from the player, which withdraws its XP and its share of the grade, now follows the
  interaction's "delete before completion" and "delete after completion" settings in the learner's activity state, the
  same rule as the player's delete button; an interaction tracked by hand ("manual") is still marked and un-marked
  freely. Otherwise the un-mark is refused and the completion stays. Teachers' clears and the grading of server-graded
  content types are unchanged.
- **The player draws an interaction's delete button from the activity's current state.** After a save it took the
  state too late, or dropped it when the save sent none, so it could offer a delete the server now refuses.

### Security (version `2026112033`)
- **A `data-href` that is not an absolute address of this site is ignored.** Before, a value that was not an address
  (or was a relative one) was resolved against the current page and could send the browser to a page of this site that
  does not exist. Now the click does nothing.

### Security (version `2026112029`)
- **A viewer of another module no longer gets video metadata lookups.** A learner (anyone not editing) could have the
  server fetch provider metadata in the context of any module of a course, a forum for instance, because a module that
  lists no videos fell back to free lookups under the usual bounds. Now a viewer is answered only in a module that lists
  its videos, and only for the lookups its players build from them; authors are unchanged. A lookup that differs only by
  its `#fragment` is the same lookup, cached and counted once.
- **The metadata fetcher refuses a host name without a dot** (`localhost`, or a service name such as `metadata` or
  `redis` that a cluster resolves internally), as the address asked for and on every redirect, PeerTube's included.
- **The video upload no longer floods the site when a proxy refuses every chunk.** A chunk refused as too large is sent
  again smaller after a wait, never below the server's smallest chunk (256 KiB): at that size the upload stops and says a
  part of the file is larger than the server accepts. A range the server corrects is retried after a wait too, and the
  upload stops after five corrections in a row without a chunk written.
- **Captions extracted on one node are seen by another that waited for them.** The extraction reads the captions
  manifest from the file pool once it holds the video's lock, and the `embeddedcaptions` cache no longer keeps a copy in
  the process, so a cron run does not read a video again (or mark it failed) just after another node finished it. An
  extraction that runs out of time keeps the captions an earlier read wrote for the tracks it did not reach.
- **The upload panel's check no longer runs ffprobe in the web request.** It reads the recorded ffprobe status, as the
  activity page does. Captions read in the browser write the same capped WebVTT timestamps as the server.

### Security (version `2026112030`)
- **Embed code fetched from a provider keeps no `class`, `style`, `id` or `data-*` attribute, and no relative
  address.** The code the iframe content type fetches from a provider, and the answers a player reads, lose those
  attributes on every element, and a `src` or `data` address that does not name a host is removed. Some embeds may
  look plainer than the provider styled them; their size still comes from the provider's width and height.
- **The edit and report shortcuts follow only a page of this site.** The quick settings and report links on the
  course page, the activity's navigation bar and the manage page open their address only when it is an http or https
  page of this site; anything else is ignored.
- **The Bunny Stream, DynTube, SoundCloud, Rutube, Rumble and SproutVideo players embed only from their provider's
  own hosts.** An answer naming an address on any other host, or with a user name or password in it, is treated as
  a failed lookup. A Rutube answer without plain numeric sizes keeps the 16:9 frame instead of an undefined one.
- **The iframe content type's preview shows a provider's embed code that holds no tag as text.** It was read as a
  selector of the editing page.

### Security (version `2026112031`)
- **Every content type refuses to save an interaction of a type the site may not use.** Some content types save
  through code of their own, and those let an editor save an interaction of a paid type that is not activated, or
  create one with no type at all from a form no enabled content type declares. Every save is now refused in those
  cases; opening an existing interaction of a locked type in the editor works as before.
- **The nightly progress repair forgets learners with their activity, their course and their account.** Its list
  of learners to try again kept their entries after the activity or the course was deleted, after a course reset
  of completion data and after the account was deleted; each of those now removes them. The privacy declaration
  of the table now names the entry's key, which identifies the activity and the learner.
- **A course's default poster image and end screen are served only to those who may author them.** The files
  saved on the course's Interactive Video settings page were readable at their course-level address by anyone (the
  poster) or by anyone who could enter the course (the end screen). They are now served only to a user who can
  enter the course and holds `mod/interactivevideo:manage` or `mod/interactivevideo:addinstance` there.
  Activities keep their own copies, so what learners see is unchanged.
- **The activity card prints a section name and a subsection it is given as text,** and the player and the
  editor no longer build page selectors from the playback speed or quality a player reports, nor markup from
  activity names in the import dialogue.
- **A package whose content bank interactions share a file name imports.** Importing an interactions package
  in which two content bank items had the same file name failed and imported nothing; both are now created.

### Security (version `2026112032`)
- **A learner clears their own interaction only where the player offers it.** The server now applies the
  interaction's own _Delete completion_ settings (_Before completion_, _After completion_) against the learner's
  activity completion, and refuses an interaction without automatic completion, as the player already did before
  showing the control. An interaction allowing deletion after completion can still be cleared once it no longer
  counts as completed, which is what the player's own clear does first. A poll, form, reaction or other content
  type that keeps its own records can never be cleared by the learner, whatever its settings; a teacher clearing
  from the report is unaffected.
- **A learner's saved progress no longer records what only the server decides.** An interaction id that is not
  a whole number is refused, a completion time later than now is stored as now, and a posted clear marker is not
  stored.
- **Clearing an interaction takes away all the XP it was worth.** A later save of a completed interaction with a
  lower score kept the higher total but recorded the lower score, so a clear afterwards left the difference in
  the learner's XP and grade. The interaction now keeps its higher score until it is cleared or a grader replaces
  it, and an outcome rated from its score keeps the best attempt as the XP and the grade already did.
- **The first viewer can no longer set a video end inside a skip segment, or at or before the start.** Either
  would change which interactions count for every learner.
- **The completion percentage rule completes the activity exactly when the report says it does.** With two of
  three interactions done and a threshold of 67 %, the report showed 67 % and complete while the course kept the
  activity incomplete; the rule now compares the same rounded percentage.

### Changed
- **The report labels a cleared interaction "Completion cleared".** The icon read "Deleted by instructor", which was
  wrong when the learner cleared or un-marked the interaction themself; Flexbook's report shows the same label.

### Fixed (version `2026112026`)
- **A restore writes a course's Interactive Video settings and per-type defaults only for a user who may manage
  them.** The package's course settings and defaults were written into the destination course for whoever ran the
  restore. They are now written only when the restoring user holds `mod/interactivevideo:manage` in that course
  (a site administrator always does, so a whole-course restore by an administrator is unchanged); otherwise the
  activity restores normally and the course keeps its own settings.
- **A backup no longer carries the name and settings of a content bank item that lives outside the activity's course.**
  An interaction pointing at such an item is still backed up, without that item's metadata; restore treats it as it
  treats an item whose source row is gone.

### Changed (version `2026112027`)
- **The nightly progress repair keeps its place in a table of its own, not in the plugin settings.** The task
  _Repair interactive video progress records_ used to store where it stopped, when it last ran and the learners
  to try again as plugin settings, rewriting them after every 1000 rows it read; each rewrite made every web node
  of a cluster reload the plugin's settings. They are now rows of a new table, `interactivevideo_reconcile`, and
  the settings are never touched during a run. The upgrade moves the stored values into the table and removes the
  old settings (`reconcile_cursor`, `reconcile_lastrun`, `reconcile_lastfull`, `reconcile_retry`), so a site
  upgraded while a sweep was half done carries on where it was. The table names learners (those whose repair
  failed, at most 500, each kept for a few nights at most), so the privacy provider declares it and a privacy
  deletion for a learner or an activity removes their entries. What the task repairs is unchanged.
- **New setting: _Progress repair: windows per run_ (`reconcilemaxwindows`).** Under _Site administration >
  Plugins > Activity modules > Interactive video > General settings_. One nightly run reads at most this many
  windows of 1000 rows (500 by default, the value it always used; from 1 to 10000) before it stops and leaves the
  rest to the next night; it still also stops after 15 minutes. `cli/reconcile_completion.php` gains
  `--max-windows=N` to cap a run by hand; without it the command line reads every window, as before, since it
  cannot resume a stopped run.

### Fixed (version `2026112028`)
- **A content type's own records in the shared log are written only through its own services.** Several content
  types keep their records in `interactivevideo_log` (votes, form submissions, posts and reactions) and check them in
  services of their own, but the module's generic writes did not know those rules: `save_log` wrote any column the
  browser named, `upload_recording` attached a file to such a row, and a learner's save of the interaction's
  completion created or overwrote the row with the browser's details, or deleted it on an un-mark. A content type
  now declares `public $ownslog = true;` on its main class; `save_log` and `upload_recording` refuse its
  interactions (`ownedlogitem`), and a learner's completion save leaves its log rows alone while saving the
  completion, XP and grade as before. Teacher clears, progress deletion and privacy erasure still delete those rows.
  See `docs/server-graded-items.md`. Nothing changes until a content type declares it.
- **The player page no longer lets any link choose the site theme.** `view.php` forced whatever installed theme the
  `forcetheme` parameter named, for every viewer. It now honours the parameter only when the site allows a theme in
  the URL (`allowthemechangeonurl`), when it names the theme the activity itself forces, or when it names Boost,
  core's base theme, which format_mtube's "Force Boost theme" option asks for when it opens an activity; otherwise
  the page keeps its usual theme.

### Fixed (version `2026112025`)
- **The completion reconciler can repair interactions that keep no log row, when an operator asks.** Its repair
  starts from the log, so an interaction completed without a log row (a mark-as-done interaction, or any whose
  completion detail has no details) that lost its id from the completed list while its detail stayed was never
  looked at. `cli/reconcile_completion.php --repair-from-details` now walks every completion row and puts such an
  interaction back from its detail, with the XP, percentage, completion instant, grade and activity completion the
  repair gives (`[DETAIL]` lines naming each interaction, its completion time and XP). A detail counts only when it
  reads as a finished completion (an analytics watch percentage or a video track in progress does not) of a
  gradable interaction the activity still reaches. It is off by default and the scheduled task never runs it:
  before the completion lock, a rewrite of the details column that raced a learner's un-mark or a teacher's clear
  left the same row, so the option can bring such an interaction back. Run it with `--dry-run` first.
- **The nightly completion repair no longer completes an interaction a content type is still tracking.** It took any
  live completion detail beside a log row as proof of a completion, but local_ivanalytics keeps the watch percentage
  of a gradable analytics interaction as such a detail (with a log row) from the first seconds watched, and
  local_ivvideotrack keeps a track in progress as one (`completed: false`); the repair put those interactions into
  the completed list, with the grade and activity completion that follow. A detail now counts only when it carries
  a completion time and nowhere says it is unfinished, and `--promote-from-logs` never takes an interaction whose
  detail says it is unfinished. The known limit: a completed analytics interaction keeps a detail without a
  completion time (its own save usually overwrites the player's), so one that lost its id is no longer put back. Rows the
  repair may already have completed are not undone by the plugin: look for an interaction id in `completeditems`
  whose detail in `completiondetails` has no `timecompleted`, `xp` 0 and a `percentage` below the interaction's
  requirement (an analytics interaction tracked by `completionwatchedpercentage` keeps it in its `char1`), or whose
  detail says `completed: false`.

### Security (version `2026112023`)
- **A learner's video metadata lookup is limited to the activity's own videos.** The player's provider lookup
  (`get_from_url`) fetched any address on an allow-listed provider host for anyone who could view an activity, and
  kept up to 2 MiB of each answer in the shared cache for an hour. A viewer who is not editing the activity now gets
  only the lookups its players build from the stored video and its video track interactions; authors keep the free
  form. A JSON answer is kept only up to 64 KiB, a page only from the Panopto and Viostream hosts whose players read
  one, a failed lookup is remembered for a minute, and each user (each address, for guests) may cause at most 10
  uncached lookups a minute (60 for an author). Another module that loads these players (mod_flexbook) keeps the free
  form under the same bounds until it lists its videos through `\mod_<name>\local\video_sources`; until then its
  viewers are not served from a page host at all.
- An answer preceded by Unicode white space (a no-break space, a line separator) is no longer relayed uncleaned: only
  a body whose first character is `<` passes as it came, and an `html` member that is not a string is dropped.

### Fixed (version `2026112024`)
- **The completion reconciler finishes a save that died after its commit.** A save commits the learner's row and
  only then writes the grade and asks core to update the activity's completion; a request that died in between
  (a timeout, a restart, a failing gradebook or completion observer) left a learner complete in the activity and
  not in the gradebook or the course, until a save that never comes. The nightly reconciler, and the command line
  unless `--skip-state` is given, now finds the learners whose row is complete while core has no completion or an
  incomplete one no teacher overrode, in activities with automatic completion, and writes their grade, outcomes
  and completion (`[STATE]` lines). A stored cursor from an earlier build still resumes. The scheduled run's state
  pass never walks history again: incremental runs read the rows completed since the last run, and the weekly full
  sweep reads only those completed since the previous full sweep began (every row on the very first run), over a
  new index on `timecompleted`. So a scheduled run no longer revisits a completion that became owed without a
  save, for instance after an administrator changes a completion setting; `cli/reconcile_completion.php --full`
  walks every row for that.
- **A clear survives the merge of a learner's duplicate completion rows.** Clearing an interaction now stamps its
  tombstone with the time of the clear, and the merge keeps the interaction cleared unless another row completed
  it after that time, without handing its XP back through the other row's stored total; a merge the clear left
  below the completion rule loses its completion instant. Clears recorded before this change count as later than
  any completion.
- The repair reads at most two completion rows under the learner's lock and skips a learner who has two, as the
  window's probe does, instead of repairing whichever row the database returned first.

### Security (version `2026112016`)
- **Activity and interaction names stay text wherever a page puts them into an attribute or a dialogue.** A quote
  in a name, or a name written with numeric entities such as `&#60;`, could end an attribute or become markup in
  the course card's image text and labels, the course page's report dialogue title, the sidebar's tooltip, the
  import dialogue's fields and the report's filters. The JSON a page hands its script in a hidden field is encoded
  so no entity in it decodes into markup, and the start screen's poster address can no longer end its `url()`.
- The manage page's table and the player's sidebar tooltip decode an activity name to text and escape it before it
  reaches markup, so a quote or a numeric-entity name no longer ends an attribute or becomes a tag there; the course
  page reads a card's name with `attr()`, so a name such as `123` or `null` is no longer coerced.
- A caption language whose code holds a quote no longer stops the player from starting, and a Bunny Stream link
  dropped on a course page is recognised only from its two video hosts.

### Security (version `2026112017`)
- **The provider fetcher checks every redirect hop of a PeerTube fetch too.** A redirect to an IP literal (`::`,
  `fd00:ec2::254`, `169.254.170.2`, ...) is refused, as is any hop with credentials, a port other than 80 and 443, or a
  scheme outside http(s). A gzip answer is no longer inflated in memory before the size cap applies, and a redirect
  with a malformed `Location` ends the fetch with an empty result instead of an exception.
  A compressed answer (a server that ignored `Accept-Encoding: identity`) is refused with a developer notice naming
  the host, and a URL containing a backslash, whitespace or a control character is refused before it is parsed.
  What is refused is an IP literal; a host _name_ that resolves to such an address still passes, and only the
  site's `curlsecurityblockedhosts` stops that. Add `::`, `fe80::/10`, `fc00::/7`, `169.254.0.0/16` and
  `100.64.0.0/10` to it.

### Fixed (version `2026112018`)
- **The activity overview counts only the learners a group tutor may see.** Under separate groups, a viewer of the
  reports without access to all groups now gets the started, completed and ended counts, and the enrolled total they
  are measured against, for their own groups only; one in no group sees zero. Visible groups and no groups are unchanged.
- **The overview and the activity card keep every interaction of an untrimmed video.** An end time of 0 means no trim,
  as it does for grading and completion, instead of dropping every interaction; the overview also matches content
  types exactly rather than by substring.

### Fixed (version `2026112019`)
- **The completion repair no longer lowers a learner's XP.** Merging duplicate progress rows or putting back an
  interaction from its log took the XP from the interactions' details, which older progress keeps without one, so the
  grade could fall on every run. The XP the learner already had is now the least they keep; an interaction a teacher
  cleared still loses its XP.
- **Clearing one interaction of a learner's progress updates their completion at once.** The completion percentage,
  the completion date and the activity's completion are worked out again, instead of showing a completion the learner
  no longer has until their next save.
- **The player's start and end times are checked before they are stored.** A value that is not a number, below zero
  or over a week is refused and the stored times are kept; a value too large for the database no longer raises an
  error.

### Security (version `2026112020`)
- **Files are served by where they live.** In an activity, every area that is not deliberately open (`public`, the
  poster image) also asks for the view capability. At course level only the course defaults are served: the poster
  image, open, and the end screen, to anyone who may enter the course. Any other area there, and any other context,
  is not found, where a report reader asking for a log file at course level used to meet an error page. A viewer
  without `mod/interactivevideo:view` in the activity is refused every non-open area, as on the activity's page.
- An interaction is opened and saved only by the form its type registers, and never by the shared base form; the
  row and type the save writes are the authorised ones, whatever a content type's form changed after the parent.
- An interactions package whose content bank interaction names a file it does not hold is refused whole, and the
  upload check is made again under the name the item is created with. Only interactions the import would create
  count: one for a type the editor left out or the site may not use is skipped, as before. A failed import rolls
  back its rows; files already copied stay.
- The cleanup task also removes an antivirus link left without its upload part file.
- The report shows the alternative full name by the viewer's capability in the activity, on both report modes.
- The player and the poster image read only files, never the directory entry of an empty area.

### Security (version `2026112021`)
- **A video provider's answer can no longer run script in the activity.** The oEmbed cleaner now also removes
  comments, processing instructions and anything inside an iframe (a browser and the server's parser read those
  differently), allows only http and https in `src`, `href` and `data`, and keeps an answer's width and height only
  as numbers. The players' metadata lookup cleans the JSON answers it relays, cached ones included; the Bunny,
  SoundCloud, Rumble, Rutube, DynTube and SproutVideo players read the provider's embed without building its markup
  and make their own iframe. The iframe content type checks the padding it stores and escapes it where it prints it,
  and the Rutube, Wistia and SproutVideo players check the video id taken from the link.
  A relayed body that a browser's JSON.parse reads but PHP cannot decode (a byte order mark, a NUL-named member,
  deep nesting) is no longer passed through raw: a JSON-shaped body is relayed only as a cleaned object. Named HTML 5
  references (`&Tab;`, `&colon;`) cannot rebuild a script scheme in an address. The padding is checked again where it
  is printed, for rows saved before the check, and the editor writes it without exponent notation.

### Security (version `2026112022`)
- **A video's embedded captions are read within bounds, outside the upload's finalisation.** The server lists a
  video's streams first and reads only its caption streams (tx3g and WebVTT; never a camera's telemetry or a timecode
  track), at most 16, one at a time, each capped at 40,000 packets and 16 MB of ffprobe output, a packet over 64 KB
  giving no cue; a stream that cannot be read no longer takes the others with it. A 3 KB file that made the old read
  print 31.5 MB and hold 179 MB now prints 6.7 MB and holds 50 MB. The extraction is its own ad hoc task, queued
  after the upload is ready, its event sent and its uploader told, so a crash while reading can no longer cost the
  upload those; and the attempt is recorded before ffprobe runs, so a video whose read died is tried again a day
  later, not on every view. The player page no longer runs ffprobe's version check. Cues are capped at 20,000 per
  track on both sides (was 50,000), and the browser reads at most 16 subtitle tracks and no longer walks a sample
  table's counts past the box that holds them.
- An ffprobe that is installed but fails to run (its version check timed out, crashed or printed nothing) no longer
  refuses uploads as unreadable, and never lets them through unchecked either: the upload is retried, and if ffprobe
  still cannot be run on the task's last attempt the upload is refused as not checked and the uploader told to try again
  later, instead of waiting in the queue until it expires. Only a missing or non-executable ffprobe, on a site where no
  server has one, lets uploads through unchecked, as before. A stored name whose extension the server replaced is cut
  to fit 255 characters, and a caption time the file gives is written within 99:59:59.999.
- A video whose captions are read again after an error keeps the tracks the earlier read found until the new read has
  finished, and keeps a track whose stream fails this time; only tracks the new read no longer finds are deleted. The
  whole caption read of one video is held to five minutes.

### Fixed (version `2026112015`)
- **The conversion in the browser never makes a video bigger than it was for nothing.** A source whose video runs
  below 300 kbps was aimed at 300; it is now aimed at its own rate. When the browser could not read the video's own
  rate, the whole file's rate less its audio caps the target instead of leaving it uncapped.
- **A report that names a learner outside the teacher's groups says why it shows no answers.** The server refuses
  such a list whole (separate groups); the content types got core's error object instead of answers and showed
  nothing, or broke. The page now asks the teacher to reload it, since group memberships changed since it opened.

### Fixed (version `2026112014`)
- **A video the antivirus can never check is refused after about an hour**, with a message to the uploader, instead of
  being sent to the scanner again for two days and then left processing until it expired. With ClamAV on its own
  server, set clamd's `StreamMaxLength`, `MaxFileSize` and `MaxScanSize` to at least the largest video allowed: by
  default clamd refuses anything over 100 MB.

### Security (version `2026112013`)
- **Uploaded videos go through the site's antivirus**, as every other upload does. A threat refuses the video and
  tells the uploader; a scan that fails keeps the received video and tries again later.

### Added (version `2026112013`)
- _Largest upload chunk_ (`maxchunkbytes`), a ceiling on each request of a video upload for sites behind a proxy that
  refuses large requests, and a line on the _Uploaded video_ settings page with the size this server accepts.

### Fixed (version `2026112012`, the report with a detail that has no view, again)
- **The report loads when a completion detail has no report view, whatever content type renders the cell.** Version
  `2026112011` guarded the report's own rewrite of that text; the content type's renderer read it next and failed
  the same way (a game's progress entry, seen on a site with Rajab's Games). The report now gives every renderer an
  empty text.

### Security (version `2026112011`, hardening)
- An interaction of a type the site does not have renders nothing, instead of its stored row.
- The guest account no longer stores an interaction log: every guest is one account, so the row was shared. The
  request is still answered, so a preview, which acts as the guest, goes on.
- Interaction logs are always read from one activity, whatever the caller leaves out.
- The report page refuses more filters than it offers, `forcetheme` accepts only a theme name, and the report asks
  for the login before the capability.
- `mod/interactivevideo:viewreport` carries the personal data risk, and the _Uploaded video checked_ notification
  needs `mod/interactivevideo:addinstance`.
- A CSV list dropped on a course sets only the columns the importer knows.

### Fixed (version `2026112011`)
- **The report loads when a completion detail has no report view** (the progress a game records, for example). One
  such row left the whole table loading for ever.
- **Lists dropped on a course**: a Bunny Stream link takes the duration the provider reports, the grade completion
  rule follows "use grade", the end screen's draft id is an integer, and the course cache is cleared once per
  activity rather than rebuilt for every row.
- Clearing an interaction's data or overriding the XP of a progress row that was deleted meanwhile is refused instead
  of failing; a replaced log keeps its creation time; two recordings saved in the same second get their own address;
  a custom profile field with capitals in its short name appears in the report and its export.
- A restore keeps an empty text empty, writes 0 for a reference it cannot map, and the restored course settings are
  read at once instead of staying behind a cached empty answer.
- Cached interaction rows and course settings are no longer changed by the code that reads them.
- The privacy export leaves out a completion or end time that was never set (it was dated 1970) and covers only
  this module's contexts.
- The upload retries a chunk that was answered by something other than the server (a proxy's page with a 200).

### Changed (version `2026112011`)
- The bundled content types declare Moodle 5.3, as the module does; `local_ivvideotrack`'s catalogue version is
  corrected; the activity index page opens the course overview.
- The README says that an outcome rating needs an outcome with a scale (MDL-88881).

### Security (after version `2026112010`, provider fetches and the upload)
- **A provider fetch checks the allow list on every redirect, caps the answer and accepts only host names.** Core
  followed redirects checking only its own blocked hosts, so an allowed provider could send the server anywhere. The
  fetcher now follows up to three redirects itself, each one checked against the provider's hosts and core's blocked
  hosts and ports; an answer above 2 MiB is abandoned (the transfer is asked for uncompressed, so the cap counts the
  bytes kept); and a host such as `evil.com\.panopto.com` no longer matches
  `*.panopto.com`. An IP address in `allowedfetchhosts` is no longer accepted.
- **Saving an activity judges an uploaded video again when the video rules or the size cap changed since the
  upload**, from its stored measurement. A video that now fails the size cap, or a required rule the uploader cannot
  bypass, is refused; one that would only need an acknowledgement the upload never asked for is accepted.
- **An uploaded video is stored under the extension of the container the server measured**, not the one in the
  uploader's file name. Without ffprobe the name is kept, as before.
- **A login-as session opened from a course cannot write video uploads in another course.**
- **The Embed content type strips scripts, event handlers, `srcdoc`, `javascript:` addresses, `link` elements and
  the containers a browser reads differently from the server's parser (`style`, `svg`, `math`, `noscript`,
  `template` and the like) from a provider's oEmbed html** before the editor stores it. Iframes, video, object and
  blockquote embeds are kept, inline `style` attributes included.

### Fixed (after version `2026112010`)
- An ffprobe timeout while measuring existing videos is retried later instead of being recorded as an unreadable
  video, and ffprobe runs on one thread.

### Security (after version `2026112010`, separate groups on one learner's data)
- **Separate groups now apply to every action on one learner's data**: progress, logs, completion, the XP override,
  the deletion of progress and of one interaction's data, and the files a learner attached. The report already kept
  to the groups a tutor may see; these actions took a learner's id or a record's id and asked only for the
  capability. A role without `moodle/site:accessallgroups` now reaches only the learners it shares a group with, and a
  learner in no group is out of its reach, as in core. A request for the logs of several learners is refused whole
  when one of them is out of reach.
- A learner's own data, visible groups and no groups are unchanged, and so is the preview. An allocated peer reviewer
  still reads the files of the submission they review, whatever groups separate the two.
- The content types that ask through `interactivevideo_util::require_user_access()` (analytics, video track) follow
  the same rule.

### Security (after version `2026112010`, the content bank and the interactions package)
- **An export packs a content bank file only for an item the activity's own interaction names and the exporting user
  may see.** The item id came from the request, and a `false` there packed every item of the course's bank. The
  export no longer leaves files in the temp directory.
- **A restore binds an interaction to a content bank item found by its file only for a restorer who may use that
  item**, and never through the hash of the empty file, which every directory entry carries. An item the restorer may
  not use is rebuilt from the backup instead, which can leave a duplicate in the bank.
- **Importing a content bank interaction into another course copies its item only when the user may add content to
  the destination course's bank**, and leaves no link to the source course's item when the copy is not made.
- **An interactions package writes files only to an interaction's own file areas** (`content`, `itext1` to `itext3`,
  `asset`; a file filed anywhere else is skipped), has its upload permission checked on the name the content bank
  item is created under, and loses the outcome links the course cannot use.

### Fixed (after version `2026112010`)
- An H5P content bank item whose file name contains the word "component" plays again.

### Security (version `2026112010`, what the browser inserts as HTML)
- **The players no longer parse a provider's answer as HTML.** The PeerTube player built its iframe from the instance's
  `embedPath` and the caption and quality menus from the labels a provider reports. The iframe is now built with DOM
  calls and only for a `/videos/embed/` path on the video's own host, and every label is set as text (PeerTube, HLS,
  Mux and the other players share the two menus).
- **The Rutube player accepts messages only from its own Rutube iframe.** Any window holding a reference to the page
  could post quality labels to it.
- **The report shows a user's identity fields as text** (ID number, department and the other standard fields); the
  custom profile fields keep the formatting the server gives them. The report and manage exports read a cell's text
  without parsing it in the page, and learner and activity names are escaped in confirmations, toasts and dialogue
  titles.

### Fixed (version `2026112010`)
- A Bunny Stream link on `iframe.mediadelivery.net` resolves its video id, in the player and in the activity form.
- An interaction's tooltip escapes the ampersand first, so a title with `&` is no longer escaped twice (chapters
  included).

### Fixed (version `2026112009`, a file outside the standard is shown as such without ffprobe)
- **Without ffprobe the upload panel no longer says a failing video meets the standard.** The browser's check kept the
  failures but forced the verdict to a pass, so the panel read "Meets all 8 checks" and "In the standard" over a 4:2:2
  file that fails a required rule. The verdict is now a warning with the reason "not checked" when a rule that is on
  fails: the panel says "Outside the standard", shows the failing chips as information, and keeps the conversion and the
  fixes on offer. A warning with that reason asks for no acknowledgement (`verdict::needs_acknowledgement()`), so the
  check sends no acknowledgement text and the upload goes on with the plain action; the finalisation is unchanged.
- **The captions menu names an embedded track by its two-letter language.** A track tagged with an ISO 639-2 code
  (`eng`, `por`, `spa`, `fra`, `deu`, `ita`, `jpn`, `zho`, `rus`, `ara`, `nld`, `kor` and their bibliographic twins)
  is stored as its ISO 639-1 code, which the player names ("English") instead of printing "ENG". Other three-letter codes are
  kept and `und` stays "no language". A manifest already extracted keeps the old code until it is extracted again (the
  cleanup task followed by the next view, or a new upload).

### Security (after version `2026112008`, the playback window)
- **A viewer without edit rights can no longer narrow an activity's playback window.** The player stores the video's
  length on a first view, and that request let any viewer set an end of one second while none was stored, which took
  every later interaction out of the grade and the completion of the whole class. A viewer may now only fill an end
  that was never set, with a finite value at or beyond the last interaction, and never changes the start. An editor
  writes both as before.

### Fixed (after version `2026112008`, grades and completion)
- **Deleting a learner's progress clears their grade**, and clearing one interaction's data takes that interaction's
  XP off the learner's total and grade. The stored XP was kept as a floor, so the grade stayed. A grade a teacher
  overrode in the gradebook is kept, as core keeps it.
- A guest's first progress save no longer fails.
- An activity created by CSV import with a completion percentage and no extended completion condition no longer fails
  when its completion conditions are shown.

### Security (after version `2026112008`, ids from the browser decide nothing)
- **Clearing one interaction's data reaches only its own activity.** The report's action took the interaction id from
  the request and deleted the learner's log rows for it whatever activity it belonged to. The interaction now has to
  be one of the activity the completion record names, and the log rows are read and deleted by that activity as well.
- **The interaction form no longer takes the id, the context or the type from the browser.** The posted advanced
  settings could carry `contextid` and `id`, which the content types then used to copy an interaction's files into
  the editor's draft area. Those keys are skipped and the values derived on the server are applied after the merge.
  The type comes from the stored interaction when editing and from the form's own content type when creating.
- **The Rich Text save checks that its type is usable** and refreshes the interaction cache, as the other forms do.
- The peer-work score resync follows the stored interaction type, not the posted one.

### Security (after version `2026112008`, file serving)
- **A learner's upload is sent as a download.** Files in the `attachments`, `text1`, `text2` and `text3` areas (what a
  learner attaches or writes in an interaction) were rendered by the browser on the site's own address, so an HTML file
  ran as a page of the site for the teacher or reviewer who opened it. They are now sent as attachments; images and
  audio embedded in a page still show.
- **The copies made for the office and document viewers are sent as downloads too** (`public` area). The external
  viewers fetch the file themselves and are not affected.
- **The video area renders only video and audio.** Any other file stored there is sent as a download.
- **`pluginfile.php` no longer serves the transient `unpacked` import area**, refuses directories, and reads the item
  id as an integer.

### Added (version `2026112008`, embedded captions and the video tools without ffprobe)
- **The captions embedded in an uploaded MP4 play in the player.** A screen recorder's timed text track (tx3g, which
  ffprobe calls mov_text) or a WebVTT track is read on the server with ffprobe and written as one WebVTT file per track
  (file area `embeddedcaptions` in the system context, keyed by the video's content hash, with a manifest and a
  "none found" marker so a video without captions is read once). The finalisation of an upload extracts them; an
  older video gets an ad hoc task (`extract_captions`) the first time it is viewed, and the measuring of old videos
  extracts them too. The player adds them as `<track>` elements to the caption menu, labelled by the file's language
  tag or "Captions 1" when it names none, and served under the activity's own context, only from the activity's own
  video. The daily _Delete video measurements and extracted captions no video uses_ task deletes the captions of a
  video no activity plays any more.
- **The upload keeps the captions.** The HandBrake presets pass every subtitle track through (kept as tx3g, none
  burned in), and the conversion and the lossless fix in the browser read the source's tx3g or WebVTT track from its
  sample tables and write it into the copy as a WebVTT track. The check stage says when a video has embedded captions,
  and the converted stage says whether the copy kept them.
- **ffprobe is optional, and its absence is said.** The uploaded-video settings page and _Reports > System status_
  (`mod_interactivevideo_status_checks()`) say whether ffprobe was found, with its path and version, or how to install
  it. Without it the server measures nothing: an upload is accepted as "not checked" (the size limit still applies),
  the browser's checks are shown as informative only, the rules page says the modes are not enforced, and the
  measuring and caption tasks return at once instead of failing and being retried.
- **ffprobe is judged per node, not per site.** The shared status record keeps one answer for each node (host name,
  state, version, time), written under a core lock; the degraded mode (an upload accepted unmeasured, the browser's check
  informative, the tasks ending quietly) applies only when no node of the site reported a usable ffprobe in the last
  24 hours and no node has been seen with it in the last 7 days (a stamp in the plugin's config that survives a cache
  purge; each node renews its own answer after 12 hours, and an hourly task records every cron node). A node without the binary on a site that has it elsewhere fails its finalisation and measuring and caption
  tasks so core retries them, and the settings line and the system status check list the nodes and name the ones that
  lack it. A captions extraction that failed is read again after 24 hours, and an unreadable file is recorded as such so
  a view does not queue it on every page.

### Changed (version `2026112007`, the conversion never aims above the source)
- **The browser conversion's video target is capped at the source's own video bitrate.** The first try aims at the
  lower of 75 % of the row's ceiling less the audio and the source's average video bitrate; the second, at the lower of
  60 % and 80 % of the source's; both keep the 300 kbps floor. Lessons recorded at 1080p30 with 677 and 1310 kbps of
  video used to come out 1.7 to 2.9 times larger than the original at the same quality. The cap applies when the frame
  is scaled down as well, and the size estimate follows it. A file whose video rate cannot be read keeps the old
  target. No upgrade step.

### Added (version `2026112006`, a lossless fix in the browser)
- **A video that fails only the container or "index first" is fixed without re-encoding.** When the check finds an
  H.264 video, with AAC-LC audio or none, whose only faults are being a MOV or having its index at the end, the
  conversion card offers "Fix the file without re-encoding" in place of the format select and the two cards: the video
  and audio packets are copied as they are into an MP4 with its index first, in the browser's private storage, in
  seconds and with no loss of quality. It needs no encoder, so it works on phones and in Firefox, and only room for
  about 1.05 times the file. The copy is named after the original, as MP4, and goes through the same check and
  converted stage as a converted copy, tagged "Adjusted, no re-encoding". When a track cannot be copied as it is, or
  the server still finds a fault in the copy, the card falls back to the re-encode with a one-line notice.

### Fixed (version `2026112006`, the conversion on phones and in Firefox)
- **A phone whose encoder refuses H.264 High converts in Main or Baseline.** Mediabunny always asked the encoder for
  High, which Chrome on Android refuses even at 720p30, so the card said "Not available here" for every format. The
  browser now tries the profiles the format accepts (its _Video profiles_), High, then Main, then Baseline, and
  converts with the one the encoder accepted. The vendored Mediabunny's Conversion is patched to pass that codec
  string to its encoder (`js/esm/vendor/mediabunny/readme_moodle.txt`).
- **A format the device cannot encode points to one it can.** When the selected format cannot be converted here at any
  allowed profile but a smaller one can, the card says "This device cannot convert to 1080p30. It can convert to
  720p30." with a button that selects it.
- **The "not available" sentences no longer name the browser in use.** The encoder's reason now reads "This device
  cannot produce the H.264 video and AAC audio the standard asks for. Use HandBrake on a computer."; the decoder's and
  the storage's no longer suggest Chrome, Edge or Safari to someone already in one of them.
- **The source's AAC-LC audio is copied instead of encoded** when it has no more channels than the format allows and
  is at most 160 kbps. The video then aims at the format's ceiling less that audio's real bitrate, the estimate uses
  it, and no AAC encoder is needed: Firefox, which has none, can convert most phone recordings. A conversion whose
  audio Mediabunny would drop, or handle otherwise than planned, stops instead of running.

### Fixed (version `2026112005`, course defaults on a cold cache and a slow probe)
- **A new activity starts from the course defaults even when the cache is cold.** The activity form and its appearance
  and behaviour section read the course's saved defaults from the application cache only, so on a fresh web node,
  after a cache purge or an eviction, a new activity got the site defaults although the course had its own. Both now
  read through `interactivevideo_util::get_course_settings()`, which falls back to the database and fills the cache.
- **A slow probe no longer refuses a good video.** The finalisation took an ffprobe timeout for an unreadable file and
  refused the upload, which a loaded node or a cold cron container could cause (seen on the mini cluster: a 163 MB
  MP4 refused after exactly the 30 s timeout, accepted in 3 s on the next run). A timeout is now tried once more with
  three times as long; a second timeout still refuses the file, so a file that hangs ffprobe cannot keep the uploader
  waiting.
- **The video format of a High 4:2:2 or High 10 file reads as a format.** The panel's block box showed the raw
  "high 4:2:2 unknown 4:2:2", untranslated, because the formatter expected a one-word profile. It now shows "High
  4:2:2", leaves out a bit depth the browser could not read, and shows "Unknown" once for a format nothing was read of.

### Fixed (version `2026112004`, the report's user fields in one context)
- **An override on the activity now reaches every report column.** The report decided which identity fields a viewer
  may see in the course context, but selected the identity columns in the module context (the client-side rows) or the
  course context (the paged rows and the export), and decided email in whichever context it was handed. A prohibit of
  moodle/site:viewuseridentity on the activity alone therefore still showed phone1, ID number and the other identity
  fields, and on the paged table the email address, in the header, rows and export. Every arm (the report fields,
  email, the selected identity columns, the sorts and the search) is now decided in the activity's module context, the
  one mod/interactivevideo:viewreport is checked in, and `report_field_visibility` refuses any other context.
  `report_rows::user_fields()` no longer takes a context: it selects in the one the builder decided in. mod_flexbook's
  client-side report hands these calls its module context already and needs no change.

### Changed (version `2026112003`, the processing stage and the upload notifications)
- **The processing stage shows where the server is.** It says "Checking and storing the video on the server. Save
  becomes available when it is done.", without promising a time or inviting the teacher to leave an unsaved activity,
  and a line under it reads "Waiting in the queue", "Reading the uploaded file" with a progress bar, "Checking the
  video" or "Storing the video". The finalisation task keeps core's stored progress, which `upload_status` now returns.
- **The "ready" notification goes only to someone who left.** When the upload panel was being watched as the video
  became ready, nothing is sent then. A minute later the task checks that the panel showed the outcome; if the person
  left first, the "ready" notification is sent then, and otherwise a reminder follows fifteen minutes after the video
  became ready, only if no activity was saved with the video ("... was uploaded but is not saved in any activity yet.
  It is kept for 4 days."). A refusal is still sent at once.
- **Notifications are written in the language the uploader was using** when the upload started, and link to the form
  the upload came from (the activity's edit form, the new activity's form in its section, or the flexbook editor)
  instead of the course page.

### Added (version `2026112003`)
- `interactivevideo_upload` gains `lang`, `cmid`, `section`, `lastpolled`, `usedtime` and `notifiedtime`, declared and
  exported by the privacy provider; `start_upload` takes optional `cmid` and `section`; the ad hoc task _Remind the
  uploader of an unused video_.

### Fixed (version `2026112002`, from the comment audit and the plugins directory review)
- **The report's user columns follow core's visibility rules.** _Report fields_ is now a cap on what the report and
  its CSV or Excel export may show, not a grant: username, ID number, email, phones, department and institution appear
  only when _Show user identity_ lists them and the viewer holds moodle/site:viewuseridentity; city and country only
  when _Hide user fields_ does not hide them or the viewer holds moodle/course:viewhiddenuserfields; a custom profile
  field only as its own visibility allows. A column a viewer may not see is left out of the table, its rows, sorts and
  filters, the email search and the export; on a default site teachers lose the ID number, phone, department,
  institution and username columns.
- Importing or pasting interactions of a type this site does not enable is refused before anything is copied.
- The completion repair stamps `timecompleted` when it brings a learner to the threshold.
- Quick settings "reset to defaults" and the bulk reset read the course defaults from the database on a cold cache,
  and the bulk reset no longer reads options the site defaults omit.
- No HandBrake preset is offered for a row whose ceiling leaves the video under the 300 kbps floor.
- An on-demand measuring run that finds the scheduled task holding the lock queues itself again.
- A repeat upgrade step adds the `cmiduserid` indexes to sites that came from an upstream build numbered past
  2026073000.
- The course reset no longer fails on a course whose activity lost its course module.
- The player modal escapes the page title in the iframe's title attribute.
- The interactions upload refuses a file without `annotations.json`, always cleans up its unpacked files, drops a
  content bank reference the course cannot use, and needs moodle/contentbank:upload to add a bundled item.
- Clearing one interaction tolerates a completion row whose JSON columns are empty.
- A video page created without a video gets `videonotuploaded`.
- The plugins catalog refuses the flexbook target on a site without mod_flexbook.
- A content type module that fails to load no longer holds the player on its spinner.
- Dark mode follows the theme's primary colour.
- Finalising and measuring read the video rules and the size cap from the database.
- Strings shown to users are translatable: the activity card labels, the loading overlay, two close buttons, the
  PeerTube player's messages and the XP override errors; three strings in sentence case.
- `thirdpartylibs.xml` corrected from the libraries' own headers (dash.js 5.0.0 under BSD 3-Clause, DataTables
  Buttons 2.4.0, jQuery UI 1.13.3, RowGroup 1.4.1, Select 1.7.0); the PeerTube embed API (AGPL 3.0) is named.

### Added (version `2026112002`)
- Privacy external locations for Embedly and jsDelivr (scripts the viewer's browser loads) and for the video
  metadata lookups (the video address the server sends to its provider).

### Changed (version `2026112002`)
- `update_ivitems_cache` logs into the activity; the unaccent lookup runs once per request; skip segment `intg`
  values are stored as integers; converted copy names are cut by code point; the browser's index-first check reads
  files that do not start with `ftyp`, as the server does; the content bank picker formats names on refresh; the
  single-reset button is released when its request ends; an out-of-range start time is reset to 0.

### Removed (version `2026112002`)
- The Moodle 4.5 Bootstrap marker, its hook and its polyfill; the unused `video_upload_form` and `flexbook_upload`
  forms; `report_population::first_allowed_group()`; the pre-5.2 transaction fallback of `read_from_primary()`; the
  per-activity delete of video acknowledgements, which are recorded per course.

### Changed (version `2026112001`)
- **Comments audited across the plugin and its tests** (fork mode: only the comments this fork added since upstream
  6f416e7). Comments that contradicted their code were corrected, history and references to the development
  environment were removed, and long rationale was cut to what the code does not say. Code is unchanged; the AMD
  and ESM builds were regenerated because they carry the source comments.

### Added (version `2026112000`)
- **Convert a video to the standard in the browser, beside HandBrake** (docs/video-upload-pipeline.md, P4). When the
  check finds a video outside the standard and every rule it fails is one a conversion fixes (bitrate, index first,
  video codec and format, audio codec and channels, MOV to MP4, resolution and frame rate downward only), the panel
  shows "Bring it to the standard before uploading": a select of the standard's formats the video can reach without
  raising its picture or frame rate, and two equal cards, converting in this browser with Mediabunny (estimated size,
  the quality caveat, "Convert here") and converting in HandBrake (the app, the preset of the format chosen, "Choose
  the converted video"). A video over the size limit only is offered too when its copy would fit. The conversion
  aims at 75 % of the format's bitrate ceiling with a keyframe every 4 s, the frame rate divided by a whole number
  (50 becomes 25) and AAC at 96 kbps stereo or 64 mono, tries again at 60 % when the copy still fails the bitrate rule,
  and points to HandBrake when that fails too. The copy is written with its index first to the browser's private
  storage, never held in memory, then measured and checked like a chosen file; the panel shows it against the
  original with a preview, and offers "Upload the converted video", "Download a copy" and "Back to the original".
  An unfinished upload of a copy resumes from the stored copy after a reload. On a phone the HandBrake card becomes a
  line for the computer, with a tip for recording in the standard, and a video longer than 20 minutes is advised to
  a computer. Unavailable where the browser cannot encode H.264 and AAC, decode the video, write the private storage,
  or has less free space than 1.2 times the copy; the card then says why.
- **Setting `browserconvert`** (_Allow conversion in the browser_, on by default).
- **"Origin" in the report of the videos outside the standard**: "Converted in the browser" for bytes the uploader's
  browser converted. `start_upload` takes an optional `converted` flag, stored in the new
  `interactivevideo_upload.converted` field and copied by the finalisation into the new
  `interactivevideo_videoprobe.origin` field when that has none; nothing decides on it. The privacy export of upload
  sessions includes it.

### Changed (version `2026112000`)
- The Mediabunny bundle carries the conversion (MP4 output, stream target, Conversion, the encoder probes): 395,747
  bytes minified and 102,069 gzipped, against 147,025 and 42,319 before. It is still loaded only once a file is chosen.

### Changed (version `2026111908`)
- **The video upload panel has a new layout.** The chosen file is a row of its own (name, size, dimensions and frame
  rate, "Choose another video"). A video outside the standard shows what it costs first: two bars and a sentence
  with what each full view takes of a student's data plan against the standard. The browser check is a row of chips,
  failures first (a lock on a required rule, a warning on an informative one, a tick on those met); each opens one
  popover with this video against the standard and the fix, a bottom sheet on a phone. A required rule with no
  bypass shows a stop block naming the rule, with "Choose another video" as the only action; a video in the
  standard is one line with "Show details". The intro and the facts move into "How the upload works" once a file
  is chosen. A block the user's role may go past is labelled "Blocked" too.
- **HandBrake presets built from the rules.** `videopresets.php` sends a HandBrake preset file (format of HandBrake
  1.9, which 1.9 and later import) with one preset per accepted-format row HandBrake can produce, or only the row
  named by `row`: MP4 optimised for the web, x264 `slow` at RF 22 with the row's best profile and the level its
  size and frame rate need, a VBV cap below the row's bitrate ceiling, a keyframe every 4 s, the frame rate capped
  at the row's, no crop, and AAC at 48 kHz. Any logged-in user but the guest may download it.
- **HandBrake links where the bitrate fails.** The bitrate's fix, in its popover and in the stop block, links
  HandBrake's download page and the platform's preset for the closest format; "How the upload works" links both
  when a rule is on.
- **The acknowledgement holds only the commitment.** `videoackmessage_default` is now "I have read the points above
  and choose to upload it as it is."; the sentence on storage and delivery moved into the data-plan block. The
  upgrade step of 2026111907 compares the stored setting with the old English text written out, so a site coming
  from an earlier version still gets the empty value back.

### Fixed (version `2026111907`)
- **The video upload panel is translated.** The rule rows showed the evaluator's English tokens ("no", "yes",
  "high 8-bit 4:2:0", "baseline,main,high up to 8-bit 4:2:0") in every language; the web services and the report's
  violations column now show them as lang strings, with the codec and container labels the rules form uses. The
  stored verdicts and acknowledgements keep their tokens unchanged.
- **The acknowledgement text follows the viewer's language.** `videoackmessage` defaulted to the English lang
  string, so installs stored English for everyone. The default is now empty, meaning the built-in text in each
  viewer's language; an upgrade step empties the setting when it still holds the English default, and a text the
  administrator wrote is kept and resolves `{mlang}` tags.
- **The stage badge states the outcome.** After the check it said "Checking" while the rows were listed; it now
  reads "In the standard", "Outside the standard", "Blocked", "Not accepted" or "Not checked".
- **A chunk upload error is a sentence**, not the server's raw code ("writefailed", "noaccess").

### Fixed (version `2026111906`)
- **The JavaScript lints clean.** The twelve eslint warnings inherited from upstream in `amd/src/player/vimeo.js`,
  `amd/src/report.js` and `amd/src/report_base.js` are fixed without a change in behaviour; the completion detail
  XP save is split into private helpers. CI's grunt cap falls from 27 to 15, the "File ignored" notices for the
  vendored libraries `thirdpartylibs.xml` declares.

### Fixed (version `2026111905`)
- **The "Upload video/audio" button shows at once on a file-source activity.** The upload and delete rows load
  hidden until the form has settled, five seconds for a URL source and none for a file source, but the check read
  only the hidden `source` input. With more than one source enabled the source is a select, so every activity waited
  the URL delay. It now reads either element, and picking "File upload" by hand lifts the hiding at once.

### Added (version `2026111904`)
- **Report of the videos outside the standard** (docs/video-upload-pipeline.md, phase P3): _Site administration >
  Plugins > Activity modules > Interactive video > Videos outside the standard_, behind the new capability
  `mod/interactivevideo:viewvideoreport` (manager archetype, system context). One row per activity video that
  fails the current rules (warning, blocked, over a hard limit) or was never measured: course, activity, uploader
  with the identity fields the viewer may see, the rules not met with their modes, size, duration, upload date and
  whether it was acknowledged. Filters by course and status, paged, downloadable in every dataformat. Holders of
  the capability without `moodle/site:config` open it from _Reports_ on their own profile.
- **Re-evaluation when the rules change.** Saving the video rules, or changing the size limit, queues the
  `reevaluate_videos` ad hoc task, which re-applies the rules to every stored measurement without running
  ffprobe again; the daily cleanup also catches a size limit changed outside the settings page. `interactivevideo_videoprobe` gains an `outcome` column, filled from the stored verdicts on upgrade.
- **Measuring existing videos.** "Measure the videos not measured" on the report (needs `moodle/site:config`)
  queues the `measure_videos` ad hoc task, which measures activity videos with no measurement in batches of 20
  and at most 2 GB, fetching each from an object store when needed and recording a file it cannot read instead
  of failing. A video over `videomaxbytes` is recorded as over the limit without being fetched, and the sequence
  stops when the file pool's disk runs low. The
  same in a scheduled task, `measure_unmeasured_videos`, shipped disabled.
- **The measurements are deleted when no file uses them**, by the daily `cleanup_videoprobe` scheduled task,
  which also catches up a re-evaluation that did not run.

### Changed (version `2026111904`)
- **Replacing a video keeps its duration.** When an activity that has interactions on its timeline gets a new
  uploaded video, the new one must last the old one's measured duration within one second; when the old video
  was never measured, or the activity went through a video link in between, it must reach the end of the
  activity's window and its last interaction. The form and
  `lib.php` refuse otherwise and say why. An activity without interactions changes its video freely.
- The upload panel shows the bitrate with its unit (kbps), and sits in the activity form's field column, under
  the _Upload video/audio_ button.

### Added (version `2026111903`)
- **Resumable video upload, the browser side** (docs/video-upload-pipeline.md, phase P2b). The activity
  form's _Upload video/audio_ button opens a panel instead of the core file picker dialogue, in five stages:
  checking the video (measured in the browser with a read-only Mediabunny subset, judged by
  `mod_interactivevideo_check_video`, one row per rule with the value read and how to fix it, the
  acknowledgement when one is needed, the size it would have in the standard), uploading (bytes, speed,
  time left, adaptive chunks, a screen wake lock and a leave warning), no connection (retries with backoff,
  "nothing is lost"), processing and ready. One tab writes a session at a time (Web Locks), the others
  follow it; another browser can continue an upload once its lease has expired. The form lists unfinished
  uploads to continue or discard, and ready ones not used yet. The flexbook editor's video upload opens the
  same panel. The panel's code is TypeScript under `js/esm/src`, loaded through `core/esm!`.
- `mod_interactivevideo_upload_status` and `_list_incomplete_uploads` return the draft of a ready session
  (`draftitemid`, `draftfileurl`); `_list_incomplete_uploads` takes `includeready` and returns each
  session's fingerprint. New fragment `upload_panel` for the flexbook editor.

### Changed (version `2026111903`)
- **An uploaded video enters an activity only through the resumable upload.** Adding or updating an activity
  with an uploaded video is refused, in the form and in `lib.php`, unless the draft's file has a ready upload
  session of the same user in the same course whose verdict passes, or was acknowledged; the video the
  activity already holds always saves. The old upload dialogue (`video_upload_form`) is no longer opened; the
  class stays. The check runs for any source but a URL, decides on the most recent ready session only (an
  acknowledgement must postdate it, and a block needs `mod/interactivevideo:bypassvideorules` at save time),
  and is repeated after the move against what landed in the file area. The video page of a flexbook
  (`classes/main.php`, `classes/fbform.php`) is checked the same way, and a drag-and-drop list is checked whole
  before its first activity is created.

### Added (version `2026111902`)
- **Resumable video upload, server side** (docs/video-upload-pipeline.md, phase P2a). A new table,
  `interactivevideo_upload`, holds one session per video being sent in chunks, owned by its uploader and
  authorised against its course; the chunks are assembled in a part file under the shared dataroot
  (`mod_interactivevideo/uploads`). Six web services: `mod_interactivevideo_start_upload` (start, or resume
  the same file by fingerprint and size; refused above `videomaxbytes`), `_upload_status`,
  `_take_over_upload` (only once the current writer's lease has expired), `_discard_upload`,
  `_list_incomplete_uploads` and `_acknowledge_upload` (records the acknowledgement from the server's
  verdict). The chunks go to a route of the 5.3 router, `POST /mod_interactivevideo/upload/{id}/chunk`,
  which writes each at its offset under a core lock per session after checking its SHA-256, and answers
  with real HTTP statuses (400, 403, 404, 409, 413, 422, 503). The last chunk queues the new ad hoc task
  `finalise_upload` (ffprobe, the video rules, the measurements row, then the uploader's draft area or a
  refusal), which tells the uploader through the new `videoupload` message provider; the new scheduled
  task `cleanup_uploads` expires idle uploads after `uploadretentiondays`. A user has at most three
  unfinished uploads at a time. Covered by the privacy
  provider and the account and course deletion hooks. Nothing user-visible changes yet: the upload page
  and the activity form wiring come with P2b.

### Added (version `2026111901`)
- **Rules for uploaded video, server side** (docs/video-upload-pipeline.md, phase P1). A new _Uploaded
  video_ settings page (`videomaxbytes`, 1 GB; `uploadretentiondays`, 3; `pathtoffprobe`; the
  acknowledgement text `videoackmessage`) and a _Video rules_ page that edits the accepted formats and
  one mode per rule (off, informative, required), stored as one JSON value with a revision. Every rule
  ships off, and the formats are seeded with the four classes of the video standard. One evaluator in
  PHP gives a verdict per rule and overall (pass, warn, block or reject), with the nearest format and
  the size the video would have there; the web service `mod_interactivevideo_check_video` answers it
  for what a browser measured, and an ffprobe runner and an MP4 box reader measure a file on the server.
  Two tables: `interactivevideo_videoprobe` (measurements per content hash, no user data) and
  `interactivevideo_videoack` (who acknowledged a video outside the standard, covered by the privacy
  provider and deleted with the user account). New capability `mod/interactivevideo:bypassvideorules`,
  manager only. ffprobe is a new external dependency of the cron image. Nothing calls the rules yet:
  measuring in the browser and the upload page come with P2.

### Changed (version `2026111900`)
- **Moodle 5.3.1 or later only.** `requires` is 5.3.1 (`2026100501`) and `supported` is `[503, 503]`;
  Moodle 4.5 to 5.2 are no longer supported, and `2026111100` (2.4+) is the last version for them. The
  floor is 5.3.1 rather than 5.3.0 because the uploaded-video work ahead uses the 5.3 router, and 5.3.0
  fails in the router's scopes on a site without Composer's `vendor/` (MDL-90494). CI runs the 5.3 job
  only, and the tests carry their PHPUnit metadata as attributes.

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
  navbar settings and on an institutional theme's navy alike. The repaint now excludes `.navbar`;
  everything else it colours is unchanged.

## [2.5.3] - 2026-12-21
### Changed
- Added Referer header ($CFG->wwwroot) in remote_fetcher::fetch; effectively, fixed thumbnail issue on Vimeo video with restricted domains.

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
- On a new site installed together with content type add-ons, the built-in interaction types started out disabled. Installing now enables every installed type, as the setting's default does.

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
