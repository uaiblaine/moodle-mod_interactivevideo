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

/**
 * Utility functions for interactivevideo module
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** License proxy register.php URL (set per deployment). */
define('IV_LICENSE_PROXY', 'https://license.tmakara.com/register.php');

/** Shared HMAC secret for BMC registration requests. */
define('IV_REGISTRATION_PUBLICKEY', '8f9044c52040e89277e7658077690308');

/**
 * Utility functions for interactivevideo module
 *
 * A content type opts out of the browser's writes in two ways, both read from its main class: $servergraded
 * (its completions and log rows are recorded by its grader) and $ownslog (its log rows are written by its own
 * services). See docs/server-graded-items.md.
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class interactivevideo_util {
    /**
     * Seconds to wait for the per-(instance, user) completion lock before giving up.
     *
     * The budget for the writers a person is not sitting in front of: a teacher deleting progress or
     * overriding XP, a privacy erasure, the reconciler. All of those refuse rather than degrade when
     * the lock does not arrive, and refusing them costs more than waiting does — a privacy erasure
     * that throws is one that did not happen, and the batch delete has no transaction to roll back
     * to. They are also rare, so the wait never accumulates. The learner's paths have their own,
     * shorter budgets below.
     */
    public const COMPLETION_LOCK_TIMEOUT = 10;

    /**
     * Seconds a learner's save waits for the completion lock.
     *
     * It has to stay well below the player's request timeout (thirty seconds in amd/src/type/base.js),
     * so the server always answers first: a save that cannot have the lock comes back as locktimeout,
     * which the player renders and rolls back. A browser that gave up first would show a failure for
     * a save that happened, and the learner's retry would write it twice.
     *
     * Three rather than two because the holder runs a transaction inside it, so a shorter wait would give
     * up on a holder that is merely working. A save waits as long again, at most, for the learner's results
     * lock ({@see \mod_interactivevideo\local\learner_results}), which another request of the same learner
     * holds across the gradebook and core's activity completion.
     */
    public const SAVE_LOCK_TIMEOUT = 3;

    /**
     * Seconds a read waits for the completion lock before answering from the database.
     *
     * get_progress only takes the lock to populate the cache, and its degraded path is already the
     * right answer: read through, cache nothing. Waiting is therefore never necessary, only
     * sometimes cheaper, and a read that waits the full completion budget pins a worker to warm a
     * cache. One second still absorbs the sub-second holder, which is the common case and the one
     * where filling the cache was worth having.
     */
    public const READ_LOCK_TIMEOUT = 1;

    /**
     * Seconds to wait for the completion lock before giving up on a draft log write.
     *
     * Shorter than the completion timeout on purpose. save_log carries per-user draft state — the
     * H5P resume snapshot, the last page read — on the learner's hot path, where a long wait pins a
     * worker for something that can be given up. Its degraded path writes nothing rather than
     * risking a duplicate row, and the next save picks it up.
     */
    public const LOG_LOCK_TIMEOUT = 2;

    /**
     * The longest start or end, in seconds, the player's window write may store: one week.
     *
     * The starttime and endtime columns are number(10,2) and hold up to 99999999.99, about three years, so
     * the column alone accepts values no video has; a viewer's write of one would fix the window there for
     * every later viewer. A week stays well above the longest single recording any supported provider keeps
     * (YouTube caps an upload at 12 hours, Twitch a past broadcast at 48) while staying far below what the
     * column can hold.
     */
    public const VIDEO_WINDOW_MAX_SECONDS = 604800;

    /**
     * The database columns of interactivevideo_completion.
     *
     * Used to strip the transient properties callers attach to a completion record before it is
     * written to the shared cache.
     */
    public const COMPLETION_COLUMNS = [
        'id',
        'timecreated',
        'timecompleted',
        'timeended',
        'userid',
        'cmid',
        'xp',
        'completeditems',
        'completionpercentage',
        'completiondetails',
        'lastviewed',
    ];

    /**
     * The completion columns that are written without the completion lock.
     *
     * update_watchedpoint and update_timeended set these two, one column each, and deliberately do
     * not take the lock: they fire on every pause and at the end of every video, so locking them
     * would put a serialisation point on the most frequent request the plugin makes.
     *
     * That is only safe while every locked writer confines itself to the columns it computed. A
     * writer that puts a whole record back also puts back the values these two columns held when it
     * read the row, which undoes whatever landed in between — the learner's resume point regresses,
     * and a timeended that has already satisfied the watchtillend rule can be reset to zero, which
     * revokes the activity completion it granted. Pass the columns you own to
     * write_owned_completion_fields() rather than the record.
     */
    public const COMPLETION_VOLATILE_COLUMNS = [
        'lastviewed',
        'timeended',
    ];

    /**
     * The only columns of interactivevideo_items that quick_edit_field may write.
     *
     * An allowlist rather than a list of forbidden columns, so that a column added by a later
     * upgrade is unwritable until someone decides otherwise.
     *
     * timestamp, title and xp are what the editor edits inline. content is what local_ivannotation,
     * local_ivform and local_ivinlineannotation save through it, with its draft area files.
     *
     * Adding an inline-editable field means adding it here too; otherwise the edit is refused with an
     * exception naming the field.
     */
    public const QUICK_EDIT_ALLOWED_COLUMNS = [
        'timestamp',
        'title',
        'xp',
        'content',
    ];

    /**
     * The file areas keyed by an interactivevideo_log id.
     *
     * These hold what the learner submitted — uploads and editor images that content types such as
     * local_ivform write against the log row's id — so every path that deletes a log row must delete
     * these areas too, through delete_log_files() or delete_log_files_in_context(): once the row is
     * gone nothing in the plugin enumerates that itemid again, and the files stay on disk for good.
     *
     * Deleting the whole activity is the one deletion that owes nothing here: core's context::delete()
     * calls delete_content(), which removes every file in the module context.
     *
     * @var array
     */
    public const LOG_FILE_AREAS = [
        'attachments',
        'text1',
        'text2',
        'text3',
    ];

    /**
     * Get all interactions in one interactive video module.
     *
     * @param int $interactivevideo
     * @param int $contextid
     * @param bool $hascompletion
     * @return array
     */
    public static function get_items($interactivevideo, $contextid, $hascompletion = false) {
        global $DB, $PAGE;
        $context = context::instance_by_id($contextid);
        // The instance must be the activity of the context the caller was authorised against.
        self::validate_module_instance($context, $interactivevideo);
        $PAGE->set_context($context);
        $items = self::get_cached_items($interactivevideo);
        if ($hascompletion) {
            $items = (array) $items;
            $items = array_filter($items, function ($item) {
                return $item->hascompletion == 1;
            });
        }
        foreach ($items as $key => $item) {
            // A copy: the rows are the cache's own objects, which the next reader in this request would see changed.
            $items[$key] = clone $item;
            $items[$key]->formattedtitle = format_string($item->title);
        }
        return $items;
    }

    /**
     * Get one interaction by id.
     *
     * @param int $id
     * @param int $contextid
     * @return stdClass
     */
    public static function get_item($id, $contextid) {
        global $PAGE;
        $context = context::instance_by_id($contextid);
        $record = self::require_item_in_context($id, $context);
        $PAGE->set_context($context);
        $record->formattedtitle = format_string($record->title);
        return $record;
    }

    /**
     * Copy an interaction.
     *
     * @param int $id
     * @param int $contextid
     * @param float $timestamp
     * @return mixed
     */
    public static function copy_item($id, $contextid, $timestamp) {
        global $DB, $CFG;
        /* From the primary: this row becomes the insert payload below, and an author frequently
           copies an interaction created or edited a moment ago — inside the replica-latency window.
           The row must belong to the activity of the context the caller was authorised against. */
        $copycontext = context::instance_by_id($contextid);
        $record = self::read_from_primary(
            function () use ($id, $copycontext) {
                return self::require_item_in_context($id, $copycontext);
            },
            'interactivevideo_items'
        );
        // Copying creates a new interaction, so it is subject to the same activation rule as
        // authoring one from scratch. The type comes from the stored row, never from the request.
        self::require_usable_type($record->type);
        if ($timestamp == $record->timestamp) {
            $record->timestamp = $record->timestamp + 0.01; // Make sure the timestamp isn't the same.
        } else {
            $record->timestamp = $timestamp; // Put the new item at the current timestamp.
        }
        $record->title = $record->title . ' (' . get_string('copynoun', 'mod_interactivevideo') . ')';
        // The copy lives in the source row's activity, whatever context an older copy left on that row.
        $record->contextid = (int) $copycontext->id;
        $record->id = $DB->insert_record('interactivevideo_items', $record);
        self::invalidate_items_cache($record->annotationid);
        // Handle related files in item fileareas.
        require_once($CFG->libdir . '/filelib.php');
        $fs = get_file_storage();
        $contentfiles = $fs->get_area_files($contextid, 'mod_interactivevideo', 'content', $id, 'id ASC', false);
        $text1files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext1', $id, 'id ASC', false);
        $text2files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext2', $id, 'id ASC', false);
        $text3files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext3', $id, 'id ASC', false);

        // Merge the files.
        $files = array_merge($contentfiles, $text1files, $text2files, $text3files);
        foreach ($files as $file) {
            $filerecord = ['itemid' => $record->id];
            $fs->create_file_from_storedfile($filerecord, $file);
        }

        return self::get_item($record->id, $contextid);
    }

    /**
     * Format content.
     *
     * @param mixed $content
     * @param string $format
     * @param int $contextid
     * @return mixed
     */
    public static function format_content($content, $format, $contextid) {
        global $PAGE;
        $context = context::instance_by_id($contextid);
        $PAGE->set_context($context);
        /* No 'trusttext' here: that is the option of the filelib.php editor APIs, not of
           format_text(), which unsets an unknown key and raises a developer debugging message.
           'noclean' already carries the intent; 'trusted' would add nothing alongside it. */
        return format_text($content, $format, [
            'noclean' => true,
            'overflowdiv' => false,
            'context' => $context,
        ]);
    }

    /**
     * Format the pass/fail feedback an interaction is configured to show, if any.
     *
     * The text is an author's, stored on the interaction, and it does not depend on the attempt — so
     * it can be formatted once when the interaction is rendered rather than in a request of its own
     * the moment the learner answers.
     *
     * Always FORMAT_HTML, never a stored editor format: this feedback has always been rendered as HTML,
     * so honouring the editor format would re-render every interaction whose author saved in another.
     *
     * @param string $text1 The interaction's text1 column, which the content type stores its settings in.
     * @param int $contextid The context the interaction belongs to.
     * @return array ['onpassing' => string, 'onfailed' => string], each empty when not configured.
     */
    public static function format_passfail_feedback($text1, $contextid) {
        $feedback = ['onpassing' => '', 'onfailed' => ''];
        if (!is_string($text1) || $text1 === '') {
            return $feedback;
        }

        /* The column holds whatever the content type put there, and for most types that is not this
           shape at all. Anything unexpected means "no feedback configured", never an error. The
           isset() chains below already answer false for a string, a list or a null; this early
           return only guards a future direct property read, so removing it changes no outcome. */
        $condition = json_decode($text1);
        if (!is_object($condition)) {
            return $feedback;
        }

        $onpassing = isset($condition->textonpassing->text) ? (string) $condition->textonpassing->text : '';
        if (!empty($condition->showtextonpassing) && $onpassing !== '') {
            $feedback['onpassing'] = self::format_content($onpassing, FORMAT_HTML, $contextid);
        }

        $onfailed = isset($condition->textonfailed->text) ? (string) $condition->textonfailed->text : '';
        if (!empty($condition->showtextonfailed) && $onfailed !== '') {
            $feedback['onfailed'] = self::format_content($onfailed, FORMAT_HTML, $contextid);
        }

        return $feedback;
    }

    /**
     * Drop the cached interaction list of one activity.
     *
     * Every server-side write to interactivevideo_items has to call this, in the same request as the
     * write: the cache definition has no TTL, so a missed invalidation leaves the stale list serving
     * learners and deciding activity completion indefinitely. A write inside a transaction calls it
     * again after the commit: until then other requests still read, and cache, the list from before.
     *
     * Public because several content types write the items table from their own forms and web
     * services without passing through base_form, and must call it themselves.
     *
     * @param int $interactivevideo The interactive video instance id (items.annotationid).
     * @return void
     */
    public static function invalidate_items_cache($interactivevideo) {
        \cache::make('mod_interactivevideo', 'iv_items_by_cmid')->delete($interactivevideo);
    }

    /**
     * The interactions of one activity, from cache when it is warm.
     *
     * The miss is tested with an identity check rather than for emptiness: an activity with no
     * interactions caches an empty array, which must still count as a hit, or every player load,
     * inline course page and completion recompute for it would query and re-write the cache.
     *
     * This is also the read every caller that must not disturb the page uses. get_items() sets
     * $PAGE->context so that format_string() can run over each title, which is wrong for callers
     * reached while a course page is rendering: with two interactive videos in a course, the second
     * call switches the page context from one module to another and Moodle reports "unsupported
     * modification of PAGE->context". The reachability rule needs only ids, types, timestamps and
     * xp, so it reads this cache directly and touches neither $PAGE nor format_string().
     *
     * @param int $interactivevideo The interactive video instance id.
     * @return array The interaction rows, keyed by id.
     */
    public static function get_cached_items($interactivevideo) {
        global $DB;

        $cache = \cache::make('mod_interactivevideo', 'iv_items_by_cmid');
        $items = $cache->get($interactivevideo);
        if ($items === false) {
            /* From the primary, because what this reads becomes a shared cache entry with no TTL: a
               list read from a lagging replica would be served to every node until the next
               invalidation. Never publish into a shared cache from a read that was not pinned. */
            $read = fn() => self::read_from_primary(
                function () use ($DB, $interactivevideo) {
                    return $DB->get_records('interactivevideo_items', ['annotationid' => $interactivevideo]);
                },
                'interactivevideo_items'
            );
            $items = $read();
            $cache->set($interactivevideo, $items);
            /* A writer drops the entry after its write is stored. When both land between the read and the set above,
               the entry just made is the list from before the write, and nothing would drop it again. So the table is
               read once more: a list that changed is dropped, for the next reader to fill. */
            $current = $read();
            if (serialize($current) !== serialize($items)) {
                $cache->delete($interactivevideo);
                $items = $current;
            }
        }
        return (array) $items;
    }

    /**
     * Fetch a provider's metadata for a video URL, through one shared cache.
     *
     * Several providers resolve their oEmbed metadata server-side from inside the player's load(),
     * so this runs once per learner per page view; uncached, a cohort opening one lecture becomes as
     * many identical requests to a provider that rate-limits them. The answer is public metadata,
     * identical for every viewer, so one entry serves all of them.
     *
     * The fetch, its bounds and its caches are {@see \mod_interactivevideo\local\metadata_lookup::fetch()}:
     * only an accepted answer is stored for the hour, a failure is remembered for a minute. A server-side
     * caller, so no per-caller ceiling; ajax.php's get_from_url goes through metadata_lookup::answer() instead.
     *
     * @param string $url The provider URL to fetch, already validated as PARAM_URL by the caller.
     * @return string The response body.
     * @throws \moodle_exception invalidurl when the lookup is refused or fails.
     */
    public static function fetch_remote_metadata($url) {
        $response = \mod_interactivevideo\local\metadata_lookup::fetch((string) $url);
        if ($response === '') {
            throw new \moodle_exception('invalidurl', 'error');
        }
        return $response;
    }

    /**
     * Get user progress MUC cache store instance.
     *
     * @return \cache
     */
    public static function get_userprogress_cache() {
        return \cache::make('mod_interactivevideo', 'userprogress');
    }

    /**
     * Invalidate user progress MUC cache for a specific interactive video instance and user.
     *
     * @param int $interactivevideo The interactive video instance ID (cmid).
     * @param int $userid The user ID.
     * @return void
     */
    public static function invalidate_userprogress_cache($interactivevideo, $userid) {
        $cache = self::get_userprogress_cache();
        $cache->delete("{$interactivevideo}_{$userid}");
    }

    /**
     * Write back only the completion columns the caller is responsible for.
     *
     * update_record() writes every property the object carries, so handing it a record that was read
     * before the write reinstates every column as it stood at the read — including the two columns
     * whose writers never take this lock. Naming the columns keeps a writer inside what it computed.
     *
     * @param stdClass $record The completion record, carrying at least id and the named columns.
     * @param array $fields The columns this writer computed.
     * @return void
     * @throws \coding_exception When asked to write a column belonging to an unlocked writer.
     */
    public static function write_owned_completion_fields($record, array $fields) {
        global $DB;
        $update = new stdClass();
        $update->id = $record->id;
        foreach ($fields as $field) {
            if (in_array($field, self::COMPLETION_VOLATILE_COLUMNS, true)) {
                // Reaching here means a writer holding the lock believes it owns a column whose
                // writers do not take the lock at all. One of the two has to change; silently
                // writing the value would be the version of that decision nobody notices.
                throw new \coding_exception(
                    'interactivevideo_completion.' . $field . ' is written without the completion lock; '
                        . 'write it directly, or move its writers under the lock first'
                );
            }
            $update->$field = $record->$field;
        }
        $DB->update_record('interactivevideo_completion', $update);
    }

    /**
     * Store a completion record in the user progress cache.
     *
     * Only the database columns are cached. Callers routinely decorate the record with transient
     * properties (grade, gradeitem, overallcomplete) that must not be served to later readers, and
     * the cache definition declares simpledata, so the stored value has to stay a plain data holder.
     *
     * The columns written without the lock are re-read from the row instead of being taken from the
     * record. Every caller here holds the lock, which says nothing about those two: the value in hand
     * can already be one the row no longer has, and publishing it would serve a stale resume point
     * for the rest of the hour the entry lives — the invalidation the unlocked writer performed after
     * its own write having been undone by this set. A row that has disappeared entirely, which a
     * concurrent delete can do, must not be republished at all.
     *
     * @param stdClass $record The completion record.
     * @return void
     */
    public static function set_userprogress_cache($record) {
        global $DB;
        if (empty($record) || !isset($record->cmid) || !isset($record->userid)) {
            return;
        }
        $volatile = null;
        if (!empty($record->id)) {
            /* From the primary. This re-read exists so that a writer holding the lock cannot publish
               a stale lastviewed or timeended — the two columns whose own writers deliberately do not
               take the lock. Answered by a replica it does the opposite of its job, and what it
               publishes goes into a shared cache with an hour of TTL, so one unlucky read is served
               to every node for that hour. */
            $volatile = self::read_from_primary(
                function () use ($DB, $record) {
                    return $DB->get_record(
                        'interactivevideo_completion',
                        ['id' => $record->id],
                        'id, ' . implode(', ', self::COMPLETION_VOLATILE_COLUMNS)
                    );
                },
                'interactivevideo_completion'
            );
            if (!$volatile) {
                self::invalidate_userprogress_cache($record->cmid, $record->userid);
                return;
            }
        }
        $cacheable = new stdClass();
        foreach (self::COMPLETION_COLUMNS as $column) {
            if ($volatile && in_array($column, self::COMPLETION_VOLATILE_COLUMNS, true)) {
                $cacheable->$column = $volatile->$column;
                continue;
            }
            if (property_exists($record, $column)) {
                $cacheable->$column = $record->$column;
            }
        }
        self::get_userprogress_cache()->set("{$record->cmid}_{$record->userid}", $cacheable);
    }

    /**
     * Resolve the course module and module context that own an interactive video instance.
     *
     * Authorisation must always be evaluated against the activity actually being touched. A context id
     * taken from the request is chosen by the caller and says nothing about the object, so checking a
     * capability against it lets anyone holding that capability anywhere act on any activity.
     *
     * @param int $instanceid The interactive video instance id.
     * @return array [stdClass $cm, \context_module $context]
     */
    public static function resolve_instance_context($instanceid) {
        $cm = get_coursemodule_from_instance('interactivevideo', $instanceid, 0, false, MUST_EXIST);
        return [$cm, \context_module::instance($cm->id)];
    }

    /**
     * Resolve the course module and module context for a course module id.
     *
     * The sibling of resolve_instance_context() for the sites where the request carries a
     * course_modules.id rather than an instance id. Naming the module type is half the guard: without
     * it any course module is accepted, and its instance id then addresses whichever interactive
     * video happens to carry that number.
     *
     * @param int $cmid The course_modules.id of an interactive video.
     * @return array [stdClass $cm, \context_module $context]
     */
    public static function resolve_cm_context($cmid) {
        $cm = get_coursemodule_from_id('interactivevideo', $cmid, 0, false, MUST_EXIST);
        return [$cm, \context_module::instance($cm->id)];
    }

    /**
     * Resolve the interaction, course module and module context for an interaction item id.
     *
     * The item's annotationid is the only trustworthy link back to an activity: cmid and contextid on
     * that table are written from import payloads, so they are data, not an authorisation source.
     *
     * @param int $itemid The interactivevideo_items record id.
     * @return array [stdClass $item, stdClass $cm, \context_module $context]
     */
    public static function resolve_item_context($itemid) {
        global $DB;
        $item = $DB->get_record('interactivevideo_items', ['id' => $itemid], 'id, annotationid, type', MUST_EXIST);
        [$cm, $context] = self::resolve_instance_context($item->annotationid);
        return [$item, $cm, $context];
    }

    /**
     * Resolve the whole interaction row, its course module and its module context.
     *
     * The sibling of resolve_item_context() for the callers that render the interaction, which need
     * every column: the arguments handed to a content type are rebuilt from the row rather than taken
     * from the request. A separate method rather than a field list on that one, because widening an
     * existing public signature here is a fatal error in mod_flexbook, which extends this class.
     *
     * @param int $itemid The interactivevideo_items record id.
     * @return array [stdClass $item, stdClass $cm, \context_module $context]
     */
    public static function resolve_interaction_for_render($itemid) {
        global $DB;
        if ((int) $itemid <= 0) {
            throw new \moodle_exception('invalidaccess', 'error');
        }
        $item = $DB->get_record('interactivevideo_items', ['id' => $itemid], '*', MUST_EXIST);
        [$cm, $context] = self::resolve_instance_context($item->annotationid);
        return [$item, $cm, $context];
    }

    /**
     * Render one interaction's content through the content type its own row names.
     *
     * Shared by the two entry points that render an interaction: core's get_fragment callback in
     * lib.php, and the plugin's own external function. Everything the content type receives is built
     * here, from the row, so neither entry point can be talked into rendering something else.
     *
     * The caller is responsible for having authorised the render against $context first. This method
     * only decides what gets rendered, never whether it may be.
     *
     * For a viewer without the edit capability the row goes through its content type's learner_item()
     * first, so the arguments are built from the projection. A row whose type no enabled content type
     * declares renders as an empty string for every viewer: the row itself is not content.
     *
     * @param \stdClass $item The interactivevideo_items record, read whole.
     * @param \context $context The module context the interaction belongs to.
     * @param bool $wantseditmode Whether the caller asked for the draft file area.
     * @return string The rendered content, or an empty string when no content type answers.
     */
    public static function render_interaction($item, $context, $wantseditmode = false) {
        $type = (string) $item->type;
        $item = self::project_item_for_viewer($item, $context);
        if ($item === null) {
            return '';
        }

        /* Rebuild the arguments from the row rather than trusting the ones posted. The content types
           read id, content, char1, contentid and contextid out of this array; a posted contentid would
           let a learner render any content bank item on the site beside an interaction they may see. */
        $arg = (array) $item;
        $arg['plugin'] = 'interactivevideo';

        /* editmode is the one argument that is legitimately not a column: several content types
           (local_ivannotation, local_ivform, local_ivinlineannotation) set it in their own JS to ask
           for the draft file area instead of the permanent one while their edit form is open. It
           survives the rebuild, but only for someone who may actually edit here — a learner asserting
           it would otherwise decide a server-side file path for themselves. */
        $arg['editmode'] = $wantseditmode
            && \mod_interactivevideo\local\coursestaff::is_staff($context, 'mod/interactivevideo:edit');

        /* The handler comes from the row's own type, never from the client-side 'prop' blob,
           which is not a stored column and would let a crafted payload name any autoloadable class. */
        $classmap = self::get_contenttype_class_map();
        $class = $classmap[$type] ?? '';
        if ($class === '' || !class_exists($class)) {
            return '';
        }

        $contenttype = new $class($arg);
        return $contenttype->get_content($arg);
    }

    /**
     * The capability whose holders receive interaction rows as stored rather than projected.
     *
     * mod_flexbook overrides it, so the projection helpers below serve both modules.
     *
     * @return string The capability name.
     */
    protected static function item_edit_capability(): string {
        return 'mod/interactivevideo:edit';
    }

    /**
     * The main class instance of the content type an interaction row names, resolved once per request.
     *
     * Built from the list with activation not enforced: a paid type whose licence lapsed still has its
     * rows projected and still has its client saves refused. The instance is shared by every caller in
     * the request, so it is asked questions and never handed per-row state. Keyed on the class and the
     * enabled list, for the reason get_component_for_type() gives.
     *
     * @param string $type The interaction type name, from the row's own type column.
     * @return object|null The instance, or null when no enabled content type declares that name.
     */
    public static function get_contenttype_handler(string $type): ?object {
        static $classes = [];
        static $handlers = [];

        $key = static::class . '|' . static::enabled_types_config();
        if (!array_key_exists($key, $classes)) {
            $classes[$key] = [];
            foreach (static::get_all_activitytypes_unfiltered(true) as $properties) {
                $class = (string) ($properties['class'] ?? '');
                if (!empty($properties['name']) && $class !== '' && class_exists($class)) {
                    $classes[$key][(string) $properties['name']] = $class;
                }
            }
        }
        if (!isset($classes[$key][$type])) {
            return null;
        }
        if (!isset($handlers[$key][$type])) {
            $class = $classes[$key][$type];
            $handlers[$key][$type] = new $class();
        }
        return $handlers[$key][$type];
    }

    /**
     * Whether an interaction type is graded by its content type's server code.
     *
     * Declared by the content type as public $servergraded = true. See docs/server-graded-items.md.
     *
     * @param string $type The interaction type name, from the row's own type column.
     * @return bool
     */
    public static function is_server_graded_type(string $type): bool {
        $handler = static::get_contenttype_handler($type);
        // Read through empty(): a content type that does not extend the base class has no such property.
        return $handler !== null && !empty($handler->servergraded);
    }

    /**
     * The component whose strings this module's refusals are worded in.
     *
     * mod_flexbook overrides it, so the inherited refusals below speak its language file.
     *
     * @return string
     */
    protected static function lang_component(): string {
        return 'mod_interactivevideo';
    }

    /**
     * Assert that the browser may write completion or log data for interactions of this type.
     *
     * Two refusals. A server-graded type's completions and log rows are written by its own grader,
     * through record_graded_completion(). And a type no enabled content type declares is refused too,
     * since nothing can say whether it is server-graded: a disabled or uninstalled grading type must not
     * become writable from the browser by being switched off.
     *
     * @param string $type The interaction type name, from the stored row.
     * @return void
     * @throws \moodle_exception contenttypeunknown or servergradeditem.
     */
    public static function require_client_writable_type(string $type): void {
        if (static::get_contenttype_handler($type) === null) {
            throw new \moodle_exception('contenttypeunknown', 'mod_interactivevideo');
        }
        if (static::is_server_graded_type($type)) {
            throw new \moodle_exception('servergradeditem', static::lang_component());
        }
    }

    /**
     * Whether an interaction type keeps its own records in interactivevideo_log.
     *
     * Declared by the content type as public $ownslog = true, the way $servergraded is declared: its
     * log rows (votes, submissions, posts) are written and validated by the type's own services, so the
     * module's generic log writes must leave them alone. See docs/server-graded-items.md.
     *
     * @param string $type The interaction type name, from the row's own type column.
     * @return bool
     */
    public static function is_log_owned_type(string $type): bool {
        $handler = static::get_contenttype_handler($type);
        // Read through empty(): a content type that does not extend the base class has no such property.
        return $handler !== null && !empty($handler->ownslog);
    }

    /**
     * Assert that the browser may write a log row, or a file of one, for interactions of this type.
     *
     * Everything require_client_writable_type() refuses, and a type that owns its log rows: those are
     * written through the type's own services, which apply rules (one vote, a closed form) that the
     * module's generic save_log and recording upload know nothing of.
     *
     * @param string $type The interaction type name, from the stored row.
     * @return void
     * @throws \moodle_exception contenttypeunknown, servergradeditem or ownedlogitem.
     */
    public static function require_client_writable_log_type(string $type): void {
        static::require_client_writable_type($type);
        if (static::is_log_owned_type($type)) {
            throw new \moodle_exception('ownedlogitem', static::lang_component());
        }
    }

    /**
     * Resolve an interaction a learner asks to clear from their own completion, and require it may be.
     *
     * The completion row decides the activity, so the item has to belong to it; an item id of another
     * activity is refused rather than looked up through its own. A server-graded result is the grader's
     * to record, and its retry and last-attempt rules never allowed a learner to withdraw it.
     *
     * @param int $itemid The interaction id the request names.
     * @param int $instanceid The activity instance id of the completion row, not a posted value.
     * @return \stdClass The interaction row as resolve_item_context() returns it.
     * An id with no row gets the same refusal as an item of another activity, so the clear does not tell a
     * learner which interaction ids exist on the site.
     *
     * @throws \moodle_exception nopermission for an item of another activity or with no row; contenttypeunknown
     *         or servergradeditem from require_client_writable_type().
     */
    public static function require_own_clearable_item(int $itemid, int $instanceid): \stdClass {
        try {
            [$item] = static::resolve_item_context($itemid);
        } catch (\dml_missing_record_exception $e) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
        if ((int) $item->annotationid !== $instanceid) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
        static::require_client_writable_type((string) $item->type);
        return $item;
    }

    /**
     * Require that a learner's own clear of one interaction is one the activity offers.
     *
     * The rules the player applies before it shows the delete control (buildMessageTitle() in
     * amd/src/displaycontent.js), which a request can skip: an interaction with completion that is not
     * manual or none, whose deletebeforecomplete applies while the activity is not complete for the
     * learner and deleteaftercomplete once it is. The player's "complete" is any recorded state other than
     * incomplete, failed included. And a type that owns its log rows is never cleared this way, whatever its
     * settings: a vote or a submission withdrawn here could be cast again past the type's own rules.
     *
     * deleteaftercomplete also offers the clear of an interaction that is not among the learner's completed
     * ones, whatever the activity's state. The player's deleteProgress() (amd/src/type/base.js) un-marks the
     * interaction through save_progress() before it asks for the clear, and that un-mark can take the
     * activity back to incomplete; what is left to clear then is the log rows of an interaction that no
     * longer counts. The same answer for an interaction the learner never completed is harmless: there is
     * no completion of it to withdraw, so no XP, grade or activity state changes, and the log rows of a type
     * that keeps records of its own were refused above.
     *
     * Called after require_own_clearable_item(), which resolves the item against the completion row and
     * keeps its behaviour for the callers in other plugins. Reads this module's tables. The deletion settings
     * are decided by own_withdrawal_offered(), which the learner's un-mark through save_progress() asks too.
     *
     * @param \stdClass $item The interaction as require_own_clearable_item() returns it: id, annotationid, type.
     * @param \stdClass|\cm_info $cm The course module of the completion row.
     * @param int $userid The owner of the completion row, whose activity completion decides.
     * @return void
     * @throws \moodle_exception ownedlogitem for a type that owns its log rows; nopermission when the
     *         interaction does not offer the clear in the learner's state.
     */
    public static function require_own_clear_allowed(\stdClass $item, $cm, int $userid): void {
        global $DB;

        if (static::is_log_owned_type((string) $item->type)) {
            throw new \moodle_exception('ownedlogitem', static::lang_component());
        }
        $settings = self::read_own_withdrawal_settings((int) $item->id, $cm);
        if (!$settings) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
        if (empty($settings->hascompletion) || in_array($settings->completiontracking, ['manual', 'none'], true)) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }

        // Asked only of an incomplete activity whose interaction sets deleteaftercomplete alone.
        $counted = function () use ($DB, $cm, $userid, $item): bool {
            $rows = self::read_from_primary(
                function () use ($DB, $cm, $userid) {
                    return $DB->get_fieldset_select(
                        'interactivevideo_completion',
                        'completeditems',
                        'cmid = :cmid AND userid = :userid',
                        ['cmid' => $cm->instance, 'userid' => $userid]
                    );
                },
                'interactivevideo_completion'
            );
            foreach ($rows as $completeditems) {
                $ids = json_decode((string) $completeditems);
                if (is_array($ids) && in_array((string) $item->id, array_map('strval', $ids), true)) {
                    return true;
                }
            }
            return false;
        };
        if (!self::own_withdrawal_offered((string) $settings->advanced, $cm, $userid, $counted)) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
    }

    /**
     * Require that a learner's un-mark of an interaction they have completed is one the activity offers.
     *
     * The browser's un-mark withdraws the completion, its XP and its share of the grade just as the learner's own
     * clear does, but it deletes no log row or file (only the clear does). It follows the same deletion settings in
     * the same activity state (own_withdrawal_offered()), with one addition: an interaction with manual completion
     * tracking is marked and un-marked by hand, which is the feature, so its un-mark is always offered. A type that
     * owns its log rows follows the settings like any other; an un-mark never touches log rows, so the clear's
     * refusal of it does not apply here.
     *
     * Only for an interaction among the learner's completed ones: un-marking any other changes no completion.
     * Called by commit_item_completion() under the completion lock, for a save from the browser only; a grader's
     * withdrawal through record_graded_completion() and a teacher's clear never come here.
     *
     * @param int $itemid The interaction id, already known to be a reachable gradable one of the activity.
     * @param \stdClass|\cm_info $cm The activity's course module.
     * @param int $userid The learner whose completion is un-marked.
     * @return void
     * @throws \moodle_exception nopermission when the interaction does not offer it in the learner's state.
     */
    private static function require_own_unmark_allowed(int $itemid, $cm, int $userid): void {
        $settings = self::read_own_withdrawal_settings($itemid, $cm);
        if (!$settings) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
        if ($settings->completiontracking === 'manual') {
            return;
        }
        // The interaction is among the completed ones, so the clause for one that no longer counts never offers it.
        $counted = function (): bool {
            return true;
        };
        if (!self::own_withdrawal_offered((string) $settings->advanced, $cm, $userid, $counted)) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
    }

    /**
     * The columns of an interaction that decide whether its learner may withdraw their own completion of it.
     *
     * From the primary: the settings decide a deletion, and a lagging replica could still offer it.
     *
     * @param int $itemid The interaction id.
     * @param \stdClass|\cm_info $cm The activity's course module; an interaction of another activity is not found.
     * @return \stdClass|false id, advanced, hascompletion and completiontracking, or false when there is no such row.
     */
    private static function read_own_withdrawal_settings(int $itemid, $cm) {
        global $DB;
        return self::read_from_primary(
            function () use ($DB, $itemid, $cm) {
                return $DB->get_record(
                    'interactivevideo_items',
                    ['id' => $itemid, 'annotationid' => $cm->instance],
                    'id, advanced, hascompletion, completiontracking',
                    IGNORE_MISSING
                );
            },
            'interactivevideo_items'
        );
    }

    /**
     * Whether an interaction's own deletion settings offer the learner's withdrawal of it in their activity state.
     *
     * The one decision the learner's own clear (require_own_clear_allowed()) and their un-mark
     * (require_own_unmark_allowed()) share, so that the two cannot disagree. deletebeforecomplete offers it while
     * the activity is not complete for the learner and deleteaftercomplete once it is; the player's "complete" is
     * any recorded state other than incomplete, failed included. deleteaftercomplete also offers it, whatever the
     * state, for an interaction that is no longer among the learner's completed ones (see
     * require_own_clear_allowed() for why).
     *
     * @param string $advanced The interaction's advanced column, as read_own_withdrawal_settings() returns it.
     * @param \stdClass|\cm_info $cm The activity's course module.
     * @param int $userid The learner, whose activity completion decides.
     * @param callable $counted Answers whether the interaction is still among the learner's completed ones; called
     *      only when the answer decides.
     * @return bool
     */
    private static function own_withdrawal_offered(string $advanced, $cm, int $userid, callable $counted): bool {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');

        $completed = false;
        $completion = new \completion_info(get_course($cm->course));
        if ($completion->is_enabled($cm)) {
            if (self::uses_read_replica()) {
                self::pin_tables_to_primary('course_modules_completion', 'course_modules_viewed');
            }
            $completed = (int) $completion->get_data($cm, false, $userid)->completionstate !== COMPLETION_INCOMPLETE;
        }
        $settings = json_decode($advanced, true);
        // The player tests a flag with ==, so 1, "1" and true all offer it.
        $offers = function (string $setting) use ($settings): bool {
            $value = is_array($settings) ? ($settings[$setting] ?? 0) : 0;
            return is_numeric($value) ? (float) $value == 1 : $value === true;
        };
        $flag = $completed ? 'deleteaftercomplete' : 'deletebeforecomplete';
        if ($offers($flag)) {
            return true;
        }
        if (!$completed && $offers('deleteaftercomplete')) {
            return !$counted();
        }
        return false;
    }

    /**
     * Resolve the source activity of an import and require that the caller may edit it.
     *
     * Import copies whole rows, answer keys included, so reading the source is an editor's right, not a
     * viewer's: an author of one activity who is only a learner in another must not copy its keys out, and nor
     * may an editor whose own enrolment in the source course has lapsed
     * ({@see \mod_interactivevideo\local\coursestaff::enters()}).
     *
     * @param int $sourceinstance The source interactive video instance id.
     * @return array [stdClass $cm, \context_module $context] of the source.
     * @throws \require_login_exception When the caller has no active way into the source course as staff.
     * @throws \moodle_exception activityiscurrentlyhidden when the source is hidden or restricted for the caller.
     * @throws \required_capability_exception When the caller may not edit the source activity.
     */
    public static function require_import_source_access($sourceinstance): array {
        [$sourcecm, $sourcecontext] = self::resolve_instance_context($sourceinstance);
        // Checking the capability alone answers "does this role grant it here" and never looks at
        // uservisible, so hiding the source activity or gating it behind a restriction did not stop
        // its interactions, and their files, being copied out. require_login() would answer it, but it
        // calls $PAGE->set_course()/set_cm() a second time in a request that already ran it for the
        // target, which throws once the theme is set up; the same two checks are made without $PAGE. The
        // course half is the staff one, not can_access_course(): a password-less guest method would let back
        // in an editor whose own enrolment in the source has lapsed, and their role still answers :edit.
        global $USER;
        \mod_interactivevideo\local\coursestaff::require_staff($sourcecontext, 'mod/interactivevideo:edit');
        $cminfo = get_fast_modinfo($sourcecm->course, (int) $USER->id)->get_cm($sourcecm->id);
        if (!$cminfo->uservisible) {
            throw new \moodle_exception('activityiscurrentlyhidden');
        }
        return [$sourcecm, $sourcecontext];
    }

    /**
     * Interaction rows as the current user may receive them.
     *
     * Someone holding the module's edit capability gets the rows untouched. Anyone else gets each row
     * through its content type's learner_item(), on a copy, so the shared item cache is never written
     * through; a row whose type no enabled content type declares is left out, since its handler is the
     * only thing that knows what in it is safe to send and the player discards it anyway.
     *
     * @param array $items Rows as stdClass objects or arrays, keyed however the caller keys them.
     * @param \context $context The module context the rows belong to.
     * @return array The rows to send, in the same shape and with the same keys.
     * @throws \coding_exception When a server-graded content type declares no learner_item().
     */
    public static function project_items_for_viewer(array $items, \context $context): array {
        if (\mod_interactivevideo\local\coursestaff::is_staff($context, static::item_edit_capability())) {
            return $items;
        }
        $projected = [];
        foreach ($items as $key => $item) {
            $row = self::learner_projection($item, $context);
            if ($row !== null) {
                $projected[$key] = $row;
            }
        }
        return $projected;
    }

    /**
     * One interaction row as the current user may receive it.
     *
     * @param \stdClass|array $item The row.
     * @param \context $context The module context the row belongs to.
     * @return \stdClass|array|null The row to send, in the shape it came in, or null when it may not be sent.
     * @throws \coding_exception When a server-graded content type declares no learner_item().
     */
    public static function project_item_for_viewer($item, \context $context) {
        if (\mod_interactivevideo\local\coursestaff::is_staff($context, static::item_edit_capability())) {
            return $item;
        }
        return self::learner_projection($item, $context);
    }

    /**
     * The interactions of an activity as the current user may receive them, as a list.
     *
     * What the player payloads send: view.php's inline block and ajax.php's get_items here,
     * view.php's annotations block in mod_flexbook.
     *
     * @param int $activityid What get_items() takes: the instance id here, the course module id in mod_flexbook.
     * @param \context $context The module context.
     * @return array The rows to send.
     */
    public static function get_items_for_viewer($activityid, \context $context): array {
        return array_values(static::project_items_for_viewer(static::get_items($activityid, $context->id), $context));
    }

    /**
     * Run one row through its content type's learner_item().
     *
     * @param \stdClass|array $item The row.
     * @param \context $context The module context the row belongs to.
     * @return \stdClass|array|null The projected copy in the shape it came in, or null when no handler resolves.
     * @throws \coding_exception When a server-graded content type declares no learner_item().
     */
    private static function learner_projection($item, \context $context) {
        $isarray = is_array($item);
        $stored = (object) $item;
        // A copy: cached rows can come back as the very objects the cache holds.
        $row = $isarray ? (object) $item : clone $item;
        $type = (string) ($row->type ?? '');
        $handler = static::get_contenttype_handler($type);
        if ($handler === null) {
            return null;
        }
        if (method_exists($handler, 'learner_item')) {
            $row = $handler->learner_item($row, $context);
        } else if (static::is_server_graded_type($type)) {
            throw new \coding_exception("Server-graded content type {$type} declares no learner_item()");
        }
        // What routes the row is the module's to say, not the projection's.
        foreach (['id', 'type', 'annotationid', 'cmid', 'contextid'] as $field) {
            if (property_exists($stored, $field)) {
                $row->$field = $stored->$field;
            }
        }
        return $isarray ? (array) $row : $row;
    }

    /**
     * Resolve the completion record, course module and module context for a completion record id.
     *
     * @param int $recordid The interactivevideo_completion record id.
     * @return array [stdClass $record, stdClass $cm, \context_module $context]
     */
    public static function resolve_completion_context($recordid) {
        global $DB;
        $record = $DB->get_record('interactivevideo_completion', ['id' => $recordid], 'id, cmid, userid', MUST_EXIST);
        [$cm, $context] = self::resolve_instance_context($record->cmid);
        return [$record, $cm, $context];
    }

    /**
     * Resolve the activity a batch of completion record ids is about, from the first one that still exists.
     *
     * A batch that stopped part-way is sent again whole, and the ids it starts with are then the ones already deleted.
     * The caller still has to hold every other id to the activity this answers.
     *
     * @param array $recordids The interactivevideo_completion record ids, at least one.
     * @return array As {@see self::resolve_completion_context()}, whose refusal it gives when none exists.
     */
    public static function resolve_completion_batch_context(array $recordids): array {
        global $DB;
        $present = self::read_from_primary(
            fn() => $DB->get_records_list('interactivevideo_completion', 'id', $recordids, '', 'id'),
            'interactivevideo_completion'
        );
        $existing = array_filter($recordids, fn($recordid) => isset($present[$recordid]));
        return self::resolve_completion_context(reset($existing) ?: reset($recordids));
    }

    /**
     * Require that the caller may act on another user's data in this activity.
     *
     * Acting on your own data is always allowed. Anything else needs the plugin's own report
     * capability, and fails loudly: silently substituting the caller's own id would send a write
     * meant for one learner to another learner's record.
     *
     * Under separate groups the other user must also be one the caller may see
     * ({@see self::require_user_in_visible_group()}).
     *
     * @param int $userid The user whose data is being touched.
     * @param \context $context The module context of the activity.
     * @param string $capability The capability required to act on somebody else's data.
     * @return void
     * @throws \required_capability_exception When the caller lacks the capability.
     * @throws \moodle_exception groupnotamember when separate groups hide the user from the caller.
     */
    public static function require_user_access($userid, $context, $capability = 'mod/interactivevideo:viewreport') {
        global $USER;
        if ((int) $userid === (int) $USER->id) {
            return;
        }
        \mod_interactivevideo\local\coursestaff::require_staff($context, $capability);
        if ($context instanceof \context_module) {
            self::require_user_in_visible_group($context, (int) $userid);
        }
    }

    /**
     * Require that the caller may see a user under the activity's separate groups.
     *
     * Core's rule ({@see \mod_interactivevideo\local\group_visibility::user_visible()}): without
     * moodle/site:accessallgroups, a user who shares no group with the caller in the activity's grouping
     * is out of reach, a learner in no group included. Visible groups and no groups restrict nothing, and
     * the caller's own data is never restricted. The user is the owner of the data acted on, so a caller
     * acting on a stored record passes the record's owner, never a user id the request carried.
     *
     * @param \context_module $context The activity's module context.
     * @param int $targetuserid The user whose data is being reached.
     * @return void
     * @throws \moodle_exception groupnotamember when separate groups hide the user from the caller.
     */
    public static function require_user_in_visible_group(\context_module $context, int $targetuserid): void {
        if (!\mod_interactivevideo\local\group_visibility::user_visible($context, $targetuserid)) {
            throw new \moodle_exception('groupnotamember', 'group');
        }
    }

    /**
     * The users whose logs a get_logs_by_userids request may read.
     *
     * Without viewreport the list narrows to the caller's own id rather than failing: preview asks for the
     * guest user's id, and a refusal there would stall the interaction renderer instead of showing no peer
     * answers. With it, every user must be one the caller may see under separate groups, and one who is not
     * refuses the whole list, as a group outside the caller's refuses the report
     * ({@see self::resolve_report_group()}): a list cut down silently would read as learners with no answers.
     *
     * @param \context_module $context The activity's module context.
     * @param array $userids The requested user ids, integers.
     * @return array The user ids to read.
     * @throws \moodle_exception groupnotamember when separate groups hide one of them from the caller.
     */
    public static function resolve_log_userids(\context_module $context, array $userids): array {
        global $USER;
        if (!\mod_interactivevideo\local\coursestaff::is_staff($context, 'mod/interactivevideo:viewreport')) {
            return array_values(array_intersect($userids, [(int) $USER->id]));
        }
        foreach ($userids as $userid) {
            self::require_user_in_visible_group($context, (int) $userid);
        }
        return array_values($userids);
    }

    /**
     * The group a report request may read, decided by the activity's group mode.
     *
     * The requested group id is never trusted: a teacher restricted to their own groups must not read
     * another group's learners by naming its id, nor every learner by sending none. This is the rule
     * core applies to the group menu ({@see groups_get_activity_group()}): "all participants" is open
     * only in visible groups mode or with moodle/site:accessallgroups, and a named group must be one
     * the caller may see in this activity's grouping. Without group mode any group of the course may
     * filter the list, since every learner is visible anyway; a group of another course never may.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @param \context_module $context Its module context.
     * @param int $groupid The requested group, 0 for all participants.
     * @return int The group id to filter on, 0 for all participants.
     * @throws \moodle_exception notingroup when the caller may not see all participants and asked to;
     *     invalidgroupid when the named group is not one the caller may see here.
     */
    public static function resolve_report_group($cm, \context_module $context, int $groupid): int {
        $groupmode = groups_get_activity_groupmode($cm);
        if ($groupid === 0) {
            if ($groupmode == SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context)) {
                throw new \moodle_exception('notingroup');
            }
            return 0;
        }
        $allowed = $groupmode == NOGROUPS
            ? groups_get_all_groups($cm->course)
            : groups_get_activity_allowed_groups($cm);
        if (empty($allowed) || !array_key_exists($groupid, $allowed)) {
            throw new \moodle_exception('invalidgroupid', 'error');
        }
        return $groupid;
    }

    /**
     * Whether a request asking for preview mode gets it.
     *
     * Preview is the editor's rehearsal of the activity: no view event, no view completion and no
     * progress saved. A learner asking for it would opt out of all three, so the request counts only
     * from someone who may edit the activity, manage the course's interactive videos (the manage
     * page's poster modal loads the player this way) or read its reports (local_ivreaction's report
     * iframe does). All three are staff capabilities that no learner role holds, and each counts only for who
     * enters the course as staff ({@see \mod_interactivevideo\local\coursestaff::is_staff()}).
     *
     * @param bool $requested Whether the request asked for preview mode.
     * @param \context_module $context The activity's module context.
     * @return bool
     */
    public static function resolve_preview(bool $requested, \context_module $context): bool {
        if (!$requested) {
            return false;
        }
        $editororreporter = ['mod/interactivevideo:edit', 'mod/interactivevideo:viewreport'];
        return \mod_interactivevideo\local\coursestaff::is_staff($context, $editororreporter)
            || \mod_interactivevideo\local\coursestaff::is_staff($context->get_course_context(), 'mod/interactivevideo:manage');
    }

    /**
     * The interaction rows the course's activity list may carry for one activity.
     *
     * The list is open to anyone holding mod/interactivevideo:manage on the course, and nothing on
     * the page reads the rows: it only counts them, which is done from the full set. So they are
     * kept for the activities the viewer may edit, where the editor would show them anyway, and
     * withheld from the rest, whose rows include the answers of question-type interactions.
     *
     * @param \cm_info $cm The activity.
     * @param array $items Its interaction rows.
     * @return array The rows, or none.
     */
    public static function manage_list_items(\cm_info $cm, array $items): array {
        return \mod_interactivevideo\local\coursestaff::is_staff($cm->context, 'mod/interactivevideo:edit') ? $items : [];
    }

    /**
     * Acquire the per-(instance, user) completion lock.
     *
     * Every writer of a completion row must hold this lock, otherwise the read-modify-write blocks
     * serialised here can still interleave with an unlocked writer and lose data.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @param int $userid The user id.
     * @param int $timeout Seconds to wait for the lock.
     * @return \core\lock\lock|false The lock, or false when it could not be acquired.
     */
    public static function get_completion_lock($interactivevideo, $userid, $timeout = self::COMPLETION_LOCK_TIMEOUT) {
        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_interactivevideo_completion');
        return $lockfactory->get_lock("completion_{$interactivevideo}_{$userid}", $timeout);
    }

    /**
     * Run a read against the primary database, never a read replica.
     *
     * The completion lock serialises the writers of a row; it cannot make the row they read current.
     * On a site with $CFG->dboptions['readonly'] configured, a read-modify-write can hold the lock
     * perfectly and still compute from a copy that predates the previous holder's commit — which is
     * how a second completion row gets created for a learner who already has one, and how zeroed
     * progress reaches a shared cache with an hour of TTL. Every read whose answer decides a write
     * has to come from the primary.
     *
     * Moodle's own way to say this is mark_tables_for_primary(), declared on moodle_database (a no-op
     * there; moodle_read_replica_trait implements it) and returning at once when no replica is
     * configured.
     *
     * @param callable $read Performs the read and returns its result.
     * @param string ...$tables Unprefixed names of the tables being read.
     * @return mixed Whatever $read returned.
     */
    public static function read_from_primary(callable $read, string ...$tables) {
        global $DB;

        $DB->mark_tables_for_primary(...$tables);
        return $read();
    }

    /**
     * Point the next reads of these tables at the primary, without owning the read.
     *
     * read_from_primary() wants the read in a callback, which is no use when the reader is core: the
     * activity completion core re-derives after a save reads the row this plugin just wrote, and it
     * cannot be handed a closure. What can be done is to restamp the tables as just-written right
     * before core is called, so its reads land inside the replica-latency window and go to the
     * primary.
     *
     * @param string ...$tables Unprefixed table names.
     * @return bool Always true on the supported branches; kept for callers, the dependants among them,
     *      that test it.
     */
    public static function pin_tables_to_primary(string ...$tables) {
        global $DB;

        $DB->mark_tables_for_primary(...$tables);
        return true;
    }

    /**
     * Whether this site reads through a database replica at all.
     *
     * Everything about replica staleness is conditional on this, and most sites answer no, so it is
     * worth asking before paying for a defence against it.
     *
     * @return bool
     */
    public static function uses_read_replica() {
        global $CFG;
        return !empty($CFG->dboptions['readonly']);
    }

    /**
     * The course-level default settings for this activity, cache-first.
     *
     * The empty answer is cached too, as an empty array, so a course without a settings row keeps
     * being answered from the cache instead of re-querying on every read — and stays
     * distinguishable from a miss, which get() reports as false. The database read goes through
     * read_from_primary() because what it returns is published into a cache with no TTL.
     *
     * @param int $courseid The course id.
     * @return \stdClass The settings row, or an object with no properties when the course has none.
     */
    public static function get_course_settings($courseid) {
        global $DB;

        $cache = \cache::make('mod_interactivevideo', 'interactivevideo_settings');
        $settings = $cache->get($courseid);
        if ($settings === false) {
            $settings = self::read_from_primary(
                function () use ($DB, $courseid) {
                    return $DB->get_record('interactivevideo_settings', ['courseid' => $courseid]);
                },
                'interactivevideo_settings'
            );
            $cache->set($courseid, $settings ?: []);
        }

        // A shallow copy, so a caller editing the result cannot corrupt the cached entry.
        return (object) (array) ($settings ?: []);
    }

    /**
     * Drop the cached course settings, so the next read of get_course_settings() reaches the database.
     *
     * For a writer of the settings row other than the settings form, which caches what it writes.
     *
     * @param int $courseid The course.
     * @return void
     */
    public static function invalidate_course_settings(int $courseid): void {
        \cache::make('mod_interactivevideo', 'interactivevideo_settings')->delete($courseid);
    }

    /**
     * Get the items of an interactive video that count towards completion.
     *
     * Shares one implementation with \mod_interactivevideo\completion\custom_completion::get_state():
     * interactions outside the trimmed start/end window, inside a skip segment, or belonging to a
     * content type the site has disabled, do not count. One implementation means the stored
     * completionpercentage cannot contradict the activity completion state core awards.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @return array Map of item id => configured xp for the items that count towards completion.
     */
    public static function get_completion_items($interactivevideo) {
        return self::get_completion_inputs($interactivevideo)['items'];
    }

    /**
     * Everything the completion calculation is a function of, from one read of the activity.
     *
     * save_progress needs the gradable interactions, how each of them is tracked and the percentage
     * that counts as complete; the trim window and the threshold come from the same instance row.
     * Kept separate from get_completion_items() so that method's meaning and signature stay what
     * every caller, here and in the plugins that extend this class, expects.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @return array ['items' => map of item id to configured xp, 'tracking' => map of item id to
     *      completion tracking mode, 'threshold' => percentage, 0 when unset, 'rows' => the reachable
     *      interaction rows themselves, keyed by id, which the outcome rating reads its mappings from]
     */
    public static function get_completion_inputs($interactivevideo) {
        global $DB;

        /* From the primary: these values are the completion calculation's inputs, and the result
           is written back and drives the grade and the activity completion state. A threshold or a
           trim window read a moment behind produces a percentage that is wrong and then stored,
           which outlasts the staleness that caused it. */
        $video = self::read_from_primary(
            function () use ($DB, $interactivevideo) {
                return $DB->get_record(
                    'interactivevideo',
                    ['id' => $interactivevideo],
                    'id, starttime, endtime, completionpercentage'
                );
            },
            'interactivevideo'
        );
        if (!$video) {
            return ['items' => [], 'tracking' => [], 'threshold' => 0, 'rows' => []];
        }

        /* One reachability rule for the whole plugin. The instance record is handed over so the trim
           window comes from the pinned read above rather than from a second, unpinned one. */
        $items = self::get_reachable_gradable_items($interactivevideo, 0, $video);

        $map = [];
        $tracking = [];
        foreach ($items as $item) {
            $map[(string) $item->id] = (float) $item->xp;
            $tracking[(string) $item->id] = (string) $item->completiontracking;
        }

        return [
            'items' => $map,
            'tracking' => $tracking,
            'threshold' => (int) $video->completionpercentage,
            'rows' => $items,
        ];
    }

    /**
     * The enabled content types, as installed_contenttypes::get_enabled() resolves them.
     *
     * Overridable because mod_flexbook extends this class and keeps its own enabled list. Any
     * inherited method that memoises per configuration must go through this, and must key on
     * static::class as well: a static inside a method is shared by every class that inherits it,
     * so without both the subclass would read this class's answer.
     *
     * @return string Comma separated component list; every installed type when none was chosen.
     */
    protected static function enabled_types_config() {
        return implode(',', \mod_interactivevideo\local\installed_contenttypes::get_enabled());
    }

    /**
     * The short type names of the content types currently enabled site-wide.
     *
     * Matched the same way the player does in viewannotation.js::filterAnnotations(): an
     * exact comparison against each content type's own reported name. The stored config is
     * a list of component names, so a substring test against it over-matches whenever one
     * short name happens to appear inside an unrelated component name.
     *
     * Activation is deliberately NOT enforced here. This list feeds
     * get_reachable_gradable_items(), and therefore grading, completion and the activity card.
     * Dropping a deactivated type from it would silently rebase every affected learner's grade:
     * somebody who had completed 3 of 5 interactions would become 3 of 3. Deactivation hides
     * interactions from learners; it must not move anybody's existing grade.
     *
     * @return array Short type names, e.g. ['richtext', 'chapter'].
     */
    public static function get_enabled_type_names() {
        // Memoised against the configured list itself, so enabling or disabling a content
        // type takes effect immediately rather than being masked until the next request.
        static $cache = [];

        $key = static::class . '|' . static::enabled_types_config();
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = array_column(static::get_all_activitytypes_unfiltered(), 'name');
        }

        return $cache[$key];
    }

    /**
     * Map an interaction type name to the component that provides it.
     *
     * Built from the unenforced list so a deactivated type still resolves; callers need the
     * component precisely in order to ask whether it is usable.
     *
     * @param string $type Interaction type name, e.g. 'form'.
     * @return string Component name, or '' when the type is unknown.
     */
    public static function get_component_for_type($type) {
        // Keyed on the configured list, not a bare static: a plain static survives between tests
        // in one process and masks a changed configuration.
        static $maps = [];

        $key = static::class . '|' . static::enabled_types_config();
        if (!array_key_exists($key, $maps)) {
            $map = [];
            foreach (static::get_all_activitytypes_unfiltered() as $properties) {
                $component = $properties['component'] ?? ($properties['stringcomponent'] ?? '');
                if ($component !== '') {
                    $map[$properties['name']] = $component;
                }
            }
            $maps[$key] = $map;
        }

        return $maps[$key][$type] ?? '';
    }

    /**
     * Activity types with the unusable ones removed rather than merely flagged.
     *
     * get_all_activitytypes() keeps a deactivated type in the authoring list, flagged 'inactive',
     * so a teacher can still see their content. That is wrong for the class allow lists, which
     * decide what may actually be instantiated and rendered — there a deactivated type must be
     * absent, or the licence could be bypassed by driving the content type directly.
     *
     * @return array
     */
    public static function get_usable_activitytypes() {
        return array_values(array_filter(static::get_all_activitytypes(), function ($properties) {
            return empty($properties['inactive']);
        }));
    }

    /**
     * Whether an interaction type may be created or edited on this site.
     *
     * Non-throwing form of {@see self::require_usable_type()}, for bulk paths that should skip
     * an unusable interaction rather than abort everything around it.
     *
     * @param string $type Interaction type name.
     * @return bool
     */
    public static function type_is_usable($type) {
        $component = static::get_component_for_type($type);

        return $component !== ''
            && \mod_interactivevideo\local\contenttype_activation::is_usable($component);
    }

    /**
     * Assert that an interaction type may be created or edited on this site.
     *
     * Hiding a type from the chooser is presentation; this is the enforcement. Called from every
     * path that writes an interactivevideo_items row.
     *
     * @param string $type Interaction type name.
     * @throws moodle_exception When the type belongs to a content type that is not activated.
     */
    public static function require_usable_type($type) {
        $component = static::get_component_for_type($type);
        if ($component === '') {
            // Unknown type: not something this site can author, whatever the reason.
            throw new \moodle_exception('contenttypeunknown', 'mod_interactivevideo');
        }

        if (!\mod_interactivevideo\local\contenttype_activation::is_usable($component)) {
            throw new \moodle_exception('contenttypenotusable', 'mod_interactivevideo');
        }
    }

    /**
     * The gradable interactions a learner can actually reach in an activity.
     *
     * Three things put an interaction out of reach, and all must be excluded from any XP
     * total or the learner is measured against work the player never shows them:
     *
     * - Its content type has been disabled site-wide.
     * - It sits outside the activity's trimmed start/end window.
     * - It sits inside a skipped segment, which the player jumps over.
     *
     * This is the single definition of reachability, mirroring what the player does in
     * viewannotation.js::filterAnnotations() and getRelevantAnnotations(). Note the window
     * rule differs for skip segments: one is relevant when it *overlaps* the window, since
     * a segment starting before the trim point still hides what follows it.
     *
     * @param int $interactivevideo The instance id.
     * @param int $contextid Unused since the item read stopped going through get_items(); kept so
     *      the signature stays stable for existing callers.
     * @param stdClass|null $instance The instance record, fetched if not supplied.
     * @return array Reachable gradable items, keyed by item id.
     */
    public static function get_reachable_gradable_items($interactivevideo, $contextid, $instance = null) {
        global $DB;

        if ($instance === null) {
            /* From the primary: the trim window read here is the grade denominator's input, and that
               denominator is written back and cached. A window read a moment behind produces a
               percentage that is wrong and then stored, which outlasts the staleness that caused it. */
            $instance = self::read_from_primary(
                function () use ($DB, $interactivevideo) {
                    return $DB->get_record(
                        'interactivevideo',
                        ['id' => $interactivevideo],
                        'id, starttime, endtime',
                        MUST_EXIST
                    );
                },
                'interactivevideo'
            );
        }
        $start = (float) $instance->starttime;
        $end = (float) $instance->endtime;
        // The end time is normalised to the video duration when the activity is saved, but a record
        // that never went through that path would otherwise exclude every timed interaction and
        // silently zero the whole activity. An unusable window means "not trimmed".
        $trimmed = $end > $start;
        $enabled = self::get_enabled_type_names();

        // Unfiltered: the skip segments themselves are needed to work out what they hide.
        $items = self::get_cached_items($interactivevideo);

        $inwindow = array_filter($items, function ($item) use ($start, $end, $trimmed, $enabled) {
            // An empty list means the enabled types could not be resolved. Excluding
            // everything would silently zero every learner's denominator, so fail open.
            if (!empty($enabled) && !in_array($item->type, $enabled, true)) {
                return false;
            }
            if (!$trimmed) {
                // No usable window, so nothing is out of it. Skip segments still come through:
                // they hide interactions whether or not the activity was trimmed.
                return true;
            }
            if ($item->type === 'skipsegment') {
                // A skip segment counts when it overlaps the window, not only when it is
                // wholly inside it. Its end timestamp lives in the title column.
                return !((float) $item->timestamp > $end || (float) $item->title < $start);
            }
            // A negative timestamp means "not tied to a point on the timeline".
            if ((float) $item->timestamp < 0) {
                return true;
            }
            return (float) $item->timestamp >= $start && (float) $item->timestamp <= $end;
        });

        $skipsegments = array_filter($inwindow, function ($item) {
            return $item->type === 'skipsegment';
        });

        return array_filter($inwindow, function ($item) use ($skipsegments) {
            if ($item->type === 'skipsegment' || $item->hascompletion != 1) {
                return false;
            }
            foreach ($skipsegments as $ss) {
                if (
                    (float) $item->timestamp > (float) $ss->timestamp
                    && (float) $item->timestamp < (float) $ss->title
                    && (float) $item->timestamp >= 0
                ) {
                    return false;
                }
            }
            return true;
        });
    }

    /**
     * Calculate the completion percentage from the server-authoritative completed items.
     *
     * @param array $completeditems The completed item ids.
     * @param array $completionitems Map of item id => xp, as returned by get_completion_items().
     * @param int $current The currently stored percentage, preserved when nothing can be computed.
     * @return int The completion percentage, 0-100.
     */
    public static function calculate_completion_percentage($completeditems, $completionitems, $current = 0) {
        $total = count($completionitems);
        if ($total === 0) {
            // No gradable interactions to measure against: keep whatever was stored rather than
            // inventing a value from client input.
            return (int) $current;
        }
        $counted = array_intersect(array_map('strval', $completeditems), array_keys($completionitems));
        if (empty($counted)) {
            return 0;
        }
        return min(100, (int) round(count($counted) / $total * 100));
    }

    /**
     * Whether stored progress meets the activity's completion rule.
     *
     * With a threshold, the stored percentage decides. Without one, completeness is having completed
     * every reachable interaction; the stored list can still name an interaction that has since
     * stopped being reachable, so it is counted against the reachable set rather than by its length.
     * save_progress() and the merge of duplicate rows both stamp timecompleted from this answer.
     *
     * @param array $completeditems The completed item ids.
     * @param array $completionitems Map of reachable item id => xp, as get_completion_inputs() returns it.
     * @param int $threshold The activity's completion percentage, 0 when unset.
     * @param int $percentage The stored completion percentage.
     * @return bool
     */
    public static function is_progress_complete(array $completeditems, array $completionitems, int $threshold, int $percentage) {
        if ($threshold > 0) {
            return $percentage >= $threshold;
        }
        $counted = array_intersect(array_map('strval', $completeditems), array_keys($completionitems));
        return count($completionitems) > 0 && count($counted) === count($completionitems);
    }

    /**
     * Write a learner's activity grade from their stored XP.
     *
     * The grade item is resolved from the activity, never taken from a request. Item number 0 is the
     * activity's own item; outcomes attached to it add sibling items that fetch() would refuse to
     * choose between. Only {@see \mod_interactivevideo\local\learner_results::derive()} calls it, with the XP it
     * read under the learner's results lock: a grade written from an XP read earlier can replace a newer one.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @param int $courseid The activity's course, from its course module.
     * @param int $userid The learner.
     * @param float $xp The XP stored on the learner's completion row.
     * @param float $totalmax The configured XP of every reachable gradable interaction.
     * @return array|null ['grade' => the scaled grade or null, 'gradeitem' => the grade object
     *      written], or null when the activity has no grade item.
     */
    public static function update_grade_from_xp($interactivevideo, $courseid, $userid, $xp, $totalmax) {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        $activitygradeitem = \grade_item::fetch([
            'iteminstance' => $interactivevideo,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'itemnumber' => 0,
            'courseid' => $courseid,
        ]);
        if (!$activitygradeitem) {
            return null;
        }
        $computedgrade = \mod_interactivevideo\report_helper::calculate_grade(
            $xp,
            $totalmax,
            (float) $activitygradeitem->grademax
        );
        $gradeitem = new stdClass();
        $gradeitem->userid = $userid;
        $gradeitem->rawgrade = ($computedgrade === null || $computedgrade <= 0) ? null : $computedgrade;
        grade_update(
            'mod/interactivevideo',
            $courseid,
            'mod',
            'interactivevideo',
            $interactivevideo,
            0,
            $gradeitem
        );
        return ['grade' => $computedgrade, 'gradeitem' => $gradeitem];
    }

    /**
     * Resolve the user a self-service request may act on.
     *
     * The client sends the user id it believes it is acting for. Acting on anybody other
     * than the current user is a report-level operation, so it requires a report capability
     * rather than the view capability that guards the endpoints themselves. Writes ask for
     * editreport; reads pass viewreport, which is what the report page itself enforces.
     *
     * @param context $context The module context the request was authorised against.
     * @param int $requesteduserid The user id supplied by the client.
     * @param string $capability The capability that permits acting on another user.
     * @return int The user id the caller is permitted to act on.
     * @throws moodle_exception If the caller may not act on the requested user.
     */
    public static function resolve_target_userid(
        $context,
        $requesteduserid,
        $capability = 'mod/interactivevideo:editreport'
    ) {
        global $USER;

        if ((int) $requesteduserid === (int) $USER->id) {
            return (int) $USER->id;
        }

        if (\mod_interactivevideo\local\coursestaff::is_staff($context, $capability)) {
            return (int) $requesteduserid;
        }

        throw new \moodle_exception('nopermission', 'mod_interactivevideo');
    }

    /**
     * Assert the caller may read interaction logs for the requested set of users.
     *
     * Reading only your own logs is the ordinary learner path. Any other set is a report
     * operation. Note this guards the request, not interactivevideo_util::get_logs_by_userids()
     * itself, which is called directly by other plugins that authorise their own callers.
     *
     * @param context $context The module context the request was authorised against.
     * @param array $userids Normalised list of requested user ids.
     * @throws required_capability_exception If the caller may not read other users' logs.
     */
    public static function require_log_read_access($context, array $userids) {
        global $USER;

        if ($userids !== [(int) $USER->id]) {
            \mod_interactivevideo\local\coursestaff::require_staff($context, 'mod/interactivevideo:viewreport');
        }
    }

    /**
     * Confirm an instance id belongs to the context the request was authorised against.
     *
     * Without this the instance id, course id and context id are independent request
     * parameters, so a caller with view access to one activity can direct a write at
     * another one anywhere on the site.
     *
     * @param context $context The context the capability check was made against.
     * @param int $instanceid The interactivevideo instance id supplied by the client.
     * @return stdClass The course module, so callers can take an authoritative course id.
     * @throws moodle_exception If the context is not a module context or does not match.
     */
    public static function validate_module_instance($context, $instanceid) {
        if ($context->contextlevel != CONTEXT_MODULE) {
            throw new \moodle_exception('invalidcontext', 'error');
        }

        $cm = get_coursemodule_from_id('interactivevideo', $context->instanceid, 0, false, MUST_EXIST);
        if ((int) $cm->instance !== (int) $instanceid) {
            throw new \moodle_exception('invalidcoursemodule', 'error');
        }

        return $cm;
    }

    /**
     * Get the interactivevideo course module of a module context.
     *
     * @param context $context The context the capability check was made against.
     * @return stdClass The course module.
     * @throws moodle_exception If the context is not an interactivevideo module context.
     */
    public static function get_context_cm($context) {
        if ($context->contextlevel != CONTEXT_MODULE) {
            throw new \moodle_exception('invalidcontext', 'error');
        }
        return get_coursemodule_from_id('interactivevideo', $context->instanceid, 0, false, MUST_EXIST);
    }

    /**
     * Load an interaction, confirming it belongs to the activity the caller was authorised against.
     *
     * Item ids come from the client, so without this a caller with rights in one activity could
     * read, copy, edit or delete an interaction anywhere on the site. The tie is the row's annotationid,
     * as in {@see self::resolve_item_context()}: its contextid and cmid columns were written from copies,
     * imports and restores that did not always rewrite them, so they are data, not an authorisation source.
     * A row whose contextid is stale is reachable in its own activity and nowhere else.
     * Mirrored by {@see \mod_flexbook\util::require_item_in_context()}.
     *
     * @param int $itemid The interactivevideo_items id supplied by the client.
     * @param context $context The context the capability check was made against.
     * @return stdClass The item record.
     * @throws moodle_exception If the item is missing or belongs to another activity.
     */
    public static function require_item_in_context($itemid, $context) {
        global $DB;
        $cm = self::get_context_cm($context);
        $item = $DB->get_record('interactivevideo_items', ['id' => $itemid], '*', IGNORE_MISSING);
        if (!$item || (int) $item->annotationid !== (int) $cm->instance) {
            throw new \moodle_exception('invalidrecord', 'error', '', 'interactivevideo_items');
        }
        return $item;
    }

    /**
     * Get the context of the activity an interaction belongs to, from its annotationid.
     *
     * The stored contextid is not read, for the reason {@see self::require_item_in_context()} gives.
     *
     * @param stdClass $item The item record, with its annotationid.
     * @return context_module
     */
    public static function get_item_context($item) {
        return self::resolve_instance_context((int) $item->annotationid)[1];
    }

    /**
     * Whether a proposed start/end pair may be written by a caller without edit rights.
     *
     * The player reports the video's real duration on first view and persists it, and the
     * first viewer may be anyone, so this cannot be gated on a capability. But start and end
     * define the window that decides which interactions count towards completion and grade,
     * so a learner must never be able to narrow it: posting end=1 would otherwise complete
     * the activity trivially and change what it is worth for everybody.
     *
     * Widening is always safe, which covers both legitimate cases: capturing the duration
     * into an empty end, and resetting a start that sits beyond the video's real length.
     *
     * @param float $currentstart The stored start time.
     * @param float $currentend The stored end time.
     * @param float $newstart The proposed start time.
     * @param float $newend The proposed end time.
     * @return bool True when the write only widens or leaves the window unchanged.
     */
    public static function videotime_change_is_widening($currentstart, $currentend, $newstart, $newend) {
        return (float) $newstart <= (float) $currentstart && (float) $newend >= (float) $currentend;
    }

    /**
     * Store the playback window the player reports, within what the caller may change.
     *
     * An editor writes both values. Anyone else may only fill an end that was never set, with a value
     * above the stored start that keeps every interaction and every skip segment inside the window, and
     * never moves the start: an end of 1 on an empty window would otherwise drop every later interaction
     * from the grade and completion denominator of the whole class. A stored start beyond the real length
     * needs no write from a learner, as the player clamps it locally and get_reachable_gradable_items()
     * reads an unset end as "not trimmed". Neither writes a value outside {@see self::video_window_is_storable()}:
     * the stored window is returned instead.
     *
     * @param stdClass $cm The activity's course module, resolved from the instance.
     * @param \context_module $context Its module context, against which the capability is checked.
     * @param float $start The start time the player reports.
     * @param float $end The end time the player reports.
     * @return array ['id' => instance id, 'start' => stored start, 'end' => stored end] after the call.
     */
    public static function store_video_window($cm, \context_module $context, $start, $end) {
        global $DB;

        $id = (int) $cm->instance;
        // Before either branch writes: a value the columns cannot hold throws in the write, and one they can hold
        // but no video has would lock a learner's window at it.
        if (!self::video_window_is_storable($start, $end)) {
            $current = $DB->get_record('interactivevideo', ['id' => $id], 'id, starttime, endtime', MUST_EXIST);
            return ['id' => $id, 'start' => $current->starttime, 'end' => $current->endtime];
        }
        if (\mod_interactivevideo\local\coursestaff::is_staff($context, 'mod/interactivevideo:edit')) {
            $DB->set_field('interactivevideo', 'starttime', $start, ['id' => $id]);
            $DB->set_field('interactivevideo', 'endtime', $end, ['id' => $id]);
            \course_modinfo::purge_course_module_cache($cm->course, $cm->id);
            return ['id' => $id, 'start' => $start, 'end' => $end];
        }

        $current = $DB->get_record('interactivevideo', ['id' => $id], 'id, starttime, endtime', MUST_EXIST);
        $lastinteraction = (float) $DB->get_field_sql(
            'SELECT MAX(timestamp) FROM {interactivevideo_items} WHERE annotationid = :id',
            ['id' => $id]
        );
        /* A skip segment ends where its title says (plugins/skipsegment), and an end inside one would move the
           interactions it hides back into the denominator. Compared in PHP: the column is text. */
        $skipends = $DB->get_fieldset_select(
            'interactivevideo_items',
            'title',
            'annotationid = :id AND type = :type',
            ['id' => $id, 'type' => 'skipsegment']
        );
        foreach ($skipends as $skipend) {
            if (is_numeric($skipend)) {
                $lastinteraction = max($lastinteraction, (float) $skipend);
            }
        }
        // A float test, not empty(): the decimal column reads back as the string "0.00". An end at or below the start
        // reads as no window at all, which would bring back every interaction the author's start leaves out.
        if (
            (float) $current->endtime > 0
            || (float) $end <= 0
            || (float) $end <= (float) $current->starttime
            || (float) $end < $lastinteraction
        ) {
            return ['id' => $id, 'start' => $current->starttime, 'end' => $current->endtime];
        }

        // Conditional, so that of two first viewers posting at once only one end is stored.
        $DB->execute(
            'UPDATE {interactivevideo} SET endtime = :endtime WHERE id = :id AND (endtime IS NULL OR endtime = 0)',
            ['endtime' => $end, 'id' => $id]
        );
        $stored = $DB->get_record('interactivevideo', ['id' => $id], 'id, starttime, endtime', MUST_EXIST);
        if ((float) $stored->endtime !== (float) $current->endtime) {
            \course_modinfo::purge_course_module_cache($cm->course, $cm->id);
        }
        return ['id' => $id, 'start' => $stored->starttime, 'end' => $stored->endtime];
    }

    /**
     * Whether a reported start and end are values a video window can have.
     *
     * Both must be finite and within zero and {@see self::VIDEO_WINDOW_MAX_SECONDS}. PARAM_FLOAT lets an
     * infinity and any magnitude through, and the number(10,2) columns refuse anything from 1e8 up with a
     * write exception. An end of zero stays storable: it is how a window with no end reads.
     *
     * @param float $start The start time reported.
     * @param float $end The end time reported.
     * @return bool
     */
    private static function video_window_is_storable($start, $end): bool {
        foreach ([(float) $start, (float) $end] as $value) {
            if (!is_finite($value) || $value < 0 || $value > self::VIDEO_WINDOW_MAX_SECONDS) {
                return false;
            }
        }
        return true;
    }

    /**
     * Assert that a learner is permitted to reset their own progress on this activity.
     *
     * The reset control is offered only when the activity enables allowdeleteprogress and
     * the viewer is not a guest, but that is a client-side decision; the server has to
     * apply the same policy or the button being hidden means nothing.
     *
     * @param context $context The module context.
     * @throws moodle_exception If self-service deletion is not permitted here.
     */
    public static function require_own_progress_deletion_allowed($context) {
        global $DB;

        if (is_guest($context) || !isloggedin()) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }

        if ($context->contextlevel != CONTEXT_MODULE) {
            throw new \moodle_exception('invalidcontext', 'error');
        }
        $cm = get_coursemodule_from_id('interactivevideo', $context->instanceid, 0, false, MUST_EXIST);

        $displayoptions = $DB->get_field('interactivevideo', 'displayoptions', ['id' => $cm->instance], MUST_EXIST);
        $options = json_decode((string) $displayoptions, true);

        if (empty($options['allowdeleteprogress'])) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
    }

    /**
     * Load a completion record, confirming it belongs where the caller says it does.
     *
     * Deletions key on a client-supplied record id, so the record has to be fetched and
     * checked before anything is removed: it must belong to the activity the capability
     * was checked against, for a self-service call it must belong to the caller, and under
     * separate groups its owner must be one the caller may see.
     *
     * @param int $recordid The interactivevideo_completion id supplied by the client.
     * @param context $context The context the capability check was made against.
     * @param int|null $requireuserid When set, the record must belong to this user.
     * @return array [stdClass $record, stdClass $cm]
     * @throws moodle_exception If the record is missing, out of context, not owned, or its
     *     owner is in no group the caller shares (groupnotamember).
     */
    public static function get_owned_completion_record($recordid, $context, $requireuserid = null) {
        global $DB;

        $record = $DB->get_record('interactivevideo_completion', ['id' => $recordid], '*', MUST_EXIST);

        // The completion table stores the module instance id in its cmid column.
        $cm = self::validate_module_instance($context, $record->cmid);

        if ($requireuserid !== null && (int) $record->userid !== (int) $requireuserid) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
        self::require_user_in_visible_group($context, (int) $record->userid);

        return [$record, $cm];
    }

    /**
     * Get the progress of an interactive video for a user.
     *
     * @param int $interactivevideo
     * @param int $userid
     * @param bool $preview
     * @return stdClass
     */
    public static function get_progress($interactivevideo, $userid, $preview = false) {
        global $DB, $USER;
        if ($userid == 1 || $preview || isguestuser()) {
            global $SESSION;
            $progress = isset($SESSION->ivprogress) ? $SESSION->ivprogress : null;
            if (!isset($progress)) {
                $SESSION->ivprogress = [];
            }
            if (isset($progress[$interactivevideo])) {
                return $progress[$interactivevideo];
            } else {
                $SESSION->ivprogress[$interactivevideo] = [
                    'cmid' => $interactivevideo,
                    'completeditems' => '',
                    'xp' => 0,
                    'completionid' => 0,
                    'completionpercentage' => 0,
                    'userid' => $userid,
                    'completiondetails' => '',
                ];
            }
            return $SESSION->ivprogress[$interactivevideo];
        }

        $cache = self::get_userprogress_cache();
        $cachekey = "{$interactivevideo}_{$userid}";
        $cached = $cache->get($cachekey);
        if ($cached !== false && is_object($cached)) {
            return $cached;
        }

        // Populate the cache under the same lock the writers use. Without it, a read that started
        // before a concurrent save could overwrite the fresher entry that save just wrote, and the
        // stale value would then be served for the rest of the TTL. When the lock is unavailable a
        // writer is mid-flight, so we serve a direct read and deliberately leave the cache alone.
        // The wait is short because that degraded answer is a perfectly good one: this is the only
        // caller that asks for the lock without needing it, and it runs on the player's start-up and
        // inside the page render, where a long wait is a blank screen rather than a slow save.
        $lock = self::get_completion_lock($interactivevideo, $userid, self::READ_LOCK_TIMEOUT);
        try {
            if ($lock) {
                if ((int) $userid === (int) $USER->id) {
                    // We hold it, so the create path must not ask for it again: it may not be reentrant.
                    $record = self::get_or_create_completion($interactivevideo, $userid, true);
                    if ($record) {
                        self::set_userprogress_cache($record);
                    }
                } else {
                    /* Reading somebody else's progress must not create state on their behalf. The
                       read endpoint accepts another user's id for a report holder, so materialising
                       a row here would mint an empty completion record for every learner listed the
                       moment a teacher opens the report. Nothing is published into the shared
                       per-user cache from this branch either: the read was never pinned, and an
                       id-less transient record cached for an hour would make the owner's own later
                       reads return a record with no id. */
                    $record = $DB->get_record(
                        'interactivevideo_completion',
                        ['cmid' => $interactivevideo, 'userid' => $userid]
                    );
                    if (!$record) {
                        $record = self::transient_completion($interactivevideo, $userid);
                    }
                }
            } else {
                /* Contended, which means a writer is mid-flight. Serve what is stored and create
                   nothing: the writer may be creating the row, and calling get_or_create_completion() would queue
                   again for the key that just refused us. A learner with no row yet gets one with no id; see
                   transient_completion(). */
                $record = $DB->get_record(
                    'interactivevideo_completion',
                    ['cmid' => $interactivevideo, 'userid' => $userid]
                );
                if (!$record) {
                    $record = self::transient_completion($interactivevideo, $userid);
                }
            }
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
        return $record;
    }

    /**
     * Get the completion record for a user, creating it if it does not exist yet.
     *
     * The create path is serialised with a short lock per (cmid, userid), and the unique index on the pair
     * holds when the lock does not: see create_completion(). The common path (the record already exists)
     * takes no lock and adds no cost.
     *
     * @param int $interactivevideo The interactive video instance id (completion.cmid).
     * @param int $userid The user id.
     * @param bool $lockheld True when the caller already holds the completion lock for this pair.
     *                       The lock factory in use may not be reentrant, so re-acquiring the same
     *                       key from a nested call would stall for the full timeout and then degrade
     *                       to an unlocked create.
     * @return stdClass The completion record.
     */
    public static function get_or_create_completion($interactivevideo, $userid, $lockheld = false) {
        global $DB;
        /* From the primary, because the answer decides whether to insert. The lock above serialises
           the writers, but a replica that is behind by a moment reports no row for a learner who
           already has one, and the insert that follows would be refused. */
        $record = self::read_from_primary(
            function () use ($DB, $interactivevideo, $userid) {
                return $DB->get_record('interactivevideo_completion', ['cmid' => $interactivevideo, 'userid' => $userid]);
            },
            'interactivevideo_completion'
        );
        if ($record) {
            return $record;
        }
        if ($lockheld) {
            return self::create_completion($interactivevideo, $userid);
        }
        // Serialise concurrent first-time creation per (cmid, userid). If the lock can't be acquired
        // ($lock === false) the row is created anyway: the unique index refuses a second one, and
        // create_completion() then answers with the first. Every caller in this plugin already holds
        // the lock and passes $lockheld, so the wait is rarely paid.
        $lock = self::get_completion_lock($interactivevideo, $userid);
        try {
            // Re-check inside the lock: another request may have created it meanwhile. From the
            // primary for the same reason as the first read — a replica cannot see that request.
            $record = self::read_from_primary(
                function () use ($DB, $interactivevideo, $userid) {
                    return $DB->get_record('interactivevideo_completion', ['cmid' => $interactivevideo, 'userid' => $userid]);
                },
                'interactivevideo_completion'
            );
            if (!$record) {
                $record = self::create_completion($interactivevideo, $userid);
            }
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
        return $record;
    }

    /**
     * Insert an empty completion record, or read the one another request inserted first.
     *
     * Callers hold the completion lock, except one that waited for it in vain. The unique index on
     * (cmid, userid) refuses the second row of a pair, whoever holds the lock, and the loser goes on
     * with the winner's row. Both drivers leave an open transaction usable after a refused insert.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @param int $userid The user id.
     * @return stdClass The completion record.
     * @throws \dml_write_exception When the insert failed for another reason.
     */
    protected static function create_completion($interactivevideo, $userid) {
        global $DB;
        $record = self::transient_completion($interactivevideo, $userid);
        try {
            $record->id = $DB->insert_record('interactivevideo_completion', $record);
        } catch (\dml_write_exception $e) {
            $record = self::read_from_primary(
                function () use ($DB, $interactivevideo, $userid) {
                    return $DB->get_record('interactivevideo_completion', ['cmid' => $interactivevideo, 'userid' => $userid]);
                },
                'interactivevideo_completion'
            );
            if (!$record) {
                throw $e;
            }
        }
        return $record;
    }

    /**
     * An empty completion record that has not been stored.
     *
     * What a reader hands back when it found no row and may not create one — the contended branch of
     * get_progress. It carries no id, which is how the player is told there is nothing to attach to:
     * update_watchedpoint returns early without one, and the first save_progress creates the row
     * under the lock.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @param int $userid The user id.
     * @return stdClass The unsaved completion record.
     */
    protected static function transient_completion($interactivevideo, $userid) {
        $record = new stdClass();
        // Zero, not absent: readers test the id for truth, and a missing property is a notice.
        $record->id = 0;
        $record->cmid = $interactivevideo;
        $record->userid = $userid;
        $record->xp = 0;
        $record->timecreated = time();
        $record->timecompleted = 0;
        $record->completeditems = '[]';
        $record->completionpercentage = 0;
        $record->completiondetails = '[]';
        return $record;
    }

    /**
     * Constrain a client-supplied completion detail to what the interaction can award.
     *
     * Interactions tracked as manual or view are not scored, so completing one is worth
     * exactly its configured XP and no client value is accepted. Scored interactions do
     * report a score from the browser, which is clamped to the configured maximum.
     *
     * @param stdClass $detail Decoded completion detail from the request.
     * @param array $itemmax Configured XP keyed by interaction id.
     * @param array $itemtracking Completion tracking mode keyed by interaction id.
     * @return stdClass The constrained detail.
     */
    private static function constrain_completion_detail($detail, array $itemmax, array $itemtracking) {
        $itemid = (string) $detail->id;
        $max = (float) $itemmax[$itemid];
        $forced = in_array($itemtracking[$itemid], ['manual', 'view'], true) ? $max : null;
        return self::clamp_completion_detail($detail, $max, $forced);
    }

    /**
     * The keys of a completion detail posted by the browser that the server's own writers decide.
     *
     * @param mixed $detail The decoded detail from the request.
     * @return stdClass The detail with an id in its stored spelling, a completion time no later than now, and no
     *      clear markers.
     * @throws \invalid_parameter_exception When the detail is not an object whose id is a positive integer.
     */
    private static function clean_posted_completion_detail($detail): stdClass {
        if (!is_object($detail) || !isset($detail->id) || !is_numeric($detail->id)) {
            throw new \invalid_parameter_exception('completiondetails must be an object with a numeric id');
        }
        // The spelling the player posts and every reader compares against: the id's integer value as a string.
        $id = (string) (int) $detail->id;
        if ((int) $id <= 0 || $id !== (string) $detail->id) {
            throw new \invalid_parameter_exception('completiondetails must be an object with a numeric id');
        }
        $detail->id = $id;
        /* A tombstone is written only by a clear. A posted one, or a completion time in the future, would win a
           merge of duplicate rows against the clear's own tombstone (completion_reconciler::merge_rows()). A
           detail without a completion time reads as in progress, so none is added where the browser sent none. */
        unset($detail->deleted, $detail->timedeleted);
        // The mark of a teacher's override, and what a withdrawn interaction keeps of it: written by the override alone.
        unset($detail->xpOverridden, $detail->overriddenXp, $detail->overriddenPercent);
        // A percentage is read back into a style attribute and a progress bar: a number from 0 to 100, or none.
        if (property_exists($detail, 'percentage')) {
            if (is_numeric($detail->percentage)) {
                $detail->percentage = min(max((float) $detail->percentage, 0.0), 100.0);
            } else {
                unset($detail->percentage);
            }
        }
        if (property_exists($detail, 'timecompleted')) {
            $now = (int) floor(microtime(true) * 1000);
            if (!is_numeric($detail->timecompleted)) {
                unset($detail->timecompleted);
            } else if ((float) $detail->timecompleted > $now) {
                $detail->timecompleted = $now;
            }
        }
        return $detail;
    }

    /**
     * Bound a completion detail's XP to the interaction's maximum, and keep its percent and report view in step.
     *
     * @param stdClass $detail The completion detail.
     * @param float $max The XP the interaction is configured to be worth.
     * @param float|null $forced The XP to award whatever the detail says, or null to clamp the detail's own.
     * @param float|null $share The most the percent may say, for XP kept from when the interaction was worth more.
     * @return stdClass The constrained detail.
     */
    private static function clamp_completion_detail($detail, float $max, ?float $forced = null, ?float $share = null) {
        $originalxp = isset($detail->xp) ? (float) $detail->xp : 0.0;

        $detail->xp = $forced ?? min(max($originalxp, 0.0), $max);
        $detail->percent = min($max > 0 ? ($detail->xp / $max) : 0, $share ?? INF);

        // The report view embeds the XP as display text, so keep it in step.
        if ((float) $detail->xp !== $originalxp && isset($detail->reportView)) {
            $detail->reportView = \mod_interactivevideo\report_helper::patch_report_view_xp(
                $detail->reportView,
                $detail->xp
            );
        }

        return $detail;
    }

    /**
     * Save the progress of an interactive video for a user.
     *
     * The gradebook grade, earned XP, completion percentage and completion flag are all
     * recomputed here from the activity's stored interactions. The corresponding request
     * values are accepted for backwards compatibility with existing callers but ignored.
     *
     * @param int $interactivevideo The ID of the interactive video.
     * @param int $userid The ID of the user.
     * @param string $completeditems JSON encoded list of completed interaction ids.
     * @param string $completiondetails JSON encoded string of completion details.
     * @param bool $markdone Whether to mark the item as done.
     * @param string $type The type of the interactive video.
     * @param string $details Additional details (optional).
     * @param int $completed Ignored for storage; completeness is derived from the activity's threshold, or
     *                       from having completed every reachable interaction when no threshold is set.
     *                       Kept for the guest/preview session path only.
     * @param float $percentage The client's completion percentage. Ignored for storage; the percentage is
     *                          recomputed server-side. Kept for the guest/preview session path only.
     * @param float $grade Ignored; recomputed from the stored XP against the activity's own grade item.
     * @param int $gradeiteminstance Ignored; resolved from the activity's own grade item.
     * @param int $xp The experience points earned. Used only by the guest/preview session path; the stored
     *                XP is recomputed from the per-interaction details.
     * @param bool $updatestate Whether to update the completion state (optional, default is true).
     * @param int $courseid Ignored; resolved from the course module.
     * @return stdClass The updated progress record.
     * @throws \invalid_parameter_exception When the details name no reachable gradable interaction of the activity.
     * @throws \moodle_exception When the interaction's content type is server-graded, or the lock cannot be had;
     *         nopermission when it un-marks a completed interaction that does not offer the learner's own clear
     *         in their state and is not tracked by hand (require_own_unmark_allowed()).
     */
    public static function save_progress(
        $interactivevideo,
        $userid,
        $completeditems,
        $completiondetails,
        $markdone,
        $type,
        $details = '',
        $completed = 0,
        $percentage = 0,
        $grade = 0,
        $gradeiteminstance = 0,
        $xp = 0,
        $updatestate = true,
        $courseid = 0
    ) {
        global $SESSION;
        /* If guess user, save progress in the session; otherwise in the database. The own un-mark rule below
           is not applied here: this progress writes no completion row, log row, grade or activity state, and it
           ends with the session, so an un-mark withdraws nothing the server keeps. */
        if ($userid == 1 || isguestuser()) {
            // First get the progress from the session.
            $progress = [
                'cmid' => $interactivevideo,
                'completeditems' => $completeditems,
                'completed' => $completed,
                'completionpercentage' => $percentage,
                'xp' => $xp,
                'userid' => $userid,
                'completionid' => 0,
            ];
            $currentprogress = $SESSION->ivprogress[$interactivevideo] ?? null;
            if ($currentprogress) {
                $completion = json_decode($completiondetails);
                if ($markdone) {
                    // Stored for the rest of the session, so held to what the database branch stores.
                    $completion = self::clean_posted_completion_detail($completion);
                    $completiondetails = json_encode($completion);
                }
                // The session entry get_progress() seeds holds an empty string, not a JSON list.
                $cdetails = json_decode((string) ($currentprogress['completiondetails'] ?? ''));
                if (!is_array($cdetails)) {
                    $cdetails = [];
                }
                // Remove the detail item with the same id.
                $cdetails = array_filter($cdetails, function ($item) use ($completion) {
                    $item = json_decode($item);
                    return is_object($item) && isset($item->id) && $item->id != ($completion->id ?? null);
                });
                if ($markdone) {
                    $cdetails[] = $completiondetails;
                }
                $progress['completiondetails'] = json_encode($cdetails);
            }
            $SESSION->ivprogress[$interactivevideo] = $progress;
            return $SESSION->ivprogress[$interactivevideo];
        }
        /* Resolve the activity from the instance so the course id and the grade item are taken from
           the server's view of it rather than from the request: the caller passes the client's
           courseid straight through, and it must never reach grade_update() or completion_info. */
        $cm = get_coursemodule_from_instance('interactivevideo', $interactivevideo, 0, false, MUST_EXIST);

        // The payload's shape is checked before anything can create a row for it.
        $completion = self::clean_posted_completion_detail(json_decode($completiondetails));
        $completion->hasDetails = !empty($completion->hasDetails);

        $toggledid = (string) (int) $completion->id;
        $completioninputs = self::require_gradable_item($interactivevideo, $toggledid);
        $completionitems = $completioninputs['items'];

        /* A server-graded type's grader records its completions through record_graded_completion().
           From the browser, a mark-done would award XP the server never judged and an un-mark would
           discard a grade it did, so neither is accepted. The reachability rule already drops a type
           with no handler; refusing one here as well keeps that from being the only guard. The type
           comes from the stored row; the posted annotationtype only labels the log row. */
        $storedtype = (string) $completioninputs['rows'][$toggledid]->type;
        self::require_client_writable_type($storedtype);

        /* Never trust the XP the client attached; see constrain_completion_detail(). The two maps are
           keyed on the detail's own id, because that is the spelling it looks its entry up with. */
        $completion = self::constrain_completion_detail(
            $completion,
            [(string) $completion->id => $completionitems[$toggledid]],
            [(string) $completion->id => $completioninputs['tracking'][$toggledid]]
        );

        return self::commit_item_completion(
            $interactivevideo,
            $userid,
            $completion,
            (bool) $markdone,
            (string) $type,
            (string) $details,
            (bool) $updatestate,
            $completioninputs,
            $cm,
            false,
            // A type that owns its log rows writes them through its own services; the browser's save of
            // its completion neither creates, overwrites nor deletes them. The stored type decides.
            !self::is_log_owned_type($storedtype),
            // The browser's un-mark of a completed interaction follows the learner's own-clear rule.
            true
        );
    }

    /**
     * The completion inputs of an activity, once an interaction is known to be one of its gradable ones.
     *
     * Without this check the client can invent ids, inflating completeditems, the percentage and the XP;
     * record_graded_completion() relies on it to refuse an interaction of another activity.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @param string $itemid The interaction id, as a string of its integer value.
     * @return array What get_completion_inputs() returns, with the interaction among its items and rows.
     * @throws \invalid_parameter_exception When the interaction is not a reachable gradable one of this activity.
     */
    private static function require_gradable_item($interactivevideo, string $itemid): array {
        $completioninputs = self::get_completion_inputs($interactivevideo);
        if (!isset($completioninputs['items'][$itemid])) {
            /* Before refusing, ask the database. The list comes from a cache that content types in
               other plugins can leave stale (several create interactions without invalidating), and
               refusing on it would reject a learner's answer to a newly added interaction. The cost
               falls on the rejection, the rare case, not on the save. */
            self::invalidate_items_cache($interactivevideo);
            $completioninputs = self::get_completion_inputs($interactivevideo);
            if (!isset($completioninputs['items'][$itemid])) {
                throw new \invalid_parameter_exception('unknown or non-gradable interaction id');
            }
        }
        return $completioninputs;
    }

    /**
     * Write one interaction's completion for a user: the part save_progress() and record_graded_completion() share.
     *
     * Everything from the completion lock on: the merge into the learner's row, the log row, the cache,
     * then the grade, the outcomes and the activity completion state. The detail has already been
     * constrained by the caller; nothing here reads the request.
     *
     * @param int $interactivevideo The interactive video instance id.
     * @param int $userid The user whose completion is written.
     * @param \stdClass $completion The constrained completion detail; its id names the interaction.
     * @param bool $markdone True to mark the interaction done, false to un-mark it.
     * @param string $type What the log row's char1 records.
     * @param string $details What the log row's text1 holds.
     * @param bool $updatestate Whether to update core's activity completion state.
     * @param array $completioninputs What require_gradable_item() returned for the interaction.
     * @param \stdClass $cm The activity's course module.
     * @param bool $replace Whether the new detail may lower the stored XP total by what the old one carried.
     * @param bool $writelog Whether the learner's log row for the interaction is written or deleted; false for
     *      a browser save of a type that owns its log rows (see is_log_owned_type()). A withdrawal deletes
     *      the row only when it is not the learner's own un-mark.
     * @param bool $ownunmark Whether an un-mark of a completed interaction is the learner's own and must be one the
     *      interaction offers (require_own_unmark_allowed()); true for save_progress() only. Such an un-mark
     *      deletes no log row or file.
     * @return \stdClass The updated progress record.
     * @throws \moodle_exception When the completion lock cannot be acquired; nopermission for an own un-mark the
     *      interaction does not offer.
     */
    private static function commit_item_completion(
        $interactivevideo,
        $userid,
        \stdClass $completion,
        bool $markdone,
        string $type,
        string $details,
        bool $updatestate,
        array $completioninputs,
        \stdClass $cm,
        bool $replace = false,
        bool $writelog = true,
        bool $ownunmark = false
    ): \stdClass {
        global $DB, $CFG;

        $courseid = $cm->course;
        $modulecontext = \context_module::instance($cm->id);
        $completionitems = $completioninputs['items'];
        $toggledid = (string) (int) $completion->id;

        $lock = self::get_completion_lock($interactivevideo, $userid, self::SAVE_LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('locktimeout', 'mod_interactivevideo');
        }

        try {
            // Ensure the completion row exists. We already hold the lock, so the create path must not
            // try to take it again — the configured lock factory may not be reentrant.
            $record = self::get_or_create_completion($interactivevideo, $userid, true);

            // An own un-mark of a completed interaction is decided before anything is written or a transaction is
            // opened, from the row this write replaces and under the lock, so a refusal leaves nothing to roll back
            // and no concurrent save can slip a completion past it.
            if ($ownunmark && !$markdone) {
                $before = json_decode($record->completeditems);
                if (is_array($before) && in_array($toggledid, array_map('strval', $before), true)) {
                    self::require_own_unmark_allowed((int) $toggledid, $cm, (int) $userid);
                }
            }

            // Keep the completion update and the log writes atomic so the two tables can never
            // diverge because of a partial failure.
            $transaction = $DB->start_delegated_transaction();

            // Merge completeditems server-side instead of overwriting with the client's full snapshot.
            // Overlapping/stale requests would otherwise drop previously-completed items from the
            // completion while their interactivevideo_log rows (written per-item below) survive,
            // leaving log entries with no matching completion. Mirrors the per-item completiondetails
            // and log handling: remove the toggled id, then re-add it when marking done.
            $completeditemsarr = json_decode($record->completeditems);
            if (!is_array($completeditemsarr)) {
                $completeditemsarr = [];
            }
            $wascompleted = in_array($toggledid, array_map('strval', $completeditemsarr), true);
            $completeditemsarr = array_values(array_filter($completeditemsarr, function ($itemid) use ($toggledid) {
                return (string) $itemid !== $toggledid;
            }));
            if ($markdone) {
                $completeditemsarr[] = $toggledid;
            }
            $record->completeditems = json_encode($completeditemsarr);

            $cdetails = json_decode($record->completiondetails);
            if (!is_array($cdetails)) {
                $cdetails = [];
            }
            // The XP the interaction's previous detail carried, which a replacing write takes out of the floor below.
            $previousxp = 0.0;
            $livexp = null;
            $overriddenxp = null;
            $keptshare = null;
            foreach ($cdetails as $entry) {
                $entry = json_decode($entry);
                if (is_object($entry) && isset($entry->id) && $entry->id == $completion->id) {
                    $overriddenxp = self::xp_set_by_teacher($entry, (float) $completionitems[$toggledid]) ?? $overriddenxp;
                    $keptshare = self::share_of_worth($entry) ?? $keptshare;
                }
                if (is_object($entry) && isset($entry->id, $entry->xp) && $entry->id == $completion->id) {
                    $previousxp = (float) $entry->xp;
                    if (empty($entry->deleted)) {
                        $livexp = (float) $entry->xp;
                    }
                }
            }
            /* The floor below keeps the row's total when a later save of a completed interaction carries less, so
               the detail keeps the higher XP too: a clear takes off what the detail says
               ({@see self::xp_of_cleared_interaction()}), and a lower one would leave the difference in the total
               and the grade. A replacing write is the grader lowering the score on purpose.
               XP kept from before a teacher lowered the interaction's keeps the share it was of the worth then, or
               the share this save reached where that is more: half the answers never read as all of them. */
            if (!$replace && $markdone && $overriddenxp !== null) {
                /* The teacher's XP stands whatever the save carries, higher or lower, and after the learner withdrew
                   the interaction and did it again. Only a grader's replacing write or the teacher changes it. */
                $completion = self::clamp_completion_detail(
                    $completion,
                    (float) $completionitems[$toggledid],
                    $overriddenxp,
                    $keptshare
                );
                $completion->xpOverridden = true;
            } else if (
                !$replace && $markdone && $wascompleted && $livexp !== null && $livexp > (float) ($completion->xp ?? 0)
            ) {
                $completion = self::clamp_completion_detail(
                    $completion,
                    (float) $completionitems[$toggledid],
                    $livexp,
                    $keptshare === null ? null : max($keptshare, self::share_of_worth($completion) ?? 0.0)
                );
            }
            $completiondetails = json_encode($completion);
            // Remove the detail item with the same id. A stored entry that no longer decodes is dropped
            // rather than allowed to abort the save.
            $cdetails = array_filter($cdetails, function ($item) use ($completion) {
                $item = json_decode($item);
                return is_object($item) && isset($item->id) && $item->id != $completion->id;
            });
            if ($markdone) {
                $cdetails[] = $completiondetails;
            } else if (
                $overriddenxp !== null
                && ($ownunmark || in_array($completioninputs['tracking'][$toggledid], ['manual', 'view'], true))
            ) {
                /* An un-mark drops the detail, and with it the teacher's XP; the tombstone of a clear keeps that. Not
                   when a grader withdraws a scored interaction: a failed retake ends that XP as a passing one does. */
                $cdetails[] = json_encode([
                    'id' => $toggledid,
                    'deleted' => true,
                    'timedeleted' => time() * 1000,
                    'overriddenXp' => $overriddenxp,
                    'overriddenPercent' => $keptshare,
                ]);
            }
            $cdetails = array_values($cdetails);
            $record->completiondetails = json_encode($cdetails);

            // Recompute xp and completionpercentage from the server-authoritative state so they stay
            // consistent with completeditems even when a stale/concurrent request sent mismatched values.
            $decodeddetails = array_map(function ($entry) {
                return json_decode($entry);
            }, $cdetails);
            $earnedxp = \mod_interactivevideo\report_helper::sum_earned_xp($decodeddetails, $completeditemsarr);
            // Details written by the reconciler (and legacy rows predating per-item xp) carry no xp, so
            // a plain recompute would silently zero the XP those interactions were worth. Only accept a
            // recomputed value that does not lose ground against what is already stored, unless the user
            // is genuinely giving an interaction up.
            $storedxp = (float) ($record->xp ?? 0);
            if ($replace) {
                // A grader's retake replaces this interaction's XP, so only the rest of the total is protected.
                $storedxp = max(0.0, $storedxp - $previousxp);
            }
            if ($markdone && $earnedxp < $storedxp) {
                $earnedxp = $storedxp;
            }
            // Stored as a decimal: the column is number(10,2), and rounding here would lose the
            // fractional XP a partially scored interaction is worth.
            $record->xp = $earnedxp;

            $record->completionpercentage = self::calculate_completion_percentage(
                $completeditemsarr,
                $completionitems,
                $record->completionpercentage
            );

            // Derive completeness from the server state rather than the client's snapshot flag, and
            // preserve the original completion instant once it has been reached: reports and the
            // reconciler's backdating both depend on it.
            $iscomplete = self::is_progress_complete(
                $completeditemsarr,
                $completionitems,
                $completioninputs['threshold'],
                (int) $record->completionpercentage
            );
            if ($iscomplete) {
                if (empty($record->timecompleted)) {
                    $record->timecompleted = time();
                }
            } else {
                $record->timecompleted = 0;
            }

            self::write_owned_completion_fields($record, [
                'completeditems',
                'completiondetails',
                'xp',
                'completionpercentage',
                'timecompleted',
            ]);

            // Add/delete details to interactivevideo_log table.
            if ($writelog && $completion->hasDetails) {
                // We don't want to query the database if there is no details.
                if (!$markdone) {
                    /* A grader's withdrawal drops the learner's log row for the interaction, and the files that
                       row owns go with it (see LOG_FILE_AREAS). The learner's own un-mark from the browser never
                       does, whatever the posted detail says: their log rows leave through the own clear
                       (require_own_clear_allowed()) or a teacher's clear. */
                    if (!$ownunmark) {
                        $params = [
                            'annotationid' => $completion->id,
                            'userid' => $userid,
                        ];
                        $select = "annotationid = :annotationid AND userid = :userid";
                        $logids = $DB->get_fieldset_select('interactivevideo_log', 'id', $select, $params);
                        self::delete_log_files($interactivevideo, $logids);
                        $DB->delete_records_select('interactivevideo_log', $select, $params);
                    }
                } else {
                    // Check if the log already exists. Inside the transaction, so on the primary.
                    $existing = self::get_newest_log(
                        'annotationid = :annotationid AND userid = :userid AND completionid = :completionid',
                        ['annotationid' => $completion->id, 'userid' => $userid, 'completionid' => $record->id]
                    );
                    if (!$existing) {
                        // A log made before the completion, such as one holding a recording
                        // from H5P content: use it, so there's one log for the interaction.
                        $existing = self::get_newest_log(
                            'annotationid = :annotationid AND userid = :userid AND completionid IS NULL',
                            ['annotationid' => $completion->id, 'userid' => $userid]
                        );
                    }
                    if (!$existing) {
                        $log = new stdClass();
                        $log->userid = $userid;
                        $log->cmid = $interactivevideo;
                        $log->char1 = $type;
                        $log->annotationid = $completion->id;
                        $log->timecreated = time();
                        $log->text1 = $details;
                        $log->timemodified = time();
                        $log->completionid = $record->id;  // Store the completion id.
                        $log->id = $DB->insert_record('interactivevideo_log', $log);
                        // Files of the log, such as a recording, are kept as @@PLUGINFILE@@.
                        $encoded = \mod_interactivevideo\local\recording_store::encode_urls(
                            $details,
                            $modulecontext->id,
                            'mod_interactivevideo',
                            $log->id
                        );
                        if ($encoded !== $details) {
                            $DB->set_field('interactivevideo_log', 'text1', $encoded, ['id' => $log->id]);
                        }
                    } else {
                        // Files of the log, such as a recording, are kept as @@PLUGINFILE@@.
                        $existing->text1 = \mod_interactivevideo\local\recording_store::encode_urls(
                            $details,
                            $modulecontext->id,
                            'mod_interactivevideo',
                            $existing->id
                        );
                        $existing->timemodified = time();
                        $existing->completionid = $record->id;  // Store the completion id.
                        $DB->update_record('interactivevideo_log', $existing);
                    }
                }
            }

            $transaction->allow_commit();

            self::set_userprogress_cache($record);
        } catch (\Throwable $e) {
            // Roll back before the lock is released, otherwise a lock whose release is itself a
            // database write (the db_record factory) has that release undone by the rollback while the
            // factory already forgot about it, leaking the lock until it expires.
            if (isset($transaction) && !$transaction->is_disposed()) {
                $transaction->rollback($e);
            }
            throw $e;
        } finally {
            if ($lock) {
                $lock->release();
            }
        }

        // Announced once the row is committed and the lock released, so an observer reads what was written.
        \mod_interactivevideo\event\progress_updated::create([
            'objectid' => (int) $record->id,
            'context' => $modulecontext,
            'relateduserid' => (int) $userid,
            'other' => ['itemid' => (int) $completion->id, 'xp' => (float) $record->xp],
        ])->trigger();

        /* The grade, the outcomes and activity completion are deliberately outside the completion lock: they can take
           seconds on a large course, and holding it across them would push concurrent savers into a lock timeout.
           They follow from the row as it is stored by then, read again under the learner's results lock, never from
           $record: a save, a teacher's override or a deletion can have committed since the release above.

           Marking an interaction done can only move a criterion towards complete — none of this plugin's rules, nor
           a subplugin's, can regress on a markdone — so update_state can take its early exit instead of deriving the
           whole state to conclude nothing changed. Un-marking can regress, and says so by passing UNKNOWN. */
        require_once($CFG->libdir . '/completionlib.php');
        $updatestate = $updatestate && (int) $cm->completion === COMPLETION_TRACKING_AUTOMATIC;
        $graded = \mod_interactivevideo\local\learner_results::derive(
            $cm,
            (int) $userid,
            $completioninputs,
            $updatestate ? ($markdone ? COMPLETION_COMPLETE : COMPLETION_UNKNOWN) : null,
            self::SAVE_LOCK_TIMEOUT
        )->graded;
        if ($graded) {
            $record->grade = $graded['grade'];
            $record->gradeiteminstance = $interactivevideo;
            $record->gradeitem = $graded['gradeitem'];
        }

        // The screens showing these outcomes were rendered before this attempt, so hand back
        // the fresh standing for them to redraw with.
        $record->outcomes = \mod_interactivevideo\local\outcome_mapping::screen_rows(
            'interactivevideo',
            (int) $interactivevideo,
            (int) $userid,
            $modulecontext
        );

        if ($updatestate) {
            /* What update_state just settled, rather than a third derivation of it. For the learner
               saving their own work this is the cache it repopulated; core reports this value
               everywhere else, including when the completion was overridden. */
            $record->overallcomplete = (new completion_info(get_course($courseid)))->get_data($cm, false, $userid)->completionstate;
        }

        // The stored row's type, not the posted one: a forged label must not resync another item's score.
        $storedtype = (string) ($completioninputs['rows'][$toggledid]->type ?? '');
        if ($storedtype === 'peerwork' && class_exists(\local_ivpeerwork\score::class)) {
            $peerdetail = json_decode($completiondetails);
            if ($peerdetail && !empty($peerdetail->id)) {
                \local_ivpeerwork\score::sync('interactivevideo', (int) $userid, (int) $peerdetail->id);
            }
        }

        return $record;
    }

    /**
     * Record a completion a server-graded content type has judged: the trusted twin of save_progress().
     *
     * PHP only, never a web service: the caller is the content type's own grader, which has checked the
     * learner may answer and has scored the answer itself, so the detail is taken as given apart from
     * its id and its XP. What is still checked here is what the caller cannot be trusted to have got
     * right: the interaction must be a reachable gradable one of this activity and of a server-graded
     * type, and its XP is clamped to what the interaction is worth, the percent recomputed from it and
     * the report view patched to match. From there it is save_progress()'s own write, through the same
     * function: the completion lock, the merge, the log row, the cache, the grade, the outcomes, the
     * activity completion state and its events. See docs/server-graded-items.md.
     *
     * @param int $instanceid The interactive video instance id.
     * @param int $userid The learner whose completion this is; never a guest.
     * @param int $itemid The interaction id.
     * @param array $detail The completion detail: xp, and any of reportView, duration, timecompleted
     *      and the type's own keys. id and hasDetails are set here; a missing xp counts as 0.
     * @param string $logdetails What the learner's log row for the interaction holds (its text1).
     * @param bool $markdone True to record the completion, false to withdraw it with its log row.
     * @param bool $replace True when this result replaces the interaction's previous one even with less XP
     *      (a retake where the last attempt counts); otherwise a mark-done never lowers the stored XP total.
     * @return \stdClass The updated progress record, as save_progress() returns it.
     * @throws \coding_exception When called through a subclass that does not override it, for a guest,
     *      or for an interaction whose content type is not server-graded.
     * @throws \invalid_parameter_exception When the interaction is not a reachable gradable one of this activity.
     * @throws \moodle_exception When the completion lock cannot be acquired.
     */
    public static function record_graded_completion(
        int $instanceid,
        int $userid,
        int $itemid,
        array $detail,
        string $logdetails,
        bool $markdone = true,
        bool $replace = false
    ): \stdClass {
        // Everything below writes this module's tables; a module that inherits this class keeps its own.
        if (static::class !== self::class) {
            throw new \coding_exception(static::class . ' must override record_graded_completion()');
        }
        if ($userid <= 1 || isguestuser($userid)) {
            throw new \coding_exception('record_graded_completion() records a real user\'s completion');
        }

        $cm = get_coursemodule_from_instance('interactivevideo', $instanceid, 0, false, MUST_EXIST);
        $toggledid = (string) $itemid;
        $completioninputs = self::require_gradable_item($instanceid, $toggledid);
        $type = (string) $completioninputs['rows'][$toggledid]->type;
        if (!self::is_server_graded_type($type)) {
            throw new \coding_exception("Interaction {$itemid} is not of a server-graded content type");
        }

        $completion = (object) $detail;
        $completion->id = $itemid;
        // Always true, so that withdrawing a completion removes the log row recording it.
        $completion->hasDetails = true;
        $completion = self::clamp_completion_detail($completion, (float) $completioninputs['items'][$toggledid]);

        return self::commit_item_completion(
            $instanceid,
            $userid,
            $completion,
            $markdone,
            $type,
            $logdetails,
            true,
            $completioninputs,
            $cm,
            $replace
        );
    }

    /**
     * Reconcile interactivevideo_completion records against interactivevideo_log.
     *
     * The drift this repairs is one shape: the historic race in which a stale client snapshot
     * overwrote completeditems while completiondetails, merged per item, kept its entry. The
     * completion detail is therefore the evidence, and an id is put back into completeditems only
     * when the record already carries its detail. It is idempotent.
     *
     * A log row on its own is not that evidence — content types keep unfinished per-user state
     * there too — so crediting one is asked for explicitly through $promotefromlogs.
     *
     * @param int $cmidfilter Limit to a single interactive video instance (0 = all).
     * @param bool $dryrun When true, compute changes without writing them.
     * @param callable|null $report Optional callback invoked as $report(string $message) per changed record.
     * @param bool $updatecompletionstate When true, also refresh the core activity completion state
     *             (course_modules_completion) for affected users with automatic completion tracking.
     *             This can trigger completion events/notifications, so it is opt-in.
     * @param bool $backdatecompletion When true (and $updatecompletionstate is on), backdate the activity
     *             completion timestamp (course_modules_completion.timemodified) to the historical
     *             completion instant instead of leaving the reconcile run time. Uses the plugin's recorded
     *             timecompleted, else the latest counted item-completion time. Only the activity row is
     *             backdated; course-level aggregation and events still use the current time.
     * @param bool $promotefromlogs When true, also treat a log row with no completion detail as a
     *             completed interaction, inventing the detail and crediting the configured XP.
     * @return array Summary keys: scanned, changed, created, addeditems, stateupdated, backdated.
     */
    public static function reconcile_completion_from_log(
        $cmidfilter = 0,
        $dryrun = false,
        ?callable $report = null,
        $updatecompletionstate = false,
        $backdatecompletion = false,
        $promotefromlogs = false
    ) {
        return \mod_interactivevideo\completion_reconciler::run(
            $cmidfilter,
            $dryrun,
            $report,
            $updatecompletionstate,
            $backdatecompletion,
            $promotefromlogs
        );
    }

    /**
     * Get completion data by group for report.
     *
     * A row carries the fields of its participant picture, not the picture's markup, which the
     * report's JavaScript draws ({@see \mod_interactivevideo\local\report_picture}).
     *
     * @param int $interactivevideo
     * @param int $group
     * @param int $contextid
     * @param int $courseid
     * @return array
     */
    public static function get_report_data_by_group($interactivevideo, $group, $contextid, $courseid = 0) {
        global $DB, $PAGE, $CFG;
        require_once($CFG->dirroot . '/user/profile/lib.php');
        require_once($CFG->dirroot . '/user/lib.php');
        $context = \context::instance_by_id($contextid);
        $PAGE->set_context($context);

        $cm = get_coursemodule_from_instance('interactivevideo', $interactivevideo, $courseid, false, MUST_EXIST);
        $courseid = $cm->course;
        $coursecontext = \context_course::instance($courseid);

        // The report fields, custom profile field objects, picture fields and outcome count, read once. The
        // user fields are decided in the activity's module context whatever context the caller handed in
        // (ajax.php hands the course's), as on every other path of the report (report_field_visibility).
        $builder = new \mod_interactivevideo\local\report_rows(
            $PAGE,
            (int) $interactivevideo,
            null,
            \context_module::instance($cm->id)
        );

        // We use for_userpic() as a base and add identity fields.
        $userfields = $builder->user_fields();
        $fieldsql = $userfields->get_sql('u', true, '', '', false);

        // Graded roles.
        $roles = get_config('core', 'gradebookroles');
        if (empty($roles)) {
            return [];
        }
        [$inparams, $inparamsvalues] = $DB->get_in_or_equal(explode(',', $roles), SQL_PARAMS_NAMED);

        if ($group == 0) {
            // Get all enrolled users (student only).
            $sql = "SELECT {$fieldsql->selects}, ac.timecompleted, ac.timecreated,
                           ac.completionpercentage, ac.completeditems, ac.xp, ac.completiondetails, ac.id as completionid,
                           uctx.id AS contextid
                    FROM {user} u
                    {$fieldsql->joins}
                    LEFT JOIN {interactivevideo_completion} ac ON ac.userid = u.id AND ac.cmid = :cmid
                    LEFT JOIN {context} uctx ON uctx.instanceid = u.id AND uctx.contextlevel = :usercontextlevel
                    WHERE u.id IN (SELECT userid FROM {role_assignments} WHERE contextid = :coursecontextid AND roleid $inparams)
                    ORDER BY u.lastname, u.firstname";
            $params = array_merge(
                $fieldsql->params,
                ['cmid' => $interactivevideo, 'coursecontextid' => $coursecontext->id, 'usercontextlevel' => CONTEXT_USER],
                $inparamsvalues
            );
        } else {
            // Get users in group (student only).
            $sql = "SELECT {$fieldsql->selects}, ac.timecompleted, ac.timecreated,
                           ac.completionpercentage, ac.completeditems, ac.xp, ac.completiondetails, ac.id as completionid,
                           uctx.id AS contextid
                    FROM {user} u
                    {$fieldsql->joins}
                    LEFT JOIN {interactivevideo_completion} ac ON ac.userid = u.id AND ac.cmid = :cmid
                    LEFT JOIN {context} uctx ON uctx.instanceid = u.id AND uctx.contextlevel = :usercontextlevel
                    WHERE u.id IN (SELECT userid FROM {groups_members} WHERE groupid = :groupid)
                    AND u.id IN (SELECT userid FROM {role_assignments} WHERE contextid = :coursecontextid AND roleid $inparams)
                    ORDER BY u.lastname, u.firstname";
            $params = array_merge(
                $fieldsql->params,
                [
                    'cmid' => $interactivevideo,
                    'groupid' => $group,
                    'coursecontextid' => $coursecontext->id,
                    'usercontextlevel' => CONTEXT_USER,
                ],
                $inparamsvalues
            );
        }

        // The outcome column's data, read once for the whole report rather than per row.
        $outcomeratings = $builder->get_outcome_total() > 0
            ? \mod_interactivevideo\local\outcome_mapping::report_ratings('interactivevideo', (int) $interactivevideo)
            : [];

        $records = [];
        $rs = $DB->get_recordset_sql($sql, $params);
        foreach ($rs as $record) {
            // Full name, picture fields, custom fields and outcomes, as the paged report shapes them too.
            $records[$record->id] = $builder->shape($record, $outcomeratings[$record->id] ?? []);
        }
        $rs->close();

        return $records;
    }

    /**
     * Map each installed content type name to its main class.
     *
     * The interaction row stores only its type, so the handling class must be looked up server-side.
     * The 'prop' blob the editor attaches to interactions client-side is not a database column and
     * must never be the source of a class name.
     *
     * @return array Map of content type name => fully qualified class name.
     */
    public static function get_contenttype_class_map() {
        $map = [];
        foreach (self::get_all_activitytypes(true) as $type) {
            if (!empty($type['name']) && !empty($type['class'])) {
                $map[(string) $type['name']] = (string) $type['class'];
            }
        }
        return $map;
    }

    /**
     * Get all activity types.
     *
     * Paid content types that are not activated on this site are enforced here, because this is
     * the single list the editor chooser, the player payload, the report and the class allow
     * lists are all built from. Enforcement is deliberately shaped by the caller:
     *
     * - The player ($fromview) drops them entirely, so learners never see the interactions.
     * - The editor keeps them, flagged 'inactive', so a teacher's authored content does not
     *   silently vanish. They are marked 'hideonchooser' so no new ones can be added.
     *
     * @param bool $fromview from view.php
     * @return array
     */
    public static function get_all_activitytypes($fromview = false) {
        return self::build_activitytypes($fromview, true);
    }

    /**
     * The same list with activation NOT enforced.
     *
     * Kept separate rather than as an argument to get_all_activitytypes(), because mod_flexbook
     * overrides that method and adding a parameter breaks its signature.
     *
     * Only the grade and completion path uses this, so that deactivating a content type cannot
     * silently rebase everybody's existing grade. See get_enabled_type_names().
     *
     * @param bool $fromview from view.php
     * @return array
     */
    public static function get_all_activitytypes_unfiltered($fromview = false) {
        return self::build_activitytypes($fromview, false);
    }

    /**
     * Build the activity type list.
     *
     * @param bool $fromview from view.php
     * @param bool $enforceactivation Whether unactivated paid content types are enforced.
     * @return array
     */
    private static function build_activitytypes($fromview, $enforceactivation) {
        $subplugins = \mod_interactivevideo\local\installed_contenttypes::get_enabled();
        // If fromview, make sure to include ivplugin_chapter.
        if ($fromview && !in_array('ivplugin_chapter', $subplugins)) {
            $subplugins[] = 'ivplugin_chapter';
        }
        $subplugins = array_map(function ($subplugin) {
            return [
                'name' => $subplugin,
                'custom' => strpos($subplugin, 'ivplugin_') === false,
                'class' => $subplugin . '\\main',
            ];
        }, $subplugins);

        $contentoptions = [];

        foreach ($subplugins as $subplugin) {
            $class = $subplugin['class'];

            if (!class_exists($class)) {
                continue;
            }

            $contenttype = new $class();
            if ($contenttype && $contenttype->can_used() && $contenttype->get_property()) {
                $properties = $contenttype->get_property();
                if (
                    !isset($properties['name']) || !isset($properties['class'])
                    || !isset($properties['amdmodule']) || !isset($properties['form'])
                ) {
                    continue;
                }
                if (!isset($properties['hascompletion'])) {
                    $properties['hascompletion'] = false;
                }
                if (!isset($properties['hastimestamp'])) {
                    $properties['hastimestamp'] = true;
                }
                if (!isset($properties['allowmultiple'])) {
                    $properties['allowmultiple'] = true;
                }
                if (!isset($properties['icon'])) {
                    $properties['icon'] = 'bi bi-cursor';
                }
                if (!isset($properties['title'])) {
                    $properties['title'] = get_string('unknowncontenttype', 'mod_interactivevideo');
                }
                if (!isset($properties['description'])) {
                    $properties['description'] = '';
                }
                if (!isset($properties['stringcomponent'])) {
                    $properties['stringcomponent'] = $subplugin['name'];
                }
                if (!isset($properties['initonreport'])) {
                    $properties['initonreport'] = false;
                }
                if (!isset($properties['preloadstrings'])) {
                    $properties['preloadstrings'] = true;
                }

                if ($enforceactivation && !\mod_interactivevideo\local\contenttype_activation::is_usable($subplugin['name'])) {
                    if ($fromview) {
                        // Learners must not be shown interactions of a type the site may not use.
                        continue;
                    }
                    // Authoring side: keep it visible so existing content is still accounted for,
                    // but locked. addcontenttype.mustache already skips hideonchooser entries.
                    $properties['inactive'] = true;
                    $properties['hideonchooser'] = true;
                }

                if ($fromview) {
                    // Remove unneeded properties.
                    unset($properties['form']);
                    unset($properties['description']);
                    unset($properties['stringcomponent']);
                    unset($properties['initonreport']);
                    unset($properties['author']);
                    unset($properties['tutorial']);
                    unset($properties['pro']);
                }
                $contentoptions[] = $properties;
            }
        }

        // Make sure contentTypes do not have the same name key.
        $contentoptions = array_values(array_column($contentoptions, null, 'name'));
        return $contentoptions;
    }

    /**
     * Get activity types that have a specific property.
     *
     * @param string $propertyname The property to filter activity types by.
     * @param string $propertyvalue The value of the property.
     * @return array The filtered activity types.
     */
    public static function get_activitytypes_by_property($propertyname, $propertyvalue = true) {
        $alltypes = self::get_all_activitytypes();
        $activitytypes = [];
        foreach ($alltypes as $type) {
            if (isset($type[$propertyname]) && $type[$propertyname] == $propertyvalue) {
                $activitytypes[] = $type;
            }
        }
        return $activitytypes;
    }

    /**
     * Quick edit field.
     *
     * $field names a column, and set_field() interpolates a column name into the statement rather
     * than binding it, so it has to be checked before it gets there. The check is here rather than
     * in the caller because this is the only chokepoint every caller passes through.
     *
     * @param int $id
     * @param string $field The column to write. Must be one of QUICK_EDIT_ALLOWED_COLUMNS.
     * @param string $value
     * @param int $contextid
     * @param int $draftitemid
     * @return stdClass
     * @throws invalid_parameter_exception When $field is not a column this endpoint may write.
     */
    public static function quick_edit_field($id, $field, $value, $contextid, $draftitemid = 0) {
        global $DB, $PAGE, $CFG;

        // The allowlist is what stops the injection. The schema lookup beside it guards the other
        // direction: if a rename ever leaves a stale entry in the constant, this reports it as a bad
        // field rather than letting set_field fail with a driver error nobody can read.
        $columns = $DB->get_columns('interactivevideo_items');
        if (!in_array($field, self::QUICK_EDIT_ALLOWED_COLUMNS, true) || !isset($columns[$field])) {
            throw new \invalid_parameter_exception(
                'Not a writable interaction field: ' . clean_param($field, PARAM_ALPHANUMEXT)
            );
        }

        $context = \context::instance_by_id($contextid);
        $item = self::require_item_in_context($id, $context);
        // These columns tie the interaction to its activity and content type.
        if (in_array($field, ['id', 'contextid', 'cmid', 'courseid', 'annotationid', 'type'], true)) {
            throw new \invalid_parameter_exception('This field cannot be edited');
        }
        $PAGE->set_context($context);
        // Editing an interaction of a deactivated content type is blocked the same way creating
        // one is; the editor shows these rows read only.
        self::require_usable_type($item->type);
        if ($field == 'content') {
            // Inline annnotation contenttype.
            require_once($CFG->libdir . '/filelib.php');
            // Delete the old files before saving the new files.
            $fs = get_file_storage();
            $fs->delete_area_files($context->id, 'mod_interactivevideo', 'content', $id);
            if (!$draftitemid) {
                $draftitemid = file_get_submitted_draft_itemid('content');
            }
            $postvalue = file_save_draft_area_files(
                $draftitemid,
                $contextid,
                'mod_interactivevideo',
                'content',
                $id,
                [
                    'maxfiles' => -1,
                    'maxbytes' => 0,
                    'trusttext' => true,
                    'noclean' => true, // Don't clean the text, keep it as it is.
                    'context' => $context,
                ],
                $value
            );

            // Remove orphaned files.
            self::file_remove_editor_orphaned_files($draftitemid, $value);
            $value = $postvalue;
        }
        $DB->set_field('interactivevideo_items', $field, $value, ['id' => $id]);
        $record = $DB->get_record('interactivevideo_items', ['id' => $id]);
        self::invalidate_items_cache($record->annotationid);
        $record->formattedtitle = format_string($record->title);
        return $record;
    }

    /**
     * Remove orphaned files.
     *
     * @param int $draftid
     * @param string $text
     * @return void
     */
    public static function file_remove_editor_orphaned_files($draftid, $text) {
        global $CFG, $USER;
        // Find those draft files included in the text, and generate their hashes.
        $context = context_user::instance($USER->id);
        $baseurl = $CFG->wwwroot . '/draftfile.php/' . $context->id . '/user/draft/' . $draftid . '/';
        $pattern = "/" . preg_quote($baseurl, '/') . "(.+?)[\?\"'<>\s:\\\\]/";
        preg_match_all($pattern, $text, $matches);
        $usedfilehashes = [];
        foreach ($matches[1] as $matchedfilename) {
            $matchedfilename = urldecode($matchedfilename);
            $usedfilehashes[] = \file_storage::get_pathname_hash(
                $context->id,
                'user',
                'draft',
                $draftid,
                '/',
                $matchedfilename
            );
        }

        // Now, compare the hashes of all draft files, and remove those which don't match used files.
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'user', 'draft', $draftid, 'id', false);
        foreach ($files as $file) {
            $tmphash = $file->get_pathnamehash();
            if (!in_array($tmphash, $usedfilehashes)) {
                $file->delete();
            }
        }
    }

    /**
     * The newest log row matching a condition, or false.
     *
     * A merge of duplicate completion rows repoints their logs at the survivor and deletes none, so
     * one (learner, interaction) can hold several. get_record() on them warns and returns whichever
     * row the database likes; the most recently modified (highest id on a tie) is the one a replace
     * updates, so later saves converge on it.
     *
     * Not named newest_log(): mod_flexbook's util declares that name on its own table, and a parent
     * method of the same name would turn it into an override.
     *
     * @param string $select SQL condition on interactivevideo_log.
     * @param array $params Named parameters of the condition.
     * @return stdClass|false The row, or false when none matches.
     */
    public static function get_newest_log(string $select, array $params) {
        global $DB;
        $rows = $DB->get_records_select('interactivevideo_log', $select, $params, 'timemodified DESC, id DESC', '*', 0, 1);
        return $rows ? reset($rows) : false;
    }

    /**
     * Save log.
     *
     * @param int $userid
     * @param int $annotationid
     * @param int $cmid
     * @param string $data
     * @param int $contextid
     * @param int $replace
     * @return mixed $record The stored row; for the guest user nothing is stored and the row has id 0.
     * @throws \invalid_parameter_exception When the data is not a JSON object.
     */
    public static function save_log($userid, $annotationid, $cmid, $data, $contextid, $replace) {
        global $DB;
        /* Every guest is one account, so a log row of theirs would be shared by all of them. Answered
           rather than refused: preview acts as the guest too, and the content types wait on this answer. */
        if (isguestuser($userid)) {
            return (object) ['id' => 0, 'userid' => (int) $userid, 'annotationid' => (int) $annotationid, 'cmid' => (int) $cmid];
        }
        $submitted = json_decode($data);
        if (!is_object($submitted)) {
            throw new \invalid_parameter_exception('log data must be an object');
        }

        /* Build the row from an allow list taken from the table itself rather than trusting the
           decoded payload, which would otherwise set every column it is handed. completionid is
           excluded rather than merely validated: which attempt the row belongs to is resolved
           server-side under the lock below, so a client value could never be stored anyway, and
           rejecting one would refuse the benign case of a stale id left over after a teacher
           deleted that progress. */
        $writable = array_diff(
            array_keys($DB->get_columns('interactivevideo_log')),
            ['id', 'userid', 'cmid', 'annotationid', 'completionid', 'timecreated', 'timemodified']
        );

        $record = new stdClass();
        foreach ($writable as $field) {
            if (isset($submitted->$field)) {
                $record->$field = $submitted->$field;
            }
        }

        $record->userid = $userid;
        $record->annotationid = $annotationid;
        $record->cmid = $cmid;
        $record->timecreated = time();
        $record->timemodified = time();

        /* Serialise against save_progress, which writes a row for this same (user, interaction)
           under this lock, and against a second save_log from another tab. The read and the write
           below are not atomic and there is no unique index to fall back on — interactivevideo_log
           holds many rows per (user, interaction) by design, one per comment in local_ivreaction
           and one per viewing session in local_ivanalytics, so uniqueness cannot be asserted in the
           schema.

           The wait is short and failing to get the lock is not an error: this is the learner's hot
           path (the H5P resume snapshot goes through it on every interaction close), and the caller
           does not inspect the answer, so throwing would lose the draft after pinning a worker. */
        $lock = self::get_completion_lock($cmid, $userid, self::LOG_LOCK_TIMEOUT);
        try {
            /* Which attempt the row belongs to is decided here rather than accepted. The client
               sends the completion id it was handed when the page loaded: zero when the page loaded
               before the row existed, and stale once a teacher has deleted that progress. It is also what
               save_progress looks the row up by, so a wrong value there makes it insert a second row beside
               this one. Resolved inside the lock, with lockheld set, because the lock factory may not be
               reentrant. */
            if ($lock) {
                $record->completionid = (int) self::get_or_create_completion($cmid, $userid, true)->id;
            } else {
                /* Without the lock, read what is there rather than create a competing row — and
                   from the primary, or a lagging replica stamps completionid 0 on the draft,
                   the exact mis-keying the reconciler exists to repair. */
                $existingcompletion = self::read_from_primary(
                    function () use ($DB, $cmid, $userid) {
                        return $DB->get_record(
                            'interactivevideo_completion',
                            ['cmid' => $cmid, 'userid' => $userid],
                            'id'
                        );
                    },
                    'interactivevideo_completion'
                );
                $record->completionid = $existingcompletion ? (int) $existingcompletion->id : 0;
            }

            $existingrecord = false;
            if ($replace) {
                /* The key stays (userid, annotationid). Adding completionid to it would separate a
                   draft written before the completion row existed from the save that follows it,
                   and the resume paths in local_ivh5pupload and local_ivpdfviewer read back the one
                   row this replace exists to keep overwriting. */
                // From the primary: this answer chooses between updating the learner's resume row and
                // inserting a second one, and the row it looks for was written by an earlier request,
                // so nothing pins it. There is no unique index here to catch the duplicate either.
                $existingrecord = self::read_from_primary(
                    function () use ($userid, $annotationid) {
                        return self::get_newest_log(
                            'userid = :userid AND annotationid = :annotationid',
                            ['userid' => $userid, 'annotationid' => $annotationid]
                        );
                    },
                    'interactivevideo_log'
                );
            }
            if ($existingrecord) {
                $record->id = $existingrecord->id;
                // The row keeps when it was created; only its modification time moves.
                $record->timecreated = $existingrecord->timecreated;
                $DB->update_record('interactivevideo_log', $record);
            } else if ($lock) {
                $record->id = $DB->insert_record('interactivevideo_log', $record);
            }
            /* Falling through means there is no row to update and no lock to insert under. Inserting
               is the only operation here that can mint a duplicate, so it is the only one worth
               giving up: whoever holds the lock is writing this same pair, and the next save picks
               the row up. The record comes back without an id, which is what says so. */
            if (isset($record->id, $record->text1)) {
                /* Files of the log, such as a recording, are kept as @@PLUGINFILE@@. Rewritten under
                   the same lock as the row, so a later save of this pair cannot land between the two
                   writes and be overwritten by this older text. */
                $encoded = \mod_interactivevideo\local\recording_store::encode_urls(
                    $record->text1,
                    (int) $contextid,
                    'mod_interactivevideo',
                    (int) $record->id
                );
                if ($encoded !== $record->text1) {
                    $DB->set_field('interactivevideo_log', 'text1', $encoded, ['id' => $record->id]);
                    // The caller still gets the addresses, to show the files now.
                }
            }
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
        $record->formattedtimecreated = userdate($record->timecreated, get_string('strftimedatetime'));
        $record->formattedtimemodified = userdate($record->timemodified, get_string('strftimedatetime'));

        return $record;
    }

    /**
     * The caller's log row for an interaction, created under the completion lock when there is none.
     *
     * The locked counterpart of {@see \mod_interactivevideo\local\recording_store::get_log_id()},
     * which reads and inserts without the lock: a recording uploaded while save_progress writes the
     * same (user, interaction) pair would otherwise mint a second log row, which is the duplicate the
     * lock exists to prevent. The row is tied to the learner's completion record at creation, so the
     * save that follows updates it instead of adding another one.
     *
     * @param int $interactivevideo The interactive video instance id (log.cmid).
     * @param int $userid The learner.
     * @param int $itemid The interaction id (log.annotationid).
     * @return int The log id.
     * @throws \moodle_exception When the completion lock cannot be acquired.
     */
    public static function get_recording_log_id($interactivevideo, $userid, $itemid) {
        global $DB;
        $lock = self::get_completion_lock($interactivevideo, $userid, self::SAVE_LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('locktimeout', 'mod_interactivevideo');
        }
        try {
            // From the primary: the answer chooses between reusing the learner's row and inserting one.
            $existing = self::read_from_primary(
                function () use ($userid, $itemid) {
                    return self::get_newest_log(
                        'userid = :userid AND annotationid = :annotationid',
                        ['userid' => $userid, 'annotationid' => $itemid]
                    );
                },
                'interactivevideo_log'
            );
            if ($existing) {
                return (int) $existing->id;
            }
            $completion = self::get_or_create_completion($interactivevideo, $userid, true);
            $now = time();
            return (int) $DB->insert_record('interactivevideo_log', (object) [
                'userid' => $userid,
                'annotationid' => $itemid,
                'cmid' => $interactivevideo,
                'completionid' => (int) $completion->id,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Encodes the given text.
     *
     * This function takes a string of text and applies encoding to it.
     *
     * @param string $text The text to be encoded.
     * @return string The encoded text.
     */
    public static function encode_text($text) {
        $search = '/@@ANNOID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return $matches[1];
        }, $text);

        $search = '/@@INSTANCEID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return $matches[1];
        }, $text);

        $search = '/@@CMID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return $matches[1];
        }, $text);

        $search = '/@@COURSEID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return $matches[1];
        }, $text);

        return $text;
    }

    /**
     * Remap @@ANNOID# placeholders using an old-id => new-id map.
     *
     * @param string|null $text The text to remap.
     * @param array $annotationidmap Old annotation item id => new annotation item id.
     * @return string|null
     */
    public static function remap_annotation_placeholders($text, array $annotationidmap) {
        if ($text === null || $text === '') {
            return $text;
        }

        $search = '/@@ANNOID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) use ($annotationidmap) {
            $oldid = (int) $matches[1];
            if (isset($annotationidmap[$oldid])) {
                return '@@ANNOID#' . $annotationidmap[$oldid];
            }
            return $matches[0];
        }, $text);

        return $text;
    }

    /**
     * Remap @@ANNOID# placeholders in all text fields on an interaction item.
     *
     * @param stdClass $item The interaction item record.
     * @param array $annotationidmap Old annotation item id => new annotation item id.
     * @return stdClass
     */
    public static function remap_item_placeholders($item, array $annotationidmap) {
        foreach (['content', 'advanced', 'text1', 'text2', 'text3', 'char1', 'char2', 'char3'] as $field) {
            if (!empty($item->$field)) {
                $item->$field = self::remap_annotation_placeholders($item->$field, $annotationidmap);
            }
        }
        return $item;
    }

    /**
     * Processes the given text within a specific context.
     *
     * @param string $text The text to be processed.
     * @param int $contextid The ID of the context in which the text is being processed.
     * @param string $field The field associated with the text.
     * @param int $id The ID related to the text processing.
     *
     * @return string The processed text.
     */
    public static function process_text($text, $contextid, $field, $id) {
        if (!$text) {
            return $text;
        }
        $text = file_rewrite_pluginfile_urls(
            str_replace('\\/', '/', $text),
            'pluginfile.php',
            $contextid,
            'mod_interactivevideo',
            $field,
            $id
        );
        $text = self::encode_text($text);
        return $text;
    }

    /**
     * Get log.
     *
     * @param int $userid
     * @param int $cmid
     * @param int $annotationid
     * @param int $contextid
     * @return stdClass
     */
    public static function get_log($userid, $cmid, $annotationid, $contextid) {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $record = self::get_newest_log(
            'userid = :userid AND cmid = :cmid AND annotationid = :annotationid',
            ['userid' => $userid, 'cmid' => $cmid, 'annotationid' => $annotationid]
        );
        if ($record) {
            $record->text1 = self::process_text($record->text1, $contextid, 'text1', $record->id);
            $record->text2 = self::process_text($record->text2, $contextid, 'text2', $record->id);
            $record->text3 = self::process_text($record->text3, $contextid, 'text3', $record->id);
        }
        return $record;
    }

    /**
     * Get logs by userids, always of one activity.
     *
     * @param array $userids
     * @param int $annotationid The interaction, 0 for every interaction of the activity.
     * @param int $contextid
     * @param string $type The content type in char1, empty for any.
     * @param int $cmid The interactive video instance id the rows must belong to.
     * @return array
     */
    public static function get_logs_by_userids($userids, $annotationid, $contextid, $type, $cmid) {
        global $DB, $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $userids = array_filter(array_map('intval', (array) $userids));
        if (empty($userids)) {
            return [];
        }
        // The user ids must be bound, never interpolated: get_in_or_equal()[1] is the list of values,
        // so imploding it into the statement puts caller-controlled text straight into the SQL.
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');

        // Always one activity's rows: without an interaction or a type, the user ids alone would reach every activity's.
        $conditions = ["userid $insql", 'cmid = :cmid'];
        $params['cmid'] = $cmid;
        if ($annotationid != 0) {
            $conditions[] = 'annotationid = :annotationid';
            $params['annotationid'] = $annotationid;
        }
        if ($type) {
            $conditions[] = 'char1 = :type';
            $params['type'] = $type;
        }
        $sql = 'SELECT * FROM {interactivevideo_log} WHERE ' . implode(' AND ', $conditions)
            . ' ORDER BY timecreated DESC';
        $records = $DB->get_records_sql($sql, $params);
        foreach ($records as $record) {
            $record->formattedtimecreated = userdate($record->timecreated, get_string('strftimedatetime'));
            $record->formattedtimemodified = userdate($record->timemodified, get_string('strftimedatetime'));
            $record->text1 = self::process_text($record->text1, $contextid, 'text1', $record->id);
            $record->text2 = self::process_text($record->text2, $contextid, 'text2', $record->id);
            $record->text3 = self::process_text($record->text3, $contextid, 'text3', $record->id);
        }
        return array_values($records);
    }

    /**
     * The courses the import dialogue offers a user as sources: those they may edit interactive videos in.
     *
     * For anybody but a site administrator, the courses in which their enrolment is active and gives them
     * mod/interactivevideo:edit, the rule the dialogue's next request (get_cm_by_courseid) asks of the
     * chosen course ({@see \mod_interactivevideo\local\course_entry}). Role assignments are not read: a
     * role outlives the suspension or the end of the enrolment that gave it, and a list built from them
     * names courses its reader may no longer enter.
     *
     * @param int $userid The user, the current one when empty.
     * @return array Objects with id, fullname (formatted) and shortname.
     */
    public static function get_taught_courses($userid) {
        global $DB, $PAGE, $USER;
        if (!$userid) {
            $userid = $USER->id;
        }
        $PAGE->set_context(\context_system::instance());
        if (is_siteadmin($userid)) {
            $courses = $DB->get_records_sql(
                "SELECT c.id, c.fullname, c.shortname FROM {course} c WHERE c.id > 1 ORDER BY c.fullname ASC"
            );
        } else {
            $courses = \mod_interactivevideo\local\course_entry::active_courses_with(
                (int) $userid,
                'mod/interactivevideo:edit'
            );
        }
        if (!$courses) {
            return [];
        }
        // Only these three fields leave: an enrolment's course record carries more.
        $courses = array_map(function ($course) {
            return (object) [
                'id' => $course->id,
                'fullname' => format_string($course->fullname),
                'shortname' => $course->shortname,
            ];
        }, $courses);

        return array_values($courses);
    }

    /**
     * Retrieves the course module by course ID.
     *
     * @param int $courseid The ID of the course.
     * @return array The course modules.
     */
    public static function get_cm_by_courseid($courseid) {
        global $DB, $PAGE;
        $PAGE->set_context(context_system::instance());
        $cms = get_fast_modinfo($courseid);
        $cms = $cms->get_cms();
        // Filter out the interactivevideo modules.
        $cms = array_filter($cms, function ($cm) {
            return $cm->modname == 'interactivevideo';
        });
        if (!$cms) {
            return [];
        }
        $cms = array_map(function ($cm) {
            $newcm = new stdClass();
            $newcm->name = format_string($cm->get_name());
            $newcm->id = $cm->instance;
            return $newcm;
        }, $cms);
        // Sort the array by name.
        usort($cms, function ($a, $b) {
            return strcmp($a->name, $b->name);
        });
        return $cms;
    }

    /**
     * Get annotations by course
     * @param int $courseid
     */
    public static function get_annotations_by_course($courseid) {
        global $DB;
        $sql = "SELECT * FROM {interactivevideo_items} WHERE courseid = :courseid";
        return $DB->get_records_sql($sql, ['courseid' => $courseid]);
    }

    /**
     * Import interactions from another activity into the activity of $contextid.
     *
     * The copied rows of {@see self::import_annotations_with_report()}, which says what each argument means;
     * the interactions it left out are not reported here.
     *
     * The course and course module arguments are kept for compatibility and are not trusted.
     *
     * @param int $fromcourse Unused; taken from each source interaction.
     * @param int $tocourse Unused; taken from the destination context.
     * @param int $module Unused; taken from the destination context.
     * @param int $fromcm Unused; taken from each source interaction.
     * @param int $tocm Unused; taken from the destination context.
     * @param array $annotations The interactions to import, each with at least its id.
     * @param int $contextid The destination activity context.
     * @param int $oldcontextid Unused; each source's context is derived from its row's activity. Kept so the
     *                          signature, which dependants may override, does not change.
     * @return array The copied annotations.
     * @throws \moodle_exception invalidrecord for a missing source or one whose stored context is not its activity's.
     * @throws \required_capability_exception|\require_login_exception When the caller may not edit a source.
     */
    public static function import_annotations(
        $fromcourse,
        $tocourse,
        $module,
        $fromcm,
        $tocm,
        $annotations,
        $contextid,
        $oldcontextid
    ) {
        return self::import_annotations_with_report($annotations, (int) $contextid)['new'];
    }

    /**
     * Import interactions from another activity into the activity of $contextid, saying which were left out.
     *
     * Each submitted interaction is only a reference: the source row is read again from the primary
     * by its id, and its activity must pass require_import_source_access() (staff with :edit there,
     * entered, the activity visible to the caller). The destination comes from $contextid, which the
     * caller was authorised against. From the submitted data only the title, the timestamp and the XP
     * are used: the import modal and the paste flow let the author retitle, re-time and re-score each
     * interaction before copying. Every check is made before the first row is inserted.
     *
     * A source whose type this site does not enable or may not use is left out and named in the report,
     * and the rest are imported: its handler is the only code that copies its embedded files, so it is
     * not inserted without one. It is judged after the source's access check, so the report never names
     * an interaction of an activity the caller may not edit.
     *
     * @param array $annotations The interactions to import, each with at least its id.
     * @param int $contextid The destination activity context.
     * @return array ['new' => the copied annotations, 'skipped' => ['single' => [], 'unavailable' => titles]],
     *               each title passed through format_string() for HTML, as the bulk upload reports them.
     * @throws \moodle_exception invalidrecord for a missing source or one whose stored context is not its activity's.
     * @throws \required_capability_exception|\require_login_exception When the caller may not edit a source.
     */
    public static function import_annotations_with_report($annotations, int $contextid): array {
        global $DB, $PAGE;
        $context = context::instance_by_id($contextid, MUST_EXIST);
        $cm = self::get_context_cm($context);
        $PAGE->set_context($context);

        $report = ['new' => [], 'skipped' => ['single' => [], 'unavailable' => []]];
        $submittedbyid = [];
        foreach (is_array($annotations) ? $annotations : [] as $submitted) {
            $submitted = (array) $submitted;
            $sourceid = (int) ($submitted['id'] ?? 0);
            if ($sourceid > 0) {
                $submittedbyid[$sourceid] = $submitted;
            }
        }
        if (!$submittedbyid) {
            return $report;
        }
        /* From the primary: these rows become the insert payload and drive the cross-context file copy, and
           an author often imports something edited moments ago. */
        $sources = self::read_from_primary(
            function () use ($DB, $submittedbyid) {
                return $DB->get_records_list('interactivevideo_items', 'id', array_keys($submittedbyid));
            },
            'interactivevideo_items'
        );

        // Every check before the first insert, so a refusal leaves nothing half copied.
        $classmap = self::get_contenttype_class_map();
        $sourcecms = [];
        foreach (array_keys($submittedbyid) as $sourceid) {
            $source = $sources[$sourceid] ?? null;
            if (!$source) {
                throw new \moodle_exception('invalidrecord', 'error', '', 'interactivevideo_items');
            }
            $instanceid = (int) $source->annotationid;
            if (!isset($sourcecms[$instanceid])) {
                $sourcecms[$instanceid] = self::require_import_source_access($instanceid);
            }
            [, $sourcecontext] = $sourcecms[$instanceid];
            // The files are copied from the source's context: one recorded on the row must be its activity's.
            if (!empty($source->contextid) && (int) $source->contextid !== (int) $sourcecontext->id) {
                throw new \moodle_exception('invalidrecord', 'error', '', 'interactivevideo_items');
            }
            // A type missing from the enabled map would be inserted without copy(), leaving its embedded
            // files in the source context, so the row is left out and named.
            $class = $classmap[(string) $source->type] ?? '';
            if ($class === '' || !class_exists($class)) {
                $report['skipped']['unavailable'][] = format_string($source->title, true, ['context' => $sourcecontext]);
                unset($submittedbyid[$sourceid]);
            }
        }

        $idmap = [];
        foreach ($submittedbyid as $sourceid => $submitted) {
            $source = $sources[$sourceid];
            [$sourcecm, $sourcecontext] = $sourcecms[(int) $source->annotationid];
            $annotation = clone $source;
            if (isset($submitted['title']) && (string) $submitted['title'] !== '') {
                $annotation->title = clean_param((string) $submitted['title'], PARAM_TEXT);
            }
            if (isset($submitted['timestamp'])) {
                $annotation->timestamp = clean_param($submitted['timestamp'], PARAM_FLOAT);
            }
            if (isset($submitted['xp'])) {
                $annotation->xp = max(0, (int) $submitted['xp']);
            }
            $annotation->courseid = $cm->course;
            $annotation->annotationid = $cm->instance;
            $annotation->cmid = $cm->id;
            $annotation->contextid = $context->id;
            $annotation->oldid = $source->id;
            $annotation->id = null;
            $annotation->timecreated = time();
            $annotation->timemodified = time();
            $annotation->advanced = \mod_interactivevideo\local\outcome_mapping::restrict_to_course(
                $annotation->advanced ?? null,
                (int) $cm->course
            );
            $annotation->id = $DB->insert_record('interactivevideo_items', $annotation);
            $idmap[(int) $annotation->oldid] = (int) $annotation->id;
            // Resolved from the row's own type, never from a 'prop' blob (see render_interaction()).
            $class = $classmap[(string) $annotation->type];
            $contenttype = new $class($annotation);
            $annotation = $contenttype->copy(
                $sourcecm->course,
                $cm->course,
                $sourcecm->instance,
                $cm->instance,
                $annotation,
                $sourcecontext->id
            );
            $annotation->formattedtitle = format_string($annotation->title);
            $report['new'][] = $annotation;
        }
        self::invalidate_items_cache($cm->instance);

        if (count($idmap) > 1) {
            foreach ($idmap as $newid) {
                $item = $DB->get_record('interactivevideo_items', ['id' => $newid], '*', MUST_EXIST);
                $item = self::remap_item_placeholders($item, $idmap);
                $DB->update_record('interactivevideo_items', $item);
            }
            self::invalidate_items_cache($cm->instance);
        }

        return $report;
    }


    /**
     * Get completion information for a course module.
     *
     * @param int $cmid The course module ID.
     * @param int $userid The user ID.
     * @param int $courseid The course ID.
     * @param int $contextid The context ID.
     * @return array The completion information.
     */
    public static function get_cm_completion($cmid, $userid, $courseid, $contextid) {
        global $OUTPUT, $CFG, $PAGE, $USER, $DB;
        if (!$userid || $userid == 0) {
            $userid = $USER->id;
        }
        $context = \context::instance_by_id($contextid);
        $PAGE->set_context($context);
        // Get completion information.
        $completion = '';
        $cminfo = get_fast_modinfo($courseid);
        $cm = $cminfo->get_cm($cmid);

        if (!$cm) {
            return [];
        }

        if ($cm->completion == COMPLETION_TRACKING_NONE) {
            return [
                'overallcompletion' => 0,
                'completion' => '',
            ];
        }

        $completiondetails = \core_completion\cm_completion_details::get_instance($cm, $userid);
        $response = [
            'overallcompletion' => $completiondetails->get_overall_completion() == COMPLETION_COMPLETE ? 1 : 0,
        ];

        if ($CFG->branch < 404) {
            $completion = $OUTPUT->activity_information($cm, $completiondetails, []);
            $response['completion'] = $completion;
        } else {
            $activitycompletion = new \core_course\output\activity_completion($cm, $completiondetails);
            $output = $PAGE->get_renderer('core');
            $activitycompletiondata = (array) $activitycompletion->export_for_template($output);
            if ($activitycompletiondata["hascompletion"]) {
                if ($CFG->branch >= 503 && !empty($activitycompletiondata["showmanualcompletion"])) {
                    $completion = $OUTPUT->render_from_template('core_course/completion_manual', $activitycompletiondata);
                } else {
                    $completion = $OUTPUT->render_from_template('core_course/activity_info', $activitycompletiondata);
                }
                $response['completion'] = $completion;
            }
        }
        return $response;
    }

    /**
     * Delete one completion row, its logs and their files, holding that learner's completion lock.
     *
     * The delete and a save for the same learner have to exclude each other. A save that commits
     * after the row is gone leaves an interactivevideo_log row referring to a completion that no
     * longer exists, and the reconciler reads exactly that as evidence and recreates the record —
     * the teacher's deletion silently undone, and, on the privacy path, personal data written back
     * after the erasure that was supposed to remove it.
     *
     * The activity completion state is deliberately not touched here: it derives from committed
     * state, is idempotent, and can take seconds on a large course, so it belongs outside the lock.
     *
     * @param int $contextid The module context id, for the log file areas.
     * @param int $recordid The interactivevideo_completion id to delete.
     * @return array The user ids whose logs were removed.
     * @throws \moodle_exception When the learner's completion lock cannot be acquired.
     */
    protected static function delete_completion_row($contextid, $recordid) {
        global $DB;
        /* From the primary: this answer decides whether the delete runs under the learner's lock
           and whether their cache entry is invalidated — a replica that has not seen the row yet
           would let the delete proceed unserialised. */
        $rec = self::read_from_primary(
            function () use ($DB, $recordid) {
                return $DB->get_record('interactivevideo_completion', ['id' => $recordid], 'cmid, userid');
            },
            'interactivevideo_completion'
        );
        $lock = null;
        if ($rec) {
            $lock = self::get_completion_lock($rec->cmid, $rec->userid);
            if (!$lock) {
                throw new \moodle_exception('locktimeout', 'mod_interactivevideo');
            }
        }
        try {
            $DB->delete_records('interactivevideo_completion', ['id' => $recordid]);
            if ($rec) {
                // What the server measured of the video feeds the same completion: it starts again with it. The watch
                // tables name the real course module, the completion row the instance.
                $cm = get_coursemodule_from_instance('interactivevideo', (int) $rec->cmid, 0, false, IGNORE_MISSING);
                if ($cm) {
                    \mod_interactivevideo\local\watch\recorder::delete_for_users([(int) $rec->userid], [(int) $cm->id]);
                }
            }
            // Invalidate only after the row is gone: a concurrent read landing between an early
            // invalidation and the delete would re-cache the record we are removing.
            if ($rec) {
                self::invalidate_userprogress_cache($rec->cmid, $rec->userid);
            }
            /* Delete logs. From the primary: an empty answer silently skips the file and row
               deletes below, and log rows written within the replica-latency window would survive
               the progress deletion, files included. */
            $logs = self::read_from_primary(
                function () use ($DB, $recordid) {
                    return $DB->get_records('interactivevideo_log', ['completionid' => $recordid], 'id', 'id, userid');
                },
                'interactivevideo_log'
            );
            // Delete associated files.
            if ($logs) {
                self::delete_log_files_in_context($contextid, array_keys($logs));
                $DB->delete_records('interactivevideo_log', ['completionid' => $recordid]);
            }
            return array_values(array_unique(array_column($logs, 'userid')));
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * Erase one learner's progress and logs in one activity, holding their completion lock.
     *
     * For the privacy paths, which erase a named user rather than a whole course. Everything is
     * matched on (instance, user) rather than on the completion id, so a learner who has log rows
     * but no completion record — a draft saved before their first answer — is erased as well.
     *
     * The lock closes the interleaving where a save is already in flight: without it that save
     * commits its log row after the erasure and leaves personal data behind, which the reconciler
     * can then read as evidence and rebuild a completion from. It cannot stop a save that *starts*
     * afterwards from writing the learner's data again — nothing here can, short of making the
     * activity unreachable — so the guarantee is "nothing in flight survives the erasure", not
     * "no data can appear after it".
     *
     * The learner's uploaded files go with the rows. They are keyed by the log id, so the ids have to
     * be read before the delete ({@see self::LOG_FILE_AREAS}).
     *
     * @param int $interactivevideo The interactive video instance id (completion.cmid).
     * @param int $userid The user whose data is being erased.
     * @return void
     * @throws \moodle_exception When the learner's completion lock cannot be acquired.
     */
    public static function delete_user_data_for_instance($interactivevideo, $userid) {
        global $DB;
        $lock = self::get_completion_lock($interactivevideo, $userid);
        if (!$lock) {
            throw new \moodle_exception('locktimeout', 'mod_interactivevideo');
        }
        try {
            $DB->delete_records('interactivevideo_completion', ['cmid' => $interactivevideo, 'userid' => $userid]);
            // After the delete, so a concurrent read cannot re-cache a row that is about to go.
            self::invalidate_userprogress_cache($interactivevideo, $userid);
            /* From the primary: this list drives the file deletion, and an id a lagging replica has
               not seen yet means the learner's upload survives an approved erasure for good. */
            $logids = self::read_from_primary(
                function () use ($DB, $interactivevideo, $userid) {
                    return $DB->get_fieldset_select(
                        'interactivevideo_log',
                        'id',
                        'cmid = :cmid AND userid = :userid',
                        ['cmid' => $interactivevideo, 'userid' => $userid]
                    );
                },
                'interactivevideo_log'
            );
            // Files before rows: rows without files can be retried from, files without rows cannot.
            self::delete_log_files($interactivevideo, $logids);
            $DB->delete_records('interactivevideo_log', ['cmid' => $interactivevideo, 'userid' => $userid]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete the learner-submitted files owned by a set of interactivevideo_log rows.
     *
     * The context is derived from the instance rather than accepted, so a caller cannot aim the
     * deletion at another activity's files, and resolved tolerantly: the course module is already
     * gone by the time core deletes an activity's data, and a missing one means there is no module
     * context left to hold files either.
     *
     * @param int $interactivevideo The interactive video instance id the log rows belong to.
     * @param array $logids The interactivevideo_log ids whose files are to be removed.
     * @return void
     */
    public static function delete_log_files($interactivevideo, array $logids) {
        if (empty($logids)) {
            return;
        }
        $cm = get_coursemodule_from_instance('interactivevideo', $interactivevideo, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }
        self::delete_log_files_in_context(\context_module::instance($cm->id)->id, $logids);
    }

    /**
     * Delete the learner-submitted files owned by a set of log rows, in a context already resolved.
     *
     * The sibling of delete_log_files() for the callers that hold the module context already and
     * would otherwise resolve it a second time.
     *
     * @param int $contextid The module context id the files live in.
     * @param array $logids The interactivevideo_log ids whose files are to be removed.
     * @return void
     */
    public static function delete_log_files_in_context($contextid, array $logids) {
        if (empty($logids)) {
            return;
        }
        $fs = get_file_storage();
        // Optional: local_ivpeerwork keeps reviewers' copies of a log's files outside these areas.
        $peerwork = class_exists(\local_ivpeerwork\service::class);
        foreach ($logids as $logid) {
            foreach (self::LOG_FILE_AREAS as $area) {
                $fs->delete_area_files($contextid, 'mod_interactivevideo', $area, $logid);
            }
            if ($peerwork) {
                \local_ivpeerwork\service::delete_public_copies($contextid, 'mod_interactivevideo', (int) $logid);
            }
        }
    }

    /**
     * Delete progress by ID.
     *
     * @param int $contextid The context ID.
     * @param int $recordid The record ID.
     * @param int $courseid Ignored; resolved from the record's course module.
     * @param int $cmid Ignored; resolved from the record's course module.
     * @return string The result of the deletion.
     */
    public static function delete_progress_by_id($contextid, $recordid, $courseid, $cmid) {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');

        // Confirm the record belongs to this activity before anything is removed. Ownership
        // for self-service deletes is asserted by the caller, which knows whose request it is.
        [$record, $cm] = self::get_owned_completion_record(
            $recordid,
            \context::instance_by_id($contextid)
        );

        /* The row, its logs and the files they own go together, under the learner's own completion
           lock and with every deciding read taken from the primary. */
        $userids = self::delete_completion_row($contextid, $recordid);

        // The record's own owner is authoritative; logs only add users if any exist — a learner with
        // a completion row and no log rows still needs their activity completion re-derived.
        $userids[] = (int) $record->userid;
        $userids = array_values(array_unique($userids));

        /* With no progress left there is no grade, no evidence for an outcome, and activity completion is derived
           again. From the row as stored, so a save that started it again since keeps what it earned. */
        $inputs = self::get_completion_inputs((int) $cm->instance);
        foreach ($userids as $userid) {
            \mod_interactivevideo\local\learner_results::derive($cm, (int) $userid, $inputs, COMPLETION_UNKNOWN);
        }

        return 'deleted';
    }

    /**
     * Delete progress by IDs.
     *
     * Raises the deletion event of each learner, unlike {@see self::delete_progress_by_id()}: a batch that stops part-way
     * has to have recorded the ones it did.
     *
     * @param int $contextid The context ID.
     * @param array $recordids The record IDs.
     * @param int $courseid The course ID.
     * @param int $cmid The course module ID.
     * @return string The result of the deletion.
     */
    public static function delete_progress_by_ids($contextid, $recordids, $courseid, $cmid) {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');

        $recordids = array_values(array_filter(array_map('intval', (array) $recordids)));
        if (empty($recordids)) {
            return 'deleted';
        }

        // Validate every record before removing any of them, so a batch containing one
        // record the caller may not touch cannot destroy the rest on its way to failing.
        $context = \context::instance_by_id($contextid);
        $owners = [];
        $cm = null;
        foreach ($recordids as $recordid) {
            [$record, $cm] = self::get_owned_completion_record($recordid, $context);
            $owners[$recordid] = (int) $record->userid;
        }

        /* One lock per learner rather than one for the batch: the lock is per (instance, user), and
           holding a whole class's worth at once is neither possible nor desirable. A row whose
           learner is mid-save stops the run with locktimeout rather than being deleted unserialised,
           so the teacher retries; the rows already removed stay removed, which is what a batch
           without a transaction does either way. So each learner is finished before the next one is
           touched: nothing finds a learner whose row is gone and whose grade is not. */
        $inputs = self::get_completion_inputs((int) $cm->instance);
        foreach ($owners as $recordid => $owner) {
            // The record's own owner counts, whether or not they had any log rows.
            $userids = array_merge(self::delete_completion_row($contextid, $recordid), [$owner]);
            \mod_interactivevideo\event\progress_deleted::create([
                'objectid' => $recordid,
                'context' => $context,
                'relateduserid' => $owner,
            ])->trigger();
            // As in delete_progress_by_id().
            foreach (array_unique(array_map('intval', $userids)) as $userid) {
                \mod_interactivevideo\local\learner_results::derive($cm, $userid, $inputs, COMPLETION_UNKNOWN);
            }
        }

        return 'deleted';
    }

    /**
     * Save iv items in cache.
     *
     * @param int $cmid
     * @return array The items.
     */
    public static function update_ivitems_cache($cmid) {
        global $DB;
        self::invalidate_items_cache($cmid);
        return self::get_cached_items($cmid);
    }

    /**
     * Download annotations as zip file.
     *
     * @param string $annotations The annotations to download.
     * @param int $cmid The course module ID.
     * @param int $courseid The course ID.
     * @param int $contextid The context ID.
     * @return string The URL to download the annotations.
     */
    public static function download_annotations($annotations, $cmid, $courseid, $contextid) {
        global $USER, $CFG, $DB;
        $fs = get_file_storage();
        // First create a json file with the annotations in draft area.
        $usercontext = \context_user::instance($USER->id);
        $coursecontextid = context_course::instance($courseid)->id;
        // The posted rows only select which interactions to export: a content bank item is the one
        // the activity's own row names, since a posted contentid of false makes get_area_files()
        // return every item in the course's bank.
        $cm = get_coursemodule_from_id('interactivevideo', $cmid, $courseid, false, MUST_EXIST);
        $contentids = $DB->get_records_menu(
            'interactivevideo_items',
            ['annotationid' => $cm->instance, 'type' => 'contentbank'],
            '',
            'id, contentid'
        );
        $annotations = json_decode($annotations);
        $annotations = array_map(function ($annotation) use ($contextid, $fs, $coursecontextid, $contentids, $courseid) {
            $annotation = (object) $annotation;
            $annotation->id = (int) ($annotation->id ?? 0);
            $annotation->files = [];
            $files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'content', $annotation->id, false, false);
            foreach ($files as $file) {
                if ($file->get_filename() == '.') {
                    continue;
                }
                $annotation->files[] = [
                    'filename' => $file->get_filename(),
                    'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                    'itemid' => $file->get_itemid(),
                    'file' => $file,
                    'area' => 'content',
                ];
            }

            $text1files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext1', $annotation->id, 'id ASC', false);
            foreach ($text1files as $file) {
                if ($file->get_filename() == '.') {
                    continue;
                }
                $annotation->files[] = [
                    'filename' => $file->get_filename(),
                    'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                    'itemid' => $file->get_itemid(),
                    'file' => $file,
                    'area' => 'itext1',
                ];
            }

            $text2files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext2', $annotation->id, 'id ASC', false);
            foreach ($text2files as $file) {
                if ($file->get_filename() == '.') {
                    continue;
                }
                $annotation->files[] = [
                    'filename' => $file->get_filename(),
                    'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                    'itemid' => $file->get_itemid(),
                    'file' => $file,
                    'area' => 'itext2',
                ];
            }

            $text3files = $fs->get_area_files($contextid, 'mod_interactivevideo', 'itext3', $annotation->id, 'id ASC', false);
            foreach ($text3files as $file) {
                if ($file->get_filename() == '.') {
                    continue;
                }
                $annotation->files[] = [
                    'filename' => $file->get_filename(),
                    'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                    'itemid' => $file->get_itemid(),
                    'file' => $file,
                    'area' => 'itext3',
                ];
            }

            // Handle contentbank items.
            if (($annotation->type ?? '') === 'contentbank') {
                $contentid = (int) ($contentids[$annotation->id] ?? 0);
                $annotation->contentid = $contentid ?: null;
                // An unlisted item stays out of the package for anyone the content bank would not show it to.
                $usable = $contentid > 0 && \ivplugin_contentbank\main::can_use_content($contentid, (int) $courseid);
                // File is in contentbank.
                $contentbankfiles = $usable ? $fs->get_area_files($coursecontextid, 'contentbank', 'public', $contentid) : [];
                foreach ($contentbankfiles as $file) {
                    if ($file->get_filename() == '.') {
                        continue;
                    }
                    $annotation->files[] = [
                        'filename' => $file->get_filename(),
                        'formattedfilename' => '$$' . $file->get_itemid() . '$$' . $file->get_filename(),
                        'itemid' => $file->get_itemid(),
                        'file' => $file,
                    ];
                }
            }
            return $annotation;
        }, $annotations);

        // Prep files for packaging.
        $files = array_map(function ($annotation) {
            $array = $annotation->files;
            $array = array_map(function ($file) {
                return $file['file'];
            }, $array);
            return $array;
        }, $annotations);

        $files = array_merge(...$files);

        // Get an unused draft item id.
        $draftitemid = file_get_unused_draft_itemid();
        $fileinfo = [
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftitemid,
            'filepath'  => '/',
            'filename'  => 'annotations.json',
        ];

        $fs->delete_area_files($usercontext->id, 'user', 'draft', $draftitemid);
        $fs->create_file_from_string($fileinfo, json_encode($annotations));
        $jsonfile = $fs->get_file($usercontext->id, 'user', 'draft', $draftitemid, '/', 'annotations.json');

        $zipper = new zip_packer();
        // The name tempnam() reserves is a file of its own, so both it and the zip need removing.
        $tempbase = tempnam($CFG->tempdir, $cmid);
        $tempzip = $tempbase . '.ivz';

        try {
            $archieved = [];
            foreach ($files as $file) {
                $name = $file->get_filename();
                $name = '$$' . $file->get_itemid() . '$$' . $name;
                $name = clean_param($name, PARAM_FILE);
                $archieved[$name] = $file;
            }
            // Also add the json file to the zip.
            $archieved['annotations.json'] = $jsonfile;
            $zipper->archive_to_pathname($archieved, $tempzip);

            $draftitemid = file_get_unused_draft_itemid();
            $fileinfo = [
                'contextid' => $usercontext->id,
                'component' => 'user',
                'filearea'  => 'draft',
                'itemid'    => $draftitemid,
                'filepath'  => '/',
                'filename'  => $cmid . '.ivz',
            ];

            // Save the zip file in the user's draft area.
            $fs->delete_area_files($usercontext->id, 'user', 'draft', $draftitemid);
            $fs->create_file_from_pathname($fileinfo, $tempzip);
        } finally {
            foreach ([$tempzip, $tempbase] as $temppath) {
                if (is_string($temppath) && file_exists($temppath)) {
                    unlink($temppath);
                }
            }
        }

        // Generate a download link to the stored draft file.
        $url = moodle_url::make_draftfile_url($draftitemid, '/', $cmid . '.ivz');

        return $url->out(false);
    }

    /**
     * The VdoCipher video id stored in an activity's videourl, or an empty string.
     *
     * Kept here rather than inline so the entitlement check that mints playback OTPs can be tested.
     * The pattern is the one amd/src/player/vdocipher.js uses, including the split on the pipe the
     * player performs before matching, so the server agrees with the client about which video an
     * activity is showing.
     *
     * @param string $videourl The stored videourl of an interactivevideo instance.
     * @return string The video id, or an empty string when the url is not a VdoCipher one.
     */
    public static function extract_vdocipher_videoid($videourl) {
        $videourl = explode('|', (string) $videourl)[0];
        $pattern = '/vdocipher\.com\/dashboard\/video\/(?:embed\/)?([a-zA-Z0-9_-]+)/i';
        if (preg_match($pattern, $videourl, $matches)) {
            return $matches[1];
        }

        return '';
    }

    /**
     * Whether a requested VdoCipher id is the whole id of the video an activity shows.
     *
     * The entitlement check of get_vdocipher in ajax.php: a prefix of the real id, an empty id, or an
     * activity whose video is not on VdoCipher is not a match.
     *
     * @param string $videoid The id the caller asked an OTP for.
     * @param string $videourl The stored videourl of the activity being watched.
     * @return bool
     */
    public static function is_activity_vdocipher_video($videoid, $videourl) {
        $own = self::extract_vdocipher_videoid($videourl);
        return (string) $videoid !== '' && $own !== '' && (string) $videoid === $own;
    }

    /**
     * Save course defaults onto the course the caller was authorised against.
     *
     * The course cannot be a parameter of save_defaults() itself. mod_flexbook extends this class and
     * overrides that method with the original signature, and PHP requires an override to accept
     * everything the parent accepts, so adding a parameter there — even an optional one — is a fatal
     * error that takes down the whole admin settings tree rather than just this plugin.
     *
     * Call this rather than save_defaults() from anywhere a request supplies the rows: they arrive as
     * two separate inputs, and only the course parameter was ever checked against a capability.
     *
     * @param array $defaults The defaults to save.
     * @param int $courseid The course the caller was authorised against.
     * @return array The saved default records.
     */
    public static function save_defaults_for_course($defaults, $courseid) {
        if (!is_array($defaults) || empty($defaults)) {
            throw new \moodle_exception('invaliddefaults', 'mod_interactivevideo');
        }
        $courseid = (int) $courseid;
        foreach ($defaults as $index => $default) {
            $default = (array) $default;
            $default['courseid'] = $courseid;
            $defaults[$index] = $default;
        }

        // Late static binding, so a subclass still saves through its own implementation.
        return static::save_defaults($defaults);
    }

    /**
     * Save defaults for interactive video.
     *
     * Takes the course from each row, so a request must go through save_defaults_for_course() to have
     * that value established rather than accepted.
     *
     * @param array $defaults The defaults to save.
     * @return array The saved default records.
     */
    public static function save_defaults($defaults) {
        global $DB;
        $saved = [];
        // Validate the defaults array.
        if (!is_array($defaults) || empty($defaults)) {
            throw new \moodle_exception('invaliddefaults', 'mod_interactivevideo');
        }
        foreach ($defaults as $default) {
            $default = (object) $default;
            $default->timecreated = time();
            $default->timemodified = time();
            // Check if the default already exists using type and courseid.
            $existingrecord = $DB->get_record(
                'interactivevideo_defaults',
                [
                    'type' => $default->type,
                    'courseid' => $default->courseid,
                ],
                'id',
                IGNORE_MISSING
            );
            if ($existingrecord) {
                // Update the existing record.
                $default->id = $existingrecord->id;
                $DB->update_record('interactivevideo_defaults', $default);
            } else {
                // Insert a new record.
                $default->id = $DB->insert_record('interactivevideo_defaults', $default);
            }

            $saved[] = $default;
        }
        // Return the last saved default.
        return $saved;
    }

    /**
     * Get all saved interaction-type defaults for a course.
     *
     * @param int $courseid The course ID.
     * @return array The default records ordered by type.
     */
    public static function get_course_defaults($courseid) {
        global $DB;
        return array_values($DB->get_records('interactivevideo_defaults', ['courseid' => $courseid], 'type ASC'));
    }

    /**
     * Delete a saved interaction-type default for a course.
     *
     * @param int $courseid The course ID.
     * @param string $type The interaction type.
     * @return void
     */
    public static function delete_default($courseid, $type) {
        global $DB;
        $DB->delete_records('interactivevideo_defaults', ['courseid' => $courseid, 'type' => $type]);
    }

    /**
     * Delete completion data for a given itemid and userid.
     *
     * The interaction leaves the completed list, its XP leaves the stored total, the percentage and the
     * completion instant are derived again as save_progress() derives them, and the grade and core's
     * activity completion follow. Both the teacher's clear and the learner's own go through here.
     * The interaction's detail becomes a tombstone, {id, deleted: true, timedeleted: milliseconds},
     * which the merge of duplicate rows weighs against the other rows' details. When the learner clears
     * an interaction whose XP a teacher set, the tombstone also carries that XP as overriddenXp.
     *
     * @param int $id The completion id.
     * @param int $itemid The item id.
     * @param int $userid The user id.
     * @param int $contextid The context id.
     * @return string
     * @throws \moodle_exception nopermission when the interaction is not one of the record's activity;
     *         locktimeout when the completion lock cannot be had; completionrecordnotfound when the
     *         record was deleted while the lock was awaited.
     */
    public static function delete_completion_data($id, $itemid, $userid, $contextid) {
        global $CFG, $DB, $USER;
        require_once($CFG->libdir . '/completionlib.php');
        // Confirm the record belongs to this activity before rewriting it. Ownership for
        // self-service calls is asserted by the caller, which knows whose request it is.
        [$completion, $cm] = self::get_owned_completion_record(
            $id,
            \context::instance_by_id($contextid)
        );
        // The logs removed below are keyed on the record's owner, not on a request value.
        $userid = $completion->userid;
        /* The record decides the activity, so the interaction has to be one of its own: a log row is
           keyed by interaction id, and an id of another activity would reach that activity's logs. */
        if (!$DB->record_exists('interactivevideo_items', ['id' => $itemid, 'annotationid' => $completion->cmid])) {
            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }

        // What the percentage, the completion instant and the grade are computed against, read before the
        // lock as save_progress() reads them.
        $inputs = self::get_completion_inputs((int) $completion->cmid);

        // This is a read-modify-write of completeditems and completiondetails, so it has to serialise
        // against save_progress; otherwise the write-back silently erases whatever the learner
        // completed between our read and our update.
        $lock = self::get_completion_lock($completion->cmid, $completion->userid);
        if (!$lock) {
            throw new \moodle_exception('locktimeout', 'mod_interactivevideo');
        }
        try {
            /* From the primary: this is the base of a read-modify-write that is written back and
               published into the shared userprogress cache. The lock serialises the writers but
               cannot freshen the read, and a stale base would erase progress the learner committed
               within the replica-latency window. */
            $completion = self::read_from_primary(
                function () use ($DB, $id) {
                    return $DB->get_record('interactivevideo_completion', ['id' => $id]);
                },
                'interactivevideo_completion'
            );
            // The row can have been deleted while this request waited for the lock.
            if (!$completion) {
                throw new \moodle_exception('completionrecordnotfound', 'mod_interactivevideo');
            }
            // Both columns are nullable: a row that holds no JSON array is read as empty, not as a TypeError.
            $completeditems = json_decode((string) $completion->completeditems);
            $completeditems = is_array($completeditems) ? $completeditems : [];
            $completiondetails = json_decode((string) $completion->completiondetails);
            $completiondetails = is_array($completiondetails) ? $completiondetails : [];
            $removedxp = self::xp_of_cleared_interaction($completion, $completeditems, $completiondetails, $itemid);
            $key = array_search($itemid, $completeditems);
            if ($key !== false) {
                unset($completeditems[$key]);
                $completion->completeditems = json_encode(array_values($completeditems));
            }
            /* Update the item with id = $itemid to mark its detail as "deleted". The tombstone carries the
               time of the clear, in milliseconds as a detail's timecompleted is, so a merge of duplicate rows
               can tell a completion made after the clear from one the clear undid. */
            $timedeleted = time() * 1000;
            /* The learner's own clear does not take the teacher's XP away: the next completion gets it back
               (commit_item_completion()). A clear by the staff who may set it does. */
            $keepoverride = (int) $USER->id === (int) $userid && !\mod_interactivevideo\local\coursestaff::is_staff(
                \context_module::instance($cm->id),
                'mod/interactivevideo:editreport'
            );
            $itemmax = (float) ($inputs['items'][(string) $itemid] ?? INF);
            $completiondetails = array_map(function ($item) use ($itemid, $timedeleted, $keepoverride, $itemmax) {
                $decoded = is_string($item) ? json_decode($item) : null;
                if (!is_object($decoded) || !isset($decoded->id)) {
                    return $item;
                }
                if ($decoded->id == $itemid) {
                    $new = [
                        'id' => $decoded->id,
                        'deleted' => true,
                        'timedeleted' => $timedeleted,
                    ];
                    $overriddenxp = $keepoverride ? self::xp_set_by_teacher($decoded, $itemmax) : null;
                    if ($overriddenxp !== null) {
                        $new['overriddenXp'] = $overriddenxp;
                        $new['overriddenPercent'] = self::share_of_worth($decoded);
                    }
                    return json_encode($new);
                }
                return json_encode($decoded);
            }, $completiondetails);
            $completion->completiondetails = json_encode(array_values($completiondetails));
            /* The stored XP is a floor for save_progress() and the gradebook, so it has to lose what the
               cleared interaction was worth, and only that: details without an xp keep theirs. */
            $remainingxp = \mod_interactivevideo\report_helper::sum_earned_xp(
                array_map(fn($entry) => is_string($entry) ? json_decode($entry) : null, $completiondetails),
                array_values($completeditems)
            );
            $completion->xp = max($remainingxp, (float) $completion->xp - $removedxp, 0.0);
            /* The percentage and the completion instant follow the cleared list the way save_progress()
               derives them on an un-mark; left as they were, the report and the overview's completed count
               would show a completion the learner no longer has until their next save. */
            $completion->completionpercentage = self::calculate_completion_percentage(
                array_values($completeditems),
                $inputs['items'],
                $completion->completionpercentage
            );
            $iscomplete = self::is_progress_complete(
                array_values($completeditems),
                $inputs['items'],
                $inputs['threshold'],
                (int) $completion->completionpercentage
            );
            /* Only ever taken away: a clear never completes an activity. The completion inputs are read as they
               are now, so a row saved under a higher threshold can read complete here without a stamp, and
               stamping it would hand core a completion the learner did not just earn. */
            if (!$iscomplete) {
                $completion->timecompleted = 0;
            }
            self::write_owned_completion_fields($completion, [
                'completeditems',
                'completiondetails',
                'xp',
                'completionpercentage',
                'timecompleted',
            ]);
            self::set_userprogress_cache($completion);

            /* Delete associated logs. From the primary, for the same reason as the log read in
               delete_completion_row: an empty answer skips the deletes entirely. */
            $logconditions = ['userid' => $userid, 'cmid' => $completion->cmid, 'annotationid' => $itemid];
            $logs = self::read_from_primary(
                function () use ($DB, $logconditions) {
                    return $DB->get_records('interactivevideo_log', $logconditions);
                },
                'interactivevideo_log'
            );
            $reviewedauthors = [];
            if ($logs && class_exists(\local_ivpeerwork\score::class)) {
                $reviewedauthors = \local_ivpeerwork\score::authors_in_logs($logs);
            }
            if ($logs) {
                self::delete_log_files_in_context($contextid, array_keys($logs));
                $DB->delete_records('interactivevideo_log', $logconditions);
            }
            foreach ($reviewedauthors as $authorid) {
                \local_ivpeerwork\score::sync('interactivevideo', (int) $authorid, (int) $itemid);
            }
        } finally {
            $lock->release();
        }

        /* Outside the lock, as in save_progress(). UNKNOWN, because a clear can only move a criterion away from
           complete, so the early exit a COMPLETE hint allows is wrong here. */
        \mod_interactivevideo\local\learner_results::derive($cm, (int) $completion->userid, $inputs, COMPLETION_UNKNOWN);
        return json_encode(['id' => $id, 'itemid' => $itemid]);
    }

    /**
     * What one interaction contributes to a learner's stored XP, before its completion is cleared.
     *
     * A detail carrying an xp states it exactly. A detail without one (written by the reconciler or a
     * legacy row) is part of the remainder the stored total holds above what the details carry: it is
     * charged its configured XP, capped at that remainder, so the other details without an xp keep what
     * they were worth.
     *
     * @param stdClass $completion The learner's completion row, read under the completion lock.
     * @param array $completeditems The completed interaction ids, before the clear.
     * @param array $completiondetails The JSON detail strings, before the clear.
     * @param int $itemid The interaction being cleared.
     * @return float The XP to take off the stored total.
     */
    private static function xp_of_cleared_interaction(
        stdClass $completion,
        array $completeditems,
        array $completiondetails,
        $itemid
    ): float {
        global $DB;

        if (!in_array((string) $itemid, array_map('strval', $completeditems), true)) {
            return 0.0;
        }
        $decoded = array_map(fn($entry) => is_string($entry) ? json_decode($entry) : null, $completiondetails);
        foreach ($decoded as $detail) {
            if (is_object($detail) && isset($detail->id, $detail->xp) && $detail->id == $itemid && empty($detail->deleted)) {
                return (float) $detail->xp;
            }
        }
        $unattributed = (float) $completion->xp - \mod_interactivevideo\report_helper::sum_earned_xp($decoded, $completeditems);
        $configured = (float) $DB->get_field(
            'interactivevideo_items',
            'xp',
            ['id' => $itemid, 'annotationid' => $completion->cmid]
        );
        return max(0.0, min($unattributed, $configured));
    }

    /**
     * The XP a teacher's override gave an interaction, as its stored detail records it.
     *
     * A live detail carries it as its own xp beside the xpOverridden mark. The tombstone of an interaction the
     * learner withdrew carries it as overriddenXp, bounded here by what the interaction is worth now.
     *
     * @param stdClass $detail The stored detail.
     * @param float $max The XP the interaction is configured to be worth.
     * @return float|null Null when no teacher set it.
     */
    private static function xp_set_by_teacher(stdClass $detail, float $max): ?float {
        if (!empty($detail->deleted)) {
            return isset($detail->overriddenXp) && is_numeric($detail->overriddenXp)
                ? min(max((float) $detail->overriddenXp, 0.0), $max)
                : null;
        }
        return !empty($detail->xpOverridden) && isset($detail->xp) && is_numeric($detail->xp) ? (float) $detail->xp : null;
    }

    /**
     * The share of an interaction's worth that a stored detail's XP was when it was given.
     *
     * The tombstone of an interaction whose XP a teacher set carries it as overriddenPercent, beside that XP.
     *
     * @param stdClass $detail The detail.
     * @return float|null Null when the detail does not say.
     */
    private static function share_of_worth(stdClass $detail): ?float {
        $share = empty($detail->deleted) ? ($detail->percent ?? null) : ($detail->overriddenPercent ?? null);
        return is_numeric($share) ? (float) $share : null;
    }

    /**
     * Override the earned XP of a single completed interaction for a user.
     *
     * Recalculates the row total XP and the gradebook grade, and keeps the
     * per-item percent and reportView in sync so the learner view reflects the
     * overridden value on revisit.
     *
     * @param int $id The completion record id.
     * @param int $itemid The interaction item id.
     * @param int $userid The user id.
     * @param int $contextid The module context id.
     * @param float $newxp The overridden earned XP (0..item max).
     * @param int $courseid The course id.
     * @param string|null $reportview Client-built reportView (optional).
     * @return string JSON-encoded result.
     */
    public static function override_completion_xp($id, $itemid, $userid, $contextid, $newxp, $courseid = 0, $reportview = null) {
        global $DB;

        $record = $DB->get_record('interactivevideo_completion', ['id' => $id]);
        if (!$record) {
            return json_encode(['error' => get_string('completionrecordnotfound', 'mod_interactivevideo')]);
        }
        $userid = $record->userid;
        $cmid = $record->cmid;

        // Authorise against the activity that actually owns this record. Checking a context supplied by
        // the caller would let anyone holding editreport in any single course override XP for every
        // record on the site.
        $ownercm = get_coursemodule_from_instance('interactivevideo', $cmid, 0, false, MUST_EXIST);
        $context = context_module::instance($ownercm->id);
        // The caller names the activity it authorised against; a record of another activity is refused.
        if ((int) $contextid !== (int) $context->id) {
            throw new \moodle_exception('invalidcoursemodule', 'error');
        }
        \mod_interactivevideo\local\coursestaff::require_staff($context, 'mod/interactivevideo:editreport');
        self::require_user_in_visible_group($context, (int) $userid);
        $contextid = $context->id;

        // Serialise against save_progress: this rewrites completiondetails and xp from a copy read moments ago.
        $lock = self::get_completion_lock($cmid, $userid);
        if (!$lock) {
            throw new \moodle_exception('locktimeout', 'mod_interactivevideo');
        }
        try {
            /* From the primary: same read-modify-write shape as delete_completion_data. The details
               are rewritten from this copy, published to the userprogress cache and pushed into the
               gradebook, so a stale base regresses every other detail entry and mis-grades. */
            $record = self::read_from_primary(
                function () use ($DB, $id) {
                    return $DB->get_record('interactivevideo_completion', ['id' => $id]);
                },
                'interactivevideo_completion'
            );
            // The row can have been deleted while this request waited for the lock.
            if (!$record) {
                return json_encode(['error' => get_string('completionrecordnotfound', 'mod_interactivevideo')]);
            }

            /* Gradable items for this activity (cmid here is the module instance id). Only reachable
               ones count, and the map and the denominator come from one pass over the same rule the
               learner's own grade uses — the grade denominator must match the one save_progress uses,
               or the same learner's grade would move depending on which of the two wrote it last.
               This also keeps the read off get_items(), which would set $PAGE->context. */
            $items = self::get_reachable_gradable_items($cmid, $contextid);
            $itemmaxmap = [];
            foreach ($items as $item) {
                $itemmaxmap[(string) $item->id] = (float) $item->xp;
            }

            if (!isset($itemmaxmap[(string)$itemid])) {
                return json_encode(['error' => get_string('interactionnotgradable', 'mod_interactivevideo')]);
            }
            $itemmax = $itemmaxmap[(string)$itemid];

            // Validate bounds: 0..item max.
            $newxp = (float)$newxp;
            if ($newxp < 0 || ($itemmax > 0 && $newxp > $itemmax) || ($itemmax <= 0 && $newxp != 0)) {
                return json_encode(['error' => 'invalidxpvalue']);
            }

            $completeditems = json_decode($record->completeditems);
            if (!is_array($completeditems)) {
                $completeditems = [];
            }
            if (!in_array((string)$itemid, array_map('strval', $completeditems), true)) {
                return json_encode(['error' => get_string('interactionnotcompleted', 'mod_interactivevideo')]);
            }

            $rawdetails = json_decode($record->completiondetails);
            if (!is_array($rawdetails)) {
                $rawdetails = [];
            }

            // Read before the details are rewritten: what the interaction holds of the stored total today.
            $replacedxp = self::xp_of_cleared_interaction($record, $completeditems, $rawdetails, $itemid);

            $found = false;
            $updateditemdetail = null;
            // Captured for the event: the value being replaced only exists here, before the overwrite.
            $oldxp = null;
            $rawdetails = array_map(function ($entry) use (
                $itemid,
                $itemmax,
                $newxp,
                $reportview,
                $replacedxp,
                &$found,
                &$updateditemdetail,
                &$oldxp
            ) {
                $decoded = json_decode($entry);
                if ($decoded && isset($decoded->id) && $decoded->id == $itemid && empty($decoded->deleted)) {
                    $oldxp = $replacedxp;
                    $decoded->xp = $newxp;
                    $decoded->percent = $itemmax > 0 ? ($newxp / $itemmax) : 0;
                    $decoded->xpOverridden = true;
                    if (isset($decoded->reportView)) {
                        if ($reportview !== null && $reportview !== '') {
                            $clean = clean_param($reportview, PARAM_RAW);
                            if ($clean !== '' && strlen($clean) <= 4096) {
                                $decoded->reportView = $clean;
                            } else {
                                $decoded->reportView = \mod_interactivevideo\report_helper::patch_report_view_xp(
                                    $decoded->reportView,
                                    $newxp
                                );
                            }
                        } else {
                            $decoded->reportView = \mod_interactivevideo\report_helper::patch_report_view_xp(
                                $decoded->reportView,
                                $newxp
                            );
                        }
                    }
                    // The teacher's XP grades work that was waiting for it.
                    $decoded = \mod_interactivevideo\report_helper::mark_graded($decoded);
                    $found = true;
                    $updateditemdetail = $decoded;
                }
                return json_encode($decoded);
            }, $rawdetails);

            if (!$found) {
                return json_encode(['error' => get_string('interactioncompletionnotfound', 'mod_interactivevideo')]);
            }

            $record->completiondetails = json_encode(array_values($rawdetails));

            // Re-sum earned XP from the updated, non-deleted, completed details.
            $decodeddetails = array_map(fn($entry) => json_decode($entry), $rawdetails);
            /* Only this interaction's share changes: the total also holds the XP of details that carry none (legacy
               and reconciler-written ones), which a bare sum would take from the learner. */
            $earned = max(
                \mod_interactivevideo\report_helper::sum_earned_xp($decodeddetails, $completeditems),
                (float) $record->xp - $replacedxp + $newxp
            );
            $record->xp = $earned;

            self::write_owned_completion_fields($record, ['completiondetails', 'xp']);
            self::set_userprogress_cache($record);

            /* Emitted here rather than at the caller because the value being replaced is only known
               inside this function, and "what was it before" is the first thing anyone asks about a
               changed grade. */
            \mod_interactivevideo\event\xp_overridden::create([
                'objectid' => $record->id,
                'context' => $context,
                'relateduserid' => $userid,
                'other' => [
                    'itemid' => (int) $itemid,
                    'oldxp' => (float) $oldxp,
                    'newxp' => $newxp,
                ],
            ])->trigger();
        } finally {
            $lock->release();
        }

        /* Outside the lock, as in save_progress(). The override is the teacher's word on the score, so the grade and
           the outcomes follow it. */
        $graded = \mod_interactivevideo\local\learner_results::derive(
            $ownercm,
            (int) $userid,
            ['items' => $itemmaxmap, 'rows' => $items]
        )->graded;
        $grade = $graded ? $graded['grade'] : null;

        return json_encode([
            'id' => $id,
            'itemid' => $itemid,
            'xp' => $earned,
            'itemxp' => $newxp,
            'completiondetails' => $record->completiondetails,
            'itemdetail' => $updateditemdetail,
            'grade' => $grade,
        ]);
    }
}
