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
 * View page module
 *
 * @module     mod_interactivevideo/viewannotation
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([
    'jquery', 'core/str', 'core/event_dispatcher', 'core/toast', 'core/templates',
    'mod_interactivevideo/quickform', 'mod_interactivevideo/fullscreen', 'mod_interactivevideo/sound',
    'mod_interactivevideo/player/loader', 'mod_interactivevideo/bsplugin', 'mod_interactivevideo/displaycontent',
    'mod_interactivevideo/libraries/jquery-ui'
], function($, str, eventDispatcher, Toast, Templates, quickform, Fullscreen, Sound, PlayerLoader, BsPlugin, DisplayContent) {
    const getString = str.get_string;
    const {dispatchEvent} = eventDispatcher;
    const ctRenderer = {};
    const isBS5 = $('body').hasClass('bs-5');
    const bsAffix = isBS5 ? '-bs' : '';
    let annotations, // Array of annotations.
        totaltime, // Video total time.
        activityType, // Current activityType.
        viewedAnno = [], // Array of viewed annotations.
        contentTypes, // Array of available content types.
        displayoptions, // Display options.
        releventAnnotations, // Array of annotations that are not skipped.
        completionid, // Id of the completion record.
        player, // Video player instance.
        lastrun, // Last run annotation.
        subvideo; // For multiple videos.

    /**
     * The preventdevtools display option: block the context menu and the devtools shortcuts, then
     * remove the player once devtools look open.
     *
     * A deterrent, not protection: the media URL is still reachable and JavaScript can be turned
     * off. Kept out of init() to keep that function under eslint's complexity limit.
     *
     * @param {jQuery} $body The page body.
     * @param {Function} stopAnimation Cancels the player's progress animation frame.
     */
    const guardAgainstDevtools = ($body, stopAnimation) => {
        if (displayoptions.preventdevtools != 1 || $body.hasClass('editorview')) {
            return;
        }
        document.addEventListener('contextmenu', function(e) {
            e.preventDefault();
        }, true);

        document.addEventListener('keydown', function(e) {
            const key = (e.key || '').toUpperCase();
            const isF12 = e.key === 'F12' || e.keyCode === 123;
            const isDevShortcut = ((e.ctrlKey && e.shiftKey) || (e.metaKey && e.altKey))
                && ['I', 'J', 'C', 'K'].includes(key);
            const isViewSource = ((e.ctrlKey && !e.shiftKey && !e.altKey) || (e.metaKey && e.altKey))
                && key === 'U';
            if (isF12 || isDevShortcut || isViewSource) {
                e.preventDefault();
                e.stopPropagation();
            }
        }, true);

        let devToolsHandled = false;
        let devToolsInterval = null;
        let maxPrintTime = 0;
        let perfMatchCount = 0;
        const isFirefox = /firefox/i.test(navigator.userAgent) || 'InstallTrigger' in window;

        const largeObjectArray = (() => {
            const obj = {};
            for (let i = 0; i < 500; i++) {
                obj[`${i}`] = `${i}`;
            }
            const arr = [];
            for (let i = 0; i < 50; i++) {
                arr.push(obj);
            }
            return arr;
        })();

        const destroyPlayerInstance = () => {
            stopAnimation();
            try {
                const videoEl = document.getElementById('player');
                if (videoEl && videoEl.tagName === 'VIDEO') {
                    videoEl.pause();
                    videoEl.removeAttribute('src');
                    videoEl.load();
                }
                if (player) {
                    if (typeof player.pause === 'function') {
                        player.pause();
                    }
                    if (player.hls && typeof player.hls.destroy === 'function') {
                        player.hls.destroy();
                    }
                    if (player.dash && typeof player.dash.reset === 'function') {
                        player.dash.reset();
                    }
                    if (typeof player.destroy === 'function') {
                        player.destroy();
                    }
                }
            } catch (err) {
                // Ignore player teardown errors if player is not ready.
            }
            $('#player').remove();
            dispatchEvent('iv:playerDestroyed');
        };

        $(document).on('iv:playerReady iv:playerLoaded iv:playerPlay iv:playerPlaying', function() {
            if (devToolsHandled) {
                destroyPlayerInstance();
            }
        });

        const onDevToolsDetected = async() => {
            if (devToolsHandled) {
                return;
            }
            devToolsHandled = true;
            if (devToolsInterval) {
                clearInterval(devToolsInterval);
                devToolsInterval = null;
            }
            window.removeEventListener('resize', checkDevTools);
            destroyPlayerInstance();
            Toast.add(await getString('devtoolsdetected', 'mod_interactivevideo'), {
                type: 'default',
            });
        };

        const customFormatter = {
            header: function() {
                onDevToolsDetected();
                return null;
            }
        };
        window.devtoolsFormatters = window.devtoolsFormatters || [];
        if (!window.devtoolsFormatters.includes(customFormatter)) {
            window.devtoolsFormatters.push(customFormatter);
        }

        const measureTime = (fn) => {
            const startTime = performance.now();
            fn();
            return performance.now() - startTime;
        };

        const checkDevTools = () => {
            if (devToolsHandled || document.visibilityState === 'hidden') {
                return;
            }

            // 1. Docked size check:
            // In Chromium, side panels (Ask Gemini) and Split View reduce innerWidth, so only check
            // vertical bottom-dock (outerHeight - innerHeight). In Firefox, check both axes.
            if (window.self === window.top && !$body.hasClass('mobileapp') && !$body.hasClass('mobiletheme')) {
                const heightDiff = window.outerHeight - window.innerHeight > 260;
                const widthDiff = window.outerWidth - window.innerWidth > 200;
                if (!(heightDiff && widthDiff)) {
                    if (heightDiff || (isFirefox && widthDiff)) {
                        onDevToolsDetected();
                        return;
                    }
                }
            }

            // 2. Console table vs log performance ratio (works in Chromium & Firefox even on Elements tab).
            // eslint-disable-next-line no-console
            const tableTime = measureTime(() => console.table(largeObjectArray));
            // eslint-disable-next-line no-console
            const logTime = measureTime(() => console.log(largeObjectArray));
            maxPrintTime = Math.max(maxPrintTime, logTime);
            if (tableTime > 0 && maxPrintTime > 0 && tableTime > maxPrintTime * 10 && tableTime > 5) {
                perfMatchCount++;
                if (perfMatchCount >= 2) {
                    // eslint-disable-next-line no-console
                    console.clear();
                    onDevToolsDetected();
                    return;
                }
            } else {
                perfMatchCount = 0;
            }

            // 3. Function / RegExp toString console serialization traps.
            let toStringCount = 0;
            const probeFn = function() {
                // Only its toString(), replaced below, is ever observed.
            };
            probeFn.toString = function() {
                toStringCount++;
                return '';
            };
            // eslint-disable-next-line no-console
            console.log(probeFn);
            if (toStringCount >= 2) {
                // eslint-disable-next-line no-console
                console.clear();
                onDevToolsDetected();
                return;
            }

            if (isFirefox) {
                let regOpened = false;
                const reg = /./;
                reg.toString = function() {
                    regOpened = true;
                    return '';
                };
                // eslint-disable-next-line no-console
                console.log(reg);
                if (regOpened) {
                    // eslint-disable-next-line no-console
                    console.clear();
                    onDevToolsDetected();
                    return;
                }
            }

            // eslint-disable-next-line no-console
            console.clear();
        };

        window.addEventListener('resize', checkDevTools);
        devToolsInterval = setInterval(checkDevTools, 1000);
        checkDevTools();
    };

    /**
     * Expose the video's aspect ratio as --iv-ratio, which lets the watermark fit itself to a letterboxed video.
     *
     * Outside onLoaded(), whose complexity the two branches would raise over the eslint limit.
     *
     * @param {HTMLElement} wrapper The #wrapper element
     * @param {*} ratio The ratio the player reported; anything but a positive number leaves CSS on its 16:9 fallback
     */
    const setRatioProperty = (wrapper, ratio) => {
        if (Number.isFinite(Number(ratio)) && Number(ratio) > 0) {
            wrapper.style.setProperty('--iv-ratio', Number(ratio));
        } else {
            wrapper.style.removeProperty('--iv-ratio');
        }
    };

    /**
     * The outcome rows a save_progress response carries, if any.
     *
     * The two modules answer differently: one returns the record as a JSON string, the
     * other wraps it in a web service envelope.
     *
     * @param {Object|String} response The response passed on the completionupdated event.
     * @returns {Array|null} The rows, or null when the response holds none.
     */
    const outcomeRowsFrom = (response) => {
        let payload = response;
        if (payload && typeof payload === 'object' && typeof payload.data === 'string') {
            payload = payload.data;
        }
        if (typeof payload === 'string') {
            try {
                payload = JSON.parse(payload);
            } catch (e) {
                return null;
            }
        }
        return payload && payload.outcomes ? payload.outcomes : null;
    };

    /**
     * Redraws the outcome lists on the start and end screens.
     *
     * Both screens were rendered before this attempt, so the ratings they show are stale as
     * soon as the learner completes anything.
     *
     * @param {Object|String} response The response passed on the completionupdated event.
     * @returns {void}
     */
    const refreshOutcomeLists = (response) => {
        const $lists = $('[data-region="outcomelist"]');
        if ($lists.length === 0) {
            return;
        }
        const rows = outcomeRowsFrom(response);
        if (!rows) {
            return;
        }
        Templates.render('mod_interactivevideo/player/outcomelist', {outcomes: rows})
            .then((html) => {
                $('[data-region="outcomelist"]').replaceWith(html);
                return html;
            })
            .catch(() => {
                // Leave the list as it was rendered on load.
                return false;
            });
    };

    window.M.version = $('#iv-m-version').data('value');

    const $videoNav = $('#video-nav');
    const $interactionNav = $('#interactions-nav');
    const $loader = $('#background-loading');
    const formatTime = (seconds) => {
        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor((seconds % 3600) / 60);
        const remainingSeconds = seconds % 60;
        let string = '';
        if (hours > 0) {
            string += hours + 'h ';
        }
        if (minutes > 0) {
            string += minutes + 'm ';
        }
        if (remainingSeconds > 0) {
            string += remainingSeconds + 's';
        }
        return string;
    };

    let $meta = $('.metadata');
    let $wrapper = $('#wrapper');
    const renderAnnotationItems = async(annos, start, totaltime) => {
        $meta.empty();
        $interactionNav.find('ul').empty();
        $videoNav.find('ul').empty();
        $('.annolistinchapter').empty();
        if (displayoptions.preventseeking == 1) {
            $videoNav.addClass('no-pointer-events');
        }

        if (annos.length > 0) {
            releventAnnotations = annos;
            window.IVANNO = annos;
        }
        let actualduration = totaltime;

        const skipsegments = annos.filter(x => x.type == 'skipsegment');

        if (skipsegments.length > 0) {
            skipsegments.forEach(x => {
                const length = (Number(x.title) - Number(x.timestamp));
                actualduration -= length;
            });
        }

        const completableAnno = annos.filter(x => x.hascompletion == 1);
        const actualAnnotationCounts = completableAnno.length;

        const xp = completableAnno.map(x => Number(x.xp)).reduce((a, b) => a + b, 0);

        const completedAnnos = completableAnno
            .filter(x => x.completed == true);

        let xpEarned = completableAnno.map(x => Number(x.earned)).reduce((a, b) => a + b, 0) || 0;

        if (xpEarned % 1 != 0) {
            xpEarned = Math.round(xpEarned * 100) / 100;
        }

        if (actualAnnotationCounts > 0) {
            $meta.append(`<span class="d-inline-block iv-mr-3">
            <i class="bi bi-stopwatch iv-mr-2"></i>${formatTime(Math.ceil(actualduration))}</span>
            <span class="d-inline-block iv-mr-3">
        <i class="bi bi-bullseye iv-mr-2"></i>${completedAnnos.length} / ${actualAnnotationCounts}</span>
        <span class="d-inline-block"><i class="bi bi-star iv-mr-2"></i>${xpEarned} / ${xp}</span>`);
        }

        if (displayoptions.hidemainvideocontrols == 1 || displayoptions.hideinteractions == 1) {
            if (displayoptions.hidemainvideocontrols == 1) {
                $wrapper.addClass('no-videonav');
            }
            dispatchEvent('annotationitemsrendered', {
                'annotations': annos,
                'completed': completedAnnos.length,
                'total': actualAnnotationCounts,
                'xp': xpEarned,
                'totalxp': xp,
            });
            return;
        }
        for (const x of annos) {
            const renderer = ctRenderer[x.type];
            await renderer.renderItemOnVideoNavigation(x);
        }
        dispatchEvent('annotationitemsrendered', {
            'annotations': annos,
            'completed': completedAnnos.length,
            'total': actualAnnotationCounts,
            'xp': xpEarned,
            'totalxp': xp,
        });

        // Handle the chapter list.
        const chapteritems = annos.filter(x => x.type != 'skipsegment'
            && x.hascompletion == 1);
        chapteritems.sort((a, b) => a.timestamp - b.timestamp);
        chapteritems.forEach((x) => {
            const advanced = JSON.parse(x.advanced || '{}');
            if ((advanced.visiblebeforecompleted == "1" && !x.completed)
                || (advanced.visibleaftercompleted == "1" && x.completed)) {
                $('[data-region="chapterlists"] li').each(function() {

                    const cstart = $(this).data('start');
                    const cend = $(this).data('end');
                    if (x.timestamp >= cstart && x.timestamp < cend) {
                        $(this).find('.annolistinchapter')
                            .append(`<li class="border-bottom anno ${x.completed ? "completed" : ""}"
                         data-id="${x.id}" data-timestamp="${x.timestamp}">
                         <button type="button" class="iv-plain-button w-100 d-flex align-items-center
                         justify-content-between px-3 py-2">
                         <span class="text-nowrap">
                         <i class="small bi ${x.completed ? "bi-check-circle-fill text-success" : 'bi-circle'} iv-mr-2"
                         role="img" aria-label="${M.util.get_string(x.completed ? 'completioncompleted' : 'completionincomplete',
                             'mod_interactivevideo')}"></i>
                         <i class="${JSON.parse(x.prop).icon} iv-mr-2" aria-hidden="true"></i></span>
                         <span class="flex-grow-1 text-truncate">${x.formattedtitle}</span>
                         <span class="text-nowrap">${x.xp}<i class="bi bi-star iv-ml-1" aria-hidden="true"></i></span>
                         </button></li>`);
                    }
                });
            }
        });
        if (annos.length == 0) {
            $('#chaptertoggle').hide();
        } else {
            $('#chaptertoggle').show();
        }
        dispatchEvent('chapterrendered', {'annotations': annos});
    };

    const fireConfetti = () => {
        var duration = 5 * 1000;
        let confetti = window.confetti;
        var animationEnd = Date.now() + duration;
        var defaults = {startVelocity: 30, spread: 360, ticks: 60, zIndex: 1055};

        const randomInRange = (min, max) => {
            return Math.random() * (max - min) + min;
        };

        var interval = setInterval(function() {
            var timeLeft = animationEnd - Date.now();

            if (timeLeft <= 0) {
                return clearInterval(interval);
            }

            var particleCount = 50 * (timeLeft / duration);
            // Since particles fall down, start a bit higher than random
            confetti({...defaults, particleCount, origin: {x: randomInRange(0.1, 0.3), y: Math.random() - 0.2}});
            confetti({...defaults, particleCount, origin: {x: randomInRange(0.7, 0.9), y: Math.random() - 0.2}});
            return true;
        }, 250);
    };

    window.fireConfetti = fireConfetti;

    let playState = null;

    /**
     * Show and announce on the play button what it does now.
     *
     * Nothing waits for the label: a save on unload runs beside it. A label that arrives after the state changed
     * again is dropped, and a string that does not load leaves the button as it was.
     *
     * @param {boolean} isPlaying Whether the video plays.
     */
    const showPlayState = (isPlaying) => {
        const $playpause = $('#playpause');
        playState = isPlaying;
        $playpause.find('i').toggleClass('bi-pause-fill', isPlaying).toggleClass('bi-play-fill', !isPlaying);
        getString(isPlaying ? 'pausetooltip' : 'playtooltip', 'mod_interactivevideo').then((label) => {
            if (playState === isPlaying) {
                BsPlugin.renameControl($playpause, label);
            }
            return label;
        }).catch(() => null);
    };

    /**
     * Tick the chosen entry of a menu of the control bar.
     *
     * @param {jQuery} $items Every entry.
     * @param {jQuery} $chosen The chosen one.
     */
    const markChosen = ($items, $chosen) => {
        $items.removeAttr('aria-current').find('i').removeClass('bi-check');
        $chosen.attr('aria-current', 'true').find('i').addClass('bi-check');
    };

    /**
     * Give the focus to a part of the player that has just appeared, unless the person is somewhere else.
     *
     * @param {jQuery} $target What appeared; it must be focusable.
     * @param {string} [from] Selector of what the focus may be taken from besides the page itself.
     */
    const focusIfFree = ($target, from = null) => {
        const active = document.activeElement;
        const free = !active || active === document.body || (from !== null && active.closest(from) !== null);
        // A frame without the focus would take it from the page around it.
        if ($target.length > 0 && free && document.hasFocus()) {
            $target[0].focus({preventScroll: true});
        }
    };

    /** The keys the player answers to. */
    const SHORTCUTS = ['Space', 'KeyC', 'KeyM', 'KeyF', 'KeyR', 'KeyS', 'KeyE', 'ArrowLeft', 'ArrowRight'];

    /**
     * Whether a key pressed on the focused element is a shortcut of the player.
     *
     * Only where the element has no use for the key: the page itself, the end screen, which takes the focus when the
     * video ends, the start button but for Space, and the chapter panel for the key that opened it.
     *
     * @param {Element} active The focused element.
     * @param {string} code The key's code.
     * @returns {boolean}
     */
    const isShortcut = (active, code) => {
        if (!SHORTCUTS.includes(code)) {
            return false;
        }
        if (!active || active === document.body || active.id === 'end-screen') {
            return true;
        }
        if (active.id === 'play') {
            return code !== 'Space';
        }
        return code === 'KeyC' && active.closest('#chapter-container-left') !== null;
    };

    // Sound effects, for the interaction plugins too.
    window.IVAudio = Sound.effects();

    return {
        /**
         * Render annotation items on the video navigation and chapter list.
         */
        renderAnnotationItems: renderAnnotationItems,
        /**
         * Initialize the view annotation on page loads.
         * @param {string} url - The video url.
         * @param {number} cmid - The course module id.
         * @param {number} interaction - Interactive video instance.
         * @param {number} course - The course id.
         * @param {number} userid - The user id.
         * @param {number} start - The start time of the video.
         * @param {number} end - The end time of the video.
         * @param {number} completionpercentage - The completion percentage.
         * @param {number} gradeiteminstance - The grade item instance.
         * @param {number} grademax - The grade max.
         * @param {string} vtype - The video type.
         * @param {boolean} preventskip - Prevent user from skipping the video.
         * @param {number} moment - The moment to share.
         * @param {object} doptions - The display options.
         * @param {string} token - The token.
         * @param {string} extendedcompletion - The extended completion requirements.
         * @param {boolean} isPreviewMode - The preview mode flag.
         * @param {boolean} isCompleted - The completed flag.
         * @param {boolean} iseditor - The editor flag.
         * @return {void}
         */
        init: function(
            url, cmid, interaction, course, userid, start = 0, end,
            completionpercentage, gradeiteminstance, grademax, vtype,
            preventskip = true, moment = null, doptions = {}, token = null, extendedcompletion = null, isPreviewMode = false,
            isCompleted = false, iseditor = false) {

            doptions = $('#doptions').length > 0 ? JSON.parse($('#doptions').text()) : doptions;

            let $remainingtime = $('#remainingtime');
            let $currenttime = $('#currenttime');
            let $lightprogressbar = $('#lightprogressbar');
            let $duration = $('#duration');
            let $taskinfo = $('#taskinfo');
            let $seek = $('#seek');
            let $startscreen = $('#start-screen');
            let $endscreen = $('#end-screen');
            let $controller = $('#controller');
            let $videowrapper = $('#video-wrapper');
            let $wrapper = $('#wrapper');
            let $annotationcanvas = $('#annotation-canvas');
            let $rewindbutton = $('#rewindbutton');
            let $forwardbutton = $('#forwardbutton');
            let $body = $('body');
            let $progressbar = $videoNav.find('#progress');
            let $seekhead = $videoNav.find('#seekhead');

            quickform({
                contextid: M.cfg.contextid,
                courseid: course,
                cmid,
                interaction,
            });

            require(['theme_boost/bootstrap/modal']);
            require(['theme_boost/bootstrap/tooltip']);

            // Convert start to number if string
            start = Number(start);
            if (isNaN(start)) {
                start = 0;
            }

            // Convert end to number if string
            end = Number(end);
            if (isNaN(end)) {
                end = null;
            }

            displayoptions = doptions;

            if (displayoptions.hidemainvideocontrols == 1 && displayoptions.useoriginalvideocontrols == 1) {
                $lightprogressbar.remove();
            }

            let playerReady = false;
            let uprogress = null;
            let timeended = null;

            if (localStorage.getItem('limitedwidth') == 'true' && displayoptions.hidemainvideocontrols == 0) {
                $body.addClass('limited-width');
                $controller.find('#expand i').removeClass('bi-file').addClass('bi-square');
            }

            if (vtype == 'spotify') { // Spotify player.
                $body.addClass('limited-width');
            }

            /**
             * Function to convert seconds to HH:MM:SS format.
             * @param {number} seconds
             * @returns {string}
             */
            const convertSecondsToHMS = (seconds) => {
                if (seconds < 0) {
                    return '00:00';
                }
                const h = Math.floor(seconds / 3600);
                const m = Math.floor(seconds % 3600 / 60);
                const s = Math.floor(seconds % 3600 % 60);
                return (h > 0 ? h + ':' : '') + (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
            };

            let progressText = null; // What the progress bar last announced.
            /**
             * Function to replace the progress bars on the video navigation.
             * @param {number} percentage
             * @returns {Promise<boolean>}
             */
            const replaceProgressBars = async(percentage) => {
                let livestring = await getString('live', 'mod_interactivevideo');
                return new Promise((resolve) => {
                    percentage = percentage > 100 ? 100 : percentage;
                    let time = percentage / 100 * totaltime;
                    $currenttime.text(convertSecondsToHMS(time));
                    $remainingtime.text(
                        player.live ? livestring : convertSecondsToHMS(totaltime - time));
                    $progressbar.css('width', percentage + '%');
                    $seekhead.css('left', percentage + '%');
                    $lightprogressbar.css('width', percentage + '%');
                    // This runs on every frame: the attributes are written once a second.
                    const text = player.live ? livestring
                        : `${convertSecondsToHMS(time)} / ${convertSecondsToHMS(totaltime)}`;
                    if (text !== progressText) {
                        progressText = text;
                        $progressbar.add('#lightprogress').attr({
                            'aria-valuenow': Math.max(0, Math.round(percentage)) || 0,
                            'aria-valuetext': text,
                        });
                    }
                    resolve(true);
                });
            };

            /**
             * Read one of the payloads view.php embeds in the page.
             *
             * When a block is missing, empty or not valid JSON, fetchInitialData() falls back to ajax.php.
             *
             * @param {string} id - The element id holding the JSON.
             * @returns {*} The parsed payload, or null when it is not there.
             */
            const inlinePayload = (id) => {
                const holder = document.getElementById(id);
                if (!holder || holder.textContent === '') {
                    return null;
                }
                try {
                    return JSON.parse(holder.textContent);
                } catch (e) {
                    return null;
                }
            };

            /**
             * The interactions, the user's progress and the content types, however they arrive.
             *
             * From the page when view.php printed them, else from ajax.php. Called at init, so on the ajax path
             * the three requests leave while the player is still loading rather than once it is ready.
             *
             * @returns {Promise} Resolves to {items, progress, types, inline}.
             */
            const fetchInitialData = async() => {
                const inlineitems = inlinePayload('ivinititems');
                const inlineprogress = inlinePayload('ivinitprogress');
                const inlinetypes = inlinePayload('ivinitcontenttypes');
                if (inlineitems !== null && inlineprogress !== null && inlinetypes !== null) {
                    return {items: inlineitems, progress: inlineprogress, types: inlinetypes, inline: true};
                }

                // Get all interaction items.
                const annnoitems = $.ajax({
                    url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
                    method: "POST",
                    dataType: "text",
                    data: {
                        action: 'get_items',
                        sesskey: M.cfg.sesskey,
                        id: interaction,
                        contextid: M.cfg.courseContextId,
                        token: token,
                        cmid: cmid
                    }
                });

                // Get current user progress.
                const userprogress = $.ajax({
                    url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
                    method: "POST",
                    dataType: "text",
                    data: {
                        action: 'get_progress',
                        sesskey: M.cfg.sesskey,
                        id: interaction,
                        uid: userid,
                        token: token,
                        cmid: cmid,
                        contextid: M.cfg.contextid,
                        previewmode: isPreviewMode ? 1 : 0
                    }
                });

                // Get all content types.
                const getContentTypes = $.ajax({
                    url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
                    method: "POST",
                    dataType: "text",
                    data: {
                        action: 'get_all_contenttypes',
                        sesskey: M.cfg.sesskey,
                        token: token,
                        cmid: cmid,
                        fromview: 1,
                        contextid: M.cfg.contextid
                    }
                });

                const [annos, progress, ct] = await Promise.all([annnoitems, userprogress, getContentTypes]);
                return {items: JSON.parse(annos), progress: JSON.parse(progress), types: JSON.parse(ct), inline: false};
            };

            const initialData = fetchInitialData();
            // Handled here so a failure is not reported before onReady reads it; getAnnotations() rethrows it.
            initialData.catch(() => null);

            /**
             * Call a content type's optional static prefetch(), as type/base.js describes it.
             *
             * Fire and forget: whatever it throws or rejects with is absorbed, and nothing waits for it.
             *
             * @param {Function} Type - The content type's class.
             * @param {Object} context - What the player knows before it is ready.
             */
            const callPrefetch = (Type, context) => {
                if (!Type || typeof Type.prefetch !== 'function') {
                    return;
                }
                try {
                    const started = Type.prefetch(context);
                    if (started && typeof started.catch === 'function') {
                        started.catch(() => null);
                    }
                } catch (e) {
                    window.console.error(e);
                }
            };

            /**
             * Require the modules of the content types the interactions use, as soon as the interactions are known.
             *
             * In parallel with the player: the renderers are still constructed and initialised once it is ready,
             * in initializeContentTypeRenderers(), whose require() then finds each module already loaded. Each
             * type's optional static prefetch() is called as its module arrives.
             *
             * @returns {Promise}
             */
            const preloadContentTypes = async() => {
                const {items, types} = await initialData;
                const used = new Set(items.map(x => x.type));
                if (used.size == 0) {
                    return;
                }
                // The player adds the chapter type whenever it has interactions to show.
                used.add('chapter');
                const context = {
                    instanceid: interaction,
                    cmid: cmid,
                    courseid: course,
                    userid: userid,
                    contextid: M.cfg.contextid,
                    // A copy: the player goes on to decorate the rows it was handed.
                    annotations: items.map(x => Object.assign({}, x)),
                    isEditMode: false,
                    isPreviewMode: Boolean(isPreviewMode),
                    iseditor: Boolean(iseditor),
                };
                await Promise.all(types.filter(x => used.has(x.name)).map(contentType => new Promise((resolve) => {
                    require([contentType.amdmodule], function(Type) {
                        callPrefetch(Type, context);
                        resolve();
                    }, function() {
                        // A preload failure is ignored: initializeContentTypeRenderers() meets the same one later.
                        resolve();
                    });
                })));
            };
            preloadContentTypes().catch(() => null);

            /**
             * Function to get all annotations from the database and render them.
             * @returns {Promise}
             */
            const getAnnotations = async() => {
                const data = await initialData;
                const applied = applyInitialData(data.items, data.progress, data.types);
                if (data.inline) {
                    return applied;
                }
                // On the ajax path onReady does not wait for the set-up, as it never has there; a failure is
                // logged instead of rethrown.
                applied.catch((e) => window.console.error(e));
                return true;

                /**
                 * Set the player up from the three payloads, however they arrived.
                 *
                 * @param {Array} items - The interactions of this activity.
                 * @param {Object} progress - The current user's completion record.
                 * @param {Array} types - The enabled content types.
                 * @returns {Promise}
                 */
                async function applyInitialData(items, progress, types) {
                    annotations = items;
                    if (player.live) { // Live video does not have end time.
                        annotations = annotations.filter(x => x.timestamp < 0);
                    }
                    uprogress = progress;
                    timeended = progress.timeended;
                    contentTypes = types;
                    completionid = progress.id;
                    let completiondetails = JSON.parse(progress.completiondetails || '[]');
                    if (typeof completiondetails == 'object') {
                        completiondetails = Object.values(completiondetails);
                    }
                    annotations = filterAnnotations(annotations, contentTypes, start, end);
                    annotations = processAnnotations(annotations, contentTypes, progress, start, end, completiondetails);
                    // Sort by type first, then by timestamp
                    annotations.sort((a, b) => {
                        if (a.type < b.type) {
                            return -1;
                        }
                        if (a.type > b.type) {
                            return 1;
                        }
                        return a.timestamp - b.timestamp;
                    });

                    releventAnnotations = getRelevantAnnotations(annotations, start, end, contentTypes);
                    window.ANNOS = releventAnnotations;
                    if (releventAnnotations.length > 0 && !releventAnnotations.find(x => x.type == 'chapter')) {
                        await prependDummyChapter(releventAnnotations, start, contentTypes);
                    }

                    await initializeContentTypeRenderers(contentTypes, releventAnnotations, player, interaction, course, userid,
                        completionpercentage, gradeiteminstance, grademax, vtype, preventskip,
                        totaltime, start, end, cmid, token, completionid);

                    await renderAnnotationItems(releventAnnotations, start, end - start);
                    $("#play").removeClass('d-none');
                    $("#spinner").remove();
                    $("#video-info").removeClass('d-none');
                    focusIfFree($('#play'));
                    return true;
                }

                /**
                 * Filters annotations based on content types and a time range.
                 *
                 * @param {Array} annotations - The list of annotations to filter.
                 * @param {Array} contentTypes - The list of content types to include.
                 * @param {number} start - The start time of the range.
                 * @param {number} end - The end time of the range.
                 * @returns {Array} - The filtered list of annotations.
                 */
                function filterAnnotations(annotations, contentTypes, start, end) {
                    return annotations.filter(annotation => {
                        const inContentType = contentTypes.some(y => y.name === annotation.type);
                        if (!inContentType) {
                            return false;
                        }

                        if (annotation.type === 'skipsegment') {
                            return !(annotation.timestamp > end || annotation.title < start);
                        }

                        return (annotation.timestamp >= start && annotation.timestamp <= end) || annotation.timestamp < 0;
                    });
                }

                /**
                 * Maps and processes annotations based on provided content types, progress, and time range.
                 *
                 * @param {Array} annotations - The list of annotations to be processed.
                 * @param {Array} contentTypes - The list of content types to match with annotations.
                 * @param {Object} progress - The progress object containing completed items.
                 * @param {number} start - The start time of the segment.
                 * @param {number} end - The end time of the segment.
                 * @param {Object} completiondetails - The completion details object.
                 * @returns {Array} - The processed list of annotations.
                 */
                function processAnnotations(annotations, contentTypes, progress, start, end, completiondetails) {
                    const completedItems = progress.completeditems == '' ? [] : JSON.parse(progress.completeditems);
                    const contentTypeMap = new Map(contentTypes.map(ct => [ct.name, ct]));
                    return annotations.map(annotation => {
                        annotation.timestamp = Number(annotation.timestamp);
                        annotation.xp = Number(annotation.xp);
                        const completionitem = completiondetails.find(x => JSON.parse(x).id == annotation.id);
                        if (completionitem) {
                            let thisitem = JSON.parse(completionitem);
                            // Completed without them, by view or by hand, it still saves the answers of this visit.
                            annotation.answerslogged = thisitem.hasDetails;
                            annotation.earned = Number(thisitem.xp); // Earned from previous attempt.
                            if (thisitem.percent) { // IV1.4.1 introduce percent to handle when teacher updates XP afterward.
                                annotation.earned = annotation.xp * thisitem.percent;
                            }
                            if (annotation.earned > annotation.xp) { // What if the teacher decreases the XP afterward?
                                annotation.earned = annotation.xp;
                            }
                        } else {
                            annotation.earned = 0;
                        }
                        if (annotation.type == 'skipsegment') {
                            annotation.title = Number(annotation.title);
                            if (annotation.timestamp < start && annotation.title > start) {
                                annotation.timestamp = start;
                            }
                            if (annotation.title > end && annotation.timestamp < end) {
                                annotation.title = end;
                            }
                        }
                        annotation.prop = JSON.stringify(contentTypeMap.get(annotation.type));
                        annotation.completed = completedItems.indexOf(annotation.id) > -1;

                        let advanced = JSON.parse(annotation.advanced || '{}');
                        annotation.rerunnable = advanced && advanced.replaybehavior === '1';

                        return annotation;
                    });
                }

                /**
                 * Filters and returns relevant annotations within a specified time range,
                 * excluding those that fall within skip segments.
                 *
                 * @param {Array} annotations - The list of annotations to filter.
                 * @returns {Array} - The filtered list of relevant annotations.
                 */
                function getRelevantAnnotations(annotations) {
                    const skipsegments = annotations.filter(annotation => annotation.type == 'skipsegment');
                    let releventAnnotations = [];
                    annotations.forEach(annotation => {
                        let shouldAdd = true;
                        skipsegments.forEach(skipsegment => {
                            if (Number(annotation.timestamp) > Number(skipsegment.timestamp)
                                && Number(annotation.timestamp) < Number(skipsegment.title)) {
                                shouldAdd = false;
                            }
                        });
                        if (shouldAdd) {
                            releventAnnotations.push(annotation);
                            if (isPreviewMode) {
                                annotation.completed = true;
                                annotation.previewMode = true;
                            }
                        }
                    });
                    return releventAnnotations;
                }

                /**
                 * Adds a dummy chapter annotation to the beginning of the relevant annotations array.
                 *
                 * @param {Array} releventAnnotations - The array of relevant annotations to which the dummy chapter will be added.
                 * @param {number} start - The timestamp at which the dummy chapter starts.
                 * @param {Array} contentTypes - The array of content types to find the chapter type from.
                 */
                async function prependDummyChapter(releventAnnotations, start, contentTypes) {
                    let startChapter = await getString('startchapter', 'mod_interactivevideo');
                    releventAnnotations.unshift({
                        id: 0,
                        title: startChapter,
                        formattedtitle: startChapter,
                        timestamp: start,
                        type: 'chapter',
                        prop: JSON.stringify(contentTypes.find(x => x.name == 'chapter')),
                        xp: 0,
                        completed: true,
                        hide: true
                    });
                }

                /**
                 * Asynchronously loads and initializes content type renderers for interactive video annotations.
                 *
                 * @param {Array} contentTypes - Array of content type objects.
                 * @param {Array} releventAnnotations - Array of relevant annotation objects.
                 * @param {Object} player - The video player instance.
                 * @param {Object} interaction - The interaction object.
                 * @param {Object} course - The course object.
                 * @param {number} userid - The user ID.
                 * @param {number} completionpercentage - The completion percentage.
                 * @param {number} gradeiteminstance - The grade item instance.
                 * @param {number} grademax - The maximum grade.
                 * @param {string} vtype - The video type.
                 * @param {boolean} preventskip - Flag to prevent skipping.
                 * @param {number} totaltime - The total time of the video.
                 * @param {number} start - The start time of the video.
                 * @param {number} end - The end time of the video.
                 * @param {number} cmid - The course module ID.
                 * @param {string} token - The authentication token.
                 * @param {number} completionid - Completion record id.
                 */
                async function initializeContentTypeRenderers(contentTypes, releventAnnotations,
                    player, interaction, course, userid, completionpercentage, gradeiteminstance,
                    grademax, vtype, preventskip, totaltime, start, end, cmid, token, completionid) {
                    const chapterContentType = contentTypes.find(x => x.name == 'chapter');
                    // We only want the relevant content types.
                    contentTypes = contentTypes.filter(x => releventAnnotations.map(y => y.type).includes(x.name));
                    if (contentTypes.length == 0) {
                        $('#chaptertoggle, #chapter-container-left, #chapter-container-right').remove();
                        return;
                    } else {
                        $('#chaptertoggle, #chapter-container-left, #chapter-container-right').removeClass('d-none');
                    }
                    if (!contentTypes.find(x => x.name == 'chapter')) {
                        contentTypes.push(chapterContentType);
                    }
                    await Promise.all(contentTypes.map(contentType => {
                        return new Promise((resolve) => {
                            require([contentType.amdmodule], function(Type) {
                                try {
                                    ctRenderer[contentType.name] = new Type(player, releventAnnotations, interaction, course,
                                        userid, completionpercentage, gradeiteminstance, grademax, vtype, preventskip, totaltime,
                                        start, end, contentType, cmid, token, displayoptions, completionid, extendedcompletion, {
                                        isPreviewMode,
                                        isCompleted,
                                        iseditor,
                                        url
                                    });
                                } catch (error) {
                                    window.console.error(error);
                                }
                                resolve();
                            }, function(error) {
                                // A type whose module fails to load is left out rather than holding the player load.
                                window.console.error(error);
                                resolve();
                            });
                        });
                    }));

                    dropUnloadedInteractions(releventAnnotations);

                    await Promise.all(contentTypes.map(async(contentType) => {
                        try {
                            await ctRenderer[contentType.name].init();
                        } catch (error) {
                            // Do nothing.
                        }
                    }));
                    Object.values(ctRenderer).forEach((renderer) => {
                        renderer.ivCtRenderer = ctRenderer;
                    });
                }

                /**
                 * Leave out the interactions whose content type did not load, and say so.
                 *
                 * Without a renderer none of them can be drawn or run, so a required one must not hold the learner
                 * either. The server keeps judging the progress by its own list.
                 *
                 * @param {Array} releventAnnotations - Changed in place: the renderers and window.ANNOS hold this same list.
                 */
                function dropUnloadedInteractions(releventAnnotations) {
                    if (!ctRenderer.chapter) {
                        $('#chaptertoggle, #chapter-container-left, #chapter-container-right').remove();
                    }
                    const loaded = releventAnnotations.filter(x => ctRenderer[x.type]);
                    // The chapter the player adds itself has no id, and nobody misses it.
                    const missing = releventAnnotations.filter(x => !ctRenderer[x.type] && x.id != 0).length;
                    releventAnnotations.splice(0, releventAnnotations.length, ...loaded);
                    if (missing > 0) {
                        // Not awaited: the player goes on whether or not the notice can be shown.
                        getString('interactionsnotloaded', 'mod_interactivevideo', missing).then((message) => {
                            Toast.add(message, {type: 'warning', autohide: false, closeButton: true});
                            return message;
                        }).catch(() => null);
                    }
                }
            };

            /**
             * Tell the listeners that open messages are about to be removed, while what they read (an H5P frame's
             * answers, the time spent) is still there. A completed one goes first: a listener that asks whether it is
             * completed only when it is bound would save over the work the completion was given for.
             *
             * One at the side or below the video stays, unless the caller removes every message next.
             *
             * @param {jQuery} $messages The messages.
             * @param {boolean} everyplace Whether a completed one goes first wherever it is shown.
             */
            const announceClosing = ($messages, everyplace = false) => {
                $messages.each(function() {
                    const id = $(this).data('id');
                    $(this).removeClass('active');
                    const annotation = releventAnnotations.find(x => x.id == id);
                    if (annotation?.completed && annotation.answerslogged !== false) {
                        (everyplace ? $(this) : $(this).not('[data-placement=bottom]').not('.sticky')).remove();
                    }
                    if (id) {
                        dispatchEvent('interactionclose', {'annotation': {'id': id}});
                    }
                });
            };

            /**
             * Run the interaction.
             * @param {object} annotation annotation object
             * @param {boolean} force force run the interaction
             * @returns {void}
             */
            const runInteraction = async(annotation, force = false) => {
                if (subvideo) {
                    return;
                }

                // First making sure the player is paused.
                player.pause();
                let isPaused = await player.isPaused();
                if (!isPaused) {
                    runInteraction(annotation);
                    return;
                }

                if (['side', 'popup', 'inline', 'bottom'].includes(annotation.displayoptions) && annotation.hascompletion == 1) {
                    window.IVAudio.pop.play();
                }

                // Continue with the interaction. Take notes of the earlier interactions to avoid accidental re-runs.
                lastrun = annotation.id;
                viewedAnno = [];
                // Put all annotations with timestamp < annotation.timestamp in the viewedAnno.
                releventAnnotations.forEach(x => {
                    if (Number(x.timestamp) <= Number(annotation.timestamp)) {
                        viewedAnno.push(Number(x.id));
                    }
                });
                viewedAnno.push(Number(annotation.id));
                viewedAnno = [...new Set(viewedAnno)];

                // Remove the previous message but keep the one below the video.
                announceClosing($('#message.active').not('[data-placement=bottom]').not('.sticky')
                    .not(`[data-id=${annotation.id}]`));
                BsPlugin.closeInteractionPopup();

                $('#message').not('[data-placement=bottom]').not('.sticky').not(`[data-id=${annotation.id}]`).remove();
                $startscreen.fadeOut(300);
                $endscreen.fadeOut(300);

                if (preventskip) {
                    const theAnnotations = releventAnnotations
                        .filter(x => Number(x.timestamp) < Number(annotation.timestamp)
                            && x.completed == false && x.hascompletion == 1 && x.timestamp >= start);
                    if (theAnnotations.length > 0) {
                        // Sort by timestamp.
                        theAnnotations.sort((a, b) => a.timestamp - b.timestamp); // Sort by timestamp.
                        const theAnnotation = theAnnotations[0];
                        // Remove theAnnotation.id from the viewedAnno and run the interaction.
                        viewedAnno = viewedAnno.filter(x => x != theAnnotation.id);
                        await player.seek(theAnnotation.timestamp - 1);
                        Toast.add(await getString('youmustcompletethistaskfirst', 'mod_interactivevideo'), {
                            type: 'danger'
                        });
                        return;
                    }
                }

                // If the annotation has displayoptions == 'side' and it is already run, then we don't need to run it again.
                // But we need to show the message.
                if (annotation.displayoptions == 'side' && $(`.sidebar-nav-item[data-id=${annotation.id}]`).length > 0 && !force) {
                    if (!$body.hasClass('hassidebar')) {
                        // Toggle the drawer.
                        $('#annotation-toggle').trigger('click');
                    }
                    $(`.sidebar-nav-item[data-id=${annotation.id}]`).trigger('click');
                } else {
                    activityType = ctRenderer[annotation.type];
                    setTimeout(() => {
                        activityType.runInteraction(annotation);
                        // In case there is an active interaction, trigger the interactionclose event.
                        if ($('#message.active').length > 0) {
                            $('#message.active').each(function() {
                                const id = $(this).data('id');
                                if (id != annotation.id) {
                                    $(this).removeClass('active');
                                    dispatchEvent('interactionclose', {'annotation': {'id': id}});
                                }
                            });
                        }
                        dispatchEvent('interactionrun', {'annotation': annotation});
                    }, 100);
                }

            };

            /**
             * Shares a specific moment in the video by seeking to the given timestamp and playing the video.
             * If the timestamp is within the valid range, it hides the start screen, seeks to the timestamp,
             * plays the video, runs the relevant annotation interaction, and updates the progress bars.
             * Finally, it removes the timestamp parameter from the URL.
             *
             * @async
             * @function shareMoment
             * @returns {Promise<void>} A promise that resolves when the video has been successfully sought and played.
             */
            const shareMoment = async() => {
                if (!moment) {
                    return;
                }
                // Check if the url has a timestamp using url params.
                const urlParams = new URLSearchParams(window.location.search);
                urlParams.delete('t');
                const newurl = window.location.protocol
                    + '//' + window.location.host + window.location.pathname + '?' + urlParams.toString();
                window.history.replaceState(null, null, newurl);
            };

            const updateTime = async(duration) => {
                duration = Number(duration);
                if (!Number.isFinite(duration) || duration <= 0) {
                    return {start, end};
                }
                /* Only ask the server to store a window it does not have: an end never resolved (providers
                   do not always report a duration when the activity is created) or a start outside this
                   video. A start of zero is the stored default, so it is not a change and costs no request. */
                const toUpdatetime = !end || start < 0 || start >= duration;
                start = start < 0 || start >= duration ? 0 : start;
                if (toUpdatetime) {
                    /* Not awaited: nothing below reads the response, and the completion denominator already
                       treats an unresolved window as "not trimmed" before this lands. */
                    $.ajax({
                        url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
                        method: "POST",
                        dataType: "text",
                        data: {
                            action: 'update_videotime',
                            sesskey: M.cfg.sesskey,
                            id: interaction,
                            cmid: cmid,
                            courseid: course,
                            start: start,
                            end: !end || end == 0 ? duration : end,
                            contextid: M.cfg.contextid
                        }
                    });
                }
                end = !end || end == 0 || end > duration ? duration : end;
                return {start, end};
            };

            let loaded = false;
            let lookbacktime = 0;

            const onLoaded = async(reloaded = false, e = null) => {
                let $changecaption = $('#changecaption');
                if (e) {
                    const captions = e.detail.tracks;
                    if (captions && captions.length > 0) {
                        $changecaption.removeClass('d-none');
                        $changecaption.find('.dropdown-menu')
                            .html(`<a class="dropdown-item changecaption px-3" data-lang="" href="#" role="menuitem"
                     aria-current="true"><i class="bi fa-fw bi-check" aria-hidden="true"></i>`
                                + `${await getString('off', 'mod_interactivevideo')}</a>`);
                        // Track labels and codes come from the video provider, so they are set as text and attributes.
                        captions.forEach((caption, i) => {
                            const $item = $('<a class="dropdown-item changecaption text-white px-3" href="#" role="menuitem">'
                                + '<i class="bi fa-fw" aria-hidden="true"></i></a>');
                            $item.attr('data-lang', String(caption.code)).append(document.createTextNode(caption.label));
                            $changecaption.find('.dropdown-menu').append($item);
                            if (i == captions.length - 1) {
                                const lang = localStorage.getItem(`caption-${userid}`);
                                if (lang && lang.length) {
                                    // Compared, not put in a selector: a quote in a provider's code would throw.
                                    $changecaption.find('[data-lang]').filter((_, el) => el.getAttribute('data-lang') === lang)
                                        .trigger('click');
                                }
                            }
                        });
                    } else {
                        $changecaption.addClass('d-none');
                    }
                }

                if (loaded) {
                    return;
                }
                if (displayoptions.passwordprotected == 1 && player.support.password) {
                    // Remove start screen, set .video-block to d-none, #annotation-canvas remove d-none.
                    $startscreen.removeClass('d-none');
                    $('.video-block').removeClass('no-pointer bg-transparent');
                }
                loaded = true;
                // Add player to Window object.
                window.IVPLAYER = player;
                lookbacktime = Math.max(0.5, player.frequency); // How far back to look for annotations.
                // Check if the player supports playback rate and quality adjustments.
                if (player.support.playbackrate == false) {
                    $('#changerate').addClass('d-none');
                } else {
                    $('#changerate').removeClass('d-none');
                }

                if (player.support.quality == false) {
                    $('#changequality').addClass('d-none');
                } else {
                    $('#changequality').removeClass('d-none');
                }

                let duration = Number(player.totaltime);
                if (!Number.isFinite(duration) && typeof player.getDuration === 'function') {
                    duration = Number(await player.getDuration());
                }
                if (!reloaded) {
                    ({start, end} = await updateTime(duration));
                }
                totaltime = end - start;

                if (!player.live) {
                    $duration.text(convertSecondsToHMS(totaltime));
                }

                // Recalculate the ratio of the video
                let ratio = 16 / 9;
                if (!displayoptions.usefixedratio || displayoptions.usefixedratio == 0) {
                    ratio = player.aspectratio;
                }
                $videowrapper.css('padding-bottom', (1 / ratio) * 100 + '%');
                let gap = '125px';
                if ($body.hasClass('embed-mode')) {
                    if (displayoptions.hidemainvideocontrols == 1) {
                        $("#wrapper").css({
                            'width': 'calc(100dvh * ' + ratio + ')'
                        });
                    } else {
                        $("#wrapper").css({
                            'width': 'calc((100dvh - 55px) * ' + ratio + ')'
                        });
                    }
                } else {
                    if (displayoptions.hidemainvideocontrols == 1) {
                        gap = '75px';
                    }
                    $("#wrapper").css({
                        'width': 'calc((100dvh - ' + gap + ' - 2rem) * ' + ratio + ')'
                    });
                }

                $wrapper.attr('data-ratio', ratio);
                setRatioProperty($wrapper[0], ratio);
                $wrapper.attr('data-gap', gap);

                // Resize observer
                if (!reloaded) {
                    let vwrapper = document.querySelector('#video-wrapper');
                    // Optimize: Only update DOM if state changes, and debounce resize events.
                    let lastExpandVisible = null;
                    let resizeTimeout;
                    const updateExpandVisibility = () => {
                        const shouldShow = vwrapper.clientWidth > 1050;
                        if (shouldShow !== lastExpandVisible) {
                            $controller.find('#expand').toggleClass('d-none', !shouldShow);
                            lastExpandVisible = shouldShow;
                        }
                    };
                    const resizeObserver = new ResizeObserver(() => {
                        clearTimeout(resizeTimeout);
                        resizeTimeout = setTimeout(updateExpandVisibility, 100);
                    });
                    resizeObserver.observe(vwrapper);
                    // Initial check
                    updateExpandVisibility();

                    // Scroll into view #video-wrapper
                    if ($body.hasClass('embed-mode')) {
                        return;
                    }
                    $('#annotation-content')[0].scrollIntoView({behavior: "smooth", block: "end", inline: "nearest"});
                }
            };

            /** What dragging the position handle does, whatever drags it. Positions are pixels from the bar's start. */
            const seekDrag = {
                start: async(left) => {
                    const isPaused = await player.isPaused();
                    if (!isPaused) {
                        player.pause();
                    }
                    $seekhead.addClass('active');
                    $taskinfo.addClass('no-pointer-events');
                    announceClosing($('#message.active').not('[data-placement=bottom]').not('.sticky'));
                    $('#message').not('[data-placement=bottom]').not('.sticky').remove();
                    $endscreen.fadeOut(300);
                    $seek.append('<div id="position"><div id="timelabel"></div></div>');
                    let $position = $('#position');
                    $position.css('left', (left) + 'px');
                    const formattedTime = convertSecondsToHMS(left / $videoNav.width() * totaltime);
                    $position.find('#timelabel').text(formattedTime);
                },
                move: async(left) => {
                    let percentage = left / $videoNav.width();
                    let timestamp = percentage * totaltime + start;
                    await replaceProgressBars(percentage * 100);
                    $seek.find('#position').css('left', left + 'px');
                    $seek.find('#position #timelabel').text(convertSecondsToHMS(timestamp - start));
                    await player.seek(timestamp);
                },
                stop: () => {
                    // Reset the launched annotation.
                    lastrun = null;
                    viewedAnno = [];
                    setTimeout(function() {
                        $taskinfo.removeClass('no-pointer-events');
                    }, 200);
                    setTimeout(function() {
                        $('#seekhead').removeClass('active');
                        $seek.find('#position').remove();
                    }, 1000);
                    player.play();
                },
            };

            /** Let a finger or a pen drag the position handle: jQuery UI's draggable listens to the mouse alone. */
            const dragSeekheadByTouch = () => {
                const handle = $seekhead[0];
                let pointer = null;
                const leftOf = (e) => {
                    const bar = $videoNav[0].getBoundingClientRect();
                    return Math.min(Math.max(e.clientX - bar.left, 0), bar.width);
                };
                const release = (e) => {
                    if (e.pointerId === pointer) {
                        pointer = null;
                        seekDrag.stop();
                    }
                };
                handle.addEventListener('pointerdown', (e) => {
                    // The classes that refuse a click on the bar refuse a drag as well.
                    if (e.pointerType === 'mouse' || pointer !== null || $videoNav.is('.no-click, .no-pointer-events')) {
                        return;
                    }
                    e.preventDefault();
                    pointer = e.pointerId;
                    handle.setPointerCapture(pointer);
                    seekDrag.start(leftOf(e));
                });
                handle.addEventListener('pointermove', (e) => {
                    if (e.pointerId === pointer) {
                        seekDrag.move(leftOf(e));
                    }
                });
                handle.addEventListener('pointerup', release);
                handle.addEventListener('pointercancel', release);
            };

            /**
             * Initializes the video player and its controls when the player is ready.
             *
             * This function performs the following tasks:
             * - Checks if the player supports playback rate and quality adjustments, and updates the UI accordingly.
             * - Sets the background image of the start screen if a poster image is available.
             * - Adjusts the background of the video block to be transparent.
             * - Retrieves the video duration and updates the end time if necessary.
             * - Calculates the total playback time and updates the duration display.
             * - Recalculates the aspect ratio of the video and updates the video wrapper's padding.
             * - Sets the player as ready and focuses on the start button.
             * - Initializes the seek head draggable functionality, allowing users to seek through the video.
             *
             * @async
             * @function onReady
             * @param {boolean} reloaded Whether the video is being reloaded.
             * @param {boolean} main Whether the video is the default video.
             * @returns {Promise<void>} A promise that resolves when the player is fully initialized and ready.
             */
            const onReady = async(reloaded = false, main = false) => {
                if ((window.braveEthereum || window.braveSolana) && !player.allowAutoplay) {
                    player.destroy();
                    Toast.add(await getString('braveautoplay', 'mod_interactivevideo'), {
                        type: 'danger',
                        autohide: false,
                    });
                    setTimeout(() => {
                        $('#toast-0').css('margin-top', '70px');
                        $('#interactivevideo-container').addClass('no-pointer-events');
                    }, 500);
                    return;
                }

                if (!reloaded) {
                    player.pause();
                    const isPaused = await player.isPaused();
                    if (!isPaused) {
                        if (!player.live) {
                            await player.seek(start);
                        }
                        onReady();
                        return;
                    }
                }

                if (!loaded) {
                    await onLoaded(reloaded);
                }

                if (player.audio) {
                    $annotationcanvas.addClass('bg-black');
                }

                // Explanation: YT shows annoying related videos if the player is large enough when the script is loading.
                // So we're tricking it by hiding the canvas which also hides the #player first
                // and only shows it when player is ready.
                $("#annotation-canvas").removeClass('w-0 d-none');
                $(".video-block").css('background', 'transparent');
                if (displayoptions.useoriginalvideocontrols == 0) {
                    $(".video-block").removeClass('no-pointer');
                }

                if (!reloaded) {
                    await getAnnotations();
                } else {
                    if (main) {
                        await renderAnnotationItems(releventAnnotations, start, end - start);
                    } else {
                        await renderAnnotationItems([], start, end - start);
                    }
                }

                if (player.live) {
                    // Remove the slash.
                    $currenttime.next().removeClass('d-md-inline');
                    $currenttime.removeClass('d-md-inline');
                    $duration.text(await getString('live', 'mod_interactivevideo'));
                    $remainingtime.text(await getString('live', 'mod_interactivevideo'));
                    $taskinfo.addClass('no-pointer-events');
                    end = Number.MAX_SAFE_INTEGER;
                    // Progress 100%.
                    replaceProgressBars(100);
                    return;
                } else {
                    $currenttime.next().addClass('d-md-inline');
                    $currenttime.addClass('d-md-inline');
                }

                if (!reloaded) {
                    $seekhead.draggable({
                        'containment': '#video-nav',
                        'axis': 'x',
                        'cursor': 'col-resize',
                        'start': (event, ui) => seekDrag.start(ui.position.left),
                        'drag': (event, ui) => seekDrag.move(ui.position.left),
                        'stop': () => seekDrag.stop(),
                    });
                    dragSeekheadByTouch();

                    dispatchEvent('timeupdate', {'time': start}); // Dispatch the timeupdate event with the start time.
                }
            };

            /**
             * Handles the event when the video player is paused.
             *
             * This function performs the following actions:
             * - Checks if the player is ready. If not, it exits early.
             * - Clears the interval timer.
             * - Updates the play/pause button icon to indicate 'play'.
             * - Sets the tooltip of the play/pause button to 'play'.
             */
            let lastSaved;
            /**
             * Persist lastviewed synchronously (safe for page unload).
             *
             * @param {number} time Observed playback time in seconds.
             * @param {Object} [options]
             * @param {boolean} [options.force=false] Skip the 5-second throttle.
             * @returns {boolean} Whether a save was sent.
             */
            const saveWatchedPoint = (time, options = {}) => {
                const force = options.force === true;
                if (!playerReady || player.live || subvideo) {
                    return false;
                }
                const watchedpoint = Math.round(Number(time));
                if (!Number.isFinite(watchedpoint)) {
                    return false;
                }
                if (!force && ((Math.abs(watchedpoint - lastSaved) < 5 && watchedpoint != Math.round(end))
                    || watchedpoint < start + 5)) {
                    return false;
                }
                // A guest or a preview has no completion row (id 0, which the server answers without a write).
                // A forced save that repeats the stored point is skipped: that is the second unload event of
                // one close, or a hide with no progress. Compare values, never latch after the first leave:
                // with pauseonblur off most players keep playing in a hidden tab, and a close from there
                // must still record how far it got.
                if (!Number(completionid) || (force && watchedpoint === lastSaved)) {
                    return false;
                }
                lastSaved = watchedpoint;
                fetch(M.cfg.wwwroot + '/mod/interactivevideo/ajax.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: new URLSearchParams({
                        action: 'update_watchedpoint',
                        sesskey: M.cfg.sesskey,
                        completionid: completionid,
                        watchedpoint: watchedpoint,
                        contextid: M.cfg.contextid
                    }).toString(),
                    keepalive: true
                });
                return true;
            };

            const onPaused = async(savepoint = false, knownTime = null) => {
                if (!playerReady) {
                    return;
                }
                showPlayState(false);
                if (player.live) {
                    return;
                }
                cancelAnimationFrame(playingInterval);
                // Save watched progress to database.
                // We don't save the progress of the subvideo.
                if (subvideo) {
                    return;
                }
                if (savepoint || $body.hasClass('embed-mode') || $body.hasClass('iframe')
                    || $body.hasClass('mobileapp') || navigator.userAgent.includes('MoodleMobile') || $body.hasClass('embed')) {
                    if (knownTime !== null && Number.isFinite(Number(knownTime))) {
                        saveWatchedPoint(knownTime, {force: savepoint});
                        return;
                    }
                    let t = await player.getCurrentTime();
                    saveWatchedPoint(t);
                }
            };

            let videoEnded = false;
            // Whether the video has played at all on this page; the start screen stays until then.
            let videoStarted = false;
            /**
             * Handles the end of the video playback.
             *
             *
             * @returns {void}
             *
             * This function performs the following actions:
             * - Checks if the player is ready.
             * - Updates the UI to show the end screen and restart button.
             * - Clears the interval and pauses the player.
             * - Updates the play/pause button to show the play icon.
             */
            const onEnded = async() => {
                if (!playerReady) {
                    return;
                }
                if (videoEnded || player.live) {
                    return;
                }

                let isPlaying = await player.isPlaying();
                if (isPlaying) {
                    player.pause();
                    onEnded(); // Repeat until player is paused.
                    return;
                }

                onPaused(); // Run the onPaused function to save the last watched point.

                dispatchEvent('timeupdate', {'time': end});
                $('#restart').removeClass('d-none').fadeIn(300);
                $endscreen.removeClass('d-none').fadeIn(300);
                // An interaction still open at the bottom or side keeps the focus.
                focusIfFree($endscreen, '#controller');
                dispatchEvent('ended', {'time': end});
                replaceProgressBars(100);
                videoEnded = true;
                viewedAnno = [];

                // Update the timeended field in the database if it is not already set.
                // Guest and preview progress has no persistent completion record.
                if (!timeended && Number.isInteger(Number(completionid)) && Number(completionid) > 0) {
                    $.ajax({
                        url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
                        method: "POST",
                        dataType: "text",
                        data: {
                            action: 'update_timeended',
                            sesskey: M.cfg.sesskey,
                            completionid: completionid,
                            contextid: M.cfg.contextid,
                            courseid: course,
                            interactivevideo: interaction,
                            userid: userid,
                            updatestate: extendedcompletion && JSON.parse(extendedcompletion).watchtillend == 1 ? 1 : 0,
                        },
                        success: function(data) {
                            try {
                                data = JSON.parse(data);
                            } catch {
                                return;
                            }
                            if (data) {
                                timeended = true;
                                dispatchEvent('completionupdated', {
                                    response: JSON.stringify({
                                        overallcomplete: data.overallcomplete,
                                    })
                                });
                            }
                        }
                    });
                }
            };

            // Hidden-tab position enforcement. Pausing on blur is not enough on its own: the
            // learner can still scrub from Chrome's global media controls, the OS media overlay or
            // hardware media keys, none of which require the tab to be focused.
            let lastKnownTime = 0; // Freshest observed time, readable without awaiting the provider.
            let hiddenAtTime = null; // Position frozen while the tab is hidden; null when visible.
            let programmaticSeek = false; // True while a seek the plugin itself started is in flight.
            let programmaticSeekTimer = null;
            let pendingRestoreTime = null; // One-shot re-check on the first playing tick after return.
            let restoring = false; // Re-entrancy guard: a restore must not trigger another restore.

            /**
             * Handles the seek event for the video player.
             *
             * @param {number} t - The time to seek to. If not provided, the current time of the player will be used.
             * @returns {Promise<void>} - A promise that resolves when the seek operation is complete.
             */
            const onSeek = async(t) => {
                if (!playerReady) {
                    return;
                }
                if (player.live) {
                    return;
                }
                if (t) {
                    t = Number(t);
                } else {
                    t = await player.getCurrentTime();
                }
                lastKnownTime = Number(t) || 0;
                if (!firstPlay) {
                    // If seeking before the first play, then we need to set the resumetime to the current time.
                    window.resumetime = t;
                }
                if (t > start && t < end) {
                    $endscreen.addClass('d-none');
                    // The seek to the resume point comes before the first play: the start screen keeps its button.
                    if (videoStarted) {
                        $startscreen.addClass('d-none');
                    }
                }
                const percentage = (t - start) / (totaltime) * 100;
                replaceProgressBars(percentage);
                dispatchEvent('timeupdate', {'time': t});
                // Reset the launched annotation to include only the ones that are before the current time.
                viewedAnno = [];
                releventAnnotations.forEach(x => {
                    if (Number(x.timestamp) < t) {
                        viewedAnno.push(Number(x.id));
                    }
                });
                // If lastrun timestamp is greater than t, then we need to reset it.
                if (lastrun && releventAnnotations.find(x => x.id == lastrun).timestamp > t) {
                    lastrun = null;
                }
            };

            let visualized = false;
            let playingInterval = null;
            let firstPlay = false;
            /**
             * Handles the 'playing' event of the video player.
             * This function is triggered when the video is playing and performs various actions such as:
             * - Resetting the annotation content.
             * - Handling fullscreen mode for mobile themes.
             * - Hiding modals and messages.
             * - Updating the play/pause button state.
             * - Managing the video progress and annotations.
             *
             * @async
             * @function onPlaying
             * @returns {Promise<void>} A promise that resolves when the function completes.
             */
            const onPlaying = async() => {
                // Reset the annotation content.
                if (!playerReady) {
                    return;
                }

                if (player.live) {
                    return;
                }

                if (!firstPlay) {
                    dispatchEvent('iv:playerStart');
                    replaceProgressBars(window.resumetime ? (window.resumetime - start) / totaltime * 100 : 0);
                    viewedAnno = [];
                    firstPlay = true;
                    if (window.resumetime && window.resumetime > start && window.resumetime < end) {
                        if (player.allowAutoplay) {
                            await player.seek(window.resumetime);
                        } else {
                            await player.pause();
                            await player.seek(window.resumetime);
                            player.play();
                        }
                    }
                    player.unMute();
                    dispatchEvent('iv:playerStarted');
                }

                // eslint-disable-next-line complexity
                const intervalFunction = async function() {
                    const isPlaying = await player.isPlaying();
                    const isEnded = await player.isEnded();
                    const isPaused = await player.isPaused();
                    if (isEnded) {
                        onEnded();
                        return;
                    }
                    if (isPaused) {
                        onPaused();
                        return;
                    }
                    if (!isPlaying) {
                        if (player.type == 'spotify' || player.type == 'rutube' || player.type == 'yt') {
                            player.pause();
                            cancelAnimationFrame(playingInterval);
                        }
                        return;
                    }

                    let t = await player.getCurrentTime();
                    t = Number(t);

                    if (t > end) {
                        onEnded();
                        return;
                    }

                    videoEnded = false;
                    lastKnownTime = t;

                    dispatchEvent('timeupdate', {'time': t});

                    const time = Number(t.toFixed(2));
                    // If it is the same annotation we just run, then we don't need to run it again.
                    let percentagePlayed = (t - start) / totaltime;
                    percentagePlayed = percentagePlayed > 1 ? 1 : percentagePlayed;
                    replaceProgressBars(percentagePlayed * 100);

                    if (subvideo) {
                        return;
                    }

                    const theAnnotation = releventAnnotations.find(x => (((t - lookbacktime).toFixed(2) <= x.timestamp
                        && (t + player.frequency).toFixed(2) >= x.timestamp) || time == x.timestamp) &&
                        x.id != 0 && !viewedAnno.includes(Number(x.id)));

                    if (theAnnotation) {
                        viewedAnno = [];
                        releventAnnotations.forEach(x => {
                            if (Number(x.timestamp) < t) {
                                viewedAnno.push(Number(x.id));
                            }
                        });

                        $interactionNav.find('.annotation[data-id="' + theAnnotation.id + '"] .item').trigger('mouseover')
                            .addClass('active');
                        BsPlugin.showTooltips($interactionNav
                            .find(`.annotation[data-id="${theAnnotation.id}"] [data${bsAffix}-toggle=tooltip]`));
                        setTimeout(function() {
                            $interactionNav.find('.annotation[data-id="' + theAnnotation.id + '"] .item')
                                .trigger('mouseout').removeClass('active');
                            BsPlugin.hideTooltips($interactionNav
                                .find(`.annotation[data-id="${theAnnotation.id}"] [data${bsAffix}-toggle=tooltip]`));
                        }, 2000);

                        if (lastrun && theAnnotation.id == lastrun) {
                            return;
                        }
                        // If in preview mode, don't run the interaction.
                        if (isPreviewMode) {
                            return;
                        }
                        // Run the interaction if it isn't complete or rerunnable.
                        if (!theAnnotation.completed || theAnnotation.rerunnable) {
                            replaceProgressBars((theAnnotation.timestamp - start) / totaltime * 100);
                            if (time < theAnnotation.timestamp - player.frequency) {
                                await player.seek(theAnnotation.timestamp);
                            }
                            const advancedsettings = JSON.parse(theAnnotation.advanced || '{}');
                            if (advancedsettings.autolaunch != 0) { // For backward support, we're not using autolaunch == 1;
                                runInteraction(theAnnotation);
                            } else { // If not autolaunch, we're putting it in the viewedAnno to avoid running it again.
                                viewedAnno.push(Number(theAnnotation.id));
                            }
                        } else {
                            if (theAnnotation.completed) {
                                if (time < theAnnotation.timestamp - player.frequency) {
                                    await player.seek(theAnnotation.timestamp);
                                }
                                viewedAnno.push(Number(theAnnotation.id));
                            }
                        }
                    }
                };

                if (player.useAnimationFrame) {
                    const animate = async() => {
                        const isPlaying = await player.isPlaying();
                        if (isPlaying) {
                            intervalFunction();
                            playingInterval = requestAnimationFrame(animate);
                        }
                    };
                    playingInterval = requestAnimationFrame(animate);
                } else {
                    const isPlaying = await player.isPlaying();
                    if (isPlaying) {
                        intervalFunction();
                    }
                }
            };

            const onPlay = async() => {
                if (!playerReady) {
                    return;
                }
                videoStarted = true;
                $body.removeClass('disablekb');
                // Initialize the player visualizer for html5 audio.
                if (player.audio && !visualized) {
                    player.visualizer();
                    visualized = true;
                }
                // Force fullscreen for mobile themes and mobile devices.
                if ($body.hasClass('mobiletheme') && !$wrapper.hasClass('fullscreen')) {
                    $("#fullscreen").trigger('click');
                }

                showPlayState(true);

                announceClosing($('#message.active'));

                BsPlugin.closeInteractionPopup();
                $('#message').not('[data-placement=bottom]').not('.sticky').remove();

                if (!videoEnded) {
                    $endscreen.fadeOut(300);
                    $startscreen.fadeOut(300);
                    $('#restart').addClass('d-none');
                } else {
                    viewedAnno = [];
                }

                // Autohide controls if $videowrapper is not hovered after 5 seconds.
                if (displayoptions.autohidecontrols == 1
                    && !$body.hasClass('embed-mode') && !$body.hasClass('mobileapp') && !$body.hasClass('iframe')) {
                    setTimeout(function() {
                        if (!$videowrapper.is(':hover')) {
                            $controller.addClass('fadeOut');
                        }
                    }, 5000);
                }
            };

            // Implement the player.
            PlayerLoader.load(vtype, url, function(VideoPlayer) {
                player = new VideoPlayer();
                player.poster = $('#posterimagehidden').attr('src');
                player.doptions = doptions;
                player.title = $('#titlehidden').val();
                if (displayoptions.passwordprotected == 1 && player.support.password) {
                    // Remove start screen, set .video-block to d-none, #annotation-canvas remove d-none.
                    $startscreen.addClass('d-none');
                    $('.video-block').addClass('no-pointer bg-transparent');
                    $annotationcanvas.removeClass('d-none w-0');
                }
                player.load(url,
                    start,
                    end,
                    {
                        'showControls': displayoptions.useoriginalvideocontrols == 1,
                        'customStart': true,
                        'preload': false,
                        'autoplay': displayoptions.autoplay == 1,
                        'passwordprotected': displayoptions.passwordprotected == 1 && player.support.password,
                        // The tracks extracted from an uploaded video's embedded captions; html5video alone reads them.
                        'captions': inlinePayload('ivinitcaptions'),
                    });
            });

            // Move toast-wrapper to the #wrapper element so it can be displayed on top of the video in fullscreen mode.
            let $toast = $('.toast-wrapper').detach();
            $wrapper.append($toast);

            // The side panels are fixed, but Popper still fits their dropdowns inside #page, which stops at the
            // panel. A dropdown reads these settings only when created, which may have happened already.
            const [boundaryAttr, boundaryValue] = isBS5 ? ['data-bs-popper-config', JSON.stringify({
                modifiers: ['preventOverflow', 'flip'].map((name) => ({name, options: {boundary: 'viewport'}}))
                    .concat({name: 'offset', options: {offset: [0, 2]}}),
            })] : ['data-boundary', 'viewport'];
            const useViewportBoundary = (e) => {
                const $toggle = $(e.target).closest(`.iv-sidebar [data${bsAffix}-toggle="dropdown"]`);
                if ($toggle.length && !$toggle.attr(boundaryAttr)) {
                    $toggle.attr(boundaryAttr, boundaryValue);
                    BsPlugin.disposeDropdowns($toggle);
                }
            };
            document.addEventListener('pointerdown', useViewportBoundary, true);
            document.addEventListener('keydown', useViewportBoundary, true);

            /**
             * Say that the controls wait for the open interaction.
             */
            const refuseUntilCompleted = async() => {
                Toast.add(await getString('youmustcompletethistaskfirst', 'mod_interactivevideo'), {
                    type: 'danger'
                });
            };

            // The refusal comes before the control's own handler: the style sheet stops the mouse alone, and Enter
            // on a focused control is a click as well.
            document.addEventListener('click', (e) => {
                // The native click after a jQuery trigger: its handlers have run, the one below included.
                if ($.event.triggered === 'click' || !(e.target instanceof Element) || !e.target.closest('.completion-required')) {
                    return;
                }
                e.preventDefault();
                e.stopImmediatePropagation();
                refuseUntilCompleted();
            }, true);

            $(document).on('click', '.completion-required', function(e) {
                e.preventDefault();
                e.stopImmediatePropagation();
                refuseUntilCompleted();
            });

            const handleUnskippable = async(t) => {
                // Handle unskippable interactions.
                if (!t) {
                    t = await player.getCurrentTime();
                }
                if (!t) {
                    return false;
                }
                if (releventAnnotations) {
                    const theAnnotations = releventAnnotations.filter(x => Number(x.timestamp) < Number(t.toFixed(2))
                        && x.completed == false && JSON.parse(x.advanced || '{}').advskippable == 0 && x.hascompletion == 1
                        && x.timestamp >= start);
                    if (theAnnotations.length > 0) {
                        // Sort by timestamp.
                        theAnnotations.sort((a, b) => a.timestamp - b.timestamp);
                        const theAnnotation = theAnnotations[0];
                        // Remove theAnnotation.id from the viewedAnno and run the interaction.
                        viewedAnno = viewedAnno.filter(x => x != theAnnotation.id);
                        await player.seek(theAnnotation.timestamp - 1);
                        Toast.add(await getString('youmustcompletethistaskfirst', 'mod_interactivevideo'), {
                            type: 'danger'
                        });
                        replaceProgressBars((theAnnotation.timestamp - start) / totaltime * 100);
                        return true;
                    }
                }
                return false;
            };

            $(document).on('timeupdate', async function(e) {
                if (!playerReady || isPreviewMode || player.live) {
                    return;
                }
                const t = e.originalEvent.detail.time;
                if (preventskip && releventAnnotations) {
                    // Check if there is any uncompleted activity before the current time.
                    const theAnnotations = releventAnnotations.filter(x => Number(x.timestamp) < Number(t.toFixed(2))
                        && x.completed == false && x.hascompletion == 1 && x.timestamp >= start);
                    if (theAnnotations.length > 0) {
                        // Sort by timestamp.
                        theAnnotations.sort((a, b) => a.timestamp - b.timestamp);
                        const theAnnotation = theAnnotations[0];
                        // Remove theAnnotation.id from the viewedAnno and run the interaction.
                        viewedAnno = viewedAnno.filter(x => x != theAnnotation.id);
                        await player.seek(theAnnotation.timestamp - 1);
                        Toast.add(await getString('youmustcompletethistaskfirst', 'mod_interactivevideo'), {
                            type: 'danger'
                        });
                        replaceProgressBars((theAnnotation.timestamp - start) / totaltime * 100);
                        return;
                    }
                }
                handleUnskippable(t);
            });

            // Handle the refresh button:: allowing user to refresh the content
            $(document).on('click', '#message #refresh', function(e) {
                e.preventDefault();
                e.stopImmediatePropagation();
                BsPlugin.hideTooltips($(this));
                const id = $(this).data('id');
                const annotation = releventAnnotations.find(x => x.id == id);
                // The listeners read the message, so they are told before it goes, or after it as in announceClosing().
                const $message = $(this).closest('#message');
                if (annotation.completed && annotation.answerslogged !== false) {
                    $message.remove();
                }
                dispatchEvent('interactionrefresh', {'annotation': annotation});
                $message.remove();
                runInteraction(annotation, true);
            });

            /**
             * The aspect ratio the player is laid out at.
             *
             * @returns {Number}
             */
            const playerRatio = () => {
                if (!displayoptions.usefixedratio || displayoptions.usefixedratio == 0) {
                    return player.aspectratio;
                }
                return 16 / 9;
            };

            /**
             * Lay the player out for the fullscreen state, whichever way it was entered.
             *
             * Absolute, never a toggle: the state can be reported by the browser's own exit as well
             * as by the button.
             *
             * @param {Boolean} on Whether the wrapper is now fullscreen
             */
            const applyFullscreenState = (on) => {
                $wrapper.toggleClass('fullscreen', on);
                $('#interactivevideo-container').toggleClass('fullscreen', on);
                $('#fullscreen').toggleClass('active', on).attr('aria-pressed', on ? 'true' : 'false');
                $wrapper.find('#fullscreen i').toggleClass('bi-fullscreen', !on).toggleClass('bi-fullscreen-exit', on);
                if (on) {
                    $videowrapper.css('padding-bottom', '0');
                    BsPlugin.createTooltips($wrapper.find(`[data${bsAffix}-toggle="tooltip"]`), {
                        container: '#wrapper',
                        boundary: 'window',
                    });
                    $controller.addClass('bg-black').removeClass('bg-dark');
                } else {
                    $videowrapper.css('padding-bottom', (1 / playerRatio()) * 100 + '%');
                    $controller.addClass('bg-dark').removeClass('bg-black');
                }
            };

            const fullscreen = Fullscreen.create(document.getElementById('wrapper'), applyFullscreenState);

            // Handle video control events:: fullscreen toggle.
            $(document).on('click', '#fullscreen', function(e) {
                e.preventDefault();
                if (!playerReady) {
                    return;
                }
                // A landscape video may lock a phone to landscape (Android only, in real fullscreen).
                fullscreen.toggle(playerRatio() > 1);
            });

            // Actions that can move the playback position from outside the page.
            const MEDIA_SEEK_ACTIONS = ['seekto', 'seekbackward', 'seekforward', 'previoustrack', 'nexttrack'];

            /**
             * Suppress or restore seeking from the browser and OS media controls.
             *
             * Registering a no-op handler makes the browser stop performing its own default action,
             * which is what actually blocks the media-hub scrubber. Passing null does the opposite:
             * it removes our handler and hands seeking back to the browser, so it is the right way
             * to restore normal behaviour when the learner returns.
             *
             * This only reaches media living in this document (html5video, mux). The iframe players
             * own their own media session in the embedded document, so for them this is a no-op and
             * the revert paths below are what does the work.
             *
             * @param {boolean} suppress
             */
            const suppressOsSeeking = (suppress) => {
                if (!('mediaSession' in navigator) || typeof navigator.mediaSession.setActionHandler !== 'function') {
                    return;
                }
                MEDIA_SEEK_ACTIONS.forEach(action => {
                    try {
                        navigator.mediaSession.setActionHandler(action, suppress ? () => {
                            // Deliberately empty: swallow the request.
                        } : null);
                    } catch (e) {
                        // Action unsupported in this browser; there is nothing to suppress.
                    }
                });
            };

            /**
             * Flag the next iv:playerSeek as one the plugin started itself.
             *
             * Every player emits iv:playerSeekStart from inside its own seek() and nowhere else, so
             * subscribing to it distinguishes our seeks from a learner scrubbing the provider's own
             * controls, without having to wrap the many player.seek() call sites.
             */
            const markProgrammaticSeek = () => {
                programmaticSeek = true;
                clearTimeout(programmaticSeekTimer);
                // Some players never emit the confirming seek - seeking to the current position is a
                // no-op for yt - so the flag must not be able to stay armed indefinitely and let a
                // later learner-initiated seek through.
                programmaticSeekTimer = setTimeout(() => {
                    programmaticSeek = false;
                }, 1500);
            };

            /**
             * How far the reported time may drift before it counts as a seek.
             *
             * @returns {number}
             */
            const seekTolerance = () => Math.max(1, (player.frequency || 0.25) * 2);

            /**
             * Put the head back where it was when the tab was hidden.
             *
             * @param {number} time
             * @returns {Promise<void>}
             */
            const restorePosition = async(time) => {
                if (restoring || !playerReady || player.live || !Number.isFinite(Number(time))) {
                    return;
                }
                restoring = true;
                // Never restore behind the clip start, which also covers the case where the tab was
                // hidden before playback began and no time had been observed yet. The 0.01 floor is
                // because RuTube's seek() early-returns on a falsy time, dropping a restore to 0.
                const target = Math.max(Number(time), Number(start) || 0, 0.01);
                markProgrammaticSeek();
                await player.seek(target);
                lastKnownTime = target;
                // Position first, then pause: pause() is void for most players and must not be
                // awaited as though it settles once the provider has actually stopped.
                player.pause();
                // Released on a short delay so the provider's own follow-up seeked event, which some
                // players emit more than once per seek, cannot be read as a fresh learner seek.
                setTimeout(() => {
                    restoring = false;
                }, 500);
            };

            /**
             * Correct the position if it moved away from the value captured on hide.
             *
             * @param {number} expected
             * @returns {Promise<boolean>} Whether a correction was applied.
             */
            const correctDrift = async(expected) => {
                if (!playerReady || player.live || !Number.isFinite(Number(expected))) {
                    return false;
                }
                const now = Number(await player.getCurrentTime());
                if (Number.isFinite(now) && Math.abs(now - expected) <= seekTolerance()) {
                    return false;
                }
                await restorePosition(expected);
                return true;
            };

            $(document).on('visibilitychange', async function() {
                if (!playerReady || player.live || subvideo) {
                    return;
                }
                if (document.visibilityState == 'hidden') {
                    // Pause video when the tab is not visible and the pauseonblur option is enabled.
                    if (displayoptions.pauseonblur && displayoptions.pauseonblur == 1) {
                        // Captured synchronously on purpose: getCurrentTime() is a cross-origin round
                        // trip for most providers, and awaiting it here would let a seek land first
                        // and be recorded as the original position. Only meaningful once playback has
                        // begun; before that the resume position is still being resolved.
                        hiddenAtTime = firstPlay ? lastKnownTime : null;
                        player.pause();
                        onPaused(true, hiddenAtTime !== null ? hiddenAtTime : lastKnownTime);
                        suppressOsSeeking(true);
                    } else {
                        saveWatchedPoint(lastKnownTime, {force: true});
                    }
                } else if (displayoptions.pauseonblur && displayoptions.pauseonblur == 1) {
                    suppressOsSeeking(false);
                    const expected = hiddenAtTime;
                    hiddenAtTime = null;
                    if (expected !== null) {
                        const corrected = await correctDrift(expected);
                        // Several players report a cached time that only refreshes on a provider
                        // timeupdate, which never arrives while the video is paused and hidden.
                        // The read above can therefore echo back the captured value even though
                        // the head moved, so re-check once on the first real playing tick.
                        pendingRestoreTime = corrected ? null : expected;
                    }
                }
            });

            // Handle player size change event.
            $(document).on('click', '#controller #expand', function(e) {
                e.preventDefault();
                $body.toggleClass('limited-width');
                localStorage.setItem('limitedwidth', $body.hasClass('limited-width'));
                $(this).find('i').toggleClass('bi-square bi-file');
            });

            // Handle share this moment event.
            $(document).on('click', '#controller #share', async function(e) {
                e.preventDefault();
                e.stopImmediatePropagation();
                let time = await player.getCurrentTime();
                const url = window.location.href;
                let shareurl = url + (url.indexOf('?') > 0 ? '&' : '?') + 't=' + Math.round(time);
                // Remove the embed parameter if it exists.
                shareurl = shareurl.replace(/&embed=1/g, '');
                // Add shareurl to clipboard.
                await navigator.clipboard.writeText(shareurl);
                const copied = await getString('copiedtoclipboard', 'mod_interactivevideo');
                Toast.add(copied, {
                    type: 'success',
                    autohide: true,
                    delay: 2000,
                });
            });

            // Display time when user hover on the progress bar.
            $(document).on('mouseenter', '#video-nav #seek', function(e) {
                if (!playerReady) {
                    return;
                }
                $(this).append('<div id="position"><div id="timelabel"></div></div>');
                let $position = $('#position');
                const parentOffset = $(this).offset();
                const relX = e.pageX - parentOffset.left;

                $position.css('left', (relX) + 'px');
                const percentage = relX / $(this).width();
                const time = percentage * totaltime;
                const formattedTime = convertSecondsToHMS(time);
                $position.find('#timelabel').text(formattedTime);
            });

            $(document).on('mousemove', '#video-nav #seek', function(e) {
                if (!playerReady) {
                    return;
                }
                const parentOffset = $(this).offset();
                const relX = e.pageX - parentOffset.left;
                const percentage = relX / $(this).width();
                const time = percentage * totaltime;
                const formattedTime = convertSecondsToHMS(time);
                $('#position').css('left', (relX) + 'px');
                $('#position #timelabel').text(formattedTime);
            });

            $(document).on('mouseleave', '#video-nav #seek', function() {
                $('#position').remove();
            });

            // Handle annotation click event:: when user click on the annotation on the progress bar
            $(document).on('click', '#interactions-nav .annotation, #video-nav .annotation', async function(e) {
                e.preventDefault();
                e.stopImmediatePropagation();
                const timestamp = $(this).data('timestamp');

                let hasSkippable = await handleUnskippable(timestamp);
                if (hasSkippable) {
                    return;
                }

                // Neither class stops the keyboard or the chapter list, which reach this handler without a pointer.
                if ($(this).is('.no-click, .no-pointer-events')) {
                    // Add a tooltip that seeking is disabled.
                    Toast.add(await getString('youcannotviewthisannotationyet', 'mod_interactivevideo'), {
                        type: 'danger'
                    });
                    return;
                }
                $loader.fadeIn(300);
                const currenttime = await player.getCurrentTime();
                if (currenttime == timestamp && lastrun) {
                    $loader.fadeOut(300);
                    return;
                }
                lastrun = null;
                const isPaused = await player.isPaused();
                if (!isPaused) {
                    player.pause();
                }
                await replaceProgressBars((timestamp - start) / totaltime * 100);
                await player.seek(Number(timestamp));
                const id = $(this).data('id');
                const theAnnotation = releventAnnotations.find(x => x.id == id);
                runInteraction(theAnnotation);
                $loader.fadeOut(300);
                // Clear the viewed annotations that are after this timestamp.
                const preceedingAnno = releventAnnotations.filter(x => x.timestamp < timestamp).map(x => Number(x.id));
                viewedAnno = preceedingAnno;
                viewedAnno.push(id);
                // Concatenate the preceeding annotations.
                viewedAnno = [...new Set(viewedAnno)];
            });

            // Handle seeking event:: when user click on the progress bar
            $(document).on('click', '#seek', async function(e) {
                if (!playerReady) {
                    return;
                }
                e.preventDefault();
                e.stopImmediatePropagation();
                if ($videoNav.hasClass('no-click')) {
                    // Add a tooltip that seeking is disabled.
                    Toast.add(await getString('seekingdisabled', 'mod_interactivevideo'), {
                        type: 'danger'
                    });
                    return;
                }
                $startscreen.fadeOut(300);
                $endscreen.fadeOut(300);
                const parentOffset = $(this).offset();
                const relX = e.pageX - parentOffset.left;
                const percentage = relX / $(this).width();
                await replaceProgressBars(percentage * 100);
                $loader.fadeIn(300);
                await player.seek((percentage * totaltime) + start);
                const isPlaying = await player.isPlaying();
                if (!isPlaying || videoEnded) {
                    await player.play();
                }
                viewedAnno = [];
                setTimeout(() => {
                    // Remove the position.
                    $('#position').remove();
                    $loader.fadeOut(300);
                }, 300);
            });

            // Handle video control events:: play
            $(document).on('click', '#start-screen #play', async function(e) {
                e.preventDefault();
                if ($(this).hasClass('reload')) {
                    location.reload();
                    return;
                }
                // Autoplay presses this button for the learner, and a browser may still refuse the play: the start
                // screen then stays, with its button, until the video reports that it plays (onPlay hides it).
                if (e.originalEvent) {
                    $startscreen.find('.h1').addClass('trantohide');
                    $startscreen.fadeOut(300);
                    $(this).addClass('d-none');
                }
                $videoNav.removeClass('d-none');
                try {
                    player.play();
                } catch (error) {
                    // Do nothing.
                }
            });

            // Handle video control events:: restart
            $(document).on('click', '#end-screen #restart', async function(e) {
                e.preventDefault();
                dispatchEvent('iv:playerRestart');
                announceClosing($('#message.active'), true);
                // By attribute, since $('#message') is the first one alone.
                $('[id="message"]').remove();
                // Remove sidebar/drawer.
                if ($body.hasClass('hassidebar')) {
                    $('#annotation-toggle').trigger('click');
                    $body.removeClass('hassidebar');
                    $('.iv-sidebar').addClass('hide');
                }
                // Also when it is closed: a strip left in it would stand for a message that is gone.
                $('#annotation-sidebar, #annotation-toggle').remove();

                viewedAnno = [];
                lastrun = null;
                $loader.fadeIn(300);
                player.play();
                await player.seek(start);
                replaceProgressBars(0);
                $endscreen.fadeOut(300);
                $(this).addClass('d-none');
                $videoNav.removeClass('d-none');
                player.play();
                $loader.fadeOut(300);
            });

            // Handle video control events:: pause/resume when user click on the video
            $(document).on('click', '#video-wrapper .video-block', async function(e) {
                if (!playerReady) {
                    return;
                }
                e.preventDefault();
                if (player.live) {
                    firstPlay = true;
                }
                if (!firstPlay) {
                    player.play();
                    return;
                }
                // Pause or resume the video.
                const playing = await player.isPlaying();
                if (playing) {
                    await player.pause();
                } else {
                    player.play();
                }
            });

            $(document).on('iv:playerStarted', function() {
                showPlayState(true);
            });

            $(document).on('click', '#playpause', async function(e) {
                if (!playerReady) {
                    return;
                }
                e.preventDefault();
                BsPlugin.hideTooltips($(this));
                // Pause or resume the video.
                const playing = await player.isPlaying();
                if (playing) {
                    await player.pause();
                } else {
                    let t = await player.getCurrentTime();
                    if (t >= end) {
                        $endscreen.find('#restart').trigger('click');
                    } else {
                        player.play();
                    }
                }
            });

            $(document).on('click', 'li.anno', async function(e) {
                e.preventDefault();
                const id = $(this).data('id');
                $(`li.annotation[data-id=${id}]`).trigger('click');
                if ($(this).closest('#chapter-container-left').length > 0) {
                    $('#chaptertoggle .btn').trigger('click');
                }
            });

            $(document).on('click', '#toolbar #annotation-toggle', function(e) {
                e.preventDefault();
                $body.addClass('hassidebar');
                $('#annotation-sidebar').removeClass('hide');
                // Get the active annotation.
                const current = $(`#sidebar-nav .sidebar-nav-item.active`).data('id');
                if (current) {
                    // Dispatch the interaction run event.
                    dispatchEvent('interactionrun', {'annotation': releventAnnotations.find(x => x.id == current)});
                }
            });

            // Autohide controls when mouse leaves #video-wrapper after 5 seconds.
            if (displayoptions.autohidecontrols == 1
                && !$body.hasClass('embed-mode') && !$body.hasClass('mobileapp') && !$body.hasClass('iframe')) {
                $videowrapper.on('mouseleave', function() {
                    setTimeout(function() {
                        // Check if the mouse is still over #video-wrapper.
                        if ($videowrapper.is(':hover')) {
                            return;
                        }
                        // Hide the controls.
                        $controller.addClass('fadeOut');
                    }, 3000);
                });

                $videowrapper.on('mouseenter', function() {
                    setTimeout(function() {
                        if (!$videowrapper.is(':hover')) {
                            return;
                        }
                        $controller.removeClass('fadeOut');
                    }, 1000); // To avoid accidental mouseenter event.
                });
            }

            // Handle video control events:: mute/unmute
            $(document).on('click', '#mute', async function(e) {
                e.preventDefault();
                $(this).toggleClass('active');
                const muted = $(this).hasClass('active');
                if (muted) {
                    player.mute();
                } else {
                    player.unMute();
                }
                $(this).find('i').toggleClass('bi-volume-mute', muted).toggleClass('bi-volume-up', !muted);
                const label = await getString(muted ? 'unmutetooltip' : 'mutetooltip', 'mod_interactivevideo');
                // A second press while the string loads has its own label.
                if ($(this).hasClass('active') === muted) {
                    BsPlugin.renameControl($(this), label);
                }
            });

            // Handle video control events:: playrate change
            $(document).on('click', '.changerate', function(e) {
                e.preventDefault();
                const rate = $(this).data('rate');
                player.setRate(rate);
                markChosen($('.changerate'), $(this));
            });

            // Handle video control:: Quality change
            $("#changequality").on('shown.bs.dropdown', async function() {
                let quality = await player.getQualities();
                $('#qualitieslist').empty();
                let currentQuality = quality.currentQuality;
                if (currentQuality === null) {
                    currentQuality = $(this).data('current');
                }
                let qualities = quality.qualities;
                let qualitiesLabel = quality.qualitiesLabel;
                // Quality ids and labels come from the video provider, so they are set as attributes and text.
                qualities.forEach((q, i) => {
                    const $item = $('<a class="dropdown-item changequality text-white px-3" href="#" role="menuitem">'
                        + '<i class="bi fa-fw" aria-hidden="true"></i></a>');
                    $item.attr('data-quality', String(q)).append(document.createTextNode(qualitiesLabel[i]));
                    $('#qualitieslist').append($item);
                    if (q == currentQuality) {
                        markChosen($item, $item);
                    }
                });
                BsPlugin.updateDropdowns($(this).find(`[data${bsAffix}-toggle=dropdown]`));
            });

            $(document).on('click', '.changequality', function(e) {
                e.preventDefault();
                const quality = $(this).data('quality');
                player.setQuality(quality);
                markChosen($('.changequality'), $(this));
            });

            $(document).on('click', '#changecaption .changecaption', function(e) {
                e.preventDefault();
                const lang = $(this).data('lang');
                player.setCaption(lang);
                markChosen($('#changecaption .changecaption'), $(this));
                if (lang == '') {
                    $('#changecaption .btn i').removeClass('bi-badge-cc-fill').addClass('bi-badge-cc');
                } else {
                    $('#changecaption .btn i').removeClass('bi-badge-cc').addClass('bi-badge-cc-fill');
                }
                // Save the caption language to local storage.
                localStorage.setItem(`caption-${userid}`, lang);
            });

            if (displayoptions.preventseeking == 0) {
                $rewindbutton.on('click', async function() {
                    let t = await player.getCurrentTime() - 5;
                    if (t < start) {
                        t = start;
                    }
                    await player.seek(t);
                });


                $forwardbutton.on('click', async function() {
                    let t = await player.getCurrentTime() + 5;
                    if (t > end) {
                        t = end;
                    }
                    await player.seek(t);
                });
            }

            $(document).one('iv:playerReady', function() {
                onReady();
            });

            $(document).on('iv:playerDestroyed', function() {
                playerReady = false;
            });

            // Whether the video last failed or last played: some players report an error they recover from.
            let playerFailed = false;

            /**
             * Say over the video that it cannot be played, until it plays or the page is loaded again.
             */
            const showPlayerError = async() => {
                playerFailed = true;
                // Both come with the page (view.php): the connection may be what failed.
                const strings = await str.get_strings([
                    {key: 'thereisanissueloadingvideo', component: 'mod_interactivevideo'},
                    {key: 'reload', component: 'core'},
                ]);
                if (!playerFailed || $('#iv-player-error').length > 0) {
                    return;
                }
                const $error = $('<div id="iv-player-error" class="alert alert-danger" role="alert"></div>');
                $error.append($('<p class="mb-2"></p>').text(strings[0]));
                $error.append($('<button type="button" class="btn btn-danger btn-sm"></button>').text(strings[1])
                    .on('click', () => window.location.reload()));
                $videowrapper.append($error);
            };

            /**
             * Take the error away: the video plays.
             */
            const clearPlayerError = () => {
                if (playerFailed) {
                    playerFailed = false;
                    $('#iv-player-error').remove();
                }
            };

            const addPlayerEvents = function() {
                const isMainPlayerEvent = (e) => {
                    const target = e?.target || e?.originalEvent?.target;
                    const main = document.getElementById('player');
                    return Boolean(main && target && (target === main || main.contains(target)));
                };

                $(document).on('iv:playerPaused', function(e) {
                    if (!isMainPlayerEvent(e)) {
                        return;
                    }
                    // Remove the tooltip.
                    $('.tooltip').remove();
                    dispatchEvent('videoPaused');
                    onPaused();
                });

                $(document).on('iv:playerPlaying', function(e) {
                    if (!isMainPlayerEvent(e)) {
                        return;
                    }
                    clearPlayerError();
                    if (pendingRestoreTime !== null) {
                        const expected = pendingRestoreTime;
                        pendingRestoreTime = null;
                        // First provider-reported time since the learner came back, so this is the
                        // earliest point at which a cached getCurrentTime() is trustworthy again.
                        const now = Number(e.detail && e.detail.time);
                        if (Number.isFinite(now) && Math.abs(now - expected) > seekTolerance()) {
                            restorePosition(expected);
                            return;
                        }
                    }
                    onPlaying();
                });

                $(document).on('iv:playerPlay', function(e) {
                    if (!isMainPlayerEvent(e)) {
                        return;
                    }
                    // If the tab is not active and pauseonblur is enabled, pause the video.
                    // Get document visibility.
                    const isVisible = document.visibilityState === 'visible';
                    if (!isVisible && displayoptions.pauseonblur == 1) {
                        player.pause();
                        return;
                    }
                    clearPlayerError();
                    onPlay();
                    $loader.fadeOut(300);
                });

                $(document).on('iv:playerEnded', function(e) {
                    if (!isMainPlayerEvent(e)) {
                        return;
                    }
                    onEnded();
                });

                $(document).on('iv:playerSeekStart', function(e) {
                    if (!isMainPlayerEvent(e)) {
                        return;
                    }
                    markProgrammaticSeek();
                });

                $(document).on('iv:playerSeek', function(e) {
                    if (!isMainPlayerEvent(e)) {
                        return;
                    }
                    if (player.live) {
                        return;
                    }
                    if (hiddenAtTime === null) {
                        // Seeking with the tab visible is legitimate and supersedes any deferred
                        // re-check left armed from a previous hide.
                        pendingRestoreTime = null;
                    } else {
                        if (programmaticSeek) {
                            programmaticSeek = false;
                            clearTimeout(programmaticSeekTimer);
                        } else {
                            // A seek the learner started from outside the page while the tab is
                            // hidden. Undo it, and return without running onSeek(), which would
                            // rewrite viewedAnno and so mark uncompleted interactions as passed.
                            restorePosition(hiddenAtTime);
                            return;
                        }
                    }
                    onSeek(e.detail.time);
                });

                $(document).on('iv:playerLoaded', function(e) {
                    const reloaded = e.detail.reloaded || false;
                    onLoaded(reloaded, e);
                });

                $(document).on('iv:playerError', function(e) {
                    // An interaction's own player has its own error; a player that failed before it had an element
                    // reports to the document.
                    if (!isMainPlayerEvent(e) && e.target !== document) {
                        return;
                    }
                    $annotationcanvas.removeClass('d-none w-0');
                    $startscreen.addClass('d-none');
                    $('.video-block').addClass('no-pointer bg-transparent');
                    $('#spinner').remove();
                    showPlayerError();
                });

                $(document).on('iv:playerRateChange', function(e) {
                    // Compared, not put in a selector: the value comes from the player, a quote in it would throw.
                    const rate = String(e.originalEvent.detail.rate);
                    markChosen($('.changerate'), $('.changerate').filter((_, el) => el.getAttribute('data-rate') === rate));
                });

                $(document).on('iv:playerQualityChange', function(e) {
                    $('#changequality').attr('data-current', e.originalEvent.detail.quality);
                    const quality = String(e.originalEvent.detail.quality);
                    markChosen($('.changequality'),
                        $('.changequality').filter((_, el) => el.getAttribute('data-quality') === quality));
                });
            };

            addPlayerEvents();

            /**
             * Before the first play, seeks to the resume point and autoplays when the conditions hold.
             * Kept out of the annotationitemsrendered handler to keep it under eslint's complexity limit.
             */
            const resumeOnFirstRender = () => {
                if (isPreviewMode || firstPlay) {
                    return;
                }
                const urlParams = new URLSearchParams(window.location.search);
                // The learner already pressed play on the start screen page.
                const autostart = urlParams.get('autostart') == '1';
                let autoplay = displayoptions.autoplay == 1 || autostart;
                let time = start;
                if ($('.intro-content').hasClass('hasintro') && !autostart) {
                    autoplay = false;
                }
                if ((uprogress.lastviewed > start && uprogress.lastviewed < end - 5) || moment) {
                    autoplay = true;
                    time = moment ? Number(moment) : uprogress.lastviewed;
                    time = time >= end || time < start ? start : time;
                }
                window.resumetime = time;
                replaceProgressBars(((time - start) / totaltime) * 100);
                if (player.live) {
                    replaceProgressBars(100);
                }
                // Get noautoplay from the URL.
                const noautoplay = urlParams.get('da');
                if (autoplay && player.allowAutoplay && noautoplay != '1') {
                    setTimeout(async() => {
                        // Make sure to unmute.
                        try {
                            player.unMute();
                        } catch (error) {
                            // Do nothing.
                        }
                        if (!moment) {
                            $('#play').trigger('click');
                        }
                    }, 1000);
                }
                shareMoment();
            };

            $(document).on('annotationitemsrendered', function() {
                BsPlugin.createTooltips($wrapper.find(`[data${bsAffix}-toggle="tooltip"]`), {
                    container: '#wrapper',
                    boundary: 'window',
                });
                if (displayoptions.disableinteractionclickuntilcompleted == 1) {
                    $interactionNav.find('li:not(.completed)').addClass('no-click');
                }
                if (displayoptions.disableinteractionclick == 1) {
                    $interactionNav.find('li').addClass('no-click');
                }
                if (displayoptions.preventseeking == 1) {
                    $interactionNav.find('li').addClass('no-click');
                    $videoNav.addClass('no-click');
                }
                if ($interactionNav.find('li').length > 0) {
                    $taskinfo.removeClass('border-0');
                }

                if (!playerReady) {
                    playerReady = true;
                }

                // Autoplay if enabled and in right conditions.
                resumeOnFirstRender();
            });

            $(`[data${bsAffix}-toggle="tooltip"]`).on('click', function() {
                BsPlugin.hideTooltips($(this));
            });

            const flushLeaveWatchedPoint = () => {
                saveWatchedPoint(lastKnownTime, {force: true});
            };

            window.addEventListener('pagehide', function() {
                flushLeaveWatchedPoint();
            });

            window.addEventListener('beforeunload', function() {
                player.pause();
                flushLeaveWatchedPoint();
                cancelAnimationFrame(playingInterval);
            });

            $(document).on('interactionrun', function(e) {
                const annotation = e.originalEvent.detail.annotation;
                // Update start time to the window.IVANNO item.
                let windowAnnos = window.ANNOS;
                let windowAnno = windowAnnos.find(x => x.id == annotation.id);

                if (windowAnno) {
                    windowAnno.starttime = windowAnno.starttime ? windowAnno.starttime : new Date().getTime();
                    windowAnno.newstarttime = new Date().getTime();
                    windowAnno.completedtime = windowAnno.completedtime ? windowAnno.completedtime : null;
                    windowAnno.duration = windowAnno.duration > 0 ? windowAnno.duration : 0;
                }
                // Put it back in the window.
                windowAnnos = windowAnnos.filter(x => x.id != annotation.id);
                windowAnnos.push(windowAnno);
                window.ANNOS = windowAnnos;
            });

            $(document).on('interactionclose interactionrefresh', function(e) {
                const annotation = e.originalEvent.detail.annotation;
                // Update start time to the window.IVANNO item.
                let windowAnnos = window.ANNOS;
                let windowAnno = windowAnnos.find(x => x.id == annotation.id);

                if (windowAnno) {
                    windowAnno.duration = windowAnno.duration + (new Date().getTime() - windowAnno.newstarttime);
                }
                // Put it back in the window.
                windowAnnos = windowAnnos.filter(x => x.id != annotation.id);
                windowAnnos.push(windowAnno);
                window.ANNOS = windowAnnos;
            });

            $(document).on('completionupdated', async function(e) {
                refreshOutcomeLists(e.originalEvent.detail.response);
                let overallcomplete = JSON.parse(e.originalEvent.detail.response).overallcomplete;
                if (overallcomplete) {
                    if (JSON.parse(e.originalEvent.detail.response).overallcomplete > 0) {
                        if (isCompleted) {
                            return;
                        }
                        isCompleted = true;
                        fireConfetti();
                        Toast.add(await getString('congratulationsyoucompletethisactivity', 'mod_interactivevideo'), {
                            type: 'success',
                        });
                        $('#completiondropdown').html(`<i class="fs-25px bi bi-check-circle-fill text-success"></i>`);
                    } else {
                        isCompleted = false;
                        $('#completiondropdown').html(`<i class="fs-25px bi bi-check-circle text-white"></i>`);
                    }
                }
                const annotation = e.originalEvent.detail.target;
                if (!annotation) {
                    return;
                }
                let windowAnnos = window.ANNOS;
                let windowAnno = windowAnnos.find(x => x.id == annotation.id);
                if (windowAnno) {
                    if (e.originalEvent.detail.action == 'mark-done') {
                        windowAnno.completedtime = new Date().getTime();
                    } else {
                        windowAnno.completedtime = null;
                    }
                }
                // Put it back in the window.
                windowAnnos = windowAnnos.filter(x => x.id != annotation.id);
                windowAnnos.push(windowAnno);
                window.ANNOS = windowAnnos;

                // Handle the dismissible setting.
                $('#message[data-id=' + annotation.id + ']').addClass('active'); // Make sure the message is active.
                let anno = releventAnnotations.find(x => x.id == annotation.id);
                let advanced = JSON.parse(anno.advanced || '{}');
                if (advanced.advdismissible == 0 && anno.completed) {
                    $('#controller, #video-wrapper, .sidebar-nav-item')
                        .removeClass('completion-required');
                } else if (advanced.advdismissible == 0 && !anno.completed) {
                    $controller.addClass('completion-required');
                    if ($('#message.active').data('placement') == 'bottom' || $('#message.active').data('placement') == 'side') {
                        $('#video-wrapper').addClass('completion-required');
                    }
                    if ($('#message.active').data('placement') == 'side') {
                        $('.sidebar-nav-item').addClass('completion-required');
                    }
                }
                if (anno.completed) {
                    $('.sidebar-nav-item[data-id=' + annotation.id + ']').addClass('completed');
                } else {
                    $('.sidebar-nav-item[data-id=' + annotation.id + ']').removeClass('completed');
                }
                DisplayContent.refreshSidebarNav();
            });

            $(document).on('iv:autoplayBlocked', async function(e) {
                e.preventDefault();
                if (e.originalEvent.detail.requireVideoBlock === false) {
                    $('.video-block').remove();
                }

                Toast.add(await getString('autoplayblocked', 'mod_interactivevideo'), {
                    type: 'default',
                    autohide: true,
                    delay: 5000,
                });
            });

            const updatePlayer = async(newPlayer) => {
                player = newPlayer;
                start = newPlayer.start;
                end = newPlayer.end;
                vtype = newPlayer.type;
                loaded = false;
                // Change player in all content types.
                let types = Object.keys(ctRenderer);
                return await Promise.all(types.map(async(type) => {
                    return ctRenderer[type].setPlayer(newPlayer, start, end, vtype);
                }));
            };

            $(document).on('iv:playerReload', async function(e) {
                playerReady = true;
                viewedAnno = [];
                lastrun = null;
                videoEnded = false;
                let detail = e.originalEvent.detail;
                if (detail.behavior == 'series') {
                    subvideo = !detail.main;
                } else {
                    subvideo = false;
                }

                if (detail.player) {
                    detail.player.subvideo = subvideo;
                    await updatePlayer(detail.player, detail.behavior);
                }

                onReady(true, detail.main); // Main is true if the video is the default video.
                replaceProgressBars(detail.currentTime / (end - start) * 100);
            });

            $(document).on('click', '#message[data-placement]:not(.active)', function(e) {
                e.preventDefault();
                $(this).addClass('active');
                // Dispatch the interaction run event.
                dispatchEvent('interactionrun', {'annotation': releventAnnotations.find(x => x.id == $(this).data('id'))});
            });

            // Implement keyboard shortcuts.
            document.addEventListener('keydown', async function(e) {
                if (!isShortcut(document.activeElement, e.code)) {
                    return;
                }

                if ($body.hasClass('disablekb')) {
                    return;
                }

                if (e.ctrlKey || e.metaKey || e.altKey) {
                    return; // Ignore if any modifier keys are pressed.
                }

                // The shortcuts reach the player without its controls, so they wait as the controls do.
                if ($controller.hasClass('completion-required')) {
                    e.preventDefault();
                    refuseUntilCompleted();
                    return;
                }

                switch (e.code) {
                    case 'Space':
                        e.preventDefault(); // Prevent page scroll.
                        if (await player.isPaused()) {
                            player.play();
                        } else {
                            player.pause();
                        }
                        break;
                    case 'KeyC':
                        e.preventDefault();
                        $('#chaptertoggle .btn').trigger('click');
                        break;
                    case 'KeyM':
                        e.preventDefault();
                        if ($('#mute').length > 0) {
                            $('#mute').trigger('click');
                        } else {
                            const isMuted = await player.isMuted();
                            if (isMuted) {
                                player.unMute();
                            } else {
                                player.mute();
                            }
                        }
                        break;
                    case 'KeyF':
                        e.preventDefault();
                        $('#fullscreen').trigger('click');
                        break;
                    case 'KeyR':
                        e.preventDefault();
                        $endscreen.find('#restart').trigger('click');
                        break;
                    case 'KeyS':
                        e.preventDefault();
                        $controller.find('#share').trigger('click');
                        break;
                    case 'KeyE':
                        e.preventDefault();
                        if ($controller.find('#expand').length > 0) {
                            $controller.find('#expand').trigger('click');
                        } else {
                            $body.toggleClass('limited-width');
                            localStorage.setItem('limitedwidth', $body.hasClass('limited-width'));
                        }
                        break;
                    case 'ArrowLeft':
                        e.preventDefault();
                        $rewindbutton.trigger('click');
                        break;
                    case 'ArrowRight':
                        e.preventDefault();
                        $forwardbutton.trigger('click');
                        break;
                }
            });

            // Implement delete progress button.
            if (displayoptions.allowdeleteprogress == 1
                && (displayoptions.distractionfreemode == 0 || $("body").hasClass('embed-mode'))) {
                // Add button to the toolbar.
                const renderDeleteProgressButton = async() => {
                    $videowrapper.find('#toolbar')
                        .append(`<button id="deleteprogress" class="shadow-sm btn"
                         title="${await getString('resetprogress', 'mod_interactivevideo')}">
                         <i class="bi bi-arrow-repeat"></i></button>`);
                };
                renderDeleteProgressButton();
            }
            $(document).on('click', '#deleteprogress', async function(e) {
                e.preventDefault();
                let notification = await import('core/notification');
                const deleteProgress = async() => {
                    let deleteprogress = await $.ajax({
                        url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
                        method: "POST",
                        dataType: "text",
                        data: {
                            action: 'delete_own_progress_by_id',
                            cmid,
                            userid,
                            contextid: M.cfg.contextid,
                            courseid: M.cfg.courseId,
                            recordid: completionid,
                            sesskey: M.cfg.sesskey,
                        },
                        context: M.cfg.contextid,
                    });

                    if (deleteprogress == 'deleted') {
                        window.location.reload();
                    } else {
                        Toast.add(await getString('errordeletingprogress', 'mod_interactivevideo'), {
                            type: 'danger',
                        });
                    }
                };
                const strings = await str.get_strings([
                    {key: 'resetprogress', component: 'mod_interactivevideo'},
                    {key: 'deleteownprogress', component: 'mod_interactivevideo'},
                    {key: 'delete', component: 'mod_interactivevideo'},
                ]);
                try {
                    notification.deleteCancelPromise(
                        strings[0],
                        strings[1],
                        strings[2],
                    ).then(() => {
                        deleteProgress();
                        return;
                    }).catch(() => {
                        return;
                    });
                } catch {
                    notification.saveCancel(
                        strings[0],
                        strings[1],
                        strings[2],
                        function() {
                            deleteProgress();
                        }
                    );
                }

            });

            $(document).on('click', '#delete-completiondata', async function(e) {
                e.preventDefault();
                const id = $(this).attr('data-id');
                const notification = await import('core/notification');

                const deleteCompletionData = async() => {
                    const annotation = releventAnnotations.find(x => x.id == id);
                    ctRenderer[annotation.type].deleteProgress(annotation);
                };

                // Confirm first.
                const strings = await str.get_strings([
                    {key: 'deletethiscompletion', component: 'mod_interactivevideo'},
                    {key: 'deletethiscompletiondesc', component: 'mod_interactivevideo'},
                    {key: 'delete', component: 'mod_interactivevideo'},
                ]);
                try {
                    notification.deleteCancelPromise(
                        strings[0],
                        strings[1],
                        strings[2],
                    ).then(() => {
                        deleteCompletionData();
                        return;
                    }).catch(() => {
                        return;
                    });
                } catch {
                    notification.saveCancel(
                        strings[0],
                        strings[1],
                        strings[2],
                        function() {
                            deleteCompletionData();
                        }
                    );
                }
            });

            // Disable right-click and detect DevTools on learner's view mode.
            guardAgainstDevtools($body, () => cancelAnimationFrame(playingInterval));
        }
    };
});
