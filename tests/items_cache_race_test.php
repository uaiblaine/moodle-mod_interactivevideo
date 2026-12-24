<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo;

use mod_interactivevideo\tests\fixtures\interleaving_database;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once(__DIR__ . '/fixtures/interleaving_database.php');

/**
 * The shared list of an activity's interactions never stays older than the table.
 *
 * The list has no expiry, so one from before an edit, cached after the edit dropped the entry, would be what every
 * learner is graded against until somebody edits the activity again.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'get_cached_items')]
#[CoversMethod(\interactivevideo_util::class, 'import_annotations_with_report')]
final class items_cache_race_test extends \advanced_testcase {
    /** @var \stdClass The activity. */
    private $instance;

    /** @var \component_generator_base The plugin's generator. */
    private $ivgenerator;

    /** @var \moodle_database The database, while a test has another in its place. */
    private $realdb;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->realdb = $DB;
        $this->ivgenerator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $this->instance = $this->ivgenerator->create_instance(['course' => $this->getDataGenerator()->create_course()->id]);
    }

    protected function tearDown(): void {
        global $DB;
        $DB = $this->realdb;
        parent::tearDown();
    }

    /**
     * Run something with another request landing after one statement of it.
     *
     * @param callable $work The code under test.
     * @param string $method The database method the other request lands after.
     * @param callable $other The other request.
     * @return mixed What the work returned.
     */
    private function with_interleaved(callable $work, string $method, callable $other) {
        global $DB;
        $wrapped = new interleaving_database($this->realdb, $method, 'interactivevideo_items', function () use ($other) {
            global $DB;
            $wrapped = $DB;
            $DB = $this->realdb;
            $other();
            $DB = $wrapped;
        });
        $DB = $wrapped;
        try {
            return $work();
        } finally {
            $DB = $this->realdb;
            $this->assertNull($wrapped->run, 'control: the other request ran inside the work');
        }
    }

    public function test_a_list_read_before_an_edit_is_not_left_in_the_cache(): void {
        $first = $this->ivgenerator->create_item($this->instance, ['xp' => 10]);
        \interactivevideo_util::invalidate_items_cache($this->instance->id);

        $second = null;
        $answer = $this->with_interleaved(
            fn() => \interactivevideo_util::get_cached_items($this->instance->id),
            'get_records',
            function () use (&$second) {
                $second = $this->ivgenerator->create_item($this->instance, ['xp' => 20]);
                \interactivevideo_util::invalidate_items_cache($this->instance->id);
            }
        );

        $this->assertArrayHasKey($first->id, $answer);
        $this->assertArrayHasKey($second->id, $answer);
        $this->assertArrayHasKey($second->id, \interactivevideo_util::get_cached_items($this->instance->id));
    }

    public function test_an_unchanged_list_is_cached(): void {
        $this->ivgenerator->create_item($this->instance, ['xp' => 10]);
        \interactivevideo_util::invalidate_items_cache($this->instance->id);

        $answer = \interactivevideo_util::get_cached_items($this->instance->id);

        $cached = \cache::make('mod_interactivevideo', 'iv_items_by_cmid')->get($this->instance->id);
        $this->assertNotEmpty($cached);
        $this->assertEquals($answer, $cached);
    }

    /**
     * The rewrite of the references between imported interactions reaches a list cached before it.
     */
    public function test_an_import_drops_the_list_cached_before_its_references_were_rewritten(): void {
        global $DB, $PAGE;
        $source = $this->ivgenerator->create_instance(['course' => $this->getDataGenerator()->create_course()->id]);
        $one = $this->ivgenerator->create_item($source, ['type' => 'richtext']);
        $two = $this->ivgenerator->create_item($source, ['type' => 'richtext']);
        $DB->set_field('interactivevideo_items', 'text1', '@@ANNOID#' . $one->id, ['id' => $two->id]);
        $context = \context_module::instance($this->instance->cmid);
        $PAGE = new \moodle_page();

        // The one read of a single row by the import is the first step of the rewrite, after its own invalidation.
        $report = $this->with_interleaved(
            fn() => \interactivevideo_util::import_annotations_with_report([['id' => $one->id], ['id' => $two->id]], $context->id),
            'get_record',
            fn() => \interactivevideo_util::get_cached_items($this->instance->id)
        );

        [$newone, $newtwo] = array_map(fn($row) => $row->id, $report['new']);
        $this->assertSame(
            '@@ANNOID#' . $newone,
            \interactivevideo_util::get_cached_items($this->instance->id)[$newtwo]->text1
        );
    }
}
