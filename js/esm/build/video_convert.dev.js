var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * Convert a chosen video to the standard in the browser, and keep the copy in the origin's private storage (P4 of
 * docs/video-upload-pipeline.md).
 *
 * The conversion is Mediabunny's, from the same bundle the measuring loads, on the main thread: the decoding and the
 * encoding run in the browser's WebCodecs, off the page's thread, and what is left here is the muxing. The output is an
 * MP4 with its index first, written as it is produced to a file in the Origin Private File System, never held in
 * memory: the muxer's 'reserve' mode leaves room for the index before the media and writes it there at the end, through
 * StreamTarget's positioned writes, which a FileSystemWritableFileStream accepts as they are. That mode needs an upper
 * bound of each track's packets, which a Conversion never sets, so the Output's two track adders are wrapped to add it.
 *
 * The copies live in one directory of their own and are named as the upload will name them, so an unfinished upload of
 * a copy finds it again by name and size after a reload. They are node-local to the person's browser by nature; the
 * server never knows of them, and nothing on it depends on them.
 *
 * @module     mod_interactivevideo/video_convert
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import { copyExpired, enoughSpace, packetBounds, SPACE_MARGIN } from "./upload_logic";
import { loadSubset } from "./video_measure";
const COPY_DIRECTORY = "mod_interactivevideo-converted";
const storageSupported = /* @__PURE__ */ __name(() => typeof navigator.storage?.getDirectory === "function" && typeof FileSystemFileHandle === "function" && typeof FileSystemFileHandle.prototype.createWritable === "function", "storageSupported");
const copyDirectory = /* @__PURE__ */ __name(async () => (await navigator.storage.getDirectory()).getDirectoryHandle(COPY_DIRECTORY, { create: true }), "copyDirectory");
const storedCopies = /* @__PURE__ */ __name(async () => {
  if (!storageSupported()) {
    return [];
  }
  const files = [];
  try {
    const directory = await copyDirectory();
    for await (const handle of directory.values()) {
      if (handle.kind === "file") {
        files.push(await handle.getFile());
      }
    }
  } catch {
    return [];
  }
  return files;
}, "storedCopies");
const deleteCopy = /* @__PURE__ */ __name(async (name) => {
  if (!storageSupported() || name === "") {
    return;
  }
  try {
    await (await copyDirectory()).removeEntry(name);
  } catch {
  }
}, "deleteCopy");
const pruneCopies = /* @__PURE__ */ __name(async (days, now) => {
  for (const copy of await storedCopies()) {
    if (copyExpired(copy.lastModified, now, days)) {
      await deleteCopy(copy.name);
    }
  }
}, "pruneCopies");
const probeConversion = /* @__PURE__ */ __name(async (file, plan) => {
  const needed = Math.ceil(plan.estimatedBytes * SPACE_MARGIN);
  let mb;
  try {
    mb = await loadSubset();
  } catch {
    return { ok: false, reason: "noencoder", needed };
  }
  const video = await mb.canEncodeVideo("avc", {
    width: plan.width,
    height: plan.height,
    quality: new mb.Quality({ bitrate: plan.videoKbps * 1e3 })
  }).catch(() => false);
  const audio = plan.audio === null || await mb.canEncodeAudio("aac", {
    numberOfChannels: plan.audio.channels,
    sampleRate: plan.audio.sampleRate,
    quality: new mb.Quality({ bitrate: plan.audio.kbps * 1e3 })
  }).catch(() => false);
  if (!video || !audio) {
    return { ok: false, reason: "noencoder", needed };
  }
  if (!await decodable(mb, file)) {
    return { ok: false, reason: "nodecoder", needed };
  }
  if (!storageSupported()) {
    return { ok: false, reason: "nostorage", needed };
  }
  const estimate = await navigator.storage.estimate().catch(() => ({}));
  if (!enoughSpace(estimate.quota, estimate.usage, plan.estimatedBytes)) {
    return { ok: false, reason: "nospace", needed };
  }
  return { ok: true };
}, "probeConversion");
const decodable = /* @__PURE__ */ __name(async (mb, file) => {
  const input = new mb.Input({ formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(file) });
  try {
    const video = await input.getPrimaryVideoTrack();
    const audio = await input.getPrimaryAudioTrack();
    return video !== null && await video.canDecode() && (audio === null || await audio.canDecode());
  } catch {
    return false;
  } finally {
    input.dispose();
  }
}, "decodable");
const withPacketBounds = /* @__PURE__ */ __name((output, bounds) => {
  const addVideo = output.addVideoTrack.bind(output);
  const addAudio = output.addAudioTrack.bind(output);
  output.addVideoTrack = (...[source, metadata]) => addVideo(source, { ...metadata ?? {}, maximumPacketCount: bounds.video });
  output.addAudioTrack = (...[source, metadata]) => addAudio(source, { ...metadata ?? {}, maximumPacketCount: bounds.audio });
}, "withPacketBounds");
class ConversionRun {
  static {
    __name(this, "ConversionRun");
  }
  file;
  plan;
  name;
  events;
  conversion = null;
  canceled = false;
  /**
   * @param file The source.
   * @param plan What to aim for.
   * @param name The copy's name ({@link copyName}).
   * @param events Where progress goes.
   */
  constructor(file, plan, name, events) {
    this.file = file;
    this.plan = plan;
    this.name = name;
    this.events = events;
  }
  /**
   * Convert. A failure or a cancellation deletes the copy.
   *
   * @returns The copy, or null when it was cancelled.
   * @throws Error When the conversion cannot be set up or fails.
   */
  async run() {
    const mb = await loadSubset();
    const directory = await copyDirectory();
    const handle = await directory.getFileHandle(this.name, { create: true });
    const writable = await handle.createWritable();
    const input = new mb.Input({ formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(this.file) });
    const plan = this.plan;
    let started = false;
    try {
      const output = new mb.Output({
        format: new mb.Mp4OutputFormat({ fastStart: "reserve" }),
        target: new mb.StreamTarget(writable, { chunked: true })
      });
      withPacketBounds(output, packetBounds(plan.duration, plan.outputFps, plan.audio?.sampleRate));
      const conversion = await mb.Conversion.init({
        input,
        output,
        tracks: "primary",
        showWarnings: false,
        video: {
          codec: "avc",
          width: plan.width,
          height: plan.height,
          fit: "contain",
          frameRate: plan.frameRate ?? void 0,
          keyFrameInterval: plan.keyFrameInterval,
          quality: new mb.Quality({ bitrate: plan.videoKbps * 1e3, bitrateMode: "variable" }),
          forceTranscode: true
        },
        audio: plan.audio === null ? { discard: true } : {
          codec: "aac",
          numberOfChannels: plan.audio.channels,
          sampleRate: plan.audio.sampleRate,
          quality: new mb.Quality({ bitrate: plan.audio.kbps * 1e3 }),
          forceTranscode: true
        }
      });
      if (!conversion.isValid) {
        throw new Error("The conversion cannot be set up in this browser.");
      }
      conversion.onProgress = (share, seconds) => this.events.progress(share, seconds);
      this.conversion = conversion;
      if (this.canceled) {
        throw new mb.ConversionCanceledError();
      }
      started = true;
      await conversion.execute();
    } catch (error) {
      if (!started) {
        await writable.abort().catch(() => null);
      }
      await deleteCopy(this.name);
      if (error instanceof mb.ConversionCanceledError || this.canceled) {
        return null;
      }
      throw error;
    } finally {
      this.conversion = null;
      input.dispose();
    }
    return handle.getFile();
  }
  /**
   * Stop the conversion; {@link run} then resolves with null.
   *
   * @returns Nothing.
   */
  async cancel() {
    this.canceled = true;
    await this.conversion?.cancel().catch(() => null);
  }
}
export {
  COPY_DIRECTORY,
  ConversionRun,
  deleteCopy,
  probeConversion,
  pruneCopies,
  storageSupported,
  storedCopies
};
//# sourceMappingURL=video_convert.dev.js.map
