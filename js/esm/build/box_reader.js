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
 */const o=32,a=e=>{if(e.length<8)return null;const n=new DataView(e.buffer,e.byteOffset,e.byteLength);let r=n.getUint32(0);const i=String.fromCharCode(e[4],e[5],e[6],e[7]);if(!/^[\x20-\x7e]{4}$/.test(i))return null;let t=8;if(r===1){if(e.length<16)return null;r=n.getUint32(8)*4294967296+n.getUint32(12),t=16}return r!==0&&r<t?null:{type:i,size:r,headerSize:t}},u=async(e,n)=>{let r=0;for(let i=0;i<32&&r+8<=n;i++){const t=a(await e(r,16));if(!t||i===0&&t.type!=="ftyp")return-1;if(t.type==="moov")return 1;if(t.type==="mdat")return 0;if(t.size===0)return-1;r+=t.size}return-1},f=e=>async(n,r)=>new Uint8Array(await e.slice(n,n+r).arrayBuffer());export{o as MAX_BOXES,f as blobReader,u as indexFirst,a as parseBoxHeader};
