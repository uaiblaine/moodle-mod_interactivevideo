import{blobReader as f,indexFirst as b}from"./box_reader";import{audioCodecName as g,parseAvcCodecString as v,parseHevcCodecString as y,videoCodecName as w}from"./upload_logic";/**
 * Measure a chosen video file in the browser, for mod_interactivevideo_check_video.
 *
 * The Mediabunny subset is imported only here, and only when a file has been chosen, so the form page never
 * downloads it otherwise. It reads the container's index, never the media: a 1 GB file is measured in
 * seconds. What it cannot read it reports as unknown, and the server measures again after the upload
 * (docs/video-upload-pipeline.md, 3.3).
 *
 * @module     mod_interactivevideo/video_measure
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */const S="@moodle/lms/mod_interactivevideo/mediabunny/bundle";let i=null;const k=()=>(i||(i=import(S),i.catch(()=>{i=null})),i),C=async o=>{let t;try{t=await k()}catch{return{ok:!1,reason:"failed"}}const a=new t.Input({formats:[t.MP4,t.QTFF],source:new t.BlobSource(o)});try{let d;try{d=await a.getFormat()}catch{return{ok:!1,reason:"unsupported"}}const e=await a.getPrimaryVideoTrack();if(!e)return{ok:!1,reason:"novideo"};const r=await a.getPrimaryAudioTrack(),m=await a.computeDuration(),p=await e.computePacketStats(),h=w(e.codec),n=await e.getCodecParameterString()??"",s=v(n)??y(n)??{profile:"",level:0,bitdepth:0,chroma:""};let c="",u=0,l=0;return r&&(c=g(r.codec,await r.getCodecParameterString()),u=r.numberOfChannels,l=Math.round((await r.computePacketStats()).averageBitrate)),{ok:!0,decodable:await e.canDecode().catch(()=>!1),measurement:{container:d===t.QTFF?"mov":"mp4",videocodec:h,profile:s.profile,level:s.level,bitdepth:s.bitdepth,chroma:s.chroma,codedwidth:e.codedWidth,codedheight:e.codedHeight,displaywidth:e.displayWidth,displayheight:e.displayHeight,rotation:e.rotation,fps:Math.round(p.averagePacketRate*1e3)/1e3,duration:Math.round(m*1e3)/1e3,size:o.size,audiocodec:c,audiochannels:u,audiobitrate:l,indexfirst:await b(f(o),o.size)}}}catch{return{ok:!1,reason:"failed"}}finally{a.dispose()}};export{k as loadSubset,C as measure};
