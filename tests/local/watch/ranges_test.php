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

namespace mod_interactivevideo\local\watch;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Lists of watched ranges: claims read as any client may send them, kept lists merged and capped.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(ranges::class)]
final class ranges_test extends \basic_testcase {
    public function test_a_claim_is_clipped_to_the_length_and_keeps_its_order(): void {
        $claim = ranges::claim([
            ['start' => 50.04, 'end' => 70.0],
            ['start' => -5.0, 'end' => 10.0],
            ['start' => 30.0, 'end' => 30.0],
            ['start' => 'x', 'end' => 4.0],
            ['start' => NAN, 'end' => 4.0],
            ['start' => 20.0, 'end' => 10.0],
            'nope',
        ], 60.0, 100);
        $this->assertSame([[50.0, 60.0], [0.0, 10.0]], $claim);
        // Past the cap, a claim is not read.
        $this->assertSame([[0.0, 1.0]], ranges::claim([[0.0, 1.0], [2.0, 3.0]], 60.0, 1));
    }

    public function test_take_spends_the_budget_in_order_and_cuts_the_crossing_range(): void {
        [$taken, $credited, $dropped] = ranges::take([[0.0, 20.0], [40.0, 60.0]], 25.0);
        $this->assertSame([[0.0, 20.0], [40.0, 45.0]], $taken);
        $this->assertSame(25.0, $credited);
        $this->assertSame(15.0, $dropped);
        // A budget of nothing takes nothing.
        $this->assertSame([[], 0.0, 40.0], ranges::take([[0.0, 20.0], [40.0, 60.0]], 0.0));
        // Rounding never credits past the budget.
        [, $credited] = ranges::take([[12.3, 40.0]], 7.75);
        $this->assertLessThanOrEqual(7.75, $credited);
    }

    public function test_merge_unites_and_never_drops_what_was_kept(): void {
        $kept = ranges::merge([], [[0.0, 10.0], [20.0, 30.0]], 500);
        $this->assertSame([[0.0, 30.0]], ranges::merge($kept, [[5.0, 25.0]], 500));
        $this->assertSame([[0.0, 10.0], [20.0, 30.0], [40.0, 41.0]], ranges::merge($kept, [[40.0, 41.0]], 3));
        // At the cap a range that touches nothing is left out; one that touches a kept range is merged.
        $this->assertSame($kept, ranges::merge($kept, [[40.0, 41.0]], 2));
        $this->assertSame([[0.0, 12.0], [20.0, 30.0]], ranges::merge($kept, [[10.0, 12.0]], 2));
    }

    public function test_a_stored_list_is_read_as_any_writer_left_it(): void {
        $this->assertSame([], ranges::from_json('not json', 60.0));
        $this->assertSame([], ranges::from_json('{"a":1}', 60.0));
        $this->assertSame([[0.0, 15.0], [50.0, 60.0]], ranges::from_json('[[10,15],[0,12],[50,90],["a",1]]', 60.0));
        $this->assertSame('[[0,15],[50,60]]', ranges::to_json([[0.0, 15.0], [50.0, 60.0]]));
    }

    public function test_covered_counts_only_the_window(): void {
        $this->assertSame(10.0, ranges::covered([[0.0, 10.0], [20.0, 30.0]], 5.0, 25.0));
        $this->assertSame(20.0, ranges::length([[0.0, 10.0], [20.0, 30.0]]));
    }
}
