// Mini CRM — Resident (Zalo Mini App) SPA. UI_HANDOFF.md §4.
//
// Token: the host Mini App must supply the Zalo SDK access token through
//   window.__MINICRM_TOKEN_PROVIDER__ = async () => (await getAccessToken())
// before this script runs (see README in resources/MiniCrm). For local
// development only, a token can be pasted into the gate form; it is kept in
// memory only — never in the URL, localStorage or console.

import { residentClient, ApiError, dataOf, pageOf } from './api.js';
import {
  CARD_STATUS_BADGE, CARD_STATUS_LABELS, CARD_TYPE_LABELS, ROLE_LABELS, RELATIONSHIP_LABELS,
  VERIFICATION_STATUS_LABELS, capacityOf, esc, fmtDate, fmtDateTime,
  fromLocalInput, isPast, roleBadge, tagsHtml,
} from './format.js';
import {
  confirmDialog, formDialog, openDialog, renderPagination, showEmpty,
  showError, showLoading, toast,
} from './ui.js';

const rootEl = document.querySelector('[data-resident-root]');
const contentEl = document.querySelector('[data-resident-content]');
const titleEl = document.querySelector('[data-resident-title]');
const devTokenEnabled = rootEl?.dataset.devToken === '1';

let devToken = null;
let meData = null;

async function getZaloToken() {
  if (typeof window.__MINICRM_TOKEN_PROVIDER__ === 'function') {
    try {
      const token = await window.__MINICRM_TOKEN_PROVIDER__();
      if (token) return token;
    } catch { /* fall through to the dev token below when enabled */ }
  }
  return devToken;
}

const api = residentClient(getZaloToken);

const MANAGER_ROLES = ['owner', 'co_owner', 'tenant_representative'];

/* ---------------- gate (no token) ---------------- */

function renderGate(message = '') {
  setTabActive(null);
  titleEl.textContent = 'Mini CRM';
  contentEl.innerHTML = `
    <div class="gate">
      <section class="surface">
        <h2>Kết nối Mini CRM</h2>
        <p>Chưa xác minh được tài khoản Zalo. Hãy mở Mini CRM trong ứng dụng Zalo để tiếp tục — phiên sẽ dùng mã truy cập Zalo do Mini App cung cấp.</p>
        ${message ? `<p class="feedback-error" role="alert">${esc(message)}</p>` : ''}
        ${devTokenEnabled ? `
          <form data-form="dev-token">
            <div class="field">
              <label for="dev-token-input">Token Zalo (chỉ dùng cho môi trường phát triển)</label>
              <textarea id="dev-token-input" rows="3" autocomplete="off" spellcheck="false"
                placeholder="Dán Zalo access token…"></textarea>
              <small class="field-hint">Token chỉ giữ trong bộ nhớ của trang này, không lưu vào URL hay bộ nhớ trình duyệt. Production lấy token qua Zalo SDK trong Mini App.</small>
            </div>
            <button type="submit" class="btn btn--block">Kết nối</button>
          </form>` : '<p class="small muted">Môi trường production: token được Mini App (Zalo SDK) cung cấp tự động.</p>'}
      </section>
    </div>`;
}

/* ---------------- navigation ---------------- */

function setTabActive(route) {
  document.querySelectorAll('[data-tab]').forEach((a) => {
    const active = a.dataset.tab === route;
    a.classList.toggle('is-active', active);
    if (active) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  });
}

function setTitle(text) {
  titleEl.textContent = text;
  const back = document.querySelector('[data-back]');
  if (back) back.hidden = !['apartment'].includes(currentRoute().name);
}

function currentRoute() {
  const raw = window.location.hash.replace(/^#\/?/, '');
  const [path] = raw.split('?');
  const parts = path.split('/').filter(Boolean);
  const [name, id] = parts;
  return { name: name === 'apartments' ? 'apartment' : (name || 'profile'), id: id ? Number(id) : null };
}

/* ---------------- shared fragments ---------------- */

function clean(values) {
  return Object.fromEntries(
    Object.entries(values).filter(([, v]) => v !== undefined && v !== null && v !== ''),
  );
}

function capacityHtml(apartment, count, total = count, totalCapacity = capacityOf(apartment)) {
  const capacity = capacityOf(apartment);
  const pct = capacity ? Math.min(100, Math.round(((count ?? 0) / capacity) * 100)) : 0;
  return `<div>
    <div class="small muted" style="margin-bottom:.25rem">${esc(count ?? 0)}/${capacity} người đang ở</div>
    <div class="capacity-bar"><div class="capacity-bar__fill${(count ?? 0) >= capacity ? ' is-full' : ''}" style="width:${pct}%"></div></div>
    <div class="small muted" style="margin-top:.25rem">${esc(total ?? 0)}/${esc(totalCapacity)} thành viên liên kết</div>
  </div>`;
}

function vehicleText(card) {
  if (card.type === 'resident') return 'Thẻ cư dân';
  return [card.plate, [card.brand, card.model].filter(Boolean).join(' '), card.color]
    .filter(Boolean).map(esc).join(' · ') || '—';
}

function cardStatusHtml(card) {
  const status = card.effective_status ?? card.status;
  return `<span class="${CARD_STATUS_BADGE[status] ?? 'badge badge--neutral'}">${esc(CARD_STATUS_LABELS[status] ?? status)}</span>`;
}

function cardItemHtml(card, { showReportLost = true } = {}) {
  const canReport = showReportLost && ['active', 'locked'].includes(card.status);
  return `
    <div class="list-item">
      <div class="list-item__head">
        <div><strong>${esc(CARD_TYPE_LABELS[card.type] ?? card.type)}</strong>
          <div class="small muted">${esc(card.apartment_code ?? '')}</div></div>
        ${cardStatusHtml(card)}
      </div>
      <dl class="kv">
        <dt>Mã thẻ</dt><dd><code>${esc(card.code ?? 'Chưa cấp mã')}</code></dd>
        <dt>Phương tiện</dt><dd>${vehicleText(card)}</dd>
        ${card.parking_position ? `<dt>Vị trí đỗ</dt><dd>${esc(card.parking_position)}</dd>` : ''}
        <dt>Hạn thẻ</dt><dd>${card.valid_until ? fmtDate(card.valid_until) : 'Không hạn'}</dd>
      </dl>
      ${canReport ? `<div class="row-actions" style="margin-top:.6rem">
        <button type="button" class="btn btn--danger-ghost btn--sm" data-action="report-lost" data-card-id="${card.id}">Báo mất thẻ</button>
      </div>` : ''}
    </div>`;
}

/* ---------------- profile / apartments ---------------- */

async function refreshMe() {
  meData = dataOf(await api.get('/me'));
  return meData;
}

async function renderProfile() {
  setTitle('Hồ sơ của tôi');
  setTabActive('profile');
  showLoading(contentEl);
  try {
    const me = await refreshMe();
    const apartments = me.apartments ?? [];
    contentEl.innerHTML = `
      <section class="surface" aria-labelledby="profile-heading">
        <div class="profile-head">
          <span class="avatar" aria-hidden="true">${esc((me.name ?? '?').trim().charAt(0).toUpperCase())}</span>
          <div>
            <h2 id="profile-heading" style="margin-bottom:.2rem">${esc(me.name)}</h2>
            <div>${tagsHtml(me.tags)}</div>
            ${me.groups?.length ? `<div class="small muted" style="margin-top:.3rem">Nhóm: ${me.groups.map((g) => esc(g.name)).join(', ')}</div>` : ''}
          </div>
        </div>
      </section>

      <section aria-labelledby="my-apts-heading">
        <h2 id="my-apts-heading">Căn hộ của tôi</h2>
        ${apartments.length ? `<div class="list">${apartments.map((entry) => {
          const a = entry.apartment;
          const m = entry.membership;
          return `<div class="list-item">
            <div class="list-item__head">
              <div><strong>Căn hộ ${esc(a?.code ?? `#${m.apartment_id}`)}</strong>
                <div class="small muted">${esc(a?.building ?? '')} · Tầng ${esc(a?.floor ?? '')}</div></div>
            </div>
            <div style="margin-top:.5rem">${capacityHtml(a, entry.member_count, entry.total_member_count, entry.total_member_capacity)}</div>
            ${m.valid_until ? `<p class="small muted" style="margin-top:.4rem">Hạn liên kết: ${fmtDate(m.valid_until)}${isPast(m.valid_until) ? ' (đã hết hạn)' : ''}</p>` : ''}
            <div class="row-actions" style="margin-top:.6rem">
              <a class="btn btn--secondary btn--sm" href="#/apartment/${m.apartment_id}">Xem chi tiết</a>
              <button type="button" class="btn btn--sm" data-action="request-card-own" data-apt="${m.apartment_id}" data-membership="${m.id}">Yêu cầu cấp thẻ</button>
            </div>
          </div>`;
        }).join('')}</div>` : `
        <div class="surface">
          <p>Bạn chưa liên kết căn hộ nào. Gửi yêu cầu xác minh để Ban Quản lý liên kết chủ hộ/khách thuê, hoặc nhập mã mời được chia sẻ.</p>
          <a class="btn btn--block" href="#/verifications" style="margin-top:.4rem">Gửi yêu cầu xác minh</a>
        </div>`}
      </section>

      <section class="surface" aria-labelledby="accept-heading">
        <h2 id="accept-heading">Nhận lời mời vào căn hộ</h2>
        <p class="small muted">Dán mã mời (64 ký tự) do chủ hộ/căn hộ chia sẻ. Lời mời có hiệu lực 24 giờ.</p>
        <form data-form="accept-invite">
          <div class="field">
            <label for="invite-token">Mã lời mời</label>
            <input id="invite-token" type="text" autocomplete="off" spellcheck="false" maxlength="64" required placeholder="Dán mã mời…">
          </div>
          <button type="submit" class="btn btn--block">Chấp nhận lời mời</button>
        </form>
      </section>`;
  } catch (error) {
    if (error?.status === 401) renderGate();
    else showError(contentEl, error, renderProfile);
  }
}

async function renderApartment(apartmentId) {
  setTitle('Căn hộ của tôi');
  setTabActive('profile');
  showLoading(contentEl);
  try {
    const a = dataOf(await api.get(`/apartments/${apartmentId}`));
    const canManage = Boolean(a.can_manage_members);
    const canManageCards = Boolean(a.can_manage_cards ?? a.can_manage_members);
    contentEl.innerHTML = `
      <section class="surface">
        <div class="surface__head">
          <div>
            <h2>Căn hộ ${esc(a.code)}</h2>
            <p class="small muted" style="margin:0">${esc(a.building)} · Tầng ${esc(a.floor)} · ${esc(a.bedrooms)} phòng ngủ</p>
          </div>
        </div>
        ${capacityHtml(a, a.member_count, a.total_member_count, a.total_member_capacity)}
        ${a.membership?.valid_until ? `<p class="small muted" style="margin-top:.4rem">Hạn liên kết của bạn: ${fmtDate(a.membership.valid_until)}</p>` : ''}
        <div class="row-actions" style="margin-top:.7rem">
          <button type="button" class="btn btn--sm" data-action="request-card-own" data-apt="${a.id}" data-membership="${a.membership.id}">Yêu cầu cấp thẻ cho tôi</button>
          ${canManage ? `<button type="button" class="btn btn--secondary btn--sm" data-action="invite-create" data-apt="${a.id}">Tạo lời mời thành viên</button>` : ''}
        </div>
      </section>

      <section class="surface" aria-labelledby="members-heading">
        <h2 id="members-heading">Thành viên trong căn hộ (${a.total_member_count})</h2>
        ${a.members?.length ? a.members.map((m) => `
          <div class="member-row">
            <div><strong>${esc(m.name ?? `Người dùng #${m.user_id}`)}</strong>
              <div>${roleBadge(m.role)}${m.role === 'owner' ? ` · ${Number(m.is_residing ?? 1) ? 'Đang ở' : 'Không ở tại căn'}` : ''}${m.user_id === a.membership.user_id ? ' <span class="small muted">(bạn)</span>' : ''}${m.relationship ? ` · ${esc(RELATIONSHIP_LABELS[m.relationship])}` : ''}</div></div>
            ${canManage && m.can_remove
              ? `<button type="button" class="btn btn--danger-ghost btn--sm" data-action="member-remove" data-apt="${a.id}" data-membership="${m.id}" data-name="${esc(m.name ?? '')}">Gỡ</button>` : ''}
          </div>`).join('')
          : '<p class="muted">Chưa có thành viên đang hiệu lực.</p>'}
        ${Object.entries(a.hidden_role_counts ?? {}).map(([role,count])=>`<div class="member-row"><div>${roleBadge(role)}<p class="small muted">${Number(count)} thành viên · thông tin riêng tư</p></div></div>`).join('')}
        ${(a.household_members ?? []).map(m=>`<div class="member-row"><div><strong>${esc(m.name)}</strong><p class="small muted">${esc(RELATIONSHIP_LABELS[m.relationship])} · Chưa có Zalo</p></div></div>`).join('')}
        ${canManage ? '<p class="small muted" style="margin-top:.5rem">Bạn chỉ gỡ được thành viên có vai trò Cư dân. Muốn thay đổi chủ hộ/đồng sở hữu, hãy liên hệ Ban Quản lý.</p>'
          : '<p class="small muted" style="margin-top:.5rem">Bạn có thể xem danh sách thành viên. Chỉ người quản lý căn hộ được thêm thành viên.</p>'}
      </section>

      ${canManage ? `<section class="surface" aria-labelledby="invitation-heading">
        <h2 id="invitation-heading">Lời mời thành viên</h2>
        <div data-invitations></div><div class="pager" data-invitations-pager></div>
      </section>` : ''}
      <section aria-labelledby="apt-cards-heading">
        <h2 id="apt-cards-heading">${canManageCards ? 'Thẻ trong căn hộ' : 'Thẻ của tôi trong căn hộ'}</h2>
        ${a.cards?.length ? `<div class="list">${a.cards.map((c) => cardItemHtml(c, { showReportLost: c.membership_id === a.membership.id })).join('')}</div>`
          : '<div class="surface"><p class="muted" style="margin:0">Chưa có thẻ nào trong căn hộ này.</p></div>'}
      </section>`;
    contentEl.dataset.apartmentMembers = JSON.stringify(canManageCards ? (a.members ?? []) : (a.members ?? []).filter(m => m.id === a.membership.id));
    if (canManage) await loadInvitations(apartmentId);
  } catch (error) {
    if (error?.status === 401) renderGate();
    else if (error?.status === 403) {
      contentEl.innerHTML = `<div class="state-block state-block--error" role="alert">
        <p>Bạn không còn liên kết hiệu lực với căn hộ này hoặc không có quyền xem.</p>
        <a class="btn btn--secondary" href="#/profile">Về hồ sơ</a></div>`;
    } else showError(contentEl, error, () => renderApartment(apartmentId));
  }
}

/* ---------------- invitations / members ---------------- */

async function loadInvitations(apartmentId, page = 1) {
  const host = contentEl.querySelector('[data-invitations]');
  const pager = contentEl.querySelector('[data-invitations-pager]');
  if (!host || !pager || currentRoute().id !== apartmentId) return;
  showLoading(host);
  try {
    const meta = pageOf(await api.get(`/apartments/${apartmentId}/invitations`, { page }));
    const labels = { pending: 'Đang chờ', accepted: 'Đã tham gia', expired: 'Hết hạn', revoked: 'Đã hủy' };
    const badges = { pending: 'badge--pending', accepted: 'badge--active', expired: 'badge--expired', revoked: 'badge--revoked' };
    if (!meta.items.length) showEmpty(host, 'Chưa có lời mời thành viên.');
    else host.innerHTML = meta.items.map((i) => `
      <div class="member-row">
        <div><strong>Lời mời #${esc(i.id)}</strong>
          <div class="small muted">Người mời: ${esc(i.inviter_name)} · Hạn: ${fmtDateTime(i.expires_at)}</div>
          ${i.recipient_name ? `<div class="small muted">Đã nhận: ${esc(i.recipient_name)}</div>` : ''}
          <span class="badge ${badges[i.status] ?? 'badge--neutral'}">${esc(labels[i.status] ?? i.status)}</span>
        </div>
        ${i.status === 'pending' ? `<button type="button" class="btn btn--danger-ghost btn--sm" data-action="invite-cancel" data-apt="${apartmentId}" data-id="${i.id}">Hủy lời mời</button>` : ''}
      </div>`).join('');
    renderPagination(pager, meta, (p) => loadInvitations(apartmentId, p));
  } catch (error) {
    if (error?.status === 401) renderGate(); else showError(host, error, () => loadInvitations(apartmentId, page));
  }
}

async function cancelInvitation(apartmentId, id) {
  if (!await confirmDialog({ title: 'Hủy lời mời?', message: 'Mã mời này sẽ không còn sử dụng được.', confirmLabel: 'Hủy lời mời', danger: true })) return;
  await api.delete(`/apartments/${apartmentId}/invitations/${id}`);
  toast('Đã hủy lời mời.');
  await loadInvitations(apartmentId);
}
async function createInvitation(apartmentId) {
  try {
    const issued = dataOf(await api.post(`/apartments/${apartmentId}/invitations`, {}));
    const wrap = document.createElement('div');
    wrap.className = 'dialog-body';
    wrap.innerHTML = `
      <h2 class="dialog-title">Lời mời thành viên</h2>
      <p class="dialog-text">Chia sẻ mã này cho người được mời (hiệu lực 24 giờ). Mã chỉ hiển thị <strong>một lần</strong> — hãy sao chép ngay.</p>
      <div class="field">
        <label for="issued-token">Mã mời</label>
        <div class="invite-token">
          <input id="issued-token" type="text" readonly value="${esc(issued.token)}">
          <button type="button" class="btn" data-copy-token>Sao chép</button>
        </div>
        <small class="field-hint">Người được mời mở Mini CRM, đăng nhập Zalo rồi nhập mã ở mục “Nhận lời mời vào căn hộ”.</small>
      </div>
      <div class="dialog-actions"><button type="button" class="btn btn--secondary" data-close>Đóng</button></div>`;
    const inviteDialog = openDialog(wrap);
    inviteDialog.addEventListener('close', () => loadInvitations(apartmentId), { once: true });
    wrap.querySelector('[data-close]').addEventListener('click', () => wrap.closest('dialog')?.close('close'));
    wrap.querySelector('[data-copy-token]').addEventListener('click', async (event) => {
      const input = wrap.querySelector('#issued-token');
      try {
        await navigator.clipboard.writeText(input.value);
        toast('Đã sao chép mã mời.');
      } catch {
        input.select();
        document.execCommand?.('copy');
        toast('Đã chọn mã mời — hãy sao chép thủ công.');
      }
      event.currentTarget.textContent = 'Đã sao chép';
    });
  } catch (error) {
    if (error?.status === 401) renderGate(); else toast(error.message, 'error');
  }
}

async function acceptInvitation(token) {
  await api.post('/invitations/accept', { token: token.trim() });
  toast('Đã tham gia căn hộ với vai trò Cư dân.');
  await renderProfile();
}

async function removeMember(apartmentId, membershipId, name) {
  const ok = await confirmDialog({
    title: 'Trả căn hộ cho thành viên?',
    message: `${name || 'Thành viên'} sẽ rời căn này. Lịch sử cư trú và thẻ/xe được lưu cho BQL; thẻ, mã mời và yêu cầu xác minh tại căn này bị xóa. Tài khoản Zalo và phiếu đã gửi được giữ.`,
    confirmLabel: 'Trả căn', danger: true,
  });
  if (!ok) return;
  try {
    await api.delete(`/apartments/${apartmentId}/members/${membershipId}`);
    toast('Đã gỡ thành viên khỏi căn hộ.');
    renderApartment(apartmentId);
  } catch (error) {
    if (error?.status === 401) renderGate(); else toast(error.message, 'error');
  }
}

/* ---------------- cards ---------------- */

function cardFormFields({ members, ownMembershipId }) {
  const integrated = (v)=>v.type==='resident'&&v.motorcycle_integrated==='1';
  const isVehicle = (v) => v.type==='car'||integrated(v);
  return {
    isVehicle,
    fields: [
      ...(members ? [{
        name: 'membership_id', label: 'Cấp thẻ cho thành viên', type: 'select', required: true,
        value: String(ownMembershipId ?? members[0]?.id ?? ''),
        options: members.map((m) => ({ value: String(m.id), label: `${m.name ?? `Người dùng #${m.user_id}`} · ${ROLE_LABELS[m.role] ?? m.role}` })),
      }] : []),
      { name: 'type', label: 'Loại thẻ', type: 'select', required: true, value: 'resident',
        options: Object.entries(CARD_TYPE_LABELS).filter(([value])=>value!=='motorcycle').map(([value, label]) => ({ value, label })) },
      { name:'motorcycle_integrated',label:'Tích hợp xe máy',type:'select',value:'0',options:[{value:'0',label:'Không'},{value:'1',label:'Có'}],showIf:v=>v.type==='resident' },
      { name:'motorcycle_type',label:'Loại xe máy',type:'text',required:true,showIf:integrated },
      { name: 'plate', label: 'Biển số xe', type: 'text', required: true, hint: 'Bắt buộc với xe máy tích hợp hoặc thẻ ô tô.', showIf: isVehicle },
      { name: 'brand', label: 'Hãng xe', type: 'text', showIf: isVehicle },
      { name: 'model', label: 'Mẫu xe', type: 'text', showIf: isVehicle },
      { name: 'color', label: 'Màu xe', type: 'text', showIf: isVehicle },
      { name: 'parking_position', label: 'Vị trí đỗ', type: 'text', showIf: isVehicle },
    ],
  };
}

async function requestCard({ apartmentId, membershipId, members = null }) {
  const { isVehicle, fields } = cardFormFields({ members, ownMembershipId: membershipId });
  const values = await formDialog({
    title: 'Yêu cầu cấp thẻ',
    submitLabel: 'Gửi yêu cầu',
    fields,
    onSubmit: async (v) => {
      await api.post(`/apartments/${apartmentId}/cards`, clean({
        membership_id: Number(members ? v.membership_id : membershipId),
        type: v.type,
        motorcycle_integrated: v.type==='resident'&&v.motorcycle_integrated==='1',
        motorcycle_type: v.type==='resident'&&v.motorcycle_integrated==='1'?v.motorcycle_type:null,
        plate: isVehicle(v) ? v.plate : null,
        brand: isVehicle(v) ? v.brand : null,
        model: isVehicle(v) ? v.model : null,
        color: isVehicle(v) ? v.color : null,
        parking_position: isVehicle(v) ? v.parking_position : null,
      }));
    },
  });
  if (values) {
    toast('Đã gửi yêu cầu cấp thẻ. Ban Quản lý sẽ xét duyệt.');
    const route = currentRoute();
    if (route.name === 'apartment') renderApartment(route.id);
    else if (route.name === 'cards') loadMyCards(cardsState.page);
  }
}

async function reportLost(cardId, rerender) {
  const ok = await confirmDialog({
    title: 'Báo mất thẻ?',
    message: 'Thẻ sẽ chuyển sang trạng thái đã báo mất và không thể kích hoạt lại. Bạn cần yêu cầu cấp thẻ mới.',
    confirmLabel: 'Báo mất thẻ', danger: true,
  });
  if (!ok) return;
  try {
    await api.post(`/cards/${cardId}/report-lost`, {});
    toast('Đã báo mất thẻ.');
    rerender?.();
  } catch (error) {
    if (error?.status === 401) renderGate(); else toast(error.message, 'error');
  }
}

const cardsState = { page: 1 };

async function renderMyCards() {
  setTitle('Thẻ của tôi');
  setTabActive('cards');
  contentEl.innerHTML = `
    <section aria-labelledby="my-cards-heading">
      <h2 id="my-cards-heading">Thẻ của tôi</h2>
      <p class="small muted">Gồm cả thẻ đã hết hiệu lực hoặc đã thu hồi. Trạng thái trong Mini CRM là hồ sơ quản lý, chưa phải trạng thái thiết bị kiểm soát ra vào.</p>
      <div data-my-cards></div>
      <div class="pager" data-my-cards-pager></div>
    </section>`;
  await loadMyCards(1);
}

async function loadMyCards(page) {
  cardsState.page = page;
  const host = contentEl.querySelector('[data-my-cards]');
  const pager = contentEl.querySelector('[data-my-cards-pager]');
  if (!host) return;
  showLoading(host);
  try {
    const meta = pageOf(await api.get('/cards', { page }));
    if (!meta.items.length) {
      showEmpty(host, page > 1 ? 'Không còn thẻ ở trang này.' : 'Bạn chưa có thẻ nào. Hãy yêu cầu cấp thẻ trong căn hộ của bạn.');
      pager.innerHTML = '';
      return;
    }
    host.innerHTML = `<div class="list">${meta.items.map((c) => cardItemHtml(c)).join('')}</div>`;
    renderPagination(pager, meta, (p) => loadMyCards(p));
  } catch (error) {
    if (error?.status === 401) renderGate(); else showError(host, error, () => loadMyCards(page));
  }
}

/* ---------------- verifications ---------------- */

async function renderVerifications() {
  setTitle('Xác minh căn hộ');
  setTabActive('verifications');
  contentEl.innerHTML = `
    <section class="surface" aria-labelledby="verify-heading">
      <h2 id="verify-heading">Gửi yêu cầu xác minh</h2>
      <p class="small muted">Dành cho chủ hộ, đồng sở hữu và khách thuê đại diện. Ban Quản lý sẽ đối chiếu hồ sơ rồi xét duyệt — không tải giấy tờ nhạy cảm qua biểu mẫu này.</p>
      <form data-form="verification">
        <div class="field">
          <label for="vf-code">Mã căn hộ *</label>
          <input id="vf-code" type="text" required maxlength="64" placeholder="VD: A6-1501">
        </div>
        <div class="field">
          <label for="vf-role">Vai trò xin xác minh *</label>
          <select id="vf-role">
            ${MANAGER_ROLES.map((r) => `<option value="${r}">${ROLE_LABELS[r]}</option>`).join('')}
          </select>
        </div>
        <div class="field" id="vf-until-field" hidden>
          <label for="vf-until">Hạn thuê *</label>
          <input id="vf-until" type="datetime-local">
          <small class="field-hint">Bắt buộc với Khách thuê đại diện.</small>
        </div>
        <div class="field">
          <label for="vf-note">Ghi chú cho Ban Quản lý</label>
          <textarea id="vf-note" rows="3" maxlength="1000" placeholder="Thông tin kiểm tra bổ sung (không nhập số giấy tờ nhạy cảm)…"></textarea>
        </div>
        <p class="form-summary" role="alert" data-verify-summary hidden></p>
        <button type="submit" class="btn btn--block">Gửi yêu cầu xác minh</button>
      </form>
    </section>
    <section aria-labelledby="verify-history-heading">
      <h2 id="verify-history-heading">Lịch sử yêu cầu của tôi</h2>
      <div data-verify-history></div>
      <div class="pager" data-verify-pager></div>
    </section>`;

  const roleSelect = contentEl.querySelector('#vf-role');
  const untilField = contentEl.querySelector('#vf-until-field');
  const syncUntil = () => { untilField.hidden = roleSelect.value !== 'tenant_representative'; };
  roleSelect.addEventListener('change', syncUntil);
  syncUntil();
  await loadVerificationHistory(1);
}

async function loadVerificationHistory(page) {
  const host = contentEl.querySelector('[data-verify-history]');
  const pager = contentEl.querySelector('[data-verify-pager]');
  if (!host) return;
  showLoading(host);
  try {
    const meta = pageOf(await api.get('/verifications', { page }));
    if (!meta.items.length) { showEmpty(host, 'Bạn chưa gửi yêu cầu xác minh nào.'); pager.innerHTML = ''; return; }
    host.innerHTML = `<div class="list">${meta.items.map((v) => `
      <div class="list-item">
        <div class="list-item__head">
          <div><strong>Căn ${esc(v.apartment_code ?? `#${v.apartment_id}`)}</strong> · ${roleBadge(v.role)}
            <div class="small muted">Gửi ${fmtDateTime(v.created_at)}</div></div>
          <span class="badge ${v.status === 'approved' ? 'badge--approved' : v.status === 'rejected' ? 'badge--rejected' : 'badge--pending'}">${esc(VERIFICATION_STATUS_LABELS[v.status] ?? v.status)}</span>
        </div>
        ${v.link_status === 'blocked' ? '<p class="small muted">Đã duyệt yêu cầu, chờ BQL hoàn tất liên kết. Vai trò hiện tại chưa thay đổi.</p>' : ''}
        ${v.valid_until ? `<p class="small muted" style="margin:.3rem 0 0">Hạn liên kết: ${fmtDate(v.valid_until)}</p>` : ''}
        ${v.decision_note ? `<p class="small muted" style="margin:.3rem 0 0">Kết quả: ${esc(v.decision_note)}</p>` : ''}
      </div>`).join('')}</div>`;
    renderPagination(pager, meta, (p) => loadVerificationHistory(p));
  } catch (error) {
    if (error?.status === 401) renderGate(); else showError(host, error, () => loadVerificationHistory(page));
  }
}

/* ---------------- voting (read-only) ---------------- */

async function renderVoting() {
  setTitle('Biểu quyết');
  setTabActive('voting');
  contentEl.innerHTML = `
    <section aria-labelledby="voting-heading">
      <h2 id="voting-heading">Đợt biểu quyết bạn đủ điều kiện</h2>
      <p class="small muted">Phiếu kín. Sau khi gửi không thể chỉnh sửa.</p>
      <div data-voting-list></div>
      <div class="pager" data-voting-pager></div>
    </section>`;
  await loadVoting(1);
}

async function loadVoting(page) {
  const host = contentEl.querySelector('[data-voting-list]');
  const pager = contentEl.querySelector('[data-voting-pager]');
  if (!host) return;
  showLoading(host);
  try {
    const meta = pageOf(await api.get('/voting-sessions', { page }));
    if (!meta.items.length) { showEmpty(host, 'Bạn chưa được xác nhận đủ điều kiện trong đợt biểu quyết nào.'); pager.innerHTML = ''; return; }
    host.innerHTML = `<div class="list">${meta.items.map((s) => `
      <div class="list-item">
        <strong>${esc(s.title)}</strong>
        ${s.description ? `<p class="small muted" style="margin:.3rem 0 0">${esc(s.description)}</p>` : ''}
        <dl class="kv">
          <dt>Mở</dt><dd>${fmtDateTime(s.opens_at)}</dd>
          <dt>Đóng</dt><dd>${s.closes_at ? fmtDateTime(s.closes_at) : 'BQT chủ động đóng'}</dd>
        </dl>
        ${s.type && s.is_open ? s.units.map(unit => unit.has_voted ? `<p>Đã bỏ phiếu ${unit.code ? `· Căn hộ ${esc(unit.code)}` : ''}</p>` : `<form data-ballot="${s.id}" data-apartment="${s.vote_unit === 'apartment' ? unit.id : ''}" class="dialog-form"><strong>${unit.code ? `Căn hộ ${esc(unit.code)}` : 'Chọn một phương án'}</strong>${s.options.map(o => `<label class="checkbox"><input type="radio" name="option_id" value="${o.id}" required><span>${esc(o.label)}${o.description ? ` — ${esc(o.description)}` : ''}</span></label>`).join('')}<button class="btn" type="submit">Gửi phiếu</button></form>`).join('') : s.results ? `<h3>Kết quả đã công bố</h3><p>${esc(s.results.voted_count)}/${esc(s.results.eligible_count)} đã gửi</p>${s.results.options.map(o => `<p>${esc(o.label)}: ${esc(o.votes)} phiếu</p>`).join('')}` : s.type ? '<p>Đã đóng, chờ công bố.</p>' : '<p>Đợt thông tin, không có phiếu.</p>'}
      </div>`).join('')}</div>`;
    host.querySelectorAll('form[data-ballot]').forEach(form => form.addEventListener('submit', async event => {
      event.preventDefault();
      const button = form.querySelector('button'); if (button.disabled) return;
      const option = new FormData(form).get('option_id'); if (!option) return;
      button.disabled = true;
      try {
        if (!await confirmDialog({title:'Xác nhận gửi phiếu?',message:'Phiếu đã gửi không thể thay đổi.',confirmLabel:'Gửi phiếu'})) return;
        await api.post(`/voting-sessions/${Number(form.dataset.ballot)}/ballots`, {option_id:Number(option), ...(form.dataset.apartment ? {apartment_id:Number(form.dataset.apartment)} : {})});
        toast('Đã gửi phiếu.'); await loadVoting(page);
      } catch (error) { toast(error.message, 'error'); } finally { button.disabled = false; }
    }));
    renderPagination(pager, meta, (p) => loadVoting(p));
  } catch (error) {
    if (error?.status === 401) renderGate(); else showError(host, error, () => loadVoting(page));
  }
}

/* ---------------- routing & events ---------------- */

async function route() {
  try {
    const profile = await refreshMe();
    if (profile.system_active !== true) {
      setTitle('Mini CRM');
      setTabActive(null);
      contentEl.innerHTML = '<section class="surface"><h2>Mini CRM đang tạm ngưng</h2><p>Ban Quản lý đang thiết lập dữ liệu. Chức năng cư dân chưa được kích hoạt.</p><button type="button" class="btn" data-reload-activation>Kiểm tra lại</button></section>';
      contentEl.querySelector('[data-reload-activation]').addEventListener('click', route);
      return;
    }
  } catch (error) { showError(contentEl, error, route); return; }
  const { name, id } = currentRoute();
  const back = document.querySelector('[data-back]');
  if (back) back.hidden = name !== 'apartment';
  switch (name) {
    case 'apartment': return id ? renderApartment(id) : renderProfile();
    case 'cards': return renderMyCards();
    case 'verifications': return renderVerifications();
    case 'voting': return renderVoting();
    default: return renderProfile();
  }
}

contentEl.addEventListener('submit', async (event) => {
  const form = event.target.closest('form[data-form]');
  if (!form) return;
  event.preventDefault();
  const kind = form.dataset.form;
  try {
    if (kind === 'dev-token') {
      devToken = form.querySelector('#dev-token-input').value.trim() || null;
      if (!devToken) { toast('Hãy dán token Zalo.', 'error'); return; }
      await bootApp();
    } else if (kind === 'accept-invite') {
      const token = form.querySelector('#invite-token').value.trim();
      if (token.length !== 64) { toast('Mã mời gồm 64 ký tự. Hãy kiểm tra lại mã được chia sẻ.', 'error'); return; }
      await acceptInvitation(token);
    } else if (kind === 'verification') {
      const summary = form.querySelector('[data-verify-summary]');
      summary.hidden = true;
      const role = form.querySelector('#vf-role').value;
      const untilValue = form.querySelector('#vf-until').value;
      try {
        await api.post('/verifications', clean({
          apartment_code: form.querySelector('#vf-code').value.trim(),
          role,
          valid_until: untilValue ? fromLocalInput(untilValue) : null,
          note: form.querySelector('#vf-note').value.trim() || null,
        }));
        toast('Đã gửi yêu cầu xác minh tới Ban Quản lý.');
        form.reset();
        form.querySelector('#vf-role').value = 'owner';
        form.querySelector('#vf-until-field').hidden = true;
        await loadVerificationHistory(1);
        await refreshMe().catch(() => {});
      } catch (error) {
        if (error instanceof ApiError) {
          const fieldMessages = Object.values(error.fieldErrors()).flat().join(' ');
          summary.textContent = fieldMessages || error.message;
          summary.hidden = false;
        } else throw error;
      }
    }
  } catch (error) {
    if (error?.status === 401) { devToken = null; renderGate(error.message); }
    else toast(error.message, 'error');
  }
});

contentEl.addEventListener('click', async (event) => {
  const target = event.target.closest('[data-action]');
  if (!target) return;
  const action = target.dataset.action;
  try {
    if (action === 'request-card-own') {
      const apartmentId = Number(target.dataset.apt);
      // From apartment detail as manager: allow picking a member.
      let members = null;
      if (currentRoute().name === 'apartment' && contentEl.dataset.apartmentMembers) {
        try { members = JSON.parse(contentEl.dataset.apartmentMembers); } catch { members = null; }
      }
      await requestCard({ apartmentId, membershipId: Number(target.dataset.membership), members });
    } else if (action === 'invite-cancel') {
      await cancelInvitation(Number(target.dataset.apt), Number(target.dataset.id));
    } else if (action === 'invite-create') {
      await createInvitation(Number(target.dataset.apt));
    } else if (action === 'member-remove') {
      await removeMember(Number(target.dataset.apt), Number(target.dataset.membership), target.dataset.name);
    } else if (action === 'report-lost') {
      const rerender = () => {
        const r = currentRoute();
        if (r.name === 'cards') loadMyCards(cardsState.page);
        else if (r.name === 'apartment') renderApartment(r.id);
      };
      await reportLost(Number(target.dataset.cardId), rerender);
    }
  } catch (error) {
    if (error?.status === 401) renderGate(); else toast(error.message, 'error');
  }
});

document.querySelector('[data-back]')?.addEventListener('click', () => {
  window.location.hash = '#/profile';
});

window.addEventListener('hashchange', route);

/* ---------------- boot ---------------- */

async function bootApp() {
  try {
    await refreshMe();
  } catch (error) {
    if (error?.status === 401) {
      devToken = null;
      renderGate('Token Zalo không hợp lệ hoặc đã hết hạn. Hãy mở lại từ Mini App Zalo rồi thử lại.');
      return;
    }
    showError(contentEl, error, bootApp);
    return;
  }
  if (!window.location.hash) window.location.hash = '#/profile';
  route();
}

(async function boot() {
  let token = null;
  try {
    token = await getZaloToken();
  } catch { token = null; }
  if (!token) {
    renderGate();
    return;
  }
  bootApp();
})();
