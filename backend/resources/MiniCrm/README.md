# Mini CRM UI (resources/MiniCrm)

Giao diện Admin + Zalo Mini App (resident) cho Mini CRM v1, phát triển theo contract
`backend/app/MiniCrm/UI_HANDOFF.md`. Toàn bộ code UI nằm trong thư mục này, không có
build step (vanilla JS ES modules + CSS), khớp pattern của `backend-admin.*` hiện tại.

## 1. Cấu trúc

```
resources/MiniCrm/
├── views/
│   ├── admin.blade.php        # shell Admin (sidebar + vùng nội dung SPA)
│   └── resident.blade.php     # shell Mini App (mobile, tab bar dưới)
├── js/
│   ├── api.js                 # client Admin (session+CSRF) & Resident (Bearer), ApiError
│   ├── format.js              # nhãn/tag/trạng thái, ngày giờ Asia/Ho_Chi_Minh, escape HTML
│   ├── ui.js                  # modal/dialog, form + lỗi field, toast, pagination, state
│   ├── admin.js               # 8 màn hình Admin (điều hướng #/...)
│   └── resident.js            # 4 tab Mini App: Hồ sơ, Thẻ, Xác minh, Biểu quyết
└── css/
    ├── admin.css              # theme theo backend-admin.css (teal)
    └── resident.css           # theme theo mini-app/src/style.css (plum)
```

Route phục vụ UI (chỉ giao shell + asset tĩnh, dữ liệu luôn qua API hiện có):
`backend/app/MiniCrm/ui-routes.php` → `GET /admin/minicrm`, `GET /minicrm`,
`GET /minicrm/ui-assets/{asset}` (whitelist). View được đăng ký namespace `minicrm::`
trong `MiniCrmServiceProvider`. Menu "Mini CRM" trong `backend-admin-nav.blade.php`
trỏ tới `/admin/minicrm`.

## 2. Màn hình ↔ API

Admin (`/api/v1/minicrm/admin`, session cookie + `X-CSRF-TOKEN`):

| Màn hình | API chính |
|---|---|
| Dashboard | `GET /dashboard` |
| Users + filter role/căn/nhóm + phân trang | `GET /users` |
| Chi tiết user (căn liên kết, groups, identities, service accounts) | `GET /users/{id}` |
| Cấp/thu hồi staff (chỉ Super Admin) | `PUT /users/{id}/staff` |
| Căn hộ: tạo/sửa (2PN→7, 3PN→10) | `GET/POST/PUT /apartments…` |
| Member theo căn: thêm (picker tìm user theo tên), gỡ (có xác nhận) | `POST/DELETE /apartments/{id}/members…` |
| Thẻ: 3 tab theo loại + lọc căn/trạng thái; cấp/khóa/báo mất/thu hồi/từ chối | `GET /cards`, `POST /apartments/{id}/cards`, `PATCH /cards/{id}` |
| Group: tạo/sửa + thành viên | `GET/POST/PUT /groups…`, `PUT/DELETE /groups/{g}/users/{u}` |
| Xác minh: duyệt (tạo liên kết)/từ chối + ghi chú quyết định | `GET/PATCH /verifications…` |
| Biểu quyết: lập đợt, thêm/gỡ tư cách (chọn qua căn hộ → thành viên quản lý) | `GET/POST /voting-sessions…`, `GET/PUT …/eligibilities` |
| Audit log (chỉ Super Admin) | `GET /audit-logs` |

Menu/nút được ẩn theo role từ `GET /me` (Super Admin: hết; BQL: không được lập đợt
biểu quyết/sửa group/audit; BQT: không xem thẻ, không duyệt xác minh…). Ẩn chỉ để
trải nghiệm — máy chủ vẫn kiểm tra và trả 403.

Resident Mini App (`/api/v1/minicrm`, `Authorization: Bearer <token Zalo SDK>`):

| Tab | API chính |
|---|---|
| Hồ sơ + tags + danh sách căn (vai trò khác nhau theo căn) | `GET /me` |
| Chi tiết căn: thành viên, thẻ trong căn | `GET /apartments/{id}` |
| Tạo mã mời (hiển thị 1 lần, hạn 24h) / nhận lời mời / gỡ cư dân | `POST …/invitations`, `POST /invitations/accept`, `DELETE …/members/{id}` |
| Thẻ của tôi (kể cả lịch sử), yêu cầu cấp thẻ, báo mất | `GET /cards`, `POST /apartments/{id}/cards`, `POST /cards/{id}/report-lost` |
| Xác minh: gửi yêu cầu + lịch sử | `POST/GET /verifications` |
| Biểu quyết đủ điều kiện (chỉ xem) | `GET /voting-sessions` |

Mọi màn hình đều có trạng thái loading / rỗng / lỗi + thử lại; lỗi 401/403/404/409/
419/422/429 được hiển thị theo `UI_HANDOFF.md` §2, lỗi validation hiện dưới field.
Không dùng dữ liệu giả: API lỗi thì hiện lỗi, không dựng dữ liệu mẫu.

## 3. Xác thực & cách Mini App truyền token (bước tích hợp còn lại)

Admin dùng nguyên phiên hiện có: Super Admin (`/admin/login`) hoặc BQL/BQT đăng nhập
web Zalo rồi được cấp staff role. UI không tạo trang đăng nhập mới; chưa đăng nhập
sẽ hiện màn hình gate với 2 liên kết đăng nhập hiện có.

Resident production **bắt buộc** token từ Zalo SDK. Host Mini App cung cấp token bằng
cách đặt provider **trước** khi nạp `resident.js` (cache token trong bộ nhớ như
`getMiniAppAccessToken()` trong `mini-app/src/miniapp-api.js`):

```html
<script>
  window.__MINICRM_TOKEN_PROVIDER__ = async () => getAccessTokenFromZmpSdk();
</script>
<script type="module" src="/minicrm/ui-assets/resident.js"></script>
```

Token chỉ nằm trong bộ nhớ trang — không vào URL/localStorage/console.

> Lưu ý: shell `/minicrm` trên origin backend mở trong trình duyệt thường chưa có
> SDK Zalo nên chỉ hiện gate. Để dùng thật trong Zalo Mini App, host Mini App cần
> gắn provider ở trên (nhúng trang này trong WebView của Mini App, hoặc port các
> màn hình sang React trong `mini-app/src/`). Phần giao diện + contract đã sẵn sàng;
> bước gắn token vào Mini App build là việc tích hợp riêng, không sửa luồng đăng
> nhập Zalo/Authentik/Discourse hiện tại.

Chế độ dev: khi `APP_ENV != production`, gate hiện ô dán token (chỉ giữ trong bộ
nhớ) để test tại Laragon bằng token Zalo thật.

## 4. API/UI update (22/12/2026)

- Danh sách lời mời: GET /api/v1/minicrm/apartments/{id}/invitations (phân trang).
  Chủ hộ/đồng sở hữu/khách thuê đại diện hiệu lực có thể xem, hủy mã đang chờ.
  Không trả token hoặc token_hash trong danh sách. Mã vẫn chỉ trả một lần khi tạo.
- Danh sách thẻ trả user_name; xác minh trả user_name và apartment_code;
  eligibility trả user_name, user_id, apartment_id, apartment_code và role.
  UI hiển thị dữ liệu trực tiếp, không gọi API chi tiết User theo từng dòng.
- Bộ lọc thẻ active/expired xét cả hạn thẻ và hạn/trạng thái membership.
- Đã sửa điều hướng căn hộ resident, ID tạo lời mời, CSRF fallback và phân trang eligibility.
- Chưa đồng bộ Group sang Discourse/Authentik, upload hồ sơ, import hàng loạt, bỏ phiếu hoặc tích hợp thiết bị.
- Host Zalo Mini App vẫn cần cung cấp token SDK như mục 3; không mở phiên Zalo bằng token giả.

## 5. Kiểm thử

```bash
cd backend
php artisan route:list --path=minicrm
php artisan test --filter=MiniCrmUiTest    # shell + asset + contract API cho UI
php artisan test --filter=MiniCrmTest      # nghiệp vụ cũ (không đổi)
```

Trên máy này PHP CLI chưa bật `pdo_sqlite` trong php.ini nên dùng tạm:
`php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit --filter=MiniCrm`
(hoặc bật extension trong php.ini của Laragon).

Chạy UI cục bộ: `php artisan serve`, mở `/admin/minicrm` (đăng nhập theo mục 3)
và `/minicrm` (chế độ dev: dán token Zalo).

- Admin GET /apartments/options và GET /groups/options trả danh sách compact {data: [{id,code}]} hoặc {data: [{id,slug,name}]}; chỉ Staff có quyền xem. UI dùng cho dropdown, không lấy nhiều trang dữ liệu chi tiết.

### Native Mini App (đã tích hợp)
UI cư dân REACT hiện đặt ở `mini-app/src/minicrm/`. Khi mở Hồ sơ trong Zalo,
Mini App gọi GET /api/v1/minicrm/me bằng SDK token để hiện Quản lý căn hộ,
Căn hộ của tôi hoặc Liên kết căn hộ theo quyền thực tế. Không cần nhúng web shell
hay truyền token thủ công. Web shell /minicrm vẫn dành cho kiểm thử độc lập.
