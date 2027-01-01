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

namespace ivplugin_contentbank;

use core_contentbank\contentbank;

/**
 * Class main
 *
 * @package    ivplugin_contentbank
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class main extends \ivplugin_richtext\main {
    /**
     * Get the property.
     */
    public function get_property() {
        return [
            'name' => 'contentbank',
            'title' => get_string('contentbankcontent', 'ivplugin_contentbank'),
            'icon' => 'bi bi-archive',
            'amdmodule' => 'ivplugin_contentbank/main',
            'class' => 'ivplugin_contentbank\\main',
            'form' => 'ivplugin_contentbank\\form',
            'hascompletion' => true,
            'hastimestamp' => true,
            'hasreport' => true,
            'description' => get_string('contentbankdescription', 'ivplugin_contentbank'),
            'author' => 'tsmakara',
            'tutorial' => get_string('tutorialurl', 'ivplugin_contentbank'),
            'preloadstrings' => false,
            'flexbook' => true,
            'fbdescription' => get_string('contentbankdescription', 'ivplugin_contentbank'),
            'fbamdmodule' => 'ivplugin_contentbank/fbmain',
            'fbform' => 'ivplugin_contentbank\\fbform',
            'component' => 'ivplugin_contentbank',
            'dndextensions' => ['h5p'],
        ];
    }

    /**
     * Flexbook DND / programmatic creation fields merged from flexbook_defaults.
     *
     * @return string[]
     */
    public function get_dnd_default_fields(): array {
        return array_merge(parent::get_dnd_default_fields(), ['char1']);
    }

    /**
     * Whether the course has saved defaults for contentbank interactions.
     *
     * @param int $courseid
     * @return bool
     */
    protected function has_course_defaults(int $courseid): bool {
        global $DB;
        if ($courseid <= 0 || !$DB->get_manager()->table_exists('flexbook_defaults')) {
            return false;
        }
        return $DB->record_exists('flexbook_defaults', [
            'courseid' => $courseid,
            'type' => 'contentbank',
        ]);
    }

    /**
     * Apply completion and advanced defaults after DND merge.
     *
     * @param \stdClass $data
     * @return void
     */
    protected function apply_creation_defaults(\stdClass $data): void {
        $courseid = (int) ($data->courseid ?? 0);
        if (!$this->has_course_defaults($courseid)) {
            $data->completiontracking = 'complete';
            $data->hascompletion = 1;
        } else if (
            !empty($data->completiontracking)
            && $data->completiontracking !== 'none'
            && empty($data->hascompletion)
        ) {
            $data->hascompletion = 1;
        }

        if (empty($data->advanced)) {
            $advanced = $this->flexbook_advanced();
            $advanced['savecurrentstate'] = 0;
            $data->advanced = json_encode($advanced);
            return;
        }

        $advanced = json_decode($data->advanced, true);
        if (!is_array($advanced)) {
            $advanced = $this->flexbook_advanced();
        }
        if (!array_key_exists('savecurrentstate', $advanced)) {
            $advanced['savecurrentstate'] = 0;
        }
        $data->advanced = json_encode($advanced);
    }

    /**
     * Get the content.
     * @param array $arg
     * @return string
     */
    public function get_content($arg) {
        global $CFG;

        $id = $arg["contentid"];
        $contextid = $arg["contextid"];

        /* The pass/fail feedback rides along, already formatted. The player used to ask for it in a
           request of its own the moment the learner answered, which is a whole Moodle bootstrap for a
           string that was decided when the interaction was authored.

           Concatenated out here rather than inside get_contentbank_content(), because that method
           runs str_replace('component', …) over everything it returns and would rewrite the carrier
           along with the H5P markup. And gated on the plugin, because mod_flexbook's own fragment
           resolves this same class and its player never reads the carrier. */
        $carrier = '';
        if (($arg['plugin'] ?? 'interactivevideo') === 'interactivevideo') {
            require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
            $feedback = \interactivevideo_util::format_passfail_feedback($arg['text1'] ?? '', $contextid);
            if ($feedback['onpassing'] !== '' || $feedback['onfailed'] !== '') {
                $carrier = '<div class="iv-passfail-source d-none">'
                    . '<div data-passfail="onpassing">' . $feedback['onpassing'] . '</div>'
                    . '<div data-passfail="onfailed">' . $feedback['onfailed'] . '</div>'
                    . '</div>';
            }
        }

        return '<div class="h5p-player-wrapper p-3 w-100 h-100 overflow-visible">'
            . $this->get_contentbank_content($id, $contextid) . '</div>' . $carrier;
    }

    /**
     * Resolve a content bank item and the context it actually lives in.
     *
     * The endpoints here take the item id and the context as two independent parameters, and core's
     * get_content_from_id() resolves an item by primary key with no context predicate at all. So a
     * capability proven against the context the caller named said nothing about the item they then
     * read: any content bank on the site answered, including the system and category ones.
     *
     * Deriving the context from the record is the first half of the shape core uses for the same
     * object in contentbank/view.php; require_view_access() below is the second. They are separate
     * so that a web service can put validate_context() between them, which is the order the plugin's
     * other endpoints follow.
     *
     * New methods rather than a guard inside get_contentbank_content(): that one is also the learner
     * playback path, where the context it is passed is the interactive video's module context rather
     * than the item's, and content types outside this repository call it.
     *
     * @param int $id The contentbank_content id.
     * @return array [\core_contentbank\content $content, \context $context] The item and its own context.
     */
    public static function get_item_context($id) {
        $cb = new contentbank();
        $content = $cb->get_content_from_id($id);
        return [$content, \context::instance_by_id((int) $content->get_contextid(), MUST_EXIST)];
    }

    /**
     * Require that the caller may view one content bank item.
     *
     * is_view_allowed() hides an unlisted item from everyone but its author and holders of
     * moodle/contentbank:viewunlistedcontent. Core's search_contents(), behind the getitems endpoint,
     * applies it; get_content_from_id() does not. The preview serves the authoring form only (learners render an
     * item through the activity's getcontent fragment), so the capability is asked as staff:
     * {@see \mod_interactivevideo\local\coursestaff::require_staff()}.
     *
     * @param \core_contentbank\content $content The item, as returned by get_item_context().
     * @return void
     * @throws \moodle_exception When the item exists but may not be viewed.
     */
    public static function require_view_access($content) {
        \mod_interactivevideo\local\coursestaff::require_staff(
            \context::instance_by_id((int) $content->get_contextid()),
            'moodle/contentbank:access'
        );
        if (!$content->is_view_allowed()) {
            throw new \moodle_exception('notavailable', 'core_contentbank');
        }
    }

    /**
     * Whether a content bank item lives where an interaction in a course may use it.
     *
     * The rule core's content bank follows for what a course can reach: the course's own bank or a
     * bank above it, the category's or the site's. An item of another course, or of a category the
     * course is not in, is never one, whatever its id says.
     *
     * @param int $contentid The contentbank_content id.
     * @param int $courseid The course the interaction belongs to.
     * @return bool False as well when either does not exist.
     */
    public static function content_in_course_scope(int $contentid, int $courseid): bool {
        global $DB;
        $contextid = $DB->get_field('contentbank_content', 'contextid', ['id' => $contentid]);
        $coursecontext = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$contextid || !$coursecontext) {
            return false;
        }
        $reachable = array_map('intval', array_merge([$coursecontext->id], $coursecontext->get_parent_context_ids()));
        return in_array((int) $contextid, $reachable, true);
    }

    /**
     * Whether the current user may point an interaction in a course at a content bank item.
     *
     * content_in_course_scope() plus the two checks core's contentbank/view.php makes before it shows
     * the item to this user: moodle/contentbank:access in the item's own context, and
     * is_view_allowed(), which hides an unlisted item from everyone but its author.
     *
     * @param int $contentid The contentbank_content id.
     * @param int $courseid The course the interaction belongs to.
     * @param int|null $userid The user whose capability is checked, the current user when null. Only the
     *     capability follows it: core's is_view_allowed() reads the current user, which is the restoring
     *     user in a restore (the async restore task runs as that user).
     * @return bool
     */
    public static function can_use_content(int $contentid, int $courseid, ?int $userid = null): bool {
        if (!self::content_in_course_scope($contentid, $courseid)) {
            return false;
        }
        [$content, $context] = self::get_item_context($contentid);
        return has_capability('moodle/contentbank:access', $context, $userid) && $content->is_view_allowed();
    }

    /**
     * Whether the current user may add this file to the course's content bank.
     *
     * Core's create_content_from_file() never checks moodle/contentbank:access, and when no content
     * type the user may upload takes the file's extension it fails on an empty class name rather
     * than refusing. Checking both here refuses before an item exists, which the use check in
     * create_instance() cannot undo.
     *
     * @param contentbank $cb The content bank.
     * @param \context $context The course context the item would be created in.
     * @param \stored_file $file The uploaded file.
     * @return bool
     */
    public static function may_create_from_file(contentbank $cb, \context $context, \stored_file $file): bool {
        return self::may_create_from_filename($cb, $context, $file->get_filename());
    }

    /**
     * Whether the current user may add a file of this name to the course's content bank.
     *
     * The extension alone chooses the content type, so a caller that renames the file before creating the
     * item asks with the name it will create under ({@see self::may_create_from_file()}).
     *
     * @param contentbank $cb The content bank.
     * @param \context $context The course context the item would be created in.
     * @param string $filename The name the item will be created from.
     * @return bool
     */
    public static function may_create_from_filename(contentbank $cb, \context $context, string $filename): bool {
        if (!has_capability('moodle/contentbank:access', $context)) {
            return false;
        }
        $plugin = $cb->get_extension_supporter($cb->get_extension($filename), $context);
        if ($plugin === null) {
            return false;
        }
        $classname = '\\contenttype_' . $plugin . '\\contenttype';
        return (new $classname($context))->can_upload();
    }

    /**
     * Get content from content bank item.
     *
     * @param int $id
     * @param int $contextid
     * @return string
     */
    public static function get_contentbank_content($id, $contextid) {
        global $PAGE;
        $context = \context::instance_by_id($contextid);
        $PAGE->set_context($context);
        $cb = new contentbank();
        $content = $cb->get_content_from_id($id);
        $type = $content->get_content_type_instance();
        $contenthtml = $type->get_view_content($content);
        // Replace &component with the current component.
        $contenthtml = str_replace('component', 'component=mod_interactivevideo', $contenthtml);
        return $contenthtml;
    }

    /**
     * Get all contents from contentbank.
     *
     * @param int $contextid
     * @return array
     */
    public static function get_contentbank_contents($contextid) {
        global $PAGE;
        $context = \context::instance_by_id($contextid);
        $PAGE->set_context($context);
        $cb = new contentbank();
        $foldercontents = $cb->search_contents('', $contextid);
        $contents = [];
        foreach ($foldercontents as $foldercontent) {
            $contenttype = $foldercontent->get_content_type_instance();
            $contents[] = [
                "id" => $foldercontent->get_id(),
                "name" => $foldercontent->get_name(),
                'icon' => $contenttype->get_icon($foldercontent),
                'type' => $contenttype->get_contenttype_name(),
            ];
        }
        // Sort contents by name.
        usort($contents, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        return $contents;
    }

    /**
     * Copies interactive video data from one course module to another.
     *
     * @param int $fromcourse The ID of the source course.
     * @param int $tocourse The ID of the destination course.
     * @param int $fromcm The ID of the source course module.
     * @param int $tocm The ID of the destination course module.
     * @param mixed $annotation Additional annotation or metadata for the copy process.
     * @param int $oldcontextid The ID of the old context.
     * @return mixed
     */
    public function copy($fromcourse, $tocourse, $fromcm, $tocm, $annotation, $oldcontextid) {
        global $DB, $CFG;
        $newcoursecontext = \context_course::instance($tocourse);
        $annotation = parent::copy($fromcourse, $tocourse, $fromcm, $tocm, $annotation, $oldcontextid);
        if ($fromcourse == $tocourse) {
            return $annotation;
        }
        // Copy content bank item to the destination course using contentid from annotation.
        $copied = false;
        try {
            $record = $DB->get_record('contentbank_content', ['id' => $annotation->contentid], '*', MUST_EXIST);
            $cb = new contentbank();
            $content = $cb->get_content_from_id($record->id);
            $contenttype = $content->get_content_type_instance();
            $context = \context::instance_by_id($record->contextid, MUST_EXIST);
            // The copy is created in the destination course's bank, which can_copy() never looks at.
            $destinationclass = get_class($contenttype);
            $destination = new $destinationclass($newcoursecontext);
            // Check capability.
            if ($contenttype->can_copy($content) && $destination->can_upload()) {
                // This content can be copied.
                $crecord = $content->get_content();
                unset($crecord->id);
                $crecord->contextid = $newcoursecontext->id; // Change the context to the destination course.

                if ($content = $contenttype->create_content($crecord)) {
                    $handler = \core_contentbank\customfield\content_handler::create();
                    $handler->instance_form_before_set_data($record);
                    $record->id = $content->get_id();
                    $handler->instance_form_save($record);

                    $fs = get_file_storage();
                    $files = $fs->get_area_files($context->id, 'contentbank', 'public', $annotation->contentid, 'itemid, filepath,
                        filename', false);
                    if (!empty($files)) {
                        $file = reset($files);
                        $content->import_file($file);
                    }
                    $id = $content->get_id();
                    $annotation->contentid = $id;

                    // Update the annotation with the new contentid.
                    $DB->update_record('interactivevideo_items', $annotation);
                    // The interactivevideo_util class lives in locallib.php and is not autoloaded.
                    require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
                    \interactivevideo_util::invalidate_items_cache($annotation->annotationid);

                    // Change the context of the content.
                    $content->set_contextid($newcoursecontext->id);
                    $copied = true;
                } else {
                    $warnings[] = [
                        'item' => $annotation->contentid,
                        'warningcode' => 'contentnotcopied',
                        'message' => get_string('contentnotcopied', 'core_contentbank'),
                    ];
                }
            } else {
                // The user has no permission to manage this content.
                $warnings[] = [
                    'item' => $annotation->contentid,
                    'warningcode' => 'nopermissiontomanage',
                    'message' => get_string('nopermissiontocopy', 'core_contentbank'),
                ];
            }
        } catch (\moodle_exception $e) {
            // The content or the context don't exist.
            $warnings[] = [
                'item' => $annotation->contentid,
                'warningcode' => 'exception',
                'message' => $e->getMessage(),
            ];
        }
        if (!$copied) {
            // The inserted row still names the source course's item, which the destination may not use.
            $annotation->contentid = null;
            $DB->set_field('interactivevideo_items', 'contentid', null, ['id' => $annotation->id]);
            require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
            \interactivevideo_util::invalidate_items_cache($annotation->annotationid);
        }
        return $annotation;
    }

    /**
     * Create a new interaction instance.
     *
     * @param array $data The data for the new instance.
     * @return \stdClass The newly created interaction record.
     */
    public function create_instance($data) {
        global $CFG, $DB, $USER;
        // The interactivevideo_util class lives in locallib.php and is not autoloaded. Nothing in
        // this class guarantees another method has required it first when this is called directly.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $draftitemid = isset($data['draftitemid']) ? (int) $data['draftitemid'] : 0;
        unset($data['draftitemid']);

        if ($draftitemid > 0) {
            $fs = get_file_storage();
            $usercontext = \context_user::instance($USER->id);
            $files = $fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'itemid, filepath, filename', false);
            if (!empty($files)) {
                $file = reset($files);
                $coursecontext = \context_course::instance($data['courseid']);

                // Import file to content bank.
                $cb = new contentbank();
                // Checked before the item exists: the final check below cannot undo a created item.
                if (!self::may_create_from_file($cb, $coursecontext, $file)) {
                    throw new \moodle_exception('invalidcontentid', 'ivplugin_contentbank');
                }
                $content = $cb->create_content_from_file($coursecontext, $USER->id, $file);
                if ($content) {
                    $contentid = $content->get_id();
                    $data['contentid'] = $contentid;
                    $data['content'] = json_encode(['contentid' => $contentid]);
                }
            }
        }

        $data = (object) $data;

        $this->apply_creation_defaults($data);

        // Final check: the item must exist, belong to a bank this course can reach, and be one this user may use.
        if (empty($data->contentid) || !self::can_use_content((int) $data->contentid, (int) $data->courseid)) {
            throw new \moodle_exception('invalidcontentid', 'ivplugin_contentbank');
        }

        // Detect if we are in mod_flexbook or mod_interactivevideo.
        $table = 'flexbook_items';
        if (!$DB->get_manager()->table_exists($table)) {
            $table = 'interactivevideo_items';
        }

        $data->id = $DB->insert_record($table, $data);

        if ($table === 'flexbook_items') {
            return \mod_flexbook\util::get_item($data->id, $data->contextid);
        } else {
            return \interactivevideo_util::get_item($data->id, $data->contextid);
        }
    }
}
