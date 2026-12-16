# The upload panel of a video source: the contract

A video source that takes the activity form's uploads implements
`\mod_interactivevideo\local\videosource\upload_source` (see the README, _Video sources from other plugins_). This file
describes what its panel's module receives and what it hands back. `docs/player-interface.md` is the player's contract.

## Who draws what

The server decides which panel the form shows (`classes/local/videosource/upload.php`):

1. The source named by _Upload destination_ (`uploaddestination`), if it is registered, implements `upload_source`
   with an `upload_module()` of its own plugin, is ticked under _Video sources_, plays in the course and says it is
   available there, and if the current user passes `activity::require_add()` (a new activity) or
   `activity::require_edit()` (an existing one). Its `upload_panel()` draws the row.
2. Otherwise, this plugin's own Bunny Stream panel, while a companion from before `upload_source` registers Bunny
   Stream (until stage S6 of the extension point).
3. Otherwise, this plugin's own upload panel.

A source's row is wrapped in a holder:

```html
<div data-region="interactivevideo-uploadsource" data-type="<type>" data-module="@moodle/lms/<component>/<path>">
    ... the source's row, with an element data-region="interactivevideo-upload" inside ...
</div>
```

The form's script (`amd/src/mod_form.js`) calls `load()` of `js/esm/src/video_upload.ts`, which imports the module
the holder names through the import map and calls its `init()`. A holder whose module is not a plugin's
(`@moodle/lms/<component>/<path>`) or whose type is not a source's type loads nothing.

## The module

The module exports `init(options, kit)` and returns a panel, `{open(): void, reset(): void}`: `open()` when the teacher
presses _Upload video_, `reset()` when the teacher deletes the video from the form.

`options` (`SourcePanelOptions` in `js/esm/src/upload_source.ts`):

- `root`: the element `data-region="interactivevideo-upload"` of the source's row.
- `onReady(video)`: a video is ready to be saved. `video` is a `SourceVideo`: `embedurl` (the URL the activity
  stores), `fields` (values for the hidden fields the source added to the form in `form_elements()`, by name; only
  hidden fields the form already has are filled, and never one of core's or the activity's own, such as `course`,
  `instance`, `type` or `videourl`: `sourceFields()` in `js/esm/src/upload_source.ts` drops them), `title`,
  `filename`, `duration` (seconds measured in the browser, 0 when unknown) and `playable`. `provider` is set by the form to the holder's type, whatever the module says. The form
  fills the URL, the type, the name and the duration when empty, and loads the source's player for a preview.
- `onBlocking(reason)`: a sentence while saving must wait (an upload running), `null` when saving may go on.
- `onWithdrawn()`: the video handed over is gone (discarded, failed): the form empties what `onReady` filled.

`kit` (`UploadKit`): this plugin's own code, so that the checks stay the activity's:

- `measure(file)`: the browser's measurement of a chosen file (`js/esm/src/video_measure.ts`): its duration, whether
  it has a video track, whether the browser decodes it. A source refuses a file by its own limits with it.
- `PageGuard`: a class whose `hold()` makes the browser ask before the page is left and `release()` stops asking
  (`js/esm/src/upload_transport.ts`). A panel holds it while bytes are being sent.

## What the server does with the result

Nothing the panel's markup carries is submitted (its controls have no names). On save, the source's `posted_video()`
reads its hidden fields and answers the URL to store, its `validate()` and `before_save()` decide whether the course may
use that video, and the upload itself went through the source's own services, which decide who may upload, again, on
every request.
