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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Tests for the field name quick_edit_field() is allowed to write.
 *
 * set_field() interpolates the column name into the statement instead of binding it, so the name
 * has to be a real column before it reaches the driver. These tests pin that: the fields the editor
 * actually edits inline still work, a statement fragment is refused, and the identity and ownership
 * columns cannot be reached even though they are perfectly valid column names.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'quick_edit_field')]
final class quick_edit_field_test extends \advanced_testcase {
    /**
     * Create a real interactivevideo activity with its course module.
     *
     * Mirrors what testing_module_generator does without going through the mod_form/add_instance
     * path, the same way save_progress_test does. The module generator in tests/generator/lib.php
     * is deliberately not used: it creates a grade item, which nothing here needs.
     *
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and since 2.0 the reachability
           rule drops interactions whose type is not enabled, so enable them the way upstream's own
           generator does or every richtext fixture is unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $course = $this->getDataGenerator()->create_course();
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);

        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $course->id,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => 0,
        ]);
        course_add_cm_to_section($course->id, $cmid, 0, null, 'interactivevideo');

        $instance = (object) [
            'course' => $course->id,
            'name' => 'Interactive video',
            'timecreated' => time(),
            'timemodified' => time(),
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
            'video' => '',
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'starttime' => 0,
            'endtime' => 0,
            'completionpercentage' => 0,
            'grade' => 0,
            'displayoptions' => '{}',
        ];
        $instance->id = $DB->insert_record('interactivevideo', $instance);

        $DB->set_field('course_modules', 'instance', $instance->id, ['id' => $cmid]);
        \context_module::instance($cmid);
        rebuild_course_cache($course->id, true);

        $instance->cmid = $cmid;
        $instance->courseid = $course->id;
        return $instance;
    }

    /**
     * Insert an interaction belonging to an activity.
     *
     * annotationid is the interactivevideo INSTANCE id, not course_modules.id.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @return int The new interactivevideo_items id.
     */
    private function create_item(\stdClass $video): int {
        global $DB;

        return (int) $DB->insert_record('interactivevideo_items', (object) [
            'timecreated' => time(),
            'timemodified' => time(),
            'courseid' => $video->courseid,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'timestamp' => 12.5,
            'title' => 'Original title',
            'content' => '',
            'xp' => 5,
            'displayoptions' => 'popup',
            'type' => 'richtext',
            'hascompletion' => 1,
            'completiontracking' => 'manual',
            'contextid' => \context_module::instance($video->cmid)->id,
        ]);
    }

    /**
     * The three fields the editor edits inline are still writable.
     *
     * @return void
     */
    public function test_editable_fields_are_written(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $itemid = $this->create_item($video);
        $contextid = (int) \context_module::instance($video->cmid)->id;

        $record = \interactivevideo_util::quick_edit_field($itemid, 'title', 'Renamed', $contextid);

        $this->assertTrue(property_exists($record, 'title'));
        $this->assertSame('Renamed', $record->title);
        $this->assertSame('Renamed', $DB->get_field('interactivevideo_items', 'title', ['id' => $itemid]));

        \interactivevideo_util::quick_edit_field($itemid, 'xp', '9', $contextid);
        $this->assertEquals(9, $DB->get_field('interactivevideo_items', 'xp', ['id' => $itemid]));

        \interactivevideo_util::quick_edit_field($itemid, 'timestamp', '30', $contextid);
        $this->assertEquals(30, $DB->get_field('interactivevideo_items', 'timestamp', ['id' => $itemid]));
    }

    /**
     * A statement fragment as the field name is refused and writes nothing.
     *
     * The payload is the one that made the endpoint readable: it closes the assignment, adds a
     * subquery of its own and reopens an assignment for the bound value, so a driver that
     * interpolated it would return another table's contents in the row this call echoes back.
     *
     * @return void
     */
    public function test_injection_payload_is_refused(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $itemid = $this->create_item($video);
        $contextid = (int) \context_module::instance($video->cmid)->id;

        $before = $DB->get_record('interactivevideo_items', ['id' => $itemid], '*', MUST_EXIST);

        // The real table name, not the {user} placeholder: the prefix is only expanded in the table
        // position, so a payload written the Moodle way would fail on syntax and prove nothing. This
        // is what an attacker sends, and without the guard it executes and returns the hash in char1.
        $payload = 'char1 = (SELECT password FROM ' . $DB->get_prefix() . 'user WHERE id = 2), char2';
        try {
            \interactivevideo_util::quick_edit_field($itemid, $payload, 'x', $contextid);
            $this->fail('An injected statement fragment was accepted as a field name.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('writable interaction field', $e->getMessage());
        }

        $after = $DB->get_record('interactivevideo_items', ['id' => $itemid], '*', MUST_EXIST);
        $this->assertEquals($before, $after);
    }

    /**
     * A column that exists but is not on the allowlist is refused.
     *
     * These are all genuine columns, so a check that only asked "is this a column" would let every
     * one of them through. The identity and ownership ones are the reason the allowlist exists:
     * resolve_item_context() derives the caller's authorisation from the row, so rewriting cmid,
     * annotationid, courseid or contextid would move the row somewhere the request never checked.
     *
     * @return void
     */
    public function test_columns_outside_the_allowlist_are_refused(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $itemid = $this->create_item($video);
        $contextid = (int) \context_module::instance($video->cmid)->id;

        $columns = $DB->get_columns('interactivevideo_items');
        $refused = array_diff(
            array_keys($columns),
            \interactivevideo_util::QUICK_EDIT_ALLOWED_COLUMNS
        );

        // Named rather than only derived: the loop below walks whatever is left over after the
        // allowlist, so on its own it would stay green if one of these were quietly added to it.
        foreach (['id', 'cmid', 'annotationid', 'courseid', 'contextid'] as $anchor) {
            $this->assertContains(
                $anchor,
                $refused,
                "$anchor must stay unwritable: it anchors the authorisation this endpoint performs"
            );
        }
        $this->assertNotEmpty($refused);

        foreach ($refused as $column) {
            $before = $DB->get_record('interactivevideo_items', ['id' => $itemid], '*', MUST_EXIST);
            try {
                \interactivevideo_util::quick_edit_field($itemid, $column, '999', $contextid);
                $this->fail("Column $column was accepted despite not being on the allowlist.");
            } catch (\invalid_parameter_exception $e) {
                $this->assertStringContainsString('writable interaction field', $e->getMessage());
            }
            $after = $DB->get_record('interactivevideo_items', ['id' => $itemid], '*', MUST_EXIST);
            $this->assertEquals($before, $after, "$column was modified despite being refused");
        }
    }

    /**
     * Every name on the allowlist is a real column.
     *
     * The allowlist is hand-written, so a rename or a removal in db/upgrade.php would leave a stale
     * entry behind. Without this the drift would only surface as an inline edit that stopped working
     * in the browser, with no test to point at it.
     *
     * @return void
     */
    public function test_allowlist_matches_the_schema(): void {
        global $DB;
        $this->resetAfterTest();

        $columns = $DB->get_columns('interactivevideo_items');

        foreach (\interactivevideo_util::QUICK_EDIT_ALLOWED_COLUMNS as $column) {
            $this->assertArrayHasKey($column, $columns, "$column is on the allowlist but is not a column");
        }

        // The three the editor edits inline, so dropping one silently breaks the editor.
        foreach (['timestamp', 'title', 'xp'] as $inline) {
            $this->assertContains(
                $inline,
                \interactivevideo_util::QUICK_EDIT_ALLOWED_COLUMNS,
                "$inline is edited inline by amd/src/editannotation.js and must stay writable"
            );
        }
    }

    /**
     * A field name that is neither a column nor a payload is refused.
     *
     * Asserts the message and the untouched row rather than just the exception class, so that a
     * later unrelated invalid_parameter_exception thrown further down the function cannot keep this
     * test green after the schema guard is gone.
     *
     * @return void
     */
    public function test_unknown_field_is_refused(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $itemid = $this->create_item($video);
        $contextid = (int) \context_module::instance($video->cmid)->id;

        $before = $DB->get_record('interactivevideo_items', ['id' => $itemid], '*', MUST_EXIST);

        try {
            \interactivevideo_util::quick_edit_field($itemid, 'nosuchcolumn', 'x', $contextid);
            $this->fail('A field name that is not a column was accepted.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('writable interaction field', $e->getMessage());
        }

        $after = $DB->get_record('interactivevideo_items', ['id' => $itemid], '*', MUST_EXIST);
        $this->assertEquals($before, $after);
    }
}
