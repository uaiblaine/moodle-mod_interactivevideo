var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * Whether an MP4 file carries its index (moov) before its media data (mdat).
 *
 * Mediabunny does not report it (docs/video-upload-pipeline.md, section 5), so the top-level box headers
 * are read here, 16 bytes at a time through a reader the caller supplies (File.slice() in the page, an
 * array in the tests). The server's classes/local/video/mp4_box_reader.php reads the same boxes after
 * the upload, and its answer is the one that counts.
 *
 * @module     mod_interactivevideo/box_reader
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
const MAX_BOXES = 32;
const parseBoxHeader = /* @__PURE__ */ __name((bytes) => {
  if (bytes.length < 8) {
    return null;
  }
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  let size = view.getUint32(0);
  const type = String.fromCharCode(bytes[4], bytes[5], bytes[6], bytes[7]);
  if (!/^[\x20-\x7e]{4}$/.test(type)) {
    return null;
  }
  let headerSize = 8;
  if (size === 1) {
    if (bytes.length < 16) {
      return null;
    }
    size = view.getUint32(8) * 4294967296 + view.getUint32(12);
    headerSize = 16;
  }
  if (size !== 0 && size < headerSize) {
    return null;
  }
  return { type, size, headerSize };
}, "parseBoxHeader");
const indexFirst = /* @__PURE__ */ __name(async (read, fileSize) => {
  let offset = 0;
  for (let count = 0; count < MAX_BOXES && offset + 8 <= fileSize; count++) {
    const header = parseBoxHeader(await read(offset, 16));
    if (!header) {
      return -1;
    }
    if (count === 0 && header.type !== "ftyp") {
      return -1;
    }
    if (header.type === "moov") {
      return 1;
    }
    if (header.type === "mdat") {
      return 0;
    }
    if (header.size === 0) {
      return -1;
    }
    offset += header.size;
  }
  return -1;
}, "indexFirst");
const blobReader = /* @__PURE__ */ __name((blob) => async (offset, length) => new Uint8Array(await blob.slice(offset, offset + length).arrayBuffer()), "blobReader");
export {
  MAX_BOXES,
  blobReader,
  indexFirst,
  parseBoxHeader
};
//# sourceMappingURL=box_reader.dev.js.map
