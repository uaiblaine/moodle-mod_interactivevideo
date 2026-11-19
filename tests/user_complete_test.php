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
 * Tests for the per-user completion report callback.
 *
 * Core invokes this from the individual Complete/Outline activity reports, which only staff open, and
 * every value it renders comes out of a JSON blob the learner's own browser composed. That pairing —
 * learner writes, teacher reads — is why the escaping here is worth a test rather than a reading.
 *
 * The function takes $course and $mod and reads neither, so both are scenery here; what it does read
 * is the completion row keyed by (instance id, userid) and the fields of the activity record.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_user_complete')]
final class user_complete_test extends \advanced_testcase {
    /** @var int The instance id the completion rows are keyed by. */
    private $instanceid = 4242;

    /**
     * Insert a completion row for a learner.
     *
     * @param int $userid The learner.
     * @param mixed $completiondetails The value to store in the completiondetails column.
     * @return void
     */
    private function insert_completion($userid, $completiondetails): void {
        global $DB;

        $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $this->instanceid,
            'userid' => $userid,
            'timecreated' => time(),
            'timecompleted' => 0,
            'timeended' => 0,
            'xp' => 0,
            'completeditems' => '[]',
            'completionpercentage' => 0,
            'completiondetails' => $completiondetails,
            'lastviewed' => 0,
        ]);
    }

    /**
     * Wrap one completion detail the way save_progress() stores them.
     *
     * The column holds a JSON array of JSON strings, not of objects, so a test that encodes it once
     * would exercise the branch where nothing decodes rather than the branch that renders.
     *
     * @param array $detail The detail to store.
     * @return string The column value.
     */
    private function details_column(array $detail): string {
        return json_encode([json_encode($detail)]);
    }

    /**
     * Render the report for a learner and return the HTML.
     *
     * @param int $userid The learner.
     * @param string $extendedcompletion The activity's extendedcompletion column.
     * @return string The rendered report.
     */
    private function render($userid, $extendedcompletion = '[]'): string {
        $iv = (object) [
            'id' => $this->instanceid,
            'completionpercentage' => 0,
            'extendedcompletion' => $extendedcompletion,
        ];

        ob_start();
        interactivevideo_user_complete((object) ['id' => 1], (object) ['id' => $userid], null, $iv);
        return ob_get_clean();
    }

    /**
     * A learner cannot plant markup in their own percentage and have it run in a teacher's session.
     *
     * save_progress() validates the interaction id and clamps the xp and stores the rest of the
     * detail object verbatim — with no xp in the payload the client's JSON is not even re-encoded —
     * so this field arrives here exactly as the learner sent it.
     *
     * @return void
     */
    public function test_a_planted_percentage_does_not_reach_the_report_as_markup(): void {
        $this->resetAfterTest();

        $attacker = $this->getDataGenerator()->create_user();
        $victim = $this->getDataGenerator()->create_user();
        $payload = '<img src=x onerror=alert(document.domain)>';
        $this->insert_completion($attacker->id, $this->details_column([
            'id' => 1,
            'percentage' => $payload,
        ]));
        $this->insert_completion($victim->id, $this->details_column([
            'id' => 1,
            'percentage' => 62,
        ]));

        /* The control. This cell is only rendered when a detail carries a percentage at all, so
           without a learner whose value does render, the assertion below would keep passing against
           a function that had stopped rendering the column — or against one that never reached it. */
        $legitimate = $this->render($victim->id);
        $this->assertStringContainsString('62%', $legitimate, 'a real percentage stopped rendering');

        $planted = $this->render($attacker->id);
        $this->assertStringNotContainsString('<img', $planted);
        $this->assertStringNotContainsString('onerror', $planted);
        $this->assertStringNotContainsString($payload, $planted);
        // The row is still a row: refusing the value must not cost the teacher the rest of the table.
        $this->assertStringContainsString('<td>', $planted);
    }

    /**
     * A percentage that is a number keeps its value, including a fractional one.
     *
     * The constraint is numeric rather than integral on purpose: the shape of completiondetails is
     * set by nineteen separate content types, five of which cannot be rebuilt from this repository,
     * so narrowing further than the defect requires is how a legitimate value gets lost.
     *
     * @return void
     */
    public function test_a_fractional_percentage_survives_the_constraint(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $this->insert_completion($user->id, $this->details_column([
            'id' => 1,
            'percentage' => 62.5,
        ]));

        $this->assertStringContainsString('62.5%', $this->render($user->id));
    }

    /**
     * A row whose details do not decode renders the report instead of a fatal.
     *
     * The column is nullable with no default and one creation path writes an empty string, so this
     * is an ordinary row rather than a corrupted one. array_map() over the resulting null was a
     * TypeError, which took out the whole page for the teacher who opened it.
     *
     * @return void
     */
    public function test_a_row_with_no_usable_details_still_renders(): void {
        $this->resetAfterTest();

        $empty = $this->getDataGenerator()->create_user();
        $null = $this->getDataGenerator()->create_user();
        $scalar = $this->getDataGenerator()->create_user();
        $populated = $this->getDataGenerator()->create_user();
        $this->insert_completion($empty->id, '');
        $this->insert_completion($null->id, null);
        $this->insert_completion($scalar->id, '"notanarray"');
        $this->insert_completion($populated->id, $this->details_column([
            'id' => 1,
            'percentage' => 40,
        ]));

        $started = get_string('timestarted', 'mod_interactivevideo');
        $watched = get_string('watchedpercentage', 'mod_interactivevideo');
        foreach ([$empty, $null, $scalar] as $user) {
            $html = $this->render($user->id);
            $this->assertStringContainsString($started, $html);
            /* No details means no analytics column. Its heading is what marks it: the cell alone is
               not a discriminator, because the activity's own completion percentage renders as a
               percentage in every row whether there are details or not. */
            $this->assertStringNotContainsString($watched, $html);
        }

        /* The control: the same call does render an analytics column when the details hold one, so
           the assertions above are about a missing detail and not about a column that never appears
           for anybody. */
        $populatedhtml = $this->render($populated->id);
        $this->assertStringContainsString($watched, $populatedhtml);
        $this->assertStringContainsString('40%', $populatedhtml);
    }

    /**
     * Details stored as objects rather than as strings render instead of fatalling.
     *
     * save_progress() pushes each detail in already encoded, so the column normally holds an array
     * of JSON strings. A row encoded once — an older row, a restore from elsewhere, a hand edit —
     * reached json_decode() with an array, which is a TypeError in PHP 8 and the same dead page as
     * an undecodable column.
     *
     * @return void
     */
    public function test_details_that_were_encoded_only_once_still_render(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $this->insert_completion($user->id, json_encode([['id' => 1, 'percentage' => 50]]));

        $html = $this->render($user->id);
        $this->assertStringContainsString(get_string('watchedpercentage', 'mod_interactivevideo'), $html);
        $this->assertStringContainsString('50%', $html);
    }

    /**
     * A learner who has never started gets the not-started line rather than an empty table.
     *
     * @return void
     */
    public function test_a_learner_with_no_row_is_reported_as_not_started(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();

        $html = $this->render($user->id);
        $this->assertStringContainsString(get_string('notstarted', 'mod_interactivevideo'), $html);
        $this->assertStringNotContainsString('<table', $html);
    }

    /**
     * The required percentage in the column heading is constrained too.
     *
     * Author-supplied rather than learner-supplied, so this is the quieter half of the same defect:
     * extendedcompletion is a JSON blob a content type's own form assembles and this plugin stores
     * whole, and the heading only renders at all when the learner's details carry a percentage.
     *
     * @return void
     */
    public function test_the_required_percentage_heading_is_constrained_to_a_number(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $this->insert_completion($user->id, $this->details_column([
            'id' => 1,
            'percentage' => 62,
        ]));

        // The control: a real setting still reaches the heading, so the refusal below is about shape.
        $legitimate = $this->render($user->id, json_encode(['watchedpercentage' => 80]));
        $this->assertStringContainsString('(80%)', $legitimate);

        $payload = '80"><script>alert(document.domain)</script>';
        $planted = $this->render($user->id, json_encode(['watchedpercentage' => $payload]));
        $this->assertStringNotContainsString('<script', $planted);
        $this->assertStringNotContainsString($payload, $planted);
        // The heading itself survives; only the parenthesised number is dropped.
        $this->assertStringContainsString(get_string('watchedpercentage', 'mod_interactivevideo'), $planted);
    }
}
