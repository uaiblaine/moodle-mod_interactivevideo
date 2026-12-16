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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

use mod_interactivevideo\local\video\save_guard;

/**
 * Form for adding and editing Interactivevideo instances
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_interactivevideo_mod_form extends moodleform_mod {
    /**
     * Plugins with mform.
     *
     * @var array
     */
    public $subplugins = [];

    /**
     * Constructor for the mod_interactivevideo_mod_form class.
     * @param stdClass $current
     * @param stdClass $section
     * @param stdClass $cm
     * @param stdClass $course
     */
    public function __construct($current, $section, $cm, $course) {
        $this->subplugins = \mod_interactivevideo\local\installed_contenttypes::get_enabled_classes('ivmform');
        parent::__construct($current, $section, $cm, $course);
    }

    /**
     * Defines forms elements
     */
    public function definition() {
        global $CFG, $PAGE, $OUTPUT, $USER;
        $bsaffix = $CFG->branch >= 500 ? '-bs' : '';
        $current = $this->current;

        $mform = $this->_form;

        $mform->addElement('html', '<div id="iv-m-version" data-value="' . $CFG->branch . '"></div>');

        $videotypes = get_config('mod_interactivevideo', 'videosources');
        // Bunny Stream is also recognised for an activity whose stored row holds a video of the site's library, so that
        // activity stays editable when the administrator takes Bunny Stream out of the sources.
        $videotypes = \mod_interactivevideo\local\bunnystream::video_types(
            explode(',', (string) $videotypes),
            $this->_cm ? (int) $this->_cm->instance : 0
        );
        $videotypes = \mod_interactivevideo\local\videosource\dispatch::types(
            $videotypes,
            $this->_cm ? (int) $this->_cm->instance : 0
        );
        $allowupload = in_array('html5video', $videotypes);
        // Allow link if $videotypes length is greater than 0 after removing html5video.
        $allowlink = count(array_diff($videotypes, ['html5video'])) > 0;

        $url = '';
        if (isset($current->source) && $current->source == 'file') {
            $modulecontext = context_module::instance($current->update);
            $fs = get_file_storage();
            $files = $fs->get_area_files(
                $modulecontext->id,
                'mod_interactivevideo',
                'video',
                0,
                'filesize DESC',
            );
            $file = reset($files);
            if ($file) {
                $url = moodle_url::make_pluginfile_url(
                    $file->get_contextid(),
                    $file->get_component(),
                    $file->get_filearea(),
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename()
                )->out();
            } else {
                $url = '';
            }
        }

        $mform->addElement('hidden', 'videofile', $url);
        $mform->setType('videofile', PARAM_URL);

        // Site wide instructions on video sharing.
        $instructions = get_config('mod_interactivevideo', 'videosharinginstructions');
        if (!empty($instructions)) {
            $instructions = format_text($instructions, FORMAT_HTML);
            $mform->addElement(
                'html',
                "<div id='instructions-text' class='alert alert-info'>
                <div class='clamp-2'>
                {$instructions}
                </div>
                <div class='d-flex justify-content-end'>
                    <a href='#' class='btn btn-link showmore'>
                        " . get_string('showmore', 'mod_interactivevideo') . "
                    </a>
                    <a href='#' class='btn btn-link showless'>
                        " . get_string('showless', 'mod_interactivevideo') . "
                    </a>
                </div>
                </div>"
            );
        }

        // Video player.
        $mform->addElement('html', '<div class="mx-auto w-100" style="max-width: 800px;">' .
            (
                array_intersect($videotypes, ['bunnystream', 'viostream']) ?
                '<script src="https://cdn.embed.ly/player-0.1.0.min.js"'
                . ' integrity="sha384-XrHkN6ZCRISKuHi/i0GQH2eCz73exJqEECthnQxoWgdEMB8g5pD/sZEPXZPYFCwj"'
                . ' crossorigin="anonymous"></script>' : '') .
            '<div id="video-wrapper" class="mt-2 mb-3" style="display: none;">
            <div id="player" style="width:100%; max-width: 100%"></div>
            </div></div>' . $OUTPUT->render_from_template('mod_interactivevideo/backgroundloading', [
                'position' => 'fixed',
                'show' => true,
            ]));

        // Adding the "general" fieldset, where all the common settings are shown.
        $mform->addElement('header', 'general', get_string('general', 'form'));

        $mform->addElement('html', '<div id="warning" class="alert alert-warning d-none"><p>'
            . get_string('completiondisablewarning', 'mod_interactivevideo')
            . '</p><input type="submit" class="btn btn-primary" name="unlockcompletion" id="id_unlockcompletion-1" value="'
            . get_string('unlockcompletion', 'completion') . '"></div>');

        // A video of the site's library this course was not given (a restore or a copy brought it): say why it does not play.
        $unavailable = !empty($current->instance) ? \mod_interactivevideo\local\bunnystream::unavailable_notice(
            (string) ($current->videourl ?? ''),
            (int) $this->get_course()->id
        ) : null;
        if ($unavailable !== null) {
            $mform->addElement('html', '<div class="alert alert-warning" role="alert" data-region="bunnyunavailable">'
                . s($unavailable) . '</div>');
        }

        // Add source selection field.
        $source = [];
        if ($allowupload) {
            $source['file'] = get_string('file', 'mod_interactivevideo');
        }
        if ($allowlink) {
            $source['url'] = get_string('url', 'mod_interactivevideo');
        }
        if (count($source) > 1) {
            $mform->addElement('select', 'source', get_string('source', 'mod_interactivevideo'), $source);
        } else {
            $mform->addElement('hidden', 'source', key($source));
        }
        $mform->setType('source', PARAM_TEXT);

        // Uploaded video item id.
        $mform->addElement('hidden', 'video', 0);
        $mform->setType('video', PARAM_INT);

        if ($allowupload) {
            // Add upload button.
            $mform->addElement('button', 'upload', get_string('uploadvideobutton', 'mod_interactivevideo'), [
                'class' => 'd-none',
            ]);
            $mform->hideIf('upload', 'source', 'eq', 'url');

            // Add delete button.
            $mform->addElement('button', 'delete', get_string('deletevideobutton', 'mod_interactivevideo'), [
                'class' => 'd-none',
            ]);
            $mform->hideIf('delete', 'source', 'eq', 'url');

            // The resumable upload panel, opened by the upload button. It is the only way a video file enters the
            // activity: validation() and lib.php refuse a draft it did not produce.
            // A video source the uploads go to draws its own panel in the same place (local\videosource\upload), and
            // with Bunny Stream as the destination and no such source, this plugin's (local\bunny_upload_page).
            $sourcepanel = \mod_interactivevideo\local\videosource\upload::panel(
                (int) $this->get_course()->id,
                $this->_cm ? (int) $this->_cm->id : 0
            );
            $mform->addElement(
                'html',
                $sourcepanel ?? (\mod_interactivevideo\local\bunnystream::uploads_to_bunny()
                    ? \mod_interactivevideo\local\bunny_upload_page::render((int) $this->get_course()->id)
                    : \mod_interactivevideo\local\video\upload_page::render(
                        (int) $this->get_course()->id,
                        true,
                        $this->_cm ? (int) $this->_cm->id : 0,
                        $this->_section === null ? -1 : (int) $this->_section
                    ))
            );
        }
        // The guid of a video uploaded to Bunny Stream by the panel; see local\bunnystream::posted_upload().
        $mform->addElement('hidden', 'bunnyupload', '');
        $mform->setType('bunnyupload', PARAM_ALPHANUMEXT);

        // What the video sources add to the form: a notice about the stored video, links that belong to it.
        \mod_interactivevideo\local\videosource\dispatch::form_elements(
            $mform,
            (int) $this->get_course()->id,
            $this->_cm ? (int) $this->_cm->instance : 0
        );

        // The link to the video's captions, shown by mod_form.js while the field holds a Bunny Stream address.
        $captions = \mod_interactivevideo\local\bunnystream::captions_url((int) $this->get_course()->id, (int) $USER->id);
        if ($captions !== null) {
            $mform->addElement(
                'html',
                $OUTPUT->render_from_template('mod_interactivevideo/bunny_captions_link', ['url' => $captions])
            );
        }

        // Add url field.
        if ($allowlink) {
            // Video source url string.
            $allowedlinks = array_diff($videotypes, ['html5video']);
            // A registered video source names itself; this plugin's own types have a string each. Printed as HTML below.
            $sourcenames = \mod_interactivevideo\local\videosource\registry::names();
            $allowedlinks = array_map(function ($link) use ($sourcenames) {
                return s($sourcenames[$link] ?? get_string($link, 'mod_interactivevideo'));
            }, $allowedlinks);
            $allowedlinks = implode(', ', $allowedlinks);
            $attr = [
                'size' => '100',
                'onkeydown' => 'return ((event.ctrlKey || event.metaKey) && event.key === \'v\') ' .
                    ' || ((event.ctrlKey || event.metaKey) && event.key === \'c\') || ' .
                    '((event.ctrlKey || event.metaKey) && event.key === \'x\') || ' .
                    '((event.ctrlKey || event.metaKey) && event.key === \'z\') || ' .
                    '((event.ctrlKey || event.metaKey) && event.key === \'y\') ' .
                    ' || ((event.ctrlKey || event.metaKey) && event.key === \'a\') ' .
                    '|| event.key === \'Backspace\' || event.key === \'Delete\' ? true : false;',
                'placeholder' => get_string('videourlplaceholder', 'mod_interactivevideo'),
            ];
            if (isset($current->type) && !in_array($current->type, $videotypes)) {
                $attr['disabled'] = 'disabled';
            }
            $mform->addElement(
                'text',
                'videourl',
                get_string('videourl', 'mod_interactivevideo'),
                $attr
            );
            $mform->hideIf('videourl', 'source', 'eq', 'file');
            // Supported links text.
            $group = [];
            $group[] = &$mform->createElement(
                'static',
                'supportedlinks',
                '',
                '<small class="text-muted">' . get_string('supportedlinks', 'mod_interactivevideo', $allowedlinks) . '</small>'
            );
            $mform->addGroup($group, 'supportedlinks', '', '', false);
            $mform->hideIf('supportedlinks', 'source', 'eq', 'file');
            // Password protected video.
            $mform->addElement(
                'advcheckbox',
                'passwordprotected',
                '',
                get_string('passwordprotected', 'mod_interactivevideo'),
                ['group' => 1],
                [0, 1]
            );
            $mform->addHelpButton('passwordprotected', 'passwordprotected', 'mod_interactivevideo');
            $mform->hideIf('passwordprotected', 'source', 'eq', 'file');
        } else {
            $mform->addElement('hidden', 'videourl', '');
        }
        $mform->setType('videourl', PARAM_TEXT);

        // Poster image url.
        $mform->addElement(
            'hidden',
            'posterimage',
            null
        );

        /* Only ever a URL — either a provider's thumbnail or a pluginfile URL this plugin built.
           PARAM_TEXT strips tags but keeps quotes, and the value is interpolated into a style
           attribute and a data attribute on the player's start screen, where one quote is enough. */
        $mform->setType('posterimage', PARAM_URL);

        // Adding the standard "name" field.
        $mform->addElement('text', 'name', get_string('interactivevideoname', 'mod_interactivevideo'), [
            'size' => '100',
            "data$bsaffix-toggle" => "tooltip",
            "data$bsaffix-trigger" => "hover",
            "data$bsaffix-placement" => "auto",
            "data$bsaffix-boundary" => "viewport",
            "data$bsaffix-title" => '💡' . get_string('nametip', 'mod_interactivevideo'),
            "data$bsaffix-html" => "true",
        ]);

        if (!empty($CFG->formatstringstriptags)) {
            $mform->setType('name', PARAM_TEXT);
        } else {
            $mform->setType('name', PARAM_CLEANHTML);
        }

        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        if (get_config('mod_interactivevideo', 'disablecustomtime')) {
            $mform->addElement('hidden', 'startassist');
            $mform->setType('startassist', PARAM_TEXT);
            $mform->addElement('hidden', 'endassist');
            $mform->setType('endassist', PARAM_TEXT);
        } else {
            // Adding start time and end time fields.
            $mform->addElement(
                'text',
                'startassist',
                get_string('start', 'mod_interactivevideo'),
                [
                    'size' => '100',
                    'placeholder' => '00:00:00.00',
                    "data$bsaffix-toggle" => "tooltip",
                    "data$bsaffix-trigger" => "hover",
                    "data$bsaffix-placement" => "auto",
                    "data$bsaffix-boundary" => "viewport",
                    "data$bsaffix-title" => '💡' . get_string('starttip', 'mod_interactivevideo'),
                    "data$bsaffix-html" => "true",
                    'data-timestamp' => "true",
                ]
            );
            $mform->setType('startassist', PARAM_TEXT);
            $mform->setDefault('startassist', "00:00:00");
            $mform->addRule('startassist', null, 'required', null, 'client');
            $mform->addRule(
                'startassist',
                get_string('invalidtimeformat', 'mod_interactivevideo'),
                'regex',
                '/^([0-9]{2}):([0-5][0-9]):([0-5][0-9])(\.\d{2})?$/',
                'client'
            );

            $mform->addElement(
                'text',
                'endassist',
                get_string('end', 'mod_interactivevideo'),
                [
                    'size' => '100',
                    'placeholder' => '00:00:00.00',
                    "data$bsaffix-toggle" => "tooltip",
                    "data$bsaffix-trigger" => "hover",
                    "data$bsaffix-placement" => "auto",
                    "data$bsaffix-boundary" => "viewport",
                    "data$bsaffix-title" => '💡' . get_string('endtip', 'mod_interactivevideo'),
                    "data$bsaffix-html" => "true",
                    'data-timestamp' => "true",
                ]
            );
            $mform->setType('endassist', PARAM_TEXT);
            $mform->setDefault('startassist', "00:00:00");
            $mform->addRule('endassist', null, 'required', null, 'client');
            $mform->addRule(
                'endassist',
                get_string('invalidtimeformat', 'mod_interactivevideo'),
                'regex',
                '/^([0-9]{2}):([0-5][0-9]):([0-5][0-9])(\.\d{2})?$/',
                'client'
            );
            // Tip.
            $mform->addElement(
                'static',
                'endtip',
                '',
                '<small class="text-muted"><i class="fa fa-stopwatch iv-mr-1"></i><span
                 id="videototaltime"></span></small>'
            );
        }

        $mform->addElement('hidden', 'starttime', 0);
        $mform->setType('starttime', PARAM_FLOAT);
        $mform->addElement('hidden', 'endtime', 0);
        $mform->setType('endtime', PARAM_FLOAT);
        $mform->addElement('hidden', 'totaltime', 0);
        $mform->setType('totaltime', PARAM_FLOAT);

        $mform->addElement('hidden', 'type');
        $mform->setType('type', PARAM_TEXT);

        // Adding the standard "intro" and "introformat" fields.
        $this->standard_intro_elements();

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

        // APPEARANCE AND BEHAVIOR SETTINGS.
        $mform->addElement('header', 'videodisplayoptions', get_string('appearanceandbehaviorsettings', 'mod_interactivevideo'));

        interactivevideo_appearanceandbehavior_form($mform, $current);

        // Additional settings from external plugins.
        if (!empty($this->subplugins)) {
            $mform->addElement('header', 'additionalsettings', get_string('additionalsettings', 'mod_interactivevideo'));
            $count = 0;
            foreach ($this->subplugins as $plugin) {
                if (method_exists($plugin, 'definition')) {
                    $additionalfields = $plugin::definition($mform, $current); // Should return true if it has added fields.
                    $count += $additionalfields ? 1 : 0;
                }
            }
            if ($count == 0) {
                $mform->removeElement('additionalsettings');
            }
        }

        // Add standard grade elements.
        $this->standard_grading_coursemodule_elements();
        interactivevideo_remove_scale_grade_option($this->_form);

        // Add standard elements.
        $this->standard_coursemodule_elements();
        $this->add_outcome_screen_elements();

        // Set default from course settings. Read through the database on a cold cache, as
        // interactivevideo_appearanceandbehavior_form() does, so both agree on whether the course has any.
        if (!$current->instance && get_config('mod_interactivevideo', 'enablecoursesettings')) {
            require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
            $settings = \interactivevideo_util::get_course_settings((int) $current->course);
            $coursecontext = \context_course::instance($current->course);
            if (!empty((array) $settings)) {
                $mform->setDefault('completionpercentage', $settings->completionpercentage);
                $extendedcompletion = json_decode($settings->extendedcompletion, true);
                if ($extendedcompletion) {
                    foreach ($extendedcompletion as $key => $value) {
                        $mform->setDefault($key, $value);
                    }
                }
                $mform->setDefault('displayasstartscreen', $settings->displayasstartscreen);
                $endscreenarray = [
                    'format' => FORMAT_HTML,
                ];
                $draftitemid = file_get_submitted_draft_itemid('endscreentext');
                $endscreenarray['itemid'] = $draftitemid;
                $endscreenarray['text'] = file_prepare_draft_area(
                    $draftitemid,
                    $coursecontext->id,
                    'mod_interactivevideo',
                    'endscreentext',
                    0,
                    ['subdirs' => 0],
                    $settings->endscreentext
                );

                $mform->setDefault('endscreentext', $endscreenarray);

                if ($settings->completionpercentage > 0) {
                    $mform->setDefault('completionpercentageenabled', 1);
                }
                $displayoptions = json_decode($settings->displayoptions, true);
                $mform->setDefaults($displayoptions);
                if ($displayoptions['usecustomposterimage']) {
                    $mform->setDefault('usecustomposterimage', 1);
                    // Set poster image.
                    $draftitemid = file_get_submitted_draft_itemid('posterimagefile') ?? 0;
                    file_prepare_draft_area(
                        $draftitemid,
                        $coursecontext->id,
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
                    $mform->setDefault('posterimagefile', $draftitemid);
                }
                $mform->setDefault('grade[modgrade_point]', $displayoptions['grade']);
            }
        }

        // Add standard buttons.
        $this->add_action_buttons();

        // Add the js.
        // The companion is asked only by a form that can show a Bunny Stream video at all.
        $previewbar = in_array('bunnystream', $videotypes) && \mod_interactivevideo\local\bunnystream::preview_bar_needed();
        $PAGE->requires->js_call_amd('mod_interactivevideo/mod_form', 'init', [$videotypes, $previewbar]);
    }

    /**
     * Custom validation should be added here
     * @param array $data
     * @param array $files
     */
    public function validation($data, $files) {
        global $USER;
        $suffix = '';
        if (method_exists($this, 'get_suffix')) {
            $suffix = $this->get_suffix();
        }
        $errors = [];

        // Make sure at least one automatic completion rule is enabled if completion is enabled.
        if (
            !empty($data['completion']) && $data['completion'] == COMPLETION_TRACKING_AUTOMATIC
            && !empty($data['completionunlocked'])
        ) {
            $hascompletion = false;
            if (isset($data['completionpercentageenabled' . $suffix]) && $data['completionpercentage' . $suffix] > 0) {
                $hascompletion = true;
            }

            // Watch till end.
            if (isset($data['watchtillend']) && $data['watchtillend'] == 1) {
                $hascompletion = true;
            }

            // Watched at least a percentage, measured by the server.
            if (self::watched_percent_posted($data, $suffix) > 0) {
                $hascompletion = true;
            }

            // Grade completion.
            if (isset($data['completionusegrade']) && $data['completionusegrade'] && $data['grade'] > 0) {
                $hascompletion = true;
            }

            // Completion on view.
            if (isset($data['completionview']) && $data['completionview'] == 1) {
                $hascompletion = true;
            }

            foreach ($this->subplugins as $plugin) {
                if (!method_exists($plugin, 'validation')) {
                    continue;
                }
                try {
                    $hascompletion = $plugin::completion_rule_enabled($data, $suffix) ? true : $hascompletion;
                } catch (Exception $e) {
                    continue;
                }
            }

            if (!$hascompletion) {
                $errors['completion'] = get_string('atleastonecompletionrule', 'mod_interactivevideo');
            }
        }

        // Grade must be greater than 0.
        if ($data['grade'] < 0) {
            $errors['grade'] = get_string('gradenonzero', 'mod_interactivevideo');
        }

        // Gradepass must be less than or equal to grade.
        if ($data['grade'] > 0 && $data['gradepass'] > $data['grade']) {
            $errors['gradepass'] = get_string('gradepassgreaterthangrade', 'grades', $data['grade']);
        }

        // Completion percentage must be between 1 and 100.
        if (isset($data['completionpercentageenabled' . $suffix])) {
            if (($data['completionpercentage' . $suffix] <= 0 || $data['completionpercentage' . $suffix] > 100)) {
                $errors['completionpercentagegroup' . $suffix] = get_string('completionpercentageerror', 'mod_interactivevideo');
            }
        }

        // The measured percentage is a whole number from 1 to 100, and only a video of the site's Bunny Stream library is
        // measured: for any other the rule could never be met.
        if (!empty($data['watchedpercentenabled' . $suffix])) {
            $watched = (int) ($data['watchedpercent' . $suffix] ?? 0);
            $watchedgroup = 'completionwatchedpercentgroup' . $suffix;
            if ($watched < 1 || $watched > 100) {
                $errors[$watchedgroup] = get_string('completionpercentageerror', 'mod_interactivevideo');
            } else if (
                \mod_interactivevideo\local\bunnystream::posted_upload($data) === null
                && \mod_interactivevideo\local\bunnystream::own_guid((string) ($data['videourl'] ?? '')) === null
            ) {
                $errors[$watchedgroup] = get_string('completionwatchedpercent_notbunny', 'mod_interactivevideo');
            }
        }

        // If the source is url, type is required.
        if ($data['source'] == 'url' && empty($data['type'])) {
            $errors['videourl'] = get_string('novideourl', 'mod_interactivevideo');
        }

        // A new draft becomes the video only through the resumable upload and, replacing the video of an activity
        // with interactions, only if it keeps the duration. lib.php decides again on save, on the same predicates
        // (any source but a URL, a draft item other than the one the activity names).
        $newdraft = !$this->_cm || ($this->current->video ?? '') != $data['video'];
        if (($data['source'] ?? null) != 'url' && !empty($data['video']) && $newdraft) {
            $held = [];
            if ($this->_cm) {
                $held = save_guard::held_hashes(context_module::instance($this->_cm->id), 'mod_interactivevideo', 'video', 0);
            }
            [$refusal, , $detail] = save_guard::decide(
                (int) $USER->id,
                (int) $this->get_course()->id,
                (int) $data['video'],
                $held,
                $this->_cm ? (int) $this->_instance : 0,
                true
            );
            if ($refusal !== null) {
                $errors['upload'] = save_guard::message($refusal, $detail);
            }
        }

        // A video of the site's Bunny Stream library, uploaded or typed, is stored only under local\bunnystream's rule.
        $bunnyupload = \mod_interactivevideo\local\bunnystream::posted_upload($data);
        $sourcevideo = \mod_interactivevideo\local\videosource\dispatch::posted_video($data);
        $errors = array_merge($errors, \mod_interactivevideo\local\videosource\dispatch::validate(
            $data,
            (int) $this->get_course()->id,
            (int) $this->_instance
        ));
        if ($bunnyupload !== null || $data['source'] != 'file') {
            $refusal = \mod_interactivevideo\local\bunnystream::video_refusal(
                $bunnyupload,
                $bunnyupload !== null
                    ? \mod_interactivevideo\local\bunnystream::upload_url($bunnyupload)
                    : (string) ($data['videourl'] ?? ''),
                (int) $this->get_course()->id,
                (int) $USER->id,
                (int) $this->_instance
            );
            if ($refusal !== null) {
                $errors[$bunnyupload !== null ? 'upload' : 'videourl'] = get_string($refusal, 'mod_interactivevideo');
            }
        }
        if ($bunnyupload === null && $sourcevideo === null && $data['source'] == 'file') {
            // If source is file, video file must be uploaded.
            if (empty($data['video'])) {
                $errors['upload'] = get_string('novideofile', 'mod_interactivevideo');
            }
        } else if ($bunnyupload === null && $sourcevideo === null) {
            // If source is url, video url must be provided.
            if (empty($data['videourl'])) {
                $errors['videourl'] = get_string('novideourl', 'mod_interactivevideo');
            } else if (\mod_interactivevideo\local\external_url::is_refused($data['videourl'])) {
                $errors['videourl'] = get_string('videourlnothttp', 'mod_interactivevideo');
            }
        }

        // End time must be greater than 0 & greater than start.
        if ($data['endtime'] < $data['starttime']) {
            $errors['endassist'] = get_string('endtimegreaterstarttime', 'mod_interactivevideo');
        }

        $endtime = explode(':', $data['endassist']);
        $endtime = (int)$endtime[0] * 3600 + (int)$endtime[1] * 60 + (float)$endtime[2] * 1;
        // Roundend to 2 decimal places.
        $endtime = round($endtime, 2, PHP_ROUND_HALF_DOWN);
        $data['endtime'] = round($data['endtime'], 2, PHP_ROUND_HALF_DOWN);
        if ($endtime - $data['endtime'] != 0) {
            $errors['endassist'] = get_string('invalidtimeformat', 'mod_interactivevideo');
        }

        $starttime = explode(':', $data['startassist']);
        $starttime = (int)$starttime[0] * 3600 + (int)$starttime[1] * 60 + (float)$starttime[2] * 1;
        // Roundend to 2 decimal places.
        $starttime = round($starttime, 2, PHP_ROUND_HALF_DOWN);
        $data['starttime'] = round($data['starttime'], 2, PHP_ROUND_HALF_DOWN);
        if ($starttime - $data['starttime'] != 0) {
            $errors['startassist'] = get_string('invalidtimeformat', 'mod_interactivevideo');
        }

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

        foreach ($this->subplugins as $plugin) {
            if (!method_exists($plugin, 'validation')) {
                continue;
            }
            try {
                $errors = $plugin::validation($data, $files, $errors, $suffix);
            } catch (Exception $e) {
                continue;
            }
        }

        return $errors;
    }

    /**
     * Adds the outcome screen settings to the standard Outcomes section.
     *
     * Core builds that section, so the elements are moved into it rather than appended
     * after it. With outcomes off site-wide, or none available in the course, there is no
     * section and nothing to add.
     *
     * @return void
     */
    protected function add_outcome_screen_elements() {
        $mform = $this->_form;
        if (!$mform->elementExists('modoutcomes') || !$mform->elementExists('modstandardelshdr')) {
            return;
        }

        // Grouped under one label so the pair reads as settings about the outcomes above,
        // rather than as two more outcomes to tick.
        $checkboxes = [];
        $checkboxes[] = $mform->createElement(
            'advcheckbox',
            'showoutcomesonstartscreen',
            '',
            get_string('showoutcomesonstartscreen', 'mod_interactivevideo'),
            null,
            [0, 1]
        );
        $checkboxes[] = $mform->createElement(
            'advcheckbox',
            'showoutcomesonendscreen',
            '',
            get_string('showoutcomesonendscreen', 'mod_interactivevideo'),
            null,
            [0, 1]
        );

        $checkboxes[] = $mform->createElement(
            'advcheckbox',
            'showoutcomesonreport',
            '',
            get_string('showoutcomesonreport', 'mod_interactivevideo'),
            null,
            [0, 1]
        );

        $group = $mform->createElement(
            'group',
            'showoutcomesgroup',
            get_string('showoutcomes', 'mod_interactivevideo'),
            $checkboxes,
            ' ',
            false
        );
        $mform->insertElementBefore($group, 'modstandardelshdr');
        $mform->addHelpButton('showoutcomesgroup', 'showoutcomes', 'mod_interactivevideo');

        foreach (['showoutcomesonstartscreen', 'showoutcomesonendscreen', 'showoutcomesonreport'] as $name) {
            $mform->setType($name, PARAM_INT);
            $mform->setDefault($name, 0);
        }
    }

    /**
     * Prepare data before applying to populating form.
     * @param array $defaultvalues
     */
    public function data_preprocessing(&$defaultvalues) {
        $gradefieldname = \core_grades\component_gradeitems::get_field_name_for_itemnumber('mod_interactivevideo', 0, 'grade');
        if (isset($defaultvalues[$gradefieldname]) && (int) $defaultvalues[$gradefieldname] < 0) {
            $defaultvalues[$gradefieldname] = 0;
        }

        if ($this->current->instance) {
            $suffix = '';
            if (method_exists($this, 'get_suffix')) {
                $suffix = $this->get_suffix();
            }
            // Handle end screen.
            $text = $defaultvalues['endscreentext'] ?? '';
            $defaultvalues['endscreentext'] = [];
            $draftitemid = file_get_submitted_draft_itemid('endscreentext');
            $defaultvalues['endscreentext']['format'] = FORMAT_HTML;
            $defaultvalues['endscreentext']['itemid'] = $draftitemid;
            $defaultvalues['endscreentext']['text'] = file_prepare_draft_area(
                $draftitemid,
                $this->context->id,
                'mod_interactivevideo',
                'endscreentext',
                0,
                ['subdirs' => 0],
                $text
            );

            // Set file to be used as poster image.
            $draftitemid = file_get_submitted_draft_itemid('posterimagefile') ?? 0;
            file_prepare_draft_area($draftitemid, $this->context->id, 'mod_interactivevideo', 'posterimage', 0, [
                'subdirs' => 0,
                'maxfiles' => 1,
                'maxbytes' => 500 * 1024,
                'accepted_types' => ['web_image'],
                'return_types' => FILE_INTERNAL,
            ]);
            $defaultvalues['posterimagefile'] = $draftitemid;

            // Handle display options.
            $displayoptions = [
                'showoutcomesonstartscreen',
                'showoutcomesonendscreen',
                'showoutcomesonreport',
                'showdescriptiononheader',
                'darkmode',
                'usefixedratio',
                'alignindicator',
                'autohidecontrols',
                'theme',
                'distractionfreemode',
                'startscreenonly',
                'usecustomposterimage',
                'displayinline',
                'launchinpopup',
                'cardsize',
                'posterimagesize',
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
                    in_array($option, [
                        'beforecompletion',
                        'aftercompletion',
                        'beforecompletionbehavior',
                        'aftercompletionbehavior',
                    ]) && $defaultvalues[$option] == 0
                ) {
                    $defaultvalues[$option] = [];
                }
            }

            // Backward compatibility.
            $mapping = [
                'disablechapternavigation' => [
                    'beforecompletion.chaptertoggle',
                    'aftercompletion.chaptertoggle',
                    function ($v) {
                        return $v ? 0 : 1;
                    },
                ],
                'useoriginalvideocontrols' => [
                    'beforecompletion.useoriginalvideocontrols',
                    'aftercompletion.useoriginalvideocontrols',
                ],
                'hidemainvideocontrols' => ['beforecompletion.hidemainvideocontrols', 'aftercompletion.hidemainvideocontrols'],
                'hideinteractions' => ['beforecompletion.interactionbar', 'aftercompletion.interactionbar', function ($v) {
                    return $v ? 0 : 1;
                }],
                'preventseeking' => ['beforecompletionbehavior.preventseeking', 'aftercompletionbehavior.preventseeking'],
                'preventskipping' => ['beforecompletionbehavior.preventskipping', 'aftercompletionbehavior.preventskipping'],
                'disableinteractionclick' => [
                    'beforecompletionbehavior.disableinteractionclick',
                    'aftercompletionbehavior.disableinteractionclick',
                ],
                'disableinteractionclickuntilcompleted' => [
                    'beforecompletionbehavior.disableinteractionclickuntilcompleted',
                    'aftercompletionbehavior.disableinteractionclickuntilcompleted',
                ],
            ];
            foreach ($mapping as $key => $targets) {
                if (isset($defaultdisplayoptions[$key])) {
                    $value = $defaultdisplayoptions[$key];
                    if (isset($targets[2]) && is_callable($targets[2])) {
                        $value = $targets[2]($value);
                    }
                    foreach (array_slice($targets, 0, 2) as $target) {
                        [$group, $field] = explode('.', $target);
                        $defaultvalues[$group][$field] = $value;
                    }
                }
            }

            // Handle completion requirements.
            $defaultvalues['completionpercentageenabled' . $suffix] =
                !empty($defaultvalues['completionpercentage' . $suffix]) ? 1 : 0;
            if (empty($defaultvalues['completionpercentage' . $suffix])) {
                $defaultvalues['completionpercentage' . $suffix] = 0;
            }

            // Watch till end completion.
            if (isset($defaultvalues['extendedcompletion'])) {
                $customcompletion = json_decode($defaultvalues['extendedcompletion'], true);
                if (isset($customcompletion['watchtillend']) && $customcompletion['watchtillend'] == 1) {
                    $defaultvalues['watchtillend' . $suffix] = 1;
                } else {
                    $defaultvalues['watchtillend' . $suffix] = 0;
                }
            } else {
                $defaultvalues['watchtillend' . $suffix] = 0;
            }

            // Watched at least a percentage, measured by the server.
            $customcompletion = json_decode((string) ($defaultvalues['extendedcompletion'] ?? ''), true);
            $watched = is_array($customcompletion) && is_numeric($customcompletion['watchedpercent'] ?? null)
                ? (int) $customcompletion['watchedpercent'] : 0;
            $defaultvalues['watchedpercentenabled' . $suffix] = $watched > 0 ? 1 : 0;
            $defaultvalues['watchedpercent' . $suffix] = $watched > 0 ? $watched : '';

            // Handle subplugin.
            foreach ($this->subplugins as $plugin) {
                if (!method_exists($plugin, 'data_preprocessing')) {
                    continue;
                }
                try {
                    $plugin::data_preprocessing($defaultvalues, $suffix);
                } catch (Exception $e) {
                    continue;
                }
            }
        }
    }

    /**
     * Custom completion rules should be added here
     *
     * @return array Contains the names of the added form elements
     */
    public function add_completion_rules() {
        global $CFG;
        $bsaffix = $CFG->branch >= 500 ? '-bs' : '';
        $mform = $this->_form;
        $suffix = '';
        if (method_exists($this, 'get_suffix')) {
            $suffix = $this->get_suffix();
        }
        $group = [];
        $completionpercentageenabledel = 'completionpercentageenabled' . $suffix;
        $group[] = &$mform->createElement(
            'checkbox',
            $completionpercentageenabledel,
            '',
            get_string('minimumcompletionpercentage', 'interactivevideo')
        );
        $completionpercentageel = 'completionpercentage' . $suffix;
        $group[] = &$mform->createElement('text', $completionpercentageel, '', ['size' => 3]);
        $mform->setType($completionpercentageel, PARAM_INT);
        $group[] = &$mform->createElement(
            'html',
            "<span class=\"btn\" data$bsaffix-html=\"true\" data$bsaffix-toggle=\"tooltip\" "
                . "data$bsaffix-placement=\"right\" data$bsaffix-title=\""
                . get_string('completionpercentagehelp', 'mod_interactivevideo')
                . "\"><i class=\"fa fa-circle-question\"></i></span>"
        );
        $completionpercentagegroupel = 'completionpercentagegroup' . $suffix;
        $mform->addGroup($group, $completionpercentagegroupel, '', ' ', false);
        $mform->disabledIf($completionpercentageel, $completionpercentageenabledel, 'notchecked');

        $group = [];
        $group[] = &$mform->createElement(
            'checkbox',
            'watchtillend' . $suffix,
            '',
            get_string('completionwatchtillend', 'interactivevideo')
        );
        $mform->setType('watchtillend' . $suffix, PARAM_INT);
        $mform->addGroup($group, 'completionwatchtillendgroup' . $suffix, '', ' ', false);

        // What the server measured of a Bunny Stream library video ({@see \mod_interactivevideo\local\watch\recorder}).
        $watchedenabledel = 'watchedpercentenabled' . $suffix;
        $watchedel = 'watchedpercent' . $suffix;
        $group = [];
        $watchedlabel = get_string('completionwatchedpercent', 'interactivevideo');
        $group[] = &$mform->createElement('checkbox', $watchedenabledel, '', $watchedlabel);
        $group[] = &$mform->createElement('text', $watchedel, '', ['size' => 3]);
        $mform->setType($watchedel, PARAM_INT);
        $watchedgroupel = 'completionwatchedpercentgroup' . $suffix;
        $mform->addGroup($group, $watchedgroupel, '', ' ', false);
        $mform->addHelpButton($watchedgroupel, 'completionwatchedpercent', 'interactivevideo');
        $mform->disabledIf($watchedel, $watchedenabledel, 'notchecked');

        $return = [$completionpercentagegroupel, 'completionwatchtillendgroup' . $suffix, $watchedgroupel];
        // Get other elements from plugins.
        foreach ($this->subplugins as $class) {
            if (!method_exists($class, 'customcompletion_definition')) {
                continue;
            }
            try {
                $els = $class::customcompletion_definition($mform, $suffix);
                $return = array_merge($return, $els);
            } catch (Exception $e) {
                continue;
            }
        }
        return $return;
    }

    /**
     * Determines if completion is enabled for this module.
     *
     * @param array $data
     * @return bool
     */
    public function completion_rule_enabled($data) {
        $hascompletion = false;
        $suffix = '';
        if (method_exists($this, 'get_suffix')) {
            $suffix = $this->get_suffix();
        }
        // Default completion.
        if (isset($data['completionpercentageenabled' . $suffix]) && $data['completionpercentage' . $suffix] > 0) {
            $hascompletion = true;
        }

        // Watch till end completion.
        if (isset($data['watchtillend' . $suffix]) && $data['watchtillend' . $suffix] == 1) {
            $hascompletion = true;
        }

        // Watched at least a percentage, measured by the server.
        if (self::watched_percent_posted($data, $suffix) > 0) {
            $hascompletion = true;
        }

        // Get other elements from plugins that extends ivhascompletion.
        foreach ($this->subplugins as $class) {
            if (!method_exists($class, 'completion_rule_enabled')) {
                continue;
            }
            try {
                $hascompletion = $class::completion_rule_enabled($data, $suffix) ? true : $hascompletion;
            } catch (Exception $e) {
                continue;
            }
        }
        return $hascompletion;
    }

    /**
     * The measured percentage the form asks for: the number when its box is ticked and it is 1 to 100, else 0.
     *
     * @param array $data The submitted data.
     * @param string $suffix The completion elements' suffix.
     * @return int
     */
    private static function watched_percent_posted(array $data, string $suffix): int {
        if (empty($data['watchedpercentenabled' . $suffix])) {
            return 0;
        }
        $watched = (int) ($data['watchedpercent' . $suffix] ?? 0);
        return $watched >= 1 && $watched <= 100 ? $watched : 0;
    }

    /**
     * Custom data should be added here
     * @param stdClass $data
     */
    public function data_postprocessing($data) {
        \mod_interactivevideo\local\bunnystream::store_as_link($data);
        \mod_interactivevideo\local\videosource\dispatch::store_posted($data);
        $suffix = '';
        if (method_exists($this, 'get_suffix')) {
            $suffix = $this->get_suffix();
        }
        if (!empty($data->completionunlocked)) {
            $completion = isset($data->{'completion'}) ? $data->{'completion'} : 0;
            $autocompletion = !empty($completion) && $completion == COMPLETION_TRACKING_AUTOMATIC;
            if ($autocompletion) {
                if (empty($data->{'completionpercentageenabled' . $suffix}) && $autocompletion) {
                    $data->{'completionpercentage'} = 0;
                }

                $customcompletion = [];
                // Watch till end completion.
                if (isset($data->{'watchtillend' . $suffix}) && $data->{'watchtillend' . $suffix} == 1) {
                    $customcompletion['watchtillend'] = 1;
                }
                $watched = self::watched_percent_posted((array) $data, $suffix);
                if ($watched > 0) {
                    $customcompletion['watchedpercent'] = $watched;
                }
                foreach ($this->subplugins as $class) {
                    if (!method_exists($class, 'data_postprocessing')) {
                        continue;
                    }
                    try {
                        $customcompletion = $class::data_postprocessing($data, $customcompletion, $suffix);
                    } catch (Exception $e) {
                        continue;
                    }
                }

                $data->{'extendedcompletion'} = json_encode($customcompletion);
            } else {
                $data->{'extendedcompletion'} = '';
            }
        }
    }
}
