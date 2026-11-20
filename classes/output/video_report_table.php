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

namespace mod_interactivevideo\output;

use mod_interactivevideo\local\video\probe_store;
use mod_interactivevideo\local\video\video_report;

/**
 * The table of the report of activity videos outside the standard (videoreport.php).
 *
 * The rows and their meaning are {@see video_report}'s; this class only lays them out, pages them through
 * sql_table and downloads them through \core\dataformat (sql_table's dataformat export). In a download every
 * cell is text, escaped when the dataformat writes HTML (html, pdf), as core's flexible_table escapes email and
 * idnumber; on the page the course and the activity link to themselves and the status is a status label
 * (templates/video_report_status.mustache). Candidates whose current verdict does not match are dropped from each page
 * ({@see video_report::matches()}), so a page may hold fewer rows than its size while the re-evaluation runs.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class video_report_table extends \core_table\sql_table {
    /** @var video_report The query. */
    private video_report $report;

    /** @var array Verdicts already worked out for this page, by file id. */
    private array $verdicts = [];

    /**
     * Set up the table.
     *
     * @param video_report $report The query, with the viewer's filters.
     * @param \moodle_url $baseurl The page, with its filters.
     */
    public function __construct(video_report $report, \moodle_url $baseurl) {
        parent::__construct('mod_interactivevideo-videoreport');
        $this->report = $report;

        $columns = ['coursename', 'activityname', 'uploader'];
        $headers = [
            get_string('videoreport_course', 'mod_interactivevideo'),
            get_string('videoreport_activity', 'mod_interactivevideo'),
            get_string('videoreport_uploader', 'mod_interactivevideo'),
        ];
        foreach ($report->identity_fields() as $field) {
            $columns[] = 'identity_' . $field;
            $headers[] = \core_user\fields::get_display_name($field);
        }
        array_push($columns, 'status', 'violations', 'filesize', 'duration', 'filetime', 'acknowledged', 'origin');
        array_push(
            $headers,
            get_string('videoreport_status', 'mod_interactivevideo'),
            get_string('videoreport_violations', 'mod_interactivevideo'),
            get_string('videoreport_size', 'mod_interactivevideo'),
            get_string('videoreport_duration', 'mod_interactivevideo'),
            get_string('videoreport_date', 'mod_interactivevideo'),
            get_string('videoreport_acknowledged', 'mod_interactivevideo'),
            get_string('videoreport_origin', 'mod_interactivevideo')
        );
        $this->define_columns($columns);
        $this->define_headers($headers);
        $this->define_baseurl($baseurl);
        $this->sortable(true, 'filetime', SORT_DESC);
        foreach ($columns as $column) {
            if (!in_array($column, ['coursename', 'activityname', 'filesize', 'filetime'], true)) {
                $this->no_sorting($column);
            }
        }
        $this->collapsible(false);
        $this->set_attribute('class', 'generaltable interactivevideo-videoreport-table');

        $sql = $report->get_sql();
        $this->set_sql($sql['fields'], $sql['from'], $sql['where'], $sql['params']);
    }

    /**
     * The sort, with the file id last so a page boundary is stable between equal values.
     *
     * @return string
     */
    public function get_sql_sort() {
        $sort = parent::get_sql_sort();
        return ($sort ? $sort . ', ' : '') . 'fileid DESC';
    }

    /**
     * Query the page, then drop the candidates whose current verdict does not match the report.
     *
     * @param int $pagesize The page size.
     * @param bool $useinitialsbar Whether to show the initials bar.
     * @return void
     */
    public function query_db($pagesize, $useinitialsbar = true) {
        parent::query_db($pagesize, $useinitialsbar);
        $this->rawdata = array_filter($this->rawdata, fn(\stdClass $row): bool => $this->report->matches($row));
    }

    /**
     * A download cell: the text as it is, escaped when the dataformat writes HTML.
     *
     * @param string $text Plain text.
     * @return string
     */
    private function download_cell(string $text): string {
        return $this->export_class_instance()->supports_html() ? s($text) : $text;
    }

    /**
     * The current verdict of a row, worked out once.
     *
     * @param \stdClass $row The row.
     * @return \mod_interactivevideo\local\video\verdict|null
     */
    private function verdict(\stdClass $row) {
        if (!array_key_exists($row->fileid, $this->verdicts)) {
            $this->verdicts[$row->fileid] = video_report::current_verdict(
                $row,
                $this->report->rules(),
                $this->report->max_bytes()
            );
        }
        return $this->verdicts[$row->fileid];
    }

    /**
     * A link, rendered by the plugin's template.
     *
     * @param \moodle_url $url Where it goes.
     * @param string $text The text, plain.
     * @return string HTML.
     */
    private function link(\moodle_url $url, string $text): string {
        global $OUTPUT;
        return $OUTPUT->render_from_template('mod_interactivevideo/video_report_link', [
            'url' => $url->out(false),
            'text' => $text,
        ]);
    }

    /**
     * The course, linked on the page.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_coursename($row) {
        $name = format_string($row->coursename, true, ['context' => \context_course::instance($row->courseid), 'escape' => false]);
        if ($this->is_downloading()) {
            return $this->download_cell($name);
        }
        return $this->link(new \moodle_url('/course/view.php', ['id' => $row->courseid]), $name);
    }

    /**
     * The activity, linked on the page.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_activityname($row) {
        \context_helper::preload_from_record($row);
        $context = \context_module::instance($row->cmid);
        $name = format_string($row->activityname, true, ['context' => $context, 'escape' => false]);
        if ($this->is_downloading()) {
            return $this->download_cell($name);
        }
        return $this->link(new \moodle_url('/mod/interactivevideo/view.php', ['id' => $row->cmid]), $name);
    }

    /**
     * The uploader's name.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_uploader($row) {
        $name = $this->report->uploader_name($row);
        return $this->is_downloading() ? $this->download_cell($name) : s($name);
    }

    /**
     * The status: the current verdict's outcome, or not measured.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_status($row) {
        global $OUTPUT;
        $status = video_report::status($this->verdict($row));
        if ($this->is_downloading()) {
            return $this->download_cell(video_report::status_label($status));
        }
        return $OUTPUT->render_from_template('mod_interactivevideo/video_report_status', [
            'tone' => video_report::status_tone($status),
            'label' => video_report::status_label($status),
        ]);
    }

    /**
     * The rules the video breaks, with their modes and values.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_violations($row) {
        global $OUTPUT;
        $lines = video_report::violation_lines($this->verdict($row), $row->outcome === probe_store::OUTCOME_ERROR);
        if ($this->is_downloading()) {
            return $this->download_cell(implode("\n", $lines));
        }
        return $lines ? $OUTPUT->render_from_template('mod_interactivevideo/video_report_lines', ['lines' => $lines]) : '';
    }

    /**
     * The file's size.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_filesize($row) {
        return display_size((int) $row->filesize);
    }

    /**
     * The measured duration.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_duration($row) {
        $duration = video_report::duration($row);
        return $duration === null ? '' : video_report::clock($duration);
    }

    /**
     * When the file was uploaded.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_filetime($row) {
        return userdate((int) $row->filetime, get_string('strftimedatetimeshort', 'langconfig'));
    }

    /**
     * Whether an acknowledgement of this video exists in the activity's course or module.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_acknowledged($row) {
        return $row->acknowledged ? get_string('yes') : get_string('no');
    }

    /**
     * How the video was made, when the uploader's browser said it converted it.
     *
     * @param \stdClass $row The row.
     * @return string
     */
    public function col_origin($row) {
        $label = video_report::origin_label($row);
        return $this->is_downloading() ? $this->download_cell($label) : s($label);
    }

    /**
     * An identity field of the uploader.
     *
     * @param string $column The column name.
     * @param \stdClass $row The row.
     * @return string|null
     */
    public function other_cols($column, $row) {
        if (str_starts_with($column, 'identity_')) {
            $value = (string) ($row->{substr($column, strlen('identity_'))} ?? '');
            return $this->is_downloading() ? $this->download_cell($value) : s($value);
        }
        return null;
    }
}
