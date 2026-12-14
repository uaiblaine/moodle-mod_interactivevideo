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
     * The form used to authorise against a contextid the caller sent and then insert rows under an
     * annotationid the caller also sent, so an editing teacher could plant interactions — with their
     * own HTML, their own completion and their own xp — inside any activity on the site, and create
     * a content bank item in any course. The course module id is now the only value carrying
     * authority; the instance, the course and the file areas are derived from it.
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
        require_capability('mod/interactivevideo:edit', $this->get_context_for_dynamic_submission());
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
        global $CFG, $USER, $DB;
        $fromform = $this->get_data();
        $prevent = explode(',', $fromform->prevent);
        $usercontextid = \context_user::instance($USER->id)->id;

        // The activity these rows belong to, the course the content bank item lands in and the
        // context the files are unpacked into all come from the course module that was authorised.
        $cm = $this->get_target_cm();
        $contextid = $this->get_context_for_dynamic_submission()->id;
        $coursecontext = \context_course::instance($cm->course);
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

        $file = reset($files);
        if ($file) {
            // Unpack the file.
            $packer = get_file_packer('application/zip');
            $file->extract_to_storage(
                $packer,
                $contextid,
                'mod_interactivevideo',
                'unpacked',
                $cm->id,
                '/'
            );
        }

        // Get the annotations.json file.
        $annotationfile = $fs->get_file(
            $contextid,
            'mod_interactivevideo',
            'unpacked',
            $cm->id,
            '/',
            'annotations.json'
        );

        $cleaned = str_replace('&lt;', '<', $annotationfile->get_content());
        $cleaned = str_replace('&gt;', '>', $cleaned);
        $annotations = json_decode($cleaned);
        $newannotations = [];
        // Interactions left out, by reason, so the editor can say what was not imported.
        $skipped = ['single' => [], 'unavailable' => []];
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        // Add each annotation to the database.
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
                $uploadedfile = $fs->get_file(
                    $contextid,
                    'mod_interactivevideo',
                    'unpacked',
                    $cm->id,
                    '/',
                    $file->formattedfilename
                );

                if ($uploadedfile) {
                    // Move the file to the correct location.
                    $fs->create_file_from_storedfile(
                        [
                            'contextid' => $contextid,
                            'component' => 'mod_interactivevideo',
                            'filearea' => isset($file->area) ? $file->area : 'content',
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
            if ($annotation->type == 'contentbank') {
                $contentbank = new contentbank();
                $contentbankfile = $fs->get_file(
                    $contextid,
                    'mod_interactivevideo',
                    'unpacked',
                    $cm->id,
                    '/',
                    $file->formattedfilename
                );

                if ($contentbankfile) {
                    // Rename the file.
                    $contentbankfile->rename($contentbankfile->get_filepath(), $file->filename);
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
        $fs->delete_area_files($contextid, 'mod_interactivevideo', 'unpacked', $cm->id);
        $fromform->new = $newannotations;
        $fromform->skipped = $skipped;
        $fromform->annotations = $annotations;

        return $fromform;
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
