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
 * The video sources other plugins provide: which can be used, which are offered, and what a page is told of them.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class registry {
    /** @var string What a source's type looks like. */
    private const TYPE = '/^[a-z][a-z0-9_]*$/D';

    /**
     * The sources that can be used, by type.
     *
     * A source whose type, patterns or player module cannot be used is left out, and so is the second of a type.
     *
     * @return source[]
     */
    public static function sources(): array {
        // Sources need the hook that tells the page of them, which Moodle has since 4.4. Before it there are none.
        if (!class_exists('\\core\\hook\\output\\before_footer_html_generation')) {
            return [];
        }
        $sources = [];
        foreach (self::collect() as $source) {
            $type = '';
            try {
                $problem = self::problem($source);
                if ($problem === null) {
                    $type = $source->type();
                    $problem = isset($sources[$type]) ? "the type '{$type}' is already taken" : null;
                }
            } catch (\Throwable $e) {
                $problem = $e->getMessage();
            }
            if ($problem === null) {
                $sources[$type] = $source;
            } else {
                self::report($source, $problem);
            }
        }
        return $sources;
    }

    /**
     * The sources the hook callbacks add, before any check.
     *
     * A plugin whose callback throws loses its own sources only. Moodle ends a dispatch at that callback, so every
     * callback is then asked again, each with a hook of its own: all a callback does is add its sources.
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
        // The definitions and not the listeners, which load the class of each callback outside the try.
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
                debugging("Interactive Video: the video sources of {$callback} were skipped: " . $e->getMessage(), DEBUG_DEVELOPER);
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
                return 'one of its patterns is not a regular expression';
            }
        }
        // The first part of a class name is the plugin it belongs to.
        $component = (string) strstr(get_class($source), '\\', true);
        $owned = '~^' . preg_quote($component, '~') . '(?:/[A-Za-z0-9_]+)+$~D';
        if ($component === '' || !preg_match($owned, $source->player_module())) {
            return "its player is not a module of '{$component}'";
        }
        return null;
    }

    /**
     * Tell a developer that a source was left out of something.
     *
     * @param source $source The source.
     * @param string $problem What happened.
     * @return void
     */
    public static function report(source $source, string $problem): void {
        debugging('Interactive Video: the video source ' . get_class($source) . ' was skipped: ' . $problem, DEBUG_DEVELOPER);
    }

    /**
     * A source's pattern as a PCRE expression.
     *
     * @param string $pattern The pattern, without delimiters or flags.
     * @return string
     */
    private static function regex(string $pattern): string {
        // The delimiter is a control character, so that a pattern needs no escaping for it.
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
     * Whether a source plays a URL with its own player.
     *
     * @param source $source The source.
     * @param string $url The URL.
     * @return bool
     */
    public static function claims(source $source, string $url): bool {
        return self::matches($source->claim_patterns(), $url);
    }

    /**
     * Whether a type is ticked in the videosources setting.
     *
     * @param string $type The type.
     * @return bool
     */
    public static function is_ticked(string $type): bool {
        return $type !== '' && in_array($type, explode(',', (string) get_config('mod_interactivevideo', 'videosources')), true);
    }

    /**
     * What a source answers about a context. A source that fails answers no.
     *
     * @param source $source The source.
     * @param string $question 'plays_in' or 'available'.
     * @param \context $context The context.
     * @return bool
     */
    private static function answers(source $source, string $question, \context $context): bool {
        try {
            return $source->$question($context);
        } catch (\Throwable $e) {
            self::report($source, $e->getMessage());
            return false;
        }
    }

    /**
     * Whether new videos are taken from a source in a context: it is ticked, plays there and is available there.
     *
     * @param source $source The source.
     * @param \context $context The context.
     * @return bool
     */
    private static function is_offered(source $source, \context $context): bool {
        return self::is_ticked($source->type())
            && self::answers($source, 'plays_in', $context)
            && self::answers($source, 'available', $context);
    }

    /**
     * The names of the sources, by type, as plain text.
     *
     * @return string[]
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
     * What a video type is called: this plugin's own name for it, else its source's, else the type.
     *
     * @param string $type The type.
     * @return string Plain text.
     */
    public static function type_name(string $type): string {
        if (get_string_manager()->string_exists($type, 'mod_interactivevideo')) {
            return get_string($type, 'mod_interactivevideo');
        }
        return self::names()[$type] ?? $type;
    }

    /**
     * The type an offered source gives a URL, or null when none takes it.
     *
     * @param string $url The URL.
     * @param \context $context The context the URL is typed in.
     * @return string|null
     */
    public static function type_for_url(string $url, \context $context): ?string {
        foreach (self::sources() as $type => $source) {
            if (self::is_offered($source, $context) && self::matches($source->url_patterns(), $url)) {
                return $type;
            }
        }
        return null;
    }

    /**
     * What a page that loads players is told: the ticked sources, and the one whose type the page's activity stores.
     *
     * So unticking a source stops new videos and leaves the published ones playing. The list names modules and URL
     * patterns and grants nothing: the source's own services decide who may watch what.
     *
     * @param \context $context The page's context.
     * @return array[] type, module, patterns, claims and offered of each, as player/loader reads them.
     */
    public static function page_data(\context $context): array {
        $sources = self::sources();
        if (!$sources) {
            return [];
        }
        $stored = self::stored_type($context);
        $data = [];
        foreach ($sources as $type => $source) {
            if (($type !== $stored && !self::is_ticked($type)) || !self::answers($source, 'plays_in', $context)) {
                continue;
            }
            $data[] = [
                'type' => $type,
                'module' => $source->player_module(),
                'patterns' => array_values($source->url_patterns()),
                'claims' => array_values($source->claim_patterns()),
                'offered' => self::is_offered($source, $context),
            ];
        }
        return $data;
    }

    /**
     * The type the interactive video of a module context stores, or null when it plays an uploaded file or is none.
     *
     * @param \context $context The context.
     * @return string|null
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
        $type = $DB->get_field('interactivevideo', 'type', ['id' => $cm->instance, 'source' => 'url']);
        return $type === false ? null : (string) $type;
    }
}
