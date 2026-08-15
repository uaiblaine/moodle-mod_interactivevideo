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

* Password-protected Dailymotion video must play with original player controls.
** You must use the embed link for the password protected video to work.

## Out-of-the-box interaction/content types: ##
- Chapter: Break video/audio into segments.
- Content bank item: Add content from the course's content bank.
- External content: Embed an external content using OEmbed library.
- Skip segment: Skip certain segments of the video/audio.
- Rich text: Text content using the text editor.

## Optional content types: ##
https://buymeacoffee.com/tsmakara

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

**1. The MUC stores for `userprogress` and `iv_items_by_cmid` must be shared between nodes**
(Redis, or anything not per-node). Both are `MODE_APPLICATION`. With a per-node store — APCu, or a
local `cachedir` — one node serves another node's learners progress that is up to an hour old.

**2. If you put PgBouncer in front of PostgreSQL, the connection Moodle writes through must be in
`session` pooling.** The plugin serialises every writer of a completion row with a lock, and with
`$CFG->lock_factory` on `postgres_lock_factory` that lock is a PostgreSQL *session-level* advisory
lock. Under `transaction` pooling the lock is taken on one backend and the release runs on whichever
backend the pooler hands out next: the lock is never released, it excludes nothing, and nothing
anywhere reports it. Moodle already requires session pooling for its own connection; the case to
watch for is a site that moved sessions to Redis and then changed the pooler for unrelated reasons.

**3. If you use read replicas (`$CFG->dboptions['readonly']`), exclude this plugin's tables.**

    $CFG->dboptions['readonly']['exclude_tables'] = [
        'interactivevideo_completion',
        'interactivevideo_log',
        'interactivevideo_items',
    ];

Names go **without** the table prefix. The lock itself is safe — the PostgreSQL driver forces every
`pg_*lock` statement to the primary, and core has a regression test for it — but the lock only
serialises the writers; it cannot make the row they *read* current.

The plugin pins the reads whose answer decides whether to create a row, so duplicate completion rows,
duplicate resume rows and zeroed progress reaching the shared cache are handled in code. On Moodle
5.2 it uses `mark_tables_for_primary()`; on earlier branches it wraps the read in a transaction, and
only on sites that actually have a replica configured. What is **not** yet pinned is the interaction
list behind the completion percentage, the completion state core re-derives after the grade update,
and the repair job's own scan — so the exclusion above is still the recommended setting.

Excluding `interactivevideo_completion` also moves the report queries back to the primary, which may
be the reason the replica exists; `interactivevideo_log` and `interactivevideo_items` are close to
free.

Until those tables are excluded, leave the **"Repair interactive video progress records"** scheduled
task disabled. It is a repair job whose own scan still reads through the replica, so on a lagging one
it can read a learner's row as missing and act on that.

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