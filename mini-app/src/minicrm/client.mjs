const errors = {
  401: 'Phiên Zalo đã hết hạn. Hãy mở lại Mini App hoặc thử lại.',
  403: 'Bạn không có quyền truy cập hoặc liên kết căn hộ đã hết hiệu lực.',
  404: 'Không tìm thấy dữ liệu Mini CRM.',
  409: 'Dữ liệu đã thay đổi. Hãy làm mới và kiểm tra lại.',
  413: 'Ảnh vượt quá dung lượng máy chủ cho phép. Hãy chọn ảnh nhỏ hơn.',
  422: 'Thông tin chưa hợp lệ.',
  429: 'Bạn thao tác quá nhanh. Vui lòng thử lại sau.',
};
const codes = {
  card_quota_reached: 'Căn hộ đã sử dụng hết số thẻ cư dân/xe máy được cấp.',
  card_replacement_invalid: 'Chỉ được cấp lại thẻ đã báo mất và đúng loại thẻ.',
  card_replacement_exists: 'Thẻ đã có yêu cầu cấp lại hoặc đã được cấp lại.',
  parking_space_required: 'Vui lòng chọn ô xe đã được BQL gán cho căn hộ.',
  parking_card_quota_reached: 'Ô xe đã đủ 2 thẻ ô tô.',
  motorcycle_details_required: 'Nhập loại xe máy và biển số xe.',
  apartment_owner_required: 'Chủ hộ chính cần liên hệ BQL để chuyển chủ hộ trước khi hủy liên kết.',
  card_not_available: 'Thẻ này không còn hiệu lực để tải ảnh FaceID.',
  face_changed: 'Ảnh đã được cập nhật. Vui lòng tải lại.',

  helpdesk_disabled: 'Dịch vụ Helpdesk chưa được bật.',
  helpdesk_identity_missing: 'Tài khoản Zalo chưa được xác nhận để gửi yêu cầu. Vui lòng liên hệ BQL.',
  helpdesk_glpi_unavailable: 'Chưa kết nối được hệ thống hỗ trợ. Vui lòng thử lại sau.',
  helpdesk_ticket_unavailable: 'Không thể đọc ticket hoặc quyền truy cập đã thay đổi.',
  helpdesk_ticket_closed: 'Ticket đã giải quyết hoặc đóng, không thể phản hồi.',
  helpdesk_ticket_not_solved: 'Ticket chưa sẵn sàng để đóng. Vui lòng làm mới và kiểm tra trạng thái.',
  helpdesk_close_unconfirmed: 'Chưa xác nhận được yêu cầu đã đóng. Vui lòng làm mới trước khi thử lại hoặc liên hệ BQL.',
  ticket_not_ready_to_close: 'Yêu cầu chưa hoàn thành hoặc đang chờ cập nhật. Vui lòng làm mới.',
  glpi_workflow_disabled: 'Chức năng gửi yêu cầu đang tạm ngưng. Vui lòng liên hệ BQL.',
  helpdesk_category_asset_mismatch: 'Vui lòng chọn tài sản đúng loại danh mục.',
  helpdesk_asset_requires_apartment: 'Vui lòng chọn căn hộ trước khi gửi yêu cầu.',
  helpdesk_service_field_invalid: 'Thông tin dịch vụ không hợp lệ. Vui lòng kiểm tra lại.',
  helpdesk_service_description_too_long: 'Nội dung yêu cầu quá dài. Vui lòng rút gọn.',
  helpdesk_category_invalid: 'Danh mục chưa được cấp. Vui lòng làm mới.',
  helpdesk_service_forbidden: 'Chỉ chủ hộ, đồng sở hữu hoặc khách thuê ủy quyền của căn hộ được gửi yêu cầu dịch vụ.',
  helpdesk_apartment_forbidden: 'Bạn không có quyền gửi yêu cầu cho căn hộ này.',
  helpdesk_key_conflict: 'Nội dung đã thay đổi sau khi gửi. Hãy kiểm tra Yêu cầu của tôi.',

  apartment_code_not_found: 'Không tìm thấy mã căn hộ. Vui lòng nhập đúng mã BQL cung cấp.',
  apartment_code_ambiguous: 'Mã căn hộ chưa xác định duy nhất. Vui lòng liên hệ BQL.',
  phone_request_unavailable: 'Chưa đối chiếu được lời mời. Hãy kiểm tra số điện thoại hoặc nhờ chủ hộ/BQL gửi lại lời mời.',
  phone_owner_approval_required: 'Yêu cầu cần chủ hộ duyệt trước khi tham gia.',
  phone_verification_required: 'Chưa xác minh được số điện thoại này thuộc tài khoản Zalo của bạn. Hãy xác minh số Zalo hoặc xin chủ hộ mã liên kết.',
  member_role_not_allowed: 'Chỉ chủ hộ được mời Đồng sở hữu hoặc Khách thuê ủy quyền. Người nhận không được tự chọn quyền.',
  invitation_expiry_invalid: 'Hạn ủy quyền phải ở trong tương lai.',
  invalid_phone: 'Số điện thoại phải có 10 số bắt đầu bằng 0 hoặc 11 số bắt đầu bằng 84.',
  phone_confirmation_mismatch: 'Số điện thoại xác nhận không trùng khớp.',
  phone_profile_exists: 'Số điện thoại này đã được đăng ký cho một hồ sơ chờ liên kết. Hãy dùng hồ sơ hiện có hoặc mã liên kết.',
  phone_not_found: 'Không tìm thấy duy nhất một tài khoản Zalo đã xác minh số này. Có thể thêm hồ sơ chưa có Zalo rồi liên kết bằng mã.',
  invitation_pending: 'Đã có lời mời đang chờ cho tài khoản này.',

  minicrm_inactive: 'Mini CRM đang tạm ngưng. Vui lòng liên hệ Ban Quản lý.',
  apartment_inactive: 'Căn hộ đang Inactive, chưa có quyền sử dụng chức năng quản lý.',
  co_owner_slot_full: 'Căn hộ đã có đồng sở hữu hoặc lời mời đang chờ. Chỉ có 1 slot.',
  tenant_representative_slot_full: 'Căn hộ đã có người thuê ủy quyền hoặc lời mời đang chờ. Chỉ có 1 slot.',
  apartment_capacity_reached: 'Căn hộ đã đủ số thành viên tối đa.',
  already_member: 'Bạn đã là thành viên của căn hộ này.',
  glpi_request_pending: 'Yêu cầu đang chờ tiếp nhận. Vui lòng làm mới và thử lại.',
  glpi_approval_pending: 'Yêu cầu đang chờ BQL phê duyệt.',
  invitation_pending: 'Thành viên chưa xác nhận lời mời.',
  invitation_unavailable: 'Lời mời đã hết hạn, đã hủy hoặc đã được sử dụng.',
  verification_pending: 'Bạn đã có yêu cầu xác minh đang chờ đối với căn hộ này.',
  verification_role_unassigned: 'Bạn chưa được BQL cấp vai trò quản lý cho căn hộ này.',
  verification_link_blocked: 'Yêu cầu đã được duyệt. BQL cần hoàn tất liên kết căn hộ; không cần gửi lại yêu cầu.',
  apartment_verification_not_allowed: 'Căn hộ chưa được cấp cho tài khoản của bạn. Vui lòng liên hệ BQL hoặc chủ hộ.',
  voting_already_cast: 'Phiếu đã được gửi. Hãy làm mới danh sách để kiểm tra.',
  voting_not_open: 'Đợt biểu quyết chưa mở hoặc đã đóng.',
  voting_option_invalid: 'Phương án không hợp lệ. Hãy làm mới danh sách.',
};

export class CrmApiError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

function cancelled() {
  const error = new Error('Aborted');
  error.name = 'AbortError';
  return error;
}

// Zalo's WebView/debug console can report a native DOMException when fetch is
// aborted, even if its rejection is handled. Cancel the UI's wait instead of
// aborting the underlying transport. Late data/errors must never reach the UI.
// In particular, cancelling a wait does not roll back a server-side mutation.
function waitForCrmResult(signal, start) {
  if (signal.aborted) return Promise.reject(cancelled());
  return new Promise((resolve, reject) => {
    const abort = () => reject(cancelled());
    signal.addEventListener('abort', abort, { once: true });
    Promise.resolve().then(() => {
      if (signal.aborted) throw cancelled();
      return start();
    }).then(value => {
      if (signal.aborted) reject(cancelled());
      else resolve(value);
    }, reject).finally(() => signal.removeEventListener('abort', abort));
  });
}

export function createCrmClient({ urlFor, getToken, invalidateToken = () => {}, fetchImpl = fetch, moduleName = "Mini CRM" }) {
  return async function request(path, { method = 'GET', body, signal = new AbortController().signal } = {}) {
    const url = urlFor(path);
    if (!url) throw new CrmApiError(0, `Chưa cấu hình máy chủ ${moduleName}.`);
    let token;
    try {
      token = await waitForCrmResult(signal, () => getToken(signal));
    } catch (error) {
      if (signal.aborted) throw error;
      throw new CrmApiError(401, errors[401]);
    }
    if (signal.aborted) throw cancelled();
    if (typeof token !== 'string' || !token) throw new CrmApiError(401, errors[401]);
    const multipart = typeof FormData !== 'undefined' && body instanceof FormData;
    let response;
    try {
      response = await waitForCrmResult(signal, () => fetchImpl(url, {
        method, credentials: 'omit', cache: 'no-store', redirect: 'error',
        headers: { Accept: 'application/json', Authorization: 'Bearer ' + token, ...(body !== undefined && !multipart ? { 'Content-Type': 'application/json' } : {}) },
        ...(body !== undefined ? { body: multipart ? body : JSON.stringify(body) } : {}),
      }));
    } catch (error) {
      if (signal.aborted) throw error;
      if (method !== 'GET') throw new CrmApiError(0, 'Chưa rõ kết quả thao tác. Hãy làm mới và kiểm tra trước khi thử lại.');
      throw new CrmApiError(0, `Không kết nối được ${moduleName}. Vui lòng thử lại.`);
    }
    const payload = await waitForCrmResult(signal, () => response.json()).catch(error => {
      if (signal.aborted) throw error;
      return null;
    });
    if (signal.aborted) throw cancelled();
    if (response.status === 401) invalidateToken(token);
    if (!response.ok) {
      const validationDetails = response.status === 422 && payload?.errors ? Object.values(payload.errors).flat().join(' ') : '';
      const details = /\bGLPI\b/i.test(validationDetails) ? 'Không thể xử lý yêu cầu. Vui lòng kiểm tra thông tin hoặc liên hệ BQL.' : validationDetails;
      throw new CrmApiError(response.status, codes[payload?.message] ?? (details || (response.status === 404 && moduleName === 'Helpdesk' ? 'Không tìm thấy ticket.' : errors[response.status]) || `Máy chủ ${moduleName} chưa sẵn sàng. Vui lòng thử lại.`));
    }
    // Older iOS WebViews may not implement Object.hasOwn. Validate list shape
    // before handing it to React, so an unexpected response shows retry UI.
    const list = (path === 'invitations/phone-lookup' && method === 'POST') || /^(request-feed|cards|verifications|verification-apartments|my-service-requests|voting-sessions|invitations\/incoming|invitations\/my-phone-requests|apartments\/\d+\/phone-requests|apartments\/\d+\/invitations|apartments\/\d+\/service-requests)(?:\?|$)/.test(path) && method === 'GET';
    if (!payload || !Object.prototype.hasOwnProperty.call(payload, 'data') || payload.data == null || (list && !Array.isArray(payload.data))) {
      throw new CrmApiError(502, `Máy chủ ${moduleName} trả dữ liệu không hợp lệ.`);
    }
    if (method === 'GET' && /^verification-apartments(?:\?|$)/.test(path) && payload.data.some(a => !a || !/^[1-9]\d*$/.test(String(a.id)) || typeof a.code !== 'string' || !['available','pending','link_blocked'].includes(a.verification_state))) {
      throw new CrmApiError(502, 'Danh sách căn hộ xác minh không hợp lệ. Vui lòng thử lại.');
    }
    if (method === 'GET' && /^voting-sessions(?:\?|$)/.test(path) && payload.data.some(v => !v || typeof v.title !== 'string' || v.id == null || (v.description != null && typeof v.description !== 'string') || (v.type && (!['agreement','election'].includes(v.type) || !Array.isArray(v.options) || !Array.isArray(v.units) || typeof v.is_open !== 'boolean' || (v.results && !Array.isArray(v.results.options)))))) {
      throw new CrmApiError(502, 'Dữ liệu đợt biểu quyết không hợp lệ. Vui lòng thử lại.');
    }
    return payload;
  };
}

export function apartmentRoute(id) {
  return 'minicrm/apartments/' + id;
}
export function apartmentCardsRoute(id) {
  return id == null ? 'minicrm/cards' : apartmentRoute(id) + '/cards';
}
export function cardServiceRoute(apartmentId, type, cardId) {
  if (!/^[1-9]\d*$/.test(String(apartmentId))) return 'service-requests?new=1';
  const params=new URLSearchParams({new:'1',apartment_id:String(apartmentId)});
  if (['resident','car'].includes(type)) params.set('card_type',type);
  else if (['lost','replacement'].includes(type) && /^[1-9]\d*$/.test(String(cardId))) {
    params.set('card_action',type);params.set('card_id',String(cardId));
  }
  return 'service-requests?'+params.toString();
}
export function verificationRoute(id) {
  return apartmentRoute(id) + '/verifications';
}
export function parseCrmRoute(path) {
  if (path === 'minicrm') return { section: 'apartments' };
  const verification = /^minicrm\/apartments\/([1-9][0-9]{0,18})\/verifications$/.exec(path);
  if (verification) return { section: 'verifications', id: verification[1] };
  const cardRequest = /^minicrm\/apartments\/([1-9][0-9]{0,18})\/request-card$/.exec(path);
  if (cardRequest) return { section: 'card-request', id: cardRequest[1] };
  const cards = /^minicrm\/apartments\/([1-9][0-9]{0,18})\/cards$/.exec(path);
  if (cards) return { section: 'cards', id: cards[1] };
  const apt = /^minicrm\/apartments\/([1-9][0-9]{0,18})$/.exec(path);
  if (apt) return { section: 'apartment', id: apt[1] };
  const tab = /^minicrm\/(cards|verifications|voting|members|requests)$/.exec(path);
  return tab ? { section: tab[1] } : null;
}

export function verificationApartment(apartments, id) {
  if (!Array.isArray(apartments)) return null;
  // Never silently switch to another apartment if the current one is unauthorized.
  if (id != null) return apartments.find(a => String(a.id) === String(id)) ?? null;
  return apartments.length === 1 ? apartments[0] : null;
}

export function crmApartments(profile, manageOnly = false) {
  const apartments = Array.isArray(profile?.apartments) ? profile.apartments : [];
  return manageOnly ? apartments.filter(entry => entry.can_manage_members === true) : apartments;
}

export function crmEntry(profile) {
  const apartments = crmApartments(profile);
  const canManage = crmApartments(profile, true).length > 0;
  return {
    count: apartments.length,
    canManage,
    label: apartments.length ? (canManage ? 'Quản lý căn hộ' : 'Căn hộ của tôi') : 'Liên kết căn hộ',
  };
}


// Both current phone offers and older offline phone reservations appear in invitations.
export function isPhoneInvitation(member) {
  return Boolean(member?.is_phone_invitation || member?.phone_offer || member?.phone_pending);
}

export function phoneInvitationRows(apartment) {
  return (Array.isArray(apartment?.household_members) ? apartment.household_members : [])
    .filter(member => isPhoneInvitation(member) && member.can_remove);
}

export function memberCapacitySummary(apartment) {
  const used = Math.max(0, Number(apartment.member_count) || 0);
  const capacity = Math.max(0, Number(apartment.capacity) || 0);
  const pending = Math.max(0, Number(apartment.pending_invitation_count) || 0);
  const expired = Math.max(0, Number(apartment.expired_invitation_count) || 0);
  const offline = Math.max(0, Number(apartment.offline_member_count) || 0);
  const actual = Math.max(0, used - pending - expired);
  const linked = Math.max(0, Number(apartment.linked_member_count ?? (Number(apartment.total_member_count ?? used) - pending - expired - offline)) || 0);
  return { used, capacity, pending, expired, offline, actual, linked, free: Math.max(0, capacity - used) };
}

// Slots are a view of the current roster; never invent member identifiers for hidden roles.
export function buildMemberSlots(apartment) {
  const members = Array.isArray(apartment.members) ? apartment.members : [];
  const household = Array.isArray(apartment.household_members) ? apartment.household_members : [];
  const slots = [
    ...members.map(member => ({ key:'member:'+member.id, kind:'member', role:member.role, member })),
    ...Object.entries(apartment.hidden_role_counts ?? {}).flatMap(([role,count]) =>
      Array.from({length:Math.max(0,Number(count)||0)},(_,index)=>({key:'hidden:'+role+':'+index,kind:'hidden',role}))),
    ...household.map(member => ({key:'household:'+member.id,kind:'household',role:member.invited_role??'resident',member})),
  ];
  const free = Math.max(0, Number(apartment.capacity || 0) - Number(apartment.member_count || 0));
  for (let i=0;i<free;i++) slots.push({key:'empty:'+i,kind:'empty'});
  return slots;
}


export function memberInvitationStatus(member) {
  const labels = {
    waiting_confirmation:'Chờ xác nhận',
    waiting_phone:'Chờ người nhận nhập SĐT',
    waiting_approval:'Chờ chủ hộ duyệt',
    code_pending:'Đã mời bằng mã',
    expired:'Lời mời hết hạn',
    revoked:'Lời mời đã hủy / từ chối',
    offline:'Chưa liên kết Zalo',
  };
  const status = member.invitation_status ?? (member.phone_pending ? 'waiting_phone' : 'offline');
  return {status,label:labels[status] ?? labels.offline};
}

// Legacy motorcycle records are retained for history but presented as resident cards.
export function residentCardHasMotorcycle(card) {
  return card?.type === 'motorcycle' || (card?.type === 'resident' && [true,1,'1'].includes(card.motorcycle_integrated));
}

export function cardQuotaSummary(quota) {
  if (!quota || !Number.isFinite(Number(quota.limit))) return null;
  const limit=Math.max(0,Math.trunc(Number(quota.limit)));
  const used=Math.max(0,Math.trunc(Number(quota.used)||0));
  return {limit,used,available:Math.max(0,limit-used),filled:Math.min(used,limit)};
}

export function apartmentCardGroups(cards) {
  const list = Array.isArray(cards) ? cards : [];
  return {
    resident: list.filter(c=>['resident','motorcycle'].includes(c.type)),
    car: list.filter(c=>c.type==='car'),
  };
}

// Server-scoped cards are authoritative; never display another holder's card
// for a resident even if a stale or malformed response includes one.
export function apartmentVisibleCards(apartment) {
  const cards = Array.isArray(apartment?.cards) ? apartment.cards : [];
  if (apartment?.can_manage_cards === true && ['owner','co_owner','tenant_representative'].includes(apartment?.membership?.role)) return cards;
  const own = apartment?.membership?.id;
  return own == null ? [] : cards.filter(c => c.is_own_card === true && String(c.membership_id) === String(own));
}
