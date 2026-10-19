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
 * The background export of a report too large to stream in one request.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\task;

use mod_interactivevideo\local\report_export;

/**
 * Write a report export to a file for its requester and tell them it is ready.
 *
 * The request that queued it authorised the requester for that moment only. The task runs later, on
 * a cron node, so it decides again from what is true when it runs: the requester can still reach the
 * course and the activity, still holds viewreport there, and may still see the group. A refusal is
 * final, so it ends the task rather than throwing into the retry backoff.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class export_report extends \core\task\adhoc_task {
    /**
     * The name shown in the task logs.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_export_report', 'mod_interactivevideo');
    }

    /**
     * Queue an export for a requester, unless the same one is already waiting.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @param int $groupid The group, as resolved for the requester.
     * @param string $format One of the available formats.
     * @param int $userid The requester.
     * @return bool False when the same export was already waiting.
     */
    public static function queue($cm, int $groupid, string $format, int $userid): bool {
        global $DB;

        $task = new self();
        $task->set_component('mod_interactivevideo');
        $task->set_userid($userid);
        $task->set_custom_data([
            'cmid' => (int) $cm->id,
            'groupid' => $groupid,
            'format' => $format,
        ]);
        /* Asked here rather than read from queue_adhoc_task(), whose answer to a duplicate differs by
           branch: false on 4.5, the waiting task's id on 5.3. Its own check still refuses the twin. */
        $customdata = $task->get_custom_data_as_string();
        $waiting = $DB->record_exists_select(
            'task_adhoc',
            'classname = :classname AND component = :component AND userid = :userid AND timestarted IS NULL AND '
                . $DB->sql_compare_text('customdata', \core_text::strlen($customdata) + 1) . ' = :customdata',
            [
                'classname' => '\\' . self::class,
                'component' => 'mod_interactivevideo',
                'userid' => $userid,
                'customdata' => $customdata,
            ]
        );
        \core\task\manager::queue_adhoc_task($task, true);
        return !$waiting;
    }

    /**
     * Write the export and notify the requester.
     *
     * @return void
     */
    public function execute() {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $data = $this->get_custom_data();
        $userid = (int) $this->get_userid();
        // Cron runs a task with a user as that user; every check below answers for $USER.
        if (!$userid || (int) $USER->id !== $userid) {
            mtrace('Report export: the task is not running as its requester; nothing exported.');
            return;
        }

        $cm = get_coursemodule_from_id('interactivevideo', (int) ($data->cmid ?? 0));
        if (!$cm) {
            mtrace('Report export: the activity no longer exists; nothing exported.');
            return;
        }
        $course = get_course($cm->course);
        $cminfo = get_fast_modinfo($course, $userid)->get_cm($cm->id);
        $context = \context_module::instance($cm->id);
        if (
            !can_access_course($course, null, '', true)
            || !$cminfo->uservisible
            || !has_capability('mod/interactivevideo:viewreport', $context)
        ) {
            mtrace("Report export: user {$userid} may no longer read this report; nothing exported.");
            return;
        }
        try {
            $groupid = \interactivevideo_util::resolve_report_group($cminfo, $context, (int) ($data->groupid ?? 0));
            $format = report_export::require_format((string) ($data->format ?? ''));
        } catch (\moodle_exception $e) {
            mtrace("Report export: {$e->errorcode}; nothing exported.");
            return;
        }

        $export = new report_export($cminfo, $context, $groupid);
        $file = $export->write_to_filearea($format, (int) $this->get_id(), $userid);
        $this->notify($course, $cminfo, $context, $file, $userid);
        mtrace("Report export: {$file->get_filename()} written for user {$userid}.");
    }

    /**
     * Tell the requester where the file is.
     *
     * @param \stdClass $course The course.
     * @param \cm_info $cm The activity.
     * @param \context_module $context Its context.
     * @param \stored_file $file The export.
     * @param int $userid The requester.
     * @return void
     */
    protected function notify(\stdClass $course, \cm_info $cm, \context_module $context, \stored_file $file, int $userid): void {
        $url = \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename(),
            true
        )->out(false);
        $plain = (object) ['name' => format_string($cm->name, true, ['context' => $context, 'escape' => false]), 'url' => $url];
        $html = (object) ['name' => format_string($cm->name, true, ['context' => $context]), 'url' => s($url)];

        $message = new \core\message\message();
        $message->component = 'mod_interactivevideo';
        $message->name = 'reportexport';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = \core_user::get_user($userid, '*', MUST_EXIST);
        $message->courseid = (int) $course->id;
        $message->subject = get_string('reportexportready_subject', 'mod_interactivevideo', $plain->name);
        $message->fullmessage = get_string('reportexportready_body', 'mod_interactivevideo', $plain);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = get_string('reportexportready_html', 'mod_interactivevideo', $html);
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        $message->contexturl = $url;
        $message->contexturlname = get_string('reportexportdownload', 'mod_interactivevideo');
        message_send($message);
    }
}
