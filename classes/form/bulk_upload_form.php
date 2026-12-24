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

namespace mod_interactivevideo\form;

use moodle_url;
use core_contentbank\contentbank;

/**
 * Class bulk_upload_form
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bulk_upload_form extends \core_form\dynamic_form {
    /** @var \stdClass|null Memoised course module the interactions are imported into. */
    protected $targetcm = null;

    /** @var \context_module|null Memoised module context of that course module. */
    protected $targetcontext = null;

    /**
     * Resolve the interactive video this import writes into, from its own course module id.
     *
     * The posted course module id is the only value carrying authority: the instance, the course,
     * the content bank's course and the file areas are derived from it, never from the contextid,
     * annotationid or courseid the browser also posts back.
     *
     * @return \stdClass The course module record.
     */
    protected function get_target_cm(): \stdClass {
        global $CFG;
        if ($this->targetcm === null) {
            // The interactivevideo_util class lives in locallib.php and is not autoloaded.
            require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
            $cmid = $this->optional_param('id', 0, PARAM_INT);
            [$this->targetcm, $this->targetcontext] = \interactivevideo_util::resolve_cm_context($cmid);
        }
        return $this->targetcm;
    }

    /**
     * Returns form context
     *
     * Derived from the course module being imported into, never from a contextid in the request.
     *
     * @return \context
     */
    protected function get_context_for_dynamic_submission(): \context {
        $this->get_target_cm();
        return $this->targetcontext;
    }

    /**
     * Checks access for dynamic submission
     */
    protected function check_access_for_dynamic_submission(): void {
        \mod_interactivevideo\local\coursestaff::require_staff(
            $this->get_context_for_dynamic_submission(),
            'mod/interactivevideo:edit'
        );
    }

    /**
     * Submitted data, tied to the activity the capability was checked against.
     *
     * The ids are hidden fields; here id is the course module id. They are replaced so that
     * the imported interactions can only land in this activity.
     *
     * @return \stdClass|null
     */
    public function get_data() {
        global $CFG;
        $data = parent::get_data();
        if (!$data) {
            return $data;
        }
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $context = $this->get_context_for_dynamic_submission();
        $cm = \interactivevideo_util::get_context_cm($context);
        $data->contextid = $context->id;
        $data->id = $cm->id;
        $data->courseid = $cm->course;
        $data->annotationid = $cm->instance;
        return $data;
    }

    /**
     * Sets data for dynamic submission
     */
    public function set_data_for_dynamic_submission(): void {
        $cm = $this->get_target_cm();
        $data = new \stdClass();
        $data->id = (int) $cm->id;
        $data->contextid = $this->get_context_for_dynamic_submission()->id;
        $data->courseid = (int) $cm->course;
        $data->annotations = $this->optional_param('annotations', null, PARAM_INT);
        $data->annotationid = (int) $cm->instance;
        $data->prevent = $this->optional_param('prevent', null, PARAM_TEXT);
        $this->set_data($data);
    }

    /**
     * Process dynamic submission
     *
     * @return \stdClass
     */
    public function process_dynamic_submission() {
        global $USER;
        $fromform = $this->get_data();
        $prevent = explode(',', $fromform->prevent);
        $usercontextid = \context_user::instance($USER->id)->id;

        // Get the uploaded file and extract the content.
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            $usercontextid,
            'user',
            'draft',
            $fromform->annotations,
            'id',
            false
        );

        /* Into a draft item of this import's own: two imports into one activity at the same time must not read or
           delete each other's files. */
        $unpackedid = file_get_unused_draft_itemid();
        try {
            $file = reset($files);
            if ($file) {
                // Unpack the file, once its own directory says it is a size worth unpacking.
                $packer = get_file_packer('application/zip');
                $this->require_package_within_limits($file, $packer);
                $file->extract_to_storage($packer, $usercontextid, 'user', 'draft', $unpackedid, '/', $USER->id);
            }
            $annotationfile = $fs->get_file($usercontextid, 'user', 'draft', $unpackedid, '/', 'annotations.json');
            return $this->import_unpacked($fromform, $annotationfile, $prevent, $unpackedid);
        } finally {
            $fs->delete_area_files($usercontextid, 'user', 'draft', $unpackedid);
        }
    }

    /**
     * The most a package may hold: entries, and bytes once unpacked.
     *
     * @return int[] The entry limit, then the byte limit.
     */
    protected function package_limits(): array {
        return [500, 500 * 1024 * 1024];
    }

    /**
     * Refuse a package whose directory lists more entries, or more uncompressed bytes, than an import needs.
     *
     * The directory is read without unpacking anything, so a package built to fill the file area is refused
     * before the first byte is written.
     *
     * @param \stored_file $file The uploaded package.
     * @param \file_packer $packer The packer that would unpack it.
     * @return void
     * @throws \moodle_exception importnotapackage when the directory cannot be read (a corrupt or unlistable file);
     *     importpackagetoolarge when the package is over either limit.
     */
    protected function require_package_within_limits(\stored_file $file, \file_packer $packer): void {
        [$maxentries, $maxbytes] = $this->package_limits();
        $entries = $file->list_files($packer);
        if (!is_array($entries)) {
            // Nothing is known about what unpacking would write, so nothing is unpacked.
            throw new \moodle_exception('importnotapackage', 'mod_interactivevideo');
        }
        $count = 0;
        $bytes = 0;
        foreach ($entries as $entry) {
            $count++;
            $bytes += (int) ($entry->size ?? 0);
            if ($count > $maxentries || $bytes > $maxbytes) {
                throw new \moodle_exception('importpackagetoolarge', 'mod_interactivevideo', '', (object) [
                    'files' => $maxentries,
                    'size' => display_size($maxbytes),
                ]);
            }
        }
    }

    /**
     * The interactions of a package's annotations.json.
     *
     * Older packages hold what the editor posted with every < and > written as an entity, which cannot be told from
     * the ones the author wrote, so all of them are undone. Since version 2 (amd/src/package_rows.js) a row says so
     * and is read as written. An older package is told by what it cannot hold too: a < or >.
     *
     * @param string $json The file's content.
     * @return mixed The decoded rows, null when it is not JSON.
     */
    private static function decode_annotations(string $json) {
        $rows = json_decode($json);
        $first = is_array($rows) ? reset($rows) : null;
        if (is_object($first) && (int) ($first->packversion ?? 1) < 2 && strpbrk($json, '<>') === false) {
            $rows = json_decode(str_replace(['&lt;', '&gt;'], ['<', '>'], $json));
        }
        return $rows;
    }

    /**
     * Insert the interactions of an unpacked package, with their files and content bank items.
     *
     * @param \stdClass $fromform The submitted data.
     * @param \stored_file|false $annotationfile The package's annotations.json.
     * @param array $prevent Content types the editor asked to leave out.
     * @param int $unpackedid The user's draft item the package was unpacked into.
     * @return \stdClass The submitted data, with the new rows in new and the package's in annotations.
     * @throws \moodle_exception importnotapackage without a readable annotations.json; importmissingfile when a content
     *     bank interaction names a packed file the package does not hold; nopermissions when the package carries a
     *     content bank item this user may not add to the course.
     */
    protected function import_unpacked(\stdClass $fromform, $annotationfile, array $prevent, int $unpackedid): \stdClass {
        global $CFG, $USER, $DB;
        // The activity these rows belong to and the course a content bank item lands in come from the course module
        // that was authorised.
        $cm = $this->get_target_cm();
        $contextid = $this->get_context_for_dynamic_submission()->id;
        $coursecontext = \context_course::instance($cm->course);
        $usercontextid = \context_user::instance($USER->id)->id;
        $fs = get_file_storage();

        $annotations = $annotationfile ? self::decode_annotations($annotationfile->get_content()) : null;
        if (!is_array($annotations)) {
            throw new \moodle_exception('importnotapackage', 'mod_interactivevideo');
        }
        $newannotations = [];
        // Interactions left out, by reason, so the editor can say what was not imported.
        $skipped = ['single' => [], 'unavailable' => []];
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $contentbank = new contentbank();
        /* Refused before any row is written: mod/interactivevideo:edit does not let a user add to the content bank.
           Only an annotation the write loop below would create is judged: one it skips (a type the editor left out,
           or one this site may not use) never reaches the content bank, so it cannot refuse the package. */
        foreach ($annotations as $annotation) {
            if (
                ($annotation->type ?? '') !== 'contentbank'
                || empty($annotation->files)
                || in_array($annotation->type, $prevent)
                || !\interactivevideo_util::type_is_usable($annotation->type)
            ) {
                continue;
            }
            $packed = end($annotation->files);
            $packedfile = $fs->get_file(
                $usercontextid,
                'user',
                'draft',
                $unpackedid,
                '/',
                (string) ($packed->formattedfilename ?? '')
            );
            /* A packed file missing now is refused rather than its check skipped, so no item is created below
               under a name nobody judged here. */
            if (!$packedfile) {
                throw new \moodle_exception('importmissingfile', 'mod_interactivevideo');
            }
            // The item is created after a rename to the package's filename, whose extension picks the content type.
            self::require_may_create_from_filename($contentbank, $coursecontext, (string) ($packed->filename ?? ''));
        }
        /* Add each annotation to the database. The database rows of a failed import (interactions and content bank
           items) are rolled back; the files already copied into the activity's areas and those the content bank
           stored stay, as files are not transactional. */
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($annotations as $annotation) {
                if (in_array($annotation->type, $prevent)) {
                    // The activity already has the one interaction of this type it may have.
                    $skipped['single'][] = format_string($annotation->title ?? $annotation->type);
                    continue;
                }
                // The archive names its own types, so a bundle can carry interactions of a content
                // type this site may not use. Skip those rather than failing the whole import.
                if (!\interactivevideo_util::type_is_usable($annotation->type)) {
                    $skipped['unavailable'][] = format_string($annotation->title ?? $annotation->type);
                    continue;
                }
                $newannotation = $annotation;
                $newannotation->id = null;
                $newannotation->contextid = $contextid;
                $newannotation->timecreated = time();
                $newannotation->timemodified = time();
                $newannotation->cmid = (int) $cm->id;
                $newannotation->annotationid = (int) $cm->instance;
                $newannotation->courseid = (int) $cm->course;
                $advanced = $annotation->advanced ?? null;
                $newannotation->advanced = \mod_interactivevideo\local\outcome_mapping::restrict_to_course(
                    is_scalar($advanced) ? (string) $advanced : null,
                    (int) $cm->course
                );
                // The package names its own item, which may live in another course; only a bundled file re-creates one.
                if (
                    $annotation->type === 'contentbank'
                    && !\ivplugin_contentbank\main::can_use_content((int) ($annotation->contentid ?? 0), (int) $cm->course)
                ) {
                    $newannotation->contentid = null;
                }
                /* The pre-pass judged this name already, so this is a guard for a package that changed under it; made before
                   this annotation's first write, so it leaves no row of its own behind. */
                if ($annotation->type === 'contentbank' && !empty($annotation->files)) {
                    $packed = end($annotation->files);
                    self::require_may_create_from_filename($contentbank, $coursecontext, (string) ($packed->filename ?? ''));
                }
                $newannotation->id = $DB->insert_record('interactivevideo_items', $newannotation, true, true);
                \interactivevideo_util::invalidate_items_cache($newannotation->annotationid);

                // Now move the file to the correct location.
                $files = $annotation->files;
                if (empty($files)) {
                    $newannotations[] = $newannotation;
                    unset($newannotation->files);
                    continue;
                }
                // Get the files for this annotation.
                foreach ($files as $file) {
                    // The package names the area, and only an interaction's own areas may be written from it.
                    $filearea = isset($file->area) ? $file->area : 'content';
                    if (!in_array($filearea, ['content', 'itext1', 'itext2', 'itext3', 'asset'], true)) {
                        continue;
                    }
                    $uploadedfile = $fs->get_file(
                        $usercontextid,
                        'user',
                        'draft',
                        $unpackedid,
                        '/',
                        $file->formattedfilename
                    );

                    if ($uploadedfile) {
                        // Move the file to the correct location.
                        $fs->create_file_from_storedfile(
                            [
                                'contextid' => $contextid,
                                'component' => 'mod_interactivevideo',
                                'filearea' => $filearea,
                                'itemid' => $newannotation->id,
                                'filepath' => '/',
                                'filename' => $file->filename,
                            ],
                            $uploadedfile
                        );
                    } else {
                        $newannotation->nofile = true;
                    }
                }

                // Handle contentbank items.
                if ($annotation->type === 'contentbank') {
                    $contentbankfile = $fs->get_file(
                        $usercontextid,
                        'user',
                        'draft',
                        $unpackedid,
                        '/',
                        $file->formattedfilename
                    );

                    if ($contentbankfile) {
                        /* Into a folder of this interaction's own: two items of one package may share a file name,
                           and a second rename to the same path in the unpacked files would fail the import. */
                        $contentbankfile->rename('/' . $newannotation->id . '/', $file->filename);
                        $content = $contentbank->create_content_from_file($coursecontext, $USER->id, $contentbankfile);
                        if ($content) {
                            $newannotation->contentid = $content->get_id();
                            $DB->update_record('interactivevideo_items', $newannotation);
                            \interactivevideo_util::invalidate_items_cache($newannotation->annotationid);
                        } else {
                            // Handle error.
                            throw new \moodle_exception('errorcreatingcontent', 'mod_interactivevideo');
                        }
                    }
                }
                unset($newannotation->files);
                $newannotations[] = $newannotation;
            }
        } catch (\Throwable $e) {
            \interactivevideo_util::invalidate_items_cache((int) $cm->instance);
            $transaction->rollback($e);
        }
        $transaction->allow_commit();
        // Another request reads the table without these rows until the commit, and caches what it read.
        \interactivevideo_util::invalidate_items_cache((int) $cm->instance);
        $fromform->new = $newannotations;
        $fromform->skipped = $skipped;
        $fromform->annotations = $annotations;

        return $fromform;
    }

    /**
     * Refuse a content bank item this user may not create in the course under the given file name.
     *
     * @param contentbank $contentbank The content bank.
     * @param \context_course $coursecontext The course the item would land in.
     * @param string $filename The name the item would be created under; its extension picks the content type.
     * @return void
     * @throws \required_capability_exception nopermissions when no content type this user may upload takes the name.
     */
    private static function require_may_create_from_filename(
        contentbank $contentbank,
        \context_course $coursecontext,
        string $filename
    ): void {
        if (!\ivplugin_contentbank\main::may_create_from_filename($contentbank, $coursecontext, $filename)) {
            throw new \required_capability_exception($coursecontext, 'moodle/contentbank:upload', 'nopermissions', '');
        }
    }

    /**
     * Defines form elements
     */
    public function definition() {
        $mform = &$this->_form;

        $mform->addElement('hidden', 'contextid', null);
        $mform->setType('contextid', PARAM_INT);

        $mform->addElement('hidden', 'id', null);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('hidden', 'courseid', null);
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('hidden', 'annotationid', null);
        $mform->setType('annotationid', PARAM_INT);

        $mform->addElement('hidden', 'prevent', null);
        $mform->setType('prevent', PARAM_TEXT);

        $mform->addElement('filemanager', 'annotations', '', '', $this->get_options());
        $mform->addRule('annotations', null, 'required');

        $this->set_display_vertical();
    }

    /**
     * Get filemanager options
     *
     * @return array
     */
    protected function get_options() {
        global $PAGE;
        $filemanageroptions = [
            'maxbytes'       => $PAGE->course->maxbytes,
            'subdirs'        => 0,
            'maxfiles'       => 1,
            'accepted_types' => ['.ivz'],
        ];
        return $filemanageroptions;
    }

    /**
     * Validation
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = [];
        return $errors;
    }

    /**
     * Get page url for dynamic submission
     *
     * @return \moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): \moodle_url {
        return new \moodle_url('/mod/interactivevideo/interactions.php', [
            'id' => $this->optional_param('id', null, PARAM_INT),
        ]);
    }
}
