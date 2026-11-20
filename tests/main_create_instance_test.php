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

/**
 * The video page item type's create, as mod_flexbook calls it, before it writes anything.
 *
 * No flexbook is needed: the refusal comes before the flexbook_items insert.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(main::class, 'create_instance')]
final class main_create_instance_test extends \advanced_testcase {
    /**
     * A create without a draft, or with an empty one, is refused as a video that was not uploaded.
     *
     * @return void
     */
    public function test_a_create_without_a_video_is_refused(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $course->id]);
        $this->setUser($teacher);

        foreach (['no draft' => 0, 'an empty draft' => file_get_unused_draft_itemid()] as $case => $draftitemid) {
            try {
                (new main())->create_instance([
                    'contextid' => \context_module::instance($instance->cmid)->id,
                    'type' => 'interactivevideo',
                    'title' => 'Video page',
                    'draftitemid' => $draftitemid,
                ]);
                $this->fail("{$case} was accepted");
            } catch (\moodle_exception $e) {
                $this->assertSame('videonotuploaded', $e->errorcode, $case);
            }
        }
    }
}
