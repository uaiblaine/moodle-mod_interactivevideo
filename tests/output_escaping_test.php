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

/**
 * Tests the two output-encoding rules nothing else in the pipeline enforces.
 *
 * phpcs, phpdoc, the mustache lint and stylelint never read an interpolation out of a JavaScript
 * file, and no gate renders a template with a hostile value in it. Both defects below therefore
 * shipped with a fully green matrix, and the reportView one is duplicated across every content type,
 * so it is the kind that comes back. Prose has already failed to hold this class of rule in this
 * fleet; a test is what holds it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class output_escaping_test extends \advanced_testcase {
    /**
     * The report cell renderers, and the build file each one is served from.
     *
     * @return array Source path => build path, both relative to the plugin root.
     */
    private function report_renderers(): array {
        return [
            'amd/src/report.js' => 'amd/build/report.min.js',
            'amd/src/type/base.js' => 'amd/build/type/base.min.js',
            'plugins/contentbank/amd/src/util.js' => 'plugins/contentbank/amd/build/util.min.js',
        ];
    }

    /**
     * Every reportView value reaching markup is escaped or sanitised first.
     *
     * reportView is written by the learner's own browser and stored verbatim, then rendered as HTML
     * in a teacher's report — so an unescaped segment is a student-to-teacher escalation. The rule
     * is checked at the interpolation rather than at the value, because the segments land in three
     * different HTML contexts (a single-quoted tooltip title on an element carrying html="true", a
     * double-quoted class attribute, and an element body) and it is the interpolation that decides.
     * A whole value that is a span of markup (local_ivanalytics stores one) goes through
     * sanitiseReportHtml()'s allowlist instead of being escaped; the segments stay escaped.
     *
     * @return void
     */
    public function test_report_view_segments_are_escaped_before_they_reach_markup(): void {
        global $CFG;

        $checked = 0;
        foreach (array_keys($this->report_renderers()) as $relative) {
            $source = file_get_contents($CFG->dirroot . '/mod/interactivevideo/' . $relative);
            $this->assertNotFalse($source, "Could not read {$relative}");

            preg_match_all('/\$\{([^{}]*)\}/', $source, $matches);
            foreach ($matches[1] as $expression) {
                if (!preg_match('/\brdata\b|\breportView\b|\bviewdata\b/', $expression)) {
                    continue;
                }
                $checked++;
                $this->assertMatchesRegularExpression(
                    '/\b(escapeHtml|sanitiseReportHtml)\(/',
                    $expression,
                    "Unescaped reportView interpolation in {$relative}: \${{$expression}}"
                );
            }
        }

        /* Without this the test passes on a tree where every renderer has been deleted, or where a
           refactor renamed the variables it looks for. Eight is what the three files carry today:
           one whole-string body in report.js, three segments plus one whole-string body in base.js,
           and five segments in the content bank renderer, less the two that share an interpolation. */
        $this->assertGreaterThanOrEqual(8, $checked, 'The scan matched too few interpolations to be meaningful');
    }

    /**
     * The escaping or sanitising is in the compiled bundles Moodle actually serves, not only in the source.
     *
     * amd/build is tracked in git and is what a browser loads; a fix left unbuilt is a fix that is
     * not deployed, and nothing else in the pipeline compares the two.
     *
     * @return void
     */
    public function test_the_built_bundles_carry_the_escaping(): void {
        global $CFG;

        foreach ($this->report_renderers() as $source => $build) {
            $compiled = file_get_contents($CFG->dirroot . '/mod/interactivevideo/' . $build);
            $this->assertNotFalse($compiled, "Could not read {$build}");
            $this->assertMatchesRegularExpression(
                '/\b(escapeHtml|sanitiseReportHtml)\b/',
                $compiled,
                "{$build} was not rebuilt after {$source} changed"
            );
        }
    }

    /**
     * The player start screen escapes the poster image into both of its attributes.
     *
     * The value was interpolated with a triple stash into a style attribute and a data attribute. It
     * is only ever a URL, but it has been stored through fields typed PARAM_TEXT and PARAM_RAW and is
     * frequently filled from a provider's oEmbed thumbnail rather than typed, so a quote in it closed
     * the attribute and the rest became markup — no angle bracket required.
     *
     * @return void
     */
    public function test_the_start_screen_escapes_the_poster_image(): void {
        global $OUTPUT;

        $this->resetAfterTest();
        $this->setAdminUser();

        $rendered = $OUTPUT->render_from_template('mod_interactivevideo/player/startscreen', [
            'displayasstartscreen' => false,
            'posterimage' => 'https://example.com/p.png" onmouseover="alert(1)',
            'title' => 'Video',
        ]);

        $this->assertStringNotContainsString('onmouseover="alert(1)"', $rendered);
        $this->assertStringNotContainsString('p.png" onmouseover', $rendered);
        // The control: a legitimate URL still arrives intact, ampersand and all.
        $legitimate = $OUTPUT->render_from_template('mod_interactivevideo/player/startscreen', [
            'displayasstartscreen' => false,
            'posterimage' => 'https://example.com/p.png?a=1&b=2',
            'title' => 'Video',
        ]);
        $this->assertStringContainsString('https://example.com/p.png?a=1&amp;b=2', $legitimate);
    }

    /**
     * The hidden img the player reads its poster back from is escaped too.
     *
     * A source check rather than a render, because this one is echoed by view.php, which is a page
     * script and cannot be invoked from a unit test. It is the stronger of the two sinks: it fires in
     * both template branches, and an injected handler on an img whose src will not load runs with no
     * interaction at all.
     *
     * @return void
     */
    public function test_view_escapes_the_hidden_poster_image(): void {
        global $CFG;

        $view = file_get_contents($CFG->dirroot . '/mod/interactivevideo/view.php');
        $this->assertNotFalse($view);

        $this->assertMatchesRegularExpression(
            '/posterimagehidden[^\n]*src="\' \. s\(\$posterurl\)/',
            $view,
            'view.php must escape the poster URL it echoes into the hidden img'
        );
        $this->assertStringContainsString(
            "clean_param(\$moduleinstance->posterimage ?? '', PARAM_URL)",
            $view,
            'view.php must normalise the poster image to a URL before either sink sees it'
        );
    }
}
