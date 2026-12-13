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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Holds a rule claimed for every member of a class of files to every member the tree has.
 *
 * The members are found by glob, so a new entry script is checked the day it is added; an exemption names its
 * reason. From the fleet's template (moodle-dev/templates/tests/every_entry_script_test.php; K6).
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class every_entry_script_test extends \basic_testcase {
    /**
     * The rules: a name, the globs that enumerate its members, the regular expression each member must match, and
     * the members exempt from it, each with the reason in a comment.
     */
    private const RULES = [
        // Every page or endpoint of the plugin and its subplugins asks for a login (require_course_login() included,
        // or an admin page, which asks for it in admin_externalpage_setup()).
        'entry_scripts_require_login' => [
            'globs' => ['*.php', 'plugins/*/*.php'],
            'pattern' => '/(?<![\w>:])(?:require_login|require_course_login|admin_externalpage_setup)\(/',
            'exempt' => [
                'lib.php', // Not an entry script.
                'locallib.php', // Not an entry script.
                'mod_form.php', // Not an entry script.
                'settings.php', // Not an entry script.
                'version.php', // Not an entry script.
                'plugins/chapter/lib.php', // Not an entry script.
                'plugins/chapter/version.php', // Not an entry script.
                'plugins/contentbank/lib.php', // Not an entry script.
                'plugins/contentbank/version.php', // Not an entry script.
                'plugins/iframe/lib.php', // Not an entry script.
                'plugins/iframe/version.php', // Not an entry script.
                'plugins/richtext/lib.php', // Not an entry script.
                'plugins/richtext/version.php', // Not an entry script.
                'plugins/skipsegment/version.php', // Not an entry script.
                // The login is the poster rule's, asked first inside bunnystream::poster_target(): held by the rule
                // below and by bunny_poster_test.
                'bunnyposter.php',
            ],
        ],
        // A door that serves an image drawn on the course page decides through the poster rule, in the seam.
        'poster_doors_follow_the_poster_rule' => [
            'globs' => ['bunnyposter.php'],
            'pattern' => '/\\\\mod_interactivevideo\\\\local\\\\bunnystream::poster_target\(\$id, \$kind\)/',
            'exempt' => [],
        ],
    ];

    /**
     * Every (rule, member) pair the tree holds.
     *
     * @return array List of [rule name, path relative to the plugin root].
     */
    public static function members(): array {
        $root = dirname(__DIR__);
        $cases = [];
        foreach (self::RULES as $name => $rule) {
            foreach ($rule['globs'] as $glob) {
                foreach (glob($root . '/' . $glob) as $file) {
                    $relative = substr($file, strlen($root) + 1);
                    if (in_array($relative, $rule['exempt'], true)) {
                        continue;
                    }
                    $cases["{$name}: {$relative}"] = [$name, $relative];
                }
            }
        }
        return $cases;
    }

    /**
     * Each member of each rule's class holds the rule.
     *
     * @param string $name The rule.
     * @param string $relative The member, relative to the plugin root.
     */
    #[DataProvider('members')]
    public function test_every_member_holds_the_rule(string $name, string $relative): void {
        $source = file_get_contents(dirname(__DIR__) . '/' . $relative);
        $this->assertMatchesRegularExpression(
            self::RULES[$name]['pattern'],
            $source,
            "{$relative} does not hold the rule '{$name}'; add the check, or exempt it with the reason."
        );
    }

    /**
     * Every exemption still names a file, so a renamed member cannot keep a stale pass.
     */
    public function test_every_exemption_names_a_file(): void {
        foreach (self::RULES as $name => $rule) {
            foreach ($rule['exempt'] as $relative) {
                $this->assertFileExists(dirname(__DIR__) . '/' . $relative, "Rule '{$name}' exempts a missing file.");
            }
        }
    }

    /**
     * The rules see the shapes they claim: a script without a login, and a method or a mention, do not hold it.
     */
    public function test_the_login_rule_tells_the_shapes_apart(): void {
        $pattern = self::RULES['entry_scripts_require_login']['pattern'];
        $this->assertMatchesRegularExpression($pattern, "require_login(\$course, false, \$cm);");
        $this->assertMatchesRegularExpression($pattern, "require_course_login(\$id);");
        $this->assertMatchesRegularExpression($pattern, "admin_externalpage_setup('x');");
        $this->assertDoesNotMatchRegularExpression($pattern, "\$x->require_login(\$course);");
        $this->assertDoesNotMatchRegularExpression($pattern, "// The page asks for a login.");
    }
}
