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

namespace mod_interactivevideo\local\video;

/**
 * Whether the ffprobe binary the site's pathtoffprobe setting names is usable: the file exists, may be executed, and
 * "ffprobe -version" prints a version line within {@see self::TIMEOUT} seconds (docs/video-upload-pipeline.md, 4.13).
 *
 * **A binary is node-local, so the record is one fact per node, never one for the site.** The shared MUC application
 * cache holds, by path, a map from host name (as core's task manager reads it, gethostname()) to that node's own answer.
 * A node writes only its own entry, read-modify-write under a core lock so a cold cache runs "-version" once and two
 * nodes never overwrite each other. Two questions have two answers:
 *
 * - {@see self::available_here()}: this node's own fresh entry, or the detection now. It says whether this node can probe.
 * - {@see self::site_has_ffprobe()}: whether any node reported the binary within a day. It decides the degraded mode:
 *   the server measures nothing only when no node of the site can, so an upload is accepted unmeasured (a pass "not
 *   checked", {@see verdict::REASON_UNCHECKED}) and the measuring and caption tasks return at once only then. A node
 *   without the binary on a site that has it elsewhere fails its task with ffprobemissing ({@see self::can_run_here()}),
 *   and core retries it, possibly on another node. The finalisation and the tasks also ask why this node cannot probe:
 *   only an absent binary ({@see self::is_absence()}) takes the unchecked pass or ends a task, and a failed answer is
 *   retried.
 *
 * An entry of a binary found is kept {@see self::SITE_TTL} seconds as evidence for the site, but its own node detects
 * again once it is older than {@see self::REFRESH_AFTER}, so the evidence is renewed well before it lapses; any other
 * answer is fresh for {@see self::TTL} seconds. The cache can be emptied (Purge all caches, an upgrade), so a found answer
 * also leaves a durable stamp in the plugin's config, ffprobeseen, written at most every {@see self::SEEN_REWRITE}
 * seconds: the site counts as having ffprobe while a found entry is fresh or the stamp is under {@see self::SEEN_WINDOW}
 * seconds old. A site that has had no ffprobe on any node for that long degrades. The pathtoffprobe setting clears the
 * entries and the stamp ({@see self::path_changed()}). Nodes must have distinct host names; a node with none never records.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ffprobe_status {
    /** @var string The MUC definition. */
    const CACHE = 'ffprobestatus';

    /** @var int How long an answer other than "found" is fresh, in seconds. */
    const TTL = 600;

    /** @var int How long a "found" answer counts as evidence for the site, and how long any entry is listed, in seconds. */
    const SITE_TTL = 86400;

    /** @var int A node detects its own found answer again once it is older than this, in seconds. */
    const REFRESH_AFTER = 43200;

    /** @var int How long the durable stamp of a found answer counts for the site, in seconds: seven days. */
    const SEEN_WINDOW = 604800;

    /** @var int The stamp is not rewritten within this many seconds: a config write invalidates the cache site-wide. */
    const SEEN_REWRITE = 43200;

    /** @var float Seconds "ffprobe -version" may take. */
    const TIMEOUT = 5.0;

    /** @var int Seconds a node waits for the lock of the record; longer than one detection takes. */
    const LOCK_TIMEOUT = 8;

    /** @var string Usable. */
    const FOUND = 'found';

    /** @var string No file at the path. */
    const MISSING = 'missing';

    /** @var string A file that may not be executed. */
    const NOT_EXECUTABLE = 'notexecutable';

    /** @var string The binary did not run, ran out of time, or printed no version line. */
    const FAILED = 'failed';

    /** @var string The site report: every node seen has ffprobe. */
    const SITE_OK = 'ok';

    /** @var string The site report: some node has it and some does not. */
    const SITE_PARTIAL = 'partial';

    /** @var string The site report: no node has it. */
    const SITE_NONE = 'none';

    /** @var string|null The host name a test pretends to run on; null outside tests. */
    private static ?string $testhost = null;

    /**
     * This node's name, as core's task manager reads it.
     *
     * @return string
     */
    public static function hostname(): string {
        if (self::$testhost !== null) {
            return self::$testhost;
        }
        $host = (string) gethostname();
        return $host !== '' ? $host : (string) php_uname('n');
    }

    /**
     * Make this process another node, for a test; null restores the real host name.
     *
     * @param string|null $host The host name.
     * @return void
     * @throws \coding_exception Outside PHPUnit.
     */
    public static function use_hostname_for_tests(?string $host): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('use_hostname_for_tests() is for tests only');
        }
        self::$testhost = $host;
    }

    /**
     * Write another node's answer into the record, for a test.
     *
     * @param string $host The node.
     * @param string $status One of the status constants.
     * @param int $checked When the node answered.
     * @param string $version The version line, for a found binary.
     * @return void
     * @throws \coding_exception Outside PHPUnit.
     */
    public static function record_for_tests(string $host, string $status, int $checked, string $version = ''): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('record_for_tests() is for tests only');
        }
        $path = upload_settings::ffprobe_path();
        $nodes = self::read($path);
        $nodes[$host] = ['status' => $status, 'path' => $path, 'version' => $version, 'checked' => $checked];
        \cache::make('mod_interactivevideo', self::CACHE)->set(sha1($path), $nodes);
        if ($status === self::FOUND) {
            self::stamp_seen();
        }
    }

    /**
     * This node's answer: its own fresh entry, or the detection now, recorded under the lock.
     *
     * A node that finds the lock held waits for it and reads the entry the holder wrote, so a cold cache runs the binary
     * once; one that cannot get the lock in time answers from its own detection without recording it.
     *
     * @param ffprobe|null $runner The runner to detect with; null for the configured binary.
     * @return array status (one of the constants above), path, version (empty unless found), checked (a timestamp), and
     *     for a failed version run reason, the error code it failed with.
     */
    public static function get(?ffprobe $runner = null): array {
        $path = upload_settings::ffprobe_path();
        $host = self::hostname();
        if ($host === '') {
            // A node that cannot name itself would share an entry with every other such node: it answers from its own
            // detection and never records, nor reads the record for itself.
            return self::detected_now($runner ?? new ffprobe($path, self::TIMEOUT));
        }
        $own = self::read($path)[$host] ?? null;
        if ($own !== null && self::is_current($own)) {
            return $own;
        }
        $lock = \core\lock\lock_config::get_lock_factory('mod_interactivevideo_ffprobe')
            ->get_lock(sha1($path), self::LOCK_TIMEOUT);
        if (!$lock) {
            return self::detected_now($runner ?? new ffprobe($path, self::TIMEOUT));
        }
        try {
            $nodes = self::read($path);
            if (isset($nodes[$host]) && self::is_current($nodes[$host])) {
                return $nodes[$host];
            }
            $nodes[$host] = self::detected_now($runner ?? new ffprobe($path, self::TIMEOUT));
            \cache::make('mod_interactivevideo', self::CACHE)->set(sha1($path), $nodes);
            return $nodes[$host];
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a status says the binary is not there to run: no file at the path, or a file that may not be executed. A
     * failed answer is not one: the binary is there and did not answer this once (a timeout under load, a crash), which a
     * later run may not repeat, so it is a fault to retry, never the absence the degraded mode is for.
     *
     * @param string $status One of the status constants.
     * @return bool
     */
    public static function is_absence(string $status): bool {
        return $status === self::MISSING || $status === self::NOT_EXECUTABLE;
    }

    /**
     * Whether ffprobe is usable on this node.
     *
     * @return bool
     */
    public static function available_here(): bool {
        return self::get()['status'] === self::FOUND;
    }

    /**
     * Whether the site has ffprobe: a node reported a usable one within {@see self::SITE_TTL} seconds, or the durable
     * stamp of a found answer is under {@see self::SEEN_WINDOW} seconds old (it outlives a cache purge). This is the
     * recorded fact that decides the degraded mode, never this node's lack alone. This node's answer is recorded first.
     *
     * @return bool
     */
    public static function site_has_ffprobe(): bool {
        foreach (self::nodes() as $entry) {
            if ($entry['status'] === self::FOUND && self::is_fresh($entry)) {
                return true;
            }
        }
        return self::seen_recently();
    }

    /**
     * Whether the site has ffprobe, from what is already recorded alone: the same answer as {@see self::site_has_ffprobe()}
     * without this node's detection, so a page request never runs "-version". A site where ffprobe was never recorded
     * reads as without it until a task records a node ({@see \mod_interactivevideo\task\record_ffprobe_status}, hourly).
     *
     * @return bool
     */
    public static function site_has_ffprobe_recorded(): bool {
        foreach (self::read(upload_settings::ffprobe_path()) as $entry) {
            if ($entry['status'] === self::FOUND && self::is_fresh($entry)) {
                return true;
            }
        }
        return self::seen_recently();
    }

    /**
     * Whether the durable stamp of a found answer is under {@see self::SEEN_WINDOW} seconds old.
     *
     * @return bool
     */
    private static function seen_recently(): bool {
        return (int) get_config('mod_interactivevideo', 'ffprobeseen') > self::now() - self::SEEN_WINDOW;
    }

    /**
     * Whether a task that needs ffprobe may go on here.
     *
     * Only the documented absence ends the task: nothing at the path, or a file that may not be executed
     * ({@see self::is_absence()}), with no node of the site having ffprobe. A binary that is there and failed its version
     * check is a fault to retry whatever the site's record says, as the finalisation reads it
     * ({@see upload_finaliser::unmeasurable()}): a "-version" that ran out of time under load would otherwise end the
     * task as if the site had no ffprobe.
     *
     * @return bool True when this node has the binary; false when it is absent here and no node of the site has it, so the
     *     task ends at once.
     * @throws \moodle_exception ffprobemissing when this node lacks a binary the site has elsewhere, or has one that failed
     *     its version check: core retries the task. The debug information names this node's answer.
     */
    public static function can_run_here(): bool {
        $own = self::get();
        if ($own['status'] === self::FOUND) {
            return true;
        }
        if (!self::is_absence($own['status']) || self::site_has_ffprobe()) {
            throw new \moodle_exception(
                'ffprobemissing',
                'mod_interactivevideo',
                '',
                upload_settings::ffprobe_path(),
                self::describe($own)
            );
        }
        return false;
    }

    /**
     * A node's answer as one line for an exception's debug information: the status, and for a failed version check the
     * error it failed with when the detection recorded one ("failed: ffprobetimeout").
     *
     * @param array $entry An answer, as {@see self::get()} returns it.
     * @return string
     */
    public static function describe(array $entry): string {
        $reason = (string) ($entry['reason'] ?? '');
        return 'ffprobe status here: ' . (string) ($entry['status'] ?? '') . ($reason !== '' ? ': ' . $reason : '');
    }

    /**
     * Every node seen within {@see self::SITE_TTL} seconds, this one included.
     *
     * @return array Host name to status, path, version and checked.
     */
    public static function nodes(): array {
        $own = self::get();
        $nodes = self::read(upload_settings::ffprobe_path());
        return self::hostname() === '' ? $nodes + ['(unnamed node)' => $own] : $nodes;
    }

    /**
     * How the site stands: every node seen has ffprobe, some lack it, or none has it.
     *
     * @return string SITE_OK, SITE_PARTIAL or SITE_NONE.
     */
    public static function site_state(): string {
        if (!self::site_has_ffprobe()) {
            return self::SITE_NONE;
        }
        return self::lacking_hosts() === [] ? self::SITE_OK : self::SITE_PARTIAL;
    }

    /**
     * The nodes seen within a day whose ffprobe is not usable.
     *
     * @return array Host names.
     */
    public static function lacking_hosts(): array {
        $hosts = [];
        foreach (self::nodes() as $host => $entry) {
            if ($entry['status'] !== self::FOUND) {
                $hosts[] = (string) $host;
            }
        }
        return $hosts;
    }

    /**
     * The nodes seen and their state, for the settings line and the status check.
     *
     * @return string Plain text, one "host: state" per node; the caller escapes it where it lands in HTML.
     */
    public static function nodes_summary(): string {
        $lines = [];
        foreach (self::nodes() as $host => $entry) {
            $state = match ($entry['status']) {
                self::FOUND => get_string('check_ffprobe_state_found', 'mod_interactivevideo', $entry['version']),
                self::MISSING => get_string('check_ffprobe_state_missing', 'mod_interactivevideo'),
                self::NOT_EXECUTABLE => get_string('check_ffprobe_state_notexecutable', 'mod_interactivevideo'),
                default => get_string('check_ffprobe_state_failed', 'mod_interactivevideo'),
            };
            $lines[] = get_string('check_ffprobe_node', 'mod_interactivevideo', (object) ['host' => $host, 'state' => $state]);
        }
        return get_string('check_ffprobe_nodes', 'mod_interactivevideo', implode('; ', $lines));
    }

    /**
     * The warning of a site where some node lacks ffprobe.
     *
     * @return string Plain text naming the hosts.
     */
    public static function partial_summary(): string {
        return get_string('check_ffprobe_partial', 'mod_interactivevideo', implode(', ', self::lacking_hosts()));
    }

    /**
     * The record of a path: the entries still within {@see self::SITE_TTL} seconds.
     *
     * @param string $path The configured path.
     * @return array Host name to entry.
     */
    private static function read(string $path): array {
        $nodes = \cache::make('mod_interactivevideo', self::CACHE)->get(sha1($path));
        if (!is_array($nodes)) {
            return [];
        }
        $oldest = self::now() - self::SITE_TTL;
        return array_filter($nodes, fn($entry) => is_array($entry) && isset($entry['status'])
            && (int) ($entry['checked'] ?? 0) >= $oldest);
    }

    /**
     * Detect, and leave the durable stamp when the binary runs.
     *
     * @param ffprobe $runner The runner.
     * @return array The answer.
     */
    private static function detected_now(ffprobe $runner): array {
        $answer = self::detect($runner);
        if ($answer['status'] === self::FOUND) {
            self::stamp_seen();
        }
        return $answer;
    }

    /**
     * Stamp the time a found answer was seen in the plugin's config, at most once every {@see self::SEEN_REWRITE}
     * seconds: a config write invalidates the config cache of every node.
     *
     * @return void
     */
    private static function stamp_seen(): void {
        $now = self::now();
        if ((int) get_config('mod_interactivevideo', 'ffprobeseen') <= $now - self::SEEN_REWRITE) {
            set_config('ffprobeseen', $now, 'mod_interactivevideo');
        }
    }

    /**
     * Whether a node's own entry needs no new detection: a found answer until it is older than half the evidence window,
     * any other answer for ten minutes.
     *
     * @param array $entry An entry of the record.
     * @return bool
     */
    private static function is_current(array $entry): bool {
        $age = self::now() - (int) ($entry['checked'] ?? 0);
        return $age <= ($entry['status'] === self::FOUND ? self::REFRESH_AFTER : self::TTL);
    }

    /**
     * Whether an entry may still be believed as evidence: a found binary for a day, any other answer for ten minutes.
     *
     * @param array $entry An entry of the record.
     * @return bool
     */
    private static function is_fresh(array $entry): bool {
        $age = self::now() - (int) ($entry['checked'] ?? 0);
        return $age <= ($entry['status'] === self::FOUND ? self::SITE_TTL : self::TTL);
    }

    /**
     * The time, from core's clock so a test can set it.
     *
     * @return int
     */
    private static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }

    /**
     * The pathtoffprobe setting's update callback: a new path is new evidence to gather, so every answer and the durable
     * stamp are forgotten.
     *
     * @return void
     */
    public static function path_changed(): void {
        if (during_initial_install()) {
            return;
        }
        self::purge();
        unset_config('ffprobeseen', 'mod_interactivevideo');
    }

    /**
     * Forget every cached answer; the durable stamp stays.
     *
     * @return void
     */
    public static function purge(): void {
        if (during_initial_install()) {
            return;
        }
        \cache::make('mod_interactivevideo', self::CACHE)->purge();
    }

    /**
     * Run the detection with a runner, uncached.
     *
     * @param ffprobe $runner The runner of the binary to check.
     * @return array status, path, version and checked, as {@see self::get()}; a failed version run adds reason, the error
     *     code it failed with.
     */
    public static function detect(ffprobe $runner): array {
        $path = $runner->get_binary();
        $answer = ['status' => self::FAILED, 'path' => $path, 'version' => '', 'checked' => self::now()];
        if ($path === '' || !file_exists($path)) {
            return ['status' => self::MISSING] + $answer;
        }
        if (!is_file($path) || !is_executable($path)) {
            return ['status' => self::NOT_EXECUTABLE] + $answer;
        }
        try {
            $version = $runner->version();
        } catch (\moodle_exception $e) {
            // Kept so a failed answer says whether the version run timed out, could not start or exited with an error.
            return ['reason' => $e->errorcode] + $answer;
        }
        return $version === '' ? $answer : ['status' => self::FOUND, 'version' => $version] + $answer;
    }

    /**
     * The settings page's and the status check's text: where ffprobe was found, or what is off and how to install it.
     *
     * @param array $status From {@see self::get()}.
     * @return string Plain text, already formatted; the caller escapes it where it lands in HTML.
     */
    public static function summary(array $status): string {
        if ($status['status'] === self::FOUND) {
            return get_string('check_ffprobe_found', 'mod_interactivevideo', (object) [
                'path' => $status['path'],
                'version' => $status['version'],
            ]);
        }
        $reason = match ($status['status']) {
            self::MISSING => 'check_ffprobe_missing',
            self::NOT_EXECUTABLE => 'check_ffprobe_notexecutable',
            default => 'check_ffprobe_failed',
        };
        return get_string($reason, 'mod_interactivevideo', $status['path']);
    }

    /**
     * The advice under a missing ffprobe: how to install it, where the path is set, and what stays off until then.
     *
     * @return string HTML from the lang strings and a link to the plugin's setting.
     */
    public static function advice(): string {
        $settings = new \moodle_url('/admin/settings.php', ['section' => 'mod_interactivevideo_uploadedvideo']);
        return get_string('check_ffprobe_advice', 'mod_interactivevideo', $settings->out(false));
    }
}
