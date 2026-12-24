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

use mod_interactivevideo\local\contenttype_activation;
use mod_interactivevideo\local\registration_client;
use mod_interactivevideo\task\confirm_activation;
use mod_interactivevideo\tests\fixtures\contended_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');
require_once(__DIR__ . '/fixtures/contended_lock_factory.php');

/**
 * A paid content type's activation changes one request at a time, and each change starts from what is stored now.
 *
 * The other request is what contended_lock_factory runs just before it grants the lock. It writes the database as another
 * process does, past the settings this one has already read. The license server's answers come from core's
 * \curl::mock_response(): what is left of them says whether it was asked.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(contenttype_activation::class)]
#[CoversClass(admin_setting_ivpurchaseemail::class)]
#[CoversClass(confirm_activation::class)]
final class activation_lock_test extends \advanced_testcase {
    /** @var string A component name that no installed plugin uses. */
    private const FAKE = 'local_ivtestpaid';

    /** @var string The purchase email the site stores. */
    private const EMAIL = 'buyer@example.com';

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->lock_factory = '\\' . contended_lock_factory::class;
        contended_lock_factory::$busy = [];
        contended_lock_factory::$holders = [];
        contended_lock_factory::$releasing = null;
        \cache::make('mod_interactivevideo', 'iv_activation')->purge();
        set_config('purchaseemail', self::EMAIL, self::FAKE);
        // Read as the page that renders the settings reads them, before anything waits.
        $this->assertSame(self::EMAIL, get_config(self::FAKE, 'purchaseemail'));
    }

    #[\Override]
    protected function tearDown(): void {
        contended_lock_factory::$busy = [];
        contended_lock_factory::$holders = [];
        contended_lock_factory::$releasing = null;
        $this->unused_answers(true);
        parent::tearDown();
    }

    /**
     * How many of the license server's prepared answers nobody asked for.
     *
     * @param bool $clear Whether to forget them.
     * @return int
     */
    private function unused_answers(bool $clear = false): int {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $curl = new \ReflectionClass(\curl::class);
        $count = count($curl->getStaticPropertyValue('mockresponses'));
        if ($clear) {
            $curl->setStaticPropertyValue('mockresponses', []);
        }
        return $count;
    }

    /**
     * Prepare the license server's next answer.
     *
     * @param array $answer The answer.
     * @return void
     */
    private function server_answers(array $answer): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        \curl::mock_response(json_encode($answer));
    }

    /**
     * The hash the license server gives an email.
     *
     * @param string $email The email.
     * @return string
     */
    private static function hash(string $email = self::EMAIL): string {
        return registration_client::build_activation_hashkey(self::FAKE, $email);
    }

    /**
     * Write a setting as another process does: this one keeps what it has read.
     *
     * @param string $name The setting.
     * @param string|null $value The value, or null to remove it.
     * @return void
     */
    private static function another_process_writes(string $name, ?string $value): void {
        global $DB;
        $key = ['plugin' => self::FAKE, 'name' => $name];
        $DB->delete_records('config_plugins', $key);
        if ($value !== null) {
            $DB->insert_record('config_plugins', (object) ($key + ['value' => $value]));
        }
    }

    /**
     * A setting as the database holds it.
     *
     * @param string $name The setting.
     * @return string|null Null when there is none.
     */
    private static function stored(string $name): ?string {
        global $DB;
        $value = $DB->get_field('config_plugins', 'value', ['plugin' => self::FAKE, 'name' => $name]);
        return $value === false ? null : (string) $value;
    }

    /**
     * Record what the database holds of a setting each time the activation's lock is given back.
     *
     * @param string $name The setting.
     * @return \ArrayObject The values, in order.
     */
    private static function at_each_release(string $name): \ArrayObject {
        $seen = new \ArrayObject();
        contended_lock_factory::$releasing = static fn() => $seen->append(self::stored($name));
        return $seen;
    }

    /**
     * The setting an administrator types the purchase email in.
     *
     * @return admin_setting_ivpurchaseemail
     */
    private static function setting(): admin_setting_ivpurchaseemail {
        return new admin_setting_ivpurchaseemail(self::FAKE . '/purchaseemail', self::FAKE);
    }

    /**
     * A repair that waited while an administrator removed the email registers nothing; with the email kept, it does.
     *
     * @return void
     */
    public function test_an_activation_removed_meanwhile_is_not_repaired(): void {
        $this->server_answers(['status' => 'ok', 'hashkey' => self::hash()]);
        contended_lock_factory::$holders[self::FAKE] = static fn() => self::another_process_writes('purchaseemail', '');

        $this->assertFalse(contenttype_activation::ensure_activation(self::FAKE)['active']);
        $this->assertNull(self::stored(contenttype_activation::CONFIG_HASHKEY));
        $this->assertSame(1, $this->unused_answers(), 'the license server was asked about an email nobody stores');

        set_config('purchaseemail', self::EMAIL, self::FAKE);
        $status = contenttype_activation::ensure_activation(self::FAKE);
        $this->assertTrue($status['active'], 'control');
        $this->assertTrue($status['repaired'], 'control');
        $this->assertSame(self::hash(), self::stored(contenttype_activation::CONFIG_HASHKEY), 'control');
        $this->assertSame(0, $this->unused_answers(), 'control');
    }

    /**
     * Of two repairs of one activation the second finds it repaired and asks the license server nothing.
     *
     * @return void
     */
    public function test_a_repair_another_request_made_is_not_made_again(): void {
        $this->server_answers(['status' => 'ok', 'hashkey' => self::hash()]);
        contended_lock_factory::$holders[self::FAKE] = static function (): void {
            self::another_process_writes(contenttype_activation::CONFIG_HASHKEY, self::hash());
            \cache::make('mod_interactivevideo', 'iv_activation')->set(self::FAKE, (object) [
                'component' => self::FAKE,
                'hashkey' => self::hash(),
                'email' => self::EMAIL,
                'active' => true,
                'timemodified' => time(),
            ]);
        };

        $status = contenttype_activation::ensure_activation(self::FAKE);
        $this->assertTrue($status['active']);
        $this->assertFalse($status['repaired']);
        $this->assertSame(1, $this->unused_answers(), 'the site was registered twice');
    }

    /**
     * An administrator who removes the email gives back the activation a repair stored while they waited.
     *
     * @return void
     */
    public function test_removing_the_email_gives_back_what_a_repair_has_just_stored(): void {
        $this->server_answers(['status' => 'ok']);
        contended_lock_factory::$holders[self::FAKE] = static fn() => self::another_process_writes(
            contenttype_activation::CONFIG_HASHKEY,
            self::hash()
        );

        $this->assertSame('', self::setting()->write_setting(''));
        $this->assertNull(self::stored(contenttype_activation::CONFIG_HASHKEY));
        $this->assertSame('', self::stored('purchaseemail'));
        $this->assertSame(0, $this->unused_answers(), 'the license server still counts this site');
    }

    /**
     * The email is saved under the lock its activation changed under: whoever takes it next reads both.
     *
     * @return void
     */
    public function test_the_email_is_saved_before_the_lock_is_given_back(): void {
        $this->server_answers(['status' => 'ok', 'hashkey' => self::hash('other@example.com')]);
        contended_lock_factory::reset();
        $emails = self::at_each_release('purchaseemail');

        $this->assertSame('', self::setting()->write_setting('other@example.com'));
        $this->assertSame(['other@example.com'], $emails->getArrayCopy());
        $this->assertSame(self::hash('other@example.com'), self::stored(contenttype_activation::CONFIG_HASHKEY));
        $this->assertSame([15], contended_lock_factory::timeouts_for(self::FAKE));

        $this->server_answers(['status' => 'ok']);
        $this->assertSame('', self::setting()->write_setting(''));
        $this->assertSame(['other@example.com', ''], $emails->getArrayCopy());
    }

    /**
     * A repair that waited while another one failed does not ask the license server again; once the failure is old, it does.
     *
     * @return void
     */
    public function test_a_repair_that_failed_meanwhile_is_not_tried_again(): void {
        $this->server_answers(['status' => 'ok', 'hashkey' => self::hash()]);
        $cache = \cache::make('mod_interactivevideo', 'iv_activation');
        contended_lock_factory::$holders[self::FAKE] = static fn() => $cache->set('ivlicenseupstreamdown', time() + 900);
        $this->assertFalse(contenttype_activation::ensure_activation(self::FAKE)['active']);
        $this->assertSame(1, $this->unused_answers());

        $cache->set('ivlicenseupstreamdown', time() - 1);
        $this->assertTrue(contenttype_activation::ensure_activation(self::FAKE)['repaired'], 'control');
    }

    /**
     * While another request holds the activation nothing is asked, stored or removed, and the administrator is told.
     *
     * @return void
     */
    public function test_a_change_under_way_is_left_alone(): void {
        set_config(contenttype_activation::CONFIG_HASHKEY, self::hash(), self::FAKE);
        $this->server_answers(['status' => 'ok', 'hashkey' => self::hash()]);
        contended_lock_factory::$busy = [self::FAKE];

        $busy = get_string('activationerror_busy', 'mod_interactivevideo');
        $this->assertSame($busy, self::setting()->write_setting(''));
        $this->assertSame($busy, self::setting()->write_setting('other@example.com'));
        $this->assertSame('busy', contenttype_activation::activate(self::FAKE, self::EMAIL)['errorcode']);
        $this->assertSame('busy', contenttype_activation::deactivate(self::FAKE)['errorcode']);
        $this->assertSame('busy', contenttype_activation::reregister(self::FAKE)['errorcode']);
        $this->assertFalse(contenttype_activation::ensure_activation(self::FAKE)['repaired']);
        $this->assertStringContainsString('is being changed', $this->confirm());
        $this->assertSame(self::EMAIL, self::stored('purchaseemail'));
        $this->assertSame(self::hash(), self::stored(contenttype_activation::CONFIG_HASHKEY));
        $this->assertSame(1, $this->unused_answers());

        contended_lock_factory::$busy = [];
        $this->assertStringContainsString('confirmed activation', $this->confirm(), 'control');
        $this->assertSame(0, $this->unused_answers(), 'control');
    }

    /**
     * The background confirmation asks about the email stored when its turn came, and holds the lock until a refusal is
     * acted on.
     *
     * @return void
     */
    public function test_the_confirmation_is_about_the_email_stored_now(): void {
        set_config(contenttype_activation::CONFIG_HASHKEY, self::hash(), self::FAKE);
        $this->server_answers(['status' => 'ok', 'hashkey' => self::hash('other@example.com')]);
        contended_lock_factory::$holders[self::FAKE] = static fn() => self::another_process_writes(
            'purchaseemail',
            'other@example.com'
        );
        $this->confirm();
        $cached = \cache::make('mod_interactivevideo', 'iv_activation')->get(self::FAKE);
        $this->assertSame('other@example.com', $cached->email);

        $hashes = self::at_each_release(contenttype_activation::CONFIG_HASHKEY);
        $this->server_answers(['status' => 'error', 'error' => 'purchase_refunded']);
        $this->assertStringContainsString('revoked locally', $this->confirm());
        $this->assertSame([null], $hashes->getArrayCopy(), 'the refusal is acted on under the lock it was asked under');
    }

    /**
     * Run the background confirmation, as cron does.
     *
     * @return string What it printed.
     */
    private function confirm(): string {
        $task = new confirm_activation();
        $task->set_custom_data(['component' => self::FAKE]);
        ob_start();
        $task->execute();
        return (string) ob_get_clean();
    }
}
