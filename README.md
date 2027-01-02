Transform your video/audio content into an interactive learning adventure! Add dynamic annotations and interactions like H5P activities, PDFs, HTML games/simulations, rich text, and more. Track every learner’s journey with detailed reports.

## Main Features: ##
- Interactive Content: Add interactions or content types at specific points in the video/audio.
- Inline activity card: When enabled, the activity card on the course page will be displayed with poster image and video can be launched as a popup
- Display Modes: Choose from three display modes for interactions: inline (covering the video), popup (modal), and below the video.
- Customizable Timing: Set the start and end times for the video/audio.
- Distract-Free Mode: Display video/audio in a mode that maximizes focus.
- Completion Tracking: Track completion based on content type: manual, view, or automatic.
- Activity Completion: Set activity completion based on the percentage of interaction completed.
- Experience Points: Award participants experience points after each content/interaction completion.
- Detailed Reports: Access completion reports with details for each interaction.
- Learning Outcomes: Rate the activity's outcomes from the interactions linked to them.
- Mobile Support: Compatible with mobile apps both on Android and iOS.
- Modular Design: Administrators can add, remove, enable, or disable content types as plugins/subplugins. Developers can extend Interactive Video through custom plugins.

**Outcome ratings need an outcome that has a scale.** An interaction rates an outcome through the
gradebook, which rates on the outcome's scale; an outcome without a scale is ignored and gets no rating
(core MDL-88881).

## Supported Sources: ##
- Video/audio file upload
- Video/audio file direct link
- YouTube (public/unlisted)
- Vimeo (public/unlisted/hide from Vimeo/password)
- Dailymotion (public/private/password protected*)
- Wistia (public/password protected)
- Panopto (public)
- Kinescope (anyone/user with private link/user with password)
- PeerTube (public/unlisted/password protected)
- Rutube (public/private)
- Rumble (public/unlisted)
- SproutVideo (public/password protected**)
- Spotify (Podcast episode) (public)
- SoundCloud (public)
- Mux (public/signed playback***)
- Gumlet (public/signed playback***)
- VdoCipher (DRM, per-viewer dynamic watermark****)
- DynTube, Vidyard, Bunny Stream, Viostream and Spotlightr (public)

Each source is offered only when an administrator enables it under _Enabled video sources_.

* Password-protected Dailymotion video must play with original player controls.
** You must use the embed link for the password protected video to work.
*** Signed URLs are passed through as-is. Paste the fully signed watch URL; the plugin does
not mint or refresh tokens, so playback stops when the token expires.
**** The watermark statement configured under Site administration > Plugins > Activity modules >
Interactive Video > Provider APIs is sent with every OTP request, so each viewer sees their own
watermark. Leave it empty for none.

Mux publishes no per-asset title, so the activity name is prefilled with the playback ID
rather than the video's real name - rename it after pasting. Add `?title=Your%20Title` to the
URL to prefill something meaningful instead.

Mux expects the watch URL (`https://player.mux.com/{playbackId}`). A raw
`https://stream.mux.com/{playbackId}.m3u8` still works, but as a plain direct link through the
HTML5 player, without Mux Data analytics, DRM, storyboards or the poster image.

Sites that enforce a Content Security Policy need `cdn.jsdelivr.net` allowed, which is where
both Mux Player and Gumlet's player.js are loaded from.

## Out-of-the-box interaction/content types: ##
- Chapter: Break video/audio into segments.
- Content bank item: Add content from the course's content bank.
- External content: Embed an external content using OEmbed library.
- Skip segment: Skip certain segments of the video/audio.
- Rich text: Text content using the text editor.

## Requirements ##

Moodle 5.3.1 or later, on the 5.3 branch only. Moodle 4.5 to 5.2 are no longer supported: the
last version for them is `2026111100` (2.4+). The plugin depends on no other plugin. The content types under `plugins/`
(chapter, content bank item, external content, rich text, skip segment) ship inside it as
`ivplugin` subplugins.

**ffprobe** (part of FFmpeg) is optional. It measures each uploaded video on the server, which is what
enforces the uploaded-video rules, measures the videos uploaded before them, and extracts the captions embedded
in a video. Install it where the scheduled and ad hoc tasks run (in a cluster, the cron image) and on the web
servers, whose pages and status check report whether it is there and decide whether to queue the caption
extraction (`apt install ffmpeg` on Debian and Ubuntu, `dnf install ffmpeg` on RHEL, `brew install ffmpeg` on
macOS; on Windows download it from ffmpeg.org). Its path is the _Path to ffprobe_ setting, `/usr/bin/ffprobe` by
default. The uploaded-video settings page and _Site administration > Reports > System status_ say whether it was
found on each node it has heard from in the last 24 hours, with its path and version, and warn naming the nodes that
lack it (each node's answer is kept in the `ffprobestatus` application cache).
**Without it on any node** the server measures nothing: an upload is accepted as "not checked", with only the size limit
applied; the browser still shows its checks, as informative only; the rules page says its modes are not enforced;
the report lists the videos as not measured; and no captions are extracted. Replacing the video of an activity that
has interactions needs the new video's measured duration, so it is refused until ffprobe is installed.

**After installing or upgrading**, check that ffprobe runs where cron runs, not only on the web servers:
an uploaded video is measured by an ad hoc task (_Finalise an uploaded video_). When the site has ffprobe but the
node running that task does not, the task fails and is retried, and the video stays "processing" until a node
with the binary runs it.
The chunks of an upload are posted to a route of the Moodle 5.3 router
(`/mod_interactivevideo/upload/{id}/chunk`, or `/r.php/mod_interactivevideo/...` when
`$CFG->routerconfigured` is off); each chunk stays below PHP's `post_max_size` and `upload_max_filesize`
and is at most 16 MB, so the web server's body limit (nginx `client_max_body_size`) must allow that.

**Uploading a video.** The activity form's _Upload video/audio_ button, and the flexbook editor's upload
button, open the resumable upload panel; it is the only way a video file enters an activity. The browser
first measures the file (MP4 and MOV are read in the browser with a read-only build of
[Mediabunny](https://github.com/Vanilagy/mediabunny) 1.61.3, MPL-2.0, vendored under `js/esm/vendor/` and
declared in `thirdpartylibs.xml`; other files are measured by the server after the upload) and shows the
verdict of the video rules before any byte is sent. The file then goes up in chunks that survive a lost
connection, a closed tab, a new login and a change of browser: the form offers an unfinished upload again,
and selecting the same file continues it. When the site has an antivirus enabled (_Site administration >
Plugins > Antivirus plugins_), the received video is scanned on the server before anything else reads it, as
core scans its own uploads: a threat refuses it, and a scan that fails keeps it and tries again for about an
hour, then refuses it. A learner's recording is scanned too, before it is stored. With ClamAV on its own server (_TCP socket_), Moodle sends the whole video to clamd, which
refuses a stream above its `StreamMaxLength` (100 MB by default) as a failed scan, so every larger video would be
refused: set `StreamMaxLength`, `MaxFileSize` and `MaxScanSize` to at least `videomaxbytes`. Saving the activity is refused for a video that did not arrive
this way, or that is outside the standard and was not acknowledged; a video the activity already holds
always saves. The same holds for the video of a flexbook page. Replacing the video of an activity that has
interactions on its timeline also needs a video of the same duration, within one second, since the interactions
are placed at moments of the old one (when the old video was never measured, the new one must reach the
activity's end time and its last interaction, which is also the rule after the activity was switched to a video
link and back to a file); an activity without interactions changes its video freely. Switching an uploaded video to
a video link is not checked: the server cannot know the duration of a linked video. Backup and restore, course copy and import, and
activity duplication copy a video that was already accepted, without the check, by design. The browser needs `crypto.subtle`, so the site must be served over HTTPS (or from
`localhost`).

## Optional content types, paid content types and external services ##

More content types are installed as separate `local_iv*` plugins. Some are free; others are sold by
the original author (https://tmakara.com/shop, https://buymeacoffee.com/tsmakara). This plugin itself
is free and works fully without any of them.

**Paid content types need activation.** A paid content type declares a purchase email setting. On a
site reachable from the internet it must be activated with the email address it was bought with; until
then it cannot be added to an activity, and its existing interactions are hidden from learners and
locked for editing. They still count towards the activity's completion percentage and grade, so a
learner cannot reach 100 % until the content type is activated or removed from _Enabled content types_.
A development, staging or intranet site needs no activation (see below).

**What leaves the site, and when:**

| Service | Sent from | What is sent | Credentials | Without it |
|---|---|---|---|---|
| Licence server of the paid content types (`license.tmakara.com`) | The server, when an administrator saves a purchase email or empties it, and out of band for activated types: the scheduled licensing task and the ad hoc confirmation it, or a page showing the type, queues | The site address, the content type's component name, the purchase email | The purchase email | Paid content types stay inactive; nothing else changes |
| Plugins catalog (`raw.githubusercontent.com`, the author's repository) | The server, from the scheduled licensing task, and from the content types list when no catalog is cached | Nothing but the request | None | The modal lists only what is installed; a failed fetch is retried after 15 minutes |
| VdoCipher API | The server, on every load of a VdoCipher video | The video id, and, when the _VdoCipher watermark_ setting names them, the viewer's full name, email, username, user id and IP address | The VdoCipher API secret (_VdoCipher API token/key_) | VdoCipher videos do not play |
| Video metadata (oEmbed and provider pages) | The server, when an editor adds a video link and when the player asks for a title or poster | The video URL | None | Title, poster and duration are not filled in |
| Video providers (YouTube, Vimeo, and every other source above) | The viewer's browser, which loads the provider's player | What any embedded player receives: the viewer's IP address, browser details and the provider's own cookies | Signed URLs for Mux and Gumlet, pasted by the editor | That source cannot play |
| Embedly (`cdn.embed.ly`), jsDelivr (`cdn.jsdelivr.net`) | The viewer's browser | Script requests | None | Bunny Stream and Viostream need Embedly; Mux and Gumlet need jsDelivr |

Server-side metadata requests go only to the provider hosts the plugin knows, plus the extra hosts an
administrator lists in _Allowed metadata hosts_, and through Moodle's HTTP client, so the site's
proxy and blocked-hosts settings apply. VdoCipher, the licence server, Embedly, jsDelivr, the video
metadata lookups, Bunny Stream and the other video providers are declared as external locations in the privacy provider.

Every request the server sends verifies the other side's certificate. A server with a self-signed or incomplete
certificate chain (some PeerTube instances have one) gives no title, poster or duration. A private certificate authority
is trusted by adding it to the system's certificate store or to PHP's `curl.cainfo`.

The VdoCipher API secret is stored encrypted with the site's own key, a file under `$CFG->secretdataroot` (by default in
the data directory). A database restored on a site without that file cannot read it: enter the secret again there.

The fetcher refuses a URL whose host is an IP address, on every redirect hop. A host _name_ that resolves to an address
Moodle's default blocked-hosts list lets through still passes, and only the site's own _cURL blocked hosts_
(`curlsecurityblockedhosts`) setting stops it. Add `::`, `fe80::/10`, `fc00::/7`, `169.254.0.0/16` and
`100.64.0.0/10` to it.

## Third-party scripts ##

Some video types run the vendor's own player library in the Moodle page. They are loaded only when the video's type is
enabled in the plugin settings and a video of that type is shown or edited.

Pinned to an exact version, with a Subresource Integrity hash (the browser refuses a file that differs):

- Mux Player 3.14.1 from `cdn.jsdelivr.net` (Mux);
- `@gumlet/player.js` 3.0.11 from `cdn.jsdelivr.net` (Gumlet);
- the embed.ly `player.js` 0.1.0 bridge from `cdn.embed.ly` (Bunny Stream and Viostream).

Served by the vendor under an address that does not change per version, so no hash can be pinned and the vendor decides
what runs in the page (an accepted risk): YouTube (`www.youtube.com/iframe_api`), Vimeo (`player.vimeo.com/api/player.js`),
Wistia (`fast.wistia.com`), Dailymotion (`geo.dailymotion.com`), Kinescope (`player.kinescope.io/latest`), SoundCloud
(`w.soundcloud.com`), Spotify (`open.spotify.com`), DynTube (`embed.dyntube.com`), Panopto (`developers.panopto.com`),
SproutVideo (`c.sproutvideo.com`), Vidyard (`play.vidyard.com`), VdoCipher (`player.vdocipher.com`), Rumble
(`rumble.com`) and Spotlightr (the account's own `*.cdn.spotlightr.com` host, taken from the pasted address and
accepted only on that domain).

A site that cannot accept a vendor script running with its own origin disables that video type under _Video sources_
in the plugin settings. The oEmbed answers of the "Embed (iframe)" content type are not scripts: the plugin removes
forms, plug-ins, script addresses and risky permissions from their markup when it fetches the answer, and it asks every
oEmbed endpoint over https. What a teacher then saves in the item is stored as posted, as the rest of the activity's
content is: the capability to edit interactions carries the XSS risk.

## Development, staging and intranet sites ##

Paid content types need no licence activation on a site that is not reachable from the internet,
so a copy of a site can be built and tested with them before the licence is used on the live one.
The plugin decides from the site URL alone, with nothing to configure: `localhost`, loopback and
private addresses, the `.localhost`, `.local`, `.test` and `.wip` domains, the intranet domains
`.intranet`, `.internal`, `.private`, `.corp`, `.home` and `.lan`, and a bare hostname. A public
hostname is never a development site because it starts with `dev.`, `staging.` or `test.`. The
content types list marks such a site with a
"Development site" badge. On a public site the activation is required as before.

## Video sources from other plugins ##

A plugin can provide a video source: a player of its own for the videos of a service, chosen like the built-in
sources. This is the plugin's extension point for video services, and it is a Moodle hook.

1. Implement `\mod_interactivevideo\local\videosource\source` in the providing plugin: the URLs the source takes and
   its player (`type()`, `name()`, `url_patterns()`, `claim_patterns()`, `player_module()`, `available()`,
   `plays_in()`). A source that also owns what an activity of its may store implements
   `\mod_interactivevideo\local\videosource\activity_source`, which extends it: see below. The interfaces document each
   method.
2. Register it for `\mod_interactivevideo\hook\video_sources` in the plugin's `db/hooks.php`, and have the callback
   call `$hook->add_source(new my_source())`.
3. An administrator ticks the source under _Video sources_ (`videosources`) for it to be offered: until then it takes
   no URL in a form. The tick decides what new videos may be chosen, not what is published: an activity that already
   stores the source's type keeps playing with the source's player while the source is installed, and stops being
   played by it when the providing plugin is uninstalled. What a source's web service answers for a video that is not
   the stored one (a preview, a picker) is the source's to refuse while it is not ticked, with
   `registry::is_ticked()`. A source that provides one of the types built into this plugin (`vimeo`, say) is governed
   by that type's existing tick.

What the plugin enforces on a source:

- `type()` is lower-case letters, digits and underscores, starting with a letter, and one source provides it.
- `player_module()` is an AMD module of the providing plugin itself.
- `url_patterns()` and `claim_patterns()` are regular expression sources without delimiters, none empty, matched
  case-insensitively by PHP and by the browser. A URL that matches no claim pattern is played by
  `mod_interactivevideo/player/<type>`.
- A source that breaks one of these is ignored whole, with a developer debugging message. So is whatever a hook callback
  that throws added; the sources of the other plugins stay. An ignored source is asked nothing, `before_save()` and
  `restored()` included, so a provider decides again when it serves the video.

A provider that needs to know what an activity plays, for a web service of its own, asks
`\mod_interactivevideo\local\videosource\activity::require_playback($cmid)` or `require_edit($cmid)`. Both enter the
activity as the current user and answer the stored type and URL; a provider does not read this plugin's tables and
does not take the URL from the request. `require_playback()` admits the guest account wherever it may watch, so a
service that mints anything of value asks `isguestuser()` itself. A service that also answers the form of an activity
that does not exist yet asks `require_add($courseid)`, which asks both capabilities core asks to add one,
`moodle/course:manageactivities` and `mod/interactivevideo:addinstance`. A source's patterns are sent to every viewer
of the pages that play videos, so they hold no secret, and they are sent only where the source's `plays_in()` answers
true.

A source that implements `activity_source` is also asked:

- `form_elements()` and `validate()`, on the activity form, with the course's context and the stored row. A `validate()`
  that throws refuses the submission.
- `posted_video()`, the URL of a video its own controls put in the form, which is then stored as a link of its type.
- `before_save()`, before the activity's row is written on every add and update; an exception refuses the save.
- `restored()`, for each restored activity, with the target course's context and the restoring user. It cannot change
  the row, and an exception does not end the restore.
- `image_url()` and `has_previews()`, for the poster and the animated preview of the activity's card: an animated image
  (`preview`) and, where the source has one, a short silent video in the video's own shape (`clip`), which the card plays
  instead and falls back from. An entry script
  that serves such an image decides each request with `activity::require_poster($cmid)`, which admits whoever is shown
  the activity's card and answers the stored video.

Every registered `activity_source` is asked, ticked or not: each answers only for videos of its own.

A source that takes the activity form's uploads implements `\mod_interactivevideo\local\videosource\upload_source`,
which extends `activity_source`: `upload_panel()` draws the panel as a row of the form and `upload_module()` names the
ES module of the providing plugin that drives it. The panel is drawn only while _Upload destination_
(`uploaddestination`) names the source, the source is ticked under _Video sources_ and says it is available in the
course, and only for a user `activity::require_add()` or `require_edit()` admits; otherwise the form draws its own
panel. The module is handed this plugin's measurement of a chosen file and its page guard, and puts the chosen video
into the form through `posted_video()`'s fields: `docs/upload-interface.md` of the repository is the contract. The
upload itself goes through the source's own services, which decide again.

`activity::open_viewing_session()` opens the viewing session behind _Verified viewing_ for a video of a registered
source. It is opened only for the video the activity stores, at an address a source claims, for a user who may enter
the activity, and never for a guest; the source decides whether the viewer may play the video before it asks. The
player sends its beats with `mod_interactivevideo/player/watch_beats`.

The site's Bunny Stream library (uploading, the library picker, playback grants, captions, the animated preview) is
provided by the companion plugin `local_bunnystream` through this extension point; this plugin keeps only upstream's
public Bunny Stream player, which plays a link to a video anyone can open. Without the companion, an activity that
stores a link to a video of the library plays through that public player, and an activity saved with the library's
upload destination offers this plugin's own upload panel.

**A list of videos dropped on a course page** creates every activity or none. Each library video the course does not use yet costs
two reads of the library, and `local_bunnystream` allows a person 30 a minute, so drop such videos in lists of up to 15.

The player class the module exports is described in `docs/player-interface.md` of the repository.

With no plugin providing a source, nothing in this section applies and no page changes.

## Data stored ##

Twelve tables. The two learner tables, the two watch analytics tables, the video acknowledgements, the video
upload sessions and the retry list of the progress repair hold personal data.

| Table | What it keeps | How long | What removes it |
|---|---|---|---|
| `interactivevideo` | One row per activity: video source and URL, start and end time, completion and display options | As long as the activity | Deleting the activity |
| `interactivevideo_items` | The interactions of an activity: type, timestamp, title, content and settings. No user data | As long as the activity | Deleting the interaction or the activity |
| `interactivevideo_completion` | One row per learner and activity: when they started, finished and completed, experience points, completed interactions, the completion detail of each and the last playback position | Until removed | Deleting the activity; a course reset with _Delete completion data_; a teacher deleting the learner's progress in the report; the learner deleting their own progress, when the activity allows it; a privacy deletion |
| `interactivevideo_log` | One row per learner and interaction: the answer or data the interaction recorded (numbers, short and long texts, attachment references), with files in the `attachments`, `text1`, `text2` and `text3` areas (uploads, editor images, H5P recordings) | Until removed | The same as completion rows, and un-marking the interaction |
| `interactivevideo_settings` | Course defaults for new activities. No user data | As long as the course | Replaced when the course defaults are saved or reset; deleting the course |
| `interactivevideo_defaults` | Course defaults for new interactions, per content type. No user data | As long as the course | Replaced when the defaults of that content type are saved again; deleting that default or the course |
| `interactivevideo_videoprobe` | One row per uploaded video file the server measured (none for a video accepted without ffprobe), keyed by its content hash: what the server measured (container, codecs, size, frame rate, bitrate, duration and the rest, as JSON), the verdict of the video rules on it, its outcome and the rules revision it was computed under, and its origin (`browser` when the uploading browser said it converted the file, else empty; the first origin recorded stays); or, for a file that could not be read for measuring, an error row with no measurement. No user data | As long as any file of the site (an activity's video, a draft, a flexbook item, a backup) has that content hash, and at least a day after the row was last written; it outlives the uploader | The daily _Delete video measurements and extracted captions no video uses_ task |
| `interactivevideo_reconcile` | The working state of the nightly _Repair interactive video progress records_ task: where a run that stopped part-way resumes (`cursor`), when the last run and the last full weekly sweep began (`lastrun`, `lastfull`), and one row per learner whose repair failed (`retry:<activity>:<user>`: the activity, the user, the attempts so far and whether only the grade and completion update is left). At most 500 learners | A retry entry until the repair succeeds or has failed five nightly runs in a row; the rest as long as the plugin is installed | The task itself; a privacy deletion for the learner or the activity |
| `interactivevideo_videoack` | One row per acknowledged upload of a video outside the standard: the user, the course context the upload belonged to (an acknowledgement serves every activity of that course), the video's content hash, the rules it failed with the mode each had, the acknowledgement text shown, the time | Until removed | Deleting the user account or the course; a privacy deletion |
| `interactivevideo_watchsession` | One row per viewing of a video of the site's Bunny Stream library (`local_bunnystream`), opened by the server when it gives the player its playback pair: the user, the activity (`course_modules.id`), a random key the player reports with, the library and video, the video's length as Bunny reports it, the ranges of the video credited during the viewing, the seconds credited and the seconds claimed beyond real time, when it started, last reported and stops being accepted. Nothing is recorded for a guest, a preview of another video or another player | _Keep viewings for_ (90 days by default) after its last report | The _Delete expired video viewings_ task; deleting the activity, the user account or the course; a course reset with _Delete completion data_; deleting the learner's progress (by a teacher in the report, or by the learner); a privacy deletion |
| `interactivevideo_watchsummary` | One row per user and activity: the video it was measured on, its length, the merged ranges the server credited across every viewing (at most 500), the seconds they cover, and the user's allowance of seconds that may still be credited (which keeps several tabs from adding up). The measured-percentage completion rule reads this row only | Until removed. A row of another video starts again when the activity plays a new one | Deleting the activity, the user account or the course; a course reset with _Delete completion data_; deleting the learner's progress; a privacy deletion |
| `interactivevideo_upload` | One row per video being uploaded in chunks: the user, the course, a fingerprint of the file computed by the browser, the file name and size, the bytes received, the state, the lease that lets one browser window write it, the content hash, the verdict of the video rules and the draft item once checked, whether an acknowledgement is pending, why it was refused, whether the browser said it converted the file before the upload (`converted`, a report column only), where the upload started and in which language (`cmid`, `section`, `lang`, for the notification's link and language), when the upload panel last polled it (`lastpolled`), when an activity was saved with the video (`usedtime`) and when the user was notified (`notifiedtime`), the times. While the upload is not finished, the bytes received so far are kept in a part file under `$CFG->dataroot/mod_interactivevideo/uploads/`. A user has at most three unfinished uploads at a time | An unfinished upload, until it has been idle for _Keep incomplete uploads for_ (3 days by default): it is then expired and its part file deleted. A finished one (ready, refused, discarded, expired) for that long plus four days, core's lifetime of an unused draft area | The cleanup task; the user discarding it; deleting the user account or the course; a privacy deletion |

**Watch analytics (Bunny Stream library videos only).** The position the browser reports is never what
completion reads. The player reports what it played every 20 seconds and on pause, end, seek and leaving the
page; the server credits at most the real time elapsed (twice the speed, plus two seconds, once per viewing and
once per user across viewings), only to the user whose viewing it is, only while the activity still stores that
video and the viewing has not expired, and clips every range to the length Bunny reports. The completion rule
_Verified viewing: at least this percentage of the video (%)_ completes the activity when the credited ranges cover N % of its
part of the video (its start and end time; the last second is not required). It is never a grade, and the
older _Watch till the end_ rule is unchanged. YouTube, Vimeo, uploaded files and the other sources are not
measured. A backup with users carries the summaries (read again on restore, never the viewings).

**A converted copy is kept in the uploader's browser, not on the site.** With `browserconvert` on, a video
converted before the upload is written to the browser's Origin Private File System (a private storage area
of the site's origin in that browser, directory `mod_interactivevideo-converted`), never to the server and
never to the dataroot. It stays there until its upload is ready, the person discards the upload, goes back
to the original or cancels the conversion, or it is older than _Keep incomplete uploads for_, when the
upload panel next opens in that browser; an unfinished upload of a copy is resumed from it after a reload.
The person may also download it. Nothing on the site depends on it, and the server never trusts the
browser's word that it converted a file: `converted` and the origin are report columns only, and the copy
goes through the same rules and the same server measuring as any upload.

The two course-level tables are not cleaned when a course is deleted. Grades and outcome ratings go to
the gradebook, activity completion to core's completion tables, an expected-completion date to the
calendar, and logged events to the site's log stores; each of those belongs to its core subsystem.
Viewing an activity, creating, changing or deleting an interaction, deleting progress and overriding
experience points each emit an event, and so do starting, continuing, receiving, discarding and
checking a video upload and acknowledging a video outside the standard.

A ready video is copied into the uploader's draft area (core's `user`/`draft` file area), from which the
activity form saves it; core deletes a draft area left unused for four days.

**Captions extracted from uploaded videos** are kept in the file area `embeddedcaptions` of the system context
(component `mod_interactivevideo`, item 0, path `/<video content hash>/`): one WebVTT file per subtitle track of
the video (`<stream>-<language>.vtt`) and a `manifest.json` listing them, or saying the video has none or could
not be read. They hold course content, not personal data, so the privacy provider declares nothing for them; a
backup leaves them out, since the site the course is restored to extracts them again from the video. They are
kept while an activity's video has that content hash, and at least a day; the daily _Delete video measurements and
extracted captions no video uses_ task deletes the rest. The manifest is also cached in the `embeddedcaptions`
application cache. The tracks are served to whoever may view the activity, at
`pluginfile.php/<activity context>/mod_interactivevideo/embeddedcaptions/<stream>.vtt`, always from the
activity's own video.

**Privacy API.** An export gives the learner their completion rows, their log rows with every file
of the four learner areas, and the activity's own data, and gives any user their video
acknowledgements and video upload sessions, under the course or activity they were made in (the
session rows, not the part file of an unfinished upload, which is the user's own file). A deletion, for
one learner or for the whole activity, removes the completion and log rows and those files, and the
learner's entries on the progress repair's retry list; a deletion for a user or a context removes the
acknowledgements and the upload sessions there, with their part files. The retry list is not exported:
an entry says only that the learner's completion row, exported with the rest, awaits a repair. The
provider declares the five tables column by column, the gradebook and messaging links, and VdoCipher, the licence server, Embedly, jsDelivr, the video metadata lookups, Bunny Stream and the other video providers as external locations.
The video measurements hold no user and are not declared.

**Caches** (all application caches; see "Running this plugin on a cluster"): `userprogress` (a
learner's progress, one hour), `iv_items_by_cmid` (an activity's interactions), `oembed_by_url` (video
metadata, one hour), `interactivevideo_settings` (course defaults), `iv_activation` and
`iv_plugins_catalog` (licensing state and the plugins catalog), `embeddedcaptions` (a video's captions
manifest) and `ffprobestatus` (whether ffprobe is usable, one answer per node).

**Tasks.** _Record whether this node has ffprobe_ (scheduled, hourly) makes the node that runs cron record its own
ffprobe answer, which keeps the site's record current; _Repair interactive video progress records_ (scheduled, nightly) puts back
a completed interaction whose completion detail survived, and finishes the grade and completion a save left undone, reading at most
`reconcilemaxwindows` windows of 1000 rows or 15 minutes a night and keeping its place in
`interactivevideo_reconcile` (`cli/reconcile_completion.php` runs it by hand, with `--max-windows` for a cap of its own); _Refresh Interactive Video
content type licensing_ (scheduled, nightly) refreshes the plugins catalog and queues the
re-confirmation of activations; _Clean up incomplete video uploads_ (scheduled, daily) expires uploads
idle for longer than the retention, deletes their part files and the finished sessions past their
lifetime, and sweeps part files no session owns; _Delete expired video viewings_ (scheduled, daily) deletes the
viewings last reported more than _Keep viewings for_ ago, in one statement; _Delete video measurements and extracted captions no video
uses_ (scheduled, daily) deletes the `interactivevideo_videoprobe` rows whose content hash no file of the site has
any more, queues a re-evaluation when measurements of older rules are left, and deletes the extracted captions of
videos no activity plays any more; _Measure activity videos that have no measurement_
(scheduled, every two hours, **disabled by default**) measures one batch of 20 activity videos that have no
measurement yet (videos from before the upload pipeline, restores, copies and imports). Ad hoc tasks rate outcomes after an interaction's
outcome mapping changes, write the grades, outcomes and completion owed for the duplicate progress rows an upgrade merged
(`settle_merged_progress`), bring the gradebook into step after an activity's grade setting changes,
re-confirm an activation with the licence server, and finalise an uploaded video (`finalise_upload`:
ffprobe, the video rules, the measurements row, the draft area), queued once by the request that
writes the video's last chunk; re-evaluate every stored measurement under the rules in force
(`reevaluate_videos`), queued when the video rules are saved or the size limit changes, without running
ffprobe again; and measure the activity videos not measured, 20 at a time and at most 2 GB fetched per batch
(`measure_videos`), queued from the report below; and extract the captions embedded in an activity video
(`extract_captions`, _Extract the captions embedded in a video_), queued the first time a video with no
captions manifest is viewed. Without ffprobe the measuring and caption tasks end at once and do nothing. A video larger than `videomaxbytes` is recorded as over the
limit from its size alone, without being fetched; the measuring stops when the disk holding the file pool has
less than 5 GB free beyond the next video. The daily cleanup also notices a `videomaxbytes` changed outside the
settings page (`admin/cli/cfg.php`, a forced setting) and re-evaluates. Measuring reads each video once where cron runs: with `tool_objectfs`, a video already moved to
the bucket is copied back to the local pool first, and objectfs removes the local copy again later.

**Report of the videos outside the standard.** _Site administration > Plugins > Activity modules >
Interactive video > Videos outside the standard_ (`mod/interactivevideo/videoreport.php`, capability
`mod/interactivevideo:viewvideoreport`): one row per activity video that fails the current video rules or
was never measured, with the course, the activity, the uploader (the file's user, with the identity fields
the viewer may see under _Show user identity_, or the file's author text when that account is gone), the
rules not met and their modes, size, duration, upload date and whether an acknowledgement exists. "Acknowledged"
means that someone acknowledged these same bytes in the activity's course or in the activity, under whatever rules
were in force then; it does not say that the acknowledgement covers the current verdict. "Origin" reads "Converted in
the browser" for bytes whose uploading browser said it converted them, and is empty otherwise. Filters by course and
status; downloadable in every dataformat. While a re-evaluation is still running, each row already shows its
current status, and a page may hold fewer rows than usual. Administrators find the page in the admin tree; anyone
else holding the capability (a manager) finds it under _Reports_ on their own profile, since core loads a plugin's
admin pages only for holders of `moodle/site:config`. It reads the tables above and core's files table, and
stores nothing.

**Notifications.** The message provider _Uploaded video checked_ (`videoupload`; web notification on
by default, email permitted; offered to users who hold `mod/interactivevideo:addinstance` somewhere, the
capability an upload needs) tells the uploader that a video is ready, ready but waiting for an
acknowledgement, or refused and why. A refusal is sent at once. A ready video is announced at once only when
the upload panel was not being watched as it became ready (no status poll in the last 30 seconds); when it was,
nothing is sent then, and an ad hoc task (_Remind the uploader of an unused video_) sends a reminder fifteen
minutes later if no activity was saved with the video by then. Each message is in the language the uploader was
using when the upload started (the profile language when that one is no longer installed), and links to the form
the upload came from: the activity's edit form, the new activity's form in its section, or the flexbook editor;
the course page when none is known.

**Report fields.** _Report fields_ (username, ID number, email, phones, department, institution, city,
country and custom profile fields) is a cap on the columns the report and its export may show, not a
grant: holding `mod/interactivevideo:viewreport` shows a viewer only the chosen fields core would show
them on its own pages. Username, ID number, email, phones, department and institution appear when the
site's _Show user identity_ lists them and the viewer holds `moodle/site:viewuseridentity` in the activity.
City and country appear unless _Hide user fields_ hides them, in which case the viewer needs
`moodle/course:viewhiddenuserfields`. A custom profile field follows its own visibility: everyone for
_Visible to everyone_, `moodle/site:viewuseridentity` for _Visible to user, teachers and admins_,
`moodle/user:viewalldetails` for _Visible to user_ and _Not visible_. A column a viewer may not see is
left out of their table, its rows, its sorts and filters, and the CSV or Excel export.

## Settings ##

Site administration > Plugins > Activity modules > Interactive video. Every setting is stored as
`mod_interactivevideo/<name>`.

- **General:** `enablecontenttypes` (the content types offered to editors), `videosources` (the video
  sources offered), `defaultvideosource` (file or link), `allowedfetchhosts` (extra hosts video metadata
  may be fetched from), `disablecustomtime` (hide start and end time on the activity form),
  `videosharinginstructions` (text shown at the top of the activity form), `fontfamilies` (fonts offered
  in the editor), `enablecoursesettings` (allow course-level defaults), `reconcilemaxwindows` (_Progress
  repair: windows per run_, 500 by default, from 1 to 10000: how many windows of 1000 rows one nightly
  run of the progress repair reads before it stops and leaves the rest to the next night; it also stops
  after 15 minutes).
- **Appearance:** `defaulttheme`, `allowcustomtheme`, `defaultappearance`, `cardsize`. While `local_bunnystream`
  is available, `defaultappearance` also offers _Animated preview on hover_ (`animatedposter`), the card option that
  plays the animated preview of a video of the site's Bunny Stream library on hover.
- **Behaviour:** `defaultbehavior` (autoplay, pause on blur, letting learners delete their progress,
  preventing skipping and seeking, interaction clicks).
- **Report:** `reportfields` (the user fields the report may show, see _Report fields_ above),
  `reportmaxlearners` (the largest population loaded in one request), `reportexportsyncmax` (the largest
  export built on the server).
- **Provider APIs:** `enableembedly` (load the Embedly library with every activity; Bunny Stream and Viostream videos load it by themselves), `auth_vdocipher` (the VdoCipher API
  secret, stored encrypted), `vdocipher_annotate` (the VdoCipher watermark statement).
- **Uploaded video:** `videomaxbytes` (the largest video an upload may assemble, 1 GB by default; no
  rule mode lifts it), `uploadretentiondays` (days an incomplete upload is kept, 3 by default),
  `pathtoffprobe` (the ffprobe binary, `/usr/bin/ffprobe` by default), `browserconvert` (_Allow
  conversion in the browser_, on by default: the upload panel offers to convert a video outside the
  standard on the uploader's device, beside the HandBrake presets, when every rule it fails is one a
  conversion fixes), `maxchunkbytes` (_Largest upload chunk_, 16 MiB by default: lower it when a proxy in front of
  the site refuses larger requests; the page shows beside it the size each request may carry on that server and
  whether the PHP limits set it), `videoackmessage` (the text a user ticks to go on with a video outside the standard).
- **Watch analytics** (its own page): `watchretentiondays` (_Keep viewings for (days)_, 90 by default, from 1 to
  9999: how long a viewing is kept after its last report; the per-activity summaries completion reads are kept
  until the activity or the user is deleted).
- **Video rules** (its own page, linked from _Uploaded video_): `videorules`, one JSON value holding
  the accepted formats (seeded with 720p and 1080p at 30 and 60 fps, H.264 and AAC-LC in MP4 with the
  index first, average bitrate up to 2700, 3700, 4700 and 6200 kbps), one mode per rule (container,
  video codec, audio codec, resolution, frame rate, bitrate, index first, audio channels: off,
  informative or required, all off by default) and a revision that changes on every save, and also when
  `videomaxbytes` changes, since the size limit is part of every verdict.

Each paid content type adds its own `purchaseemail` setting, stored under that content type's name.

## Capabilities ##

| Capability | Default roles | What it allows |
|---|---|---|
| `mod/interactivevideo:addinstance` | Manager, editing teacher | Add an interactive video to a course |
| `mod/interactivevideo:view` | Guest, student, teacher, editing teacher, manager | Watch the activity and record progress |
| `mod/interactivevideo:edit` | Manager, editing teacher | Add, change and delete interactions |
| `mod/interactivevideo:viewreport` | Manager, editing teacher | See the report of learners' progress, with their names, identity fields and answers (personal-data risk) |
| `mod/interactivevideo:editreport` | Manager, editing teacher | Delete learners' progress and override their experience points |
| `mod/interactivevideo:manage` | Manager, editing teacher | Manage every interactive video of a course in bulk, and the course defaults |
| `mod/interactivevideo:bypassvideorules` | Manager | Go on with an uploaded video that fails a required video rule, after acknowledging it |
| `mod/interactivevideo:viewvideoreport` | Manager (system context) | See the report of the activity videos outside the video standard, with their uploaders' names and identity fields. Queuing the measuring of the videos not measured from it also needs `moodle/site:config` |

## Translations ##

This repository is a fork. The plugins directory entry for `mod_interactivevideo` and its AMOS
component belong to the original author, and translations reach sites through AMOS. The repository
keeps Brazilian Portuguese (`lang/pt_br`) and Khmer (`lang/km`, and in the subplugins) for its own
development, but the release package ships English strings only.

## Installing via uploaded ZIP file ##

1. Log in to your Moodle site as an admin and go to _Site administration >
   Plugins > Install plugins_.
2. Upload the ZIP file with the plugin code. You should only be prompted to add
   extra details if your plugin type is not automatically detected.
3. Check the plugin validation report and finish the installation.

## Installing manually ##

The plugin can be also installed by putting the contents of this directory to

    {your/moodle/dirroot}/mod/interactivevideo

Afterwards, log in to your Moodle site as an admin and go to _Site administration >
Notifications_ to complete the installation.

Alternatively, you can run

    $ php admin/cli/upgrade.php

to complete the installation from the command line.

## Running this plugin on a cluster ##

Everything below is about the environment, not the plugin's settings. Each item fails **silently** if
it is wrong — the activity keeps working, and what breaks is a learner's stored progress.

**0. The dataroot must be shared between nodes, as Moodle requires.** A video upload assembles its
chunks in `$CFG->dataroot/mod_interactivevideo/uploads/`: any web node writes any chunk, under a core
lock per upload, and the finalisation task reads the file from whichever cron container runs it.
Nothing of an upload is kept in `$CFG->localcachedir` or `$CFG->tempdir`.

**1. The MUC stores for this plugin's application caches must be shared between nodes**
(Redis, or anything not per-node). All of its definitions are `MODE_APPLICATION`. The ones that
bite: `userprogress` (a node serves another node's learners progress up to an hour old) and
`iv_items_by_cmid` (a stale interaction list, with no TTL to age it out), then `oembed_by_url`,
`interactivevideo_settings` (course defaults served stale indefinitely) and `iv_activation`
(per-node licensing state, plus redundant calls to the licence server). Moodle will not stop you:
`canuselocalstore` is advisory text in the mapping UI, not a gate, and cache invalidation never
crosses nodes. With `$CFG->cachedir` on shared storage — its documented contract — the default
file store is already shared; the failure mode is the common performance advice of moving cachedir
to node-local disk, or mapping APCu.

**2. If you put PgBouncer in front of PostgreSQL, the connection Moodle writes through must be in
`session` pooling.** The plugin serialises every writer of a completion row with a lock, and with
`$CFG->lock_factory` on `postgres_lock_factory` that lock is a PostgreSQL *session-level* advisory
lock. Under `transaction` pooling the lock is taken on one backend and the release runs on whichever
backend the pooler hands out next: the lock is never released, it excludes nothing, and nothing
anywhere reports it. Core's own lock factory and its DB-session locking rely on the same mechanism,
but Moodle documents no pooling requirement anywhere (its only PgBouncer note concerns
`dbhandlesoptions`), so nothing warns you at install time — this is a property of session-level
advisory locks under pooling, not a setting core checks. The case to watch for is a site that moved
sessions to Redis and then changed the pooler for unrelated reasons.

**3. If you use read replicas (`$CFG->dboptions['readonly']`), the plugin routes its own reads —
excluding its tables is a last resort, not a requirement.**

Every read whose answer decides a write, whose result is published into a shared cache, or that
feeds a completion re-derivation is directed at the primary — through
`mark_tables_for_primary()`, and only on sites that actually have a replica configured. That includes the custom completion rules themselves, so
core re-deriving activity completion — on save, on view, on grade change, on a bulk recalculation —
computes from the primary on every supported branch. The lock is safe too: the PostgreSQL driver
forces every `pg_*lock` statement to the primary, and core has a regression test for it.

Leaving `exclude_tables` unset keeps the report query — the heaviest read of
`interactivevideo_completion`, and display-only — on the replica, which may be the reason the
replica exists. That matches core's own advice for the setting ("should not be used, unless ...
some area of the system is malfunctioning").

One situation still justifies the exclusion (names go **without** the table prefix):

    $CFG->dboptions['readonly']['exclude_tables'] = [
        'interactivevideo_completion',
        'interactivevideo_log',
        'interactivevideo_items',
    ];

**The optional paid content types (`local_iv*`).** Several read and write these tables through
endpoints of their own, outside this plugin's routing — including read-modify-writes of the
completion row — and nothing here can direct those statements. Until they adopt the same
discipline, the exclusion is their only defence on a replica site. The nightly repair task needs no
special treatment: it routes each of its decisive reads to the primary and runs on every branch.

## License ##

2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>; fork changes 2026 Anderson Blaine.
The full licence text is in `LICENSE` (the same text as `COPYING.txt`). Third-party libraries are
listed with their licences in `thirdpartylibs.xml`; all of them are compatible with the GPL v3. One is
not under a permissive licence: `amd/src/libraries/peertube.js` is the PeerTube embed API
(`@peertube/embed-api` 0.2.0, the PeerTube project's client for its player iframe), under the GNU Affero
General Public License v3, which the GPL v3 may be combined with (section 13 of each licence).

This program is free software: you can redistribute it and/or modify it under
the terms of the GNU General Public License as published by the Free Software
Foundation, either version 3 of the License, or (at your option) any later
version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY
WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
PARTICULAR PURPOSE.  See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License along with
this program.  If not, see <https://www.gnu.org/licenses/>.

This project is tested with BrowserStack