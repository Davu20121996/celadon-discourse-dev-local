# MINI CRM — API contract & task bàn giao UI (v1)

**Backend module:** `backend/app/MiniCrm/`. Không viết lại API trong UI, không tạo DB mới, không gọi Discourse/Authentik trực tiếp từ client. UI agent làm riêng giao diện Admin và Zalo Mini App, không sửa migration hoặc quyền nếu chưa thống nhất contract này.

## 1. Task UI: Ai – Làm gì – Ở đâu

| Ai | Làm gì | Màn hình/UI |
|---|---|---|
| Super Admin | Toàn bộ nghiệp vụ; cấp vai trò BQL/BQT; audit | CRM Dashboard / User / Staff / Audit |
| BQL (`bql`) | Căn hộ, liên kết vai trò, xét duyệt xác minh, cấp/khóa/thu hồi thẻ | CRM Căn hộ / User / Xác minh / Identity |
| BQT (`bqt`) | Xem User và căn hộ; quản lý nhóm; lập/đóng đợt, xem danh sách tự động | CRM User / Group / Biểu quyết |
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
| GET /users | search (tên), role, apartment_id, group_id, page, per_page | Chỉ user nội bộ liên kết với Discourse Active, tags, apartment_count, avatar_url (nullable) |
| GET /users/{user} | — | Chi tiết: avatar_url, tags, apartments[{membership,apartment,effective}], groups, staff_roles, identities, service_accounts, cards |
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
| PATCH /verifications/{verification} | {status:"approved" hoặc "rejected",decision_note} | BQL duyệt/hủy; quyết định GLPI độc lập với liên kết thành viên |
| POST /verifications/{verification}/link | {} | BQL thử hoàn tất liên kết đã duyệt nhưng bị chặn, không duyệt GLPI lại |
| GET /cards | apartment_id,type,status,page,per_page | Danh sách Identity, gồm yêu cầu pending |
| POST /apartments/{apartment}/cards | {membership_id,type,plate?,brand?,model?,color?,parking_position?} | BQL tạo yêu cầu/cấp thủ công (pending) |
| PATCH /cards/{card} | {status,code?,valid_until?} | BQL cấp active với code duy nhất; locked/lost/revoked/rejected |
| GET /voting-sessions | page,per_page | Đợt biểu quyết |
| POST /voting-sessions | {title,description?,type,vote_unit?,options?} | BQT tạo và mở ngay: agreement hoặc election; user hoặc apartment |
| PATCH /voting-sessions/{session}/close | {} | BQT đóng đợt, lưu giờ đóng |
| DELETE /voting-sessions/{session} | - | BQT/Super Admin xóa đợt chưa có phiếu; đợt đã có phiếu trả 409 voting_has_ballots |
| GET /voting-sessions/{session}/results | - | BQT xem tiến độ; kết quả từng phương án chỉ sau khi đóng |
| PATCH /voting-sessions/{session}/publish | {} | BQT công bố kết quả sau khi đóng |
| GET /voting-sessions/{session}/eligibilities | page,per_page | Danh sách tự động theo user_id, user_name, apartment_count |
| PUT /voting-sessions/{session}/eligibilities | — | API cũ trả 409 voting_eligibility_automatic; không thêm tay |
| GET /audit-logs | page,per_page | Super Admin xem log |

Admin role quyền chi tiết: BQL ghi căn hộ/thành viên/xác minh/thẻ; BQT ghi group/đợt biểu quyết; cả hai xem directory User/căn hộ; super_admin có mọi quyền. Group không tự cấp quyền staff.

Danh sách User và số lượng user trên Dashboard đối chiếu ID từ `/admin/users/list/active.json` của Discourse (cache 30 giây) với `service_account_links` cùng instance; hỗ trợ liên kết cũ qua `discourse_user_contacts` nếu không xung đột. Không tải danh sách All, không gộp theo tên và không xóa user hoặc lịch sử. Nếu API Discourse lỗi, trả lỗi thay vì hiển thị toàn bộ user. `avatar_url` chỉ lấy từ ảnh Zalo hợp lệ đã lưu, có thể null; UI hiện chữ viết tắt khi không có ảnh hoặc ảnh hết hạn. Chi tiết user theo ID vẫn truy cập được theo quyền cũ để đối soát lịch sử.

## 4. Mini App endpoints (prefix /api/v1/minicrm)

| Method + path | Body | Màn hình |
|---|---|---|
| GET /me | — | Hồ sơ: id,name,tags,groups,apartments[{membership,apartment,capacity,member_count,can_manage_members}] |

Mini App: avatar và Căn hộ của tôi hiển thị toàn bộ `apartments` từ `/me`, không giới hạn hai căn, kèm vai trò tại từng căn. Mục Thành viên chỉ hiển thị các căn có `can_manage_members === true`. Không cấp thêm quyền từ UI; API vẫn kiểm tra quyền và hiệu lực từng căn.
| GET /apartments/{apartment} | - | Chi tiết chọn căn, membership, members (mọi thành viên đang hiệu lực trong cùng căn), cards (manager thấy toàn căn, resident chỉ thẻ bản thân) |
| GET /apartments/{apartment}/invitations | page | Danh sách lời mời của căn hộ (manager), không có token hay token_hash |
| POST /apartments/{apartment}/invitations | — | Manager tạo mã mời, trả {id,token,expires_in:86400}; UI share QR/Zalo theo SDK, token chỉ trả một lần |
| DELETE /apartments/{apartment}/invitations/{invitation} | — | Manager hủy lời mời chưa dùng |
| POST /invitations/accept | {token} | Người được mời đăng nhập rồi xác nhận |
| DELETE /apartments/{apartment}/members/{membership} | — | Manager chỉ gỡ role resident |
| GET /verifications | — | Lịch sử yêu cầu của bản thân |
| GET /verification-apartments | — | Chỉ căn Active được cấp cho tài khoản hiện tại; trả `id`, `code`, `verification_state` |
| POST /verifications | {apartment_id,role,valid_until?,note?} | Yêu cầu xác minh owner/co_owner/tenant_representative; kiểm tra quyền chọn căn ở backend |
| GET /cards | — | Thẻ cá nhân tất cả căn, kể cả lịch sử |
| POST /apartments/{apartment}/cards | {membership_id,type,plate?,brand?,model?,color?,parking_position?} | Yêu cầu cấp thẻ trong căn |
| POST /cards/{card}/report-lost | — | Báo mất thẻ cá nhân active/locked |
| GET /voting-sessions | page | Đợt biểu quyết đủ điều kiện, options, units, is_open và results nếu đã công bố |
| POST /voting-sessions/{session}/ballots | {option_id,apartment_id?} | Gửi phiếu duy nhất, không sửa; apartment_id bắt buộc nếu vote_unit=apartment |

Không dùng membership_id thay apartment_id hoặc user_id. Dữ liệu user có thể xuất hiện trong nhiều căn. Khi chuyển căn, fetch lại chi tiết và action theo đúng ID. Không để manager của căn A thấy dữ liệu cá nhân ở căn B.

Danh sách `members` của cư dân thường gồm `id`, `user_id`, `name`, `role` của mọi thành viên đang hiệu lực; liên kết bản thân và danh sách của manager vẫn có đầy đủ trường membership. `member_count` bằng số dòng `members`. Quyền mời/gỡ thành viên và yêu cầu thẻ cho người khác chỉ dành cho manager; cư dân thường chỉ yêu cầu thẻ cho membership của mình. Hệ thống và căn hộ vẫn phải Active, tài khoản ngoài căn không được truy cập.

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
- Chưa hỗ trợ tải ảnh ứng viên; đã hỗ trợ tên, mô tả và bỏ phiếu kín theo tài khoản hoặc căn hộ.
- Chưa tích hợp phần cứng, hạn mức thẻ, thẻ dùng chung nhiều căn hộ; trạng thái CRM không phải trạng thái khóa vật lý.
- Một role hiệu lực mỗi User/căn hộ; nhiều role ở nhiều căn. Nếu cần đồng thời nhiều role trong một căn, cần mở rộng contract.
- Hết hạn được kiểm tra khi truy vấn/quyền; chưa có scheduled worker để ghi trạng thái hết hạn/phát đồng bộ ngoài hệ thống.

Card list/detail (các danh sách thẻ lồng trong User/Apartment và GET /cards): bổ sung apartment_id, apartment_code, user_id, membership_status, membership_valid_until, effective_status (expired khi thẻ active nhưng đã hết hiệu lực). BQT chỉ xem directory, không đọc danh sách thẻ trong chi tiết User/căn hộ.

## API/UI update (22/12/2026)
- GET /apartments/{apartment}/invitations: manager only, Laravel paginator 25; id, apartment_id, inviter_id, inviter_name, accepted_by, recipient_name, expires_at, revoked_at, created_at, updated_at, status (pending/accepted/expired/revoked). Không cung cấp token hoặc token_hash; hủy bằng DELETE hiện có.
- GET /cards (admin/resident) và cards trong chi tiết User/Căn hộ trả user_name. Admin filter status=active/expired theo hiệu lực thực tế.
- GET /verifications (admin/resident) trả user_name và apartment_code.
- GET /voting-sessions/{session}/eligibilities trả danh sách tự động user_id, user_name, apartment_count; phân trang và mỗi người một dòng.
- Admin UI: /admin/minicrm; resident shell: /minicrm. Host SDK thực tế vẫn cần token provider trước khi nạp resident.js.
- Admin GET /apartments/options và GET /groups/options trả danh sách compact {data: [{id,code}]} hoặc {data: [{id,slug,name}]}; chỉ Staff có quyền xem. UI dùng cho dropdown, không lấy nhiều trang dữ liệu chi tiết.

Native Zalo Mini App integration: `mini-app/src/minicrm/` reuses this contract.
The profile entry is derived from GET /me and each apartment's server-provided
can_manage_members. Token is obtained by existing Zalo SDK session helper.

## 8. Activation / chế độ demo (22/12/2026)

- Migration `2026_12_22_000002_add_minicrm_activation.php`: thêm `minicrm_settings` (singleton id=1), `minicrm_apartments.is_active` và `minicrm_memberships.starts_at`. Mặc định hệ thống/căn cũ/căn mới đều Inactive. Giữ nguyên hồ sơ cũ; ngày bắt đầu của liên kết cũ lấy từ `created_at`.
- `GET /admin/me` trả `data.system_active` (boolean). `PATCH /admin/settings/activation` với `{ "is_active": true/false }` trả `data.system_active`. `PATCH /admin/apartments/{id}/activation` cùng body trả thông tin căn hộ có `data.is_active`. Các path trên tương đối với `/api/v1/minicrm`; chỉ Super Admin được sửa trạng thái, middleware session/CSRF và audit log như trước.
- Hai điều kiện bắt buộc để quyền cư dân có hiệu lực: hệ thống Active **và** căn hộ Active, bên cạnh vai trò, thời hạn và quyền nghiệp vụ hiện hành. Khi tắt, admin vẫn quản lý hồ sơ demo; không xóa liên kết/thẻ/eligibility. Khi bật lại, hồ sơ còn hợp lệ có thể có hiệu lực trong MiniCRM — phải đối soát nội dung trước khi bật. Chưa tích hợp cấp quyền/thu hồi quyền ngoài MiniCRM (Discourse/Authentik/thiết bị).
- Admin danh sách/chi tiết căn hộ có `is_active`; chi tiết liên kết có `record_active` (hồ sơ còn hiệu lực theo ngày) và `effective` (quyền thực tế sau hai công tắc). Dashboard có `effective_memberships` bên cạnh `active_memberships`. Thẻ có `effective_status` (`inactive` nếu trạng thái hồ sơ active nhưng chưa được phép vận hành), `effective_active`; lọc admin `status=inactive` để kiểm tra hồ sơ demo. Không hiểu `status=active` lưu trong hồ sơ là đã được cấp quyền thật.
- Resident `GET /me` luôn báo `system_active` sau xác minh Zalo. Nếu false: tags visitor, không trả căn hộ/nhóm; các endpoint khác trả 403 `minicrm_inactive`. Khi hệ thống Active, chỉ trả liên kết thuộc căn hộ Active; truy cập/thao tác căn Inactive bị từ chối `apartment_inactive`. Danh sách thẻ, xác minh, biểu quyết lọc căn được phép. Mini App không tự bypass khi lỗi API; không hiển thị màn hình nghiệp vụ khi hệ thống Inactive.
- Admin vẫn đọc danh sách người dùng Active trên Discourse để đối chiếu ID; đây là truy vấn chỉ đọc, không cấp nhóm hoặc đồng bộ quyền. Các chức năng CRM không ghi vào Discourse.
- `POST /admin/apartments/{id}/members`: `starts_at` tùy chọn ISO 8601 (mặc định thời điểm hiện tại khi tạo/tái liên kết, giữ ngày cũ nếu chỉ cập nhật liên kết còn hiệu lực mà không gửi ngày). `valid_until` để trống mặc định, bắt buộc khi role `tenant_representative`; cho phép hạn đã qua để nhập hồ sơ thuê trước đây, miễn là sau ngày bắt đầu. Liên kết hết hạn không chiếm sức chứa và không cấp quyền thực tế. `PATCH /admin/cards/{id}`: `issued_at` mặc định thời điểm cấp đầu tiên, không sửa ngày cấp gốc khi khóa/mở lại. DB UTC, hiển thị giờ Việt Nam (Asia/Ho_Chi_Minh). Không cấp ngày tương lai cho `starts_at` hoặc `issued_at`.
- Quy trình demo: giữ toàn hệ thống Inactive → BQL nhập căn hộ và hồ sơ, BQT thiết lập nhóm → kiểm tra dữ liệu → Super Admin bật từng căn và toàn hệ thống khi được phép mở cho cư dân. Không chạy migrate:fresh hoặc deploy production trong quy trình kiểm thử.

### Kiểm tra lỗi Mini App / Biểu quyết

- Mini App lấy danh sách đủ điều kiện từ `GET /voting-sessions?page=1` và gửi phiếu qua POST ballots. API 200 với `data: []` là trạng thái chưa có đợt đủ điều kiện, không phải lỗi.
- Quy trình mới: BQT nhập tiêu đề/mô tả, loại và đơn vị tính phiếu, tạo là mở ngay; `closes_at=null` cho đến khi BQT đóng. Migration `2026_12_22_000003_allow_open_ended_voting.php` đổi `closes_at` thành nullable, giữ mốc thời gian cũ. API cũ có thể gửi lịch tương lai tương thích; UI mới không có trường ngày. Khi đóng, lưu giờ hiện tại và không còn trả đợt cho cư dân.
- Tư cách tự động theo `system_active`, căn hộ `is_active` và membership đang hiệu lực ở thời điểm truy vấn, áp dụng cả chủ hộ, đồng sở hữu, khách thuê đại diện và cư dân. Một tài khoản nhiều căn chỉ đếm một lần, không thêm thủ công, không buộc hạn liên kết kéo dài đến khi đóng. Hết hạn/thu hồi/tắt căn thì quyền xem tự mất. Bảng voting_eligibilities cũ được giữ cho đối soát, không dùng cấp quyền; thao tác xóa đợt vẫn xóa các dòng cũ của đợt đó. Đợt cũ còn mở áp dụng quy tắc tự động mới; các đợt thông tin cũ đã đóng chỉ có trong admin; đợt bỏ phiếu mới vẫn hiển thị trạng thái đóng và kết quả sau khi công bố.
- Sửa liên kết trực tiếp tại User/căn hộ: BQL/Super Admin gọi `PATCH /admin/apartments/{apartment}/members/{membership}` với `{role, starts_at?, valid_until}`. `valid_until` có thể null trừ khách thuê đại diện. ID phải thuộc đúng căn, không chỉnh liên kết revoked; giữ ID và lịch sử, chỉ cập nhật theo hồ sơ đã xác minh. API dùng transaction và kiểm tra capacity như khi thêm liên kết.
- Xóa đợt chưa có phiếu từ Admin: DELETE /admin/voting-sessions/{id}. Đợt đã có phiếu bị khóa xóa (409 voting_has_ballots); giữ user, căn hộ, audit và các đợt khác.
- Khi kiểm tra trên Zalo testing, đóng bảng console Eruda để thấy nội dung màn hình. Nếu màn hình lỗi, vào Network xem request `me` và `voting-sessions` (URL, HTTP status và message; che Bearer token). `403` do Inactive là hành vi dự kiến. Lỗi WebSocket từ analytics và DOMException trong script Eruda bên ngoài không tự chứng minh API CRM lỗi.
- Client xử lý response list sai định dạng bằng thông báo thử lại, không render payload lỗi; vòng đời visibility chỉ tải lại khi trạng thái hiển thị thay đổi để hạn chế request bị hủy khi chuyển nền.

### Bỏ phiếu và công bố kết quả

- Migration `2026_12_22_000004_add_voting_ballots.php` giữ nguyên các đợt cũ (`type=null`, chỉ thông tin), thêm `type`, `vote_unit`, `published_at`, `eligible_at_close` và ba bảng options, participations, ballots. Rollback bị chặn nếu đã có phiếu.
- `agreement` tự sinh hai phương án Đồng ý, Không đồng ý; `election` yêu cầu `options:[{label,description?},...]` từ 2 đến 50 ứng viên khác tên. Tạo là mở ngay; phương án cố định sau khi tạo. Client cũ không gửi type vẫn tạo đợt thông tin.
- `vote_unit=user`: mỗi tài khoản có ít nhất một membership hiệu lực ở căn Active được một phiếu. `vote_unit=apartment`: chỉ owner/co_owner/tenant_representative hiệu lực tại căn được gửi, ai gửi trước thì căn đã bỏ phiếu. Một người đại diện nhiều căn có thể gửi một phiếu cho từng căn. Không được cấp quyền khi MiniCRM Inactive.
- `units:[{id,code,has_voted}]` là các đơn vị hiện tại tài khoản có thể đại diện; `code=null` nếu theo user. `options:[{id,label,description}]`; `is_open` do server xác định. `results` chỉ xuất hiện sau công bố, gồm `eligible_count,voted_count,remaining_count,options:[{id,label,description,votes}]`.
- BQT theo dõi số đã gửi, chưa gửi khi mở; kết quả từng phương án được xem sau khi đóng. Chốt mẫu số tại thời điểm đóng: số đơn vị đã bỏ phiếu hợp lệ cộng số đơn vị hiện còn đủ điều kiện nhưng chưa gửi. Phiếu đã gửi hợp lệ không bị mất khi liên kết hết hạn/tắt sau đó. Cư dân không đủ quyền hiện tại không được xem đợt/kết quả.
- Participation không lưu lựa chọn; ballot không lưu voter ID, không lưu timestamp hoặc audit lựa chọn. UUID ngẫu nhiên, một transaction và unique(session_id,voter_id) chống gửi trùng. Đây là bảo mật cấp ứng dụng, không phải giao thức bỏ phiếu ẩn danh mật mã chống người có toàn quyền DB/log giao dịch.

### Hồ sơ hộ gia đình và biểu quyết qua Zalo (cập nhật)

- Migration `2026_12_22_000005_add_household_members.php`: thêm `relationship` nullable vào membership; tạo `minicrm_household_members` riêng cho người chưa có tài khoản (name, relationship, apartment_id, status). Không tạo user/identity giả, không cấp quyền đăng nhập, phiếu, hay thẻ thông qua hồ sơ này.
- Quan hệ với chủ hộ: `self` chính chủ hộ, `parent` ba/mẹ, `child` con, `spouse` vợ/chồng, `tenant` khách thuê, `other` khác. Vai trò và quan hệ là hai thuộc tính độc lập. UI BQL yêu cầu chọn quan hệ khi thêm/sửa liên kết hoặc duyệt xác minh; API cũ thiếu relationship vẫn giữ nguyên dữ liệu tương thích. Mã mời Zalo giữ nguyên; người nhận có thể được BQL xác nhận quan hệ trong chi tiết căn hộ sau khi nhận mã.
- Admin BQL/Super Admin: POST `/apartments/{apartment}/household-members` body `{name,relationship}`; PATCH `/apartments/{apartment}/household-members/{household}` cùng body; DELETE cùng path để thu hồi hồ sơ, giữ lịch sử. Không cấp quyền chỉnh sửa cho cư dân. Id hồ sơ offline không phải membership_id. Khi người này có Zalo về sau, BQL cần gỡ hồ sơ offline trước khi liên kết tài khoản để không đếm trùng; chưa có thao tác gộp tự động.
- `GET /apartments/{apartment}` trả thêm `household_members`; admin thấy lịch sử, resident chỉ thấy hồ sơ hiệu lực trong căn mình. `member_count` bao gồm liên kết đang hiệu lực và hồ sơ offline active. Mọi thao tác thêm thành viên, nhận/tạo mã mời và giảm số phòng đều áp dụng tổng sức chứa 7/10.
- Quy tắc mới thay thế điều kiện vote_unit=user cũ: tất cả tài khoản đã xác thực Zalo trong Mini App, kể cả khách vãng lai; vẫn bắt buộc MiniCRM Active. Danh sách mẫu số từ external_identities provider=zalo và app_scope Mini App, distinct user_id. Đợt theo căn hộ và đợt thông tin cũ giữ nguyên quy tắc quyền căn hộ; hồ sơ không có Zalo không được bỏ phiếu. Phiếu cũ và mẫu số đã chốt khi đóng không thay đổi.

### Trả căn / lịch sử cư trú

- Migration `2026_12_22_000006_add_checkout_history.php` thêm bảng `minicrm_checkout_history`: căn hộ (mã snapshot), người ở, vai trò, quan hệ, ngày bắt đầu, hạn liên kết, ngày trả, người thao tác, lý do, JSON snapshot thẻ/xe. Dữ liệu revoked cũ được sao chép vào lịch sử với `legacy=true`, thời điểm dựa trên `updated_at` (không khẳng định ngày trả chính xác). Không tự xóa bản ghi thẻ legacy trong migration; chúng không còn ở danh sách vận hành của membership revoked.
- `DELETE /admin/apartments/{apartment}/members/{membership}` và `DELETE /admin/apartments/{apartment}/household-members/{household}` nhận body tùy chọn `{reason}`; trả `data:{id,status:"revoked",history_id}`. Resident manager vẫn chỉ trả căn cho role resident trong căn của mình qua DELETE resident cũ. Admin cần BQL/Super Admin.
- Trong cùng transaction, lock căn, chụp snapshot, đánh dấu membership/household revoked (ẩn khỏi danh sách hiện tại), xóa tất cả thẻ, mã mời đã/còn hiệu lực do người đó tạo/nhận và yêu cầu xác minh của đúng cặp user+căn hộ. Không xóa tài khoản Zalo, nhóm toàn hệ thống, dữ liệu căn khác, audit, voting ballots/participations hoặc legacy eligibility. Trả căn lặp lại bị từ chối; re-entry tạo kỳ cư trú mới, không khôi phục thẻ cũ. Các phiếu theo tài khoản Zalo vẫn theo quy định công khai trước đó; quyền bỏ phiếu theo căn đã rời mất hiệu lực, phiếu đã gửi giữ nguyên.
- GET `/admin/apartments/{apartment}/checkout-history?page=1&per_page=20&search=...` và `/admin/users/{user}/checkout-history` phân trang, tìm theo tên, mã căn hoặc thông tin xe trong snapshot. BQL/Super Admin xem; BQT/cư dân không được truy cập dữ liệu lịch sử xe/thẻ. UI Admin hiển thị trong chi tiết căn hộ và người dùng. Không có API xóa lịch sử; rollback migration bị chặn nếu có dữ liệu.
- Chỉ xóa bản ghi CRM vận hành, chưa có tích hợp phần cứng/thu hồi thẻ vật lý hoặc đồng bộ Discourse. Không dùng lịch sử để cấp quyền thực tế.

### Chủ hộ chính và tình trạng cư trú

- Migration `2026_12_22_000007_add_owner_residency.php`: thêm boolean `minicrm_memberships.is_residing`, mặc định true cho dữ liệu cũ. Quy tắc ban đầu: căn Active có đúng một `owner` hiệu lực, không thời hạn; căn Inactive có thể chưa có chủ hộ. Căn Active cũ không đạt điều kiện được chuyển Inactive, ghi audit, không xóa thành viên, thẻ hoặc phiếu. Không tự gán chủ hộ.
- Migration `2026_12_29_000028_apartment_management_flags.php`: thêm `bqt_managed` và `is_shophouse`, mặc định false. Super Admin có thể PATCH `/apartments/{id}/management` với cả hai boolean để cho phép kích hoạt căn chưa có chủ hộ (không có membership owner nào). Hai tag độc lập, không thêm user, thẻ, suất cư trú, quyền bỏ phiếu hay quyền GLPI. Không tự kích hoạt khi tick; dùng endpoint activation hoặc duyệt xác minh theo quyền hiện hành. Nếu căn Active chưa có chủ hộ thì phải chuyển Inactive trước khi bỏ lựa chọn cuối. Khi gán chủ hộ hợp lệ, `bqt_managed` tự tắt và có audit; `is_shophouse` tiếp tục giữ nguyên. Điều kiện chuyển chủ hộ thật không bị nới lỏng. Admin chi tiết trả `management_ready` riêng với `owner_ready`.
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
- Cấp lại thẻ mất: POST `apartments/{id}/cards` thêm `replaces_card_id` của thẻ mất thuộc đúng người được cấp. Phải giữ loại thẻ (thẻ xe máy cũ chuyển thành thẻ cư dân tích hợp); không tạo yêu cầu cấp lại thứ hai khi đã chờ hoặc đã cấp, nhưng có thể gửi lại sau khi bị từ chối. Card API trả `replacement_state` cho thẻ cũ; UI hiển thị Chờ cấp lại/Đã cấp lại độc lập với trạng thái hiệu lực của cả hai thẻ. Ticket GLPI lưu ID thẻ cũ, không sao chép mã thẻ vật lý hay FaceID. Không tự suy đoán liên kết giữa thẻ cũ và thẻ cấp trước khi có trường này. Cần chạy migration mới.
- Admin MiniCRM > Căn hộ > Chi tiết > Lịch sử căn hộ: Super Admin xem tab Nhật ký hoạt động mặc định, lọc cố định apartment_id qua GET admin/audit-logs, lọc thêm loại nhật ký/người thao tác/ID người dùng và phân trang; tab Lịch sử trả căn giữ dữ liệu thẻ, xe và người thực hiện. BQL chỉ thấy lịch sử trả căn như quyền hiện tại. Trang Audit Log tổng giữ nguyên. Các bản ghi báo mất thẻ mới thêm apartment_id, người liên quan và trạng thái trước/sau; nhật ký cũ không có liên kết căn hộ rõ ràng vẫn ở Audit Log tổng. Không cần migration, không deploy.
- Sửa bộ lọc Audit Log trên PostgreSQL: minicrm_audit_logs.context là TEXT chứa JSON, nên ép kiểu JSONB khi lấy apartment_id, user_id, actor_name; so sánh ID JSON dạng chuỗi và dùng tham số truy vấn. Không thay đổi schema, dữ liệu hoặc API; SQLite giữ truy vấn hiện hữu.
## 2026-12-23 – Phone-only invitation and GLPI request workflow

- Resident Mini App member slot: POST apartments/{id}/phone-invitations with phone (10 digits beginning 0 or 11 beginning 84) and optional message (max 1000). New phone-only requests reserve one slot, return pending, expire after 7 days; UI distinguishes pending vs residing. Old clients sending name and relationship remain compatible when GLPI integration is disabled. Offline profiles (children, etc.) remain available separately.
- GET invitations/incoming returns normal code invitations plus verified-phone offers with offer_id, message, apartment_code, expires_at, glpi_pending. Only authenticated Zalo identity with an unambiguous verified phone receives offers. POST phone-offers/{offer_id}/decision with accept/reject; accept consumes the slot, reject releases it. No automatic cross-apartment access or promotion. For unverified numbers, the existing phone-request flow requires the primary owner to approve once. No external Zalo/SMS push is implemented.
- GET admin/apartments/{id}/service-requests is scoped to BQL/super admin. Apartment History now includes GLPI request IDs, approval IDs and sync status. Existing audit/checkout histories and ballots are retained.
- GLPI integration is opt-in using MINICRM_GLPI_ENABLED=true, MINICRM_GLPI_APPROVER_ID=0 (discover the authenticated GLPI API user; or enter that same user ID), MINICRM_GLPI_ENTITY_ID=<entity ID>. The existing GLPI_* credentials remain environment-owned. Use a limited service account that can create/update Request tickets and create/read/update TicketValidation (including approval rights) in the selected entity. GLPI 11+/12 target fields itemtype_target/items_id_target are used. Verify the installed version/API profile in staging.
- New ordinary member invitations wait until a GLPI ticket exists before granting membership. The authorized manager and verified recipient are the decision actors, recorded in the GLPI ticket rather than impersonating a GLPI approver. Unverified recipient claims still require primary owner confirmation. Normal member removal is authorized by the manager and sent to GLPI as an already-decided request; checkout history remains the source of past occupancy/cards. Formal GLPI TicketValidation is used for role verification: BQL approves/rejects directly in MiniCRM Admin. Backend checks the actual GLPI API session user matches the approval target, writes TicketValidation status with the MiniCRM actor/note, and re-reads the status before committing membership. Opposite existing decisions cannot be overwritten. If the remote write succeeded but the local response/transaction failed, retry the same decision to apply it. Direct staff-admin actions are recorded as completed requests when operational. No additional BQL approval is required for routine invitations.
- Migration 000013 adds optional offer metadata and minicrm_service_requests (request correlation and retry state, not a second audit UI). When integration is enabled, covered new events are routed to GLPI; historical and security audit logs remain. Inactive MiniCRM/apartments still do not grant resident access.
- Run php artisan migrate in the target environment and ensure the existing scheduler is running. php artisan minicrm:sync-glpi synchronizes queued requests, backfills pending verification/phone offers, and releases expired reservations. Remote POST uncertainty is never blindly retried; inspect GLPI by exact [MiniCRM reference] ticket name, then php artisan minicrm:reconcile-glpi <reference> --ticket=<id> [--approval=<id>] (or --retry only after manually confirming no remote record exists). Do not run reconciliation concurrently with an active sync.
- No production deployment or real GLPI writes were performed from local development. Integration tests use mocked HTTP; actual API permissions and approval compatibility must be tested on staging before enabling.


### Mini App manager request visibility
GET apartments/{apartment}/service-requests exposes paginated workflow metadata for active owner/co_owner/tenant_representative only. Owners and co-owners see requests in their own apartment; tenant representatives see only requests submitted using their own account. No internal GLPI content or credentials are returned. The Members screen has a fourth Requests tab and pending invitation slots show GLPI correlation/sync state within the existing management permissions.


Admin verification page: POST admin/verifications/{id}/glpi-ticket creates/retries the single associated ticket and approval (same reference; no duplicate), and scheduler still auto-creates. When enabled Approve/Reject require an existing approval ID. Token must be from a GLPI account permitted to create Request tickets, create approvals and answer assigned approvals. With MINICRM_GLPI_APPROVER_ID=0, backend discovers GLPI API session user via getFullSession; if explicitly configured, it must match that account for direct approval. No actual staging write was performed locally.


### Tenant representative verification (updated)
Resident verification POST accepts apartment_id (legacy account-scoped apartment_code), role, optional note; the Mini App does not send valid_until. Server saves created_at automatically and includes requested_at in the GLPI request details. Once the local transaction commits, the server immediately attempts to create the request Ticket and Approval when GLPI is enabled; the response includes glpi_ticket_id, glpi_approval_id and glpi_sync_status. On GLPI failure the saved verification remains pending; the scheduler and safe manual reconciliation remain available, without replaying uncertain POSTs. The Admin decision dialog sends only status and decision_note. Legacy clients may still pass optional relationship, is_residing and future valid_until. A representative with no recorded expiry is linked with no expiry; a previously recorded expiry is preserved and an expired verification cannot be approved. Relationship and owner residency can still be managed in the apartment member form. Existing approved records are unchanged, and activation occurs on approval. See Verification apartment selection below: the server returns 403 for codes outside the account-scoped list and checks scope again before creating a request. No fuzzy cross-apartment linking.

### 24/12/2026 — Independent approval and membership linking (supersedes the preceding approval/activation rule)

- Apply migration `2026_12_24_000015_verification_link_status` before serving the new code. Existing approved rows backfill as historically linked, rejected as not_required; no membership is changed.
- `status` is the verification/GLPI decision. `link_status` is pending, linked, blocked or not_required. When the apartment is operational, an approved request with a business conflict (current primary owner change, another primary owner, capacity, or expired link) still approves GLPI once and returns HTTP 200 with `status=approved`, `link_status=blocked`, and a sanitized `link_error`. No membership changes are committed in this case. An expired link cannot be activated. Inactive system/apartment guards and BQL authorization remain in force.
- Admin displays both states, provides the apartment detail link and `POST /verifications/{id}/link` to retry only membership linking. If BQL already completed the desired role using apartment management, the retry confirms the actual active membership without overwriting its dates or relations. Repeated retry after success is a no-op; no second GLPI approval or Ticket is created. While blocked, the same user cannot submit another verification for that apartment.
- Approval is confirmed in GLPI immediately; the scheduled Ticket content sync records link status/reason and does not mark the Ticket solved until the link is completed. Mini App shows approval plus a waiting-for-link message. Only the existing role is effective while blocked.

### GLPI synchronization diagnostics
- Run the new migration before this code. Admin-only service-request and verification APIs expose sanitized `sync_error` / `glpi_sync_error`, never tokens or raw upstream response bodies.
- Explicit GLPI create rejection becomes `failed_create_ticket` / `failed_create_approval`. BQL may click retry on the verification screen after correcting the API configuration; other request types can be requeued with the reconcile command.
- For `uncertain_create_ticket`, the verification action searches GLPI for the exact title and configured entity, and attaches a single confirmed existing Ticket without another Ticket POST. Empty/ambiguous results remain uncertain; inspect GLPI manually before using the reconcile command. Uncertain Approval still requires manual reconciliation. No previously uncertain row is automatically reset.

### Staging API token rotation (GLPI 12)

- Set `GLPI_USER_TOKEN` in the staging backend Environment, retain the existing `GLPI_APP_TOKEN`, and set `MINICRM_GLPI_ENABLED=true`, `MINICRM_GLPI_APPROVER_ID=11` (staging account `minicrm-staging-api`), `MINICRM_GLPI_ENTITY_ID=0`. These IDs are staging-specific, not application defaults. Do not put real tokens into source code, UI, or Git.
- Recreate the staging backend container and any separate worker/scheduler containers with the new environment. Run `php artisan config:clear` and `php artisan minicrm:check-glpi` inside the backend. The check verifies REST authentication, actual user ID and Ticket read, without creating records. It does not prove remote create/approval permission.
- Sync verifies the actual user ID before any write, explicitly makes that API user the requester of new Tickets (for own-ticket read permission), and targets the same account for approvals. A mismatched token leaves requests unchanged and records a sanitized diagnostic; correct the environment before retrying. Existing remote Ticket/Approval records are never reassigned automatically. If they belong to the previous account, a GLPI administrator must review them before reconciliation.

### Zalo WebView request cancellation

- MiniCRM keeps cancellation and the existing UI deadlines (15 seconds for reads, 20 seconds for actions), but does not forward its lifecycle AbortSignal to native `fetch`. Switching tabs, hiding the app or leaving a page stops waiting and discards late results rather than provoking a native `DOMException: Fetch is aborted` in Zalo's debug console. A cancelled token lookup cannot dispatch a new request; a stale response cannot update UI or invalidate the current token.
- An already dispatched request may still complete on the server. Never automatically resend add/remove/approval/vote actions after missing a response; refresh the resource to determine the outcome. Backend permission checks, GLPI synchronization and endpoints are unchanged. Actual SDK/network failures still surface as errors with retry guidance.
- Verify on the Zalo testing build by switching member/apartment tabs rapidly, backgrounding and resuming, and checking the Network tab. Frontend unit tests cover logical cancellation, stale responses and mutation errors; native WebView behavior requires a device test.

### Verification apartment selection (replaces free-text code lookup)

- `GET /verification-apartments` requires an authenticated Zalo account and an Active MiniCRM. It returns only `data: [{id,code,verification_state}]` for Active apartments where the current account has an effective membership (including BQL-assigned membership), an unexpired direct invitation from the primary owner explicitly targeted to that account and not awaiting owner approval, or an unexpired primary-owner phone offer matching the account's uniquely verified Zalo phone. A self-entered unverified phone claim or untargeted invite code is not preauthorization; accept the invitation through the existing flow first. No list of other apartments or occupants is provided. The preauthorization permits sending a request, not granting a new apartment role.
- `POST /verifications` now accepts `apartment_id`. Legacy `apartment_code` submissions must match exactly one code within the same account-scoped list; missing, inactive or unauthorized candidates return 403 `apartment_verification_not_allowed`. Backend checks scope again under the apartment lock. Cached or manually changed IDs cannot bypass the check.
- Selector states: `available`, `pending` (existing pending verification), `link_blocked` (GLPI/BQL approved, membership link blocked). The latter two states disable submission; backend independently rejects with 409 `verification_pending` or `verification_link_blocked`. Retain the existing ticket, approval, and role; BQL resolves the membership and uses Admin link retry. Completed or rejected requests do not block a new permitted request.
- No migration needed. Update backend before publishing the new Mini App build; old builds remain subject to the same scoped POST restrictions. Existing historical requests remain unchanged.

### GLPI card issuance workflow

- For a new resident/motorcycle/car card request created by Mini App or BQL in an Active apartment with Active MiniCRM and `MINICRM_GLPI_ENABLED=true`, persist the pending card and one durable service request `card:{id}` / `card_request`. GLPI Ticket type 2 (Request) and TicketValidation are created with the existing configured GLPI approver. One immediate sync attempt is made; scheduler and safe reconciliation cover failures. The GLPI request includes apartment, selected member, card type and vehicle/parking details, not the physical card code or credentials.
- High-Level OAuth API (`GLPI_API_VERSION=v2`) card requests use a persisted `local_status` approval mode instead of native TicketValidation. The BQL decision remains in MiniCRM with actor/note; GLPI receives the real Request ticket, verified apartment reference, mapped card ITIL category when configured, and status updates confirmed by reading back the same ticket. If the installed API lacks the associated-item route, the verified apartment ID stays in ticket content and Admin explicitly indicates that the Asset is not linked. Legacy/native approvals and verification requests are not changed. Run migrations before deploying this code; retry existing rejected card ticket creations from Admin, keeping the same local reference.
- Admin card list and apartment detail show Ticket/Approval and sync status; Mini App card list and apartment Requests tab show safe workflow metadata. `POST /api/v1/minicrm/admin/cards/{id}/glpi-ticket` is BQL-only, retries the same reference and can explicitly adopt a pre-existing pending card in an operational apartment. No bulk backfill of historical cards. An uncertain ticket is reconciled by exact title; uncertain approval requires the existing manual reconciliation flow. No duplicate POST on uncertain outcome.
- `PATCH /api/v1/minicrm/admin/cards/{id}` accepts optional `decision_note`. Pending real card issuance or rejection requires GLPI approval to be confirmed first (no local activation on failure). Current card business rules remain (unique code, validity, member scope). Issuance/rejection events update the same service request instead of a separate audit entry. Subsequent lock/loss/revoke of already-issued cards continue using existing security/activity records. Checkout cancels pending linked card requests and preserves existing checkout history/ballots; scheduler rejects the GLPI approval when operational.
- Inactive demo card operations without a prior GLPI workflow remain local only and do not create remote records. Pending real requests are not pushed or approved while MiniCRM/apartment is inactive; the scheduler resumes when operational. The same existing `minicrm_service_requests` table and configuration are used; no migration or new tokens.


### Local member invitations (24/12/2026 — supersedes older GLPI invitation policy)
- Adding members (direct assignment, offline household profiles and phone/code invitations), recipient confirmation, owner approval/rejection/cancellation and expiry are MiniCRM-only. No GLPI ticket, approval, GLPI availability gate or invitation backfill. Local permissions, capacity, expiry, audit/history remain enforced.
- Legacy member_invitation and member_change records for membership.assigned/household.saved are excluded from GLPI sync/reconcile. Existing ticket IDs and data are preserved; Admin history displays local_only (no further GLPI synchronization).
- Apartment management tab is now **Mời/xác nhận thành viên**: active phone offers, owner approval list and invitation-code history. Removed GLPI badge for membership offers. Card GLPI progress remains on card screens; verification, classification changes (membership.updated), checkout and Helpdesk remain separate workflows.
- No new migration or ENV change. Deploy backend and Mini App together.


## 2026-12-24 — Thẻ, FaceID, ô xe, huỷ liên kết, chiến dịch Mini App

- Cùng DB hiện tại. Migration mới giữ nguyên thẻ cũ. 2PN tối đa 4 thẻ cư dân/xe máy, 3PN 7. Thẻ tích hợp xe máy là một thẻ; thẻ xe máy rời cũ vẫn tính một. Pending/active/locked giữ chỗ, lost/rejected/revoked giải phóng. Thẻ vật lý hết hạn vẫn tính đến khi thu hồi.
- GET apartment detail admin/resident: `card_quota: {used,limit,available}`, `parking_spaces: [{id,code,apartment_id,used,limit,available}]`. POST cards: `motorcycle_integrated` boolean, `motorcycle_type`, `plate`, `parking_space_id` bắt buộc với ô tô. Loại resident + tích hợp yêu cầu loại xe và biển số. Admin quản lý ô xe tại chi tiết căn hộ, GET/POST `/parking-spaces` (GET query apartment_id), PUT `/parking-spaces/{id}`, PATCH `/cards/{id}/parking-space` gán thẻ cũ. Mỗi ô xe 2 thẻ ô tô; cấm chuyển ô còn thẻ sử dụng. Không tự suy đoán ô xe từ chuỗi vị trí cũ.
- FaceID: POST `/cards/{id}/face` multipart photo + consent=1 (cư dân chỉ thẻ của mình, BQL có thể tải thay). JPEG/PNG/WebP <=2MB. Admin GET `/cards/{id}/face/image` (private/no-store), PATCH `/cards/{id}/face` với revision và decision approved/rejected/delete. Mini App chỉ nhận has_face_image và face_status; không có đường đọc ảnh ở API cư dân. Ảnh mã hóa bằng APP_KEY, không có trong ticket/lịch sử. Không thực hiện nhận diện khuôn mặt hoặc kết nối thiết bị vật lý. Giữ APP_KEY khi triển khai.
- POST resident `/apartments/{id}/unlink`: reason (3–1000), confirmed=true; tự hủy ngay, xóa thẻ/ảnh của liên kết đó, giữ lịch sử và phiếu cũ. Chủ hộ chính cần BQL chuyển chủ hộ trước. Hàng đợi GLPI reference unlink:{history_id}, kind member_unlink, type Request (2), không cần approval mới. Cấu hình `MINICRM_GLPI_UNLINK_CATEGORY_ID` ID danh mục GLPI thực tế và GLPI enabled; nếu thiếu cấu hình, lịch sử vẫn lưu và chưa gửi ticket. Không gửi ticket cho mời/xác nhận thành viên nội bộ.
- Admin `/admin/campaigns?kind=banner` và `?kind=popup`: tạo/sửa, draft/active/paused/ended, giờ VN, mục tiêu all/residents/guest/role/building/apartment/group/user, CTA nội bộ. Banner active thay danh sách mặc định khi đã cấu hình chiến dịch; draft không thay. Popup once/daily/session/limited; once tính theo tài khoản + campaign, thống kê claim/click/dismiss. Claim được ghi trước khi trả response nhằm chống trùng giữa thiết bị; kết nối mất sau claim có thể tính một lượt chưa render. API Zalo bearer: GET `/api/v1/miniapp/campaigns/banners`, POST `/popup/claim` với session_key UUID, POST `/impressions/{id}` event clicked/dismissed (hai endpoint sau cùng prefix campaigns). Không có URL ảnh công khai.
- Cấu hình/migration và smoke test trên staging trước khi deploy; không thay token GLPI hay cấu hình production.


### Thẻ xe máy rời
Admin và Mini App cho chọn loại thẻ `motorcycle` (thẻ xe máy riêng) bên cạnh `resident` và `car`. Xe máy rời yêu cầu `motorcycle_type` và `plate`, không có ô xe ô tô; tiêu tốn 1 suất chung 4/7. Xe máy tích hợp vẫn gửi `type=resident, motorcycle_integrated=true` và tiêu tốn 1 suất. Thẻ xe máy cũ được giữ nguyên. Mini App mục Thẻ cư dân có nhóm Thẻ xe máy với nút yêu cầu cấp thẻ riêng.


### FaceID trên Zalo Mini App
Form chọn ảnh nằm ngoài vùng dữ liệu tự tải lại khi WebView đổi visibility (mở thư viện/camera). Khi trở lại ứng dụng, chỉ cho gửi sau khi kiểm tra lại tài khoản và membership còn hiệu lực. Dùng SDK chọn ảnh hoặc chọn tệp trực tiếp; chỉ giữ ảnh trong bộ nhớ, không preview và không upload trước khi đồng ý. Ảnh lớn được nén tại thiết bị nếu định dạng giải mã được; API vẫn giới hạn 2 MB và kích thước 4000px. Ảnh HEIC không giải mã được cần chọn JPG/PNG/WebP. Không thay đổi API/dữ liệu mã hóa.

### Xác minh theo căn hộ và theo dõi ticket (25/12/2026)
- Mở `minicrm/apartments/:id/verifications` từ căn hộ. Mã căn chỉ đọc. Nếu có nhiều căn, quay về danh sách căn để chọn ngữ cảnh; không có dropdown trong form. API `GET verification-apartments?apartment_id=:id` và `GET verifications?apartment_id=:id` chỉ trả dữ liệu được cấp cho tài khoản. Căn Inactive đã được cấp trước có thể xin xác minh nhưng chưa có quyền quản lý; hệ thống MiniCRM vẫn phải Active.
- Khi duyệt, Super Admin có thể kích hoạt căn Inactive nếu đúng một chủ hộ chính có hiệu lực. Nếu không đủ điều kiện, giữ nguyên quyền cũ, ticket đã duyệt nhưng liên kết chờ xử lý. Không cấp quyền vì chỉ tiếp nhận/đang xử lý.
- `PATCH verifications/:id/progress` và `PATCH cards/:id/progress` (Admin): `stage=received` hoặc `processing`. Dùng API quyết định/cấp thẻ hiện có để hoàn tất hoặc từ chối. `PATCH service-requests/:id/progress` cho ticket nghiệp vụ còn lại: received, processing, done hoặc rejected (note bắt buộc khi rejected). Quyết định nghiệp vụ và tiến độ ticket là hai trạng thái khác nhau.
- `GET my-service-requests?page=1` (Mini App): ticket của tài khoản gửi hoặc là đối tượng xác minh/cấp thẻ, không trả lời mời nội bộ, thông tin riêng của người khác. Các nhãn: submitted = Chờ tiếp nhận; received = Tiếp nhận; processing = Đang xử lý; done = Hoàn thành; rejected = Từ chối. Trạng thái đồng bộ GLPI riêng biệt; ticket chờ liên kết không phải hoàn thành.
- Migration `2026_12_25_000017_ticket_workflow_stage.php` bổ sung tiến độ, giữ lịch sử cũ. Đồng bộ GLPI qua scheduler hiện có, không tự đóng các ticket nghiệp vụ mới chỉ vì thao tác nội bộ đã duyệt.

### Quản lý ticket tập trung (25/12/2026)
- Admin MiniCRM → `#/tickets`: danh sách hợp nhất xác minh, cấp thẻ, yêu cầu căn hộ và ticket Helpdesk từ Mini App. Lọc theo căn hộ, loại yêu cầu, tiến độ, mã ticket/tên cư dân; hỗ trợ `?reference=verification:5` để mở trực tiếp từ lịch sử căn hộ.
- `GET /api/v1/minicrm/admin/tickets`: chỉ BQL/Super Admin; phân trang `page`, `per_page`, filter `kind`, `stage`, `apartment_id`, `reference`, `search`. Không tạo thêm bản ghi ticket; loại trừ lời mời và phân loại nội bộ không đồng bộ. Các cột GLPI dùng lại ID có sẵn, trạng thái nghiệp vụ và tiến độ tách riêng.
- `GET /api/v1/minicrm/admin/tickets/cards/:id` lấy hồ sơ thẻ cho popup cấp thẻ hiện có. Tất cả thao tác dùng API nghiệp vụ đã triển khai: xác minh bị chặn phải xử lý chủ hộ/căn hộ và thử hoàn thành liên kết, không đánh dấu done giả. Ticket helpdesk chung mở trên GLPI qua GLPI_PUBLIC_BASE_URL; đồng bộ trạng thái vẫn do scheduler hiện hành.
- Không cần migration bổ sung cho màn hình này.

### Gộp menu Xác minh vào Quản lý ticket (25/12/2026)
- Bỏ màn hình/menu Xác minh riêng ở Admin. Link cũ `#/verifications` tự chuyển sang `#/tickets?kind=verification`; các API xác minh và các quyền vẫn nguyên vẹn.
- Tab loại nghiệp vụ: Tất cả, Xác minh, Cấp thẻ, Hủy liên kết / trả căn, Hỗ trợ GLPI, Phân loại cư dân. Tiến độ, căn hộ, từ khóa lọc độc lập, phân trang phía server. Dashboard điều hướng tới tab tương ứng.
- API danh sách ticket giữ nguyên đường dẫn và các bộ lọc cũ; bổ sung giá trị `kind=helpdesk` (incident + request), `kind=unlink` (member_unlink + member_removal) để phân trang đúng toàn bộ nhóm. Trả thêm user_id, note, decision_note, valid_until để bảo toàn thông tin của trang xác minh cũ. Không thay đổi API ghi, phân quyền, dữ liệu hoặc quy tắc nghiệp vụ.

### Đọc ảnh FaceID trên Zalo iOS/Android (29/12/2026)
- Mặc định chọn ảnh hoặc chụp ảnh qua input file của thiết bị (capture=user cho camera). SDK Zalo là lựa chọn dự phòng, đọc filePaths/tempFiles.path/tempFilePaths bằng fetch hoặc XHR có timeout; không gửi ảnh qua máy chủ upload của SDK.
- Sao chép byte ảnh vào bộ nhớ trước khi upload, hỗ trợ FileReader khi Blob.arrayBuffer không dùng được. Ảnh JPG/PNG/WebP đủ kích thước được đọc qua header, không cần Image/object URL hay File constructor; ảnh lớn nén JPEG, có fallback data URL/canvas cho WebView cũ. HEIC chỉ chuyển đổi được nếu WebView giải mã được; nếu không yêu cầu JPG hoặc chụp lại.
- API multipart photo/consent, xác minh quyền căn hộ, giới hạn 2 MB/4000px, lưu mã hóa và BQL duyệt giữ nguyên. Không thay đổi DB/backend upload. Kiểm tra thực tế với iOS và Android bằng bản Zalo testing mới; không dùng ảnh thật trong test tự động.
