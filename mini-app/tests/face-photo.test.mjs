import test from 'node:test';
import assert from 'node:assert/strict';
import {faceMime,canSubmitFace,prepareFacePhoto,FACE_MAX_BYTES} from '../src/minicrm/face-photo.mjs';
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
