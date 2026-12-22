# Video sources from other plugins

Another plugin can provide a video source: a service whose videos are chosen in the activity form and played like the
built-in ones, with a player that plugin ships. It needs Moodle 4.4 or later. On older versions, and on a site where no
plugin provides a source, nothing in this document applies and no page changes.

## A minimal source

The examples are for a plugin called `local_example`.

`db/hooks.php` registers the callback:

```php
$callbacks = [
    [
        'hook' => \mod_interactivevideo\hook\video_sources::class,
        'callback' => \local_example\hook_callbacks::class . '::add_video_source',
    ],
];
```

`classes/hook_callbacks.php` adds the source:

```php
public static function add_video_source(\mod_interactivevideo\hook\video_sources $hook): void {
    $hook->add_source(new video_source());
}
```

`classes/video_source.php` describes it:

```php
class video_source implements \mod_interactivevideo\local\videosource\source {
    public function type(): string {
        return 'example';
    }

    public function name(): string {
        return get_string('pluginname', 'local_example');
    }

    public function url_patterns(): array {
        return ['^https://video\\.example\\.com/watch/[0-9a-z]+$'];
    }

    public function claim_patterns(): array {
        return $this->url_patterns();
    }

    public function player_module(): string {
        return 'local_example/player';
    }

    public function available(\context $context): bool {
        return true;
    }

    public function plays_in(\context $context): bool {
        return true;
    }
}
```

`amd/src/player.js` exports the player class described in [player-interface.md](player-interface.md).

An administrator then ticks the source under _Video sources_ in the settings of Interactive Video. A new source is
never ticked by itself.

## What the tick decides

The tick decides whether the source is offered for new activities. An activity that already uses the source keeps its
player after the source is unticked, and may be given another URL of the same source. After the providing plugin is
uninstalled, the activity falls back to the built-in player of that type, if there is one.

## What a source must look like

- `type()` has lower-case letters, digits and underscores, starts with a letter, and is provided by one source only. It
  may be a built-in type such as `vimeo`: the source then plays the URLs it claims, the built-in player plays the rest,
  and the tick of that type applies to both.
- `player_module()` belongs to the plugin that provides the source.
- The patterns are valid regular expressions without delimiters, and none is empty.

A source that breaks one of these is ignored, with a debugging message for developers. So are the sources of a plugin
whose hook callback throws. Every plugin's callback is then called again, so a callback should only add sources. The
patterns are sent to every viewer of the pages that play videos, so they must not hold a secret.

## Taking part in the activity

A source that decides which videos an activity may store, or shows a poster of its own, implements
`\mod_interactivevideo\local\videosource\activity_source`:

| Method | When it is called |
|---|---|
| `form_elements()` | When the activity form is built. |
| `validate()` | When the form is submitted. If it throws, the form is refused with a general message. |
| `before_save()` | Before an activity is added or updated, by the form or otherwise. If it throws, the video is not saved. Moodle has by then saved the common settings of an activity being updated, so refuse in `validate()` what can be refused there. |
| `restored()` | Before a restored, duplicated or imported activity is written. If it throws, the restore goes on. |
| `image_url()` | When the activity has no poster of its own. |

Every such source is called for every activity, so it must look at the URL and ignore the videos that are not its own.

The form also opens for a teacher whose enrolment ended, where the course is open to guests. A source that lists private
videos in the form should ask `require_edit()` or `require_add()`, below, before it does.

`image_url()` gives the address of a script of the source, with the variable parts in its parameters and not in its
path. Everyone who sees the activity on the course page receives it, and it may be cached, so it must not be a signed
address.

## Answering for an activity's video

A script or web service of the source, one that signs a playback address for example, asks
`\mod_interactivevideo\local\videosource\activity` first:

| Method | Lets in |
|---|---|
| `require_playback($cmid)` | Who may watch the activity. |
| `require_edit($cmid)` | Who may edit it. |
| `require_add($courseid)` | Who may add an interactive video to the course, and manage activities there. |
| `require_poster($cmid)` | Who is shown the activity on the course page. Use it for images only. |

Those that take a course module answer with the type and URL the activity stores. Answer for that URL, not for one sent
in the request. `require_playback()` lets guests in where the activity does, so check `isguestuser()` if the answer
should not go to them.

## Limits

- The bulk import from a CSV file and dropping a link on the course page recognise the built-in types only.
- The upload field of the form stores files in Moodle. A source cannot replace it.
