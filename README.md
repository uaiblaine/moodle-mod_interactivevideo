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
- Mobile Support: Compatible with mobile apps both on Android and iOS.
- Modular Design: Administrators can add, remove, enable, or disable content types as plugins/subplugins. Developers can extend Interactive Video through custom plugins.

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

**ffprobe** (part of FFmpeg) is an external dependency of the uploaded-video rules: it measures each
uploaded video on the server. It must be installed where the scheduled and ad hoc tasks run (in a
cluster, the cron image); the web servers do not need it. Its path is the _Path to ffprobe_ setting,
`/usr/bin/ffprobe` by default (`apt install ffmpeg` on Debian and Ubuntu). Without it, a video cannot
be measured on the server.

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
proxy and blocked-hosts settings apply. VdoCipher and the licence server are declared as external
locations in the privacy provider.

## Development, staging and intranet sites ##

Paid content types need no licence activation on a site that is not reachable from the internet,
so a copy of a site can be built and tested with them before the licence is used on the live one.
The plugin decides from the site URL alone, with nothing to configure: `localhost`, loopback and
private addresses, the `.localhost`, `.local`, `.test` and `.wip` domains, the intranet domains
`.intranet`, `.internal`, `.private`, `.corp`, `.home` and `.lan`, and a bare hostname. A public
hostname is never a development site because it starts with `dev.`, `staging.` or `test.`. The
content types list marks such a site with a
"Development site" badge. On a public site the activation is required as before.

## Data stored ##

Eight tables. The two learner tables and the video acknowledgements hold personal data.

| Table | What it keeps | How long | What removes it |
|---|---|---|---|
| `interactivevideo` | One row per activity: video source and URL, start and end time, completion and display options | As long as the activity | Deleting the activity |
| `interactivevideo_items` | The interactions of an activity: type, timestamp, title, content and settings. No user data | As long as the activity | Deleting the interaction or the activity |
| `interactivevideo_completion` | One row per learner and activity: when they started, finished and completed, experience points, completed interactions, the completion detail of each and the last playback position | Until removed | Deleting the activity; a course reset with _Delete completion data_; a teacher deleting the learner's progress in the report; the learner deleting their own progress, when the activity allows it; a privacy deletion |
| `interactivevideo_log` | One row per learner and interaction: the answer or data the interaction recorded (numbers, short and long texts, attachment references), with files in the `attachments`, `text1`, `text2` and `text3` areas (uploads, editor images, H5P recordings) | Until removed | The same as completion rows, and un-marking the interaction |
| `interactivevideo_settings` | Course defaults for new activities. No user data | As long as the row | Replaced when the course defaults are saved or reset |
| `interactivevideo_defaults` | Course defaults for new interactions, per content type. No user data | As long as the row | Replaced when the defaults of that content type are saved again |
| `interactivevideo_videoprobe` | One row per uploaded video file, keyed by its content hash: what the server measured (container, codecs, size, frame rate, bitrate, duration and the rest, as JSON), the verdict of the video rules on it and the rules revision it was computed under. No user data | As long as the row; it outlives the uploader and the activity, so the report of videos outside the standard keeps working | Nothing yet |
| `interactivevideo_videoack` | One row per acknowledged upload of a video outside the standard: the user, the context (the course for a new activity, else the activity), the video's content hash, the rules it failed with the mode each had, the acknowledgement text shown, the time | Until removed | Deleting the user account; a privacy deletion |

The two course-level tables are not cleaned when a course is deleted. Grades and outcome ratings go to
the gradebook, activity completion to core's completion tables, an expected-completion date to the
calendar, and logged events to the site's log stores; each of those belongs to its core subsystem.
Viewing an activity, creating, changing or deleting an interaction, deleting progress and overriding
experience points each emit an event.

**Privacy API.** An export gives the learner their completion rows, their log rows with every file
of the four learner areas, and the activity's own data, and gives any user their video
acknowledgements, under the course or activity they were made in. A deletion, for one learner or for
the whole activity, removes the completion and log rows and those files; a deletion for a user or a
context removes the acknowledgements there. The provider declares the three tables column by column,
the gradebook link, and VdoCipher and the licence server as external locations. The video
measurements hold no user and are not declared.

**Caches** (all application caches; see "Running this plugin on a cluster"): `userprogress` (a
learner's progress, one hour), `iv_items_by_cmid` (an activity's interactions), `oembed_by_url` (video
metadata, one hour), `interactivevideo_settings` (course defaults), `iv_activation` and
`iv_plugins_catalog` (licensing state and the plugins catalog).

**Tasks.** _Repair interactive video progress records_ (scheduled, nightly) merges duplicate
completion rows and puts back a completed interaction whose completion detail survived; _Refresh Interactive Video
content type licensing_ (scheduled, nightly) refreshes the plugins catalog and queues the
re-confirmation of activations. Ad hoc tasks rate outcomes after an interaction's outcome mapping
changes, bring the gradebook into step after an activity's grade setting changes, and re-confirm an
activation with the licence server.

**Report fields.** The report shows the user fields chosen in _Report fields_ (username, ID number,
email, phones, department, institution, city, country and custom profile fields) to everyone who holds
`mod/interactivevideo:viewreport`, whatever the site's _Show user identity_ setting says. Choose them
with that in mind.

## Settings ##

Site administration > Plugins > Activity modules > Interactive video. Every setting is stored as
`mod_interactivevideo/<name>`.

- **General:** `enablecontenttypes` (the content types offered to editors), `videosources` (the video
  sources offered), `defaultvideosource` (file or link), `allowedfetchhosts` (extra hosts video metadata
  may be fetched from), `disablecustomtime` (hide start and end time on the activity form),
  `videosharinginstructions` (text shown at the top of the activity form), `fontfamilies` (fonts offered
  in the editor), `enablecoursesettings` (allow course-level defaults).
- **Appearance:** `defaulttheme`, `allowcustomtheme`, `defaultappearance`, `cardsize`.
- **Behaviour:** `defaultbehavior` (autoplay, pause on blur, letting learners delete their progress,
  preventing skipping and seeking, interaction clicks).
- **Report:** `reportfields` (user fields shown in the report), `reportmaxlearners` (the largest
  population loaded in one request), `reportexportsyncmax` (the largest export built on the server).
- **Provider APIs:** `enableembedly` (load the Embedly library), `auth_vdocipher` (the VdoCipher API
  secret), `vdocipher_annotate` (the VdoCipher watermark statement).
- **Uploaded video:** `videomaxbytes` (the largest video an upload may assemble, 1 GB by default; no
  rule mode lifts it), `uploadretentiondays` (days an incomplete upload is kept, 3 by default),
  `pathtoffprobe` (the ffprobe binary, `/usr/bin/ffprobe` by default), `videoackmessage` (the text a
  user ticks to go on with a video outside the standard).
- **Video rules** (its own page, linked from _Uploaded video_): `videorules`, one JSON value holding
  the accepted formats (seeded with 720p and 1080p at 30 and 60 fps, H.264 and AAC-LC in MP4 with the
  index first, average bitrate up to 2700, 3700, 4700 and 6200 kbps), one mode per rule (container,
  video codec, audio codec, resolution, frame rate, bitrate, index first, audio channels: off,
  informative or required, all off by default) and a revision that changes on every save.

Each paid content type adds its own `purchaseemail` setting, stored under that content type's name.

## Capabilities ##

| Capability | Default roles | What it allows |
|---|---|---|
| `mod/interactivevideo:addinstance` | Manager, editing teacher | Add an interactive video to a course |
| `mod/interactivevideo:view` | Guest, student, teacher, editing teacher, manager | Watch the activity and record progress |
| `mod/interactivevideo:edit` | Manager, editing teacher | Add, change and delete interactions |
| `mod/interactivevideo:viewreport` | Manager, editing teacher | See the report of learners' progress |
| `mod/interactivevideo:editreport` | Manager, editing teacher | Delete learners' progress and override their experience points |
| `mod/interactivevideo:manage` | Manager, editing teacher | Manage every interactive video of a course in bulk, and the course defaults |
| `mod/interactivevideo:bypassvideorules` | Manager | Go on with an uploaded video that fails a required video rule, after acknowledging it |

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
listed with their licences in `thirdpartylibs.xml`.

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