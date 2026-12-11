var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * A TUS 1.0 client for Bunny Stream's direct upload, written for what Bunny was measured to do.
 *
 * The facts it follows (bunny-stream-video-hub design record, 12.1): the four signature headers go on every request,
 * HEAD included, or Bunny answers 400; `Location` is relative and is resolved against the endpoint; an upload resumes
 * by HEAD for its offset, with a fresh signature for the same video when the first one is near its end; HEAD answers
 * 404 once the expiry of the signature that created the upload has passed, and the upload then starts again with a
 * new POST for the same video; a PATCH at the wrong offset answers 409; the `title` metadata replaces the video's
 * title, so it is sent exactly as the server returned it, or not at all.
 *
 * The network is a parameter ({@see Send}) so that the whole sequence is tested without a browser.
 *
 * @module     mod_interactivevideo/bunny_tus
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
const CHUNK_BYTES = 5 * 1024 * 1024;
const RESIGN_MARGIN = 120;
const TUS_VERSION = "1.0.0";
const MAX_REFUSALS = 3;
class TusError extends Error {
  static {
    __name(this, "TusError");
  }
  status;
  /**
   * @param status The HTTP status.
   * @param message What happened.
   */
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}
const signatureHeaders = /* @__PURE__ */ __name((signed) => ({
  "AuthorizationSignature": signed.signature,
  "AuthorizationExpire": String(signed.expires),
  "LibraryId": String(signed.libraryid),
  "VideoId": signed.guid,
  "Tus-Resumable": TUS_VERSION
}), "signatureHeaders");
const metadataHeader = /* @__PURE__ */ __name((title) => {
  if (title === "") {
    return null;
  }
  let binary = "";
  new TextEncoder().encode(title).forEach((byte) => {
    binary += String.fromCharCode(byte);
  });
  return `title ${btoa(binary)}`;
}, "metadataHeader");
const resolveLocation = /* @__PURE__ */ __name((location, endpoint) => {
  if (!location) {
    return null;
  }
  try {
    const url = new URL(location, endpoint);
    return url.origin === new URL(endpoint).origin ? url.href : null;
  } catch {
    return null;
  }
}, "resolveLocation");
const needsResign = /* @__PURE__ */ __name((signed, now) => signed.expires - now < RESIGN_MARGIN, "needsResign");
const retryDelay = /* @__PURE__ */ __name((failures, random) => {
  const base = Math.min(6e4, 2e3 * 2 ** Math.max(0, failures - 1));
  return Math.round(base / 2 + base / 2 * random);
}, "retryDelay");
class TusUpload {
  static {
    __name(this, "TusUpload");
  }
  file;
  send;
  events;
  now;
  wait;
  signed;
  url;
  aborted = false;
  /**
   * @param file The file.
   * @param signed The signature from start_upload or resume_upload.
   * @param url The upload URL of an earlier attempt, or null for a new upload.
   * @param events What the page is told.
   * @param send The network.
   * @param now The time in Unix seconds.
   * @param wait Wait before an attempt after a failure.
   */
  constructor(file, signed, url, events, send, now = () => Math.floor(Date.now() / 1e3), wait = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms))) {
    this.file = file;
    this.signed = signed;
    this.url = url;
    this.events = events;
    this.send = send;
    this.now = now;
    this.wait = wait;
  }
  /** Stop after the request in flight. */
  abort() {
    this.aborted = true;
  }
  /**
   * Upload until Bunny holds the whole file.
   *
   * @returns Resolves once the last byte is acknowledged.
   * @throws TusError When Bunny refuses for good, or the upload was aborted (status 0).
   */
  async run() {
    let failures = 0;
    let refusals = 0;
    let offset = null;
    while (!this.aborted) {
      try {
        if (needsResign(this.signed, this.now())) {
          this.signed = await this.events.resign();
        }
        if (this.url === null) {
          await this.create();
          offset = 0;
        } else if (offset === null) {
          offset = await this.head();
          if (offset === null) {
            this.url = null;
            continue;
          }
        }
        this.events.progress(offset, this.file.size);
        if (offset >= this.file.size) {
          return;
        }
        const next = await this.patch(offset);
        if (next === null) {
          offset = null;
          refusals++;
        } else {
          offset = next;
          refusals = 0;
        }
        failures = 0;
      } catch (error) {
        if (error instanceof TusError) {
          if (error.status === 400 && refusals < MAX_REFUSALS) {
            refusals++;
            this.signed = await this.events.resign();
            offset = null;
            continue;
          }
          throw error;
        }
        failures++;
        offset = null;
        const delay = retryDelay(failures, Math.random());
        this.events.offline(delay);
        await this.wait(delay);
      }
      if (refusals > MAX_REFUSALS) {
        throw new TusError(409, "offset");
      }
    }
    throw new TusError(0, "aborted");
  }
  /** POST a new upload for the video and keep its URL. */
  async create() {
    const headers = { ...signatureHeaders(this.signed), "Upload-Length": String(this.file.size) };
    const metadata = metadataHeader(this.signed.title);
    if (metadata !== null) {
      headers["Upload-Metadata"] = metadata;
    }
    const answer = await this.send("POST", this.signed.endpoint, headers, null, () => void 0);
    if (answer.status !== 201) {
      throw new TusError(answer.status, "create");
    }
    const url = resolveLocation(answer.header("Location"), this.signed.endpoint);
    if (url === null) {
      throw new TusError(answer.status, "location");
    }
    this.url = url;
    this.events.located(url);
  }
  /**
   * The offset Bunny holds.
   *
   * @returns The offset, or null when the upload no longer exists (404).
   */
  async head() {
    const answer = await this.send("HEAD", this.url, signatureHeaders(this.signed), null, () => void 0);
    if (answer.status === 404) {
      return null;
    }
    const offset = Number(answer.header("Upload-Offset"));
    if (answer.status !== 200 || !Number.isInteger(offset) || offset < 0) {
      throw new TusError(answer.status, "head");
    }
    return offset;
  }
  /**
   * Send one chunk from an offset.
   *
   * @param offset Where the chunk starts.
   * @returns The new offset, or null on a 409.
   */
  async patch(offset) {
    const chunk = this.file.slice(offset, Math.min(this.file.size, offset + CHUNK_BYTES));
    const headers = {
      ...signatureHeaders(this.signed),
      "Upload-Offset": String(offset),
      "Content-Type": "application/offset+octet-stream"
    };
    const answer = await this.send("PATCH", this.url, headers, chunk, (sent) => {
      this.events.progress(Math.min(this.file.size, offset + sent), this.file.size);
    });
    if (answer.status === 409) {
      return null;
    }
    if (answer.status === 404) {
      return null;
    }
    const next = Number(answer.header("Upload-Offset"));
    if (answer.status !== 204 || !Number.isInteger(next) || next <= offset) {
      throw new TusError(answer.status, "patch");
    }
    return next;
  }
}
const xhrSend = /* @__PURE__ */ __name((method, url, headers, body, progress) => new Promise((resolve, reject) => {
  const xhr = new XMLHttpRequest();
  xhr.open(method, url);
  Object.entries(headers).forEach(([name, value]) => xhr.setRequestHeader(name, value));
  xhr.upload.addEventListener("progress", (e) => progress(e.loaded));
  xhr.addEventListener("load", () => resolve({ status: xhr.status, header: /* @__PURE__ */ __name((name) => xhr.getResponseHeader(name), "header") }));
  xhr.addEventListener("error", () => reject(new Error("network")));
  xhr.addEventListener("timeout", () => reject(new Error("timeout")));
  xhr.send(body);
}), "xhrSend");
export {
  CHUNK_BYTES,
  RESIGN_MARGIN,
  TusError,
  TusUpload,
  metadataHeader,
  needsResign,
  resolveLocation,
  retryDelay,
  signatureHeaders,
  xhrSend
};
//# sourceMappingURL=bunny_tus.dev.js.map
