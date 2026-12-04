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

namespace mod_interactivevideo\local;

use mod_interactivevideo\tests\fixtures\racing_lock_factory;
use mod_interactivevideo\tests\fixtures\unavailable_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/recording_lock_factory.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/racing_lock_factory.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/unavailable_lock_factory.php');

/**
 * The signed link to a public-area file: what it binds, when it expires, and the secret behind it.
 *
 * The doors that ask it (the two hosts' pluginfile callbacks) are tested through those callbacks in
 * tests/pluginfile_signed_areas_test.php here and in mod_flexbook; these tests pin the class itself.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(public_link::class)]
final class public_link_test extends \advanced_testcase {
    /** @var int A frozen time twenty minutes into an hour. */
    private const NOW = 1800000000 - (1800000000 % HOURSECS) + 20 * MINSECS;

    /**
     * Reset after every test and freeze the clock.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(self::NOW);
    }

    /**
     * Store a file in the system context under a component, area and item.
     *
     * @param string $component The component.
     * @param string $filearea The area.
     * @param int $itemid The item id.
     * @param string $filename The file name.
     * @return \stored_file
     */
    private function store(
        string $component = 'mod_interactivevideo',
        string $filearea = 'public',
        int $itemid = 7,
        string $filename = 'report.docx'
    ): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_system::instance()->id,
            'component' => $component,
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
        ], 'bytes');
    }

    /**
     * Verify a signed URL's parameters against a file description, each field overridable.
     *
     * @param \moodle_url $url A URL public_link::url() made.
     * @param \stored_file $file The file it was made for.
     * @param array $changes Fields of the description to replace: contextid, component, filearea, itemid, filepath,
     *     filename, expires, signature.
     * @return bool
     */
    private function verifies(\moodle_url $url, \stored_file $file, array $changes = []): bool {
        $fields = $changes + [
            'contextid' => (int) $file->get_contextid(),
            'component' => $file->get_component(),
            'filearea' => $file->get_filearea(),
            'itemid' => (int) $file->get_itemid(),
            'filepath' => $file->get_filepath(),
            'filename' => $file->get_filename(),
            'expires' => (string) $url->get_param(public_link::PARAM_EXPIRES),
            'signature' => (string) $url->get_param(public_link::PARAM_SIGNATURE),
        ];
        return public_link::verify(
            $fields['contextid'],
            $fields['component'],
            $fields['filearea'],
            $fields['itemid'],
            $fields['filepath'],
            $fields['filename'],
            $fields['expires'],
            $fields['signature']
        );
    }

    /**
     * A link opens the file it was made for, and its path is the file's own pluginfile path.
     *
     * The control of every refusal below.
     *
     * @return void
     */
    public function test_a_link_verifies_for_its_own_file(): void {
        $file = $this->store();
        $url = public_link::url($file);

        $this->assertTrue($this->verifies($url, $file));
        $plain = \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            'mod_interactivevideo',
            'public',
            7,
            '/',
            'report.docx'
        );
        $this->assertSame($plain->out_omit_querystring(), $url->out_omit_querystring(), 'the path ends in the file name');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $url->get_param(public_link::PARAM_SIGNATURE));
    }

    /**
     * Every field the MAC covers, changed one at a time.
     *
     * @return array
     */
    public static function tampered_fields(): array {
        return [
            'another context' => ['contextid', 'other'],
            'another host' => ['component', 'mod_flexbook'],
            'another area' => ['filearea', 'content'],
            'another item' => ['itemid', 8],
            'another folder' => ['filepath', '/sub/'],
            'another name' => ['filename', 'other.docx'],
            'a name that shifts a boundary' => ['filename', '/report.docx'],
            'a later expiry' => ['expires', 'later'],
        ];
    }

    /**
     * A link made for one file does not open another, whichever field differs.
     *
     * The flexbook case is the one that keeps an interactive video's link from opening a flexbook file with the same
     * context, item and name.
     *
     * @param string $field The field changed.
     * @param mixed $value The new value, or a marker resolved here.
     * @return void
     */
    #[DataProvider('tampered_fields')]
    public function test_a_link_does_not_open_another_file(string $field, $value): void {
        $file = $this->store();
        $url = public_link::url($file);
        $this->assertTrue($this->verifies($url, $file), 'control');

        if ($value === 'other') {
            $value = (int) \context_course::instance(SITEID)->id;
        } else if ($value === 'later') {
            $value = (string) ((int) $url->get_param(public_link::PARAM_EXPIRES) + HOURSECS);
        }
        $this->assertFalse($this->verifies($url, $file, [$field => $value]));
    }

    /**
     * The expiry is the end of the next whole hour, so a link repeats within an hour and lives one to two hours.
     *
     * @return void
     */
    public function test_the_expiry_is_the_end_of_the_next_whole_hour(): void {
        $file = $this->store();
        $hourstart = self::NOW - (self::NOW % HOURSECS);

        $first = public_link::url($file);
        $this->assertSame($hourstart + 2 * HOURSECS, (int) $first->get_param(public_link::PARAM_EXPIRES));

        \core\di::get(\core\clock::class)->set_to($hourstart + HOURSECS - 1);
        $this->assertSame($first->out(false), public_link::url($file)->out(false), 'the same URL within the hour');

        \core\di::get(\core\clock::class)->set_to($hourstart + HOURSECS);
        $next = public_link::url($file);
        $this->assertSame($hourstart + 3 * HOURSECS, (int) $next->get_param(public_link::PARAM_EXPIRES), 'the next hour');
    }

    /**
     * A link opens up to the second before its expiry and not from it on.
     *
     * @return void
     */
    public function test_an_expired_link_is_refused(): void {
        $file = $this->store();
        $url = public_link::url($file);
        $expires = (int) $url->get_param(public_link::PARAM_EXPIRES);

        \core\di::get(\core\clock::class)->set_to($expires - 1);
        $this->assertTrue($this->verifies($url, $file), 'control: the last second');

        \core\di::get(\core\clock::class)->set_to($expires);
        $this->assertFalse($this->verifies($url, $file));
    }

    /**
     * A link whose expiry lies further ahead than any link the site issues now is refused, signed or not.
     *
     * Made at a later time with the site's own secret, then presented earlier: its MAC is right.
     *
     * @return void
     */
    public function test_an_expiry_beyond_the_window_is_refused(): void {
        $file = $this->store();
        \core\di::get(\core\clock::class)->set_to(self::NOW + 2 * HOURSECS);
        $url = public_link::url($file);
        $this->assertTrue($this->verifies($url, $file), 'control: valid when it was made');

        \core\di::get(\core\clock::class)->set_to(self::NOW);
        $this->assertFalse($this->verifies($url, $file));
    }

    /**
     * Values that are not of the shape url() writes.
     *
     * @return array
     */
    public static function malformed_values(): array {
        $mac = str_repeat('a', 64);
        return [
            'empty expiry' => ['', $mac],
            'empty signature' => ['valid', ''],
            'both empty' => ['', ''],
            'text expiry' => ['soon', $mac],
            'zero expiry' => ['0', $mac],
            'negative expiry' => ['-1', $mac],
            'expiry with a newline' => ["valid\n", $mac],
            'short signature' => ['valid', substr($mac, 1)],
            'uppercase signature' => ['valid', 'UPPER'],
            'signature with a newline' => ['valid', $mac . "\n"],
        ];
    }

    /**
     * A malformed expiry or signature is refused; the right expiry and MAC stay valid beside it.
     *
     * @param string $expires The expiry, 'valid' for the link's own.
     * @param string $signature The signature, 'UPPER' for the link's own in capitals.
     * @return void
     */
    #[DataProvider('malformed_values')]
    public function test_a_malformed_value_is_refused(string $expires, string $signature): void {
        $file = $this->store();
        $url = public_link::url($file);
        $this->assertTrue($this->verifies($url, $file), 'control');

        $own = (string) $url->get_param(public_link::PARAM_EXPIRES);
        $expires = str_replace('valid', $own, $expires);
        if ($signature === 'UPPER') {
            $signature = strtoupper((string) $url->get_param(public_link::PARAM_SIGNATURE));
        }
        $this->assertFalse($this->verifies($url, $file, ['expires' => $expires, 'signature' => $signature]));
    }

    /**
     * Without a secret nothing verifies, and verifying does not create one.
     *
     * @return void
     */
    public function test_a_site_without_a_secret_verifies_nothing_and_makes_none(): void {
        $file = $this->store();
        $url = public_link::url($file);
        $this->assertTrue($this->verifies($url, $file), 'control: with the secret it was made under');

        unset_config(public_link::SECRET_CONFIG, 'mod_interactivevideo');
        $this->assertFalse($this->verifies($url, $file));
        $this->assertFalse(get_config('mod_interactivevideo', public_link::SECRET_CONFIG));
    }

    /**
     * The secret is created on first use and then kept: links handed out earlier keep verifying.
     *
     * @return void
     */
    public function test_the_secret_is_created_once(): void {
        unset_config(public_link::SECRET_CONFIG, 'mod_interactivevideo');
        $file = $this->store();

        $url = public_link::url($file);
        $secret = get_config('mod_interactivevideo', public_link::SECRET_CONFIG);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);

        $this->assertSame($secret, public_link::ensure_secret());
        public_link::url($this->store('mod_flexbook'));
        $this->assertSame($secret, get_config('mod_interactivevideo', public_link::SECRET_CONFIG));
        $this->assertTrue($this->verifies($url, $file));
    }

    /**
     * A secret another request wrote while this one waited for the lock is the one kept.
     *
     * @return void
     */
    public function test_a_secret_written_while_waiting_for_the_lock_is_kept(): void {
        global $CFG;
        unset_config(public_link::SECRET_CONFIG, 'mod_interactivevideo');
        $theirs = str_repeat('b', 64);
        $CFG->lock_factory = '\\' . racing_lock_factory::class;
        racing_lock_factory::reset();
        racing_lock_factory::while_waiting(function () use ($theirs) {
            set_config(public_link::SECRET_CONFIG, $theirs, 'mod_interactivevideo');
        });
        try {
            $this->assertSame($theirs, public_link::ensure_secret());
        } finally {
            racing_lock_factory::while_waiting(null);
        }

        $this->assertSame($theirs, get_config('mod_interactivevideo', public_link::SECRET_CONFIG));
        $this->assertCount(1, racing_lock_factory::requests(), 'the secret was made under the lock');
    }

    /**
     * When the lock cannot be taken, no link is made and no secret written.
     *
     * @return void
     */
    public function test_a_busy_lock_makes_no_link_and_writes_no_secret(): void {
        global $CFG;
        unset_config(public_link::SECRET_CONFIG, 'mod_interactivevideo');
        $file = $this->store();
        $CFG->lock_factory = '\\' . unavailable_lock_factory::class;

        try {
            public_link::url($file);
            $this->fail('A link was made without the lock.');
        } catch (\moodle_exception $e) {
            $this->assertSame('publiclinkbusy', $e->errorcode);
        }
        $this->assertFalse(get_config('mod_interactivevideo', public_link::SECRET_CONFIG));
    }

    /**
     * Only a file of the two hosts' public areas is signed.
     *
     * @return void
     */
    public function test_only_a_public_area_file_of_a_host_is_signed(): void {
        $this->assertInstanceOf(\moodle_url::class, public_link::url($this->store('mod_flexbook')), 'control: flexbook');

        foreach ([['mod_interactivevideo', 'content'], ['mod_page', 'public']] as [$component, $area]) {
            try {
                public_link::url($this->store($component, $area));
                $this->fail("A file of {$component}/{$area} was signed.");
            } catch (\coding_exception $e) {
                $this->assertStringContainsString('public area', $e->getMessage());
            }
        }
    }
}
