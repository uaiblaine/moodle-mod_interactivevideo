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

require_once(__DIR__ . '/../../fixtures/recording_lock_factory.php');
require_once(__DIR__ . '/../../fixtures/racing_lock_factory.php');

use core\check\result;
use mod_interactivevideo\check\ffprobe as ffprobe_check;
use PHPUnit\Framework\Attributes\CoversClass;
use mod_interactivevideo\tests\fixtures\racing_lock_factory;
use mod_interactivevideo\tests\fixtures\recording_lock_factory;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * Whether ffprobe is usable: the detection, its cache, the status check, and the verdict the browser's check gets without
 * it.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(ffprobe_status::class)]
#[CoversClass(ffprobe_check::class)]
#[CoversClass(verdict::class)]
#[CoversFunction('mod_interactivevideo_status_checks')]
final class ffprobe_status_test extends \advanced_testcase {
    /**
     * A runner of /bin/sh, which exists and may be executed, whose version answer is given.
     *
     * @param \Closure $version What version() does.
     * @return ffprobe
     */
    private function runner(\Closure $version): ffprobe {
        return new class ('/bin/sh', $version) extends ffprobe {
            /** @var \Closure What version() does. */
            private \Closure $answer;

            /**
             * Set up the fake.
             *
             * @param string $binary The binary.
             * @param \Closure $answer What version() does.
             */
            public function __construct(string $binary, \Closure $answer) {
                parent::__construct($binary, 0.5);
                $this->answer = $answer;
            }

            /**
             * The version, as the closure says.
             *
             * @return string
             */
            public function version(): string {
                return ($this->answer)($this);
            }

            /**
             * Run a command through the real process handling.
             *
             * @param array $command The command.
             * @return string
             */
            public function exec(array $command): string {
                return $this->capture($command);
            }
        };
    }

    /**
     * Found: a binary that prints a version line.
     *
     * @return void
     */
    public function test_found(): void {
        $status = ffprobe_status::detect($this->runner(fn() => '6.1.1-3ubuntu5'));
        $this->assertSame(
            [ffprobe_status::FOUND, '/bin/sh', '6.1.1-3ubuntu5'],
            [$status['status'], $status['path'], $status['version']]
        );
    }

    /**
     * A binary that prints no version line, or fails, is not usable.
     *
     * @return void
     */
    public function test_no_version_line(): void {
        $this->assertSame(ffprobe_status::FAILED, ffprobe_status::detect($this->runner(fn() => ''))['status']);
        $failing = $this->runner(function () {
            throw new \moodle_exception('ffprobefailed', 'mod_interactivevideo');
        });
        $this->assertSame(ffprobe_status::FAILED, ffprobe_status::detect($failing)['status']);
    }

    /**
     * A version run that hangs is killed at the timeout and counts as not usable.
     *
     * @return void
     */
    public function test_a_hanging_version_run(): void {
        $start = microtime(true);
        $status = ffprobe_status::detect($this->runner(fn($runner) => $runner->exec(['/bin/sleep', '20'])));
        $this->assertSame(ffprobe_status::FAILED, $status['status']);
        $this->assertLessThan(5, microtime(true) - $start);
    }

    /**
     * No file, and a file that may not be executed, are told apart before anything runs.
     *
     * @return void
     */
    public function test_missing_and_not_executable(): void {
        $missing = new ffprobe(make_request_directory() . '/ffprobe');
        $this->assertSame(ffprobe_status::MISSING, ffprobe_status::detect($missing)['status']);

        $path = make_request_directory() . '/ffprobe';
        file_put_contents($path, 'not a program');
        chmod($path, 0644);
        $this->assertSame(ffprobe_status::NOT_EXECUTABLE, ffprobe_status::detect(new ffprobe($path))['status']);
        $this->assertSame(ffprobe_status::FOUND, ffprobe_status::detect($this->runner(fn() => '6'))['status'], 'the control');
    }

    /**
     * Back to the real host name after a test that played another node.
     *
     * @return void
     */
    protected function tearDown(): void {
        ffprobe_status::use_hostname_for_tests(null);
        parent::tearDown();
    }

    /**
     * A runner for a binary that does not exist.
     *
     * @return ffprobe
     */
    private function missing(): ffprobe {
        return new ffprobe('/nonexistent/ffprobe', 0.5);
    }

    /**
     * A runner of a binary that exists but prints no version: a transient failure.
     *
     * @return ffprobe
     */
    private function failing(): ffprobe {
        return $this->runner(fn() => '');
    }

    /**
     * Play the node "a" of a site, whose configured binary does not exist, with a clock of the test's own.
     *
     * @return \core\clock
     */
    private function node_a(): \core\clock {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        ffprobe_status::purge();
        ffprobe_status::use_hostname_for_tests('a');
        return $clock;
    }

    /**
     * A node without the binary does not take it from the site: another node's "found" keeps the site able to measure,
     * the node itself cannot probe, and a task there fails to be retried rather than end quietly.
     *
     * @return void
     */
    public function test_a_missing_node_does_not_hide_an_available_one(): void {
        $clock = $this->node_a();
        ffprobe_status::record_for_tests('b', ffprobe_status::FOUND, $clock->time(), '6.1');

        $this->assertSame(ffprobe_status::MISSING, ffprobe_status::get($this->missing())['status']);

        $this->assertFalse(ffprobe_status::available_here());
        $this->assertTrue(ffprobe_status::site_has_ffprobe());
        try {
            ffprobe_status::can_run_here();
            $this->fail('a node without the binary went on on a site that has it');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }
    }

    /**
     * Every node missing: the site has none, and a task ends quietly instead of failing.
     *
     * @return void
     */
    public function test_every_node_missing(): void {
        $clock = $this->node_a();
        ffprobe_status::record_for_tests('b', ffprobe_status::MISSING, $clock->time());

        $this->assertFalse(ffprobe_status::site_has_ffprobe());
        $this->assertFalse(ffprobe_status::can_run_here());
        $this->assertSame(ffprobe_status::SITE_NONE, ffprobe_status::site_state());
    }

    /**
     * A node writes only its own entry: a failure on one node leaves another node's "found" in place and the site able to
     * measure; and the control, the site without that other node, cannot.
     *
     * @return void
     */
    public function test_a_transient_failure_on_one_node_does_not_flip_the_site(): void {
        $clock = $this->node_a();
        ffprobe_status::record_for_tests('b', ffprobe_status::FOUND, $clock->time(), '6.1');

        $this->assertSame(ffprobe_status::FAILED, ffprobe_status::get($this->failing())['status']);

        $nodes = ffprobe_status::nodes();
        $this->assertSame(ffprobe_status::FOUND, $nodes['b']['status']);
        $this->assertSame(ffprobe_status::FAILED, $nodes['a']['status']);
        $this->assertTrue(ffprobe_status::site_has_ffprobe());

        ffprobe_status::purge();
        unset_config('ffprobeseen', 'mod_interactivevideo');
        $this->assertFalse(ffprobe_status::site_has_ffprobe(), 'the control: with no other node the failure decides');
    }

    /**
     * Expiry: a missing or failed answer is fresh for ten minutes and then its node detects again; a found one is evidence
     * for the site for a day, and not asked again before then.
     *
     * @return void
     */
    public function test_entries_expire(): void {
        $clock = $this->node_a();
        $detections = 0;
        $counting = $this->runner(function () use (&$detections) {
            $detections++;
            return '';
        });
        ffprobe_status::get($counting);
        $clock->bump(ffprobe_status::TTL);
        ffprobe_status::get($counting);
        $this->assertSame(1, $detections, 'a failed answer is fresh for ten minutes');
        $clock->bump(1);
        ffprobe_status::get($counting);
        $this->assertSame(2, $detections, 'and detected again after');

        $detections = 0;
        $found = $this->runner(function () use (&$detections) {
            $detections++;
            return '6.1';
        });
        ffprobe_status::purge();
        ffprobe_status::get($found);
        $clock->bump(ffprobe_status::REFRESH_AFTER);
        ffprobe_status::get($found);
        $this->assertSame(1, $detections, 'a found answer is not asked again before half the evidence window');
        $clock->bump(1);
        ffprobe_status::get($found);
        $this->assertSame(2, $detections, 'and is renewed after it, well before it lapses');

        // The evidence of another node lapses after a day to the second, when no durable stamp backs it.
        ffprobe_status::purge();
        ffprobe_status::use_hostname_for_tests('c');
        ffprobe_status::record_for_tests('b', ffprobe_status::FOUND, $clock->time(), '6.1');
        unset_config('ffprobeseen', 'mod_interactivevideo');
        $clock->bump(ffprobe_status::SITE_TTL);
        $this->assertTrue(ffprobe_status::site_has_ffprobe(), 'seen a day ago, to the second');
        $clock->bump(1);
        $this->assertFalse(ffprobe_status::site_has_ffprobe(), 'and no longer');
    }

    /**
     * A found answer left a durable stamp, so the site still has ffprobe when its entry lapses unrefreshed or the cache is
     * purged, and a node without the binary retries rather than accepts unmeasured.
     *
     * @return void
     */
    public function test_the_stamp_outlives_the_entry_and_a_purge(): void {
        $clock = $this->node_a();
        ffprobe_status::record_for_tests('b', ffprobe_status::FOUND, $clock->time(), '6.1');

        $clock->bump(ffprobe_status::SITE_TTL + 1);
        $this->assertTrue(ffprobe_status::site_has_ffprobe(), 'the entry lapsed, the stamp did not');
        try {
            ffprobe_status::can_run_here();
            $this->fail('a node without the binary went on');
        } catch (\moodle_exception $e) {
            $this->assertSame('ffprobemissing', $e->errorcode);
        }

        ffprobe_status::record_for_tests('b', ffprobe_status::FOUND, $clock->time(), '6.1');
        \cache::make('mod_interactivevideo', ffprobe_status::CACHE)->purge();
        $this->assertTrue(ffprobe_status::site_has_ffprobe(), 'after a cache purge');
        $this->assertSame(ffprobe_status::SITE_PARTIAL, ffprobe_status::site_state());
    }

    /**
     * A stamp older than seven days, with no found entry, no longer counts: a site with no ffprobe for that long degrades.
     *
     * @return void
     */
    public function test_an_old_stamp_degrades_the_site(): void {
        $clock = $this->node_a();
        set_config('ffprobeseen', $clock->time() - ffprobe_status::SEEN_WINDOW, 'mod_interactivevideo');
        $this->assertFalse(ffprobe_status::site_has_ffprobe(), 'seven days to the second is the end');
        set_config('ffprobeseen', $clock->time() - ffprobe_status::SEEN_WINDOW + 1, 'mod_interactivevideo');
        $this->assertTrue(ffprobe_status::site_has_ffprobe(), 'the control');
    }

    /**
     * The stamp is not rewritten within twelve hours, since a config write invalidates the cache of every node.
     *
     * @return void
     */
    public function test_the_stamp_is_written_at_most_twice_a_day(): void {
        $clock = $this->node_a();
        $first = $clock->time();
        ffprobe_status::record_for_tests('b', ffprobe_status::FOUND, $first, '6.1');
        $this->assertSame($first, (int) get_config('mod_interactivevideo', 'ffprobeseen'));

        $clock->bump(ffprobe_status::SEEN_REWRITE - 1);
        ffprobe_status::purge();
        ffprobe_status::get($this->runner(fn() => '6.1'));
        $this->assertSame($first, (int) get_config('mod_interactivevideo', 'ffprobeseen'), 'not rewritten');

        $clock->bump(1);
        ffprobe_status::purge();
        ffprobe_status::get($this->runner(fn() => '6.1'));
        $this->assertSame($clock->time(), (int) get_config('mod_interactivevideo', 'ffprobeseen'), 'rewritten');
    }

    /**
     * Changing the path forgets the stamp as well as the answers: a new path is new evidence to gather.
     *
     * @return void
     */
    public function test_the_path_callback_clears_the_stamp(): void {
        $clock = $this->node_a();
        ffprobe_status::record_for_tests('b', ffprobe_status::FOUND, $clock->time(), '6.1');
        $this->assertNotEmpty(get_config('mod_interactivevideo', 'ffprobeseen'));

        ffprobe_status::path_changed();

        $this->assertEmpty(get_config('mod_interactivevideo', 'ffprobeseen'));
        $this->assertFalse(ffprobe_status::site_has_ffprobe());
    }

    /**
     * A node that cannot name itself answers from its own detection, and neither records nor reads a shared entry.
     *
     * @return void
     */
    public function test_an_unnamed_node_does_not_record(): void {
        $clock = $this->node_a();
        ffprobe_status::record_for_tests('', ffprobe_status::MISSING, $clock->time());
        ffprobe_status::use_hostname_for_tests('');

        $this->assertSame(ffprobe_status::FOUND, ffprobe_status::get($this->runner(fn() => '6.1'))['status']);

        $record = \cache::make('mod_interactivevideo', ffprobe_status::CACHE)->get(sha1('/nonexistent/ffprobe'));
        $this->assertSame(ffprobe_status::MISSING, $record['']['status'], 'nothing was written under the empty name');
    }

    /**
     * A cold miss takes the record's lock, looks again under it, and detects once: an answer a concurrent request wrote
     * while this one waited is used, and a warm cache takes no lock.
     *
     * @return void
     */
    public function test_a_cold_miss_detects_once_under_the_lock(): void {
        global $CFG;
        $clock = $this->node_a();
        $CFG->lock_factory = '\\mod_interactivevideo\\tests\\fixtures\\racing_lock_factory';
        recording_lock_factory::reset();
        $detections = 0;
        $runner = $this->runner(function () use (&$detections) {
            $detections++;
            return '6.1';
        });

        racing_lock_factory::while_waiting(function () use ($clock) {
            ffprobe_status::record_for_tests('a', ffprobe_status::FOUND, $clock->time(), 'from the holder');
        });
        $this->assertSame('from the holder', ffprobe_status::get($runner)['version']);
        $this->assertSame(0, $detections, 'looked again under the lock');

        ffprobe_status::purge();
        recording_lock_factory::reset();
        $this->assertSame('6.1', ffprobe_status::get($runner)['version']);
        $this->assertSame('6.1', ffprobe_status::get($runner)['version']);
        $this->assertSame(1, $detections);
        $this->assertSame([ffprobe_status::LOCK_TIMEOUT], recording_lock_factory::timeouts_for(sha1('/nonexistent/ffprobe')));
    }

    /**
     * The status check and the settings line: OK when every node seen has the binary, a warning naming the node that lacks
     * it when only some do, and the install advice when none does.
     *
     * @return void
     */
    public function test_the_check_is_ok_partial_or_none(): void {
        $clock = $this->node_a();
        $check = new ffprobe_check();
        ffprobe_status::get($this->runner(fn() => '6.1'));
        ffprobe_status::record_for_tests('b', ffprobe_status::FOUND, $clock->time(), '6.1');
        $result = $check->get_result();
        $this->assertSame(result::OK, $result->get_status());
        $this->assertStringContainsString('b: ffprobe 6.1', $result->get_details());
        $this->assertSame(ffprobe_status::SITE_OK, ffprobe_status::site_state());

        ffprobe_status::record_for_tests('c', ffprobe_status::MISSING, $clock->time());
        $result = $check->get_result();
        $this->assertSame(result::WARNING, $result->get_status());
        $this->assertSame(
            get_string('check_ffprobe_partial', 'mod_interactivevideo', 'c'),
            $result->get_summary()
        );
        $this->assertStringNotContainsString('apt install ffmpeg', $result->get_details());
        $this->assertSame(ffprobe_status::SITE_PARTIAL, ffprobe_status::site_state());

        ffprobe_status::purge();
        unset_config('ffprobeseen', 'mod_interactivevideo');
        ffprobe_status::record_for_tests('c', ffprobe_status::MISSING, $clock->time());
        $result = $check->get_result();
        $this->assertSame(result::WARNING, $result->get_status());
        $this->assertStringContainsString('apt install ffmpeg', $result->get_details());
        $this->assertSame(ffprobe_status::SITE_NONE, ffprobe_status::site_state());
    }

    /**
     * The answer is cached by path until purged: a file put at a missing path is not seen before the purge.
     *
     * @return void
     */
    public function test_the_cache(): void {
        $this->resetAfterTest();
        $path = make_request_directory() . '/ffprobe';
        set_config('pathtoffprobe', $path, 'mod_interactivevideo');
        $this->assertSame(ffprobe_status::MISSING, ffprobe_status::get()['status']);

        file_put_contents($path, 'not a program');
        chmod($path, 0644);
        $this->assertSame(ffprobe_status::MISSING, ffprobe_status::get()['status'], 'cached');
        $this->assertFalse(ffprobe_status::available_here());

        ffprobe_status::purge();
        $this->assertSame(ffprobe_status::NOT_EXECUTABLE, ffprobe_status::get()['status']);

        // Another path is another key: a changed setting is never answered from the old path's entry.
        set_config('pathtoffprobe', make_request_directory() . '/other', 'mod_interactivevideo');
        $this->assertSame(ffprobe_status::MISSING, ffprobe_status::get()['status']);
    }

    /**
     * The status check: a warning with the advice without ffprobe, OK with the path and version when found.
     *
     * @return void
     */
    public function test_the_status_check(): void {
        $this->resetAfterTest();
        $checks = mod_interactivevideo_status_checks();
        $this->assertCount(1, $checks);
        $this->assertInstanceOf(ffprobe_check::class, $checks[0]);

        set_config('pathtoffprobe', '/nonexistent/ffprobe', 'mod_interactivevideo');
        ffprobe_status::purge();
        $result = $checks[0]->get_result();
        $this->assertSame(result::WARNING, $result->get_status());
        $this->assertStringContainsString('/nonexistent/ffprobe', $result->get_summary());
        $this->assertStringContainsString('apt install ffmpeg', $result->get_details());

        ffprobe_status::record_for_tests(ffprobe_status::hostname(), ffprobe_status::FOUND, time(), '6.1');
        $result = $checks[0]->get_result();
        $this->assertSame(result::OK, $result->get_status());
        $this->assertSame(get_string('check_ffprobe_found', 'mod_interactivevideo', (object) [
            'path' => '/nonexistent/ffprobe', 'version' => '6.1',
        ]), $result->get_summary());
    }

    /**
     * Without ffprobe the browser's verdict is informative only: a required failure is shown, does not block, and needs no
     * acknowledgement; the size cap still rejects.
     *
     * @return void
     */
    public function test_the_informative_verdict(): void {
        $block = new verdict([
            'outcome' => verdict::BLOCK,
            'rules' => [
                ['rule' => 'videocodec', 'mode' => rule_set::MODE_REQUIRED, 'passed' => false, 'actual' => 'hevc'],
                ['rule' => 'fps', 'mode' => rule_set::MODE_OFF, 'passed' => false, 'actual' => '60'],
            ],
        ]);
        $informative = $block->informative();
        $this->assertSame([verdict::WARN, verdict::REASON_UNCHECKED], [$informative->outcome, $informative->reason]);
        $this->assertSame([rule_set::MODE_INFORMATIVE, rule_set::MODE_OFF], array_column($informative->rules, 'mode'));
        $this->assertFalse($informative->needs_acknowledgement(false));
        $this->assertFalse($informative->needs_acknowledgement(true), 'the bypass makes no difference');
        $this->assertFalse($informative->rules[0]['passed'], 'the failure is still shown');

        // Control: the same warning without the reason asks for the acknowledgement.
        $this->assertTrue((new verdict(['outcome' => verdict::WARN]))->needs_acknowledgement(false));

        // A failure of a rule that is off does not warn; with every rule met it is a pass.
        $off = new verdict(['outcome' => verdict::PASS, 'rules' => [
            ['rule' => 'fps', 'mode' => rule_set::MODE_OFF, 'passed' => false, 'actual' => '60'],
            ['rule' => 'videocodec', 'mode' => rule_set::MODE_REQUIRED, 'passed' => true, 'actual' => 'h264'],
        ]]);
        $this->assertSame([verdict::PASS, verdict::REASON_UNCHECKED], [$off->informative()->outcome, $off->informative()->reason]);

        $toolarge = new verdict(['outcome' => verdict::REJECT, 'reason' => verdict::REASON_TOO_LARGE]);
        $this->assertSame(verdict::REJECT, $toolarge->informative()->outcome);

        $this->assertSame(verdict::PASS, verdict::unchecked(10, 100, 3)->outcome);
        $this->assertSame([verdict::REJECT, verdict::REASON_TOO_LARGE], [
            verdict::unchecked(101, 100, 3)->outcome, verdict::unchecked(101, 100, 3)->reason,
        ]);
    }
}
