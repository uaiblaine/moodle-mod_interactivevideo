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
 * columns {@see report_picture} replaces, plus fullname, the picture fields, customfields (one entry per
 * custom profile field among the report fields that the learner has filled in) and, when the activity
 * has outcomes, outcomes.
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
     */
    public function __construct(\moodle_page $page, int $instanceid, ?report_module $module = null) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/profile/lib.php');

        $module = $module ?? report_module::interactivevideo();
        $this->extrafields = self::report_fields($module);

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
     * The report fields this builder was set up with.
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
     * the report fields.
     *
     * @param \context $context The context the identity fields are decided in.
     * @return \core_user\fields
     */
    public function user_fields(\context $context): \core_user\fields {
        return \core_user\fields::for_userpic()->with_identity($context)->including(...$this->extrafields);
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
