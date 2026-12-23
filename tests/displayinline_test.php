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

use mod_interactivevideo\tests\fixtures\duplicate_progress;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/fixtures/duplicate_progress.php');

/**
 * Tests for the completion read behind the inline activity card.
 *
 * The card renders on the course page, once per inline activity, for every learner who loads it, so
 * what this one statement asks the database for is the plugin's largest multiplier.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_card_progress')]
final class displayinline_test extends \advanced_testcase {
    use duplicate_progress;

    /**
     * Make the pair unique again after a test that needed two rows.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->forbid_duplicate_progress();
        parent::tearDown();
    }

    /**
     * Insert a completion row directly.
     *
     * The function under test reads interactivevideo_completion by (cmid, userid) and nothing else,
     * so no activity is built, and two rows for one pair can be inserted directly.
     *
     * @param int $instanceid The interactive video instance id, stored in the cmid column.
     * @param int $userid The learner.
     * @param array $overrides Column values to override.
     * @return int The id of the inserted row.
     */
    private function insert_completion($instanceid, $userid, array $overrides = []): int {
        global $DB;

        return $this->insert_progress_row((object) array_merge([
            'cmid' => $instanceid,
            'userid' => $userid,
            'timecreated' => time(),
            'timecompleted' => 0,
            'timeended' => 0,
            'xp' => 0,
            'completeditems' => '[]',
            'completionpercentage' => 0,
            'completiondetails' => '[]',
            'lastviewed' => 0,
        ], $overrides));
    }

    /**
     * The card asks for the columns it reads, and not for the row.
     *
     * The property set of the returned record tells get_records()'s $fields from its $sort: a column
     * list passed as the sort comes back with every column, completiondetails (TEXT) included.
     *
     * @return void
     */
    public function test_card_progress_selects_only_the_columns_the_card_reads(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $this->insert_completion(4242, $user->id, ['xp' => 30, 'completeditems' => '[7]']);

        $record = interactivevideo_card_progress(4242, $user->id);
        $this->assertNotFalse($record);
        $this->assertSame(
            ['id', 'xp', 'completeditems', 'completionpercentage'],
            array_keys((array) $record),
            'the card fetched columns it does not read'
        );
        // The values still arrive, so this is a narrower read and not a broken one.
        $this->assertEquals(30.0, (float) $record->xp);
        $this->assertSame('[7]', $record->completeditems);

        // Only the analytics card reads the details, so only it pays for the column.
        $withdetails = interactivevideo_card_progress(4242, $user->id, true);
        $this->assertSame(
            ['id', 'xp', 'completeditems', 'completionpercentage', 'completiondetails'],
            array_keys((array) $withdetails),
            'the analytics card did not get completiondetails'
        );
    }

    /**
     * A learner with no row gets false, which is what marks the card as never opened.
     *
     * Reading through {@see \interactivevideo_util::get_progress()} instead would never return false,
     * and the "New" badge would disappear from every course page.
     *
     * @return void
     */
    public function test_card_progress_reports_a_learner_who_has_no_row(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();

        // Control: the same call finds a row once there is one, so false means absent and not broken.
        $this->assertFalse(interactivevideo_card_progress(4242, $user->id));
        $this->insert_completion(4242, $user->id);
        $this->assertNotFalse(interactivevideo_card_progress(4242, $user->id));
    }

    /**
     * With duplicate rows the card shows the one a merge keeps.
     *
     * A site whose upgrade has not made (cmid, userid) unique yet can hold two rows of a pair; ordering
     * by id makes the card show the lowest id, which the merge keeps.
     *
     * @return void
     */
    public function test_card_progress_picks_the_row_the_reconciler_keeps(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $first = $this->insert_completion(4242, $user->id, ['xp' => 90, 'completeditems' => '[1,2,3]']);
        $second = $this->insert_completion(4242, $user->id, ['xp' => 5, 'completeditems' => '[1]']);

        /* The control: the two orderings have to disagree, or this passes without deciding anything.
           The lower id carries the higher xp, so sorting by xp would answer with the other row. */
        $this->assertLessThan($second, $first);

        $record = interactivevideo_card_progress(4242, $user->id);
        $this->assertNotFalse($record);
        $this->assertSame((string) $first, (string) $record->id, 'the card did not show the surviving row');
        $this->assertSame('[1,2,3]', $record->completeditems);
    }
}
