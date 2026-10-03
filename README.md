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

## Optional content types: ##
https://buymeacoffee.com/tsmakara

## Development, staging and intranet sites ##

Paid content types need no licence activation on a site that is not reachable from the internet,
so a copy of a site can be built and tested with them before the licence is used on the live one.
The plugin decides from the site URL alone, with nothing to configure: `localhost`, loopback and
private addresses, the `.localhost`, `.local`, `.test` and `.wip` domains, the intranet domains
`.intranet`, `.internal`, `.private`, `.corp`, `.home` and `.lan`, a bare hostname, and the
`dev.`, `staging.` and `test.` subdomain prefixes. The content types list marks such a site with a
"Development site" badge. On a public site the activation is required as before.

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
feeds a completion re-derivation is directed at the primary — on Moodle 5.2 through
`mark_tables_for_primary()`, on 4.5/5.1 by wrapping the read in a transaction, and only on sites
that actually have a replica configured. That includes the custom completion rules themselves, so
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

2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>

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