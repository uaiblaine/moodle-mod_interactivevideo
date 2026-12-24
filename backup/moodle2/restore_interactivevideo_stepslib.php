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
 * Structure step to restore one Interactivevideo activity
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_interactivevideo_activity_structure_step extends restore_activity_structure_step {
    /** @var array The progress row restored for each learner: user id => [row id, [completion percentage, XP]]. */
    private $restoredprogress = [];

    /**
     * Structure step to restore one interactivevideo activity
     *
     * @return array
     */
    protected function define_structure() {

        $paths = [];
        $userinfo = $this->get_setting_value('userinfo');

        $paths[] = new restore_path_element('interactivevideo', '/activity/interactivevideo');
        $paths[] = new restore_path_element('annotationitems', '/activity/interactivevideo/items/item');
        if ($userinfo) {
            $paths[] = new restore_path_element('completiondata', '/activity/interactivevideo/completiondata/completion');
            $paths[] = new restore_path_element('logdata', '/activity/interactivevideo/logdata/log');
            $paths[] = new restore_path_element('watchdata', '/activity/interactivevideo/watchdata/watch');
        }

        // Return the paths wrapped into standard activity structure.
        return $this->prepare_activity_structure($paths);
    }

    /**
     * Process a interactivevideo restore
     *
     * @param array $data
     * @return void
     */
    protected function process_interactivevideo($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->course = $this->get_courseid();
        $data->timecreated = time();
        $data->timemodified = time();

        // A backup is written by anybody who can edit the course, and both values reach href, src and style attributes.
        foreach (['videourl', 'posterimage'] as $urlfield) {
            if (isset($data->$urlfield)) {
                $data->$urlfield = \mod_interactivevideo\local\external_url::clean((string) $data->$urlfield);
            }
        }

        // A video source decides what a restored video of its own may do here.
        \mod_interactivevideo\local\videosource\dispatch::restored(
            $data,
            (int) $this->task->get_userid(),
            (string) $this->get_restoreid()
        );

        // Insert the interactivevideo record.
        $newitemid = $DB->insert_record('interactivevideo', $data);
        // Immediately after inserting "activity" record, call this.
        $this->apply_activity_instance($newitemid);
    }

    /**
     * Process a annotationitem restore
     *
     * @param array $data
     * @return void
     */
    protected function process_annotationitems($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $oldcourseid = $data->courseid;
        $data->timecreated = time();
        $data->timemodified = time();
        $data->courseid = $this->get_courseid();
        $data->cmid = $this->task->get_moduleid();
        $data->annotationid = $this->get_new_parentid('interactivevideo');
        $data->contextid = $this->task->get_contextid();
        // Let's deal with content bank content. If contentid is not null or not yet added to the mapping, we need to add it.
        if ($data->contentid) {
            $data->contentid = $this->restore_content_bank_item($data, $oldcourseid);
        }
        $newitemid = $DB->insert_record('interactivevideo_items', $data);
        $this->set_mapping('annotationitems', $oldid, $newitemid, true);
    }

    /**
     * The content bank item an interaction points at once restored, or null when there is none.
     *
     * In order: the same file already in the target course's bank (a course restore, whose own
     * content bank step ran first), an item an earlier interaction of this restore already created,
     * a new item built from the backup, and the original item where this site still has it and the
     * target course may use it. Anything else is cleared rather than kept: an id taken from the
     * backup names whatever item carries that number here, which on another site is somebody else's.
     *
     * Only an item that lived in the source course's context is rebuilt, because the backup carries
     * the files of that context alone; asking for another context's files throws
     * unknown_context_mapping and abandons the whole restore.
     *
     * @param stdClass $data The interaction row as read from the backup.
     * @param int $oldcourseid The course the backup was taken from.
     * @return int|null The content bank item id to store.
     */
    protected function restore_content_bank_item(stdClass $data, int $oldcourseid): ?int {
        global $DB;

        $coursecontextid = context_course::instance($this->get_courseid())->id;
        // Check if the file already exist in this context (e.g. restore by content bank restore process when course is copied).
        // The hash comes from the backup, and the empty string's hash is every directory entry's and every empty
        // file's, so it names no item; a match is also bound only to an item the restoring user may use.
        $hash = (string) ($data->cbfilecontenthash ?? '');
        $file = false;
        if ($hash !== '' && $hash !== sha1('')) {
            $file = $DB->get_record_select(
                'files',
                'contenthash = :contenthash AND contextid = :contextid AND component = :component
                    AND filearea = :filearea AND filename <> :dir',
                [
                    'contenthash' => $hash,
                    'contextid' => $coursecontextid,
                    'component' => 'contentbank',
                    'filearea' => 'public',
                    'dir' => '.',
                ],
                'itemid',
                IGNORE_MULTIPLE
            );
        }
        if (
            $file
            && \ivplugin_contentbank\main::can_use_content(
                (int) $file->itemid,
                (int) $this->get_courseid(),
                (int) $this->task->get_userid()
            )
        ) {
            return (int) $file->itemid;
        }

        // Interactions might use the same content bank content, so we don't want to restore it twice.
        $exist = $this->get_mappingid('cbcontent', $data->contentid);
        if ($exist) {
            return (int) $exist;
        }

        $samecourse = $oldcourseid == $this->get_courseid() && $this->task->is_samesite();
        $incoursecontext = (int) ($data->cbcontextid ?? 0) === (int) $this->task->get_info()->original_course_contextid;
        if (!$samecourse && isset($data->cbname) && $incoursecontext) {
            $cbdata = new stdClass();
            $cbdata->usercreated = $this->restore_content_author($data->cbusercreated);
            $cbdata->usermodified = $this->restore_content_author($data->cbusermodified);
            $cbdata->contextid = $coursecontextid;
            $cbdata->instanceid = $data->cbinstanceid;
            $cbdata->configdata = $data->cbconfigdata;
            $cbdata->contenttype = $data->cbcontenttype ?? 'contenttype_h5p';
            $cbdata->timecreated = time();
            $cbdata->timemodified = time();
            $cbdata->name = $data->cbname;
            $newcontentid = $DB->insert_record('contentbank_content', $cbdata);
            $this->set_mapping('cbcontent', $data->contentid, $newcontentid, true, $data->cbcontextid);

            // Note to older self, add_related_files means the process will go through the files.xml
            // in the backup file and restore the files that match the params provided.
            $this->add_related_files('contentbank', 'public', 'cbcontent', $data->cbcontextid);
            return (int) $newcontentid;
        }

        // Scope alone is not enough: the restoring user must also be allowed to use the item, or a restore
        // would hand them an item they could not pick in the editor.
        if (
            $this->task->is_samesite()
            && \ivplugin_contentbank\main::can_use_content(
                (int) $data->contentid,
                (int) $this->get_courseid(),
                (int) $this->task->get_userid()
            )
        ) {
            return (int) $data->contentid;
        }
        return null;
    }

    /**
     * The user to record as the author of a content bank item this restore creates.
     *
     * The same rule as core's own content bank restore (restore_contentbankcontent_structure_step):
     * a backup without user data maps no users, so on this site the original id stands and on
     * another the restoring user takes it, rather than an id of 0 that matches nobody.
     *
     * @param int|string|null $olduserid The author id recorded in the backup.
     * @return int
     */
    protected function restore_content_author($olduserid): int {
        $olduserid = (int) $olduserid;
        $userid = $olduserid ? $this->get_mappingid('user', $olduserid) : false;
        if ($userid) {
            return (int) $userid;
        }
        return $this->task->is_samesite() && $olduserid ? (int) $olduserid : (int) $this->task->get_userid();
    }

    /**
     * Store one learner's progress row, one per learner.
     *
     * A backup taken before (cmid, userid) was unique can hold two rows for a learner, and two users of a backup can be
     * the same user here. The row that shows more progress is the one kept, and the logs of both follow it.
     *
     * @param \stdClass $data The row, with this site's ids.
     * @return int The id of the learner's row.
     */
    private function store_progress(\stdClass $data): int {
        global $DB;
        $userid = (int) $data->userid;
        $progress = [(int) ($data->completionpercentage ?? 0), (float) ($data->xp ?? 0)];
        if (!isset($this->restoredprogress[$userid])) {
            $id = (int) $DB->insert_record('interactivevideo_completion', $data);
        } else {
            [$id, $stored] = $this->restoredprogress[$userid];
            if ($progress <= $stored) {
                return $id;
            }
            $data->id = $id;
            $DB->update_record('interactivevideo_completion', $data);
        }
        $this->restoredprogress[$userid] = [$id, $progress];
        return $id;
    }

    /**
     * Process a completion data restore
     *
     * @param array $data
     * @return void
     */
    protected function process_completiondata($data) {
        $data = (object)$data;
        $oldid = $data->id;
        $data->cmid = $this->get_new_parentid('interactivevideo');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if (!$data->userid) {
            // A user this restore could not map: nobody's progress, and a second one would be refused as a duplicate.
            return;
        }
        $data->completeditems = json_encode($this->restore_completed_items($data->completeditems));
        $data->completiondetails = json_encode($this->restore_completion_details($data->completiondetails));
        $newitemid = $this->store_progress($data);
        $this->set_mapping('completiondata', $oldid, $newitemid);
    }

    /**
     * Restore what the server measured of the video for one learner.
     *
     * The row is written as the backup's values allow and no further: ranges read again against the length and
     * capped, the allowance empty, the video's guid only when it is one. A learner the restore did not map, or one
     * who already has a row in the new activity, is skipped.
     *
     * @param array $data The backed-up summary.
     * @return void
     */
    protected function process_watchdata($data) {
        global $DB;
        $data = (object) $data;
        $recorder = \mod_interactivevideo\local\watch\recorder::class;
        $ranges = \mod_interactivevideo\local\watch\ranges::class;
        $userid = (int) $this->get_mappingid('user', $data->userid);
        $cmid = (int) $this->task->get_moduleid();
        $guid = strtolower((string) ($data->guid ?? ''));
        $length = is_numeric($data->length ?? null) ? (int) $data->length : 0;
        if ($userid <= 0 || $cmid <= 0 || $length <= 0 || !preg_match('/^[0-9a-f-]{36}$/D', $guid)) {
            return;
        }
        if ($DB->record_exists($recorder::SUMMARIES, ['cmid' => $cmid, 'userid' => $userid])) {
            return;
        }
        $union = $ranges::merge([], $ranges::from_json((string) ($data->ranges ?? ''), (float) $length), $recorder::MAX_INTERVALS);
        $now = time();
        $DB->insert_record($recorder::SUMMARIES, (object) [
            'userid' => $userid,
            'cmid' => $cmid,
            'guid' => $guid,
            'length' => $length,
            'ranges' => $ranges::to_json($union),
            'watched' => $ranges::length($union),
            'allowance' => 0,
            'allowanceat' => $now,
            'timecreated' => is_numeric($data->timecreated ?? null) ? (int) $data->timecreated : $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * The completed item ids of one completion row, mapped to the restored interactions.
     *
     * A column that is NULL or not a JSON list restores as an empty list rather than failing.
     *
     * @param string|null $json The completeditems column from the backup.
     * @return array The new item ids, as strings, as save_progress() stores them.
     */
    protected function restore_completed_items(?string $json): array {
        $olditems = json_decode((string) $json, true);
        $newitems = [];
        foreach (is_array($olditems) ? $olditems : [] as $olditemid) {
            $newitemid = is_scalar($olditemid) ? $this->get_mappingid('annotationitems', $olditemid) : false;
            if ($newitemid) {
                $newitems[] = strval($newitemid);
            }
        }
        return $newitems;
    }

    /**
     * The completion details of one completion row, each re-keyed to its restored interaction.
     *
     * A detail that does not decode, has no id, or names an interaction this restore did not bring is
     * left out. The two columns are not always in step: older rows can list an item as completed with
     * no detail for it, so a completed item without a detail is ordinary and must not abort the restore.
     *
     * @param string|null $json The completiondetails column from the backup.
     * @return array The details as JSON strings, the shape save_progress() stores.
     */
    protected function restore_completion_details(?string $json): array {
        $olddetails = json_decode((string) $json, true);
        $newdetails = [];
        foreach (is_array($olddetails) ? $olddetails : [] as $encoded) {
            $detail = is_string($encoded) ? json_decode($encoded) : null;
            if (!is_object($detail) || !isset($detail->id) || !is_scalar($detail->id)) {
                continue;
            }
            $newitemid = $this->get_mappingid('annotationitems', $detail->id);
            if (!$newitemid) {
                continue;
            }
            $detail->id = $newitemid;
            $newdetails[] = json_encode($detail);
        }
        return $newdetails;
    }

    /**
     * Process a log data restore
     *
     * @param mixed $data
     * @return void
     */
    protected function process_logdata($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->cmid = $this->get_new_parentid('interactivevideo');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if (!$data->userid) {
            // As their progress: what they wrote, stored for nobody with its files, is beyond any request to erase it.
            return;
        }
        $data->annotationid = $this->get_mappingid('annotationitems', $data->annotationid);
        $oldcompletionid = $data->completionid;
        $data->completionid = $this->get_mappingid('completiondata', $oldcompletionid);

        // Decode @@ANNOID=xxx@@ in text fields.
        $data->text1 = $data->text1 ? $this->decode_text($data->text1) : $data->text1;
        $data->text2 = $data->text2 ? $this->decode_text($data->text2) : $data->text2;
        $data->text3 = $data->text3 ? $this->decode_text($data->text3) : $data->text3;
        $newitemid = $DB->insert_record('interactivevideo_log', $data);
        $this->set_mapping('logdata', $oldid, $newitemid, true);
    }

    /**
     * Decodes the given text.
     *
     * A reference to something this restore did not bring (a user without user data, a log of another
     * activity) becomes 0, which names nothing, rather than an empty id the consumers cannot parse.
     *
     * @param string|null $text The text to be decoded.
     * @return string|null The decoded text; null stays null.
     */
    protected function decode_text($text) {
        // Backup XML may omit optional text fields: a NULL column stays NULL.
        if ($text === null) {
            return null;
        }
        // Annotation id.
        $search = '/@@ANNOID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return '@@ANNOID#' . (int) $this->get_mappingid('annotationitems', $matches[1]);
        }, $text);
        // Interactive video instance id.
        $search = '/@@INSTANCEID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return '@@INSTANCEID#' . (int) $this->get_mappingid('interactivevideo', $matches[1]);
        }, $text);
        // Course module id.
        $search = '/@@CMID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return '@@CMID#' . (int) $this->get_mappingid('course_module', $matches[1]);
        }, $text);
        // Course id.
        $search = '/@@COURSEID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return '@@COURSEID#' . (int) $this->get_mappingid('course', $matches[1]);
        }, $text);
        // User id.
        $search = '/@@UID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return '@@UID#' . (int) $this->get_mappingid('user', $matches[1]);
        }, $text);
        // Log id.
        $search = '/@@LOGID#([0-9]+)/';
        $text = preg_replace_callback($search, function ($matches) {
            return '@@LOGID#' . (int) $this->get_mappingid('logdata', $matches[1]);
        }, $text);

        return $text;
    }

    /**
     * Actions to be executed after the restore is completed
     */
    protected function after_execute() {
        global $DB;

        // Decode placeholders in annotation items (e.g. model viewer gotoInteraction refs).
        $interactivevideoid = $this->get_new_parentid('interactivevideo');
        $items = $DB->get_records('interactivevideo_items', ['annotationid' => $interactivevideoid]);
        foreach ($items as $item) {
            $item->content = $this->decode_text($item->content);
            $item->advanced = $this->decode_text($item->advanced);
            // Outcome links point at the outcomes of the source course; follow them to the
            // restored ones, dropping any that did not come across.
            $item->advanced = \mod_interactivevideo\local\outcome_mapping::remap_for_restore($item->advanced, function ($oldid) {
                return (int) $this->get_mappingid('outcome', $oldid);
            });
            $item->text1 = $this->decode_text($item->text1);
            $item->text2 = $this->decode_text($item->text2);
            $item->text3 = $this->decode_text($item->text3);
            $item->char1 = $this->decode_text($item->char1);
            $item->char2 = $this->decode_text($item->char2);
            $item->char3 = $this->decode_text($item->char3);

            $DB->update_record('interactivevideo_items', $item);
        }

        // Add interactivevideo related files, no need to match by itemname (just internally handled context).
        $this->add_related_files('mod_interactivevideo', 'intro', null);
        $this->add_related_files('mod_interactivevideo', 'endscreentext', null);
        $this->add_related_files('mod_interactivevideo', 'video', null);
        $this->add_related_files('mod_interactivevideo', 'posterimage', null);
        $this->add_related_files('mod_interactivevideo', 'content', 'annotationitems');
        $this->add_related_files('mod_interactivevideo', 'itext1', 'annotationitems');
        $this->add_related_files('mod_interactivevideo', 'itext2', 'annotationitems');
        $this->add_related_files('mod_interactivevideo', 'itext3', 'annotationitems');
        $this->add_related_files('mod_interactivevideo', 'text1', 'logdata');
        $this->add_related_files('mod_interactivevideo', 'text2', 'logdata');
        $this->add_related_files('mod_interactivevideo', 'text3', 'logdata');
        $this->add_related_files('mod_interactivevideo', 'attachments', 'logdata');
    }
}
