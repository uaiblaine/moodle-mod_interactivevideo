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
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The watch progress bar renders even when an activity has no gradable interactions.
 *
 * An analytics interaction is not gradable, so it is absent from the reachable-gradable set
 * that drives the card's counts. The card must not treat that as "nothing to show".
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_displayinline')]
final class displayinline_analytics_test extends \advanced_testcase {
    /**
     * Render the inline card for a course whose only interaction is the given one.
     *
     * @param array $itemfields Fields for the single interaction to create.
     * @param mixed $percentage When not null, the viewer's stored watch percentage for the interaction.
     * @param float $endtime The end of the video, in seconds.
     * @return string The rendered card HTML.
     */
    private function render_card_with_single_item(array $itemfields, $percentage = null, float $endtime = 600): string {
        global $DB, $PAGE, $USER;

        $course = $this->getDataGenerator()->create_course();
        $gen = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $gen->create_instance([
            'course' => $course->id,
            'displayinline' => 1,
            'showprogressbar' => 1,
            'showposterimage' => 1,
            'starttime' => 0,
            'endtime' => $endtime,
        ]);
        // The local_ivanalytics subplugin seeds its own analytics interaction from the module form when a
        // watch-completion rule is set. Clear it so the fixture holds exactly one interaction.
        $DB->delete_records('interactivevideo_items', ['annotationid' => $instance->id]);
        $item = $gen->create_item($instance, $itemfields);
        if ($percentage !== null) {
            $DB->insert_record('interactivevideo_completion', (object) [
                'cmid' => $instance->id,
                'userid' => $USER->id,
                'timecreated' => time(),
                'timecompleted' => 0,
                'timeended' => 0,
                'xp' => 0,
                'completeditems' => '[]',
                'completionpercentage' => 0,
                'completiondetails' => json_encode([json_encode(['id' => (string) $item->id, 'percentage' => $percentage])]),
                'lastviewed' => 0,
            ]);
        }

        $cmid = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST)->id;
        // A fresh page per card: a page that drew one already carries a format- body class, and then building
        // course modinfo would draw this card again from inside cm_info, before the card's own content exists.
        $PAGE = new \moodle_page();
        $PAGE->set_url('/course/view.php', ['id' => $course->id]);

        return interactivevideo_displayinline(get_fast_modinfo($course)->get_cm($cmid));
    }

    /**
     * An analytics-only activity still renders its progress bar.
     */
    public function test_analytics_only_activity_renders_progress_bar(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        if (!in_array('analytics', \interactivevideo_util::get_enabled_type_names(), true)) {
            $this->markTestSkipped('local_ivanalytics is not installed or enabled on this site');
        }

        $html = $this->render_card_with_single_item([
            'type' => 'analytics',
            'hascompletion' => 0,
            'timestamp' => -1,
            'xp' => 0,
            'char1' => '80',
        ]);

        $this->assertStringContainsString(
            'hasanalytics',
            $html,
            'The watch progress bar must render even with no gradable interactions'
        );
    }

    /**
     * An activity with neither gradable interactions nor analytics still short-circuits.
     */
    public function test_activity_with_nothing_to_show_is_marked_empty(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $html = $this->render_card_with_single_item([
            'type' => 'richtext',
            'hascompletion' => 0,
            'timestamp' => 5,
            'xp' => 0,
        ]);

        $this->assertStringNotContainsString('hasanalytics', $html);
    }

    /**
     * The watch percentage reaches the card as a number from 0 to 100, never as the text that was stored.
     *
     * Change that must make it fail: assign the stored percentage to the template data as it is.
     *
     * Runs without local_ivanalytics installed: the card reads only the enabled list for it, and the stored
     * interaction is a row this test writes, so naming the plugin there is enough to draw the bar.
     */
    public function test_the_analytics_percentage_is_printed_as_a_number(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config(
            'enablecontenttypes',
            implode(',', array_unique(array_merge(
                \mod_interactivevideo\local\installed_contenttypes::get_enabled(),
                ['local_ivanalytics']
            ))),
            'mod_interactivevideo'
        );
        $item = ['type' => 'analytics', 'hascompletion' => 0, 'timestamp' => -1, 'xp' => 0, 'char1' => '80'];

        $hostile = $this->render_card_with_single_item($item, '50;background:red');
        $this->assertStringContainsString('hasanalytics', $hostile, 'control: the analytics bar is drawn');
        $this->assertStringNotContainsString('background:red', $hostile);
        $this->assertStringContainsString('width: 0%', $hostile);

        $this->assertStringContainsString('width: 100%', $this->render_card_with_single_item($item, 900));
        $control = $this->render_card_with_single_item($item, '50');
        $this->assertStringContainsString('width: 50%', $control, 'control: a number is shown');
    }

    /**
     * The card shows the hours of a video from one hour on.
     *
     * @param float $endtime The end of the video, in seconds.
     * @param string $shown The duration on the card.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('duration_provider')]
    public function test_the_card_shows_the_hours_of_a_long_video(float $endtime, string $shown): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $html = $this->render_card_with_single_item(['type' => 'richtext', 'timestamp' => 5], null, $endtime);

        $this->assertMatchesRegularExpression('~>\s*' . $shown . '\s*<~', $html);
    }

    /**
     * Durations around one hour.
     *
     * @return array
     */
    public static function duration_provider(): array {
        return [
            'a second less than an hour' => [3599, '59:59'],
            'one hour' => [3600, '01:00:00'],
            'an hour and a fraction' => [3600.75, '01:00:00'],
            'a second more' => [3601, '01:00:01'],
        ];
    }
}
