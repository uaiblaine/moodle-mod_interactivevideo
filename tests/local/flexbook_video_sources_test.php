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

/**
 * A learner of a Flexbook may ask for the lookups the players build from its video pages, and for no other.
 *
 * Flexbook is another plugin and may be absent where this runs, so the one table read here is made for the test then.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\flexbook_video_sources
 * @covers     \mod_interactivevideo\local\metadata_lookup::sources_for
 */
final class flexbook_video_sources_test extends \advanced_testcase {
    /** @var \xmldb_table|null The table made for the test, when Flexbook is not installed. */
    private $table = null;

    /**
     * Give the test a flexbook_items table.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('flexbook_items')) {
            return;
        }
        $this->table = new \xmldb_table('flexbook_items');
        $this->table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $this->table->add_field('annotationid', XMLDB_TYPE_INTEGER, '20', null, XMLDB_NOTNULL, null, '0');
        $this->table->add_field('type', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, 'richtext');
        $this->table->add_field('title', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $this->table->add_field('char1', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $this->table->add_field('content', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $this->table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $dbman->create_temp_table($this->table);
    }

    /**
     * Drop the table made for the test.
     *
     * @return void
     */
    protected function tearDown(): void {
        global $DB;
        if ($this->table) {
            $DB->get_manager()->drop_table($this->table);
            $this->table = null;
        }
        parent::tearDown();
    }

    /**
     * Store a page of a Flexbook.
     *
     * @param int $instanceid The Flexbook's instance id.
     * @param string $type The page's content type.
     * @param string $player The player type.
     * @param string $content The address, or a stored file's.
     * @return void
     */
    private function add_page(int $instanceid, string $type, string $player, string $content): void {
        global $DB;
        $DB->insert_record('flexbook_items', (object) [
            'annotationid' => $instanceid,
            'type' => $type,
            'title' => 'Page',
            'char1' => $player,
            'content' => $content,
        ]);
    }

    /**
     * The lookups come from this Flexbook's linked videos.
     *
     * @return void
     */
    public function test_a_flexbook_lists_its_own_linked_videos(): void {
        $this->add_page(901, 'interactivevideo', 'rumble', 'https://rumble.com/v4abc-title.html');
        $this->add_page(901, 'interactivevideo', 'html5video', '@@PLUGINFILE@@/lecture.mp4');
        $this->add_page(901, 'richtext', 'rumble', 'https://rumble.com/v4txt-title.html');
        $this->add_page(902, 'interactivevideo', 'rumble', 'https://rumble.com/v4oth-title.html');

        $this->assertSame(
            ['https://rumble.com/api/Media/oembed.json?url=https%3A%2F%2Frumble.com%2Fv4abc-title.html'],
            metadata_lookup::expected_for_cm((object) ['modname' => 'flexbook', 'instance' => 901]),
            'not a file, a page of another type or a video of another Flexbook'
        );
        $this->assertSame([], metadata_lookup::expected_for_cm((object) ['modname' => 'flexbook', 'instance' => 903]));
        $this->assertNull(
            metadata_lookup::expected_for_cm((object) ['modname' => 'page', 'instance' => 901]),
            'control: a module nobody lists the videos of'
        );
    }
}
