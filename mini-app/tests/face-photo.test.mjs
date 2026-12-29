import test from 'node:test';
import assert from 'node:assert/strict';
import {faceMime,canSubmitFace,prepareFacePhoto,FACE_MAX_BYTES,faceDimensions,faceFileName,readFaceBytes,readNativeFace,nativeFacePaths} from '../src/minicrm/face-photo.mjs';
import {createCrmClient} from '../src/minicrm/client.mjs';

test('FaceID detects JPEG PNG WebP from bytes, not incorrect native MIME',()=>{
  assert.equal(faceMime(Uint8Array.of(255,216,255,0)),'image/jpeg');
  assert.equal(faceMime(Uint8Array.of(137,80,78,71,13,10,26,10)),'image/png');
  assert.equal(faceMime(new TextEncoder().encode('RIFF0000WEBP')),'image/webp');
  assert.equal(faceMime(new TextEncoder().encode('%PDF-1.7')),null);
  assert.equal(FACE_MAX_BYTES,2*1024*1024);
});
test('FaceID rejects empty and unsupported files before decoding',async()=>{
  await assert.rejects(prepareFacePhoto(new Blob([])));
  await assert.rejects(prepareFacePhoto(new Blob(['%PDF-1.7'],{type:'image/png'})));
});
test('FaceID prepares standard JPEG/PNG/WebP without requiring Image, File or object URLs',async()=>{
  const jpeg=Uint8Array.of(255,216,255,192,0,8,8,0,64,0,32,1,255,217);
  const png=Uint8Array.of(137,80,78,71,13,10,26,10,0,0,0,13,73,72,68,82,0,0,0,32,0,0,0,64);
  const webp=Uint8Array.from([...new TextEncoder().encode('RIFF0000WEBPVP8X'),10,0,0,0,0,0,0,0,31,0,0,63,0,0]);
  for(const [bytes,type] of [[jpeg,'image/jpeg'],[png,'image/png'],[webp,'image/webp']]){
    assert.deepEqual(faceDimensions(bytes),[32,64]);
    const blob=await prepareFacePhoto(new Blob([bytes],{type:'application/octet-stream'}));
    assert.equal(blob.type,type);
    assert.equal(blob.size,bytes.length);
    assert.match(faceFileName(blob.type),/^face\.(jpg|png|webp)$/);
  }
});
test('FaceID can read bytes with FileReader on WebViews without Blob.arrayBuffer',async()=>{
  const original=globalThis.FileReader;
  try{
    globalThis.FileReader=class{readAsArrayBuffer(){this.result=Uint8Array.of(255,216,255).buffer;this.onload();}};
    assert.deepEqual(await readFaceBytes({}),Uint8Array.of(255,216,255));
    assert.deepEqual(await readFaceBytes({arrayBuffer:()=>Promise.reject(new Error('unsupported'))}),Uint8Array.of(255,216,255));
  }finally{if(original===undefined)delete globalThis.FileReader;else globalThis.FileReader=original;}
});
test('FaceID SDK path reading supports tempFiles and falls back to XHR, never attaching credentials',async()=>{
  const blob=new Blob([Uint8Array.of(255,216,255)]);
  assert.deepEqual(nativeFacePaths({tempFiles:[{path:'file:///local.jpg'}]}),['file:///local.jpg']);
  let xhrCalls=0;
  const result=await readNativeFace({filePaths:['file:///local.jpg'],tempFiles:[{path:'file:///local.jpg'}]},{
    fetchImpl:async(path,opts)=>{assert.equal(path,'file:///local.jpg');assert.equal(opts.credentials,'omit');throw new Error('unsupported native path');},
    xhrRead:async()=>{xhrCalls++;return blob;},
  });
  assert.equal(result,blob);assert.equal(xhrCalls,1);
  assert.equal(await readNativeFace({filePaths:[]}),null);
});
test('FaceID tries alternate SDK path if first native path is inaccessible',async()=>{
  const blob=new Blob([Uint8Array.of(255,216,255)]);
  const result=await readNativeFace({filePaths:['file:///unavailable'],tempFiles:[{path:'blob:local'}]},{
    fetchImpl:async path=>{if(path==='blob:local')return new Response(blob);throw new Error('unavailable');},
    xhrRead:async()=>{throw new Error('unavailable');},
  });
  assert.equal(result.size,blob.size);
});
test('FaceID resizes a large photo using canvas even when toBlob is unavailable',async()=>{
  const originalImage=globalThis.Image,originalDocument=globalThis.document;
  let dimensions;
  const canvas={width:0,height:0,getContext:()=>({fillRect(){},drawImage(_image,x,y,w,h){dimensions=[w,h];}}),toDataURL:()=> 'data:image/jpeg;base64,/9j/'};
  try{
    globalThis.Image=class {naturalWidth=6000;naturalHeight=3000;set src(value){queueMicrotask(()=>this.onload?.());}};
    globalThis.document={createElement:()=>canvas};
    const jpeg=Uint8Array.of(255,216,255,192,0,8,8,11,184,23,112,1,255,217);
    const photo=await prepareFacePhoto(new Blob([jpeg]));
    assert.equal(photo.type,'image/jpeg');
    assert.deepEqual(dimensions,[2048,1024]);
    assert.equal(canvas.width,0);assert.equal(canvas.height,0);
  }finally{
    if(originalImage===undefined)delete globalThis.Image;else globalThis.Image=originalImage;
    if(originalDocument===undefined)delete globalThis.document;else globalThis.document=originalDocument;
  }
});
test('FaceID submit remains disabled during refresh and for changed or revoked account',()=>{
  const target={userId:'5',membershipId:'7'};
  const profile={id:5,system_active:true,apartments:[{membership:{id:7}}]};
  assert.equal(canSubmitFace(target,profile,false),true);
  assert.equal(canSubmitFace(target,profile,true),false);
  assert.equal(canSubmitFace(target,{...profile,id:6},false),false);
  assert.equal(canSubmitFace(target,{...profile,apartments:[]},false),false);
  assert.equal(canSubmitFace(target,{...profile,system_active:false},false),false);
  assert.equal(canSubmitFace(target,null,false),false);
});
test('FaceID sends file through multipart with bearer token and no hardcoded boundary',async()=>{
  const body=new FormData();
  body.append('photo',new Blob([Uint8Array.of(255,216,255)],{type:'image/jpeg'}),'face.jpg');
  body.append('consent','1');
  const request=createCrmClient({urlFor:p=>'https://backend.test/'+p,getToken:async()=> 'test-token',
    fetchImpl:async(url,opts)=>{
      assert.equal(url,'https://backend.test/cards/7/face');
      assert.equal(opts.headers.Authorization,'Bearer test-token');
      assert.equal(opts.headers['Content-Type'],undefined);
      assert.equal(opts.body.get('photo').name,'face.jpg');
      assert.equal(opts.body.get('consent'),'1');
      return new Response(JSON.stringify({data:{face_status:'pending'}}),{status:200});
    }});
  assert.equal((await request('cards/7/face',{method:'POST',body})).data.face_status,'pending');
});
