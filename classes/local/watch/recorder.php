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

namespace mod_interactivevideo\local\watch;

use mod_interactivevideo\local\learner_results;
use mod_interactivevideo\local\videosource\activity;

/**
 * Watch analytics: the viewing sessions the server opens and the beats that credit what a learner watched.
 *
 * The position and the percentage the browser reports are never what completion reads. A session is opened by the
 * server when a video source gives the player the video the activity stores
 * ({@see \mod_interactivevideo\local\videosource\activity::open_viewing_session()}), bound to the viewer, the course
 * module and the id of the stored video at that moment, with the video's length as the source reports it. A beat names
 * the session and claims the ranges played since the last one; the server credits them only within real elapsed time
 * ({@see self::budget()}), clipped to the length, and merges what it credited into the session and into the user's
 * summary for the activity, which completion reads ({@see self::percent()}).
 *
 * Everything is in the database, so a beat may reach any node: one session row and one summary row, locked in that
 * order inside one transaction, so one writer at a time changes a user's credit in an activity.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class recorder {
    /** @var string The viewing sessions. */
    public const SESSIONS = 'interactivevideo_watchsession';

    /** @var string One row per user and activity: the union of what their sessions were credited. */
    public const SUMMARIES = 'interactivevideo_watchsummary';

    /** @var int How often the player beats while the video plays, in seconds. */
    public const BEAT_SECONDS = 20;

    /** @var float The highest playback rate the player offers. */
    public const MAX_RATE = 2.0;

    /** @var float Credit per second of real time: the highest rate, and 5 % for the clocks of browser and server. */
    public const CREDIT_RATE = self::MAX_RATE * 1.05;

    /** @var float Seconds a session may be credited beyond its real time, once: a beat that arrives early. */
    public const SLACK = 2.0;

    /** @var float The most seconds of credit a user's idle time in an activity banks for the next beats. */
    public const ALLOWANCE_CAP = 6 * self::BEAT_SECONDS * self::MAX_RATE;

    /** @var int The most intervals a kept list holds. */
    public const MAX_INTERVALS = 500;

    /** @var int The most ranges one beat is read for. */
    public const MAX_CLAIM = 100;

    /** @var int The most sessions a user opens in an activity in an hour; past it the latest open one is reused. */
    public const SESSIONS_PER_HOUR = 60;

    /** @var int Default of watchretentiondays: days a viewing session is kept. */
    public const DEFAULT_RETENTION_DAYS = 90;

    /** @var int The token lifetime assumed when the playback pair never expires. */
    private const DEFAULT_TOKEN_SECONDS = 7200;

    /** @var float The last second of the activity's part of the video is not required for a whole percentage. */
    private const TAIL_SECONDS = 1.0;

    /**
     * Open a viewing session for the activity's own stored video, after the caller's right to play it was decided.
     *
     * {@see \mod_interactivevideo\local\videosource\activity::open_viewing_session()} calls it, only where the guid is
     * the stored one and the source gave the viewer's course the video. The summary row is made first, so a beat always
     * finds it.
     *
     * @param \stdClass|\cm_info $cm The activity's course module.
     * @param int $userid The viewer.
     * @param string $libraryid The video's library.
     * @param string $guid The guid of the activity's stored address.
     * @param int $length The video's length in seconds, from Bunny's model.
     * @param int $expires When the playback pair expires (0 for never).
     * @return string|null The session key, or null when nothing is measured (a guest, an unknown length).
     */
    public static function open(
        \stdClass|\cm_info $cm,
        int $userid,
        string $libraryid,
        string $guid,
        int $length,
        int $expires
    ): ?string {
        global $DB;
        if ($userid <= 0 || isguestuser($userid) || $length <= 0 || !preg_match('/^[0-9a-f-]{36}$/D', $guid)) {
            return null;
        }
        $now = self::now();
        $cmid = (int) $cm->id;
        self::ensure_summary($cmid, $userid, $guid, $length, $now);

        $recent = $DB->count_records_select(
            self::SESSIONS,
            'userid = :userid AND cmid = :cmid AND timestart > :since',
            ['userid' => $userid, 'cmid' => $cmid, 'since' => $now - HOURSECS]
        );
        if ($recent >= self::SESSIONS_PER_HOUR) {
            $latest = $DB->get_records_select(
                self::SESSIONS,
                'userid = :userid AND cmid = :cmid AND guid = :guid AND timeexpires > :now',
                ['userid' => $userid, 'cmid' => $cmid, 'guid' => $guid, 'now' => $now],
                'timestart DESC, id DESC',
                'id, sessionkey',
                0,
                1
            );
            return $latest ? (string) reset($latest)->sessionkey : null;
        }

        $tokenseconds = $expires > 0 ? max(0, $expires - $now) : self::DEFAULT_TOKEN_SECONDS;
        $key = bin2hex(random_bytes(32));
        $DB->insert_record(self::SESSIONS, (object) [
            'sessionkey' => $key,
            'userid' => $userid,
            'cmid' => $cmid,
            'libraryid' => substr($libraryid, 0, 32),
            'guid' => $guid,
            'length' => $length,
            'ranges' => '[]',
            'credited' => 0,
            'dropped' => 0,
            'timestart' => $now,
            'timelastbeat' => $now,
            'timeexpires' => $now + $tokenseconds + 3 * $length,
        ]);
        return $key;
    }

    /**
     * The caller's session of a key, or a refusal that is the same whether the key names nothing or another's session.
     *
     * @param string $sessionkey The key the player sent.
     * @param int $userid The caller.
     * @return \stdClass The session row.
     * @throws \moodle_exception watchsessionnotfound
     */
    public static function require_own_session(string $sessionkey, int $userid): \stdClass {
        global $DB;
        // From the primary: a session opened a moment ago may not have reached a replica, and the player stops
        // measuring the page on this answer.
        $DB->mark_tables_for_primary(self::SESSIONS, self::SUMMARIES);
        $session = $sessionkey === '' ? false : $DB->get_record(self::SESSIONS, ['sessionkey' => $sessionkey]);
        if (!$session || (int) $session->userid !== $userid || $userid <= 0 || isguestuser($userid)) {
            throw new \moodle_exception('watchsessionnotfound', 'mod_interactivevideo');
        }
        return $session;
    }

    /**
     * Whether a session may take a beat now: the rule every door of a beat calls.
     *
     * The session is the caller's, as {@see self::require_own_session()} decided (a session's user never changes),
     * and the caller has entered its course module (require_login, as the web service's validate_context() does).
     * The viewer may still view the activity, the session has not expired, and the activity still stores the guid
     * the session was opened for.
     *
     * @param \stdClass $session The session row, read again by the caller when it decides under the lock.
     * @return \cm_info The session's course module.
     * @throws \moodle_exception watchsessionexpired, watchvideochanged
     * @throws \required_capability_exception Without mod/interactivevideo:view.
     */
    public static function require_beat_allowed(\stdClass $session): \cm_info {
        global $DB;
        $cm = self::course_module((int) $session->cmid);
        require_capability('mod/interactivevideo:view', \context_module::instance($cm->id));
        if (self::now() > (int) $session->timeexpires) {
            throw new \moodle_exception('watchsessionexpired', 'mod_interactivevideo');
        }
        $stored = (string) $DB->get_field('interactivevideo', 'videourl', ['id' => $cm->instance]);
        if (!activity::stores_video($stored, (string) $session->guid)) {
            throw new \moodle_exception('watchvideochanged', 'mod_interactivevideo');
        }
        return $cm;
    }

    /**
     * Credit one beat: the ranges played since the last one, within the server's cap.
     *
     * Decided under the row locks before anything is written; a refusal writes nothing. After the commit, the
     * activity's completion is evaluated again while the user's measured percentage meets the rule's and core does
     * not have the activity as complete.
     *
     * @param \stdClass $session The caller's session: only one {@see self::require_own_session()} returned.
     * @param array $claimed The ranges claimed: list of arrays with start and end, in seconds.
     * @param int $userid The caller.
     * @return array credited and dropped (seconds of this beat), watched (the user's percentage now).
     * @throws \moodle_exception As {@see self::require_beat_allowed()}.
     */
    public static function beat(\stdClass $session, array $claimed, int $userid): array {
        $cm = self::require_beat_allowed($session);
        $claim = ranges::claim($claimed, (float) $session->length, self::MAX_CLAIM);
        [$start, $end] = self::segment($cm, (int) $session->length);

        $lock = self::serialise((int) $session->cmid, $userid);
        try {
            return self::credit($cm, $session, $claim, $userid, $start, $end);
        } finally {
            $lock?->release();
        }
    }

    /**
     * Credit a claim under the row locks: the body of {@see self::beat()}.
     *
     * @param \cm_info $cm The activity.
     * @param \stdClass $session The session as read before the locks.
     * @param array $claim The claim, from {@see ranges::claim()}.
     * @param int $userid The caller.
     * @param float $start Start of the activity's part of the video.
     * @param float $end Its end.
     * @return array As {@see self::beat()}.
     * @throws \moodle_exception As {@see self::require_beat_allowed()}.
     */
    private static function credit(
        \cm_info $cm,
        \stdClass $session,
        array $claim,
        int $userid,
        float $start,
        float $end
    ): array {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $locked = self::lock_rows((int) $session->id, (int) $session->cmid, $userid);
            if ($locked === null) {
                throw new \moodle_exception('watchsessionnotfound', 'mod_interactivevideo');
            }
            [$row, $summary] = $locked;
            // Decided again on the rows as locked, before anything is written: a refusal leaves both as they were.
            self::require_beat_allowed($row);
            if ((string) $summary->guid !== (string) $row->guid) {
                throw new \moodle_exception('watchvideochanged', 'mod_interactivevideo');
            }

            $now = self::now();
            $length = (float) $row->length;
            $allowance = self::allowance($summary, $now);
            [$taken, $credited, $dropped] = ranges::take($claim, self::budget($row, $allowance, $now));

            $kept = ranges::from_json($row->ranges, $length);
            $row->ranges = ranges::to_json(ranges::merge($kept, $taken, self::MAX_INTERVALS));
            $row->credited = round((float) $row->credited + $credited, 1);
            $row->dropped = round((float) $row->dropped + $dropped, 1);
            $row->timelastbeat = $now;
            $DB->update_record(self::SESSIONS, $row);

            $union = ranges::merge(ranges::from_json($summary->ranges, $length), $taken, self::MAX_INTERVALS);
            $summary->ranges = ranges::to_json($union);
            $summary->length = (int) $row->length;
            $summary->watched = ranges::length($union);
            $summary->allowance = round(max(0.0, $allowance - $credited), 1);
            $summary->allowanceat = $now;
            $summary->timemodified = $now;
            $DB->update_record(self::SUMMARIES, $summary);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        $after = self::percent($union, $start, $end);
        self::update_completion($cm, $userid, $after);
        return ['credited' => $credited, 'dropped' => $dropped, 'watched' => $after];
    }

    /**
     * The seconds a beat may be credited: the least of three bounds, each in real time.
     *
     * - Since the session's last beat: (now - timelastbeat) x rate + slack, the bound the design names.
     * - Since the session opened: (now - timestart) x rate + slack - credited so far, so the slack is spent once per
     *   session however often it beats.
     * - The user's allowance in the activity, shared by all their sessions ({@see self::allowance()}), so two tabs
     *   of one learner are credited no faster than one.
     *
     * @param \stdClass $session The session row, as locked.
     * @param float $allowance The user's allowance now.
     * @param int $now The time.
     * @return float Seconds, never negative.
     */
    public static function budget(\stdClass $session, float $allowance, int $now): float {
        $sincebeat = max(0, $now - (int) $session->timelastbeat) * self::CREDIT_RATE + self::SLACK;
        $sincestart = max(0, $now - (int) $session->timestart) * self::CREDIT_RATE + self::SLACK - (float) $session->credited;
        return max(0.0, min($sincebeat, $sincestart, $allowance));
    }

    /**
     * A user's allowance in an activity now: what was left, refilled at the credit rate since, up to the cap.
     *
     * @param \stdClass $summary The summary row.
     * @param int $now The time.
     * @return float Seconds.
     */
    public static function allowance(\stdClass $summary, int $now): float {
        $refill = max(0, $now - (int) $summary->allowanceat) * self::CREDIT_RATE;
        return min(self::ALLOWANCE_CAP, max(0.0, (float) $summary->allowance) + $refill);
    }

    /**
     * The whole percentage of the activity's part of the video that a merged list covers.
     *
     * The last second of the part is not required: the player stops a fraction before the end, and Bunny's length is
     * whole seconds.
     *
     * @param array $union List of [start, end], merged.
     * @param float $start Start of the activity's part, in seconds.
     * @param float $end End of the activity's part, in seconds.
     * @return int 0 to 100.
     */
    public static function percent(array $union, float $start, float $end): int {
        $required = $end - $start > 2 * self::TAIL_SECONDS ? $end - self::TAIL_SECONDS : $end;
        if ($required - $start <= 0) {
            return 0;
        }
        $covered = ranges::covered($union, $start, $required);
        return (int) min(100, floor(100 * $covered / ($required - $start) + 0.000001));
    }

    /**
     * The percentage the server measured for a user in an activity: 0 without a summary of the video it stores.
     *
     * @param \cm_info $cm The activity.
     * @param int $userid The user.
     * @return int 0 to 100.
     */
    public static function user_percent(\cm_info $cm, int $userid): int {
        global $DB;
        $summary = $DB->get_record(self::SUMMARIES, ['cmid' => $cm->id, 'userid' => $userid]);
        if (!$summary) {
            return 0;
        }
        // From the table: the course cache is published to learners the activity is locked for, and does not hold it.
        $videourl = \mod_interactivevideo\local\external_url::clean(
            (string) $DB->get_field('interactivevideo', 'videourl', ['id' => $cm->instance])
        );
        if (!activity::stores_video($videourl, (string) $summary->guid)) {
            return 0;
        }
        [$start, $end] = self::segment($cm, (int) $summary->length);
        return self::percent(ranges::from_json($summary->ranges, (float) $summary->length), $start, $end);
    }

    /**
     * The activity's part of the video: its start and end times, inside [0, length].
     *
     * @param \cm_info $cm The activity.
     * @param int $length The video's length in seconds.
     * @return array [start, end] in seconds.
     */
    public static function segment(\cm_info $cm, int $length): array {
        $parts = explode('-', (string) ($cm->customdata['startendtime'] ?? ''), 2);
        $start = is_numeric($parts[0] ?? '') ? max(0.0, (float) $parts[0]) : 0.0;
        $end = is_numeric($parts[1] ?? '') ? (float) $parts[1] : 0.0;
        if ($end <= $start || $end > $length) {
            $end = (float) $length;
        }
        return [min($start, (float) $length), $end];
    }

    /**
     * The time, from core's clock, which tests freeze.
     *
     * @return int
     */
    public static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }

    /**
     * How long a viewing session is kept after its last beat, in days.
     *
     * @return int Days, more than 0.
     */
    public static function retention_days(): int {
        $value = get_config('mod_interactivevideo', 'watchretentiondays');
        return is_numeric($value) && (int) $value > 0 ? (int) $value : self::DEFAULT_RETENTION_DAYS;
    }

    /**
     * Delete the sessions and summaries of course modules.
     *
     * @param array $cmids course_modules ids.
     * @return void
     */
    public static function delete_for_cms(array $cmids): void {
        global $DB;
        $cmids = array_values(array_filter(array_map('intval', $cmids)));
        if (!$cmids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $DB->delete_records_select(self::SESSIONS, "cmid $insql", $params);
        $DB->delete_records_select(self::SUMMARIES, "cmid $insql", $params);
    }

    /**
     * Delete the sessions and summaries of users in course modules, or everywhere.
     *
     * @param array $userids Users.
     * @param array|null $cmids course_modules ids, or null for every activity.
     * @return void
     */
    public static function delete_for_users(array $userids, ?array $cmids = null): void {
        global $DB;
        $userids = array_values(array_filter(array_map('intval', $userids)));
        if (!$userids || ($cmids !== null && !$cmids)) {
            return;
        }
        [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $where = "userid $usersql";
        if ($cmids !== null) {
            [$cmsql, $cmparams] = $DB->get_in_or_equal(array_map('intval', $cmids), SQL_PARAMS_NAMED, 'c');
            $where .= " AND cmid $cmsql";
            $params += $cmparams;
        }
        $DB->delete_records_select(self::SESSIONS, $where, $params);
        $DB->delete_records_select(self::SUMMARIES, $where, $params);
    }

    /**
     * Delete what was measured for a deleted account: core's delete_user() calls no privacy provider.
     *
     * Observed after the account is marked deleted, when it can no longer sign in to send a beat.
     *
     * @param \core\event\user_deleted $event The event.
     * @return void
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        self::delete_for_users([(int) $event->objectid]);
    }

    /**
     * The course modules of the interactive videos of a course.
     *
     * @param int $courseid The course.
     * @return array course_modules ids.
     */
    public static function course_cmids(int $courseid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql(
            'SELECT cm.id
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE cm.course = :courseid',
            ['modname' => 'interactivevideo', 'courseid' => $courseid]
        ));
    }

    /**
     * The summary row of a user in an activity, made or started again for the video when needed.
     *
     * Two first loads of one user race to insert it: the unique index refuses the second, outside any transaction,
     * and it reads the first's row.
     *
     * @param int $cmid The course module.
     * @param int $userid The user.
     * @param string $guid The video.
     * @param int $length Its length.
     * @param int $now The time.
     * @return void
     */
    private static function ensure_summary(int $cmid, int $userid, string $guid, int $length, int $now): void {
        global $DB;
        $summary = $DB->get_record(self::SUMMARIES, ['cmid' => $cmid, 'userid' => $userid]);
        if (!$summary) {
            try {
                $DB->insert_record(self::SUMMARIES, (object) [
                    'userid' => $userid,
                    'cmid' => $cmid,
                    'guid' => $guid,
                    'length' => $length,
                    'ranges' => '[]',
                    'watched' => 0,
                    'allowance' => 0,
                    'allowanceat' => $now,
                    'timecreated' => $now,
                    'timemodified' => $now,
                ]);
                return;
            } catch (\dml_write_exception $e) {
                $summary = $DB->get_record(self::SUMMARIES, ['cmid' => $cmid, 'userid' => $userid], '*', MUST_EXIST);
            }
        }
        if ((string) $summary->guid !== $guid) {
            // The activity plays another video now: what was watched of the old one says nothing about it.
            $DB->update_record(self::SUMMARIES, (object) [
                'id' => $summary->id,
                'guid' => $guid,
                'length' => $length,
                'ranges' => '[]',
                'watched' => 0,
                'timemodified' => $now,
            ]);
        } else if ((int) $summary->length !== $length) {
            $DB->set_field(self::SUMMARIES, 'length', $length, ['id' => $summary->id]);
        }
    }

    /**
     * Whether the database locks rows read with SELECT ... FOR UPDATE: PostgreSQL and the MySQL family do.
     *
     * @return bool
     */
    private static function row_locks(): bool {
        global $DB;
        return in_array($DB->get_dbfamily(), ['postgres', 'mysql'], true);
    }

    /**
     * A core lock for a user's beats in an activity, only where the database cannot lock the rows themselves.
     *
     * @param int $cmid The course module.
     * @param int $userid The user.
     * @return \core\lock\lock|null Null where row locks serialise the beat.
     * @throws \moodle_exception locktimeout
     */
    private static function serialise(int $cmid, int $userid): ?\core\lock\lock {
        if (self::row_locks()) {
            return null;
        }
        $lock = \core\lock\lock_config::get_lock_factory('mod_interactivevideo_watch')->get_lock("beat_{$cmid}_{$userid}", 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        return $lock;
    }

    /**
     * Lock the session row and then the user's summary row, inside the caller's transaction.
     *
     * One order everywhere (session, then summary), so two beats never wait on each other in a circle. Where the
     * database has no row lock in SQL, {@see self::serialise()} holds a core lock around the transaction instead.
     *
     * @param int $sessionid The session.
     * @param int $cmid Its course module.
     * @param int $userid Its user.
     * @return array|null [session, summary] as read under the lock, or null when either is gone.
     */
    private static function lock_rows(int $sessionid, int $cmid, int $userid): ?array {
        global $DB;
        $forupdate = self::row_locks() ? ' FOR UPDATE' : '';
        $session = $DB->get_record_sql('SELECT * FROM {' . self::SESSIONS . '} WHERE id = :id' . $forupdate, ['id' => $sessionid]);
        $summary = $DB->get_record_sql(
            'SELECT * FROM {' . self::SUMMARIES . '} WHERE cmid = :cmid AND userid = :userid' . $forupdate,
            ['cmid' => $cmid, 'userid' => $userid]
        );
        return $session && $summary ? [$session, $summary] : null;
    }

    /**
     * Evaluate the activity's completion again while the measured percentage meets the rule's.
     *
     * Every such beat and not only the one that reaches the rule: that one can commit its credit and die before core
     * writes the state, and no later beat would then complete the activity. A beat only adds to the percentage, so
     * COMPLETE is the hint, and once core has the activity as complete a beat costs one read of core's completion
     * cache. A learner who meets this rule and not another of the activity's pays the evaluation at each beat.
     *
     * @param \cm_info $cm The activity.
     * @param int $userid The user.
     * @param int $percent The percentage after the beat.
     * @return void
     */
    private static function update_completion(\cm_info $cm, int $userid, int $percent): void {
        global $CFG;
        $required = (int) ($cm->customdata['customcompletionrules']['watchedpercent'] ?? 0);
        if ($required <= 0 || $percent < $required || $cm->completion != COMPLETION_TRACKING_AUTOMATIC) {
            return;
        }
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $state = (new \completion_info($cm->get_course()))->get_data($cm, false, $userid)->completionstate;
        if ((int) $state !== COMPLETION_INCOMPLETE) {
            return;
        }
        learner_results::serialise(
            'interactivevideo',
            (int) $cm->instance,
            $userid,
            fn() => learner_results::update_state($cm, $userid, COMPLETION_COMPLETE),
            \interactivevideo_util::SAVE_LOCK_TIMEOUT
        );
    }

    /**
     * The interactive video course module of a session, live.
     *
     * @param int $cmid course_modules.id.
     * @return \cm_info
     * @throws \moodle_exception watchsessionnotfound when it is gone or is not an interactive video.
     */
    private static function course_module(int $cmid): \cm_info {
        global $DB;
        $courseid = (int) $DB->get_field_sql(
            'SELECT cm.course
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE cm.id = :cmid',
            ['modname' => 'interactivevideo', 'cmid' => $cmid]
        );
        if (!$courseid) {
            throw new \moodle_exception('watchsessionnotfound', 'mod_interactivevideo');
        }
        return get_fast_modinfo($courseid)->get_cm($cmid);
    }
}
