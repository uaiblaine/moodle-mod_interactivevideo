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

/**
 * Class quicksettings_form
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quicksettings_form extends \core_form\dynamic_form {
    /** @var \stdClass|null Memoised course module this submission acts on. */
    protected $targetcm = null;

    /** @var \context_module|null Memoised module context of that course module. */
    protected $targetcontext = null;

    /**
     * Resolve the interactive video this submission acts on, from its own course module id.
     *
     * The posted cmid is the single input carrying authority: the instance, the course and the file
     * areas are all derived from it. The submit leg does not resend the arguments the modal was opened
     * with; every value arrives as a hidden field the caller can edit.
     *
     * @return \stdClass The course module record.
     */
    protected function get_target_cm(): \stdClass {
        global $CFG;
        if ($this->targetcm === null) {
            // The interactivevideo_util class lives in locallib.php and is not autoloaded.
            require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
            $cmid = $this->optional_param('cmid', 0, PARAM_INT);
            [$this->targetcm, $this->targetcontext] = \interactivevideo_util::resolve_cm_context($cmid);
        }
        return $this->targetcm;
    }

    /**
     * Returns form context
     *
     * Derived from the course module being edited, never from a contextid in the request.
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
     * Sets data for dynamic submission
     */
    public function set_data_for_dynamic_submission(): void {
        global $DB;
        $targetcm = $this->get_target_cm();
        $course = (int) $targetcm->course;
        $contextid = $this->get_context_for_dynamic_submission()->id;
        // Get cached mod_info.
        $modinfo = get_fast_modinfo($course);
        $cm = $modinfo->get_cm($targetcm->id);
        $data = [];
        $data['name'] = $cm->name;
        $data['courseid'] = $course;
        $data['displayoptions'] = $cm->customdata['displayoptions'];
        $data['posterimage'] = $cm->customdata['posterimage'];
        $draftitemid = file_get_submitted_draft_itemid('posterimagefile') ?? 0;
        file_prepare_draft_area(
            $draftitemid,
            $contextid,
            'mod_interactivevideo',
            'posterimage',
            0,
            [
                'subdirs' => 0,
                'maxfiles' => 1,
                'maxbytes' => 500 * 1024,
                'accepted_types' => ['web_image'],
            ]
        );
        $data['posterimagefile'] = $draftitemid;

        $data['displayasstartscreen'] = $cm->customdata['displayasstartscreen'];

        // Both texts from the table, whose file addresses are @@PLUGINFILE@@. Each editor is given its draft area: without
        // the id it posts an empty one of its own, and the save deletes every stored file that one does not hold.
        $texts = $DB->get_record(
            'interactivevideo',
            ['id' => (int) $targetcm->instance],
            'id, intro, introformat, endscreentext',
            MUST_EXIST
        );
        $draftitemid = file_get_submitted_draft_itemid('introeditor');
        $data['introeditor'] = [
            'text' => file_prepare_draft_area(
                $draftitemid,
                $contextid,
                'mod_interactivevideo',
                'intro',
                0,
                ['subdirs' => 0],
                $texts->intro
            ),
            'format' => $texts->introformat,
            'itemid' => $draftitemid,
        ];

        $draftitemid = file_get_submitted_draft_itemid('endscreentext');
        $data['endscreentext'] = [
            'text' => file_prepare_draft_area(
                $draftitemid,
                $contextid,
                'mod_interactivevideo',
                'endscreentext',
                0,
                ['subdirs' => 0],
                $texts->endscreentext
            ),
            'format' => FORMAT_HTML,
            'itemid' => $draftitemid,
        ];

        $data['cmid'] = $cm->id;
        $data['interaction'] = $cm->instance;
        $data['contextid'] = $contextid;

        $action = $this->optional_param('action', null, PARAM_ALPHA);
        if ($action == 'reset') {
            // Through the helper, which reads the database on a cache miss.
            $settings = \interactivevideo_util::get_course_settings($course);
            if (empty($settings->displayoptions) || !get_config('mod_interactivevideo', 'enablecoursesettings')) {
                $this->set_data($data);
                return;
            }
            $data['displayoptions'] = $settings->displayoptions;
        }

        $data['showdescription'] = $cm->showdescription;

        $defaultvalues = $data;

        // Handle display options.
        $displayoptions = [
            'showdescriptiononheader',
            'darkmode',
            'usefixedratio',
            'autohidecontrols',
            'alignindicator',
            'theme',
            'distractionfreemode',
            'startscreenonly',
            'usecustomposterimage',
            'displayinline',
            'launchinpopup',
            'aligncenter',
            'posterimagesize',
            'cardsize',
            'cardonly',
            'showposterimageright',
            'usecustomdescription',
            'customdescription',
            'showprogressbar',
            'showcompletionrequirements',
            'showposterimage',
            'showname',
            'pauseonblur',
            'autoplay',
            'allowdeleteprogress',
            'preventdevtools',
            'columnlayout',
            'squareposterimage',
            'animatedposter',
            'passwordprotected',
            'courseindex',
            'beforecompletion',
            'aftercompletion',
            'beforecompletionbehavior',
            'aftercompletionbehavior',
        ];

        if (empty($defaultvalues['displayoptions'])) {
            $defaultvalues['displayoptions'] = json_encode(array_fill_keys($displayoptions, 0));
        }

        $defaultdisplayoptions = json_decode($defaultvalues['displayoptions'], true);
        foreach ($displayoptions as $option) {
            $defaultvalues[$option] = !empty($defaultdisplayoptions[$option]) ? $defaultdisplayoptions[$option] : 0;
            if ($option == 'theme' && empty($defaultvalues[$option])) {
                $defaultvalues[$option] = '';
            }
            if ($option == 'customdescription' && empty($defaultvalues[$option])) {
                $defaultvalues[$option] = '';
            }
            if (
                in_array($option, ['beforecompletion', 'aftercompletion', 'beforecompletionbehavior', 'aftercompletionbehavior'])
                && $defaultvalues[$option] == 0
            ) {
                $defaultvalues[$option] = [];
            }
        }
        // Backward compatibility.
        $map = [
            'disablechapternavigation' => ['beforecompletion.chaptertoggle', 'aftercompletion.chaptertoggle', function ($v) {
                return $v ? 0 : 1;
            }],
            'useoriginalvideocontrols' => ['beforecompletion.useoriginalvideocontrols', 'aftercompletion.useoriginalvideocontrols'],
            'hidemainvideocontrols' => ['beforecompletion.hidemainvideocontrols', 'aftercompletion.hidemainvideocontrols'],
            'hideinteractions' => ['beforecompletion.interactionbar', 'aftercompletion.interactionbar', function ($v) {
                return $v ? 0 : 1;
            }],
            'preventseeking' => ['beforecompletionbehavior.preventseeking', 'aftercompletionbehavior.preventseeking'],
            'preventskipping' => ['beforecompletionbehavior.preventskipping', 'aftercompletionbehavior.preventskipping'],
            'disableinteractionclick' =>
            ['beforecompletionbehavior.disableinteractionclick', 'aftercompletionbehavior.disableinteractionclick'],
            'disableinteractionclickuntilcompleted' =>
            [
                'beforecompletionbehavior.disableinteractionclickuntilcompleted',
                'aftercompletionbehavior.disableinteractionclickuntilcompleted',
            ],
        ];

        foreach ($map as $key => $targets) {
            if (isset($defaultdisplayoptions[$key])) {
                $value = $defaultdisplayoptions[$key];
                if (isset($targets[2]) && is_callable($targets[2])) {
                    $value = $targets[2]($value);
                }
                foreach ([$targets[0], $targets[1]] as $target) {
                    [$parent, $child] = explode('.', $target);
                    if (!isset($defaultvalues[$parent]) || !is_array($defaultvalues[$parent])) {
                        $defaultvalues[$parent] = [];
                    }
                    $defaultvalues[$parent][$child] = $value;
                }
            }
        }
        $this->set_data($defaultvalues);
    }

    /**
     * Process dynamic submission
     *
     * @return \stdClass
     */
    public function process_dynamic_submission() {
        global $CFG, $DB;
        $fromform = $this->get_data();

        // Every id the write touches comes from the course module that was authorised, not from the
        // hidden fields beside it: the capability was only ever checked against this one activity.
        $cm = $this->get_target_cm();
        $contextid = $this->get_context_for_dynamic_submission()->id;
        $courseid = (int) $cm->course;

        // Poster image.
        // Save poster image file from draft area.
        $draftitemid = $fromform->posterimagefile;
        if ($draftitemid) {
            file_save_draft_area_files(
                $draftitemid,
                $contextid,
                'mod_interactivevideo',
                'posterimage',
                0
            );
        }
        $data = new \stdClass();
        $data->displayinline = $fromform->displayinline; // Get this value so we can use it later in get_cm_html.
        // This form does not offer every display option, so the stored ones are passed
        // in to keep the settings it does not show. Read from the authorised activity, not
        // from the posted interaction id.
        $stored = $DB->get_field('interactivevideo', 'displayoptions', ['id' => (int) $cm->instance]);
        $stored = $stored ? (json_decode($stored, true) ?: []) : [];
        $displayoptions = interactivevideo_display_options($fromform, $stored);
        $fromform->displayoptions = json_encode($displayoptions);
        $data->displayoptions = $fromform->displayoptions;
        $data->id = (int) $cm->instance;
        $data->name = $fromform->name;
        // PARAM_URL lets a relative address and an ftp:// one through; the stored value is an absolute http(s) address.
        $data->posterimage = \mod_interactivevideo\local\external_url::clean((string) $fromform->posterimage);
        $data->displayasstartscreen = $fromform->displayasstartscreen;
        $data->cmid = (int) $cm->id;
        // Intro text.
        $data->intro = $fromform->introeditor['text'];
        $draftitemid = $fromform->introeditor['itemid'];
        if ($draftitemid) {
            $data->intro = file_save_draft_area_files(
                $draftitemid,
                $contextid,
                'mod_interactivevideo',
                'intro',
                0,
                ['subdirs' => 0],
                $data->intro
            );
        }

        // End screen text.
        $data->endscreentext = $fromform->endscreentext['text'];
        $draftitemid = $fromform->endscreentext['itemid'];
        if ($draftitemid) {
            $data->endscreentext = file_save_draft_area_files(
                $draftitemid,
                $contextid,
                'mod_interactivevideo',
                'endscreentext',
                0,
                ['subdirs' => 0],
                $data->endscreentext
            );
        }

        $renamed = $DB->get_field('interactivevideo', 'name', ['id' => (int) $cm->instance]) !== $data->name;
        $DB->update_record('interactivevideo', $data);

        // Handle show description.
        $DB->set_field('course_modules', 'showdescription', $fromform->showdescription, ['id' => $cm->id]);

        // Purge the course module cache after update action.
        \course_modinfo::purge_course_module_cache($courseid, $cm->id);

        // What a save of the full form does besides the row. Not through core's rename(), which computes every learner's
        // grade again: a grade follows a change of the interactions only at the learner's next attempt.
        if ($renamed) {
            require_once($CFG->dirroot . '/course/lib.php');
            $instance = $DB->get_record('interactivevideo', ['id' => (int) $cm->instance], '*', MUST_EXIST);
            interactivevideo_grade_item_update($instance);
            course_module_update_calendar_events('interactivevideo', $instance, $cm);
        }
        $cm->name = $data->name;
        \core\event\course_module_updated::create_from_cm($cm, $this->get_context_for_dynamic_submission())->trigger();

        // Get the poster image file url if use custom poster image.
        if ($displayoptions['usecustomposterimage']) {
            $fs = get_file_storage();
            $file = $fs->get_area_files(
                $contextid,
                'mod_interactivevideo',
                'posterimage',
                0,
                'filesize DESC',
            );
            $file = reset($file);
            if ($file) {
                $posterimage = moodle_url::make_pluginfile_url(
                    $file->get_contextid(),
                    $file->get_component(),
                    $file->get_filearea(),
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename()
                );
                $data->posterimage = $posterimage->out();
            }
        }
        if (empty($data->posterimage)) {
            $data->posterimage = \mod_interactivevideo\local\videosource\dispatch::fallback_poster(
                get_fast_modinfo($courseid)->get_cm((int) $cm->id)
            );
        }
        if ($fromform->origin == 'coursepage') {
            $data->courseid = $courseid;
            return $this->get_cm_html($data);
        }
        return $data;
    }

    /**
     * Get course module html
     *
     * @param \stdClass $data
     * @return \stdClass
     */
    public function get_cm_html(\stdClass $data): \stdClass {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/format/lib.php');
        $courseid = $data->courseid;
        // Dynamic forms have already established the module context. Changing the global
        // page context to its parent course context here triggers Moodle's unsupported
        // context-switch warning and can leave the response in the wrong context.
        $format = course_get_format($courseid);
        $renderer = $format->get_renderer($PAGE);
        // Rebuid the course cache.
        rebuild_course_cache($courseid, true);

        $modinfo = get_fast_modinfo($courseid);
        $cm = $modinfo->get_cm($data->cmid);

        $section = $modinfo->get_section_info($cm->sectionnum);
        // Implement support for mtube and mtubeli formats.
        if (in_array($format->get_format(), ['mtube', 'mtubeli'], true) && !$PAGE->user_is_editing()) {
            $sectionhtml = '\\format_' . $format->get_format() . '\\external\\get_section_html';
            $sectionhtml::process_interactivevideo(
                $courseid,
                $cm,
                $format->get_format_options(),
                $section
            );
        }

        if (!$data->displayinline) {
            $cm->set_after_link(interactivevideo_afterlink($cm));
        }

        $cmitemclass = $format->get_output_classname('content\\section\\cmitem');
        $cmitem = new $cmitemclass($format, $section, $cm);
        $return = new \stdClass();
        $return->html = $renderer->render($cmitem);
        return $return;
    }

    /**
     * Defines form elements
     */
    public function definition() {
        global $CFG;
        $mform = &$this->_form;
        $attributes = $mform->getAttributes();
        $attributes['class'] = $attributes['class'] . ' container-fluid';
        $mform->setAttributes($attributes);
        $mform->addElement('hidden', 'origin', $this->optional_param('origin', null, PARAM_ALPHA));
        $mform->setType('origin', PARAM_ALPHA);
        /* Only cmid is read back as an id; the rest are seeded from what it resolves to so the form
           never carries a value the caller chose. */
        $cm = $this->get_target_cm();
        $mform->addElement('hidden', 'contextid', $this->get_context_for_dynamic_submission()->id);
        $mform->setType('contextid', PARAM_INT);
        $mform->addElement('hidden', 'interaction', $cm->instance);
        $mform->setType('interaction', PARAM_INT);
        $mform->addElement('hidden', 'cmid', $cm->id);
        $mform->setType('cmid', PARAM_INT);
        $mform->addElement('hidden', 'courseid', $cm->course);
        $mform->setType('courseid', PARAM_INT);
        // Adding the standard "name" field.
        $mform->addElement('text', 'name', get_string('interactivevideoname', 'mod_interactivevideo'), [
            'size' => '100',
        ]);

        if (!empty($CFG->formatstringstriptags)) {
            $mform->setType('name', PARAM_TEXT);
        } else {
            $mform->setType('name', PARAM_CLEANHTML);
        }

        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $mform->addElement('hidden', 'posterimage', '');
        // Only ever a URL, later interpolated into attributes; see the same declaration in mod_form.php.
        $mform->setType('posterimage', PARAM_URL);

        $mform->addElement(
            'advcheckbox',
            'passwordprotected',
            '',
            get_string('passwordprotected', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        $mform->addElement('editor', 'introeditor', get_string('moduleintro'), ['rows' => 10], [
            'maxfiles' => EDITOR_UNLIMITED_FILES,
            'noclean' => true,
            'context' => $this->get_context_for_dynamic_submission(),
            'subdirs' => true,
        ]);
        $mform->setType('introeditor', PARAM_RAW);

        // If the 'show description' feature is enabled, this checkbox appears below the intro.
        // We want to hide that when using the singleactivity course format because it is confusing.
        $mform->addElement('advcheckbox', 'showdescription', get_string('showdescription'));
        $mform->addElement(
            'advcheckbox',
            'showdescriptiononheader',
            '',
            get_string('displaydescriptiononactivityheader', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );

        $mform->addElement(
            'advcheckbox',
            'displayasstartscreen',
            '',
            get_string('displayasstartscreen', 'mod_interactivevideo'),
            ['group' => 1],
            [0, 1]
        );
        // End screen text.
        $mform->addElement(
            'editor',
            'endscreentext',
            get_string('endscreentext', 'mod_interactivevideo'),
            null,
            ['maxfiles' => EDITOR_UNLIMITED_FILES, 'noclean' => true]
        );
        $mform->setType('endscreentext', PARAM_RAW);

        $mform->addElement('header', 'videodisplayoptions', get_string('appearanceandbehaviorsettings', 'mod_interactivevideo'));
        interactivevideo_appearanceandbehavior_form($mform, null);
    }

    /**
     * Validation
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        global $USER;
        $errors = [];
        if ($data['usecustomposterimage']) {
            $draftitemid = $data['posterimagefile'];
            $usercontext = \context_user::instance($USER->id);
            $fs = get_file_storage();
            $files = $fs->get_area_files(
                $usercontext->id,
                'user',
                'draft',
                $draftitemid,
                'filename',
                false
            );
            if (empty($files)) {
                $errors['usecustomposterimage'] = get_string('uploadanimagebelow', 'mod_interactivevideo');
            }
        }
        return $errors;
    }

    /**
     * Get page url for dynamic submission
     *
     * @return \moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): \moodle_url {
        return new \moodle_url('/course/modedit.php', [
            'update' => $this->get_target_cm()->id,
        ]);
    }
}
