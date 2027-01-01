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

use mod_interactivevideo\local\coursestaff;

/**
 * Every staff capability of the plugin is decided by the one staff rule.
 *
 * A course role outlives its holder's lapsed enrolment, and core's course entry admits that holder as a temporary
 * guest where a guest method needs no password, so a bare has_capability() on a staff capability is a door the
 * lapsed teacher walks through. The members are read from the tree, not listed: every production PHP file of the
 * plugin and its subplugins (tests and vendored libraries left out) is tokenised, and every call of a core
 * capability function must be in {@see coursestaff} or in the exemptions below, each with its reason. The one call
 * that is no member is a literal read of mod/interactivevideo:view, which learners and guests hold.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\coursestaff
 */
final class every_staff_door_test extends \advanced_testcase {
    /** @var string The learner's capability, whose literal reads are no staff decision. */
    private const LEARNER = 'mod/interactivevideo:view';

    /** @var string[] Core's capability functions, the reads the scan looks for. */
    private const READS = [
        'has_capability', 'has_any_capability', 'has_all_capabilities', 'require_capability', 'require_all_capabilities',
        'get_user_capability_course', 'get_user_capability_contexts', 'get_users_by_capability',
    ];

    /** @var string The file of the rule itself, where the reads are the rule. */
    private const RULE = 'classes/local/coursestaff.php';

    /** @var string The label of a call whose capability is not a literal the scan can read. */
    private const DYNAMIC = '(not a literal)';

    /**
     * The calls that may stay bare, by file, each with what it reads; the reason is beside each.
     *
     * @var array
     */
    private const EXEMPT = [
        // Asked of the restore's own user ($this->task->get_userid()), not $USER: an adhoc restore runs as nobody in
        // particular. Core's restore pages are the door, and they decide who restores.
        'backup/moodle2/restore_interactivevideo_course_settings.php' => ['mod/interactivevideo:manage'],
        // The plugins catalogue, a system context: an administrator's right, which no enrolment gives.
        'classes/external/get_plugins_catalog.php' => ['moodle/site:config'],
        // The courses a user teaches, built from enrol_get_users_courses($userid, true): only active enrolments
        // in courses the user may see reach the capability, and the user need not be the session's.
        'classes/local/course_entry.php' => [self::DYNAMIC],
        // Widens which learners' rows a report shows. Every caller asks the staff rule on viewreport or editreport first.
        'classes/local/group_visibility.php' => ['moodle/site:accessallgroups'],
        // Which columns of a report its viewer sees, decided as core decides them. The report's own door asked the
        // staff rule.
        'classes/local/report_field_visibility.php' => [
            'moodle/course:viewhiddenuserfields', 'moodle/site:viewuseridentity', 'moodle/user:viewalldetails',
        ],
        // How a report writes a name. The report's own door asked the staff rule.
        'classes/local/report_picture.php' => ['moodle/site:viewfullnames'],
        // The user an application key was minted for, in the system context: administrators are refused the key.
        'classes/output/mobile.php' => ['moodle/site:config'],
        // Links to core's own backup and restore pages, whose gate is core's.
        'classes/report_helper.php' => ['moodle/backup:backupactivity', 'moodle/restore:restoreactivity'],
        'interactions.php' => ['moodle/backup:backupactivity', 'moodle/restore:restoreactivity'],
        // Every learner in a report's group menu, asked after the report's staff rule.
        'locallib.php' => ['moodle/site:accessallgroups'],
        // What the content bank's buttons in the interaction form offer. They only draw links, and the links lead to
        // core's own content bank pages, which ask for themselves.
        'plugins/contentbank/classes/helper.php' => [
            'moodle/contentbank:useeditor', 'moodle/contentbank:upload', 'moodle/contentbank:useeditor',
            'moodle/contentbank:useeditor',
        ],
        // Whether an item may be used by, or a file added to, an activity being saved, exported or restored: asked
        // besides the staff rule of that door, and in a restore of the restoring user, who need not be the session's.
        'plugins/contentbank/classes/main.php' => ['moodle/contentbank:access', 'moodle/contentbank:access'],
        'view.php' => ['moodle/backup:backupactivity', 'moodle/restore:restoreactivity'],
    ];

    /**
     * The staff reads of a piece of PHP code, as labels in the order they appear.
     *
     * A read is a call of one of core's capability functions (not a method of the same name, not its declaration)
     * whose capability is anything but the learner's: another literal, a list, or something that is not a literal.
     *
     * @param string $code The PHP code.
     * @return string[] One label per read: the capabilities it names, the learner's left out, joined by '|', or the
     *     dynamic label.
     */
    private static function staff_reads(string $code): array {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            fn(\PhpToken $token) => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG])
        ));
        $reads = [];
        foreach ($tokens as $i => $token) {
            $name = strtolower(ltrim($token->text, '\\'));
            if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || !in_array($name, self::READS, true)) {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            if ($before && $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW])) {
                continue;
            }
            if (($tokens[$i + 1]->text ?? '') !== '(') {
                continue;
            }
            // The first argument: every token up to the comma or the bracket that closes it at its own depth.
            $argument = [];
            $depth = 0;
            for ($j = $i + 2; isset($tokens[$j]); $j++) {
                $text = $tokens[$j]->text;
                if ($depth === 0 && ($text === ',' || $text === ')')) {
                    break;
                }
                if ($text === '(' || $text === '[') {
                    $depth++;
                } else if ($text === ')' || $text === ']') {
                    $depth--;
                }
                $argument[] = $tokens[$j];
            }
            $literals = [];
            $readable = $argument !== [];
            foreach ($argument as $part) {
                if ($part->is(T_CONSTANT_ENCAPSED_STRING)) {
                    $literals[] = substr($part->text, 1, -1);
                } else if (!in_array($part->text, ['[', ']', ','], true)) {
                    $readable = false;
                }
            }
            if (!$readable) {
                $reads[] = self::DYNAMIC;
                continue;
            }
            $staff = array_diff($literals, [self::LEARNER]);
            if ($staff) {
                $reads[] = implode('|', $staff);
            }
        }
        return $reads;
    }

    /**
     * The production PHP files of the plugin and its subplugins, relative to the plugin's root.
     *
     * @return string[]
     */
    private static function production_files(): array {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if (
                $file->getExtension() !== 'php'
                || preg_match('~^(?:tests|libraries|vendor|node_modules|js)/|/(?:tests|vendor|node_modules)/~', $relative)
            ) {
                continue;
            }
            $files[] = $relative;
        }
        sort($files);
        return $files;
    }

    /**
     * No staff capability is read outside the rule, except where an exemption says why.
     *
     * Changes that must make it fail: a door that asks has_capability() or require_capability() on any capability but
     * the learner's itself, in the module or in a subplugin, or one that asks it through a variable.
     *
     * @return void
     */
    public function test_every_staff_read_goes_through_the_rule(): void {
        global $CFG;
        $files = self::production_files();
        $this->assertContains('ajax.php', $files, 'the scan no longer reads the plugin');
        $this->assertContains('plugins/iframe/ajax.php', $files, 'the scan no longer reads the subplugins');
        $this->assertContains(self::RULE, $files);

        $found = [];
        foreach ($files as $relative) {
            if ($relative === self::RULE) {
                continue;
            }
            $reads = self::staff_reads(file_get_contents($CFG->dirroot . '/mod/interactivevideo/' . $relative));
            if ($reads) {
                $found[$relative] = $reads;
            }
        }
        ksort($found);
        $exempt = self::EXEMPT;
        ksort($exempt);

        $this->assertSame($exempt, $found);
    }

    /**
     * The rule's own file reads the capability, so the scan has something to see there.
     *
     * @return void
     */
    public function test_the_rule_is_where_the_capability_is_read(): void {
        global $CFG;
        $reads = self::staff_reads(file_get_contents($CFG->dirroot . '/mod/interactivevideo/' . self::RULE));
        $this->assertSame(
            ['moodle/course:viewhiddencourses', self::DYNAMIC, self::DYNAMIC],
            $reads,
            'enters() asks for a hidden course, and is_staff() and require_staff() ask the capability'
        );
    }

    /**
     * The scan tells a bare read from what is not one.
     *
     * The control for the test above: a scan that matched nothing would pass it on a clean tree.
     *
     * @return void
     */
    public function test_the_scan_tells_the_shapes_apart(): void {
        $code = <<<'PHP'
            <?php
            require_capability('mod/interactivevideo:edit', $context);
            if (!\has_capability("mod/interactivevideo:viewreport", $context)) {
                return;
            }
            has_any_capability(['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance'], $context);
            has_capability($capability, $context);
            has_capability("$prefix:edit", $context);
            require_capability('mod/interactivevideo:view', $context);
            has_capability('moodle/site:accessallgroups', $context);
            require_all_capabilities(['mod/interactivevideo:view', 'mod/interactivevideo:edit'], $context);
            get_user_capability_course('mod/interactivevideo:edit' . $suffix);
            course_entry::require_capability($courseid, 'mod/interactivevideo:manage');
            $this->has_capability('mod/interactivevideo:edit', $context);
            coursestaff::require_staff($context, 'mod/interactivevideo:edit');
            // A comment: has_capability('mod/interactivevideo:edit', $context).
            function require_capability($capability, $context) {
            }
            PHP;
        $this->assertSame([
            'mod/interactivevideo:edit',
            'mod/interactivevideo:viewreport',
            'mod/interactivevideo:manage|mod/interactivevideo:addinstance',
            self::DYNAMIC,
            self::DYNAMIC,
            'moodle/site:accessallgroups',
            'mod/interactivevideo:edit',
            self::DYNAMIC,
        ], self::staff_reads($code));
    }
}
