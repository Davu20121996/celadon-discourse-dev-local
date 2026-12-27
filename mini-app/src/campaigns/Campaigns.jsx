import { useEffect,useRef,useState } from 'react';
import { campaignRequest } from '../miniapp-api';
import { BannerCarousel } from './BannerCarousel';
import { Icon } from '../icons';
import { safeCampaignImage,useCampaignImage } from './useCampaignImage';
import bannerFallback from '../../../backend/public/diamond-residences.webp';
import './campaigns.css';

function uuid(){
  const b=crypto.getRandomValues(new Uint8Array(16));
  b[6]=b[6]&15|64;b[8]=b[8]&63|128;
  const h=Array.from(b,v=>v.toString(16).padStart(2,'0')).join('');
  return [h.slice(0,8),h.slice(8,12),h.slice(12,16),h.slice(16,20),h.slice(20)].join('-');
}
const destinations=['minicrm','service-requests','requests','forum','notifications'];
function target(c,navigate,onTopic){
  if(c.destination==='topic' && /^[1-9]\d{0,18}$/.test(String(c.topic_id)))onTopic(String(c.topic_id));
  else if(destinations.includes(c.destination))navigate(c.destination);
}
export function DynamicBanners({items,navigate,onTopic}){
  const cards=(items??[]).map(c=>({
    key:c.id,badge:c.badge?.trim() || 'Sự kiện cư dân',heading:c.title,description:c.body,icon:'calendar',
    source:safeCampaignImage(c.image),imageRef:c.image_ref,fallback:bannerFallback,position:'center',
    onClick:((c.destination==='topic' && /^[1-9]\d{0,18}$/.test(String(c.topic_id))) || destinations.includes(c.destination))
      ? ()=>target(c,navigate,onTopic) : null,
  }));
  return <BannerCarousel items={cards}/>;
}
export function CampaignPopup({enabled,home,navigate,onTopic}){
  const [popup,setPopup]=useState(null);
  const sessionKey=useRef(null);
  const closeRef=useRef(null);
  const dialogRef=useRef(null);
  const homeRef=useRef(home);
  homeRef.current=home;
  const loadRef=useRef(null);
  const loadedRef=useRef(false);
  useEffect(()=>{
    if(!enabled){setPopup(null);return;}
    let controller=null;
    let timeout;
    if(!sessionKey.current)sessionKey.current=uuid();
    function load(){
      if(document.visibilityState==='hidden'){
        controller?.abort();clearTimeout(timeout);setPopup(null);return;
      }
      if(!homeRef.current||loadedRef.current)return;
      loadedRef.current=true;
      controller=new AbortController();
      const current=controller;
      timeout=setTimeout(()=>current.abort(),15000);
      campaignRequest('popup/claim',{method:'POST',body:{session_key:sessionKey.current,compact:true},signal:current.signal})
        .then(p=>{if(!current.signal.aborted)setPopup(p.data?.popup??null);})
        .catch(()=>{}).finally(()=>clearTimeout(timeout));
    }
    loadRef.current=load;
    load();
    document.addEventListener('visibilitychange',load);
    return()=>{controller?.abort();clearTimeout(timeout);loadRef.current=null;document.removeEventListener('visibilitychange',load);setPopup(null);};
  },[enabled]);
  useEffect(()=>{if(home&&enabled)loadRef.current?.();},[home,enabled]);
  // Hold a late response in memory; it may display on return to Home, never over a feature or post.
  const visiblePopup=enabled&&home?popup:null;
  const photo=useCampaignImage(visiblePopup?.image,visiblePopup?.image_ref,!!visiblePopup);
  function finish(event){
    const current=popup;
    if(!current)return;
    setPopup(null);
    campaignRequest('impressions/'+current.impression_id,{method:'POST',body:{event}}).catch(()=>{});
    if(event==='clicked')target(current,navigate,onTopic);
  }
  useEffect(()=>{
    if(!visiblePopup)return;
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
  },[visiblePopup]);
  if(!visiblePopup)return null;
  return <div className="campaign-overlay"><section ref={dialogRef} className={'campaign-popup'+(photo||popup.image_ref?' campaign-has-image':'')} role="dialog" aria-modal="true" aria-labelledby="campaign-title">
    <div className="campaign-popup-brand">
      <span className="campaign-popup-wordmark" aria-hidden="true"/>
      <button ref={closeRef} className="campaign-close" type="button" aria-label="Đóng thông báo" onClick={()=>finish('dismissed')}>×</button>
    </div>
    <div className="campaign-popup-scroll">{photo&&<img className="campaign-popup-photo" src={photo} alt=""/>}
      <div className="campaign-popup-copy"><h2 id="campaign-title">{popup.title}</h2>{popup.body&&<p>{popup.body}</p>}</div>
    </div>
    <div className="campaign-popup-actions">{popup.destination&&<button type="button" className="campaign-primary" onClick={()=>finish('clicked')}>Xem chi tiết <Icon name="arrow"/></button>}
      <button type="button" className="campaign-secondary" onClick={()=>finish('dismissed')}>Đóng</button></div>
  </section></div>;
}
