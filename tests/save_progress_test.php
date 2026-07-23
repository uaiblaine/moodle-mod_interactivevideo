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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Tests for save_progress() and reconcile_completion_from_log().
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_util::save_progress
 * @covers     \interactivevideo_util::reconcile_completion_from_log
 * @covers     \mod_interactivevideo\completion_reconciler
 */
final class save_progress_test extends \advanced_testcase {
    /**
     * A second save_progress() with a stale completeditems snapshot must not drop the item
     * persisted by the first call (the historic race that orphaned log rows).
     */
    public function test_stale_snapshot_does_not_drop_items(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $cmid = 4242; // Arbitrary instance id; passing updatestate false avoids a real course module lookup.

        // First interaction marked done.
        \interactivevideo_util::save_progress(
            $cmid,
            $user->id,
            json_encode(['10']),
            json_encode(['id' => 10, 'hasDetails' => true]),
            true,
            'textannotation',
            'details-10',
            0,
            50,
            0,
            0,
            0,
            false,
            0
        );

        // Second interaction marked done, but with a STALE completeditems snapshot omitting item 10.
        \interactivevideo_util::save_progress(
            $cmid,
            $user->id,
            json_encode(['20']),
            json_encode(['id' => 20, 'hasDetails' => true]),
            true,
            'textannotation',
            'details-20',
            0,
            50,
            0,
            0,
            0,
            false,
            0
        );

        $record = $DB->get_record('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $user->id]);
        $this->assertNotEmpty($record);
        $completeditems = array_map('strval', json_decode($record->completeditems));
        sort($completeditems);
        $this->assertEquals(['10', '20'], $completeditems);

        // No orphan logs: every logged annotation id must be present in completeditems.
        $loggedids = $DB->get_fieldset_select(
            'interactivevideo_log',
            'DISTINCT annotationid',
            'cmid = :cmid AND userid = :userid',
            ['cmid' => $cmid, 'userid' => $user->id]
        );
        sort($loggedids);
        $this->assertEquals([10, 20], array_map('intval', $loggedids));
        foreach ($loggedids as $logid) {
            $this->assertContains((string) $logid, $completeditems);
        }
    }

    /**
     * mark-undone must remove the item from completeditems and delete its log row.
     */
    public function test_mark_undone_removes_item_and_log(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $cmid = 4343;

        \interactivevideo_util::save_progress(
            $cmid,
            $user->id,
            json_encode(['10']),
            json_encode(['id' => 10, 'hasDetails' => true]),
            true,
            'textannotation',
            'details-10',
            0,
            100,
            0,
            0,
            0,
            false,
            0
        );
        \interactivevideo_util::save_progress(
            $cmid,
            $user->id,
            json_encode([]),
            json_encode(['id' => 10, 'hasDetails' => true]),
            false,
            'textannotation',
            '',
            0,
            0,
            0,
            0,
            0,
            false,
            0
        );

        $record = $DB->get_record('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $user->id]);
        $this->assertEquals([], json_decode($record->completeditems));
        $logexists = $DB->record_exists(
            'interactivevideo_log',
            ['cmid' => $cmid, 'userid' => $user->id, 'annotationid' => 10]
        );
        $this->assertFalse($logexists);
    }

    /**
     * save_progress() must create the completion record when none exists yet.
     */
    public function test_creates_missing_completion(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $cmid = 777;

        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $user->id]));

        \interactivevideo_util::save_progress(
            $cmid,
            $user->id,
            json_encode(['5']),
            json_encode(['id' => 5, 'hasDetails' => false]),
            true,
            'textannotation',
            '',
            0,
            100,
            0,
            0,
            0,
            false,
            0
        );

        $record = $DB->get_record('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $user->id]);
        $this->assertNotEmpty($record);
        $this->assertEquals(['5'], json_decode($record->completeditems));
    }

    /**
     * xp and completionpercentage must be derived server-side from the merged state, ignoring
     * stale/mismatched client values, without trusting the client's xp param.
     */
    public function test_recomputes_xp_and_percentage_server_side(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $cmid = 5454;

        // Item 10 done, earned xp 5. Client reports count 1 of a 2-item video (50%). The xp param 999
        // is deliberately bogus and must be ignored in favour of the per-item detail xp.
        \interactivevideo_util::save_progress(
            $cmid,
            $user->id,
            json_encode(['10']),
            json_encode(['id' => 10, 'hasDetails' => true, 'xp' => 5]),
            true,
            'textannotation',
            'd10',
            0,
            50,
            0,
            0,
            999,
            false,
            0
        );

        // Item 20 done, earned xp 7, but with a STALE snapshot (count 1, 50%) and a bogus xp param.
        \interactivevideo_util::save_progress(
            $cmid,
            $user->id,
            json_encode(['20']),
            json_encode(['id' => 20, 'hasDetails' => true, 'xp' => 7]),
            true,
            'textannotation',
            'd20',
            0,
            50,
            0,
            0,
            999,
            false,
            0
        );

        $record = $DB->get_record('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $user->id]);
        // XP is summed from the merged details, not the client param.
        $this->assertEquals(12, (int) $record->xp);
        // Derived gradable denominator is two (count one at fifty percent); authoritative count two gives full.
        $this->assertEquals(100, (int) $record->completionpercentage);
    }

    /**
     * reconcile_completion_from_log() must re-add items present in the log but missing from
     * the completion.
     */
    public function test_reconcile_readds_missing_items(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $cmid = 999;

        // Completion that only knows about item 10 ...
        $completion = (object) [
            'cmid' => $cmid,
            'userid' => $user->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'completeditems' => json_encode(['10']),
            'completionpercentage' => 0,
            'completiondetails' => json_encode([json_encode(['id' => 10, 'hasDetails' => true])]),
        ];
        $completion->id = $DB->insert_record('interactivevideo_completion', $completion);

        // ... but the log also carries item 20 (an orphan from the historic race).
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id,
            'cmid' => $cmid,
            'annotationid' => 20,
            'completionid' => $completion->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false);
        $this->assertEquals(1, $summary['changed']);
        $this->assertEquals(1, $summary['addeditems']);

        $record = $DB->get_record('interactivevideo_completion', ['id' => $completion->id]);
        $items = array_map('strval', json_decode($record->completeditems));
        sort($items);
        $this->assertEquals(['10', '20'], $items);

        // Running again is a no-op (idempotent).
        $summary2 = \interactivevideo_util::reconcile_completion_from_log(0, false);
        $this->assertEquals(0, $summary2['changed']);
    }

    /**
     * get_or_create_completion() returns the existing row, or creates exactly one.
     */
    public function test_get_or_create_completion(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $cmid = 8181;

        $created = \interactivevideo_util::get_or_create_completion($cmid, $user->id);
        $this->assertNotEmpty($created->id);
        $this->assertEquals(1, $DB->count_records('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $user->id]));

        $again = \interactivevideo_util::get_or_create_completion($cmid, $user->id);
        $this->assertEquals($created->id, $again->id);
        $this->assertEquals(1, $DB->count_records('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $user->id]));
    }

    /**
     * reconcile_completion_from_log() merges duplicate completion rows for the same (cmid, userid).
     */
    public function test_reconcile_merges_duplicate_completions(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $cmid = 9090;

        $row1 = (object) [
            'cmid' => $cmid, 'userid' => $user->id, 'timecreated' => 1000, 'timecompleted' => 1500,
            'completeditems' => json_encode(['10']), 'completionpercentage' => 50,
            'completiondetails' => json_encode([json_encode(['id' => 10, 'hasDetails' => true, 'xp' => 5])]), 'xp' => 5,
        ];
        $row1->id = $DB->insert_record('interactivevideo_completion', $row1);
        $row2 = (object) [
            'cmid' => $cmid, 'userid' => $user->id, 'timecreated' => 2000, 'timecompleted' => 2500,
            'completeditems' => json_encode(['20']), 'completionpercentage' => 50,
            'completiondetails' => json_encode([json_encode(['id' => 20, 'hasDetails' => true, 'xp' => 7])]), 'xp' => 7,
        ];
        $row2->id = $DB->insert_record('interactivevideo_completion', $row2);

        // A log pointing at the second (to-be-removed) completion should be repointed.
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id, 'cmid' => $cmid, 'annotationid' => 20, 'completionid' => $row2->id,
            'timecreated' => 2400, 'timemodified' => 2400,
        ]);

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false);
        $this->assertEquals(1, $summary['deduped']);

        // Only the lowest id survives, with unioned items, max xp and the earliest timecompleted.
        $rows = $DB->get_records('interactivevideo_completion', ['cmid' => $cmid, 'userid' => $user->id]);
        $this->assertCount(1, $rows);
        $keep = reset($rows);
        $this->assertEquals($row1->id, $keep->id);
        $items = array_map('strval', json_decode($keep->completeditems));
        sort($items);
        $this->assertEquals(['10', '20'], $items);
        $this->assertEquals(1500, (int) $keep->timecompleted);
        // XP is recalculated from the union of details/items (5 + 7 = 12).
        $this->assertEquals(12, (int) $keep->xp);
        // The log was repointed to the surviving completion.
        $logcompletionid = $DB->get_field(
            'interactivevideo_log',
            'completionid',
            ['cmid' => $cmid, 'userid' => $user->id, 'annotationid' => 20]
        );
        $this->assertEquals($keep->id, $logcompletionid);
    }

    /**
     * MUC Redis cache integration in get_progress() and save_progress().
     */
    public function test_userprogress_muc_cache(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $cmid = 12345;

        // Get_progress populates cache.
        $record = \interactivevideo_util::get_progress($cmid, $user->id);
        $this->assertNotEmpty($record);

        $cache = \interactivevideo_util::get_userprogress_cache();
        $cached = $cache->get("{$cmid}_{$user->id}");
        $this->assertNotEmpty($cached);
        $this->assertEquals($record->id, $cached->id);

        // Save_progress updates cache.
        \interactivevideo_util::save_progress(
            $cmid,
            $user->id,
            json_encode(['30']),
            json_encode(['id' => 30, 'hasDetails' => true, 'xp' => 10]),
            true,
            'textannotation',
            'd30',
            0,
            100,
            0,
            0,
            10,
            false,
            0
        );

        $cachedafter = $cache->get("{$cmid}_{$user->id}");
        $this->assertNotEmpty($cachedafter);
        $this->assertEquals(['30'], json_decode($cachedafter->completeditems));
        $this->assertEquals(10, (int) $cachedafter->xp);
    }

    /**
     * Reconcile recordset scanning must not drop/overwrite users with logs across multiple activities.
     */
    public function test_reconcile_multi_activity_recordset_isolation(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $cmid1 = 1111;
        $cmid2 = 2222;

        // Log rows in two different activities for the same user.
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id, 'cmid' => $cmid1, 'annotationid' => 101, 'completionid' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id, 'cmid' => $cmid2, 'annotationid' => 202, 'completionid' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false);
        $this->assertEquals(2, $summary['scanned']);
        $this->assertEquals(2, $summary['created']);

        $c1 = $DB->get_record('interactivevideo_completion', ['cmid' => $cmid1, 'userid' => $user->id]);
        $this->assertNotEmpty($c1);
        $this->assertEquals(['101'], json_decode($c1->completeditems));

        $c2 = $DB->get_record('interactivevideo_completion', ['cmid' => $cmid2, 'userid' => $user->id]);
        $this->assertNotEmpty($c2);
        $this->assertEquals(['202'], json_decode($c2->completeditems));
    }

    /**
     * Cache invalidation method clears the cached entry.
     */
    public function test_invalidate_userprogress_cache(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $cmid = 555;

        \interactivevideo_util::get_progress($cmid, $user->id);
        $cache = \interactivevideo_util::get_userprogress_cache();
        $this->assertNotEmpty($cache->get("{$cmid}_{$user->id}"));

        \interactivevideo_util::invalidate_userprogress_cache($cmid, $user->id);
        $this->assertFalse($cache->get("{$cmid}_{$user->id}"));
    }
}
