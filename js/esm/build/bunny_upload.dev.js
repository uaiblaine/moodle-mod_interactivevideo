var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * The upload panel when the site sends uploads to Bunny Stream (templates/bunny_upload_panel.mustache).
 *
 * The same five stages as the Moodle upload (video_upload.ts), with Bunny's transport: choose; check, which is the
 * browser's own measurement against local_bunnystream's limits (Bunny converts any format, so no format rules); upload,
 * over TUS (bunny_tus.ts) with pause, resume and the same-file banner after a closed page; processing, which polls
 * local_bunnystream's status service for Bunny's real percentage and its outcome; ready. The activity may be saved
 * from the moment Bunny holds the file: the panel then hands the form the video's link, and the conversion goes on
 * without the page.
 *
 * What a later visit needs to resume (the video, the upload URL, the file's name, size and date) is kept in this
 * browser's localStorage, per course; the signatures are not kept, and a resume asks the server for a new one.
 *
 * A second tab, when the template renders it, lists the videos of the site's library this course may use (ajax.php
 * list_bunnystream, searched and paged on the server). Choosing one hands the form its guid as an upload does; the
 * server decides again on save, and the preview's token is the player's own request.
 *
 * @module     mod_interactivevideo/bunny_upload
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import { fetchOne } from "@moodle/lms/core/ajax";
import { TusError, TusUpload, resolveLocation, xhrSend } from "./bunny_tus";
import { PageGuard } from "./upload_transport";
import { measure } from "./video_measure";
const WHOLE = "all";
const SEARCH_MS = 400;
const POLL_MS = 4e3;
const EMBED_BASE = "https://player.mediadelivery.net/embed/";
const str = /* @__PURE__ */ __name((key, param) => M.util.get_string(key, "mod_interactivevideo", param), "str");
const call = /* @__PURE__ */ __name((name, args) => fetchOne({ methodname: "local_bunnystream_" + name, args }), "call");
const size = /* @__PURE__ */ __name((bytes) => bytes >= 1024 ** 3 ? `${(bytes / 1024 ** 3).toFixed(1)} GB` : `${(bytes / 1024 ** 2).toFixed(1)} MB`, "size");
const clock = /* @__PURE__ */ __name((seconds) => {
  const s = Math.round(seconds);
  const h = Math.floor(s / 3600);
  const m = Math.floor(s % 3600 / 60);
  const rest = String(s % 60).padStart(2, "0");
  return h > 0 ? `${h}:${String(m).padStart(2, "0")}:${rest}` : `${m}:${rest}`;
}, "clock");
const errorText = /* @__PURE__ */ __name((error) => {
  if (typeof error === "object" && error !== null && "message" in error) {
    return String(error.message);
  }
  return String(error);
}, "errorText");
const fetchLibrary = /* @__PURE__ */ __name(async (search, collection, page, showhidden = false, service = false) => {
  if (service) {
    return call("list_library", { contextid: Number(M.cfg.contextid), search, collection, page, showhidden });
  }
  const body = new URLSearchParams({
    action: "list_bunnystream",
    contextid: String(M.cfg.contextid),
    sesskey: M.cfg.sesskey,
    search,
    collection,
    page: String(page),
    showhidden: showhidden ? "1" : "0"
  });
  const response = await fetch(`${M.cfg.wwwroot}/mod/interactivevideo/ajax.php`, {
    method: "POST",
    body,
    credentials: "same-origin"
  });
  const data = await response.json();
  if (!data || typeof data !== "object" || data.error || data.errorcode || !Array.isArray(data.items)) {
    throw new Error(String(data?.error ?? data?.errorcode ?? response.status));
  }
  return data;
}, "fetchLibrary");
const itemState = /* @__PURE__ */ __name((item) => {
  if (item.outcome === "failed") {
    return ["danger", str("bunnylibrary_status_failed")];
  }
  if (!item.pickable) {
    return ["neutral", str("bunnylibrary_status_notuploaded")];
  }
  if (item.status === 4) {
    return ["success", str("bunnylibrary_status_ready")];
  }
  return ["info", str("bunnylibrary_status_processing")];
}, "itemState");
const elementDuration = /* @__PURE__ */ __name((file) => new Promise((resolve) => {
  const video = document.createElement("video");
  const url = URL.createObjectURL(file);
  const done = /* @__PURE__ */ __name((value) => {
    URL.revokeObjectURL(url);
    resolve(Number.isFinite(value) && value > 0 ? value : 0);
  }, "done");
  video.preload = "metadata";
  video.addEventListener("loadedmetadata", () => done(video.duration));
  video.addEventListener("error", () => done(0));
  video.src = url;
}), "elementDuration");
class BunnyPanel {
  static {
    __name(this, "BunnyPanel");
  }
  root;
  options;
  contextid;
  maxbytes;
  maxduration;
  storekey;
  guard = new PageGuard();
  stage = "choose";
  run = null;
  current = null;
  file = null;
  timer = 0;
  handed = false;
  library;
  librarySearch = "";
  libraryCollection = "";
  libraryPageNo = 1;
  libraryShowHidden = false;
  libraryLoaded = false;
  libraryRequest = 0;
  searchTimer = 0;
  /**
   * @param options The caller's options.
   */
  constructor(options) {
    this.options = options;
    this.root = options.root;
    this.contextid = Number(this.root.dataset.contextid);
    this.maxbytes = Number(this.root.dataset.maxbytes) || 0;
    this.maxduration = Number(this.root.dataset.maxduration) || 0;
    const courseid = Number(this.root.dataset.courseid);
    this.storekey = `mod_interactivevideo-bunny-${courseid}-${Number(this.root.dataset.userid)}`;
    this.library = this.root.querySelector('[data-tabpanel="library"]');
    this.wire();
    if (this.library) {
      this.wireLibrary();
    }
    this.showBanner();
  }
  /** Show the panel. */
  open() {
    this.region("panel").hidden = false;
    if (this.stage === "choose") {
      this.show("choose", null);
    }
    this.region("panel").scrollIntoView({ block: "nearest" });
  }
  /** Back to an empty panel, after the caller removed the video. */
  reset() {
    this.stop();
    this.current = null;
    this.file = null;
    this.handed = false;
    this.root.querySelectorAll(".interactivevideo-library-pick").forEach((button) => {
      button.setAttribute("aria-pressed", "false");
    });
    this.show("choose", null);
    this.block(null);
  }
  /**
   * An element by its data-region.
   *
   * @param name The region.
   * @returns The element.
   */
  region(name) {
    return this.root.querySelector(`[data-region="${name}"]`);
  }
  /**
   * A button by its data-action.
   *
   * @param name The action.
   * @returns The button.
   */
  action(name) {
    return this.root.querySelector(`[data-action="${name}"]`);
  }
  /** Attach the listeners. */
  wire() {
    const input = this.region("file");
    input.addEventListener("change", () => {
      const file = input.files?.[0];
      input.value = "";
      if (file) {
        this.chosen(file);
      }
    });
    this.action("pause").addEventListener("click", () => this.pause());
    this.action("resume").addEventListener("click", () => this.resume());
    this.action("discard").addEventListener("click", () => this.discard());
    this.action("restart").addEventListener("click", () => this.reset());
    this.root.addEventListener("click", (e) => {
      const target = e.target.closest('[data-action="bannerdiscard"]');
      if (target) {
        const pending = this.remembered();
        if (pending) {
          this.current = pending;
          this.discard();
        }
      }
    });
  }
  /** Attach the listeners of the tabs and of the library. */
  wireLibrary() {
    this.root.querySelectorAll('[data-action="tab"]').forEach((tab) => {
      tab.addEventListener("click", () => this.selectTab(tab.dataset.tab === "library" ? "library" : "upload"));
    });
    const search = this.region("librarysearch");
    search.addEventListener("keydown", (e) => {
      if (e.key === "Enter") {
        e.preventDefault();
        window.clearTimeout(this.searchTimer);
        this.searchFor(search.value);
      }
    });
    search.addEventListener("input", () => {
      window.clearTimeout(this.searchTimer);
      this.searchTimer = window.setTimeout(() => this.searchFor(search.value), SEARCH_MS);
    });
    const collection = this.region("librarycollection");
    collection.addEventListener("change", () => {
      this.libraryCollection = collection.value;
      this.libraryPageNo = 1;
      this.loadLibrary();
    });
    const showhidden = this.region("libraryshowhidden");
    showhidden.addEventListener("change", () => {
      this.libraryShowHidden = showhidden.checked;
      this.libraryPageNo = 1;
      this.loadLibrary();
    });
    this.action("libraryprev").addEventListener("click", () => {
      this.libraryPageNo = Math.max(1, this.libraryPageNo - 1);
      this.loadLibrary();
    });
    this.action("librarynext").addEventListener("click", () => {
      this.libraryPageNo += 1;
      this.loadLibrary();
    });
  }
  /**
   * Show one tab.
   *
   * @param name upload or library.
   */
  selectTab(name) {
    this.root.querySelectorAll('[data-action="tab"]').forEach((tab) => {
      const on = tab.dataset.tab === name;
      tab.classList.toggle("active", on);
      tab.setAttribute("aria-selected", on ? "true" : "false");
      tab.tabIndex = on ? 0 : -1;
    });
    this.root.querySelectorAll("[data-tabpanel]").forEach((panel) => {
      panel.hidden = panel.dataset.tabpanel !== name;
    });
    this.region("status").hidden = name === "library" || this.region("status").textContent === "";
    if (name === "library" && !this.libraryLoaded) {
      this.loadLibrary();
    }
  }
  /**
   * Search the library from its first page.
   *
   * @param text The search text.
   */
  searchFor(text) {
    if (text.trim() === this.librarySearch && this.libraryLoaded) {
      return;
    }
    this.librarySearch = text.trim();
    this.libraryPageNo = 1;
    this.loadLibrary();
  }
  /** Load the current page of the library; an answer overtaken by a later request is dropped. */
  async loadLibrary() {
    const request = ++this.libraryRequest;
    this.region("librarystate").textContent = str("bunnylibrary_loading");
    this.region("librarygrid").setAttribute("aria-busy", "true");
    let page;
    try {
      page = await fetchLibrary(
        this.librarySearch,
        this.libraryCollection,
        this.libraryPageNo,
        this.libraryShowHidden,
        this.root.dataset.libraryservice === "1"
      );
    } catch (error) {
      if (request === this.libraryRequest) {
        this.region("librarystate").textContent = str("bunnylibrary_error", errorText(error));
        this.region("librarygrid").removeAttribute("aria-busy");
      }
      return;
    }
    if (request !== this.libraryRequest) {
      return;
    }
    this.libraryLoaded = true;
    this.libraryCollection = page.collection;
    this.libraryPageNo = page.page;
    this.libraryShowHidden = page.canshowhidden && page.showhidden;
    this.renderLibrary(page);
  }
  /**
   * Draw a page of the library.
   *
   * @param page The page.
   */
  renderLibrary(page) {
    const select = this.region("librarycollection");
    select.replaceChildren();
    page.collections.forEach((one) => select.append(new Option(one.name, one.guid)));
    if (page.whole) {
      select.append(new Option(str("bunnylibrary_wholelibrary"), WHOLE));
    }
    select.value = page.collection;
    select.hidden = select.options.length < 2;
    this.region("libraryshowhiddenrow").hidden = !page.canshowhidden;
    this.region("libraryshowhidden").checked = this.libraryShowHidden;
    const grid = this.region("librarygrid");
    grid.removeAttribute("aria-busy");
    grid.replaceChildren(...page.items.map((item) => this.libraryItem(page.libraryid, item)));
    const state = this.region("librarystate");
    if (page.items.length === 0) {
      state.textContent = str(this.librarySearch === "" ? "bunnylibrary_empty" : "bunnylibrary_nomatch");
    } else {
      state.textContent = "";
    }
    const pages = Math.max(1, Math.ceil(page.totalitems / Math.max(1, page.perpage)));
    this.region("librarypager").hidden = pages < 2;
    this.region("librarypage").textContent = str("bunnylibrary_page", { page: page.page, pages });
    this.action("libraryprev").disabled = page.page <= 1;
    this.action("librarynext").disabled = page.page >= pages;
  }
  /**
   * One video of the library, as a button that chooses it.
   *
   * @param libraryid The library.
   * @param item The video.
   * @returns The list item.
   */
  libraryItem(libraryid, item) {
    const li = document.createElement("li");
    li.className = "interactivevideo-library-item";
    const button = document.createElement("button");
    button.type = "button";
    button.className = "interactivevideo-library-pick";
    button.disabled = !item.pickable;
    button.dataset.guid = item.guid;
    const title = item.title || str("bunnylibrary_untitled");
    const thumb = document.createElement("span");
    thumb.className = "interactivevideo-library-thumb";
    if (/^https:\/\/[^/]+\//.test(item.thumbnail)) {
      const img = document.createElement("img");
      img.src = item.thumbnail;
      img.alt = "";
      img.loading = "lazy";
      img.referrerPolicy = "strict-origin-when-cross-origin";
      thumb.append(img);
    }
    const name = document.createElement("span");
    name.className = "interactivevideo-library-name";
    name.textContent = title;
    const meta = document.createElement("span");
    meta.className = "interactivevideo-library-meta";
    const [tone, label] = itemState(item);
    const status = document.createElement("span");
    status.className = `interactivevideo-upload-status interactivevideo-upload-status--${tone}`;
    status.textContent = label;
    meta.append(status);
    if (item.length > 0) {
      const length = document.createElement("span");
      length.textContent = clock(item.length);
      meta.append(length);
    }
    button.append(thumb, name, meta);
    button.addEventListener("click", () => this.pick(libraryid, item));
    li.append(button);
    return li;
  }
  /**
   * Hand a video of the library to the form, as an upload is handed.
   *
   * @param libraryid The library.
   * @param item The video.
   */
  pick(libraryid, item) {
    if (this.run) {
      this.region("librarystate").textContent = str("bunnylibrary_busy");
      return;
    }
    window.clearTimeout(this.timer);
    this.timer = 0;
    this.handed = true;
    this.block(null);
    this.root.querySelectorAll(".interactivevideo-library-pick").forEach((button) => {
      button.setAttribute("aria-pressed", button.dataset.guid === item.guid ? "true" : "false");
    });
    const title = item.title || str("bunnylibrary_untitled");
    this.region("librarystate").textContent = str("bunnylibrary_chosen", title);
    this.options.onReady({
      provider: "bunnystream",
      guid: item.guid,
      fields: { bunnyupload: item.guid },
      embedurl: `${EMBED_BASE}${libraryid}/${item.guid}`,
      title,
      filename: title,
      duration: item.length,
      playable: item.status === 4
    });
  }
  /**
   * Show a stage and the status label.
   *
   * @param stage The stage.
   * @param tone The label's tone, or null for none.
   * @param label The label.
   */
  show(stage, tone, label = "") {
    this.stage = stage;
    this.root.querySelectorAll("[data-stage]").forEach((el) => {
      el.hidden = el.dataset.stage !== stage;
    });
    const status = this.region("status");
    status.hidden = tone === null;
    status.className = `interactivevideo-upload-status interactivevideo-upload-status--${tone ?? "neutral"}`;
    status.textContent = label;
    if (this.library && !this.library.hidden) {
      status.hidden = true;
    }
    this.region("panel").hidden = false;
  }
  /**
   * Tell the form whether saving must wait.
   *
   * @param reason A sentence, or null.
   */
  block(reason) {
    this.options.onBlocking?.(reason);
  }
  /**
   * Show a message with "choose another file".
   *
   * @param text The message.
   * @param tone The tone.
   * @param label The label.
   */
  message(text, tone, label) {
    this.region("message").textContent = text;
    this.show("message", tone, label);
  }
  /** Stop sending and polling. */
  stop() {
    window.clearTimeout(this.timer);
    this.timer = 0;
    this.run?.abort();
    this.run = null;
    this.guard.release();
  }
  /**
   * The unfinished upload this browser remembers for the course.
   *
   * @returns It, or null.
   */
  remembered() {
    try {
      const value = JSON.parse(window.localStorage.getItem(this.storekey) ?? "null");
      return value && typeof value.guid === "string" ? value : null;
    } catch {
      return null;
    }
  }
  /**
   * Remember an unfinished upload, or forget it.
   *
   * @param pending The upload, or null.
   */
  remember(pending) {
    try {
      if (pending) {
        window.localStorage.setItem(this.storekey, JSON.stringify(pending));
      } else {
        window.localStorage.removeItem(this.storekey);
      }
    } catch {
    }
    this.showBanner();
  }
  /** The incomplete-upload banner: asks for the same file. */
  showBanner() {
    const banner = this.region("banner");
    const pending = this.remembered();
    banner.hidden = pending === null || this.stage === "transfer";
    if (pending) {
      this.region("bannertext").textContent = str("bunnyupload_incomplete", {
        name: pending.name,
        done: size(pending.sent),
        total: size(pending.size)
      });
    }
  }
  /**
   * A file was chosen: refuse another one while an upload waits for its file, then check it.
   *
   * @param file The file.
   */
  async chosen(file) {
    const pending = this.remembered();
    if (pending && (pending.name !== file.name || pending.size !== file.size || pending.modified !== file.lastModified)) {
      this.message(str("bunnyupload_notsame", pending.name), "warning", str("bunnyupload_status_stopped"));
      return;
    }
    this.file = file;
    this.region("filename").textContent = file.name;
    this.region("checkline").textContent = str("bunnyupload_checking");
    this.show("check", "info", str("bunnyupload_status_checking"));
    let duration = 0;
    const result = await measure(file);
    duration = result.ok ? result.measurement.duration : await elementDuration(file);
    this.region("filemeta").textContent = duration > 0 ? `${size(file.size)} \xB7 ${clock(duration)}` : size(file.size);
    if (this.maxbytes > 0 && file.size > this.maxbytes) {
      this.message(
        str("bunnyupload_toolarge", { size: size(file.size), max: size(this.maxbytes) }),
        "danger",
        str("bunnyupload_status_refused")
      );
      return;
    }
    if (this.maxduration > 0 && duration > this.maxduration) {
      this.message(
        str("bunnyupload_toolong", { duration: clock(duration), max: clock(this.maxduration) }),
        "danger",
        str("bunnyupload_status_refused")
      );
      return;
    }
    this.region("checkline").textContent = duration > 0 ? str("bunnyupload_checkok") : str("bunnyupload_checknoduration");
    await this.begin(file, pending, duration);
  }
  /**
   * Start or resume the upload of a checked file.
   *
   * @param file The file.
   * @param pending The remembered upload it continues, or null for a new one.
   * @param duration The measured duration.
   */
  async begin(file, pending, duration) {
    let signed;
    try {
      if (pending) {
        signed = await call("resume_upload", { guid: pending.guid });
      } else {
        const title = file.name.replace(/\.[^.]+$/, "") || file.name;
        signed = await call("start_upload", {
          contextid: this.contextid,
          title,
          filesize: file.size,
          duration: Math.round(duration)
        });
      }
    } catch (error) {
      if (pending && error.errorcode === "uploadstate") {
        this.current = pending;
        this.remember(null);
        this.follow();
        return;
      }
      this.message(str("bunnyupload_error", errorText(error)), "danger", str("bunnyupload_status_stopped"));
      return;
    }
    this.current = pending ?? {
      guid: signed.guid,
      libraryid: signed.libraryid,
      url: null,
      name: file.name,
      size: file.size,
      modified: file.lastModified,
      duration,
      title: signed.title,
      sent: 0
    };
    this.current.duration = duration || this.current.duration;
    this.remember(this.current);
    this.send(file, signed);
  }
  /**
   * Run the TUS upload.
   *
   * @param file The file.
   * @param signed The signature.
   */
  send(file, signed) {
    const pending = this.current;
    this.region("transferline").textContent = "";
    this.region("offline").hidden = true;
    this.action("pause").hidden = false;
    this.action("resume").hidden = true;
    this.show("transfer", "brand", str("bunnyupload_status_uploading"));
    this.block(str("bunnyupload_savewait"));
    this.guard.hold();
    let last = 0;
    const run = new TusUpload(file, signed, resolveLocation(pending.url, signed.endpoint), {
      progress: /* @__PURE__ */ __name((sent, total) => {
        this.region("offline").hidden = true;
        this.setBar(sent, total);
        this.region("transferline").textContent = str("bunnyupload_progress", { done: size(sent), total: size(total) });
        if (sent - last >= 5 * 1024 * 1024 || sent === total) {
          last = sent;
          pending.sent = sent;
          this.remember(pending);
        }
      }, "progress"),
      offline: /* @__PURE__ */ __name((wait) => {
        this.region("retryline").textContent = str("bunnyupload_offline", Math.ceil(wait / 1e3));
        this.region("offline").hidden = false;
      }, "offline"),
      located: /* @__PURE__ */ __name((url) => {
        pending.url = url;
        this.remember(pending);
      }, "located"),
      resign: /* @__PURE__ */ __name(() => call("resume_upload", { guid: pending.guid }), "resign")
    }, xhrSend);
    this.run = run;
    run.run().then(() => {
      if (this.run !== run) {
        return null;
      }
      this.run = null;
      this.guard.release();
      this.remember(null);
      this.follow();
      return null;
    }).catch((error) => {
      if (this.run !== run) {
        return;
      }
      this.run = null;
      this.guard.release();
      const status = error instanceof TusError ? error.status : 0;
      this.message(
        str("bunnyupload_error", String(status || errorText(error))),
        "danger",
        str("bunnyupload_status_stopped")
      );
      this.block(null);
    });
  }
  /**
   * Draw the bar.
   *
   * @param done Bytes sent.
   * @param total Bytes in all.
   */
  setBar(done, total) {
    const pct = total > 0 ? Math.floor(done / total * 100) : 0;
    this.region("bar").setAttribute("aria-valuenow", String(pct));
    this.region("fill").style.width = `${pct}%`;
    this.region("pct").textContent = `${pct}%`;
  }
  /** Pause: stop after the chunk in flight, keep the upload for a resume. */
  pause() {
    this.run?.abort();
    this.run = null;
    this.guard.release();
    this.action("pause").hidden = true;
    this.action("resume").hidden = false;
    this.show("transfer", "neutral", str("bunnyupload_status_paused"));
    this.block(str("bunnyupload_savewait"));
  }
  /** Resume a paused upload with a new signature. */
  resume() {
    if (this.file && this.current) {
      this.begin(this.file, this.current, this.current.duration);
    }
  }
  /** Delete the upload in Bunny and forget it. */
  async discard() {
    const pending = this.current;
    this.stop();
    if (pending) {
      await call("discard_upload", { guid: pending.guid }).catch(() => null);
    }
    this.remember(null);
    if (this.handed) {
      this.options.onWithdrawn?.();
    }
    this.reset();
  }
  /** Poll the conversion until it ends; hand the video to the form once Bunny holds it. */
  follow() {
    const pending = this.current;
    this.region("procline").textContent = str("bunnyupload_processingwait");
    this.region("procpct").hidden = true;
    this.show("processing", "info", str("bunnyupload_status_processing"));
    const poll = /* @__PURE__ */ __name(async () => {
      let status;
      try {
        status = await call("get_upload_status", { guid: pending.guid });
      } catch (error) {
        this.message(str("bunnyupload_error", errorText(error)), "danger", str("bunnyupload_status_stopped"));
        this.block(null);
        return;
      }
      if (status.state !== "created" && status.outcome !== "failed") {
        this.hand(pending, status.playable);
      }
      if (status.outcome === "failed") {
        if (this.handed) {
          this.options.onWithdrawn?.();
          this.handed = false;
        }
        this.message(status.message, "danger", str("bunnyupload_status_failed"));
        this.block(null);
        return;
      }
      if (status.outcome === "ready" || status.outcome === "readywitherrors") {
        const witherrors = status.outcome === "readywitherrors";
        this.region("readylead").textContent = status.message;
        this.show(
          "ready",
          witherrors ? "warning" : "success",
          str(witherrors ? "bunnyupload_status_readywitherrors" : "bunnyupload_status_ready")
        );
        return;
      }
      this.region("procline").textContent = status.message;
      const pct = this.region("procpct");
      pct.hidden = status.encodeprogress <= 0;
      pct.textContent = `${status.encodeprogress}%`;
      this.region("procsave").hidden = !this.handed;
      this.show(
        "processing",
        status.slow ? "warning" : "info",
        str(status.slow ? "bunnyupload_status_slow" : "bunnyupload_status_processing")
      );
      this.timer = window.setTimeout(poll, POLL_MS);
    }, "poll");
    poll();
  }
  /**
   * Hand the video to the form: the first time Bunny holds it, and again when it becomes playable.
   *
   * @param pending The upload.
   * @param playable Whether Bunny finished converting it.
   */
  hand(pending, playable) {
    const first = !this.handed;
    if (!first && !playable) {
      return;
    }
    this.handed = true;
    this.block(null);
    this.options.onReady({
      provider: "bunnystream",
      guid: pending.guid,
      fields: { bunnyupload: pending.guid },
      embedurl: `${EMBED_BASE}${pending.libraryid}/${pending.guid}`,
      title: pending.title,
      filename: pending.name,
      duration: pending.duration,
      playable
    });
  }
}
const init = /* @__PURE__ */ __name((options) => new BunnyPanel(options), "init");
export {
  BunnyPanel,
  fetchLibrary,
  init,
  itemState
};
//# sourceMappingURL=bunny_upload.dev.js.map
