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
 * Which of the report fields a viewer may see.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * Cuts the report fields setting down to the columns core would show the viewer.
 *
 * The setting is a cap on what the report may show, never a grant: a field the administrator chose
 * reaches a viewer only when core shows that viewer the same field on its own pages, decided the way
 * core decides each kind of field.
 *
 * - The native identity columns ({@see self::IDENTITY_FIELDS}) only when
 *   \core_user\fields::get_identity_fields() returns them, which needs the field in showuseridentity and
 *   moodle/site:viewuseridentity, and drops a listed field hiddenuserfields hides.
 * - City and country, which core shows wherever it shows a profile, unless hiddenuserfields hides them;
 *   then only to a holder of moodle/course:viewhiddenuserfields, as user_get_user_details() decides in a
 *   course.
 * - A custom profile field as profile_field_base::is_visible() decides for a list of users (no user id):
 *   everyone for PROFILE_VISIBLE_ALL, moodle/site:viewuseridentity for PROFILE_VISIBLE_TEACHERS,
 *   moodle/user:viewalldetails for the private and hidden ones. is_visible()'s sign-up arm is left out:
 *   it opens a sign-up field to everyone when there is no user, which is the sign-up form's case and
 *   would show a private field's values in every row here.
 * - Anything else, a name the setting no longer offers, never.
 *
 * Every arm is decided in the activity's module context, the one mod/interactivevideo:viewreport is
 * checked in, so a permission override on the activity reaches every field: a module-level prohibit of
 * moodle/site:viewuseridentity hides the identity fields here as core hides them from that activity's
 * pages. The header ({@see \mod_interactivevideo\report_helper}), the rows of both table modes
 * ({@see report_rows}), the sorts and filters ({@see report_page}) and the export ({@see report_export})
 * hand it that context and select the identity columns in it too, so a column one of them decides and
 * another selects never differ; {@see self::require_module_context()} refuses any other context. The
 * reference this mirrors is local_groupdist's profilefields class.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_field_visibility {
    /** @var array The native user columns core shows only as identity fields. */
    const IDENTITY_FIELDS = ['username', 'idnumber', 'email', 'phone1', 'phone2', 'department', 'institution', 'address'];

    /** @var array The native user columns core shows with a profile, unless hiddenuserfields hides them. */
    const PROFILE_COLUMNS = ['city', 'country'];

    /** @var string The prefix of a custom profile field's name in the setting. */
    const PROFILE_PREFIX = 'profile_field_';

    /**
     * The report fields the current user may see, in the setting's order.
     *
     * @param array $fields The report fields, lower-cased, as {@see report_module::report_fields()} reads them.
     * @param \context $context The report's module context.
     * @return array The fields the viewer may see.
     * @throws \coding_exception When the context is not a module context.
     */
    public static function filter(array $fields, \context $context): array {
        global $CFG;
        require_once($CFG->dirroot . '/user/profile/lib.php');

        self::require_module_context($context);
        $identity = \core_user\fields::get_identity_fields($context, false);
        $hidden = array_map('trim', explode(',', (string) ($CFG->hiddenuserfields ?? '')));

        $shown = [];
        foreach ($fields as $field) {
            if (strpos($field, self::PROFILE_PREFIX) === 0) {
                $allowed = self::profile_field_visible(substr($field, strlen(self::PROFILE_PREFIX)), $context);
            } else if (in_array($field, self::IDENTITY_FIELDS, true)) {
                $allowed = in_array($field, $identity, true);
            } else if (in_array($field, self::PROFILE_COLUMNS, true)) {
                $allowed = !in_array($field, $hidden, true)
                    || has_capability('moodle/course:viewhiddenuserfields', $context);
            } else {
                $allowed = false;
            }
            if ($allowed) {
                $shown[] = $field;
            }
        }
        return $shown;
    }

    /**
     * Refuse a context other than a module's, where the report's user fields are decided.
     *
     * A course context would skip the activity's overrides, and a caller that decided in one context and
     * selected the columns in another would send a column it was not shown.
     *
     * @param \context $context The context a caller decides or selects the user fields in.
     * @return void
     * @throws \coding_exception When the context is not a module context.
     */
    public static function require_module_context(\context $context): void {
        if ((int) $context->contextlevel !== CONTEXT_MODULE) {
            throw new \coding_exception('The report decides its user fields in the activity\'s module context.');
        }
    }

    /**
     * Whether the current user may see a custom profile field's values in a list of users.
     *
     * @param string $shortname The field's short name, in any case.
     * @param \context $context The report's module context.
     * @return bool False as well when the field no longer exists.
     */
    private static function profile_field_visible(string $shortname, \context $context): bool {
        $field = profile_get_custom_field_data_by_shortname($shortname, false);
        if ($field === null) {
            return false;
        }
        switch ((int) $field->visible) {
            case PROFILE_VISIBLE_ALL:
                return true;
            case PROFILE_VISIBLE_TEACHERS:
                return has_capability('moodle/site:viewuseridentity', $context);
            default:
                // PROFILE_VISIBLE_PRIVATE and PROFILE_VISIBLE_NONE.
                return has_capability('moodle/user:viewalldetails', $context);
        }
    }
}
