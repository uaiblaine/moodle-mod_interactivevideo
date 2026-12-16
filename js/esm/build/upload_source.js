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
 */const c=/^@moodle\/lms\/[a-z][a-z0-9_]*\/[A-Za-z0-9_]+(?:\/[A-Za-z0-9_]+)*$/,a=/^[a-z][a-z0-9_]*$/,l=new Set(["add","beforemod","course","coursemodule","endassist","endtime","instance","module","modulename","return","section","sesskey","showonly","source","sr","startassist","starttime","totaltime","type","update","video","videofile","videourl"]),u=e=>{const t={};return Object.entries(e??{}).forEach(([o,r])=>{a.test(o)&&!o.startsWith("mform_")&&!l.has(o)&&(t[o]=String(r))}),t},m=e=>e.closest('[data-region="interactivevideo-uploadsource"]'),p=e=>import(e),f=async(e,t,o,r=p)=>{const n=e.dataset.module??"",i=e.dataset.type??"";if(!c.test(n)||!a.test(i))throw new Error(`mod_interactivevideo: no upload module for the video source "${i}"`);const s=await r(n);if(typeof s?.init!="function")throw new Error(`mod_interactivevideo: ${n} has no init()`);return s.init({...t,onReady:d=>t.onReady({...d,provider:i,fields:u(d.fields)})},o)};export{f as loadSourcePanel,u as sourceFields,m as sourceHolder};
