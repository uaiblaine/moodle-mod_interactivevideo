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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the player, the editor and the report offer to a keyboard, a screen reader and a finger.
 *
 * The templates are rendered and read as a browser would. The scripts and the style sheet are scanned, each scan scoped to
 * its construct; how the scripts behave is tested in js/esm/tests (player, report and upload_panel_a11y).
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class interface_access_test extends \advanced_testcase {
    /**
     * A file of the plugin.
     *
     * @param string $path Path relative to the plugin root.
     * @return string
     */
    private function source(string $path): string {
        $source = file_get_contents(dirname(__DIR__) . '/' . $path);
        $this->assertNotEmpty($source, $path);
        return $source;
    }

    /**
     * A rendered template, to be asked with XPath.
     *
     * @param string $name The template without the component.
     * @param array $context Its context.
     * @return \DOMXPath
     */
    private function render(string $name, array $context = []): \DOMXPath {
        global $OUTPUT;
        $document = new \DOMDocument();
        $html = $OUTPUT->render_from_template('mod_interactivevideo/' . $name, $context + ['bs' => '-bs']);
        @$document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        return new \DOMXPath($document);
    }

    /**
     * The accessible name an element gets from its attributes or its content.
     *
     * @param \DOMElement $element The element.
     * @return string
     */
    private function name_of(\DOMElement $element): string {
        return trim($element->getAttribute('aria-label') ?: $element->textContent ?: $element->getAttribute('title'));
    }

    /**
     * No template dresses an element the keyboard does not reach as a button.
     *
     * @return void
     */
    public function test_no_template_has_a_button_the_keyboard_misses(): void {
        $scan = function (string $markup): array {
            $found = [];
            preg_match_all('/<(?!button\b|input\b)([a-z]+)\b((?:[^>{]|\{\{.*?\}\})*)>/s', $markup, $tags, PREG_SET_ORDER);
            foreach ($tags as [, $tag, $attributes]) {
                if (preg_match('/\btype="button"/', $attributes)) {
                    $found[] = $tag . ' type';
                } else if (
                    preg_match('/\brole="button"/', $attributes) && !preg_match('/\btabindex="0"/', $attributes)
                        && !($tag === 'a' && preg_match('/\bhref=/', $attributes))
                ) {
                    $found[] = $tag . ' role';
                }
            }
            return $found;
        };
        $this->assertSame(['span role', 'span type'], $scan('<span role="button" title="x"></span><span type="button">'));
        $this->assertSame([], $scan('<button type="button"></button><a role="button" tabindex="0"></a>'));

        $read = 0;
        $root = dirname(__DIR__) . '/templates';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if ($file->getExtension() === 'mustache') {
                $read++;
                $markup = preg_replace('/\{\{!.*?\}\}/s', '', file_get_contents($file->getPathname()));
                $this->assertSame([], $scan($markup), $file->getFilename());
            }
        }
        $this->assertGreaterThan(30, $read);
    }

    /**
     * The menus of the control bar open from a button that says whether its menu is open.
     *
     * @return void
     */
    public function test_the_menus_open_from_a_named_button(): void {
        foreach (['player/speedmenu', 'player/qualitymenu', 'captionmenu'] as $template) {
            $toggles = $this->render($template)->query('//*[@data-bs-toggle="dropdown"]');
            $this->assertSame(1, $toggles->length, $template);
            $this->assertSame('button', $toggles[0]->nodeName, $template);
            $this->assertSame('false', $toggles[0]->getAttribute('aria-expanded'), $template);
            $this->assertNotSame('', $this->name_of($toggles[0]), $template);
        }
        $current = $this->render('player/speedmenu')->query('//*[@aria-current="true"]');
        $this->assertSame(1, $current->length);
        $this->assertSame('1', trim($current[0]->textContent));
    }

    /**
     * The completion button is named by its text, which script changes, and by nothing that would stay behind.
     *
     * @return void
     */
    public function test_the_completion_button_is_named_by_its_text(): void {
        foreach ([[true, 'completionmarkincomplete'], [false, 'completionmarkcomplete']] as [$completed, $string]) {
            $button = $this->render('player/completionbutton', ['id' => 1, 'iscompleted' => $completed])
                ->query('//button[@id="completiontoggle"]')[0];
            $this->assertFalse($button->hasAttribute('aria-label'));
            $this->assertFalse($button->hasAttribute('aria-pressed'));
            $this->assertSame(get_string($string, 'mod_interactivevideo'), $this->name_of($button));
        }
        // Text hidden with display: none names nothing, so the two rules that hide it clip it instead.
        $css = $this->source('styles.css');
        foreach (['\.iv-toggle-text', '#completiontoggle span'] as $selector) {
            $this->assertGreaterThan(0, preg_match_all('/' . $selector . '\s*\{([^}]*)\}/', $css, $rules), $selector);
            foreach ($rules[1] as $rule) {
                $this->assertStringContainsString('clip-path: inset(50%)', $rule, $selector);
                $this->assertStringNotContainsString('display', $rule, $selector);
            }
        }
    }

    /**
     * The chapter button says whether its panel is open, and the closed panel is out of the tab order.
     *
     * @return void
     */
    public function test_the_chapter_panel_is_announced_and_leaves_the_tab_order(): void {
        $button = $this->render('player/controls', ['displayoptions' => []])->query('//*[@id="chapterbutton"]')[0];
        $this->assertSame('false', $button->getAttribute('aria-expanded'));
        $this->assertMatchesRegularExpression(
            '/:not\(\.chapter-open\) #chapter-container-left \{[^}]*visibility: hidden;/',
            $this->source('styles.css')
        );
        foreach (['main', 'fbmain'] as $module) {
            $source = $this->source("plugins/chapter/amd/src/{$module}.js");
            $this->assertStringContainsString('<button type="button" class="iv-plain-button chapter-toggle', $source, $module);
            $this->assertStringContainsString('class="iv-plain-button text-truncate chapter-title"', $source, $module);
            $this->assertStringContainsString("attr('aria-expanded', ", $source, $module);
        }
    }

    /**
     * Every type of the editor's list is chosen with a button, the row's own click untouched.
     *
     * @return void
     */
    public function test_the_editor_offers_each_type_as_a_button(): void {
        $page = $this->render('editor/addcontenttype', ['contenttype' => [[
            'name' => 'richtext', 'title' => 'Rich text', 'icon' => 'bi', 'hascompletion' => true,
            'tutorial' => 'https://example.com', 'description' => 'Text <a href="https://example.com">more</a>',
        ]]]);
        $this->assertSame(1, $page->query('//*[@data-type="richtext"][contains(@class, "dropdown-item")]')->length);
        $button = $page->query('//*[@data-type="richtext"]//button[@type="button"][contains(@class, "contenttype-title")]');
        $this->assertSame(1, $button->length);
        $this->assertSame('Rich text', $this->name_of($button[0]));
        $this->assertSame(0, $page->query('//button//a')->length, 'a link inside a button cannot be used');
    }

    /**
     * Every box and title of the report's header has a name, and the titles are in the tab order.
     *
     * @return void
     */
    public function test_the_report_header_is_named_and_reachable(): void {
        $page = $this->render('reporttable', [
            'completionfilter' => true, 'completionpercentage' => 80, 'showoutcomes' => true, 'outcomesjson' => '[]',
            'items' => [['id' => 11, 'type' => 'richtext', 'title' => 'Quiz "one"', 'typetitle' => 'Rich text', 'icon' => 'bi']],
        ]);
        $boxes = $page->query('//th//input[@type="checkbox"]');
        $this->assertSame(9, $boxes->length);
        $names = [];
        foreach ($boxes as $box) {
            $label = $page->query('ancestor::label', $box);
            $names[] = $label->length ? trim($label[0]->textContent) : $box->getAttribute('aria-label');
        }
        $this->assertNotContains('', $names);
        $this->assertCount(9, array_unique($names));
        $this->assertContains(get_string('completed', 'mod_interactivevideo') . ': Quiz "one"', $names);
        $this->assertSame(1, $page->query('//*[@id="item-11"]')->length);
        $title = $page->query('//th[@id="item-11"]//a')[0];
        $this->assertSame('button', $title->getAttribute('role'));
        $this->assertSame('0', $title->getAttribute('tabindex'));
    }

    /**
     * Whoever replaces the header a core dialog is named by names the dialog again.
     *
     * @return void
     */
    public function test_a_replaced_dialog_header_leaves_a_named_dialog(): void {
        $dialogs = [
            'amd/src/displaycontent.js' => 'modal-title-${annotation.id}' . "\x60);",
            'amd/src/report.js' => "root.attr('aria-labelledby', \x60modal-title-" . '${theAnnotation.id}',
            'amd/src/launch.js' => "root.removeAttr('aria-labelledby').attr('aria-label', name || title)",
            'amd/src/editannotation.js' => "root.attr('aria-labelledby', 'contentmodal-heading')",
            'amd/src/contenttypes_settings.js' => "root.attr('aria-labelledby', 'iv-enablecontenttypes-title')",
        ];
        $replacing = [];
        foreach (glob(dirname(__DIR__) . '/amd/src/*.js') as $file) {
            $source = file_get_contents($file);
            if (
                preg_match("/\.find\('(#message|\.modal-dialog \.modal-content)'\)\.html\((?!data)/", $source)
                    || preg_match("/\.find\('\.modal-header'\)[^;]*\.empty\(\)/s", $source)
            ) {
                $replacing[] = 'amd/src/' . basename($file);
            }
        }
        sort($replacing);
        $known = array_keys($dialogs);
        sort($known);
        $this->assertSame($known, $replacing);
        foreach ($dialogs as $path => $naming) {
            $this->assertStringContainsString($naming, $this->source($path), $path);
        }
    }

    /**
     * The controls that hide themselves come back for the keyboard as they do for the mouse.
     *
     * @return void
     */
    public function test_hidden_controls_come_back_for_the_keyboard(): void {
        $css = $this->source('styles.css');
        $this->assertGreaterThan(0, preg_match_all('/^(\S.*)\.fadeOut:hover/m', $css, $matches));
        foreach ($matches[1] as $selector) {
            $this->assertStringContainsString($selector . '.fadeOut:has(:focus-visible)', $css);
        }
    }

    /**
     * A finger gets a bigger target than the mark, the bar and the handle are drawn.
     *
     * @return void
     */
    public function test_a_finger_gets_a_bigger_target(): void {
        $css = $this->source('styles.css');
        $start = strpos($css, '@media (pointer: coarse)');
        $this->assertNotFalse($start);
        $block = substr($css, $start, strpos($css, "\n}\n", $start) - $start);
        foreach (['#interactions-nav li', '#video-nav li.chapter', '#video-nav #seek', '#video-nav #seekhead'] as $target) {
            $this->assertStringContainsString(".alternative {$target}::before", $block);
        }
        $this->assertMatchesRegularExpression('/#seekhead \{\s*touch-action: none;/', $css);
        $this->assertStringContainsString('dragSeekheadByTouch();', $this->source('amd/src/viewannotation.js'));
    }

    /**
     * The guards of the scripts, each by the line that holds it.
     *
     * @return array
     */
    public static function guards(): array {
        $player = 'amd/src/viewannotation.js';
        $card = 'amd/src/displaycontent.js';
        $base = 'amd/src/type/base.js';
        $report = 'amd/src/report.js';
        $table = 'amd/src/report_base.js';
        return [
            'interactions without a module are left out' => [$player, 'dropUnloadedInteractions(releventAnnotations);'],
            'a mark is refused to everyone alike' => [$player, "if (\$(this).is('.no-click, .no-pointer-events')) {"],
            'controls refuse before their own handlers' => [$player, "!e.target.closest('.completion-required')"],
            'shortcuts wait as the controls do' => [$player, "if (\$controller.hasClass('completion-required')) {"],
            'an error of another player is ignored' => [$player, 'if (!isMainPlayerEvent(e) && e.target !== document) {'],
            'the error stays until the video plays' => [$player, 'id="iv-player-error" class="alert alert-danger" role="alert"'],
            'the end screen takes the focus' => [$player, "focusIfFree(\$endscreen, '#controller');"],
            'the start button takes the focus' => [$player, "focusIfFree(\$('#play'));"],
            'the play button is renamed' => [$player, 'BsPlugin.renameControl($playpause, label);'],
            'the progress is reported' => [$player, "'aria-valuetext': text,"],
            'the strips are renamed after a completion' => [$player, 'DisplayContent.refreshSidebarNav();'],
            'Escape is the close button' => [$card, "if (e.key === 'Escape') {"],
            'the strips are buttons' => [$card, '<button type="button" class="sidebar-nav-item'],
            'the marks have a name' => [$base, 'class="item" aria-label="${name}"'],
            'a failed content says so' => [$base, 'await this.showContentError(annotation, () => this.presentContent('],
            'content on its way shows a loader' => [$base, 'self.showContentLoader(annotation);'],
            'a refused deletion is an error' => [$base, 'throw new Error(errormessage);'],
            'a refused un-mark ends the deletion' => [$base, "'mark-undone', 'automatic', {}, false) === false) {"],
            'the report waits for the deletion' => [$report, 'if (!await module.deleteCompletionData(recordid, itemid, userid)) {'],
            'a report that fails says so' => [$report, '}).fail(async() => {'],
            'the titles answer the keyboard' => [$report, "}).on('keydown keypress', function(e) {"],
            'the row boxes are named' => [$report, 'aria-label="${escapeHtml(row.fullname)}"'],
            'the marks of the report are reachable' => [$table, "this.setAttribute('tabindex', '0');"],
            'the filter button says whether they are shown' => [$table, 'aria-expanded="false" aria-controls="filterregion"'],
            'a completed interaction keeps its work' => [
                'plugins/contentbank/amd/src/main.js',
                'e.detail.annotation.id == annotation.id && !(annotation.completed && annotation.answerslogged)',
            ],
            'a completed interaction of a flexbook keeps its work' => [
                'plugins/contentbank/amd/src/fbmain.js',
                'e.detail.annotation.id == annotation.id && !(annotation.completed && annotation.answerslogged)',
            ],
            'whose log the result wrote' => [
                'plugins/contentbank/amd/src/main.js',
                'annotation.answerslogged = Boolean(details.details);',
            ],
            'and the result of a flexbook' => [
                'plugins/contentbank/amd/src/fbmain.js',
                'annotation.answerslogged = Boolean(details.details);',
            ],
            'one completed before without its answers saves them too' => [
                'plugins/contentbank/amd/src/main.js',
                'if ((!annotation.completed || annotation.answerslogged === false) && firstview && saveState == 1) {',
            ],
            'in a flexbook as well' => [
                'plugins/contentbank/amd/src/fbmain.js',
                'if ((!annotation.completed || annotation.answerslogged === false) && saveState == 1) {',
            ],
            'as the stored completion says' => [$player, 'annotation.answerslogged = thisitem.hasDetails;'],
            'any completion says whether it carried answers' => [
                'amd/src/type/base.js',
                'thisItem.answerslogged = completionDetails.hasDetails === true;',
            ],
            'completed work leaves before its closing is told' => [
                $card,
                "if (annotation.completed && annotation.answerslogged !== false) {\n            // First",
            ],
            'and before the next interaction opens' => [
                $player,
                'if (annotation?.completed && annotation.answerslogged !== false) {',
            ],
            'and before a restart, wherever it is shown' => [$player, "announceClosing(\$('#message.active'), true);"],
            'and before its refresh is told' => [
                $player,
                "if (annotation.completed && annotation.answerslogged !== false) {\n                    \$message.remove();",
            ],
            'a restart takes every message away' => [$player, "\$('[id=\"message\"]').remove();"],
            'and the side panel, open or closed' => [
                $player,
                "}\n                // Also when it is closed: a strip left in it would stand for a message that is gone.\n"
                    . "                \$('#annotation-sidebar, #annotation-toggle').remove();",
            ],
            'the next side panel is switched once' => [$card, "\$(document).off('click.ivsidebar').on('click.ivsidebar',"],
            'an export leaves the entities of the author alone' => ['amd/src/package_rows.js', ".replace(/</g, '\\\\u003c')"],
            'an export says how it was written' => ['amd/src/package_rows.js', 'packversion: 2'],
            'the editor exports through it' => ['amd/src/editannotation.js', 'annotations: packRows('],
            'a chapter of a flexbook reads where it leads as it is stored' => [
                'plugins/chapter/amd/src/fbmain.js',
                ".replace('@@ANNOID#', '')",
            ],
            'and leads to the end screen as the last page' => [
                'plugins/chapter/amd/src/fbmain.js',
                "state.sequence[index + 1] ?? 'endscreen'",
            ],
            'a chapter goes on the way the one before it went' => [
                'plugins/chapter/amd/src/fbmain.js',
                'const direction = led ? this.led.direction : state.direction;',
            ],
            'only when that one led to it' => [
                'plugins/chapter/amd/src/fbmain.js',
                '&& this.led.from == state.currentanno?.id',
            ],
            'a chapter leaves no place of its own in the history' => [
                'plugins/chapter/amd/src/fbmain.js',
                "window.history.replaceState({aid: to}, '', url);",
            ],
            'a page removed from a flexbook is not listed' => [
                'plugins/chapter/amd/src/fbmain.js',
                'state.config.iseditor || state.sequence.includes(String(item.id))',
            ],
        ];
    }

    /**
     * A guard of the scripts is in place.
     *
     * @param string $path The source.
     * @param string $line The line.
     * @return void
     */
    #[DataProvider('guards')]
    public function test_the_scripts_keep_their_guards(string $path, string $line): void {
        $this->assertSame(1, substr_count($this->source($path), $line), $line);
    }

    /**
     * What the player says at once, or without a connection, is sent with its page.
     *
     * @return void
     */
    public function test_the_player_page_sends_the_strings_it_cannot_ask_for(): void {
        $this->assertSame(1, preg_match(
            "/strings_for_js\(\[([^\]]*)\], 'mod_interactivevideo'\)/",
            $this->source('view.php'),
            $match
        ));
        preg_match_all("/'(\w+)'/", $match[1], $sent);
        $needed = ['contentnotloaded', 'interactionsnotloaded', 'thereisanissueloadingvideo'];
        foreach (['amd/src/viewannotation.js', 'amd/src/displaycontent.js'] as $path) {
            preg_match_all("/M\.util\.get_string\((.*?)'mod_interactivevideo'/s", $this->source($path), $calls);
            preg_match_all("/'(\w+)'/", implode(' ', $calls[1]), $keys);
            $needed = array_merge($needed, $keys[1]);
        }
        $this->assertContains('completionincomplete', $needed);
        $this->assertSame([], array_values(array_diff($needed, $sent[1])));
        $strings = get_string_manager();
        foreach ($sent[1] as $key) {
            $this->assertTrue($strings->string_exists($key, 'mod_interactivevideo'), $key);
        }
    }
}
