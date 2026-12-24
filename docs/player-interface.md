# Video players: the contract

A video player in this plugin is an AMD module whose default export is a class. The view, the interactions editor,
the activity form and `mod_flexbook`'s content type create one, call it, and listen to its events; nothing else is
shared between them and a service. A plugin that provides a video source (see "Video sources from other plugins" in
the README) writes such a class for its service.

This document lists what those four callers rely on. `amd/src/player/html5video.js` is the shortest complete
implementation to read beside it.

## How a player is chosen

`mod_interactivevideo/player/loader` is the only module that turns a type into a module id:

- `load(type, url, callback, errback)` calls `callback` with the player class. The module is the registered source's
  `player_module()` when the page knows a source of that type and the URL matches one of its `claim_patterns()`, and
  `mod_interactivevideo/player/<type>` otherwise. A source's module that fails to load leaves the video to the
  built-in module. A type that is not lower-case letters, digits and underscores loads nothing.
- `typeFor(url)` answers the type an offered source gives a URL, or `null`. Detection asks it before its own list.

A page is told of a source where the source's `plays_in()` answers true for the page's context, and either the source
is ticked or the page is an activity that stores the source's type. An unticked source is therefore loaded for what
is already published and takes no URL in a form.

Do not build a player's module id anywhere else: `tests/local/videosource/loader_sites_test.php` fails on it.

## Constructor

No arguments. It sets:

| Property | Meaning |
|---|---|
| `type` | The player's type, as stored on the activity. |
| `frequency` | Seconds between two position reports; also the margin used at the end of the trimmed window. |
| `useAnimationFrame` | `true` when the caller must poll `getCurrentTime()` on animation frames because the player sends no time events of its own. |
| `support` | What the controls may offer: `playbackrate`, `quality`, `hideControls`, `password`, each a boolean. A player that knows whether it draws a play control of its own also sets `playcontrol` before `iv:playerReady`: the activity form draws its preview bar under any player that answers `false`, and leaves it out under one that answers `true` or does not answer. |

## Loading

`load(url, start, end, opts)` builds the player in the element whose id is `opts.node` (default `player`) and
resolves nothing the caller waits for: readiness is the `iv:playerReady` event. `start` and `end` are seconds; a
missing or zero `end` means the video's own end.

The keys of `opts` the callers send:

| Key | Sent by | Meaning |
|---|---|---|
| `node` | form, flexbook | Id of the element to build in. |
| `showControls` | view, editor, form, flexbook | Show the service's own controls. |
| `customStart` | view, editor | The page draws its own start screen. |
| `autoplay` | view, flexbook | Start playing once loaded. |
| `preload` | view, flexbook | Fetch the video before the first play. |
| `passwordprotected` | view, editor | The service asks for a password inside its player. Only with `support.password`. |
| `keyboard` | editor | Leave the service's keyboard handling on. |
| `editform` | form | The player is the activity form's preview. |
| `captions` | view | Caption tracks extracted from an uploaded file. Read by `html5video` alone. |

Before `load()` the view also sets `poster` (an image URL), `title` and `doptions` (the activity's display options)
on the instance.

`getInfo(url, node)` builds enough of a player to resolve `{duration, title, posterImage}` for a URL, for the
flexbook form. `getPoster(url)` resolves a poster URL without building a player, and may resolve nothing.

## After loading

These properties are read by the callers once the player is ready:

| Property | Meaning |
|---|---|
| `start`, `end`, `duration`, `totaltime` | The trimmed window, its length, and the video's full length, in seconds. |
| `aspectratio` | Width over height. |
| `allowAutoplay` | What `player/checkautoplay` answered. |
| `live` | The stream has no end. |
| `audio` | The media is audio; the view then calls `visualizer()`. |
| `paused` | The last known paused state. |
| `posterImage` | The service's own poster, when it has one. |

## Methods

A method that asks the service may return a promise; the callers `await` it.

| Method | Contract |
|---|---|
| `play()`, `pause()` | Start and pause. |
| `stop(time)` | Pause at `time`. |
| `seek(time)` | Move to `time`, in seconds of the whole video. Sends `iv:playerSeekStart` with the time it leaves. |
| `getCurrentTime()`, `getDuration()` | Seconds. |
| `isPaused()`, `isPlaying()`, `isEnded()` | Booleans. |
| `mute()`, `unMute()`, `isMuted()` | Sound. |
| `setRate(rate)`, `getRate()` | Playback speed. Called only with `support.playbackrate`. |
| `getQualities()`, `setQuality(quality)` | `{qualities, qualitiesLabel, currentQuality}` and its setter. Called only with `support.quality`. |
| `setCaption(code)` | Show the track with that code from `iv:playerLoaded`; an empty code turns captions off. |
| `destroy()` | Remove the player and its listeners. Sends `iv:playerDestroyed`. |

## Events

Sent with `core/event_dispatcher` on the player's element (`opts.node`), so they bubble to the document. The second
column is the event's `detail`.

| Event | Detail | When |
|---|---|---|
| `iv:playerLoaded` | `{tracks, reloaded}` | The player knows its media. `tracks` is a list of `{label, code}` or `null`, and is what the captions menu shows. |
| `iv:playerReady` | none | The player answers its methods. |
| `iv:playerPlay` | none | Playback started. |
| `iv:playerPlaying` | `{time, rate}` | Playback moved on. |
| `iv:playerPaused` | none | Playback paused. |
| `iv:playerEnded` | none | Playback reached `end`. |
| `iv:playerSeekStart` | `{time}` | A seek leaves `time`. |
| `iv:playerSeek` | `{time}` | A seek arrived at `time`. |
| `iv:playerRateChange` | `{rate}` | The speed changed. |
| `iv:playerQualityChange` | `{quality}` | The quality changed. |
| `iv:playerVolumeChange` | `{volume}` | The volume changed, 0 to 1. |
| `iv:playerBuffering` | none | Playback waits for data. |
| `iv:playerError` | `{error}` | The video cannot be played; the view says so over the video until the next `iv:playerPlay` or `iv:playerPlaying`. |
| `iv:playerDestroyed` | none | `destroy()` ran. |
| `iv:autoplayBlocked` | none, or `{requireVideoBlock}` | The browser refused to start playback by itself. |

## The player kit

Modules of this plugin a provider's player may import, and which therefore keep their exports:

| Module | What it gives |
|---|---|
| `mod_interactivevideo/player/checkautoplay` | Default export `allowAutoplay(element)`. |
| `mod_interactivevideo/player/poster` | `fetchThumbnail(url)`, `fetchPage(url)`, `fetchPageImage(url)`. |
| `mod_interactivevideo/player/embediframe` | `iframeFromHtml(html, allowedHosts)`, `buildIframe(id, src, attributes)`, `aspectRatio(embed)`. A player that embeds a service's iframe builds it with these and never inserts markup a service answered. |
| `mod_interactivevideo/player/watch_beats` | Default export: the sender of watch analytics for a viewing session the server opened, with `activity::open_viewing_session()`. |

## Not decided by this contract yet

- **The upload panel.** `source::upload_module()` is not called: the activity form's upload panel is this plugin's own.
- **The form's own events.** When the form itself puts a video in the URL field (an upload that finished, a video picked
  from the library) or takes it out, it dispatches `mod_interactivevideo:videochosen` on `document`, so what a source
  added to the form can read the field again. The event carries no data.
- **Watch analytics.** `activity::open_viewing_session()` opens a session for any source that claims the activity's
  stored address; the video's id must be a segment of the path of that address (`activity::stores_video()`), so a query
  or a fragment that carries another video's id proves nothing. A source decides before calling it whether the viewer
  may play the video: this plugin records and credits, it does not grant.
- **Content types that load a player themselves.** A content type plugin that builds `mod_interactivevideo/player/` +
  type on its own does not go through the loader, so it does not see a source's player. It should call `load()`.
