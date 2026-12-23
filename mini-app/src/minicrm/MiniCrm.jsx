import { useEffect, useRef, useState } from 'react';
import { ROLE_LABELS, RELATIONSHIP_LABELS, CARD_TYPE_LABELS, CARD_STATUS_LABELS, VERIFICATION_STATUS_LABELS, fmtDateTime, fmtDate } from '../../../backend/resources/MiniCrm/js/format.js';
import { apartmentRoute, crmEntry } from './client.mjs';
import { useCrmResource, useCrmAction } from './hooks';
import { Icon } from '../icons';
import { verifyCrmPhone } from '../miniapp-api';
import './minicrm.css';

const managers = ['owner', 'co_owner', 'tenant_representative'];
const inviteLabels = { pending: 'Đang chờ', accepted: 'Đã tham gia', expired: 'Hết hạn', revoked: 'Đã hủy' };
const dateInput = value => value ? new Date(value + '+07:00').toISOString() : null;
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
function Capacity({ count = 0, capacity = 0, total = count, totalCapacity = capacity }) {
  return <div className="mc-capacity"><span>{count}/{capacity} người đang ở</span>
    <progress value={Math.min(count, capacity)} max={capacity || 1} aria-label="Số người đang ở tại căn hộ"/>
    <span>{total}/{totalCapacity} thành viên liên kết</span>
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
        return <><Panel title={entry.label} action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
          <p className="mc-muted">{entry.count ? `Bạn đang liên kết với ${entry.count} căn hộ.` : 'Bạn chưa có căn hộ được xác minh.'}</p>
          {profile.apartments?.slice(0, 2).map(({ apartment, membership }) =>
            <button key={membership.id} type="button" className="mc-entry" onClick={() => navigate(apartmentRoute(apartment.id))}>
              <span><ApartmentCode code={apartment.code}/></span><Icon name="back" className="mc-chevron"/>
            </button>
          )}
          {entry.canManage && <Button secondary onClick={() => navigate('minicrm/members')}>Thành viên</Button>}
          <Button onClick={() => navigate('minicrm')}>{entry.label}{entry.count > 2 ? ` (${entry.count})` : ''}</Button>
        </Panel><IncomingInvitations reload={resource.reload}/></>;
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
  const [matches,setMatches] = useState(null);
  const [sharing,setSharing] = useState(false);
  const [shareNotice,setShareNotice] = useState('');
  const shareController = useRef(null);
  const action = useCrmAction();
  const valid = /^(?:0|84)[0-9]{9}$/.test(phone);
  const busy = action.busy || sharing;
  useEffect(()=>{
    const clearOnHide = () => {
      if (document.visibilityState==='hidden' && !shareController.current) {
        setMatches(null);setPhone('');setShareNotice('');
      }
    };
    document.addEventListener('visibilitychange',clearOnHide);
    return ()=>{document.removeEventListener('visibilitychange',clearOnHide);shareController.current?.abort();};
  },[]);
  const lookup = () => {
    if (!valid) return;
    setMatches(null);
    action.run('invitations/phone-lookup','POST',{phone},data=>setMatches(Array.isArray(data)?data:[]));
  };
  const share = async () => {
    if (busy || !valid) return;
    const controller = new AbortController();
    shareController.current = controller;
    setSharing(true);
    setShareNotice('');
    const timeout = setTimeout(()=>controller.abort(),60000);
    try {
      const result = await verifyCrmPhone(controller.signal);
      if (controller.signal.aborted) return;
      if (result?.member?.phone_verified) lookup();
      else setShareNotice(result?.phoneNotice ?? 'Chưa xác minh được số điện thoại Zalo.');
    } catch {
      if (!controller.signal.aborted) setShareNotice('Chưa mở được yêu cầu xác minh số điện thoại. Vui lòng thử lại.');
    } finally {
      clearTimeout(timeout);
      if (shareController.current===controller) {shareController.current=null;setSharing(false);}
    }
  };
  return <Panel title="Nhận lời mời bằng số điện thoại">
    <form className="mc-form" onSubmit={e=>{e.preventDefault();setShareNotice('');lookup();}}>
      <label>Số điện thoại chủ hộ đã thêm<input type="tel" inputMode="numeric" maxLength={11} pattern="(?:0|84)[0-9]{9}" required value={phone} disabled={busy} onChange={e=>{setPhone(e.target.value);setMatches(null);setShareNotice('');}} placeholder="0912345678" autoComplete="off"/></label>
      <p className="mc-muted">Nhập số đã đăng ký với chủ hộ. Nếu chưa xác minh số Zalo, hãy cấp quyền chia sẻ số điện thoại để bảo vệ căn hộ.</p>
      <Button type="submit" disabled={!valid||busy}>Xác minh lời mời</Button>
      <Button secondary disabled={!valid||busy} onClick={share}>{sharing?'Đang xác minh…':'Xác minh số điện thoại Zalo'}</Button>
      <Feedback error={shareNotice||action.error}/>
    </form>
    {matches?.length===0 && <p role="status">Chưa có căn hộ chờ liên kết với số điện thoại này.</p>}
    {matches?.map(m=><div className="mc-card" key={m.id}>
      <ApartmentCode code={m.apartment_code}/>
      <p>Vai trò: Cư dân · {RELATIONSHIP_LABELS[m.relationship]}</p>
      <Button disabled={busy} onClick={()=>action.run('invitations/phone-claim','POST',{phone,household_member_id:m.id},()=>{setMatches(null);setPhone('');reload();})}>Xác nhận tham gia</Button>
    </div>)}
    <p className="mc-muted">Nếu số đã cung cấp không phải số Zalo của bạn, hãy xin chủ hộ mã liên kết và dùng mục nhập mã bên dưới.</p>
  </Panel>;
}
function Apartments({ navigate, resource }) {
  return <State resource={resource}>{profile => profile.system_active !== true ? <InactiveNotice reload={resource.reload}/> : <>
    <Panel title="Căn hộ của tôi" action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
      {!profile.apartments?.length && <p className="mc-muted">Chưa có căn hộ liên kết. Bạn có thể gửi yêu cầu xác minh hoặc nhận lời mời.</p>}
      {profile.apartments?.map(entry => {
        const { apartment, membership } = entry;
        return <div className="mc-card" key={membership.id}>
          <div className="mc-heading"><ApartmentCode code={apartment.code}/></div>
          <p className="mc-muted">Tòa {apartment.building} · Tầng {apartment.floor} · {apartment.bedrooms}PN</p>
          <Capacity count={entry.member_count} capacity={entry.capacity} total={entry.total_member_count} totalCapacity={entry.total_member_capacity}/>
          <p className="mc-muted">Bắt đầu liên kết: {fmtDateTime(membership.starts_at)}</p>
          {membership.valid_until && <p className="mc-muted">Hạn liên kết: {fmtDate(membership.valid_until)}</p>}
          <Button onClick={() => navigate(apartmentRoute(apartment.id))}>{entry.can_manage_members ? 'Quản lý căn hộ' : 'Xem căn hộ'}</Button>
        </div>;
      })}
    </Panel>
    <IncomingInvitations reload={resource.reload}/>
  </>}</State>;
}
function InvitationPanel({ apartment, full }) {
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
  return <Panel title="Lời mời thành viên" action={<Button secondary disabled={action.busy || full} onClick={() => action.run(`apartments/${apartment}/invitations`,'POST',{}, data => {setToken(data.token);setCopied(false);setPage(1);resource.reload();})}>Thêm người có Zalo</Button>}>
    {full && <p className="mc-muted">Căn hộ đã đủ số thành viên.</p>}
    <Feedback error={action.error}/>
    {token && <div className="mc-card">
      <strong>Mã mời có hiệu lực 24 giờ</strong>
      <p className="mc-muted">Chỉ hiển thị một lần. Sao chép và gửi riêng cho người được mời.</p>
      <input ref={tokenInput} className="mc-token" readOnly value={token} aria-label="Mã lời mời"/>
      <div className="mc-actions"><Button secondary onClick={copy}>{copied ? 'Đã sao chép' : 'Sao chép'}</Button><Button secondary onClick={() => {setToken('');setCopied(false);}}>Đóng mã</Button></div>
    </div>}
    <State resource={resource}>{(items,payload) => <>
      {!items.length && <p className="mc-muted">Chưa có lời mời.</p>}
      {items.map(i => <div className="mc-row" key={i.id}>
        <div><strong>{inviteLabels[i.status] ?? i.status}</strong><small>{Number(i.is_phone_invitation) ? 'Mời qua SĐT' : 'Mời bằng mã'}</small><small>{i.inviter_name} · Hạn {fmtDateTime(i.expires_at)}</small>{i.household_name && <small>Liên kết hồ sơ: {i.household_name}</small>}{i.recipient_name && <small>Người nhận: {i.recipient_name}</small>}</div>
        {i.status === 'pending' && <ConfirmAction label="Hủy" message="Hủy mã mời này?" busy={action.busy} onConfirm={() => action.run(`apartments/${apartment}/invitations/${i.id}`,'DELETE',undefined,resource.reload)}/>}
      </div>)}
      <PageNav payload={payload} page={page} setPage={setPage}/>
    </>}</State>
  </Panel>;
}
function HouseholdMembers({ apartment, members, canManage, full, onChanged, onInvitationCreated, showAdd = true }) {
  const [showForm,setShowForm] = useState(false);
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
      <label>Họ và tên<input name="name" required maxLength={200} placeholder="Nhập họ và tên"/></label>
      <label>Quan hệ với chủ hộ<select name="relationship" required defaultValue=""><option value="" disabled>Chọn quan hệ</option>{Object.entries(RELATIONSHIP_LABELS).filter(([value]) => value !== 'self').map(([value,label]) => <option key={value} value={value}>{label}</option>)}</select></label>
      <Button type="submit" disabled={action.busy || full}>Lưu thành viên</Button>
    </form>}
    <Feedback error={action.error}/>
    {members.map(m => <div key={m.id} className="mc-card">
      <div className="mc-row">
        <div><strong>{m.name}</strong><small><span className="mc-tag mc-tag--resident">{RELATIONSHIP_LABELS[m.relationship]}</span> <span className="mc-tag mc-tag--visitor">{m.phone_pending ? 'Chờ xác minh SĐT' : 'Chưa có Zalo'}</span></small></div>
        {canManage && m.can_remove && <div className="mc-actions">
          <Button secondary disabled={action.busy} onClick={() => {setLink(null);action.run(`apartments/${apartment}/invitations`,'POST',{household_member_id:m.id},data=>{setLink({id:m.id,token:data.token});setCopied(false);onInvitationCreated();});}}>Liên kết Zalo</Button>
          <ConfirmAction label="Trả căn" message="Gỡ hồ sơ này khỏi căn hộ, lưu lịch sử và hủy mã liên kết chưa dùng?" busy={action.busy} onConfirm={() => action.run(`apartments/${apartment}/household-members/${m.id}`,'DELETE',undefined,onChanged)}/>
        </div>}
      </div>
      {canManage && link?.id === m.id && <div className="mc-card">
        <strong>Mã liên kết của {m.name} (24 giờ)</strong>
        <p className="mc-muted">Sao chép, gửi riêng cho đúng người. Người nhận đăng nhập Zalo và nhập mã tại mục Nhận lời mời vào căn hộ. Không phát sinh thêm suất cư trú.</p>
        <input ref={tokenInput} className="mc-token" readOnly value={link.token} aria-label="Mã liên kết Zalo"/>
        <div className="mc-actions"><Button secondary onClick={copy}>{copied ? 'Đã sao chép' : 'Sao chép'}</Button><Button secondary onClick={() => setLink(null)}>Đóng mã</Button></div>
      </div>}
    </div>)}
  </>;
}
function RequestCard({ apartment, membership, members, householdMembers = [], onDone }) {
  const [type,setType] = useState('resident');
  const action = useCrmAction();
  return <form className="mc-form mc-card" onSubmit={e => {
    e.preventDefault();
    const fields = Object.fromEntries(new FormData(e.currentTarget));
    const body = Object.fromEntries(Object.entries(fields).filter(([,v]) => v.trim()));
    const [kind, memberId] = fields.recipient.split(':');
    delete body.recipient;
    body[kind === 'household' ? 'household_member_id' : 'membership_id'] = Number(memberId);
    action.run(`apartments/${apartment}/cards`,'POST',body,onDone);
  }}>
    <h3>Yêu cầu cấp thẻ</h3>
    <label>Thành viên được cấp thẻ<select name="recipient" required defaultValue={members.length === 1 && householdMembers.length === 0 ? `member:${members[0].id}` : ''}>
      <option value="" disabled>Chọn thành viên trong căn hộ</option>
      {members.map(m => <option key={`member:${m.id}`} value={`member:${m.id}`}>{m.name ?? (m.id === membership.id ? 'Bản thân' : 'Thành viên')} · {ROLE_LABELS[m.role]}</option>)}
      {householdMembers.map(m => <option key={`household:${m.id}`} value={`household:${m.id}`}>{m.name} · {RELATIONSHIP_LABELS[m.relationship]} · Chưa có Zalo</option>)}
    </select></label>
    <label>Loại thẻ<select name="type" value={type} onChange={e => setType(e.target.value)}>{Object.entries(CARD_TYPE_LABELS).map(([value,label]) => <option key={value} value={value}>{label}</option>)}</select></label>
    {type !== 'resident' && <>
      <label>Biển số xe<input name="plate" required maxLength={32}/></label>
      <label>Hãng xe<input name="brand" maxLength={100}/></label>
      <label>Dòng xe<input name="model" maxLength={100}/></label>
      <label>Màu xe<input name="color" maxLength={64}/></label>
      {type === 'car' && <label>Vị trí đỗ (nếu có)<input name="parking_position" maxLength={64}/></label>}
    </>}
    <Feedback error={action.error}/>
    <div className="mc-actions"><Button type="submit" disabled={action.busy}>Gửi yêu cầu</Button></div>
  </form>;
}
function CardList({ cards, ownMembership, canManageHousehold = false, onChanged }) {
  const action = useCrmAction();
  return <>
    <Feedback error={action.error}/>
    {!cards.length && <p className="mc-muted">Chưa có thẻ.</p>}
    {cards.map(c => <div className="mc-card" key={c.id}>
      <div className="mc-heading"><strong>{CARD_TYPE_LABELS[c.type] ?? c.type}</strong><span className={'mc-status mc-status--'+(c.effective_status ?? c.status)}>{CARD_STATUS_LABELS[c.effective_status ?? c.status] ?? c.status}</span></div>
      <p className="mc-muted">{c.apartment_code}{c.user_name ? ' · '+c.user_name : ''}{c.household_member_id ? ' · Chưa có Zalo' : ''}</p>
      <dl className="mc-kv"><dt>Mã thẻ</dt><dd>{c.code ?? 'Chưa cấp'}</dd>{c.plate && <><dt>Biển số</dt><dd>{c.plate}</dd></>}
        {(c.brand || c.model || c.color) && <><dt>Xe</dt><dd>{[c.brand,c.model,c.color].filter(Boolean).join(' · ')}</dd></>}
        {c.parking_position && <><dt>Vị trí đỗ</dt><dd>{c.parking_position}</dd></>}<dt>Ngày cấp</dt><dd>{fmtDateTime(c.issued_at)}</dd><dt>Hạn thẻ</dt><dd>{c.valid_until ? fmtDate(c.valid_until) : 'Không ghi hạn'}</dd></dl>
      {(ownMembership == null || String(c.membership_id) === String(ownMembership) || (canManageHousehold && c.household_member_id)) && ['active','locked'].includes(c.status) && <ConfirmAction label="Báo mất" message="Thẻ sẽ được đánh dấu báo mất, không thể kích hoạt lại." busy={action.busy} onConfirm={() => action.run(`cards/${c.id}/report-lost`,'POST',{},onChanged)}/>}
    </div>)}
  </>;
}
function Apartment({ id, navigate }) {
  const resource = useCrmResource(`apartments/${id}`);
  const action = useCrmAction();
  const [requestCard,setRequestCard] = useState(false);
  const [invitationVersion,setInvitationVersion] = useState(0);
  const [notice,setNotice] = useState('');
  return <State resource={resource}>{a => <>
    <Panel title={<ApartmentCode code={a.code}/>} action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
      <p className="mc-muted">Tòa {a.building} · Tầng {a.floor} · {a.bedrooms}PN</p>
      <Capacity capacity={a.capacity} count={a.member_count} total={a.total_member_count} totalCapacity={a.total_member_capacity}/>
      <p className="mc-muted">Bắt đầu liên kết: {fmtDateTime(a.membership.starts_at)}</p>
      {a.membership.valid_until && <p className="mc-muted">Hạn liên kết: {fmtDate(a.membership.valid_until)}</p>}
    </Panel>
    <Panel title={`Thành viên trong căn hộ (${a.total_member_count})`}>
      <Feedback error={action.error}/>
      {a.members.map(m => <div className="mc-row" key={m.id}>
        <div><strong>{m.name}</strong>{m.id === a.membership.id && <span className="mc-tag mc-tag--self">Bạn</span>}<small><Role value={m.role}/>{m.role === 'owner' && <span className="mc-tag mc-tag--self">{Number(m.is_residing ?? 1) ? 'Đang ở' : 'Không ở tại căn'}</span>}{m.relationship && <span className="mc-tag mc-tag--self">{RELATIONSHIP_LABELS[m.relationship]}</span>}</small></div>
        {a.can_manage_members && m.can_remove && <ConfirmAction busy={action.busy} label="Trả căn" message="Lưu lịch sử rời căn và xóa thẻ, mã mời, yêu cầu xác minh tại căn này? Phiếu đã gửi và tài khoản Zalo vẫn được giữ." onConfirm={() => action.run(`apartments/${id}/members/${m.id}`,'DELETE',undefined,resource.reload)}/>}
      </div>)}
      <HiddenRoles counts={a.hidden_role_counts}/>
      <HouseholdMembers apartment={id} members={a.household_members ?? []} canManage={a.can_manage_members} full={a.member_count >= a.capacity} onChanged={resource.reload} onInvitationCreated={() => setInvitationVersion(v => v + 1)}/>
      {!a.can_manage_members && <p className="mc-muted">Bạn có thể xem danh sách thành viên. Chỉ người quản lý căn hộ được thêm thành viên.</p>}
    </Panel>
    {a.can_manage_members && <InvitationPanel key={invitationVersion} apartment={id} full={a.member_count >= a.capacity}/>}
    <Panel title={(a.can_manage_cards ?? a.can_manage_members) ? 'Thẻ của căn hộ' : 'Thẻ của tôi tại căn hộ'} action={<Button secondary onClick={() => setRequestCard(v => !v)}>{requestCard ? 'Đóng' : 'Yêu cầu cấp thẻ'}</Button>}>
      {requestCard && <RequestCard apartment={id} membership={a.membership} members={(a.can_manage_cards ?? a.can_manage_members) ? a.members : a.members.filter(m => m.id === a.membership.id)} householdMembers={(a.can_manage_cards ?? a.can_manage_members) ? a.household_members ?? [] : []} onDone={() => {setRequestCard(false);setNotice('Đã gửi yêu cầu cấp thẻ đến BQL.');resource.reload();}}/>}
      {notice && <p role="status">{notice}</p>}
      <CardList cards={a.cards ?? []} ownMembership={a.membership.id} canManageHousehold={a.can_manage_cards ?? a.can_manage_members} onChanged={resource.reload}/>
    </Panel>
    <Button secondary onClick={() => navigate('minicrm')}>Xem tất cả căn hộ</Button>
  </>}</State>;
}
function PersonalCards({ navigate }) {
  const [page,setPage] = useState(1);
  const resource = useCrmResource(`cards?page=${page}`);
  return <Panel title="Thẻ của tôi" action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
    <Button secondary onClick={() => navigate('minicrm')}>Chọn căn hộ để yêu cầu cấp thẻ</Button>
    <State resource={resource}>{(cards,payload) => <><CardList cards={cards} onChanged={resource.reload}/><PageNav page={page} setPage={setPage} payload={payload}/></>}</State>
    <p className="mc-muted">Trạng thái thẻ là hồ sơ quản lý, chưa kết nối thiết bị ra vào.</p>
  </Panel>;
}
function Verifications() {
  const [page,setPage] = useState(1);
  const [role,setRole] = useState('owner');
  const [notice,setNotice] = useState('');
  const resource = useCrmResource(`verifications?page=${page}`);
  const action = useCrmAction();
  return <>
    <Panel title="Yêu cầu xác minh căn hộ">
      <form className="mc-form" onSubmit={e => {
        e.preventDefault();
        const form = e.currentTarget;
        const fields = Object.fromEntries(new FormData(form));
        action.run('verifications','POST',{apartment_code:fields.apartment_code.trim(),role, ...(fields.valid_until ? {valid_until:dateInput(fields.valid_until)} : {}),note:fields.note.trim() || undefined}, () => {setNotice('Đã gửi yêu cầu xác minh đến BQL.');form.reset();setRole('owner');setPage(1);resource.reload();});
      }}>
        <label>Mã căn hộ<input name="apartment_code" required maxLength={64} placeholder="VD: A6-1501"/></label>
        <label>Vai trò<select value={role} onChange={e => setRole(e.target.value)}>{managers.map(r => <option value={r} key={r}>{ROLE_LABELS[r]}</option>)}</select></label>
        {role === 'tenant_representative' && <label>Hạn đại diện (giờ Việt Nam)<input type="datetime-local" name="valid_until" required/></label>}
        <label>Ghi chú cho BQL<textarea name="note" maxLength={1000} rows={3} placeholder="Không nhập số giấy tờ nhạy cảm."/></label>
        <Feedback error={action.error}/>{notice && <p role="status">{notice}</p>}<Button type="submit" disabled={action.busy}>Gửi xác minh</Button>
      </form>
    </Panel>
    <Panel title="Lịch sử xác minh">
      <State resource={resource}>{(items,payload) => <>
        {!items.length && <p className="mc-muted">Chưa có yêu cầu.</p>}
        {items.map(v => <div key={v.id} className="mc-card"><div className="mc-heading"><strong>{v.apartment_code}</strong><span className="mc-status">{VERIFICATION_STATUS_LABELS[v.status]}</span></div><Role value={v.role}/><p className="mc-muted">{fmtDateTime(v.created_at)}</p>{v.decision_note && <p>{v.decision_note}</p>}</div>)}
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
      <p>Vai trò: Cư dân · {RELATIONSHIP_LABELS[i.relationship]}</p><p className="mc-muted">Hạn: {fmtDateTime(i.expires_at)}</p>
      <Button disabled={action.busy} onClick={() => action.run('invitations/'+i.id+'/accept','POST',{},()=>{resource.reload();reload();})}>Xác nhận tham gia căn hộ</Button>
    </div>)}
  </Panel> : null}</State>;
}
function MemberSlots({ id, navigate }) {
  const resource = useCrmResource('apartments/'+id);
  const action = useCrmAction();
  const [slot,setSlot] = useState(null);
  const [inviteVersion,setInviteVersion] = useState(0);
  const [offline,setOffline] = useState(false);
  const [notice,setNotice] = useState('');
  const [phoneError,setPhoneError] = useState('');
  return <State resource={resource}>{a => {
    if (!a.can_manage_members) return <Panel><p>Bạn không có quyền quản lý thành viên căn hộ này.</p></Panel>;
    const free = Math.max(0,a.capacity-a.member_count);
    return <>
      <Panel title={<ApartmentCode code={a.code}/>} action={<Button secondary onClick={resource.reload}>Làm mới</Button>}>
        <Capacity count={a.member_count} capacity={a.capacity} total={a.total_member_count} totalCapacity={a.total_member_capacity}/>
        <p><strong>{free} slot còn trống</strong></p>
        <div className="mc-slots">
          {Array.from({length:free},(_,i)=><button className="mc-slot" key={i} type="button" onClick={()=>{setSlot(i);setOffline(false);setNotice('');setPhoneError('');}}><span aria-hidden="true">+</span>Thêm thành viên {i+1}</button>)}
        </div>
        {notice && <p role="status">{notice}</p>}
        {slot !== null && free > 0 && <form className="mc-form mc-card" onSubmit={e=>{
          e.preventDefault(); const data=Object.fromEntries(new FormData(e.currentTarget));
          if (!offline && !/^(?:0|84)[0-9]{9}$/.test(data.phone)) {setPhoneError('Nhập 10 số bắt đầu bằng 0 hoặc 11 số bắt đầu bằng 84.');return;}
          if (!offline && data.phone !== data.phone_confirmation) {setPhoneError('Số điện thoại xác nhận không trùng khớp.');return;}
          setPhoneError('');
          action.run('apartments/'+id+(offline?'/household-members':'/phone-invitations'),'POST',offline?{name:data.name.trim(),relationship:data.relationship}:{name:data.name.trim(),phone:data.phone,phone_confirmation:data.phone_confirmation,relationship:data.relationship},()=>{
            setSlot(null);setNotice(offline?'Đã thêm hồ sơ cư dân. Có thể liên kết Zalo bằng mã sau.':'Đã giữ chỗ. Người được thêm vào Mini App → Căn hộ → Nhận lời mời bằng số điện thoại để xác minh và tham gia.');resource.reload();
          });
        }}>
          <h3>Thêm cư dân</h3>
          <div className="mc-heading"><span className="mc-muted">Vai trò được cấp</span><Role value="resident"/></div>
          <div className="mc-actions"><Button secondary onClick={()=>{setOffline(false);setPhoneError('');}} disabled={action.busy}>Có SĐT</Button><Button secondary onClick={()=>{setOffline(true);setPhoneError('');}} disabled={action.busy}>Chưa có SĐT</Button></div>
          <label>Họ và tên<input name="name" required maxLength={200}/></label>
          {!offline && <>
            <label>Số điện thoại<input name="phone" type="tel" inputMode="numeric" required maxLength={11} pattern="(?:0|84)[0-9]{9}" placeholder="0912345678" autoComplete="off" onChange={()=>setPhoneError('')}/></label>
            <label>Nhập lại số điện thoại<input name="phone_confirmation" type="tel" inputMode="numeric" required maxLength={11} pattern="(?:0|84)[0-9]{9}" placeholder="Nhập lại số điện thoại" autoComplete="off" onChange={()=>setPhoneError('')}/></label>
            <p className="mc-muted">Tối đa 11 số, bắt đầu bằng 0 hoặc 84. Không bắt buộc có Zalo.</p>
          </>}
          <label>Quan hệ với chủ hộ<select name="relationship" required defaultValue=""><option value="" disabled>Chọn quan hệ</option>{Object.entries(RELATIONSHIP_LABELS).filter(([v])=>v!=='self').map(([v,label])=><option key={v} value={v}>{label}</option>)}</select></label>
          <Feedback error={phoneError || action.error}/>
          {!offline && <p className="mc-muted">Người được thêm tự nhập số này tại mục Căn hộ để xác minh và liên kết.</p>}
          <div className="mc-actions"><Button secondary disabled={action.busy} onClick={()=>setSlot(null)}>Hủy</Button><Button type="submit" disabled={action.busy}>Thêm thành viên</Button></div>
        </form>}
      </Panel>
      <Panel title={'Thành viên trong căn hộ ('+a.total_member_count+')'}>
        <Feedback error={action.error}/>
        <HiddenRoles counts={a.hidden_role_counts}/>
        {a.members.map(m=><div className="mc-row" key={m.id}><div><strong>{m.name}</strong><small><Role value={m.role}/> {m.id===a.membership.id?'Bạn':''} {m.role==='owner' && !Number(m.is_residing)?' · Không ở tại căn':''}</small></div>{m.can_remove && <ConfirmAction label="Trả căn" message="Gỡ thành viên và lưu lịch sử trả căn?" busy={action.busy} onConfirm={()=>action.run('apartments/'+id+'/members/'+m.id,'DELETE',undefined,resource.reload)}/>}</div>)}
        <HouseholdMembers apartment={id} members={a.household_members ?? []} canManage={a.can_manage_members} full={free===0} showAdd={false} onChanged={resource.reload} onInvitationCreated={()=>setInviteVersion(v=>v+1)}/>
      </Panel>
      <InvitationPanel key={inviteVersion} apartment={id} full={free===0}/>
      <Button secondary onClick={()=>navigate(apartmentRoute(id))}>Chi tiết căn hộ</Button>
    </>;
  }}</State>;
}
function MembersPage({ profile, navigate }) {
  const managed = (profile.apartments ?? []).filter(a=>a.can_manage_members);
  const [selected,setSelected] = useState('');
  const id = managed.some(a=>String(a.apartment.id)===selected) ? selected : String(managed[0]?.apartment.id ?? '');
  if (!id) return <Panel><p>Bạn chưa có căn hộ được cấp quyền quản lý thành viên.</p></Panel>;
  return <><Panel title="Chọn căn hộ"><select className="mc-apartment-select" aria-label="Chọn căn hộ" value={id} onChange={e=>setSelected(e.target.value)}>{managed.map(a=><option key={a.apartment.id} value={a.apartment.id}>{a.apartment.code} · {ROLE_LABELS[a.membership.role]}</option>)}</select></Panel><MemberSlots key={id} id={id} navigate={navigate}/></>;
}

export function MiniCrmPage({ route, navigate, session }) {
  // A single visibility lifecycle: the resource clears on hide and refreshes
  // on resume, rather than also restarting it through a separate state effect.
  const status = useCrmResource('me', crmAvailable(session));
  if (!crmAvailable(session)) return <div className="mc"><Panel><p>{session.status === 'loading' ? 'Đang xác minh tài khoản Zalo…' : 'Hãy mở ứng dụng trong Zalo để sử dụng Mini CRM.'}</p></Panel></div>;
  const selected = route.section === 'apartment' ? 'apartments' : route.section;
  return <div className="mc"><State resource={status}>{profile => profile.system_active !== true ? <InactiveNotice reload={status.reload}/> : <>
    {route.section !== 'members' && <nav className="mc-tabs" aria-label="Quản lý căn hộ">
      {[['apartments','Căn hộ','minicrm'],['cards','Thẻ','minicrm/cards'],['verifications','Xác minh','minicrm/verifications'],['voting','Biểu quyết','minicrm/voting']].map(([key,label,path]) => <button key={key} type="button" aria-pressed={selected === key} onClick={() => navigate(path)}>{label}</button>)}
    </nav>}
    {route.section === 'members' && <MembersPage profile={profile} navigate={navigate}/>}
    {route.section === 'apartments' && <Apartments navigate={navigate} resource={status}/>}
    {route.section === 'apartment' && <Apartment key={route.id} id={route.id} navigate={navigate}/>}
    {route.section === 'cards' && <PersonalCards navigate={navigate}/>}
    {route.section === 'verifications' && <Verifications/>}
    {route.section === 'voting' && <Voting profile={profile} refreshProfile={status.reload}/>}
  </>}</State>
    {route.section === 'apartments' && session.status === 'verified' && <div hidden={status.payload?.data?.system_active !== true || status.loading}>
      <PhoneInvitation reload={status.reload}/>
    </div>}
    {route.section === 'apartments' && status.payload?.data?.system_active === true && !status.loading && <AcceptInvitation reload={status.reload}/>}
  </div>;
}
