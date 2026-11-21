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

use mod_interactivevideo\local\report_picture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The report rows carry their pictures' fields, and the browser draws core's markup from them.
 *
 * Rendering core's user_picture for every learner is costly on a large report, so the rows carry what the
 * picture is made of and amd/src/report_picture.js draws the markup. The last two tests hold the two
 * halves together: core's markup is checked against the template the client hard-codes, so a core
 * release that changes it fails here rather than in a browser.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\local\report_picture::class)]
#[CoversMethod(\interactivevideo_util::class, 'get_report_data_by_group')]
final class report_picture_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The activity. */
    private $instance;

    /**
     * A course with an activity.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
    }

    /**
     * Enrol a learner, optionally with a picture of their own.
     *
     * @param int $picture The user's picture revision, 0 for none.
     * @param array $fields Other user fields.
     * @return \stdClass
     */
    private function learner(int $picture = 0, array $fields = []): \stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student', $fields);
        $DB->set_field('user', 'picture', $picture, ['id' => $user->id]);
        $user->picture = $picture;
        return $user;
    }

    /**
     * The report rows, as ajax.php asks for them.
     *
     * @return array Rows keyed by user id.
     */
    private function rows(): array {
        return \interactivevideo_util::get_report_data_by_group(
            (int) $this->instance->id,
            0,
            \context_course::instance($this->course->id)->id,
            (int) $this->course->id
        );
    }

    /**
     * A learner without a picture is drawn as initials, one with a picture by its URL, and no row carries markup.
     *
     * @return void
     */
    public function test_rows_carry_the_picture_fields_and_no_markup(): void {
        $this->setAdminUser();
        $plain = $this->learner(0, ['firstname' => 'Ana', 'lastname' => 'Souza']);
        $pictured = $this->learner(7);

        $rows = $this->rows();

        foreach ($rows as $row) {
            $this->assertFalse(property_exists($row, 'pictureonly'));
            $this->assertFalse(property_exists($row, 'picture'));
            $this->assertFalse(property_exists($row, 'contextid'));
        }

        $this->assertSame('AS', $rows[$plain->id]->initials);
        $this->assertFalse(property_exists($rows[$plain->id], 'pictureurl'));

        $url = $rows[$pictured->id]->pictureurl;
        $contextid = \context_user::instance($pictured->id)->id;
        $this->assertStringContainsString("/pluginfile.php/{$contextid}/user/icon/", $url);
        $this->assertStringEndsWith('?rev=7', $url);
        $this->assertFalse(property_exists($rows[$pictured->id], 'initials'));
        $this->assertFalse(property_exists($rows[$pictured->id], 'picturedefault'));
    }

    /**
     * With gravatars on, core draws an image for a learner without a picture, marked as the default one.
     *
     * @return void
     */
    public function test_gravatar_draws_a_default_image_instead_of_initials(): void {
        $this->setAdminUser();
        $plain = $this->learner();
        $this->assertTrue(property_exists($this->rows()[$plain->id], 'initials'), 'control: initials without gravatars');

        set_config('enablegravatar', 1);
        $row = $this->rows()[$plain->id];

        $this->assertStringContainsString('gravatar', $row->pictureurl);
        $this->assertTrue($row->picturedefault);
        $this->assertFalse(property_exists($row, 'initials'));
    }

    /**
     * The initials follow the name format, as core's own helper does.
     *
     * @return void
     */
    public function test_initials_match_core_in_every_name_order(): void {
        global $CFG;
        $this->setAdminUser();
        $user = $this->learner(0, ['firstname' => 'Ana', 'lastname' => 'Souza', 'middlename' => 'Maria']);

        foreach (['language', 'lastname firstname', 'firstname middlename lastname', 'lastname'] as $format) {
            $CFG->fullnamedisplay = $format;
            $row = $this->rows()[$user->id];
            $this->assertSame(\core_user::get_initials($row), $row->initials, "fullnamedisplay '{$format}'");
        }

        $CFG->fullnamedisplay = 'lastname firstname';
        $this->assertSame('SA', $this->rows()[$user->id]->initials);
    }

    /**
     * A viewer who sees the alternative name format gets it beside the picture, as core shows it there.
     *
     * @return void
     */
    public function test_the_picture_name_follows_the_viewers_full_name_capability(): void {
        global $DB;
        set_config('alternativefullnameformat', 'lastname, firstname');
        $user = $this->learner(0, ['firstname' => 'Ana', 'lastname' => 'Souza']);
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');

        $this->setUser($teacher);
        $row = $this->rows()[$user->id];
        $this->assertSame('Ana Souza', $row->fullname);
        $this->assertSame('Souza, Ana', $row->picturename, 'control: the teacher holds moodle/site:viewfullnames');

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability(
            'moodle/site:viewfullnames',
            CAP_PROHIBIT,
            $roleid,
            \context_course::instance($this->course->id)->id,
            true
        );
        $this->assertFalse(property_exists($this->rows()[$user->id], 'picturename'));
    }

    /**
     * The full-name capability is read in the activity, though the client-side report hands in the course's context.
     *
     * The prohibition is set on the activity alone, so a check in the course context still finds it allowed.
     *
     * @return void
     */
    public function test_the_full_name_capability_is_read_in_the_activity(): void {
        global $DB;
        set_config('alternativefullnameformat', 'lastname, firstname');
        $user = $this->learner(0, ['firstname' => 'Ana', 'lastname' => 'Souza']);
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);
        $this->assertSame('Souza, Ana', $this->rows()[$user->id]->picturename, 'control: allowed before the prohibition');

        $modulecontext = \context_module::instance($this->instance->cmid);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:viewfullnames', CAP_PROHIBIT, $roleid, $modulecontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertTrue(
            has_capability('moodle/site:viewfullnames', \context_course::instance($this->course->id)),
            'control: still allowed in the course'
        );

        $this->assertFalse(property_exists($this->rows()[$user->id], 'picturename'));
    }

    /**
     * Learners with pictures cost no query each: their context ids come with the rows.
     *
     * @return void
     */
    public function test_pictured_learners_cost_no_query_each(): void {
        global $DB;
        $this->setAdminUser();
        $this->learner(3);
        $this->rows();

        \context_helper::reset_caches();
        $before = $DB->perf_get_queries();
        $this->rows();
        $few = $DB->perf_get_queries() - $before;

        for ($i = 0; $i < 5; $i++) {
            $this->learner(3);
        }
        \context_helper::reset_caches();
        $before = $DB->perf_get_queries();
        $rows = $this->rows();
        $many = $DB->perf_get_queries() - $before;

        $this->assertCount(6, $rows);
        $this->assertSame($few, $many);
    }

    /**
     * Core renders the pictures exactly as the client template draws them.
     *
     * The strings below are the ones amd/src/report_picture.js builds; core prints the name beside the
     * picture unescaped, which the client escapes, so the names here need none.
     *
     * @return void
     */
    public function test_core_markup_matches_the_client_template(): void {
        global $PAGE, $CFG;
        $this->setAdminUser();
        $PAGE->set_context(\context_course::instance($this->course->id));
        $output = $PAGE->get_renderer('core');
        $courseid = (int) $this->course->id;

        $plain = $this->learner(0, ['firstname' => 'Ana', 'lastname' => 'Souza']);
        $pictured = $this->learner(7, ['firstname' => 'Rui', 'lastname' => 'Lima', 'imagealt' => 'Rui at the beach']);
        $rows = $this->rows();

        $only = function (\stdClass $user) use ($output): string {
            $picture = new \user_picture($user);
            $picture->link = false;
            $picture->includefullname = true;
            return $output->render($picture);
        };
        $linked = function (\stdClass $user) use ($output, $courseid): string {
            $picture = new \user_picture($user);
            $picture->includefullname = true;
            $picture->courseid = $courseid;
            $picture->link = true;
            // The id core adds for the popup's handler, whose JavaScript a data request never sends.
            return preg_replace('/ id="userpicture[^"]*"/', '', $output->render($picture));
        };

        $row = $rows[$plain->id];
        $expected = '<span class="userinitials size-35" title="Ana Souza" aria-label="Ana Souza" role="img">AS</span>Ana Souza';
        $this->assertSame($expected, $only($plain));
        $this->assertSame('AS', $row->initials);
        $this->assertSame(
            '<a href="' . $CFG->wwwroot . '/user/view.php?id=' . $plain->id . '&amp;course=' . $courseid
                . '" class="d-inline-block aabtn">' . $expected . '</a>',
            $linked($plain)
        );

        $row = $rows[$pictured->id];
        $this->assertSame(
            '<img src="' . s($row->pictureurl) . '" class="userpicture" width="35" height="35"'
                . ' alt="Rui at the beach" title="Rui at the beach" />Rui Lima',
            $only($pictured)
        );
    }

    /**
     * The client template is the one checked against core above, and the report draws it before reading rows.
     *
     * @return void
     */
    public function test_the_report_draws_the_pictures_from_that_template(): void {
        $client = file_get_contents(__DIR__ . '/../amd/src/report_picture.js');
        foreach (
            [
                '<span class="userinitials size-35" title="${name}" aria-label="${name}" role="img">',
                'class="userpicture${row.picturedefault ? \' defaultuserpic\' : \'\'}"',
                ' width="35" height="35" alt="${alt}"',
                ' title="${alt}"',
                ' />${name}',
                '/user/view.php?id=${id}&course=${Number(courseid)}',
                'class="d-inline-block aabtn">${row.pictureonly}</a>',
            ] as $fragment
        ) {
            $this->assertStringContainsString($fragment, $client);
        }

        $report = file_get_contents(__DIR__ . '/../amd/src/report.js');
        $draw = strpos($report, 'addPictures(data, courseid);');
        $this->assertNotFalse($draw);
        $this->assertLessThan(strpos($report, 'data.some('), $draw, 'the pictures are drawn before the rows are read');

        // The bundle the browser loads was built from that source.
        $map = json_decode(file_get_contents(__DIR__ . '/../amd/build/report.min.js.map'));
        $this->assertStringContainsString('addPictures(data, courseid);', implode('', $map->sourcesContent));
    }
}
