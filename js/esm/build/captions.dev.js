var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * Read the captions embedded in a chosen MP4 or MOV, so a converted copy can carry them.
 *
 * Mediabunny reads no tx3g track (its subtitle codecs are WebVTT only), so its conversion drops the timed text a screen
 * recorder writes. The subtitle tracks are read here instead, from the file's own sample tables: the moov box is read
 * once, each trak whose handler is 'sbtl', 'text' or 'subt' (the first 16, as the server reads) gives its codec (the
 * stsd entry), its language (mdhd) and where and when each sample is (stts, stsc, stsz, stco or co64), and only the
 * samples' bytes are then read, through File.slice(). A tx3g sample is a 16-bit length and that much text; a wvtt
 * sample is a vttc box whose payl box is the cue text. The cues are written as WebVTT, which Mediabunny's
 * TextSubtitleSource turns into a wvtt track of the copy (video_convert). The server reads the same two formats from
 * the uploaded file with ffprobe (classes/local/video/embedded_captions.php); the two must agree on the escaping.
 *
 * @module     mod_interactivevideo/captions
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import { MAX_BOXES, parseBoxHeader } from "./box_reader";
const READABLE_CODECS = ["tx3g", "wvtt"];
const SUBTITLE_HANDLERS = ["sbtl", "text", "subt"];
const MAX_MOOV_BYTES = 64 * 1024 * 1024;
const MAX_CUES = 2e4;
const MAX_TRACKS = 16;
const MAX_SAMPLE_BYTES = 65536;
const MAX_SECONDS = 359999.999;
const childBoxes = /* @__PURE__ */ __name((bytes, start, end) => {
  const boxes = [];
  let offset = start;
  while (offset + 8 <= end && boxes.length < MAX_BOXES) {
    const header = parseBoxHeader(bytes.subarray(offset, Math.min(end, offset + 16)));
    if (!header) {
      break;
    }
    const size = header.size === 0 ? end - offset : header.size;
    if (offset + size > end) {
      break;
    }
    boxes.push({ type: header.type, body: offset + header.headerSize, end: offset + size });
    offset += size;
  }
  return boxes;
}, "childBoxes");
const child = /* @__PURE__ */ __name((bytes, parent, type) => parent ? childBoxes(bytes, parent.body, parent.end).find((box) => box.type === type) ?? null : null, "child");
const descend = /* @__PURE__ */ __name((bytes, from, path) => path.reduce((box, type) => child(bytes, box, type), from), "descend");
const findMoov = /* @__PURE__ */ __name(async (read, fileSize) => {
  let offset = 0;
  for (let count = 0; count < MAX_BOXES && offset + 8 <= fileSize; count++) {
    const header = parseBoxHeader(await read(offset, 16));
    if (!header) {
      return null;
    }
    const size = header.size === 0 ? fileSize - offset : header.size;
    if (header.type === "moov") {
      return { offset, size };
    }
    offset += size;
  }
  return null;
}, "findMoov");
const mdhdLanguage = /* @__PURE__ */ __name((packed) => {
  const letter = /* @__PURE__ */ __name((shift) => String.fromCharCode(Math.floor(packed / shift) % 32 + 96), "letter");
  const code = letter(1024) + letter(32) + letter(1);
  return /^[a-z]{3}$/.test(code) && code !== "und" ? code : null;
}, "mdhdLanguage");
const subtitleTraks = /* @__PURE__ */ __name((moov) => {
  const top = childBoxes(moov, 0, moov.length).find((box) => box.type === "moov");
  if (!top) {
    return [];
  }
  const traks = [];
  for (const trak of childBoxes(moov, top.body, top.end).filter((box) => box.type === "trak")) {
    const mdia = child(moov, trak, "mdia");
    const hdlr = child(moov, mdia, "hdlr");
    const mdhd = child(moov, mdia, "mdhd");
    if (!hdlr || !mdhd || hdlr.body + 12 > hdlr.end) {
      continue;
    }
    const handler = String.fromCharCode(...moov.subarray(hdlr.body + 8, hdlr.body + 12));
    if (!SUBTITLE_HANDLERS.includes(handler)) {
      continue;
    }
    const stbl = descend(moov, mdia, ["minf", "stbl"]);
    const stsd = child(moov, stbl, "stsd");
    if (!stbl || !stsd) {
      continue;
    }
    traks.push({ mdhd, stbl, stsd });
  }
  return traks;
}, "subtitleTraks");
const parseSubtitleTracks = /* @__PURE__ */ __name((moov) => {
  const view = new DataView(moov.buffer, moov.byteOffset, moov.byteLength);
  const tracks = [];
  for (const { mdhd, stbl, stsd } of subtitleTraks(moov).slice(0, MAX_TRACKS)) {
    const version = moov[mdhd.body];
    const timescaleAt = mdhd.body + (version === 1 ? 20 : 12);
    const languageAt = mdhd.body + (version === 1 ? 32 : 20);
    if (languageAt + 2 > mdhd.end) {
      continue;
    }
    const entry = childBoxes(moov, stsd.body + 8, stsd.end)[0];
    tracks.push({
      codec: entry?.type ?? "",
      language: mdhdLanguage(view.getUint16(languageAt)),
      timescale: view.getUint32(timescaleAt),
      samples: sampleTable(moov, view, stbl)
    });
  }
  return tracks;
}, "parseSubtitleTracks");
const sampleTable = /* @__PURE__ */ __name((bytes, view, stbl) => {
  const stts = child(bytes, stbl, "stts");
  const stsc = child(bytes, stbl, "stsc");
  const stsz = child(bytes, stbl, "stsz");
  const chunks = child(bytes, stbl, "co64") ?? child(bytes, stbl, "stco");
  if (!stts || !stsc || !stsz || !chunks) {
    return [];
  }
  const u32 = /* @__PURE__ */ __name((at, box) => at + 4 <= box.end ? view.getUint32(at) : NaN, "u32");
  const sizes = sampleSizes(stsz, u32);
  const offsets = chunkOffsets(chunks, u32, sizes.length);
  const times = sampleTimes(stts, u32, sizes.length);
  const result = [];
  let sample = 0;
  let chunk = 1;
  const runs = chunkRuns(stsc, u32, offsets.length);
  for (const [run, [first, perChunk]] of runs.entries()) {
    const next = runs[run + 1]?.[0] ?? offsets.length + 1;
    for (chunk = Math.max(chunk, first); chunk < next && chunk <= offsets.length && sample < sizes.length; chunk++) {
      let offset = offsets[chunk - 1];
      for (let k = 0; k < perChunk && sample < sizes.length; k++, sample++) {
        const [time, duration] = times[sample] ?? [NaN, NaN];
        result.push({ offset, size: sizes[sample], time, duration });
        offset += sizes[sample];
      }
    }
  }
  const valid = result.every((ref) => [ref.offset, ref.size, ref.time, ref.duration].every(Number.isFinite));
  return valid ? result : [];
}, "sampleTable");
const sampleSizes = /* @__PURE__ */ __name((stsz, u32) => {
  const fixed = u32(stsz.body + 4, stsz);
  const count = Math.min(u32(stsz.body + 8, stsz), MAX_CUES * 2);
  return Array.from(
    { length: Number.isFinite(count) ? count : 0 },
    (_, i) => fixed !== 0 ? fixed : u32(stsz.body + 12 + 4 * i, stsz)
  );
}, "sampleSizes");
const chunkOffsets = /* @__PURE__ */ __name((box, u32, most) => {
  const count = Math.min(u32(box.body + 4, box), most);
  const wide = box.type === "co64";
  return Array.from({ length: Number.isFinite(count) ? count : 0 }, (_, i) => wide ? u32(box.body + 8 + 8 * i, box) * 4294967296 + u32(box.body + 12 + 8 * i, box) : u32(box.body + 8 + 4 * i, box));
}, "chunkOffsets");
const sampleTimes = /* @__PURE__ */ __name((stts, u32, most) => {
  const times = [];
  const count = Math.min(u32(stts.body + 4, stts), Math.floor((stts.end - stts.body - 8) / 8));
  let time = 0;
  for (let i = 0; i < count && times.length < most; i++) {
    const samples = u32(stts.body + 8 + 8 * i, stts);
    const delta = u32(stts.body + 12 + 8 * i, stts);
    if (!Number.isFinite(samples) || !Number.isFinite(delta)) {
      break;
    }
    for (let j = 0; j < samples && times.length < most; j++) {
      times.push([time, delta]);
      time += delta;
    }
  }
  return times;
}, "sampleTimes");
const chunkRuns = /* @__PURE__ */ __name((stsc, u32, most) => {
  const count = Math.min(u32(stsc.body + 4, stsc), (stsc.end - stsc.body - 8) / 12, most);
  return Array.from(
    { length: Number.isFinite(count) ? Math.floor(count) : 0 },
    (_, i) => [u32(stsc.body + 8 + 12 * i, stsc), u32(stsc.body + 12 + 12 * i, stsc)]
  );
}, "chunkRuns");
const tx3gText = /* @__PURE__ */ __name((bytes) => {
  if (bytes.length < 2) {
    return "";
  }
  const length = bytes[0] * 256 + bytes[1];
  if (2 + length > bytes.length) {
    return "";
  }
  const text = bytes.subarray(2, 2 + length);
  const utf16 = text.length >= 2 && text[0] === 254 && text[1] === 255;
  return lines(new TextDecoder(utf16 ? "utf-16be" : "utf-8").decode(utf16 ? text.subarray(2) : text));
}, "tx3gText");
const wvttTexts = /* @__PURE__ */ __name((bytes) => {
  const decoder = new TextDecoder("utf-8");
  return childBoxes(bytes, 0, bytes.length).filter((box) => box.type === "vttc").flatMap((box) => childBoxes(bytes, box.body, box.end).filter((inner) => inner.type === "payl")).map((payl) => decoder.decode(bytes.subarray(payl.body, payl.end)));
}, "wvttTexts");
const lines = /* @__PURE__ */ __name((text) => text.split(/\r\n|\r|\n|\u2028/).map((line) => line.trim()).filter((line) => line !== "").join("\n"), "lines");
const escapeCueText = /* @__PURE__ */ __name((text) => text.replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;"), "escapeCueText");
const cleanPayload = /* @__PURE__ */ __name((payload) => lines(payload).replaceAll("-->", "--&gt;"), "cleanPayload");
const sampleCues = /* @__PURE__ */ __name((codec, bytes, start, end) => {
  if (!(end > start) || start < 0) {
    return [];
  }
  const texts = codec === "tx3g" ? [escapeCueText(tx3gText(bytes))] : wvttTexts(bytes).map(cleanPayload);
  return texts.filter((text) => text !== "").map((text) => ({ start, end, text }));
}, "sampleCues");
const vttTimestamp = /* @__PURE__ */ __name((seconds) => {
  const ms = Math.round((Number.isNaN(seconds) ? 0 : Math.min(Math.max(0, seconds), MAX_SECONDS)) * 1e3);
  const pad = /* @__PURE__ */ __name((value, width = 2) => String(value).padStart(width, "0"), "pad");
  return `${pad(Math.floor(ms / 36e5))}:${pad(Math.floor(ms / 6e4) % 60)}:${pad(Math.floor(ms / 1e3) % 60)}.` + pad(ms % 1e3, 3);
}, "vttTimestamp");
const webVtt = /* @__PURE__ */ __name((cues) => "WEBVTT\n" + cues.map((cue) => `
${vttTimestamp(cue.start)} --> ${vttTimestamp(cue.end)}
${cue.text}
`).join(""), "webVtt");
const readTrackCues = /* @__PURE__ */ __name(async (read, track) => {
  if (track.timescale <= 0) {
    return [];
  }
  const cues = [];
  for (const sample of track.samples) {
    if (cues.length >= MAX_CUES) {
      break;
    }
    if (sample.size <= 0 || sample.size > MAX_SAMPLE_BYTES) {
      continue;
    }
    const start = sample.time / track.timescale;
    const end = (sample.time + sample.duration) / track.timescale;
    cues.push(...sampleCues(track.codec, await read(sample.offset, sample.size), start, end));
  }
  return cues.sort((a, b) => a.start - b.start);
}, "readTrackCues");
const readEmbeddedCaptions = /* @__PURE__ */ __name(async (read, fileSize) => {
  let infos;
  let found;
  try {
    const moov = await findMoov(read, fileSize);
    if (!moov || moov.size > MAX_MOOV_BYTES) {
      return { found: 0, unreadable: 0, tracks: [] };
    }
    const bytes = await read(moov.offset, moov.size);
    found = subtitleTraks(bytes).length;
    infos = parseSubtitleTracks(bytes);
  } catch {
    return { found: 0, unreadable: 0, tracks: [] };
  }
  const tracks = [];
  let unreadable = found - infos.length;
  for (const info of infos) {
    if (!READABLE_CODECS.includes(info.codec)) {
      unreadable++;
      continue;
    }
    try {
      const cues = await readTrackCues(read, info);
      if (cues.length > 0) {
        tracks.push({ language: info.language, cues });
      }
    } catch {
      unreadable++;
    }
  }
  return { found, unreadable, tracks };
}, "readEmbeddedCaptions");
const captionsOutcome = /* @__PURE__ */ __name((captions, attached) => {
  if (captions.found === 0) {
    return "none";
  }
  if (captions.unreadable > 0 || attached < captions.tracks.length) {
    return "lost";
  }
  return captions.tracks.length > 0 ? "kept" : "none";
}, "captionsOutcome");
const countSubtitleTracks = /* @__PURE__ */ __name(async (read, fileSize) => {
  try {
    const moov = await findMoov(read, fileSize);
    if (!moov || moov.size > MAX_MOOV_BYTES) {
      return 0;
    }
    return subtitleTraks(await read(moov.offset, moov.size)).length;
  } catch {
    return 0;
  }
}, "countSubtitleTracks");
export {
  MAX_CUES,
  MAX_MOOV_BYTES,
  MAX_SAMPLE_BYTES,
  MAX_SECONDS,
  MAX_TRACKS,
  READABLE_CODECS,
  SUBTITLE_HANDLERS,
  captionsOutcome,
  childBoxes,
  cleanPayload,
  countSubtitleTracks,
  escapeCueText,
  findMoov,
  mdhdLanguage,
  parseSubtitleTracks,
  readEmbeddedCaptions,
  readTrackCues,
  sampleCues,
  tx3gText,
  vttTimestamp,
  webVtt,
  wvttTexts
};
//# sourceMappingURL=captions.dev.js.map
