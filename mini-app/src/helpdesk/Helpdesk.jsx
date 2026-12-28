import { useState, useRef, useEffect } from 'react';
import { helpdeskRequest } from '../miniapp-api';
import { useCrmResource, useCrmAction } from '../minicrm/hooks';
import { TicketProgress } from '../TicketProgress';
import { Icon } from '../icons';
import { ROLE_LABELS, TICKET_PROGRESS_LABELS } from '../../../backend/resources/MiniCrm/js/format.js';
import { ticketType, ticketCategories, ticketCategoryValue, ticketApartmentValue, withTicketApartment, ticketCategorySlots, ticketSlotChoice } from './catalog.mjs';
import './helpdesk.css';

const status = {1:'Mới',2:'Đang xử lý',3:'Đã lên kế hoạch',4:'Đang chờ',5:'Đã giải quyết',6:'Đã đóng'};
const sync = {queued:'Chờ gửi GLPI',working:'Đang gửi',uncertain:'Chờ đối chiếu GLPI',checking:'Chờ xác nhận ticket',blocked:'BQL cần kiểm tra quyền liên kết'};
const kinds = {incident:'Báo sự cố', request:'Yêu cầu dịch vụ'};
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
function Catalog({navigate,refreshSummary,apartmentId,kind,setKind}) {
  const resource = useCrmResource('catalog',true,helpdeskRequest);
  const [form,setForm] = useState({category_id:'',urgency:'3',apartment_id:null,asset_target:'',title:'',description:''});
  const [notice,setNotice] = useState('');
  const attempt = useRef(null);
  const action = useCrmAction(helpdeskRequest);
  const catalog = resource.payload?.data;
  const canCreate = catalog?.can_create_ticket === true;
  const apartmentValue=ticketApartmentValue(catalog?.apartments,apartmentId,form.apartment_id);
  const selectedApartment=catalog?.apartments?.find(a=>String(a.id)===apartmentValue);
  const allAssetTargets=selectedApartment?.assets??[];
  const apartmentAvailable = apartmentValue==='common' || !!selectedApartment;
  const roles=apartmentValue==='common' ? catalog?.resident_roles : (selectedApartment?.role?[selectedApartment.role]:[]);
  const type = ticketType(catalog?.types,kind);
  const categories = ticketCategories(type);
  const slots=ticketCategorySlots(catalog?.types);
  const categoryValue = ticketCategoryValue(categories,form.category_id);
  const selectedSlot=slots.find(slot=>slot.choices.some(choice=>choice.kind===type?.id&&choice.id===categoryValue));
  const category=categories.find(c=>String(c.id)===categoryValue);
  const requiredAssetKind=category?.asset_kind??null;
  const assetTargets=requiredAssetKind?allAssetTargets.filter(a=>a.kind===requiredAssetKind):allAssetTargets;
  const selectedAsset=assetTargets.find(a=>`${a.kind}:${a.id}`===form.asset_target);
  const needsAsset=requiredAssetKind&&requiredAssetKind!=='apartment'&&type?.id==='incident';
  const newAssetRequest=requiredAssetKind&&requiredAssetKind!=='apartment'&&type?.id==='request';
  const canSubmit = canCreate && !!type && !!categoryValue && apartmentAvailable && (!requiredAssetKind||!!selectedApartment) && (needsAsset?!!selectedAsset:(!form.asset_target||!!selectedAsset));
  function change(k,v) { setForm(f=>({...f,[k]:v,...(k==='apartment_id'||k==='category_id'?{asset_target:''}:{}),...(k==='category_id'&&f.apartment_id==='common'?{apartment_id:null}:{})})); }
  function selectSlot(slot,kindOverride=type?.id) {
    const choice=ticketSlotChoice(slot,kindOverride);
    if(!choice)return;
    setKind(choice.kind);change('category_id',choice.id);action.clearError();
  }
  function submit(e) {
    e.preventDefault();
    if (!canSubmit || action.busy) return;
    if (!attempt.current) attempt.current = key();
    setNotice('');
    setKind(type.id);
    setForm(f=>({...f,apartment_id:apartmentValue,category_id:categoryValue}));
    action.run('tickets','POST',{...form,asset_kind:selectedAsset?.kind??null,asset_local_id:selectedAsset?.id??null,category_id:Number(categoryValue),urgency:Number(form.urgency),apartment_id:selectedApartment ? Number(selectedApartment.id) : null,kind:type.id,request_key:attempt.current},t=>{
      refreshSummary();
      if(t.sync_state==='queued') { setNotice('Yêu cầu đã lưu trong hệ thống, đang chờ gửi GLPI. Bấm Gửi lại để dùng chính yêu cầu này.'); }
      navigate('requests/'+t.id);
    });
  }
  return <div className="hd">
    <State resource={resource}>
      {catalog && !canCreate && <section className="surface flow-card hd-card">
        <h2>Yêu cầu dịch vụ</h2>
        <p>Chỉ <strong>chủ hộ</strong>, <strong>đồng sở hữu</strong> và <strong>khách thuê đại diện</strong> được tạo ticket hỗ trợ.</p>
        <button className="secondary-button" onClick={()=>navigate(withTicketApartment('requests',apartmentId))}>Yêu cầu của tôi</button>
      </section>}
      {catalog && canCreate && <section className="surface flow-card hd-card">
        {catalog.demo_enabled&&<p className="hd-demo-notice" role="status">DEMO · Yêu cầu thử nghiệm, không gửi GLPI.</p>}
        <form className="hd-form" onSubmit={submit}>
          <fieldset disabled={!!attempt.current || action.busy}>
          <div className="hd-categories" role="group" aria-labelledby="hd-category-title">
            <h2 id="hd-category-title">Chọn danh mục</h2>
            <div className="hd-category-grid">{slots.map(slot=><button key={slot.key} type="button" className={'hd-category-slot'+(selectedSlot?.key===slot.key?' selected':'')} aria-pressed={selectedSlot?.key===slot.key} onClick={()=>selectSlot(slot)}><span className="hd-category-icon"><Icon name={categoryIcons[slot.assetKind]??'serviceRequest'}/></span><strong>{slot.label}</strong>{selectedSlot?.key===slot.key&&<span className="hd-category-check"><Icon name="check"/></span>}</button>)}</div>
          </div>
          {!slots.length&&<div className="hd-error" role="alert"><p>BQL chưa cấu hình danh mục. Vui lòng liên hệ BQL.</p><button type="button" className="secondary-button" onClick={resource.reload}>Làm mới danh mục</button></div>}
          {selectedSlot&&<>
          {selectedSlot.choices.length>1&&<label>Loại yêu cầu<select value={type.id} onChange={e=>selectSlot(selectedSlot,e.target.value)}>{selectedSlot.choices.map(choice=><option key={choice.kind} value={choice.kind}>{kinds[choice.kind]}</option>)}</select></label>}
          <label>Mức độ khẩn<select value={form.urgency} onChange={e=>change('urgency',e.target.value)}>{catalog.urgencies.map(u=><option key={u} value={u}>{urgencies[u]}</option>)}</select></label>
          <label>Vị trí<select required value={apartmentValue} onChange={e=>change('apartment_id',e.target.value)}><option value="" disabled>Chọn căn hộ hoặc khu vực chung</option>{apartmentValue&&!apartmentAvailable&&<option value={apartmentValue} disabled>Căn hộ không còn khả dụng</option>}{catalog.apartments.map(a=><option key={a.id} value={String(a.id)}>Căn hộ {a.code}</option>)}{!requiredAssetKind&&<option value="common">Khu vực chung</option>}</select>{selectedApartment&&form.apartment_id===null&&<small className="hd-auto-location">Đã tự nhận diện căn hộ {selectedApartment.code}</small>}</label>
          {selectedApartment&&requiredAssetKind!=='apartment'&&<label>Tài sản liên quan<select required={!!needsAsset} value={form.asset_target} onChange={e=>change('asset_target',e.target.value)}><option value="">{needsAsset?'Chọn tài sản tương ứng':newAssetRequest?'Chưa có tài sản — yêu cầu cấp mới':`Căn hộ ${selectedApartment.code}`}</option>{[['parking','Ô xe ô tô'],['resident_card','Thẻ cư dân'],['car_card','Thẻ xe ô tô']].filter(([kind])=>!requiredAssetKind||kind===requiredAssetKind).map(([kind,label])=><optgroup key={kind} label={label}>{assetTargets.filter(a=>a.kind===kind).map(a=><option key={`${a.kind}:${a.id}`} value={`${a.kind}:${a.id}`}>{a.label} {a.code}</option>)}</optgroup>)}</select>{!assetTargets.length&&<small>{needsAsset?'Chưa có tài sản thuộc căn hộ. Chọn Yêu cầu dịch vụ nếu cần cấp mới.':newAssetRequest?'BQL sẽ tiếp nhận yêu cầu cấp mới cho căn hộ này.':'Chưa có ô xe hoặc thẻ được gắn với căn hộ này.'}</small>}</label>}
          {!!roles?.length&&<div className="hd-role-summary"><small>Phân loại cư dân (tự động)</small><ResidentRoles roles={roles}/></div>}
          <label>Tiêu đề<input required maxLength={140} value={form.title} onChange={e=>change('title',e.target.value)} /></label>
          <label>Mô tả<textarea required maxLength={5000} rows={5} value={form.description} onChange={e=>change('description',e.target.value)} /></label>
          </>}
          </fieldset>
          {(notice||action.error)&&<p className="hd-error" role="alert">{notice||action.error}</p>}
          {selectedSlot&&<button className="hd-primary" type="submit" disabled={action.busy||!canSubmit}>{action.busy?'Đang gửi…':attempt.current?'Gửi lại yêu cầu này':'Gửi yêu cầu'}</button>}
        </form>
      </section>}
    </State>
  </div>;
}
function Tickets({navigate,apartmentId}) {
  const [page,setPage] = useState(1);
  const [filter,setFilter] = useState('all');
  const [search,setSearch] = useState('');
  const [query,setQuery] = useState('');
  const resource = useCrmResource('tickets?'+new URLSearchParams({page:String(page),status:filter,q:query}),true,helpdeskRequest);
  const visible = resource.payload?.data || [];
  return <div className="hd"><section className="surface flow-card hd-card">
    <div className="hd-heading"><h2>Yêu cầu của tôi</h2><button className="hd-primary" onClick={()=>navigate(withTicketApartment('service-requests',apartmentId))}>+ Tạo yêu cầu</button></div>
    <button className="secondary-button" onClick={()=>navigate('minicrm/requests')}>Theo dõi ticket căn hộ (MiniCRM)</button>
    <form className="hd-heading" onSubmit={e=>{e.preventDefault();setPage(1);setQuery(search.trim());}}><input className="hd-search" aria-label="Tìm yêu cầu" placeholder="Tìm mã hoặc tiêu đề" maxLength={140} value={search} onChange={e=>setSearch(e.target.value)}/><button className="secondary-button">Tìm</button></form>
    <fieldset className="hd-filters" aria-label="Lọc trạng thái ticket">
      {[[ 'all','Tất cả'],['submitted','Chờ tiếp nhận'],['received','Đã tiếp nhận'],['processing','Đang xử lý'],['solved','Chờ xác nhận'],['closed','Đã đóng'],['rejected','Từ chối']].map(([id,name])=><label key={id} className={'hd-filter-option'+(filter===id?' selected':'')}><input type="radio" name="helpdesk-ticket-status" value={id} checked={filter===id} onChange={()=>{setFilter(id);setPage(1);}}/><span>{name}</span></label>)}
    </fieldset>
    <State resource={resource}>
      <div className="hd-list">{visible.length===0&&<p>Không có yêu cầu phù hợp.</p>}{visible.map(t=><button className="hd-ticket" key={t.id} onClick={()=>navigate('requests/'+t.id)}><span className="hd-heading"><small>{t.is_demo?t.demo_number:t.ticket_number?'#'+t.ticket_number:'Chưa có mã GLPI'} · {kinds[t.kind]}</small><span className="hd-tag">{label(t)}</span></span><strong>{t.title}</strong><ResidentRoles roles={t.resident_roles}/><small>{date(t.created_at)}</small></button>)}</div>
      {resource.payload?.meta?.last_page>1&&<div className="hd-heading"><button className="secondary-button" disabled={page<=1} onClick={()=>setPage(p=>p-1)}>Trước</button><span>{page}/{resource.payload.meta.last_page}</span><button className="secondary-button" disabled={page>=resource.payload.meta.last_page} onClick={()=>setPage(p=>p+1)}>Sau</button></div>}
      <button className="secondary-button" onClick={resource.reload}>Làm mới</button>
    </State>
  </section></div>;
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
      <div className="hd-heading"><small>{t.is_demo?t.demo_number:t.ticket_number?'Ticket #'+t.ticket_number:'Chưa có mã GLPI'}</small><span className="hd-tag">{label(t)}</span></div>
      {t.is_demo&&<p className="hd-demo-notice" role="status">DEMO · Ticket thử nghiệm nội bộ, không gửi GLPI.</p>}
      <h2>{t.title}</h2><small>{kinds[t.kind]} · {t.location} · {urgencies[t.urgency]}</small>
      <ResidentRoles roles={t.resident_roles}/>
      {t.category_label&&<small>Danh mục: {t.category_label}</small>}
      <TicketProgress stage={t.progress} statusLabel={completionLabel(t)}/>
      {t.checked_at&&<small>Lần kiểm tra GLPI: {date(t.checked_at)}</small>}
      <p className="hd-description">{t.description}</p><small>Ngày gửi: {date(t.created_at)}</small>
      {!t.live&&<p role="status">Chưa thể tải dữ liệu trực tiếp từ GLPI. Vui lòng làm mới hoặc liên hệ BQL. Không tạo lại yêu cầu này.</p>}
      {t.sync_state==='queued'&&<><p role="status">Yêu cầu đã lưu trong hệ thống, đang chờ kết nối hoặc tài khoản GLPI.</p><button className="hd-primary" disabled={action.busy} onClick={()=>action.run('tickets/'+id+'/retry','POST',{},()=>{resource.reload();refreshSummary();})}>Gửi lại yêu cầu đã lưu</button></>}
      {t.live&&t.can_close&&<div className="hd-confirm-close">
        <strong>BQL đã xử lý xong yêu cầu</strong>
        <p>{confirmClose?'Bạn xác nhận yêu cầu đã được giải quyết? Sau khi đóng ticket, bạn sẽ không thể gửi thêm phản hồi.':'Vui lòng kiểm tra kết quả xử lý trước khi xác nhận hoàn thành.'}</p>
        {confirmClose?<><button className="hd-primary" disabled={action.busy} onClick={close}>{action.busy?'Đang xác nhận…':'Đồng ý đóng ticket'}</button><button className="secondary-button" disabled={action.busy} onClick={()=>{setConfirmClose(false);action.clearError();}}>Quay lại</button></>:<button className="hd-primary" disabled={action.busy} onClick={()=>{action.clearError();setConfirmClose(true);}}>Xác nhận hoàn thành và đóng ticket</button>}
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
export function HelpdeskPage({page,ticket,apartmentId,navigate,session,refreshSummary}) {
  // Zalo may resume the WebView under another account. Discard drafts and
  // cancel UI waits on backgrounding; server idempotency remains in force.
  const [epoch,setEpoch] = useState(0);
  const [kind,setKind] = useState('');
  useEffect(()=>{
    const changed=()=>{if(document.visibilityState==='hidden') setEpoch(x=>x+1);};
    document.addEventListener('visibilitychange',changed);
    return ()=>document.removeEventListener('visibilitychange',changed);
  },[]);
  if(['preview','loading'].includes(session.status)) return <section className="surface flow-card"><h2>Yêu cầu hỗ trợ</h2><p>{session.status==='loading'?'Đang xác thực Zalo…':'Vui lòng mở Mini App trong Zalo và xác thực tài khoản.'}</p></section>;
  if(ticket) return <Detail key={epoch} id={ticket} refreshSummary={refreshSummary}/>;
  return page==='service-requests'?<Catalog key={epoch} apartmentId={apartmentId} navigate={navigate} refreshSummary={refreshSummary} kind={kind} setKind={setKind}/>:<Tickets key={epoch} navigate={navigate} apartmentId={apartmentId}/>;
}
