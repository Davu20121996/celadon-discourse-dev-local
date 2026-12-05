# Diễn đàn Cộng đồng Diamond A6

## Chạy trên máy

```powershell
npm ci
npm run start
```

Trình duyệt dùng để xem giao diện. Để kiểm tra cấp quyền Zalo và mở diễn đàn, dùng bản Testing trên điện thoại.

## Kết nối Authentik

1. Trong admin Laravel, lưu URL nội bộ mà máy chủ Laravel truy cập được và API token của service account Authentik có quyền global **Can view User** và **Can add User**. Với Docker local, URL API có thể dùng http://host.docker.internal:19000. Bật AUTHENTIK_PROVISION_USERS. Tài khoản được tạo với tên zalo-<UUID> và thuộc tính zalo_bridge_sub.
2. Trong Authentik, cấu hình OAuth Source Zalo Bridge dùng các endpoint /oauth/authorize, /oauth/token và /oauth/userinfo của Laravel với PKCE S256. Đặt Source liên kết theo preferred_username khớp username zalo-<UUID> để sử dụng đúng tài khoản đã có qua API. Bật Source này trong flow đăng nhập Authentik.
3. Tạo OAuth2/OIDC Provider riêng cho Laravel, dùng callback HTTPS /auth/authentik/callback, scope zalo_bridge với claim zalo_bridge_sub từ thuộc tính của user Authentik và bật đưa claim vào ID token. Đặt AUTHENTIK_BASE_URL thành URL HTTPS công khai của Authentik, điền các biến AUTHENTIK_WEB_CLIENT_ID, AUTHENTIK_WEB_CLIENT_SECRET, AUTHENTIK_WEB_SLUG, AUTHENTIK_WEB_SIGNING_KEY rồi bật AUTHENTIK_WEB_ENABLED. Khóa xác minh là khóa công khai PEM của Provider được mã hóa Base64.

Laravel chỉ ký phiên DiscourseConnect sau khi Authentik xác nhận đúng danh tính Zalo. Cấu hình DiscourseConnect bên dưới dùng để giữ nguyên tài khoản diễn đàn và luồng không cần kích hoạt email.

Nếu Authentik trả `missing_zalo_bridge_sub`, kiểm tra [Scope Mapping Zalo bridge identity](../zalo-connect-authentik.md#tạo-claim-đối-chiếu-danh-tính-zalo). Mapping hỗ trợ liên kết OAuth Source Zalo và thuộc tính `zalo_bridge_sub` do Laravel gán khi cấp tài khoản qua API.

Khi Laravel chạy nhiều pod, dùng `SESSION_DRIVER=redis` và `CACHE_STORE=redis` với cùng kho Redis, cấu hình kết nối và `APP_KEY` hiện hành trên mọi replica. Với domain HTTPS công khai, đặt `APP_URL` theo domain đó, `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=lax` và để cookie giới hạn ở host Laravel bằng `SESSION_DOMAIN=null`.

Trong Authentik, đặt Redirect URI của Provider Zalo Web ở chế độ Strict thành `https://<domain-Laravel>/auth/authentik/callback`. Bắt đầu đăng nhập trên chính domain đó. Nếu lỗi hiện `session_missing`, kiểm tra cookie và kho phiên dùng chung. Nếu hiện `state_mismatch` hoặc `session_expired`, khởi động lại đăng nhập từ trang `/login`.

## Kết nối Discourse

1. Trong `zalo-mini-discourse/env.docker`, đặt `DISCOURSE_CONNECT_CALLBACK` thành URL HTTPS chính xác của diễn đàn kèm `/session/sso_login`, ví dụ `https://forum.alnataplus.com/session/sso_login`. Đặt `DISCOURSE_CONNECT_SECRET` thành khóa ngẫu nhiên dùng chung với Discourse.
2. Trong Admin Discourse, đặt `discourse_connect_url` thành `https://<laravel>/auth/discourse`, nhập cùng giá trị `discourse_connect_secret` và bật `enable_discourse_connect`. API key đã dùng để kiểm tra REST trong admin Laravel là cấu hình riêng.
3. Chạy lại Laravel bằng `docker compose --env-file env.docker up -d --build --wait --wait-timeout 120 app` từ `zalo-mini-discourse`. Trong Mini App, `VITE_API_BASE_URL` trỏ tới URL HTTPS của Laravel. Nếu tunnel thay đổi, cập nhật URL trong Zalo, Laravel và Discourse.

## Kết nối GLPI

Với local-demo, làm theo [hướng dẫn đăng nhập GLPI trực tiếp từ Mini App](../local-demo/README.md#đăng-nhập-glpi-trực-tiếp-từ-mini-app-zalo). Người dùng mở **Mở cổng hỗ trợ** bằng danh tính Zalo đã xác minh.

Để triển khai luồng SAML của GLPI, làm theo các bước sau.

1. Với GLPI 11 trong local-demo, cài và bật plugin samlSSO. Đặt URL công khai của ứng dụng GLPI theo domain HTTPS đang dùng, rồi lấy Entity ID, ACS URL và SLO URL từ tab Service provider của cấu hình SAML.
2. Tạo ứng dụng và SAML Provider GLPI trong Authentik với đúng các URL từ GLPI. Nhập metadata và chứng chỉ ký của Provider vào GLPI. Dùng NameID ổn định theo username Authentik zalo-<UUID> cho cư dân, dùng định dạng NameID tương thích ở hai phía và giới hạn người được cấp quyền bằng policy của ứng dụng. Nếu dùng JIT, gán profile cư dân và entity phù hợp trong GLPI.
3. Điền GLPI_SSO_URL trong env.docker bằng liên kết khởi động SAML của nút đăng nhập Authentik trên GLPI. ACS URL chỉ dùng để nhận phản hồi SAML, còn API token GLPI dùng cho các kết nối REST đã có. Khởi động lại Laravel để tải cấu hình.

[Hướng dẫn GLPI và Authentik](https://integrations.goauthentik.io/documentation/glpi/)

## Luồng dành cho cư dân

- Cư dân chọn **Mở diễn đàn**, bấm **Tiếp tục với Zalo** và đồng ý chia sẻ thông tin. Laravel kiểm tra token, đồng bộ tài khoản với Authentik và chờ phiên Authentik được xác minh trước khi ký đăng nhập DiscourseConnect.
- Hồ sơ mới dùng địa chỉ nội bộ `<UUID>@zalo.invalid` chỉ để định danh tại Discourse. Laravel không xác nhận địa chỉ đó là email thật. Hồ sơ cũ giữ UUID và email đã xác minh.
- Cư dân đã từng dùng Zalo Web ở diễn đàn có thể chọn **Đã có tài khoản diễn đàn?** để liên kết trước lần đầu vào diễn đàn bằng Mini App. Hai ứng dụng Zalo có thể trả về các ID khác nhau cho cùng một người.
- **Mở cổng hỗ trợ** đăng nhập GLPI bằng Zalo khi local-demo đã bật cấu hình đăng nhập trực tiếp.

## Đóng gói bản Testing

```powershell
npm run build
zmp deploy --existing --testing
```

Dùng tài khoản Zalo có quyền trên Mini App Diamond A6 và quét QR của bản Testing trên điện thoại. Thư mục build là `www/`. Các biến `VITE_*` chỉ chứa địa chỉ công khai.

