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

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Every ajax.php action enters the course it acts in before reading a capability there.
 *
 * ajax.php logs in without a course. Entering the course is what applies an activity's visibility and
 * access restrictions and what refuses a reader whose enrolment is suspended or has ended; a capability
 * read alone passes for a teacher of a hidden or restricted activity, and for one whose role outlived
 * their enrolment. An action enters through require_login() on the activity it resolved, or, when it
 * names a course and no activity, through {@see \mod_interactivevideo\local\course_entry::require_capability()}.
 *
 * The members are every case of the switch, read from the file. A case that does not follow the rule is
 * named in {@see self::EXEMPT} with each capability read it makes outside a course it entered, so a new
 * one is a decision made here and not an oversight.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class ajax_require_login_test extends \basic_testcase {
    /**
     * A call that enters the course acted on: require_login() on the course of the module the case
     * resolved, or the course-level rule on the posted course. require_login() without a course, as at
     * the top of the file, is not one.
     *
     * @var string
     */
    private const ENTRY = '/(?<![\w:>])require_login\(\$\w+->course, |\bcourse_entry::require_capability\(\$courseid, /';

    /** @var string The start of a line that makes its call only under a condition or in a loop. */
    private const CONDITIONAL = '/^ *(?:\}|(?:if|else|elseif|foreach|for|while|switch|try|do)\b)/';

    /** @var string A capability read. The course-level rule is not one: it enters first, inside itself. */
    private const READ = '/(?<![\w:>])(?:require|has)_(?:capability|any_capability|all_capabilities)\(|::require_user_access\(/';

    /**
     * The cases that read a capability outside a course they entered, or enter none, and why.
     *
     * Each lists exactly the unguarded reads it makes, so adding one to an exempt case fails as well.
     *
     * @var array
     */
    private const EXEMPT = [
        // A new activity's form has no module yet: its branch for a course or category context enters
        // through coursestaff::require_entry_as_staff(), which this scan does not read as an entry. The
        // module branch enters the activity.
        'get_from_url' => [],
        // About the caller alone and names no course: nothing to enter, no capability read. The list
        // is built from active enrolments (lapsed_teacher_course_actions_test).
        'get_taught_courses' => [],
        // The module branch reads :view one line before it enters the activity (both must pass); the
        // course or category branch is the new activity's form again.
        // The whole rule is bunnystream::playback(), which enters the activity or, for a new activity's form,
        // goes through coursestaff::require_entry_as_staff(); the case only hands it the context and the URL.
        'get_bunnystream' => [],
        // The whole rule is bunnystream::library(), which enters the activity (require_login() on its course module)
        // or, for a new activity's form, goes through coursestaff::require_entry_as_staff(); the case only hands it the
        // context and the search.
        'list_bunnystream' => [],
        'get_vdocipher' => [
            "require_capability('mod/interactivevideo:view', \$context);",
        ],
    ];

    /**
     * The body of every case of ajax.php's switch, comments removed, keyed by action name.
     *
     * @return array
     */
    private static function cases(): array {
        global $CFG;

        $code = '';
        foreach (token_get_all(file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php')) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                // Keep the line structure: the scan reads indentation.
                $code .= str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $cases = [];
        foreach (array_slice(preg_split("/\n    case '/", $code), 1) as $case) {
            $cases[strstr($case, "'", true)] = $case;
        }
        if (count($cases) !== preg_match_all('/^    (?:case\b|default\b)/m', $code)) {
            throw new \coding_exception('ajax.php has a case this scan does not read');
        }

        return $cases;
    }

    /**
     * What a case does about course entry.
     *
     * A call at the case's own indentation covers the rest of the case; one inside a block covers
     * that block only, up to the brace that closes it or opens its else. A call written on the line
     * of its own condition covers nothing.
     *
     * @param string $body The case's code.
     * @return array [bool whether the case enters a course on every path, string[] the unguarded reads]
     */
    private static function entry_of(string $body): array {
        $entered = false;
        $blockindent = 0;
        $unguarded = [];
        foreach (explode("\n", $body) as $line) {
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            if ($blockindent && $indent < $blockindent && ltrim($line)[0] === '}') {
                $blockindent = 0;
            }
            if (preg_match(self::ENTRY, $line) && !preg_match(self::CONDITIONAL, $line)) {
                if ($indent === 8) {
                    $entered = true;
                } else {
                    $blockindent = $indent;
                }
            }
            if (preg_match(self::READ, $line) && !$entered && !$blockindent) {
                $unguarded[] = trim($line);
            }
        }

        return [$entered, $unguarded];
    }

    /**
     * Every case enters a course before its first capability read, or is exempt by name.
     *
     * Changes that must make it fail: an action reading a course capability with no course entry in
     * front of it, as set_defaults, delete_default and get_cm_by_courseid did (gates K22F, K22G, K22H),
     * or a capability read moved above the require_login() of its case.
     *
     * @return void
     */
    public function test_every_action_enters_the_course_before_a_capability(): void {
        $cases = self::cases();
        $this->assertGreaterThan(30, count($cases), 'the scan no longer reads the actions');
        foreach (['update_ivitems_cache', 'set_defaults', 'delete_default', 'get_cm_by_courseid'] as $known) {
            $this->assertArrayHasKey($known, $cases, 'the scan no longer reads the actions');
        }

        $failing = [];
        foreach (array_diff_key($cases, self::EXEMPT) as $name => $body) {
            [$entered, $unguarded] = self::entry_of($body);
            if (!$entered || $unguarded) {
                $failing[$name] = $unguarded ?: 'enters no course';
            }
        }

        $this->assertSame([], $failing);
    }

    /**
     * A case that enters through the course-level rule enters the course it then acts on.
     *
     * The posted course is read once, handed to the rule, and is the course of every call the case
     * makes afterwards; a case that entered one course and wrote another would pass the test above.
     *
     * Changes that must make it fail: the rule called on anything but the posted course (gate K22J),
     * or the course variable assigned again after the rule answered.
     *
     * @return void
     */
    public function test_a_course_level_action_acts_on_the_course_it_entered(): void {
        $checked = [];
        foreach (self::cases() as $name => $body) {
            if (!str_contains($body, 'course_entry::')) {
                continue;
            }
            $checked[] = $name;
            $this->assertSame(
                1,
                preg_match_all('/course_entry::require_capability\(\$courseid, \'mod\/interactivevideo:\w+\'\);/', $body),
                "'$name' does not hand the posted course to the rule exactly once"
            );
            $this->assertSame(
                ["\$courseid = required_param('courseid', PARAM_INT);"],
                array_values(preg_grep('/\$courseid\s*=[^=]/', array_map('trim', explode("\n", $body)))),
                "'$name' takes its course from somewhere else, or changes it"
            );
            [, $after] = explode('course_entry::require_capability(', $body, 2);
            preg_match_all('/interactivevideo_util::\w+\(([^;]*)\);/', $after, $calls);
            $this->assertNotEmpty($calls[1], "'$name' does nothing with the course it entered");
            foreach ($calls[1] as $arguments) {
                $this->assertStringContainsString('$courseid', $arguments, "'$name' acts on another course");
            }
            $this->assertStringNotContainsString('context_course::instance(', $body, "'$name' builds a course context");
        }

        sort($checked);
        $this->assertSame(['delete_default', 'get_cm_by_courseid', 'set_defaults'], $checked);
    }

    /**
     * The exemptions are exact: each is a case, still needs its exemption, and reads what it lists.
     *
     * Changes that must make it fail: a capability read added to an exempt case outside a course it
     * entered, an exemption left behind for a case that now follows the rule, or one for a case that
     * is gone.
     *
     * @return void
     */
    public function test_the_exemptions_are_exact(): void {
        $cases = self::cases();

        $found = [];
        foreach (self::EXEMPT as $name => $reads) {
            $this->assertArrayHasKey($name, $cases, "'$name' is exempt and is no longer an action");
            [$entered, $unguarded] = self::entry_of($cases[$name]);
            $this->assertFalse($entered && !$unguarded, "'$name' follows the rule now: drop its exemption");
            $found[$name] = $unguarded;
        }

        $this->assertSame(self::EXEMPT, $found);
    }

    /**
     * The scan sees a read with no entry, an entry that covers one branch only, and a read above its entry.
     *
     * The control for the two tests above: on a file where nothing fails, a scan that matched nothing
     * would pass them too.
     *
     * @return void
     */
    public function test_the_scan_tells_the_shapes_apart(): void {
        $bare = "bare':\n        require_capability('x', \$coursecontext);\n        break;";
        $this->assertSame([false, ["require_capability('x', \$coursecontext);"]], self::entry_of($bare));

        $branch = "branch':\n        if (\$a) {\n            require_login(\$cm->course, false, \$cm);\n"
            . "            require_capability('x', \$context);\n        } else {\n"
            . "            require_capability('y', \$context);\n        }\n        break;";
        $this->assertSame([false, ["require_capability('y', \$context);"]], self::entry_of($branch));

        $late = "late':\n        if (!has_capability('x', \$context)) {\n            throw new moodle_exception('no');\n"
            . "        }\n        require_login(\$cm->course, false, \$cm);\n        break;";
        $this->assertSame([true, ["if (!has_capability('x', \$context)) {"]], self::entry_of($late));

        $rule = "rule':\n        \\mod_interactivevideo\\local\\course_entry::require_capability(\$courseid, 'x');\n"
            . "        interactivevideo_util::require_user_access(\$userid, \$context);\n        break;";
        $this->assertSame([true, []], self::entry_of($rule));

        // The course-less login of the top of the file, and the rule on a course the case did not post.
        $nocourse = "nocourse':\n        require_login(null, false);\n        require_capability('x', \$context);\n"
            . "        break;";
        $this->assertSame([false, ["require_capability('x', \$context);"]], self::entry_of($nocourse));
        $other = "other':\n        course_entry::require_capability(SITEID, 'x');\n"
            . "        require_capability('y', \$context);\n        break;";
        $this->assertSame([false, ["require_capability('y', \$context);"]], self::entry_of($other));

        // An entry on one line with its condition, and one in a block nested in a block.
        $oneline = "oneline':\n        if (\$a) { require_login(\$cm->course, false, \$cm); }\n"
            . "        require_capability('x', \$context);\n        break;";
        $this->assertSame([false, ["require_capability('x', \$context);"]], self::entry_of($oneline));
        $nested = "nested':\n        if (\$a) {\n            if (\$b) {\n"
            . "                require_login(\$cm->course, false, \$cm);\n            } else {\n"
            . "                require_capability('x', \$context);\n            }\n        }\n        break;";
        $this->assertSame([false, ["require_capability('x', \$context);"]], self::entry_of($nested));
    }
}
