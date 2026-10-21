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
 * What the shared report classes need to know about the module whose report they serve.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\local;

/**
 * The per-module facts of a report served by {@see report_page}, {@see report_rows} and {@see report_export}.
 *
 * Those classes serve mod_interactivevideo and mod_flexbook alike, and every fact that differs between the
 * two lives here, passed in by the module rather than guessed from a name. The one that matters most is
 * which id keys the completion table: interactivevideo_completion.cmid holds the INSTANCE id, while
 * flexbook_completion.cmid holds the COURSE MODULE id (both modules' CLAUDE.md). A query keyed by the wrong
 * one matches nothing, or another activity's rows, and passes silently either way, so the key is declared
 * here once and read through {@see self::completion_cmid()} only. The same goes for the id the module's
 * own report services take ({@see self::service_id()}). Outcome grade items are keyed by instance id in
 * both, so {@see self::modname()} and the instance id are all outcome_mapping needs.
 *
 * Settings stay where they are: reportfields is read from the module's own component, while
 * reportmaxlearners and reportexportsyncmax are mod_interactivevideo's for both ({@see report_population},
 * {@see report_export::sync_max()}).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class report_module {
    /** @var string The id is the activity's instance id ({modname}.id, $cm->instance). */
    const KEY_INSTANCE = 'instance';

    /** @var string The id is the course module id (course_modules.id, $cm->id). */
    const KEY_COURSEMODULE = 'coursemodule';

    /** @var string The module name: the instance table and the grade items' itemmodule. */
    private $modname;

    /** @var string The completion table, without prefix. */
    private $completiontable;

    /** @var string Which id the completion table's cmid column holds: one of the KEY_ constants. */
    private $completionkey;

    /** @var string Which id the module's report services take: one of the KEY_ constants. */
    private $serviceidkey;

    /** @var string The class report_helper::get_standard_report_items() reads the interactions through. */
    private $utilclass;

    /** @var string The web service serving one page of the table. */
    private $pageservice;

    /** @var string The web service serving one chunk of the tab-bound export. */
    private $chunkservice;

    /** @var string The name of the chunk service's activity id parameter. */
    private $chunkidparam;

    /** @var string The path of the page that streams the export, from the site root. */
    private $exportpath;

    /**
     * Describe a module.
     *
     * @param string $modname The module name, interactivevideo or flexbook.
     * @param string $completiontable The completion table, without prefix.
     * @param string $completionkey Which id its cmid column holds: {@see self::KEY_INSTANCE} or {@see self::KEY_COURSEMODULE}.
     * @param string $serviceidkey Which id the module's report services take, one of the same two.
     * @param string $utilclass The module's util class, fully qualified.
     * @param string $pageservice The web service serving one page of the table.
     * @param string $chunkservice The web service serving one chunk of the tab-bound export.
     * @param string $chunkidparam The name of that service's activity id parameter.
     * @param string $exportpath The page that streams the export, from the site root.
     * @throws \coding_exception On an unknown id key or an empty name.
     */
    public function __construct(
        string $modname,
        string $completiontable,
        string $completionkey,
        string $serviceidkey,
        string $utilclass,
        string $pageservice,
        string $chunkservice,
        string $chunkidparam,
        string $exportpath
    ) {
        foreach ([$completionkey, $serviceidkey] as $key) {
            if ($key !== self::KEY_INSTANCE && $key !== self::KEY_COURSEMODULE) {
                throw new \coding_exception('Unknown report id key: ' . $key);
            }
        }
        foreach ([$modname, $completiontable, $utilclass, $pageservice, $chunkservice, $chunkidparam, $exportpath] as $value) {
            if ($value === '') {
                throw new \coding_exception('A report module fact is empty');
            }
        }
        $this->modname = $modname;
        $this->completiontable = $completiontable;
        $this->completionkey = $completionkey;
        $this->serviceidkey = $serviceidkey;
        $this->utilclass = $utilclass;
        $this->pageservice = $pageservice;
        $this->chunkservice = $chunkservice;
        $this->chunkidparam = $chunkidparam;
        $this->exportpath = $exportpath;
    }

    /**
     * This module's own facts, the default of every shared report class.
     *
     * @return self
     */
    public static function interactivevideo(): self {
        return new self(
            'interactivevideo',
            'interactivevideo_completion',
            self::KEY_INSTANCE,
            self::KEY_INSTANCE,
            '\\interactivevideo_util',
            'mod_interactivevideo_get_report_page',
            'mod_interactivevideo_get_report_export_chunk',
            'instanceid',
            '/mod/interactivevideo/report_export.php'
        );
    }

    /**
     * The module name.
     *
     * @return string
     */
    public function modname(): string {
        return $this->modname;
    }

    /**
     * Refuse a course module of another activity type.
     *
     * The shared classes default to this plugin's descriptor, and the instance table, the completion key and
     * the outcome items all follow the descriptor: a mod_flexbook course module read through this plugin's
     * descriptor would address an unrelated interactivevideo instance and report on it without an error.
     *
     * @param \stdClass|\cm_info $cm The course module the report is built for.
     * @return void
     * @throws \coding_exception When the course module is not of this module.
     */
    public function require_own_cm($cm): void {
        if (($cm->modname ?? null) !== $this->modname) {
            throw new \coding_exception('A ' . ($cm->modname ?? 'unnamed') . ' course module read as ' . $this->modname);
        }
    }

    /**
     * The frankenstyle component.
     *
     * @return string
     */
    public function component(): string {
        return 'mod_' . $this->modname;
    }

    /**
     * The instance table, without prefix.
     *
     * @return string
     */
    public function instance_table(): string {
        return $this->modname;
    }

    /**
     * The completion table, without prefix.
     *
     * @return string
     */
    public function completion_table(): string {
        return $this->completiontable;
    }

    /**
     * The value the completion table's cmid column holds for an activity.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @return int
     */
    public function completion_cmid($cm): int {
        return self::id_of($cm, $this->completionkey);
    }

    /**
     * The activity id the module's report services take.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @return int
     */
    public function service_id($cm): int {
        return self::id_of($cm, $this->serviceidkey);
    }

    /**
     * An activity's id under a key.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @param string $key One of the KEY_ constants.
     * @return int
     */
    private static function id_of($cm, string $key): int {
        return $key === self::KEY_INSTANCE ? (int) $cm->instance : (int) $cm->id;
    }

    /**
     * Whether any learner has a completion row for the activity.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @return bool
     */
    public function has_completion($cm): bool {
        global $DB;
        return $DB->record_exists($this->completiontable, ['cmid' => $this->completion_cmid($cm)]);
    }

    /**
     * The util class report_helper reads the interactions through.
     *
     * @return string
     */
    public function util_class(): string {
        return $this->utilclass;
    }

    /**
     * The web service serving one page of the table.
     *
     * @return string
     */
    public function page_service(): string {
        return $this->pageservice;
    }

    /**
     * The web service serving one chunk of the tab-bound export.
     *
     * @return string
     */
    public function chunk_service(): string {
        return $this->chunkservice;
    }

    /**
     * The name of the chunk service's activity id parameter.
     *
     * @return string
     */
    public function chunk_id_param(): string {
        return $this->chunkidparam;
    }

    /**
     * The page that streams the export.
     *
     * @return \moodle_url
     */
    public function export_url(): \moodle_url {
        return new \moodle_url($this->exportpath);
    }

    /**
     * The report fields setting of the module, lower-cased, in its order.
     *
     * @return array Field names: user columns and profile_field_<shortname>.
     */
    public function report_fields(): array {
        $setting = get_config($this->component(), 'reportfields');
        if (empty($setting)) {
            return [];
        }
        return array_values(array_filter(array_map(fn($field) => strtolower(trim($field)), explode(',', $setting))));
    }

    /**
     * A string from the module's own language pack when it has one, else mod_interactivevideo's.
     *
     * @param string $identifier The string identifier.
     * @param mixed $a The string's argument.
     * @return string
     */
    public function get_string(string $identifier, $a = null): string {
        $component = get_string_manager()->string_exists($identifier, $this->component())
            ? $this->component()
            : 'mod_interactivevideo';
        return get_string($identifier, $component, $a);
    }
}
