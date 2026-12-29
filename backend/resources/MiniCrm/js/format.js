// Mini CRM UI — shared formatting helpers (no framework, no build step).
// Labels follow UI_HANDOFF.md §5. Dates from the API are DB strings in UTC
// ("2026-12-22 01:00:00"); they are displayed in Asia/Ho_Chi_Minh.

export const ROLE_LABELS = {
  owner: 'Chủ hộ',
  co_owner: 'Đồng sở hữu',
  tenant_representative: 'Khách thuê ủy quyền',
  resident: 'Cư dân',
  visitor: 'Khách vãng lai',
};

export const RELATIONSHIP_LABELS = { self:'Chính chủ hộ', parent:'Ba/mẹ', child:'Con', spouse:'Vợ/chồng', tenant:'Khách thuê', other:'Khác' };

// Tag colours per handoff: owner tím, co_owner xanh dương, tenant cam,
// resident xanh lá, visitor xám.
export const ROLE_BADGE = {
  owner: 'tag--owner',
  co_owner: 'tag--co-owner',
  tenant_representative: 'tag--tenant',
  resident: 'tag--resident',
  visitor: 'tag--visitor',
};

export const STAFF_LABELS = {
  super_admin: 'Super Admin',
  bql: 'BQL',
  bqt: 'BQT',
};

export const CARD_TYPE_LABELS = {
  resident: 'Thẻ cư dân',
  motorcycle: 'Thẻ cư dân (dữ liệu xe máy cũ)',
  car: 'Thẻ ô tô',
};

export const CARD_STATUS_LABELS = {
  pending: 'Chờ cấp',
  active: 'Đang hiệu lực',
  inactive: 'Inactive · Chưa có hiệu lực',
  locked: 'Đã khóa',
  lost: 'Đã báo mất',
  revoked: 'Đã thu hồi',
  rejected: 'Đã từ chối',
  expired: 'Hết hiệu lực',
};

export const CARD_STATUS_BADGE = {
  pending: 'badge badge--pending',
  active: 'badge badge--active',
  inactive: 'badge badge--inactive',
  locked: 'badge badge--locked',
  lost: 'badge badge--lost',
  revoked: 'badge badge--revoked',
  rejected: 'badge badge--rejected',
  expired: 'badge badge--expired',
};

// Keep the physical-card status separate from the replacement lifecycle.
export function cardReplacementLabel(card) {
  // A lost card remains lost even if a replacement was issued.
  if(card.status==='lost'||card.effective_status==='lost')return '';
  if(card.replacement_state==='issued')return 'Đã cấp lại';
  if(card.replacement_state==='pending')return 'Chờ cấp lại';
  if(card.replaces_card_id&&card.issued_at)return 'Đã cấp lại';
  if(card.replaces_card_id&&card.status==='pending')return 'Chờ cấp lại';
  return '';
}

export function cardReplacementPayload(card) {
  const integrated=card.type==='motorcycle'||(card.type==='resident'&&Boolean(Number(card.motorcycle_integrated)));
  const body={replaces_card_id:card.id,type:card.type==='motorcycle'?'resident':card.type,motorcycle_integrated:integrated};
  if(card.membership_id)body.membership_id=card.membership_id;
  else if(card.household_member_id)body.household_member_id=card.household_member_id;
  for(const key of ['plate','brand','model','color','motorcycle_type','parking_space_id'])if(card[key]!=null&&card[key]!=='')body[key]=card[key];
  return body;
}

export const VERIFICATION_STATUS_LABELS = {
  pending: 'Chờ xét duyệt',
  approved: 'Đã duyệt',
  rejected: 'Đã từ chối',
};

export const TICKET_PROGRESS_LABELS = {submitted:'Chờ tiếp nhận',received:'Đã tiếp nhận',processing:'Đang xử lý',done:'Hoàn thành',rejected:'Từ chối',unknown:'Chưa rõ trạng thái'};
export function verificationProgress(row) {
  if (row.status==='rejected') return 'rejected';
  if (row.status==='approved') return row.link_status==='linked' ? 'done' : 'processing';
  return row.workflow_stage ?? 'submitted';
}
export function cardProgress(row) {
  if (row.status==='rejected' || (row.status==='revoked' && !row.issued_at)) return 'rejected';
  if (row.issued_at || row.status==='active') return 'done';
  return row.workflow_stage ?? 'submitted';
}

export const MEMBERSHIP_STATUS_LABELS = {
  active: 'Đang liên kết',
  revoked: 'Đã thu hồi',
};

export function esc(value) {
  return String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
}

const dateTimeFmt = new Intl.DateTimeFormat('vi-VN', {
  timeZone: 'Asia/Ho_Chi_Minh',
  day: '2-digit', month: '2-digit', year: 'numeric',
  hour: '2-digit', minute: '2-digit',
});
const dateFmt = new Intl.DateTimeFormat('vi-VN', {
  timeZone: 'Asia/Ho_Chi_Minh',
  day: '2-digit', month: '2-digit', year: 'numeric',
});

/** Parse an API datetime. DB strings have no timezone and are stored in UTC. */
export function parseApiDate(value) {
  if (!value) return null;
  if (value instanceof Date) return value;
  let text = String(value).trim();
  if (!text) return null;
  const hasTz = /(Z|[+-]\d{2}:?\d{2})$/i.test(text);
  if (!hasTz) {
    text = text.includes('T') ? `${text}Z` : `${text.replace(' ', 'T')}Z`;
  }
  const date = new Date(text);
  return Number.isNaN(date.getTime()) ? null : date;
}

export function fmtDateTime(value) {
  const date = parseApiDate(value);
  return date ? dateTimeFmt.format(date) : '—';
}

export function fmtDate(value) {
  const date = parseApiDate(value);
  return date ? dateFmt.format(date) : '—';
}

export function isPast(value) {
  const date = parseApiDate(value);
  return Boolean(date && date.getTime() <= Date.now());
}

/** Default value for datetime-local in Vietnam, independent of browser timezone. */
export function toLocalInput(value) {
  const date = parseApiDate(value);
  if (!date) return '';
  const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Ho_Chi_Minh', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(date).map(p => [p.type, p.value]));
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

/** Convert a datetime-local value to ISO-8601 with timezone (UTC) for the API. */
export function fromLocalInput(value) {
  if (!value) return null;
  const date = new Date(`${value}+07:00`);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

/** First whole minute strictly after now, as a Vietnam datetime-local value. */
export function nextLocalMinute(now = Date.now()) {
  return toLocalInput(new Date((Math.floor(now / 60000) + 1) * 60000));
}

/** A representative expiry is required and must still be in the future at submission. */
export function verificationExpiry(value, now = Date.now()) {
  const iso = fromLocalInput(value);
  if (!iso || Date.parse(iso) <= now) return null;
  return iso;
}

export function debounce(fn, wait = 350) {
  let timer = null;
  return (...args) => {
    clearTimeout(timer);
    timer = setTimeout(() => fn(...args), wait);
  };
}

/** Effective membership: status active AND valid_until not passed (handoff §5). */
export function membershipEffective(membership) {
  if (!membership) return false;
  if (membership.status !== 'active') return false;
  if (membership.starts_at && !isPast(membership.starts_at)) return false;
  return !membership.valid_until || !isPast(membership.valid_until);
}


export function capacityOf(apartment) {
  if (!apartment) return 0;
  if (Number.isFinite(apartment.capacity)) return apartment.capacity;
  return Number(apartment.bedrooms) === 2 ? 7 : 10;
}

export function roleBadge(role) {
  const label = ROLE_LABELS[role] ?? role;
  return `<span class="tag ${ROLE_BADGE[role] ?? 'tag--visitor'}">${esc(label)}</span>`;
}

export function tagsHtml(tags) {
  const list = Array.isArray(tags) && tags.length ? tags : ['visitor'];
  return list.map(roleBadge).join(' ');
}
