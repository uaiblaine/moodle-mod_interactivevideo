import{blobReader as b,indexFirst as f}from"./box_reader";import{audioCodecName as g,parseAvcCodecString as v,parseHevcCodecString as y,videoCodecName as w}from"./upload_logic";/**
 * Measure a chosen video file in the browser, for mod_interactivevideo_check_video.
 *
 * The Mediabunny subset is imported only here, and only when a file has been chosen, so the form page never
 * downloads it otherwise. It reads the container's index, never the media, so even a large file is measured
 * quickly. What it cannot read it reports as unknown, and the server measures again after the upload.
 *
 * @module     mod_interactivevideo/video_measure
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */const S="@moodle/lms/mod_interactivevideo/mediabunny/bundle";let i=null;const k=()=>(i||(i=import(S),i.catch(()=>{i=null})),i),C=async o=>{let t;try{t=await k()}catch{return{ok:!1,reason:"failed"}}const a=new t.Input({formats:[t.MP4,t.QTFF],source:new t.BlobSource(o)});try{let d;try{d=await a.getFormat()}catch{return{ok:!1,reason:"unsupported"}}const e=await a.getPrimaryVideoTrack();if(!e)return{ok:!1,reason:"novideo"};const r=await a.getPrimaryAudioTrack(),p=await a.computeDuration(),n=await e.computePacketStats(),h=w(e.codec),c=await e.getCodecParameterString()??"",s=v(c)??y(c)??{profile:"",level:0,bitdepth:0,chroma:""};let u="",l=0,m=0;return r&&(u=g(r.codec,await r.getCodecParameterString()),l=r.numberOfChannels,m=Math.round((await r.computePacketStats()).averageBitrate)),{ok:!0,decodable:await e.canDecode().catch(()=>!1),measurement:{container:d===t.QTFF?"mov":"mp4",videocodec:h,profile:s.profile,level:s.level,bitdepth:s.bitdepth,chroma:s.chroma,codedwidth:e.codedWidth,codedheight:e.codedHeight,displaywidth:e.displayWidth,displayheight:e.displayHeight,rotation:e.rotation,fps:Math.round(n.averagePacketRate*1e3)/1e3,duration:Math.round(p*1e3)/1e3,size:o.size,audiocodec:u,audiochannels:l,audiobitrate:m,videobitrate:Math.round(n.averageBitrate),indexfirst:await f(b(o),o.size)}}}catch{return{ok:!1,reason:"failed"}}finally{a.dispose()}};export{k as loadSubset,C as measure};
