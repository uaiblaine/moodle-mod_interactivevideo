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

use PHPUnit\Framework\Attributes\CoversNothing;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/messagelib.php');

/**
 * What db/access.php and db/messages.php declare, as core reads them.
 *
 * Both files are read at install and upgrade only, so each test first has core load them again; a site
 * installed before a change would otherwise answer from its old rows.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class capability_definitions_test extends \advanced_testcase {
    /**
     * The report capability carries the personal-data risk: the report lists learners' identities and answers.
     *
     * The control is the edit capability, which carries the XSS risk and not this one.
     * Change that must make it fail: drop RISK_PERSONAL from viewreport in db/access.php.
     *
     * @return void
     */
    public function test_viewreport_carries_the_personal_data_risk(): void {
        $this->resetAfterTest();
        update_capabilities('mod_interactivevideo');

        $viewreport = get_capability_info('mod/interactivevideo:viewreport');
        $this->assertNotEmpty($viewreport->riskbitmask & RISK_PERSONAL);
        $this->assertNotEmpty($viewreport->riskbitmask & RISK_XSS, 'the XSS risk stays');

        $edit = get_capability_info('mod/interactivevideo:edit');
        $this->assertEmpty($edit->riskbitmask & RISK_PERSONAL, 'control: not every capability is flagged');
    }

    /**
     * The upload notification is offered only to users who may add an interactive video somewhere.
     *
     * The teacher holds mod/interactivevideo:addinstance in their course and is offered it; the student is
     * not. Change that must make it fail: drop the capability from the videoupload provider.
     *
     * @return void
     */
    public function test_the_upload_notification_needs_the_upload_capability(): void {
        $this->resetAfterTest();
        message_update_providers('mod_interactivevideo');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $student = $generator->create_and_enrol($course, 'student');

        $this->assertContains('videoupload', $this->provider_names((int) $teacher->id), 'control: the teacher is offered it');
        $this->assertNotContains('videoupload', $this->provider_names((int) $student->id));
    }

    /**
     * The names of this plugin's message providers a user is offered.
     *
     * @param int $userid The user.
     * @return array
     */
    private function provider_names(int $userid): array {
        $names = [];
        foreach (message_get_providers_for_user($userid) as $provider) {
            if ($provider->component === 'mod_interactivevideo') {
                $names[] = $provider->name;
            }
        }
        return $names;
    }
}
