var __defProp = Object.defineProperty;
var __name = (target, value) => __defProp(target, "name", { value, configurable: true });
/**
 * The upload panel of a video source: the module the server named, loaded and handed what the activity shares.
 *
 * The server wraps a source's panel in a holder (classes/local/videosource/upload.php) that names the source's type and
 * its module. The module is loaded through the import map and given the panel's element, the form's callbacks and a kit
 * of this plugin's own code: the browser's measurement of a file and the guard that keeps the page open while an upload
 * runs. docs/upload-interface.md is the contract.
 *
 * @module     mod_interactivevideo/upload_source
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
const SPECIFIER = /^@moodle\/lms\/[a-z][a-z0-9_]*\/[A-Za-z0-9_]+(?:\/[A-Za-z0-9_]+)*$/;
const TYPE = /^[a-z][a-z0-9_]*$/;
const FORM_FIELDS = /* @__PURE__ */ new Set([
  "add",
  "beforemod",
  "course",
  "coursemodule",
  "endassist",
  "endtime",
  "instance",
  "module",
  "modulename",
  "return",
  "section",
  "sesskey",
  "showonly",
  "source",
  "sr",
  "startassist",
  "starttime",
  "totaltime",
  "type",
  "update",
  "video",
  "videofile",
  "videourl"
]);
const sourceFields = /* @__PURE__ */ __name((fields) => {
  const kept = {};
  Object.entries(fields ?? {}).forEach(([name, value]) => {
    if (TYPE.test(name) && !name.startsWith("mform_") && !FORM_FIELDS.has(name)) {
      kept[name] = String(value);
    }
  });
  return kept;
}, "sourceFields");
const sourceHolder = /* @__PURE__ */ __name((root) => root.closest('[data-region="interactivevideo-uploadsource"]'), "sourceHolder");
const browserImport = /* @__PURE__ */ __name((specifier) => import(
  /* WebpackIgnore: true */
  specifier
), "browserImport");
const loadSourcePanel = /* @__PURE__ */ __name(async (holder, options, kit, importer = browserImport) => {
  const specifier = holder.dataset.module ?? "";
  const type = holder.dataset.type ?? "";
  if (!SPECIFIER.test(specifier) || !TYPE.test(type)) {
    throw new Error(`mod_interactivevideo: no upload module for the video source "${type}"`);
  }
  const module = await importer(specifier);
  if (typeof module?.init !== "function") {
    throw new Error(`mod_interactivevideo: ${specifier} has no init()`);
  }
  return module.init({
    ...options,
    // The type the activity stores is the one the server chose the panel for, not one the module names.
    onReady: /* @__PURE__ */ __name((video) => options.onReady({ ...video, provider: type, fields: sourceFields(video.fields) }), "onReady")
  }, kit);
}, "loadSourcePanel");
export {
  loadSourcePanel,
  sourceFields,
  sourceHolder
};
//# sourceMappingURL=upload_source.dev.js.map
