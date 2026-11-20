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

require_once(__DIR__ . '/../../fixtures/pt_br_language.php');

use mod_interactivevideo\form\video_rules_form;
use mod_interactivevideo\tests\fixtures\pt_br_language;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The rule set: its defaults, its revision, and its round trip through the admin form.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(rule_set::class)]
#[CoversClass(video_rules_form::class)]
#[CoversClass(upload_settings::class)]
final class rule_set_test extends \advanced_testcase {
    /**
     * The defaults are the four classes of the standard with every rule off, and apply until a save.
     *
     * @return void
     */
    public function test_defaults_are_the_four_classes_all_off(): void {
        $this->resetAfterTest();
        unset_config(rule_set::CONFIG_NAME, 'mod_interactivevideo');

        $rules = rule_set::load();

        $this->assertSame(0, $rules->revision);
        $this->assertSame(array_fill_keys(rule_set::RULES, rule_set::MODE_OFF), $rules->modes);
        $this->assertSame(
            [
                ['720p30', 720, 1280, 30, 2700],
                ['720p60', 720, 1280, 60, 3700],
                ['1080p30', 1080, 1920, 30, 4700],
                ['1080p60', 1080, 1920, 60, 6200],
            ],
            array_map(
                fn($row) => [$row['name'], $row['maxshortside'], $row['maxlongside'], $row['maxfps'], $row['maxbitrate']],
                $rules->rows
            )
        );
        foreach ($rules->rows as $row) {
            $this->assertSame(['mp4'], $row['containers']);
            $this->assertSame(['h264'], $row['videocodecs']);
            $this->assertSame(['aac-lc'], $row['audiocodecs']);
            $this->assertSame(2, $row['maxaudiochannels']);
            $this->assertSame(['baseline', 'main', 'high'], $row['videoprofiles']);
            $this->assertSame(['420'], $row['chromas']);
            $this->assertSame(8, $row['maxbitdepth']);
            $this->assertTrue($row['indexfirst']);
        }
    }

    /**
     * Every save moves the revision on, also when the object saved was loaded before another save.
     *
     * @return void
     */
    public function test_the_revision_changes_on_every_save(): void {
        $this->resetAfterTest();

        $stale = rule_set::load();
        $first = rule_set::defaults()->save();
        $second = rule_set::load()->save();
        $third = $stale->save();

        $this->assertSame(1, $first->revision);
        $this->assertSame(2, $second->revision);
        $this->assertSame(3, $third->revision);
        $this->assertSame(3, rule_set::load()->revision);
    }

    /**
     * What the form shows, submitted unchanged, saves the same rules; a changed mode and row are kept.
     *
     * Through the real form: mock_submit() and get_data() run its validation and its element types.
     *
     * @return void
     */
    public function test_the_form_round_trip(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $data = rule_set::defaults()->to_form_data();
        $data['mode_bitrate'] = rule_set::MODE_REQUIRED;
        $data['mode_videocodec'] = rule_set::MODE_INFORMATIVE;
        $data['rowname'][4] = 'HEVC 720p';
        $data['rowcontainers'][4] = ['mp4', 'mov'];
        $data['rowvideocodecs'][4] = ['hevc'];
        $data['rowaudiocodecs'][4] = ['aac-lc', 'opus'];
        $data['rowmaxshortside'][4] = '720';
        $data['rowmaxlongside'][4] = '1280';
        $data['rowmaxfps'][4] = '30';
        $data['rowmaxbitrate'][4] = '1800';
        $data['rowmaxaudiochannels'][4] = '2';
        $data['rowvideoprofiles'][4] = ['main', 'high'];
        $data['rowchromas'][4] = ['420'];
        $data['rowmaxbitdepth'][4] = '10';
        $data['rowindexfirst'][4] = 0;
        $data['rowdelete'][4] = 0;
        $data['rowdelete'][1] = 1;
        $data['rowrepeats'] = 5;

        video_rules_form::mock_submit($data);
        $form = new video_rules_form(new \moodle_url('/mod/interactivevideo/videorules.php'), ['repeats' => 5]);
        $submitted = $form->get_data();
        $this->assertNotNull($submitted, json_encode($form->validation((array) $form->get_submitted_data(), [])));

        $saved = rule_set::from_form_data((array) $submitted)->save();
        $loaded = rule_set::load();

        $this->assertSame($saved->to_array(), $loaded->to_array());
        $this->assertSame(rule_set::MODE_REQUIRED, $loaded->modes['bitrate']);
        $this->assertSame(rule_set::MODE_INFORMATIVE, $loaded->modes['videocodec']);
        $this->assertSame(['720p30', '1080p30', '1080p60', 'HEVC 720p'], array_column($loaded->rows, 'name'));
        $hevc = $loaded->rows[3];
        $this->assertSame(['mp4', 'mov'], $hevc['containers']);
        $this->assertSame(['aac-lc', 'opus'], $hevc['audiocodecs']);
        $this->assertSame(1800, $hevc['maxbitrate']);
        $this->assertSame(['main', 'high'], $hevc['videoprofiles']);
        $this->assertSame(10, $hevc['maxbitdepth']);
        $this->assertFalse($hevc['indexfirst']);
        $this->assertSame(rule_set::defaults()->rows[0], $loaded->rows[0]);

        // Shown again and submitted unchanged, the stored rules come back the same.
        $again = rule_set::from_form_data($loaded->to_form_data());
        $this->assertSame($loaded->modes, $again->modes);
        $this->assertSame($loaded->rows, $again->rows);
    }

    /**
     * The form refuses what cannot be saved, each error on its own element.
     *
     * The control is the unchanged defaults, which validate with no error.
     *
     * @return void
     */
    public function test_validation(): void {
        $valid = rule_set::defaults()->to_form_data();
        $this->assertSame([], rule_set::validate_form_data($valid));

        $broken = $valid;
        $broken['mode_bitrate'] = 'sometimes';
        $broken['rowname'][0] = ' ';
        $broken['rowvideocodecs'][1] = [];
        $broken['rowaudiocodecs'][1] = ['flac'];
        $broken['rowmaxbitrate'][2] = '4700.5';
        $broken['rowmaxfps'][2] = '0';
        $broken['rowmaxlongside'][3] = '720';
        $errors = rule_set::validate_form_data($broken);
        $this->assertEqualsCanonicalizing(
            ['mode_bitrate', 'rowname[0]', 'rowvideocodecs[1]', 'rowaudiocodecs[1]', 'rowmaxbitrate[2]', 'rowmaxfps[2]',
                'rowmaxlongside[3]'],
            array_keys($errors)
        );

        $none = $valid;
        $none['rowdelete'] = array_fill(0, 4, 1);
        $this->assertArrayHasKey('rowname[0]', rule_set::validate_form_data($none));

        $this->expectException(\coding_exception::class);
        rule_set::from_form_data($broken);
    }

    /**
     * What is stored is read leniently: a bad mode is off, a bad row is dropped, no row left means the defaults.
     *
     * @return void
     */
    public function test_a_damaged_stored_value_is_read_safely(): void {
        $this->resetAfterTest();
        $good = rule_set::defaults()->rows[0];

        $rules = rule_set::from_array([
            'revision' => 4,
            'modes' => ['bitrate' => 'always', 'container' => rule_set::MODE_REQUIRED, 'unknown' => rule_set::MODE_REQUIRED],
            'rows' => [$good, array_merge($good, ['maxfps' => 0]), array_merge($good, ['videocodecs' => ['xyz']]), 'junk'],
        ]);
        $this->assertSame(4, $rules->revision);
        $this->assertSame(rule_set::MODE_OFF, $rules->modes['bitrate']);
        $this->assertSame(rule_set::MODE_REQUIRED, $rules->modes['container']);
        $this->assertSame(rule_set::RULES, array_keys($rules->modes));
        $this->assertSame([$good], $rules->rows);

        $this->assertSame(rule_set::defaults()->rows, rule_set::from_array(['rows' => []])->rows);

        set_config(rule_set::CONFIG_NAME, '{not json', 'mod_interactivevideo');
        $this->assertSame(rule_set::defaults()->to_array(), rule_set::load()->to_array());
    }

    /**
     * A row stored before the video format rule existed is read with the seeded profiles, chroma and bit depth.
     *
     * The control is a row that carries the fields: its own values are kept, not overwritten by the seeds.
     *
     * @return void
     */
    public function test_an_old_stored_row_gets_the_video_format_defaults(): void {
        $seeded = rule_set::defaults()->rows[0];
        $old = $seeded;
        unset($old['videoprofiles'], $old['chromas'], $old['maxbitdepth']);

        $rules = rule_set::from_array(['modes' => ['videoformat' => rule_set::MODE_REQUIRED], 'rows' => [$old]]);
        $this->assertSame([$seeded], $rules->rows);
        $this->assertSame(rule_set::MODE_REQUIRED, $rules->modes['videoformat']);

        $own = array_merge($seeded, ['videoprofiles' => ['high'], 'chromas' => ['420', '422'], 'maxbitdepth' => 10]);
        $kept = rule_set::from_array(['rows' => [$own]])->rows[0];
        $this->assertSame(['high'], $kept['videoprofiles']);
        $this->assertSame(['420', '422'], $kept['chromas']);
        $this->assertSame(10, $kept['maxbitdepth']);

        // A stored list that is present but empty or outside the vocabulary drops the row, as the other lists do.
        $this->assertSame(
            rule_set::defaults()->rows,
            rule_set::from_array(['rows' => [array_merge($seeded, ['chromas' => ['410']])]])->rows
        );
        $this->assertSame(
            rule_set::defaults()->rows,
            rule_set::from_array(['rows' => [array_merge($seeded, ['maxbitdepth' => 7])]])->rows
        );
    }

    /**
     * The chroma tokens are strings after a save and a reload through the config, not ints.
     *
     * @return void
     */
    public function test_chroma_tokens_stay_strings_through_the_config(): void {
        $this->resetAfterTest();

        $values = rule_set::defaults()->to_array();
        $values['rows'][0]['chromas'] = ['420', '422'];
        rule_set::from_array($values)->save();
        $this->assertNotEmpty(get_config('mod_interactivevideo', rule_set::CONFIG_NAME));

        $loaded = rule_set::load();
        $this->assertSame(['420', '422'], $loaded->rows[0]['chromas']);
        $this->assertSame(['420'], $loaded->rows[1]['chromas']);
        foreach ($loaded->rows as $row) {
            foreach ($row['chromas'] as $token) {
                $this->assertIsString($token);
            }
        }
    }

    /**
     * The form refuses a video format row field that is empty, unknown or out of bounds.
     *
     * @return void
     */
    public function test_validation_of_the_video_format_fields(): void {
        $broken = rule_set::defaults()->to_form_data();
        $broken['rowvideoprofiles'][0] = [];
        $broken['rowchromas'][1] = ['411'];
        $broken['rowmaxbitdepth'][2] = '7';
        $broken['rowmaxbitdepth'][3] = 'ten';

        $this->assertEqualsCanonicalizing(
            ['rowvideoprofiles[0]', 'rowchromas[1]', 'rowmaxbitdepth[2]', 'rowmaxbitdepth[3]'],
            array_keys(rule_set::validate_form_data($broken))
        );
    }

    /**
     * The uploaded-video settings fall back to their defaults when unset or unusable.
     *
     * @return void
     */
    public function test_upload_settings_defaults(): void {
        $this->resetAfterTest();

        $this->assertSame(1073741824, upload_settings::max_bytes());
        $this->assertSame(3, upload_settings::retention_days());
        $this->assertSame('/usr/bin/ffprobe', upload_settings::ffprobe_path());
        $this->assertStringContainsString('choose to upload it as it is', upload_settings::ack_message());

        set_config('videomaxbytes', '-5', 'mod_interactivevideo');
        $this->assertSame(1073741824, upload_settings::max_bytes());
        set_config('videomaxbytes', '5000', 'mod_interactivevideo');
        $this->assertSame(5000, upload_settings::max_bytes());
        set_config('videoackmessage', 'Custom text', 'mod_interactivevideo');
        $this->assertSame('Custom text', upload_settings::ack_message());
    }

    /**
     * An empty acknowledgement setting reads in the user's language; a text the administrator wrote resolves its
     * multilang and is shown as it is.
     *
     * @return void
     */
    public function test_the_acknowledgement_falls_back_in_the_users_language(): void {
        $this->resetAfterTest();
        filter_set_global_state('multilang', TEXTFILTER_ON);
        filter_set_applies_to_strings('multilang', 1);

        set_config('videoackmessage', '', 'mod_interactivevideo');
        $english = upload_settings::ack_message();
        $this->assertSame(get_string('videoackmessage_default', 'mod_interactivevideo'), $english);

        pt_br_language::activate();
        $portuguese = upload_settings::ack_message();
        $this->assertSame(get_string('videoackmessage_default', 'mod_interactivevideo'), $portuguese);
        $this->assertNotSame($english, $portuguese);
        $this->assertStringContainsString('Li os pontos acima', $portuguese);

        set_config(
            'videoackmessage',
            '<span lang="en" class="multilang">English text</span><span lang="pt_br" class="multilang">Texto em português</span>',
            'mod_interactivevideo'
        );
        $this->assertSame('Texto em português', upload_settings::ack_message());
        force_current_language('en');
        $this->assertSame('English text', upload_settings::ack_message());
    }
}
