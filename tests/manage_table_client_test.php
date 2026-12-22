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
 * An icon of the management table is answered by one module only.
 *
 * manage.php loads launch.js beside manage.js, as every page of a course does, and both listen on the document for the
 * same classes. launch.js leaves the table's icons to manage.js; without that, a click opens the full page over the
 * table's own form, and a Ctrl or Cmd click opens the form twice. With no JavaScript test harness here, these
 * assertions read the source and the bundle's source map.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class manage_table_client_test extends \basic_testcase {
    /** @var string The first statement of a launch.js handler that manage.js also has. */
    private const GUARD = '/^\s*if \(inManageTable\(this\)\) \{\s*return;\s*\}/';

    /**
     * The delegated click handlers of a module: selector => the text that follows the handler's opening brace.
     *
     * @param string $source The module source.
     * @return array
     */
    private function click_handlers(string $source): array {
        $pattern = '/\$\(document\)\.on\([\'"]click[\'"], ([\'"])(.+?)\1, (?:async )?function\(\w*\) \{/';
        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $handlers = [];
        foreach ($matches as $match) {
            $handlers[$match[2][0]] = substr($source, $match[0][1] + strlen($match[0][0]), 400);
        }

        return $handlers;
    }

    /**
     * Every class both modules listen for is left to manage.js inside the table.
     *
     * @return void
     */
    public function test_launch_leaves_the_table_icons_to_manage(): void {
        $launch = $this->click_handlers(file_get_contents(__DIR__ . '/../amd/src/launch.js'));
        $manage = $this->click_handlers(file_get_contents(__DIR__ . '/../amd/src/manage.js'));
        $shared = array_intersect_key($launch, $manage);

        $this->assertEqualsCanonicalizing(['.launch-report', '.iv_quickform'], array_keys($shared));
        foreach ($shared as $selector => $body) {
            $this->assertMatchesRegularExpression(self::GUARD, $body, "launch.js also answers $selector in the table");
        }
    }

    /**
     * The guard names the table manage.php prints.
     *
     * @return void
     */
    public function test_the_guard_names_the_table_of_the_page(): void {
        $this->assertStringContainsString(
            "closest('#videolist')",
            file_get_contents(__DIR__ . '/../amd/src/launch.js')
        );
        $this->assertStringContainsString(
            '<table id="videolist"',
            file_get_contents(__DIR__ . '/../templates/managelist.mustache')
        );
    }

    /**
     * The committed bundle was built from the source that carries the guard.
     *
     * @return void
     */
    public function test_the_bundle_carries_the_guard(): void {
        $map = json_decode(file_get_contents(__DIR__ . '/../amd/build/launch.min.js.map'), true);
        $this->assertSame(file_get_contents(__DIR__ . '/../amd/src/launch.js'), $map['sourcesContent'][0]);
    }
}
