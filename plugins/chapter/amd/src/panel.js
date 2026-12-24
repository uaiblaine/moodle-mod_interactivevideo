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

/**
 * The arrow that folds a chapter's interactions, in the panel of the video and of the flexbook.
 *
 * @module     ivplugin_chapter/panel
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {get_string as getString} from 'core/str';

/**
 * Name each chapter's arrow after its chapter. Nothing waits for it.
 *
 * @param {jQuery} $chapterlists The chapter lists.
 */
export const nameChapterToggles = ($chapterlists) => {
    $chapterlists.find('.chapter-toggle').each((_, toggle) => {
        // The title is HTML; the name is its text.
        const title = toggle.closest('.chapter').querySelector('.chapter-title').textContent.trim();
        getString('chapteritems', 'ivplugin_chapter', title).then((label) => {
            toggle.setAttribute('aria-label', label);
            return label;
        }).catch(() => null);
    });
};

/**
 * Show on the arrow whether the chapter's interactions are listed.
 *
 * @param {jQuery} $chapter The chapter's list entry.
 * @param {boolean} expanded Whether they are.
 */
export const showChapterExpanded = ($chapter, expanded) => {
    $chapter.find('.chapter-toggle').attr('aria-expanded', expanded ? 'true' : 'false')
        .find('i').toggleClass('bi-chevron-down', expanded).toggleClass('bi-chevron-right', !expanded);
};
