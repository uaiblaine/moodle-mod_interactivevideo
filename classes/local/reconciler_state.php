<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * The learners the scheduled progress repair is to try again.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * The learners the scheduled progress repair is to try again.
 *
 * {@see \mod_interactivevideo\completion_reconciler::run_scheduled()} keeps one entry per learner and activity whose
 * repair failed, as one JSON value in the plugin's stored configuration. An entry names a learner, so it is personal
 * data: it goes with the activity, the course, a course reset of the completion data, the account and an approved
 * erasure, each of which calls one of the forget methods here.
 *
 * Every change is a read and a write of the whole list, serialised by one core lock. The list is read from the
 * table, not through get_config(), whose cache keeps a copy in the process: a cron run that has been going for minutes
 * would write back a learner another request has just taken off.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reconciler_state {
    /** @var string The name of the configuration value the list is stored under. */
    public const RETRY_NAME = 'reconcile_retry';

    /** @var int Learners the list keeps at most; the most recently added survive. */
    public const RETRY_CAP = 500;

    /** @var int Seconds a change waits for the list's lock. */
    private const LOCK_TIMEOUT = 10;

    /**
     * The stored list.
     *
     * @return array "instanceid:userid" => ['n' => attempts so far, 'post' => only the post-commit work is owed]
     */
    public static function retry_list(): array {
        global $CFG, $DB;
        // The interactivevideo_util class lives in locallib.php and is not autoloaded.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $value = \interactivevideo_util::read_from_primary(
            function () use ($DB) {
                return $DB->get_field('config_plugins', 'value', [
                    'plugin' => 'mod_interactivevideo',
                    'name' => self::RETRY_NAME,
                ]);
            },
            'config_plugins'
        );
        $list = json_decode((string) $value, true);
        return is_array($list) ? $list : [];
    }

    /**
     * Change the list, keeping the RETRY_CAP most recently added learners.
     *
     * Without the lock the change is still made: a learner whose erasure was approved must come off the list, and the
     * worst a lost race leaves is an entry the next run finds nothing to do for and removes.
     *
     * @param callable $change Given the stored list, returns the one to store.
     * @return void
     */
    public static function change_retry_list(callable $change): void {
        $factory = \core\lock\lock_config::get_lock_factory('mod_interactivevideo');
        $lock = $factory->get_lock(self::RETRY_NAME, self::LOCK_TIMEOUT);
        try {
            $before = self::retry_list();
            $list = $change($before);
            if ($list === $before) {
                return;
            }
            if (!$list) {
                unset_config(self::RETRY_NAME, 'mod_interactivevideo');
                return;
            }
            set_config(
                self::RETRY_NAME,
                json_encode(array_slice($list, -self::RETRY_CAP, null, true)),
                'mod_interactivevideo'
            );
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * Take learners off the list, for the privacy provider and when activities or their progress go.
     *
     * @param array $instanceids Interactive video instance ids whose entries go.
     * @param array|null $userids Only these learners' entries; null for every learner of those instances.
     * @return void
     */
    public static function forget_learners(array $instanceids, ?array $userids = null): void {
        $instances = array_fill_keys(array_map('intval', $instanceids), true);
        $users = $userids === null ? null : array_fill_keys(array_map('intval', $userids), true);
        self::forget(function (int $instanceid, int $userid) use ($instances, $users) {
            return isset($instances[$instanceid]) && ($users === null || isset($users[$userid]));
        });
    }

    /**
     * Take one learner off the list in every activity, for the deletion of the account.
     *
     * @param int $userid The learner.
     * @return void
     */
    public static function forget_user(int $userid): void {
        self::forget(function (int $instanceid, int $listeduserid) use ($userid) {
            return $listeduserid === $userid;
        });
    }

    /**
     * The activities a learner is on the list for.
     *
     * @param int $userid The learner.
     * @return array Interactive video instance ids.
     */
    public static function instances_of(int $userid): array {
        $instanceids = [];
        foreach (array_keys(self::retry_list()) as $key) {
            [$instanceid, $listeduserid] = self::ids($key);
            if ($listeduserid === $userid) {
                $instanceids[] = $instanceid;
            }
        }
        return $instanceids;
    }

    /**
     * The learners on the list for an activity.
     *
     * @param int $instanceid The interactive video instance id.
     * @return array User ids.
     */
    public static function learners_of(int $instanceid): array {
        $userids = [];
        foreach (array_keys(self::retry_list()) as $key) {
            [$listedinstanceid, $userid] = self::ids($key);
            if ($listedinstanceid === $instanceid) {
                $userids[] = $userid;
            }
        }
        return $userids;
    }

    /**
     * Remove the entries a condition picks. Costs one read, and no lock, when it picks none.
     *
     * @param callable $matches Given an entry's instance id and user id, whether it goes.
     * @return void
     */
    private static function forget(callable $matches): void {
        $keep = function (array $list) use ($matches): array {
            return array_filter($list, function ($key) use ($matches) {
                return !$matches(...self::ids($key));
            }, ARRAY_FILTER_USE_KEY);
        };
        $list = self::retry_list();
        if (count($keep($list)) < count($list)) {
            self::change_retry_list($keep);
        }
    }

    /**
     * The ids an entry's key names.
     *
     * @param int|string $key "instanceid:userid".
     * @return array [int instance id, int user id]
     */
    private static function ids($key): array {
        $ids = array_map('intval', explode(':', (string) $key));
        return [$ids[0], $ids[1] ?? 0];
    }
}
