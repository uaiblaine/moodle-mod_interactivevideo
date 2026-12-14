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

use mod_interactivevideo\local\item_context_repair;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * An interaction belongs to the activity its annotationid names; its stored contextid decides nothing.
 *
 * The fixture is the case where the two disagree: a row of activity A whose contextid an older copy left as
 * activity B's. Deciding by the contextid refused the row in A and let it be reached from B.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(item_context_repair::class)]
#[CoversMethod(\interactivevideo_util::class, 'require_item_in_context')]
#[CoversMethod(\interactivevideo_util::class, 'get_item_context')]
#[CoversMethod(\interactivevideo_util::class, 'copy_item')]
final class item_context_test extends \advanced_testcase {
    /** @var \stdClass Activity A, which owns the row. */
    private $own;

    /** @var \context_module A's context. */
    private $owncontext;

    /** @var \stdClass Activity B, whose context the row's stale contextid names. */
    private $other;

    /** @var \context_module B's context. */
    private $othercontext;

    /** @var \stdClass A row of A carrying B's context. */
    private $stale;

    /**
     * Two activities, and a row of the first stamped with the second's context.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $ivgenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $course = $generator->create_course();
        $this->own = $ivgenerator->create_instance(['course' => $course->id]);
        $this->other = $ivgenerator->create_instance(['course' => $course->id]);
        $this->owncontext = \context_module::instance($this->own->cmid);
        $this->othercontext = \context_module::instance($this->other->cmid);
        $this->stale = $ivgenerator->create_item($this->own, ['contextid' => $this->othercontext->id, 'title' => 'Stale']);
    }

    /**
     * The stale row is reachable in its own activity and refused from the activity its contextid names.
     *
     * @return void
     */
    public function test_a_stale_contextid_decides_nothing(): void {
        $item = \interactivevideo_util::require_item_in_context($this->stale->id, $this->owncontext);
        $this->assertSame((int) $this->stale->id, (int) $item->id, 'reachable in its own activity');
        $this->assertSame((int) $this->owncontext->id, (int) \interactivevideo_util::get_item_context($item)->id);

        try {
            \interactivevideo_util::require_item_in_context($this->stale->id, $this->othercontext);
            $this->fail('A row was reached from the activity its stale contextid names.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidrecord', $e->errorcode);
        }
    }

    /**
     * A copy of the stale row is written with its activity's context.
     *
     * @return void
     */
    public function test_a_copy_of_a_stale_row_carries_its_own_context(): void {
        global $DB;
        $copy = \interactivevideo_util::copy_item($this->stale->id, $this->owncontext->id, 5);

        $this->assertSame((int) $this->own->id, (int) $copy->annotationid);
        $stored = (int) $DB->get_field('interactivevideo_items', 'contextid', ['id' => $copy->id]);
        $this->assertSame((int) $this->owncontext->id, $stored);
    }

    /**
     * The repair points a stale row at its activity's context and leaves the rest alone.
     *
     * A correct row, a row with no contextid and a row whose activity no longer exists are untouched; a second run
     * finds nothing.
     *
     * @return void
     */
    public function test_the_repair_rewrites_only_stale_rows(): void {
        global $DB;
        $ivgenerator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $correct = $ivgenerator->create_item($this->own, []);
        $empty = $ivgenerator->create_item($this->own, ['contextid' => null]);
        $gone = $ivgenerator->create_item($this->other, ['contextid' => $this->owncontext->id]);
        // An orphan: the row's activity is gone, so it has no context to be pointed at.
        $DB->set_field('interactivevideo_items', 'annotationid', (int) $this->other->id + 1000, ['id' => $gone->id]);
        $contextof = fn(\stdClass $row) => $DB->get_field('interactivevideo_items', 'contextid', ['id' => $row->id]);

        $this->assertSame(1, item_context_repair::run());

        $this->assertEquals($this->owncontext->id, $contextof($this->stale), 'the stale row is repaired');
        $this->assertEquals($this->owncontext->id, $contextof($correct));
        $this->assertNull($contextof($empty));
        $this->assertEquals($this->owncontext->id, $contextof($gone), 'the orphan is left alone');
        $this->assertSame(0, item_context_repair::run());
    }

    /**
     * The upgrade step runs the repair at the version that ships it.
     *
     * @return void
     */
    public function test_the_upgrade_step_runs_the_repair(): void {
        global $CFG;
        $upgrade = file_get_contents($CFG->dirroot . '/mod/interactivevideo/db/upgrade.php');
        $this->assertSame(1, preg_match('/if \(\$oldversion < 2026121306\) \{(.*?)\n    \}/s', $upgrade, $step));
        $this->assertStringContainsString('item_context_repair::run()', $step[1]);
        $this->assertStringContainsString("upgrade_mod_savepoint(true, 2026121306, 'interactivevideo')", $step[1]);
    }
}
