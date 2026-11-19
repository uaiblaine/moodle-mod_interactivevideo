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

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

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
    /**
     * Insert a completion row directly.
     *
     * The function under test reads interactivevideo_completion by (cmid, userid) and nothing else,
     * so a whole activity would only be scenery — and building one is the thing that makes it hard
     * to have two rows for the same pair, which is exactly the state worth testing.
     *
     * @param int $instanceid The interactive video instance id, stored in the cmid column.
     * @param int $userid The learner.
     * @param array $overrides Column values to override.
     * @return int The id of the inserted row.
     */
    private function insert_completion($instanceid, $userid, array $overrides = []): int {
        global $DB;

        return (int) $DB->insert_record('interactivevideo_completion', (object) array_merge([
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
     * The column list was landing in get_records()'s third parameter, which is $sort: the query
     * ordered by a TEXT column and then selected everything anyway, dragging completiondetails
     * through every course page render. Asserting the property set of the returned record is what
     * distinguishes the two parameters — a list in the wrong slot comes back with every column.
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
     * Worth its own assertion because the tempting alternative — reading through
     * interactivevideo_util::get_progress(), which is cache-first — never returns false, and would
     * retire the "New" badge across every course page with nothing failing anywhere.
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
     * With duplicate rows the card shows the one the reconciler keeps.
     *
     * Nothing stops a second row for a pair — there is no unique index, which is why the reconciler
     * has a dedupe pass — and the ordering decides which of them a learner sees. It used to be
     * whichever had the lowest xp, because the column list had landed in the sort parameter; the
     * reconciler merges into the lowest id, so the two disagreed about which row was the learner's.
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
