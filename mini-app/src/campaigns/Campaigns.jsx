import { useEffect,useRef,useState } from 'react';
import { campaignRequest } from '../miniapp-api';
import { Icon } from '../icons';
import './campaigns.css';

function uuid(){
  const b=crypto.getRandomValues(new Uint8Array(16));
  b[6]=b[6]&15|64;b[8]=b[8]&63|128;
  const h=Array.from(b,v=>v.toString(16).padStart(2,'0')).join('');
  return [h.slice(0,8),h.slice(8,12),h.slice(12,16),h.slice(16,20),h.slice(20)].join('-');
}
const safeImage = src => typeof src==='string' && /^data:image\/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$/.test(src)?src:null;
const destinations=['minicrm','service-requests','requests','forum','notifications'];
function target(c,navigate,onTopic){
  if(c.destination==='topic' && /^[1-9]\d{0,18}$/.test(String(c.topic_id)))onTopic(String(c.topic_id));
  else if(destinations.includes(c.destination))navigate(c.destination);
}
export function DynamicBanners({items,navigate,onTopic}){
  const track=useRef(null);
  const [active,setActive]=useState(0);
  const count=items?.length??0;
  const selected=Math.min(active,Math.max(0,count-1));
  function select(index){
    if(!track.current||!count)return;
    const next=(index+count)%count;
    track.current.scrollTo({left:track.current.clientWidth*next,behavior:window.matchMedia?.('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'});
    setActive(next);
  }
  if(!items?.length)return null;
  return <section className="campaign-banners" aria-label="Sự kiện nổi bật"><div className="section-heading"><h2>Sự kiện nổi bật</h2>{count>1&&<div className="banner-arrows"><button type="button" aria-label="Banner trước" onClick={()=>select(selected-1)}><Icon name="chevron"/></button><button type="button" aria-label="Banner tiếp theo" onClick={()=>select(selected+1)}><Icon name="chevron"/></button></div>}</div><div className="campaign-track" ref={track} onScroll={e=>{const {scrollLeft,clientWidth}=e.currentTarget;if(clientWidth)setActive(Math.max(0,Math.min(count-1,Math.round(scrollLeft/clientWidth))));}}>
    {items.map(c=><article className={'campaign-banner'+(safeImage(c.image)?' campaign-has-image':'')} key={c.id}>
      {safeImage(c.image)&&<img className="campaign-banner-photo" src={safeImage(c.image)} alt="" />}
      <div className="campaign-banner-copy"><h3>{c.title}</h3>{c.body&&<p>{c.body}</p>}{c.destination&&<button type="button" className="campaign-banner-action" onClick={()=>target(c,navigate,onTopic)}>Xem chi tiết <Icon name="arrow"/></button>}</div>
    </article>)}
  </div>{count>1&&<div className="banner-pagination" aria-label="Chọn banner">{items.map((c,index)=><button type="button" key={c.id} aria-label={'Xem banner '+c.title} aria-current={index===selected?'true':undefined} onClick={()=>select(index)}/>)}</div>}</section>;
}
export function CampaignPopup({enabled,navigate,onTopic}){
  const [popup,setPopup]=useState(null);
  const sessionKey=useRef(null);
  const closeRef=useRef(null);
  const dialogRef=useRef(null);
  useEffect(()=>{
    if(!enabled){setPopup(null);return;}
    let controller=null;
    if(!sessionKey.current)sessionKey.current=uuid();
    let loaded=false;
    function load(){
      if(document.visibilityState==='hidden'){controller?.abort();setPopup(null);return;}
      if(loaded)return;
      loaded=true;
      controller=new AbortController();
      const current=controller;
      campaignRequest('popup/claim',{method:'POST',body:{session_key:sessionKey.current},signal:current.signal})
        .then(p=>{if(!current.signal.aborted)setPopup(p.data?.popup??null);})
        .catch(()=>{});
    }
    load();
    document.addEventListener('visibilitychange',load);
    return()=>{controller?.abort();document.removeEventListener('visibilitychange',load);setPopup(null);};
  },[enabled]);
  function finish(event){
    const current=popup;
    if(!current)return;
    setPopup(null);
    campaignRequest('impressions/'+current.impression_id,{method:'POST',body:{event}}).catch(()=>{});
    if(event==='clicked')target(current,navigate,onTopic);
  }
  useEffect(()=>{
    if(!popup)return;
    const previous=document.activeElement;
    closeRef.current?.focus();
    const overflow=document.body.style.overflow;
    document.body.style.overflow='hidden';
    const onKey=e=>{
      if(e.key==='Escape'){e.preventDefault();finish('dismissed');}
      if(e.key==='Tab'){
        const buttons=Array.from(dialogRef.current?.querySelectorAll('button:not([disabled])')??[]);
        if(!buttons.length)return;
        const first=buttons[0],last=buttons[buttons.length-1];
        if(e.shiftKey && (document.activeElement===first || !dialogRef.current.contains(document.activeElement))){e.preventDefault();last.focus();}
        else if(!e.shiftKey && (document.activeElement===last || !dialogRef.current.contains(document.activeElement))){e.preventDefault();first.focus();}
      }
    };
    document.addEventListener('keydown',onKey);
    return()=>{document.removeEventListener('keydown',onKey);document.body.style.overflow=overflow;previous?.focus?.();};
  },[popup]);
  if(!popup)return null;
  const photo=safeImage(popup.image);
  return <div className="campaign-overlay"><section ref={dialogRef} className={'campaign-popup'+(photo?' campaign-has-image':'')} role="dialog" aria-modal="true" aria-labelledby="campaign-title">
    <button ref={closeRef} className="campaign-close" type="button" aria-label="Đóng thông báo" onClick={()=>finish('dismissed')}>×</button>
    <div className="campaign-popup-scroll">{photo&&<img className="campaign-popup-photo" src={photo} alt=""/>}
    <div className="campaign-popup-copy"><h2 id="campaign-title">{popup.title}</h2>{popup.body&&<p>{popup.body}</p>}
      <div className="campaign-popup-actions">{popup.destination&&<button type="button" className="campaign-primary" onClick={()=>finish('clicked')}>Xem chi tiết</button>}
      <button type="button" className="campaign-secondary" onClick={()=>finish('dismissed')}>Đóng</button></div></div></div>
  </section></div>;
}
