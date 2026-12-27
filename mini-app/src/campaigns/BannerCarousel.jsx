import { useRef, useState } from 'react';
import { Icon } from '../icons';
import { bannerText } from './banner-text.mjs';
import { useCampaignImage } from './useCampaignImage';

function BannerPhoto({ source, imageRef, fallback, position, active }) {
  const [failed,setFailed]=useState(null);
  const remote=useCampaignImage(null,imageRef,active);
  const candidate=source??remote;
  const src=candidate && candidate!==failed ? candidate : fallback;
  return src ? <img src={src} alt="" loading={active?'eager':'lazy'} decoding="async" style={{objectPosition:position}} onError={candidate && candidate!==failed ? ()=>setFailed(candidate) : undefined}/> : null;
}

// One renderer for both the original three slides and Admin campaign banners.
export function BannerCarousel({ items }) {
  const track=useRef(null);
  const [active,setActive]=useState(0);
  const count=items.length;
  const selected=Math.min(active,Math.max(0,count-1));
  function select(index){
    if(!track.current||!count)return;
    const next=(index+count)%count;
    track.current.scrollTo({left:track.current.clientWidth*next});
  }
  if(!count)return null;
  return <section className="community-banners" aria-labelledby="banners-title">
    <div className="section-heading"><h2 id="banners-title">Sự kiện nổi bật</h2>{count>1&&<div className="banner-arrows">
      <button type="button" aria-label="Banner trước" onClick={()=>select(selected-1)}><Icon name="chevron"/></button>
      <button type="button" aria-label="Banner tiếp theo" onClick={()=>select(selected+1)}><Icon name="chevron"/></button>
    </div>}</div>
    <div className="banner-frame"><div className="banner-track" ref={track} onScroll={event=>{const {scrollLeft,clientWidth}=event.currentTarget;if(clientWidth)setActive(Math.max(0,Math.min(count-1,Math.round(scrollLeft/clientWidth))));}}>
      {items.map((item,index)=>{
        const Card=item.onClick?'button':'article';
        const description=bannerText(item.description,'body');
        return <Card className="banner-card" key={item.key} {...(item.onClick?{type:'button',onClick:item.onClick}:{})}>
          <BannerPhoto source={item.source} imageRef={item.imageRef} fallback={item.fallback} position={item.position} active={index===selected||index===selected+1}/>
          <span className="banner-accent" aria-hidden="true"/>
          <span className="banner-copy">
            <span className="banner-badge"><span><Icon name={item.icon}/></span><span className="banner-badge-label">{bannerText(item.badge,'badge')}</span></span>
            <strong>{bannerText(item.heading,'title')}</strong>
            {description&&<span className="banner-description">{description}</span>}
            {item.onClick&&<span className="banner-link">Xem chi tiết <Icon name="arrow"/></span>}
          </span>
        </Card>;
      })}
    </div></div>
    {count>1&&<div className="banner-pagination" aria-label="Chọn banner">{items.map((item,index)=><button type="button" key={item.key} aria-label={'Xem banner '+item.heading} aria-current={index===selected?'true':undefined} onClick={()=>select(index)}/>)}</div>}
  </section>;
}
