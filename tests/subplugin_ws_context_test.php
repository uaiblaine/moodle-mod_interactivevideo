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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
/* The content bank tests below need a content type whose is_view_allowed() is core's own.
   contenttype_h5p overrides it to require a deployed H5P package, so a generated dummy file is
   refused for reasons that have nothing to do with the authorisation under test. This is the
   fixture core's own contentbank tests use, and dirroot is the webroot on both layouts. */
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_contenttype.php');
require_once($CFG->dirroot . '/contentbank/tests/fixtures/testable_content.php');

/**
 * Tests that the two subplugin web services authorise against the object they act on.
 *
 * Both endpoints still receive a caller-chosen contextid beside the id of the object they act on;
 * the capability must be checked against the context derived from that object, never against the
 * parameter. A web service is reachable site-wide from lib/ajax/service.php and by mobile token,
 * with no page in front of it.
 *
 * Each negative test carries a positive one as its control: an endpoint that refused everything
 * would pass the negative alone, so the control points contextid at an activity the actor holds
 * nothing in and still expects success.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\ivplugin_skipsegment\external\add_skip::class)]
#[CoversClass(\ivplugin_contentbank\external\getitem::class)]
#[CoversClass(\ivplugin_contentbank\external\getitems::class)]
#[CoversMethod(\ivplugin_contentbank\main::class, 'get_item_context')]
#[CoversMethod(\ivplugin_contentbank\main::class, 'require_view_access')]
final class subplugin_ws_context_test extends \advanced_testcase {
    /** @var \stdClass The course the actor may edit in. */
    private $owncourse;

    /** @var \stdClass An interactive video in the course the actor may edit in. */
    private $ownvideo;

    /** @var \stdClass The course the actor is only a student in. */
    private $othercourse;

    /** @var \stdClass An interactive video in the course the actor is only a student in. */
    private $othervideo;

    /** @var \stdClass The actor. */
    private $actor;

    /**
     * Two courses, an interactive video in each, and one user who may edit in the first only.
     *
     * The actor is enrolled in both. Being a student in the second is deliberate: it lets
     * require_login() and validate_context() succeed there, so what the negative tests observe is
     * the capability check on the derived context rather than a bare enrolment failure.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->owncourse = $generator->create_course();
        $this->othercourse = $generator->create_course();
        $this->ownvideo = $this->create_video((int) $this->owncourse->id);
        $this->othervideo = $this->create_video((int) $this->othercourse->id);

        $this->actor = $generator->create_user();
        $generator->enrol_user($this->actor->id, $this->owncourse->id, 'editingteacher');
        $generator->enrol_user($this->actor->id, $this->othercourse->id, 'student');
        $this->setUser($this->actor);
        $_POST['sesskey'] = sesskey();
    }

    /**
     * Create a real interactive video activity with its course module.
     *
     * Mirrors testing_module_generator the same way dynamic_form_context_test does, rather than going
     * through the module generator in tests/generator/lib.php: nothing here needs a grade item.
     *
     * @param int $courseid The course to create it in.
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(int $courseid): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and the reachability rule drops
           interactions whose type is not enabled, so every richtext fixture would be unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);
        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $courseid,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => 0,
        ]);
        course_add_cm_to_section($courseid, $cmid, 0, null, 'interactivevideo');

        $instance = (object) [
            'course' => $courseid,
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
        rebuild_course_cache($courseid, true);

        $instance->cmid = (int) $cmid;
        $instance->courseid = $courseid;
        return $instance;
    }

    /**
     * Call add_skip the way lib/ajax/service.php does.
     *
     * call_external_function() rather than execute(), so the parameter cleaning, the return
     * validation and the exception handling of the real request are all in the picture.
     *
     * @param array $skipdata The payload, encoded as the JSON string the endpoint takes.
     * @param int $contextid The context id parameter, which the endpoint must ignore.
     * @return array The core web service result: error, data and exception.
     */
    private function call_add_skip(array $skipdata, int $contextid): array {
        return \core_external\external_api::call_external_function('ivplugin_skipsegment_add_skip', [
            'skipdata' => json_encode($skipdata),
            'contextid' => $contextid,
        ], false);
    }

    /**
     * The payload the skip segment editor sends, with any field overridden.
     *
     * @param \stdClass $video The activity the payload names.
     * @param array $overrides Fields to replace.
     * @return array The payload.
     */
    private function skipdata(\stdClass $video, array $overrides = []): array {
        return $overrides + [
            'title' => 15,
            'timestamp' => 10,
            'contextid' => \context_module::instance($video->cmid)->id,
            'type' => 'skipsegment',
            'courseid' => $video->courseid,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'intg1' => 1,
            'intg2' => 1,
            'hascompletion' => 0,
            'advanced' => json_encode(['visiblebeforecompleted' => '1', 'replaybehavior' => '1']),
        ];
    }

    /**
     * add_skip ignores the contextid it is sent.
     *
     * The control for the test below. It points contextid at an activity the actor may not edit
     * while naming their own, so it can only succeed if that parameter no longer decides anything.
     *
     * @return void
     */
    public function test_add_skip_authorises_the_named_activity_not_the_named_context(): void {
        global $DB;

        $result = $this->call_add_skip(
            $this->skipdata($this->ownvideo),
            \context_module::instance($this->othervideo->cmid)->id
        );

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $written = json_decode($result['data']['data']);
        $row = $DB->get_record('interactivevideo_items', ['id' => $written->id], '*', MUST_EXIST);
        $this->assertSame((int) $this->ownvideo->id, (int) $row->annotationid);

        /* And a contextid that could not resolve to anything at all, which pins the stronger
           claim: not that the parameter is outranked, but that it is never read. An id of zero
           throws in context::instance_by_id(), so any surviving use of it fails here. */
        $nonsense = $this->call_add_skip($this->skipdata($this->ownvideo), 0);
        $this->assertFalse($nonsense['error'], json_encode($nonsense['exception'] ?? null));
    }

    /**
     * A fractional intg value is stored as an integer rather than failing the insert.
     *
     * @return void
     */
    public function test_add_skip_stores_the_intg_columns_as_integers(): void {
        global $DB;

        $result = $this->call_add_skip(
            $this->skipdata($this->ownvideo, ['intg1' => 2.5, 'intg2' => 1.5, 'title' => 15.5]),
            0
        );

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $row = $DB->get_record('interactivevideo_items', ['id' => json_decode($result['data']['data'])->id], '*', MUST_EXIST);
        $this->assertSame([2, 1], [(int) $row->intg1, (int) $row->intg2]);
        $this->assertEquals(15.5, (float) $row->title, 'the end time keeps its fraction');
    }

    /**
     * add_skip refuses to write into an activity the actor may not edit.
     *
     * @return void
     */
    public function test_add_skip_refuses_an_activity_the_actor_cannot_edit(): void {
        global $DB;

        $before = $DB->count_records('interactivevideo_items');
        $result = $this->call_add_skip(
            $this->skipdata($this->othervideo),
            \context_module::instance($this->ownvideo->cmid)->id
        );

        $this->assertTrue($result['error']);
        $this->assertSame('nopermissions', $result['exception']->errorcode);
        $this->assertSame($before, $DB->count_records('interactivevideo_items'));
    }

    /**
     * The fields that decide where the row lands, and what it is, come from the resolved activity.
     *
     * Authorising correctly is not enough on its own: insert_record() accepts every column of the
     * table, so a payload naming an activity the actor may edit could still claim to be another
     * content type, carry its own completion tracking and xp, and store its own contextid — which is
     * what the fragment that renders an interaction rewrites its file URLs against.
     *
     * @return void
     */
    public function test_add_skip_writes_the_authoritative_fields_from_the_resolved_activity(): void {
        global $DB;

        $result = $this->call_add_skip($this->skipdata($this->ownvideo, [
            /* Everything an attacker would want to choose, named against the activity they may edit.
               Plain ASCII throughout: skipdata is PARAM_TEXT, and validate_parameters() rejects a value
               that changes under cleaning, so markup never reaches this endpoint. */
            'type' => 'richtext',
            'content' => 'planted content',
            'hascompletion' => 1,
            'xp' => 100,
            'completiontracking' => 'manual',
            'contentid' => 4242,
            'char1' => 'planted',
            'text1' => 'planted',
            'courseid' => $this->othercourse->id,
            'cmid' => $this->othervideo->cmid,
            'contextid' => \context_module::instance($this->othervideo->cmid)->id,
        ]), \context_module::instance($this->ownvideo->cmid)->id);

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $row = $DB->get_record(
            'interactivevideo_items',
            ['id' => json_decode($result['data']['data'])->id],
            '*',
            MUST_EXIST
        );

        $this->assertSame('skipsegment', $row->type);
        $this->assertSame(0, (int) $row->hascompletion);
        $this->assertSame(0, (int) $row->xp);
        $this->assertSame((int) $this->ownvideo->id, (int) $row->annotationid);
        $this->assertSame($this->ownvideo->cmid, (int) $row->cmid);
        $this->assertSame((int) $this->owncourse->id, (int) $row->courseid);
        $this->assertSame(\context_module::instance($this->ownvideo->cmid)->id, (int) $row->contextid);
        $this->assertNotSame('planted content', $row->content);
        // Not assertEmpty: char1 and text1 carry the literal string "null" as their column default.
        $this->assertNotSame('planted', $row->char1);
        $this->assertNotSame('planted', $row->text1);
        $this->assertNotEquals(4242, (int) $row->contentid);
        // The two the editor legitimately sets still arrive.
        $this->assertEquals(10, (float) $row->timestamp);
        $this->assertEquals(15, (float) $row->title);
    }

    /**
     * The course defaults are read for the resolved course, not for the one in the payload.
     *
     * The marker in the other course's defaults row is what a read keyed on the payload's courseid
     * would copy into the new row.
     *
     * @return void
     */
    public function test_add_skip_reads_the_defaults_of_the_resolved_course(): void {
        global $DB;

        $DB->insert_record('interactivevideo_defaults', (object) [
            'courseid' => $this->othercourse->id,
            'type' => 'skipsegment',
            'advanced' => '{"marker":"othercourse"}',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $result = $this->call_add_skip(
            $this->skipdata($this->ownvideo, ['courseid' => $this->othercourse->id]),
            \context_module::instance($this->ownvideo->cmid)->id
        );

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $row = $DB->get_record(
            'interactivevideo_items',
            ['id' => json_decode($result['data']['data'])->id],
            '*',
            MUST_EXIST
        );
        $this->assertStringNotContainsString('othercourse', (string) $row->advanced);
    }

    /**
     * The advanced blob is rebuilt from the keys the interaction form writes.
     *
     * @return void
     */
    public function test_add_skip_normalises_the_advanced_settings(): void {
        global $DB;

        $result = $this->call_add_skip($this->skipdata($this->ownvideo, [
            'advanced' => json_encode([
                'visiblebeforecompleted' => '0',
                'planted' => ['nested' => 'structure'],
            ]),
        ]), \context_module::instance($this->ownvideo->cmid)->id);

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $row = $DB->get_record(
            'interactivevideo_items',
            ['id' => json_decode($result['data']['data'])->id],
            '*',
            MUST_EXIST
        );
        $advanced = json_decode($row->advanced, true);

        $this->assertArrayNotHasKey('planted', $advanced);
        // The value the caller did send is honoured; the ones it omitted take the form's defaults.
        $this->assertSame(0, $advanced['visiblebeforecompleted']);
        $this->assertSame(1, $advanced['clickablebeforecompleted']);
    }

    /**
     * The write is logged and the cached interaction list is dropped.
     *
     * @return void
     */
    public function test_add_skip_emits_an_event_and_invalidates_the_cache(): void {
        // Warm the cache so the invalidation has something to remove.
        \interactivevideo_util::get_cached_items($this->ownvideo->id);

        $sink = $this->redirectEvents();
        $result = $this->call_add_skip(
            $this->skipdata($this->ownvideo),
            \context_module::instance($this->ownvideo->cmid)->id
        );
        $events = $sink->get_events();
        $sink->close();

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $created = array_values(array_filter($events, function ($event) {
            return $event instanceof \mod_interactivevideo\event\interaction_created;
        }));
        $this->assertCount(1, $created);
        $this->assertSame((int) json_decode($result['data']['data'])->id, (int) $created[0]->objectid);
        $this->assertSame(
            \context_module::instance($this->ownvideo->cmid)->id,
            (int) $created[0]->contextid
        );

        $this->assertArrayHasKey(
            json_decode($result['data']['data'])->id,
            \interactivevideo_util::get_cached_items($this->ownvideo->id)
        );
    }

    /**
     * A payload that is not an object is refused rather than inserted as an empty row.
     *
     * @return void
     */
    public function test_add_skip_refuses_a_payload_that_is_not_an_object(): void {
        $result = \core_external\external_api::call_external_function('ivplugin_skipsegment_add_skip', [
            'skipdata' => 'not json',
            'contextid' => \context_module::instance($this->ownvideo->cmid)->id,
        ], false);

        $this->assertTrue($result['error']);
        $this->assertSame('invalidparameter', $result['exception']->errorcode);
    }

    /**
     * Create a content bank item in one context.
     *
     * The creator is explicit because is_view_allowed() answers on it: an unlisted item is visible
     * to whoever made it and to nobody else without moodle/contentbank:viewunlistedcontent. Passing
     * 0 would not fall back to the current user — the generator's null coalesce does not treat it as
     * absent — so it has to be named.
     *
     * @param \context $context Where the item lives.
     * @param int $visibility One of core_contentbank\content's VISIBILITY_* constants.
     * @param int $creatorid The user the item is created by.
     * @return \stdClass The content record.
     */
    private function create_contentbank_item(\context $context, int $visibility, int $creatorid): \stdClass {
        $generator = $this->getDataGenerator()->get_plugin_generator('core_contentbank');
        $records = $generator->generate_contentbank_data(
            'contenttype_testable',
            1,
            $creatorid,
            $context,
            false,
            'contentfile.h5p',
            'Test content ',
            $visibility
        );
        return reset($records);
    }

    /**
     * Call getitem the way lib/ajax/service.php does.
     *
     * @param int $id The content bank item id.
     * @param int $contextid The context id parameter, which the endpoint must ignore.
     * @return array The core web service result.
     */
    private function call_getitem(int $id, int $contextid): array {
        return \core_external\external_api::call_external_function('ivplugin_contentbank_getitem', [
            'id' => $id,
            'contextid' => $contextid,
        ], false);
    }

    /**
     * getitems returns each name formatted as the server-rendered picker shows it, for the client to escape.
     *
     * @return void
     */
    public function test_getitems_formats_the_names(): void {
        // An H5P item core cannot deploy here is listed to a user who may manage any content: the admin.
        $this->setAdminUser();
        $_POST['sesskey'] = sesskey();
        $coursecontext = \context_course::instance($this->owncourse->id);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_contentbank');
        $generator->generate_contentbank_data(
            'contenttype_h5p',
            1,
            (int) get_admin()->id,
            $coursecontext,
            false,
            'contentfile.h5p',
            'A <b>bold</b> item',
            \core_contentbank\content::VISIBILITY_PUBLIC
        );

        $result = \core_external\external_api::call_external_function('ivplugin_contentbank_getitems', [
            'contextid' => $coursecontext->id,
        ], false);

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $names = array_column(json_decode($result['data']['contents'], true), 'name');
        $this->assertCount(1, $names);
        $this->assertStringStartsWith('A bold item', $names[0]);
    }

    /**
     * getitem ignores the contextid it is sent.
     *
     * The control for the test below: the item is in the course the actor teaches, and the contextid
     * names the course where they are only a student. It can only succeed if that parameter has
     * stopped being what the capability is checked against.
     *
     * @return void
     */
    public function test_getitem_authorises_the_items_own_context_not_the_named_one(): void {
        $item = $this->create_contentbank_item(
            \context_course::instance($this->owncourse->id),
            \core_contentbank\content::VISIBILITY_PUBLIC,
            (int) $this->actor->id
        );

        $result = $this->call_getitem(
            (int) $item->id,
            \context_course::instance($this->othercourse->id)->id
        );

        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $this->assertArrayHasKey('item', $result['data']);

        /* And a contextid that could not resolve to anything at all, which pins the stronger
           claim: not that the parameter is outranked, but that it is never read. An id of zero
           throws in context::instance_by_id(), so any surviving use of it fails here. */
        $nonsense = $this->call_getitem((int) $item->id, 0);
        $this->assertFalse($nonsense['error'], json_encode($nonsense['exception'] ?? null));
    }

    /**
     * getitem refuses an item that lives where the actor holds nothing.
     *
     * @return void
     */
    public function test_getitem_refuses_an_item_from_a_context_the_actor_cannot_access(): void {
        $item = $this->create_contentbank_item(
            \context_course::instance($this->othercourse->id),
            \core_contentbank\content::VISIBILITY_PUBLIC,
            (int) $this->actor->id
        );

        $result = $this->call_getitem(
            (int) $item->id,
            \context_course::instance($this->owncourse->id)->id
        );

        $this->assertTrue($result['error']);
        $this->assertSame('nopermissions', $result['exception']->errorcode);
    }

    /**
     * getitem honours is_view_allowed, which is what hides an unlisted item from everyone but its owner.
     *
     * Core's search_contents() applies it, so the sibling getitems endpoint needs no check of its own;
     * get_content_from_id() does not, so this endpoint has to.
     *
     * @return void
     */
    public function test_getitem_refuses_an_unlisted_item_owned_by_somebody_else(): void {
        $owner = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($owner->id, $this->owncourse->id, 'editingteacher');
        $this->setUser($owner);
        $_POST['sesskey'] = sesskey();
        $item = $this->create_contentbank_item(
            \context_course::instance($this->owncourse->id),
            \core_contentbank\content::VISIBILITY_UNLISTED,
            (int) $owner->id
        );

        /* The control: its owner still reads it, in the same course and through the same call, so a
           failure below is the visibility rule and not the capability that was already proven. */
        $ownersresult = $this->call_getitem(
            (int) $item->id,
            \context_course::instance($this->owncourse->id)->id
        );
        $this->assertFalse($ownersresult['error'], json_encode($ownersresult['exception'] ?? null));

        $this->setUser($this->actor);
        $_POST['sesskey'] = sesskey();
        $result = $this->call_getitem(
            (int) $item->id,
            \context_course::instance($this->owncourse->id)->id
        );

        $this->assertTrue($result['error']);
        $this->assertSame('notavailable', $result['exception']->errorcode);
    }
}
