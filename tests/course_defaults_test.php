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
 * @copyright  2026 Anderson Blaine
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

        $start = strpos($source, 'function interactivevideo_dndupload_create_activities(');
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

    /**
     * Cold cache, settings row: a new activity's form starts from the course defaults, not the site's.
     *
     * Two readers decide it, and both must reach the row: the mod form applies the course values
     * (completionpercentage), and interactivevideo_appearanceandbehavior_form() skips the site defaults
     * when the course has any (the site theme). Changes that must make it fail: either reader going back
     * to the cache alone, which misses on a fresh node, after a purge or an eviction.
     *
     * @return void
     */
    public function test_new_activity_form_takes_the_course_defaults_on_a_cold_cache(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $this->insert_course_settings((int) $course->id);
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');
        set_config('defaulttheme', 'sitetheme', 'mod_interactivevideo');

        $defaults = $this->new_activity_form_defaults($course);

        $this->assertEquals(75, $defaults['completionpercentage'] ?? null, 'the course completion default was missed');
        $this->assertArrayNotHasKey('theme', $defaults, 'the site defaults were applied over a course that has its own');
    }

    /**
     * Control: with course settings off, the same course and cold cache give the site defaults.
     *
     * @return void
     */
    public function test_new_activity_form_takes_the_site_defaults_when_course_settings_are_off(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $this->insert_course_settings((int) $course->id);
        set_config('enablecoursesettings', 0, 'mod_interactivevideo');
        set_config('defaulttheme', 'sitetheme', 'mod_interactivevideo');

        $defaults = $this->new_activity_form_defaults($course);

        $this->assertNotEquals(75, $defaults['completionpercentage'] ?? null);
        $this->assertSame('sitetheme', $defaults['theme'] ?? null);
    }

    /**
     * Only the helper and the settings form, which writes the entry, touch the course settings cache.
     *
     * The form test above cannot tell its two readers apart: interactivevideo_appearanceandbehavior_form()
     * reads first and fills the cache, so a second reader going back to the cache alone still finds a warm
     * entry there. A reader that does not go through get_course_settings() is the defect either way, so the
     * production files are scanned for it.
     *
     * @return void
     */
    public function test_course_settings_cache_is_read_only_through_the_helper(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $allowed = ['locallib.php', 'classes/form/settings_form.php'];
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = ltrim(substr($file->getPathname(), strlen($root)), '/');
            if ($file->getExtension() !== 'php' || preg_match('~^(tests|lang|db|vendor|plugins)/~', $relative)) {
                continue;
            }
            if (in_array($relative, $allowed, true)) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (preg_match("~cache::make\(\s*'mod_interactivevideo',\s*'interactivevideo_settings'~", $source)) {
                $offenders[] = $relative;
            }
        }
        $this->assertSame([], $offenders, 'these files read the course settings cache without the database fallback');
    }

    /**
     * Writes a course settings row straight to the table, leaving the cache cold.
     *
     * @param int $courseid The course.
     * @return void
     */
    private function insert_course_settings(int $courseid): void {
        global $DB;
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $courseid,
            'timecreated' => time(),
            'timemodified' => time(),
            'completion' => 1,
            'completionpercentage' => 75,
            'displayoptions' => json_encode(['showdescription' => 1, 'usecustomposterimage' => 0, 'grade' => 100]),
            'extendedcompletion' => '[]',
            'displayasstartscreen' => 0,
            'endscreentext' => '',
        ]);
        $cache = \cache::make('mod_interactivevideo', 'interactivevideo_settings');
        $this->assertFalse($cache->get($courseid), 'the cache is meant to be cold');
    }

    /**
     * Builds the form for a new activity in the course's first section and returns its default values.
     *
     * @param \stdClass $course The course.
     * @return array The form's defaults, by element name.
     */
    private function new_activity_form_defaults(\stdClass $course): array {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/mod_form.php');

        [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 1);
        // The form reads the section's visibility through the global course, which set_course() sets.
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'interactivevideo', 'course' => $course->id, 'section' => 1]);
        $form = new \mod_interactivevideo_mod_form($data, 1, null, $course);
        $quickform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
        return $quickform->_defaultValues;
    }
}
