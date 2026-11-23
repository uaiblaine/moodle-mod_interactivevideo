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

namespace mod_interactivevideo\local;

/**
 * The scheduled reconciler's working state, in a table of its own.
 *
 * One row per name: the cursor of a period that stopped part-way (CURSOR, JSON), the start of the last
 * completed period and of the last completed full sweep (LAST_RUN, LAST_FULL, unix times), and one row per
 * learner on the retry list (RETRY_PREFIX . "instanceid:userid", JSON {n, post}), which also carries the
 * instance and the learner in columns of their own so the privacy provider can find and erase them.
 *
 * Why not plugin config, where this used to be: every set_config() and unset_config() invalidates the
 * plugin's entry in the config cache, which every node of a cluster then reloads, and the reconciler
 * writes after every window. Why not MUC or a file: the state must be shared by every node and survive a
 * cache purge and a cron container that is new on every run, which only the database does.
 *
 * An instance is a snapshot of the table read from the primary in one query ({@see self::load()}); its
 * writers write through to the table and keep the snapshot in step. A snapshot is meant for one run of
 * the scheduled task, whose task lock makes it the only writer of the cursor and the watermarks; the other
 * writers only delete retry rows: the privacy provider, and the deletion of an activity, a course or a user
 * account and the course reset, which take the learners' rows with them. An update addressed to a row one
 * of them deleted changes nothing, so a run never brings back a learner erased while it ran, unless that
 * learner fails again in the same run, which needs rows the erasure would have removed.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconciler_state {
    /** @var string The table, unprefixed. */
    public const TABLE = 'interactivevideo_reconcile';

    /** @var string The cursor of a stopped period, as JSON; absent between periods. */
    public const CURSOR = 'cursor';

    /** @var string The start of the last completed period, a unix time. */
    public const LAST_RUN = 'lastrun';

    /** @var string The start of the last completed full sweep, a unix time. */
    public const LAST_FULL = 'lastfull';

    /** @var string The name of a retry row is this followed by "instanceid:userid". */
    public const RETRY_PREFIX = 'retry:';

    /** @var array The plugin config keys the state lived under before this table, by the name it has here. */
    public const LEGACY_CONFIG = [
        self::CURSOR => 'reconcile_cursor',
        self::LAST_RUN => 'reconcile_lastrun',
        self::LAST_FULL => 'reconcile_lastfull',
    ];

    /** @var string The plugin config key the retry list lived under before this table. */
    public const LEGACY_RETRY_CONFIG = 'reconcile_retry';

    /** @var \stdClass[] The rows by name, in id order, which is the order the retry list was added in. */
    private array $rows;

    /**
     * Use load().
     *
     * @param \stdClass[] $rows The rows by name, in id order.
     */
    private function __construct(array $rows) {
        $this->rows = $rows;
    }

    /**
     * Read every row from the primary, in one query.
     *
     * The table holds three named rows and at most completion_reconciler::RETRY_CAP retry rows. The
     * primary, because what is read decides what the run writes: a replica that has not seen the last
     * run's cursor would start the period over.
     *
     * @return self
     */
    public static function load(): self {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $records = \interactivevideo_util::read_from_primary(function () use ($DB) {
            return $DB->get_records(self::TABLE, null, 'id', 'id, name, instanceid, userid, value');
        }, self::TABLE);
        $rows = [];
        foreach ($records as $record) {
            $rows[$record->name] = $record;
        }
        return new self($rows);
    }

    /**
     * Read one named value from the primary, without loading the rest.
     *
     * @param string $name One of CURSOR, LAST_RUN, LAST_FULL.
     * @return string|null The value, or null when the row is absent.
     */
    public static function read(string $name): ?string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $value = \interactivevideo_util::read_from_primary(function () use ($DB, $name) {
            return $DB->get_field(self::TABLE, 'value', ['name' => $name]);
        }, self::TABLE);
        return $value === false ? null : (string) $value;
    }

    /**
     * A named value of the snapshot.
     *
     * @param string $name One of CURSOR, LAST_RUN, LAST_FULL.
     * @return string|null The value, or null when the row is absent.
     */
    public function get(string $name): ?string {
        return isset($this->rows[$name]) ? (string) $this->rows[$name]->value : null;
    }

    /**
     * Store a named value: one update, or one insert when the row is absent.
     *
     * @param string $name One of CURSOR, LAST_RUN, LAST_FULL.
     * @param string $value The value.
     * @return void
     */
    public function set(string $name, string $value): void {
        global $DB;

        if (isset($this->rows[$name])) {
            if ((string) $this->rows[$name]->value === $value) {
                return;
            }
            $DB->update_record(self::TABLE, (object) [
                'id' => $this->rows[$name]->id,
                'value' => $value,
                'timemodified' => time(),
            ]);
            $this->rows[$name]->value = $value;
            return;
        }
        $row = (object) ['name' => $name, 'instanceid' => 0, 'userid' => 0, 'value' => $value, 'timemodified' => time()];
        $row->id = $DB->insert_record(self::TABLE, $row);
        $this->rows[$name] = $row;
    }

    /**
     * Remove a named value; nothing is written when it is absent.
     *
     * @param string $name One of CURSOR, LAST_RUN, LAST_FULL.
     * @return void
     */
    public function clear(string $name): void {
        global $DB;

        if (!isset($this->rows[$name])) {
            return;
        }
        $DB->delete_records(self::TABLE, ['id' => $this->rows[$name]->id]);
        unset($this->rows[$name]);
    }

    /**
     * The retry list, in the order its learners were added.
     *
     * @return array "instanceid:userid" => ['n' => attempts so far, 'post' => only the post-commit work is owed]
     */
    public function retry_list(): array {
        $list = [];
        foreach ($this->rows as $name => $row) {
            if (strpos($name, self::RETRY_PREFIX) !== 0) {
                continue;
            }
            $entry = json_decode((string) $row->value, true);
            $list[substr($name, strlen(self::RETRY_PREFIX))] = self::normalise_entry(is_array($entry) ? $entry : []);
        }
        return $list;
    }

    /**
     * Make the stored retry list this one: delete the learners it no longer has, update those whose entry
     * changed, insert the new ones in the list's order. Nothing is written when nothing changed.
     *
     * The caller caps the list; a list it hands over is stored whole.
     *
     * @param array $list "instanceid:userid" => ['n' => int, 'post' => bool], as retry_list() returns it.
     * @return void
     */
    public function save_retry_list(array $list): void {
        global $DB;

        $stored = $this->retry_list();
        $gone = [];
        foreach (array_keys(array_diff_key($stored, $list)) as $key) {
            $gone[] = $this->rows[self::RETRY_PREFIX . $key]->id;
            unset($this->rows[self::RETRY_PREFIX . $key]);
        }
        if ($gone) {
            $DB->delete_records_list(self::TABLE, 'id', $gone);
        }

        $now = time();
        foreach ($list as $key => $entry) {
            $entry = self::normalise_entry((array) $entry);
            $value = json_encode($entry);
            $name = self::RETRY_PREFIX . $key;
            if (isset($stored[$key])) {
                if ($stored[$key] !== $entry) {
                    $DB->update_record(self::TABLE, (object) [
                        'id' => $this->rows[$name]->id,
                        'value' => $value,
                        'timemodified' => $now,
                    ]);
                    $this->rows[$name]->value = $value;
                }
                continue;
            }
            [$instanceid, $userid] = array_map('intval', explode(':', (string) $key) + [1 => 0]);
            $row = (object) [
                'name' => $name,
                'instanceid' => $instanceid,
                'userid' => $userid,
                'value' => $value,
                'timemodified' => $now,
            ];
            $row->id = $DB->insert_record(self::TABLE, $row);
            $this->rows[$name] = $row;
        }
    }

    /**
     * Take learners off the retry list, for the privacy provider and when activities or their progress go.
     *
     * @param array $instanceids Interactive video instance ids whose entries go.
     * @param array|null $userids Only these learners' entries; null for every learner of those instances.
     * @return void
     */
    public static function forget_learners(array $instanceids, ?array $userids = null): void {
        global $DB;

        if (!$instanceids || $userids === []) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $instanceids), SQL_PARAMS_NAMED, 'inst');
        $where = "instanceid $insql";
        if ($userids !== null) {
            [$usersql, $userparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED, 'usr');
            $where .= " AND userid $usersql";
            $params += $userparams;
        }
        // The named rows carry instance 0 and learner 0: an instance id of 0 in the list must not reach them.
        $DB->delete_records_select(self::TABLE, $where . ' AND userid > 0', $params);
    }

    /**
     * Take one learner off the retry list in every activity, for the deletion of the account.
     *
     * @param int $userid The learner; 0 or less removes nothing, since the named rows carry learner 0.
     * @return void
     */
    public static function forget_user(int $userid): void {
        global $DB;

        if ($userid <= 0) {
            return;
        }
        $DB->delete_records_select(self::TABLE, 'userid = :userid', ['userid' => $userid]);
    }

    /**
     * Move the state from plugin config, where builds before this table kept it, and remove the config keys.
     *
     * A site upgraded in the middle of a period resumes it where it stopped: the cursor, both watermarks
     * and the retry list are carried over as they were. A value already in the table is replaced by the
     * config's, which is the one the last run wrote. Safe to run again: with the keys gone it does nothing.
     *
     * @return int How many values were moved (each learner of the retry list counts as one).
     */
    public static function migrate_from_config(): int {
        $config = (array) get_config('mod_interactivevideo');
        $store = self::load();
        $moved = 0;
        foreach (self::LEGACY_CONFIG as $name => $key) {
            if (isset($config[$key]) && (string) $config[$key] !== '') {
                $store->set($name, (string) $config[$key]);
                $moved++;
            }
        }
        if (isset($config[self::LEGACY_RETRY_CONFIG])) {
            $legacy = json_decode((string) $config[self::LEGACY_RETRY_CONFIG], true);
            $list = $store->retry_list();
            foreach (is_array($legacy) ? $legacy : [] as $key => $entry) {
                if (!preg_match('/^\d+:\d+$/', (string) $key) || !is_array($entry)) {
                    continue;
                }
                $list[$key] = self::normalise_entry($entry);
                $moved++;
            }
            $store->save_retry_list($list);
        }
        foreach (array_merge(array_values(self::LEGACY_CONFIG), [self::LEGACY_RETRY_CONFIG]) as $key) {
            if (array_key_exists($key, $config)) {
                unset_config($key, 'mod_interactivevideo');
            }
        }
        return $moved;
    }

    /**
     * One retry entry in the shape it is compared and stored in.
     *
     * @param array $entry ['n' => attempts, 'post' => bool], either key possibly absent.
     * @return array ['n' => int, 'post' => bool]
     */
    private static function normalise_entry(array $entry): array {
        return ['n' => (int) ($entry['n'] ?? 0), 'post' => !empty($entry['post'])];
    }
}
