export const FACE_MAX_BYTES = 2 * 1024 * 1024;
export const FACE_MAX_DIMENSION = 4000;
const FACE_INPUT_MAX = 20 * 1024 * 1024;
const unreadable = 'Không đọc được ảnh. Hãy chọn JPG, PNG hoặc WebP.';

// Some native Zalo pickers return an octet-stream or an empty MIME type.
export function faceMime(bytes) {
  if (bytes[0]===255 && bytes[1]===216 && bytes[2]===255) return 'image/jpeg';
  if ([137,80,78,71,13,10,26,10].every((b,i)=>bytes[i]===b)) return 'image/png';
  if (bytes.length>=12 && String.fromCharCode(...bytes.slice(0,4))==='RIFF' && String.fromCharCode(...bytes.slice(8,12))==='WEBP') return 'image/webp';
  return null;
}
export const faceFileName = type => 'face.'+({'image/jpeg':'jpg','image/png':'png','image/webp':'webp'}[type]??'jpg');

function timed(promise, ms, message=unreadable) {
  let timer;
  return Promise.race([promise,new Promise((_,reject)=>{timer=setTimeout(()=>reject(new Error(message)),ms);})]).finally(()=>clearTimeout(timer));
}
function fileRead(blob,mode) {
  return new Promise((resolve,reject)=>{
    const reader=new FileReader();
    reader.onload=()=>resolve(reader.result);
    reader.onerror=reader.onabort=()=>reject(new Error(unreadable));
    reader[mode](blob);
  });
}
export async function readFaceBytes(blob) {
  if (typeof blob.arrayBuffer==='function') {
    try {return new Uint8Array(await timed(blob.arrayBuffer(),8000));} catch { /* older WebViews: FileReader */ }
  }
  return new Uint8Array(await timed(fileRead(blob,'readAsArrayBuffer'),8000));
}

// Inspect dimensions of ordinary photos without decoding into a WebView Image.
// PHP still independently validates the full file, MIME, size and dimensions.
export function faceDimensions(bytes,mime=faceMime(bytes)) {
  const view=new DataView(bytes.buffer,bytes.byteOffset,bytes.byteLength);
  if(mime==='image/png' && bytes.length>=24 && String.fromCharCode(...bytes.slice(12,16))==='IHDR')return [view.getUint32(16),view.getUint32(20)];
  if(mime==='image/jpeg') {
    let p=2;
    while(p+3<bytes.length && bytes[p]===255) {
      while(p<bytes.length && bytes[p]===255)p++;
      const marker=bytes[p++];
      if(marker===0xd9||marker===0xda)break;
      if(marker===0x01||(marker>=0xd0&&marker<=0xd7))continue;
      if(p+2>bytes.length)break;
      const len=view.getUint16(p);
      if(len<2||p+len>bytes.length)break;
      if([0xc0,0xc1,0xc2,0xc3,0xc5,0xc6,0xc7,0xc9,0xca,0xcb,0xcd,0xce,0xcf].includes(marker)&&len>=8)return [view.getUint16(p+5),view.getUint16(p+3)];
      p+=len;
    }
  }
  if(mime==='image/webp' && bytes.length>=25) {
    const chunk=String.fromCharCode(...bytes.slice(12,16));
    if(chunk==='VP8X'&&bytes.length>=30)return [1+bytes[24]+256*bytes[25]+65536*bytes[26],1+bytes[27]+256*bytes[28]+65536*bytes[29]];
    if(chunk==='VP8L'&&bytes[20]===0x2f){const bits=view.getUint32(21,true);return [1+(bits&0x3fff),1+((bits>>>14)&0x3fff)];}
    if(chunk==='VP8 '&&bytes.length>=30&&bytes[23]===0x9d&&bytes[24]===0x01&&bytes[25]===0x2a)return [view.getUint16(26,true)&0x3fff,view.getUint16(28,true)&0x3fff];
  }
  return null;
}
function dataUrlBlob(url) {
  const match=/^data:([^;,]*);base64,([A-Za-z0-9+/=\s]+)$/i.exec(url);
  if(!match||match[2].length>Math.ceil(FACE_INPUT_MAX*4/3)+1024)throw new Error(unreadable);
  const raw=atob(match[2]);const bytes=new Uint8Array(raw.length);
  for(let i=0;i<raw.length;i++)bytes[i]=raw.charCodeAt(i);
  return new Blob([bytes],{type:match[1]});
}

// SDK returns filePaths and tempFiles.path. Some WebViews only expose one of
// them, and fetch can fail on a native path while XHR can still read it.
export function nativeFacePaths(result) {
  const first=items=>Array.isArray(items)?items[0]:undefined;
  return [...new Set([first(result?.filePaths),first(result?.tempFiles)?.path,first(result?.tempFilePaths)].filter(path=>typeof path==='string'&&path))];
}
function xhrBlob(path) {
  return new Promise((resolve,reject)=>{
    const xhr=new XMLHttpRequest();xhr.open('GET',path,true);xhr.responseType='blob';xhr.timeout=8000;
    xhr.onload=()=>{if((xhr.status===0||xhr.status>=200&&xhr.status<300)&&xhr.response?.size)resolve(xhr.response);else reject(new Error(unreadable));};
    xhr.onerror=xhr.ontimeout=xhr.onabort=()=>reject(new Error(unreadable));xhr.send();
  });
}
export async function readNativeFace(result,{fetchImpl=globalThis.fetch,xhrRead=xhrBlob}={}) {
  const paths=nativeFacePaths(result);
  if(!paths.length)return null;
  for(const path of paths) {
    if(path.startsWith('data:')) {try{return dataUrlBlob(path);}catch{continue;}}
    try {
      const blob=await timed((async()=>{const response=await fetchImpl(path,{credentials:'omit'});if(!response.ok)throw new Error(unreadable);return response.blob();})(),8000);
      if(blob?.size){const head=await readFaceBytes(blob.slice(0,32));if(faceMime(head)||isHeif(head))return blob;}
    }catch{ /* fall through without aborting native fetch */ }
    try {const blob=await timed(xhrRead(path),8500);if(blob?.size){const head=await readFaceBytes(blob.slice(0,32));if(faceMime(head)||isHeif(head))return blob;}}catch{ /* next SDK path */ }
  }
  throw new Error('Không đọc được đường dẫn ảnh tạm của Zalo. Hãy dùng Chọn ảnh từ thiết bị hoặc Chụp ảnh.');
}
function isHeif(bytes) {
  return String.fromCharCode(...bytes.slice(4,8))==='ftyp' && /^(heic|heix|hevc|hevx|mif1|msf1)$/.test(String.fromCharCode(...bytes.slice(8,12)));
}
async function decodeFace(blob) {
  const load=src=>timed(new Promise((resolve,reject)=>{const image=new Image();image.onload=()=>{image.onload=image.onerror=null;resolve(image);};image.onerror=()=>{image.onload=image.onerror=null;reject(new Error(unreadable));};image.src=src;}),10000);
  let url;
  try {
    url=URL.createObjectURL(blob);
    const image=await load(url);
    return {image,release:()=>URL.revokeObjectURL(url)};
  } catch {
    if(url)URL.revokeObjectURL(url);
    return {image:await load(await timed(fileRead(blob,'readAsDataURL'),8000)),release:()=>{}};
  }
}
async function canvasJpeg(canvas,quality) {
  if(typeof canvas.toBlob==='function') {
    try {const out=await timed(new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg',quality)),4000);if(out?.size)return out;}catch{ /* old WebView */ }
  }
  return dataUrlBlob(canvas.toDataURL('image/jpeg',quality));
}
export async function prepareFacePhoto(blob) {
  if(!blob?.size||blob.size>FACE_INPUT_MAX)throw new Error('Chọn ảnh hợp lệ, tối đa 20 MB trước khi nén.');
  // Copy bytes once while the native file handle is still valid. Keeping the
  // selected File handle until upload can fail after the native picker closes.
  const bytes=await readFaceBytes(blob);
  const mime=faceMime(bytes), heif=isHeif(bytes);
  if(!mime&&!heif)throw new Error('Định dạng ảnh không hợp lệ. Hãy chọn JPG, PNG hoặc WebP.');
  const normalized=new Blob([bytes],{type:mime||(blob.type?.startsWith('image/')?blob.type:'image/heic')});
  if(mime&&blob.size<=FACE_MAX_BYTES) {
    const dims=faceDimensions(bytes,mime);
    if(dims?.every(n=>n>0&&n<=FACE_MAX_DIMENSION))return normalized;
  }
  let decoded;
  try {decoded=await decodeFace(normalized);} catch {throw new Error(heif?'Thiết bị chưa đọc được ảnh HEIC. Hãy chụp ảnh mới hoặc chọn ảnh JPG, PNG, WebP.':unreadable);}
  const {image,release}=decoded;
  const width=image.naturalWidth,height=image.naturalHeight;
  let canvas;
  try {
    if(!width||!height)throw new Error('Ảnh không hợp lệ.');
    if(mime&&blob.size<=FACE_MAX_BYTES&&Math.max(width,height)<=FACE_MAX_DIMENSION)return normalized;
    const scale=Math.min(1,2048/Math.max(width,height));
    canvas=document.createElement('canvas');
    canvas.width=Math.max(1,Math.round(width*scale));canvas.height=Math.max(1,Math.round(height*scale));
    const ctx=canvas.getContext('2d');if(!ctx)throw new Error('Không thể nén ảnh trên thiết bị này.');
    ctx.fillStyle='#ffffff';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(image,0,0,canvas.width,canvas.height);
    for(const q of [0.88,0.74,0.58]) {
      const out=await canvasJpeg(canvas,q);
      if(out?.size&&out.size<=FACE_MAX_BYTES&&out.type==='image/jpeg')return out;
    }
    throw new Error('Không thể nén ảnh xuống 2 MB. Vui lòng chọn ảnh nhỏ hơn.');
  } finally {if(canvas)canvas.width=canvas.height=0;release();}
}

export function canSubmitFace(target, profile, loading) {
  return Boolean(target && !loading && profile?.system_active===true &&
    String(profile.id)===target.userId &&
    profile.apartments?.some(a=>String(a.membership.id)===target.membershipId));
}
