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
 * The report's rows, shaped once for both ways the report loads them.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * Shapes a report row from its user and completion columns.
 *
 * Shared by {@see \interactivevideo_util::get_report_data_by_group()}, which loads a whole population for
 * the client-side table, and {@see report_page}, which loads one page for the server-side table of either
 * module ({@see report_module}), so that
 * the report's cell renderers and every content type's displayReportView() see one row shape whichever
 * path served it. Kept out of interactivevideo_util because mod_flexbook extends that class and
 * redeclares its report methods: a new public method there would be one more name to keep compatible.
 *
 * A shaped row carries the user picture and identity columns it was selected with, minus the picture
 * columns {@see report_picture} replaces and, unless the viewer may read it ({@see self::email_shown()}),
 * email; plus fullname, the picture fields, customfields (one entry per custom profile field among the
 * report fields that the learner has filled in) and, when the activity has outcomes, outcomes. The report
 * fields are those the viewer may see ({@see report_field_visibility}): a field the setting names and core
 * would not show this viewer is never selected.
 *
 * Email is selected for every row because core's picture needs it: {@see \user_picture::get_url()} reads
 * it to tell a deleted user and hashes it for Gravatar. Both happen here, on the server, before the row
 * leaves: the picture URL carries only the hash core itself publishes wherever it draws that picture, and
 * without Gravatar a learner with no picture of their own is drawn as initials. The browser never needs
 * the address for the picture, so a row keeps it only for a viewer who may read it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_rows {
    /** @var array The report fields setting, lower-cased, in its order. */
    protected $extrafields = [];

    /** @var array Custom profile fields among the report fields: field name => shortname, type, id. */
    protected $customfields = [];

    /** @var array One profile field object per custom field id, reused for every learner. */
    protected $fieldobjects = [];

    /** @var bool Whether the rows keep the learner's email address ({@see self::email_shown()}). */
    protected $showsemail;

    /** @var \context_module The context every user field is decided and selected in. */
    protected $identitycontext;

    /** @var report_picture Draws nothing: gives each row its picture fields. */
    protected $pictures;

    /** @var int How many outcomes the activity has, 0 when none. */
    protected $outcometotal;

    /**
     * Read once what every row needs.
     *
     * @param \moodle_page $page The page the pictures are drawn for, with its context set.
     * @param int $instanceid The activity's instance id, which keys its outcome grade items in both modules.
     * @param report_module|null $module The module whose report this is; mod_interactivevideo by default.
     * @param \context|null $identitycontext The activity's module context, where the report fields, email
     *     and the identity columns {@see self::user_fields()} selects are all decided; the page's by default.
     * @throws \coding_exception When that context is not a module context.
     */
    public function __construct(
        \moodle_page $page,
        int $instanceid,
        ?report_module $module = null,
        ?\context $identitycontext = null
    ) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/profile/lib.php');

        $module = $module ?? report_module::interactivevideo();
        $identitycontext = $identitycontext ?? $page->context;
        report_field_visibility::require_module_context($identitycontext);
        $this->identitycontext = $identitycontext;
        // The setting caps the columns; the viewer's rights decide which of them each row carries.
        $this->extrafields = report_field_visibility::filter(self::report_fields($module), $identitycontext);

        $shortnames = [];
        foreach ($this->extrafields as $field) {
            if (strpos($field, 'profile_field_') === 0) {
                $shortnames[] = str_replace('profile_field_', '', $field);
            }
        }
        $metadata = [];
        if ($shortnames) {
            [$insql, $inparams] = $DB->get_in_or_equal($shortnames, SQL_PARAMS_NAMED, 'rrpf');
            $metadata = $DB->get_records_select(
                'user_info_field',
                "shortname $insql",
                $inparams,
                '',
                'shortname, datatype as type, id'
            );
            $metadata = array_change_key_case($metadata, CASE_LOWER);
        }
        foreach ($this->extrafields as $field) {
            if (strpos($field, 'profile_field_') !== 0) {
                continue;
            }
            $shortname = str_replace('profile_field_', '', $field);
            $info = $metadata[$shortname] ?? null;
            if (!$info) {
                continue;
            }
            if (!isset($this->fieldobjects[$info->id])) {
                require_once($CFG->dirroot . '/user/profile/field/' . $info->type . '/field.class.php');
                $classname = 'profile_field_' . $info->type;
                $this->fieldobjects[$info->id] = new $classname($info->id);
            }
            $this->customfields[$field] = [
                'shortname' => $shortname,
                'type' => $info->type,
                'id' => (int) $info->id,
            ];
        }

        $this->showsemail = self::email_shown($identitycontext);
        $this->outcometotal = count(outcome_mapping::get_outcome_grade_items($module->modname(), $instanceid));
        $this->pictures = new report_picture($page);
    }

    /**
     * The report fields setting of a module, lower-cased.
     *
     * @param report_module|null $module The module; mod_interactivevideo by default.
     * @return array Field names: user columns and profile_field_<shortname>.
     */
    public static function report_fields(?report_module $module = null): array {
        return ($module ?? report_module::interactivevideo())->report_fields();
    }

    /**
     * Whether a report's viewer may read the learners' email addresses.
     *
     * Only when the address is one of the identity fields core shows this viewer: listed in
     * showuseridentity, read under moodle/site:viewuseridentity, and not hidden by hiddenuserfields from a
     * viewer without moodle/course:viewhiddenuserfields, as \core_user\fields::with_identity() decides it.
     * Choosing email in the report fields setting grants nothing ({@see report_field_visibility}).
     * mod_flexbook's client-side report decides this in its own util class and must follow.
     *
     * @param \context $context The activity's module context, as {@see report_field_visibility::filter()}
     *     is given it.
     * @return bool
     * @throws \coding_exception When the context is not a module context.
     */
    public static function email_shown(\context $context): bool {
        report_field_visibility::require_module_context($context);
        return in_array('email', \core_user\fields::get_identity_fields($context, false), true);
    }

    /**
     * Whether the rows this builder shapes keep the email address, which also decides whether the
     * server-side search may match it.
     *
     * @return bool
     */
    public function shows_email(): bool {
        return $this->showsemail;
    }

    /**
     * The report fields this builder was set up with: the setting cut down to what the viewer may see.
     *
     * @return array
     */
    public function get_report_fields(): array {
        return $this->extrafields;
    }

    /**
     * The custom profile fields among the report fields that exist on the site.
     *
     * @return array Field name => ['shortname' => string, 'type' => datatype, 'id' => int].
     */
    public function get_custom_fields(): array {
        return $this->customfields;
    }

    /**
     * How many outcomes the activity has.
     *
     * @return int
     */
    public function get_outcome_total(): int {
        return $this->outcometotal;
    }

    /**
     * The user columns a row is selected with: the picture fields, the viewer's identity fields and
     * the report fields, the identity fields decided in the same module context as the report fields, so
     * the SELECT carries no column the decision withheld. Email is among the picture fields;
     * {@see self::shape()} drops it.
     *
     * @return \core_user\fields
     */
    public function user_fields(): \core_user\fields {
        return \core_user\fields::for_userpic()->with_identity($this->identitycontext)->including(...$this->extrafields);
    }

    /**
     * Shape one row in place.
     *
     * @param \stdClass $record The user and completion columns, contextid among them.
     * @param array $userratings The learner's outcome ratings, keyed by outcome id.
     * @return \stdClass The same record.
     */
    public function shape(\stdClass $record, array $userratings = []): \stdClass {
        $record->fullname = fullname($record);
        $this->pictures->add_to($record, $record->fullname);
        // The picture has been drawn from the address; a viewer who may not read it does not receive it.
        if (!$this->showsemail) {
            unset($record->email);
        }

        $record->customfields = [];
        foreach ($this->customfields as $field => $info) {
            if (isset($record->{$field})) {
                $fieldobj = $this->fieldobjects[$info['id']];
                $fieldobj->data = $record->{$field};
                $record->customfields[] = [
                    'shortname' => $info['shortname'],
                    'type' => $info['type'],
                    'value' => $record->{$field},
                    'formatted' => $fieldobj->display_data(),
                ];
            } else {
                $record->{$field} = '';
            }
        }

        if ($this->outcometotal > 0) {
            $record->outcomes = outcome_mapping::report_row($userratings, $this->outcometotal);
        }
        return $record;
    }
}
