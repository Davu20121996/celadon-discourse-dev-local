# Diễn đàn Cộng đồng Diamond A6

## Chạy trên máy

```powershell
npm ci
npm run start
```

Trình duyệt dùng để xem giao diện. Dùng bản Testing trong Zalo trên điện thoại để kiểm tra hồ sơ cư dân và quét mã QR.

## Luồng dành cho cư dân

- Khi cư dân mở hồ sơ, Mini App tự lấy access token bằng `getAccessToken()` và gửi tới `POST /api/v1/auth/zalo/miniapp/session`. Laravel xác minh mã định danh với Zalo bằng App Secret của Zalo App cha (`ZALO_MINIAPP_APP_SECRET`, hoặc `ZALO_APP_SECRET` khi dùng chung ứng dụng cha).
- Màn **Cá nhân** hiển thị tên và ảnh đại diện khi cư dân đã cấp quyền thông tin Zalo. **Đồng bộ hồ sơ** xin quyền tại chỗ nếu cần và gửi access token tới `POST /api/v1/auth/zalo/miniapp` để Laravel chuẩn bị tài khoản Authentik bằng hồ sơ đã xác minh. Tính năng đồng bộ dùng cấu hình `AUTHENTIK_PROVISION_USERS` của backend.
- Thông báo, chuyên mục và bài viết công khai hiển thị trực tiếp trong Mini App. Quét QR hiển thị kết quả dạng văn bản. Bản này cung cấp diễn đàn ở chế độ đọc.
- Bản chạy local có nút mở bài viết gốc kèm thông báo chuyển hướng. Với bản Testing nội bộ, đặt `VITE_ENABLE_DISCOURSE_TOPIC_LINKS=true` khi build để kiểm tra luồng này. Giữ mặc định `false` khi build bản gửi duyệt.
- Trước khi khôi phục các nút mở Discourse, GLPI hoặc luồng SSO, gửi Zalo phạm vi điều hướng, domain đích và luồng sử dụng để xin chấp thuận theo [chính sách kiểm duyệt](https://miniapp.zaloplatforms.com/documents/zalo-mini-app-censorship-policy/). Khai báo domain HTTPS của Laravel trong cấu hình API Domains để Mini App gọi API.

## Kết nối Authentik cho luồng web

1. Trong admin Laravel, lưu URL nội bộ mà máy chủ Laravel truy cập được và API token của service account Authentik có quyền global **Can view User** và **Can add User**. Với Docker local, URL API có thể dùng http://host.docker.internal:19000. Bật AUTHENTIK_PROVISION_USERS. Tài khoản được tạo với tên zalo-<UUID> và thuộc tính zalo_bridge_sub.
2. Trong Authentik, cấu hình OAuth Source Zalo Bridge dùng các endpoint /oauth/authorize, /oauth/token và /oauth/userinfo của Laravel với PKCE S256. Đặt Source liên kết theo preferred_username khớp username zalo-<UUID> để sử dụng đúng tài khoản đã có qua API. Bật Source này trong flow đăng nhập Authentik.
3. Tạo OAuth2/OIDC Provider riêng cho Laravel, dùng callback HTTPS /auth/authentik/callback, scope zalo_bridge với claim zalo_bridge_sub từ thuộc tính của user Authentik và bật đưa claim vào ID token. Đặt AUTHENTIK_BASE_URL thành URL HTTPS công khai của Authentik, điền các biến AUTHENTIK_WEB_CLIENT_ID, AUTHENTIK_WEB_CLIENT_SECRET, AUTHENTIK_WEB_SLUG, AUTHENTIK_WEB_SIGNING_KEY rồi bật AUTHENTIK_WEB_ENABLED. Khóa xác minh là khóa công khai PEM của Provider được mã hóa Base64.

Laravel chỉ ký phiên DiscourseConnect sau khi Authentik xác nhận đúng danh tính Zalo. Cấu hình DiscourseConnect bên dưới dùng để giữ nguyên tài khoản diễn đàn và luồng không cần kích hoạt email.

Nếu Authentik trả `missing_zalo_bridge_sub`, kiểm tra [Scope Mapping Zalo bridge identity](../zalo-connect-authentik.md#tạo-claim-đối-chiếu-danh-tính-zalo). Mapping hỗ trợ liên kết OAuth Source Zalo và thuộc tính `zalo_bridge_sub` do Laravel gán khi cấp tài khoản qua API.

Khi Laravel chạy nhiều pod, dùng `SESSION_DRIVER=redis` và `CACHE_STORE=redis` với cùng kho Redis, cấu hình kết nối và `APP_KEY` hiện hành trên mọi replica. Với domain HTTPS công khai, đặt `APP_URL` theo domain đó, `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=lax` và để cookie giới hạn ở host Laravel bằng `SESSION_DOMAIN=null`.

Trong Authentik, đặt Redirect URI của Provider Zalo Web ở chế độ Strict thành `https://<domain-Laravel>/auth/authentik/callback`. Bắt đầu đăng nhập trên chính domain đó. Nếu lỗi hiện `session_missing`, kiểm tra cookie và kho phiên dùng chung. Nếu hiện `state_mismatch` hoặc `session_expired`, khởi động lại đăng nhập từ trang `/login`.

## Kết nối đăng nhập web Discourse

1. Trong `zalo-mini-discourse/env.docker`, đặt `DISCOURSE_CONNECT_CALLBACK` thành URL HTTPS chính xác của diễn đàn kèm `/session/sso_login`, ví dụ `https://forum.alnataplus.com/session/sso_login`. Đặt `DISCOURSE_CONNECT_SECRET` thành khóa ngẫu nhiên dùng chung với Discourse.
2. Trong Admin Discourse, đặt `discourse_connect_url` thành `https://<laravel>/auth/discourse`, nhập cùng giá trị `discourse_connect_secret` và bật `enable_discourse_connect`. API key đã dùng để kiểm tra REST trong admin Laravel là cấu hình riêng.
3. Chạy lại Laravel bằng `docker compose --env-file env.docker up -d --build --wait --wait-timeout 120 app` từ `zalo-mini-discourse`. Trong Mini App, `VITE_API_BASE_URL` trỏ tới URL HTTPS của Laravel. Nếu tunnel thay đổi, cập nhật URL trong Zalo, Laravel và Discourse.

## Kết nối đăng nhập web GLPI

Để triển khai luồng SAML của GLPI, làm theo các bước sau.

1. Với GLPI 11 trong local-demo, cài và bật plugin samlSSO. Đặt URL công khai của ứng dụng GLPI theo domain HTTPS đang dùng, rồi lấy Entity ID, ACS URL và SLO URL từ tab Service provider của cấu hình SAML.
2. Tạo ứng dụng và SAML Provider GLPI trong Authentik với đúng các URL từ GLPI. Nhập metadata và chứng chỉ ký của Provider vào GLPI. Dùng NameID ổn định theo username Authentik zalo-<UUID> cho cư dân, dùng định dạng NameID tương thích ở hai phía và giới hạn người được cấp quyền bằng policy của ứng dụng. Nếu dùng JIT, gán profile cư dân và entity phù hợp trong GLPI.
3. Điền GLPI_SSO_URL trong env.docker bằng liên kết khởi động SAML của nút đăng nhập Authentik trên GLPI. ACS URL chỉ dùng để nhận phản hồi SAML, còn API token GLPI dùng cho các kết nối REST đã có. Khởi động lại Laravel để tải cấu hình.

[Hướng dẫn GLPI và Authentik](https://integrations.goauthentik.io/documentation/glpi/)

## Đóng gói bản Testing

```powershell
npm run build
zmp deploy --existing --testing
```

Dùng tài khoản Zalo có quyền trên Mini App Diamond A6 và quét QR của bản Testing trên điện thoại. Thư mục build là `www/`. Các biến `VITE_*` chỉ chứa địa chỉ công khai.

