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

/**
 * Class base_form
 *
 * @package    mod_interactivevideo
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class base_form extends \core_form\dynamic_form {
    /** @var bool Whether the outcomes section has been added to this form. */
    protected $outcomesectionadded = false;

    /** @var string[] Keys of the completion tracking options this form offers. */
    protected $completiontrackingoptions = [];

    /** @var \stdClass|null Memoised course module the interaction belongs to. */
    protected $targetcm = null;

    /** @var \context_module|null Memoised module context of that course module. */
    protected $targetcontext = null;

    /** @var \stdClass|null Memoised stored interaction (id, annotationid, type) when editing one. */
    protected $targetitem = null;

    /** @var string|null Memoised interaction type, see authoritative_type(). */
    protected $targettype = null;

    /** @var string[] Keys of the posted advanced JSON that are never merged into the form data. */
    protected const RESERVED_ADVANCED_KEYS = ['id', 'annotationid', 'cmid', 'courseid', 'contextid', 'type'];

    /**
     * Resolve the interactive video this interaction belongs to, from the interaction itself.
     *
     * Core does not resend the JS arguments on the submit leg: contextid, annotationid, courseid and
     * cmid all arrive as hidden inputs the browser can edit, so none of them may decide where a row
     * is written. Editing an existing interaction, the row's own annotationid decides and a posted one
     * is ignored. Creating one, the posted annotationid (an interactivevideo instance id, not a course
     * module id) names the activity, and the capability is then checked against that activity.
     *
     * Memoised: reached from the dynamic_form constructor, from definition() and once per editor
     * through editor_options().
     *
     * @return \stdClass The course module record.
     */
    protected function get_target_cm(): \stdClass {
        global $CFG;
        if ($this->targetcm === null) {
            // The interactivevideo_util class lives in locallib.php and is not autoloaded.
            require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
            $id = $this->optional_param('id', 0, PARAM_INT);
            if ($id > 0) {
                [$this->targetitem, $this->targetcm, $this->targetcontext] = \interactivevideo_util::resolve_item_context($id);
            } else {
                $annotationid = $this->optional_param('annotationid', 0, PARAM_INT);
                [$this->targetcm, $this->targetcontext] =
                    \interactivevideo_util::resolve_instance_context($annotationid);
            }
        }
        return $this->targetcm;
    }

    /**
     * The values every write here must use, whatever the request asked for.
     *
     * The same four fields this plugin's restore step rebuilds rather than trusts
     * (backup/moodle2/restore_interactivevideo_stepslib.php). contextid is a stored column that the
     * content types render the interaction's files from, so a row written with a foreign context
     * serves its files out of that context. The type is the fifth: it picks the content type that
     * renders and grades the row, see authoritative_type(). The id is the row the form was opened for,
     * or 0 when it creates one: the content types' own saves pick the row to update from it.
     *
     * @return array Field name => value, keyed as the interactivevideo_items columns.
     */
    protected function authoritative_fields(): array {
        $cm = $this->get_target_cm();
        return [
            'id' => $this->targetitem !== null ? (int) $this->targetitem->id : 0,
            'annotationid' => (int) $cm->instance,
            'cmid' => (int) $cm->id,
            'courseid' => (int) $cm->course,
            'contextid' => (int) $this->targetcontext->id,
            'type' => $this->authoritative_type(),
        ];
    }

    /**
     * The interaction type this form writes, never the one the browser posted.
     *
     * Editing, the stored row's type: only the form registered for that type may open the row
     * ({@see self::require_registered_form()}), and process_dynamic_submission() writes this type again after
     * a content type's own get_data() has run, so a form cannot turn an interaction into another type.
     * Creating, the type whose content type declares this form class. A form no enabled content type
     * declares gets the empty type, which require_usable_type() refuses on save.
     *
     * @return string The interaction type name.
     */
    protected function authoritative_type(): string {
        if ($this->targettype === null) {
            $this->get_target_cm();
            $this->targettype = '';
            if ($this->targetitem !== null) {
                $this->targettype = (string) $this->targetitem->type;
            } else {
                foreach (\interactivevideo_util::get_all_activitytypes_unfiltered() as $properties) {
                    if (ltrim((string) ($properties['form'] ?? ''), '\\') === static::class) {
                        $this->targettype = (string) $properties['name'];
                        break;
                    }
                }
            }
        }
        return $this->targettype;
    }

    /**
     * Returns form context
     *
     * Derived from the interaction being written, never from a contextid in the request.
     *
     * @return \context
     */
    protected function get_context_for_dynamic_submission(): \context {
        $this->get_target_cm();
        return $this->targetcontext;
    }

    /**
     * Checks access for dynamic submission
     *
     * mod/interactivevideo:edit, as every authoring endpoint and interactions.php require.
     * Not :addinstance, a course-level capability about creating activities, which a module context
     * inherits from its course.
     */
    protected function check_access_for_dynamic_submission(): void {
        \mod_interactivevideo\local\coursestaff::require_staff(
            $this->get_context_for_dynamic_submission(),
            'mod/interactivevideo:edit'
        );
        $this->require_registered_form();
    }

    /**
     * Refuse this class unless it is a content type's form, and on edit the one registered for the row's type.
     *
     * The browser names the form class, and every save writes what that class collected: a form of
     * another type would rewrite the row in its own shape, and this class, which declares no field,
     * would blank it. Creating, a subclass no content type declares is left to require_usable_type(),
     * which refuses its empty type on save.
     *
     * @return void
     * @throws \moodle_exception nopermissionform, core's refusal of a form class.
     */
    protected function require_registered_form(): void {
        $this->get_target_cm();
        $refused = static::class === self::class;
        if (!$refused && $this->targetitem !== null) {
            $refused = $this->registered_form_class((string) $this->targetitem->type) !== static::class;
        }
        if ($refused) {
            throw new \moodle_exception('nopermissionform', 'core_form');
        }
    }

    /**
     * The form class the content type of an interaction type declares.
     *
     * @param string $type The interaction type name.
     * @return string|null The class name without a leading backslash; null when no enabled content type has that name.
     */
    protected function registered_form_class(string $type): ?string {
        foreach (\interactivevideo_util::get_all_activitytypes_unfiltered() as $properties) {
            if ((string) ($properties['name'] ?? '') === $type) {
                return ltrim((string) ($properties['form'] ?? ''), '\\');
            }
        }
        return null;
    }

    /**
     * Return the submitted data with the fields that decide where the row lands forced.
     *
     * Forced here rather than in process_dynamic_submission(): several content types, richtext among
     * them, reimplement that method without calling parent, but every one starts from get_data().
     * Keep the signature formslib's (no parameters, no return type): the content types that override
     * get_data() call parent first.
     *
     * The type is checked here for the same reason: a save of a type that is not activated, or of a form
     * no enabled content type declares (the empty type), is refused before any content type writes. Only
     * a submission reaches this point, so opening an existing interaction of a locked type still works.
     *
     * @return \stdClass|null The submitted data, or null when the form did not validate.
     * @throws \moodle_exception contenttypeunknown or contenttypenotusable, from require_usable_type().
     */
    public function get_data() {
        global $CFG;
        $data = parent::get_data();
        if ($data === null) {
            return null;
        }
        foreach ($this->authoritative_fields() as $field => $value) {
            $data->{$field} = $value;
        }
        // The interactivevideo_util class lives in locallib.php and is not autoloaded.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        \interactivevideo_util::require_usable_type($this->authoritative_type());
        return $data;
    }

    /**
     * Sets data for dynamic submission
     */
    public function set_data_for_dynamic_submission(): void {
        $data = new \stdClass();
        $this->set_data($data);
    }

    /**
     * Sets default data for the form
     * Other forms can use this method to set default data
     *
     * @return \stdClass
     */
    public function set_data_default() {
        global $DB;
        $data = new \stdClass();
        $data->id = $this->optional_param('id', 0, PARAM_INT);
        $data->timestampassist = $this->optional_param('timestampassist', '00:00:00', PARAM_TEXT);

        /* Derived on the display leg too: the content types prepare their draft file areas from
           $data->contextid here, and a save leg resolving a different context would lose the files.
           standard_elements() renders these as the hidden inputs the browser posts back. */
        foreach ($this->authoritative_fields() as $field => $value) {
            $data->{$field} = $value;
        }
        $data->contentform = $this->optional_param('content', '', PARAM_RAW);
        $data->iframeurl = $this->optional_param('iframeurl', '', PARAM_TEXT);
        $data->displayoptions = $this->optional_param('displayoptions', 'popup', PARAM_TEXT);
        $data->contentid = $this->optional_param('contentid', null, PARAM_INT);
        $data->completiontracking = $this->optional_param('completiontracking', null, PARAM_TEXT);
        $data->xp = $this->optional_param('xp', null, PARAM_INT);
        $data->start = $this->optional_param('start', '00:00:00', PARAM_TEXT);
        $data->end = $this->optional_param('end', '00:00:00', PARAM_TEXT);
        $data->hascompletion = $this->optional_param('hascompletion', 0, PARAM_INT);
        $data->intg1 = $this->optional_param('intg1', null, PARAM_RAW);
        $data->intg2 = $this->optional_param('intg2', null, PARAM_RAW);
        $data->intg3 = $this->optional_param('intg3', null, PARAM_RAW);
        $data->char1 = $this->optional_param('char1', null, PARAM_RAW);
        $data->char2 = $this->optional_param('char2', null, PARAM_RAW);
        $data->char3 = $this->optional_param('char3', null, PARAM_RAW);
        $data->text1 = $this->optional_param('text1', '', PARAM_RAW);
        $data->text2 = $this->optional_param('text2', '', PARAM_RAW);
        $data->text3 = $this->optional_param('text3', '', PARAM_RAW);
        $data->requiremintime = $this->optional_param('requiremintime', 0, PARAM_INT);
        if ($data->completiontracking == 'view') {
            $data->requiremintimeview = $this->optional_param('requiremintime', 0, PARAM_INT);
            $data->requiremintime = 0;
        }
        $advancedsettings = json_decode($this->optional_param('advanced', '', PARAM_RAW) ?: '{}');
        // Getting the course defaults if it is a new item.
        if ($data->id == 0) {
            $courseid = $data->courseid;
            $type = $data->type;
            $defaults = $DB->get_record('interactivevideo_defaults', [
                'courseid' => $courseid,
                'type' => $type,
            ], '*', IGNORE_MISSING);

            if ($defaults) {
                // Change $data to match the defaults (key => value).
                foreach ($defaults as $key => $value) {
                    $data->{$key} = $value;
                }
                if ($defaults->completiontracking == 'view') {
                    $data->requiremintimeview = $defaults->requiremintime;
                    $data->requiremintime = 0;
                }
            }
            $data->id = 0; // Reset id to 0 for new item.
            $advancedsettings = json_decode($defaults->advanced ?? '{}');
            // Remove the advanced field from the data, it will be processed later.
            unset($data->advanced);

            /* Merging the defaults record overwrote every column it shares with an interaction (courseid,
               and any added later), so the authoritative fields go back on top. */
            foreach ($this->authoritative_fields() as $field => $value) {
                $data->{$field} = $value;
            }
        }

        $data->timestamp = $this->optional_param('timestamp', 1, PARAM_FLOAT);
        $data->title = $this->optional_param('title', '', PARAM_TEXT);

        // Advanced settings: is a single field that contains all the advanced settings.
        if (is_object($advancedsettings)) {
            foreach ($advancedsettings as $key => $value) {
                if (!in_array((string) $key, static::RESERVED_ADVANCED_KEYS, true)) {
                    $data->{$key} = $value;
                }
            }
        }
        /* The posted JSON is the browser's, and the content types prepare their draft areas from
           $data->contextid and $data->id right after this: only the derived values may reach them. */
        foreach ($this->authoritative_fields() as $field => $value) {
            $data->{$field} = $value;
        }
        $data->id = $this->targetitem !== null ? (int) $this->targetitem->id : 0;
        $data = \mod_interactivevideo\local\outcome_mapping::flatten_for_form(
            $data,
            'interactivevideo',
            (int) ($data->annotationid ?? 0)
        );
        return $data;
    }

    /**
     * Form definition
     */
    public function definition() {
        $mform = $this->_form;
    }

    /**
     * Pre processing data before saving to database
     *
     * @param \stdClass $data
     * @return \stdClass
     */
    public function pre_processing_data($data) {
        // Some interaction types do not expose completion tracking. Treat an omitted
        // value as "none" rather than reading an undefined submitted property.
        $completiontracking = $data->completiontracking ?? 'none';
        if ($completiontracking == 'none') {
            $data->xp = 0;
            $data->hascompletion = 0;
        } else {
            $data->hascompletion = 1;
        }
        if ($completiontracking == 'view' && isset($data->requiremintimeview)) {
            $data->requiremintime = $data->requiremintimeview;
        }
        return $data;
    }

    /**
     * Process dynamic submission
     *
     * @return \stdClass
     */
    public function process_dynamic_submission() {
        global $CFG, $DB;
        // We're going to submit the data to database. If id is not 0, we're updating an existing record.
        $fromform = $this->get_data();
        /* Pinned again here because a content type's get_data() runs after the parent's and may set them
           (local_ivtranscript and local_ivaudiotrack set the type): the row written is the one authorised,
           and keeps its type. */
        $fromform->id = $this->targetitem !== null ? (int) $this->targetitem->id : 0;
        $fromform->type = $this->authoritative_type();

        $fromform = $this->pre_processing_data($fromform);
        $fromform->advanced = $this->process_advanced_settings($fromform);
        if ($fromform->id > 0) {
            $fromform->timemodified = time();
            $DB->update_record('interactivevideo_items', $fromform);
        } else {
            $fromform->timecreated = time();
            $fromform->timemodified = $fromform->timecreated;
            $fromform->id = $DB->insert_record('interactivevideo_items', $fromform);
        }
        /* Content types that override process_dynamic_submission() without calling parent call
           this public helper themselves. interactivevideo_util lives in locallib.php, not autoloaded. */
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        \interactivevideo_util::invalidate_items_cache($fromform->annotationid);

        return $fromform;
    }

    /**
     * Process advanced settings
     *
     * @param \stdClass $data
     * @return string
     */
    public function process_advanced_settings($data) {
        global $DB;
        $advancedsettings = new \stdClass();
        $advancedsettings->deletebeforecomplete = isset($data->deletebeforecomplete) ? $data->deletebeforecomplete : 0;
        $advancedsettings->deleteaftercomplete = isset($data->deleteaftercomplete) ? $data->deleteaftercomplete : 0;
        $advancedsettings->autolaunch = isset($data->autolaunch) ? $data->autolaunch : 1;
        $advancedsettings->visiblebeforecompleted = isset($data->visiblebeforecompleted) ? $data->visiblebeforecompleted : 1;
        $advancedsettings->visibleaftercompleted = isset($data->visibleaftercompleted) ? $data->visibleaftercompleted : 1;
        $advancedsettings->clickablebeforecompleted = isset($data->clickablebeforecompleted) ? $data->clickablebeforecompleted : 1;
        $advancedsettings->clickableaftercompleted = isset($data->clickableaftercompleted) ? $data->clickableaftercompleted : 1;
        $advancedsettings->replaybehavior = isset($data->replaybehavior) ? $data->replaybehavior : 1;
        $advancedsettings->advdismissible = isset($data->advdismissible) ? $data->advdismissible : 1;
        $advancedsettings->advskippable = isset($data->advskippable) ? $data->advskippable : 1;

        // Outcome links. The stored row is read back so a changed mapping can queue a rating
        // pass over everyone's existing progress.
        $instanceid = (int) ($data->annotationid ?? 0);
        $old = !empty($data->id)
            ? $DB->get_record('interactivevideo_items', ['id' => $data->id], 'id, advanced, xp', IGNORE_MISSING)
            : null;
        $mapping = \mod_interactivevideo\local\outcome_mapping::collect_from_form(
            $data,
            'interactivevideo',
            $instanceid,
            $old ? $old->advanced : null
        );
        \mod_interactivevideo\local\outcome_mapping::encode($advancedsettings, $mapping);
        \mod_interactivevideo\local\outcome_mapping::queue_backfill_if_changed(
            'interactivevideo',
            $instanceid,
            $old ? $old->advanced : null,
            $mapping,
            $old ? $old->xp : null,
            $data->xp ?? null
        );
        return json_encode($advancedsettings);
    }

    /**
     * Used to set the form elements for the standard fields
     * @param bool $section Whether to add the General section header
     * that are common to all interactions
     */
    public function standard_elements($section = true) {
        $mform = &$this->_form;
        $attributes = $mform->getAttributes();
        $attributes['data-name'] = 'interaction-form';
        $mform->setAttributes($attributes);
        $mform->addElement('hidden', 'contextid', null);
        $mform->setType('contextid', PARAM_INT);

        $mform->addElement('hidden', 'type', null);
        $mform->setType('type', PARAM_TEXT);

        $mform->addElement('hidden', 'id', null);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('hidden', 'courseid', null);
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('hidden', 'cmid', null);
        $mform->setType('cmid', PARAM_INT);

        $mform->addElement('hidden', 'annotationid', null);
        $mform->setType('annotationid', PARAM_INT);

        $mform->addElement('hidden', 'hascompletion', null);
        $mform->setType('hascompletion', PARAM_INT);

        $mform->addElement('hidden', 'start', null);
        $mform->setType('start', PARAM_TEXT);
        $mform->setDefault('start', $this->optional_param('start', '00:00:00.00', PARAM_TEXT));

        $mform->addElement('hidden', 'end', null);
        $mform->setType('end', PARAM_TEXT);
        $mform->setDefault('end', $this->optional_param('end', '00:00:00.00', PARAM_TEXT));

        $mform->addElement('hidden', 'timestamp', null);
        $mform->setType('timestamp', PARAM_FLOAT);

        if ($section) {
            $mform->addElement('header', 'general', get_string('general', 'form'));
        }

        $mform->addElement(
            'hidden',
            'timestampassist',
            '<i class="bi bi-stopwatch iv-mr-2"></i>' . get_string('timestamp', 'mod_interactivevideo') . ' ['
                . $this->optional_param('start', '00:00:00.00', PARAM_TEXT) . ' - '
                . $this->optional_param(
                    'end',
                    '00:00:00.00',
                    PARAM_TEXT
                ) . ']',
            ['placeholder' => '00:00:00.00']
        );
        $mform->setType('timestampassist', PARAM_TEXT);
        $mform->setDefault(
            'timestampassist',
            $this->optional_param('timestampassist', '00:00:00.00', PARAM_TEXT)
        );
    }

    /**
     * Standard ompletion tracking field
     *
     * @param string $default
     * @param array $options
     * @return void
     */
    public function completion_tracking_field($default, $options = []) {
        $mform = &$this->_form;
        if (empty($options)) {
            $options = [
                'none' => get_string('completionnone', 'mod_interactivevideo'),
                'manual' => get_string('completionmanual', 'mod_interactivevideo'),
                'view' => get_string('completiononview', 'mod_interactivevideo'),
            ];
        }
        $this->completiontrackingoptions = array_keys($options);
        $this->render_dropdown(
            'completiontracking',
            '<i class="bi bi-check2-square iv-mr-2"></i>' . get_string('completiontracking', 'mod_interactivevideo'),
            $options
        );
        $mform->setType('completiontracking', PARAM_TEXT);
        $mform->setDefault('completiontracking', $default);
        $mform->addElement(
            'text',
            'requiremintime',
            '<i class="bi bi-clock iv-mr-2"></i>' . get_string('requiremintime', 'mod_interactivevideo')
        );
        $mform->setType('requiremintime', PARAM_INT);
        $mform->setDefault('requiremintime', 0);
        $mform->addRule('requiremintime', null, 'numeric', null, 'client');
        $mform->hideIf('requiremintime', 'completiontracking', 'neq', 'manual');
        $mform->addHelpButton('requiremintime', 'requiremintime', 'mod_interactivevideo');

        $mform->addElement(
            'text',
            'requiremintimeview',
            '<i class="bi bi-clock iv-mr-2"></i>' . get_string('requiremintime', 'mod_interactivevideo')
        );
        $mform->setType('requiremintimeview', PARAM_INT);
        $mform->setDefault('requiremintimeview', 0);
        $mform->addRule('requiremintimeview', null, 'numeric', null, 'client');
        $mform->hideIf('requiremintimeview', 'completiontracking', 'neq', 'view');
        $mform->addHelpButton('requiremintimeview', 'requiremintime', 'mod_interactivevideo');
    }

    /**
     * Display options field
     *
     * @param string $default
     * @return void
     */
    public function display_options_field($default = 'popup') {
        $mform = &$this->_form;
        // Display options.
        $this->render_dropdown(
            'displayoptions',
            '<i class="bi bi-aspect-ratio iv-mr-2"></i>' . get_string('displayoptions', 'mod_interactivevideo'),
            [
                'inline' => get_string('displayoptionsinline', 'mod_interactivevideo'),
                'popup' => get_string('displayoptionspopup', 'mod_interactivevideo'),
                'bottom' => get_string('displayoptionsbottom', 'mod_interactivevideo'),
                'side' => get_string('displayoptionsside', 'mod_interactivevideo'),
            ]
        );
        $mform->setType('displayoptions', PARAM_TEXT);
        $mform->setDefault('displayoptions', $default);
    }

    /**
     * XP field
     *
     * @param int $xp default value
     * @return void
     */
    public function xp_form_field($xp = 0) {
        $mform = &$this->_form;
        $mform->addElement('text', 'xp', '<i class="bi bi-star iv-mr-2"></i>' . get_string('xp', 'mod_interactivevideo'));
        $mform->setType('xp', PARAM_INT);
        $mform->addRule('xp', null, 'numeric', null, 'client');
        $mform->setDefault('xp', $xp);
    }

    /**
     * Advanced form fields
     *
     * @param array $options
     * @return void
     */
    public function advanced_form_fields($options = []) {
        // Normalize options.
        $options += [
            'hascompletion' => false, // Whether the interaction has completion tracking.
            'visibility' => true, // Whether to show visibility options.
            'click' => true, // Whether to show clickability options.
            'rerun' => true, // Whether to show replay behavior options.
            'autolaunch' => true, // Whether to show autolaunch options.
        ];

        $mform = &$this->_form;

        if ($options['hascompletion']) {
            $this->outcome_form_fields();
        }

        $mform->addElement('header', 'advanced', get_string('advanced', 'mod_interactivevideo'));
        // Collapse the advanced fields by default.
        $mform->setExpanded('advanced', false);

        // Delete completion data.
        if ($options['hascompletion']) {
            $elementarray = [];
            $elementarray[] = $mform->createElement(
                'advcheckbox',
                'deletebeforecomplete',
                '',
                get_string('beforecompletion', 'mod_interactivevideo'),
                ["group" => 1],
                [0, 1]
            );
            $elementarray[] = $mform->createElement(
                'advcheckbox',
                'deleteaftercomplete',
                '',
                get_string('aftercompletion', 'mod_interactivevideo'),
                ["group" => 1],
                [0, 1]
            );
            $elementarray[] = $mform->createElement(
                'static',
                'deletecompletion',
                '',
                '<span class="text-muted small w-100 d-block">'
                    . get_string('deletecompletiondesc', 'mod_interactivevideo') . '</span>'
            );
            $mform->addGroup($elementarray, '', get_string('deletecompletion', 'mod_interactivevideo'));
        }

        if ($options['autolaunch']) {
            $elementarray = [];

            $elementarray[] = $mform->createElement(
                'advcheckbox',
                'autolaunch',
                '',
                get_string('autolaunch', 'mod_interactivevideo'),
                ["group" => 1],
                [0, 1]
            );
            $elementarray[] = $mform->createElement(
                'static',
                'autolaunchdesc',
                '',
                '<span class="text-muted small w-100 d-block">'
                    . get_string('autolaunch_desc', 'mod_interactivevideo') . '</span>'
            );

            $mform->addGroup($elementarray);
            $mform->setType('autolaunch', PARAM_INT);
            $mform->setDefault('autolaunch', 1);
        }

        if ($options['visibility']) {
            $elementarray = [];

            $elementarray[] = $mform->createElement(
                'advcheckbox',
                'visiblebeforecompleted',
                '',
                $options['hascompletion'] ?
                    get_string('beforecompletion', 'mod_interactivevideo') : get_string('yes', 'mod_interactivevideo'),
                ["group" => 1],
                [0, 1]
            );

            if ($options['hascompletion']) {
                $elementarray[] = $mform->createElement(
                    'advcheckbox',
                    'visibleaftercompleted',
                    '',
                    get_string('aftercompletion', 'mod_interactivevideo'),
                    ["group" => 1],
                    [0, 1]
                );
            }
            $elementarray[] = $mform->createElement(
                'static',
                'visibilityonvideonav',
                '',
                '<span class="text-muted small w-100 d-block">'
                    . get_string('visibilityonvideonav_desc', 'mod_interactivevideo') . '</span>'
            );

            $mform->addGroup($elementarray, '', get_string('visibilityonvideonav', 'mod_interactivevideo'));

            $mform->setDefault('visiblebeforecompleted', 1);
            $mform->setDefault('visibleaftercompleted', 1);
        }

        if ($options['click']) {
            $elementarray = [];

            $elementarray[] = $mform->createElement(
                'advcheckbox',
                'clickablebeforecompleted',
                '',
                $options['hascompletion'] ?
                    get_string('beforecompletion', 'mod_interactivevideo') : get_string('yes', 'mod_interactivevideo'),
                ["group" => 1],
                [0, 1]
            );

            if ($options['hascompletion']) {
                $elementarray[] = $mform->createElement(
                    'advcheckbox',
                    'clickableaftercompleted',
                    '',
                    get_string('aftercompletion', 'mod_interactivevideo'),
                    ["group" => 1],
                    [0, 1]
                );
            }
            $elementarray[] = $mform->createElement(
                'static',
                'clickability',
                '',
                '<span class="text-muted small w-100 d-block">'
                    . get_string('clickability_desc', 'mod_interactivevideo') . '</span>'
            );
            $mform->addGroup($elementarray, '', get_string('clickability', 'mod_interactivevideo'));
            $mform->setDefault('clickablebeforecompleted', 1);
            $mform->setDefault('clickableaftercompleted', 1);
        }

        if ($options['rerun'] && $options['hascompletion']) {
            $elementarray = [];

            $elementarray[] = $mform->createElement(
                'advcheckbox',
                'replaybehavior',
                '',
                get_string('replayaftercompletion', 'mod_interactivevideo'),
                ["group" => 1],
                [0, 1]
            );
            $elementarray[] = $mform->createElement(
                'static',
                'rerun',
                '',
                '<span class="text-muted small w-100 d-block">' . get_string('rerun_desc', 'mod_interactivevideo') . '</span>'
            );
            $mform->addGroup($elementarray, '', get_string('replaybehavior', 'mod_interactivevideo'));
            $mform->setType('replaybehavior', PARAM_BOOL);
            $mform->setDefault('replaybehavior', 0);
        } else if ($options['rerun'] && !$options['hascompletion']) {
            $mform->addElement('hidden', 'replaybehavior', 1);
            $mform->setType('replaybehavior', PARAM_BOOL);
        }

        if ($options['hascompletion']) {
            $elementarray = [];
            $elementarray[] = $mform->createElement(
                'advcheckbox',
                'advdismissible',
                '',
                get_string('dismissible', 'mod_interactivevideo'),
                ["group" => 1],
                [0, 1]
            );

            $elementarray[] = $mform->createElement(
                'advcheckbox',
                'advskippable',
                '',
                get_string('skippable', 'mod_interactivevideo'),
                ["group" => 1],
                [0, 1]
            );
            $elementarray[] = $mform->createElement(
                'static',
                'dismissibleandskippable',
                '',
                '<span class="text-muted small w-100 d-block">'
                    . get_string('dismissibleandskippable', 'mod_interactivevideo') . '</span>'
            );
            $mform->addGroup($elementarray, '', get_string('dismissible', 'mod_interactivevideo'));
            $mform->setDefault('advdismissible', 1);
            $mform->setDefault('advskippable', 1);
        }
    }

    /**
     * Adds the "Outcomes" section, once, when the site has outcomes enabled.
     *
     * Called from advanced_form_fields() so the section sits before "Advanced", and from
     * close_form() for the few scored types that never add an advanced section.
     *
     * @return void
     */
    public function outcome_form_fields() {
        if ($this->outcomesectionadded || !\mod_interactivevideo\local\outcome_mapping::is_enabled()) {
            return;
        }
        $this->outcomesectionadded = true;

        // The activity named by the interaction, not by the request, as for every write here.
        $target = $this->authoritative_fields();
        \mod_interactivevideo\local\outcome_mapping::add_form_fields(
            $this->_form,
            'interactivevideo',
            $target['annotationid'],
            $target['cmid'],
            \mod_interactivevideo\local\outcome_mapping::default_mode_for_tracking($this->completiontrackingoptions),
            \mod_interactivevideo\local\outcome_mapping::has_mapping($this->optional_param('advanced', null, PARAM_RAW))
        );
    }

    /**
     * Standard close form element
     *
     * @return void
     */
    public function close_form() {
        $mform = &$this->_form;
        if ($mform->elementExists('xp') || $mform->elementExists('completiontracking')) {
            $this->outcome_form_fields();
        }
        $mform->addElement('static', 'buttonar', '');
        $mform->closeHeaderBefore('buttonar');
        $this->set_display_vertical();
    }

    /**
     * Validation
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        return \mod_interactivevideo\local\outcome_mapping::validate_form(
            (array) $data,
            'interactivevideo',
            $this->authoritative_fields()['annotationid']
        );
    }

    /**
     * Editor options
     *
     * @return array
     */
    public function editor_options() {
        return [
            'maxfiles' => EDITOR_UNLIMITED_FILES,
            'changeformat' => 1,
            'noclean' => 1,
            'context' => $this->get_context_for_dynamic_submission(),
        ];
    }

    /**
     * Render select dropdown based on Moodle version.
     *
     * @param string $name
     * @param string $label
     * @param mixed $opts
     * @param array $attributes
     * @return void
     */
    public function render_dropdown($name, $label, $opts, $attributes = []) {
        $mform = &$this->_form;
        // Originally, we wanted to use the new dropdown in 4.4, but it looks ugly, so we'll stick with the old one.
        // Keeping it here now in case we want to switch back.
        $mform->addElement('select', $name, $label, $opts, $attributes);
    }

    /**
     * Returns page URL for dynamic submission
     *
     * @return \moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): \moodle_url {
        return new \moodle_url('/mod/interactivevideo/view.php', [
            'id' => $this->optional_param('id', null, PARAM_INT),
        ]);
    }
}
