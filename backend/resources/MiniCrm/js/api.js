// Mini CRM UI — API clients (UI_HANDOFF.md §2).
//
// Admin:  same-origin session cookie + CSRF header (meta csrf-token, fallback
//         X-XSRF-TOKEN cookie). No Zalo Bearer for admin.
// Resident: Authorization: Bearer <Zalo SDK access token> supplied by the host
//         via getToken(). The token is kept in memory only — never in the URL,
//         localStorage or console.

export class ApiError extends Error {
  constructor(status, message, errors = null) {
    super(message);
    this.status = status;
    this.errors = errors; // Laravel validation errors: {field: [messages]}
  }

  fieldErrors() {
    return this.errors && typeof this.errors === 'object' ? this.errors : {};
  }
}

const ERROR_MESSAGES = {
  401: 'Phiên đăng nhập đã hết hạn hoặc chưa đăng nhập. Vui lòng đăng nhập lại.',
  403: 'Bạn không có quyền thực hiện thao tác này.',
  404: 'Không tìm thấy dữ liệu.',
  409: 'Thao tác xung đột với trạng thái hiện tại hoặc đã vượt giới hạn.',
  419: 'Phiên làm việc (CSRF) đã hết hạn. Vui lòng tải lại trang rồi thử lại.',
  422: 'Dữ liệu nhập chưa hợp lệ.',
  429: 'Bạn thao tác quá nhanh. Vui lòng chờ một lát rồi thử lại.',
};

// Server abort() codes with user-facing Vietnamese text (see Crm service).
const CODE_MESSAGES = {
  ticket_trash_pending: 'Ticket đang đồng bộ hoặc chưa xác minh được trạng thái GLPI. Vui lòng đối chiếu trước khi xóa.',
  ticket_trash_business_pending: 'Hồ sơ nghiệp vụ đang xử lý. Hoàn tất hoặc từ chối trước khi xóa ticket.',
  ticket_trash_glpi_failed: 'Chưa xác nhận đưa ticket vào thùng rác GLPI. MiniCRM giữ nguyên ticket để kiểm tra lại.',
  apartment_archived: 'Căn dev đã xóa mềm. Khôi phục trước khi thay đổi thông tin.',
  apartment_bedrooms_already_verified: 'Số phòng ngủ đã được admin khác xác nhận. Làm mới dữ liệu căn hộ trước khi thay đổi.',
  apartment_not_dev: 'Chỉ được xóa mềm các căn dev đã xác định; không xóa căn thật.',
  glpi_clone_archived: 'Căn dev đã xóa mềm. Khôi phục trong danh sách căn dev đã xóa trước khi clone lại.',
  glpi_department_write_disabled: 'Chưa bật quyền ghi Department. Hãy đối chiếu mã trước và cấu hình GLPI.',
  glpi_department_demo_active: 'Đang ở chế độ Demo. Tắt Demo sau khi cấu hình GLPI thật.',
  glpi_department_busy: 'Department đang được đồng bộ. Vui lòng thử lại sau.',
  glpi_department_not_matched: 'Chưa khớp duy nhất Department của căn hộ. Không thêm user.',
  glpi_clone_not_found: 'Không tìm thấy duy nhất căn hộ GLPI trong entity được cấu hình. Thử nhập Asset ID.',
  glpi_clone_missing_data: 'GLPI chưa có mã hoặc ID căn hợp lệ. Vui lòng kiểm tra dữ liệu nguồn; căn thật thiếu tháp, tầng hoặc số PN vẫn được clone với dữ liệu mặc định.',
  glpi_clone_duplicate: 'Căn hộ hoặc Asset đã tồn tại trong MiniCRM. Không ghi đè hoặc tạo trùng.',
  glpi_clone_busy: 'Đang clone căn hộ khác. Vui lòng thử lại.',
  glpi_asset_unavailable: 'Không đọc được quan hệ Asset từ GLPI. Kiểm tra kết nối và quyền API.',
  glpi_asset_not_matched: 'Chưa xác minh được Asset căn hộ hoặc cấu hình loại Asset. Không nhập ô xe.',
  glpi_asset_capacity_conflict: 'Hạn mức mới thấp hơn số cư dân hoặc thẻ hiện tại. Cần xử lý trước khi áp dụng số PN.',
  helpdesk_category_asset_mismatch: 'Vui lòng chọn tài sản đúng loại danh mục ticket.',
  helpdesk_category_duplicate: 'Danh mục này đã tồn tại. Bạn có thể sửa hoặc bật lại danh mục trong danh sách.',
  helpdesk_category_name_required: 'Vui lòng nhập tên danh mục.',
  helpdesk_category_busy: 'Đang có thao tác tạo danh mục. Vui lòng chờ.',
  helpdesk_category_glpi_invalid: 'ID danh mục GLPI không thuộc đúng loại ticket hoặc entity được cấu hình.',
  helpdesk_category_glpi_unavailable: 'Không tạo hoặc đọc được danh mục GLPI. Kiểm tra kết nối, ID và quyền API GLPI.',
  helpdesk_category_create_uncertain: 'Chưa xác nhận được kết quả tạo GLPI. Kiểm tra danh mục trong GLPI trước khi thử lại; nếu đã có, nhập ID để liên kết.',
  card_quota_reached: 'Căn hộ đã đủ số lượng thẻ cư dân/xe máy.',
  parking_space_required: 'Cần chọn ô xe thuộc căn hộ.',
  parking_card_quota_reached: 'Ô xe đã đủ 2 thẻ ô tô.',
  parking_space_in_use: 'Cần thu hồi các thẻ đang sử dụng trước khi đổi ô xe.',
  motorcycle_details_required: 'Nhập loại xe và biển số xe máy.',
  face_changed: 'Ảnh đã thay đổi, hãy làm mới để duyệt đúng ảnh.',

  verification_expiry_required: 'BQL cần chọn hạn đại diện theo hợp đồng trước khi duyệt.',
  glpi_workflow_disabled: 'GLPI chưa bật. Hãy cấu hình MINICRM_GLPI_ENABLED=true.',
  glpi_ticket_not_ready: 'Chưa tạo được ticket/approval GLPI. Kiểm tra kết nối và quyền ghi API rồi thử lại.',
  glpi_sync_review: 'GLPI đang xử lý hoặc cần đối chiếu ticket đã tạo. Không tạo trùng; kiểm tra trạng thái đồng bộ.',
  glpi_approval_pending: 'Cần tạo ticket và approval GLPI trước khi duyệt.',
  glpi_decision_failed: 'GLPI chưa xác nhận quyết định. Kiểm tra quyền phê duyệt của User Token hoặc quyết định đã có trên GLPI.',
  verification_not_pending: 'Yêu cầu đã được xử lý.',
  card_not_pending: 'Yêu cầu thẻ không còn chờ xử lý hoặc trạng thái không phù hợp.',
  minicrm_inactive: 'Mini CRM đang Inactive. Vui lòng liên hệ Ban Quản lý.',
  apartment_inactive: 'Căn hộ đang Inactive, chưa có quyền quản lý.',
  apartment_owner_required: 'Căn hộ chưa có chủ hộ chính hợp lệ. Super Admin có thể chọn BQT quản lý tạm hoặc Shophouse nếu chưa có chủ hộ. Khi chuyển chủ hộ hiện tại, hãy chọn chủ hộ mới hoặc chuyển Inactive trước.',
  owner_transfer_invalid: 'Chọn người khác làm chủ hộ chính. Chỉ áp dụng khi đổi vai trò chủ hộ hiện tại.',
  apartment_owner_exists: 'Căn hộ đã có chủ hộ chính. Hãy chọn vai trò đồng sở hữu hoặc đổi chủ hộ khi căn Inactive.',
  owner_no_expiry: 'Chủ hộ chính không có hạn liên kết.',
  co_owner_slot_full: 'Căn hộ đã đủ 1 slot đồng sở hữu (kể cả lời mời đang chờ).',
  tenant_representative_slot_full: 'Căn hộ đã đủ 1 slot người thuê ủy quyền (kể cả lời mời đang chờ).',
  apartment_capacity_reached: 'Căn hộ đã đủ số thành viên tối đa (2 phòng ngủ: 7 người, 3 phòng ngủ: 10 người).',
  verification_pending: 'Bạn đã có một yêu cầu xác minh đang chờ xử lý cho căn hộ này.',
  verification_expired: 'Yêu cầu xác minh đã hết hạn, không thể duyệt.',
  invitation_unavailable: 'Lời mời đã hết hạn, đã bị hủy hoặc đã được sử dụng.',
  invalid_phone: 'Nhập đúng số điện thoại dạng 0xxxxxxxxx hoặc 84xxxxxxxxx.',
  phone_profile_exists: 'Số điện thoại đã có lời mời còn hiệu lực trong căn hộ này.',
  already_member: 'Bạn đã là thành viên của căn hộ này.',
  card_code_required: 'Cấp thẻ ở trạng thái kích hoạt cần mã thẻ.',
  card_code_immutable: 'Mã thẻ đã cấp không thể thay đổi.',
  card_expired: 'Thẻ đã hết hạn. Hãy gia hạn (valid_until) khi kích hoạt lại.',
  replace_lost_card: 'Thẻ đã báo mất không thể kích hoạt lại — hãy cấp thẻ mới.',
  card_replacement_invalid: 'Chỉ được cấp lại thẻ đã báo mất và đúng loại thẻ.',
  card_replacement_exists: 'Thẻ đã có yêu cầu cấp lại hoặc đã được cấp lại.',
  voting_already_open: 'Đợt biểu quyết đã mở, không thể thay đổi danh sách đủ điều kiện.',
  membership_expires_before_close: 'Liên kết thành viên hết hạn trước hoặc đúng lúc đợt biểu quyết đóng. Hãy kiểm tra thời hạn hợp đồng với BQL.',
  voting_eligibility_automatic: 'Tư cách biểu quyết được tính tự động từ liên kết căn hộ đang hiệu lực.',
  voting_not_open: 'Đợt biểu quyết chưa mở hoặc đã đóng.',
  voting_already_cast: 'Phiếu đã được gửi. Hãy làm mới danh sách.',
  voting_has_ballots: 'Đợt đã có phiếu, không thể xóa.',
  voting_not_closed: 'Cần đóng đợt trước khi công bố.',
  voting_option_invalid: 'Phương án không hợp lệ.',
  already_checked_out: 'Thành viên đã trả căn hộ.',
  membership_revoked: 'Liên kết đã thu hồi, không thể sửa. Hãy tạo liên kết mới theo hồ sơ xác minh.',
};

function csrfHeaders() {
  const meta = document.querySelector('meta[name="csrf-token"]');
  if (meta?.content) return { 'X-CSRF-TOKEN': meta.content };
  const cookie = document.cookie.split(';').map((s) => s.trim()).find((s) => s.startsWith('XSRF-TOKEN='));
  if (cookie) {
    try { return { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) }; } catch { return {}; }
  }
  return {};
}

async function request(base, { method = 'GET', path, query, body, token, signal } = {}) {
  const url = new URL(`${base.replace(/\/$/, '')}/${path.replace(/^\//, '')}`, window.location.origin);
  if (query) {
    for (const [key, value] of Object.entries(query)) {
      if (value !== undefined && value !== null && value !== '') url.searchParams.set(key, String(value));
    }
  }

  const headers = { Accept: 'application/json' };
  const isWrite = !['GET', 'HEAD'].includes(method.toUpperCase());
  if (token) headers.Authorization = `Bearer ${token}`;
  if (isWrite && !token) {
    Object.assign(headers, csrfHeaders());
  }
  const multipart = typeof FormData !== 'undefined' && body instanceof FormData;
  if (body !== undefined && !multipart) headers['Content-Type'] = 'application/json';

  let response;
  try {
    response = await fetch(url, {
      method,
      headers,
      body: body !== undefined ? (multipart ? body : JSON.stringify(body)) : undefined,
      credentials: token ? 'omit' : 'same-origin',
      cache: 'no-store',
      redirect: 'error',
      signal,
    });
  } catch (error) {
    if (error?.name === 'AbortError') throw error;
    throw new ApiError(0, 'Không kết nối được tới máy chủ. Vui lòng kiểm tra mạng rồi thử lại.');
  }

  const payload = await response.json().catch(() => null);
  if (!response.ok) {
    const serverMessage = typeof payload?.message === 'string' ? payload.message : '';
    const trashFailure=serverMessage.startsWith('ticket_trash_glpi_failed: ');
    const message = trashFailure?CODE_MESSAGES.ticket_trash_glpi_failed+' '+serverMessage.slice('ticket_trash_glpi_failed: '.length):CODE_MESSAGES[serverMessage] ?? (ERROR_MESSAGES[response.status]
      ? (response.status === 422 && serverMessage ? serverMessage : ERROR_MESSAGES[response.status])
      : serverMessage || 'Đã xảy ra lỗi. Vui lòng thử lại.');
    const error=new ApiError(response.status, message, payload?.errors ?? null);error.code=trashFailure?'ticket_trash_glpi_failed':serverMessage;throw error;
  }
  if (payload === null) throw new ApiError(502, 'API không trả về JSON hợp lệ.');
  return payload;
}

/** Admin client: base /api/v1/minicrm/admin, session cookie + CSRF. */
export function adminClient() {
  const base = '/api/v1/minicrm/admin';
  return {
    get: (path, query, signal) => request(base, { path, query, signal }),
    post: (path, body, signal) => request(base, { method: 'POST', path, body: body ?? {}, signal }),
    put: (path, body, signal) => request(base, { method: 'PUT', path, body: body ?? {}, signal }),
    patch: (path, body, signal) => request(base, { method: 'PATCH', path, body: body ?? {}, signal }),
    delete: (path, signal, body) => request(base, { method: 'DELETE', path, signal, body }),
  };
}

/** Resident client: base /api/v1/minicrm, Bearer token from the host (Zalo SDK). */
export function residentClient(getToken) {
  const base = '/api/v1/minicrm';
  const call = async (method, path, body, query, signal) => {
    const token = await getToken();
    if (!token) throw new ApiError(401, ERROR_MESSAGES[401]);
    return request(base, { method, path, body, query, token, signal });
  };
  return {
    get: (path, query, signal) => call('GET', path, undefined, query, signal),
    post: (path, body, signal) => call('POST', path, body ?? {}, undefined, signal),
    delete: (path, signal) => call('DELETE', path, undefined, undefined, signal),
  };
}

/** Unwrap a detail/action response: {data: ...}. */
export function dataOf(payload) {
  return payload?.data ?? payload;
}

/** Unwrap a Laravel paginator payload. */
export function pageOf(payload) {
  return {
    items: Array.isArray(payload?.data) ? payload.data : [],
    currentPage: payload?.current_page ?? 1,
    lastPage: payload?.last_page ?? 1,
    perPage: payload?.per_page ?? 25,
    total: payload?.total ?? (payload?.data?.length ?? 0),
  };
}
