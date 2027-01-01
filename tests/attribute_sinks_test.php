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

use mod_interactivevideo\local\sink_text;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

/**
 * Tests for the values printed into attributes and CSS, and for the activity card that prints them.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\sink_text
 * @covers     ::interactivevideo_displayinline
 */
final class attribute_sinks_test extends \advanced_testcase {
    /** @var string A name whose quote ends an attribute it is printed raw into. */
    const QUOTE_NAME = 'Lava" onmouseover="alert(1)';

    /** @var string A name format_string() and s() both keep as a numeric entity. */
    const ENTITY_NAME = '&#60;img src=x onerror=alert(1)&#62;';

    /**
     * A plain name is the text a reader sees: entities decoded, tags stripped, quotes kept.
     *
     * @return void
     */
    public function test_plain_name_is_text(): void {
        $this->resetAfterTest();
        $this->assertSame('Rocks & minerals', sink_text::plain_name('Rocks & minerals'));
        $this->assertSame('Rocks & minerals', sink_text::plain_name('Rocks &amp; minerals'));
        $this->assertSame(self::QUOTE_NAME, sink_text::plain_name(self::QUOTE_NAME));
        $this->assertSame('<img src=x onerror=alert(1)>', sink_text::plain_name(self::ENTITY_NAME));
        $this->assertSame('Bold name', sink_text::plain_name('<b>Bold</b> name'));
    }

    /**
     * A CSS url keeps no character that ends a quoted url() or its string.
     *
     * @return void
     */
    public function test_css_url_encodes_what_ends_a_url(): void {
        $this->assertSame(
            'https://example.com/a%281%29.jpg?x=%27y%22%20z%5C%0A',
            sink_text::css_url("https://example.com/a(1).jpg?x='y\" z\\\n")
        );
        // Control: an ordinary URL comes back unchanged.
        $plain = 'https://example.com/pluginfile.php/12/mod_interactivevideo/posterimage/0/poster.jpg?v=2&s=1';
        $this->assertSame($plain, sink_text::css_url($plain));
    }

    /**
     * The two card designs and the two hostile names.
     *
     * @return array Design flag and name.
     */
    public static function card_provider(): array {
        return [
            'default card, quote' => [0, self::QUOTE_NAME],
            'default card, numeric entity' => [0, self::ENTITY_NAME],
            'card only, quote' => [1, self::QUOTE_NAME],
            'card only, numeric entity' => [1, self::ENTITY_NAME],
        ];
    }

    /**
     * The card keeps the activity name inside its attributes and adds no element.
     *
     * The name arrives in the alt text, the data-title the launch reads and the aria-labels; each must
     * hold exactly the plain name, and the poster must be the only image.
     *
     * @param int $cardonly Whether the card-only design is used.
     * @param string $name The activity name.
     * @return void
     * @dataProvider card_provider
     */
    public function test_card_keeps_the_name_inside_its_attributes(int $cardonly, string $name): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_instance([
            'course' => $course->id,
            'name' => $name,
            'displayinline' => 1,
            'cardsize' => 'large',
            'cardonly' => $cardonly,
            'showposterimage' => 1,
            'showname' => 1,
            'launchinpopup' => 1,
        ]);
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);

        $html = interactivevideo_displayinline($cm);

        $plain = sink_text::plain_name($name);
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);

        // No handler attribute anywhere, and no element the name could have opened.
        $this->assertSame(0, $xpath->query('//@*[starts-with(name(), "on")]')->length, $html);
        $this->assertSame(1, $xpath->query('//img')->length, $html);

        $alts = $xpath->query('//img/@alt');
        $this->assertSame(1, $alts->length);
        $this->assertSame($plain, $alts->item(0)->value);

        $titles = $xpath->query('//a[contains(@class, "launch-interactivevideo")]/@data-title');
        $this->assertSame(1, $titles->length, 'control: the launch link is drawn');
        $this->assertSame($plain, $titles->item(0)->value);
        $this->assertSame($plain, $xpath->query('//*[contains(@class, "interactivevideo-card")]/@data-title')->item(0)->value);

        $openlabel = 'Open video: ' . $plain;
        $labels = [];
        foreach ($xpath->query('//@aria-label') as $attribute) {
            $labels[] = $attribute->value;
        }
        $this->assertContains($openlabel, $labels);
    }

    /**
     * The card prints a section name and a subsection it is handed as text, in its label and in its content.
     *
     * The display options are the activity's stored JSON, which a restored backup brings whole; nothing here
     * builds either key, so neither is trusted markup. The control is the tag, drawn with the name as its text.
     *
     * @return void
     */
    public function test_card_prints_the_section_name_as_text(): void {
        global $OUTPUT;
        $this->resetAfterTest();
        $name = self::QUOTE_NAME . '<img src=x onerror=alert(1)>';

        $html = $OUTPUT->render_from_template('mod_interactivevideo/card', [
            'displayoptions' => ['sectionname' => $name, 'sectionid' => 3, 'subsection' => $name],
            'cm' => ['id' => 12, 'uservisible' => false],
        ]);

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);

        $this->assertSame(0, $xpath->query('//@*[starts-with(name(), "on")]')->length, $html);
        $this->assertSame(0, $xpath->query('//img')->length, $html);
        $tags = $xpath->query('//*[contains(@class, "sectionname-tag")]');
        $this->assertSame(1, $tags->length, 'control: the section tag is drawn');
        $this->assertSame('#' . $name, $tags->item(0)->textContent);
        $this->assertSame(
            'Section: ' . $name,
            $tags->item(0)->getAttribute('aria-label')
        );
        $this->assertSame($name, $xpath->query('//*[contains(@class, "subsection-tag")]')->item(0)->textContent);
    }

    /**
     * A section name a course format hands over already formatted reads as the name, not as its entities.
     *
     * @return void
     */
    public function test_the_card_shows_a_formatted_section_name_once_escaped(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_instance([
            'course' => $course->id,
            'name' => 'Lesson',
            'displayinline' => 1,
            'cardsize' => 'large',
        ]);
        $options = json_decode($DB->get_field('interactivevideo', 'displayoptions', ['id' => $instance->id]));
        $options->sectionname = format_string('Health & care');
        $options->sectionid = 1;
        $options->subsection = 'Plain & simple';
        $DB->set_field('interactivevideo', 'displayoptions', json_encode($options), ['id' => $instance->id]);
        rebuild_course_cache($course->id, true);

        $this->assertSame('Health &amp; care', $options->sectionname, 'precondition: core formats the ampersand');
        $html = interactivevideo_displayinline(get_fast_modinfo($course)->get_cm($instance->cmid));

        $this->assertStringContainsString('#Health &amp; care</div>', $html);
        $this->assertStringContainsString('>Plain &amp; simple</div>', $html, 'control: a plain name is escaped once too');
    }

    /**
     * The player dialogue keeps the page title inside its iframe's title attribute.
     *
     * launch.js hands the template document.title, which holds the course's or the activity's name as plain text.
     *
     * Change that must make it fail: print the title with a triple stash again.
     *
     * @return void
     */
    public function test_the_player_dialogue_keeps_the_page_title_inside_its_attribute(): void {
        global $OUTPUT;
        $this->resetAfterTest();
        $html = $OUTPUT->render_from_template('mod_interactivevideo/playermodal', [
            'id' => 12,
            'wwwroot' => 'https://example.com',
            'title' => self::QUOTE_NAME,
        ]);

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $iframes = (new \DOMXPath($doc))->query('//iframe');
        $this->assertSame(1, $iframes->length, 'control: the iframe is drawn');
        $this->assertSame(self::QUOTE_NAME, $iframes->item(0)->getAttribute('title'));
        $this->assertFalse($iframes->item(0)->hasAttribute('onmouseover'));
    }
}
