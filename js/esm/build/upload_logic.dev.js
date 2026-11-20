var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * The pure decisions of the resumable video upload: no DOM, no network, no clock read here.
 *
 * Kept apart from the page and the transport so js/esm/tests can cover them
 * (docs/video-upload-pipeline.md, section 4).
 *
 * @module     mod_interactivevideo/upload_logic
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
const MIB = 1048576;
const MIN_CHUNK = MIB;
const TARGET_CHUNK_MS = 8e3;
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
const backoffDelay = /* @__PURE__ */ __name((attempt, random) => {
  const step = Math.min(BACKOFF_CAP_MS, BACKOFF_BASE_MS * 2 ** Math.max(0, attempt - 1));
  return Math.round(step / 2 + step / 2 * Math.min(Math.max(random, 0), 1));
}, "backoffDelay");
const chunkAction = /* @__PURE__ */ __name((answer) => {
  if (answer.type === "opaqueredirect" || answer.status >= 300 && answer.status < 400) {
    return "loggedout";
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
      return "ack";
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
export {
  BACKOFF_BASE_MS,
  BACKOFF_CAP_MS,
  FINGERPRINT_SLICE,
  MIB,
  MIN_CHUNK,
  NOTHING_LOST_AFTER_MS,
  TARGET_CHUNK_MS,
  VALUE_MARK,
  ackCovers,
  adaptChunkSize,
  audioCodecName,
  backoffDelay,
  barRatio,
  checkCounts,
  checkLayout,
  chipRules,
  chipState,
  chipTone,
  chunkAction,
  chunkFailure,
  fileMeta,
  fingerprintMaterial,
  fingerprintRanges,
  firstBlocking,
  formatBytes,
  formatDuration,
  formatRelative,
  formatSpeed,
  initialChunkSize,
  isUploadId,
  markedParts,
  nextChunk,
  parseAvcCodecString,
  parseHevcCodecString,
  percent,
  popoverLeft,
  presetLink,
  roughDuration,
  sameOrigin,
  secondsLeft,
  showCost,
  smoothSpeed,
  stageForState,
  summaryParts,
  toHex,
  verdictBadge,
  verdictStep,
  videoCodecName,
  violations
};
//# sourceMappingURL=upload_logic.dev.js.map
