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

namespace mod_interactivevideo;

/**
 * Class fbform
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fbform extends \mod_flexbook\form\base_form {
    /**
     * Sets data for dynamic submission
     * @return void
     */
    public function set_data_for_dynamic_submission(): void {
        $data = $this->set_data_default();
        // Load the file in the draft area. mod_interactive, content.
        $draftitemid = file_get_submitted_draft_itemid('content');
        $data->content = file_prepare_draft_area(
            $draftitemid,
            $data->contextid,
            'mod_flexbook',
            'content',
            $data->id,
            null,
            $this->optional_param('content', '', PARAM_RAW)
        );
        $data->draftitemid = $draftitemid;
        $this->set_data($data);
    }

    /**
     * Process dynamic submission
     *
     * @return \stdClass The saved item, as mod_flexbook's data_post_processing() returns it.
     * @throws \moodle_exception videonotuploaded, videonotacknowledged or videoblocked for a draft the video upload
     *     did not vouch for; nothing is written then.
     */
    public function process_dynamic_submission() {
        global $DB, $USER;
        // We're going to submit the data to database. If id is not 0, we're updating an existing record.
        $fromform = $this->get_data();

        /* A video file enters only through the resumable upload (docs/video-upload-pipeline.md, 3.4), decided before
           anything is written. contextid is the flexbook module's, forced by mod_flexbook's base_form::get_data() from
           the item or instance it authorised; the course is that context's. The file the item already holds is the
           exemption, read before the area is touched: editing an item prepares a new draft of its own video. */
        $draftitemid = (int) ($fromform->draftitemid ?? 0);
        $itemcontext = \context::instance_by_id((int) $fromform->contextid, MUST_EXIST);
        $courseid = local\video\save_guard::course_of_context($itemcontext->id);
        $held = $fromform->id > 0
            ? local\video\save_guard::held_hashes($itemcontext, 'mod_flexbook', 'content', (int) $fromform->id)
            : [];
        // The form allocates a draft on every open and a URL item leaves it empty, so an empty draft is a refusal only
        // when the submitted content points at that draft: then saving it would delete the item's video.
        $requirefile = $draftitemid > 0
            && str_contains((string) ($fromform->content ?? ''), '/user/draft/' . $draftitemid . '/');
        local\video\save_guard::require_accepted((int) $USER->id, $courseid, $draftitemid, $held, 0, $requirefile);

        $fromform = $this->pre_processing_data($fromform);
        $fromform->advanced = $this->process_advanced_settings($fromform);

        if ($fromform->id > 0) {
            $fromform->timemodified = time();
            $DB->update_record('flexbook_items', $fromform);
        } else {
            $fromform->timecreated = time();
            $fromform->timemodified = $fromform->timecreated;
            $fromform->id = $DB->insert_record('flexbook_items', $fromform);
        }

        // Replace the item's files with the draft's, decided again and verified after the move.
        if ($draftitemid > 0) {
            // No delete_area_files() first: the move removes the area's files that the draft lacks, and a refusal of
            // the save must leave the item's files where they are.
            $fromform->content = local\video\save_guard::save_draft(
                (int) $USER->id,
                $courseid,
                $draftitemid,
                $held,
                $itemcontext,
                'mod_flexbook',
                'content',
                (int) $fromform->id,
                ['subdirs' => true],
                $fromform->content,
                0,
                $requirefile
            );

            $DB->update_record('flexbook_items', $fromform);
        }

        $fromform = $this->data_post_processing($fromform);

        return $fromform;
    }

    /**
     * Form definition
     *
     * @return void
     */
    public function definition() {
        global $OUTPUT;
        $mform = &$this->_form;
        $this->standard_elements();

        $mform->addElement('hidden', 'draftitemid', 0);
        $mform->setType('draftitemid', PARAM_INT);

        $mform->addElement('text', 'title', '<i class="bi bi-play-btn iv-mr-2"></i>' . get_string('title', 'mod_interactivevideo'));
        $mform->setType('title', PARAM_TEXT);
        $mform->setDefault('title', get_string('defaulttitle', 'mod_interactivevideo'));
        $mform->addRule('title', get_string('required'), 'required', null, 'client');

        $addform = $OUTPUT->render_from_template('mod_interactivevideo/flexbook/add-form', [
            'url' => $this->optional_param('content', '', PARAM_TEXT),
        ]);
        $mform->addElement('html', $addform);

        // Checkbox to hide control.
        $mform->addElement('advcheckbox', 'intg1', '', get_string('hidecontrol', 'mod_interactivevideo'), ['group' => 1], [0, 1]);
        $mform->setDefault('intg1', 0);

        // Custom start and end time.
        $mform->addGroup([
            $mform->createElement('text', 'char2', get_string('starttime', 'mod_interactivevideo'), [
                'placeholder' => '0',
                'size' => 10,
                'title' => get_string('rightclicktosetcurrenttime', 'mod_interactivevideo'),
            ]),
            $mform->createElement('text', 'char3', get_string('endtime', 'mod_interactivevideo'), [
                'placeholder' => '0',
                'size' => 10,
                'title' => get_string('rightclicktosetcurrenttime', 'mod_interactivevideo'),
            ]),
            $mform->createElement('static', 'times_group_desc', '', '<div class="small text-muted">'
                . get_string('customsegment_help', 'mod_interactivevideo') . '</div>'),
        ], 'times_group', get_string('customsegment', 'mod_interactivevideo'), ' ', false);

        $mform->setType('char2', PARAM_INT);
        $mform->setType('char3', PARAM_INT);
        $mform->setDefault('char2', 0);
        $mform->setDefault('char3', 0);

        $mform->addElement('hidden', 'char1', 'html5video');
        $mform->setType('char1', PARAM_TEXT);

        $mform->addElement('hidden', 'content');
        $mform->setType('content', PARAM_TEXT);

        // Completion tracking.
        $this->completion_tracking_field('none', [
            'none' => get_string('completionnone', 'mod_interactivevideo'),
            'manual' => get_string('completionmanual', 'mod_interactivevideo'),
            'view' => get_string('completiononview', 'mod_interactivevideo'),
            'complete' => get_string('watchtillend', 'mod_interactivevideo'),
        ]);
        $this->xp_form_field();
        $mform->hideIf('xp', 'completiontracking', 'eq', 'none');

        $this->advanced_form_fields([
            'hascompletion' => true,
        ]);

        $this->jump_section_fields(true);

        $this->close_form();
    }
}
