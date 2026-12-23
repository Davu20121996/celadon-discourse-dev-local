# MINI CRM — API contract & task bàn giao UI (v1)

**Backend module:** `backend/app/MiniCrm/`. Không viết lại API trong UI, không tạo DB mới, không gọi Discourse/Authentik trực tiếp từ client. UI agent làm riêng giao diện Admin và Zalo Mini App, không sửa migration hoặc quyền nếu chưa thống nhất contract này.

## 1. Task UI: Ai – Làm gì – Ở đâu

| Ai | Làm gì | Màn hình/UI |
|---|---|---|
| Super Admin | Toàn bộ nghiệp vụ; cấp vai trò BQL/BQT; audit | CRM Dashboard / User / Staff / Audit |
| BQL (`bql`) | Căn hộ, liên kết vai trò, xét duyệt xác minh, cấp/khóa/thu hồi thẻ | CRM Căn hộ / User / Xác minh / Identity |
| BQT (`bqt`) | Xem User và căn hộ; quản lý nhóm; lập đợt và xác nhận đủ điều kiện | CRM User / Group / Biểu quyết |
| Chủ hộ (`owner`), Đồng sở hữu (`co_owner`), Khách thuê đại diện (`tenant_representative`) | Xem các căn hộ riêng; mời/gỡ resident; xem thẻ và yêu cầu cấp | Mini App Hồ sơ → Căn hộ của tôi → Member / Identity |
| Cư dân (`resident`) | Xem liên kết và thẻ cá nhân, yêu cầu thẻ, báo mất | Mini App Căn hộ của tôi / Thẻ của tôi |
| Visitor đã đăng nhập | Xem hồ sơ, nhận lời mời, yêu cầu xác minh | Mini App Hồ sơ / Xác minh |
| Anonymous | Chỉ nội dung công khai hiện có; không có CRM API riêng và không sinh User | Mini App/Forum công khai |

## 2. Kết nối

- Base URL: cùng backend Laravel hiện tại (không hardcode domain staging/production).
- Admin: `/api/v1/minicrm/admin`. Dùng **session cookie hiện có**, không dùng Zalo Bearer cho admin. Super Admin đăng nhập tại `/admin/login`; BQL/BQT dùng web Zalo login hiện có và phải được Super Admin cấp staff role. UI chạy same-origin, fetch `credentials: 'same-origin'`, `Accept: application/json`; các request thay đổi dữ liệu phải gửi `X-CSRF-TOKEN` lấy từ meta csrf-token Laravel render hoặc `X-XSRF-TOKEN` từ cookie XSRF-TOKEN đã decode. Không disable CSRF. Không tạo login mới.
- Mini App: `/api/v1/minicrm`, `Authorization: Bearer <Zalo SDK access token>`, `Accept: application/json`; dùng token thực tế đã lấy qua SDK hiện hành. Server xác minh token qua Zalo identityOnly, không tự xin tên/avatar/số điện thoại. Không lưu token vào URL hay console. Mỗi call xác minh token, nên tránh gọi API lặp, dùng data của /me để dựng danh sách.
- JSON body: `Content-Type: application/json`. Tất cả ID số là ID nội bộ Laravel, không phải bridge_subject hoặc Discourse id. Datetime gửi ISO-8601 có timezone (vd 2027-01-01T00:00:00+07:00); DB lưu UTC. Hiển thị theo Asia/Ho_Chi_Minh.
- Thành công detail/action: { "data": ... }; danh sách paginate: Laravel paginator top-level {data:[], current_page, last_page, per_page, total,...}. Admin list nhận page/per_page (1–100), resident list mặc định 25. Không assume một lần trả hết dữ liệu.
- Lỗi: JSON Laravel {message, errors?}. 401 đăng nhập/token hết hạn; 403 không có quyền; 404 không tìm thấy; 409 xung đột trạng thái/vượt giới hạn; 419 CSRF hết hạn; 422 validation; 429 throttle. Không tự retry thao tác ghi. Hiển thị message, field errors; không dùng role/tag frontend thay kiểm tra server.

## 3. Admin endpoints (prefix /api/v1/minicrm/admin)

| Method + path | Body hoặc query | Màn hình |
|---|---|---|
| GET /me | — | roles: super_admin/bql/bqt; điều kiện hiện menu |
| GET /dashboard | — | users, apartments, active_memberships, pending_verifications, pending_cards |
| GET /users | search (tên), role, apartment_id, group_id, page, per_page | Danh sách user, tags, apartment_count |
| GET /users/{user} | — | Chi tiết: tags, apartments[{membership,apartment,effective}], groups, staff_roles, identities, service_accounts, cards |
| PUT /users/{user}/staff | {roles:["bql","bqt"]} hoặc [] | Super Admin cấp/thu hồi vai trò |
| GET /apartments | search (mã căn), page, per_page | Danh sách căn hộ + capacity, member_count |
| POST /apartments | {code,building,floor,bedrooms:2 hoặc 3} | Tạo căn |
| GET /apartments/{apartment} | — | Chi tiết căn + members, cards, capacity, member_count |
| PUT /apartments/{apartment} | đầy đủ code,building,floor,bedrooms | Sửa căn (không giảm capacity dưới số member hiệu lực) |
| POST /apartments/{apartment}/members | {user_id,role,valid_until?} | BQL xác nhận/gán liên kết đã kiểm tra hồ sơ; tenant bắt buộc hạn tương lai |
| DELETE /apartments/{apartment}/members/{membership} | — | Thu hồi liên kết, không xóa User |
| GET /groups | page,per_page | Danh sách group |
| POST /groups | {name,slug} | Tạo group |
| PUT /groups/{group} | {name,slug} | Sửa group |
| PUT /groups/{group}/users/{user} | — | Thêm group; danh sách thành viên lấy GET /users?group_id=... |
| DELETE /groups/{group}/users/{user} | — | Gỡ group |
| GET /verifications | page,per_page | Danh sách yêu cầu xác minh |
| PATCH /verifications/{verification} | {status:"approved" hoặc "rejected",decision_note} | BQL duyệt/hủy; approve tạo/cập nhật member |
| GET /cards | apartment_id,type,status,page,per_page | Danh sách Identity, gồm yêu cầu pending |
| POST /apartments/{apartment}/cards | {membership_id,type,plate?,brand?,model?,color?,parking_position?} | BQL tạo yêu cầu/cấp thủ công (pending) |
| PATCH /cards/{card} | {status,code?,valid_until?} | BQL cấp active với code duy nhất; locked/lost/revoked/rejected |
| GET /voting-sessions | page,per_page | Đợt biểu quyết |
| POST /voting-sessions | {title,description?,opens_at,closes_at} | BQT lập đợt |
| GET /voting-sessions/{session}/eligibilities | page,per_page | Người đủ điều kiện theo membership_id |
| PUT /voting-sessions/{session}/eligibilities | {membership_id,eligible:true/false} | BQT duyệt trước khi mở đợt |
| GET /audit-logs | page,per_page | Super Admin xem log |

Admin role quyền chi tiết: BQL ghi căn hộ/thành viên/xác minh/thẻ; BQT ghi group/eligibility; cả hai xem directory User/căn hộ; super_admin có mọi quyền. Group không tự cấp quyền staff.

## 4. Mini App endpoints (prefix /api/v1/minicrm)

| Method + path | Body | Màn hình |
|---|---|---|
| GET /me | — | Hồ sơ: id,name,tags,groups,apartments[{membership,apartment,capacity,member_count,can_manage_members}] |
| GET /apartments/{apartment} | — | Chi tiết chọn căn, membership, members, cards; manager thấy toàn căn, resident chỉ bản thân |
| GET /apartments/{apartment}/invitations | page | Danh sách lời mời của căn hộ (manager), không có token hay token_hash |
| POST /apartments/{apartment}/invitations | — | Manager tạo mã mời, trả {id,token,expires_in:86400}; UI share QR/Zalo theo SDK, token chỉ trả một lần |
| DELETE /apartments/{apartment}/invitations/{invitation} | — | Manager hủy lời mời chưa dùng |
| POST /invitations/accept | {token} | Người được mời đăng nhập rồi xác nhận |
| DELETE /apartments/{apartment}/members/{membership} | — | Manager chỉ gỡ role resident |
| GET /verifications | — | Lịch sử yêu cầu của bản thân |
| POST /verifications | {apartment_code,role,valid_until?,note?} | Yêu cầu xác minh owner/co_owner/tenant_representative |
| GET /cards | — | Thẻ cá nhân tất cả căn, kể cả lịch sử |
| POST /apartments/{apartment}/cards | {membership_id,type,plate?,brand?,model?,color?,parking_position?} | Yêu cầu cấp thẻ trong căn |
| POST /cards/{card}/report-lost | — | Báo mất thẻ cá nhân active/locked |
| GET /voting-sessions | — | Đợt được BQT xác nhận đủ điều kiện, chỉ xem |

Không dùng membership_id thay apartment_id hoặc user_id. Dữ liệu user có thể xuất hiện trong nhiều căn. Khi chuyển căn, fetch lại chi tiết và action theo đúng ID. Không để manager của căn A thấy dữ liệu cá nhân ở căn B.

## 5. Data contract / UI tags

- User tags: owner (Chủ hộ, tím), co_owner (Đồng sở hữu, xanh dương), tenant_representative (Khách thuê đại diện, cam), resident (Cư dân, xanh lá), visitor (Khách vãng lai, xám). Tags tự sinh từ liên kết hiệu lực, một user có nhiều tags khác căn.
- Membership: id, apartment_id, user_id, role, status (active/revoked), valid_until nullable, created_at, updated_at. Mỗi cặp user/căn có một role hiệu lực. Nếu hạn <= thời điểm hiện tại thì không hiệu lực dù status lưu active. Admin detail có effective; không show nút quản lý nếu hết hạn.
- Apartment: id,code,building,floor,bedrooms; capacity = 7/10; member_count chỉ tính active chưa hết hạn, 1 người một lần.
- Card: id,membership_id,type,code (nullable khi pending),plate,brand,model,color,parking_position,status,issued_at,valid_until,created_at,updated_at.
- type resident=thẻ cư dân; motorcycle=thẻ xe máy; car=thẻ ô tô. Biển số bắt buộc cho hai loại xe. Trạng thái pending/active/locked/lost/revoked/rejected. Hạn thẻ hoặc hạn member đã qua: hiển thị hết hiệu lực, không coi là đang sử dụng. Lưu ý đây là hồ sơ quản lý, chưa kết nối thiết bị.
- Verification: pending/approved/rejected; note chỉ ghi thông tin kiểm tra, không upload giấy tờ nhạy cảm qua API này.
- Khi gỡ user khỏi căn, chỉ cập nhật membership và thẻ/eligibility của căn đó. Refresh danh sách và tags.
- Không hardcode giới hạn thẻ: chưa duyệt chính sách số thẻ. Không tự cấp quyền biểu quyết từ tag.
- Group custom không đồng nghĩa với role. User có thể thuộc nhiều group.

## 6. UI acceptance checklist

- [ ] CRM: Dashboard, danh sách User có filter/pagination/tag, chi tiết User → bấm căn hộ → Member → hồ sơ User (chỉ admin).
- [ ] CRM: danh sách/chi tiết căn hộ, thêm/sửa căn, gán/gỡ thành viên, số 7/10, xác minh.
- [ ] CRM: ba tab thẻ, cấp/khóa/báo mất/thu hồi, phương tiện gắn thẻ; không bật nút điều khiển thiết bị thật.
- [ ] CRM: group và staff roles, eligibility, audit theo quyền.
- [ ] Mini App: Hồ sơ → Căn hộ của tôi → từng căn hộ có vai trò khác nhau, quản lý member/identity, lời mời, xác minh, thẻ cá nhân.
- [ ] Loading/error/empty/403/409/422/419; xác nhận thao tác thu hồi, không dùng dữ liệu giả khi API lỗi.
- [ ] Không đụng luồng đăng nhập, đồng bộ avatar/số điện thoại, forum hoặc giao diện hiện tại ngoài phần tích hợp menu và màn hình CRM.

## 7. Backend setup & phạm vi

Migrations cũ đã được đọc: dùng users, external_identities, service_account_links, backend_admins; không sửa migration cũ. Module có migration riêng đã đăng ký bằng provider, chạy bình thường `php artisan migrate` trong backend sau khi backup và thử staging; không migrate:fresh trên DB thật. `php artisan route:list --path=minicrm` kiểm tra route. API sử dụng DB connection mặc định. Không tạo user giả khi chưa có danh tính thật; User đã đăng ký Zalo có thể được BQL tìm và liên kết.

**Chưa làm / cần quyết định thêm (không xây UI giả hoạt động):**
- Đồng bộ Group Discourse/Authentik: nhóm CRM hiện là dữ liệu riêng cùng DB; cần chốt mapping nhóm, nguồn quyền đang cấp thủ công và chính sách thu hồi, API key có quyền phù hợp; không tự gỡ quyền forum hiện hữu.
- Chưa có upload hồ sơ sở hữu/hợp đồng, nhập hàng loạt căn hộ, lưu trữ phương tiện độc lập; bản này có metadata xác minh, thông tin phương tiện theo thẻ.
- Chỉ lập đợt và xác nhận eligibility, chưa có bỏ phiếu/kết quả/quy tắc số phiếu mỗi căn.
- Chưa tích hợp phần cứng, hạn mức thẻ, thẻ dùng chung nhiều căn hộ; trạng thái CRM không phải trạng thái khóa vật lý.
- Một role hiệu lực mỗi User/căn hộ; nhiều role ở nhiều căn. Nếu cần đồng thời nhiều role trong một căn, cần mở rộng contract.
- Hết hạn được kiểm tra khi truy vấn/quyền; chưa có scheduled worker để ghi trạng thái hết hạn/phát đồng bộ ngoài hệ thống.

Card list/detail (các danh sách thẻ lồng trong User/Apartment và GET /cards): bổ sung apartment_id, apartment_code, user_id, membership_status, membership_valid_until, effective_status (expired khi thẻ active nhưng đã hết hiệu lực). BQT chỉ xem directory, không đọc danh sách thẻ trong chi tiết User/căn hộ.

## API/UI update (22/12/2026)
- GET /apartments/{apartment}/invitations: manager only, Laravel paginator 25; id, apartment_id, inviter_id, inviter_name, accepted_by, recipient_name, expires_at, revoked_at, created_at, updated_at, status (pending/accepted/expired/revoked). Không cung cấp token hoặc token_hash; hủy bằng DELETE hiện có.
- GET /cards (admin/resident) và cards trong chi tiết User/Căn hộ trả user_name. Admin filter status=active/expired theo hiệu lực thực tế.
- GET /verifications (admin/resident) trả user_name và apartment_code.
- GET /voting-sessions/{session}/eligibilities trả user_id, user_name, apartment_id, apartment_code, role cùng membership_id; phân trang.
- Admin UI: /admin/minicrm; resident shell: /minicrm. Host SDK thực tế vẫn cần token provider trước khi nạp resident.js.
- Admin GET /apartments/options và GET /groups/options trả danh sách compact {data: [{id,code}]} hoặc {data: [{id,slug,name}]}; chỉ Staff có quyền xem. UI dùng cho dropdown, không lấy nhiều trang dữ liệu chi tiết.

### Chủ hộ chính và tình trạng cư trú

- Migration `2026_12_22_000007_add_owner_residency.php`: thêm boolean `minicrm_memberships.is_residing`, mặc định true cho dữ liệu cũ. Căn Active phải có đúng một `owner` hiệu lực, không thời hạn; căn Inactive có thể chưa có chủ hộ. Căn Active cũ không đạt điều kiện được chuyển Inactive, ghi audit, không xóa thành viên, thẻ hoặc phiếu. Không tự gán chủ hộ.
- BQL/Super Admin: POST `/apartments/{id}/members`, PATCH `/apartments/{id}/members/{membership}`, PATCH `/verifications/{id}` (duyệt owner) nhận thêm `is_residing` boolean. Chỉ áp dụng cho owner; role khác luôn tính vào sức chứa nếu hiệu lực. Bỏ qua field khi cập nhật owner đang hiệu lực sẽ giữ giá trị cũ. Owner mới mặc định true.
- Admin GET chi tiết căn trả `owner_count`, `owner_ready`; `member_count` là sức chứa đang sử dụng (liên kết cư trú hiệu lực + hồ sơ không Zalo), không phải số mục trong danh sách. Danh sách vẫn trả chủ hộ không ở và trường `is_residing`. Cư dân xem danh sách và tình trạng cư trú tại căn đã liên kết.
- Chủ hộ không ở vẫn quản lý thành viên và bỏ phiếu như trước; không tính suất 7/10. Tích lại khi căn đã đầy bị từ chối. Không gỡ hoặc đổi vai trò chủ hộ của căn Active; Super Admin chuyển Inactive, BQL sửa/chuyển chủ hộ, sau đó Super Admin kích hoạt lại. Lỗi: `apartment_owner_required` (409), `apartment_owner_exists` (409), `owner_no_expiry` (422).

- API danh sách/chi tiết căn hộ Admin và resident `/me`, `/apartments/{id}` bổ sung `total_member_count` (tổng liên kết hiệu lực gồm chủ hộ không cư trú), `total_member_capacity` (7/10 + 1 khi có chủ hộ chính không ở) và `non_resident_owner_count`. `member_count`/`capacity` vẫn là số người đang ở/giới hạn cư trú 7/10 để kiểm tra thêm người và mời thành viên. Ví dụ 2PN: 8/8 thành viên liên kết, 7/7 người đang ở. 3PN tương ứng 11/11 và 10/10. Không tăng giới hạn người thực tế cư trú.

### Chủ hộ thêm hồ sơ chưa có Zalo và liên kết tài khoản

- Resident API POST `/apartments/{apartment}/household-members` nhận `{name,relationship}`; DELETE `/apartments/{apartment}/household-members/{household}` nhận `{reason?}` để trả căn, ghi lịch sử. Chỉ manager còn hiệu lực tại căn Active (owner/co_owner/tenant_representative), hệ thống Active. Quan hệ do manager khai báo, BQL vẫn sửa/đối soát trên Admin. Hồ sơ mới tính suất cư trú, không có tài khoản Zalo/phiếu.
- POST `/apartments/{apartment}/invitations` body `{household_member_id}` tạo mã một lần 64 ký tự, 24 giờ, cho đúng hồ sơ chưa liên kết. Không có ID thì giữ luồng mời người mới có Zalo. Mã liên kết được tạo ngay cả khi căn đủ sức chứa, mã trước đó của cùng hồ sơ bị thu hồi. GET invitations trả thêm `household_member_id`, `household_name`; không trả token/hash.
- Người nhận xác thực Zalo rồi POST `/invitations/accept` `{token}` như cũ. Trong transaction giữ lock căn, hồ sơ cũ chuyển `linked` (giữ tên, quan hệ, dấu vết), liên kết `resident` mới giữ quan hệ/ngày bắt đầu cư trú, lưu `linked_membership_id`; không tạo thêm suất sức chứa. Không được nhận nếu đã có liên kết hiệu lực, mã đã dùng/hủy/hết hạn, hoặc hồ sơ đã trả căn. Checkout hồ sơ hủy mã còn hiệu lực.
- Migration `2026_12_22_000008_link_household_zalo.php` bổ sung FK nullable, không xóa dữ liệu cũ; cần chạy trước khi dùng API mới.

### Đổi chủ hộ chính khi căn Active
- BQL/Super Admin PATCH `/apartments/{apartment}/members/{membership}` khi đổi `owner` sang vai trò khác: gửi `replacement_owner_user_id` (tài khoản khác, có thể đã hoặc chưa liên kết căn) và `replacement_owner_is_residing` boolean cùng role, relationship, valid_until. Khách thuê đại diện vẫn bắt buộc có hạn tương lai.
- Backend lock căn, cập nhật vai trò cũ và chủ hộ mới trong cùng transaction, kiểm tra cuối cùng đúng một owner hiệu lực không thời hạn và sức chứa không vượt 7/10; rollback cả hai nếu lỗi, giữ căn Active. Chủ hộ mới mang quan hệ self. Ghi audit `apartment.owner_transferred`. Không có replacement thì giữ quy tắc cũ: từ chối đổi chủ hộ tại căn Active.
- Popup Sửa liên kết hiển thị danh sách thành viên khác và tìm tài khoản mới, checkbox chủ hộ mới đang ở. Không tự chuyển Inactive. Việc trả căn chủ hộ vẫn theo luồng Inactive trước đó.

### Quyền quản lý thành viên và audit phân loại
- `MEMBER_MANAGERS` gồm `owner`, `co_owner`, `tenant_representative` (cập nhật 23/12/2026, xem quy tắc mới cuối tài liệu): thêm hồ sơ, tạo/nhận/hủy mã mời, liên kết Zalo, trả căn thành viên. Backend kiểm tra người mời còn quyền lúc nhận mã. BQL/Super Admin giữ quyền quản trị. `MANAGERS` cũ vẫn áp dụng quyền biểu quyết theo căn, xác minh và thẻ cho khách thuê đại diện; API trả thêm `can_manage_cards` độc lập với `can_manage_members`.
- Audit giữ bảng hiện tại, JSON context ghi snapshot tên/ID actor, vai trò, user/căn, before/after (role, status, quan hệ, cư trú, thời hạn), cả hai bên chuyển chủ hộ, xác minh, liên kết/checkout, staff và group. Mã mời không ghi token/hash. Log nhận mã ghi cả inviter_id/name/role. Các thao tác thay đổi ghi trong cùng transaction.
- Super Admin GET `/audit-logs?category=classification&user_id=...&apartment_id=...&actor=...` (mọi filter tùy chọn), UI Nhật ký hoạt động và nút Lịch sử phân loại ở Chi tiết user/căn. Log cũ giữ nguyên, không suy diễn before/after hay tên actor cũ. Không có API sửa/xóa log. Tag tự hết hiệu lực theo thời hạn không phải thao tác do người dùng thực hiện.

### Gắn thẻ cư dân/xe với thành viên
- Mini App yêu cầu chọn người được cấp thẻ (thẻ cư dân, xe máy, ô tô). API POST `/apartments/{apartment}/cards` Admin/resident nhận đúng một `membership_id` hoặc `household_member_id`, không được gửi cả hai. Chỉ liên kết đang hiệu lực thuộc đúng căn; cư dân thường chỉ yêu cầu cho bản thân, người có quyền quản lý thẻ và BQL được chọn cả hồ sơ chưa có Zalo.
- Migration `2026_12_23_000009_card_household_member.php` cho phép membership_id nullable, thêm FK household_member_id; giữ nguyên dữ liệu thẻ cũ. API list/card view trả `user_name`, `apartment_id`, `household_member_id` để hiển thị. Thẻ chưa Zalo giữ nguyên mã/thông tin xe khi liên kết hồ sơ sang tài khoản Zalo, chuyển FK sang membership trong transaction. Trả căn hồ sơ chưa Zalo lưu snapshot thẻ/xe rồi xóa thẻ vận hành, không mất lịch sử.
- Admin Thẻ & phương tiện có ô tìm theo tên thành viên, mã thẻ, biển số (`GET /admin/cards?search=...`), kết hợp bộ lọc căn hộ/loại/trạng thái. Audit log ghi đối tượng nhận thẻ và trạng thái cấp.


## 23/12/2026 — Thành viên / mời bằng SĐT (thay thế các giới hạn quyền cũ)

- Home: shortcut **Thành viên** thay Thông báo ở hàng menu chính nếu GET /me trả system_active và ít nhất 1 căn can_manage_members. Tab Thông báo dưới vẫn giữ. Hồ sơ cũng có nút Thành viên. Route `minicrm/members`, chọn căn hộ, xem số slot trống.
- Ba vai trò owner, co_owner, tenant_representative còn hiệu lực tại căn Active đều có thể thêm **resident**. Không được tự cấp role quản lý. Chủ hộ/đồng sở hữu gỡ cư dân; khách thuê chỉ gỡ hồ sơ/liên kết do mình thêm (`added_by`), dữ liệu cũ NULL không tự cấp quyền. API trả `can_remove` từng dòng; dùng cho trả căn/liên kết mã. Khách thuê chỉ thấy số lượng owner/co_owner (`hidden_role_counts`), không nhận tên/ID/thẻ của các vai trò này. `member_count` là số đang ở; `total_member_count` gồm chủ hộ không ở. Số slot trống = capacity - member_count.
- POST /api/v1/minicrm/apartments/{id}/phone-invitations: {phone, relationship}. Chuẩn hóa số di động VN 0/+84, tra HMAC của Zalo đã xác minh trong scope hiện tại, rate limit 10/phút; không trả token/ID người nhận. Chỉ tạo lời mời pending 24h, không tự liên kết. Nếu không tìm thấy duy nhất một tài khoản thì tạo hồ sơ chưa liên kết Zalo (name, relationship), sau đó liên kết bằng mã hiện hữu. Không lưu số điện thoại thô, không gửi SMS.
- GET /api/v1/minicrm/invitations/incoming: lời mời dành riêng cho tài khoản Zalo đã đăng nhập, gồm id, apartment_id, apartment_code, expires_at, relationship. POST /api/v1/minicrm/invitations/{id}/accept: body rỗng; chỉ người nhận được xác nhận. Kiểm tra lại activation, hiệu lực người mời, sức chứa, chống trùng. Lời mời pending không giữ chỗ; hồ sơ chưa Zalo tính slot ngay.
- Giữ API mã mời, hồ sơ trẻ em/người thân, trả căn và thẻ. Audit invitation.created/accepted/revoked, household.saved/linked/checked_out, membership.checked_out giữ actor/căn hộ/người nhận và trạng thái, không ghi phone/token. Admin Nhật ký hiển thị lời mời như các thao tác phân loại khác. Migration 000010 thêm added_by và target_user_id/relationship, không cập nhật dữ liệu cũ, cần chạy migrate ở môi trường được phép trước khi dùng bản UI mới. Không deploy.

- Bổ sung khóa role cho mọi API thêm/nhận lời mời cư dân: không cần truyền role (mặc định resident), nếu truyền chỉ chấp nhận resident; mọi role khác trả HTTP 422 `member_role_not_allowed`. Quan hệ khách thuê không phải vai trò khách thuê đại diện. Việc cấp vai trò quản lý vẫn thông qua BQL/Admin xác minh.


### Cập nhật nhập lại số điện thoại
- POST /api/v1/minicrm/apartments/{id}/phone-invitations yêu cầu `name`, `phone`, `phone_confirmation`, `relationship`. Hai số phải giống hệt nhau (10 chữ số với 0 hoặc 11 chữ số với 84, không dấu +, không chữ, không khoảng trắng). Không kiểm tra đầu số nhà mạng hay yêu cầu số có Zalo. Không gọi API Zalo để xác minh.
- Tra cứu nội bộ chỉ dùng để gửi lời mời nếu có duy nhất tài khoản đã xác minh, trả status pending. Nếu không khớp hoặc khớp nhiều tài khoản, lưu hồ sơ chưa có Zalo, trả status offline và tính slot ngay. Hồ sơ offline lưu HMAC số chuẩn 84 để ngăn trùng, không lưu số thô hay trả hash qua API/audit. Trùng hồ sơ thì trả phone_profile_exists; có thể liên kết bằng mã hiện có. Hash được xóa khi trả căn/liên kết. Không dùng hash này để xác thực người dùng; đổi APP_KEY có thể làm lookup của hồ sơ cũ không còn khớp.
- Migration 000011 thêm cột nullable phone_lookup_hash, giữ dữ liệu cũ. Chạy migration trước khi cập nhật UI/API lên môi trường được phép.


### 23/12/2026 — Người nhận tự xác minh SĐT (thay thế luồng tự gửi lời mời Zalo trước đó)
1. Chủ hộ/đồng sở hữu/khách thuê đại diện: POST `apartments/{id}/phone-invitations` với name, phone, phone_confirmation, relationship. Luôn tạo hồ sơ chờ xác minh, giữ slot ngay (status offline), không tìm hoặc gửi lời mời đến tài khoản Zalo khi thêm. API căn hộ trả phone_pending cho hồ sơ có SĐT chờ xác minh, không trả hash.
2. Người nhận vào Mini App → Cá nhân → Liên kết căn hộ → Nhận lời mời bằng số điện thoại. POST `invitations/phone-lookup` {phone} trả danh sách căn hộ chưa liên kết chỉ khi số đã được xác minh và thuộc đúng tài khoản Zalo hiện tại; nếu chưa thì HTTP 403 phone_verification_required. UI có nút xin quyền xác minh số Zalo dùng phone-only API hiện hữu, không đồng bộ diễn đàn.
3. Người nhận chọn căn và POST `invitations/phone-claim` {phone,household_member_id}. Backend xác minh lại, kiểm tra quyền người mời và Active, dùng chung transaction chuyển hồ sơ thành membership resident, chuyển thẻ, giữ tổng slot, thu hồi mã liên kết cũ, audit người mời/người nhận. Một người có thể xác minh từng căn riêng. Sau khi nhận, hash hồ sơ được xóa. Không dùng SĐT công khai như mật khẩu; nếu số không thuộc Zalo người nhận thì dùng mã liên kết hiện hữu. Không gửi SMS.
4. Lời mời trực tiếp đã phát hành trước đây (target_user_id) vẫn có thể xác nhận từ danh sách cũ. Mã 64 ký tự hiện hữu vẫn hỗ trợ. Không cần thêm migration mới ngoài 000011 ở bản trước, chưa deploy.

- Cập nhật 23/12/2026: bỏ ô nhập lại SĐT trên Mini App. API thêm thành viên chỉ cần name, phone, relationship; phone_confirmation không bắt buộc (nếu client cũ truyền thì vẫn kiểm tra trùng). Giữ nguyên định dạng 0/84, tối đa 11 chữ số và quy trình người nhận xác minh SĐT.


### 23/12/2026 — Chờ chủ hộ duyệt yêu cầu SĐT (thay thế xác minh Zalo bắt buộc)
- UI nhận lời mời chỉ có SĐT và nút Gửi yêu cầu tham gia; ẩn nút xác minh SĐT Zalo. Khách vẫn phải đăng nhập Mini App bằng Zalo nhưng không cần chia sẻ SĐT.
- POST `/api/v1/minicrm/invitations/phone-request` {phone} (HTTP 202 {id,status:pending}); chỉ chọn hồ sơ chờ liên kết duy nhất tương ứng với hash của số đã nhập, không trả căn hộ hay tên hồ sơ trước khi chủ hộ duyệt. Chặn sai SĐT, trùng nhiều căn hoặc yêu cầu của tài khoản khác đang chờ. Cùng tài khoản gửi lại là idempotent. Hạn yêu cầu 24h; từ chối/hết hạn cho phép gửi lại. Mỗi hồ sơ chỉ được nhận một lần. Không cho thêm SĐT đang giữ slot ở căn khác; nếu dữ liệu cũ trùng nhiều căn, sử dụng mã liên kết riêng. Người có nhiều căn hộ vẫn có thể được cấp liên kết hợp lệ bằng mã.
- GET `/api/v1/minicrm/invitations/my-phone-requests` trả lịch sử trạng thái của chính tài khoản (pending/accepted/revoked/expired). Bấm Làm mới để tải trạng thái và căn hộ.
- GET `/api/v1/minicrm/apartments/{id}/phone-requests` chỉ Chủ hộ đang hiệu lực (role owner) xem. POST cùng route thêm /{invitation} với {decision:approve|reject} chỉ Chủ hộ của đúng căn mới được quyết định. Duyệt tạo membership resident đúng hồ sơ, chuyển thẻ, không thêm slot mới; từ chối giải phóng yêu cầu chờ nhưng giữ hồ sơ/slot. Đồng sở hữu/khách thuê đại diện được thêm hồ sơ như cũ, không duyệt thay chủ hộ.
- Migration 000012 thêm requires_owner_approval cho invitations, mặc định false để giữ lời mời cũ. Endpoint phone-claim cũ nay cũng chỉ gửi yêu cầu chờ duyệt; incoming/accept cũ không đọc/nhận yêu cầu cần chủ hộ duyệt. Mã liên kết 64 ký tự vẫn được hỗ trợ.
- Audit phone_request.created/approved/rejected/denied ghi actor, target user, hồ sơ và căn hộ khi xác định được; không ghi số điện thoại/hashes. Khóa căn hộ, kiểm tra lại hồ sơ và request trong transaction để chặn nhận/duyệt trùng.
- Không deploy; cần chạy migration trước khi cập nhật API/UI môi trường testing/staging.

- UI Thành viên: thay dropdown chọn căn bằng các tab tag mã căn hộ (hiện số căn quản lý). Lưới duy nhất gồm hồ sơ liên kết, hồ sơ chưa Zalo/chờ SĐT, vị trí ẩn thông tin của owner/co_owner với khách thuê, và slot trống. Chỉ slot trống mở form thêm; slot có người mở chi tiết trong lưới, thẻ và thao tác theo can_remove/can_manage_cards. Không thêm API hoặc thay đổi dữ liệu; slot là biểu diễn hiện tại, không cấp số slot cố định trong database. Sức chứa vẫn dựa trên capacity - member_count; chủ hộ không ở tạo thêm một vị trí hiển thị.

### 23/12/2026 — Quản lý căn hộ theo ba tab
- Mini App > Thành viên giữ các tag mã căn hộ phía trên, thêm ba tab Thành viên / Thẻ cư dân / Ô xe ô tô. Thẻ cư dân gồm hai nhóm riêng thẻ cư dân và thẻ xe máy. Ô xe ô tô lấy thẻ type=car và parking_position hiện hữu, chưa có danh mục ô đỗ hoặc tự động phân ô.
- GET apartments/{id} bổ sung household_members[].invitation_status: offline, waiting_phone, waiting_approval, code_pending, expired, revoked. Trạng thái lời mời chi tiết chỉ trả cho người có quyền quản lý hồ sơ, không trả số điện thoại, hash hay mã mời. Khi được duyệt, hồ sơ trở thành membership và slot hiển thị Đã liên kết.
- GET apartments/{id}/phone-requests bổ sung household_member_id để chủ hộ duyệt/từ chối đúng slot. Slot trống thêm hồ sơ cư dân; slot có người mở chi tiết; mã mời cũ không gắn hồ sơ vẫn ở lịch sử. Tất cả thao tác giữ nguyên kiểm tra quyền, Active và audit hiện tại.
- Các tab thẻ dùng GET apartments/{id} và POST apartments/{id}/cards với membership_id hoặc household_member_id của đúng căn, type theo tab, không tự cấp thẻ. Báo mất dùng API hiện có. Không cần migration mới, không deploy.
- Admin MiniCRM > Căn hộ > Chi tiết > Lịch sử căn hộ: Super Admin xem tab Nhật ký hoạt động mặc định, lọc cố định apartment_id qua GET admin/audit-logs, lọc thêm loại nhật ký/người thao tác/ID người dùng và phân trang; tab Lịch sử trả căn giữ dữ liệu thẻ, xe và người thực hiện. BQL chỉ thấy lịch sử trả căn như quyền hiện tại. Trang Audit Log tổng giữ nguyên. Các bản ghi báo mất thẻ mới thêm apartment_id, người liên quan và trạng thái trước/sau; nhật ký cũ không có liên kết căn hộ rõ ràng vẫn ở Audit Log tổng. Không cần migration, không deploy.
- Sửa bộ lọc Audit Log trên PostgreSQL: minicrm_audit_logs.context là TEXT chứa JSON, nên ép kiểu JSONB khi lấy apartment_id, user_id, actor_name; so sánh ID JSON dạng chuỗi và dùng tham số truy vấn. Không thay đổi schema, dữ liệu hoặc API; SQLite giữ truy vấn hiện hữu.