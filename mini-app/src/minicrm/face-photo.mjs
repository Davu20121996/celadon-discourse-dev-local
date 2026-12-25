export const FACE_MAX_BYTES = 2 * 1024 * 1024;
export const FACE_MAX_DIMENSION = 4000;

// Some native Zalo pickers return an octet-stream or an empty MIME type.
export function faceMime(bytes) {
  if (bytes[0]===255 && bytes[1]===216 && bytes[2]===255) return 'image/jpeg';
  if ([137,80,78,71,13,10,26,10].every((b,i)=>bytes[i]===b)) return 'image/png';
  if (bytes.length>=12 && String.fromCharCode(...bytes.slice(0,4))==='RIFF' && String.fromCharCode(...bytes.slice(8,12))==='WEBP') return 'image/webp';
  return null;
}
export async function prepareFacePhoto(blob) {
  if (!blob?.size || blob.size > 20*1024*1024) throw new Error('Chọn ảnh hợp lệ, tối đa 20 MB trước khi nén.');
  const bytes=new Uint8Array(await blob.slice(0,32).arrayBuffer());
  const mime=faceMime(bytes);
  const isHeif=String.fromCharCode(...bytes.slice(4,8))==='ftyp' && /^(heic|heix|hevc|hevx|mif1|msf1)$/.test(String.fromCharCode(...bytes.slice(8,12)));
  if(!mime&&!isHeif)throw new Error('Định dạng ảnh không hợp lệ. Hãy chọn JPG, PNG hoặc WebP.');

  // Decode also HEIC when the underlying WebView supports it; encode JPEG if
  // MIME is not accepted by the server. No photo is displayed or uploaded here.
  const url=URL.createObjectURL(mime?blob.slice(0,blob.size,mime):blob);
  const image=new Image();
  let timer;
  try {
    await new Promise((resolve,reject)=>{
      timer=setTimeout(()=>reject(new Error('Không đọc được ảnh. Hãy chọn JPG, PNG hoặc WebP.')),12000);
      image.onload=resolve;image.onerror=()=>reject(new Error('Không đọc được ảnh. Hãy chọn JPG, PNG hoặc WebP.'));
      image.src=url;
    });
    const width=image.naturalWidth,height=image.naturalHeight;
    if(!width||!height)throw new Error('Ảnh không hợp lệ.');
    const name=type=>'face.'+({'image/jpeg':'jpg','image/png':'png','image/webp':'webp'}[type]);
    if(mime && blob.size<=FACE_MAX_BYTES && Math.max(width,height)<=FACE_MAX_DIMENSION) return new File([blob],name(mime),{type:mime});
    const scale=Math.min(1,2048/Math.max(width,height));
    const canvas=document.createElement('canvas');
    canvas.width=Math.max(1,Math.round(width*scale));canvas.height=Math.max(1,Math.round(height*scale));
    try {
      const ctx=canvas.getContext('2d');
      if(!ctx)throw new Error('Không thể nén ảnh trên thiết bị này.');
      ctx.fillStyle='#ffffff';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(image,0,0,canvas.width,canvas.height);
      for(const q of [0.88,0.74,0.58]){
        const out=await new Promise(resolve=>{
          const t=setTimeout(()=>resolve(null),5000);
          canvas.toBlob(result=>{clearTimeout(t);resolve(result);},'image/jpeg',q);
        });
        if(out?.size && out.size<=FACE_MAX_BYTES && out.type==='image/jpeg')return new File([out],'face.jpg',{type:out.type});
      }
      throw new Error('Không thể nén ảnh xuống 2 MB. Vui lòng chọn ảnh nhỏ hơn.');
    } finally {canvas.width=canvas.height=0;}
  } finally {clearTimeout(timer);image.onload=image.onerror=null;URL.revokeObjectURL(url);}
}

export function canSubmitFace(target, profile, loading) {
  return Boolean(target && !loading && profile?.system_active===true &&
    String(profile.id)===target.userId &&
    profile.apartments?.some(a=>String(a.membership.id)===target.membershipId));
}
