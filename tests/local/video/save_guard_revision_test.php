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

namespace mod_interactivevideo\local\video;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/../../fixtures/video_upload_fixtures.php');
require_once(__DIR__ . '/../../fixtures/fake_ffprobe.php');

use mod_interactivevideo\tests\fixtures\fake_ffprobe;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The save guard judges a session's verdict again when the rules or the size cap changed after the upload.
 *
 * The verdict a session carries was given at its finalisation; a teacher who saves the activity later must meet the
 * rules in force then. None of these tests needs the ffprobe binary: the finalisation measures through a fake.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(save_guard::class)]
final class save_guard_revision_test extends \advanced_testcase {
    use video_upload_fixtures;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass An editing teacher, the uploader. */
    private $teacher;

    /**
     * A course with a teacher.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Upload some bytes and finalise them with a probe: a ready session with the file in the draft area.
     *
     * @param string $bytes The file's content.
     * @param fake_ffprobe $probe The measurer.
     * @return \stdClass The ready session.
     */
    private function ready_upload(string $bytes, fake_ffprobe $probe): \stdClass {
        $row = $this->received_session($this->teacher, $this->course, $bytes);
        (new upload_finaliser($probe))->finalise((int) $row->id);
        $row = upload_session::get((int) $row->id);
        $this->assertSame(upload_session::STATE_READY, $row->state);
        return $row;
    }

    /**
     * Add an activity with an uploaded video, as the teacher.
     *
     * @param \stdClass $session The ready session whose draft the form carries.
     * @return \stdClass The activity.
     */
    private function add_with_video(\stdClass $session): \stdClass {
        $this->setUser($this->teacher);
        return $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'source' => 'file',
            'video' => (int) $session->draftitemid,
            'videourl' => '',
            'type' => 'html5video',
        ]);
    }

    /**
     * Assert the save of a session's draft is refused with a code.
     *
     * @param string $errorcode The code.
     * @param \stdClass $session The ready session.
     * @return void
     */
    private function assert_refused(string $errorcode, \stdClass $session): void {
        try {
            $this->add_with_video($session);
            $this->fail('the save was not refused');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
    }

    /**
     * A pass given while the container rule was off no longer saves once the rule is on: the stored measurement is
     * judged under the new rules, and the warning it gets needs an acknowledgement.
     *
     * @return void
     */
    public function test_a_verdict_of_an_older_revision_is_judged_again(): void {
        self::set_rule_mode('container', rule_set::MODE_OFF);
        $session = $this->ready_upload('older revision', new fake_ffprobe(fake_ffprobe::measurement(['container' => 'matroska'])));
        $snapshot = json_decode((string) $session->verdict, true);
        $this->assertSame(verdict::PASS, $snapshot['outcome'], 'precondition: the session itself says pass');

        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);

        $this->assert_refused(save_guard::NOT_ACKNOWLEDGED, $session);
    }

    /**
     * Under the revision it was given, the session's verdict decides and the measurement is not read again; the same
     * stored measurement is read once the revision moves on. Both sessions carry a pass over a measurement that fails
     * the rule in force, so only the revision tells the two saves apart.
     *
     * @return void
     */
    public function test_a_verdict_of_the_current_revision_is_not_judged_again(): void {
        global $DB;
        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);
        $current = $this->ready_upload('current revision', new fake_ffprobe(fake_ffprobe::measurement()));
        $stale = $this->ready_upload('stale revision', new fake_ffprobe(fake_ffprobe::measurement()));
        foreach ([$current, $stale] as $session) {
            $values = json_decode((string) $DB->get_field(probe_store::TABLE, 'measurements', [
                'contenthash' => $session->contenthash,
            ]), true);
            $values['container'] = 'matroska';
            $DB->set_field(probe_store::TABLE, 'measurements', json_encode($values), ['contenthash' => $session->contenthash]);
        }

        $instance = $this->add_with_video($current);
        $this->assertNotEmpty($instance->id, 'the snapshot of the revision in force decides');

        // The same rules saved again: a new revision, nothing else changed.
        self::set_rule_mode('container', rule_set::MODE_INFORMATIVE);
        $this->assert_refused(save_guard::NOT_ACKNOWLEDGED, $stale);
    }

    /**
     * An unchecked pass (no ffprobe on the site) is judged again on the size cap only: over a lowered cap it is refused,
     * and under the cap, whatever the revision, it still saves.
     *
     * @return void
     */
    public function test_an_unchecked_verdict_gets_the_current_size_cap(): void {
        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        ffprobe_status::purge();
        $missing = new fake_ffprobe(null, 'ffprobemissing');
        $over = $this->ready_upload('unchecked, over the cap', $missing);
        $under = $this->ready_upload('unchecked', $missing);
        $this->assertSame(verdict::REASON_UNCHECKED, json_decode((string) $over->verdict, true)['reason'], 'precondition');

        set_config('videomaxbytes', strlen('unchecked'), 'mod_interactivevideo');
        self::set_rule_mode('videocodec', rule_set::MODE_REQUIRED);

        $this->assert_refused(save_guard::NOT_UPLOADED, $over);
        $instance = $this->add_with_video($under);
        $this->assertNotEmpty($instance->id, 'an unchecked pass under the cap saves under another revision');
    }
}
