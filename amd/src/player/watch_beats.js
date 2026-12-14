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
 * The beats of a viewing session: the ranges the player played, reported to the server.
 *
 * The server opened the session when it handed out the playback pair, and credits each beat within real elapsed time
 * (\mod_interactivevideo\local\watch\recorder): what is sent here is a claim, never the fact completion reads. A range
 * grows while the position advances in small steps; a seek, a pause or a jump closes it. A beat goes every interval
 * while something was played, and at once on pause, end, seek and when the page is hidden (navigator.sendBeacon).
 *
 * @module     mod_interactivevideo/player/watch_beats
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import Ajax from 'core/ajax';

/** The web service a beat calls. */
const METHOD = 'mod_interactivevideo_watch_beat';

/** Seconds of video between two reports of the position that are still one range (a report every 250 ms at 2x). */
const GAP = 1.5;

/** The most ranges one beat carries; the server reads no more. */
const MAX_RANGES = 100;

/** Refusals after which the session takes no more beats. */
const FINAL_ERRORS = ['watchsessionnotfound', 'watchsessionexpired', 'watchvideochanged'];

export default class WatchBeats {
    /**
     * @param {string} session The session key from the playback answer.
     * @param {number} interval Seconds between beats while playing.
     */
    constructor(session, interval) {
        this.session = String(session);
        this.pending = [];
        this.current = null;
        this.last = null;
        this.stopped = false;
        this.onHide = () => this.flush(true);
        window.addEventListener('pagehide', this.onHide);
        this.timer = setInterval(() => this.flush(false), Math.max(5, Number(interval) || 20) * 1000);
    }

    /**
     * Use the session of a new playback pair (the iframe was built again): what was played so far goes to the old one.
     *
     * @param {string} session The new key.
     */
    setSession(session) {
        this.interrupt();
        this.flush(false);
        this.session = String(session);
    }

    /**
     * The player reported its position while playing.
     *
     * @param {number} seconds The position.
     */
    position(seconds) {
        const time = Number(seconds);
        if (this.stopped || !Number.isFinite(time)) {
            return;
        }
        if (this.last !== null && time >= this.last && time - this.last <= GAP) {
            if (this.current) {
                this.current.end = time;
            } else {
                this.current = {start: this.last, end: time};
            }
        } else {
            this.close();
        }
        this.last = time;
    }

    /**
     * Playing stopped or jumped (pause, end, seek): the range is closed and the next position starts a new one.
     */
    interrupt() {
        this.close();
        this.last = null;
    }

    /**
     * Put the open range on the list to send; the next position continues from where it ended.
     */
    close() {
        if (this.current && this.current.end > this.current.start) {
            this.pending.push(this.current);
        }
        this.current = null;
    }

    /**
     * Send what was played since the last beat.
     *
     * @param {boolean} beacon Whether the page is going away: then the beat is a beacon, whose answer nobody reads.
     */
    flush(beacon) {
        this.close();
        if (this.stopped || !this.pending.length) {
            return;
        }
        const ranges = this.pending.splice(0, MAX_RANGES);
        const request = {methodname: METHOD, args: {session: this.session, ranges}};
        if (beacon && navigator.sendBeacon) {
            const url = `${M.cfg.wwwroot}/lib/ajax/service.php?sesskey=${M.cfg.sesskey}&info=${METHOD}`;
            const body = new Blob([JSON.stringify([{index: 0, ...request}])], {type: 'text/plain;charset=UTF-8'});
            navigator.sendBeacon(url, body);
            return;
        }
        Ajax.call([request])[0].catch((error) => this.failed(error, ranges));
    }

    /**
     * A beat was not taken: a final refusal stops the session, anything else keeps its ranges for the next beat.
     *
     * @param {Object} error The refusal.
     * @param {Array} ranges The ranges the beat carried.
     */
    failed(error, ranges) {
        if (error && FINAL_ERRORS.includes(error.errorcode)) {
            this.stop();
            return;
        }
        this.pending = ranges.concat(this.pending).slice(0, MAX_RANGES);
    }

    /**
     * Send what is left and take no more positions.
     */
    stop() {
        if (!this.stopped) {
            this.flush(false);
        }
        this.stopped = true;
        this.pending = [];
        clearInterval(this.timer);
        window.removeEventListener('pagehide', this.onHide);
    }
}
