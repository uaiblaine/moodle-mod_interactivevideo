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

use mod_interactivevideo\fixtures\outcome_form_scored_fixture;
use mod_interactivevideo\local\outcome_mapping;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once(__DIR__ . '/fixtures/outcome_form_scored_fixture.php');

/**
 * The outcome section of an interaction form describes the activity the interaction belongs to.
 *
 * Editing an existing interaction, the form takes its activity from the interaction's row, and the
 * outcome section and its validation follow that rather than the annotationid and cmid the editor
 * posts. Otherwise a crafted request lists another activity's outcomes, with a link to its settings,
 * in the form of an interaction that does not belong to it.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\form\base_form
 */
final class outcome_form_target_test extends \advanced_testcase {
    /** @var \stdClass The activity the edited interaction belongs to, with no outcome attached. */
    private $home;

    /** @var \stdClass Another activity in the course, with one outcome attached. */
    private $other;

    /** @var int The outcome attached to the other activity. */
    private $outcomeid;

    /**
     * Two activities in one course, an outcome attached to the second only.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableoutcomes', 1);

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $this->home = $plugingenerator->create_instance(['course' => $course->id]);
        $this->other = $plugingenerator->create_instance(['course' => $course->id]);

        $scale = $generator->create_scale(['scale' => 'Low,Mid,High', 'courseid' => $course->id]);
        $outcome = $generator->create_grade_outcome([
            'courseid' => $course->id,
            'shortname' => 'o1',
            'fullname' => 'Outcome of the other activity',
            'scaleid' => $scale->id,
        ]);
        $this->outcomeid = (int) $outcome->id;
        $generator->create_grade_item([
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'iteminstance' => $this->other->id,
            'itemnumber' => 1000,
            'itemname' => $outcome->fullname,
            'outcomeid' => $outcome->id,
        ]);
    }

    /**
     * Open the form for an existing interaction while naming the other activity in the request.
     *
     * @param \stdClass $item The interaction being edited.
     * @return outcome_form_scored_fixture
     */
    private function open_naming_other(\stdClass $item): outcome_form_scored_fixture {
        $othercm = get_coursemodule_from_instance('interactivevideo', $this->other->id, 0, false, MUST_EXIST);
        return new outcome_form_scored_fixture(null, null, 'post', '', [], true, [
            'id' => $item->id,
            'contextid' => \context_module::instance($othercm->id)->id,
            'courseid' => $this->other->course,
            'cmid' => $othercm->id,
            'annotationid' => $this->other->id,
            'type' => 'richtext',
            'hascompletion' => 1,
        ]);
    }

    /**
     * The section lists the outcomes of the interaction's own activity and links to its settings.
     *
     * The control is the same request for an interaction that does belong to the other activity:
     * there the outcome is listed, so the fixture is able to show it when the target is right.
     *
     * @return void
     */
    public function test_section_follows_the_interactions_own_activity(): void {
        $plugingenerator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $enabled = outcome_mapping::field_name($this->outcomeid, 'enabled');

        $control = $this->open_naming_other($plugingenerator->create_item($this->other))->mform();
        $this->assertTrue($control->elementExists($enabled), 'control: the other activity lists its outcome');

        $mform = $this->open_naming_other($plugingenerator->create_item($this->home))->mform();
        $this->assertFalse($mform->elementExists($enabled), 'the other activity\'s outcome was listed');
        $this->assertTrue($mform->elementExists('outcomesnone'));
        $homecm = get_coursemodule_from_instance('interactivevideo', $this->home->id, 0, false, MUST_EXIST);
        $this->assertStringContainsString('update=' . $homecm->id, $mform->getElement('outcomesnone')->toHtml());
    }

    /**
     * Thresholds are validated against the outcomes of the interaction's own activity.
     *
     * @return void
     */
    public function test_validation_follows_the_interactions_own_activity(): void {
        $plugingenerator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $submitted = [
            'completiontracking' => 'complete',
            outcome_mapping::field_name($this->outcomeid, 'enabled') => 1,
            outcome_mapping::field_name($this->outcomeid, 'mode') => 'score',
            outcome_mapping::field_name($this->outcomeid, 'lvl2') => '51',
            outcome_mapping::field_name($this->outcomeid, 'lvl3') => '40',
            'annotationid' => $this->other->id,
        ];

        $control = $this->open_naming_other($plugingenerator->create_item($this->other));
        $this->assertNotEmpty($control->validation($submitted, []), 'control: the bad thresholds are reported');

        $form = $this->open_naming_other($plugingenerator->create_item($this->home));
        $this->assertSame([], $form->validation($submitted, []));
    }
}
