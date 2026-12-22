<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_interactivevideo\local\videosource;

use mod_interactivevideo\hook\video_sources;

/**
 * The video sources other plugins provide, and what of them is offered and told to a page.
 *
 * The sources are collected from the hook on every call: hook callbacks are cached by core, a source answers from its
 * own plugin's state, and nothing is kept here.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class registry {
    /** @var string What a source's type looks like. */
    private const TYPE = '/^[a-z][a-z0-9_]*$/D';

    /**
     * The sources that can be used, by type, in the order they registered.
     *
     * A source that throws while it describes itself, or whose type, patterns or player module cannot be used, is
     * left out whole, as is a second source of a type already taken.
     *
     * @return source[]
     */
    public static function sources(): array {
        $sources = [];
        foreach (self::collect() as $source) {
            $class = get_class($source);
            try {
                $problem = self::problem($source);
                $type = $problem === null ? $source->type() : '';
            } catch (\Throwable $e) {
                $problem = $e->getMessage();
            }
            if ($problem === null && isset($sources[$type])) {
                $problem = "the type '{$type}' is already provided by " . get_class($sources[$type]);
            }
            if ($problem !== null) {
                debugging("mod_interactivevideo ignores the video source {$class}: {$problem}", DEBUG_DEVELOPER);
                continue;
            }
            $sources[$type] = $source;
        }
        return $sources;
    }

    /**
     * The sources the hook's callbacks add, unvalidated.
     *
     * A callback that throws loses its own sources only. Core ends a dispatch at that callback, so the ones after it are
     * reached by asking every callback again, each with a hook of its own; all a callback does is add its sources. Core's
     * list of definitions is read rather than its listeners, which load each callback's class outside the call.
     *
     * @return source[]
     */
    private static function collect(): array {
        $manager = \core\di::get(\core\hook\manager::class);
        $hook = new video_sources();
        try {
            $manager->dispatch($hook);
            return $hook->get_sources();
        } catch (\Throwable $e) {
            $sources = [];
        }
        foreach ($manager->get_callbacks_for_hook(video_sources::class) as $definition) {
            if ($definition['disabled']) {
                continue;
            }
            $callback = $definition['callback'];
            $hook = new video_sources();
            try {
                call_user_func($callback, $hook);
                $sources = array_merge($sources, $hook->get_sources());
            } catch (\Throwable $e) {
                debugging("mod_interactivevideo ignores the video sources of {$callback}: {$e->getMessage()}", DEBUG_DEVELOPER);
            }
        }
        return $sources;
    }

    /**
     * Why a source cannot be used, or null when it can.
     *
     * @param source $source The source.
     * @return string|null
     */
    private static function problem(source $source): ?string {
        if (!preg_match(self::TYPE, $source->type())) {
            return 'its type is not a lower-case name';
        }
        foreach (array_merge(array_values($source->url_patterns()), array_values($source->claim_patterns())) as $pattern) {
            if (!is_string($pattern) || $pattern === '' || @preg_match(self::regex($pattern), '') === false) {
                return 'one of its patterns is empty or is not a regular expression';
            }
        }
        // The first part of a class name is the component it belongs to, so this is the plugin the code came from.
        $component = strstr(get_class($source), '\\', true);
        $owned = '~^' . preg_quote((string) $component, '~') . '(?:/[A-Za-z0-9_]+)+$~D';
        if (!$component || !preg_match($owned, $source->player_module())) {
            return "its player module is not a module of {$component}";
        }
        return null;
    }

    /**
     * A source's pattern as a PCRE expression.
     *
     * @param string $pattern The pattern, without delimiters or flags.
     * @return string
     */
    private static function regex(string $pattern): string {
        // A control character as the delimiter, so a pattern needs no escaping of its own.
        return "\x01" . $pattern . "\x01i";
    }

    /**
     * Whether a URL matches any of the patterns.
     *
     * @param string[] $patterns The patterns.
     * @param string $url The URL.
     * @return bool
     */
    private static function matches(array $patterns, string $url): bool {
        foreach ($patterns as $pattern) {
            if (preg_match(self::regex($pattern), $url) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a source plays a URL with its own player module.
     *
     * @param source $source The source.
     * @param string $url The URL.
     * @return bool
     */
    public static function claims(source $source, string $url): bool {
        return self::matches($source->claim_patterns(), $url);
    }

    /**
     * Whether any registered source plays a URL with its own player module.
     *
     * @param string $url The URL.
     * @return bool
     */
    public static function claimed(string $url): bool {
        foreach (self::sources() as $source) {
            if (self::claims($source, $url)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The types the administrator ticked in the videosources setting.
     *
     * @return string[]
     */
    private static function ticked(): array {
        return explode(',', (string) get_config('mod_interactivevideo', 'videosources'));
    }

    /**
     * Whether the administrator ticked a type in the videosources setting.
     *
     * A source asks this before it takes a new video: playing what an activity already stores does not depend on it.
     *
     * @param string $type The type.
     * @return bool
     */
    public static function is_ticked(string $type): bool {
        return $type !== '' && in_array($type, self::ticked(), true);
    }

    /**
     * Whether a source says its player plays in a context. A source that cannot answer plays nowhere.
     *
     * @param source $source The source.
     * @param \context $context The context.
     * @return bool
     */
    private static function plays(source $source, \context $context): bool {
        try {
            return $source->plays_in($context);
        } catch (\Throwable $e) {
            $class = get_class($source);
            debugging("mod_interactivevideo leaves the video source {$class} out: {$e->getMessage()}", DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * The type the interactive video of a module context stores for its URL.
     *
     * @param \context $context The context.
     * @return string|null The type, or null outside such an activity or when it plays no URL.
     */
    private static function stored_type(\context $context): ?string {
        global $DB;
        if ($context->contextlevel != CONTEXT_MODULE) {
            return null;
        }
        $cm = get_coursemodule_from_id('interactivevideo', (int) $context->instanceid);
        if (!$cm) {
            return null;
        }
        $instance = $DB->get_record('interactivevideo', ['id' => $cm->instance], 'id, source, type');
        return $instance && $instance->source === 'url' ? (string) $instance->type : null;
    }

    /**
     * Whether a source says it can be used in a context. A source that cannot answer cannot be used there.
     *
     * @param source $source The source.
     * @param \context $context The context.
     * @return bool
     */
    private static function available(source $source, \context $context): bool {
        try {
            return $source->available($context);
        } catch (\Throwable $e) {
            $class = get_class($source);
            debugging("mod_interactivevideo treats the video source {$class} as unavailable: {$e->getMessage()}", DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * What the videosources setting calls each source: its name, or its type when it cannot say.
     *
     * @return string[] Plain names, by type.
     */
    public static function names(): array {
        $names = [];
        foreach (self::sources() as $type => $source) {
            try {
                $names[$type] = $source->name();
            } catch (\Throwable $e) {
                $names[$type] = $type;
            }
        }
        return $names;
    }

    /**
     * The sources a new video can be given to: ticked in videosources, playing in the context, and available there.
     *
     * @param \context $context The context a form or a detection runs in.
     * @return source[] By type.
     */
    public static function offered(\context $context): array {
        $ticked = self::ticked();
        return array_filter(
            self::sources(),
            fn(source $source, string $type): bool => in_array($type, $ticked, true)
                && self::plays($source, $context)
                && self::available($source, $context),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * The type an offered source gives a URL.
     *
     * @param string $url The URL.
     * @param \context $context The context the detection runs in.
     * @return string|null The type, or null when no offered source takes the URL.
     */
    public static function type_for_url(string $url, \context $context): ?string {
        foreach (self::offered($context) as $type => $source) {
            if (self::matches($source->url_patterns(), $url)) {
                return $type;
            }
        }
        return null;
    }

    /**
     * What a page that loads players is told: the sources the administrator ticked and, on an interactive video's own
     * pages, the source whose type that activity stores.
     *
     * Unticking a source stops new videos from it and leaves the published ones playing. A source that is unticked or
     * unavailable is told of as not offered: it keeps playing what is stored and takes no new URL. The stored type is
     * an author's to choose, so being told of a source authorises nothing: what a source's player may fetch is decided
     * by the source's own services.
     *
     * @param \context $context The page's context.
     * @return array A list of arrays with type, module, patterns, claims and offered, as player/loader reads them.
     */
    public static function page_data(\context $context): array {
        $ticked = self::ticked();
        $data = [];
        foreach (self::sources() as $type => $source) {
            $isticked = in_array($type, $ticked, true);
            if ((!$isticked && self::stored_type($context) !== $type) || !self::plays($source, $context)) {
                continue;
            }
            $data[] = [
                'type' => $type,
                'module' => $source->player_module(),
                'patterns' => array_values($source->url_patterns()),
                'claims' => array_values($source->claim_patterns()),
                'offered' => $isticked && self::available($source, $context),
            ];
        }
        return $data;
    }
}
