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

namespace mod_interactivevideo\tests\fixtures;

/**
 * Runs an entry script of the plugin inside a test, as the current user.
 *
 * The script is the file itself, read from the tree, less the lines that load Moodle and the plugin's own files (both are
 * loaded already) and the constants a second run would define twice. A rule that only an entry script asks is then tested
 * at that door, and not through a copy of its calls.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait runs_entry_scripts {
    /**
     * Run a script with posted parameters and say how it ended.
     *
     * @param string $script The script, relative to the plugin's root.
     * @param array $params The request's parameters. The session key is added unless the caller gives one.
     * @return array [string, string] The error code of the exception it threw, or 'allowed', and what it printed.
     */
    protected function run_script(string $script, array $params): array {
        global $CFG, $DB, $USER, $SESSION, $COURSE, $SITE, $PAGE, $OUTPUT;

        $root = $CFG->dirroot . '/mod/interactivevideo';
        require_once($root . '/lib.php');
        require_once($root . '/locallib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/gradelib.php');

        $code = preg_replace(
            '~^(?:require(?:_once)?\(.*\);|define\(\'(?:AJAX_SCRIPT|READ_ONLY_SESSION|NO_OUTPUT_BUFFERING)\', true\);)$~m',
            '',
            file_get_contents($root . '/' . $script),
            -1,
            $removed
        );
        $this->assertGreaterThan(0, $removed, 'the script no longer loads Moodle the way this fixture knows');
        $file = make_request_directory() . '/' . basename($script);
        file_put_contents($file, $code);

        // One request, one page: require_login() of a second script would otherwise meet the first one's course.
        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        $COURSE = clone $SITE;
        $previous = [$_GET, $_POST];
        $_GET = [];
        $_POST = $params + ['sesskey' => sesskey()];
        $level = ob_get_level();
        ob_start();
        try {
            include($file);
            $answer = 'allowed';
        } catch (\moodle_exception $e) {
            $answer = $e->errorcode;
        } finally {
            $output = '';
            while (ob_get_level() > $level) {
                $output = ob_get_clean() . $output;
            }
            [$_GET, $_POST] = $previous;
        }
        return [$answer, $output];
    }
}
