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

use mod_interactivevideo\local\report_page;
use mod_interactivevideo\local\search_sql;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The server-side report table: counts, pages, order, search, filters, footer and filter options.
 *
 * Seven learners, three of them with progress, a teacher who is never a row, and a group of three. Every
 * narrowing has a control on its other side, so a filter that drops everything fails as surely as one that
 * drops nothing.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\local\report_page::class)]
#[CoversClass(\mod_interactivevideo\local\report_rows::class)]
#[CoversClass(\mod_interactivevideo\local\search_sql::class)]
final class report_page_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The activity instance, whose completion threshold is 70 %. */
    private $instance;

    /** @var \stdClass The course module. */
    private $cm;

    /** @var \context_module The module context. */
    private $context;

    /** @var \stdClass An editing teacher, who holds no gradebook role. */
    private $teacher;

    /** @var array The learners by key a to g, in name order. */
    private $learners = [];

    /** @var \stdClass A group holding learners a, b and e. */
    private $group;

    /** @var \stdClass The colour menu profile field. */
    private $colour;

    /** @var \stdClass The birth date profile field. */
    private $born;

    /**
     * The course, its learners, their progress and their profile data.
     *
     * Progress: a started at 1000 and completed at 2000 with 100 % and 30 XP; b started at 1100 with
     * 40 % and 10.5 XP; c started at 1200 with 60 % and 20 XP; d to g have not started.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $this->colour = $generator->create_custom_profile_field([
            'datatype' => 'menu',
            'shortname' => 'colour',
            'name' => 'Colour',
            'param1' => "Red\nDark red\nBlue",
        ]);
        $this->born = $generator->create_custom_profile_field([
            'datatype' => 'datetime',
            'shortname' => 'born',
            'name' => 'Born',
        ]);
        set_config('reportfields', 'email,idnumber,profile_field_colour,profile_field_born', 'mod_interactivevideo');
        // A report field reaches a viewer only as an identity field core shows them (report_field_visibility).
        set_config('showuseridentity', 'email,idnumber');

        $this->course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $this->instance = $generator->create_module('interactivevideo', [
            'course' => $this->course->id,
            'completionpercentage' => 70,
        ]);
        $this->cm = get_coursemodule_from_id('interactivevideo', $this->instance->cmid, 0, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Ana', 'lastname' => 'Aaa']);

        $names = [
            'a' => ['Ana', 'Alves'],
            'b' => ['Bia', 'Brito'],
            'c' => ['Caio', 'Costa'],
            'd' => ['Dora', 'Dias'],
            'e' => ['Eva', 'Esteves'],
            'f' => ['Fabio', 'Faria'],
            'g' => ['Gil', 'Gomes'],
        ];
        foreach ($names as $key => [$firstname, $lastname]) {
            $this->learners[$key] = $generator->create_and_enrol($this->course, 'student', [
                'firstname' => $firstname,
                'lastname' => $lastname,
                'email' => strtolower($firstname) . '@example.com',
                'idnumber' => 'ID-' . strtoupper($key),
            ]);
        }

        $this->progress('a', 1000, 2000, 100, 30);
        $this->progress('b', 1100, 0, 40, 10.5);
        $this->progress('c', 1200, 0, 60, 20);

        $this->profile('a', $this->colour, 'Red');
        $this->profile('b', $this->colour, 'Dark red');
        $this->profile('c', $this->colour, 'Red');
        $this->profile_for($this->teacher, $this->colour, 'Blue');
        $this->profile('a', $this->born, '946684800');
        $this->profile('d', $this->born, '1262304000');

        $this->group = $generator->create_group(['courseid' => $this->course->id]);
        foreach (['a', 'b', 'e'] as $key) {
            $generator->create_group_member(['groupid' => $this->group->id, 'userid' => $this->learners[$key]->id]);
        }
        $this->setAdminUser();
        $DB->set_field('interactivevideo', 'completionpercentage', 70, ['id' => $this->instance->id]);
    }

    /**
     * Give a learner a completion row.
     *
     * @param string $key The learner.
     * @param int $started timecreated.
     * @param int $completed timecompleted.
     * @param int $percentage completionpercentage.
     * @param float $xp xp.
     * @return void
     */
    private function progress(string $key, int $started, int $completed, int $percentage, float $xp): void {
        global $DB;
        $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $this->instance->id,
            'userid' => $this->learners[$key]->id,
            'timecreated' => $started,
            'timecompleted' => $completed,
            'completionpercentage' => $percentage,
            'xp' => $xp,
            'completeditems' => '[]',
            'completiondetails' => '[]',
        ]);
    }

    /**
     * Store a learner's profile field value.
     *
     * @param string $key The learner.
     * @param \stdClass $field The field.
     * @param string $value The value.
     * @return void
     */
    private function profile(string $key, \stdClass $field, string $value): void {
        $this->profile_for($this->learners[$key], $field, $value);
    }

    /**
     * Store a user's profile field value.
     *
     * @param \stdClass $user The user.
     * @param \stdClass $field The field.
     * @param string $value The value.
     * @return void
     */
    private function profile_for(\stdClass $user, \stdClass $field, string $value): void {
        global $DB;
        $DB->insert_record('user_info_data', (object) [
            'userid' => $user->id,
            'fieldid' => $field->id,
            'data' => $value,
            'dataformat' => 0,
        ]);
    }

    /**
     * A view of the report.
     *
     * @param string $search The search.
     * @param array $filters The filters.
     * @param int $groupid The group.
     * @return report_page
     */
    private function page(string $search = '', array $filters = [], int $groupid = 0): report_page {
        return new report_page($this->cm, $this->context, $groupid, $search, $filters);
    }

    /**
     * The learner keys of a list of rows, in order.
     *
     * @param array $rows Rows with id.
     * @return array
     */
    private function keys(array $rows): array {
        $byid = [];
        foreach ($this->learners as $key => $learner) {
            $byid[(int) $learner->id] = $key;
        }
        return array_map(fn($row) => $byid[(int) $row->id] ?? 'teacher', array_values($rows));
    }

    /**
     * The learner keys a filtered view lists, every one of them.
     *
     * @param string $search The search.
     * @param array $filters The filters.
     * @return array
     */
    private function listed(string $search = '', array $filters = []): array {
        return $this->keys($this->page($search, $filters)->rows(0, 100, 'name', 'asc'));
    }

    /**
     * recordsTotal is the population, recordsFiltered what the search and filters leave of it.
     *
     * @return void
     */
    public function test_records_total_and_filtered(): void {
        $page = $this->page();
        $this->assertSame(7, $page->total(), 'the teacher holds no gradebook role');
        $this->assertSame(7, $page->filtered());

        $started = $this->page('', [['name' => 'started', 'values' => ['started']]]);
        $this->assertSame(7, $started->total());
        $this->assertSame(3, $started->filtered());
        $this->assertSame(['a', 'b', 'c'], $this->keys($started->rows(0, 100, 'name', 'asc')));

        $group = $this->page('', [], (int) $this->group->id);
        $this->assertSame(3, $group->total());
        $this->assertSame(['a', 'b', 'e'], $this->keys($group->rows(0, 100, 'name', 'asc')));
    }

    /**
     * The search finds first names, last names, full names and email addresses, and nothing shorter than two letters.
     *
     * @return void
     */
    public function test_the_search_matches_names_and_email(): void {
        $this->assertSame(['b'], $this->listed('BRI'), 'last name, any case');
        $this->assertSame(['f'], $this->listed('fab'), 'first name');
        $this->assertSame(['c'], $this->listed('Caio Costa'), 'full name');
        $this->assertSame(['d'], $this->listed('dora@example'), 'email');
        $this->assertSame([], $this->listed('zzz'), 'control: a term nobody matches');
        $this->assertSame(7, $this->page('zzz')->total(), 'the search never narrows recordsTotal');
        $this->assertSame(0, $this->page('zzz')->filtered());

        // One letter is not applied: it would scan the user table for nearly everyone.
        $this->assertSame(7, $this->page('z')->filtered());
        // A LIKE wildcard is a character to find, not a pattern.
        $this->assertSame([], $this->listed('%%'));
    }

    /**
     * Enrol an extra learner with accents in the name, whom the lettered learners do not include.
     *
     * @return \stdClass
     */
    private function accented_learner(): \stdClass {
        return $this->getDataGenerator()->create_and_enrol($this->course, 'student', [
            'firstname' => 'José',
            'lastname' => 'Álvares',
            'email' => 'jose.alvares@example.com',
        ]);
    }

    /**
     * The ids of the rows a search lists.
     *
     * @param string $search The search.
     * @param array $filters The filters.
     * @return array
     */
    private function listed_ids(string $search, array $filters = []): array {
        return array_map(fn($row) => (int) $row->id, array_values($this->page($search, $filters)->rows(0, 100, 'name', 'asc')));
    }

    /**
     * Skip where the database cannot fold accents: PostgreSQL without the unaccent extension.
     *
     * @return void
     */
    private function require_accent_folding(): void {
        global $DB;
        if ($DB->get_dbfamily() === 'postgres' && !search_sql::has_unaccent()) {
            $this->markTestSkipped('The PostgreSQL unaccent extension is not installed on this site.');
        }
    }

    /**
     * The global search ignores accents and case, in the name and in the email.
     *
     * MariaDB does it through the collation; PostgreSQL needs the unaccent extension.
     *
     * @return void
     */
    public function test_the_search_ignores_accents(): void {
        $this->require_accent_folding();
        $jose = $this->accented_learner();
        $this->assertSame([(int) $jose->id], $this->listed_ids('jose'), 'unaccented query, accented name');
        $this->assertSame([(int) $jose->id], $this->listed_ids('ÁLVARES'), 'accented upper case query, accented name');
        $this->assertSame([(int) $jose->id], $this->listed_ids('jose alvares'), 'the full name');
        $this->assertSame([(int) $jose->id], $this->listed_ids('JOSÉ'), 'the accent typed too');
        $this->assertSame([], $this->listed_ids('josz'), 'control: a term nobody matches');
    }

    /**
     * Case never matters, on every database, with or without the extension.
     *
     * @return void
     */
    public function test_the_search_ignores_case(): void {
        $jose = $this->accented_learner();
        $this->assertSame([(int) $jose->id], $this->listed_ids('JOSÉ'));
        $this->assertSame([(int) $jose->id], $this->listed_ids('jose.ALVARES@'));
        $this->assertSame([], $this->listed_ids('JOSÉX'), 'control');
    }

    /**
     * One character applies no search, and a LIKE wildcard is a character to find.
     *
     * @return void
     */
    public function test_one_character_applies_nothing_and_wildcards_are_literal(): void {
        $this->assertSame(7, $this->page('é')->filtered(), 'one character: no search');
        $this->assertSame(7, $this->page(' j ')->filtered(), 'a trimmed single character: no search');
        $this->assertSame(0, $this->page('zz')->filtered(), 'control: two characters search');
        $this->assertSame([], $this->listed('a_'), 'an underscore is not any character');
        $this->assertSame([], $this->listed('%a'), 'a percent is not any text');
    }

    /**
     * The text filters of a profile field and a user column fold accents and case alike.
     *
     * @return void
     */
    public function test_the_text_filters_ignore_accents(): void {
        $this->require_accent_folding();
        $nick = $this->getDataGenerator()->create_custom_profile_field([
            'datatype' => 'text',
            'shortname' => 'nick',
            'name' => 'Nick',
        ]);
        set_config('reportfields', 'email,idnumber,profile_field_nick', 'mod_interactivevideo');
        $jose = $this->accented_learner();
        $this->profile_for($jose, $nick, 'Café');
        $this->assertSame(
            [(int) $jose->id],
            $this->listed_ids('', [['name' => 'profile_field_nick', 'values' => ['CAFE']]]),
            'profile text'
        );
        $this->assertSame([], $this->listed_ids('', [['name' => 'profile_field_nick', 'values' => ['cafz']]]), 'control');
        $this->assertSame(
            [(int) $jose->id],
            $this->listed_ids('', [['name' => 'lastname', 'values' => ['alvares']]]),
            'user column'
        );
    }

    /**
     * The fallback: where the extension is missing the search is still case-insensitive, through core's LIKE.
     *
     * @return void
     */
    public function test_sql_like_ai_matches_the_database_family(): void {
        global $DB;
        $sql = search_sql::sql_like_ai('u.firstname', ':p');
        if (search_sql::has_unaccent()) {
            $this->assertStringContainsString('unaccent(u.firstname) ILIKE unaccent(:p)', $sql);
        } else {
            $this->assertSame($DB->sql_like('u.firstname', ':p', false, false), $sql);
        }
    }

    /**
     * A sort name outside the allowlist falls back to the name order and is never put into the SQL.
     *
     * "nosuchcolumn" would be a database error if it reached the ORDER BY.
     *
     * @return void
     */
    public function test_an_unknown_sort_name_is_never_interpolated(): void {
        $names = ['a', 'b', 'c', 'd', 'e', 'f', 'g'];
        foreach (['nosuchcolumn', 'password', 'u.id', 'profile_field_colour', ''] as $column) {
            $this->assertSame($names, $this->keys($this->page()->rows(0, 100, $column, 'asc')), $column);
        }
        $this->assertSame(
            $names,
            $this->keys($this->page()->rows(0, 100, 'name', 'DESC; DROP')),
            'a direction other than asc or desc is ascending'
        );
        $this->assertSame(
            array_reverse($names),
            $this->keys($this->page()->rows(0, 100, 'nosuchcolumn', 'desc')),
            'control: the fallback keeps the direction'
        );
    }

    /**
     * The allowlisted sorts order by their column, learners without progress last or first, ties by id.
     *
     * @return void
     */
    public function test_sorts_by_the_allowlisted_columns(): void {
        $page = $this->page();
        $this->assertSame(['a', 'c', 'b'], array_slice($this->keys($page->rows(0, 100, 'xp', 'desc')), 0, 3));
        $this->assertSame(
            ['g', 'f', 'e', 'd'],
            array_slice($this->keys($page->rows(0, 100, 'xp', 'desc')), 3),
            'no progress is 0 XP, and equal XP falls back to the id, descending with the rest'
        );
        $this->assertSame(['d', 'e', 'f', 'g', 'b', 'c', 'a'], $this->keys($page->rows(0, 100, 'completionpercentage', 'asc')));
        $this->assertSame(['c', 'b', 'a'], array_slice($this->keys($page->rows(0, 100, 'timecreated', 'desc')), 0, 3));
        $this->assertSame(
            ['g', 'f', 'e', 'd', 'c', 'b', 'a'],
            $this->keys($page->rows(0, 100, 'idnumber', 'desc')),
            'a report field that is a user column'
        );
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g'], $this->keys($page->rows(0, 100, 'email', 'asc')));
        $this->assertArrayNotHasKey('username', $page->sortable(), 'a user column the report does not show');
        $this->assertArrayNotHasKey('profile_field_colour', $page->sortable());
    }

    /**
     * A page past the middle runs backwards and reads the same rows as walking forwards.
     *
     * A page starting past half the filtered rows runs backwards: of seven learners, the pages of two
     * starting at 4 and 6 and the page of three starting at 6.
     *
     * @return void
     */
    public function test_a_deep_page_reads_the_same_rows_backwards(): void {
        $filters = [[], [['name' => 'completed', 'values' => ['inprogress']]]];
        foreach ($filters as $filter) {
            foreach (['name', 'xp', 'completionpercentage', 'timecreated'] as $column) {
                foreach (['asc', 'desc'] as $direction) {
                    $page = $this->page('', $filter);
                    $whole = $this->keys($page->rows(0, 100, $column, $direction));
                    $this->assertCount($page->filtered(), $whole);
                    foreach ([2, 3] as $length) {
                        $walked = [];
                        for ($start = 0; $start < $page->filtered(); $start += $length) {
                            $walked = array_merge($walked, $this->keys($page->rows($start, $length, $column, $direction)));
                        }
                        $this->assertSame($whole, $walked, "$column $direction in pages of $length");
                    }
                    // The last page alone, which is the one the pager's Last button asks for.
                    $this->assertSame(array_slice($whole, 6), $this->keys($page->rows(6, 2, $column, $direction)));
                }
            }
        }
        $this->assertSame([], $this->page()->rows(7, 2, 'name', 'asc'), 'past the end');
    }

    /**
     * A page is at most 100 rows, and a select filter offers at most 100 options.
     *
     * @return void
     */
    public function test_the_page_and_the_options_are_capped(): void {
        global $DB;
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $coursecontext = \context_course::instance($this->course->id);
        for ($i = 0; $i < 100; $i++) {
            $user = $this->getDataGenerator()->create_user(['lastname' => sprintf('Zz%03d', $i)]);
            role_assign($studentrole, $user->id, $coursecontext->id);
            $this->profile_for($user, $this->colour, sprintf('Shade %03d', $i));
        }

        $page = $this->page();
        $this->assertSame(107, $page->total());
        $this->assertCount(100, $page->rows(0, 500, 'name', 'asc'));
        $this->assertCount(7, $page->rows(100, 100, 'name', 'asc'), 'control: the rest is there');

        $options = array_column($page->filter_options(), null, 'name');
        $this->assertTrue($options['profile_field_colour']['capped'], '102 values');
        $this->assertSame([], $options['profile_field_colour']['values']);
    }

    /**
     * The status checkboxes: one ticked narrows, both ticked is everyone, none ticked is no one.
     *
     * @return void
     */
    public function test_the_status_filters(): void {
        $this->assertSame(['a', 'b', 'c'], $this->listed('', [['name' => 'started', 'values' => ['started']]]));
        $this->assertSame(['d', 'e', 'f', 'g'], $this->listed('', [['name' => 'started', 'values' => ['notstarted']]]));
        $this->assertCount(7, $this->listed('', [['name' => 'started', 'values' => ['started', 'notstarted']]]));
        $this->assertSame([], $this->listed('', [['name' => 'started', 'values' => []]]));

        $this->assertSame(['a'], $this->listed('', [['name' => 'completed', 'values' => ['completed']]]));
        $this->assertSame(['b', 'c', 'd', 'e', 'f', 'g'], $this->listed('', [['name' => 'completed', 'values' => ['inprogress']]]));
        $this->assertSame([], $this->listed('', [['name' => 'completed', 'values' => []]]));

        // The activity's threshold is 70 %: c, at 60 %, is below it.
        $this->assertSame(['a'], $this->listed('', [['name' => 'percentage', 'values' => ['more']]]));
        $this->assertSame(['b', 'c', 'd', 'e', 'f', 'g'], $this->listed('', [['name' => 'percentage', 'values' => ['less']]]));
        $this->assertSame([], $this->listed('', [['name' => 'percentage', 'values' => []]]));

        $this->assertCount(7, $this->listed('', [['name' => 'nosuchfilter', 'values' => ['x']]]), 'an unknown filter is ignored');
        $this->assertSame(['a'], $this->listed('', [
            ['name' => 'started', 'values' => ['started']],
            ['name' => 'completed', 'values' => ['completed']],
        ]), 'filters combine');
    }

    /**
     * The date ranges keep the learners whose time falls inside, and never one without that time.
     *
     * @return void
     */
    public function test_the_date_ranges(): void {
        $this->assertSame(['b', 'c'], $this->listed('', [['name' => 'timecreated', 'from' => 1050]]));
        $this->assertSame(['a', 'b'], $this->listed('', [['name' => 'timecreated', 'to' => 1150]]));
        $this->assertSame(['b'], $this->listed('', [['name' => 'timecreated', 'from' => 1050, 'to' => 1150]]));
        $this->assertSame(['a'], $this->listed('', [['name' => 'timecompleted', 'to' => 5000]]), 'not completed is not 0');
        $this->assertCount(7, $this->listed('', [['name' => 'timecreated']]), 'an empty range is no filter');

        // The datetime profile field: a was born in 2000, d in 2010.
        $this->assertSame(['d'], $this->listed('', [['name' => 'profile_field_born', 'from' => 1000000000]]));
        $this->assertSame(['a'], $this->listed('', [['name' => 'profile_field_born', 'to' => 1000000000]]));
    }

    /**
     * Report field filters: text anywhere in a user column or a profile field, options matched exactly.
     *
     * @return void
     */
    public function test_the_field_filters(): void {
        $this->assertSame(
            ['b', 'd'],
            $this->listed('', [['name' => 'idnumber', 'values' => ['id-b', '-D']]]),
            'terms are alternatives, in any case'
        );
        $this->assertSame(
            ['a'],
            $this->listed('', [['name' => 'firstname', 'values' => ['ana']]]),
            'the teacher named Ana is no learner'
        );
        $this->assertSame(['g'], $this->listed('', [['name' => 'lastname', 'values' => ['gom']]]));

        // A select sends options, matched exactly: Red is not Dark red.
        $this->assertSame(
            ['a', 'c'],
            $this->listed('', [['name' => 'profile_field_colour', 'values' => ['Red'], 'exact' => true]])
        );
        $this->assertSame(
            ['a', 'b', 'c'],
            $this->listed('', [['name' => 'profile_field_colour', 'values' => ['red']]]),
            'control: typed, it is a term'
        );

        // A field the report does not show filters nothing, even if it is a user column.
        $this->assertCount(7, $this->listed('', [['name' => 'username', 'values' => ['nobody']]]));
        $this->assertCount(7, $this->listed('', [['name' => 'city', 'values' => ['nowhere']]]));
        set_config('reportfields', 'email,city', 'mod_interactivevideo');
        $this->assertSame([], $this->listed('', [['name' => 'city', 'values' => ['nowhere']]]), 'control: once it is shown');
    }

    /**
     * A filter value or a search longer than any name is refused, and so are more than 100 values.
     *
     * @return void
     */
    public function test_oversized_values_are_refused(): void {
        $this->page(str_repeat('a', 255));
        try {
            $this->page(str_repeat('a', 256));
            $this->fail('A 256-character search passed.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame('invalidparameter', $e->errorcode);
        }
        $this->page('', [['name' => 'idnumber', 'values' => array_fill(0, 100, 'x')]]);
        $this->expectException(\invalid_parameter_exception::class);
        $this->page('', [['name' => 'idnumber', 'values' => array_fill(0, 101, 'x')]]);
    }

    /**
     * More filters than the report has names to filter on are refused; as many as it has are applied.
     *
     * The report offers the fixed filters, the user columns and its two profile fields, one filter each.
     * Change that must make it fail: drop the count check from the constructor.
     *
     * @return void
     */
    public function test_more_filters_than_names_are_refused(): void {
        $max = count(report_page::FIXED_FILTERS) + count(report_page::USER_COLUMNS) + 2;
        $filter = ['name' => 'idnumber', 'values' => ['ID-']];

        $page = $this->page('', array_fill(0, $max, $filter));
        $this->assertSame(count($this->learners), $page->filtered(), 'control: the longest list was applied');

        $this->expectException(\invalid_parameter_exception::class);
        $this->page('', array_fill(0, $max + 1, $filter));
    }

    /**
     * The footer's figures count the filtered learners, a learner without progress as 0 % and 0 XP.
     *
     * @return void
     */
    public function test_the_aggregates(): void {
        $all = $this->page()->aggregates();
        $this->assertSame(7, $all['learners']);
        $this->assertSame(3, $all['started']);
        $this->assertSame(1, $all['completed']);
        $this->assertEqualsWithDelta(200 / 7, $all['avgpercentage'], 0.01);
        $this->assertEquals(0, $all['minpercentage']);
        $this->assertEquals(100, $all['maxpercentage']);
        $this->assertEqualsWithDelta(60.5 / 7, $all['avgxp'], 0.01);
        $this->assertEquals(0, $all['minxp']);
        $this->assertEquals(30, $all['maxxp']);
        $this->assertArrayNotHasKey('outcomes', $all, 'no outcome on this activity');

        $started = $this->page('', [['name' => 'started', 'values' => ['started']]])->aggregates();
        $this->assertSame(3, $started['learners']);
        $this->assertEqualsWithDelta(200 / 3, $started['avgpercentage'], 0.01);
        $this->assertEquals(40, $started['minpercentage']);
        $this->assertEquals(10.5, $started['minxp']);

        $group = (new report_page($this->cm, $this->context, (int) $this->group->id))->aggregates();
        $this->assertSame(3, $group['learners']);
        $this->assertSame(2, $group['started']);
    }

    /**
     * Attach an outcome to the activity and rate learners on it.
     *
     * @param array $levels Learner key => level.
     * @return \stdClass The outcome.
     */
    private function rate(array $levels): \stdClass {
        global $DB;
        $generator = $this->getDataGenerator();
        set_config('enableoutcomes', 1);
        $scale = $generator->create_scale(['scale' => 'Low,Mid,High', 'courseid' => $this->course->id]);
        $outcome = $generator->create_grade_outcome([
            'courseid' => $this->course->id,
            'shortname' => 'o1',
            'fullname' => 'Outcome one',
            'scaleid' => $scale->id,
        ]);
        $item = $generator->create_grade_item([
            'courseid' => $this->course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'iteminstance' => $this->instance->id,
            'itemnumber' => 1000,
            'itemname' => $outcome->fullname,
            'outcomeid' => $outcome->id,
        ]);
        foreach ($levels as $key => $level) {
            $DB->insert_record('grade_grades', (object) [
                'itemid' => $item->id,
                'userid' => $this->learners[$key]->id,
                'finalgrade' => $level,
            ]);
        }
        \cache::make_from_params(\cache_store::MODE_REQUEST, 'mod_interactivevideo', 'outcomeitems')->purge();
        return $outcome;
    }

    /**
     * The outcome column filters on being rated, and the summary counts the filtered learners only.
     *
     * @return void
     */
    public function test_the_outcome_filter_and_summary(): void {
        $outcome = $this->rate(['a' => 2, 'c' => 1, 'f' => 3]);

        $this->assertSame(['a', 'c', 'f'], $this->listed('', [['name' => 'rated', 'values' => ['rated']]]));
        $this->assertSame(['b', 'd', 'e', 'g'], $this->listed('', [['name' => 'rated', 'values' => ['unrated']]]));

        $all = $this->page()->aggregates();
        $this->assertSame(3, $all['outcomesrated']);
        $levels = array_column($all['outcomes'][0]['levels'], 'learners', 'level');
        ksort($levels);
        $this->assertSame((int) $outcome->id, $all['outcomes'][0]['outcomeid']);
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], $levels);

        // The group holds a, b and e: only a is rated there.
        $group = (new report_page($this->cm, $this->context, (int) $this->group->id))->aggregates();
        $this->assertSame(1, $group['outcomesrated']);
        $this->assertSame([['level' => 2, 'learners' => 1]], $group['outcomes'][0]['levels']);

        // The page's rows carry their own ratings.
        $rows = $this->page()->rows(0, 3, 'name', 'asc');
        $this->assertSame(['rated' => 1, 'total' => 1], array_intersect_key($rows[0]->outcomes, ['rated' => 1, 'total' => 1]));
        $this->assertSame(0, $rows[1]->outcomes['rated']);
    }

    /**
     * A select filter offers the values the population holds, sorted, and nothing a non-learner holds.
     *
     * @return void
     */
    public function test_the_filter_options(): void {
        $options = array_column($this->page()->filter_options(), null, 'name');
        $this->assertEqualsCanonicalizing(['profile_field_born', 'profile_field_colour'], array_keys($options));
        $this->assertSame('menu', $options['profile_field_colour']['type']);
        $this->assertSame(['Dark red', 'Red'], $options['profile_field_colour']['values'], 'the teacher\'s Blue is not offered');
        $this->assertFalse($options['profile_field_colour']['capped']);
        $this->assertSame('datetime', $options['profile_field_born']['type']);
        $this->assertSame([], $options['profile_field_born']['values']);

        $group = array_column((new report_page($this->cm, $this->context, (int) $this->group->id))->filter_options(), null, 'name');
        $this->assertSame(['Dark red', 'Red'], $group['profile_field_colour']['values'], 'a and b are in the group');
    }

    /**
     * A page's rows have the shape and values of the client-side table's rows.
     *
     * @return void
     */
    public function test_rows_have_the_shape_of_the_client_side_rows(): void {
        $coursecontextid = \context_course::instance($this->course->id)->id;
        $client = \interactivevideo_util::get_report_data_by_group($this->instance->id, 0, $coursecontextid, $this->course->id);
        $server = $this->page()->rows(0, 100, 'name', 'asc');

        $this->assertCount(count($client), $server);
        foreach ($server as $row) {
            $expected = json_decode(json_encode($client[$row->id]), true);
            $this->assertSame($expected, json_decode(json_encode($row), true), "learner {$row->id}");
        }
        $first = json_decode(json_encode($server[0]), true);
        $this->assertSame('ID-A', $first['idnumber']);
        $this->assertSame('Red', $first['profile_field_colour']);
        $this->assertSame('Red', $first['customfields'][0]['value']);
        $this->assertArrayNotHasKey('picture', $first, 'pictures come as their fields');
    }
}
