var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * The network side of the resumable video upload: the web services, the chunk route, one writer per session.
 *
 * The chunk route is a 5.3 router route (classes/route/controller/upload_controller.php); its URL and the
 * largest chunk come from start_upload or take_over_upload, never built here. The session key and the
 * chunk's SHA-256 travel in the query, because the router drops undeclared parameters and never parses the
 * body. A logged-out chunk is answered by a redirect to the login page, so every chunk is posted with
 * redirect: 'manual' and an opaque redirect read as a lost session.
 *
 * One writer: the Web Locks API lets one tab of a browser send a session's chunks; the others follow its
 * progress on a BroadcastChannel. Across browsers the server's lease decides.
 *
 * @module     mod_interactivevideo/upload_transport
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import { fetchOne } from "@moodle/lms/core/ajax";
import config from "@moodle/lms/core/config";
import {
  adaptChunkSize,
  backoffDelay,
  chunkAction,
  fingerprintMaterial,
  fingerprintRanges,
  initialChunkSize,
  MAX_RESYNCS,
  nextChunk,
  sameOrigin,
  secondsLeft,
  shrunkChunkSize,
  smoothSpeed,
  toHex
} from "./upload_logic";
const PREFIX = "mod_interactivevideo_";
const call = /* @__PURE__ */ __name((name, args) => fetchOne({ methodname: PREFIX + name, args }), "call");
const checkVideo = /* @__PURE__ */ __name((courseid, measurement) => {
  const { videobitrate: ignored, ...sent } = measurement;
  void ignored;
  return call("check_video", { courseid, ...sent });
}, "checkVideo");
const startUpload = /* @__PURE__ */ __name((courseid, file, fingerprint2, converted = false, origin = { cmid: 0, section: -1 }) => call("start_upload", {
  courseid,
  filename: file.name,
  filesize: file.size,
  fingerprint: fingerprint2,
  converted,
  cmid: origin.cmid,
  section: origin.section
}), "startUpload");
const uploadStatus = /* @__PURE__ */ __name((uploadid, lease = "") => call("upload_status", { uploadid, lease }), "uploadStatus");
const takeOverUpload = /* @__PURE__ */ __name((uploadid) => call("take_over_upload", { uploadid }), "takeOverUpload");
const discardUpload = /* @__PURE__ */ __name((uploadid) => call("discard_upload", { uploadid }), "discardUpload");
const listUploads = /* @__PURE__ */ __name((courseid) => call("list_incomplete_uploads", { courseid, includeready: true }), "listUploads");
const acknowledgeUpload = /* @__PURE__ */ __name((uploadid) => call("acknowledge_upload", { uploadid }), "acknowledgeUpload");
const sha256 = /* @__PURE__ */ __name(async (data) => toHex(await crypto.subtle.digest("SHA-256", data)), "sha256");
const fingerprint = /* @__PURE__ */ __name(async (file) => {
  const { head, tail } = fingerprintRanges(file.size);
  const headhex = await sha256(await file.slice(head.start, head.end).arrayBuffer());
  const tailhex = await sha256(await file.slice(tail.start, tail.end).arrayBuffer());
  const material = fingerprintMaterial(file.name, file.size, file.lastModified, headhex, tailhex);
  return sha256(new TextEncoder().encode(material));
}, "fingerprint");
const postChunk = /* @__PURE__ */ __name(async (chunkurl, lease, start, end, bytes, signal) => {
  if (!sameOrigin(chunkurl, config.wwwroot, window.location.href)) {
    return { status: -1, type: "refused", body: { error: "origin" } };
  }
  const url = new URL(chunkurl, window.location.href);
  url.searchParams.set("start", String(start));
  url.searchParams.set("end", String(end));
  url.searchParams.set("sha256", await sha256(bytes));
  url.searchParams.set("lease", lease);
  url.searchParams.set("sesskey", config.sesskey);
  try {
    const response = await fetch(url.toString(), {
      method: "POST",
      body: bytes,
      headers: { "Content-Type": "application/octet-stream" },
      credentials: "same-origin",
      redirect: "manual",
      cache: "no-store",
      signal
    });
    let body = null;
    if (response.type !== "opaqueredirect") {
      body = await response.json().catch(() => null);
    }
    return { status: response.type === "opaqueredirect" ? 0 : response.status, type: response.type, body };
  } catch {
    return { status: 0, type: "error", body: null };
  }
}, "postChunk");
const lockName = /* @__PURE__ */ __name((uploadid) => `mod_interactivevideo-upload-${uploadid}`, "lockName");
const CHANNEL = "mod_interactivevideo-upload";
const heldInAnotherTab = /* @__PURE__ */ __name(async (uploadid) => {
  if (!navigator.locks) {
    return false;
  }
  const state = await navigator.locks.query();
  return (state.held ?? []).some((lock) => lock.name === lockName(uploadid));
}, "heldInAnotherTab");
class PageGuard {
  static {
    __name(this, "PageGuard");
  }
  wakelock = null;
  held = false;
  beforeunload = /* @__PURE__ */ __name((e) => {
    e.preventDefault();
    e.returnValue = "";
  }, "beforeunload");
  visible = /* @__PURE__ */ __name(() => {
    if (document.visibilityState === "visible") {
      this.request();
    }
  }, "visible");
  /** Start holding. */
  hold() {
    if (this.held) {
      return;
    }
    this.held = true;
    window.addEventListener("beforeunload", this.beforeunload);
    document.addEventListener("visibilitychange", this.visible);
    this.request();
  }
  /** Stop holding. */
  release() {
    if (!this.held) {
      return;
    }
    this.held = false;
    window.removeEventListener("beforeunload", this.beforeunload);
    document.removeEventListener("visibilitychange", this.visible);
    this.wakelock?.release().catch(() => null);
    this.wakelock = null;
  }
  /**
   * Release a wake lock granted after the guard was released.
   *
   * @param sentinel The lock.
   */
  static drop(sentinel) {
    sentinel.release().catch(() => null);
  }
  /** Ask for the screen wake lock, once. */
  request() {
    if (!("wakeLock" in navigator) || this.wakelock || !this.held) {
      return;
    }
    navigator.wakeLock.request("screen").then((sentinel) => {
      if (!this.held) {
        PageGuard.drop(sentinel);
        return sentinel;
      }
      this.wakelock = sentinel;
      sentinel.addEventListener("release", () => {
        this.wakelock = null;
      });
      return sentinel;
    }).catch(() => null);
  }
}
class UploadRun {
  static {
    __name(this, "UploadRun");
  }
  session;
  file;
  events;
  controller = new AbortController();
  channel = null;
  guard = new PageGuard();
  wakeup = null;
  speed = 0;
  lastwritten = Date.now();
  stoppedflag = false;
  /**
   * @param file The file being uploaded.
   * @param session The session, with a lease granted to this page.
   * @param events Where progress goes.
   */
  constructor(file, session, events) {
    this.file = file;
    this.session = session;
    this.events = events;
  }
  /**
   * Run under the session's lock, holding a screen wake lock and the leave warning while it sends.
   *
   * @returns False when another tab of this browser holds the lock, so nothing was sent; true otherwise.
   */
  async start() {
    if (!navigator.locks) {
      await this.guarded();
      return true;
    }
    return navigator.locks.request(lockName(this.session.uploadid), { ifAvailable: true }, async (lock) => {
      if (!lock) {
        return false;
      }
      await this.guarded();
      return true;
    });
  }
  /** Retry at once instead of waiting out the backoff. */
  retryNow() {
    this.wakeup?.();
  }
  /** Stop sending; the session stays on the server for a later resume. */
  abort() {
    this.stoppedflag = true;
    this.controller.abort();
    this.wakeup?.();
  }
  /**
   * The run with its page-level guards around it.
   *
   * @returns Nothing.
   */
  async guarded() {
    const online = /* @__PURE__ */ __name(() => this.wakeup?.(), "online");
    window.addEventListener("online", online);
    this.channel = typeof BroadcastChannel === "function" ? new BroadcastChannel(CHANNEL) : null;
    this.guard.hold();
    try {
      await this.loop();
    } finally {
      window.removeEventListener("online", online);
      this.guard.release();
      this.channel?.close();
      this.channel = null;
    }
  }
  /**
   * Wait for a delay, or less when the browser comes back online or the page asks to retry now.
   *
   * @param ms The delay.
   * @returns Nothing.
   */
  wait(ms) {
    return new Promise((resolve) => {
      let timer = 0;
      const done = /* @__PURE__ */ __name(() => {
        window.clearTimeout(timer);
        this.wakeup = null;
        resolve();
      }, "done");
      timer = window.setTimeout(done, ms);
      this.wakeup = done;
    });
  }
  /**
   * Tell the page and the other tabs where the upload stands.
   *
   * @param state The session state.
   */
  report(state) {
    const progress = {
      uploadid: this.session.uploadid,
      received: this.session.receivedbytes,
      total: this.session.filesize,
      speed: this.speed,
      secondsLeft: secondsLeft(this.session.filesize - this.session.receivedbytes, this.speed),
      state
    };
    this.events.progress(progress);
    this.channel?.postMessage(progress);
  }
  /**
   * Send until the server has the whole file or a reason to stop comes back.
   *
   * @returns Nothing.
   */
  async loop() {
    let max = this.session.maxchunkbytes;
    let size = initialChunkSize(max);
    let attempt = 0;
    let shrinks = 0;
    let resyncs = 0;
    this.lastwritten = Date.now();
    this.report(this.session.state);
    while (!this.stoppedflag) {
      const range = nextChunk(this.session.receivedbytes, this.session.filesize, size);
      if (!range) {
        this.events.finished(this.session.state);
        return;
      }
      const began = performance.now();
      const bytes = await this.file.slice(range.start, range.end).arrayBuffer();
      const answer = await postChunk(
        this.session.chunkurl,
        this.session.lease,
        range.start,
        range.end,
        bytes,
        this.controller.signal
      );
      if (this.stoppedflag) {
        return;
      }
      const action = chunkAction(answer);
      const body = answer.body ?? {};
      if (action === "written") {
        const elapsed = performance.now() - began;
        attempt = 0;
        shrinks = 0;
        resyncs = 0;
        this.lastwritten = Date.now();
        this.session.receivedbytes = Number(body.receivedbytes ?? range.end);
        this.session.state = String(body.state ?? "uploading");
        if (elapsed > 0) {
          this.speed = smoothSpeed(this.speed, (range.end - range.start) / (elapsed / 1e3));
        }
        size = adaptChunkSize(range.end - range.start, elapsed, max);
        this.report(this.session.state);
        if (this.session.state !== "uploading" && this.session.state !== "created") {
          this.events.finished(this.session.state);
          return;
        }
        continue;
      }
      if (action === "retry") {
        attempt++;
        const delay = backoffDelay(attempt, Math.random());
        this.events.offline(delay, Date.now() - this.lastwritten, this.session.receivedbytes);
        await this.wait(delay);
        continue;
      }
      if (action === "shrink") {
        const next = shrunkChunkSize(range.end - range.start, body.maxchunkbytes);
        if (next === null) {
          this.events.stopped("fatal", { error: "toolarge" });
          return;
        }
        max = next;
        size = Math.min(size, max);
        shrinks++;
        await this.wait(backoffDelay(shrinks, Math.random()));
        continue;
      }
      if (action === "resync") {
        resyncs++;
        if (resyncs > MAX_RESYNCS) {
          this.events.stopped("fatal", body);
          return;
        }
        const told = Number(body.receivedbytes);
        if (Number.isFinite(told) && told >= 0) {
          this.session.receivedbytes = told;
        }
        await this.wait(backoffDelay(resyncs, Math.random()));
        continue;
      }
      if (action === "leaseexpired") {
        try {
          const taken = await takeOverUpload(this.session.uploadid);
          this.session = { ...this.session, ...taken };
          max = taken.maxchunkbytes;
          size = Math.min(size, max);
          continue;
        } catch {
          this.events.stopped("leaselost", body);
          return;
        }
      }
      this.events.stopped(action, body);
      return;
    }
  }
}
export {
  CHANNEL,
  PageGuard,
  UploadRun,
  acknowledgeUpload,
  checkVideo,
  discardUpload,
  fingerprint,
  heldInAnotherTab,
  listUploads,
  lockName,
  postChunk,
  sha256,
  startUpload,
  takeOverUpload,
  uploadStatus
};
//# sourceMappingURL=upload_transport.dev.js.map
