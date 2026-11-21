var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * Measure a chosen video file in the browser, for mod_interactivevideo_check_video.
 *
 * The Mediabunny subset is imported only here, and only when a file has been chosen, so the form page never
 * downloads it otherwise. It reads the container's index, never the media, so even a large file is measured
 * quickly. What it cannot read it reports as unknown, and the server measures again after the upload.
 *
 * @module     mod_interactivevideo/video_measure
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import { blobReader, indexFirst } from "./box_reader";
import { countSubtitleTracks } from "./captions";
import {
  audioCodecName,
  parseAvcCodecString,
  parseHevcCodecString,
  videoCodecName
} from "./upload_logic";
const BUNDLE = "@moodle/lms/mod_interactivevideo/mediabunny/bundle";
let subset = null;
const loadSubset = /* @__PURE__ */ __name(() => {
  if (!subset) {
    const specifier = BUNDLE;
    subset = import(
      /* WebpackIgnore: true */
      specifier
    );
    subset.catch(() => {
      subset = null;
    });
  }
  return subset;
}, "loadSubset");
const measure = /* @__PURE__ */ __name(async (file) => {
  let mb;
  try {
    mb = await loadSubset();
  } catch {
    return { ok: false, reason: "failed" };
  }
  const input = new mb.Input({ formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(file) });
  try {
    let format;
    try {
      format = await input.getFormat();
    } catch {
      return { ok: false, reason: "unsupported" };
    }
    const video = await input.getPrimaryVideoTrack();
    if (!video) {
      return { ok: false, reason: "novideo" };
    }
    const audio = await input.getPrimaryAudioTrack();
    const duration = await input.computeDuration();
    const videostats = await video.computePacketStats();
    const videocodec = videoCodecName(video.codec);
    const codecstring = await video.getCodecParameterString() ?? "";
    const videoformat = parseAvcCodecString(codecstring) ?? parseHevcCodecString(codecstring) ?? { profile: "", level: 0, bitdepth: 0, chroma: "" };
    let audiocodec = "";
    let audiochannels = 0;
    let audiobitrate = 0;
    if (audio) {
      audiocodec = audioCodecName(audio.codec, await audio.getCodecParameterString());
      audiochannels = audio.numberOfChannels;
      audiobitrate = Math.round((await audio.computePacketStats()).averageBitrate);
    }
    const decodable = await video.canDecode().catch(() => false);
    const captions = await countSubtitleTracks(blobReader(file), file.size);
    return {
      ok: true,
      decodable,
      captions,
      measurement: {
        container: format === mb.QTFF ? "mov" : "mp4",
        videocodec,
        profile: videoformat.profile,
        level: videoformat.level,
        bitdepth: videoformat.bitdepth,
        chroma: videoformat.chroma,
        codedwidth: video.codedWidth,
        codedheight: video.codedHeight,
        displaywidth: video.displayWidth,
        displayheight: video.displayHeight,
        rotation: video.rotation,
        fps: Math.round(videostats.averagePacketRate * 1e3) / 1e3,
        duration: Math.round(duration * 1e3) / 1e3,
        size: file.size,
        audiocodec,
        audiochannels,
        audiobitrate,
        videobitrate: Math.round(videostats.averageBitrate),
        indexfirst: await indexFirst(blobReader(file), file.size)
      }
    };
  } catch {
    return { ok: false, reason: "failed" };
  } finally {
    input.dispose();
  }
}, "measure");
export {
  loadSubset,
  measure
};
//# sourceMappingURL=video_measure.dev.js.map
