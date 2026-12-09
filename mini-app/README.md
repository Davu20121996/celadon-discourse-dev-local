# Diễn đàn Cộng đồng Diamond A6

## Chạy trên máy

```powershell
npm ci
npm run start
```

Trình duyệt dùng để xem giao diện. Dùng bản Testing trong Zalo trên điện thoại để kiểm tra hồ sơ cư dân và quét mã QR.

## Luồng dành cho cư dân

- Khi mở trong Zalo, Mini App lấy access token bằng `getAccessToken()` và gửi tới `POST /api/v1/auth/zalo/miniapp/session` ngay tại màn hình đang mở. Laravel xác minh mã định danh bằng App Secret của Zalo App cha (`ZALO_MINIAPP_APP_SECRET`, hoặc `ZALO_APP_SECRET` khi dùng chung ứng dụng cha).
- Trong **Hồ sơ cư dân**, nút xác thực dùng `authorize` với `scope.userInfo`, rồi gọi `getUserInfo` để đọc tên và ảnh sau khi Zalo xác nhận quyền. Khi hồ sơ đã sẵn sàng, nút **Chia sẻ số điện thoại qua Zalo** gọi `getPhoneNumber` để mở hộp chia sẻ gốc của Zalo khi cần cấp quyền. Laravel đổi token số điện thoại trên máy chủ. Số điện thoại là tùy chọn. [Quyền tên và ảnh](https://docs.zaloplatforms.com/docs/MA/api/user/user-information/getUserInfo) · [Quyền số điện thoại](https://docs.zaloplatforms.com/docs/MA/api/user/user-information/getPhoneNumber)
- Thông báo, chuyên mục và bài viết công khai hiển thị trực tiếp trong Mini App. Quét QR hiển thị kết quả dạng văn bản. Bản này cung cấp diễn đàn ở chế độ đọc.
- Trong bản Testing có bật mở diễn đàn, bài viết có liên kết gốc sẽ hiển thị nút **Mở diễn đàn** sau khi hồ sơ được xác thực. Khi người dùng xác nhận trong Zalo, Mini App gửi access token tới Laravel để tạo vé đăng nhập dùng một lần và lưu đường dẫn bài viết.
- Bản gửi duyệt để `VITE_ENABLE_FORUM_WEBVIEW=false` và hiển thị nội dung công khai trong Mini App. Đặt `VITE_ENABLE_FORUM_WEBVIEW=true` khi cần thử luồng mở diễn đàn trong bản Testing nội bộ. Khai báo domain HTTPS của Laravel trong API Domains và đăng ký quyền số điện thoại `getPhoneNumber` trong mục Cấp quyền trên Zalo Developer Console. Xem mục 4 và mục 6 trong [chính sách kiểm duyệt Zalo](https://miniapp.zaloplatforms.com/documents/zalo-mini-app-censorship-policy/).

## Kết nối Authentik cho luồng web

Nếu Mini App và Web Login dùng chung ứng dụng Zalo cha, đặt `ZALO_APP_ID` và `ZALO_MINIAPP_APP_ID` theo cùng App ID. Khi `ZALO_MINIAPP_APP_ID` để trống, bridge dùng `ZALO_APP_ID` cho cả hai luồng (giống cách `ZALO_MINIAPP_APP_SECRET` quay về `ZALO_APP_SECRET`), nên một tài khoản Zalo chỉ tạo một mã tài khoản Laravel và một user Authentik. Chỉ đặt App ID riêng khi Mini App thật sự dùng ứng dụng Zalo khác; khi đó cần liên kết bằng mã liên kết. Các hồ sơ cũ đã có lịch sử diễn đàn ở cả hai phía cần được đối chiếu trước khi gộp.

1. Trong admin Laravel, lưu URL nội bộ mà máy chủ Laravel truy cập được và API token của service account Authentik có quyền global **Can view User** và **Can add User**. Với Docker local, URL API có thể dùng http://host.docker.internal:19000. Bật AUTHENTIK_PROVISION_USERS. Tài khoản được tạo với tên zalo-<UUID> và thuộc tính zalo_bridge_sub.
2. Trong Authentik, cấu hình OAuth Source Zalo Bridge kiểu **OpenID Connect**, dùng các endpoint `/oauth/authorize`, `/oauth/token` và `/oauth/userinfo` của cùng Laravel bridge với PKCE S256. Đặt **User matching mode** thành **Link to a user with identical username**. Bridge trả `sub` là UUID tài khoản và `preferred_username` là `zalo-<UUID>`, đúng tên tài khoản mà API đã cấp. Nếu Source có User Property Mapping tùy chỉnh, kiểm tra trường `username` lấy từ `info["preferred_username"]`. Bật Source này trong flow đăng nhập Authentik.
3. Tạo OAuth2/OIDC Provider riêng cho Laravel, dùng callback HTTPS /auth/authentik/callback, scope zalo_bridge với claim zalo_bridge_sub từ thuộc tính của user Authentik và bật đưa claim vào ID token. Thêm cả scope `profile` vào **Selected Scopes** vì bridge dùng `preferred_username` làm phương án dự phòng khi claim rỗng. Đặt AUTHENTIK_BASE_URL thành URL HTTPS công khai của Authentik, điền các biến AUTHENTIK_WEB_CLIENT_ID, AUTHENTIK_WEB_CLIENT_SECRET, AUTHENTIK_WEB_SLUG, AUTHENTIK_WEB_SIGNING_KEY rồi bật AUTHENTIK_WEB_ENABLED. Khóa xác minh là khóa công khai PEM của Provider được mã hóa Base64.

Nếu nút Zalo đưa một tài khoản `zalo-<UUID>` đã tồn tại vào `default-source-enrollment` và báo **Failed to update user**, kiểm tra matching mode và username ở bước 2 trước. Trong **Events → Logs**, tìm lỗi của User Write ở lần đăng nhập tương ứng để xác nhận có trùng username hay lỗi dữ liệu khác. Nếu đã có hai người dùng Authentik hoặc hai hồ sơ Discourse có lịch sử, đối chiếu các liên kết và hồ sơ trước khi gộp.

Nếu Authentik trả `missing_zalo_bridge_sub`, kiểm tra [Scope Mapping Zalo bridge identity](../zalo-connect-authentik.md#tạo-claim-đối-chiếu-danh-tính-zalo). Mapping hỗ trợ liên kết OAuth Source Zalo và thuộc tính `zalo_bridge_sub` do Laravel gán khi cấp tài khoản qua API. Từ bản này bridge gửi thêm scope `profile`, và nếu ID token thiếu `zalo_bridge_sub` thì đọc `preferred_username` dạng `zalo-<UUID>` (trong ID token hoặc endpoint userinfo) để đối chiếu với phiên Zalo vừa đăng nhập. Cơ chế dự phòng chỉ chấp nhận UUID trùng đúng tài khoản Laravel đã xác minh, nhưng vẫn nên sửa mapping và đặt **User matching mode** của Source thành **Link to a user with identical username** để Authentik dùng lại user `zalo-<UUID>` thay vì tạo user thứ hai. Laravel cũng tự bổ sung thuộc tính `zalo_bridge_sub` còn thiếu trên user Authentik đã tồn tại.

Khi Laravel chạy nhiều pod, dùng `SESSION_DRIVER=redis` và `CACHE_STORE=redis` với cùng kho Redis, cấu hình kết nối và `APP_KEY` hiện hành trên mọi replica. Với domain HTTPS công khai, đặt `APP_URL` theo domain đó, `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=lax` và để cookie giới hạn ở host Laravel bằng `SESSION_DOMAIN=null`.

Trong Authentik, đặt Redirect URI của Provider Zalo Web ở chế độ Strict thành `https://<domain-Laravel>/auth/authentik/callback`. Bắt đầu đăng nhập trên chính domain đó. Nếu lỗi hiện `session_missing`, kiểm tra cookie và kho phiên dùng chung. Nếu hiện `state_mismatch` hoặc `session_expired`, khởi động lại đăng nhập từ trang `/login`.

## Kết nối đăng nhập web Discourse

### Diễn đàn dùng OpenID Connect

Nếu diễn đàn đang dùng OpenID Connect của Authentik như `forum.alnataplus.com`, đặt `DISCOURSE_MINIAPP_MODE=oidc` cho Laravel và lưu đúng URL công khai của diễn đàn. Mini App dùng `/auth/oidc` của Discourse và gửi đích quay về là bài viết vừa chọn. Discourse có thể yêu cầu bấm **Tiếp tục** trước khi chuyển sang Authentik. Khi người dùng chọn Zalo ở Authentik, Laravel dùng lại danh tính đã xác minh trong phiên mở từ Mini App. Luồng đăng nhập trực tiếp và luồng Mini App dùng chung OpenID Provider của diễn đàn.

Ở chế độ `sso`, Laravel thử đường OpenID gốc nếu `/session/sso` trả 404. Nếu cả hai điểm đăng nhập trả 404, Laravel mở URL bài viết để Discourse áp dụng quyền xem hiện hành. Ở chế độ `zalo`, Laravel báo rõ khi diễn đàn chưa bật DiscourseConnect.

### Diễn đàn dùng DiscourseConnect

Với `DISCOURSE_MINIAPP_MODE=zalo`, Laravel tạo hoặc dùng lại tài khoản Authentik sau khi cư dân đồng ý xác thực hồ sơ Zalo. Khi cư dân bấm mở diễn đàn lần đầu, Laravel cấp tài khoản Discourse vào nhóm có tên hệ thống `visitor` rồi đăng nhập qua DiscourseConnect. Laravel dùng Discourse API Key có quyền gọi `/admin/users/sync_sso` với URL gốc trùng diễn đàn DiscourseConnect. Giữ `discourse_connect_overrides_groups` tắt để nhóm Cư dân do admin gán được giữ qua các lượt đăng nhập. Bật `discourse_connect_overrides_avatar` để hiển thị avatar Zalo và giữ `discourse_connect_overrides_name` tắt để người dùng có thể chỉnh tên hiển thị sau này. Admin vào **Quản trị viên Discourse** trong Laravel để xem ảnh và số điện thoại Zalo đã xác minh.

1. Trong môi trường Laravel, đặt `DISCOURSE_CONNECT_CALLBACK` thành URL HTTPS của diễn đàn kèm `/session/sso_login`, ví dụ `https://forum.alnataplus.com/session/sso_login`, và điền `DISCOURSE_CONNECT_SECRET` dùng chung với Discourse. Với luồng tự đăng nhập từ Mini App, đặt `DISCOURSE_MINIAPP_MODE=zalo` và `AUTHENTIK_PROVISION_USERS=true`. Với nút đăng nhập trên web, bật `DISCOURSE_CONNECT_REQUIRE_AUTHENTIK=true` và hoàn tất cấu hình Provider Zalo Web ở phần trên.
2. Trong Admin Discourse, đặt `discourse_connect_url` thành `https://<laravel>/auth/discourse`, nhập cùng giá trị `discourse_connect_secret` và bật `enable_discourse_connect`. Cả hai luồng DiscourseConnect dùng cùng `external_id` là UUID tài khoản Laravel.
3. Triển khai lại Laravel và build bản Testing của Mini App với `VITE_API_BASE_URL` trỏ tới URL HTTPS của Laravel. Mở một bài viết từ Mini App. Sau đó mở Discourse trong cửa sổ riêng tư, bấm **Đăng nhập → Authentik → Zalo** bằng cùng tài khoản và đối chiếu hồ sơ Discourse ở hai lượt.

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

