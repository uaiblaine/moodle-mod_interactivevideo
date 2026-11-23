/* eslint-disable */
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
 * Rutube Player class
 *
 * @module     mod_interactivevideo/player/rutube
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import {dispatchEvent} from 'core/event_dispatcher';
import $ from 'jquery';
import allowAutoplay from 'mod_interactivevideo/player/checkautoplay';
import {get_string as getString} from 'core/str';
import {iframeFromHtml, buildIframe, aspectRatio} from 'mod_interactivevideo/player/embediframe';

/** The hosts Rutube serves its embeds from (rutube.ru/play/embed/). */
const EMBED_HOSTS = ['rutube.ru'];

let player = {};

/**
 * Whether a message event was posted by this player's own Rutube iframe.
 *
 * Any window holding a reference to this page can post to it, and the quality labels these messages
 * carry reach the player's menu.
 *
 * @param {MessageEvent} event The message event
 * @param {HTMLIFrameElement} iframe The Rutube iframe of this player
 * @return {boolean}
 */
const fromPlayer = (event, iframe) => event.origin === 'https://rutube.ru'
    && Boolean(iframe) && event.source === iframe.contentWindow;

/** A Rutube video id as the author's link carries it, with the trailing slash a private link has. */
const VIDEO_ID = /^[A-Za-z0-9_-]+\/?$/;

/** The player iframe's attributes, set by the player rather than taken from the answer. */
const IFRAME_ATTRIBUTES = {
    frameborder: '0',
    allow: 'clipboard-write; autoplay',
    webkitallowfullscreen: '',
    mozallowfullscreen: '',
    allowfullscreen: '',
};

/**
 * The video id and the private key of an author's link, or null when the id is not one.
 *
 * @param {string} link The id and what follows it in the link
 * @param {string} url The whole link
 * @return {{videoId: string, key: string}|null} The id, and the private key encoded for a query string
 */
const parseLink = (link, url) => {
    const videoId = link.split('?')[0];
    if (!VIDEO_ID.test(videoId)) {
        return null;
    }
    // Get the value of the private key url parameter.
    const keys = url.split('/?p=');
    const key = keys.length > 1 ? encodeURIComponent(keys[1].split('&')[0]) : '';
    return {videoId, key};
};

class Rutube {
    /**
     * Constructs a Rutube player instance.
     */
    constructor() {
        this.type = 'rutube';
        this.useAnimationFrame = true;
        this.frequency = 0.25;
        this.support = {
            playbackrate: false,
            quality: true,
            password: false,
        };
    }
    async getInfo(url, node) {
        this.node = node;
        const _this = this;
        let self = this;
        let regex = /(?:https?:\/\/)?(?:www\.)?(?:rutube\.ru\/video\/(?:private\/)?)(.+)/;
        let match = regex.exec(url);
        const link = match ? parseLink(match[1], url) : null;
        if (!link) {
            _this.sendEvent('iv:playerError', {error: url}, _this.node);
            return undefined;
        }
        const {videoId, key: privateKey} = link;
        return new Promise((resolve) => {
            $.ajax({
                url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
                type: 'POST',
                data: {
                    action: 'get_from_url',
                    contextid: M.cfg.contextid,
                    url: `https://rutube.ru/api/play/options/${videoId}${privateKey != '' ? `?p=${privateKey}` : ''}`,
                    sesskey: M.cfg.sesskey,
                },
            }).done(function(data) {
                if (data.html === undefined) {
                    _this.sendEvent('iv:playerError', {error: data}, _this.node);
                }
                self.posterImage = data.thumbnail_url;
                self.totaltime = data.duration / 1000;
                self.title = data.title;
                let iframeurl = `https://rutube.ru/play/embed/${videoId}${privateKey != '' ? `?p=${privateKey}` : ''}`;
                $(`#${node}`).replaceWith(buildIframe(node, iframeurl, IFRAME_ATTRIBUTES));

                player[node] = document.getElementById(node);
                self.player = player[node];
                window.addEventListener('message', function(event) {
                    if (!fromPlayer(event, self.player)) {
                        return;
                    }
                    var message = '';
                    try {
                        message = JSON.parse(event.data);
                    } catch (e) {
                        return;
                    }
                    switch (message.type) {
                        case 'player:ready':
                            resolve({
                                duration: self.totaltime,
                                title: self.title,
                                posterImage: self.posterImage,
                            });
                            break;
                        case 'player:currentTime':
                            self.currentTime = message.data.time;
                            break;
                    };
                });
            });
        });
    }
    /**
     * Load a Rutube player instance.
     * Documented at https://rutube.ru/info/embed
     *
     * @param {string} url - The URL of the Rutube video.
     * @param {number} start - The start time of the video in seconds.
     * @param {number} end - The end time of the video in seconds.
     * @param {object} opts - The options for the player.
     */
    async load(url, start, end, opts = {}) {
        this.showControls = opts.showControls || false;
        const node = opts.node || 'player';
        this.node = node;

        this.allowAutoplay = await allowAutoplay(document.getElementById(node));
        if (!this.allowAutoplay) {
            this.sendEvent('iv:autoplayBlocked', null, this.node);
        }
        this.start = start;
        this.aspectratio = 16 / 9;
        // Sample video: https://rutube.ru/video/9235cf652dcb9d29fb02f3f6692d2a47
        // Private video: https://rutube.ru/video/private/9235cf652dcb9d29fb02f3f6692d2a47/?p=sdf234234234
        const regex = /https:\/\/rutube\.ru\/video\/(?:private\/)?(.+)/;
        let match = regex.exec(url);
        const link = match ? parseLink(match[1], url) : null;
        if (!link) {
            this.sendEvent('iv:playerError', {error: url}, this.node);
            return;
        }
        const {videoId, key: privateKey} = link;
        this.videoId = videoId;
        let self = this;
        $.ajax({
            url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
            type: 'POST',
            data: {
                action: 'get_from_url',
                contextid: M.cfg.contextid,
                url: `https://rutube.ru/api/play/options/${videoId}${privateKey != '' ? `?p=${privateKey}` : ''}`,
                sesskey: M.cfg.sesskey,
            },
        }).done(function(data) {
            if (data.html === undefined) {
                self.sendEvent('iv:playerError', {error: data}, self.node);
            }
            self.posterImage = data.thumbnail_url;
            let totaltime = data.duration / 1000 - self.frequency;
            end = !end ? totaltime : Math.min(end, totaltime);
            end = Number(end.toFixed(2));
            self.end = end;
            self.totaltime = Number(totaltime.toFixed(2));
            self.duration = self.end - self.start;
            self.currentTime = self.start;
            // Only the size is read from the answer's markup, without building it.
            const ratio = aspectRatio(iframeFromHtml(data.html, EMBED_HOSTS));
            if (ratio !== null) {
                self.aspectratio = ratio;
            }
            self.title = data.title;
            let iframeurl = `https://rutube.ru/play/embed/${videoId}${privateKey != '' ? `?p=${privateKey}` : ''}`;
            $(`#${node}`).replaceWith(buildIframe('player', iframeurl, IFRAME_ATTRIBUTES));

            player[node] = document.getElementById('player');
            self.player = player[node];
            self.currentQuality = 'auto';
            window.addEventListener('message', function(event) {
                if (!fromPlayer(event, self.player)) {
                    return;
                }
                var message = '';
                try {
                    message = JSON.parse(event.data);
                } catch (e) {
                    return;
                }
                switch (message.type) {
                    case 'player:qualityList':
                        self.qualities = message.data.list;
                        break;
                    case 'player:currentQuality':
                        self.currentQuality = message.data.quality.isAutoQuality ? 'auto' : message.data.quality.quality;
                        break;
                    case 'player:changeState':
                        if (message.data.state === 'playing') {
                            let currentTime = self.currentTime;
                            self.sendEvent('iv:playerPlay', null, self.node);
                            if (currentTime < self.start) {
                                self.seek(self.start);
                                self.ended = false;
                                self.paused = false;
                                self.sendEvent('iv:playerPlaying', {time: currentTime, rate: 1}, self.node);
                                return;
                            }
                            if (!self.ended && currentTime >= self.end) {
                                self.ended = true;
                                self.paused = true;
                                self.sendEvent('iv:playerEnded', null, self.node);
                                return;
                            }
                            self.paused = false;
                            self.ended = false;
                            self.sendEvent('iv:playerPlaying', {
                                time: currentTime,
                                rate: 1,
                            }, self.node);
                        } else if (message.data.state === 'paused' || message.data.state === 'pause') {
                            self.paused = true;
                            self.sendEvent('iv:playerPaused', null, self.node);
                        } else if (message.data.state === 'ended' || message.data.state === 'stopped') {
                            self.ended = true;
                            self.paused = true;
                            self.sendEvent('iv:playerEnded', null, self.node);
                        }
                        break;
                    case 'player:ready':
                        self.sendEvent('iv:playerReady', null, self.node);
                        break;
                    case 'player:currentTime':
                        self.currentTime = message.data.time;
                        if (self.currentTime < self.start) {
                            self.currentTime = self.start;
                            self.seek(self.start);
                        }
                        if (self.currentTime > self.end + self.frequency) {
                            self.seek(self.end - self.frequency);
                        }
                        if (self.state === 'paused') {
                            self.sendEvent('iv:playerSeek', {time: self.currentTime}, self.node);
                        }
                        break;
                    case 'player:rollState':
                        if (message.data.state === 'play') { // Ad started
                            $(".video-block, #video-block").addClass('d-none');
                            $("#start-screen").addClass('bg-transparent d-none');
                            $('#annotation-canvas').removeClass('d-none w-0');
                        } else if (message.data.state === 'complete') { // Ad complete/error
                            $(".video-block, #video-block").removeClass('d-none');
                            $("#start-screen").removeClass('bg-transparent d-none');
                        }
                        break;
                    case 'player:error':
                        self.sendEvent('iv:playerError', {error: message.data}, self.node);
                        break;
                };
            });
        }).catch(function(error) {
            self.sendEvent('iv:playerError', {error: error}, self.node);
        });
    }
    doCommand(commandJSON) {
        if (!player[this.node]) {
            return null;
        }
        return player[this.node].contentWindow.postMessage(JSON.stringify(commandJSON), '*');
    }
    /**
     * Plays the video using the Rutube player instance.
     *
     */
    play() {
        this.doCommand({type: 'player:play', data: {}});
        if (!this.showControls && !this.controlHidden) {
            this.doCommand({type: 'player:hideControls', data: {}});
            this.controlHidden = true;
        }
        this.paused = false;
    }
    /**
     * Pauses the Rutube player.
     *
     * This method calls the `pause` function on the `player` object to pause the video playback.
     */
    async pause() {
        await this.doCommand({type: 'player:pause', data: {}});
        this.paused = true;
        return true;
    }
    /**
     * Stops the video playback and sets the current time to the specified start time.
     *
     * @param {number} starttime - The time in seconds to which the video should be set before pausing.
     */
    stop(starttime) {
        this.doCommand({type: 'player:stop', data: {}});
    }
    /**
     * Seeks the video to a specified time.
     *
     * @param {number} time - The time in seconds to seek to.
     * @returns {Promise<number>} A promise that resolves to the time in seconds to which the video was seeked.
     */
    seek(time) {
        if (!time || isNaN(time)) {
            return;
        }
        if (time < 0) {
            time = 0;
        }
        let currentTime = this.getCurrentTime();
        this.sendEvent('iv:playerSeekStart', {time: currentTime}, this.node);
        this.ended = false;
        this.doCommand({type: 'player:setCurrentTime', data: {time}});
        this.sendEvent('iv:playerSeek', {time: time}, this.node);
        return time;
    }
    /**
     * Retrieves the current playback time of the video.
     *
     * @returns {Promise<number>} A promise that resolves to the current time in seconds.
     */
    getCurrentTime() {
        if (!player[this.node]) {
            return 0;
        }
        return this.currentTime;
    }
    /**
     * Asynchronously retrieves the duration of the video.
     *
     * @returns {Promise<number>} A promise that resolves to the duration of the video in seconds.
     */
    getDuration() {
        if (!player[this.node]) {
            return 0;
        }
        const totaltime = Number(this.totaltime);
        return Number.isFinite(totaltime) ? totaltime : 0;
    }
    /**
     * Checks if the Rutube player is paused.
     *
     * @returns {Promise<boolean>} A promise that resolves to a boolean indicating whether the player is paused.
     */
    isPaused() {
        if (!player[this.node]) {
            return true;
        }
        return this.paused;
    }
    /**
     * Checks if the Rutube player is currently playing.
     *
     * @returns {Promise<boolean>} A promise that resolves to `true` if the player is playing, otherwise `false`.
     */
    isPlaying() {
        if (!player[this.node]) {
            return false;
        }
        return !this.paused;
    }
    /**
     * Checks if the Rutube player has ended.
     *
     * @function isEnded
     * @returns {Promise<boolean>} A promise that resolves to a boolean indicating whether the player has ended.
     */
    isEnded() {
        if (!player[this.node]) {
            return false;
        }
        return this.ended || this.currentTime >= this.end;
    }
    /**
     * Calculates the aspect ratio of the video.
     * If the video's aspect ratio is greater than 16:9, it returns the actual aspect ratio.
     * Otherwise, it returns the 16:9 aspect ratio.
     *
     * @returns {Promise<number>} The aspect ratio of the video.
     */
    ratio() {
        if (!player[this.node]) {
            return 16 / 9;
        }
        return this.aspectratio;
    }
    /**
     * Destroys the Rutube player instance if it is initialized.
     * If the player is not initialized, logs an error message to the console.
     */
    destroy() {
        $(this.player).remove();
        player[this.node] = null;
        this.sendEvent('iv:playerDestroyed', null, this.node);
    }
    /**
     * Asynchronously retrieves the current state of the video player.
     *
     * @returns {Promise<string>} A promise that resolves to a string indicating the player's state, either 'paused' or 'playing'.
     */
    async getState() {
        if (!player[this.node]) {
            return 'paused';
        }
        const paused = await player[this.node].isPaused();
        return paused ? 'paused' : 'playing';
    }
    /**
     * Sets the playback rate for the Rutube player.
     *
     * @param {number} rate - The desired playback rate.
     *                        This should be a value supported by the Rutube player.
     */
    setRate(rate) {
        if (!player[this.node]) {
            return;
        }
        return rate;
    }
    /**
     * Get the playback rate of the video
     * @return {Number}
     */
    getRate() {
        return 1;
    }
    /**
     * Mutes the Rutube player by setting the volume to 0.
     */
    mute() {
        this.doCommand({type: 'player:mute', data: {}});
        this.muted = true;
        this.sendEvent('iv:playerVolumeChange', {volume: 0}, this.node);
    }
    /**
     * Unmutes the Rutube player by setting the volume to 1.
     */
    unMute() {
        this.doCommand({type: 'player:unMute', data: {}});
        this.doCommand({type: 'player:setVolume', data: {volume: 1}});
        this.muted = false;
        this.sendEvent('iv:playerVolumeChange', {volume: 1}, this.node);
    }

    isMuted() {
        if (!player[this.node]) {
            return false;
        }
        return this.muted;
    }

    /**
     * Set quality of the video (NOT IMPLEMENTED)
     * @param {String} quality
     */
    async setQuality(quality) {
        return this.doCommand({type: 'player:changeQuality', data: {quality}});
    }
    /**
     * Get the available qualities of the video (NOT IMPLEMENTED)
     */
    async getQualities() {
        if (!player[this.node]) {
            return null;
            }
        return {
            qualities: ['auto', ...this.qualities],
            qualitiesLabel: [await getString('auto', 'mod_interactivevideo'), ...this.qualities],
            currentQuality: this.currentQuality,
        };
    }

    /**
     * Set subtitle of the video (NOT IMPLEMENTED)
     *  @param {String} language
     */
    async setCaption(language) {
        return false;
    }

    /**
     * Returns the original Rutube player instance.
     *
     * @returns {Object} The Rutube player instance.
     */
    originalPlayer() {
        return player[this.node];
    }

    /**
     * Helper to dispatch events safely.
     * @param {string} name
     * @param {object} details
     * @param {string} elementid
     */
    sendEvent(name, details = null, elementid = null) {
        let el = elementid ? document.getElementById(elementid) : (this.node ? document.getElementById(this.node) : null);
        if (el) {
            dispatchEvent(name, details, el);
        } else {
            dispatchEvent(name, details);
        }
    }

}

export default Rutube;
