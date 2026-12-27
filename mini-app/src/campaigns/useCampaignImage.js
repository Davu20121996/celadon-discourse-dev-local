import { useEffect,useState } from 'react';
import { campaignRequest } from '../miniapp-api';

export const safeCampaignImage = src => typeof src==='string' && /^data:image\/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$/.test(src)?src:null;

// A private image is fetched only for a visible/nearby campaign. Use the
// local artwork until it arrives; no large base64 list blocks the home layout.
export function useCampaignImage(inline,imageRef,enabled=true){
  const [loaded,setLoaded]=useState(null);
  const id=/^[1-9]\d{0,18}$/.test(String(imageRef??''))?String(imageRef):null;
  const source=safeCampaignImage(inline);
  const current=loaded?.id===id?loaded?.src:null;
  useEffect(()=>{
    if(!enabled||source||!id||current)return;
    const controller=new AbortController();
    const timeout=setTimeout(()=>controller.abort(),10000);
    campaignRequest('images/'+id,{signal:controller.signal}).then(result=>{
      if(!controller.signal.aborted)setLoaded({id,src:safeCampaignImage(result.data?.image)});
    }).catch(()=>{}).finally(()=>clearTimeout(timeout));
    return()=>{clearTimeout(timeout);controller.abort();};
  },[enabled,source,id,current]);
  return source??current??null;
}
