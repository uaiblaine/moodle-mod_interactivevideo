# Video players: the contract

A video player is an AMD module whose default export is a class. The activity's view, the interactions editor, the
activity form and the Flexbook content type create one, call it, and listen to its events. A plugin that provides a
video source ([video-sources.md](video-sources.md)) writes such a class for its service.

This document lists what those four callers rely on. `amd/src/player/html5video.js` is the shortest complete
implementation to read beside it.

## How a player is chosen

`mod_interactivevideo/player/loader` is the only module that turns a type into a module id:

- `load(type, url, callback)` calls `callback` with the player class. The module is the source's `player_module()` when
  the page knows a source of that type and the URL matches one of its `claim_patterns()`, and
  `mod_interactivevideo/player/<type>` otherwise. When a source's module cannot be loaded, the built-in one is.
- `typeFor(url, current)` answers the type a source gives a URL, or `null`. The form asks it before its own patterns.

Use the loader wherever a player is needed, instead of building the module's name from the type:
`tests/player_loader_sites_test.php` checks this plugin's own modules.

## Constructor

No arguments. It sets:

| Property | Meaning |
|---|---|
| `type` | The player's type, as stored on the activity. |
| `frequency` | Seconds between two position reports; also the margin used at the end of the trimmed window. |
| `useAnimationFrame` | `true` when the caller must poll `getCurrentTime()` on animation frames because the player sends no time events of its own. |
| `support` | What the controls may offer: `playbackrate`, `quality`, `hideControls`, `password`, each a boolean. |

## Loading

`load(url, start, end, opts)` builds the player in the element whose id is `opts.node` (default `player`) and
resolves nothing the caller waits for: readiness is the `iv:playerReady` event. `start` and `end` are seconds; a
missing or zero `end` means the video's own end.

The keys of `opts` the callers send:

| Key | Sent by | Meaning |
|---|---|---|
| `node` | form, Flexbook | Id of the element to build in. |
| `showControls` | view, editor, form, Flexbook | Show the service's own controls. |
| `customStart` | view, editor | The page draws its own start screen. |
| `autoplay` | view, Flexbook | Start playing once loaded. |
| `preload` | view, form, Flexbook | Fetch the video before the first play. |
| `passwordprotected` | view, editor | The service asks for a password inside its player. Only with `support.password`. |
| `keyboard` | editor | Leave the service's keyboard handling on. |
| `editform` | form | The player is the activity form's preview. |

Before `load()` the view also sets `poster` (an image URL), `title` and `doptions` (the activity's display options)
on the instance.

`getInfo(url, node)` builds enough of a player to resolve `{duration, title, posterImage}` for a URL, for the
Flexbook form. `getPoster(url)` resolves a poster URL without building a player, and may resolve nothing.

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
| `posterImage` | The service's own poster, when it has one. The form stores it and every viewer receives it, so it must not be a signed or private address. |
| `title` | The video's title, when the service gives one. The form writes it in the activity's name. |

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
| `iv:playerError` | `{error}` | The video cannot be played; the view shows its error state. |
| `iv:playerDestroyed` | none | `destroy()` ran. |
| `iv:autoplayBlocked` | none, or `{requireVideoBlock}` | The browser refused to start playback by itself. |

## The player kit

Modules of this plugin that a player of another plugin may import:

| Module | What it gives |
|---|---|
| `mod_interactivevideo/player/checkautoplay` | Default export `allowAutoplay(element)`. |
| `mod_interactivevideo/player/poster` | `fetchThumbnail(url)`, `fetchPage(url)`, `fetchPageImage(url)`. |
