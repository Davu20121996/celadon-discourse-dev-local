// Same-origin, read-only smoke automation. Never submit any business form.
const host=document.querySelector('#qa-auto-run');
if(host){
  const start=host.querySelector('#qa-auto-start'), stop=host.querySelector('#qa-auto-stop');
  const msg=host.querySelector('#qa-auto-message'), progress=host.querySelector('#qa-auto-progress');
  const rows=[...host.querySelectorAll('[data-auto-check]')];
  const labels={untested:'Chưa chạy',pass:'Pass',fail:'Fail',blocked:'Blocked'};
  let stopped=false;
  const delay=ms=>new Promise(resolve=>setTimeout(resolve,ms));
  function summarize(){
    const counts={untested:0,pass:0,fail:0,blocked:0};
    for(const row of rows)counts[row.dataset.status]++;
    for(const [k,n] of Object.entries(counts))document.querySelector(`[data-auto-count="${k}"]`).textContent=n;
    progress.value=rows.length-counts.untested;
    start.disabled=counts.untested===0;
  }
  function safePath(path){
    const dest=new URL(path,location.origin);
    if(dest.origin!==location.origin||!path.startsWith('/')||path.startsWith('//'))throw Error('Invalid path');
    return dest;
  }
  async function inspectUi(def,popup){
    if(!popup||popup.closed)return 'popup';
    const dest=safePath(def.path);
    try{
      // Only navigate to fixed server-defined routes; never click operational buttons.
      popup.location.href=dest.href;
      const end=Date.now()+25000;
      while(Date.now()<end){
        if(popup.closed)return 'popup';
        try{
          if(popup.location.origin!==location.origin&&popup.location.href!=='about:blank')return 'auth';
          if(popup.location.pathname==='/admin/login')return 'auth';
          const doc=popup.document;
          const content=doc.querySelector('[data-crm-content]');
          const title=doc.querySelector('[data-crm-title]')?.textContent.trim();
          if(popup.location.hash===dest.hash&&title===def.title&&content){
            if(content.querySelector('.state-block--error'))return 'ui_error';
            const container=content.querySelector(def.container);
            if(container&&!container.querySelector('[aria-busy="true"]')&&(container.matches(def.ready)||container.querySelector(def.ready)))return 'rendered';
          }
        } catch { return 'auth'; }
        await delay(250);
      }
      return 'timeout';
    }catch{return 'auth';}
  }
  async function inspectApi(def){
    try{
      const r=await fetch(safePath(def.path),{credentials:'same-origin',redirect:'error',cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout(25000)});
      if(r.status===401||r.status===403)return 'auth';
      if(!r.ok)return 'http';
      const d=await r.json().catch(()=>null);
      const ok=def.shape==='content'?typeof d?.hero?.line1==='string'&&d.slides&&typeof d.slides==='object':def.shape==='features'?typeof d?.review_category_enabled==='boolean':def.shape==='topics'?Array.isArray(d?.topics):false;
      return ok?'json':'shape';
    }catch(e){return e?.name==='TimeoutError'?'timeout':'http';}
  }
  async function save(row,body){
    const response=await fetch(safePath(row.dataset.endpoint),{method:'POST',credentials:'same-origin',redirect:'error',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':host.dataset.csrf},body:JSON.stringify(body),signal:AbortSignal.timeout(100000)});
    if(!response.ok)throw Error(`HTTP ${response.status}`);
    const result=await response.json();
    if(!['pass','fail','blocked'].includes(result.status))throw Error('Invalid result');
    row.dataset.status=result.status;
    const badge=row.querySelector('[data-result]');badge.className=`qa-tag qa-${result.status}`;badge.textContent=labels[result.status];
    row.querySelector('[data-detail]').textContent=result.detail;
    summarize();
  }
  stop.addEventListener('click',()=>{stopped=true;stop.disabled=true;msg.textContent='Sẽ dừng sau ca hiện tại.';});
  start.addEventListener('click',async()=>{
    stopped=false; start.disabled=true;stop.disabled=false;
    const pending=rows.filter(r=>r.dataset.status==='untested');
    let popup=null;
    try{if(pending.some(r=>JSON.parse(r.dataset.definition).source==='browser-ui'))popup=window.open('about:blank','_blank','popup,width=1200,height=850');}catch{}
    try{
      for(const row of pending){
        if(stopped)break;
        const def=JSON.parse(row.dataset.definition), t=performance.now();
        msg.textContent=`Đang kiểm tra: ${def.label}`;
        const code=def.source==='browser-ui'?await inspectUi(def,popup):def.source==='browser-api'?await inspectApi(def):null;
        await save(row,code?{code,duration_ms:Math.min(300000,Math.round(performance.now()-t))}:{});
        start.disabled=true;
      }
      msg.textContent=stopped?'Đã dừng; kết quả đã lưu, có thể tiếp tục.':'Đã chạy xong. Xem Fail/Blocked và đợt P0 riêng.';
    }catch(e){msg.textContent='Không lưu được kết quả; tải lại để tiếp tục. '+(String(e.message).match(/^HTTP \d+$/)?.[0]??'Kiểm tra kết nối.');}
    finally{try{popup?.close();}catch{}stop.disabled=true;summarize();}
  });
}
