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

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\external_location;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use mod_interactivevideo\local\vdocipher_otp;
use mod_interactivevideo\privacy\provider;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The services outside the site the provider declares, and whose data an export carries.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\privacy\provider::class)]
final class privacy_external_locations_test extends \core_privacy\tests\provider_testcase {
    /**
     * The external locations the provider declares, by name.
     *
     * @return array Name => external_location.
     */
    private function external_locations(): array {
        $locations = [];
        foreach (provider::get_metadata(new collection('mod_interactivevideo'))->get_collection() as $item) {
            if ($item instanceof external_location) {
                $locations[$item->get_name()] = $item;
            }
        }
        return $locations;
    }

    /**
     * Every field and the summary of a declared location have a string.
     *
     * @param external_location $location The location.
     * @return void
     */
    private function assert_strings_exist(external_location $location): void {
        $manager = get_string_manager();
        $this->assertTrue($manager->string_exists($location->get_summary(), 'mod_interactivevideo'), $location->get_summary());
        foreach ($location->get_privacy_fields() as $identifier) {
            $this->assertTrue($manager->string_exists($identifier, 'mod_interactivevideo'), $identifier);
        }
    }

    /**
     * VdoCipher is declared with one field per viewer detail the watermark can carry.
     *
     * The payload check comes first: a statement naming every placeholder really puts each of those
     * details into the request to VdoCipher, so a declaration without them would understate what leaves
     * the site.
     *
     * @return void
     */
    public function test_vdocipher_is_declared_with_every_watermark_placeholder(): void {
        $this->resetAfterTest();
        $viewer = $this->getDataGenerator()->create_user([
            'firstname' => 'Ana',
            'lastname' => 'Lima',
            'email' => 'ana.lima@example.com',
            'username' => 'analima',
        ]);

        $payload = vdocipher_otp::build_payload($viewer, '{name}|{email}|{username}|{id}|{ip}', '192.0.2.7');
        $this->assertSame('Ana Lima|ana.lima@example.com|analima|' . (int) $viewer->id . '|192.0.2.7', $payload['annotate']);

        $locations = $this->external_locations();
        $this->assertArrayHasKey('vdocipher', $locations);
        $this->assertEqualsCanonicalizing(
            ['fullname', 'email', 'username', 'userid', 'ipaddress'],
            array_keys($locations['vdocipher']->get_privacy_fields())
        );
        $this->assert_strings_exist($locations['vdocipher']);
    }

    /**
     * Without a watermark statement nothing about the viewer is sent, which is why every VdoCipher
     * field string says "when the watermark names it".
     *
     * @return void
     */
    public function test_vdocipher_receives_no_viewer_detail_without_a_watermark(): void {
        $this->resetAfterTest();
        $viewer = $this->getDataGenerator()->create_user(['email' => 'ana.lima@example.com']);

        $this->assertSame(['ttl'], array_keys(vdocipher_otp::build_payload($viewer, '', '192.0.2.7')));
        // Control: the same viewer with a statement is sent.
        $this->assertArrayHasKey('annotate', vdocipher_otp::build_payload($viewer, '{email}', '192.0.2.7'));
    }

    /**
     * The licence server of the paid content types is declared with what registration sends.
     *
     * @return void
     */
    public function test_the_licence_server_is_declared(): void {
        $locations = $this->external_locations();
        $this->assertArrayHasKey('licenseserver', $locations);
        $this->assertEqualsCanonicalizing(
            ['sitename', 'email', 'component'],
            array_keys($locations['licenseserver']->get_privacy_fields())
        );
        $this->assert_strings_exist($locations['licenseserver']);
    }

    /**
     * The two script CDNs the player loads in the viewer's browser, and the provider lookups the server
     * makes for a video's metadata, are declared with what each request carries.
     *
     * @return void
     */
    public function test_the_cdns_and_the_metadata_lookups_are_declared(): void {
        $locations = $this->external_locations();
        foreach (['embedly', 'jsdelivr'] as $name) {
            $this->assertArrayHasKey($name, $locations);
            $this->assertEqualsCanonicalizing(['ipaddress', 'useragent'], array_keys($locations[$name]->get_privacy_fields()));
            $this->assert_strings_exist($locations[$name]);
        }
        $this->assertArrayHasKey('oembed', $locations);
        $this->assertSame(['url'], array_keys($locations['oembed']->get_privacy_fields()));
        $this->assert_strings_exist($locations['oembed']);
    }

    /**
     * Give a learner a completion row and a log row in an activity.
     *
     * @param \stdClass $user The learner.
     * @param \stdClass $video The activity, as the generator returns it.
     * @param int $lastviewed The playback position to store.
     * @param string $answer The text of the log row.
     * @return void
     */
    private function give_progress(\stdClass $user, \stdClass $video, int $lastviewed, string $answer): void {
        global $DB;
        $completionid = $DB->insert_record('interactivevideo_completion', (object) [
            'userid' => $user->id,
            'cmid' => $video->id,
            'completeditems' => '[]',
            'completiondetails' => '[]',
            'lastviewed' => $lastviewed,
            'timecreated' => time(),
        ]);
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id,
            'cmid' => $video->id,
            'annotationid' => 0,
            'completionid' => $completionid,
            'char1' => $answer,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * An export run by somebody else (the privacy officer's request, the data request task) carries
     * the subject's rows and only theirs.
     *
     * The export is run as a second learner who holds rows of their own in the same activity, so an
     * export that read the acting user instead of the contextlist's user would hand over the wrong
     * person's data. The control exports the second learner and finds their rows.
     *
     * @return void
     */
    public function test_an_export_run_as_another_user_carries_only_the_subject(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $subject = $generator->create_and_enrol($course, 'student');
        $other = $generator->create_and_enrol($course, 'student');
        $video = $generator->create_module('interactivevideo', ['course' => $course->id]);
        $context = \context_module::instance($video->cmid);
        $this->give_progress($subject, $video, 11, 'the subject answered');
        $this->give_progress($other, $video, 22, 'the other answered');

        $this->setUser($other);
        provider::export_user_data(new approved_contextlist($subject, 'mod_interactivevideo', [$context->id]));
        $writer = writer::with_context($context);

        $completion = $writer->get_data(['completion'])->completion;
        $this->assertCount(1, $completion);
        $this->assertSame((int) $subject->id, (int) $completion[0]->data['userid']);
        $this->assertEquals(11, $completion[0]->data['lastviewed']);
        $log = $writer->get_data(['log'])->log;
        $this->assertCount(1, $log);
        $this->assertSame('the subject answered', $log[0]->data['char1']);
        $this->assertStringNotContainsString('the other answered', json_encode([$completion, $log]));

        // Control: the other learner's rows are there to be exported, by the subject this time.
        writer::reset();
        $this->setUser($subject);
        provider::export_user_data(new approved_contextlist($other, 'mod_interactivevideo', [$context->id]));
        $writer = writer::with_context($context);
        $this->assertSame((int) $other->id, (int) $writer->get_data(['completion'])->completion[0]->data['userid']);
        $this->assertSame('the other answered', $writer->get_data(['log'])->log[0]->data['char1']);
    }

    /**
     * Every player that loads from a service outside the site is covered by a declaration.
     *
     * The players are read from the tree, so a new one has to be named here and in the summary.
     *
     * @return void
     */
    public function test_every_player_is_declared(): void {
        global $CFG;
        $locations = $this->external_locations();
        $this->assertArrayHasKey('videoproviders', $locations);
        $this->assertEqualsCanonicalizing(
            ['ipaddress', 'useragent', 'video'],
            array_keys($locations['videoproviders']->get_privacy_fields())
        );
        $this->assert_strings_exist($locations['videoproviders']);

        $names = ['yt' => 'YouTube'];
        // Helpers, the libraries of the site itself, and the player with a declaration of its own.
        $other = ['checkautoplay', 'dash-lazy', 'embediframe', 'hls-lazy', 'html5video', 'loader', 'oembed', 'poster',
            'watch_beats', 'bunnystream'];
        $summary = strtolower(get_string($locations['videoproviders']->get_summary(), 'mod_interactivevideo'));
        $checked = 0;
        foreach (glob($CFG->dirroot . '/mod/interactivevideo/amd/src/player/*.js') as $file) {
            $player = basename($file, '.js');
            if (in_array($player, $other, true)) {
                continue;
            }
            $this->assertStringContainsString(strtolower($names[$player] ?? $player), $summary);
            $checked++;
        }
        $this->assertGreaterThanOrEqual(19, $checked, 'control: the players were read');
        $this->assertArrayHasKey('bunnystream', $locations, 'control: the player left out has its own declaration');
    }
}
