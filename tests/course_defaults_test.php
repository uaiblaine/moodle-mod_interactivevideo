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

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Tests for the course default settings lookup behind drag-and-drop upload.
 *
 * On a cold cache the lookup must reach the settings row, by its courseid column, or uploads
 * silently miss the course defaults.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'get_course_settings')]
final class course_defaults_test extends \advanced_testcase {
    /**
     * Cold cache, settings row exists: the defaults come back, and the cache is filled.
     *
     * Changes that must make it fail: casting the cache answer to an object before testing it for a
     * miss (the row is never read), or querying a column the settings table lacks (a dml exception).
     *
     * @return void
     */
    public function test_cold_cache_with_a_settings_row_applies_the_defaults(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'completion' => 1,
            'completionpercentage' => 75,
            'displayoptions' => json_encode(['showdescription' => 1]),
            'extendedcompletion' => '[]',
        ]);

        $settings = \interactivevideo_util::get_course_settings((int) $course->id);

        $this->assertEquals(75, $settings->completionpercentage);
        $this->assertEquals(1, $settings->completion);
        $this->assertSame(['showdescription' => 1], json_decode($settings->displayoptions, true));

        // And the answer was published, so the next read is a hit rather than a query.
        $cache = \cache::make('mod_interactivevideo', 'interactivevideo_settings');
        $this->assertNotFalse($cache->get($course->id), 'the settings row was not cached');
    }

    /**
     * Cold cache, no settings row: an empty answer, no fatal — and the empty answer is cached.
     *
     * The empty answer is cached as an empty array, not left as a miss
     * ({@see \interactivevideo_util::get_course_settings()}). The second call reading nothing from
     * the database proves it: a falsy check on the cached value would read it as a miss and query again.
     *
     * @return void
     */
    public function test_cold_cache_without_a_settings_row_is_empty_and_cached(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();

        $settings = \interactivevideo_util::get_course_settings((int) $course->id);

        $this->assertInstanceOf(\stdClass::class, $settings);
        $this->assertSame([], get_object_vars($settings), 'a course without settings must yield no defaults');
        $this->assertFalse(isset($settings->displayoptions));

        $cache = \cache::make('mod_interactivevideo', 'interactivevideo_settings');
        $this->assertNotFalse($cache->get($course->id), 'the empty answer must be cached, not left as a miss');

        $reads = $DB->perf_get_reads();
        $again = \interactivevideo_util::get_course_settings((int) $course->id);
        $this->assertSame([], get_object_vars($again));
        $this->assertSame($reads, $DB->perf_get_reads(), 'a cached empty answer must not re-query the database');
    }

    /**
     * The drag-and-drop handler resolves its defaults through the helper, and only through it.
     *
     * Structural, because running the whole drag-and-drop pipeline exercises mostly unrelated CSV
     * plumbing. The negative half keeps the handler from querying the settings table directly again,
     * around the tested helper.
     *
     * @return void
     */
    public function test_the_dnd_handler_resolves_defaults_through_the_helper(): void {
        $source = file_get_contents(__DIR__ . '/../lib.php');
        $this->assertNotEmpty($source);

        $start = strpos($source, 'function interactivevideo_dndupload_handle(');
        $this->assertNotFalse($start, 'the dnd handler has been renamed; this test needs updating');
        $end = strpos($source, "\nfunction ", $start);
        $body = $end === false ? substr($source, $start) : substr($source, $start, $end - $start);

        $this->assertStringContainsString(
            'interactivevideo_util::get_course_settings(',
            $body,
            'the dnd handler no longer resolves course defaults through the helper'
        );
        $this->assertStringNotContainsString(
            "get_record('interactivevideo_settings'",
            $body,
            'the dnd handler queries the settings table directly again, around the tested helper'
        );
    }
}
