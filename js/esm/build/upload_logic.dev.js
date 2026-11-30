var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * The pure decisions of the resumable video upload: no DOM, no network, no clock read here.
 *
 * Kept apart from the page and the transport so js/esm/tests can cover them. The design is in
 * docs/video-upload-pipeline.md.
 *
 * @module     mod_interactivevideo/upload_logic
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
const MIB = 1048576;
const MIN_CHUNK = MIB;
const TARGET_CHUNK_MS = 8e3;
const SHRINK_FLOOR = 262144;
const MAX_RESYNCS = 5;
const BACKOFF_BASE_MS = 1e3;
const BACKOFF_CAP_MS = 6e4;
const NOTHING_LOST_AFTER_MS = 18e4;
const FINGERPRINT_SLICE = MIB;
const fingerprintRanges = /* @__PURE__ */ __name((size) => ({
  head: { start: 0, end: Math.min(size, FINGERPRINT_SLICE) },
  tail: { start: Math.max(0, size - FINGERPRINT_SLICE), end: size }
}), "fingerprintRanges");
const fingerprintMaterial = /* @__PURE__ */ __name((name, size, lastModified, headHex, tailHex) => [name, String(size), String(lastModified), headHex, tailHex].join("\n"), "fingerprintMaterial");
const toHex = /* @__PURE__ */ __name((buffer) => {
  const bytes = buffer instanceof Uint8Array ? buffer : new Uint8Array(buffer);
  let hex = "";
  for (const byte of bytes) {
    hex += byte.toString(16).padStart(2, "0");
  }
  return hex;
}, "toHex");
const nextChunk = /* @__PURE__ */ __name((receivedBytes, fileSize, chunkSize) => {
  if (receivedBytes >= fileSize) {
    return null;
  }
  const start = Math.max(0, receivedBytes);
  return { start, end: Math.min(fileSize, start + Math.max(1, Math.floor(chunkSize))) };
}, "nextChunk");
const adaptChunkSize = /* @__PURE__ */ __name((current, elapsedMs, serverMax) => {
  const floor = Math.min(MIN_CHUNK, serverMax);
  let next = current;
  if (elapsedMs > 0) {
    const ideal = current * (TARGET_CHUNK_MS / elapsedMs);
    next = Math.min(current * 2, Math.max(current / 2, ideal));
  }
  return Math.floor(Math.max(floor, Math.min(serverMax, next)));
}, "adaptChunkSize");
const initialChunkSize = /* @__PURE__ */ __name((serverMax) => Math.floor(Math.max(Math.min(MIN_CHUNK, serverMax), Math.min(serverMax, 4 * MIB))), "initialChunkSize");
const shrunkChunkSize = /* @__PURE__ */ __name((sent, told) => {
  const fromserver = typeof told === "number" && Number.isFinite(told) && told > 0 && told < sent;
  const next = fromserver ? Math.floor(told) : Math.max(SHRINK_FLOOR, Math.floor(sent / 2));
  return next >= SHRINK_FLOOR && next < sent ? next : null;
}, "shrunkChunkSize");
const backoffDelay = /* @__PURE__ */ __name((attempt, random) => {
  const step = Math.min(BACKOFF_CAP_MS, BACKOFF_BASE_MS * 2 ** Math.max(0, attempt - 1));
  return Math.round(step / 2 + step / 2 * Math.min(Math.max(random, 0), 1));
}, "backoffDelay");
const chunkAction = /* @__PURE__ */ __name((answer) => {
  if (answer.type === "opaqueredirect" || answer.status >= 300 && answer.status < 400) {
    return "loggedout";
  }
  if (answer.status === 200 && answer.body === null) {
    return "retry";
  }
  const error = typeof answer.body?.error === "string" ? answer.body.error : "";
  const byerror = {
    "400": { badrange: "resync", lengthmismatch: "retry" },
    "403": { sesskey: "loggedout", guest: "loggedout" },
    "409": { leaseheld: "leaseheld", leaselost: "leaselost", leaseexpired: "leaseexpired", notwritable: "notwritable" }
  };
  const fallback = {
    "0": "retry",
    "200": "written",
    "400": "fatal",
    "403": "forbidden",
    "404": "nosession",
    "409": "fatal",
    "413": "shrink",
    "422": "retry",
    "503": "retry"
  };
  const named = byerror[answer.status]?.[error];
  if (named) {
    return named;
  }
  if (answer.status in fallback) {
    return fallback[answer.status];
  }
  return answer.status >= 500 ? "retry" : "fatal";
}, "chunkAction");
const stageForState = /* @__PURE__ */ __name((state, offline) => {
  switch (state) {
    case "created":
    case "uploading":
      return { stage: "transfer", tone: offline ? "warning" : "brand" };
    case "received":
    case "processing":
      return { stage: "processing", tone: "info" };
    case "ready":
      return { stage: "ready", tone: "success" };
    case "rejected":
      return { stage: "message", tone: "danger" };
    default:
      return { stage: "message", tone: "neutral" };
  }
}, "stageForState");
const processingView = /* @__PURE__ */ __name((stage, percent2) => {
  switch (stage) {
    case "assembling": {
      const value = Number.isFinite(percent2) ? Math.floor(Math.min(100, Math.max(0, percent2))) : 0;
      return { kind: "assembling", percent: value };
    }
    case "checking":
      return { kind: "checking", percent: null };
    case "storing":
      return { kind: "storing", percent: null };
    default:
      return { kind: "queued", percent: null };
  }
}, "processingView");
const secondsLeft = /* @__PURE__ */ __name((remainingBytes, bytesPerSecond) => bytesPerSecond > 0 ? Math.ceil(remainingBytes / bytesPerSecond) : null, "secondsLeft");
const smoothSpeed = /* @__PURE__ */ __name((previous, sample) => previous > 0 ? previous * 0.7 + sample * 0.3 : sample, "smoothSpeed");
const roughDuration = /* @__PURE__ */ __name((seconds) => {
  const s = Math.max(0, Math.round(seconds));
  if (s < 60) {
    return { value: s, unit: "second" };
  }
  if (s < 7200) {
    return { value: Math.round(s / 60), unit: "minute" };
  }
  if (s < 172800) {
    return { value: Math.round(s / 3600), unit: "hour" };
  }
  return { value: Math.round(s / 86400), unit: "day" };
}, "roughDuration");
const parseAvcCodecString = /* @__PURE__ */ __name((codec) => {
  const match = /^(?:avc1|avc3)\.([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(codec.trim());
  if (!match) {
    return null;
  }
  const profileidc = parseInt(match[1], 16);
  const constraints = parseInt(match[2], 16);
  const level = parseInt(match[3], 16) / 10;
  const known = /* @__PURE__ */ new Map([
    [66, ["baseline", 8, "4:2:0"]],
    [77, ["main", 8, "4:2:0"]],
    [88, ["extended", 8, "4:2:0"]],
    [100, ["high", 8, "4:2:0"]],
    [110, ["high 10", 10, "4:2:0"]],
    [122, ["high 4:2:2", 0, "4:2:2"]],
    [244, ["high 4:4:4 predictive", 0, "4:4:4"]]
  ]);
  const entry = known.get(profileidc);
  if (!entry) {
    return { profile: "", level, bitdepth: 0, chroma: "" };
  }
  const constrained = profileidc === 66 && Math.floor(constraints / 64) % 2 === 1;
  return { profile: constrained ? "constrained baseline" : entry[0], level, bitdepth: entry[1], chroma: entry[2] };
}, "parseAvcCodecString");
const parseHevcCodecString = /* @__PURE__ */ __name((codec) => {
  const match = /^(?:hvc1|hev1)\.[A-C]?(\d+)\.[0-9a-f]+\.([LH])(\d+)/i.exec(codec.trim());
  if (!match) {
    return null;
  }
  const profile = parseInt(match[1], 10);
  const level = parseInt(match[3], 10) / 30;
  if (profile === 1) {
    return { profile: "main", level, bitdepth: 8, chroma: "4:2:0" };
  }
  if (profile === 2) {
    return { profile: "main 10", level, bitdepth: 10, chroma: "4:2:0" };
  }
  return { profile: "", level, bitdepth: 0, chroma: "" };
}, "parseHevcCodecString");
const videoCodecName = /* @__PURE__ */ __name((codec) => {
  if (codec === "avc") {
    return "h264";
  }
  return codec ?? "";
}, "videoCodecName");
const audioCodecName = /* @__PURE__ */ __name((codec, codecString) => {
  if (!codec) {
    return "";
  }
  if (codec !== "aac") {
    return codec;
  }
  const match = /^mp4a\.40\.(\d+)$/i.exec((codecString ?? "").trim());
  switch (match ? match[1] : "") {
    case "2":
      return "aac-lc";
    case "5":
      return "aac-he";
    case "29":
      return "aac-hev2";
    default:
      return "aac";
  }
}, "audioCodecName");
const violations = /* @__PURE__ */ __name((verdict) => verdict.rules.filter((rule) => !rule.passed && rule.mode !== "off").map((rule) => rule.rule).sort(), "violations");
const ackCovers = /* @__PURE__ */ __name((shown, server) => {
  if (!shown || !shown.acktext) {
    return false;
  }
  const rank = { pass: 0, warn: 1, block: 2 };
  if (!(server.outcome in rank) || !(shown.outcome in rank) || rank[server.outcome] > rank[shown.outcome]) {
    return false;
  }
  const seen = new Set(violations(shown));
  return violations(server).every((rule) => seen.has(rule));
}, "ackCovers");
const verdictStep = /* @__PURE__ */ __name((verdict) => {
  switch (verdict.outcome) {
    case "pass":
      return "go";
    case "warn":
      return verdict.reason === "unchecked" ? "go" : "ack";
    case "block":
      return verdict.canbypass ? "ack" : "stop";
    default:
      return "stop";
  }
}, "verdictStep");
const verdictBadge = /* @__PURE__ */ __name((verdict) => {
  switch (verdict.outcome) {
    case "pass":
      return verdict.rules.every((rule) => rule.mode === "off") ? { state: "notchecked", tone: "neutral" } : { state: "instandard", tone: "success" };
    case "warn":
      return { state: "outside", tone: "warning" };
    case "block":
      return { state: "blocked", tone: "danger" };
    default:
      return { state: "notaccepted", tone: "danger" };
  }
}, "verdictBadge");
const chipState = /* @__PURE__ */ __name((rule) => {
  if (rule.passed) {
    return "meets";
  }
  return rule.mode === "required" ? "blocks" : "differs";
}, "chipState");
const chipTone = /* @__PURE__ */ __name((state) => {
  switch (state) {
    case "blocks":
      return "danger";
    case "differs":
      return "warning";
    default:
      return "success";
  }
}, "chipTone");
const chipRules = /* @__PURE__ */ __name((rules) => {
  const rank = { blocks: 0, differs: 1, meets: 2 };
  return rules.map((rule, index) => ({ rule, index })).filter(({ rule }) => rule.mode !== "off").sort((a, b) => rank[chipState(a.rule)] - rank[chipState(b.rule)] || a.index - b.index).map(({ rule }) => rule);
}, "chipRules");
const checkCounts = /* @__PURE__ */ __name((rules) => {
  const counts = { pass: 0, fail: 0, blocked: 0 };
  for (const rule of chipRules(rules)) {
    const state = chipState(rule);
    if (state === "meets") {
      counts.pass++;
    } else if (state === "blocks") {
      counts.blocked++;
    } else {
      counts.fail++;
    }
  }
  return counts;
}, "checkCounts");
const summaryParts = /* @__PURE__ */ __name((counts) => {
  const parts = [
    { kind: "meets", count: counts.pass, one: counts.pass === 1 },
    { kind: "blocks", count: counts.blocked, one: counts.blocked === 1 },
    { kind: "differs", count: counts.fail, one: counts.fail === 1 }
  ];
  return parts.filter((part) => part.count > 0);
}, "summaryParts");
const firstBlocking = /* @__PURE__ */ __name((rules) => chipRules(rules).find((rule) => chipState(rule) === "blocks") ?? null, "firstBlocking");
const barRatio = /* @__PURE__ */ __name((estimated, size) => {
  if (size <= 0 || estimated <= 0) {
    return 0;
  }
  return Math.max(1, Math.min(100, Math.round(estimated * 100 / size)));
}, "barRatio");
const checkLayout = /* @__PURE__ */ __name((verdict) => {
  const step = verdictStep(verdict);
  const active = verdict.rules.some((rule) => rule.mode !== "off");
  const stop = verdict.outcome === "block" && step === "stop";
  const instandard = verdict.outcome === "pass" && active;
  const outside = verdict.outcome === "warn" || verdict.outcome === "block";
  let impact = "none";
  if (outside && showCost(verdict)) {
    impact = stop ? "quiet" : "full";
  }
  let checks = "none";
  if (active) {
    checks = instandard ? "compact" : "chips";
  }
  return {
    lead: !stop && !instandard,
    impact,
    stop,
    checks,
    ack: step === "ack",
    start: step !== "stop",
    chooseprimary: step === "stop"
  };
}, "checkLayout");
const VALUE_MARK = "";
const markedParts = /* @__PURE__ */ __name((text, values) => text.split(VALUE_MARK).map((piece, index) => index % 2 === 1 ? { text: values[Number(piece)] ?? "", strong: true } : { text: piece, strong: false }).filter((part) => part.text !== ""), "markedParts");
const popoverLeft = /* @__PURE__ */ __name((anchorLeft, popWidth, containerWidth) => Math.max(0, Math.min(anchorLeft, containerWidth - popWidth)), "popoverLeft");
const fileMeta = /* @__PURE__ */ __name((parts) => parts.filter((part) => part !== "").join(" \xB7 "), "fileMeta");
const chunkFailure = /* @__PURE__ */ __name((code) => {
  switch (code) {
    case "noaccess":
    case "nopermission":
      return "access";
    case "busy":
      return "busy";
    case "badrange":
    case "lengthmismatch":
    case "hashmismatch":
    case "badrequest":
      return "integrity";
    case "origin":
      return "origin";
    case "writefailed":
      return "storage";
    case "toolarge":
      return "toolarge";
    default:
      return "unknown";
  }
}, "chunkFailure");
const showCost = /* @__PURE__ */ __name((verdict) => verdict.estimatedbytes > 0 && verdict.size > verdict.estimatedbytes * 1.1, "showCost");
const BYTE_UNITS = ["byte", "kilobyte", "megabyte", "gigabyte", "terabyte"];
const formatBytes = /* @__PURE__ */ __name((bytes, lang) => {
  let value = Math.max(0, bytes);
  let unit = 0;
  while (value >= 1024 && unit < BYTE_UNITS.length - 1) {
    value /= 1024;
    unit++;
  }
  return new Intl.NumberFormat(lang, {
    style: "unit",
    unit: BYTE_UNITS[unit],
    unitDisplay: "short",
    maximumFractionDigits: unit >= 3 ? 1 : 0
  }).format(value);
}, "formatBytes");
const formatSpeed = /* @__PURE__ */ __name((bytesPerSecond, lang) => new Intl.NumberFormat(lang, {
  style: "unit",
  unit: "megabit-per-second",
  unitDisplay: "short",
  maximumFractionDigits: 1
}).format(Math.max(0, bytesPerSecond) * 8 / 1e6), "formatSpeed");
const formatDuration = /* @__PURE__ */ __name((seconds, lang) => {
  const { value, unit } = roughDuration(seconds);
  return new Intl.NumberFormat(lang, { style: "unit", unit, unitDisplay: "long" }).format(value);
}, "formatDuration");
const formatRelative = /* @__PURE__ */ __name((seconds, lang) => {
  const { value, unit } = roughDuration(Math.abs(seconds));
  return new Intl.RelativeTimeFormat(lang, { numeric: "auto" }).format(seconds < 0 ? -value : value, unit);
}, "formatRelative");
const uploadedAt = /* @__PURE__ */ __name((timestamp, lang) => new Intl.DateTimeFormat(lang, { dateStyle: "short", timeStyle: "short" }).format(new Date(timestamp * 1e3)), "uploadedAt");
const clockDuration = /* @__PURE__ */ __name((seconds) => {
  const total = Math.max(0, Math.floor(Number.isFinite(seconds) ? seconds : 0));
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor(total % 3600 / 60);
  const secs = String(total % 60).padStart(2, "0");
  return hours > 0 ? `${hours}:${String(minutes).padStart(2, "0")}:${secs}` : `${minutes}:${secs}`;
}, "clockDuration");
const readyUploadsSharingAName = /* @__PURE__ */ __name((uploads) => {
  const byname = /* @__PURE__ */ new Map();
  for (const upload of uploads) {
    if (upload.state !== "ready") {
      continue;
    }
    const key = upload.filename.toLocaleLowerCase();
    byname.set(key, [...byname.get(key) ?? [], upload.uploadid]);
  }
  return new Set([...byname.values()].filter((ids) => ids.length > 1).flat());
}, "readyUploadsSharingAName");
const percent = /* @__PURE__ */ __name((done, total) => total > 0 ? Math.max(0, Math.min(100, Math.floor(done * 100 / total))) : 0, "percent");
const isUploadId = /* @__PURE__ */ __name((value) => typeof value === "number" && Number.isInteger(value) && value > 0, "isUploadId");
const sameOrigin = /* @__PURE__ */ __name((url, wwwroot, base) => {
  try {
    return new URL(url, base).origin === new URL(wwwroot).origin;
  } catch {
    return false;
  }
}, "sameOrigin");
const presetLink = /* @__PURE__ */ __name((base, row) => row === "" ? base : `${base}${base.includes("?") ? "&" : "?"}row=${encodeURIComponent(row)}`, "presetLink");
const CONVERTIBLE_RULES = [
  "audiochannels",
  "audiocodec",
  "bitrate",
  "container",
  "framerate",
  "indexfirst",
  "resolution",
  "videocodec",
  "videoformat"
];
const FPS_TOLERANCE = 0.01;
const KEYFRAME_SECONDS = 4;
const AUDIO_KBPS_STEREO = 96;
const AUDIO_KBPS_MONO = 64;
const MIN_VIDEO_KBPS = 300;
const AUDIO_SAMPLE_RATE = 48e3;
const REMUX_RULES = ["container", "indexfirst"];
const REMUX_AUDIO_CODECS = ["", "aac-lc"];
const REMUX_SPACE_MARGIN = 1.05;
const AUDIO_COPY_MAX_KBPS = 160;
const AVC_PROFILE_ORDER = ["high", "main", "baseline"];
const AVC_PROFILE_BYTES = {
  high: ["6400"],
  main: ["4d40"],
  baseline: ["4200", "42e0"]
};
const FIRST_TRY_SHARE = 0.75;
const SECOND_TRY_SHARE = 0.6;
const FIRST_TRY_SOURCE_SHARE = 1;
const SECOND_TRY_SOURCE_SHARE = 0.8;
const SPACE_MARGIN = 1.2;
const RATE_AFTER_MS = 5e3;
const LONG_ON_PHONE_SECONDS = 1200;
const rowAvcProfiles = /* @__PURE__ */ __name((row) => AVC_PROFILE_ORDER.filter((profile) => row.videoprofiles.includes(profile)), "rowAvcProfiles");
const rowProducible = /* @__PURE__ */ __name((row, hasAudio) => row.containers.includes("mp4") && row.videocodecs.includes("h264") && rowAvcProfiles(row).length > 0 && (!hasAudio || row.audiocodecs.includes("aac-lc")), "rowProducible");
const avcCodecStrings = /* @__PURE__ */ __name((mediabunny, profiles) => {
  const match = /^avc1\.[0-9a-f]{4}([0-9a-f]{2})$/i.exec(mediabunny);
  if (!match) {
    return [];
  }
  const level = match[1].toLowerCase();
  return profiles.flatMap((profile) => AVC_PROFILE_BYTES[profile].map((bytes) => `avc1.${bytes}${level}`));
}, "avcCodecStrings");
const firstSupported = /* @__PURE__ */ __name(async (candidates, isSupported) => {
  for (const candidate of candidates) {
    if (await isSupported(candidate).catch(() => false)) {
      return candidate;
    }
  }
  return null;
}, "firstSupported");
const smallerRows = /* @__PURE__ */ __name((reachable, selected) => {
  const load = /* @__PURE__ */ __name((row) => row.maxlongside * row.maxshortside * row.maxfps, "load");
  return reachable.filter((row) => row.index !== selected.index && row.maxshortside <= selected.maxshortside && row.maxlongside <= selected.maxlongside && row.maxfps <= selected.maxfps).sort((a, b) => load(b) - load(a) || b.maxbitrate - a.maxbitrate);
}, "smallerRows");
const audioCopied = /* @__PURE__ */ __name((measurement, row) => measurement.audiocodec === "aac-lc" && measurement.audiochannels >= 1 && measurement.audiochannels <= row.maxaudiochannels && measurement.audiobitrate > 0 && measurement.audiobitrate <= AUDIO_COPY_MAX_KBPS * 1e3, "audioCopied");
const audioAsPlanned = /* @__PURE__ */ __name((planned, copied) => planned === copied, "audioAsPlanned");
const reachableRows = /* @__PURE__ */ __name((measurement, rows, closest) => {
  const short = Math.min(measurement.displaywidth, measurement.displayheight);
  const hasAudio = measurement.audiocodec !== "";
  return rows.filter((row) => rowProducible(row, hasAudio) && (row.index === closest || row.maxshortside <= short && row.maxfps <= measurement.fps * (1 + FPS_TOLERANCE)));
}, "reachableRows");
const defaultRow = /* @__PURE__ */ __name((reachable, closest) => reachable.find((row) => row.index === closest) ?? reachable[0] ?? null, "defaultRow");
const frameRateDivisor = /* @__PURE__ */ __name((sourceFps, maxFps) => {
  if (sourceFps <= 0 || maxFps <= 0) {
    return 1;
  }
  return Math.max(1, Math.ceil(sourceFps / (maxFps * (1 + FPS_TOLERANCE)) - 1e-9));
}, "frameRateDivisor");
const evenDown = /* @__PURE__ */ __name((value) => Math.max(2, 2 * Math.floor(value / 2)), "evenDown");
const scaledSize = /* @__PURE__ */ __name((width, height, maxLong, maxShort) => {
  const long = Math.max(width, height);
  const short = Math.min(width, height);
  const factor = Math.min(1, long > 0 ? maxLong / long : 1, short > 0 ? maxShort / short : 1);
  return { width: evenDown(width * factor), height: evenDown(height * factor) };
}, "scaledSize");
const audioTarget = /* @__PURE__ */ __name((sourceChannels, rowChannels) => {
  if (sourceChannels <= 0) {
    return null;
  }
  const channels = Math.max(1, Math.min(2, sourceChannels, rowChannels));
  return { channels, kbps: channels >= 2 ? AUDIO_KBPS_STEREO : AUDIO_KBPS_MONO, sampleRate: AUDIO_SAMPLE_RATE, copy: false };
}, "audioTarget");
const videoKbps = /* @__PURE__ */ __name((maxBitrate, audioKbps, share, sourceKbps = 0) => {
  const ceiling = Math.max(MIN_VIDEO_KBPS, maxBitrate * share - audioKbps);
  const capShare = share < FIRST_TRY_SHARE ? SECOND_TRY_SOURCE_SHARE : FIRST_TRY_SOURCE_SHARE;
  const target = sourceKbps > 0 ? Math.min(ceiling, sourceKbps * capShare) : ceiling;
  return Math.max(1, Math.floor(target));
}, "videoKbps");
const sourceVideoKbps = /* @__PURE__ */ __name((measurement) => {
  if (measurement.videobitrate > 0) {
    return measurement.videobitrate / 1e3;
  }
  if (measurement.size <= 0 || measurement.duration <= 0) {
    return 0;
  }
  return Math.max(0, measurement.size * 8 / measurement.duration / 1e3 - Math.max(0, measurement.audiobitrate) / 1e3);
}, "sourceVideoKbps");
const estimatedBytes = /* @__PURE__ */ __name((videoRate, audioRate, duration) => Math.round((videoRate + audioRate) * 1e3 / 8 * Math.max(0, duration)), "estimatedBytes");
const conversionPlan = /* @__PURE__ */ __name((measurement, row, share) => {
  const size = scaledSize(measurement.displaywidth, measurement.displayheight, row.maxlongside, row.maxshortside);
  const k = frameRateDivisor(measurement.fps, row.maxfps);
  const audio = audioCopied(measurement, row) ? {
    channels: measurement.audiochannels,
    kbps: Math.ceil(measurement.audiobitrate / 1e3),
    sampleRate: 0,
    copy: true
  } : audioTarget(measurement.audiocodec === "" ? 0 : measurement.audiochannels || 2, row.maxaudiochannels);
  const video = videoKbps(row.maxbitrate, audio?.kbps ?? 0, share, sourceVideoKbps(measurement));
  return {
    row,
    width: size.width,
    height: size.height,
    frameRate: measurement.fps > 0 ? measurement.fps / k : null,
    outputFps: measurement.fps > 0 ? measurement.fps / k : row.maxfps,
    videoKbps: video,
    audio,
    keyFrameInterval: KEYFRAME_SECONDS,
    duration: measurement.duration,
    estimatedBytes: estimatedBytes(video, audio?.kbps ?? 0, measurement.duration)
  };
}, "conversionPlan");
const packetBounds = /* @__PURE__ */ __name((duration, outputFps, sampleRate = AUDIO_SAMPLE_RATE) => ({
  video: Math.ceil(Math.max(0, duration) * Math.max(1, outputFps) * 1.05) + 64,
  audio: Math.ceil(Math.max(0, duration) * sampleRate / 1024 * 1.05) + 64
}), "packetBounds");
const onlyConvertibleFailures = /* @__PURE__ */ __name((verdict) => violations(verdict).every((rule) => CONVERTIBLE_RULES.includes(rule)), "onlyConvertibleFailures");
const conversionOffered = /* @__PURE__ */ __name((enabled, verdict, measurement, rows) => {
  if (!enabled || measurement.duration <= 0 || !onlyConvertibleFailures(verdict)) {
    return false;
  }
  const row = defaultRow(reachableRows(measurement, rows, verdict.rowindex), verdict.rowindex);
  if (!row) {
    return false;
  }
  if (verdict.outcome === "warn" || verdict.outcome === "block") {
    return true;
  }
  return verdict.outcome === "reject" && verdict.reason === "toolarge" && conversionPlan(measurement, row, FIRST_TRY_SHARE).estimatedBytes <= verdict.maxbytes;
}, "conversionOffered");
const remuxOffered = /* @__PURE__ */ __name((enabled, verdict, measurement, rows) => {
  const failed = violations(verdict);
  return conversionOffered(enabled, verdict, measurement, rows) && (verdict.outcome === "warn" || verdict.outcome === "block") && failed.length > 0 && failed.every((rule) => REMUX_RULES.includes(rule)) && measurement.videocodec === "h264" && REMUX_AUDIO_CODECS.includes(measurement.audiocodec) && measurement.fps > 0;
}, "remuxOffered");
const remuxComplete = /* @__PURE__ */ __name((valid, discarded) => valid && discarded.length === 0, "remuxComplete");
const remuxStillFails = /* @__PURE__ */ __name((verdict) => verdict.outcome !== "pass" || violations(verdict).length > 0, "remuxStillFails");
const conversionPrimary = /* @__PURE__ */ __name((verdict) => verdict.outcome !== "warn", "conversionPrimary");
const needsLowerTry = /* @__PURE__ */ __name((verdict) => verdict.outcome === "reject" && verdict.reason === "toolarge" || verdict.rules.some((rule) => rule.rule === "bitrate" && !rule.passed && rule.mode !== "off"), "needsLowerTry");
const UNSAFE_CHARS = "&<>\"`|':;*?\\/";
const cleanFileName = /* @__PURE__ */ __name((name) => Array.from(name).filter((char) => {
  const code = char.charCodeAt(0);
  return code > 31 && code !== 127 && !UNSAFE_CHARS.includes(char);
}).join(""), "cleanFileName");
const namedCopy = /* @__PURE__ */ __name((original, suffix) => {
  const dot = original.lastIndexOf(".");
  const base = cleanFileName(dot > 0 ? original.slice(0, dot) : original).trim() || "video";
  return Array.from(base).slice(0, Math.max(1, 255 - Array.from(suffix).length)).join("") + suffix;
}, "namedCopy");
const copyName = /* @__PURE__ */ __name((original, rowName) => namedCopy(original, `-${cleanFileName(rowName).trim().replace(/\s+/g, "-")}.mp4`), "copyName");
const remuxName = /* @__PURE__ */ __name((original) => namedCopy(original, ".mp4"), "remuxName");
const conversionSecondsLeft = /* @__PURE__ */ __name((elapsedMs, progress) => {
  if (elapsedMs < RATE_AFTER_MS || progress <= 0) {
    return null;
  }
  return Math.max(0, Math.ceil(elapsedMs / 1e3 * (1 - Math.min(1, progress)) / progress));
}, "conversionSecondsLeft");
const minutesSeconds = /* @__PURE__ */ __name((seconds) => {
  const total = Math.max(0, Math.floor(seconds));
  return { min: Math.floor(total / 60), sec: total % 60 };
}, "minutesSeconds");
const savedPercent = /* @__PURE__ */ __name((original, converted) => original > 0 ? Math.max(0, Math.min(100, Math.round((1 - converted / original) * 100))) : 0, "savedPercent");
const enoughSpace = /* @__PURE__ */ __name((quota, usage, needed, margin = SPACE_MARGIN) => quota === void 0 || quota - (usage ?? 0) >= needed * margin, "enoughSpace");
const isPhoneLike = /* @__PURE__ */ __name((coarse, screenWidth, screenHeight) => coarse && Math.min(screenWidth, screenHeight) < 600, "isPhoneLike");
const copyExpired = /* @__PURE__ */ __name((lastModified, now, days) => now - lastModified > Math.max(1, days) * 864e5, "copyExpired");
const isStandardRow = /* @__PURE__ */ __name((value) => {
  if (typeof value !== "object" || value === null) {
    return false;
  }
  const row = value;
  const numbers = ["index", "maxlongside", "maxshortside", "maxfps", "maxbitrate", "maxaudiochannels"];
  const lists = ["containers", "videocodecs", "audiocodecs", "videoprofiles"];
  return typeof row.name === "string" && typeof row.label === "string" && numbers.every((key) => typeof row[key] === "number") && lists.every((key) => Array.isArray(row[key]));
}, "isStandardRow");
const parseRows = /* @__PURE__ */ __name((json) => {
  let value;
  try {
    value = JSON.parse(json ?? "[]");
  } catch {
    return [];
  }
  return Array.isArray(value) ? value.filter(isStandardRow) : [];
}, "parseRows");
export {
  AUDIO_COPY_MAX_KBPS,
  AUDIO_KBPS_MONO,
  AUDIO_KBPS_STEREO,
  AUDIO_SAMPLE_RATE,
  AVC_PROFILE_ORDER,
  BACKOFF_BASE_MS,
  BACKOFF_CAP_MS,
  CONVERTIBLE_RULES,
  FINGERPRINT_SLICE,
  FIRST_TRY_SHARE,
  FIRST_TRY_SOURCE_SHARE,
  FPS_TOLERANCE,
  KEYFRAME_SECONDS,
  LONG_ON_PHONE_SECONDS,
  MAX_RESYNCS,
  MIB,
  MIN_CHUNK,
  MIN_VIDEO_KBPS,
  NOTHING_LOST_AFTER_MS,
  RATE_AFTER_MS,
  REMUX_AUDIO_CODECS,
  REMUX_RULES,
  REMUX_SPACE_MARGIN,
  SECOND_TRY_SHARE,
  SECOND_TRY_SOURCE_SHARE,
  SHRINK_FLOOR,
  SPACE_MARGIN,
  TARGET_CHUNK_MS,
  VALUE_MARK,
  ackCovers,
  adaptChunkSize,
  audioAsPlanned,
  audioCodecName,
  audioCopied,
  audioTarget,
  avcCodecStrings,
  backoffDelay,
  barRatio,
  checkCounts,
  checkLayout,
  chipRules,
  chipState,
  chipTone,
  chunkAction,
  chunkFailure,
  cleanFileName,
  clockDuration,
  conversionOffered,
  conversionPlan,
  conversionPrimary,
  conversionSecondsLeft,
  copyExpired,
  copyName,
  defaultRow,
  enoughSpace,
  estimatedBytes,
  evenDown,
  fileMeta,
  fingerprintMaterial,
  fingerprintRanges,
  firstBlocking,
  firstSupported,
  formatBytes,
  formatDuration,
  formatRelative,
  formatSpeed,
  frameRateDivisor,
  initialChunkSize,
  isPhoneLike,
  isUploadId,
  markedParts,
  minutesSeconds,
  needsLowerTry,
  nextChunk,
  onlyConvertibleFailures,
  packetBounds,
  parseAvcCodecString,
  parseHevcCodecString,
  parseRows,
  percent,
  popoverLeft,
  presetLink,
  processingView,
  reachableRows,
  readyUploadsSharingAName,
  remuxComplete,
  remuxName,
  remuxOffered,
  remuxStillFails,
  roughDuration,
  rowAvcProfiles,
  rowProducible,
  sameOrigin,
  savedPercent,
  scaledSize,
  secondsLeft,
  showCost,
  shrunkChunkSize,
  smallerRows,
  smoothSpeed,
  sourceVideoKbps,
  stageForState,
  summaryParts,
  toHex,
  uploadedAt,
  verdictBadge,
  verdictStep,
  videoCodecName,
  videoKbps,
  violations
};
//# sourceMappingURL=upload_logic.dev.js.map
