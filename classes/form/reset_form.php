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
 * Class reset_form
 * Form for resetting interactive video settings.
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reset_form extends \core_form\dynamic_form {
    /** @var \context_course|null Memoised course context this bulk action is confined to. */
    protected $coursecontext = null;

    /**
     * Returns form context
     *
     * Derived from the posted courseid, the only value carrying authority: every course module the
     * action touches must be found inside that course ({@see self::resolve_target_cms()}).
     *
     * @return \context
     */
    protected function get_context_for_dynamic_submission(): \context {
        if ($this->coursecontext === null) {
            $courseid = $this->optional_param('courseid', 0, PARAM_INT);
            $this->coursecontext = \context_course::instance($courseid, MUST_EXIST);
        }
        return $this->coursecontext;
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
     * Resolve the course modules this bulk action may touch.
     *
     * Each id has to name an interactive video inside the authorised course that this user may edit:
     * the course-level check can still be overridden on an individual module. Without the module type
     * test, another module's instance id would address an unrelated interactive video. Call it before
     * the first write, so a refusal cannot leave half the batch applied.
     *
     * @param \course_modinfo $modinfo Module info for the authorised course.
     * @param string $cmids Comma separated course module ids from the submission.
     * @return array The cm_info objects to act on, keyed by course module id.
     */
    protected function resolve_target_cms($modinfo, $cmids): array {
        $targets = [];
        foreach (explode(',', (string) $cmids) as $cmid) {
            $cmid = (int) trim($cmid);
            if (empty($cmid)) {
                continue;
            }
            $cm = $modinfo->get_cm($cmid);
            if ($cm->modname !== 'interactivevideo') {
                throw new \moodle_exception('invalidcoursemodule', 'error');
            }
            \mod_interactivevideo\local\coursestaff::require_staff($cm->context, 'mod/interactivevideo:edit');
            $targets[$cmid] = $cm;
        }
        return $targets;
    }

    /**
     * Sets data for dynamic submission
     */
    public function set_data_for_dynamic_submission(): void {
        $context = $this->get_context_for_dynamic_submission();
        $cmids = $this->optional_param('cmids', null, PARAM_RAW);

        $data = [
            'courseid' => $context->instanceid,
            'cmids' => $cmids,
            'contextid' => $context->id,
        ];
        $this->set_data($data);
    }

    /**
     * Process dynamic submission
     *
     * @return \stdClass
     */
    public function process_dynamic_submission() {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        $fromform = $this->get_data();
        $courseid = (int) $this->get_context_for_dynamic_submission()->instanceid;
        $modinfo = get_fast_modinfo($courseid);
        $targets = $this->resolve_target_cms($modinfo, $fromform->cmids);
        $appearance = [
            'courseindex',
            'theme',
            'displayinline',
            'launchinpopup',
            'aligncenter',
            'cardsize',
            'cardonly',
            'columnlayout',
            'showprogressbar',
            'showcompletionrequirements',
            'showposterimage',
            'animatedposter',
            'showname',
            'showposterimageright',
            'usecustomdescription',
            'customdescription',
            'distractionfreemode',
            'startscreenonly',
            'darkmode',
            'usefixedratio',
            'autohidecontrols',
            'alignindicator',
            'disablechapternavigation',
            'useoriginalvideocontrols',
            'hidemainvideocontrols',
            'hideinteractions',
            'beforecompletion',
            'aftercompletion',
        ];

        $behavior = [
            'autoplay',
            'pauseonblur',
            'allowdeleteprogress',
            'preventdevtools',
            'beforecompletionbehavior',
            'aftercompletionbehavior',
        ];

        // Through the helper, which reads the database on a cache miss.
        $defaultsettings = \interactivevideo_util::get_course_settings($courseid);
        if (empty($defaultsettings->displayoptions) || !get_config('mod_interactivevideo', 'enablecoursesettings')) {
            $defaultsettings = new \stdClass();
            // Put the defaults from site settings.
            $displayoptions = new \stdClass();
            $appearancesettings = get_config('mod_interactivevideo', 'defaultappearance');
            $appearancesettings = explode(',', $appearancesettings);
            foreach ($appearancesettings as $setting) {
                $displayoptions->$setting = 1;
            }
            $displayoptions->cardsize = get_config('mod_interactivevideo', 'cardsize');
            $displayoptions->theme = get_config('mod_interactivevideo', 'defaulttheme');
            $behaviorsettings = get_config('mod_interactivevideo', 'defaultbehavior');
            $behaviorsettings = explode(',', $behaviorsettings);
            foreach ($behaviorsettings as $setting) {
                $displayoptions->$setting = 1;
            }
            $appearanceoptions = [
                'useoriginalvideocontrols' => $displayoptions->useoriginalvideocontrols ?? 0,
                'hidemainvideocontrols' => $displayoptions->hidemainvideocontrols ?? 0,
                'interactionbar' => empty($displayoptions->hideinteractions) ? 1 : 0,
                'progressbar' => 1,
                'chaptertoggle' => empty($displayoptions->disablechapternavigation) ? 1 : 0,
                'chaptertitle' => 1,
                'timestamp' => 1,
                'rewind' => 0,
                'forward' => 0,
                'captions' => 1,
                'playbackrate' => 1,
                'quality' => 1,
                'mute' => 1,
                'share' => 1,
                'expand' => 1,
                'fullscreen' => 1,
            ];

            $displayoptions->beforecompletion = $appearanceoptions;
            $displayoptions->aftercompletion = $appearanceoptions;

            $behavioroptions = [
                'preventseeking' => $displayoptions->preventseeking ?? 0,
                'preventskipping' => $displayoptions->preventskipping ?? 0,
                'disableinteractionclick' => $displayoptions->disableinteractionclick ?? 0,
                'disableinteractionclickuntilcompleted' => $displayoptions->disableinteractionclickuntilcompleted ?? 0,
            ];

            $displayoptions->beforecompletionbehavior = $behavioroptions;
            $displayoptions->aftercompletionbehavior = $behavioroptions;
            $defaultsettings->displayoptions = json_encode($displayoptions);
        }

        if ($fromform->action == 'reset') {
            $resetpasswordprotected = $fromform->resetpasswordprotected;
            $resetintro = $fromform->resetintro;
            $showdescriptiononheader = $fromform->showdescriptiononheader;
            $displayasstartscreen = $fromform->displayasstartscreen;
            $defaultdisplayoptions = json_decode($defaultsettings->displayoptions, true);

            /* The select offers 0 keep, 1 yes, 2 no. Normalised once into its own variable, so every
               module in the selection gets the same answer. */
            $showdescription = null;
            if ($fromform->showdescription != 0) {
                $showdescription = $fromform->showdescription == 1 ? 1 : 0;
            }

            $updated = [];
            foreach ($targets as $cmid => $cm) {
                $changed = false;
                $cmdata = new \stdClass();
                $customdata = $cm->customdata;
                $cmdata->posterimage = $customdata['posterimage'];
                $displayoptions = json_decode($customdata['displayoptions'], true);
                $cmdata->olddisplayoptions = $displayoptions;
                $cmdata->id = $cm->instance;
                if ($fromform->resetappearance) {
                    $changed = true;
                    foreach ($appearance as $setting) {
                        $displayoptions[$setting] = $defaultdisplayoptions[$setting] ?? 0;
                    }
                }
                if ($fromform->resetbehavior) {
                    $changed = true;
                    foreach ($behavior as $setting) {
                        $displayoptions[$setting] = $defaultdisplayoptions[$setting] ?? 0;
                    }
                }

                if ($resetpasswordprotected == 1) {
                    $changed = true;
                    $displayoptions['passwordprotected'] = 1;
                } else if ($resetpasswordprotected == 2) {
                    $changed = true;
                    $displayoptions['passwordprotected'] = 0;
                }
                if ($resetintro) {
                    $changed = true;
                    $cmdata->intro = '';
                }
                if ($showdescriptiononheader == 1) {
                    $changed = true;
                    $displayoptions['showdescriptiononheader'] = 1;
                } else if ($showdescriptiononheader == 2) {
                    $changed = true;
                    $displayoptions['showdescriptiononheader'] = 0;
                }
                if ($displayasstartscreen == 1) {
                    $changed = true;
                    $cmdata->displayasstartscreen = 1;
                } else if ($displayasstartscreen == 2) {
                    $changed = true;
                    $cmdata->displayasstartscreen = 0;
                }
                $resetcache = false;
                if ($changed) {
                    $cmdata->displayoptions = json_encode(interactivevideo_display_options((object)$displayoptions));
                    $DB->update_record('interactivevideo', $cmdata);
                    $resetcache = true;
                }
                if ($showdescription !== null) {
                    $DB->set_field('course_modules', 'showdescription', $showdescription, ['id' => $cmid]);
                    $resetcache = true;
                }
                if ($resetcache) {
                    // Reset the cache.
                    \course_modinfo::purge_course_module_cache($courseid, $cmid);
                }
                /* Re-keyed only after the write, which needs the instance id: the manage.php table the
                   answer updates is keyed by course module id, as in the branch below. The instance id
                   stays under its own name. */
                $cmdata->instanceid = (int) $cmdata->id;
                $cmdata->id = $cmid;
                // Also after the write: the table shows either poster, the activity stores neither. An uploaded file's
                // address belongs to this course module.
                if ($fromform->resetappearance && !empty($displayoptions['usecustomposterimage'])) {
                    // Each course module keeps its poster image in its own module context.
                    $fs = get_file_storage();
                    $file = $fs->get_area_files(
                        $cm->context->id,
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
                        $cmdata->posterimage = $posterimage->out();
                    }
                }
                if ($fromform->resetappearance && empty($cmdata->posterimage)) {
                    $cmdata->posterimage = \mod_interactivevideo\local\videosource\dispatch::fallback_poster($cm);
                }
                $updated[] = $cmdata;
            }
            return $updated;
        } else {
            $updated = [];
            foreach ($targets as $cmid => $cm) {
                $data = new \stdClass();
                $contextid = $cm->context->id;
                $customdata = $cm->customdata;
                $data->posterimage = $customdata['posterimage'];
                $displayoptions = json_decode($customdata['displayoptions'], true);
                if ($fromform->action == 'appearance') {
                    foreach ($appearance as $setting) {
                        if (isset($fromform->$setting)) {
                            $displayoptions[$setting] = $fromform->$setting;
                        }
                    }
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
                        $data->posterimage = \mod_interactivevideo\local\videosource\dispatch::fallback_poster($cm);
                    }
                } else if ($fromform->action == 'behavior') {
                    foreach ($behavior as $setting) {
                        if (isset($fromform->$setting)) {
                            $displayoptions[$setting] = $fromform->$setting;
                        }
                    }
                }
                $displayoptions = json_encode(interactivevideo_display_options((object)$displayoptions));
                $data->id = $cmid;
                $data->displayoptions = $displayoptions;
                $DB->set_field('interactivevideo', 'displayoptions', $displayoptions, ['id' => $cm->instance]);
                // Reset the cache.
                \course_modinfo::purge_course_module_cache($courseid, $cmid);
                $updated[] = $data;
            }
            return $updated;
        }
    }

    /**
     * Defines form elements
     */
    public function definition() {
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $context = $this->get_context_for_dynamic_submission();
        $courseid = $context->instanceid;
        $mform = &$this->_form;
        $attributes = $mform->getAttributes();
        $attributes['class'] = $attributes['class'] . ' container-fluid';
        $mform->setAttributes($attributes);

        /* Besides courseid, which authorises the form, only cmids is read back from the submission,
           and it is checked against that course before anything is written. */
        $mform->addElement('hidden', 'contextid', $context->id);
        $mform->setType('contextid', PARAM_INT);
        $mform->addElement('hidden', 'cmids', $this->optional_param('cmids', null, PARAM_RAW));
        $mform->setType('cmids', PARAM_RAW);
        $mform->addElement('hidden', 'courseid', $courseid);
        $mform->setType('courseid', PARAM_INT);

        $action = $this->optional_param('action', 'reset', PARAM_TEXT);
        $mform->addElement('hidden', 'action', $action);
        $mform->setType('action', PARAM_TEXT);
        if ($action == 'reset') {
            $mform->addElement(
                'select',
                'resetpasswordprotected',
                get_string('passwordprotected', 'mod_interactivevideo'),
                [
                    0 => get_string('keepcurrent', 'mod_interactivevideo'),
                    1 => get_string('yes'),
                    2 => get_string('no'),
                ]
            );

            $mform->addElement(
                'html',
                '<hr/>'
            );

            $mform->addElement(
                'advcheckbox',
                'resetintro',
                get_string('moduleintro'),
                get_string('resetintro', 'mod_interactivevideo')
            );

            $mform->addElement(
                'select',
                'showdescription',
                get_string('showdescription'),
                [
                    0 => get_string('keepcurrent', 'mod_interactivevideo'),
                    1 => get_string('yes'),
                    2 => get_string('no'),
                ]
            );

            $mform->addElement(
                'select',
                'showdescriptiononheader',
                get_string('displaydescriptiononactivityheader', 'mod_interactivevideo'),
                [
                    0 => get_string('keepcurrent', 'mod_interactivevideo'),
                    1 => get_string('yes'),
                    2 => get_string('no'),
                ]
            );

            $mform->addElement(
                'select',
                'displayasstartscreen',
                get_string('displayasstartscreen', 'mod_interactivevideo'),
                [
                    0 => get_string('keepcurrent', 'mod_interactivevideo'),
                    1 => get_string('yes'),
                    2 => get_string('no'),
                ]
            );

            $mform->addElement(
                'html',
                '<hr/>'
            );

            $mform->addElement(
                'advcheckbox',
                'resetappearance',
                get_string('appearancesettings', 'mod_interactivevideo'),
                get_string('resetappearancesettings', 'mod_interactivevideo'),
                ['group' => 1],
                [0, 1]
            );

            $mform->addElement(
                'html',
                '<hr/>'
            );

            $mform->addElement(
                'advcheckbox',
                'resetbehavior',
                get_string('behaviorsettings', 'mod_interactivevideo'),
                get_string('resetbehaviorsettings', 'mod_interactivevideo'),
                ['group' => 1],
                [0, 1]
            );
        } else if ($action == 'appearance') {
            \interactivevideo_appearanceandbehavior_form($mform, null, ['appearance']);
            $mform->hideIf('usecustomposterimage', 'action', 'eq', 'appearance');
            $mform->hideIf('posterimagefile', 'action', 'eq', 'appearance');
        } else if ($action == 'behavior') {
            \interactivevideo_appearanceandbehavior_form($mform, null, ['behavior']);
        }

        $settings = \interactivevideo_util::get_course_settings($courseid);
        if (!empty($settings->displayoptions) && get_config('mod_interactivevideo', 'enablecoursesettings')) {
            $displayoptions = json_decode($settings->displayoptions, true);
            $mform->setDefaults($displayoptions);
        }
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
        return new \moodle_url('/mod/interactivevideo/manage.php', [
            'courseid' => $this->optional_param('courseid', null, PARAM_INT),
            "tab" => 'settings',
        ]);
    }
}
