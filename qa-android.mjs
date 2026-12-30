// Android real-device navigation smoke (not a business/permission test).
// Connect ONE QA phone with USB debugging, open Alnata Plus Testing in Zalo,
// dismiss consent/popups yourself, then run: node qa-android.mjs
import { spawnSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
const root=dirname(fileURLToPath(import.meta.url));
const cases=[['forum','Diễn đàn','Chuyên mục cộng đồng'],['privacy','Quyền riêng tư','Chính sách'],['requests','Yêu cầu của tôi','SLA']];
const pause=ms=>new Promise(r=>setTimeout(r,ms));
const adb=(args,serial)=>spawnSync('adb',[...(serial?['-s',serial]:[]),...args],{encoding:'utf8',timeout:15000,maxBuffer:2*1024*1024,windowsHide:true});
const decode=s=>s.replaceAll('&amp;','&').replaceAll('&quot;','"').replaceAll('&apos;',"'").replaceAll('&lt;','<').replaceAll('&gt;','>').replace(/&#(\d+);/g,(_,n)=>String.fromCodePoint(Number(n)));
function nodes(xml){return [...xml.matchAll(/<node\b([^>]+)>/g)].map(m=>Object.fromEntries([...m[1].matchAll(/([\w-]+)="([^"]*)"/g)].map(a=>[a[1],decode(a[2])])));}
const identify=adb(['devices']);
const devices=(identify.stdout??'').split(/\r?\n/).map(l=>l.match(/^(\S+)\s+device\s*$/)).filter(Boolean).map(m=>m[1]);
const serial=devices.length===1?devices[0]:null;
function dump(){
  // No screenshots, no device XML written to the project or report.
  const output=adb(['exec-out','uiautomator','dump','/dev/tty'],serial);
  const xml=output.stdout??'';
  return xml.includes('<hierarchy')?nodes(xml):[];
}
function target(n,label){return n.package==='com.zing.zalo'&&n.enabled==='true'&&n.clickable==='true'&&(n.text===label||n['content-desc']===label);}
function bounds(n){const m=n.bounds?.match(/^\[(\d+),(\d+)\]\[(\d+),(\d+)\]$/);return m?[(Number(m[1])+Number(m[3]))/2,(Number(m[2])+Number(m[4]))/2].map(Math.round):null;}
const checks=[];
for(const [id,label,anchor] of cases){
  const started=Date.now(); let status='blocked', detail='device';
  if(serial){
    const before=dump();
    // Require all bottom navigation labels and Zalo package in the visible UI.
    // This prevents tapping another app or a random screen by coordinate.
    const nav=cases.every(c=>before.some(n=>target(n,c[1])));
    const matches=before.filter(n=>target(n,label));
    const point=nav&&matches.length===1?bounds(matches[0]):null;
    if(point){
      const tap=adb(['shell','input','tap',...point.map(String)],serial);
      if(tap.status===0){
        status='fail';detail='anchor';
        for(let attempt=0;attempt<3;attempt++){
          await pause(600);const after=dump();
          // Require a non-clickable heading/anchor, not just the same nav button.
          if(after.some(n=>n.package==='com.zing.zalo'&&n.clickable!=='true'&&n.text===anchor)) {status='pass';detail='rendered';break;}
          if(!after.length){status='blocked';detail='accessibility';break;}
        }
      }else detail='accessibility';
    } else detail='navigation';
  }
  console.log(`${id}: ${status} (${detail})`);
  checks.push({id,status,reason:detail,duration_ms:Math.min(300000,Date.now()-started)});
}
const build=process.argv[2]??'Zalo Testing (version chưa nhập)';
writeFileSync(resolve(root,'qa-android-report.json'),JSON.stringify({format:'qa-android-v1',build:build.slice(0,120),checks},null,2)+'\n');
console.log('Report: qa-android-report.json (chỉ smoke điều hướng, không xác nhận API/SDK, không nhập số điện thoại).');
process.exitCode=checks.some(c=>c.status!=='pass')?1:0;
