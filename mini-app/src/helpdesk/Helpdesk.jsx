import { useState, useRef, useEffect } from 'react';
import { helpdeskRequest } from '../miniapp-api';
import { useCrmResource, useCrmAction } from '../minicrm/hooks';
import { TicketProgress } from '../TicketProgress';
import { Icon } from '../icons';
import { CardServiceRequest, CardActionRequest } from '../minicrm/MiniCrm';
import { cardServiceRoute } from '../minicrm/client.mjs';
import { ROLE_LABELS, TICKET_PROGRESS_LABELS } from '../../../backend/resources/MiniCrm/js/format.js';
import { ticketCategories, ticketApartmentValue, withTicketApartment, ticketServiceSlots, ticketCatalogForms, canRequestService } from './catalog.mjs';
import './helpdesk.css';

const status = {1:'Mới',2:'Đang xử lý',3:'Đã lên kế hoạch',4:'Đang chờ',5:'Đã giải quyết',6:'Đã đóng'};
const sync = {queued:'Đã lưu · Chờ tiếp nhận',working:'Đang gửi',uncertain:'Chờ kiểm tra yêu cầu',checking:'Chờ xác nhận',blocked:'BQL cần kiểm tra quyền liên kết'};
const kinds = {incident:'Báo sự cố', request:'Yêu cầu dịch vụ',card_request:'Cấp thẻ',card_lost:'Báo mất thẻ'};
const categoryIcons={apartment:'home',parking:'parking',resident_card:'residentCard',car_card:'carCard'};
const urgencies = ['','Rất thấp','Thấp','Bình thường','Cao','Rất cao'];
function key() {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6]&15)|64; bytes[8] = (bytes[8]&63)|128;
  const hex = Array.from(bytes,v=>v.toString(16).padStart(2,'0')).join('');
  return [hex.slice(0,8),hex.slice(8,12),hex.slice(12,16),hex.slice(16,20),hex.slice(20)].join('-');
}
function date(value) {
  if (!value) return '';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? value : d.toLocaleString('vi-VN',{timeZone:'Asia/Ho_Chi_Minh'});
}
const completionLabel = t => t.progress==='rejected' ? undefined : Number(t.status)===5 ? 'Chờ xác nhận hoàn thành' : Number(t.status)===6 ? 'Đã đóng' : undefined;
const label = t => t.sync_state === 'synced' || t.is_demo ? completionLabel(t) || TICKET_PROGRESS_LABELS[t.progress] || status[t.status] || 'Chưa rõ trạng thái' : sync[t.sync_state] || 'Chờ đồng bộ';
function ResidentRoles({roles}) {
  if (!Array.isArray(roles) || !roles.length) return null;
  return <span className="hd-role-tags" aria-label="Phân loại cư dân">{roles.map(role=><span className="hd-tag" key={role}>{ROLE_LABELS[role]??role}</span>)}</span>;
}
function State({resource,children}) {
  if (resource.loading) return <section className="surface flow-card" role="status">Đang tải dữ liệu…</section>;
  if (resource.error) return <section className="surface flow-card" role="alert"><p>{resource.error}</p><button className="secondary-button" onClick={resource.reload}>Thử lại</button></section>;
  return children;
}
function Catalog({navigate,refreshSummary,apartmentId}) {
  const resource = useCrmResource('catalog',true,helpdeskRequest);
  const [form,setForm] = useState({category_id:'',urgency:'3',impact:'3',apartment_id:null,asset_target:'',title:'',description:''});
  const [notice,setNotice] = useState('');
  const [kind,setKind] = useState('');
  const attempt = useRef(null);
  const action = useCrmAction(helpdeskRequest);
  const catalog = resource.payload?.data;
  const canCreate = catalog?.can_create_ticket === true;
  const apartmentValue=ticketApartmentValue(catalog?.apartments,apartmentId,form.apartment_id);
  const selectedApartment=catalog?.apartments?.find(a=>String(a.id)===apartmentValue);
  const allAssetTargets=selectedApartment?.assets??[];
  const apartmentAvailable = apartmentValue==='common' || !!selectedApartment;
  const roles=apartmentValue==='common' ? catalog?.resident_roles : (selectedApartment?.role?[selectedApartment.role]:[]);
  const forms=ticketCatalogForms(catalog,selectedApartment);
  const type = forms.some(f=>f.id===kind)?catalog?.types?.find(t=>t.id===kind):null;
  const categories = ticketCategories(type);
  const slots=ticketServiceSlots(catalog,selectedApartment).filter(slot=>slot.kind===type?.id);
  const cardManager=selectedApartment&&canRequestService(catalog,selectedApartment)&&['owner','co_owner','tenant_representative'].includes(selectedApartment.role);
  // Ordinary residents keep their existing right to request a card for themselves; this is not access to the full service catalog.
  const selfCardService=selectedApartment?.role==='resident';
  const cardServices=cardManager||selfCardService;
  const categoryValue = form.category_id;
  const selectedSlot=slots.find(slot=>slot.kind===type?.id&&slot.id===categoryValue);
  const category=categories.find(c=>String(c.id)===categoryValue);
  const requiredAssetKind=category?.asset_kind??null;
  const assetTargets=requiredAssetKind?allAssetTargets.filter(a=>a.kind===requiredAssetKind):allAssetTargets;
  const selectedAsset=assetTargets.find(a=>`${a.kind}:${a.id}`===form.asset_target);
  const canSubmit = canCreate && !!selectedSlot && apartmentAvailable && (!requiredAssetKind||!!selectedApartment);
  function change(k,v) {
    if(k!=='apartment_id'){setForm(f=>({...f,[k]:v}));return;}
    const nextApartment=catalog.apartments.find(a=>String(a.id)===v);
    const allowed=ticketCatalogForms(catalog,nextApartment).some(item=>item.id===kind);
    if(!allowed)setKind('');
    const keep=allowed&&selectedSlot&&ticketServiceSlots(catalog,nextApartment).some(slot=>slot.key===selectedSlot.key)&&!(v==='common'&&selectedSlot.assetKind);
    setForm(f=>({...f,apartment_id:v,asset_target:'',...(keep?{}:{category_id:'',title:f.title===selectedSlot?.label.slice(0,140)?'':f.title})}));
  }
  function selectForm(nextKind) {
    if(nextKind===kind)return;
    setKind(nextKind);
    setForm(f=>({...f,category_id:'',asset_target:'',title:f.title===selectedSlot?.label.slice(0,140)?'':f.title}));
    action.clearError();
  }
  function selectSlot(slot) {
    setKind(slot.kind);
    setForm(f=>({...f,category_id:slot.id,asset_target:'',title:!f.title||f.title===selectedSlot?.label.slice(0,140)?slot.label.slice(0,140):f.title,...(slot.assetKind&&apartmentValue==='common'?{apartment_id:null}:{})}));
    action.clearError();
  }
  function submit(e) {
    e.preventDefault();
    if (!canSubmit || action.busy) return;
    if (!attempt.current) attempt.current = key();
    setNotice('');
    setKind(type.id);
    setForm(f=>({...f,apartment_id:apartmentValue,category_id:categoryValue}));
    action.run('tickets','POST',{...form,asset_kind:selectedAsset?.kind??null,asset_local_id:selectedAsset?.id??null,category_id:Number(categoryValue),urgency:Number(form.urgency),impact:Number(form.impact),apartment_id:selectedApartment ? Number(selectedApartment.id) : null,kind:type.id,request_key:attempt.current},t=>{
      refreshSummary();
      if(t.sync_state==='queued') { setNotice('Yêu cầu đã được lưu. Bạn có thể gửi lại chính yêu cầu này nếu cần.'); }
      navigate('requests/'+t.id);
    });
  }
  return <div className="hd">
    <State resource={resource}>
      {catalog && !canCreate && <section className="surface flow-card hd-card">
        <h2>Yêu cầu dịch vụ</h2>
        <p>Bạn cần có liên kết căn hộ đang hiệu lực để tạo ticket hỗ trợ.</p>
        <button className="secondary-button" onClick={()=>navigate(withTicketApartment('requests',apartmentId))}>Yêu cầu của tôi</button>
      </section>}
      {catalog && canCreate && <section className="surface flow-card hd-card">
        {catalog.demo_enabled&&<p className="hd-demo-notice" role="status">Yêu cầu thử nghiệm · Không chuyển đến BQL.</p>}
        <form className="hd-form" onSubmit={submit}>
          <fieldset disabled={!!attempt.current || action.busy}>
          <label>Vị trí<select required value={apartmentValue} onChange={e=>change('apartment_id',e.target.value)}><option value="" disabled>Chọn căn hộ hoặc khu vực chung</option>{apartmentValue&&!apartmentAvailable&&<option value={apartmentValue} disabled>Căn hộ không còn khả dụng</option>}{catalog.apartments.map(a=><option key={a.id} value={String(a.id)}>Căn hộ {a.code}</option>)}<option value="common">Khu vực chung</option></select>{selectedApartment&&form.apartment_id===null&&<small className="hd-auto-location">Đã tự nhận diện căn hộ {selectedApartment.code}</small>}</label>
          <div className="hd-categories" role="group" aria-labelledby="hd-category-title">
            <h2 id="hd-category-title">Chọn yêu cầu</h2>
            <div className="hd-service-list">{forms.map(item=><button key={item.id} type="button" className={'hd-category-slot hd-catalog-form'+(kind===item.id?' selected':'')} aria-pressed={kind===item.id} onClick={()=>selectForm(item.id)}><span className="hd-category-icon"><Icon name="serviceRequest"/></span><span><strong>{item.label}</strong><small>{item.description}</small></span>{kind===item.id&&<span className="hd-category-check"><Icon name="check"/></span>}</button>)}</div>
            {type&&<div><h3 className="hd-service-heading">Danh mục · {kinds[type.id]}</h3><div className="hd-service-list">{slots.map(slot=><button key={slot.key} type="button" className={'hd-category-slot'+(selectedSlot?.key===slot.key?' selected':'')} aria-pressed={selectedSlot?.key===slot.key} onClick={()=>selectSlot(slot)}><span className="hd-category-icon"><Icon name={categoryIcons[slot.assetKind]??'serviceRequest'}/></span><strong>{slot.label}</strong>{selectedSlot?.key===slot.key&&<span className="hd-category-check"><Icon name="check"/></span>}</button>)}</div></div>}
            {cardServices&&(selfCardService||type?.id==='request')&&<div><h3 className="hd-service-heading">{selfCardService?'Cấp thẻ cho bản thân':'Cấp thẻ mới'}</h3><div className="hd-service-list">{[['resident','residentCard','Cấp thẻ cư dân'],['car','carCard','Cấp thẻ ô tô']].map(([type,icon,label])=><button key={type} type="button" className="hd-category-slot" onClick={()=>navigate(cardServiceRoute(selectedApartment.id,type))}><span className="hd-category-icon"><Icon name={icon}/></span><strong>{label}</strong></button>)}</div></div>}
          </div>
          {(!forms.length||(type&&!slots.length))&&!cardServices&&<div className="hd-error" role="alert"><p>Chưa có dịch vụ được cấp quyền. Vui lòng liên hệ BQL.</p><button type="button" className="secondary-button" onClick={resource.reload}>Làm mới dịch vụ</button></div>}
          {selectedSlot&&<>
          <div className="hd-field-pair">
            <label>Mức độ khẩn<select value={form.urgency} onChange={e=>change('urgency',e.target.value)}>{catalog.urgencies.map(u=><option key={u} value={u}>{urgencies[u]}</option>)}</select></label>
            <label>Mức độ ảnh hưởng<select value={form.impact} onChange={e=>change('impact',e.target.value)}>{(catalog.impacts??[1,2,3,4,5]).map(u=><option key={u} value={u}>{urgencies[u]}</option>)}</select></label>
          </div>
          {selectedApartment&&requiredAssetKind==='apartment'&&<div className="hd-field-summary"><small>Tài sản liên quan</small><strong>Căn hộ {selectedApartment.code}</strong></div>}
          {selectedApartment&&requiredAssetKind!=='apartment'&&(assetTargets.length>0?<label>Tài sản liên quan (không bắt buộc)<select value={selectedAsset?form.asset_target:''} onChange={e=>change('asset_target',e.target.value)}><option value="">Không chọn / chưa xác định</option>{[['parking','Ô xe ô tô'],['resident_card','Thẻ cư dân'],['car_card','Thẻ xe ô tô']].filter(([kind])=>assetTargets.some(a=>a.kind===kind)).map(([kind,label])=><optgroup key={kind} label={label}>{assetTargets.filter(a=>a.kind===kind).map(a=><option key={`${a.kind}:${a.id}`} value={`${a.kind}:${a.id}`}>{a.label} {a.code}</option>)}</optgroup>)}</select><small>Có thể gửi yêu cầu ngay cả khi chưa biết mã tài sản.</small></label>:requiredAssetKind&&<p className="hd-auto-location">Chưa có tài sản phù hợp được gắn với căn hộ. Bạn vẫn có thể gửi yêu cầu.</p>)}
          {!!roles?.length&&<div className="hd-role-summary"><small>Phân loại cư dân (tự động)</small><ResidentRoles roles={roles}/></div>}
          <label>Tiêu đề<input required maxLength={140} value={form.title} onChange={e=>change('title',e.target.value)} /></label>
          <label>Mô tả<textarea required maxLength={5000} rows={5} value={form.description} onChange={e=>change('description',e.target.value)} /></label>
          <details className="hd-automatic-fields">
            <summary>Thông tin xử lý tự động</summary>
            <dl>
              <dt>Ngày mở</dt><dd>Khi gửi yêu cầu</dd>
              <dt>Trạng thái</dt><dd>Chờ tiếp nhận</dd>
              <dt>Nguồn yêu cầu</dt><dd>Mini App</dd>
              <dt>Độ ưu tiên</dt><dd>Hệ thống tính</dd>
              <dt>Vị trí</dt><dd>{selectedApartment?.tower??(selectedApartment?'Căn hộ '+selectedApartment.code:'Khu vực chung')}</dd>
              <dt>Người gửi</dt><dd>{catalog.requester_name||'Tài khoản của bạn'}</dd>
              <dt>Người theo dõi</dt><dd>BQL quản lý</dd>
              <dt>Người phụ trách</dt><dd>BQL phân công</dd>
              <dt>Thời gian xử lý</dt><dd>BQL cập nhật</dd>
              <dt>Mã tham chiếu</dt><dd>Tự tạo khi gửi</dd>
            </dl>
          </details>
          </>}
          </fieldset>
          {(notice||action.error)&&<p className="hd-error" role="alert">{notice||action.error}</p>}
          {selectedSlot&&<button className="hd-primary" type="submit" disabled={action.busy||!canSubmit}>{action.busy?'Đang gửi…':attempt.current?'Gửi lại yêu cầu này':'Gửi yêu cầu'}</button>}
        </form>
      </section>}
    </State>
  </div>;
}
const feedStages = [['all','Tất cả'],['submitted','Chờ tiếp nhận'],['received','Tiếp nhận'],['processing','Đang xử lý'],['done','Hoàn thành'],['rejected','Từ chối'],['unknown','Chưa rõ']];
const slaLabels={met:'SLA đúng hạn',breached:'SLA quá hạn',on_track:'SLA trong hạn',unknown:'Chưa có SLA'};
function SlaTag({value}) {return <span className={'hd-tag hd-sla-'+(value||'unknown')}>{slaLabels[value]??slaLabels.unknown}</span>;}
function Tickets({navigate,apartmentId,refreshSummary}) {
  const [page,setPage]=useState(1);
  const [filter,setFilter]=useState('all');
  const [apartment,setApartment]=useState(apartmentId??'');
  const [confirmClose,setConfirmClose]=useState(null);
  const [notice,setNotice]=useState('');
  const closeAction=useCrmAction(helpdeskRequest);
  const resource=useCrmResource('request-feed?'+new URLSearchParams({page:String(page),status:filter,...(apartment?{apartment_id:apartment}:{})}),true,helpdeskRequest);
  const meta=resource.payload?.meta;
  const counts=meta?.counts??{};
  const total=Object.values(counts).reduce((sum,n)=>sum+Number(n),0);
  const sla=meta?.sla??{};
  const measured=Number(sla.met??0)+Number(sla.breached??0)+Number(sla.on_track??0);
  const ratio=measured?Math.round(100*(Number(sla.met??0)+Number(sla.on_track??0))/measured):null;
  function chooseApartment(id){setApartment(id);setPage(1);setFilter('all');setConfirmClose(null);closeAction.clearError();}
  function complete(t){
    setNotice('');
    closeAction.run('tickets/'+t.id+'/close','POST',{},()=>{setConfirmClose(null);setNotice('Đã hoàn thành ticket'+(t.ticket_number?' #'+t.ticket_number:'')+'.');resource.reload();refreshSummary();});
  }
  return <div className="hd hd-feed">
    <State resource={resource}>
      <div className="hd-heading hd-feed-heading"><h2>Yêu cầu của tôi</h2>{meta?.can_create&&<button className="hd-primary" onClick={()=>navigate(withTicketApartment('service-requests?new=1',apartment))}>+ Tạo yêu cầu</button>}</div>
      <nav className="hd-apartment-tabs" aria-label="Lọc căn hộ">{[{id:'',code:'Tất cả'},...(meta?.apartments??[])].map(a=><button type="button" key={a.id} aria-pressed={String(a.id)===apartment} onClick={()=>chooseApartment(String(a.id))}>{a.code}</button>)}</nav>
      <div className="hd-chart" aria-label="Tỷ lệ trạng thái">{feedStages.slice(1).map(([id,name])=>Number(counts[id])>0&&<span key={id} className={'hd-stage-'+id} style={{flex:Number(counts[id])}} title={name+': '+counts[id]}/>)}</div>
      <nav className="hd-status-tabs" aria-label="Lọc trạng thái">{feedStages.filter(([id])=>id!=='unknown'||Number(counts[id])>0).map(([id,name])=><button key={id} className={'hd-stage-tab hd-stage-'+id} aria-pressed={filter===id} onClick={()=>{setFilter(id);setPage(1);}}>{name} ({id==='all'?total:counts[id]??0})</button>)}</nav>
      <div className="hd-sla-summary"><div className="hd-heading"><strong>SLA</strong><small>{ratio===null?'Chưa có dữ liệu SLA':ratio+'% trong hạn / đúng hạn'}</small></div><div className="hd-chart" aria-label="Tỷ lệ SLA">{['met','on_track','breached','unknown'].map(k=>Number(sla[k])>0&&<span key={k} className={'hd-sla-'+k} style={{flex:Number(sla[k])}} title={slaLabels[k]+': '+sla[k]}/>)}</div><div className="hd-sla-legend">{['met','on_track','breached','unknown'].map(k=><small key={k}><i className={'hd-sla-'+k}/>{slaLabels[k]} ({sla[k]??0})</small>)}</div></div>
      {notice&&<p className="hd-complete-notice" role="status">{notice}</p>}
      <div className="hd-list hd-feed-list">{!resource.payload?.data?.length&&<p>Không có yêu cầu phù hợp.</p>}{(resource.payload?.data??[]).map(t=><article className="hd-ticket-row" key={t.source+':'+t.id}><button type="button" className="hd-ticket" onClick={()=>navigate(t.source==='business'?'requests/business/'+t.id:'requests/'+t.id)}>
        <span className="hd-heading"><small>{t.ticket_number?'#'+t.ticket_number:'Chờ tiếp nhận'} · {date(t.created_at)}</small><span className="hd-tag">{feedStages.find(([id])=>id===t.progress)?.[1]??'Chưa rõ'}</span></span>
        <strong>{t.title}</strong><span className="hd-role-tags"><span className="hd-tag">{kinds[t.kind]??'Yêu cầu dịch vụ'}</span>{t.category_label&&<span className="hd-tag">{t.category_label}</span>}<span className="hd-tag">{t.apartment_code??'Khu vực chung'}</span><SlaTag value={t.sla}/></span>
      </button>{t.source==='helpdesk'&&t.can_close&&<div className="hd-ticket-complete">{confirmClose===t.id?<><p>Bạn xác nhận yêu cầu đã được xử lý xong? Yêu cầu sẽ được đóng.</p><div className="hd-heading"><button type="button" className="secondary-button" disabled={closeAction.busy} onClick={()=>{setConfirmClose(null);closeAction.clearError();}}>Hủy</button><button type="button" className="hd-complete-button" disabled={closeAction.busy} onClick={()=>complete(t)}>{closeAction.busy?'Đang xác nhận…':'Xác nhận'}</button></div>{closeAction.error&&<p role="alert" className="hd-error">{closeAction.error}</p>}</>:<button type="button" className="hd-complete-button" disabled={closeAction.busy} onClick={()=>{setConfirmClose(t.id);closeAction.clearError();setNotice('');}}><Icon name="check"/> Hoàn thành</button>}</div>}</article>)}</div>
      {meta?.last_page>1&&<div className="hd-heading"><button className="secondary-button" disabled={page<=1} onClick={()=>setPage(p=>p-1)}>Trước</button><span>{page}/{meta.last_page}</span><button className="secondary-button" disabled={page>=meta.last_page} onClick={()=>setPage(p=>p+1)}>Sau</button></div>}
      <button className="secondary-button" onClick={resource.reload}>Làm mới</button>
    </State>
  </div>;
}
function BusinessDetail({id,refreshSummary}) {
  const resource=useCrmResource('business-requests/'+id,true,helpdeskRequest);
  const action=useCrmAction(helpdeskRequest);
  const closeAction=useCrmAction();
  const [confirmClose,setConfirmClose]=useState(false);
  const [body,setBody]=useState('');
  const [notice,setNotice]=useState('');
  const attempt=useRef(null);
  const t=resource.payload?.data;
  return <div className="hd hd-feed"><State resource={resource}>{t&&<>
    <div className="hd-heading"><small>{t.ticket_number?'#'+t.ticket_number:'Chờ tiếp nhận'}</small><SlaTag value={t.sla}/></div>
    <h2>{t.title}</h2><span className="hd-role-tags"><span className="hd-tag">{t.apartment_code??'Khu vực chung'}</span><span className="hd-tag">Yêu cầu dịch vụ</span></span>
    <TicketProgress stage={t.progress}/><small>{date(t.created_at)}</small>{t.description&&<p className="hd-description">{t.description}</p>}
    {t.resident_closed_at&&<span className="hd-tag">Đã đóng ticket</span>}
    {t.can_close&&<>{confirmClose?<div className="hd-heading"><button className="secondary-button" onClick={()=>setConfirmClose(false)}>Hủy</button><button className="hd-primary" disabled={closeAction.busy} onClick={()=>closeAction.run('my-service-requests/'+id+'/close','POST',{},()=>{setConfirmClose(false);resource.reload();refreshSummary();})}>Đồng ý đóng ticket</button></div>:<button className="secondary-button" onClick={()=>setConfirmClose(true)}>Xác nhận hoàn thành</button>}</>}
    {closeAction.error&&<p role="alert">{closeAction.error}</p>}
    {!t.live&&<p role="status">Chưa tải được trao đổi. Vui lòng làm mới.</p>}
    <h3>Trao đổi</h3>{t.timeline?.length?t.timeline.map(f=><article className="hd-message" key={f.id}><small>{date(f.created_at)}</small><p>{f.body}</p></article>):<p>Chưa có phản hồi công khai.</p>}
    {t.can_reply&&<form className="hd-form" onSubmit={e=>{e.preventDefault();if(!attempt.current)attempt.current=key();action.run('business-requests/'+id+'/replies','POST',{request_key:attempt.current,body},r=>{setNotice(r.sync_state==='synced'?'Đã gửi phản hồi.':r.sync_state==='failed'?'Chưa gửi được phản hồi. Vui lòng kiểm tra rồi gửi lại.':'Đang chờ kiểm tra phản hồi, không gửi trùng.');attempt.current=null;setBody('');resource.reload();refreshSummary();});}}><label>Phản hồi<textarea required maxLength={4000} rows={4} value={body} disabled={action.busy||!!attempt.current} onChange={e=>setBody(e.target.value)}/></label><button className="hd-primary" disabled={action.busy}>Gửi phản hồi</button></form>}
    {(notice||action.error)&&<p role="status">{notice||action.error}</p>}<button className="secondary-button" onClick={resource.reload}>Làm mới</button>
  </>}</State></div>;
}
function Detail({id,refreshSummary}) {
  const resource = useCrmResource('tickets/'+id,true,helpdeskRequest);
  const action = useCrmAction(helpdeskRequest);
  const [body,setBody] = useState('');
  const [notice,setNotice] = useState('');
  const [confirmClose,setConfirmClose] = useState(false);
  const attempt = useRef(null);
  const t = resource.payload?.data;
  function close() {
    setNotice('');
    action.run('tickets/'+id+'/close','POST',{},()=>{
      setConfirmClose(false);setNotice('Đã xác nhận hoàn thành và đóng ticket.');resource.reload();refreshSummary();
    });
  }
  function send(e) {
    e.preventDefault();
    if(!attempt.current) attempt.current=key();
    action.run('tickets/'+id+'/replies','POST',{request_key:attempt.current,body},result=>{
      if(result.sync_state==='queued') {setNotice('Chưa gửi được phản hồi. Có thể gửi lại chính nội dung này.'); return;}
      setNotice(['synced','demo'].includes(result.sync_state)?'Đã gửi phản hồi.':'Phản hồi đang chờ đối chiếu, không gửi lại.');
      attempt.current=null;setBody('');resource.reload();refreshSummary();
    });
  }
  return <div className="hd"><State resource={resource}>{t&&<>
    <section className="surface flow-card hd-card">
      <div className="hd-heading"><small>{t.is_demo?t.demo_number:t.ticket_number?'Yêu cầu #'+t.ticket_number:'Chờ tiếp nhận'}</small><span className="hd-tag">{label(t)}</span></div>
      {t.is_demo&&<p className="hd-demo-notice" role="status">Yêu cầu thử nghiệm · Không chuyển đến BQL.</p>}
      <h2>{t.title}</h2><small>{kinds[t.kind]} · {t.location}</small>
      <dl className="hd-ticket-fields"><dt>Mức độ khẩn</dt><dd>{urgencies[t.urgency]??'Chưa xác định'}</dd>{t.impact!=null&&<><dt>Mức độ ảnh hưởng</dt><dd>{urgencies[t.impact]}</dd></>}{t.priority>0&&<><dt>Độ ưu tiên</dt><dd>{urgencies[t.priority]}</dd></>}{t.tower&&<><dt>Vị trí</dt><dd>{t.tower}</dd></>}</dl>
      <ResidentRoles roles={t.resident_roles}/><SlaTag value={t.sla}/>
      {t.category_label&&<small>Danh mục: {t.category_label}</small>}
      <TicketProgress stage={t.progress} statusLabel={completionLabel(t)}/>
      {t.checked_at&&<small>Cập nhật lúc: {date(t.checked_at)}</small>}
      <p className="hd-description">{t.description}</p><small>Ngày gửi: {date(t.created_at)}</small>
      {!t.live&&<p role="status">Chưa thể tải thông tin mới nhất. Vui lòng làm mới hoặc liên hệ BQL. Không cần tạo lại yêu cầu.</p>}
      {t.can_retry&&<><p role="status">Yêu cầu đã được lưu và đang chờ tiếp nhận.</p><button className="hd-primary" disabled={action.busy} onClick={()=>action.run('tickets/'+id+'/retry','POST',{},()=>{resource.reload();refreshSummary();})}>Gửi lại yêu cầu đã lưu</button></>}
      {t.live&&t.can_close&&<div className="hd-confirm-close">
        <strong>{t.progress==='processing'?'Yêu cầu đã được giải quyết?':'BQL đã xử lý xong yêu cầu'}</strong>
        <p>{confirmClose?'Bạn xác nhận yêu cầu đã được giải quyết? Sau khi đóng ticket, bạn sẽ không thể gửi thêm phản hồi.':'Vui lòng kiểm tra kết quả xử lý trước khi xác nhận hoàn thành.'}</p>
        {confirmClose?<><button className="hd-complete-button" disabled={action.busy} onClick={close}>{action.busy?'Đang xác nhận…':'Đồng ý đóng ticket'}</button><button className="secondary-button" disabled={action.busy} onClick={()=>{setConfirmClose(false);action.clearError();}}>Quay lại</button></>:<button className="hd-complete-button" disabled={action.busy} onClick={()=>{action.clearError();setConfirmClose(true);}}><Icon name="check"/> Hoàn thành</button>}
      </div>}
      {action.error&&<p className="hd-error" role="alert">{action.error}</p>}
      <button className="secondary-button" disabled={action.busy} onClick={()=>{setConfirmClose(false);action.clearError();resource.reload();refreshSummary();}}>Làm mới</button>
    </section>
    <section className="surface flow-card hd-card"><h2>Trao đổi công khai</h2>
      {t.timeline?.length ? t.timeline.map(f=><article className="hd-message" key={f.id}><small>{f.author_role?(f.author_role==='staff'?'BQL · ':'Cư dân · '):''}{date(f.created_at)}</small><p>{f.body}</p></article>):<p>Chưa có phản hồi công khai.</p>}
      {t.pending_replies?.map(p=><div key={p.id} className="hd-error">Phản hồi: {sync[p.sync_state]||p.sync_state}{p.sync_state==='queued'&&t.can_reply&&<button className="secondary-button" disabled={action.busy} onClick={()=>action.run('tickets/'+id+'/replies/'+p.id+'/retry','POST',{},resource.reload)}>Gửi lại</button>}</div>)}
      {(notice||action.error)&&<p role="status">{notice||action.error}</p>}
      {t.can_reply&&<form className="hd-form" onSubmit={send}><label>Phản hồi<textarea required maxLength={4000} rows={4} value={body} disabled={!!attempt.current||action.busy} onChange={e=>setBody(e.target.value)}/></label><button className="hd-primary" disabled={action.busy}>{action.busy?'Đang gửi…':attempt.current?'Gửi lại phản hồi':'Gửi phản hồi'}</button></form>}
    </section>
  </>}</State></div>;
}
export function HelpdeskPage({page,ticket,businessTicket,createNew,apartmentId,cardType,cardAction,cardId,navigate,session,refreshSummary}) {
  // Zalo may resume the WebView under another account. Discard drafts and
  // cancel UI waits on backgrounding; server idempotency remains in force.
  const [epoch,setEpoch] = useState(0);
  useEffect(()=>{
    const changed=()=>{if(document.visibilityState==='hidden') setEpoch(x=>x+1);};
    document.addEventListener('visibilitychange',changed);
    return ()=>document.removeEventListener('visibilitychange',changed);
  },[]);
  if(['preview','loading'].includes(session.status)) return <section className="surface flow-card"><h2>Yêu cầu hỗ trợ</h2><p>{session.status==='loading'?'Đang xác thực Zalo…':'Vui lòng mở Mini App trong Zalo và xác thực tài khoản.'}</p></section>;
  if(businessTicket) return <BusinessDetail key={epoch} id={businessTicket} refreshSummary={refreshSummary}/>;
  if(ticket) return <Detail key={epoch} id={ticket} refreshSummary={refreshSummary}/>;
  if(page==='service-requests'&&createNew&&['lost','replacement'].includes(cardAction))return <CardActionRequest key={epoch+':'+apartmentId+':'+cardId+':'+cardAction} id={apartmentId} cardId={cardId} kind={cardAction} navigate={navigate} refreshSummary={refreshSummary}/>;
  if(page==='service-requests'&&createNew&&['resident','car','all'].includes(cardType))return <CardServiceRequest key={epoch+':'+apartmentId+':'+cardType} id={apartmentId} type={cardType} navigate={navigate} refreshSummary={refreshSummary}/>;
  return page==='service-requests'&&createNew?<Catalog key={epoch} apartmentId={apartmentId} navigate={navigate} refreshSummary={refreshSummary}/>:<Tickets key={epoch} navigate={navigate} apartmentId={apartmentId} refreshSummary={refreshSummary}/>;
}
