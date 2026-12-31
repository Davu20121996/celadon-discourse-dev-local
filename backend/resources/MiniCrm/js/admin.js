// Mini CRM — Admin SPA. Pages: Dashboard, Users, Apartments, Groups,
// Ticket queue (including verification), Cards, Voting, Audit Logs.
// Auth: existing admin/staff session cookie + CSRF; roles come from GET /me.
// Menu/buttons are hidden per role for UX only — the API re-checks (403).

import { adminClient, ApiError, dataOf, pageOf } from './api.js';
import {
  CARD_STATUS_BADGE, CARD_STATUS_LABELS, CARD_TYPE_LABELS, ROLE_LABELS, RELATIONSHIP_LABELS,
  STAFF_LABELS, VERIFICATION_STATUS_LABELS, capacityOf, debounce, esc,
  TICKET_PROGRESS_LABELS, cardProgress, cardReplacementLabel, cardReplacementPayload,
  fmtDate, fmtDateTime, fromLocalInput, toLocalInput, isPast, membershipEffective,
  roleBadge, tagsHtml, parseApiDate,
} from './format.js';
import {
  confirmDialog, formDialog, openDialog, renderPagination, showEmpty,
  showError, showLoading, toast,
} from './ui.js';

const api = adminClient();
const glpiSyncLabels = {
  demo: 'DEMO · Không gửi GLPI',
  local_only: "Không đồng bộ GLPI nữa",
  queued: 'Chờ đồng bộ', working: 'Đang đồng bộ', synced: 'Đã đồng bộ',
  retry_update: 'Chờ cập nhật lại', failed_create_ticket: 'GLPI từ chối tạo Ticket',
  failed_create_approval: 'GLPI từ chối tạo Approval',
  uncertain_create_ticket: 'Chưa xác định Ticket — cần đối chiếu GLPI',
  uncertain_create_approval: 'Chưa xác định Approval — cần đối chiếu GLPI',
};
const glpiSyncLabel = (status) => glpiSyncLabels[status] ?? status ?? '—';

const contentEl = document.querySelector('[data-crm-content]');
const titleEl = document.querySelector('[data-crm-title]');
const navEl = document.querySelector('[data-crm-nav]');
const actorEl = document.querySelector('[data-crm-actor]');
const guideButton = document.querySelector('[data-crm-guide]');
const guideDialog = document.querySelector('[data-crm-guide-dialog]');
const activationEl = document.querySelector('[data-crm-activation]');

let me = null; // {actor, roles[]}
const canSuper = () => Boolean(me?.roles?.includes('super_admin'));
const isBql = () => canSuper() || Boolean(me?.roles?.includes('bql'));
const isBqt = () => canSuper() || Boolean(me?.roles?.includes('bqt'));

/* ---------------- caches / option loaders ---------------- */

const cardById = new Map();
let apartmentOptionsPromise = null;
let groupOptionsPromise = null;


function apartmentOptions() {
  apartmentOptionsPromise ??= api.get('/apartments/options').then(dataOf).catch((error) => { apartmentOptionsPromise = null; throw error; });
  return apartmentOptionsPromise;
}

function groupOptions() {
  groupOptionsPromise ??= api.get('/groups/options').then(dataOf).catch((error) => { groupOptionsPromise = null; throw error; });
  return groupOptionsPromise;
}

async function fillApartmentSelect(select, { allLabel = 'Tất cả căn hộ', selectedValue = '' } = {}) {
  const current = selectedValue || select.value;
  select.innerHTML = `<option value="">${esc(allLabel)}</option>`;
  try {
    for (const apt of await apartmentOptions()) {
      const opt = document.createElement('option');
      opt.value = apt.id;
      opt.textContent = apt.code;
      select.append(opt);
    }
    select.value = current;
  } catch { /* filter stays with only the "all" option; server data still loads */ }
}

async function fillGroupSelect(select, selectedValue = '') {
  const current = selectedValue || select.value;
  select.innerHTML = '<option value="">Tất cả nhóm</option>';
  try {
    for (const group of await groupOptions()) {
      const opt = document.createElement('option');
      opt.value = group.id;
      opt.textContent = group.name;
      select.append(opt);
    }
    select.value = current;
  } catch { /* see above */ }
}


function rememberCards(cards) {
  for (const card of cards ?? []) cardById.set(card.id, card);
}


/** Drop empty optional values so Laravel validators see absent fields. */
function clean(values) {
  return Object.fromEntries(
    Object.entries(values).filter(([, v]) => v !== undefined && v !== null && v !== ''),
  );
}

function setTitle(text) { titleEl.textContent = text; document.title = `${text} · Mini CRM`; }

function activationBadge(active) {
  return `<span class="badge badge--${active ? 'active' : 'inactive'}">${active ? 'Active' : 'Inactive'}</span>`;
}

function renderActivation() {
  const active = Boolean(me?.system_active);
  activationEl.hidden = false;
  activationEl.innerHTML = `<div><strong>Mini CRM: ${activationBadge(active)}</strong><p class="small muted">${active ? 'Cư dân chỉ có quyền tại căn hộ Active; chưa đồng bộ quyền sang Discourse.' : 'Chế độ demo: dữ liệu quản trị vẫn hoạt động, cư dân không có quyền thực tế.'}</p></div>${canSuper() ? `<button type="button" class="btn ${active ? 'btn--danger-ghost' : ''}" data-system-toggle>${active ? 'Chuyển Inactive' : 'Kích hoạt hệ thống'}</button>` : ''}`;
}

activationEl.addEventListener('click', async (event) => {
  const button = event.target.closest('[data-system-toggle]');
  if (!button || !canSuper()) return;
  const active = !me.system_active;
  if (!await confirmDialog({title: active ? 'Kích hoạt Mini CRM?' : 'Chuyển Mini CRM sang Inactive?', message: active ? 'Các liên kết và thẻ đã lưu sẽ có hiệu lực trong Mini CRM tại những căn hộ đã được bật Active. Kiểm tra dữ liệu demo trước khi tiếp tục.' : 'Tạm ngừng toàn bộ quyền cư dân. Dữ liệu quản trị không bị xóa.', confirmLabel: active ? 'Kích hoạt hệ thống' : 'Chuyển Inactive', danger: !active})) return;
  button.disabled = true;
  try {
    const result = dataOf(await api.patch('/settings/activation', {is_active: active}));
    me.system_active = result.system_active;
    renderActivation();
    toast('Đã cập nhật trạng thái hệ thống.');
    route();
  } catch (error) { toast(error.message, 'error'); button.disabled = false; }
});

/* ---------------- auth gate ---------------- */

function renderGate(error) {
  const is401 = error?.status === 401;
  const is403 = error?.status === 403;
  setTitle('Đăng nhập Mini CRM');
  setNavActive(null);
  guideButton.hidden = true;
  activationEl.hidden = true;
  if (guideDialog.open) guideDialog.close();
  contentEl.innerHTML = `
    <div class="panel login-gate" role="alert">
      <h2>${is401 ? 'Chưa đăng nhập' : is403 ? 'Chưa có quyền truy cập Mini CRM' : 'Không kết nối được Mini CRM'}</h2>
      <p class="muted">${is401
    ? 'Mini CRM dùng phiên đăng nhập hiện có của hệ thống — không có trang đăng nhập riêng.'
    : is403
      ? 'Tài khoản hiện tại chưa được Super Admin cấp vai trò BQL/BQT. Vui lòng liên hệ quản trị viên hệ thống.'
      : esc(error?.message ?? 'Đã xảy ra lỗi khi tải Mini CRM.')}</p>
      ${!is401 && !is403 ? '<div class="row-actions" style="margin-bottom:.8rem"><button type="button" class="btn" onclick="window.location.reload()">Thử lại</button></div>' : ''}
      <div class="row-actions">
        <a class="btn" href="/admin/login">Đăng nhập Super Admin</a>
        <a class="btn btn--secondary" href="/login">Đăng nhập Zalo (BQL/BQT)</a>
      </div>
      <p class="small muted">Sau khi đăng nhập, hãy tải lại trang này.</p>
    </div>`;
}

/** Returns true when the error was handled as a gate screen. */
function handleAuthError(error) {
  if (error?.status === 401 || error?.status === 403) { renderGate(error); return true; }
  return false;
}

/* ---------------- navigation ---------------- */

const NAV_ITEMS = [
  { route: 'dashboard', label: 'Tổng quan', href: '#/dashboard', visible: () => isBql() || isBqt() },
  { route: 'users', label: 'Người dùng', href: '#/users', visible: () => isBql() || isBqt() },
  { route: 'apartments', label: 'Căn hộ', href: '#/apartments', visible: () => isBql() || isBqt() },
  { route: 'groups', label: 'Nhóm (Group)', href: '#/groups', visible: () => isBql() || isBqt() },
  { route: 'tickets', label: 'Quản lý ticket', href: '#/tickets', visible: () => isBql() },
  { route: 'helpdesk-categories', label: 'Danh mục ticket', href: '#/helpdesk-categories', visible: () => isBql() },
  { route: 'cards', label: 'Thẻ & phương tiện', href: '#/cards', visible: () => isBql() },
  { route: 'voting', label: 'Biểu quyết', href: '#/voting', visible: () => isBqt() },
  { route: 'audit', label: 'Nhật ký hoạt động', href: '#/audit-logs', visible: () => canSuper() },
];

function buildNav() {
  navEl.innerHTML = '';
  const groups = [
    ['Quản lý', ['dashboard', 'apartments', 'users']],
    ['Nghiệp vụ', ['tickets', 'helpdesk-categories', 'cards', 'groups', 'voting']],
    ['Hệ thống', ['audit']],
  ];
  for (const [label, routes] of groups) {
    const visible = routes.map((route) => NAV_ITEMS.find((item) => item.route === route)).filter((item) => item?.visible());
    if (!visible.length) continue;
    const labelEl = document.createElement('span');
    labelEl.className = 'crm-nav__label';
    labelEl.textContent = label;
    navEl.append(labelEl);
    for (const item of visible) {
      const a = document.createElement('a');
      a.href = item.href;
      a.textContent = item.label;
      a.dataset.navRoute = item.route;
      navEl.append(a);
    }
  }
  const roles = (me?.roles ?? []).map((r) => STAFF_LABELS[r] ?? r).join(' · ');
  if (actorEl) actorEl.innerHTML = `<div>Actor: <code>${esc(me?.actor ?? '')}</code></div><div>Vai trò: ${esc(roles)}</div>`;
}

/* ---------------- Operations guide ---------------- */

const GUIDE_STEPS = [
  { route: 'dashboard', title: 'Kiểm tra chế độ Inactive', actor: 'Super Admin', phase: 'An toàn demo',
    description: 'Giữ hệ thống Inactive trong lúc nhập dữ liệu. Căn hộ mới cũng mặc định Inactive.',
    next: 'Chỉ kích hoạt khi dữ liệu đã được kiểm tra và sẵn sàng cho cư dân.', manage: canSuper },
  { route: 'users', title: 'Phân công nhân viên', actor: 'Super Admin', phase: 'Thiết lập ban đầu',
    description: 'Người dùng → Chi tiết → Vai trò nhân viên. Cấp BQL hoặc BQT cho tài khoản đã đăng ký nếu cần phân công người vận hành.',
    next: 'Bỏ qua bước này nếu đội ngũ đã được cấp quyền.', manage: canSuper, optional: true },
  { route: 'apartments', title: 'Tạo danh mục căn hộ', actor: 'BQL', phase: 'Dữ liệu nền',
    description: 'Căn hộ → Tạo căn hộ. Nhập mã căn, tòa, tầng và số phòng ngủ. Kiểm tra sức chứa: 2PN tối đa 7 người, 3PN tối đa 10 người.',
    next: 'Cần có căn hộ trước khi liên kết cư dân.', manage: isBql },
  { route: 'users', title: 'Kiểm tra người dùng', actor: 'BQL / BQT', phase: 'Dữ liệu nền',
    description: 'Người dùng → Tìm tên → Chi tiết. Kiểm tra tài khoản đã đăng ký, tag vai trò, căn hộ liên kết và danh tính. Một người có thể liên kết nhiều căn.',
    next: 'Danh sách chỉ hiện người dùng đã liên kết với tài khoản Active trên Discourse. Người chưa xuất hiện cần hoàn tất đăng ký và đồng bộ diễn đàn.', manage: () => isBql() || isBqt() },
  { route: 'tickets', title: 'Quản lý ticket và xác minh', actor: 'BQL', phase: 'Nghiệp vụ cư dân',
    description: 'Quản lý ticket → chọn tab nghiệp vụ → tiếp nhận, xử lý, hoàn thành hoặc từ chối. Tab Xác minh kiểm tra hồ sơ và duyệt liên kết thành viên; tab Cấp thẻ xử lý yêu cầu thẻ. Ticket hỗ trợ chung mở trong GLPI.',
    next: 'Căn Active phải có đúng một chủ hộ chính không thời hạn. Xác minh chỉ hoàn thành khi liên kết hợp lệ; chỉ Super Admin kích hoạt căn. Khách thuê đại diện phải có thời hạn.', manage: isBql },
  { route: 'cards', title: 'Quản lý thẻ và phương tiện', actor: 'BQL', phase: 'Nghiệp vụ cư dân',
    description: 'Quản lý ticket → Cấp thẻ để xử lý yêu cầu. Thẻ & phương tiện để quản lý hồ sơ thẻ, biển số xe, khóa, báo mất và thu hồi.',
    next: 'Chỉ xử lý cho thành viên có liên kết hiệu lực; thẻ là hồ sơ quản lý, chưa kết nối thiết bị ra vào.', manage: isBql, optional: true },
  { route: 'groups', title: 'Phân nhóm cộng đồng', actor: 'BQT', phase: 'Nghiệp vụ cộng đồng',
    description: 'Nhóm → Tạo nhóm → Thành viên. Thêm hoặc gỡ người dùng theo nhu cầu quản lý. Một tài khoản có thể thuộc nhiều nhóm.',
    next: 'Nhóm CRM không cấp quyền staff và chưa đồng bộ sang nhóm Discourse/Authentik.', manage: isBqt, optional: true },
  { route: 'voting', title: 'Lập đợt biểu quyết', actor: 'BQT', phase: 'Nghiệp vụ cộng đồng',
    description: 'Biểu quyết → Lập đợt biểu quyết. Tạo là mở ngay; cư dân có căn hộ Active và liên kết hiệu lực tự động đủ điều kiện. BQT đóng khi kết thúc.',
    next: 'Theo dõi số phiếu đã gửi, đóng đợt rồi công bố kết quả. Phiếu đã gửi không được sửa hoặc xóa.', manage: isBqt, optional: true },
  { route: 'audit', title: 'Đối soát nhật ký', actor: 'Super Admin', phase: 'Kiểm soát',
    description: 'Nhật ký hoạt động → xem ai thao tác, thời gian, đối tượng và ngữ cảnh. Dùng khi cần đối soát việc cấp quyền, liên kết, thẻ và biểu quyết.',
    next: 'Kiểm tra định kỳ hoặc khi có thay đổi cần truy vết.', manage: canSuper, optional: true },
];

function openGuide() {
  if (!me || guideDialog.open) return;
  const current = currentRoute().name;
  const navRoute = current === 'audit-logs' ? 'audit' : current;
  const roles = (me.roles ?? []).map((r) => STAFF_LABELS[r] ?? r).join(' · ');
  guideDialog.querySelector('[data-guide-content]').innerHTML = `
    <div class="notice notice--info guide-intro">
      <strong>Vai trò hiện tại: ${esc(roles)}</strong>
      <p>Bắt đầu từ Tổng quan để theo dõi số căn hộ, người dùng và yêu cầu đang chờ. Thực hiện các bước dưới đây theo nhu cầu; bước của bộ phận khác chỉ dùng để phối hợp.</p>
    </div>
    <ol class="guide-steps">${GUIDE_STEPS.map((step) => {
      const item = NAV_ITEMS.find((i) => i.route === step.route);
      const active = navRoute === step.route;
      const manage = step.manage();
      const visible = item?.visible();
      return `<li class="guide-step${active ? ' is-current' : ''}">
        <div class="guide-step-copy">
          <div class="guide-step-meta"><span>${esc(step.phase)}</span><span class="badge badge--neutral">${esc(step.actor)}</span>${step.optional ? '<span> Khi cần</span>' : ''}</div>
          <h3>${esc(step.title)}${active ? ' <span class="guide-current">Đang xem</span>' : ''}</h3>
          <p>${esc(step.description)}</p>
          <p class="small muted">${esc(step.next)}</p>
        </div>
        <div class="guide-step-action">
          ${visible ? `<a class="btn btn--secondary btn--sm" href="${esc(item.href)}" data-guide-link>${manage ? 'Mở chức năng' : 'Xem danh mục'}</a>` : '<span class="small muted">Bộ phận phụ trách</span>'}
          ${!manage && visible ? '<span class="small muted">Chỉ xem</span>' : ''}
        </div>
      </li>`;
    }).join('')}</ol>`;
  guideDialog.showModal();
  guideDialog.scrollTop = 0;
  guideDialog.querySelector('[data-guide-close]').focus();
  try { sessionStorage.setItem('minicrm-guide-seen-v1', '1'); } catch { /* guide remains available */ }
}

guideButton.addEventListener('click', openGuide);
guideDialog.addEventListener('click', (event) => {
  if (event.target.closest('[data-guide-close], [data-guide-link]') || event.target === guideDialog) guideDialog.close();
});

function setNavActive(route) {
  navEl.querySelectorAll('a').forEach((a) => {
    const active = a.dataset.navRoute === route;
    a.classList.toggle('is-active', active);
    if (active) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  });
}

/* ---------------- shared fragments ---------------- */

function userAvatarHtml(user) {
  const name = String(user.name ?? '').trim();
  const initials = name.split(/\s+/u).slice(-2).map((part) => Array.from(part)[0] ?? '').join('').toLocaleUpperCase('vi') || '?';
  return `<span class="crm-user-avatar" aria-hidden="true"><span>${esc(initials)}</span>${user.avatar_url ? `<img src="${esc(user.avatar_url)}" alt="" width="36" height="36" loading="lazy" referrerpolicy="no-referrer" data-zalo-avatar>` : ''}</span>`;
}

// An expired Zalo CDN URL should show the initials instead of a broken image.
contentEl.addEventListener('error', (event) => {
  if (event.target.matches?.('img[data-zalo-avatar]')) event.target.remove();
}, true);

function memberStatusHtml(member) {
  if (member.status === 'revoked') return '<span class="badge badge--revoked">Đã thu hồi</span>';
  const effective = member.effective ?? membershipEffective(member);
  if (!effective && (member.record_active ?? membershipEffective(member))) return '<span class="badge badge--inactive">Inactive · Demo</span>';
  if (!effective) return '<span class="badge badge--expired">Hết hạn</span>';
  return '<span class="badge badge--active">Đang hiệu lực</span>';
}

function vehicleText(card) {
  if (card.type === 'resident' && !card.motorcycle_integrated) return '<span class="muted">Thẻ cư dân</span>';
  const parts = [card.motorcycle_type, card.plate, [card.brand, card.model].filter(Boolean).join(' '), card.color]
    .filter(Boolean).map(esc);
  return parts.length ? parts.join(' · ') : '<span class="muted">—</span>';
}

function cardGlpiModeNote(row) {
  if(row.glpi_approval_mode!=='local_status'||!(row.ticket_id||row.glpi_ticket_id))return '';
  return `<div class="small muted">Duyệt tại MiniCRM${row.glpi_apartment_asset_id&&!row.glpi_apartment_linked_at?` · Asset #${esc(row.glpi_apartment_asset_id)} ghi trong nội dung, chưa gắn trực tiếp`:''}</div>`;
}

function cardStatusHtml(card) {
  const face=card.type==='resident' ? '<div class="face-status"><span class="badge badge--'+(({pending:'pending',approved:'approved',rejected:'rejected'})[card.face_status]??'neutral')+'">FaceID: '+esc(({pending:'Chờ duyệt ảnh',approved:'Đã duyệt ảnh',rejected:'Cần ảnh mới'})[card.face_status]??'Chưa có ảnh')+'</span></div>' : '';
  const status = card.effective_status ?? card.status;
  const label = CARD_STATUS_LABELS[status] ?? status;
  return `${face}<span class="${CARD_STATUS_BADGE[status] ?? 'badge badge--neutral'}">${esc(label)}</span>${cardReplacementLabel(card)?` <span class="badge badge--neutral">${esc(cardReplacementLabel(card))}</span>`:''}<div class="small muted">Tiến độ: ${esc(TICKET_PROGRESS_LABELS[cardProgress(card)])}</div>${card.glpi_ticket_id ? `<div class="small muted">GLPI #${esc(card.glpi_ticket_id)}${card.glpi_approval_id?` · Approval #${esc(card.glpi_approval_id)}`:''}</div>` : card.glpi_required ? '<div class="small muted">Chờ Ticket GLPI</div>' : ''}${card.glpi_sync_status ? `<div class="small muted">${esc(glpiSyncLabel(card.glpi_sync_status))}</div>`:''}${cardGlpiModeNote(card)}${card.glpi_sync_error?`<div class="small muted">${esc(card.glpi_sync_error)}</div>`:''}`;
}

function basicCardActionsHtml(card, { allowManage = true } = {}) {
  if (!allowManage || !isBql()) return '';
  const id = card.id;
  const btn = (kind, label, cls = 'btn--secondary') =>
    `<button type="button" class="btn ${cls} btn--sm" data-action="card-action" data-kind="${kind}" data-card-id="${id}">${label}</button>`;
  switch (card.status) {
    case 'pending': return (cardProgress(card)==='submitted'?btn('received','Tiếp nhận'):cardProgress(card)==='received'?btn('processing','Đang xử lý'):'') + (card.glpi_required && (!card.glpi_ticket_id || (!card.glpi_approval_id && !(card.glpi_approval_mode==='local_status' && card.glpi_sync_status==='synced')))
      ? (card.glpi_sync_status==='working' ? '<span class="small muted">Đang đồng bộ</span>' : btn('glpi',card.glpi_sync_status?.startsWith('uncertain_')?'Đối chiếu GLPI':'Tạo / đồng bộ GLPI'))
      : btn('activate', 'Cấp thẻ') + btn('reject', 'Từ chối', 'btn--danger-ghost'));
    case 'active': return btn('lock', 'Khóa') + btn('lost', 'Báo mất') + btn('revoke', 'Thu hồi', 'btn--danger-ghost');
    case 'locked': return btn('activate', 'Mở khóa') + btn('lost', 'Báo mất') + btn('revoke', 'Thu hồi', 'btn--danger-ghost');
    case 'lost': return (!card.replacement_state?btn('replace','Yêu cầu cấp lại'):'')+btn('revoke', 'Thu hồi', 'btn--danger-ghost');
    default: return '';
  }
}

function cardActionsHtml(card, opts = {}) {
  const base=basicCardActionsHtml(card,opts);
  if (!isBql() || opts.allowManage===false || !['pending','active','locked'].includes(card.status)) return base;
  const btn=(kind,label)=>`<button type="button" class="btn btn--secondary btn--sm" data-action="card-action" data-kind="${kind}" data-card-id="${card.id}">${label}</button>`;
  return base+(card.type==='resident' ? (card.has_face_image?btn('face-review',card.face_status==='pending'?'Xem / duyệt ảnh':'Xem / thay ảnh'):btn('face-upload','Tải ảnh FaceID')) : card.type==='car' && !card.parking_space_id ? btn('parking-assign','Gán ô xe'):'');
}

function capacityHtml(apartment) {
  const capacity = capacityOf(apartment);
  const count = apartment.member_count ?? 0;
  const pct = capacity ? Math.min(100, Math.round((count / capacity) * 100)) : 0;
  return `<div class="row-actions" style="align-items:center">
    <span>${count}/${capacity} người đang ở</span>
    <span class="capacity-bar" role="img" aria-label="${count} trên ${capacity} người đang ở">
      <span class="capacity-bar__fill${count >= capacity ? ' is-full' : ''}" style="display:block;width:${pct}%"></span>
    </span></div><div class="small muted">${apartment.total_member_count ?? count}/${apartment.total_member_capacity ?? capacity} thành viên liên kết${apartment.non_resident_owner_count ? ' (gồm chủ hộ không ở)' : ''}</div>`;
}

/** User search picker used inside dialogs. Returns {getSelected}. */
function userPicker(host, { labelText = 'Tìm người dùng theo tên' } = {}) {
  let selected = null;
  const wrapper = document.createElement('div');
  wrapper.className = 'field';
  wrapper.dataset.field = 'user_picker';
  wrapper.innerHTML = `
    <label>${esc(labelText)} *</label>
    <input type="search" autocomplete="off" placeholder="Nhập tên người dùng…">
    <div class="picker-results" hidden></div>
    <small class="field-hint" data-picker-state>Chọn một người dùng đã đăng ký trong danh sách kết quả.</small>
    <small class="field-error" data-error-for="user_id" hidden></small>`;
  host.append(wrapper);
  const input = wrapper.querySelector('input');
  const results = wrapper.querySelector('.picker-results');
  const state = wrapper.querySelector('[data-picker-state]');

  const search = debounce(async (term) => {
    if (term.trim().length < 2) { results.hidden = true; return; }
    try {
      const meta = pageOf(await api.get('/users', { search: term.trim(), per_page: 20 }));
      if (!meta.items.length) {
        results.innerHTML = '<div class="small muted" style="padding:.5rem .7rem">Không tìm thấy người dùng.</div>';
      } else {
        results.innerHTML = '';
        for (const user of meta.items) {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.innerHTML = `<span class="crm-user-name">${userAvatarHtml(user)}<span>${esc(user.name)}</span></span><span class="muted">#${user.id}</span>`;
          btn.addEventListener('error', (event) => { if (event.target.matches?.('img[data-zalo-avatar]')) event.target.remove(); }, true);
          btn.addEventListener('click', () => {
            selected = user;
            input.value = user.name;
            results.hidden = true;
            state.textContent = `Đã chọn: ${user.name} (#${user.id})`;
          });
          results.append(btn);
        }
      }
      results.hidden = false;
    } catch (error) {
      if (!handleAuthError(error)) state.textContent = error.message;
    }
  });
  input.addEventListener('input', () => {
    selected = null;
    state.textContent = 'Chọn một người dùng đã đăng ký trong danh sách kết quả.';
    search(input.value);
  });
  return { getSelected: () => selected, element: wrapper };
}

/* ---------------- Dashboard ---------------- */

async function renderDashboard() {
  setTitle('Tổng quan');
  setNavActive('dashboard');
  showLoading(contentEl);
  try {
    const d = dataOf(await api.get('/dashboard'));
    me.system_active = d.system_active;
    renderActivation();
    const link = (href, label) => `<a href="${href}">${label}</a>`;
    contentEl.innerHTML = `
      <div class="stat-grid">
        ${[
          ['Người dùng Active', d.users, '#/users', 'Xem danh sách'],
          ['Căn hộ', d.apartments, '#/apartments', 'Xem danh sách'],
          ['Liên kết đã ghi nhận', d.active_memberships, '', ''],
          ['Liên kết có quyền thực tế', d.effective_memberships, '', ''],
          ['Xác minh chờ duyệt', d.pending_verifications, isBql() ? '#/tickets?kind=verification' : '', isBql() ? 'Xét duyệt ngay' : ''],
          ['Thẻ chờ cấp', d.pending_cards, isBql() ? '#/tickets?kind=card_request' : '', isBql() ? 'Xem thẻ chờ cấp' : ''],
        ].map(([label, value, href, linkLabel]) => `
          <div class="stat-card">
            <div class="stat-card__value">${esc(value)}</div>
            <div class="stat-card__label">${esc(label)}</div>
            ${href ? link(href, linkLabel) : ''}
          </div>`).join('')}
      </div>
      <div class="panel">
        <h2>Quyền của bạn</h2>
        <p class="muted">${esc((me.roles ?? []).map((r) => STAFF_LABELS[r] ?? r).join(' · ') || '—')}
          · Thẻ chỉ là hồ sơ quản lý, chưa kết nối thiết bị kiểm soát ra vào thật.</p>
        <div class="row-actions">
          <a class="btn btn--secondary" href="#/users">Quản lý người dùng</a>
          <a class="btn btn--secondary" href="#/apartments">Quản lý căn hộ</a>
          ${isBqt() ? '<a class="btn btn--secondary" href="#/voting">Đợt biểu quyết</a>' : ''}
          ${canSuper() ? '<a class="btn btn--secondary" href="#/audit-logs">Nhật ký hoạt động</a>' : ''}
        </div>
      </div>`;
  } catch (error) {
    if (!handleAuthError(error)) showError(contentEl, error, renderDashboard);
  }
}

/* ---------------- Users ---------------- */

const usersState = { page: 1, search: '', role: '', apartment_id: '', group_id: '' };

async function renderUsers() {
  setTitle('Người dùng');
  setNavActive('users');
  contentEl.innerHTML = `
    <div class="panel">
      <p class="small muted crm-directory-note">Chỉ hiển thị tài khoản liên kết với người dùng Active trên Discourse.</p>
      <form class="toolbar" data-form="users-filter">
        <div class="field"><label for="uf-search">Tìm theo tên</label>
          <input id="uf-search" type="search" value="${esc(usersState.search)}" placeholder="Tên người dùng"></div>
        <div class="field"><label for="uf-role">Loại người dùng</label>
          <select id="uf-role">
            <option value="">Tất cả</option>
            ${['owner', 'co_owner', 'tenant_representative', 'resident', 'visitor']
              .map((r) => `<option value="${r}" ${usersState.role === r ? 'selected' : ''}>${ROLE_LABELS[r]}</option>`).join('')}
          </select></div>
        <div class="field"><label for="uf-apartment">Căn hộ</label><select id="uf-apartment"></select></div>
        <div class="field"><label for="uf-group">Nhóm</label><select id="uf-group"></select></div>
        <div class="toolbar-actions">
          <button type="submit" class="btn">Lọc</button>
          <button type="button" class="btn btn--secondary" data-action="users-reset">Xóa lọc</button>
        </div>
      </form>
      <div class="table-wrap" data-users-table></div>
      <div class="pager" data-users-pager></div>
    </div>`;
  fillApartmentSelect(contentEl.querySelector('#uf-apartment'), { selectedValue: usersState.apartment_id });
  fillGroupSelect(contentEl.querySelector('#uf-group'), usersState.group_id);
  await loadUsers();
}

async function loadUsers() {
  const table = contentEl.querySelector('[data-users-table]');
  const pager = contentEl.querySelector('[data-users-pager]');
  if (!table) return;
  showLoading(table);
  try {
    const meta = pageOf(await api.get('/users', { ...usersState, per_page: 25 }));
    if (!meta.items.length) {
      showEmpty(table, 'Không có người dùng Active nào khớp bộ lọc.');
      pager.innerHTML = '';
      return;
    }
    table.innerHTML = `
      <table class="data-table">
        <thead><tr><th>ID</th><th>Tên</th><th>Loại người dùng</th><th>Số căn hộ</th><th></th></tr></thead>
        <tbody>${meta.items.map((u) => `
          <tr>
            <td>#${u.id}</td>
            <td><div class="crm-user-name">${userAvatarHtml(u)}<strong>${esc(u.name)}</strong></div></td>
            <td>${tagsHtml(u.tags)}</td>
            <td>${esc(u.apartment_count)}</td>
            <td><a class="btn btn--secondary btn--sm" href="#/users/${u.id}">Chi tiết</a></td>
          </tr>`).join('')}</tbody>
      </table>`;
    renderPagination(pager, meta, (page) => { usersState.page = page; loadUsers(); });
  } catch (error) {
    if (!handleAuthError(error)) showError(table, error, loadUsers);
  }
}

async function renderUserDetail(userId) {
  setTitle('Chi tiết người dùng');
  setNavActive('users');
  showLoading(contentEl);
  try {
    const u = dataOf(await api.get(`/users/${userId}`));
    rememberCards(u.cards);
    setTitle(`Người dùng: ${u.name}`);
    const staffForm = canSuper() ? `
      <div class="panel">
        <div class="panel__head"><h2>Vai trò nhân viên (staff)</h2></div>
        <p class="small muted">Chỉ Super Admin cấp/thu hồi. Nhóm (Group) không tự cấp quyền staff.</p>
        <form data-form="staff" data-user-id="${u.id}">
          <div class="checkbox-set">
            <label class="checkbox"><input type="checkbox" name="staff_roles" value="bql" ${(u.staff_roles ?? []).includes('bql') ? 'checked' : ''}><span>BQL</span></label>
            <label class="checkbox"><input type="checkbox" name="staff_roles" value="bqt" ${(u.staff_roles ?? []).includes('bqt') ? 'checked' : ''}><span>BQT</span></label>
          </div>
          <p class="form-summary feedback-error" data-staff-summary role="alert" hidden></p>
          <div class="dialog-actions" style="justify-content:flex-start">
            <button type="submit" class="btn">Lưu vai trò staff</button>
          </div>
        </form>
      </div>` : '';

    contentEl.innerHTML = `
      <div class="panel">
        <div class="panel__head">
          <div class="crm-user-name crm-user-profile">${userAvatarHtml(u)}<div><h2>${esc(u.name)}</h2><p class="muted">#${u.id} · ${tagsHtml(u.tags)}</p></div></div>
          <div class="row-actions">${canSuper() ? `<a class="btn btn--secondary" href="#/audit-logs?user_id=${u.id}">Lịch sử phân loại</a>` : ''}<a class="btn btn--secondary" href="#/users">← Danh sách người dùng</a></div>
        </div>
        ${u.staff_roles?.length ? `<p class="small">Staff: ${(u.staff_roles).map((r) => `<span class="badge badge--neutral">${esc(STAFF_LABELS[r] ?? r)}</span>`).join(' ')}</p>` : ''}
        <h3>Căn hộ liên kết</h3>
        ${u.apartments?.length ? `
        <div class="table-wrap"><table class="data-table">
          <thead><tr><th>Căn hộ</th><th>Vai trò tại căn</th><th>Hiệu lực</th><th>Bắt đầu</th><th>Hạn liên kết</th><th></th></tr></thead>
          <tbody>${u.apartments.map(({ membership: m, apartment: a, effective, record_active }) => `
            <tr>
              <td>${a ? `<a href="#/apartments/${a.id}"><strong>${esc(a.code)}</strong></a> <span class="muted">${esc(a.building)} · Tầng ${esc(a.floor)}</span>` : `#${esc(m.apartment_id)}`}</td>
              <td>${roleBadge(m.role)}${m.role === 'owner' ? `<div class="small muted">${Number(m.is_residing ?? 1) ? 'Đang ở tại căn hộ' : 'Không ở tại căn hộ'}</div>` : ''}</td>
              <td>${memberStatusHtml({ ...m, effective, record_active })}</td>
              <td>${fmtDateTime(m.starts_at)}</td>
              <td>${fmtDate(m.valid_until)}</td>
              <td><div class="row-actions"><a class="btn btn--secondary btn--sm" href="#/apartments/${m.apartment_id}">Căn hộ</a>${isBql() && m.status === 'active' ? `<button type="button" class="btn btn--secondary btn--sm" data-action="member-edit" data-apt="${m.apartment_id}" data-membership="${m.id}" data-user="${u.id}">Sửa liên kết</button>` : ''}</div></td>
            </tr>`).join('')}</tbody>
        </table></div>` : '<p class="muted">Người dùng chưa liên kết căn hộ nào (khách vãng lai).</p>'}
        <p class="small muted" style="margin-top:.8rem">Nhóm: ${u.groups?.length ? u.groups.map((g) => `<span class="badge badge--neutral">${esc(g.name)}</span>`).join(' ') : '—'}</p>
      </div>
      ${staffForm}
      <div class="grid-2">
        <div class="panel">
          <h2>Danh tính liên kết</h2>
          ${u.identities?.length ? `<div class="table-wrap"><table class="data-table">
            <thead><tr><th>Nguồn</th><th>Phạm vi</th><th>Đã xác minh SĐT</th></tr></thead>
            <tbody>${u.identities.map((i) => `<tr><td>${esc(i.provider)}</td><td>${esc(i.app_scope ?? '—')}</td><td>${i.phone_verified_at ? fmtDateTime(i.phone_verified_at) : '—'}</td></tr>`).join('')}</tbody>
          </table></div>` : '<p class="muted">Không có danh tính liên kết.</p>'}
        </div>
        <div class="panel">
          <h2>Tài khoản dịch vụ</h2>
          ${u.service_accounts?.length ? `<div class="table-wrap"><table class="data-table">
            <thead><tr><th>Dịch vụ</th><th>Tài khoản</th><th>Đã xác minh</th></tr></thead>
            <tbody>${u.service_accounts.map((s) => `<tr><td>${esc(s.service)}</td><td>${esc(s.remote_username ?? '—')}</td><td>${s.verified_at ? fmtDateTime(s.verified_at) : '—'}</td></tr>`).join('')}</tbody>
          </table></div>` : '<p class="muted">Không có tài khoản dịch vụ liên kết.</p>'}
        </div>
      </div>
      <div class="panel">
        <div class="panel__head"><h2>Thẻ của người dùng</h2></div>
        ${isBql()
          ? (u.cards?.length ? `<div class="table-wrap"><table class="data-table">
              <thead><tr><th>Mã thẻ</th><th>Loại</th><th>Phương tiện</th><th>Trạng thái</th><th>Hạn thẻ</th></tr></thead>
              <tbody>${u.cards.map((c) => `<tr><td><code>${esc(c.code ?? 'Chưa cấp mã')}</code></td><td>${esc(CARD_TYPE_LABELS[c.type] ?? c.type)}</td><td>${vehicleText(c)}${c.parking_position? `<div class="small muted">Ô xe: ${esc(c.parking_position)}</div>`: ''}</td><td>${cardStatusHtml(c)}</td><td>${fmtDate(c.valid_until)}</td></tr>`).join('')}</tbody>
            </table></div>` : '<p class="muted">Người dùng chưa có thẻ nào.</p>')
          : '<p class="muted">BQT chỉ xem được danh mục người dùng/căn hộ — danh sách thẻ không hiển thị theo phân quyền máy chủ.</p>'}
      </div>${isBql() ? '<section class="panel" data-checkout-history></section>' : ''}`;
    if (isBql()) initCheckoutHistory(contentEl.querySelector('[data-checkout-history]'),`/users/${userId}/checkout-history`);
  } catch (error) {
    if (!handleAuthError(error)) showError(contentEl, error, () => renderUserDetail(userId));
  }
}

/* ---------------- Apartments ---------------- */

const aptsState = { page: 1, search: '', archived: 0, bedrooms_defaulted: 0 };
function apartmentManagementBadges(a) {
  return `${a.bqt_managed?'<span class="badge badge--pending">BQT quản lý tạm</span>':''}${a.is_shophouse?' <span class="badge badge--neutral">Shophouse</span>':''}`;
}
const isDevApartment=a=>['a6dev-1501','a6dev-1502','a6dev-1503','s2-0-28-dev'].includes(String(a.code).toLowerCase());
const provisionalBedroomBadge=a=>a.bedrooms_defaulted?'<span class="badge badge--pending" title="Tạm mặc định 2 phòng ngủ. Kiểm tra và xác nhận khi có cư dân.">Dữ liệu mặc định · 2 PN</span>':'';
const provisionalLocationBadge=a=>a.building_defaulted||a.floor_defaulted?`<span class="badge badge--pending" title="${a.building_defaulted?'Tháp chưa xác minh. ':''}${a.floor_defaulted?'Tầng chưa xác minh.':''}">Vị trí mặc định</span>`:'';
const devArchiveButton=a=>canSuper()&&isDevApartment(a)?`<button type="button" class="btn btn--secondary btn--sm" data-action="apt-archive-dev" data-id="${a.id}" data-archived="${a.archived_at?'1':'0'}">${a.archived_at?'Khôi phục căn dev':'Xóa căn dev'}</button>`:'';

async function renderApartments() {
  setTitle('Căn hộ');
  setNavActive('apartments');
  contentEl.innerHTML = `
    <div class="panel">
      <div class="panel__head panel__head--filters">
        <form class="toolbar" data-form="apartments-filter">
          <div class="field"><label for="af-search">Tìm theo mã căn</label>
            <input id="af-search" type="search" value="${esc(aptsState.search)}" placeholder="VD: A6-1501"></div>
          <button type="submit" class="btn">Tìm</button>
        </form>
        ${isBql() ? '<button type="button" class="btn" data-action="apt-create">Tạo căn hộ</button><button type="button" class="btn btn--secondary" data-action="apt-clone-glpi-all">Clone tất cả căn hộ GLPI</button><button type="button" class="btn btn--secondary" data-action="apt-clone-glpi">Clone từng căn</button>' : ''}
      </div>
      <div data-glpi-import-status aria-live="polite" hidden></div>
      <div class="table-wrap" data-apts-table></div>
      <div class="pager" data-apts-pager></div>
    </div>`;
  await loadApartments();
}

async function loadApartments() {
  const table = contentEl.querySelector('[data-apts-table]');
  const pager = contentEl.querySelector('[data-apts-pager]');
  if (!table) return;
  showLoading(table);
  try {
    const meta = pageOf(await api.get('/apartments', { ...aptsState, per_page: 25 }));
    if (!meta.items.length) { showEmpty(table, 'Chưa có căn hộ nào.'); pager.innerHTML = ''; return; }
    table.innerHTML = `
      <table class="data-table">
        <thead><tr><th>Mã căn</th><th>Tòa</th><th>Tầng</th><th>Phòng ngủ</th><th>GLPI Asset</th><th>Sức chứa</th><th>Trạng thái căn</th><th></th></tr></thead>
        <tbody>${meta.items.map((a) => `
          <tr>
            <td><a href="#/apartments/${a.id}"><strong>${esc(a.code)}</strong></a>${String(a.code).toLowerCase()==='s2-0-28-dev'?' <span class="badge badge--neutral">Demo</span>':''}${apartmentManagementBadges(a)?`<div>${apartmentManagementBadges(a)}</div>`:''}</td>
            <td>${esc(a.building)}${a.building_defaulted?'<div class="small muted">Chờ xác minh</div>':''}</td><td>${esc(a.floor)}${a.floor_defaulted?'<div class="small muted">Chờ xác minh</div>':''}</td><td>${esc(a.bedrooms)}${a.bedrooms_defaulted?`<div>${provisionalBedroomBadge(a)}</div>`:''}${a.glpi_asset_id&&a.glpi_bedrooms_label&&String(a.glpi_bedrooms_label).replace(/\s/g,'').toUpperCase()!==`${a.bedrooms}PN`?`<div class="small muted">GLPI: ${esc(a.glpi_bedrooms_label)}</div>`:''}</td><td>${a.glpi_asset_id?`#${esc(a.glpi_asset_id)}`:'<span class="muted">Chưa liên kết</span>'}${provisionalLocationBadge(a)?`<div>${provisionalLocationBadge(a)}</div>`:''}</td>
            <td>${capacityHtml(a)}</td>
            <td>${a.archived_at?'<span class="badge badge--neutral">Đã xóa mềm</span>':activationBadge(Boolean(a.is_active))}${a.is_active && !me.system_active ? '<div class="small muted">Hệ thống đang Inactive</div>' : ''}</td>
            <td><div class="row-actions">
              <a class="btn btn--secondary btn--sm" href="#/apartments/${a.id}">Chi tiết</a>
              ${isBql()&&!a.archived_at ? `<button type="button" class="btn btn--secondary btn--sm" data-action="apt-edit" data-id="${a.id}">Sửa</button>` : ''}${devArchiveButton(a)}
            </div></td>
          </tr>`).join('')}</tbody>
      </table>`;
    renderPagination(pager, meta, (page) => { aptsState.page = page; loadApartments(); });
  } catch (error) {
    if (!handleAuthError(error)) showError(table, error, loadApartments);
  }
}

async function cloneAllGlpiApartments(button) {
  if(!await confirmDialog({title:'Clone tất cả căn hộ từ GLPI?',message:'Đọc căn hộ thật và căn demo S2-0-28-dev trong entity đã cấu hình. Bỏ qua những căn dev khác. Lấy số PN thật từ GLPI; chỉ mặc định 2 PN khi chưa có số PN được hỗ trợ. Căn mới ở trạng thái Inactive. Cập nhật số PN căn đã có nếu không xung đột hạn mức; không sao chép cư dân hoặc thẻ, không sửa GLPI.',confirmLabel:'Bắt đầu clone'}))return;
  const host=contentEl.querySelector('[data-glpi-import-status]');
  if(!host)return;
  button.disabled=true;
  host.hidden=false;
  const totals={created:0,existing:0,skipped:0,skipped_dev:0,defaulted:0,location_defaulted:0,location_updated:0,bedrooms_updated:0};
  const errors=[];
  const bedroomConflicts=[];
  let offset=0;
  const status=(message)=>{
    host.innerHTML=`<div class="notice notice--info"><strong>${esc(message)}</strong><p>Tạo mới: ${totals.created} · Đã có / cập nhật: ${totals.existing} · Bỏ qua: ${totals.skipped} (dev: ${totals.skipped_dev}) · 2 PN mặc định: ${totals.defaulted} · Vị trí mặc định: ${totals.location_defaulted} · Đã bổ sung vị trí: ${totals.location_updated} · Đã cập nhật PN: ${totals.bedrooms_updated}</p>${bedroomConflicts.length?`<details><summary>${bedroomConflicts.length} căn chưa cập nhật PN do xung đột hạn mức</summary><ul>${bedroomConflicts.map(item=>`<li>${esc(item.code)} (#${esc(item.id)}): Hạn mức mới thấp hơn số cư dân hoặc thẻ hiện tại.</li>`).join('')}</ul></details>`:''}${totals.defaulted||totals.location_defaulted?'<p>Các căn có tag dữ liệu mặc định được giữ lại để xác minh; lần đồng bộ sau sẽ bổ sung vị trí và số PN hợp lệ từ GLPI.</p>':''}${errors.length?`<details><summary>${errors.length} căn cần kiểm tra</summary><ul>${errors.map(item=>`<li>${esc(item.code)} (#${esc(item.id)}): ${esc(item.reason==='glpi_clone_missing_data'?'Thiếu mã hoặc ID căn hợp lệ':item.reason==='glpi_clone_duplicate'?'Trùng mã hoặc xung đột liên kết':item.reason==='glpi_clone_archived'?'Căn dev đã xóa mềm':item.reason)}</li>`).join('')}</ul></details>`:''}</div>`;
  };
  try {
    do {
      status('Đang đọc GLPI từ vị trí '+offset+'…');
      const result=dataOf(await api.post('/apartments/clone-glpi-all',{offset}));
      for(const key of Object.keys(totals))totals[key]+=result[key]??0;
      errors.push(...result.errors);
      bedroomConflicts.push(...(result.bedrooms_conflicts??[]));
      if(result.next!==null&&(!Number.isInteger(result.next)||result.next<=offset))throw new Error('GLPI trả về phân trang không hợp lệ.');
      offset=result.next;
    }while(offset!==null);
    status('Đã hoàn tất đồng bộ căn hộ GLPI.');
    toast('Đã đồng bộ '+(totals.created+totals.existing)+' căn hộ.');
  }catch(error){status('Đồng bộ tạm dừng: '+error.message+'. Có thể chạy lại an toàn.');toast(error.message,'error');}
  finally{button.disabled=false;apartmentOptionsPromise=null;if(host.isConnected){aptsState.page=1;await loadApartments();}}
}

async function cloneGlpiApartment() {
  let preview;
  const lookup=await formDialog({
    title:'Clone căn hộ từ GLPI',submitLabel:'Đọc thông tin GLPI',
    fields:[{name:'reference',label:'Mã căn hộ hoặc Asset ID GLPI',type:'text',required:true,hint:'VD: S2-0-28-dev hoặc 1040. Không cần nhập tòa, tầng, số PN.'}],
    onSubmit:async v=>{preview=dataOf(await api.get('/apartments/glpi-preview',{reference:v.reference.trim()}));}
  });
  if(!lookup||!preview)return;
  let result;
  const accepted=await formDialog({
    title:'Xác nhận clone '+preview.code,submitLabel:'Clone vào MiniCRM',
    fields:[],
    renderExtra:host=>{
      const detail=document.createElement('div');
      detail.className='notice notice--info';
      detail.innerHTML=`<strong>${esc(preview.code)} · GLPI #${esc(preview.glpi_asset_id)}</strong><p>Tháp ${esc(preview.building)} · Tầng ${esc(preview.floor)} · ${esc(preview.bedrooms)} PN</p>${preview.bedrooms_defaulted||preview.building_defaulted||preview.floor_defaulted?`<p>${provisionalBedroomBadge(preview)} ${provisionalLocationBadge(preview)} · Chờ xác minh.</p>`:''}${glpiFields(preview.fields)}<p>Căn mới ở trạng thái Inactive. Không sửa GLPI, không tự cấp quyền cư dân hoặc sao chép thẻ.</p>`;
      host.prepend(detail);
    },
    onSubmit:async()=>{result=dataOf(await api.post('/apartments/clone-glpi',{glpi_asset_id:preview.glpi_asset_id,code:preview.code}));}
  });
  if(accepted&&result){
    apartmentOptionsPromise=null;
    toast(result.bedrooms_conflict?'Chưa cập nhật số PN do xung đột hạn mức.':result.created?'Đã clone căn hộ '+result.code:'Đã cập nhật dữ liệu căn hộ từ GLPI.',result.bedrooms_conflict?'error':undefined);
    window.location.hash=`#/apartments/${result.id}`;
  }
}

async function apartmentForm(apartment = null) {
  const capacityHint = '2 phòng ngủ → tối đa 7 người; 3 phòng ngủ → tối đa 10 người.';
  const values = await formDialog({
    title: apartment ? `Sửa căn hộ ${apartment.code}` : 'Tạo căn hộ mới',
    submitLabel: apartment ? 'Lưu thay đổi' : 'Tạo căn hộ',
    fields: [
      { name: 'code', label: 'Mã căn hộ', type: 'text', required: true, value: apartment?.code ?? '', hint: 'VD: A6-1501. Không trùng với căn khác.' },
      { name: 'building', label: 'Tòa nhà', type: 'text', required: true, value: apartment?.building ?? '' },
      { name: 'floor', label: 'Tầng', type: 'text', required: true, value: apartment?.floor ?? '' },
      ...(apartment?.building_defaulted||apartment?.floor_defaulted?[{name:'confirm_location',label:'Xác minh vị trí',type:'checkboxes',value:[],options:[{value:'yes',label:'Đã xác nhận chính xác tháp và tầng'}],hint:'Nếu chưa xác nhận, hệ thống giữ tag và tiếp tục bổ sung vị trí từ GLPI.'}]:[]),
      { name: 'bedrooms', label: 'Số phòng ngủ', type: 'select', required: true, value: String(apartment?.bedrooms ?? 2), hint: capacityHint,
        options: [{ value: '2', label: '2 phòng ngủ (tối đa 7 người)' }, { value: '3', label: '3 phòng ngủ (tối đa 10 người)' }] },
      ...(apartment?.bedrooms_defaulted?[{name:'confirm_bedrooms',label:'Xác minh số phòng ngủ',type:'checkboxes',value:[],options:[{value:'yes',label:'Đã xác nhận số phòng ngủ thực tế với cư dân'}],hint:'Giữ cảnh báo nếu chưa xác minh.'}]:[]),
    ],
    onSubmit: async (v) => {
      const body = { code: v.code.trim(), building: v.building.trim(), floor: v.floor.trim(), bedrooms: Number(v.bedrooms),confirm_bedrooms:v.confirm_bedrooms?.includes('yes')??false,confirm_location:v.confirm_location?.includes('yes')??false };
      if (apartment) await api.put(`/apartments/${apartment.id}`, body);
      else await api.post('/apartments', body);
      apartmentOptionsPromise = null;
    },
  });
  if (values) {
    toast(apartment ? 'Đã sửa căn hộ.' : 'Đã tạo căn hộ.');
    const detail = document.querySelector('[data-apt-detail]');
    if (detail) renderApartmentDetail(Number(detail.dataset.aptDetail)); else loadApartments();
  }
}

const glpiSlotLabels={unchecked:'Chưa đối chiếu',empty:'Slot trống',no_code:'Chưa có mã',type_unconfigured:'Chưa cấu hình loại Asset',matched:'Khớp mã GLPI',not_found:'Chưa tìm thấy mã',ambiguous:'Trùng / không rõ mã',unavailable:'Không đọc được GLPI',inactive:'Chưa hiệu lực',no_account:'Chưa có tài khoản GLPI',in_group:'Đã có trong Department',ready_to_add:'Khớp user · Chờ thêm'};
Object.assign(glpiSlotLabels,{relation_mismatch:'Sai liên kết Asset GLPI',parent_unverified:'Chưa xác minh Asset cha'});
Object.assign(glpiSlotLabels,{members_unsupported:'API chưa hỗ trợ đọc thành viên Group',group_unverified:'Chưa xác minh được Group GLPI'});
const glpiFieldLabels={groups:'Group GLPI',layout:'Layout',loai_hinh:'Loại hình',so_phieu_bieu_quyet:'Số phiếu biểu quyết',so_phong_ngu:'Số PN',thap:'Tháp',dien_tich_thong_thuy:'Diện tích thông thuỷ (m²)',dien_tich_tim_tuong:'Diện tích tim tường (m²)',hinh_layout:'Hình Layout',tong_dien_tich_o_xe:'Tổng diện tích ô xe (m²)',dien_tich:'Diện tích (m²)',can_ho:'Asset căn hộ',ho_ten_chu_the:'Họ tên chủ thẻ',bien_so_xe_may:'Biển số xe máy',o_xe:'Asset ô xe',bien_so_oto:'Biển số ô tô',loai_xe:'Loại xe',nhan_hieu:'Nhãn hiệu',mau_sac:'Màu sắc'};
function glpiFields(fields) {
  return fields&&Object.keys(fields).length?`<dl class="glpi-field-list">${Object.entries(fields).map(([key,value])=>`<div><dt>${esc(glpiFieldLabels[key]??key)}</dt><dd>${esc(value??'Chưa có dữ liệu')}</dd></div>`).join('')}</dl>`:'';
}
function slotBadge(state) {
  const tone=['matched','in_group'].includes(state)?'active':['ambiguous','unavailable','relation_mismatch'].includes(state)?'rejected':['ready_to_add','not_found','no_code','type_unconfigured','no_account','parent_unverified','members_unsupported','group_unverified'].includes(state)?'pending':'neutral';
  return `<span class="badge badge--${tone}">${esc(glpiSlotLabels[state]??state)}</span>`;
}
function glpiLinkedPreview(linked) {
  if(!linked)return '';
  const parking=linked.parking??[], cards=linked.resident_cards??[];
  const item=(s,label)=>`<article class="glpi-slot"><small>${esc(label)}</small><strong>${esc(s.code)}</strong><small>GLPI #${esc(s.remote_id)}</small>${s.local_match?'<span class="badge badge--active">Đã liên kết</span>':'<span class="badge badge--pending">Chưa có liên kết MiniCRM</span>'}${glpiFields(s.fields)}</article>`;
  return `<h3>Asset con trên GLPI</h3>${linked.unavailable?.length?'<p class="muted">Chưa đọc đầy đủ quan hệ Asset qua API GLPI. Không giả định danh sách trống.</p>':''}
    ${parking.length?parking.map(p=>`<div class="glpi-parking-slot">${item(p,'Ô xe')}<div class="glpi-slot-grid">${p.cards.map(c=>item(c,'Thẻ ô tô')).join('')}</div></div>`).join(''):'<p class="muted">Chưa tìm thấy ô xe liên kết.</p>'}
    ${parking.some(p=>!p.local_match)?'<button type="button" class="btn" data-glpi-import-parking>Nhập ô xe đã xác minh</button>':''}
    ${cards.length?`<h4>Thẻ cư dân trên GLPI</h4><div class="glpi-slot-grid">${cards.map(c=>item(c,'Thẻ cư dân')).join('')}</div>`:''}
    <p class="small muted">Thẻ cần có hồ sơ cấp thẻ trong MiniCRM; không tự gán thẻ cho người dựa vào tên.</p>`;
}
function glpiAssetSlot(slot,title) {
  return `<article class="glpi-slot ${slot.remote_state==='empty'?'glpi-slot--empty':''}"><div class="small muted">${esc(title)}</div><strong>${esc(slot.code??(slot.record_id?'Chờ cấp mã':'Chưa sử dụng'))}</strong>${slot.lookup_code&&slot.lookup_code!==slot.code?`<small>Mã GLPI: ${esc(slot.lookup_code)}</small>`:''}${slot.holder?`<small>${esc(slot.holder)}</small>`:''}${slot.card_type==='motorcycle'?'<small>Thẻ tích hợp xe máy</small>':''}<div>${slotBadge(slot.remote_state)}</div>${slot.remote_id?`<small class="muted">GLPI #${esc(slot.remote_id)}</small>`:''}${glpiFields(slot.fields)}</article>`;
}
async function initGlpiSlots(host,apartmentId) {
  if(!host)return;
  const path=`/apartments/${apartmentId}/glpi-slots`;
  const body=host.querySelector('[data-glpi-slot-body]'), button=host.querySelector('[data-glpi-compare]');
  function render(data) {
    const d=data.department;
    const residents=d.members.map(m=>`<article class="glpi-slot"><div class="small muted">${esc(ROLE_LABELS[m.role]??m.role)}</div><strong>${esc(m.name??'#'+m.user_id)}</strong><div><span class="badge badge--${m.effective?'active':'neutral'}">${m.effective?'Đang hiệu lực MiniCRM':'Chưa hiệu lực MiniCRM'}</span></div><small class="muted">Thành viên Group GLPI</small><div>${slotBadge(m.remote_state)}</div>${m.remote_user_id?`<small>GLPI User #${esc(m.remote_user_id)}</small>`:''}${m.effective&&d.ticket_requester_mode==='service'?'<small class="muted">Ticket dùng tài khoản API chung</small>':''}</article>`).join('');
    const household=d.household.map(m=>`<article class="glpi-slot"><div class="small muted">Hồ sơ cư dân</div><strong>${esc(m.name)}</strong><div>${slotBadge(m.remote_state)}</div></article>`).join('');
    const empty=Array.from({length:Math.max(0,d.capacity-d.occupied)},(_,i)=>`<article class="glpi-slot glpi-slot--empty"><small class="muted">Slot trống ${i+1}</small><strong>Chưa có thành viên</strong></article>`).join('');
    body.innerHTML=`<div class="glpi-slot-context"><div>${glpiAssetSlot({...data.apartment,fields:data.apartment.fields??data.glpi_apartment?.fields},'Asset căn hộ')}</div><article class="glpi-slot"><small class="muted">Department · Group</small><strong>${esc(d.code)}</strong><div>${slotBadge(d.remote_state)}</div>${d.remote_id?`<small>GLPI Group #${esc(d.remote_id)}${d.remote_member_count!=null?` · ${esc(d.remote_member_count)} thành viên`:''}</small>`:''}${d.remote_error?`<small class="muted">${esc(d.remote_error)}</small>`:''}</article></div>
      ${data.apartment.glpi_bedrooms&&(data.apartment.glpi_bedrooms!==data.apartment.local_bedrooms||data.apartment.local_bedrooms_defaulted)?`<div class="glpi-slot"><strong>GLPI: ${esc(data.apartment.glpi_bedrooms)}PN · MiniCRM: ${esc(data.apartment.local_bedrooms)}PN</strong><p class="small muted">Kiểm tra số PN thực tế và hạn mức trước khi xác nhận cấu hình GLPI.</p><button type="button" class="btn" data-glpi-apply-bedrooms>Áp dụng số PN GLPI</button></div>`:''}
      <h3>Slot thành viên Department <span class="small muted">${d.occupied}/${d.capacity} người ở</span></h3><div class="glpi-slot-grid">${residents}${household}${empty}</div><p class="small muted">Tự lấy từ liên kết căn hộ còn hiệu lực. ${d.ticket_requester_mode==='service'?'Cư dân không cần tài khoản GLPI riêng để gửi ticket. Trạng thái thành viên Group là thông tin riêng.':'Hồ sơ chưa có tài khoản không thể vào GLPI.'} Không cấp quyền quản lý Group hoặc tự chọn user.</p>${data.department_write_enabled&&d.remote_state==='matched'&&d.members.some(m=>m.remote_state==='ready_to_add')?'<button type="button" class="btn" data-department-add>Thêm tất cả user đã khớp</button>':'<p class="small muted">'+(data.department_write_enabled?'Đối chiếu mã trước khi thêm thành viên.':'Đang ở chế độ chỉ đối chiếu; chưa bật quyền ghi Department.')+'</p>'}
      <h3>Slot thẻ cư dân / xe máy <span class="small muted">${data.resident_cards.filter(s=>s.record_id).length}/${data.resident_cards.length}</span></h3><div class="glpi-slot-grid">${data.resident_cards.map(s=>glpiAssetSlot(s,`Slot thẻ ${s.slot}`)).join('')}</div>
      <h3>Slot ô xe và thẻ ô tô</h3>${data.parking.length?data.parking.map(p=>`<div class="glpi-parking-slot">${glpiAssetSlot(p,'Asset ô xe')}<div class="glpi-slot-grid">${p.cards.map(s=>glpiAssetSlot(s,`Slot thẻ ô tô ${s.slot}`)).join('')}</div></div>`).join(''):'<p class="muted">Chưa có ô xe được gắn với căn hộ.</p>'}
      ${data.unassigned_car_cards?.length?`<h3>Thẻ ô tô chưa có ô xe</h3><div class="glpi-slot-grid">${data.unassigned_car_cards.map(s=>glpiAssetSlot(s,'Chờ gắn ô xe')).join('')}</div>`:''}
      ${glpiLinkedPreview(data.linked_assets)}
      ${data.checked_at?`<p class="small muted">Đối chiếu lúc ${esc(fmtDateTime(data.checked_at))}. Thông tin căn hộ đã xác minh được cập nhật cho Mini App; không tạo hoặc sửa Asset GLPI.</p>`:''}`;
    body.querySelector('[data-glpi-apply-bedrooms]')?.addEventListener('click',async e=>{
      const apply=e.currentTarget;
      if(!await confirmDialog({title:'Áp dụng số phòng ngủ từ GLPI?',message:'Cập nhật hạn mức thành viên và thẻ theo số PN GLPI. Hệ thống từ chối nếu số cư dân hoặc số thẻ hiện có vượt hạn mức mới.',confirmLabel:'Áp dụng'}))return;
      apply.disabled=true;button.disabled=true;
      try{const result=dataOf(await api.post(path+'/apply-bedrooms',{}));toast(`Đã áp dụng ${result.bedrooms}PN.`);renderApartmentDetail(apartmentId);}
      catch(error){toast(error.message,'error');}
      finally{apply.disabled=false;button.disabled=false;}
    });
    const importParking=body.querySelector('[data-glpi-import-parking]');
    importParking?.addEventListener('click',async()=>{
      if(!await confirmDialog({title:'Nhập ô xe từ GLPI?',message:'Chỉ thêm ô xe chưa có trong MiniCRM, đã đối chiếu đúng căn hộ. Không di chuyển ô xe giữa các căn hộ hoặc cấp thẻ tự động.',confirmLabel:'Nhập ô xe'}))return;
      importParking.disabled=true;button.disabled=true;
      try{const result=dataOf(await api.post(path+'/import-parking',{}));toast(`Đã nhập ${result.created} ô xe; ${result.conflicts} mục cần kiểm tra.`);renderApartmentDetail(apartmentId);}
      catch(error){toast(error.message,'error');}
      finally{importParking.disabled=false;button.disabled=false;}
    });
    const add=body.querySelector('[data-department-add]');
    add?.addEventListener('click',async()=>{
      if(!await confirmDialog({title:'Thêm người dùng vào Department?',message:'Chỉ thêm người có liên kết căn hộ còn hiệu lực, khớp chính xác tài khoản GLPI và chưa ở Group. Không cấp quyền quản lý.',confirmLabel:'Thêm user'}))return;
      add.disabled=true;button.disabled=true;
      try{const result=dataOf(await api.post(path+'/department-members',{}));toast(`Đã thêm ${result.added} người dùng${result.failed?' · Có lỗi, cần đối chiếu lại':''}.`,result.failed?'error':undefined);render({...data,department:result.department});}
      catch(error){toast(error.message,'error');}
      finally{add.disabled=false;button.disabled=false;}
    });
  }
  async function load(compare=false) {
    button.disabled=true;button.textContent=compare?'Đang đối chiếu…':'Đối chiếu mã GLPI';
    try{const data=dataOf(await (compare?api.post(path+'/compare',{}):api.get(path)));if(host.isConnected)render(data);}
    catch(error){if(host.isConnected)showError(body,error,()=>load(compare));}
    finally{button.disabled=false;button.textContent='Đối chiếu mã GLPI';}
  }
  button.addEventListener('click',()=>load(true));
  await load();
}

async function renderApartmentDetail(apartmentId) {
  setTitle('Chi tiết căn hộ');
  setNavActive('apartments');
  showLoading(contentEl);
  try {
    const a = dataOf(await api.get(`/apartments/${apartmentId}`));
    setTitle(`Căn hộ ${a.code}`);
    rememberCards(a.cards);
    contentEl.innerHTML = `<div data-apt-detail="${a.id}"></div>`;
    const host = contentEl.querySelector('[data-apt-detail]');
    host.innerHTML = `
      <div class="panel" style="margin-bottom:1.2rem">
        <div class="panel__head">
          <div><h2>Căn hộ ${esc(a.code)}${String(a.code).toLowerCase()==='s2-0-28-dev'?' <span class="badge badge--neutral">Demo</span>':''} ${apartmentManagementBadges(a)}</h2><p class="muted">${esc(a.building)} · Tầng ${esc(a.floor)} · ${esc(a.bedrooms)} phòng ngủ</p></div>
          <div class="row-actions">
            <a class="btn btn--secondary" href="#/apartments">← Danh sách căn hộ</a>
            ${isBql() ? '<button type="button" class="btn btn--secondary" data-open-apt-history>Lịch sử căn hộ</button>' : ''}
            ${isBql()&&!a.archived_at ? `<button type="button" class="btn btn--secondary" data-action="apt-edit" data-id="${a.id}">Sửa căn hộ</button>` : ''}${devArchiveButton(a)}
          </div>
        </div>
        ${a.bedrooms_defaulted?`<div class="notice notice--info">${provisionalBedroomBadge(a)}<p>Căn clone tạm dùng hạn mức 2 PN. BQL cập nhật số phòng ngủ thực tế khi xác minh cư dân.</p></div>`:''}
        ${a.building_defaulted||a.floor_defaulted?`<div class="notice notice--info">${provisionalLocationBadge(a)}<p>Tháp hoặc tầng chưa được xác minh. Cập nhật khi có dữ liệu GLPI hoặc xác nhận trong Sửa căn hộ.</p></div>`:''}
        ${a.archived_at?'<div class="notice notice--info">Căn dev đã xóa mềm. Khôi phục trước khi thao tác; không tự kích hoạt lại.</div>':''}
        <dl class="kv">
          <dt>Trạng thái căn</dt><dd>${activationBadge(Boolean(a.is_active))} ${canSuper() ? `<button type="button" class="btn btn--secondary btn--sm" data-action="apt-activation" data-id="${a.id}" data-active="${a.is_active ? '1' : '0'}">${a.is_active ? 'Chuyển Inactive' : 'Kích hoạt căn hộ'}</button>` : ''}<p class="small muted">${me.system_active && a.is_active ? 'Căn hộ đang được phép vận hành.' : 'Chỉ quản lý hồ sơ demo, chưa cấp quyền cư dân.'}</p></dd>
          <dt>Chủ hộ chính</dt><dd>${a.owner_ready ? esc(a.members.find(m=>m.role==='owner' && m.record_active)?.name ?? 'Đã có chủ hộ') : a.management_ready ? `<span class="badge badge--pending">${a.bqt_managed?'BQT quản lý tạm':'Shophouse chưa có chủ hộ'}</span>` : '<span class="badge badge--pending">Chưa có chủ hộ chính hợp lệ</span>'}</dd>
          <dt>Quản lý / loại căn</dt><dd>${canSuper()&&!a.archived_at?`<div data-apt-management><div class="row-actions"><label><input type="checkbox" name="bqt_managed" ${a.bqt_managed?'checked':''} ${a.owner_count?'disabled':''}> BQT quản lý tạm</label><label><input type="checkbox" name="is_shophouse" ${a.is_shophouse?'checked':''}> Shophouse</label><button type="button" class="btn btn--secondary btn--sm" data-action="apt-management" data-id="${a.id}">Lưu</button></div><p class="small muted">BQT hoặc Shophouse cho phép kích hoạt căn chưa có chủ hộ. Không tạo người cư trú hoặc quyền bỏ phiếu.</p></div>`:apartmentManagementBadges(a)||'Căn hộ thông thường'}</dd>
          <dt>Sức chứa</dt><dd>${capacityHtml(a)}</dd>
        </dl>
      </div>

      ${isBql()?`<section class="panel glpi-slot-panel" data-glpi-slots><div class="panel__head"><div><h2>GLPI Asset &amp; Department</h2><p class="small muted">Slot tự nhận theo căn hộ ${esc(a.code)}; không cần chọn lại tài sản hay người dùng.</p></div><button type="button" class="btn btn--secondary" data-glpi-compare>Đối chiếu mã GLPI</button></div><div data-glpi-slot-body><p class="muted">Đang tải slot…</p></div></section>`:''}
      ${isBql()? `<div class="panel" style="margin-bottom:20px"><div class="panel__head"><h2>Ô xe ô tô</h2><button class="btn btn--sm" data-parking-add>Thêm ô xe</button></div><p class="muted">Mỗi ô xe tối đa 2 thẻ.</p>${(a.parking_spaces??[]).map(space=>`<div class="row-actions" style="margin:10px 0"><strong>${esc(space.code)}</strong><span>${space.used}/2 thẻ</span><button class="btn btn--secondary btn--sm" data-parking-edit="${space.id}">Sửa</button></div>`).join('')||'<p>Chưa có ô xe.</p>'}</div>`:''}
      <div class="panel" style="margin-bottom:20px"><p>Thẻ cư dân / xe máy: <strong>${a.card_quota?.used??0}/${a.card_quota?.limit??0}</strong> · Tích hợp xe máy tính 1 thẻ.</p></div>
      <div class="panel">
        <div class="panel__head">
          <h2>Thẻ của căn hộ</h2>
          ${isBql() ? `<button type="button" class="btn btn--sm" data-action="card-create" data-apt="${a.id}">Yêu cầu cấp thẻ</button>` : ''}
        </div>
        ${isBql()
          ? (a.cards?.length ? `<div class="table-wrap"><table class="data-table">
              <thead><tr><th>Mã thẻ</th><th>Loại</th><th>Phương tiện</th><th>Người dùng</th><th>Trạng thái</th><th></th></tr></thead>
              <tbody>${a.cards.map((c) => `
                <tr>
                  <td><code>${esc(c.code ?? 'Chưa cấp mã')}</code></td>
                  <td>${esc(CARD_TYPE_LABELS[c.type] ?? c.type)}</td>
                  <td>${vehicleText(c)}</td>
                  <td>${c.user_id ? `<a href="#/users/${c.user_id}">${esc(c.user_name ?? `#${c.user_id}`)}</a>` : `${esc(c.user_name ?? '—')} <span class="small muted">· Chưa có Zalo</span>`}</td>
                  <td>${cardStatusHtml(c)}</td>
                  <td><div class="row-actions">${cardActionsHtml(c)}</div></td>
                </tr>`).join('')}</tbody>
            </table></div>` : '<p class="muted">Căn hộ chưa có thẻ nào.</p>')
          : '<p class="muted">Danh sách thẻ chỉ hiển thị cho BQL/Super Admin theo phân quyền máy chủ.</p>'}
      </div>${isBql() ? '<section class="panel" data-apartment-history></section>' : ''}
      <div class="panel" style="margin-bottom:1.2rem">
        <div class="panel__head">
          <h2>Thành viên căn hộ</h2>
          ${isBql() ? `<div class="row-actions"><button type="button" class="btn btn--sm" data-action="member-add" data-apt="${a.id}">Thêm người có tài khoản</button><button type="button" class="btn btn--secondary btn--sm" data-action="household-add" data-apt="${a.id}">Thêm người chưa có Zalo</button></div>` : ''}
        </div>
        ${a.members?.length ? `<div class="table-wrap"><table class="data-table">
          <thead><tr><th>Người dùng</th><th>Vai trò</th><th>Trạng thái</th><th>Bắt đầu</th><th>Hạn liên kết</th><th></th></tr></thead>
          <tbody>${a.members.map((m) => `
            <tr>
              <td><a href="#/users/${m.user_id}"><strong>${esc(m.name ?? `User #${m.user_id}`)}</strong></a> <span class="muted">#${m.user_id}</span></td>
              <td>${roleBadge(m.role)}${m.role === 'owner' ? `<div class="small muted">${Number(m.is_residing ?? 1) ? 'Đang ở tại căn hộ' : 'Không ở tại căn hộ'}</div>` : ''}<div class="small muted">Quan hệ: ${esc(RELATIONSHIP_LABELS[m.relationship] ?? 'Chưa xác nhận')}</div></td>
              <td>${memberStatusHtml(m)}</td>
              <td>${fmtDateTime(m.starts_at)}</td>
              <td>${m.valid_until ? fmtDate(m.valid_until) : '<span class="muted">Không hạn</span>'}</td>
              <td><div class="row-actions">
                <a class="btn btn--secondary btn--sm" href="#/users/${m.user_id}">Hồ sơ</a>
                  ${isBql() && m.status === 'active' ? `<button type="button" class="btn btn--secondary btn--sm" data-action="member-edit" data-apt="${a.id}" data-membership="${m.id}">Sửa</button>` : ''}
                ${isBql() && m.status === 'active' ? `<button type="button" class="btn btn--danger-ghost btn--sm" data-action="member-remove" data-apt="${a.id}" data-membership="${m.id}" data-name="${esc(m.name ?? '')}">Trả căn</button>` : ''}
              </div></td>
            </tr>`).join('')}</tbody>
        </table></div>` : '<p class="muted">Căn hộ chưa có thành viên.</p>'}
        <p class="small muted">Mỗi người dùng có một vai trò hiệu lực tại căn này; cùng lúc có thể thuộc nhiều căn với vai trò khác nhau.</p>
        <h3>Thành viên chưa có Zalo</h3>
        ${a.household_members?.length ? `<div class="table-wrap"><table class="data-table"><thead><tr><th>Họ tên</th><th>Quan hệ với chủ hộ</th><th>Trạng thái</th><th></th></tr></thead><tbody>${a.household_members.map(m=>`<tr><td><strong>${esc(m.name)}</strong></td><td>${esc(RELATIONSHIP_LABELS[m.relationship])}</td><td>${m.status === 'active' ? 'Đang hiệu lực' : 'Đã gỡ'}</td><td><div class="row-actions">${isBql() && m.status==='active' ? `<button type="button" class="btn btn--secondary btn--sm" data-action="household-edit" data-apt="${a.id}" data-id="${m.id}">Sửa</button><button type="button" class="btn btn--danger-ghost btn--sm" data-action="household-remove" data-apt="${a.id}" data-id="${m.id}">Trả căn</button>` : ''}</div></td></tr>`).join('')}</tbody></table></div>` : '<p class="muted">Chưa có hồ sơ chưa có Zalo.</p>'}
        <p class="small muted">Hồ sơ không có tài khoản vẫn tính vào sức chứa nhưng không có quyền đăng nhập hay bỏ phiếu.</p>
      </div>

      `;
    if (isBql()) {
      initGlpiSlots(host.querySelector('[data-glpi-slots]'),a.id);
      const history = host.querySelector('[data-apartment-history]');
      initApartmentHistory(history, a.id);
      const editParking=async(space=null)=>{
      const values=await formDialog({title:space?'Sửa ô xe':'Thêm ô xe',submitLabel:'Lưu',fields:[{name:'code',label:'Mã ô xe',type:'text',required:true,value:space?.code??''}],onSubmit:async v=>{
        const body={code:v.code,apartment_id:a.id};
        if(space) await api.put('/parking-spaces/'+space.id,body); else await api.post('/parking-spaces',body);
      }});
      if(values)renderApartmentDetail(a.id);
    };
    host.querySelector('[data-parking-add]')?.addEventListener('click',()=>editParking());
    host.querySelectorAll('[data-parking-edit]').forEach(b=>b.addEventListener('click',()=>editParking(a.parking_spaces.find(x=>x.id===Number(b.dataset.parkingEdit)))));
    host.querySelector('[data-open-apt-history]').onclick = () => history.scrollIntoView({behavior:'smooth',block:'start'});
    }

  } catch (error) {
    if (!handleAuthError(error)) showError(contentEl, error, () => renderApartmentDetail(apartmentId));
  }
}

async function addMember(apartmentId) {
  let picker;
  const apartment = dataOf(await api.get(`/apartments/${apartmentId}`));
  const values = await formDialog({
    title: 'Thêm thành viên vào căn hộ',
    submitLabel: 'Thêm liên kết',
    fields: [
      { name: 'role', label: 'Vai trò tại căn', type: 'select', required: true, value: apartment.owner_count === 0 && !apartment.bqt_managed && !apartment.is_shophouse ? 'owner' : 'resident',
        options: Object.entries(ROLE_LABELS).filter(([k]) => k !== 'visitor' && apartment.role_slots?.[k] !== 0)
          .map(([value, label]) => ({ value, label })), hint: 'Đồng sở hữu và Người thuê ủy quyền: mỗi vai trò tối đa 1 slot/căn, kể cả lời mời đang chờ.' },
      { name:'relationship', label:'Quan hệ với chủ hộ (BQL xác nhận)', type:'select', required:true, options:[{value:'',label:'Chọn quan hệ'},...Object.entries(RELATIONSHIP_LABELS).map(([value,label])=>({value,label}))] },
      { name: 'is_residing', label: 'Tình trạng cư trú của chủ hộ', type: 'checkboxes', value: ['yes'], options: [{value:'yes',label:'Chủ hộ đang ở tại căn hộ'}], hint: 'Bỏ tích nếu chủ hộ không ở. Vẫn giữ quyền quản lý và biểu quyết, không tính vào sức chứa.', showIf: v => v.role === 'owner' },
      { name: 'starts_at', label: 'Ngày bắt đầu liên kết (giờ Việt Nam)', type: 'datetime-local', value: toLocalInput(new Date()), required: true },
      { name: 'valid_until', label: 'Hạn liên kết (giờ Việt Nam)', type: 'datetime-local',
        hint: 'Bắt buộc với Khách thuê đại diện. Có thể nhập hạn trong quá khứ nếu thuê từ trước; hạn phải sau ngày bắt đầu. Hết hạn không có quyền cư dân.',
        showIf: (v) => v.role === 'tenant_representative' },
    ],
    renderExtra: (host) => { picker = userPicker(host); },
    onSubmit: async (v) => {
      const user = picker.getSelected();
      if (!user) throw new ApiError(422, 'Hãy tìm và chọn người dùng.', { user_id: ['Hãy tìm và chọn người dùng đã đăng ký Zalo.'] });
      await api.post(`/apartments/${apartmentId}/members`, clean({
        user_id: user.id,
        role: v.role,
        is_residing: v.role === 'owner' ? v.is_residing.includes('yes') : undefined,
        relationship: v.relationship,
        starts_at: fromLocalInput(v.starts_at),
        valid_until: v.role === 'tenant_representative' && v.valid_until ? fromLocalInput(v.valid_until) : null,
      }));
    },
  });
  if (values) { toast('Đã thêm thành viên vào căn hộ.'); renderApartmentDetail(apartmentId); }
}

async function removeMember(apartmentId, membershipId, name) {
  await confirmCheckout(apartmentId, `members/${membershipId}`, name);
}

async function confirmCheckout(apartmentId, path, name) {
  const result = await formDialog({title:`Trả căn${name ? ` — ${name}` : ''}`,submitLabel:'Xác nhận trả căn',fields:[{name:'reason',label:'Lý do trả căn (không bắt buộc)',type:'textarea'}],
    renderExtra: host=>{const note=document.createElement('p');note.className='notice notice--info';note.textContent='Hệ thống sẽ lưu lịch sử cư trú và thẻ/xe, sau đó xóa thẻ, mã mời và yêu cầu xác minh thuộc thành viên tại căn này. Giữ tài khoản, phiếu đã gửi và các căn hộ khác.';host.prepend(note);},
    onSubmit: v=>api.delete(`/apartments/${apartmentId}/${path}`,undefined,{reason:v.reason.trim() || null})});
  if(result){toast('Đã trả căn và lưu lịch sử.');await renderApartmentDetail(apartmentId);}
}

function initCheckoutHistory(host,path,{embedded=false}={}) {
  if(!host) return;
  host.innerHTML = `${embedded ? '' : '<div class="panel__head"><h2>Lịch sử trả căn</h2><button type="button" class="btn btn--secondary btn--sm" data-history-toggle>Xem lịch sử</button></div>'}<div data-history-body ${embedded ? '' : 'hidden'}><div class="row-actions"><label>Tìm theo tên, căn hộ, biển số xe <input type="search" data-history-search placeholder="Nhập từ khóa"></label><button type="button" class="btn btn--sm" data-history-filter>Lọc</button></div><div class="table-wrap" data-history-table></div><div class="pager" data-history-pager></div></div>`;
  const body=host.querySelector('[data-history-body]'), toggle=host.querySelector('[data-history-toggle]'), table=host.querySelector('[data-history-table]'), pager=host.querySelector('[data-history-pager]'), search=host.querySelector('[data-history-search]');
  let version=0;
  async function load(page=1){const request=++version;showLoading(table);pager.innerHTML='';try{
    const meta=pageOf(await api.get(path,{page,per_page:20,search:search.value.trim()}));if(request!==version || !host.isConnected)return;
    if(!meta.items.length){showEmpty(table,'Chưa có lịch sử trả căn phù hợp.');return;}
    table.innerHTML=`<table class="data-table"><thead><tr><th>Người rời căn</th><th>Căn hộ</th><th>Thời gian ở</th><th>Thẻ và phương tiện lúc trả</th><th>Người thực hiện / Lý do</th></tr></thead><tbody>${meta.items.map(h=>`<tr><td><strong>${esc(h.member_name)}</strong><div class="small muted">${esc(ROLE_LABELS[h.role] ?? 'Chưa có Zalo')} · ${esc(RELATIONSHIP_LABELS[h.relationship] ?? 'Chưa xác nhận')}</div></td><td><a href="#/apartments/${h.apartment_id}">${esc(h.apartment_code)}</a></td><td>${fmtDateTime(h.starts_at)}<div>Đến: ${fmtDateTime(h.checked_out_at)}</div>${h.legacy?'<small class="muted">Dữ liệu cũ: ngày cập nhật gần nhất</small>':''}</td><td>${h.cards?.length?h.cards.map(c=>`<div><strong>${esc(CARD_TYPE_LABELS[c.type]??c.type)}</strong> · ${esc(c.code??'Chưa cấp')}<div class="small">${vehicleText(c)}${c.parking_position?' · '+esc(c.parking_position):''}</div><div class="small muted">${esc(CARD_STATUS_LABELS[c.status]??c.status)} · Cấp ${fmtDateTime(c.issued_at)}</div></div>`).join('<hr>'):'Không có thẻ'}</td><td>${esc(h.actor)}${h.reason?`<div class="small">${esc(h.reason)}</div>`:''}</td></tr>`).join('')}</tbody></table>`;
    renderPagination(pager,meta,load);
  }catch(error){if(request===version && host.isConnected && !handleAuthError(error))showError(table,error,()=>load(page));}}
  if (toggle) toggle.onclick=()=>{body.hidden=!body.hidden;toggle.textContent=body.hidden?'Xem lịch sử':'Ẩn lịch sử';if(!body.hidden)load();};
  if (embedded) load();
  host.querySelector('[data-history-filter]').onclick=()=>load();search.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();load();}});
}

async function editMembership(apartmentId, membershipId, userId) {
  const detail = dataOf(await api.get(`/apartments/${apartmentId}`));
  const member = detail.members?.find(m => Number(m.id) === membershipId);
  if (!member) throw new ApiError(404, 'Không tìm thấy liên kết.');
  const needsReplacement = v => Boolean(detail.is_active) && member.role === 'owner' && v.role !== 'owner';
  let picker;
  const values = await formDialog({
    title: `Sửa liên kết ${member.name ?? ''} · ${detail.code}`, submitLabel: 'Lưu thay đổi',
    fields: [
      { name: 'role', label: 'Vai trò tại căn', type: 'select', required: true, value: member.role, options: Object.entries(ROLE_LABELS).filter(([k]) => k !== 'visitor').map(([value,label]) => ({value,label})) },
      { name:'relationship', label:'Quan hệ với chủ hộ (BQL xác nhận)', type:'select', required:true, value:member.relationship ?? '', options:[{value:'',label:'Chọn quan hệ'},...Object.entries(RELATIONSHIP_LABELS).map(([value,label])=>({value,label}))] },
      { name: 'is_residing', label: 'Tình trạng cư trú của chủ hộ', type: 'checkboxes', value: Number(member.is_residing ?? 1) ? ['yes'] : [], options: [{value:'yes',label:'Chủ hộ đang ở tại căn hộ'}], hint: 'Bỏ tích nếu chủ hộ không ở. Vẫn giữ quyền quản lý và biểu quyết, không tính vào sức chứa.', showIf: v => v.role === 'owner' },
      { name: 'replacement_owner_user_id', label: 'Chủ hộ chính mới', type: 'select', value: '', showIf: needsReplacement,
        options: [{value:'',label:'Chọn chủ hộ mới'}, ...detail.members.filter(m=>Number(m.id)!==membershipId && m.record_active).map(m=>({value:String(m.user_id),label:`${m.name} · ${ROLE_LABELS[m.role] ?? m.role}`})), {value:'search',label:'Tìm tài khoản khác…'}],
        hint: 'Căn vẫn Active. Cả hai vai trò sẽ được cập nhật cùng lúc sau khi BQL đối chiếu hồ sơ.' },
      { name: 'replacement_owner_is_residing', label: 'Cư trú của chủ hộ mới', type: 'checkboxes', value:['yes'], options:[{value:'yes',label:'Chủ hộ mới đang ở tại căn hộ'}], showIf: needsReplacement,
        hint:'Bỏ tích nếu chủ hộ mới không ở; không tính vào sức chứa.' },
      { name: 'starts_at', label: 'Ngày bắt đầu (giờ Việt Nam)', type: 'datetime-local', value: toLocalInput(member.starts_at ?? member.created_at), required: true },
      { name: 'valid_until', label: 'Hạn liên kết (giờ Việt Nam)', type: 'datetime-local', value: toLocalInput(member.valid_until), hint: 'Bắt buộc với khách thuê đại diện; có thể ghi hạn đã qua, sau ngày bắt đầu. Chủ hộ chính không có hạn.', showIf: v => v.role !== 'owner' },
    ],
    renderExtra: (host, form) => {
      picker = userPicker(host, {labelText:'Tìm chủ hộ mới theo tên'});
      const syncPicker = () => {
        const role = form.querySelector('[name="role"]')?.value;
        const selected = form.querySelector('[name="replacement_owner_user_id"]')?.value;
        picker.element.hidden = !(needsReplacement({role}) && selected === 'search');
      };
      form.addEventListener('change', syncPicker);
      // Fields are appended to the form after renderExtra, so read from host first.
      picker.element.hidden = true;
      host.querySelector('[name="role"]').addEventListener('change', e => {
        if (e.target.value === 'tenant_representative' && member.role === 'owner') host.querySelector('[name="relationship"]').value='tenant';
      });
    },
    onSubmit: async v => {
      const body = {role:v.role, relationship:v.relationship, ...(v.role === 'owner' ? {is_residing:v.is_residing.includes('yes')} : {}),
        starts_at: v.starts_at === toLocalInput(member.starts_at ?? member.created_at) ? null : fromLocalInput(v.starts_at),
        valid_until: v.role === 'owner' ? null : v.valid_until === toLocalInput(member.valid_until) ? (parseApiDate(member.valid_until)?.toISOString() ?? null) : fromLocalInput(v.valid_until)};
      if (needsReplacement(v)) {
        const replacementId = v.replacement_owner_user_id === 'search' ? picker?.getSelected()?.id : Number(v.replacement_owner_user_id);
        if (!replacementId || Number(replacementId) === Number(member.user_id)) throw new ApiError(422, 'Hãy chọn một chủ hộ mới khác chủ hộ hiện tại.', {replacement_owner_user_id:['Bắt buộc chọn chủ hộ mới để căn tiếp tục Active.']});
        body.replacement_owner_user_id = Number(replacementId);
        body.replacement_owner_is_residing = v.replacement_owner_is_residing.includes('yes');
      }
      await api.patch(`/apartments/${apartmentId}/members/${membershipId}`, body);
    },
  });
  if (values) { toast('Đã cập nhật liên kết.'); userId ? renderUserDetail(userId) : renderApartmentDetail(apartmentId); }
}

async function editHousehold(apartmentId, id = null) {
  const member = id ? dataOf(await api.get(`/apartments/${apartmentId}`)).household_members.find(m=>Number(m.id)===id) : null;
  const values = await formDialog({title: id ? 'Sửa hồ sơ chưa có Zalo' : 'Thêm và xác nhận thành viên chưa có Zalo', submitLabel:'Xác nhận hồ sơ', fields:[
    {name:'name',label:'Họ và tên',type:'text',required:true,value:member?.name ?? '',hint:'Nếu nhập đúng số điện thoại thay cho tên, hệ thống tạo lời mời qua số này.'},
    {name:'relationship',label:'Quan hệ với chủ hộ',type:'select',required:true,value:member?.relationship ?? '',options:[{value:'',label:'Chọn quan hệ'},...Object.entries(RELATIONSHIP_LABELS).filter(([k])=>k!=='self').map(([value,label])=>({value,label}))]},
    {name:'phone',label:'Số điện thoại mời (không bắt buộc)',type:'tel',hint:'Nhập số và xác nhận để gửi hoặc sửa lời mời trên chính hồ sơ này. Không tạo thêm slot; chủ hộ vẫn xác nhận người nhận.'},
    {name:'phone_confirmation',label:'Xác nhận số điện thoại',type:'tel'},
  ],onSubmit:async v => {const body={name:v.name.trim(),relationship:v.relationship}; if(v.phone?.trim()||v.phone_confirmation?.trim()){body.phone=v.phone?.trim()||'';body.phone_confirmation=v.phone_confirmation?.trim()||'';} if(id) await api.patch(`/apartments/${apartmentId}/household-members/${id}`,body); else await api.post(`/apartments/${apartmentId}/household-members`,body);}});
  if(values){toast('Đã xác nhận hồ sơ thành viên.');await renderApartmentDetail(apartmentId);}
}

/* ---------------- Cards ---------------- */

async function createCard(apartment, members = null) {
  // members: when opened from apartment detail. Otherwise load the apartment.
  const detail = dataOf(await api.get(`/apartments/${apartment}`));
  const effective = detail.members.filter(m => membershipEffective(m));
  const household = detail.household_members ?? [];
  if (!effective.length && !household.length) { toast('Căn hộ chưa có thành viên đang hiệu lực để cấp thẻ.', 'error'); return; }
  const isMotorcycle = (v) => v.type === 'motorcycle' || (v.type === 'resident' && v.motorcycle_integrated === '1');
  const isVehicle = (v) => v.type === 'car' || isMotorcycle(v);
  const values = await formDialog({
    title: 'Yêu cầu cấp thẻ (chờ cấp)',
    submitLabel: 'Tạo yêu cầu thẻ',
    fields: [
      { name: 'recipient', label: 'Thành viên được cấp thẻ', type: 'select', required: true, value:'',
        options: [{value:'',label:'Chọn thành viên'}, ...effective.map(m=>({value:`member:${m.id}`,label:`${m.name ?? `User #${m.user_id}`} · ${ROLE_LABELS[m.role] ?? m.role}`})), ...household.map(m=>({value:`household:${m.id}`,label:`${m.name} · ${RELATIONSHIP_LABELS[m.relationship]} · Chưa có Zalo`}))] },
      { name: 'type', label: 'Loại thẻ', type: 'select', required: true, value: 'resident',
        options: Object.entries(CARD_TYPE_LABELS).filter(([value])=>value!=='motorcycle').map(([value, label]) => ({ value, label })) },
      { name:'motorcycle_integrated',label:'Tích hợp xe máy',type:'select',value:'0',options:[{value:'0',label:'Không'},{value:'1',label:'Có'}],showIf:v=>v.type==='resident' },
      { name:'motorcycle_type',label:'Loại xe máy',type:'text',required:true,showIf:isMotorcycle },
      { name: 'plate', label: 'Biển số xe', type: 'text', required: true, hint: 'Bắt buộc với xe máy tích hợp hoặc thẻ ô tô.',
        showIf: isVehicle },
      { name: 'brand', label: 'Hãng xe', type: 'text', showIf: isVehicle },
      { name: 'model', label: 'Mẫu xe', type: 'text', showIf: isVehicle },
      { name: 'color', label: 'Màu xe', type: 'text', showIf: isVehicle },
      { name:'parking_space_id',label:'Ô xe ô tô',type:'select',required:true,showIf:v=>v.type==='car',options:[{value:'',label:'Chọn ô xe'},...(detail.parking_spaces??[]).filter(x=>x.available>0).map(x=>({value:String(x.id),label:x.code+' ('+x.used+'/2)'}))] },
    ],
    onSubmit: async (v) => {
      if (!v.recipient) throw new ApiError(422,'Hãy chọn thành viên được cấp thẻ.');
      const [kind,memberId] = v.recipient.split(':');
      const body = clean({
        [kind === 'household' ? 'household_member_id' : 'membership_id']: Number(memberId),
        type: v.type,
        plate: isVehicle(v) ? v.plate : null,
        brand: isVehicle(v) ? v.brand : null,
        model: isVehicle(v) ? v.model : null,
        color: isVehicle(v) ? v.color : null,
        parking_space_id: v.type==='car' ? Number(v.parking_space_id) : null, motorcycle_integrated: v.type==='resident'&&v.motorcycle_integrated==='1', motorcycle_type:isMotorcycle(v)?v.motorcycle_type:null,
      });
      await api.post(`/apartments/${apartment}/cards`, body);
    },
  });
  if (values) {
    toast('Đã tạo yêu cầu thẻ ở trạng thái chờ cấp.');
    const route = currentRoute();
    if (route.name === 'apartments' && route.id) renderApartmentDetail(route.id);
    else if (route.name === 'cards') loadCards();
  }
}

async function faceDialog(card) {
  const cardId=card.id;
  const existing=card.has_face_image===true;
  const status=({pending:'Chờ duyệt',approved:'Đã duyệt',rejected:'Cần ảnh mới'})[card.face_status]??'Chưa có ảnh';
  let currentReady=false, currentImage=null, replacementImage=null, replacementUrl=null, input=null;
  const choices=[
    ...(existing&&card.face_status==='pending'?[{value:'approved',label:'Duyệt ảnh'},{value:'rejected',label:'Từ chối — cần ảnh mới'}]:[]),
    {value:'replace',label:existing?'Tải ảnh khác':'Tải ảnh lên'},
    ...(existing?[{value:'delete',label:'Xóa ảnh hiện tại'}]:[]),
  ];
  try {
    const result=await formDialog({
      title:existing?'Xem và duyệt ảnh FaceID':'Tải ảnh FaceID',
      submitLabel:'Xác nhận',
      fields:[
        {name:'decision',label:'Thao tác',type:'select',required:true,value:existing?'':'replace',options:[{value:'',label:'Chọn thao tác'},...choices]},
        {name:'photo',label:'Ảnh mới (JPG, PNG, WebP; tối đa 2 MB)',type:'file',accept:'image/jpeg,image/png,image/webp',required:true,showIf:v=>v.decision==='replace'},
        {name:'consent',label:'Đã có sự đồng ý của cư dân',type:'select',required:true,showIf:v=>v.decision==='replace',options:[{value:'',label:'Xác nhận'},{value:'1',label:'Đã đồng ý'}]},
      ],
      renderExtra:(host,form)=>{
        const preview=document.createElement('div');preview.className='face-review-preview';
        const info=document.createElement('p');info.className='small muted';
        info.textContent=[card.user_name??'Cư dân',card.apartment_code??'',status].filter(Boolean).join(' · ');
        preview.append(info);
        if(existing){
          const message=document.createElement('p');message.className='small';message.setAttribute('role','status');message.textContent='Đang tải ảnh hiện tại…';
          currentImage=document.createElement('img');currentImage.alt='Ảnh FaceID hiện tại';currentImage.hidden=true;
          currentImage.onload=()=>{currentReady=true;currentImage.hidden=false;message.textContent='Đối chiếu ảnh trước khi duyệt.';};
          currentImage.onerror=()=>{currentReady=false;currentImage.hidden=true;message.textContent='Không đọc được ảnh hoặc ảnh đã thay đổi. Hãy đóng và làm mới danh sách.';};
          preview.append(message,currentImage);
          if(card.face_revision)currentImage.src='/api/v1/minicrm/admin/cards/'+cardId+'/face/image?revision='+encodeURIComponent(card.face_revision);
          else message.textContent='Không xác định được phiên bản ảnh. Hãy làm mới danh sách.';
        }
        host.prepend(preview);
        const field=host.querySelector('[data-field="photo"]');
        input=field?.querySelector('input[type=file]');
        replacementImage=document.createElement('img');replacementImage.alt='Xem trước ảnh thay thế';replacementImage.className='face-new-preview';replacementImage.hidden=true;field?.append(replacementImage);
        input?.addEventListener('change',()=>{
          if(replacementUrl)URL.revokeObjectURL(replacementUrl);
          replacementImage.removeAttribute('src');replacementImage.hidden=true;
          const file=input.files?.[0];replacementUrl=null;
          if(file&&['image/jpeg','image/png','image/webp'].includes(file.type)&&file.size<=2*1024*1024){
            replacementUrl=URL.createObjectURL(file);replacementImage.src=replacementUrl;replacementImage.hidden=false;
          }
        });
      },
      onSubmit:async v=>{
        if(!choices.some(c=>c.value===v.decision))throw new Error('Vui lòng chọn thao tác.');
        if(existing&&!card.face_revision)throw new Error('Hãy làm mới danh sách để lấy đúng phiên bản ảnh.');
        if(v.decision==='replace'){
          if(!v.photo||v.consent!=='1')throw new Error('Chọn ảnh mới và xác nhận sự đồng ý của cư dân.');
          const body=new FormData();body.append('photo',v.photo);body.append('consent',v.consent);
          if(card.face_revision)body.append('revision',card.face_revision);
          await api.post('/cards/'+cardId+'/face',body);
        }else{
          if(['approved','rejected'].includes(v.decision)&&!currentReady)throw new Error('Cần xem được ảnh hiện tại trước khi duyệt hoặc từ chối.');
          await api.patch('/cards/'+cardId+'/face',{revision:card.face_revision,decision:v.decision});
        }
      },
    });
    if(result)toast(({replace:'Đã tải ảnh mới. Ảnh đang chờ duyệt.',approved:'Đã duyệt ảnh FaceID.',rejected:'Đã từ chối ảnh. Cư dân có thể tải ảnh khác.',delete:'Đã xóa ảnh.'})[result.decision]);
    return result;
  } finally {
    if(currentImage){currentImage.onload=null;currentImage.onerror=null;currentImage.removeAttribute('src');currentImage.remove();}
    if(replacementImage){replacementImage.removeAttribute('src');replacementImage.remove();}
    if(replacementUrl)URL.revokeObjectURL(replacementUrl);
    if(input)input.value='';
  }
}
async function cardAction(kind, cardId, rerender) {
  const card = cardById.get(cardId);
  if (!card) return;
  try {
    if(kind==='replace'){
      if(!await confirmDialog({title:'Yêu cầu cấp lại thẻ?',message:'Tạo một yêu cầu cấp thẻ mới thay thế thẻ đã mất. Thẻ cũ vẫn không có hiệu lực.',confirmLabel:'Tạo yêu cầu'}))return;
      await api.post(`/apartments/${card.apartment_id}/cards`,cardReplacementPayload(card));
      toast('Đã tạo yêu cầu cấp lại thẻ.');rerender?.();return;
    } else if (['received','processing'].includes(kind)) {
      await api.patch(`/cards/${cardId}/progress`,{stage:kind});
      toast('Đã cập nhật tiến độ.');rerender?.();return;
    } else if (kind==='parking-assign') {
      const detail=dataOf(await api.get('/apartments/'+card.apartment_id));
      const result=await formDialog({title:'Gán ô xe',submitLabel:'Lưu',fields:[{name:'parking_space_id',label:'Ô xe',type:'select',required:true,options:[{value:'',label:'Chọn ô xe'},...(detail.parking_spaces??[]).filter(x=>x.available>0).map(x=>({value:String(x.id),label:x.code}))]}],onSubmit:v=>api.patch('/cards/'+cardId+'/parking-space',{parking_space_id:Number(v.parking_space_id)})});
      if(result)rerender?.();return;
    } else if(['face-upload','face-review'].includes(kind)) {
      if(await faceDialog(card))rerender?.();return;
    } else if (kind === 'glpi') {
      const result=dataOf(await api.post(`/cards/${cardId}/glpi-ticket`,{}));
      toast(result.approval_mode==='local_status'?'Đã đồng bộ Ticket GLPI. Duyệt cấp thẻ tại Admin.':'Đã đồng bộ Ticket và Approval GLPI.');
      rerender?.();
      return;
    } else if (kind === 'activate') {
      const values = await formDialog({
        title: card.status === 'locked' ? 'Mở khóa thẻ' : 'Cấp thẻ (kích hoạt)',
        submitLabel: 'Kích hoạt thẻ',
        fields: [
          { name: 'code', label: 'Mã thẻ', type: 'text', required: !card.code, value: card.code ?? '',
            disabled: Boolean(card.code && card.issued_at),
            hint: card.code && card.issued_at ? 'Mã thẻ đã cấp không thể thay đổi.' : 'Mã duy nhất, bắt buộc khi cấp lần đầu.' },
          { name: 'issued_at', label: 'Ngày cấp thẻ (giờ Việt Nam)', type: 'datetime-local', value: toLocalInput(card.issued_at ?? new Date()), disabled: Boolean(card.issued_at), required: true },
          { name: 'valid_until', label: 'Hạn thẻ (không bắt buộc)', type: 'datetime-local', value: toLocalInput(card.valid_until) },
          ...(card.status==='pending' && card.glpi_required ? [{name:'decision_note',label:'Ghi chú GLPI (không bắt buộc)',type:'textarea'}] : []),
        ],
        onSubmit: async (v) => {
          await api.patch(`/cards/${cardId}`, clean({
            status: 'active',
            code: v.code || null,
            issued_at: card.issued_at ? null : fromLocalInput(v.issued_at),
            valid_until: v.valid_until ? fromLocalInput(v.valid_until) : null,
            decision_note: v.decision_note || undefined,
          }));
        },
      });
      if (!values) return;
    } else {
      const labels = {
        lock: ['Khóa thẻ?', 'Thẻ sẽ tạm khóa trong hồ sơ quản lý.'],
        lost: ['Báo mất thẻ?', 'Thẻ cũ không thể kích hoạt lại — cần cấp thẻ mới thay thế.'],
        revoke: ['Thu hồi thẻ?', 'Thẻ bị thu hồi vĩnh viễn trong hồ sơ quản lý.'],
        reject: ['Từ chối yêu cầu thẻ?', 'Yêu cầu thẻ đang chờ sẽ bị từ chối.'],
      };
      const statusMap = { lock: 'locked', lost: 'lost', revoke: 'revoked', reject: 'rejected' };
      const [title, message] = labels[kind];
      const ok = await confirmDialog({ title, message, confirmLabel: 'Xác nhận', danger: kind !== 'lock' });
      if (!ok) return;
      await api.patch(`/cards/${cardId}`, { status: statusMap[kind] });
    }
    toast('Đã cập nhật thẻ.');
    rerender?.();
  } catch (error) {
    if (!handleAuthError(error)) toast(error.message, 'error');
  }
}

const cardsState = { page: 1, type: '', status: '', apartment_id: '', face_status: '' };

async function renderCards() {
  setTitle('Thẻ & phương tiện');
  setNavActive('cards');
  contentEl.innerHTML = `
    <div class="panel">
      <div class="panel__head">
        <div class="tabs" role="tablist" aria-label="Loại thẻ">
          ${[['', 'Tất cả'], ['resident', 'Thẻ cư dân'], ['car', 'Thẻ ô tô']]
            .map(([value, label]) => `<button type="button" data-action="cards-tab" data-type="${value}" class="${cardsState.type === value ? 'is-active' : ''}" role="tab" aria-selected="${cardsState.type === value}">${label}</button>`).join('')}
        </div>
      </div>
      <form class="toolbar" data-form="cards-filter">
        <div class="field"><label for="cf-search">Thành viên, mã thẻ, biển số</label><input type="search" id="cf-search" value="${esc(cardsState.search ?? '')}" placeholder="Nhập từ khóa"></div>
        <div class="field"><label for="cf-apartment">Căn hộ</label><select id="cf-apartment"></select></div>
        <div class="field"><label for="cf-status">Trạng thái</label>
          <select id="cf-status">
            <option value="">Tất cả trạng thái</option>
            ${Object.entries(CARD_STATUS_LABELS)
              .map(([value, label]) => `<option value="${value}" ${cardsState.status === value ? 'selected' : ''}>${label}</option>`).join('')}
          </select></div>
        <div class="field"><label for="cf-face">Ảnh FaceID</label><select id="cf-face">
          ${[['','Tất cả'],['pending','Chờ duyệt ảnh'],['approved','Đã duyệt ảnh'],['rejected','Cần ảnh mới'],['missing','Chưa có ảnh']].map(([v,l])=>`<option value="${v}" ${cardsState.face_status===v?'selected':''}>${l}</option>`).join('')}
        </select></div>
        <button type="submit" class="btn">Lọc</button>
      </form>
      <div class="table-wrap" data-cards-table></div>
      <div class="pager" data-cards-pager></div>
    </div>`;
  fillApartmentSelect(contentEl.querySelector('#cf-apartment'), { selectedValue: cardsState.apartment_id });
  await loadCards();
}

async function loadCards() {
  const table = contentEl.querySelector('[data-cards-table]');
  const pager = contentEl.querySelector('[data-cards-pager]');
  if (!table) return;
  showLoading(table);
  try {
    const meta = pageOf(await api.get('/cards', { ...cardsState, per_page: 25 }));
    rememberCards(meta.items);
    if (!meta.items.length) { showEmpty(table, 'Không có thẻ nào khớp bộ lọc.'); pager.innerHTML = ''; return; }
    table.innerHTML = `
      <table class="data-table">
        <thead><tr><th>Mã thẻ</th><th>Loại thẻ</th><th>Phương tiện</th><th>Căn hộ</th><th>Người dùng</th><th>Trạng thái</th><th>Ngày cấp</th><th>Hạn thẻ</th><th></th></tr></thead>
        <tbody>${meta.items.map((c) => `
          <tr>
            <td><code>${esc(c.code ?? 'Chưa cấp mã')}</code></td>
            <td>${esc(CARD_TYPE_LABELS[c.type] ?? c.type)}</td>
            <td>${vehicleText(c)}${c.parking_position ? `<div class="small muted">Vị trí đỗ: ${esc(c.parking_position)}</div>` : ''}</td>
            <td>${c.apartment_id ? `<a href="#/apartments/${c.apartment_id}">${esc(c.apartment_code ?? `#${c.apartment_id}`)}</a>` : '—'}</td>
            <td>${c.user_id ? `<a href="#/users/${c.user_id}">${esc(c.user_name ?? `#${c.user_id}`)}</a>` : `${esc(c.user_name ?? '—')} <span class="small muted">· Chưa có Zalo</span>`}</td>
            <td>${cardStatusHtml(c)}${c.effective_status === 'expired' ? '<div class="small muted">Hết hiệu lực theo thời hạn</div>' : ''}</td>
            <td>${fmtDateTime(c.issued_at)}</td>
            <td>${fmtDate(c.valid_until)}</td>
            <td><div class="row-actions">${cardActionsHtml(c)}</div></td>
          </tr>`).join('')}</tbody>
      </table>`;
    renderPagination(pager, meta, (page) => { cardsState.page = page; loadCards(); });

  } catch (error) {
    if (!handleAuthError(error)) showError(table, error, loadCards);
  }
}

/* ---------------- Groups ---------------- */

const groupsState = { page: 1 };

async function renderGroups() {
  setTitle('Nhóm (Group)');
  setNavActive('groups');
  contentEl.innerHTML = `
    <div class="panel">
      <div class="panel__head">
        <h2>Danh sách nhóm</h2>
        ${isBqt() ? '<button type="button" class="btn" data-action="group-create">Tạo nhóm</button>' : ''}
      </div>
      <p class="small muted">Nhóm là dữ liệu cộng đồng của Mini CRM, không tự cấp quyền staff. Một người dùng thuộc được nhiều nhóm.</p>
      <div class="table-wrap" data-groups-table></div>
      <div class="pager" data-groups-pager></div>
    </div>`;
  await loadGroups();
}

async function loadGroups() {
  const table = contentEl.querySelector('[data-groups-table]');
  const pager = contentEl.querySelector('[data-groups-pager]');
  if (!table) return;
  showLoading(table);
  try {
    const meta = pageOf(await api.get('/groups', { page: groupsState.page, per_page: 25 }));
    if (!meta.items.length) { showEmpty(table, 'Chưa có nhóm nào.'); pager.innerHTML = ''; return; }
    table.innerHTML = `
      <table class="data-table">
        <thead><tr><th>Tên nhóm</th><th>Slug</th><th></th></tr></thead>
        <tbody>${meta.items.map((g) => `
          <tr>
            <td><strong>${esc(g.name)}</strong></td><td><code>${esc(g.slug)}</code></td>
            <td><div class="row-actions">
              <button type="button" class="btn btn--secondary btn--sm" data-action="group-members" data-id="${g.id}" data-name="${esc(g.name)}">Thành viên</button>
              ${isBqt() ? `<button type="button" class="btn btn--secondary btn--sm" data-action="group-edit" data-id="${g.id}">Sửa</button>` : ''}
            </div></td>
          </tr>`).join('')}</tbody>
      </table>`;
    renderPagination(pager, meta, (page) => { groupsState.page = page; loadGroups(); });
  } catch (error) {
    if (!handleAuthError(error)) showError(table, error, loadGroups);
  }
}

async function groupForm(group = null) {
  const values = await formDialog({
    title: group ? 'Sửa nhóm' : 'Tạo nhóm mới',
    submitLabel: group ? 'Lưu thay đổi' : 'Tạo nhóm',
    fields: [
      { name: 'name', label: 'Tên nhóm', type: 'text', required: true, value: group?.name ?? '' },
      { name: 'slug', label: 'Slug', type: 'text', required: true, value: group?.slug ?? '', hint: 'Chỉ gồm chữ, số, dấu gạch ngang/gạch dưới. VD: tower-a6' },
    ],
    onSubmit: async (v) => {
      const body = { name: v.name.trim(), slug: v.slug.trim() };
      if (group) await api.put(`/groups/${group.id}`, body);
      else await api.post('/groups', body);
      groupOptionsPromise = null;
    },
  });
  if (values) { toast(group ? 'Đã sửa nhóm.' : 'Đã tạo nhóm.'); loadGroups(); }
}

function openGroupMembers(groupId, groupName) {
  const wrap = document.createElement('div');
  wrap.className = 'dialog-body';
  wrap.innerHTML = `
    <h2 class="dialog-title">Thành viên nhóm: ${esc(groupName)}</h2>
    <div data-members-list></div>
    ${isBqt() ? '<div data-add-slot></div>' : '<p class="small muted">Chỉ BQT mới thêm/gỡ thành viên nhóm.</p>'}
    <div class="dialog-actions"><button type="button" class="btn btn--secondary" data-close>Đóng</button></div>`;
  openDialog(wrap);
  wrap.querySelector('[data-close]').addEventListener('click', () => {
    const dialog = wrap.closest('dialog');
    dialog?.close('close');
  });
  const listHost = wrap.querySelector('[data-members-list]');
  let picker = null;
  if (isBqt()) {
    const slot = wrap.querySelector('[data-add-slot]');
    picker = userPicker(slot, { labelText: 'Thêm người dùng' });
    const addBtn = document.createElement('button');
    addBtn.type = 'button';
    addBtn.className = 'btn btn--sm';
    addBtn.textContent = 'Thêm vào nhóm';
    addBtn.addEventListener('click', async () => {
      const user = picker.getSelected();
      if (!user) { toast('Hãy tìm và chọn người dùng.', 'error'); return; }
      try {
        await api.put(`/groups/${groupId}/users/${user.id}`);
        toast(`Đã thêm ${user.name} vào nhóm.`);
        loadMembers();
      } catch (error) {
        if (!handleAuthError(error)) toast(error.message, 'error');
      }
    });
    slot.append(addBtn);
  }

  async function loadMembers() {
    showLoading(listHost, 'Đang tải thành viên…');
    try {
      const meta = pageOf(await api.get('/users', { group_id: groupId, per_page: 100 }));
      if (!meta.items.length) { showEmpty(listHost, 'Nhóm chưa có thành viên.'); return; }
      listHost.innerHTML = `
        <div class="table-wrap"><table class="data-table">
          <thead><tr><th>Người dùng</th><th>Loại</th><th></th></tr></thead>
          <tbody>${meta.items.map((u) => `
            <tr><td><a href="#/users/${u.id}">${esc(u.name)}</a></td><td>${tagsHtml(u.tags)}</td>
            <td>${isBqt() ? `<button type="button" class="btn btn--danger-ghost btn--sm" data-remove-user="${u.id}" data-name="${esc(u.name)}">Gỡ</button>` : ''}</td></tr>`).join('')}
          </tbody></table></div>
        ${meta.lastPage > 1 ? `<p class="small muted">Đang hiển thị ${meta.items.length}/${meta.total} thành viên (trang 1). Dùng bộ lọc ở trang Người dùng để xem toàn bộ.</p>` : ''}`;
      listHost.querySelectorAll('[data-remove-user]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const ok = await confirmDialog({
            title: 'Gỡ khỏi nhóm?',
            message: `Gỡ ${btn.dataset.name} khỏi nhóm ${groupName}. Quyền staff (nếu có) không bị ảnh hưởng.`,
            confirmLabel: 'Gỡ khỏi nhóm', danger: true,
          });
          if (!ok) return;
          try {
            await api.delete(`/groups/${groupId}/users/${btn.dataset.removeUser}`);
            toast('Đã gỡ thành viên khỏi nhóm.');
            // The confirm dialog replaced this dialog's content; reopen it fresh.
            openGroupMembers(groupId, groupName);
          } catch (error) {
            if (!handleAuthError(error)) toast(error.message, 'error');
          }
        });
      });
    } catch (error) {
      if (!handleAuthError(error)) showError(listHost, error, loadMembers);
    }
  }
  loadMembers();
}

/* ---------------- Verifications ---------------- */

const verificationLinkReasons = {
  apartment_activation_required: 'Cần Super Admin kích hoạt căn hộ sau khi đủ điều kiện.',
  apartment_owner_required: 'Cần xác nhận chủ hộ chính, BQT quản lý tạm hoặc Shophouse tại màn hình Căn hộ. Vai trò hiện tại được giữ nguyên.',
  apartment_owner_exists: 'Căn hộ đã có chủ hộ chính. Xử lý chuyển chủ hộ trước khi liên kết.',
  co_owner_slot_full: 'Căn hộ đã đủ 1 slot đồng sở hữu.',
  tenant_representative_slot_full: 'Căn hộ đã đủ 1 slot người thuê ủy quyền.',
  apartment_capacity_reached: 'Căn hộ đã đủ số người. Kiểm tra lại sức chứa trước khi liên kết.',
  verification_expired: 'Hạn liên kết đã hết. Cập nhật hồ sơ tại màn hình Căn hộ trước khi liên kết.',
};

async function decideVerification(id, decision, refresh, row=null) {
  let result;
  const values = await formDialog({
    title: decision === 'approved' ? 'Duyệt yêu cầu xác minh' : 'Từ chối yêu cầu xác minh',
    submitLabel: decision === 'approved' ? 'Duyệt yêu cầu' : 'Từ chối',
    fields: [
      { name: 'decision_note', label: 'Ghi chú quyết định', type: 'textarea', required: true,
        hint: 'VD: Đã đối chiếu hồ sơ sở hữu/thuê tại văn phòng BQL.' },
      ...(decision==='approved'&&row?.bedrooms_defaulted?[{name:'confirmed_bedrooms',label:'Xác nhận số phòng ngủ',type:'select',value:'',options:[{value:'',label:'Chưa xác nhận – giữ 2 PN mặc định'},{value:'2',label:'Đã xác nhận 2 phòng ngủ'},{value:'3',label:'Đã xác nhận 3 phòng ngủ'}],hint:'Nếu đã đối chiếu thực tế, chọn số phòng ngủ để bỏ tag Dữ liệu mặc định.'}]:[]),
    ],
    onSubmit: async (v) => {
      result = dataOf(await api.patch(`/verifications/${id}`, { status: decision, decision_note: v.decision_note.trim(),...(v.confirmed_bedrooms?{confirmed_bedrooms:Number(v.confirmed_bedrooms)}:{}) }));
    },
  });
  if (values) { toast(decision === 'approved' ? (result?.link_status === 'blocked' ? 'Đã duyệt yêu cầu. Vai trò cũ được giữ; chờ xử lý liên kết.' : 'Đã duyệt và liên kết căn hộ.') : 'Đã từ chối yêu cầu.'); await refresh(); }
}

/* ---------------- Unified ticket queue ---------------- */

const ticketKinds = {
  verification:'Xác minh căn hộ', card_request:'Cấp thẻ', card_lost:'Báo mất thẻ', member_unlink:'Tự hủy liên kết',
  member_removal:'Trả căn / xóa thành viên', member_change:'Phân loại cư dân',
  incident:'Báo sự cố', request:'Yêu cầu hỗ trợ',
};
const ticketTypeTabs = [
  ['', 'Tất cả'], ['verification', 'Xác minh'], ['card_request', 'Cấp thẻ'], ['card_lost', 'Báo mất thẻ'],
  ['unlink', 'Hủy liên kết / trả căn'], ['helpdesk', 'Hỗ trợ GLPI'], ['member_change', 'Phân loại cư dân'],
];
const ticketTabForKind = kind => ({
  member_unlink:'unlink',member_removal:'unlink',incident:'helpdesk',request:'helpdesk',
}[kind] ?? kind);
const ticketBadge = stage => {
  const cls={submitted:'neutral',received:'pending',processing:'pending',done:'active',rejected:'rejected'}[stage]??'neutral';
  return `<span class="badge badge--${cls}">${esc(TICKET_PROGRESS_LABELS[stage]??'Chưa xác định')}</span>`;
};
function queueActions(row, glpiEnabled, glpiBase) {
  const btn=(action,label,cls='btn--secondary')=>`<button type="button" class="btn btn--sm ${cls}" data-ticket-action="${action}" data-ticket-ref="${esc(row.reference)}">${esc(label)}</button>`;
  const openGlpi=glpiBase && row.ticket_id ? `<a class="btn btn--secondary btn--sm" href="${esc(glpiBase+'/front/ticket.form.php?id='+encodeURIComponent(row.ticket_id))}" target="_blank" rel="noopener noreferrer">Mở GLPI</a>` : '';
  if (row.source==='helpdesk') {
    if(row.sync_status==='demo')return btn('demo','Xử lý demo','btn--primary');
    if(row.sync_status==='queued'&&!row.ticket_id)return btn('retry-helpdesk','Đồng bộ lại GLPI');
    if(row.ticket_id||row.sync_status==='uncertain'){
      const editable=row.ticket_id&&row.sync_status==='synced'&&row.status!=='pending'&&row.status!=='rejected';
      const accept=editable&&Number(row.remote_status)===1;
      const processing=editable&&[2,3,4].includes(Number(row.remote_status));
      const close=processing||(editable&&Number(row.remote_status)===5);
      const reject=(accept||processing)&&row.status!=='approved';
      const finishReject=row.ticket_id&&row.sync_status==='synced'&&row.status==='rejected'&&[1,2,3,4].includes(Number(row.remote_status));
      return `<div class="row-actions ticket-actions">${accept?btn('accept-helpdesk','Duyệt / tiếp nhận','btn--primary'):''}${processing?btn('solve-helpdesk','Đã giải quyết (Solved)'):''}${close?btn('close-helpdesk','Hoàn thành / đóng','btn--primary'):''}${reject?btn('reject-helpdesk','Từ chối','btn--danger-ghost'):''}${finishReject?btn('reject-helpdesk','Đóng ticket đã từ chối','btn--danger-ghost'):''}${btn('refresh-helpdesk',row.ticket_id?'Cập nhật từ GLPI':'Đối chiếu GLPI')}${openGlpi}${row.status==='pending'?'<span class="small muted">Phê duyệt ITIL trong GLPI</span>':''}</div>`;
    }
    return '<span class="small muted">Đã lưu nội bộ · Chờ đối chiếu GLPI</span>';
  }
  const retryBusiness = row.source==='service' && glpiEnabled && ['queued','failed_create_ticket','retry_update','uncertain_create_ticket'].includes(row.sync_status) ? btn('retry-business',row.sync_status==='uncertain_create_ticket'?'Đối chiếu GLPI':'Đồng bộ lại GLPI') : '';
  if (['done','rejected'].includes(row.workflow_stage)) return retryBusiness+openGlpi || '—';
  if (row.source==='verification' && row.status==='approved') {
    return `<div class="row-actions ticket-actions"><a class="btn btn--secondary btn--sm" href="#/apartments/${row.apartment_id}">Xử lý căn hộ</a>${row.link_status==='blocked'?btn('link','Hoàn thành liên kết','btn--primary'):''}${openGlpi}</div>`;
  }
  const stage=row.workflow_stage;
  const advance=stage==='submitted'?btn('received','Tiếp nhận'):stage==='received'?btn('processing','Đang xử lý'):'';
  if (row.source==='service') {
    return `<div class="row-actions ticket-actions">${advance}${stage==='processing'?btn('done','Hoàn thành','btn--primary'):''}${btn('rejected','Từ chối','btn--danger-ghost')}${retryBusiness}${openGlpi}</div>`;
  }
  if (row.status!=='pending') return openGlpi || '—';
  const required=row.source==='verification'?glpiEnabled:Boolean(row.sync_status || (glpiEnabled && Number(row.operational)===1));
  const ready=!required || (row.ticket_id && (row.approval_id || (row.glpi_approval_mode==='local_status' && row.sync_status==='synced')));
  return `<div class="row-actions ticket-actions">${advance}
    ${ready?btn('complete',row.source==='card'?'Cấp thẻ / hoàn thành':'Duyệt / hoàn thành','btn--primary'):''}
    ${ready?btn('rejected','Từ chối','btn--danger-ghost'):''}
    ${!ready && row.sync_status!=='working'?btn('sync',row.sync_status?.startsWith('uncertain_')?'Đối chiếu GLPI':'Tạo / đồng bộ GLPI'):''}${openGlpi}</div>`;
}

async function renderHelpdeskCategories() {
  setTitle('Danh mục ticket');
  setNavActive('helpdesk-categories');
  if (!isBql()) { contentEl.textContent='Bạn không có quyền quản lý danh mục ticket.'; return; }
  contentEl.innerHTML=`<div class="panel"><div class="panel__head"><h2>Service Catalog và danh mục GLPI</h2><a class="btn btn--secondary" href="#/tickets">Quản lý ticket</a></div>
    <p class="muted small">Yêu cầu dịch vụ chỉ dành cho chủ hộ, đồng sở hữu và khách thuê ủy quyền đang có liên kết hợp lệ. Cư dân được báo sự cố. Tên dịch vụ tùy chỉnh hiển thị trên Mini App; loại tài sản và ID ITIL dùng để định tuyến GLPI.</p>
    <form class="toolbar" data-category-create>
      <label class="field">Loại ticket<select name="kind"><option value="incident">Báo sự cố</option><option value="request">Yêu cầu dịch vụ</option></select></label>
      <label class="field">Loại tài sản<select name="asset_kind"><option value="apartment">Căn hộ</option><option value="parking">Ô xe ô tô</option><option value="resident_card">Thẻ cư dân</option><option value="car_card">Thẻ xe ô tô</option><option value="">Khác</option></select></label>
      <label class="field">Tên dịch vụ<input name="label" required maxlength="200" placeholder="VD: Yêu cầu sửa chữa căn hộ"></label>
      <div class="toolbar-actions"><button type="submit" class="btn">+ Thêm danh mục</button></div>
    </form><div data-category-status role="status"></div><div class="table-wrap" data-category-list></div></div>`;
  const panel=contentEl.firstElementChild, list=panel.querySelector('[data-category-list]'), status=panel.querySelector('[data-category-status]');
  const form=panel.querySelector('[data-category-create]');
  const kinds={incident:'Báo sự cố',request:'Yêu cầu dịch vụ'};
  const assetGroups={apartment:'Căn hộ',parking:'Ô xe ô tô',resident_card:'Thẻ cư dân',car_card:'Thẻ xe ô tô'};
  const message=(text,error=false)=>{status.className=text?'notice '+(error?'notice--warn':'notice--info'):'';status.textContent=text;};
  async function load() {
    list.textContent='Đang tải danh mục…';
    try {
      const rows=dataOf(await api.get('/helpdesk/categories'));
      if (!panel.isConnected) return;
      const table=items=>`<table class="data-table"><thead><tr><th>Loại ticket</th><th>Tên hiển thị</th><th>Liên kết ITIL GLPI (tùy chọn)</th><th>Trạng thái</th><th>Thao tác</th></tr></thead><tbody>${items.map(row=>`<tr data-category-row data-kind="${esc(row.kind)}" data-id="${Number(row.id)}"><td>${esc(kinds[row.kind]??row.kind)}</td><td><label class="field"><input data-category-label aria-label="Tên dịch vụ" value="${esc(row.label)}" maxlength="200" required></label><div class="small muted">Mini App: ${esc(row.service_label??row.label)}</div></td><td>${row.is_local?`<label class="field"><input data-category-glpi aria-label="ID danh mục ITIL GLPI" type="number" min="1" max="999999999999" step="1" value="${row.glpi_id?Number(row.glpi_id):''}" placeholder="Chưa liên kết"></label>`:`#${Number(row.glpi_id)}`}<div class="small muted">${row.glpi_id?'Đã liên kết ITIL':'GLPI chung'}</div></td><td><label><input type="checkbox" ${row.is_active?'checked':''}> Bật trên Mini App</label></td><td><button type="button" class="btn btn--secondary" data-category-save>Lưu</button></td></tr>`).join('')||'<tr><td colspan="5" class="muted">Chưa có danh mục.</td></tr>'}</tbody></table>`;
      const legacy=rows.filter(row=>!assetGroups[row.asset_kind]);
      list.innerHTML=Object.entries(assetGroups).map(([kind,label])=>`<h3>${esc(label)}</h3>${table(rows.filter(row=>row.asset_kind===kind))}`).join('')+(legacy.length?`<details><summary>Danh mục khác / cũ (${legacy.length})</summary>${table(legacy)}</details>`:'');
    } catch(error) { list.textContent=error.message; }
  }
  form.addEventListener('submit',async event=>{
    event.preventDefault();
    const button=form.querySelector('button');
    if(button.disabled)return;
    const fields=new FormData(form);
    button.disabled=true; message('Đang lưu danh mục…');
    try {
      await api.post('/helpdesk/categories',{kind:fields.get('kind'),asset_kind:fields.get('asset_kind')||null,label:fields.get('label').trim()});
      form.reset(); message('Đã thêm danh mục.'); await load();
    } catch(error) { message(error.message,true); } finally { button.disabled=false; }
  });
  list.addEventListener('click',async event=>{
    const button=event.target.closest('[data-category-save]');
    if(!button||button.disabled)return;
    const row=button.closest('[data-category-row]'), input=row.querySelector('[data-category-label]'), glpi=row.querySelector('[data-category-glpi]');
    if(!input.reportValidity()||(glpi&&!glpi.reportValidity()))return;
    button.disabled=true; message('Đang cập nhật…');
    try {
      await api.patch(`/helpdesk/categories/${row.dataset.kind}/${row.dataset.id}`,{label:input.value.trim(),is_active:row.querySelector('input[type=checkbox]').checked,...(glpi?{glpi_id:glpi.value?Number(glpi.value):null}:{})});
      message('Đã cập nhật danh mục.'); await load();
    } catch(error) {message(error.message,true);} finally {button.disabled=false;}
  });
  await load();
}

const demoStatuses={1:'Chờ tiếp nhận',3:'Đã tiếp nhận',2:'Đang xử lý',5:'Chờ cư dân xác nhận',6:'Đã đóng',7:'Từ chối'};
async function demoTicketDialog(row,reload) {
  const path='/helpdesk/demo/tickets/'+row.id;
  const ticket=dataOf(await api.get(path));
  const editable=![6,7].includes(ticket.status);
  await formDialog({title:ticket.number+' · '+ticket.title,submitLabel:editable?'Lưu cập nhật':'Đóng',fields:[
    {name:'status',label:'Tiến độ demo',type:'select',value:String(ticket.status),options:[ticket.status,...ticket.allowed_statuses].map(v=>({value:String(v),label:demoStatuses[v]}))},
    ...(editable?[{name:'body',label:'Phản hồi cho cư dân (tùy chọn)',type:'textarea',rows:3}]:[]),
  ],renderExtra:host=>{
    const detail=document.createElement('div');detail.className='notice notice--info';
    detail.innerHTML=`<strong>Chạy thử, không gửi GLPI</strong><p>${esc(ticket.location)} · ${esc(ticket.category_label??'')}</p><p style="white-space:pre-wrap;overflow-wrap:anywhere">${esc(ticket.description??'')}</p>${ticket.timeline.map(t=>`<div class="small"><strong>${t.author_role==='staff'?'BQL':'Cư dân'}</strong> · ${esc(fmtDateTime(t.created_at))}<p style="white-space:pre-wrap;overflow-wrap:anywhere">${esc(t.body)}</p></div>`).join('')}`;
    host.prepend(detail);
  },onSubmit:async values=>{
    if(!editable)return;
    const body=values.body?.trim()??'';
    if(Number(values.status)!==ticket.status) await api.patch(path,{status:Number(values.status),body});
    else if(body) await api.post(path+'/replies',{body});
  }});
  await reload();
}

async function renderTickets() {
  const assetLabels={apartment:'Căn hộ',parking:'Ô xe ô tô',resident_card:'Thẻ cư dân',car_card:'Thẻ xe ô tô',common:'Khu vực chung'};
  setTitle('Quản lý ticket');
  setNavActive('tickets');
  const params=new URLSearchParams(window.location.hash.split('?')[1]??'');
  const reference=params.get('reference')??'';
  const requestedKind=ticketTabForKind(params.get('kind')??'');
  const kind=ticketTypeTabs.some(([key])=>key===requestedKind)?requestedKind:'';
  const stage=Object.hasOwn(TICKET_PROGRESS_LABELS,params.get('stage'))?params.get('stage'):'';
  const state={page:1,reference,apartment_id:params.get('apartment_id')??'',asset_kind:Object.hasOwn(assetLabels,params.get('asset_kind'))?params.get('asset_kind'):'',stage,kind,search:params.get('search')??''};
  contentEl.innerHTML=`<div class="panel ticket-panel">
    <div class="panel__head"><h2>Danh sách yêu cầu</h2><div class="row-actions"><a class="btn" href="#/helpdesk-categories">Danh mục ticket</a><button class="btn btn--secondary" type="button" data-ticket-refresh>Làm mới</button></div></div>
    <div class="notice notice--warn" data-demo-settings role="status" hidden></div>
    <nav class="tabs ticket-tabs" aria-label="Loại yêu cầu">${ticketTypeTabs.map(([k,label])=>`<button type="button" data-ticket-filter-kind="${k}" aria-pressed="${k===state.kind}" class="${k===state.kind?'is-active':''}">${esc(label)}</button>`).join('')}</nav>
    <form class="toolbar" data-ticket-filter>
      <label class="field">Tìm ticket / cư dân<input name="search" type="search" maxlength="100" value="${esc(state.search)}" placeholder="Mã ticket, tên, căn hộ"></label>
      <label class="field">Tiến độ<select name="stage"><option value="">Tất cả tiến độ</option>${Object.entries(TICKET_PROGRESS_LABELS).map(([k,v])=>`<option value="${k}" ${k===state.stage?'selected':''}>${esc(v)}</option>`).join('')}</select></label>
      <label class="field">Căn hộ<select name="apartment_id"><option value="">Tất cả căn hộ</option></select></label>
      <label class="field">Tài sản<select name="asset_kind"><option value="">Tất cả tài sản</option>${Object.entries(assetLabels).map(([k,v])=>`<option value="${k}" ${k===state.asset_kind?'selected':''}>${esc(v)}</option>`).join('')}</select></label>
      <div class="toolbar-actions"><button class="btn" type="submit">Lọc</button><button class="btn btn--secondary" type="button" data-ticket-reset>Xóa lọc</button></div>
    </form>
    ${reference?`<p class="notice notice--info" data-ticket-reference>Đang xem ticket ${esc(reference)}. <a href="#/tickets">Xem tất cả</a></p>`:''}
    <div class="table-wrap" data-ticket-table></div><div class="pager" data-ticket-pager></div>
  </div>`;
  const panel=contentEl.querySelector('.ticket-panel'), form=panel.querySelector('form'), table=panel.querySelector('[data-ticket-table]'), pager=panel.querySelector('[data-ticket-pager]');
  let rows=new Map(), revision=0;
  function updateTabs() {panel.querySelectorAll('[data-ticket-filter-kind]').forEach(b=>{const selected=b.dataset.ticketFilterKind===state.kind;b.classList.toggle('is-active',selected);b.setAttribute('aria-pressed',String(selected));});}
  function updateFilterUrl() {
    const filters=new URLSearchParams();
    for(const k of ['kind','stage','search','apartment_id','asset_kind','reference']) if(state[k])filters.set(k,state[k]);
    const query=filters.toString();
    window.history.replaceState(window.history.state,'','#/tickets'+(query?'?'+query:''));
  }
  function clearReference() {state.reference='';panel.querySelector('[data-ticket-reference]')?.remove();}
  async function load(page=state.page) {
    state.page=page; const rev=++revision; showLoading(table);
    try {
      const result=await api.get('/tickets',clean({...state,per_page:25,exclude_demo:1}));
      if(!panel.isConnected || rev!==revision)return;
      const demoSettings=panel.querySelector('[data-demo-settings]');
      demoSettings.hidden=!result.demo_enabled;
      demoSettings.innerHTML=result.demo_enabled?`<strong>Ticket mới chưa gửi GLPI vì chế độ thử nghiệm đang bật.</strong>${canSuper()?'<button type="button" class="btn btn--secondary" data-demo-toggle="off">Tắt demo</button>':''}`:'';
      const meta=pageOf(result);rows=new Map(meta.items.map(r=>[r.reference,r]));
      if(!meta.items.length){showEmpty(table,'Không tìm thấy ticket.');pager.innerHTML='';return;}
      table.innerHTML=`<table class="data-table ticket-table"><thead><tr><th>Ticket / yêu cầu</th><th>Căn hộ / cư dân</th><th>Nghiệp vụ</th><th>Tiến độ</th><th>Đồng bộ GLPI</th><th>Ngày tạo</th><th>Thao tác</th></tr></thead><tbody>${meta.items.map(r=>{
        const name=ticketKinds[r.kind]??r.kind;
        const detail=r.source==='verification'?ROLE_LABELS[r.title]:r.source==='card'?CARD_TYPE_LABELS[r.title]:r.source==='helpdesk'||r.kind==='card_lost'?r.title:'';
        const status=r.sync_status==='demo'?demoStatuses[r.status]:r.source==='helpdesk'?({pending:'Chờ duyệt GLPI',approved:'Đã duyệt GLPI',rejected:'Từ chối GLPI'})[r.status]:r.source==='card'?CARD_STATUS_LABELS[r.status]:VERIFICATION_STATUS_LABELS[r.status]??r.status;
        return `<tr><td><strong>${esc(name)}</strong>${r.demo_number?` <span class="badge badge--pending">DEMO</span>`:''}${detail?`<div class="small">${esc(detail)}</div>`:''}${r.category_label?`<div class="small muted">Danh mục: ${esc(r.category_label)}</div>`:''}<div class="small muted">${r.demo_number?esc(r.demo_number):r.ticket_id?'GLPI #'+esc(r.ticket_id):esc(r.reference)}</div>${r.approval_id?`<div class="small muted">Approval #${esc(r.approval_id)}</div>`:''}</td>
        <td>${r.apartment_id?`<a href="#/apartments/${r.apartment_id}">${esc(r.apartment_code??'Căn hộ')}</a>`:'-'}${r.asset_kind?`<div class="small">${esc(assetLabels[r.asset_kind]??r.asset_kind)} ${esc(r.asset_code??'')}${r.asset_glpi_id?` · Asset GLPI #${esc(r.asset_glpi_id)}`:r.apartment_id&&r.sync_status==='synced'?(r.asset_code?' · Chưa xác minh liên kết Asset qua API':' · Chưa có tài sản (yêu cầu cấp mới)'):''}</div>`:''}<div class="small muted">${r.user_id?`<a href="#/users/${r.user_id}">${esc(r.user_name??'#'+r.user_id)}</a>`:esc(r.user_name??'')}</div>${r.bedrooms_defaulted?`<div>${provisionalBedroomBadge(r)}</div>`:''}${r.building_defaulted||r.floor_defaulted?`<div>${provisionalLocationBadge(r)}</div>`:''}${Array.isArray(r.resident_roles)&&r.resident_roles.length?`<div>${tagsHtml(r.resident_roles)}</div>`:''}</td>
        <td>${esc(status??'—')}${r.link_status==='blocked'?'<div class="small muted">Chờ xử lý liên kết</div>':''}
        ${r.source==='verification'?`<div class="small muted">Hạn: ${r.valid_until?fmtDate(r.valid_until):'Chưa ghi hạn'}</div>
        ${r.note?`<details class="ticket-note" ${r.status==='pending'?'open':''}><summary>Ghi chú yêu cầu</summary><p>${esc(r.note)}</p></details>`:''}
        ${r.decision_note?`<details class="ticket-note"><summary>Ghi chú quyết định</summary><p>${esc(r.decision_note)}</p></details>`:''}`:''}</td>
        <td>${ticketBadge(r.workflow_stage)}${r.source==='helpdesk'&&r.sync_status==='synced'&&[5,6].includes(Number(r.remote_status))?`<div class="small muted">GLPI: ${Number(r.remote_status)===6?'Closed':'Solved'}</div>`:''}${r.link_error?`<div class="small ticket-block-reason">${esc(verificationLinkReasons[r.link_error]??'Cần kiểm tra hồ sơ căn hộ.')}</div>`:''}</td>
        <td>${esc(glpiSyncLabel(r.sync_status))}${cardGlpiModeNote(r)}${r.source==='service'&&r.ticket_id&&r.apartment_id&&!r.glpi_apartment_linked_at?'<div class="small muted">Căn hộ ghi trong nội dung · Chưa gắn Asset qua API</div>':''}${r.sync_error?`<div class="small muted">${esc(r.sync_error)}</div>`:''}</td>
        <td>${fmtDateTime(r.created_at)}</td><td>${queueActions(r,result.glpi_enabled,result.glpi_public_base_url)}${canSuper()?`<button type="button" class="btn btn--danger-ghost btn--sm" data-ticket-action="delete-local" data-ticket-ref="${esc(r.reference)}">${['verification','card'].includes(r.source)?'Ẩn ticket':'Xóa ticket trong DB'}</button>`:''}</td></tr>`;
      }).join('')}</tbody></table>`;
      renderPagination(pager,meta,load);
    } catch(error){if(panel.isConnected && rev===revision && !handleAuthError(error))showError(table,error,()=>load(page));}
  }
  function readFilters() {const values=new FormData(form);for(const k of ['search','stage','apartment_id','asset_kind'])state[k]=values.get(k);}
  form.addEventListener('submit',e=>{e.preventDefault();readFilters();clearReference();updateFilterUrl();load(1);});
  panel.addEventListener('click',async e=>{
    const demoToggle=e.target.closest('[data-demo-toggle]');
    if(demoToggle){
      if(!await confirmDialog({title:'Tắt chế độ DEMO?',message:'Ticket mới sẽ quay về GLPI. Ticket demo cũ không được chuyển sang GLPI.',confirmLabel:'Tắt demo'}))return;
      demoToggle.disabled=true;
      try{await api.patch('/helpdesk/demo',{enabled:false});await load(1);}catch(error){toast(error.message,'error');}finally{demoToggle.disabled=false;}
      return;
    }
    const filter=e.target.closest('[data-ticket-filter-kind]');
    if(filter){readFilters();state.kind=filter.dataset.ticketFilterKind;clearReference();updateTabs();updateFilterUrl();load(1);return;}
    if(e.target.closest('[data-ticket-refresh]')){load();return;}
    if(e.target.closest('[data-ticket-reset]')){form.elements.search.value='';form.elements.stage.value='';form.elements.apartment_id.value='';form.elements.asset_kind.value='';Object.assign(state,{search:'',kind:'',apartment_id:'',asset_kind:'',reference:'',stage:''});clearReference();updateTabs();updateFilterUrl();load(1);return;}
    const b=e.target.closest('[data-ticket-action]');if(!b || b.disabled)return;
    const row=rows.get(b.dataset.ticketRef), action=b.dataset.ticketAction;if(!row)return;
    const id=Number(row.id);b.disabled=true;
    try {
      if(action==='delete-local'){
        const business=['verification','card'].includes(row.source);
        if(!await confirmDialog({title:business?'Ẩn ticket khỏi danh sách?':'Xóa ticket trong DB?',message:business?'Chỉ ẩn ticket khỏi danh sách quản lý. Hồ sơ xác minh, thẻ và quy trình nghiệp vụ vẫn được giữ nguyên. Không xóa ticket GLPI.':'Xóa vĩnh viễn ticket và phản hồi nội bộ khỏi DB MiniCRM. Không thể khôi phục từ MiniCRM. '+(row.ticket_id?'Ticket GLPI #'+row.ticket_id+' vẫn được giữ nguyên.':'Không gửi lệnh xóa sang GLPI.'),confirmLabel:business?'Ẩn ticket':'Xóa trong DB'}))return;
        const result=dataOf(await api.post('/tickets/delete-local',{reference:row.reference}));
        toast(result.purged?'Đã xóa ticket trong DB MiniCRM.':'Đã ẩn ticket, giữ nguyên hồ sơ nghiệp vụ.');
        clearReference();updateFilterUrl();await load(1);return;
      }
      if(row.source==='helpdesk' && action==='demo'){await demoTicketDialog(row,load);return;}
      if(row.source==='helpdesk' && action==='retry-helpdesk'){
        const result=dataOf(await api.post('/helpdesk/tickets/'+encodeURIComponent(row.id)+'/retry',{}));
        toast(result.sync_state==='synced'?'Đã đồng bộ ticket GLPI #'+result.ticket_number:'Ticket vẫn chờ GLPI. Xem nguyên nhân tại cột Đồng bộ.',result.sync_state==='synced'?undefined:'error');
        await load();return;
      }
      if(row.source==='helpdesk' && action==='refresh-helpdesk'){
        const result=dataOf(await api.post('/helpdesk/tickets/'+encodeURIComponent(row.id)+'/refresh',{}));
        toast(result.live?'Đã cập nhật trạng thái từ GLPI.':(result.sync_error||'Chưa xác nhận được ticket trên GLPI.'),result.live?undefined:'error');
        await load();return;
      }
      if(row.source==='helpdesk' && action==='accept-helpdesk'){
        if(!await confirmDialog({title:'Duyệt / tiếp nhận ticket?',message:'Chuyển ticket GLPI #'+row.ticket_id+' sang Đang xử lý. Không tạo ticket mới.',confirmLabel:'Duyệt / tiếp nhận'}))return;
        const result=dataOf(await api.post('/helpdesk/tickets/'+encodeURIComponent(row.id)+'/accept',{}));
        toast(result.accepted?'Đã tiếp nhận và cập nhật GLPI #'+result.ticket_number+'.':(result.sync_error||'Chưa xác nhận được GLPI đã tiếp nhận ticket.'),result.accepted?undefined:'error');
        await load();return;
      }
      if(row.source==='helpdesk' && ['solve-helpdesk','close-helpdesk','reject-helpdesk'].includes(action)){
        const target=action.split('-')[0];
        const label={solve:'Đã giải quyết (Solved)',close:'Hoàn thành / đóng (Closed)',reject:'Từ chối (Closed / Refused)'}[target];
        if(!await confirmDialog({title:label+'?',message:'Cập nhật trạng thái ticket GLPI #'+row.ticket_id+' thành '+label+'. Không tạo ticket mới.',confirmLabel:label}))return;
        const result=dataOf(await api.post('/helpdesk/tickets/'+encodeURIComponent(row.id)+'/status',{action:target}));
        toast(result.updated?'Đã cập nhật GLPI #'+result.ticket_number+'.':(result.sync_error||'GLPI chưa xác nhận trạng thái.'),result.updated?undefined:'error');
        await load();return;
      }
      if(row.source==='card') {
        const card=dataOf(await api.get('/tickets/cards/'+id));rememberCards([card]);
        await cardAction(({complete:'activate',rejected:'reject',sync:'glpi'})[action]??action,id,load);return;
      }
      if(row.source==='verification') {
        if(action==='complete'||action==='rejected'){await decideVerification(id,action==='complete'?'approved':'rejected',load,row);return;}
        if(action==='link'){
          const result=dataOf(await api.post('/verifications/'+id+'/link',{}));
          toast(result.link_status==='linked'?'Đã hoàn thành liên kết.':(verificationLinkReasons[result.link_error]??'Vẫn chờ xử lý liên kết.'),result.link_status==='linked'?undefined:'error');
        } else if(action==='sync'){await api.post('/verifications/'+id+'/glpi-ticket',{});toast('Đã đồng bộ GLPI.');}
        else {await api.patch('/verifications/'+id+'/progress',{stage:action});toast('Đã cập nhật tiến độ.');}
      } else if(row.source==='service'){
        if(action==='retry-business'){
          const result=dataOf(await api.post('/service-requests/'+id+'/glpi-ticket',{}));
          toast(result.sync_status==='synced'?'Đã đồng bộ GLPI #'+result.ticket_id:(result.sync_error||'Chưa xác nhận đồng bộ GLPI.'),result.sync_status==='synced'?undefined:'error');
          await load();return;
        }
        if(action==='rejected'){
          const result=await formDialog({title:'Từ chối ticket',submitLabel:'Từ chối',fields:[{name:'note',label:'Lý do',type:'textarea',required:true}],onSubmit:v=>api.patch('/service-requests/'+id+'/progress',{stage:action,note:v.note.trim()})});
          if(!result)return;
        } else {
          if(action==='done' && !await confirmDialog({title:'Hoàn thành ticket?',message:'Xác nhận yêu cầu đã được xử lý xong.',confirmLabel:'Hoàn thành'}))return;
          await api.patch('/service-requests/'+id+'/progress',{stage:action});
        }
        toast('Đã cập nhật tiến độ ticket.');
      }
      await load();
    } catch(error){if(!handleAuthError(error))toast(error.message,'error');}
    finally {b.disabled=false;}
  });
  fillApartmentSelect(form.elements.apartment_id,{selectedValue:state.apartment_id});
  await load();
}

/* ---------------- Voting ---------------- */

const votingState = { page: 1 };

async function renderVoting() {
  setTitle('Đợt biểu quyết');
  setNavActive('voting');
  contentEl.innerHTML = `
    <div class="panel">
      <div class="panel__head">
        <h2>Đợt biểu quyết</h2>
        ${isBqt() ? '<button type="button" class="btn" data-action="voting-create">Lập đợt biểu quyết</button>' : ''}
      </div>
      <p class="small muted">Tạo đợt là mở ngay. Theo tài khoản: mọi tài khoản Zalo đã xác thực; theo căn hộ: người đại diện còn hiệu lực. BQT đóng đợt và công bố kết quả.</p>
      <div data-voting-detail></div>
      <div class="table-wrap" data-voting-table></div>
      <div class="pager" data-voting-pager></div>
    </div>`;
  await loadVotingSessions();
}

async function loadVotingSessions(openSessionId = null) {
  const table = contentEl.querySelector('[data-voting-table]');
  const pager = contentEl.querySelector('[data-voting-pager]');
  const detail = contentEl.querySelector('[data-voting-detail]');
  if (!table) return;
  showLoading(table);
  try {
    const meta = pageOf(await api.get('/voting-sessions', { page: votingState.page, per_page: 25 }));
    if (!meta.items.length) { showEmpty(table, 'Chưa có đợt biểu quyết nào.'); pager.innerHTML = ''; }
    else {
      table.innerHTML = `
        <table class="data-table">
          <thead><tr><th>Đợt biểu quyết</th><th>Mở</th><th>Đóng</th><th>Trạng thái</th><th>Tiến độ</th><th></th></tr></thead>
          <tbody>${meta.items.map((s) => {
            const now = Date.now();
            const opens = parseApiDate(s.opens_at)?.getTime() ?? 0;
            const closes = parseApiDate(s.closes_at)?.getTime();
            const open = now >= opens && (closes == null || now < closes);
            const status = now < opens ? ['Chưa mở', 'badge--pending'] : open ? ['Đang mở', 'badge--active'] : ['Đã đóng', 'badge--expired'];
            return `<tr>
              <td><strong>${esc(s.title)}</strong><div class="small muted">${s.type === 'agreement' ? 'Đồng ý / Không đồng ý' : s.type === 'election' ? 'Bầu chọn ứng viên' : 'Đợt thông tin cũ'}${s.type ? ` · Theo ${s.vote_unit === 'apartment' ? 'căn hộ' : 'tài khoản'}` : ''}</div>${s.description ? `<div class="small muted">${esc(s.description)}</div>` : ''}</td>
              <td>${fmtDateTime(s.opens_at)}</td><td>${s.closes_at ? fmtDateTime(s.closes_at) : "BQT chủ động đóng"}</td>
              <td><span class="badge ${status[1]}">${s.published_at ? 'Đã công bố' : status[0]}</span></td><td>${s.stats ? `${esc(s.stats.voted_count)}/${esc(s.stats.eligible_count)} đã gửi` : esc(s.eligible_user_count ?? 0)}</td>
              <td><div class="row-actions"><button type="button" class="btn btn--secondary btn--sm" data-action="voting-open" data-id="${s.id}">${s.type ? 'Chi tiết / Kết quả' : 'Danh sách tự động'}</button>
              ${isBqt() && open ? `<button type="button" class="btn btn--secondary btn--sm" data-action="voting-close" data-id="${s.id}" data-name="${esc(s.title)}">Đóng</button>` : ''}
              ${isBqt() && s.type && !open && now >= opens && !s.published_at ? `<button type="button" class="btn btn--sm" data-action="voting-publish" data-id="${s.id}">Công bố</button>` : ''}
              ${isBqt() && !s.stats?.voted_count ? `<button type="button" class="btn btn--danger-ghost btn--sm" data-action="voting-delete" data-id="${s.id}" data-name="${esc(s.title)}">Xóa</button>` : ''}</div></td>
            </tr>`;
          }).join('')}</tbody>
        </table>`;
      renderPagination(pager, meta, (page) => { votingState.page = page; loadVotingSessions(); });
    }
    if (detail) {
      if (openSessionId) await renderVotingDetail(detail, meta.items.find((s) => Number(s.id) === Number(openSessionId)) ?? openSessionId);
      else detail.innerHTML = '';
    }
  } catch (error) {
    if (!handleAuthError(error)) showError(table, error, () => loadVotingSessions(openSessionId));
  }
}

async function renderVotingDetail(host, sessionOrId, page = 1) {
  const sessionId = typeof sessionOrId === 'object' ? sessionOrId.id : sessionOrId;
  const session = typeof sessionOrId === 'object' ? sessionOrId : null;
  showLoading(host, 'Đang tải danh sách tự động…');
  try {
    const result = dataOf(await api.get(`/voting-sessions/${sessionId}/results`));
    const meta = pageOf(await api.get(`/voting-sessions/${sessionId}/eligibilities`, { page, per_page: 25 }));
    host.innerHTML = `
      ${result.type ? `<div class="panel" style="margin:1rem 0"><h3>${esc(result.title)}</h3><p>Đã gửi: <strong>${esc(result.stats.voted_count)}/${esc(result.stats.eligible_count)}</strong> · Chưa gửi: ${esc(result.stats.remaining_count)} (${result.vote_unit === 'apartment' ? 'căn hộ' : 'tài khoản'})</p>${result.stats.options ? result.stats.options.map(o => `<p>${esc(o.label)} — <strong>${esc(o.votes)} phiếu (${result.stats.voted_count ? (100 * o.votes / result.stats.voted_count).toFixed(1) : '0'}%)</strong></p>`).join('') : `<p class="muted">Kết quả từng phương án được mở sau khi đóng đợt.</p>`}${result.published_at ? '<p>Đã công bố kết quả.</p>' : ''}</div>` : ''}
      <div class="notice notice--info" style="margin:1rem 0"><strong>${esc(session?.title ?? result.title)}</strong> - ${esc(meta.total)} tài khoản có quyền gửi hiện tại. ${result.vote_unit === 'apartment' ? 'Chủ hộ, đồng sở hữu hoặc khách thuê đại diện; mỗi căn chỉ một phiếu.' : 'Mỗi tài khoản chỉ một phiếu.'}</div>
      ${meta.items.length ? `<div class="table-wrap"><table class="data-table">
        <thead><tr><th>Người dùng</th><th>Số căn hộ hiệu lực</th></tr></thead>
        <tbody>${meta.items.map(e => `<tr><td><a href="#/users/${e.user_id}">${esc(e.user_name ?? `#${e.user_id}`)}</a></td><td>${esc(e.apartment_count)}</td></tr>`).join('')}</tbody></table></div>` : '<p class="muted">Không có người đủ điều kiện hiện tại, hoặc đợt không còn mở.</p>'}`;
    const pager = document.createElement('div');
    pager.className = 'pager'; host.append(pager);
    renderPagination(pager, meta, nextPage => renderVotingDetail(host, sessionOrId, nextPage));
  } catch (error) {
    if (!handleAuthError(error)) showError(host, error, () => renderVotingDetail(host, sessionOrId, page));
  }
}

async function createVotingSession() {
  let createdId;
  let candidateHost;
  const values = await formDialog({
    title: 'Lập đợt biểu quyết', submitLabel: 'Tạo và mở ngay',
    fields: [
      { name: 'title', label: 'Tiêu đề đợt', type: 'text', required: true },
      { name: 'description', label: 'Mô tả (không bắt buộc)', type: 'textarea', hint: 'Cư dân đủ điều kiện sẽ tự động thấy đợt. BQT chủ động đóng khi kết thúc.' },
      { name: 'type', label: 'Loại biểu quyết', type: 'select', value: 'agreement', options: [{value:'agreement',label:'Đồng ý / Không đồng ý'}, {value:'election',label:'Bầu chọn ứng viên'}] },
      { name: 'vote_unit', label: 'Đơn vị tính phiếu', type: 'select', value: 'user', options: [{value:'user',label:'Mỗi tài khoản Zalo một phiếu (kể cả khách vãng lai)'}, {value:'apartment',label:'Mỗi căn hộ một phiếu (người quản lý căn)'}] },
    ],
    renderExtra: (host, form) => {
      candidateHost = document.createElement('div');
      const add = () => {
        const row = document.createElement('div'); row.className = 'field';
        row.innerHTML = '<input maxlength="200" placeholder="Tên ứng viên" aria-label="Tên ứng viên" data-candidate><textarea maxlength="2000" rows="2" placeholder="Thông tin ứng viên (không bắt buộc)" aria-label="Thông tin ứng viên" data-candidate-info></textarea><button type="button" class="btn btn--secondary btn--sm">Bỏ ứng viên</button>';
        row.querySelector('button').onclick = () => { if (candidateHost.querySelectorAll('[data-candidate]').length > 2) row.remove(); };
        candidateHost.insertBefore(row, candidateHost.lastChild);
      };
      const button = document.createElement('button'); button.type = 'button'; button.className = 'btn btn--secondary'; button.textContent = '+ Thêm ứng viên'; button.onclick = add;
      candidateHost.append(button); add(); add();
      const preview = document.createElement('p'); preview.textContent = 'Hai phương án: Đồng ý và Không đồng ý.';
      const type = host.querySelector('[name="type"]');
      const sync = () => { candidateHost.hidden = type.value !== 'election'; preview.hidden = type.value === 'election'; };
      type.addEventListener('change', sync); host.append(preview, candidateHost); sync();
    },
    onSubmit: async v => {
      const options = v.type === 'election' ? [...candidateHost.querySelectorAll('[data-candidate]')].map(input => ({label: input.value.trim(), description: input.parentElement.querySelector('[data-candidate-info]').value.trim() || null})) : undefined;
      createdId = dataOf(await api.post('/voting-sessions', {title: v.title.trim(), description: v.description || null, type: v.type, vote_unit: v.vote_unit, ...(options ? {options} : {})})).id;
    },
  });
  if (values) { toast('Đã mở đợt biểu quyết.'); votingState.page = 1; loadVotingSessions(createdId); }
}

async function closeVotingSession(id, name) {
  if (!isBqt() || !await confirmDialog({title: 'Đóng đợt biểu quyết?', message: `Đợt "${name}" sẽ ngừng nhận phiếu. Dữ liệu được giữ lại, BQT có thể công bố kết quả.`, confirmLabel: 'Đóng đợt'})) return;
  await api.patch(`/voting-sessions/${id}/close`, {});
  toast('Đã đóng đợt biểu quyết.');
  await loadVotingSessions();
}

async function deleteVotingSession(sessionId, name, button) {
  if (!isBqt() || button.disabled) return;
  button.disabled = true;
  try {
    const ok = await confirmDialog({
      title: 'Xóa đợt biểu quyết?',
      message: `Xóa vĩnh viễn đợt “${name}” và toàn bộ danh sách tư cách của đợt này. Không xóa người dùng, căn hộ hoặc dữ liệu đợt khác. Không thể hoàn tác.`,
      confirmLabel: 'Xóa đợt', danger: true,
    });
    if (!ok) return;
    await api.delete(`/voting-sessions/${sessionId}`);
    toast('Đã xóa đợt biểu quyết và danh sách tư cách.');
    votingState.page = 1;
    await loadVotingSessions();
  } finally {
    button.disabled = false;
  }
}

/* ---------------- Audit logs ---------------- */

const auditState = { page: 1, category: 'classification', actor: '', user_id: '', apartment_id: '' };
const auditLabels = {'apartment.saved':'Thêm/sửa căn hộ','apartment.activation':'Đổi trạng thái căn hộ','card.requested':'Yêu cầu cấp thẻ','card.active':'Kích hoạt thẻ','card.locked':'Khóa thẻ','card.lost':'Báo mất thẻ','card.revoked':'Thu hồi thẻ','card.rejected':'Từ chối cấp thẻ','phone_request.created':'Gửi yêu cầu nhận căn bằng SĐT','phone_request.approved':'Chủ hộ duyệt yêu cầu SĐT','phone_request.rejected':'Chủ hộ từ chối yêu cầu SĐT','phone_request.denied':'Chặn yêu cầu SĐT','membership.assigned':'Gán vai trò cư dân','membership.updated':'Đổi vai trò / liên kết','membership.verified':'Xác minh và gán vai trò','membership.checked_out':'Trả căn','household.saved':'Thêm/sửa hồ sơ chưa Zalo','household.linked':'Liên kết Zalo','household.checked_out':'Trả căn hồ sơ','invitation.created':'Tạo lời mời','invitation.accepted':'Xác nhận lời mời và phân loại cư dân','invitation.revoked':'Hủy lời mời','verification.approved':'Duyệt xác minh','verification.rejected':'Từ chối xác minh','verification.requested':'Yêu cầu xác minh','apartment.owner_transferred':'Chuyển chủ hộ','staff.updated':'Đổi quyền nhân viên','group.user.PUT':'Thêm vào nhóm','group.user.DELETE':'Gỡ khỏi nhóm'};
function auditSnapshot(value) {
  if (value == null) return '—';
  if (typeof value !== 'object') return String(value);
  const parts = [];
  if (value.role) parts.push(ROLE_LABELS[value.role] ?? value.role);
  if (value.status) parts.push(({active:'Hiệu lực',revoked:'Đã gỡ',linked:'Đã liên kết',pending:'Chờ duyệt',approved:'Đã duyệt',rejected:'Từ chối',accepted:'Đã chấp nhận',locked:'Đã khóa',lost:'Báo mất'})[value.status] ?? value.status);
  if (value.relationship) parts.push(RELATIONSHIP_LABELS[value.relationship] ?? value.relationship);
  if (value.name) parts.push(value.name);
  if (value.role === 'owner' && value.is_residing != null) parts.push(Number(value.is_residing) ? 'Đang ở' : 'Không ở');
  if (value.valid_until) parts.push('Hạn: '+fmtDateTime(value.valid_until));
  if (Array.isArray(value.roles)) parts.push(value.roles.map(r=>STAFF_LABELS[r] ?? r).join(', ') || 'Không có quyền nhân viên');
  if ('is_active' in value) parts.push(value.is_active ? 'Active' : 'Inactive');
  if ('assigned' in value) parts.push(value.assigned ? 'Có trong nhóm' : 'Không trong nhóm');
  return parts.join(' · ') || JSON.stringify(value);
}
function auditTableHtml(items) {
    return `<table class="data-table">
      <thead><tr><th>Thời gian</th><th>Người thao tác</th><th>Thao tác</th><th>Người dùng / Căn hộ</th><th>Trước</th><th>Sau</th><th>Chi tiết</th></tr></thead>
      <tbody>${items.map(log => {
        let c = {}; let raw = log.context ?? '';
        try {c = typeof raw === 'string' ? JSON.parse(raw) ?? {} : raw; raw = JSON.stringify(c,null,2);} catch { /* legacy raw */ }
        const actorRole = c.actor_apartment_role ? ROLE_LABELS[c.actor_apartment_role] : (c.actor_roles ?? []).map(r=>STAFF_LABELS[r] ?? r).join(', ');
        return `<tr><td>${fmtDateTime(log.created_at)}</td>
          <td><strong>${esc(c.actor_name ?? log.actor ?? '')}</strong><div class="small muted">${esc(log.actor ?? '')}${actorRole?' · '+esc(actorRole):''}</div>${c.inviter_name ? `<div class="small muted">Người mời: ${esc(c.inviter_name)} (#${esc(c.inviter_id)}) · ${esc(ROLE_LABELS[c.inviter_role] ?? '')}</div>`:''}</td>
          <td>${esc(auditLabels[log.action] ?? log.action)}</td>
          <td>${c.user_id ? `<a href="#/users/${Number(c.user_id)}">${esc(c.user_name ?? c.member_name ?? '#'+c.user_id)}</a> <small>#${esc(c.user_id)}</small>` : esc(c.member_name ?? `${log.entity ?? ''} #${log.entity_id ?? ''}`)}${c.apartment_id ? `<div><a href="#/apartments/${Number(c.apartment_id)}">${esc(c.apartment_code ?? '#'+c.apartment_id)}</a></div>`:''}</td>
          <td>${esc(auditSnapshot(c.before))}</td><td>${esc(auditSnapshot(c.after))}</td>
          <td><details><summary>Xem</summary><pre class="audit-context">${esc(raw || '—')}</pre></details></td></tr>`;
      }).join('')}</tbody></table>`;
}
function initApartmentHistory(host, apartmentId) {
  const tabs = [['requests','Yêu cầu GLPI'],...(canSuper() ? [['audit','Nhật ký hoạt động']] : []),['checkout','Lịch sử trả căn']];
  host.innerHTML = `<div class="panel__head"><h2>Lịch sử căn hộ</h2></div>
    <div class="tabs apt-history-tabs" aria-label="Loại lịch sử">${tabs.map(([key,label])=>`<button type="button" data-history-tab="${key}" aria-pressed="false">${label}</button>`).join('')}</div>
    <div data-apt-history-content></div>`;
  const content = host.querySelector('[data-apt-history-content]');
  function select(key) {
    host.querySelectorAll('[data-history-tab]').forEach(button=>{
      const active=button.dataset.historyTab===key;
      button.classList.toggle('is-active',active);
      button.setAttribute('aria-pressed',String(active));
    });
    const panel=document.createElement('div');
    content.replaceChildren(panel);
    if (key==='requests') {
      panel.innerHTML='<h3>Ticket hỗ trợ GLPI</h3><div class="table-wrap" data-helpdesk-history></div><div class="pager" data-helpdesk-pager></div><h3>Yêu cầu nghiệp vụ căn hộ</h3><div class="table-wrap" data-service-history></div><div class="pager" data-service-pager></div>';
      const table=panel.querySelector('[data-service-history]'), pager=panel.querySelector('[data-service-pager]');
      const helpdeskTable=panel.querySelector('[data-helpdesk-history]'),helpdeskPager=panel.querySelector('[data-helpdesk-pager]');
      async function loadHelpdesk(page=1) {
        showLoading(helpdeskTable);
        try {
          const result=await api.get('/tickets',{kind:'helpdesk',apartment_id:apartmentId,page,per_page:20});
          const meta=pageOf(result);
          if(!panel.isConnected)return;
          if(!meta.items.length){showEmpty(helpdeskTable,'Chưa có ticket hỗ trợ GLPI.');helpdeskPager.replaceChildren();return;}
          helpdeskTable.innerHTML=`<table class="data-table"><thead><tr><th>Yêu cầu</th><th>Ticket GLPI</th><th>Người gửi</th><th>Tiến độ</th><th>Đồng bộ</th><th>Ngày tạo</th><th>Thao tác</th></tr></thead><tbody>${meta.items.map(r=>`<tr><td><strong>${esc(r.title)}</strong><div class="small muted">${esc(r.category_label??'')}</div></td><td>${r.ticket_id?'#'+esc(r.ticket_id):'Chưa cấp'}${r.asset_glpi_id?`<div class="small muted">Asset GLPI #${esc(r.asset_glpi_id)}</div>`:r.ticket_id?'<div class="small muted">Chưa xác minh liên kết Asset qua API</div>':''}</td><td>${esc(r.user_name??'—')}</td><td>${esc(TICKET_PROGRESS_LABELS[r.workflow_stage]??'Chưa rõ trạng thái')}</td><td>${esc(glpiSyncLabel(r.sync_status))}${r.sync_error?`<div class="small muted">${esc(r.sync_error)}</div>`:''}</td><td>${fmtDateTime(r.created_at)}</td><td><a class="btn btn--secondary btn--sm" href="#/tickets?reference=${encodeURIComponent(r.reference)}">Xem ticket</a>${r.ticket_id&&result.glpi_public_base_url?` <a class="btn btn--secondary btn--sm" href="${esc(result.glpi_public_base_url)}/front/ticket.form.php?id=${encodeURIComponent(r.ticket_id)}" target="_blank" rel="noopener noreferrer">Mở GLPI</a>`:''}</td></tr>`).join('')}</tbody></table>`;
          renderPagination(helpdeskPager,meta,loadHelpdesk);
        }catch(error){if(panel.isConnected&&!handleAuthError(error))showError(helpdeskTable,error,()=>loadHelpdesk(page));}
      }
      loadHelpdesk();
      async function load(page=1) {
        showLoading(table);
        try {
          const meta=pageOf(await api.get('/apartments/'+apartmentId+'/service-requests',{page,per_page:20}));
          if (!panel.isConnected) return;
          if (!meta.items.length) {showEmpty(table,'Chưa có yêu cầu nghiệp vụ.');pager.replaceChildren(); return;}
          const kinds={member_unlink:'Tự hủy liên kết căn hộ',member_invitation:'Mời cư dân',member_removal:'Trả căn / xóa thành viên',verification:'Xác minh',member_change:'Phân loại cư dân',card_request:'Yêu cầu cấp thẻ',card_lost:'Báo mất thẻ'};
          function requestActions(r) {
            if (r.sync_status==='local_only' || !isBql()) return '';
            if (['verification','card_request'].includes(r.kind)) {
              const label=['done','rejected'].includes(r.workflow_stage)?'Xem ticket':'Xử lý / hoàn thành';
              const verificationId=r.kind==='verification' && r.status==='approved' && r.workflow_stage==='processing' && /^verification:\d+$/.test(r.reference)?Number(r.reference.split(':')[1]):null;
              return `<div class="row-actions">${verificationId?`<button class="btn btn--sm" type="button" data-history-verification-link="${verificationId}">Hoàn thành liên kết</button>`:''}<a class="btn btn--secondary btn--sm" href="#/tickets?reference=${encodeURIComponent(r.reference)}">${label}</a></div>`;
            }
            const next={submitted:'received',received:'processing',processing:'done'}[r.workflow_stage];
            if (!next) return '';
            const btn=(stage,label)=>`<button type="button" class="btn btn--secondary btn--sm" data-request-id="${r.id}" data-request-stage="${stage}">${label}</button>`;
            return `<div class="row-actions">${btn(next,TICKET_PROGRESS_LABELS[next])}${btn('rejected','Từ chối')}</div>`;
          }
          table.innerHTML=`<table class="data-table"><thead><tr><th>Yêu cầu</th><th>Ticket GLPI</th><th>Approval</th><th>Trạng thái nghiệp vụ</th><th>Tiến độ ticket</th><th>Đồng bộ</th><th>Ngày tạo</th><th>Thao tác</th></tr></thead><tbody>${meta.items.map(r=>`<tr><td>${esc(kinds[r.kind]??r.kind)}</td><td>${r.ticket_id?'#'+esc(r.ticket_id):'Chưa cấp'}</td><td>${r.approval_id?'#'+esc(r.approval_id):'—'}</td><td>${esc(({pending:'Đang chờ',approved:'Đã duyệt',rejected:'Đã hủy / từ chối'})[r.status]??r.status)}</td><td>${esc(TICKET_PROGRESS_LABELS[r.workflow_stage]??'Chờ tiếp nhận')}</td><td>${esc(glpiSyncLabel(r.sync_status))}${r.sync_error?`<div class="small muted">${esc(r.sync_error)}</div>`:''}${r.reference?`<div class="small muted">${esc(r.reference)}</div>`:''}</td><td>${fmtDateTime(r.created_at)}</td><td>${requestActions(r)}</td></tr>`).join('')}</tbody></table>`;
          renderPagination(pager,meta,load);
        } catch(error) {if (panel.isConnected && !handleAuthError(error)) showError(table,error,()=>load(page));}
      }
      table.addEventListener('click',async event=>{
        const linkButton=event.target.closest('[data-history-verification-link]');
        if(linkButton){
          linkButton.disabled=true;
          try {
            const result=dataOf(await api.post('/verifications/'+Number(linkButton.dataset.historyVerificationLink)+'/link',{}));
            toast(result.link_status==='linked'?'Đã hoàn thành liên kết.':(verificationLinkReasons[result.link_error]??'Vẫn chờ xử lý liên kết.'),result.link_status==='linked'?undefined:'error');
            await load();
          } catch(error){if(!handleAuthError(error))toast(error.message,'error');} finally{linkButton.disabled=false;}
          return;
        }
        const button=event.target.closest('[data-request-stage]');if(!button)return;
        const stage=button.dataset.requestStage,id=Number(button.dataset.requestId);
        button.disabled=true;
        try {
          if(stage==='rejected') {
            const result=await formDialog({title:'Từ chối ticket',submitLabel:'Từ chối',fields:[{name:'note',label:'Lý do',type:'textarea',required:true}],onSubmit:v=>api.patch(`/service-requests/${id}/progress`,{stage,note:v.note.trim()})});
            if(!result)return;
          } else await api.patch(`/service-requests/${id}/progress`,{stage});
          toast('Đã cập nhật tiến độ ticket.');await load();
        } catch(error){toast(error.message,'error');}finally{button.disabled=false;}
      });
      load();
    } else if (key==='checkout') {
      initCheckoutHistory(panel,`/apartments/${apartmentId}/checkout-history`,{embedded:true});
    } else if (canSuper()) {
      panel.innerHTML = `<form class="toolbar" data-apt-audit-filter>
        <label class="field">Loại nhật ký<select name="category"><option value="">Tất cả thao tác</option><option value="classification">Phân loại người dùng</option></select></label>
        <label class="field">Người thao tác<input name="actor" placeholder="Tên hoặc ID"></label>
        <label class="field">ID người dùng<input name="user_id" type="number" min="1" placeholder="ID"></label>
        <div class="toolbar-actions"><button type="submit" class="btn btn--primary">Lọc</button><button type="reset" class="btn btn--secondary">Xóa lọc</button></div>
      </form><div class="table-wrap" data-apt-audit-table></div><div class="pager" data-apt-audit-pager></div>`;
      const form=panel.querySelector('form'), table=panel.querySelector('[data-apt-audit-table]'), pager=panel.querySelector('[data-apt-audit-pager]');
      let filters={}, version=0;
      async function load(page=1) {
        const request=++version;
        showLoading(table); pager.innerHTML='';
        try {
          const meta=pageOf(await api.get('/audit-logs',clean({...filters,apartment_id:apartmentId,page,per_page:20})));
          if (request!==version || !panel.isConnected) return;
          if (!meta.items.length) {showEmpty(table,'Chưa có nhật ký phù hợp tại căn hộ này.');return;}
          table.innerHTML=auditTableHtml(meta.items);
          renderPagination(pager,meta,load);
        } catch(error) {
          if (request===version && panel.isConnected && !handleAuthError(error)) showError(table,error,()=>load(page));
        }
      }
      form.onsubmit=e=>{e.preventDefault();filters=Object.fromEntries(new FormData(form));load();};
      form.onreset=()=>{filters={};load();};
      load();
    }
  }
  host.querySelectorAll('[data-history-tab]').forEach(button=>{button.onclick=()=>select(button.dataset.historyTab);});
  select(tabs[0][0]);
}

async function renderAudit() {
  const params = new URLSearchParams(window.location.hash.split('?')[1] ?? '');
  if (params.has('user_id') || params.has('apartment_id')) Object.assign(auditState,{page:1,category:'classification',actor:'',user_id:params.get('user_id') ?? '',apartment_id:params.get('apartment_id') ?? ''});
  setTitle('Nhật ký hoạt động');
  setNavActive('audit');
  contentEl.innerHTML = `
    <div class="panel">
      <div class="panel__head"><h2>Nhật ký phân loại người dùng và thao tác</h2></div>
      <form class="toolbar" data-audit-filter>
        <label class="field">Loại nhật ký<select name="category"><option value="classification">Phân loại người dùng</option><option value="">Tất cả thao tác</option></select></label>
        <label class="field">Người thao tác<input name="actor" placeholder="Tên hoặc admin:ID"></label>
        <label class="field">ID người dùng<input name="user_id" type="number" min="1" placeholder="ID"></label>
        <label class="field">ID căn hộ<input name="apartment_id" type="number" min="1" placeholder="ID"></label>
        <div class="toolbar-actions"><button type="submit" class="btn btn--primary">Lọc</button><button type="button" class="btn btn--secondary" data-audit-reset>Xóa lọc</button></div>
      </form>
      <div class="table-wrap" data-audit-table></div>
      <div class="pager" data-audit-pager></div>
    </div>`;
  const form = contentEl.querySelector('[data-audit-filter]');
  const sync = () => {for (const key of ['category','actor','user_id','apartment_id']) form.elements[key].value = auditState[key];};
  sync();
  form.onsubmit = e => {e.preventDefault();Object.assign(auditState,Object.fromEntries(new FormData(form)),{page:1});loadAudit();};
  form.querySelector('[data-audit-reset]').onclick = () => {Object.assign(auditState,{page:1,category:'classification',actor:'',user_id:'',apartment_id:''});sync();loadAudit();};
  await loadAudit();
}
async function loadAudit() {
  const table = contentEl.querySelector('[data-audit-table]');
  const pager = contentEl.querySelector('[data-audit-pager]');
  if (!table) return;
  showLoading(table);
  try {
    const meta = pageOf(await api.get('/audit-logs', clean({...auditState, per_page:25})));
    if (!meta.items.length) { showEmpty(table, 'Chưa có nhật ký phù hợp.'); pager.innerHTML = ''; return; }
    table.innerHTML = auditTableHtml(meta.items);
    renderPagination(pager, meta, page => {auditState.page=page;loadAudit();});
  } catch(error) {if (!handleAuthError(error)) showError(table,error,loadAudit);}
}

/* ---------------- Routing ---------------- */

function currentRoute() {
  const raw = window.location.hash.replace(/^#\/?/, '');
  const [path] = raw.split('?');
  const parts = path.split('/').filter(Boolean);
  const [name, id] = parts;
  return { name: name || 'dashboard', id: id ? Number(id) : null };
}

async function route() {
  const { name, id } = currentRoute();
  switch (name) {
    case 'dashboard': return renderDashboard();
    case 'users': return id ? renderUserDetail(id) : renderUsers();
    case 'apartments': return id ? renderApartmentDetail(id) : renderApartments();
    case 'tickets': return renderTickets();
    case 'helpdesk-categories': return renderHelpdeskCategories();
    case 'groups': return renderGroups();
    case 'verifications': {
      const legacyParams=new URLSearchParams(window.location.hash.split('?')[1]??'');
      legacyParams.set('kind','verification');
      window.location.replace('#/tickets?'+legacyParams.toString());
      return;
    }
    case 'cards': return renderCards();
    case 'voting': return renderVoting();
    case 'audit-logs': return renderAudit();
    default:
      if (!window.location.hash) { window.location.hash = '#/dashboard'; return undefined; }
      return renderDashboard();
  }
}

/* ---------------- Global event delegation ---------------- */

contentEl.addEventListener('submit', async (event) => {
  const form = event.target.closest('form[data-form]');
  if (!form) return;
  event.preventDefault();
  const kind = form.dataset.form;
  try {
    if (kind === 'users-filter') {
      usersState.search = form.querySelector('#uf-search').value.trim();
      usersState.role = form.querySelector('#uf-role').value;
      usersState.apartment_id = form.querySelector('#uf-apartment').value;
      usersState.group_id = form.querySelector('#uf-group').value;
      usersState.page = 1;
      await loadUsers();
    } else if (kind === 'apartments-filter') {
      aptsState.search = form.querySelector('#af-search').value.trim();
      aptsState.page = 1;
      await loadApartments();
    } else if (kind === 'cards-filter') {
      cardsState.search = form.querySelector('#cf-search').value.trim();
      cardsState.apartment_id = form.querySelector('#cf-apartment').value;
      cardsState.status = form.querySelector('#cf-status').value;
      cardsState.face_status = form.querySelector('#cf-face').value;
      cardsState.page = 1;
      await loadCards();
    } else if (kind === 'staff') {
      const summary = form.querySelector('[data-staff-summary]');
      summary.hidden = true;
      const roles = [...form.querySelectorAll('input[name="staff_roles"]:checked')].map((b) => b.value);
      try {
        await api.put(`/users/${form.dataset.userId}/staff`, { roles });
        toast('Đã cập nhật vai trò staff.');
        renderUserDetail(Number(form.dataset.userId));
      } catch (error) {
        if (!handleAuthError(error)) { summary.textContent = error.message; summary.hidden = false; }
      }
    }
  } catch (error) {
    if (!handleAuthError(error)) toast(error.message, 'error');
  }
});

contentEl.addEventListener('click', async (event) => {
  const target = event.target.closest('[data-action]');
  if (!target) return;
  const action = target.dataset.action;
  try {
    if (action === 'users-reset') {
      Object.assign(usersState, { page: 1, search: '', role: '', apartment_id: '', group_id: '' });
      renderUsers();
    } else if (action === 'apt-clone-glpi-all' && isBql()) {
      await cloneAllGlpiApartments(target);
    } else if (action === 'apt-clone-glpi' && isBql()) {
      await cloneGlpiApartment();
    } else if (action === 'apt-create') {
      await apartmentForm();
    } else if (action === 'apt-edit') {
      const apt = dataOf(await api.get(`/apartments/${target.dataset.id}`));
      await apartmentForm(apt);
    } else if(action==='apt-archive-dev'&&canSuper()){
      const archived=target.dataset.archived!=='1';
      if(await confirmDialog({title:archived?'Xóa mềm căn dev?':'Khôi phục căn dev?',message:archived?'Ẩn căn dev khỏi danh sách và tắt hiệu lực cư dân. Giữ lịch sử, không xóa tài sản GLPI.':'Đưa căn dev trở lại danh sách ở trạng thái Inactive.',confirmLabel:archived?'Xóa căn dev':'Khôi phục',danger:archived})){
        await api.patch(`/apartments/${target.dataset.id}/archive-dev`,{archived});apartmentOptionsPromise=null;toast(archived?'Đã xóa mềm căn dev.':'Đã khôi phục căn dev.');
        if(document.querySelector('[data-apt-detail]'))window.location.hash='#/apartments';else loadApartments();
      }
    } else if (action === 'apt-management' && canSuper()) {
      const holder=target.closest('[data-apt-management]');
      if(!holder)return;
      const flags={bqt_managed:holder.querySelector('[name="bqt_managed"]').checked,is_shophouse:holder.querySelector('[name="is_shophouse"]').checked};
      target.disabled=true;
      try { await api.patch(`/apartments/${target.dataset.id}/management`,flags);toast('Đã lưu chế độ quản lý căn hộ.');renderApartmentDetail(Number(target.dataset.id)); }
      finally {target.disabled=false;}
    } else if (action === 'apt-activation' && canSuper()) {
      const active = target.dataset.active !== '1';
      if (await confirmDialog({title: active ? 'Kích hoạt căn hộ?' : 'Chuyển căn hộ sang Inactive?', message: active ? 'Căn hộ chỉ có quyền thực tế khi toàn hệ thống cũng Active. Kiểm tra dữ liệu demo trước khi kích hoạt.' : 'Tạm ngừng quyền cư dân tại căn này, giữ nguyên hồ sơ.', confirmLabel: active ? 'Kích hoạt' : 'Chuyển Inactive', danger: !active})) {
        await api.patch(`/apartments/${target.dataset.id}/activation`, {is_active: active});
        toast('Đã cập nhật trạng thái căn hộ.');
        renderApartmentDetail(Number(target.dataset.id));
      }
    } else if (action === 'member-add') {
      await addMember(Number(target.dataset.apt));
    } else if (action === 'member-edit') {
      await editMembership(Number(target.dataset.apt), Number(target.dataset.membership), Number(target.dataset.user));
    } else if (action === 'member-remove') {
      await removeMember(Number(target.dataset.apt), Number(target.dataset.membership), target.dataset.name);
    } else if (action === 'household-add' || action === 'household-edit') {
      await editHousehold(Number(target.dataset.apt),target.dataset.id ? Number(target.dataset.id) : null);
    } else if (action === 'household-remove') {
      await confirmCheckout(Number(target.dataset.apt),`household-members/${Number(target.dataset.id)}`,'Thành viên chưa có Zalo');
    } else if (action === 'card-create') {
      await createCard(Number(target.dataset.apt));
    } else if (action === 'card-action') {
      const rerender = () => {
        const r = currentRoute();
        if (r.name === 'cards') loadCards();
        else if (r.name === 'apartments' && r.id) renderApartmentDetail(r.id);
        else if (r.name === 'users') renderUserDetail(r.id);
      };
      await cardAction(target.dataset.kind, Number(target.dataset.cardId), rerender);
    } else if (action === 'cards-tab') {
      cardsState.type = target.dataset.type;
      cardsState.page = 1;
      renderCards();
    } else if (action === 'group-create') {
      await groupForm();
    } else if (action === 'group-edit') {
      const groups = await api.get('/groups/options').then(dataOf);
      const group = groups.find((g) => g.id === Number(target.dataset.id));
      if (group) await groupForm(group); else toast('Không tìm thấy nhóm.', 'error');
    } else if (action === 'group-members') {
      openGroupMembers(Number(target.dataset.id), target.dataset.name);
    } else if (action === 'voting-create') {
      await createVotingSession();
    } else if (action === 'voting-open') {
      loadVotingSessions(Number(target.dataset.id));
    } else if (action === 'voting-delete') {
      await deleteVotingSession(Number(target.dataset.id), target.dataset.name, target);
    } else if (action === 'voting-close') {
      await closeVotingSession(Number(target.dataset.id), target.dataset.name);
    } else if (action === 'voting-publish') {
      if (await confirmDialog({title:'Công bố kết quả?', message:'Cư dân đủ điều kiện sẽ xem được kết quả tổng hợp.', confirmLabel:'Công bố'})) {
        await api.patch(`/voting-sessions/${Number(target.dataset.id)}/publish`, {}); toast('Đã công bố kết quả.'); await loadVotingSessions(Number(target.dataset.id));
      }
    }
  } catch (error) {
    if (!handleAuthError(error)) toast(error.message, 'error');
  }
});

window.addEventListener('hashchange', route);

/* ---------------- Boot ---------------- */

(async function boot() {
  try {
    me = dataOf(await api.get('/me'));
  } catch (error) {
    renderGate(error);
    return;
  }
  buildNav();
  renderActivation();
  guideButton.hidden = false;
  const onDashboard = currentRoute().name === 'dashboard';
  if (!window.location.hash) window.location.hash = '#/dashboard';
  route();
  if (onDashboard) {
    try { if (!sessionStorage.getItem('minicrm-guide-seen-v1')) openGuide(); } catch { /* manual opening always works */ }
  }
})();
