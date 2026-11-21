var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * Convert a chosen video to the standard in the browser, and keep the copy in the origin's private storage.
 *
 * The conversion is Mediabunny's, from the same bundle the measuring loads, on the main thread: the decoding and the
 * encoding run in the browser's WebCodecs, off the page's thread, and what is left here is the muxing. The output is an
 * MP4 with its index first, written as it is produced to a file in the Origin Private File System, never held in
 * memory: the muxer's 'reserve' mode leaves room for the index before the media and writes it there at the end, through
 * StreamTarget's positioned writes, which a FileSystemWritableFileStream accepts as they are. That mode needs an upper
 * bound of each track's packets, which a Conversion never sets, so the Output's two track adders are wrapped to add it.
 *
 * A file whose only faults are its container and the index's place is remuxed instead: the same Conversion in forced copy
 * mode (options.copy.mode 'forced', js/esm/vendor/mediabunny/src/conversion.js, where a track that would need a transcode
 * is discarded as 'cannot_copy' rather than transcoded), into the same store with the same index-first layout. It needs
 * no encoder and keeps every packet as it was.
 *
 * The source's embedded captions, which Mediabunny cannot read (a tx3g track), are read by ./captions and written into
 * the copy as WebVTT subtitle tracks on the same Output, in a re-encode and in a remux alike. Anything that goes wrong
 * there leaves the copy without them, and the run says so ({@link ConversionRun.captions}).
 *
 * The copies live in one directory of their own and are named as the upload will name them, so an unfinished upload of
 * a copy finds it again by name and size after a reload. They exist only in the person's browser; the server never
 * knows of them, and nothing on it depends on them.
 *
 * @module     mod_interactivevideo/video_convert
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import {
  AUDIO_SAMPLE_RATE,
  audioAsPlanned,
  avcCodecStrings,
  copyExpired,
  enoughSpace,
  firstSupported,
  packetBounds,
  remuxComplete,
  REMUX_SPACE_MARGIN,
  rowAvcProfiles,
  SPACE_MARGIN
} from "./upload_logic";
import { blobReader } from "./box_reader";
import { captionsOutcome, readEmbeddedCaptions, webVtt } from "./captions";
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
  const codec = await encodableCodec(mb, plan);
  const audio = plan.audio === null || plan.audio.copy || await mb.canEncodeAudio("aac", {
    numberOfChannels: plan.audio.channels,
    sampleRate: plan.audio.sampleRate,
    quality: new mb.Quality({ bitrate: plan.audio.kbps * 1e3 })
  }).catch(() => false);
  if (codec === null || !audio) {
    return { ok: false, reason: "noencoder", needed };
  }
  if (!await decodable(mb, file, plan.audio !== null && !plan.audio.copy)) {
    return { ok: false, reason: "nodecoder", needed };
  }
  if (!storageSupported()) {
    return { ok: false, reason: "nostorage", needed };
  }
  const estimate = await navigator.storage.estimate().catch(() => ({}));
  if (!enoughSpace(estimate.quota, estimate.usage, plan.estimatedBytes)) {
    return { ok: false, reason: "nospace", needed };
  }
  return { ok: true, codec };
}, "probeConversion");
const encodableCodec = /* @__PURE__ */ __name(async (mb, plan) => {
  const bitrate = plan.videoKbps * 1e3;
  const high = mb.buildVideoCodecString("avc", plan.width, plan.height, bitrate, false);
  return firstSupported(avcCodecStrings(high, rowAvcProfiles(plan.row)), (codec) => mb.canEncodeVideo("avc", {
    width: plan.width,
    height: plan.height,
    frameRate: plan.outputFps,
    quality: new mb.Quality({ bitrate }),
    fullCodecString: codec
  }));
}, "encodableCodec");
const probeRemux = /* @__PURE__ */ __name(async (file) => {
  const needed = Math.ceil(file.size * REMUX_SPACE_MARGIN);
  if (!storageSupported()) {
    return { ok: false, reason: "nostorage", needed };
  }
  const estimate = await navigator.storage.estimate().catch(() => ({}));
  if (!enoughSpace(estimate.quota, estimate.usage, file.size, REMUX_SPACE_MARGIN)) {
    return { ok: false, reason: "nospace", needed };
  }
  return { ok: true, codec: null };
}, "probeRemux");
const decodable = /* @__PURE__ */ __name(async (mb, file, withAudio) => {
  const input = new mb.Input({ formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(file) });
  try {
    const video = await input.getPrimaryVideoTrack();
    const audio = withAudio ? await input.getPrimaryAudioTrack() : null;
    return video !== null && await video.canDecode() && (audio === null || await audio.canDecode());
  } catch {
    return false;
  } finally {
    input.dispose();
  }
}, "decodable");
const withPacketBounds = /* @__PURE__ */ __name((mb, output, bounds) => {
  const seen = { copied: null };
  const addVideo = output.addVideoTrack.bind(output);
  const addAudio = output.addAudioTrack.bind(output);
  output.addVideoTrack = (...[source, metadata]) => addVideo(source, { ...metadata ?? {}, maximumPacketCount: bounds.video });
  output.addAudioTrack = (...[source, metadata]) => {
    seen.copied = source instanceof mb.EncodedAudioPacketSource;
    return addAudio(source, { ...metadata ?? {}, maximumPacketCount: bounds.audio });
  };
  return seen;
}, "withPacketBounds");
const attachCaptions = /* @__PURE__ */ __name((mb, output, tracks) => {
  const fed = [];
  for (const track of tracks) {
    try {
      const source = new mb.TextSubtitleSource("webvtt");
      output.addSubtitleTrack(source, {
        ...track.language ? { languageCode: track.language } : {},
        maximumPacketCount: 2 * track.cues.length + 2
      });
      fed.push({ source, text: webVtt(track.cues) });
    } catch {
    }
  }
  let failed = false;
  if (fed.length > 0) {
    const start = output.start.bind(output);
    output.start = async () => {
      await start();
      for (const { source, text } of fed) {
        try {
          await source.add(text);
        } catch {
          failed = true;
        }
        source.close();
      }
    };
  }
  return { added: fed.length, failed: /* @__PURE__ */ __name(() => failed, "failed") };
}, "attachCaptions");
class ConversionRun {
  static {
    __name(this, "ConversionRun");
  }
  file;
  job;
  name;
  events;
  conversion = null;
  canceled = false;
  captionsResult = "none";
  /**
   * @param file The source.
   * @param job What to make.
   * @param name The copy's name ({@link copyName} or {@link remuxName}).
   * @param events Where progress goes.
   */
  constructor(file, job, name, events) {
    this.file = file;
    this.job = job;
    this.name = name;
    this.events = events;
  }
  /**
   * What became of the source's embedded captions in the copy, once {@link run} has resolved with it.
   *
   * @returns The outcome.
   */
  get captions() {
    return this.captionsResult;
  }
  /**
   * Convert. A failure or a cancellation deletes the copy.
   *
   * @returns The copy, or null when it was cancelled.
   * @throws Error When the conversion cannot be set up or fails, a remux included that would drop or transcode a track.
   */
  async run() {
    const mb = await loadSubset();
    const directory = await copyDirectory();
    const embedded = await readEmbeddedCaptions(blobReader(this.file), this.file.size);
    let attached = { added: 0, failed: /* @__PURE__ */ __name(() => false, "failed") };
    const handle = await directory.getFileHandle(this.name, { create: true });
    const writable = await handle.createWritable();
    const input = new mb.Input({ formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(this.file) });
    let started = false;
    try {
      const output = new mb.Output({
        format: new mb.Mp4OutputFormat({ fastStart: "reserve" }),
        target: new mb.StreamTarget(writable, { chunked: true })
      });
      const conversion = this.job.kind === "remux" ? await this.initRemux(mb, input, output, this.job) : await this.initEncode(mb, input, output, this.job.plan, this.job.codec);
      attached = attachCaptions(mb, output, embedded.tracks);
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
    this.captionsResult = captionsOutcome(embedded, attached.failed() ? 0 : attached.added);
    return handle.getFile();
  }
  /**
   * Set up the re-encode to a plan: the video always encoded, with the codec string the probe chose; the audio encoded,
   * or copied when the plan says so, and then refused unless Mediabunny really copies it.
   *
   * @param mb The bundle.
   * @param input The source.
   * @param output The copy.
   * @param plan What to aim for.
   * @param codec The H.264 codec string from {@link encodableCodec}.
   * @returns The Conversion, ready to execute.
   * @throws Error When this browser cannot set it up, or would drop the audio or treat it otherwise than planned.
   */
  async initEncode(mb, input, output, plan, codec) {
    const audioRate = plan.audio?.copy ? (await input.getPrimaryAudioTrack())?.sampleRate ?? AUDIO_SAMPLE_RATE : plan.audio?.sampleRate;
    const seen = withPacketBounds(mb, output, packetBounds(plan.duration, plan.outputFps, audioRate));
    let audio = { discard: true };
    if (plan.audio?.copy) {
      audio = {};
    } else if (plan.audio) {
      audio = {
        codec: "aac",
        numberOfChannels: plan.audio.channels,
        sampleRate: plan.audio.sampleRate,
        quality: new mb.Quality({ bitrate: plan.audio.kbps * 1e3 }),
        forceTranscode: true
      };
    }
    const conversion = await mb.Conversion.init({
      input,
      output,
      tracks: "primary",
      showWarnings: false,
      video: {
        codec: "avc",
        fullCodecString: codec,
        width: plan.width,
        height: plan.height,
        fit: "contain",
        frameRate: plan.frameRate ?? void 0,
        keyFrameInterval: plan.keyFrameInterval,
        quality: new mb.Quality({ bitrate: plan.videoKbps * 1e3, bitrateMode: "variable" }),
        forceTranscode: true
      },
      audio
    });
    if (!conversion.isValid) {
      throw new Error("The conversion cannot be set up in this browser.");
    }
    if (plan.audio !== null && (seen.copied === null || !audioAsPlanned(plan.audio.copy, seen.copied))) {
      throw new Error("The audio would not be converted as planned.");
    }
    return conversion;
  }
  /**
   * Set up the remux: the primary tracks copied packet by packet, never transcoded. The audio's packet bound is counted
   * at its own sample rate, since a copy keeps it.
   *
   * @param mb The bundle.
   * @param input The source.
   * @param output The copy.
   * @param job The file's duration and frame rate.
   * @returns The Conversion, ready to execute.
   * @throws Error When a track cannot be copied as it is.
   */
  async initRemux(mb, input, output, job) {
    const audio = await input.getPrimaryAudioTrack();
    withPacketBounds(mb, output, packetBounds(job.duration, job.fps, audio?.sampleRate ?? AUDIO_SAMPLE_RATE));
    const conversion = await mb.Conversion.init({
      input,
      output,
      tracks: "primary",
      showWarnings: false,
      copy: { mode: "forced" }
    });
    if (!remuxComplete(conversion.isValid, conversion.discardedTracks.map((track) => track.reason))) {
      throw new Error("The file cannot be remuxed without re-encoding.");
    }
    return conversion;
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
  attachCaptions,
  deleteCopy,
  encodableCodec,
  probeConversion,
  probeRemux,
  pruneCopies,
  storageSupported,
  storedCopies
};
//# sourceMappingURL=video_convert.dev.js.map
