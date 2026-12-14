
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
 * Bunny Stream Player class
 * Doc: https://docs.bunny.net/stream/playback-api#methods
 * @module     mod_interactivevideo/player/bunnystream
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import {dispatchEvent} from 'core/event_dispatcher';
import $ from 'jquery';
import allowAutoplay from 'mod_interactivevideo/player/checkautoplay';
import {fetchThumbnail} from 'mod_interactivevideo/player/poster';
import {iframeFromHtml, buildIframe} from 'mod_interactivevideo/player/embediframe';
import {requestGrant, grantAddress, showState, loadPlayerJs, READY_TIMEOUT_MS} from 'mod_interactivevideo/player/bunnystream_grant';
import WatchBeats from 'mod_interactivevideo/player/watch_beats';

/** The hosts Bunny serves its embeds from: the player's link pattern and the answer name these two. */
const EMBED_HOSTS = ['iframe.mediadelivery.net', 'player.mediadelivery.net'];

/**
 * Ask the player to load the video's metadata at once: it then knows the duration without playing.
 *
 * @param {string} src A player address
 * @return {string}
 */
const withPreload = (src) => {
    const url = new URL(src);
    url.searchParams.set('preload', 'true');
    return url.href;
};

/**
 * The embed address on Bunny's player host: the hostname changed, and autoplay turned off.
 *
 * @param {string} src An address iframeFromHtml() accepted
 * @return {string}
 */
const playerAddress = (src) => {
    const url = new URL(src);
    url.hostname = url.hostname.replace(/^iframe\./, 'player.');
    // The oEmbed answer asks for autoplay. The video would then start before the player
    // API attaches, its play event is missed and the player never reports ready.
    if ((url.searchParams.get('autoplay') || '').toLowerCase() === 'true') {
        url.searchParams.set('autoplay', 'false');
    }
    return withPreload(url.href);
};

/** How often, and how many times, a player is asked for its duration before the video is played to learn it. */
const DURATION_INTERVAL_MS = 250;
const DURATION_TRIES = 24;

/** The attributes of Bunny's own embed iframe, set by the player rather than taken from the answer. */
const IFRAME_ATTRIBUTES = {
    allow: 'accelerometer; gyroscope; autoplay; encrypted-media; picture-in-picture;',
    allowfullscreen: 'true',
};

/**
 * The iframe attributes of a video of the site's library.
 *
 * @param {Object} grant The server's answer
 * @return {Object}
 */
const grantAttributes = (grant) => ({...IFRAME_ATTRIBUTES, referrerpolicy: grant.referrerpolicy});

/**
 * The caption tracks of a grant, each with a code that can go in an address.
 *
 * @param {Object} grant The server's answer
 * @return {Array} code and label of each
 */
const grantTracks = (grant) => (Array.isArray(grant.tracks) ? grant.tracks : [])
    .filter((track) => /^[A-Za-z]{1,3}(-auto)?$/.test(String(track.code)))
    .map((track) => ({code: String(track.code), label: String(track.label)}));

/**
 * The track the viewer chose last, where the page has a caption menu and this video has that track.
 *
 * @param {Array} tracks The video's tracks
 * @return {string} A code, '' for none
 */
const savedCaption = (tracks) => {
    // The menu keeps the choice under this key; a page without the menu could not turn it off again.
    if (!document.getElementById('changecaption')) {
        return '';
    }
    let code = '';
    try {
        code = localStorage.getItem(`caption-${M.cfg.userId}`) || '';
    } catch (e) {
        // Storage is refused: no choice was kept.
    }
    return tracks.some((track) => track.code === code) ? code : '';
};

/**
 * The address with the track Bunny's player starts with: its own parameter, since the player takes no command.
 *
 * @param {string} src A player address
 * @param {Array} tracks The video's tracks; without any, the address is left as it is
 * @param {string} code A code, '' for none
 * @return {string}
 */
const withCaption = (src, tracks, code) => {
    if (!tracks.length) {
        return src;
    }
    const url = new URL(src);
    url.searchParams.set('captions', code || 'off');
    return url.href;
};

var player = {};
class BunnyStream {
    /**
     * Constructor of the bunnystream player.
     */
    constructor() {
        this.useAnimationFrame = false;
        this.type = 'bunnystream';
        this.frequency = 0.25;
        // Counts the caption choices: the grant of an earlier one is dropped.
        this.sequence = 0;
        // The viewing session the server opened with the grant, for the activity's own video only.
        this.watch = null;
        this.support = {
            hideControls: false,
            playbackrate: true,
            quality: false,
        };
    }

    /**
     * Find the poster of a video without building a player.
     *
     * @param {string} url
     * @return {Promise<string>} The poster URL, or '' when there is none.
     */
    async getPoster(url) {
        return fetchThumbnail(`https://video.bunnycdn.com/OEmbed?url=${encodeURIComponent(url)}`);
    }

    async getInfo(url, node) {
        this.node = node;
        // A video of the site's own library (local_bunnystream) plays only with the server's grant.
        const grant = await requestGrant(url);
        return grant ? this.infoManaged(grant, node) : this.infoPublic(url, node);
    }

    /**
     * Get the title, poster and duration of a public video through oEmbed.
     *
     * @param {string} url The video URL.
     * @param {string} node The id of the element the player replaces.
     * @returns {Promise<Object|undefined>} duration, title and posterImage, once the player is ready.
     */
    async infoPublic(url, node) {
        this.node = node;
        const _this = this;
        let self = this;

        // URL: https://iframe.mediadelivery.net/embed/501013/66a7eb77-5878-4fde-8dc0-926a3c7f51bf
        // URL: https://iframe.mediadelivery.net/watch/501013/66a7eb77-5878-4fde-8dc0-926a3c7f51bf
        // URL: https://player.mediadelivery.net/embed/501013/66a7eb77-5878-4fde-8dc0-926a3c7f51bf?autoplay=1

        let regex = /https?:\/\/(?:iframe|player)\.mediadelivery\.net\/(?:embed|watch|play)\/\d+\/([a-zA-Z0-9-]+)/i;
        var match = regex.exec(url);
        var videoId = match ? match[1] : null;
        this.videoId = videoId;

        // Get data from oembed.
        let oembedUrl = `https://video.bunnycdn.com/OEmbed?url=${encodeURIComponent(url)}`;

        let data = await $.ajax({
            url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
            type: 'POST',
            dataType: 'text',
            data: {
                action: 'get_from_url',
                contextid: M.cfg.contextid,
                url: oembedUrl,
                sesskey: M.cfg.sesskey,
            }
        });

        try {
            data = JSON.parse(data);
        } catch (e) {
            _this.sendEvent('iv:playerError', {error: data}, _this.node);
            return;
        }
        if (!data.title) {
            _this.sendEvent('iv:playerError', {error: data}, _this.node);
            return;
        }

        self.title = data.title;
        self.posterImage = data.thumbnail_url;

        // Read the iframe's address without building the answer's markup, then point it at 'player.' for 'iframe.'.
        const embed = iframeFromHtml(data.html, EMBED_HOSTS);
        if (!embed) {
            _this.sendEvent('iv:playerError', {error: data}, _this.node);
            return;
        }
        $(`#${node}`).replaceWith(buildIframe(node, playerAddress(embed.src), IFRAME_ATTRIBUTES));
        player[node] = new window.playerjs.Player(document.getElementById(node));

        // eslint-disable-next-line consistent-return
        return new Promise((resolve) => {
            player[node].on('ready', async() => {
                resolve({
                    duration: await self.readDuration(node),
                    title: self.title,
                    posterImage: self.posterImage,
                });
            });
        });
    }
    /**
     * Creates an instance of the bunnystream player.
     *
     * @constructor
     * @param {string} url - The URL of the bunnystream video.
     * @param {number} start - The start time of the video in seconds.
     * @param {number} end - The end time of the video in seconds.
     * @param {object} opts - The options for the player.
     */
    async load(url, start, end, opts = {}) {
        const node = opts.node || 'player';
        this.node = node;

        this.allowAutoplay = await allowAutoplay(document.getElementById(node));
        if (!this.allowAutoplay) {
            this.sendEvent('iv:autoplayBlocked', {
                requireVideoBlock: true,
            }, this.node);
        }

        let self = this;

        // A video of the site's own library (local_bunnystream) plays only with the server's grant.
        const grant = await requestGrant(url);
        if (grant) {
            this.url = url;
            await this.loadManaged(grant, node, start, end);
            return;
        }

        // URL: https://iframe.mediadelivery.net/embed/501013/66a7eb77-5878-4fde-8dc0-926a3c7f51bf
        // URL: https://iframe.mediadelivery.net/watch/501013/66a7eb77-5878-4fde-8dc0-926a3c7f51bf
        // URL: https://player.mediadelivery.net/embed/397733/9ab497c4-557a-4ed1-b2b8-a0693fdff84f
        let regex = /https?:\/\/(?:iframe|player)\.mediadelivery\.net\/(?:embed|watch|play)\/\d+\/([a-zA-Z0-9-]+)/i;
        var match = regex.exec(url);
        var videoId = match ? match[1] : null;
        this.videoId = videoId;

        // Get data from oembed.
        let oembedUrl = `https://video.bunnycdn.com/OEmbed?url=${encodeURIComponent(url)}`;

        let data = await $.ajax({
            url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
            type: 'POST',
            dataType: 'text',
            data: {
                action: 'get_from_url',
                contextid: M.cfg.contextid,
                url: oembedUrl,
                sesskey: M.cfg.sesskey,
            }
        });

        try {
            data = JSON.parse(data);
        } catch (e) {
            this.sendEvent('iv:playerError', {error: data}, this.node);
            return;
        }

        if (!data.title) {
            this.sendEvent('iv:playerError', {error: data}, this.node);
            return;
        }

        self.title = data.title;
        self.posterImage = data.thumbnail_url;
        self.aspectratio = data.width / data.height;

        // Read the iframe's address without building the answer's markup, then point it at 'player.' for 'iframe.'.
        const embed = iframeFromHtml(data.html, EMBED_HOSTS);
        if (!embed) {
            this.sendEvent('iv:playerError', {error: data}, this.node);
            return;
        }
        let $parent = $(`#${node}`).parent();
        $(`#${node}`).replaceWith(buildIframe(node, playerAddress(embed.src), IFRAME_ATTRIBUTES));
        $parent.removeClass('d-none w-0');
        $('.video-block, #video-block').remove();
        this.wirePlayer(node, start, end);
    }

    /**
     * Play a video of the site's library: build the iframe from the grant, or say why it does not play.
     *
     * The grant is asked for here, once per iframe; the player is guarded by a timeout, since Bunny's player never
     * reports ready on a refused page (an expired or missing token, a missing referrer).
     *
     * @param {Object} grant The server's answer (bunnystream_grant.requestGrant()).
     * @param {string} node The player element's id.
     * @param {number} start Start time.
     * @param {number} end End time.
     */
    async loadManaged(grant, node, start, end) {
        const address = grant.playable ? grantAddress(grant) : null;
        if (!address) {
            await showState(node, grant.outcome);
            return;
        }
        try {
            await loadPlayerJs();
        } catch (e) {
            await showState(node, 'unknown');
            this.sendEvent('iv:playerError', {error: 'playerjs'}, node);
            return;
        }
        this.posterImage = '';
        this.title = '';
        this.aspectratio = 16 / 9;
        this.tracks = grantTracks(grant);
        this.caption = savedCaption(this.tracks);
        if (grant.watch && grant.watch.session) {
            this.watch = new WatchBeats(grant.watch.session, grant.watch.interval);
        }
        // The track of the iframe on screen, which a choice that fails goes back to.
        this.shownCaption = this.caption;
        let $parent = $(`#${node}`).parent();
        const source = withCaption(withPreload(address), this.tracks, this.caption);
        $(`#${node}`).replaceWith(buildIframe(node, source, grantAttributes(grant)));
        $parent.removeClass('d-none w-0');
        $('.video-block, #video-block').remove();
        this.wirePlayer(node, start, end);
        this.guardReady(node);
    }

    /**
     * The duration of a video of the site's library, for the activity form.
     *
     * @param {Object} grant The server's answer.
     * @param {string} node The player element's id.
     * @return {Promise<Object|undefined>} duration, title and posterImage; undefined when it cannot play.
     */
    async infoManaged(grant, node) {
        const address = grant.playable ? grantAddress(grant) : null;
        if (!address) {
            this.sendEvent('iv:playerError', {error: grant.outcome}, node);
            return undefined;
        }
        try {
            await loadPlayerJs();
        } catch (e) {
            this.sendEvent('iv:playerError', {error: 'playerjs'}, node);
            return undefined;
        }
        $(`#${node}`).replaceWith(buildIframe(node, withPreload(address), grantAttributes(grant)));
        player[node] = new window.playerjs.Player(document.getElementById(node));
        this.guardReady(node);
        return new Promise((resolve) => {
            player[node].on('ready', async() => {
                resolve({duration: await this.readDuration(node), title: '', posterImage: ''});
            });
        });
    }

    /**
     * Show the video as unavailable when its player does not report ready in time.
     *
     * @param {string} node The player element's id.
     */
    guardReady(node) {
        let ready = false;
        const frame = document.getElementById(node);
        const timer = setTimeout(() => {
            // An iframe already replaced by another is not this timer's to judge.
            if (!ready && document.getElementById(node) === frame) {
                showState(node, 'unavailable');
                this.sendEvent('iv:playerError', {error: 'timeout'}, node);
            }
        }, READY_TIMEOUT_MS);
        player[node].on('ready', () => {
            ready = true;
            clearTimeout(timer);
        });
    }

    /**
     * Attach player.js to the iframe and relay its events.
     *
     * @param {string} node The player element's id.
     * @param {number} start Start time.
     * @param {number} end End time.
     */
    wirePlayer(node, start, end) {
        let self = this;
        player[node] = new window.playerjs.Player(document.getElementById(node));
        self.rate = 1;

        player[node].on('ready', async() => {
            self.start = start || 0;

            // The player is ready for the page once its duration is known and it rests on the start time.
            const announce = (duration) => {
                let totaltime = Number(duration.toFixed(2)) - self.frequency;
                end = !end ? totaltime : Math.min(end, totaltime);
                end = Number(end.toFixed(2));
                self.end = end;
                self.totaltime = Number(totaltime.toFixed(2));
                self.duration = self.end - self.start;
                if (self.tracks && self.tracks.length) {
                    self.sendEvent('iv:playerLoaded', {tracks: self.tracks, reloaded: false}, self.node);
                }
                self.sendEvent('iv:playerReady', null, self.node);
                self.listenPlay(node);
            };

            const known = await self.readDuration(node);
            if (known > 0) {
                if (self.start > 0) {
                    self.seek(self.start);
                }
                announce(known);
            } else {
                self.learnDurationByPlaying(node, announce);
            }

            self.listen(node);
        });
    }

    /**
     * Relay the player's play events.
     *
     * @param {string} node The player element's id.
     */
    listenPlay(node) {
        const self = this;
        player[node].on('play', () => {
            self.paused = false;
            self.ended = false;
            self.sendEvent('iv:playerPlay', null, self.node);
        });
    }

    /**
     * Relay the player's other events, and keep it between the start and end times.
     *
     * @param {string} node The player element's id.
     */
    listen(node) {
        const self = this;
        player[node].on('pause', () => {
            self.paused = true;
            self.beat();
            self.sendEvent('iv:playerPaused', null, self.node);
        });

        player[node].on('ended', () => {
            self.ended = true;
            self.beat();
            self.sendEvent('iv:playerEnded', null, self.node);
        });

        player[node].on('timeupdate', (data) => {
            if (self.watch && !self.paused) {
                self.watch.position(data.seconds);
            }
            self.sendEvent('iv:playerPlaying', {time: data.seconds, rate: self.rate}, self.node);
            if (data.seconds >= self.end) {
                self.ended = true;
                player[node].pause();
                self.sendEvent('iv:playerEnded', null, self.node);
            }
            if (data.seconds < self.start) {
                self.seek(self.start);
            }
        });

        player[node].on('seeked', () => {
            self.beat();
            player[node].getCurrentTime(value => {
                self.sendEvent('iv:playerSeek', {time: value}, self.node);
            });

        });

        // Not in the player.js standard; Bunny's player sends it, with the new rate,
        // also when the viewer picks a speed in the player's own menu.
        player[node].on('playbackratechange', (rate) => {
            self.rate = Number(rate) || 1;
            self.sendEvent('iv:playerRateChange', {rate: self.rate}, self.node);
        });
    }

    /**
     * Close what was played (a pause, the end, a seek) and report it to the server now.
     */
    beat() {
        if (this.watch) {
            this.watch.interrupt();
            this.watch.flush(false);
        }
    }

    /**
     * Ask the player for the video's duration until it knows it.
     *
     * @param {string} node The player element's id.
     * @return {Promise<number>} The duration in seconds, or 0 when the player never told it.
     */
    readDuration(node) {
        return new Promise((resolve) => {
            let tries = 0;
            const ask = () => {
                player[node].getDuration((duration) => {
                    tries++;
                    if (duration > 0 || tries >= DURATION_TRIES) {
                        resolve(Number(duration) || 0);
                        return;
                    }
                    setTimeout(ask, DURATION_INTERVAL_MS);
                });
            };
            ask();
        });
    }

    /**
     * Learn the duration of a video whose player does not tell it at rest: play it muted, then go back to the start.
     *
     * @param {string} node The player element's id.
     * @param {Function} announce Called with the duration once the player rests on the start time.
     */
    learnDurationByPlaying(node, announce) {
        const self = this;
        if (player[node].supports("method", "mute")) {
            player[node].mute();
        }
        player[node].play();
        player[node].on('play', () => {
            setTimeout(() => {
                player[node].getDuration(duration => {
                    self.seek(self.start);
                    player[node].pause();
                    player[node].off('play');
                    announce(duration);
                    if (player[node].supports("method", "mute")) {
                        player[node].unmute();
                    }
                });
            }, 3000);
        });
    }

    /**
     * Play the video
     * @return {Void}
     */
    play() {
        if (!player[this.node]) {
            return;
        }
        player[this.node].play();
        this.paused = false;
    }
    /**
     * Pause the video
     * @return {Void}
     */
    pause() {
        if (!player[this.node]) {
            return;
        }
        player[this.node].pause();
        this.paused = true;
    }
    /**
     * Stop the video
     * @param {Number} starttime
     * @return {Void}
     */
    stop(starttime) {
        if (!player[this.node]) {
            return;
        }
        player[this.node].setCurrentTime(Number(starttime) || 0);
        player[this.node].pause();
    }
    /**
     * Seek the video to a specific time
     * @param {Number} time
     * @return {Promise<Boolean>}
     */
    seek(time) {
        if (!player[this.node]) {
            return time;
        }

        return new Promise((resolve) => {
            player[this.node].getCurrentTime(value => {
                let currentTime = value;
                this.sendEvent('iv:playerSeekStart', {time: currentTime}, this.node);
                this.ended = false;
                // Bunny's player goes to 0 for a time sent as text, and a stored resume point arrives as text.
                player[this.node].setCurrentTime(Number(time) || 0, true);
                resolve(true);
            });
        });
    }
    /**
     * Get the current time of the video
     * @return {Number}
     */
    getCurrentTime() {
        if (!player[this.node]) {
            return 0;
        }
        return new Promise((resolve) => {
            player[this.node].getCurrentTime(value => resolve(value));
        });
    }
    /**
     * Get the duration of the video
     * @return {Number}
     */
    getDuration() {
        if (!player[this.node]) {
            return 0;
        }
        const totaltime = Number(this.totaltime);
        if (Number.isFinite(totaltime)) {
            return totaltime;
        }
        return new Promise(resolve => {
            player[this.node].getDuration(value => resolve(value));
        });
    }
    /**
     * Check if the video is paused
     * @return {Boolean}
     */
    isPaused() {
        if (!player[this.node]) {
            return true;
        }
        return new Promise((resolve) => {
            player[this.node].getPaused(value => resolve(value === true));
        });
    }
    /**
     * Check if the video is playing
     * @return {Boolean}
     */
    isPlaying() {
        if (!player[this.node]) {
            return false;
        }
        return new Promise((resolve) => {
            player[this.node].getPaused(value => resolve(value === false));
        });
    }
    /**
     * Check if the video is ended
     * @return {Boolean}
     */
    isEnded() {
        if (!player[this.node]) {
            return false;
        }
        return this.ended;
    }
    /**
     * Get the aspect ratio of the video
     * @return {Number}
     */
    ratio() {
        if (!player[this.node]) {
            return 16 / 9;
        }
        return this.aspectratio;
    }
    /**
     * Destroy the player
     * @return {Void}
     */
    destroy() {
        this.sequence++;
        this.resume = null;
        if (this.watch) {
            this.watch.stop();
            this.watch = null;
        }
        $(`#${this.node}`).remove();
        player[this.node] = null;
        this.sendEvent('iv:playerDestroyed', null, this.node);
    }
    /**
     * Get the state of the player
     * @return {Number}
     */
    getState() {
        if (!player[this.node]) {
            return 'paused';
        }
        return new Promise((resolve) => {
            player[this.node].getPaused(value => resolve(value ? 'paused' : 'playing'));
        });
    }
    /**
     * Set playback rate of the video
     * @param {Number} rate
     */
    setRate(rate) {
        if (!player[this.node]) {
            return rate;
        }
        // The embed.ly client lists only the player.js standard methods, so send it directly.
        player[this.node].send({method: 'setPlaybackRate', value: Number(rate)});
        return rate;
    }

    /**
     * Get playback rate of the video
     * @return {Number}
     */
    getRate() {
        return this.rate || 1;
    }

    /**
     * Mute the video
     */
    mute() {
        if (!player[this.node]) {
            return;
        }
        player[this.node].mute();
        player[this.node].setVolume(0);
        this.muted = true;
        this.sendEvent('iv:playerVolumeChange', {volume: 0}, this.node);
    }
    /**
     * Unmute the video
     */
    unMute() {
        if (!player[this.node]) {
            return;
        }
        player[this.node].unmute();
        player[this.node].setVolume(100);
        this.muted = false;
        this.sendEvent('iv:playerVolumeChange', {volume: 1}, this.node);
    }

    isMuted() {
        if (!player[this.node]) {
            return false;
        }
        return new Promise((resolve) => {
            player[this.node].getMuted(value => resolve(value));
        });
    }
    /**
     * Get the original player object
     */
    originalPlayer() {
        return player[this.node];
    }

    /**
     * Turn a caption track of a video of the site's library on, or all off.
     *
     * Bunny's player takes no command for it, so the iframe is built again with the track in its address, from a new
     * grant, and put back where it was. A public video has no tracks here and is left alone.
     *
     * @param {string} track A code announced in iv:playerLoaded, '' for none
     * @return {string|null}
     */
    setCaption(track) {
        if (!player[this.node]) {
            return null;
        }
        if (this.tracks && this.tracks.length) {
            const next = this.tracks.some((one) => one.code === track) ? track : '';
            if (next !== this.caption) {
                this.caption = next;
                this.rebuild(this.node);
            }
        }
        return track;
    }

    /**
     * Build the iframe of a video of the site's library again with the chosen caption track.
     *
     * The grant comes first: the video goes on while it is asked for, and its position is taken as the iframe is
     * replaced.
     *
     * @param {string} node The player element's id.
     */
    async rebuild(node) {
        const sequence = ++this.sequence;
        const grant = await requestGrant(this.url);
        if (sequence !== this.sequence || !player[node]) {
            return;
        }
        const address = grant && grant.playable ? grantAddress(grant) : null;
        if (!address) {
            // The video on screen stays as it is, with its own track.
            this.caption = this.shownCaption;
            return;
        }
        // An iframe not yet put in place keeps the position it was given.
        const resume = this.resume || await this.snapshot();
        if (sequence !== this.sequence || !player[node]) {
            return;
        }
        this.resume = resume;
        // The new pair opened a new viewing session: what the old iframe played goes to the old one.
        if (this.watch && grant.watch && grant.watch.session) {
            this.watch.setSession(grant.watch.session);
        }
        const url = new URL(withCaption(withPreload(address), this.tracks, this.caption));
        url.searchParams.set('t', Math.floor(resume.time));
        url.searchParams.set('autoplay', 'false');
        if (!resume.paused) {
            // The page is told now: the new player only reports what happens after it, and may be kept from playing.
            this.paused = true;
            this.sendEvent('iv:playerPaused', null, node);
        }
        $(`#${node}`).replaceWith(buildIframe(node, url.href, grantAttributes(grant)));
        this.shownCaption = this.caption;
        const frame = document.getElementById(node);
        player[node] = new window.playerjs.Player(frame);
        this.guardReady(node);
        player[node].on('ready', () => {
            if (document.getElementById(node) === frame) {
                this.restore(node, frame);
            }
        });
    }

    /**
     * Where the player on screen is.
     *
     * @return {Promise<Object>} time, paused and muted.
     */
    async snapshot() {
        const time = await this.getCurrentTime();
        const paused = await this.isPaused();
        const muted = await this.isMuted();
        return {time: Number(time) || 0, paused, muted};
    }

    /**
     * Put a rebuilt player where the one before it was, then relay its events.
     *
     * The listeners wait for the position: a time before the start, reported while the video is still loading, would
     * send the player back there.
     *
     * @param {string} node The player element's id.
     * @param {HTMLElement} frame The iframe being restored.
     */
    restore(node, frame) {
        const {time, paused, muted} = this.resume;
        if (this.rate !== 1) {
            this.setRate(this.rate);
        }
        if (muted) {
            this.mute();
        }
        player[node].setCurrentTime(Number(time) || 0);
        player[node].getCurrentTime(() => {
            // Replaced meanwhile: the next iframe is restored instead.
            if (document.getElementById(node) !== frame) {
                return;
            }
            this.resume = null;
            this.ended = false;
            this.listenPlay(node);
            this.listen(node);
            if (paused) {
                this.pause();
            } else {
                this.play();
            }
        });
    }

    /**
     * Helper to dispatch events safely.
     * @param {string} name
     * @param {object} details
     * @param {string} elementid
     */
    sendEvent(name, details = null, elementid = null) {
        // eslint-disable-next-line no-nested-ternary
        let el = elementid ? document.getElementById(elementid) : (this.node ? document.getElementById(this.node) : null);
        if (el) {
            dispatchEvent(name, details, el);
        } else {
            dispatchEvent(name, details);
        }
    }

}

export default BunnyStream;
