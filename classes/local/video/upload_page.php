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

namespace mod_interactivevideo\local\video;

/**
 * The video upload panel as a page carries it: templates/video_upload_panel.mustache and the strings its
 * client module (js/esm/src/video_upload.ts) formats with values.
 *
 * The facts the panel states (section 4.4 of docs/video-upload-pipeline.md) come from the settings in force:
 * the size limit, the accepted formats when any rule is switched on, and how long an unfinished upload is
 * kept. Rendered by the activity form, and by the upload_panel fragment for the flexbook editor.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upload_page {
    /**
     * @var array The strings js/esm/src/video_upload.ts reads from M.str; tests/local/video/upload_page_test.php
     *     keeps this list in step with the module.
     */
    const STRINGS = [
        'uploadpanel_allmeet', 'uploadpanel_checkblock', 'uploadpanel_checkblockbypass', 'uploadpanel_checking',
        'uploadpanel_checknorules', 'uploadpanel_checkreject_unreadable', 'uploadpanel_checkunmeasured',
        'uploadpanel_checkwarn', 'uploadpanel_chipmeets', 'uploadpanel_convert_about', 'uploadpanel_convert_checking',
        'uploadpanel_convert_expected', 'uploadpanel_convert_failed', 'uploadpanel_convert_measuring',
        'uploadpanel_convert_min', 'uploadpanel_convert_minsec', 'uploadpanel_convert_noinstall',
        'uploadpanel_convert_progress', 'uploadpanel_convert_reason_nodecoder', 'uploadpanel_convert_reason_noencoder',
        'uploadpanel_convert_reason_nospace', 'uploadpanel_convert_reason_nostorage',
        'uploadpanel_convert_reason_smaller', 'uploadpanel_convert_rowsame', 'uploadpanel_convert_to',
        'uploadpanel_convert_unavailable', 'uploadpanel_convert_use', 'uploadpanel_converted_allmeet',
        'uploadpanel_converted_lead', 'uploadpanel_countblocks', 'uploadpanel_countblocksone',
        'uploadpanel_countdiffers', 'uploadpanel_countdiffersone', 'uploadpanel_countmeets',
        'uploadpanel_countmeetsone', 'uploadpanel_discardreadyconfirm', 'uploadpanel_draftgone', 'uploadpanel_failed',
        'uploadpanel_failreason_access', 'uploadpanel_failreason_busy', 'uploadpanel_failreason_integrity',
        'uploadpanel_failreason_origin', 'uploadpanel_failreason_storage', 'uploadpanel_failreason_toolarge',
        'uploadpanel_failreason_unknown', 'uploadpanel_fix_audiochannels', 'uploadpanel_fix_audiocodec',
        'uploadpanel_fix_bitrate', 'uploadpanel_fix_container', 'uploadpanel_fix_framerate',
        'uploadpanel_fix_indexfirst', 'uploadpanel_fix_resolution', 'uploadpanel_fix_videocodec',
        'uploadpanel_fix_videoformat', 'uploadpanel_forbidden', 'uploadpanel_fps', 'uploadpanel_handbrakepreset',
        'uploadpanel_handbrakepresets', 'uploadpanel_hidedetails', 'uploadpanel_howitworks', 'uploadpanel_impactlead',
        'uploadpanel_incomplete', 'uploadpanel_incompleteprocessing', 'uploadpanel_incompleteready',
        'uploadpanel_keepopen', 'uploadpanel_lastactivity',
        'uploadpanel_leaselost', 'uploadpanel_loggedout', 'uploadpanel_nosession',
        'uploadpanel_nothinglost', 'uploadpanel_notsame_content', 'uploadpanel_notsame_name',
        'uploadpanel_otherbrowser', 'uploadpanel_otherbrowserexpired', 'uploadpanel_othertab', 'uploadpanel_othertabnow',
        'uploadpanel_preparing',
        'uploadpanel_proc_assembling', 'uploadpanel_proc_checking', 'uploadpanel_proc_queued',
        'uploadpanel_proc_storing', 'uploadpanel_progress', 'uploadpanel_ready', 'uploadpanel_readyack',
        'uploadpanel_readyexpires', 'uploadpanel_readyuploaded', 'uploadpanel_rejected', 'uploadpanel_remux_failed',
        'uploadpanel_retryin', 'uploadpanel_retrying', 'uploadpanel_ruleblocks', 'uploadpanel_rulefail',
        'uploadpanel_rulepass', 'uploadpanel_saveack', 'uploadpanel_savedisabled', 'uploadpanel_showdetails',
        'uploadpanel_status_blocked', 'uploadpanel_status_checking', 'uploadpanel_status_converting',
        'uploadpanel_status_elsewhere', 'uploadpanel_status_instandard', 'uploadpanel_status_notaccepted',
        'uploadpanel_status_notchecked', 'uploadpanel_status_offline', 'uploadpanel_status_outside',
        'uploadpanel_status_processing', 'uploadpanel_status_ready', 'uploadpanel_status_remuxing',
        'uploadpanel_status_stopped', 'uploadpanel_status_uploading', 'uploadpanel_stopblock', 'uploadpanel_timeleft',
        'uploadpanel_toolarge', 'uploadpanel_upto', 'videobitratekbps', 'videouploadreason_blocked',
        'videouploadreason_notchecked', 'videouploadreason_scanfailed', 'videouploadreason_toolarge',
        'videouploadreason_unreadable', 'videouploadreason_virusfound',
    ];

    /**
     * The template's context.
     *
     * @param int $courseid The course the video is uploaded in.
     * @param int $cmid The course module whose form the panel is in; 0 for none.
     * @param int $section The section number a new activity is added to; -1 for none.
     * @return array
     */
    public static function context(int $courseid, int $cmid = 0, int $section = -1): array {
        $rules = rule_set::load();
        $active = false;
        foreach ($rules->modes as $mode) {
            $active = $active || $mode !== rule_set::MODE_OFF;
        }
        $systemcontext = \context_system::instance();
        $names = array_map(
            fn(array $row): string => format_string((string) $row['name'], true, ['context' => $systemcontext, 'escape' => false]),
            $rules->rows
        );
        $maxbytes = upload_settings::max_bytes();
        return [
            'uniqid' => 'ivupload' . random_string(8),
            'courseid' => $courseid,
            'cmid' => $cmid,
            'section' => $section,
            'maxbytes' => $maxbytes,
            'maxsize' => display_size($maxbytes),
            'retentiondays' => upload_settings::retention_days(),
            'rulesactive' => $active,
            'formats' => implode(', ', $names),
            'presetsurl' => (new \moodle_url('/mod/interactivevideo/videopresets.php'))->out(false),
            'handbrakeurl' => 'https://handbrake.fr/downloads.php',
            'browserconvert' => upload_settings::browser_convert(),
            'rowsjson' => json_encode(self::client_rows($rules, $names)),
        ];
    }

    /**
     * The accepted-format rows as the client plans a conversion with them (js/esm/src/upload_logic.ts, StandardRow).
     *
     * Only what the conversion targets reads: the limits it scales and paces to, and the lists that say whether the
     * browser's output (H.264, AAC-LC, MP4) can fit the row at all, and the H.264 profiles it accepts, which the
     * encoder is asked for in turn. The index is the row's place in the rule set, the one a verdict's rowindex names.
     *
     * @param rule_set $rules The rules in force.
     * @param array $names The rows' names for reading, by row index.
     * @return array One array per row.
     */
    public static function client_rows(rule_set $rules, array $names): array {
        $rows = [];
        foreach ($rules->rows as $index => $row) {
            $rows[] = [
                'index' => (int) $index,
                'name' => (string) $row['name'],
                'label' => (string) ($names[$index] ?? $row['name']),
                'maxlongside' => (int) $row['maxlongside'],
                'maxshortside' => (int) $row['maxshortside'],
                'maxfps' => (int) $row['maxfps'],
                'maxbitrate' => (int) $row['maxbitrate'],
                'maxaudiochannels' => (int) $row['maxaudiochannels'],
                'containers' => array_values(array_map('strval', $row['containers'])),
                'videocodecs' => array_values(array_map('strval', $row['videocodecs'])),
                'audiocodecs' => array_values(array_map('strval', $row['audiocodecs'])),
                'videoprofiles' => array_values(array_map('strval', $row['videoprofiles'])),
            ];
        }
        return $rows;
    }

    /**
     * Render the panel and send its strings with the page.
     *
     * In the activity form the panel sits in a form row of its own, in the field column under the upload button
     * (templates/video_upload_formrow.mustache, core_form/element-template's columns); in the flexbook editor's
     * dialogue it takes the whole width.
     *
     * @param int $courseid The course.
     * @param bool $formrow Whether to lay the panel out as a row of a moodleform.
     * @param int $cmid The course module whose form the panel is in (the activity being edited, the flexbook whose
     *     editor opened it); 0 for none. Sent to start_upload, which keeps it only when it is in the course.
     * @param int $section The section number a new activity is added to; -1 for none.
     * @return string The HTML.
     */
    public static function render(int $courseid, bool $formrow = false, int $cmid = 0, int $section = -1): string {
        global $OUTPUT, $PAGE;
        $PAGE->requires->strings_for_js(self::STRINGS, 'mod_interactivevideo');
        $template = $formrow ? 'mod_interactivevideo/video_upload_formrow' : 'mod_interactivevideo/video_upload_panel';
        return $OUTPUT->render_from_template($template, self::context($courseid, $cmid, $section));
    }
}
