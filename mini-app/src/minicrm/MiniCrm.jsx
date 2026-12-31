import { Fragment, createContext, useContext, useEffect, useRef, useState } from 'react';
import { isZaloWebView } from '../miniapp-api';
import { prepareFacePhoto, canSubmitFace, readNativeFace, faceFileName, nativeFacePaths } from './face-photo.mjs';
import { ROLE_LABELS, RELATIONSHIP_LABELS, CARD_TYPE_LABELS, CARD_STATUS_LABELS, VERIFICATION_STATUS_LABELS, verificationProgress, cardReplacementLabel, cardReplacementPayload, fmtDateTime, fmtDate, verificationExpiry, nextLocalMinute } from '../../../backend/resources/MiniCrm/js/format.js';
import { TicketProgress } from '../TicketProgress';
import { apartmentRoute, verificationRoute, verificationApartment, crmEntry, crmApartments, buildMemberSlots, memberInvitationStatus, isPhoneInvitation, phoneInvitationRows, memberCapacitySummary, cardQuotaSummary, residentCardHasMotorcycle, apartmentCardGroups, apartmentCardsRoute, apartmentVisibleCards, cardServiceRoute } from './client.mjs';
import { useCrmResource, useCrmAction } from './hooks';
import { Icon } from '../icons';
import './minicrm.css';

const inviteLabels = { pending: 'Đang chờ', accepted: 'Đã tham gia', expired: 'Hết hạn', revoked: 'Đã hủy' };
const crmAvailable = session => session.status !== 'preview' && session.status !== 'loading';

function Role({ value }) {
  return <span className={'mc-tag mc-tag--' + value}>{ROLE_LABELS[value] ?? value}</span>;
}
function ApartmentCode({ code }) {
  return <span className="mc-tag mc-tag--apartment">Căn hộ {code}</span>;
}
function Button({ secondary, danger, children, ...props }) {
  return <button type="button" className={'mc-btn' + (secondary ? ' mc-btn--secondary' : '') + (danger ? ' mc-btn--danger' : '')} {...props}>{children}</button>;
}
function Panel({ title, children, action }) {
  return <section className="surface mc-panel">{title && <div className="mc-heading"><h2>{title}</h2>{action}</div>}{children}</section>;
}
function Feedback({ error }) { return error ? <p className="mc-error" role="alert">{error}</p> : null; }
function InactiveNotice({ reload }) {
  return <Panel title="Mini CRM đang tạm ngưng"><p className="mc-muted">Ban Quản lý đang thiết lập dữ liệu. Chức năng quản lý căn hộ, thẻ và biểu quyết chưa được kích hoạt.</p><Button secondary onClick={reload}>Kiểm tra lại</Button></Panel>;
}
function State({ resource, children }) {
  if (resource.loading) return <Panel><p role="status">Đang tải thông tin…</p></Panel>;
  if (resource.error) return <Panel><Feedback error={resource.error}/><Button secondary onClick={resource.reload}>Thử lại</Button></Panel>;
  if (!resource.payload) return null;
  return children(resource.payload.data, resource.payload);
}
function PageNav({ payload, page, setPage }) {
  if (!(payload?.last_page > 1)) return null;
  return <div className="mc-actions mc-pagination">
    <Button secondary disabled={page <= 1} onClick={() => setPage(page - 1)}>Trước</Button>
    <span>{page}/{payload.last_page}</span>
    <Button secondary disabled={page >= payload.last_page} onClick={() => setPage(page + 1)}>Tiếp</Button>
  </div>;
}
function Capacity({ count = 0, capacity = 0, total = count, pending = 0, expired = 0, linked, offline = 0 }) {
  const summary = memberCapacitySummary({member_count:count,capacity,total_member_count:total,pending_invitation_count:pending,expired_invitation_count:expired,linked_member_count:linked,offline_member_count:offline});
  return <div className="mc-capacity">
    <span><strong>{summary.actual}/{summary.capacity}</strong> người đang ở</span>
    <span>{summary.linked} thành viên đã liên kết Zalo{summary.offline > 0 && ' · '+summary.offline+' hồ sơ chưa liên kết'}</span>
    <progress value={Math.min(summary.used, summary.capacity)} max={summary.capacity || 1} aria-label="Số slot đã sử dụng (gồm lời mời giữ chỗ)"/>
    <span>{summary.used}/{summary.capacity} slot đã sử dụng · {summary.free} còn trống</span>
    {summary.pending > 0 && <span>{summary.pending} lời mời chờ xác nhận (giữ chỗ)</span>}
    {summary.expired > 0 && <span>{summary.expired} lời mời hết hạn chưa được gỡ</span>}
  </div>;
}
function ConfirmAction({ label, message, onConfirm, busy }) {
  const [confirm, setConfirm] = useState(false);
  if (!confirm) return <Button secondary danger onClick={() => setConfirm(true)} disabled={busy}>{label}</Button>;
  return <div className="mc-confirm"><p>{message}</p><div className="mc-actions">
    <Button secondary onClick={() => setConfirm(false)} disabled={busy}>Không</Button>
    <Button danger disabled={busy} onClick={() => { setConfirm(false); onConfirm(); }}>Xác nhận</Button>
  </div></div>;
}

function ResidentTicketClosure({request, stage, reload, showUnavailable=false}) {
  const action=useCrmAction();
  const [confirm,setConfirm]=useState(false);
  const requestId=request.service_request_id ?? request.id;
  if (request.resident_closed_at) return <p className="mc-status mc-status--active">Đã xác nhận hoàn thành · Đã đóng ticket</p>;
  if (stage==='rejected') return null;
  if (stage!=='done' || !(request.glpi_ticket_id || request.ticket_id)) return showUnavailable ? <div className="mc-confirm"><Button disabled>Xác nhận hoàn thành và đóng ticket</Button><p className="mc-muted">{stage==='done'?'Chưa có mã yêu cầu để đóng.':'Chỉ xác nhận sau khi BQL hoàn thành xử lý yêu cầu.'}</p></div> : null;
  return <div className="mc-confirm">
    {Number(request.ticket_ready_to_close)!==1 ? <><Button disabled>Xác nhận hoàn thành và đóng ticket</Button><p className="mc-muted">Chờ cập nhật để xác nhận hoàn thành.</p></> : confirm ? <>
      <p>Bạn xác nhận BQL đã hoàn thành yêu cầu này và đồng ý đóng ticket?</p>
      <div className="mc-actions"><Button secondary disabled={action.busy} onClick={()=>{setConfirm(false);action.clearError();}}>Quay lại</Button><Button disabled={action.busy} onClick={()=>action.run(`my-service-requests/${requestId}/close`,'POST',{},()=>{setConfirm(false);reload();})}>{action.busy?'Đang xác nhận…':'Đồng ý đóng ticket'}</Button></div>
    </> : <Button onClick={()=>{action.clearError();setConfirm(true);}}>Xác nhận hoàn thành và đóng ticket</Button>}
    <Feedback error={action.error}/>
  </div>;
}

function ApartmentVerificationClosure({id}) {
  const resource=useCrmResource('verifications?apartment_id='+id);
  const latest=resource.payload?.data?.[0];
  if (resource.loading) return null;
  if (resource.error) return <div className="mc-confirm"><Feedback error={resource.error}/><Button secondary onClick={resource.reload}>Kiểm tra lại ticket</Button></div>;
  if (!latest) return null;
  return <ResidentTicketClosure key={latest.id} request={latest} stage={verificationProgress(latest)} reload={resource.reload} showUnavailable/>;
}

export function MiniCrmProfileEntry({ session, navigate }) {
  const enabled = crmAvailable(session);
  const resource = useCrmResource('me', enabled);
  if (!enabled) return null;
  return <div className="mc">
    {resource.loading ? <Panel><p role="status">Đang kiểm tra căn hộ liên kết…</p></Panel> : resource.error ?
      <Panel title="Căn hộ"><Feedback error={resource.error}/><Button secondary onClick={resource.reload}>Làm mới</Button></Panel> :
      resource.payload && (() => {
        const profile = resource.payload.data;
        if (profile.system_active !== true) return <InactiveNotice reload={resource.reload}/>;
        const entry = crmEntry(profile);
        return <><Panel title={entry.count ? 'Căn hộ của tôi' : entry.label} action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
          <p className="mc-muted">{entry.count ? `Bạn đang liên kết với ${entry.count} căn hộ.` : 'Bạn chưa có căn hộ được xác minh.'}</p>
          {crmApartments(profile).map(({ apartment, membership, can_manage_members }) =>
            <button key={membership.id} type="button" className="mc-entry" onClick={() => navigate(apartmentRoute(apartment.id))}>
              <span><ApartmentCode code={apartment.code}/><small>{ROLE_LABELS[membership.role]} · {can_manage_members === true ? 'Quản lý thành viên' : 'Xem căn hộ'}</small></span><Icon name="back" className="mc-chevron"/>
            </button>
          )}
          {entry.count > 0 && <Button secondary onClick={() => navigate('minicrm/members')}>Thành viên</Button>}
          <Button onClick={() => navigate('minicrm')}>{entry.count ? 'Xem tất cả căn hộ' : entry.label}</Button>
        </Panel><IncomingInvitations reload={resource.reload}/><PhoneInvitation reload={resource.reload}/></>;
      })()}
  </div>;
}

function AcceptInvitation({ reload }) {
  const [token, setToken] = useState('');
  const action = useCrmAction();
  const [notice,setNotice] = useState('');
  return <Panel title="Nhận lời mời vào căn hộ">
    <form className="mc-form" onSubmit={e => { e.preventDefault(); action.run('invitations/accept','POST',{ token: token.trim() }, () => {setToken('');setNotice('Đã tham gia căn hộ.');reload();}); }}>
      <label>Mã lời mời<input value={token} onChange={e => setToken(e.target.value)} required minLength={64} maxLength={64} autoComplete="off" placeholder="Nhập mã mời 64 ký tự"/></label>
      <Feedback error={action.error}/>{notice && <p role="status">{notice}</p>}
      <Button type="submit" disabled={action.busy || token.trim().length !== 64}>Chấp nhận lời mời</Button>
    </form>
  </Panel>;
}
function PhoneInvitation({ reload }) {
  const [phone,setPhone] = useState('');
  const [notice,setNotice] = useState('');
  const action = useCrmAction();
  const requests = useCrmResource('invitations/my-phone-requests');
  const valid = /^(?:0|84)[0-9]{9}$/.test(phone);
  return <Panel title="Nhận lời mời bằng số điện thoại">
    <form className="mc-form" onSubmit={e=>{
      e.preventDefault();
      if (valid && !action.busy) {
        setNotice('');
        action.run('invitations/phone-request','POST',{phone},()=>{setPhone('');setNotice('Đã gửi yêu cầu. Vui lòng chờ chủ hộ xác nhận.');requests.reload();});
      }
    }}>
      <label>Số điện thoại được mời<input type="tel" inputMode="numeric" maxLength={11} pattern="(?:0|84)[0-9]{9}" required value={phone} disabled={action.busy} onChange={e=>{setPhone(e.target.value);setNotice('');action.clearError();}} placeholder="0912345678" autoComplete="off"/></label>
      <Button type="submit" disabled={!valid||action.busy}>{action.busy?'Đang gửi…':'Gửi yêu cầu tham gia'}</Button>
      <Feedback error={action.error}/>
      {notice && <p role="status">{notice}</p>}
    </form>
    <p className="mc-muted">Chủ hộ cần xác nhận một lần trước khi bạn được liên kết căn hộ. Không cần chia sẻ số điện thoại Zalo.</p>
    <State resource={requests}>{items=>items.length ? <>
      <div className="mc-heading"><strong>Yêu cầu của bạn</strong><Button secondary onClick={()=>{requests.reload();reload();}}>Làm mới</Button></div>
      {items.map(r=><div className="mc-row" key={r.id}><div><strong>{({pending:'Chờ chủ hộ duyệt',accepted:'Đã liên kết',revoked:'Đã từ chối hoặc hủy',expired:'Hết hạn'})[r.status] ?? r.status}</strong><small>{fmtDateTime(r.created_at)}</small>{r.invited_role && <Role value={r.invited_role}/>}</div></div>)}
    </> : null}</State>
    <p className="mc-muted">Nếu không gửi được yêu cầu, hãy kiểm tra số điện thoại đã được mời hoặc liên hệ chủ hộ.</p>
  </Panel>;
}
function OwnerPhoneRequests({ apartment, reload, householdId }) {
  const resource = useCrmResource('apartments/'+apartment+'/phone-requests');
  const action = useCrmAction();
  const [confirm,setConfirm] = useState(null);
  const decide = (id,decision) => action.run('apartments/'+apartment+'/phone-requests/'+id,'POST',{decision},()=>{setConfirm(null);resource.reload();reload();});
  return <Panel title="Yêu cầu tham gia chờ duyệt" action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
    <Feedback error={action.error}/>
    <State resource={resource}>{items=>{const visible = householdId == null ? items : items.filter(r=>String(r.household_member_id)===String(householdId)); return visible.length ? visible.map(r=><div className="mc-card" key={r.id}>
      <div className="mc-heading"><strong>{r.household_name}</strong><span className="mc-status mc-status--pending">Chờ duyệt</span></div>
      <p>Tài khoản yêu cầu: {r.requester_name} (#{r.target_user_id})</p><Role value={r.invited_role??'resident'}/>{r.invited_valid_until && <p>Hạn ủy quyền: {fmtDateTime(r.invited_valid_until)}</p>}
      <p className="mc-muted">{fmtDateTime(r.created_at)} · Kiểm tra đúng người trước khi duyệt.</p>
      {confirm===r.id ? <div className="mc-actions"><Button secondary onClick={()=>setConfirm(null)} disabled={action.busy}>Hủy</Button><Button disabled={action.busy} onClick={()=>decide(r.id,'approve')}>Xác nhận cấp quyền {ROLE_LABELS[r.invited_role??'resident']}</Button></div> : <div className="mc-actions"><Button disabled={action.busy} onClick={()=>setConfirm(r.id)}>Duyệt</Button><ConfirmAction label="Từ chối" message="Từ chối yêu cầu này để người đúng có thể gửi lại?" busy={action.busy} onConfirm={()=>decide(r.id,'reject')}/></div>}
    </div>) : <p className="mc-muted">Không có yêu cầu chờ duyệt.</p>;}}</State>
  </Panel>;
}
function Apartments({ navigate, resource }) {
  const eligible = useCrmResource('verification-apartments');
  return <State resource={resource}>{profile => profile.system_active !== true ? <InactiveNotice reload={resource.reload}/> : <>
    <Panel title="Căn hộ của tôi" action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
      {!profile.apartments?.length && <p className="mc-muted">Chưa có căn hộ liên kết. Bạn có thể gửi yêu cầu xác minh hoặc nhận lời mời.</p>}
      {crmApartments(profile).map(entry => {
        const { apartment, membership } = entry;
        return <div className="mc-card" key={membership.id}>
          <div className="mc-heading"><ApartmentCode code={apartment.code}/></div>
          <div><Role value={membership.role}/></div>
          <p className="mc-muted">Tòa {apartment.building} · Tầng {apartment.floor} · {apartment.bedrooms}PN</p>
          <Capacity count={entry.member_count} pending={entry.pending_invitation_count} expired={entry.expired_invitation_count} linked={entry.linked_member_count} offline={entry.offline_member_count} capacity={entry.capacity} total={entry.total_member_count}/>
          <p className="mc-muted">Bắt đầu liên kết: {fmtDateTime(membership.starts_at)}</p>
          {membership.valid_until && <p className="mc-muted">Hạn liên kết: {fmtDate(membership.valid_until)}</p>}
          <Button onClick={() => navigate(apartmentRoute(apartment.id))}>{entry.can_manage_members ? 'Quản lý căn hộ' : 'Xem căn hộ'}</Button>
        </div>;
      })}
      {(eligible.payload?.data ?? []).filter(a=>!crmApartments(profile).some(e=>String(e.apartment.id)===String(a.id))).map(a=><div className="mc-card" key={'verify-'+a.id}><ApartmentCode code={a.code}/><p className="mc-muted">Căn hộ được cấp trước, chờ xác minh quyền.</p><Button onClick={()=>navigate(verificationRoute(a.id))}>Yêu cầu xác minh</Button></div>)}
    </Panel>
    <IncomingInvitations reload={resource.reload}/>
    <PhoneInvitation reload={resource.reload}/>
  </>}</State>;
}
function InvitationPanel({ apartment, full, allowCreate = true, onChanged }) {
  const [page,setPage] = useState(1);
  const [token,setToken] = useState('');
  const [copied,setCopied] = useState(false);
  const action = useCrmAction();
  const resource = useCrmResource(`apartments/${apartment}/invitations?page=${page}`);
  const tokenInput = useRef(null);
  useEffect(() => {
    const hide = () => { if (document.visibilityState === 'hidden') {setToken('');setCopied(false);} };
    document.addEventListener('visibilitychange',hide);
    return () => document.removeEventListener('visibilitychange',hide);
  },[]);
  async function copy() {
    try {
      await navigator.clipboard.writeText(token);
      setCopied(true);
    } catch {
      tokenInput.current?.select();
      setCopied(false);
    }
  }
  return <Panel title="Lời mời bằng mã / lịch sử liên kết" action={allowCreate && <Button secondary disabled={action.busy || full} onClick={() => action.run(`apartments/${apartment}/invitations`,'POST',{}, data => {setToken(data.token);setCopied(false);setPage(1);resource.reload();})}>Thêm người có Zalo</Button>}>
    {full && <p className="mc-muted">Căn hộ đã đủ số thành viên.</p>}
    <Feedback error={action.error}/>
    {token && <div className="mc-card">
      <strong>Mã mời có hiệu lực 24 giờ</strong>
      <p className="mc-muted">Chỉ hiển thị một lần. Sao chép và gửi riêng cho người được mời.</p>
      <input ref={tokenInput} className="mc-token" readOnly value={token} aria-label="Mã lời mời"/>
      <div className="mc-actions"><Button secondary onClick={copy}>{copied ? 'Đã sao chép' : 'Sao chép'}</Button><Button secondary onClick={() => {setToken('');setCopied(false);}}>Đóng mã</Button></div>
    </div>}
    <State resource={resource}>{(items,payload) => <>
      {!items.length && <p className="mc-muted">Chưa có lời mời bằng mã hoặc lịch sử liên kết.</p>}
      {items.map(i => <div className="mc-row" key={i.id}>
        <div><strong>{inviteLabels[i.status] ?? i.status}</strong><small>{Number(i.is_phone_invitation) ? 'Mời qua SĐT' : 'Mời bằng mã'}</small><small>{i.inviter_name} · Hạn {fmtDateTime(i.expires_at)}</small>{i.household_name && <small>Liên kết hồ sơ: {i.household_name}</small>}{i.recipient_name && <small>Người nhận: {i.recipient_name}</small>}</div>
        {i.status === 'pending' && <ConfirmAction label="Hủy" message="Hủy mã mời này?" busy={action.busy} onConfirm={() => action.run(`apartments/${apartment}/invitations/${i.id}`,'DELETE',undefined,()=>{resource.reload();onChanged?.();})}/>}
      </div>)}
      <PageNav payload={payload} page={page} setPage={setPage}/>
    </>}</State>
  </Panel>;
}
function InvitationRoleFields({ canChoose, roleSlots }) {
  const [role,setRole] = useState('resident');
  const occupied = value => roleSlots?.[value] === 0;
  useEffect(()=>{if (roleSlots?.[role] === 0) setRole('resident');},[role,roleSlots]);
  return canChoose ? <>
    <label>Vai trò thành viên<select name="role" value={role} onChange={e=>setRole(e.target.value)}>
      {['resident','co_owner','tenant_representative'].map(value=><option key={value} value={value} disabled={occupied(value)}>{ROLE_LABELS[value]}{occupied(value) ? ' (đã đủ 1 slot)' : ''}</option>)}
    </select></label>
    {role==='tenant_representative' && <label>Hạn ủy quyền (giờ Việt Nam)<input type="datetime-local" name="valid_until" min={nextLocalMinute()} required/></label>}
    {role!=='resident' && <p className="mc-muted">Người nhận cần gửi yêu cầu và chủ hộ xác nhận trước khi được cấp quyền.</p>}
  </> : <Role value="resident"/>;
}
function invitationRolePayload(data) {
  const role=data.role || 'resident';
  return {role,...(role==='tenant_representative' ? {valid_until:verificationExpiry(data.valid_until)} : {})};
}
function HouseholdMembers({ apartment, members, canManage, canChooseRole = false, roleSlots, full, onChanged, onInvitationCreated, onInvitationClosed, showAdd = true }) {
  const [showForm,setShowForm] = useState(false);
  const [phoneSlot,setPhoneSlot] = useState(null);
  const [link,setLink] = useState(null);
  const [copied,setCopied] = useState(false);
  const tokenInput = useRef(null);
  const action = useCrmAction();
  useEffect(() => {
    const hide = () => { if (document.visibilityState === 'hidden') {setLink(null);setCopied(false);} };
    document.addEventListener('visibilitychange',hide);
    return () => document.removeEventListener('visibilitychange',hide);
  },[]);
  async function copy() {
    try { await navigator.clipboard.writeText(link.token); setCopied(true); }
    catch { tokenInput.current?.select(); setCopied(false); }
  }
  return <>
    {showAdd && canManage && <div className="mc-actions"><Button secondary disabled={action.busy || (full && !showForm)} onClick={() => setShowForm(v => !v)}>{showForm ? 'Đóng biểu mẫu' : 'Thêm người chưa có Zalo'}</Button></div>}
    {canManage && showForm && <form className="mc-form mc-card" onSubmit={e => {
      e.preventDefault();
      const fields = Object.fromEntries(new FormData(e.currentTarget));
      action.run(`apartments/${apartment}/household-members`,'POST',{name:fields.name.trim(),relationship:fields.relationship}, () => {setShowForm(false);onChanged();});
    }}>
      <h3>Thêm thành viên chưa có Zalo</h3>
      <label>Họ và tên hoặc số điện thoại<input name="name" required maxLength={200} placeholder="Nhập họ tên hoặc số điện thoại"/><small>Nhập số điện thoại để gửi lời mời, chủ hộ sẽ xác nhận người nhận.</small></label>
      <label>Quan hệ với chủ hộ<select name="relationship" required defaultValue=""><option value="" disabled>Chọn quan hệ</option>{Object.entries(RELATIONSHIP_LABELS).filter(([value]) => value !== 'self').map(([value,label]) => <option key={value} value={value}>{label}</option>)}</select></label>
      <Button type="submit" disabled={action.busy || full}>Lưu / gửi lời mời</Button>
    </form>}
    <Feedback error={action.error}/>
    {members.map(m => <div key={m.id} className="mc-card">
      <div className="mc-row">
        <div><strong>{m.name}</strong><small>{!isPhoneInvitation(m) && <span className="mc-tag mc-tag--resident">{RELATIONSHIP_LABELS[m.relationship]}</span>} {m.invited_role && m.invited_role!=='resident' && <Role value={m.invited_role}/>} <InvitationStatus member={m}/></small></div>
        {canManage && m.can_remove && <div className="mc-actions">
          {!m.phone_offer && !m.phone_pending && <Button secondary disabled={action.busy} onClick={()=>setPhoneSlot(phoneSlot===m.id?null:m.id)}>Mời qua SĐT</Button>}
          {!isPhoneInvitation(m) && (!m.invited_role || m.invited_role==='resident') && <Button secondary disabled={action.busy} onClick={() => {setLink(null);action.run(`apartments/${apartment}/invitations`,'POST',{household_member_id:m.id},data=>{setLink({id:m.id,token:data.token});setCopied(false);onInvitationCreated?.(m.id);});}}>Liên kết Zalo</Button>}
          <ConfirmAction label={m.phone_offer?"Hủy lời mời":"Trả căn"} message={m.phone_offer?"Hủy lời mời và giải phóng slot?":"Gỡ hồ sơ này khỏi căn hộ, lưu lịch sử và hủy mã liên kết chưa dùng?"} busy={action.busy} onConfirm={() => action.run(`apartments/${apartment}/household-members/${m.id}`,'DELETE',undefined,onChanged)}/>
        </div>}
      </div>
      {phoneSlot===m.id&&canManage&&m.can_remove&&<form className="mc-form" onSubmit={e=>{
        e.preventDefault();const data=Object.fromEntries(new FormData(e.currentTarget));
        action.run(`apartments/${apartment}/phone-invitations`,'POST',{phone:data.phone,household_member_id:m.id,...invitationRolePayload(data)},()=>{setPhoneSlot(null);onChanged();});
      }}>
        <label>Số điện thoại được mời<input name="phone" type="tel" inputMode="numeric" pattern="(?:0|84)[0-9]{9}" maxLength={11} required defaultValue={/^(?:0|84)[0-9]{9}$/.test(m.name)?m.name:''} autoComplete="off"/></label>
        <InvitationRoleFields canChoose={canChooseRole} roleSlots={roleSlots}/>
        <p className="mc-muted">Giữ nguyên hồ sơ và thẻ hiện có. Người nhận nhập số trong Mini App, chủ hộ xác nhận trước khi liên kết.</p>
        <div className="mc-actions"><Button secondary onClick={()=>setPhoneSlot(null)}>Hủy</Button><Button type="submit" disabled={action.busy}>Gửi lời mời</Button></div>
      </form>}
      {isPhoneInvitation(m) && m.invitation_message && <p className="mc-muted" style={{whiteSpace:"pre-wrap"}}>{m.invitation_message}</p>}
      {canManage && link?.id === m.id && <div className="mc-card">
        <strong>Mã liên kết của {m.name} (24 giờ)</strong>
        <p className="mc-muted">Sao chép, gửi riêng cho đúng người. Người nhận đăng nhập Zalo và nhập mã tại mục Nhận lời mời vào căn hộ. Không phát sinh thêm suất cư trú.</p>
        <input ref={tokenInput} className="mc-token" readOnly value={link.token} aria-label="Mã liên kết Zalo"/>
        <div className="mc-actions"><Button secondary onClick={copy}>{copied ? 'Đã sao chép' : 'Sao chép'}</Button><Button secondary onClick={() => {setLink(null);onInvitationClosed?.();}}>Đóng mã</Button></div>
      </div>}
    </div>)}
  </>;
}
function RequestCard({ apartment, membership, members, householdMembers = [], allowedTypes = ['resident','car'], parkingSpaces = [], onDone }) {
  const [type,setType] = useState(allowedTypes[0] ?? 'resident');
  const [integrate,setIntegrate] = useState(false);
  const action = useCrmAction();
  return <form className="mc-form" onSubmit={e => {
    e.preventDefault();
    const fields = Object.fromEntries(new FormData(e.currentTarget));
    const body = Object.fromEntries(Object.entries(fields).filter(([,v]) => v.trim()));
    const [kind, memberId] = fields.recipient.split(':');
    delete body.recipient;
    body.motorcycle_integrated = type === 'resident' && integrate;
    body[kind === 'household' ? 'household_member_id' : 'membership_id'] = Number(memberId);
    action.run(`apartments/${apartment}/cards`,'POST',body,onDone);
  }}>
    <label>Thành viên được cấp thẻ<select name="recipient" required defaultValue={members.length === 1 && householdMembers.length === 0 ? `member:${members[0].id}` : ''}>
      <option value="" disabled>Chọn thành viên trong căn hộ</option>
      {members.map(m => <option key={`member:${m.id}`} value={`member:${m.id}`}>{m.name ?? (m.id === membership.id ? 'Bản thân' : 'Thành viên')} · {ROLE_LABELS[m.role]}</option>)}
      {householdMembers.filter(m=>!m.phone_offer).map(m => <option key={`household:${m.id}`} value={`household:${m.id}`}>{m.name} · {RELATIONSHIP_LABELS[m.relationship]} · Chưa có Zalo</option>)}
    </select></label>
    {allowedTypes.length===1 ? <input type="hidden" name="type" value={type}/> : <label>Loại thẻ<select name="type" value={type} onChange={e => setType(e.target.value)}>{Object.entries(CARD_TYPE_LABELS).filter(([value])=>allowedTypes.includes(value)).map(([value,label]) => <option key={value} value={value}>{label}</option>)}</select></label>}
    {type === 'resident' && <label className="mc-check"><input type="checkbox" checked={integrate} onChange={e=>setIntegrate(e.target.checked)}/> Tích hợp thông tin xe máy vào thẻ cư dân</label>}
    {(type === 'resident' && integrate) && <label>Loại xe máy<input name="motorcycle_type" required maxLength={100} placeholder="Ví dụ: Honda Vision"/></label>}
    {(type !== 'resident' || integrate) && <>
      <label>Biển số xe<input name="plate" required maxLength={32}/></label>
      <label>Hãng xe<input name="brand" maxLength={100}/></label>
      <label>Dòng xe<input name="model" maxLength={100}/></label>
      <label>Màu xe<input name="color" maxLength={64}/></label>
      {type === 'car' && (parkingSpaces.filter(p=>p.available>0).length===1 ? <div><strong>Ô xe ô tô:</strong> {parkingSpaces.find(p=>p.available>0).code}<input type="hidden" name="parking_space_id" value={parkingSpaces.find(p=>p.available>0).id}/></div> : <label>Ô xe ô tô<select name="parking_space_id" required defaultValue=""><option value="" disabled>Chọn ô xe thuộc căn hộ</option>{parkingSpaces.map(p=><option key={p.id} value={p.id} disabled={!p.available}>{p.code} ({p.used}/2 thẻ)</option>)}</select></label>)}
    </>}
    <Feedback error={action.error}/>
    <div className="mc-actions"><Button type="submit" disabled={action.busy}>Gửi yêu cầu</Button></div>
  </form>;
}
const FaceUploadContext = createContext(null);

function FaceUpload({card}) {
  const open=useContext(FaceUploadContext);
  return <>
    <p className="mc-muted">FaceID: {card.has_face_image?({pending:'Đã có ảnh · Chờ BQL duyệt',approved:'Đã có ảnh · Đã duyệt',rejected:'BQL chưa chấp nhận ảnh · Vui lòng tải ảnh khác'}[card.face_status]??'Đã có ảnh'):'Chưa có ảnh'}</p>
    {['pending','active','locked'].includes(card.status)&&open&&<Button secondary onClick={()=>open(card)}>{card.face_status==='rejected'?'Tải ảnh FaceID mới':card.has_face_image?'Thay ảnh FaceID':'Tải ảnh FaceID'}</Button>}
  </>;
}

// This dialog is outside the resource subtree, which intentionally unmounts
// on visibility changes. Native media selection must survive that refresh.
function FaceUploadDialog({target, authorized, permissionError, retryPermission, onClose, onDone}) {
  const action=useCrmAction(undefined,60000);
  const [file,setFile]=useState(null),[consent,setConsent]=useState(false),[notice,setNotice]=useState(''),[selecting,setSelecting]=useState(false);
  const [native,setNative]=useState(()=>isZaloWebView());
  const attempt=useRef(0),alive=useRef(true),busyRef=useRef(false);
  const dismiss=()=>{if(!action.busy){attempt.current++;onClose();}};
  useEffect(()=>{alive.current=true;return()=>{alive.current=false;attempt.current++;};},[]);
  async function prepare(blob,id){
    if(!alive.current || attempt.current!==id)return;
    busyRef.current=true;setSelecting(true);setFile(null);setNotice('');action.clearError();
    try {const prepared=await prepareFacePhoto(blob);if(alive.current&&attempt.current===id)setFile(prepared);}
    catch(error){if(alive.current&&attempt.current===id)setNotice(error.message||'Không đọc được ảnh.');}
    finally {if(alive.current&&attempt.current===id){busyRef.current=false;setSelecting(false);}}
  }
  async function pickNative(){
    const id=++attempt.current;
    setNotice('');action.clearError();setSelecting(false);busyRef.current=false;
    try{
      const {chooseImage}=await import('zmp-sdk');
      if(!alive.current||attempt.current!==id)return;
      const result=await chooseImage({count:1,sourceType:['album','camera'],cameraType:'front'});
      if(!alive.current||attempt.current!==id||!nativeFacePaths(result).length)return;
      busyRef.current=true;setSelecting(true);
      const blob=await readNativeFace(result);
      if(blob)await prepare(blob,id);
    }catch(e){
      if(!alive.current||attempt.current!==id)return;
      busyRef.current=false;setSelecting(false);
      if(!/cancel|hủy|huỷ/i.test(String(e?.message??e))){setNative(false);setNotice(e?.message||'Không đọc được ảnh tạm từ Zalo. Vui lòng chọn ảnh từ thiết bị.');}
    }
  }
  const onPick=e=>{const blob=e.currentTarget.files?.[0];if(blob)prepare(blob,++attempt.current);};
  return <div className="mc-face-overlay" role="presentation"><section className="surface mc-panel mc-face-dialog" role="dialog" aria-modal="true" aria-labelledby="face-upload-title">
    <div className="mc-heading"><h2 id="face-upload-title">Tải ảnh FaceID</h2><Button secondary onClick={dismiss} disabled={action.busy}>Đóng</Button></div>
    <form className="mc-form" onSubmit={e=>{
      e.preventDefault();if(!authorized||!file||!consent||busyRef.current||action.busy)return;
      const body=new FormData();body.append('photo',file,faceFileName(file.type));body.append('consent','1');
      action.run('cards/'+target.cardId+'/face','POST',body,onDone);
    }}>
      <div className="mc-actions mc-face-pickers">
        <label className="mc-btn mc-btn--secondary mc-face-picker">Chọn ảnh từ thiết bị
          <input type="file" accept="image/*" aria-label="Chọn ảnh từ thiết bị" disabled={action.busy||selecting} onClick={e=>{e.currentTarget.value='';}} onChange={onPick}/>
        </label>
        <label className="mc-btn mc-btn--secondary mc-face-picker">Chụp ảnh
          <input type="file" accept="image/*" capture="user" aria-label="Chụp ảnh FaceID" disabled={action.busy||selecting} onClick={e=>{e.currentTarget.value='';}} onChange={onPick}/>
        </label>
      </div>
      {native&&<Button secondary onClick={pickNative} disabled={action.busy||selecting}>Chọn qua Zalo (dự phòng)</Button>}
      <p className="mc-muted" role="status">{selecting?'Đang xử lý ảnh…':file?'Đã chọn ảnh ('+Math.ceil(file.size/1024)+' KB).':'Chưa chọn ảnh. JPG, PNG, WebP; ảnh lớn được nén xuống tối đa 2 MB.'}</p>
      <label className="mc-check"><input type="checkbox" checked={consent} onChange={e=>setConsent(e.target.checked)} disabled={action.busy}/> Tôi đồng ý sử dụng ảnh để đăng ký FaceID; ảnh chỉ được BQL có quyền xem.</label>
      {!authorized&&(permissionError?<><Feedback error={permissionError}/><Button secondary onClick={retryPermission}>Kiểm tra lại</Button></>:<p className="mc-muted">Đang kiểm tra lại quyền truy cập tài khoản Zalo…</p>)}
      <Feedback error={notice||action.error}/>
      <Button type="submit" disabled={!authorized||!file||!consent||selecting||action.busy}>{action.busy?'Đang gửi ảnh…':'Lưu ảnh FaceID'}</Button>
    </form>
  </section></div>;
}
function SelfUnlink({apartment, onDone}) {
  const [open,setOpen]=useState(false),[reason,setReason]=useState(''),[slide,setSlide]=useState(0);
  const action=useCrmAction();
  if(apartment.membership.role==='owner') return <Panel title="Hủy liên kết căn hộ"><p className="mc-muted">Chủ hộ chính cần liên hệ BQL để chuyển chủ hộ trước khi hủy liên kết.</p></Panel>;
  return <Panel title="Hủy liên kết căn hộ">
    {!open?<Button danger secondary onClick={()=>setOpen(true)}>Hủy liên kết với căn hộ này</Button>:<form className="mc-form" onSubmit={e=>{e.preventDefault();if(slide===100&&reason.trim().length>=3)action.run('apartments/'+apartment.id+'/unlink','POST',{reason:reason.trim(),confirmed:true},onDone);}}>
      <p>Quyền truy cập và thẻ của bạn tại căn hộ này sẽ bị thu hồi ngay. Căn hộ khác và phiếu biểu quyết cũ không bị thay đổi.</p>
      <label>Lý do hủy liên kết<textarea required rows={3} minLength={3} maxLength={1000} value={reason} onChange={e=>{setReason(e.target.value);setSlide(0);}}/></label>
      <label className="mc-unlink-slider">Kéo sang phải để xác nhận<input type="range" min="0" max="100" step="1" value={slide} disabled={reason.trim().length<3||action.busy} onChange={e=>setSlide(Number(e.target.value))}/><span>{slide===100?'Đã xác nhận':'→ Kéo đến cuối'}</span></label>
      <Feedback error={action.error}/><div className="mc-actions"><Button secondary disabled={action.busy} onClick={()=>{setOpen(false);setSlide(0);setReason('');}}>Hủy thao tác</Button><Button danger type="submit" disabled={slide!==100||reason.trim().length<3||action.busy}>Hủy liên kết</Button></div>
    </form>}
  </Panel>;
}
function CardDetails({ card: c, navigate }) {
  const own=c.is_own_card===true;
  const canManage=c.can_manage_card===true;
  const resident=c.type==='resident'||c.type==='motorcycle';
  const motorcycle=residentCardHasMotorcycle(c);
  return <>
      <div className="mc-heading"><strong>{CARD_TYPE_LABELS[c.type==='motorcycle'?'resident':c.type] ?? c.type}</strong><div className="mc-tags"><span className={'mc-status mc-status--'+(c.effective_status ?? c.status)}>{CARD_STATUS_LABELS[c.effective_status ?? c.status] ?? c.status}</span>{cardReplacementLabel(c)&&<span className="mc-tag mc-tag--replacement">{cardReplacementLabel(c)}</span>}</div></div>
      <p className="mc-muted">{c.apartment_code}{c.user_name ? ' · '+c.user_name : c.holder_role ? ' · '+(ROLE_LABELS[c.holder_role] ?? c.holder_role) : ''}{c.household_member_id ? ' · Chưa có Zalo' : ''}</p>
      {resident && <>{c.type==='resident' && own && c.membership_id ? <FaceUpload card={c}/> : <p className="mc-muted">FaceID: {c.has_face_image?'Đã có ảnh':'Chưa có ảnh'}</p>}</>}
      <dl className="mc-kv"><dt>Mã thẻ</dt><dd>{c.code ?? 'Chưa cấp'}</dd>
        {resident && <><dt>Xe máy tích hợp</dt><dd>{motorcycle?'Có':'Không'}</dd>{motorcycle && <><dt>Loại xe máy</dt><dd>{c.motorcycle_type || 'Chưa ghi nhận'}</dd></>}</>}
        {(!resident || motorcycle) && <>{c.plate && <><dt>Biển số</dt><dd>{c.plate}</dd></>}{(c.brand || c.model || c.color) && <><dt>Thông tin xe</dt><dd>{[c.brand,c.model,c.color].filter(Boolean).join(' · ')}</dd></>}</>}
        {resident && motorcycle && c.parking_position && <><dt>Vị trí đỗ xe máy</dt><dd>{c.parking_position}</dd></>}
        {c.type === 'car' && <><dt>Ô xe ô tô</dt><dd>{c.parking_position ? (c.status === 'pending' ? 'Đề nghị: '+c.parking_position : c.parking_position) : 'Chưa được cấp ô xe'}</dd></>}
        <dt>Ngày cấp</dt><dd>{fmtDateTime(c.issued_at)}</dd><dt>Hạn thẻ</dt><dd>{c.valid_until ? fmtDate(c.valid_until) : 'Không ghi hạn'}</dd></dl>
      {canManage && ['active','locked'].includes(c.status) && <Button secondary danger onClick={()=>navigate(cardServiceRoute(c.apartment_id,'lost',c.id))}>Báo mất</Button>}
      {canManage && c.status==='lost' && !c.replacement_state && <Button secondary onClick={()=>navigate(cardServiceRoute(c.apartment_id,'replacement',c.id))}>Yêu cầu cấp lại</Button>}
  </>;
}
function CardRows({cards,onSelect}) {
  if (!cards.length) return <p className="mc-muted">Chưa có thẻ.</p>;
  return <div className="mc-card-rows">{cards.map(c=><button type="button" className="mc-card-row" key={c.id} onClick={()=>onSelect(c.id)}>
    <span className="mc-card-row-icon"><Icon name={c.type==='car'?'carCard':'residentCard'}/></span>
    <span className="mc-card-row-main"><strong>{c.code || 'Chưa cấp mã thẻ'}</strong><small>{c.user_name || ROLE_LABELS[c.holder_role] || 'Thành viên'}{c.is_own_card?' · Bạn':''}{c.plate && (c.type==='car'||residentCardHasMotorcycle(c))?' · '+c.plate:''}</small><span className="mc-tags">{residentCardHasMotorcycle(c)&&<span className="mc-tag">Có xe máy</span>}<span className={'mc-status mc-status--'+(c.effective_status??c.status)}>{CARD_STATUS_LABELS[c.effective_status??c.status]??c.status}</span>{cardReplacementLabel(c)&&<span className="mc-tag mc-tag--replacement">{cardReplacementLabel(c)}</span>}</span></span>
    <Icon name="back" className="mc-chevron"/>
  </button>)}</div>;
}
const glpiApartmentLabels={layout:'Layout',loai_hinh:'Loại hình',so_phieu_bieu_quyet:'Số phiếu biểu quyết',so_phong_ngu:'Số phòng ngủ',thap:'Tháp',dien_tich_thong_thuy:'Diện tích thông thuỷ (m²)',dien_tich_tim_tuong:'Diện tích tim tường (m²)',tong_dien_tich_o_xe:'Tổng diện tích ô xe (m²)'};
function GlpiApartmentDetails({ snapshot }) {
  if(!snapshot)return null;
  const fields=Object.entries(snapshot.fields??{}).filter(([key,value])=>glpiApartmentLabels[key]&&value!=null&&value!=='');
  if(!fields.length)return null;
  return <Panel title="Thông tin căn hộ">{snapshot.remote_code&&snapshot.remote_code!==snapshot.code&&<p className="mc-muted">Mã căn hộ: {snapshot.remote_code}</p>}<dl className="mc-kv">{fields.map(([key,value])=><Fragment key={key}><dt>{glpiApartmentLabels[key]}</dt><dd>{value}</dd></Fragment>)}</dl><p className="mc-muted">Cập nhật · {fmtDateTime(snapshot.checked_at)}</p></Panel>;
}
function Apartment({ id, navigate }) {
  const resource = useCrmResource(`apartments/${id}`);
  const action = useCrmAction();
  const [invitationVersion,setInvitationVersion] = useState(0);
  return <State resource={resource}>{a => <>
    <Panel title={<ApartmentCode code={a.code}/>} action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
      <p className="mc-muted">Tòa {a.building} · Tầng {a.floor} · {a.bedrooms}PN</p>
      <Capacity capacity={a.capacity} count={a.member_count} pending={a.pending_invitation_count} expired={a.expired_invitation_count} linked={a.linked_member_count} offline={a.offline_member_count} total={a.total_member_count}/>
      <p className="mc-muted">Bắt đầu liên kết: {fmtDateTime(a.membership.starts_at)}</p>
      {a.membership.valid_until && <p className="mc-muted">Hạn liên kết: {fmtDate(a.membership.valid_until)}</p>}
    </Panel>
    <GlpiApartmentDetails snapshot={a.glpi_apartment}/>
    <Panel title={`Thành viên trong căn hộ (${memberCapacitySummary(a).linked + memberCapacitySummary(a).offline})`}>
      <Feedback error={action.error}/>
      {a.members.map(m => <div className="mc-row" key={m.id}>
        <div><strong>{m.name}</strong>{m.id === a.membership.id && <span className="mc-tag mc-tag--self">Bạn</span>}<small><Role value={m.role}/>{m.role === 'owner' && <span className="mc-tag mc-tag--self">{Number(m.is_residing ?? 1) ? 'Đang ở' : 'Không ở tại căn'}</span>}{m.relationship && <span className="mc-tag mc-tag--self">{RELATIONSHIP_LABELS[m.relationship]}</span>}</small></div>
        {a.can_manage_members && m.can_remove && <ConfirmAction busy={action.busy} label="Trả căn" message="Lưu lịch sử rời căn và xóa thẻ, mã mời, yêu cầu xác minh tại căn này? Phiếu đã gửi và tài khoản Zalo vẫn được giữ." onConfirm={() => action.run(`apartments/${id}/members/${m.id}`,'DELETE',undefined,resource.reload)}/>}
      </div>)}
      <HiddenRoles counts={a.hidden_role_counts}/>
      <HouseholdMembers apartment={id} members={(a.household_members ?? []).filter(m=>!isPhoneInvitation(m))} canManage={a.can_manage_members} canChooseRole={a.membership.role==='owner'} roleSlots={a.role_slots} full={a.member_count >= a.capacity} onChanged={resource.reload} onInvitationCreated={() => setInvitationVersion(v => v + 1)}/>
      {a.can_manage_members && phoneInvitationRows(a).length > 0 && <><h3>Lời mời giữ chỗ ({phoneInvitationRows(a).length})</h3><HouseholdMembers apartment={id} members={phoneInvitationRows(a)} canManage={a.can_manage_members} roleSlots={a.role_slots} full={a.member_count >= a.capacity} showAdd={false} onChanged={resource.reload}/></>}
      {!a.can_manage_members && <p className="mc-muted">Bạn có thể xem danh sách thành viên. Chỉ người quản lý căn hộ được thêm thành viên.</p>}
    </Panel>
    {a.membership.role === 'owner' && <OwnerPhoneRequests apartment={id} reload={resource.reload}/>}
    {a.can_manage_members && <InvitationPanel key={invitationVersion} apartment={id} full={a.member_count >= a.capacity}/>}
    <SelfUnlink apartment={a} onDone={()=>navigate('minicrm')}/>
    <Button secondary onClick={() => navigate('minicrm')}>Xem tất cả căn hộ</Button>
  </>}</State>;
}
function Verifications({id,navigate,profile}) {
  const [page,setPage] = useState(1);
  const [notice,setNotice] = useState('');
  const [formError,setFormError] = useState('');
  const resource = useCrmResource(`verifications?page=${page}${id ? '&apartment_id='+id : ''}`);
  const options = useCrmResource('verification-apartments'+(id?'?apartment_id='+id:''));
  const action = useCrmAction();
  const linked = crmApartments(profile);
  const apartments = (options.payload?.data ?? []).filter(a=>!linked.some(e=>String(e.apartment.id)===String(a.id)));
  const selected = verificationApartment(apartments,id);
  const role=selected?.assigned_role;
  const blocked = selected?.verification_state === 'link_blocked';
  const pending = selected?.verification_state === 'pending';
  return <>
    {(!linked.length || apartments.length>0) && !linked.some(e=>String(e.apartment.id)===String(id)) && <Panel title="Yêu cầu xác minh căn hộ" action={<Button secondary disabled={action.busy} onClick={()=>{options.reload();resource.reload();action.clearError();}}>Làm mới</Button>}>
      <form className="mc-form" noValidate onSubmit={e => {
        e.preventDefault();
        const form = e.currentTarget;
        const fields = Object.fromEntries(new FormData(form));
        setNotice('');
        setFormError('');
        if (!selected || !role || selected.verification_state !== 'available') {setFormError('Căn hộ hiện tại chưa đủ điều kiện gửi xác minh.');return;}
        action.run('verifications','POST',{apartment_id:selected.id,note:fields.note.trim() || undefined}, v => {setNotice(v?.glpi_ticket_id ? `Đã gửi yêu cầu xác minh đến BQL. Mã yêu cầu #${v.glpi_ticket_id}.` : 'Đã gửi yêu cầu xác minh đến BQL.');form.reset();setPage(1);resource.reload();options.reload();});
      }}>
        {selected ? <div><ApartmentCode code={selected.code}/><p className="mc-muted">{selected.is_active===false||selected.is_active===0?'Căn hộ chưa kích hoạt. Admin sẽ duyệt và kích hoạt nếu đủ điều kiện.':'Yêu cầu áp dụng cho căn hộ này. BQL kiểm tra trước khi cấp quyền.'}</p></div> : <p className="mc-muted">{options.loading?'Đang kiểm tra căn hộ…':'Mở căn hộ cần xác minh từ mục Căn hộ.'}</p>}
        {!selected&&!options.loading&&<Button secondary onClick={()=>navigate('minicrm')}>Về căn hộ của tôi</Button>}
        {options.error && <Feedback error={options.error}/>}
        {!options.loading && !options.error && !apartments.length && <p className="mc-muted">Bạn chưa có căn hộ được cấp. Vui lòng liên hệ BQL hoặc chủ hộ để liên kết căn hộ trước.</p>}
        {blocked && <p role="status">Yêu cầu đã được duyệt. Vui lòng chờ BQL hoàn tất liên kết, không cần gửi lại.</p>}
        {pending && <p role="status">Căn hộ này đã có yêu cầu đang chờ BQL duyệt.</p>}
        {role?<div><p className="mc-muted">Vai trò đã được BQL cấp</p><Role value={role}/></div>:selected&&<p className="mc-muted">Chưa có vai trò quản lý được BQL cấp. Vui lòng liên hệ BQL hoặc nhận lời mời liên kết.</p>}
        {role === 'tenant_representative' && <p className="mc-muted">Thời điểm gửi yêu cầu được ghi tự động.</p>}
        <label>Ghi chú cho BQL<textarea name="note" maxLength={1000} rows={3} placeholder="Không nhập số giấy tờ nhạy cảm."/></label>
        <Feedback error={formError || action.error}/>{notice && <p role="status">{notice}</p>}<Button type="submit" disabled={action.busy || options.loading || !!options.error || !selected || !role || selected.verification_state !== 'available'}>Gửi xác minh</Button>
      </form>
    </Panel>}
    <Panel title="Lịch sử xác minh" action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
      <State resource={resource}>{(items,payload) => <>
        {!items.length && <p className="mc-muted">Chưa có yêu cầu.</p>}
        {items.map(v => <div key={v.id} className="mc-card"><div className="mc-heading"><strong>{v.apartment_code}</strong><span className="mc-status">{VERIFICATION_STATUS_LABELS[v.status]}</span></div><Role value={v.role}/><TicketProgress stage={verificationProgress(v)} statusLabel={v.resident_closed_at?'Đã đóng':undefined}/><p className="mc-muted">{fmtDateTime(v.created_at)}</p>{v.link_status === 'blocked' && <p className="mc-muted">Đã duyệt yêu cầu, chờ BQL hoàn tất liên kết. Vai trò hiện tại chưa thay đổi.</p>}{v.glpi_ticket_id ? <p className="mc-muted">Mã yêu cầu #{v.glpi_ticket_id}</p> : v.glpi_sync_status && <p className="mc-muted">Yêu cầu đang chờ tiếp nhận.</p>}{v.decision_note && <p>{v.decision_note}</p>}<ResidentTicketClosure request={v} stage={verificationProgress(v)} reload={resource.reload}/></div>)}
        <PageNav page={page} setPage={setPage} payload={payload}/>
      </>}</State>
    </Panel>
  </>;
}
function BallotForm({ session, unit, reload }) {
  const [choice,setChoice] = useState('');
  const [confirm,setConfirm] = useState(false);
  const action = useCrmAction();
  if (unit.has_voted) return <p className="mc-status mc-status--active">{unit.code ? `Căn hộ ${unit.code} đã bỏ phiếu` : 'Bạn đã bỏ phiếu'}</p>;
  return <form className="mc-form mc-ballot" onSubmit={e => {e.preventDefault(); if (!choice) return; if (!confirm) {setConfirm(true);return;} action.run(`voting-sessions/${session.id}/ballots`, 'POST', {option_id:Number(choice), ...(unit.code ? {apartment_id:unit.id} : {})}, reload);}}>
    {unit.code && <ApartmentCode code={unit.code}/>}
    {session.options.map(o => <label className="mc-ballot-option" key={o.id}><input type="radio" name={`vote-${session.id}-${unit.id}`} checked={String(o.id) === choice} disabled={action.busy || confirm} onChange={() => {setChoice(String(o.id));setConfirm(false);}}/><span>{o.label}{o.description && <small>{o.description}</small>}</span></label>)}
    <Feedback error={action.error}/>
    {confirm && <p className="mc-muted">Xác nhận gửi phiếu? Phiếu đã gửi không thể thay đổi.</p>}
    <div className="mc-actions">{confirm && <Button secondary disabled={action.busy} onClick={() => setConfirm(false)}>Quay lại</Button>}<Button type="submit" disabled={!choice || action.busy}>{action.busy ? 'Đang gửi…' : confirm ? 'Xác nhận gửi phiếu' : 'Gửi phiếu'}</Button></div>
  </form>;
}
function Voting({ profile, refreshProfile }) {
  const [page,setPage] = useState(1);
  const resource = useCrmResource(`voting-sessions?page=${page}`);
  return <Panel title="Đợt biểu quyết đủ điều kiện" action={<Button secondary onClick={refreshProfile} disabled={resource.loading}>Làm mới</Button>}>
    {resource.error && <p className="mc-muted">{resource.errorStatus ? `Mã lỗi API: ${resource.errorStatus}` : 'Chưa tải được danh sách từ máy chủ.'}</p>}
    <State resource={resource}>{(items,payload) => <>
      {!items.length && <div className="mc-card"><strong>Chưa có đợt biểu quyết</strong><p className="mc-muted">Tài khoản Zalo đã xác thực được tham gia các đợt theo tài khoản. Đợt theo căn hộ cần liên kết hợp lệ.</p></div>}
      {items.map(v => <div className="mc-card" key={v.id}><div className="mc-heading"><strong>{v.title}</strong><span className={'mc-status'+(v.is_open ? ' mc-status--active' : '')}>{v.published_at ? 'Đã công bố' : v.is_open ? 'Đang mở' : 'Đã đóng'}</span></div>{v.description && <p>{v.description}</p>}<p className="mc-muted">Mở: {fmtDateTime(v.opens_at)}{v.closes_at ? ` · Đóng: ${fmtDateTime(v.closes_at)}` : ' · BQT chủ động đóng'}</p>
      {v.type ? <><p className="mc-muted">{v.vote_unit === 'apartment' ? 'Một phiếu mỗi căn hộ. Người quản lý gửi trước sẽ đại diện cho căn.' : 'Một phiếu mỗi tài khoản.'} Phiếu kín.</p>
        {v.is_open ? (v.units.length ? v.units.map(unit => <BallotForm key={unit.id} session={v} unit={unit} reload={resource.reload}/>) : <p className="mc-muted">Bạn có thể xem đợt này nhưng chỉ người quản lý căn hộ được gửi phiếu.</p>) : v.results ? <div className="mc-results"><strong>Kết quả biểu quyết</strong><p className="mc-muted">{v.results.voted_count}/{v.results.eligible_count} đã gửi phiếu</p>{v.results.options.map(o => <div key={o.id} className="mc-capacity"><div className="mc-heading"><span>{o.label}</span><strong>{o.votes} phiếu ({v.results.voted_count ? (100*o.votes/v.results.voted_count).toFixed(1) : '0'}%)</strong></div><progress value={o.votes} max={v.results.voted_count || 1}/></div>)}</div> : <p className="mc-muted">Đã đóng. Chờ BQT công bố kết quả.</p>}
      </> : <p className="mc-muted">Đợt thông tin, không có phiếu.</p>}</div>)}
      <PageNav page={page} setPage={setPage} payload={payload}/>
    </>}</State>
  </Panel>;
}

function HiddenRoles({ counts }) {
  return Object.entries(counts ?? {}).map(([role,count]) => <div className="mc-row" key={role}><div><Role value={role}/><small>{count} thành viên · thông tin riêng tư</small></div></div>);
}

function IncomingInvitations({ reload }) {
  const resource = useCrmResource('invitations/incoming');
  const action = useCrmAction();
  return <State resource={resource}>{items => items.length ? <Panel title="Lời mời dành cho bạn">
    <Feedback error={action.error}/>
    {items.map(i => <div className="mc-card" key={i.id}>
      <ApartmentCode code={i.apartment_code}/>
      <p>Vai trò: {ROLE_LABELS[i.invited_role??'resident']}{ i.relationship && i.relationship !== "other" ? " · "+RELATIONSHIP_LABELS[i.relationship] : "" }</p><p className="mc-muted">Hạn: {fmtDateTime(i.expires_at)}</p>{i.invited_valid_until && <p>Hạn ủy quyền: {fmtDateTime(i.invited_valid_until)}</p>}
            {i.message && <p style={{whiteSpace:'pre-wrap'}}>{i.message}</p>}
      <div className="mc-actions">
        {i.offer_id && <Button secondary disabled={action.busy} onClick={()=>action.run('phone-offers/'+i.offer_id+'/decision','POST',{decision:'reject'},()=>{resource.reload();reload();})}>Từ chối</Button>}
        <Button disabled={action.busy} onClick={() => action.run(i.offer_id?'phone-offers/'+i.offer_id+'/decision':'invitations/'+i.id+'/accept','POST',i.offer_id?{decision:'accept'}:{},()=>{resource.reload();reload();})}>{i.invited_role && i.invited_role!=='resident'?'Gửi yêu cầu tham gia':'Đồng ý tham gia'}</Button>
      </div>
    </div>)}
  </Panel> : null}</State>;
}
function InvitationStatus({ member }) {
  const {status,label} = memberInvitationStatus(member);
  return <span className={'mc-status mc-invitation-status mc-status--'+status}>{label}</span>;
}
function MemberSlots({ id, navigate }) {
  const resource = useCrmResource('apartments/'+id);
  const action = useCrmAction();
  const [slot,setSlot] = useState(null);
  const [localInvite,setLocalInvite] = useState(null);
  const [notice,setNotice] = useState('');
  const [phoneError,setPhoneError] = useState('');
  const detailRef = useRef(null);
  useEffect(()=>{if(resource.loading) setLocalInvite(null);},[resource.loading]);
  useEffect(()=>{
    if (slot !== null && detailRef.current) {
      detailRef.current.scrollIntoView?.({block:'nearest',behavior:'smooth'});
    }
  },[slot]);

  return <State resource={resource}>{a => {
    const canManage=a.can_manage_members===true;
    const free = Math.max(0,a.capacity-a.member_count);
    const slots = buildMemberSlots(a).filter(item=>canManage||item.kind!=='empty'&&!(item.kind==='household'&&isPhoneInvitation(item.member)));
    const selectedSlot = slots.find(item => item.key===slot);
    const detail = selectedSlot?.member;
    return <>
      <Panel title="Danh sách thành viên" action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
        <Capacity count={a.member_count} pending={a.pending_invitation_count} expired={a.expired_invitation_count} linked={a.linked_member_count} offline={a.offline_member_count} capacity={a.capacity} total={a.total_member_count}/>
        {!canManage && <p className="mc-muted">Danh sách thành viên căn hộ · Chỉ xem</p>}
        <div className="mc-slots" aria-label="Vị trí thành viên trong căn hộ">
          {slots.map(item => {
            const m = item.kind==='household' && item.member.id===localInvite ? {...item.member,invitation_status:'code_pending'} : item.member;
            const empty = item.kind==='empty';
            const self = item.kind==='member' && String(m.id)===String(a.membership.id);
            const roleName = ROLE_LABELS[item.role] ?? 'Cư dân';
            const name = item.kind==='hidden' ? roleName : m?.name ?? 'Thành viên';
            return <Fragment key={item.key}><button className={'mc-slot '+(empty?'mc-slot--empty':'mc-slot--occupied')} aria-pressed={slot===item.key} type="button" disabled={action.busy} onClick={()=>{setSlot(slot===item.key?null:item.key);action.clearError();setNotice('');setPhoneError('');}}>
              <span className="mc-slot-icon"><Icon name={empty?'plus':'user'}/></span>
              {empty ? <><strong>Thêm thành viên</strong><small>Slot trống</small></> : <>
                <strong className="mc-slot-name">{name}</strong>
                <Role value={item.role}/>
                {item.kind==='household' ? <InvitationStatus member={m}/> : item.kind==='hidden' ? <small>Thông tin riêng tư</small> : <><span className='mc-status mc-status--active'>Đã liên kết</span><small>{m.role==='owner'&&!Number(m.is_residing)?'Không ở tại căn':self?'Bạn · Xem chi tiết':'Xem chi tiết'}</small></>}
              </>}
            </button>
            {canManage && slot===item.key && empty && free > 0 && <form key={slot} className="mc-form mc-inline-slot" onSubmit={e=>{
          e.preventDefault(); const data=Object.fromEntries(new FormData(e.currentTarget));
          if (!/^(?:0|84)[0-9]{9}$/.test(data.phone)) {setPhoneError('Nhập 10 số bắt đầu bằng 0 hoặc 11 số bắt đầu bằng 84.');return;}
          setPhoneError('');
          action.run('apartments/'+id+'/phone-invitations','POST',{phone:data.phone,message:data.message.trim(),...invitationRolePayload(data)},()=>{
            setSlot(null);setNotice('Đã gửi lời mời, đang chờ người nhận xác nhận.');resource.reload();
          });
        }}>
          <h3>Thêm thành viên</h3>
          <div className="mc-heading"><ApartmentCode code={a.code}/></div>
          <InvitationRoleFields canChoose={a.membership.role==='owner'} roleSlots={a.role_slots}/>
          <label>Số điện thoại<input name="phone" type="tel" inputMode="numeric" required maxLength={11} pattern="(?:0|84)[0-9]{9}" placeholder="0912345678" autoComplete="off" onChange={()=>setPhoneError('')}/></label>
          <label>Lời mời (không bắt buộc)<textarea name="message" maxLength={1000} rows={3} placeholder="Nhập lời mời tham gia căn hộ"/></label>
          <Feedback error={phoneError || action.error}/>
          <div className="mc-actions"><Button secondary disabled={action.busy} onClick={()=>setSlot(null)}>Hủy</Button><Button type="submit" disabled={action.busy}>Gửi lời mời</Button></div>
        </form>}
            </Fragment>;
          })}
        </div>
        {notice && <p role="status">{notice}</p>}
        {selectedSlot && selectedSlot.kind !== 'empty' && <div className="mc-card mc-member-detail" ref={detailRef} key={slot}>
          <div className="mc-heading"><h3>Chi tiết thành viên</h3><Button secondary onClick={()=>setSlot(null)}>Đóng</Button></div>
          {selectedSlot.kind==='hidden' ? <><Role value={selectedSlot.role}/><p className="mc-muted">Thông tin cá nhân của chủ hộ và đồng sở hữu được bảo mật. Bạn chỉ được xem số lượng.</p></> : selectedSlot.kind==='household' ? <>
            <HouseholdMembers apartment={id} members={[detail.id===localInvite ? {...detail,invitation_status:'code_pending'} : detail]} canManage={a.can_manage_members} canChooseRole={a.membership.role==='owner'} roleSlots={a.role_slots} full={free===0} showAdd={false} onChanged={()=>{setSlot(null);resource.reload();}} onInvitationCreated={householdId=>{setLocalInvite(householdId);}} onInvitationClosed={resource.reload}/>
            {a.membership.role === 'owner' && detail.id!==localInvite && memberInvitationStatus(detail).status==='waiting_approval' && <OwnerPhoneRequests apartment={id} householdId={detail.id} reload={resource.reload}/>}
          </> : <>
            <strong>{detail.name}</strong>
            <div className="mc-tags"><Role value={detail.role}/>{String(detail.id)===String(a.membership.id) && <span className="mc-tag mc-tag--self">Bạn</span>}</div>
            <dl className="mc-kv">
              <dt>Quan hệ</dt><dd>{RELATIONSHIP_LABELS[detail.relationship] ?? '—'}</dd>
              <dt>Ở tại căn</dt><dd>{detail.role==='owner'&&!Number(detail.is_residing)?'Không':'Có'}</dd>
              <dt>Bắt đầu</dt><dd>{detail.starts_at?fmtDateTime(detail.starts_at):'—'}</dd>
              <dt>Hạn liên kết</dt><dd>{detail.valid_until?fmtDateTime(detail.valid_until):'Không ghi hạn'}</dd>
            </dl>
            <Feedback error={action.error}/>
            {canManage && detail.can_remove && <ConfirmAction label="Trả căn" message="Gỡ thành viên và lưu lịch sử trả căn?" busy={action.busy} onConfirm={()=>action.run('apartments/'+id+'/members/'+detail.id,'DELETE',undefined,()=>{setSlot(null);resource.reload();})}/>}
          </>}
        </div>}
      </Panel>
      <Button secondary onClick={()=>navigate(apartmentRoute(id))}>Chi tiết căn hộ</Button>
    </>;
  }}</State>;
}
function CardQuotaBar({quota}) {
  const q=cardQuotaSummary(quota);
  if(!q)return null;
  const segments=Math.min(q.limit,30);
  return <div className="mc-card-quota">
    <div className="mc-heading"><h3>Hạn mức thẻ cư dân</h3><strong>{q.used}/{q.limit}</strong></div>
    {q.limit>0 && <div className="mc-quota-slots" role="progressbar" aria-label="Hạn mức thẻ cư dân đã dùng" aria-valuemin={0} aria-valuemax={q.limit} aria-valuenow={q.filled} aria-valuetext={q.used+' trên '+q.limit+' thẻ, còn '+q.available} style={{gridTemplateColumns:'repeat('+segments+', minmax(0, 1fr))'}}>
      {Array.from({length:segments},(_,i)=><span key={i} className={i<Math.ceil(q.filled*segments/q.limit)?'mc-quota-used':''} aria-hidden="true"/>)}
    </div>}
    <small className="mc-muted">{q.used} đã dùng · {q.available} còn lại</small>
  </div>;
}

function ApartmentCardSection({ id, navigate, showApartmentCode }) {
  const [selected,setSelected]=useState(null);
  const resource=useCrmResource('apartments/'+id);
  return <State resource={resource}>{a=>{
    const cards=apartmentVisibleCards(a);
    const groups=apartmentCardGroups(cards);
    const card=cards.find(c=>String(c.id)===String(selected));
    const canRequest=a.membership.role==='resident'||(a.can_manage_cards===true&&['owner','co_owner','tenant_representative'].includes(a.membership.role));
    return <Panel>
      {showApartmentCode && <div className="mc-tags"><ApartmentCode code={a.code}/></div>}
      {card ? <>
        <div className="mc-heading"><Button secondary onClick={()=>setSelected(null)}>← Danh sách thẻ</Button><Button secondary onClick={resource.reload}>Làm mới</Button></div>
        <CardDetails key={card.id} card={card} navigate={navigate}/>
      </> : <>
        <div className="mc-heading"><h2>Danh sách thẻ</h2><Button secondary onClick={resource.reload}>Làm mới</Button></div>
        {a.can_manage_cards===true && <CardQuotaBar quota={a.card_quota}/>}
        {[['resident','Thẻ cư dân'],['car','Thẻ ô tô']].map(([type,label])=><section className="mc-card-group" key={type}>
          <div className="mc-heading"><h3>{label} ({groups[type].length})</h3>{canRequest&&<Button secondary onClick={()=>navigate(cardServiceRoute(id,type))}>Yêu cầu cấp thẻ</Button>}</div>
          <CardRows cards={groups[type]} onSelect={setSelected}/>
        </section>)}
      </>}
    </Panel>;
  }}</State>;
}
function ApartmentCardsTab({profile,id,navigate}) {
  const linked=crmApartments(profile);
  const actualId=id??(linked.length?String(linked[0].apartment.id):null);
  if(actualId && !linked.some(e=>String(e.apartment.id)===String(actualId)))return <Panel><p>Bạn không còn quyền xem thẻ căn hộ này.</p><Button secondary onClick={()=>navigate(apartmentCardsRoute())}>Chọn căn hộ</Button></Panel>;
  if(!linked.length)return <Panel><p>Chưa có căn hộ liên kết.</p></Panel>;
  return <>
    {linked.length>1&&<Panel title="Chọn căn hộ"><nav className="mc-apartment-tabs" aria-label="Chọn căn hộ">{linked.map(e=><button type="button" key={e.apartment.id} className="mc-apartment-tab" aria-pressed={String(e.apartment.id)===String(actualId)} onClick={()=>navigate(apartmentCardsRoute(e.apartment.id))}><strong>{e.apartment.code}</strong><small>{ROLE_LABELS[e.membership.role]}</small></button>)}</nav></Panel>}
    {actualId&&<ApartmentCardSection key={actualId} id={actualId} navigate={navigate} showApartmentCode={linked.length===1}/>}
  </>;
}

// The issuance form belongs to Yêu cầu dịch vụ, not apartment management.
export function CardServiceRequest({id,type,navigate,refreshSummary,onBack}) {
  const resource=useCrmResource('apartments/'+id, /^[1-9]\d*$/.test(String(id??'')));
  const services='service-requests?new=1&apartment_id='+encodeURIComponent(id??'');
  if(!/^[1-9]\d*$/.test(String(id??'')))return <div className="mc"><Panel><p>Vui lòng chọn căn hộ trước khi yêu cầu cấp thẻ.</p><Button onClick={()=>navigate('service-requests?new=1')}>Chọn dịch vụ</Button></Panel></div>;
  return <div className="mc"><State resource={resource}>{a=>{
    const manager=a.can_manage_cards===true&&['owner','co_owner','tenant_representative'].includes(a.membership.role);
    if(!manager&&a.membership.role!=='resident')return <Panel><p>Bạn chưa được cấp quyền sử dụng dịch vụ cấp thẻ của căn hộ này.</p><Button secondary onClick={onBack??(()=>navigate(services))}>Quay lại dịch vụ</Button></Panel>;
    return <Panel title={type==='resident'?'Yêu cầu cấp thẻ cư dân':type==='car'?'Yêu cầu cấp thẻ ô tô':'Yêu cầu cấp thẻ'}>
      <div className="mc-tags"><ApartmentCode code={a.code}/><Role value={a.membership.role}/></div>
      {manager&&type!=='car'&&<CardQuotaBar quota={a.card_quota}/>}
      <RequestCard apartment={id} membership={a.membership} members={manager?a.members:a.members.filter(m=>String(m.id)===String(a.membership.id))} householdMembers={manager?(a.household_members??[]):[]} parkingSpaces={a.parking_spaces??[]} allowedTypes={['resident','car'].includes(type)?[type]:['resident','car']} onDone={()=>{refreshSummary?.();navigate('requests?apartment_id='+id);}}/>
      <Button secondary onClick={onBack??(()=>navigate(services))}>Quay lại dịch vụ</Button>
    </Panel>;
  }}</State></div>;
}
// The card detail only links here; confirmation and ticket creation occur in Yêu cầu.
export function CardActionRequest({id,cardId,kind,navigate,refreshSummary}) {
  const valid=/^[1-9]\d*$/.test(String(id??''))&&/^[1-9]\d*$/.test(String(cardId??''));
  const resource=useCrmResource('apartments/'+id,valid);
  const action=useCrmAction();
  const lost=kind==='lost';
  const title=lost?'Báo mất thẻ':'Yêu cầu cấp lại thẻ';
  const back=()=>navigate(apartmentCardsRoute(id));
  if(!valid)return <div className="mc"><Panel><p>Không xác định được thẻ.</p><Button secondary onClick={()=>navigate(apartmentCardsRoute())}>Danh sách thẻ</Button></Panel></div>;
  return <div className="mc"><State resource={resource}>{a=>{
    const c=apartmentVisibleCards(a).find(card=>String(card.id)===String(cardId));
    const allowed=c?.can_manage_card===true&&(lost?['active','locked'].includes(c.status):c.status==='lost'&&!c.replacement_state);
    return <Panel title={title}>
      {!allowed?<p>Thẻ không còn phù hợp hoặc bạn không có quyền gửi yêu cầu này.</p>:<>
        <div className="mc-tags"><ApartmentCode code={a.code}/><Role value={a.membership.role}/></div>
        <dl className="mc-kv"><dt>Loại thẻ</dt><dd>{CARD_TYPE_LABELS[c.type==='motorcycle'?'resident':c.type]}</dd><dt>Mã thẻ</dt><dd>{c.code??'Chưa cấp'}</dd><dt>Trạng thái</dt><dd>{CARD_STATUS_LABELS[c.effective_status??c.status]}</dd></dl>
        <p>{lost?'Khi xác nhận, thẻ sẽ bị vô hiệu hóa và hệ thống tạo ticket báo mất. Không thể kích hoạt lại thẻ này.':'Hệ thống tạo ticket cấp thẻ mới thay thế thẻ đã mất. Thẻ cũ vẫn bị vô hiệu hóa.'}</p>
        <Feedback error={action.error}/>
        <Button danger={lost} disabled={action.busy} onClick={()=>action.run(lost?'cards/'+c.id+'/report-lost':'apartments/'+id+'/cards','POST',lost?{}:cardReplacementPayload(c),()=>{refreshSummary?.();navigate('requests?apartment_id='+id);})}>{action.busy?'Đang gửi…':lost?'Xác nhận báo mất':'Gửi yêu cầu cấp lại'}</Button>
      </>}
      <Button secondary disabled={action.busy} onClick={back}>Về danh sách thẻ</Button>
    </Panel>;
  }}</State></div>;
}
function requestSyncLabel(request) {
  if (request.sync_status==='synced') return 'Đã gửi yêu cầu';
  if (request.sync_status==='working') return 'Đang gửi yêu cầu';
  if (request.sync_status?.startsWith('uncertain_') || request.sync_status==='retry_update') return 'Đang chờ BQL kiểm tra đồng bộ';
  return 'Chờ tiếp nhận';
}
function RequestProgress({ request }) {
  if (!request) return null;
  return <small className="mc-muted">{request.ticket_id ? '#'+request.ticket_id+' · ' : ''}{requestSyncLabel(request)}</small>;
}
function MyCrmRequests({navigate,apartmentFilter,profile}) {
  const [page,setPage]=useState(1);
  const apartment=crmApartments(profile).find(a=>String(a.apartment.id)===apartmentFilter)?.apartment;
  const resource=useCrmResource('my-service-requests?page='+page+(apartment?'&apartment_id='+apartment.id:''));
  const kinds={verification:'Xác minh căn hộ',card_request:'Cấp thẻ',card_lost:'Báo mất thẻ',member_unlink:'Hủy liên kết căn hộ',member_removal:'Trả căn / xóa thành viên',member_change:'Phân loại cư dân'};
  return <Panel title={apartment?'Ticket căn hộ '+apartment.code:'Yêu cầu căn hộ của tôi'} action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
    <Button onClick={()=>navigate('service-requests?new=1'+(apartment?'&apartment_id='+apartment.id:''))}>+ Tạo ticket hỗ trợ</Button>
    <div className="mc-actions"><Button secondary onClick={()=>navigate('requests')}>Ticket hỗ trợ của tôi</Button>{apartment&&<Button secondary onClick={()=>navigate('minicrm/requests')}>Tất cả căn hộ</Button>}</div>
    <div className="mc-actions"><Button secondary onClick={()=>navigate('minicrm/verifications')}>Lịch sử xác minh</Button></div>
    <State resource={resource}>{(items,payload)=><>{!items.length&&<p className="mc-muted">Chưa có ticket MiniCRM của bạn.</p>}{items.map(t=><div className="mc-card" key={t.id}><div className="mc-heading"><strong>{kinds[t.kind]??'Yêu cầu căn hộ'}</strong>{t.apartment_code&&<ApartmentCode code={t.apartment_code}/>}</div><TicketProgress stage={t.workflow_stage} statusLabel={t.resident_closed_at?'Đã đóng':undefined}/><RequestProgress request={t}/><small className="mc-muted">Gửi {fmtDateTime(t.created_at)}</small><ResidentTicketClosure request={t} stage={t.workflow_stage} reload={resource.reload}/></div>)}<PageNav payload={payload} page={page} setPage={setPage}/></>}</State>
  </Panel>;
}
function ApartmentInvitations({ id }) {
  const resource = useCrmResource('apartments/'+id);
  return <State resource={resource}>{a => {
    if (!a.can_manage_members) return <Panel><p>Bạn không có quyền quản lý thành viên căn hộ này.</p></Panel>;
    const offers = phoneInvitationRows(a);
    return <>
      <Panel title={`Lời mời qua số điện thoại (${offers.length})`} action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
        <p className="mc-muted">Lời mời qua số điện thoại được xác nhận trực tiếp trong Mini App.</p>
        {offers.length === 0 ? <p className="mc-muted">Không có lời mời đang chờ.</p> : <HouseholdMembers apartment={id} members={offers} canManage={a.can_manage_members} canChooseRole={a.membership.role==='owner'} roleSlots={a.role_slots} full={a.member_count>=a.capacity} showAdd={false} onChanged={resource.reload}/>}
      </Panel>
      {a.membership.role==='owner' && <OwnerPhoneRequests apartment={id} reload={resource.reload}/>}
      <InvitationPanel apartment={id} full={a.member_count>=a.capacity} allowCreate={false} onChanged={resource.reload}/>
    </>;
  }}</State>;
}
function MembersPage({ profile, navigate, onApartmentContext }) {
  const linked = crmApartments(profile);
  const [selected,setSelected] = useState('');
  const [section,setSection] = useState('members');
  const current=linked.find(a=>String(a.apartment.id)===selected)??linked[0];
  const id=String(current?.apartment.id??'');
  const canManage=current?.can_manage_members===true;
  useEffect(()=>{onApartmentContext?.(id);},[id,onApartmentContext]);
  if (!id) return <Panel><p>Bạn chưa có căn hộ được liên kết.</p></Panel>;
  return <><Panel title={'Căn hộ ('+linked.length+')'}><nav className="mc-apartment-tabs" aria-label="Chọn căn hộ">{linked.map(a=><button className="mc-apartment-tab" type="button" aria-pressed={String(a.apartment.id)===id} key={a.apartment.id} onClick={()=>{setSelected(String(a.apartment.id));setSection('members');}}><strong>{a.apartment.code}</strong><small>{ROLE_LABELS[a.membership.role]}</small></button>)}</nav></Panel>{canManage&&<nav className="mc-tabs mc-management-tabs" aria-label="Quản lý căn hộ">{[['members','Thành viên'],['requests','Mời/xác nhận thành viên']].map(([key,label])=><button key={key} type="button" aria-pressed={section===key} onClick={()=>setSection(key)}>{label}</button>)}</nav>}{section==='requests'&&canManage?<ApartmentInvitations key={id} id={id}/>:<MemberSlots key={id} id={id} navigate={navigate}/>}</>;
}

export function MiniCrmPage({ route, apartmentFilter, navigate, session, onApartmentContext }) {
  // A single visibility lifecycle: the resource clears on hide and refreshes
  // on resume, rather than also restarting it through a separate state effect.
  const status = useCrmResource('me', crmAvailable(session));
  const [faceTarget,setFaceTarget]=useState(null);
  const [faceNotice,setFaceNotice]=useState('');
  const routeKey=route.section+':'+(route.id??'');
  const profile=status.payload?.data;
  const authorized=canSubmitFace(faceTarget,profile,status.loading);
  useEffect(()=>{
    if(faceTarget && (faceTarget.routeKey!==routeKey || !crmAvailable(session) || (!status.loading && profile && !authorized)))setFaceTarget(null);
  },[faceTarget,routeKey,session.status,status.loading,profile,authorized]);
  function openFace(card) {
    if(!profile||String(profile.id)!==String(card.user_id))return;
    setFaceNotice('');
    setFaceTarget({cardId:card.id,membershipId:String(card.membership_id),userId:String(profile.id),routeKey});
  }
  if (!crmAvailable(session)) return <div className="mc"><Panel><p>{session.status === 'loading' ? 'Đang xác minh tài khoản Zalo…' : 'Hãy mở ứng dụng trong Zalo để sử dụng Mini CRM.'}</p></Panel></div>;
  const selected = route.section==='apartment' ? 'apartments' : route.section;
  return <div className="mc">{faceNotice&&<p role="status">{faceNotice}</p>}<FaceUploadContext.Provider value={openFace}><State resource={status}>{profile => profile.system_active !== true ? <InactiveNotice reload={status.reload}/> : <>
    {route.section !== 'members' && <nav className="mc-tabs" aria-label="Quản lý căn hộ">
      {[['apartments','Căn hộ',route.id&&crmApartments(profile).some(a=>String(a.apartment.id)===String(route.id))?apartmentRoute(route.id):'minicrm'],['cards','Thẻ',apartmentCardsRoute(route.id)],['verifications',crmApartments(profile).length?'Lịch sử':'Xác minh',route.id?verificationRoute(route.id):'minicrm/verifications'],['voting','Biểu quyết','minicrm/voting']].map(([key,label,path]) => <button key={key} type="button" aria-pressed={selected === key} onClick={() => navigate(path)}>{label}</button>)}
    </nav>}
    {route.section === 'members' && <MembersPage profile={profile} navigate={navigate} onApartmentContext={onApartmentContext}/>}
    {route.section==='apartments' && <Apartments navigate={navigate} resource={status}/>}
    {route.section==='cards' && <ApartmentCardsTab profile={profile} id={route.id} navigate={navigate}/>}
    {route.section === 'apartment' && <Apartment key={route.id} id={route.id} navigate={navigate}/>}
    {route.section === 'verifications' && <Verifications key={route.id??'all'} id={route.id} navigate={navigate} profile={profile}/>}
    {route.section === 'requests' && <MyCrmRequests key={apartmentFilter??'all'} apartmentFilter={apartmentFilter} profile={profile} navigate={navigate}/>}
    {route.section === 'voting' && <Voting profile={profile} refreshProfile={status.reload}/>}
  </>}</State></FaceUploadContext.Provider>
    {faceTarget&&faceTarget.routeKey===routeKey&&<FaceUploadDialog key={faceTarget.cardId} target={faceTarget} authorized={authorized} permissionError={status.error} retryPermission={status.reload} onClose={()=>setFaceTarget(null)} onDone={()=>{setFaceTarget(null);setFaceNotice('Đã lưu ảnh FaceID vào hệ thống. Chờ BQL duyệt.');status.reload();}}/>}
  </div>;
}
