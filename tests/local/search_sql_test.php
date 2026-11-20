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

namespace mod_interactivevideo\local;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The accent-insensitive LIKE helper's extension lookup.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(search_sql::class)]
final class search_sql_test extends \advanced_testcase {
    /**
     * The extension is looked up once per request, however many fragments a report page builds.
     *
     * @return void
     */
    public function test_the_extension_is_looked_up_once_per_request(): void {
        global $DB;
        if ($DB->get_dbfamily() !== 'postgres') {
            $this->markTestSkipped('Only PostgreSQL looks the extension up.');
        }
        $this->resetAfterTest();

        $before = $DB->perf_get_reads();
        $first = search_sql::has_unaccent();
        $this->assertSame(1, $DB->perf_get_reads() - $before, 'the control: the first call reads pg_extension');
        for ($i = 0; $i < 5; $i++) {
            search_sql::sql_like_ai('u.firstname', ':q' . $i);
            $this->assertSame($first, search_sql::has_unaccent());
        }
        $this->assertSame(1, $DB->perf_get_reads() - $before);
    }
}
