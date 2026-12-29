# Diễn đàn Cộng đồng Diamond A6

## Chạy trên máy

```powershell
npm ci
npm run start
```

Trình duyệt dùng để xem giao diện. Dùng bản Testing trong Zalo trên điện thoại để kiểm tra hồ sơ cư dân và quét mã QR.

## Luồng dành cho cư dân

- Khi mở trong Zalo, Mini App lấy access token bằng `getAccessToken()` và gửi tới `POST /api/v1/auth/zalo/miniapp/session` ngay tại màn hình đang mở. Laravel xác minh mã định danh bằng App Secret của Zalo App cha (`ZALO_MINIAPP_APP_SECRET`, hoặc `ZALO_APP_SECRET` khi dùng chung ứng dụng cha).
- Trong **Cá nhân**, cư dân xác nhận riêng việc chia sẻ tên và ảnh để đồng bộ hồ sơ. Mục **Chia sẻ số điện thoại** là tùy chọn. Mini App hiện hộp xác nhận trước khi gọi `getPhoneNumber`. Laravel đổi token và ghi nhận việc đồng ý chia sẻ sau khi Zalo xác minh số. Số đã xác minh trong luồng cũ cần xác nhận chia sẻ lại trước khi hiển thị trên Mini App hoặc danh bạ diễn đàn. [Quyền tên và ảnh](https://docs.zaloplatforms.com/docs/MA/api/user/user-information/getUserInfo) · [Quyền số điện thoại](https://docs.zaloplatforms.com/docs/MA/api/user/user-information/getPhoneNumber)
- Cư dân xem bài viết và các bình luận công khai ngay trong Mini App. Nút **Trả lời** trên mỗi bình luận chọn đúng bình luận gốc. Hệ thống tra tài khoản Discourse theo danh tính Zalo đã xác minh trước khi cho gửi hoặc thả tim. Nếu chưa có tài khoản, nút **Đăng nhập bằng Zalo** xin tên và ảnh để tạo tài khoản.
- Sau khi gửi, Mini App hiển thị tình trạng nhận vào hàng đợi, đăng thành công, chờ duyệt hoặc lỗi. Cư dân có thể khôi phục nội dung bình luận lỗi còn trong thời hạn lưu.
- Khai báo domain HTTPS của Laravel trong API Domains và đăng ký quyền `getPhoneNumber` trong mục Cấp quyền trên Zalo Developer Console. [Chính sách kiểm duyệt Zalo](https://miniapp.zaloplatforms.com/documents/zalo-mini-app-censorship-policy/)

## Tài liệu HTML trong bài viết

Trong Admin → Tài liệu HTML, chọn **Bật JavaScript cho báo cáo tương tác** khi tải file gốc có biểu đồ hoặc bộ lọc. Bản tĩnh đã bỏ mã JavaScript cần được thay bằng file gốc qua **Thay file và giữ nguyên link**. Kiểm tra bằng **Xem trước** trước khi đăng.

Mini App hiển thị tài liệu theo chiều rộng bài viết, cuộn cùng trang xuống phần bình luận. Với liên kết `/documents/{uuid}` trên máy chủ `VITE_API_BASE_URL`, Mini App lấy `/api/v1/documents/{uuid}?view=embed` và đặt nội dung vào một iframe cách ly tự điều chỉnh chiều cao. Biểu đồ dùng Chart.js đóng gói tại backend. Triển khai backend trước Mini App. Nếu API chưa có bản nhúng, bài viết sẽ hiện liên kết gốc.

## API tương tác diễn đàn

`GET /api/v1/forum/topics/{topic}/comments` trả danh sách bình luận công khai theo thứ tự của Discourse, tải nhóm mới nhất trước. Gửi `before` trả về trong kết quả để tải nhóm cũ hơn. Bình luận chỉ chờ trong hàng đợi hoặc đang chờ kiểm duyệt chưa hiển thị trong danh sách công khai.

Các endpoint `POST` dưới `/api/v1/auth/zalo/miniapp/forum` nhận `access_token` từ Zalo SDK.

| Đường dẫn | Dữ liệu và kết quả |
| --- | --- |
| `/account` | Trả `registered` theo tài khoản Discourse gắn với danh tính Zalo. Mini App chỉ tải và hiển thị phần thảo luận của bài khi `can_comment` là `true`. Giá trị `null` cho biết chưa xác minh được quyền. |
| `/read/category`, `/read/topic`, `/read/comments` | Đọc chuyên mục đã cấu hình và bài viết theo tài khoản Discourse của người dùng. Ban Quản trị và Lịch bảo trì còn yêu cầu nhóm `DISCOURSE_RESIDENT_GROUP`. |
| `/{topic}/actions` | Nhận `request_id` dạng UUID, `kind` là `comment` hoặc `heart`, và `body` cho bình luận. Để trả lời một bình luận cụ thể, gửi `reply_to_post_id` từ danh sách công khai. Trả `202` kèm mã theo dõi. Dùng lại `request_id` khi chưa nhận được phản hồi để tránh ghi hai lần. |
| `/{topic}/status` | Trả trạng thái gần nhất của các thao tác do chính cư dân đã yêu cầu trên chủ đề. |

Backend dùng ID chủ đề do API bài viết trả về. Với lượt thả tim, backend lấy ID bài đầu tiên của chủ đề từ Discourse. Sau khi ghi hàng đợi, worker gửi thay mặt đúng tài khoản. Khi phản hồi đăng bình luận bị gián đoạn, worker kiểm tra lại trên Discourse trước khi ghi kết quả. Trong **Admin Laravel → Nhật ký tương tác diễn đàn**, có thể tra theo ID chủ đề, trạng thái và mã yêu cầu. Scheduler xóa bản ghi đã xử lý quá 3 ngày.

Mini App hiện danh sách bình luận và ô nhập cho thành viên `DISCOURSE_RESIDENT_GROUP` (mặc định `cu-dan`). Thành viên `visitor` cũng được tham gia riêng tại chuyên mục `DISCOURSE_DEMO_CATEGORY_ID` (Dev, ID `54` trên Docker). Mọi tài khoản đều phải đọc được chủ đề, chủ đề còn mở và `details.can_create_post` là `true`. Quyền đọc nội dung bài viết được xét riêng. Mini App tải bình luận qua `/read/comments` kèm token Zalo, thêm `public=1` cho bài công khai.

Backend tra `GET /t/{id}.json` qua HTTP nội bộ, dùng `Api-Username` của tài khoản đã liên kết. Worker kiểm tra lại trước khi tải ảnh và gửi bài. Nếu Discourse trả 401 hoặc 403, kiểm tra khóa tra tài khoản trong Kết nối Discourse và khóa `DISCOURSE_INTERACTIONS_API_KEY` dùng cho đọc và ghi thay mặt người dùng. Nếu khóa tương tác để trống, backend dùng khóa trong Kết nối Discourse. Không đưa khóa vào Mini App.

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

Nếu diễn đàn dùng OpenID Connect của Authentik, cấu hình nút đăng nhập Discourse trỏ đến đúng Provider Authentik. Khi cư dân chọn Zalo ở Authentik, bridge dùng UUID của tài khoản Zalo theo cấu hình ứng dụng cha ở trên. `DISCOURSE_MINIAPP_MODE=oidc` áp dụng cho endpoint cấp vé đăng nhập của Laravel ở các tích hợp cần dùng endpoint đó.

Ở chế độ `sso`, Laravel thử đường OpenID gốc nếu `/session/sso` trả 404. Nếu cả hai điểm đăng nhập trả 404, Laravel mở URL bài viết để Discourse áp dụng quyền xem hiện hành. Ở chế độ `zalo`, Laravel báo rõ khi diễn đàn chưa bật DiscourseConnect.

### Diễn đàn dùng DiscourseConnect

Với `DISCOURSE_MINIAPP_MODE=zalo`, sau khi cư dân đồng ý xác thực hồ sơ Zalo, Laravel tạo hoặc dùng lại tài khoản Authentik và tài khoản Discourse. Tài khoản Discourse mới được thêm vào nhóm có tên hệ thống `visitor` khi nhóm hiện diện. Laravel dùng Discourse API Key có quyền gọi `/admin/users/sync_sso` với URL gốc trùng diễn đàn DiscourseConnect. Giữ `discourse_connect_overrides_groups` tắt để nhóm Cư dân do admin gán được giữ qua các lượt đăng nhập. Bật `discourse_connect_overrides_avatar` để hiển thị avatar Zalo và giữ `discourse_connect_overrides_name` tắt để người dùng có thể chỉnh tên hiển thị sau này. Admin vào **Quản trị viên Discourse** trong Laravel để xem ảnh và số điện thoại đã được cư dân đồng ý chia sẻ.

1. Trong môi trường Laravel, đặt `DISCOURSE_CONNECT_CALLBACK` thành URL HTTPS của diễn đàn kèm `/session/sso_login`, ví dụ `https://forum.alnataplus.com/session/sso_login`, và điền `DISCOURSE_CONNECT_SECRET` dùng chung với Discourse. Để đồng bộ hồ sơ từ Mini App, đặt `DISCOURSE_MINIAPP_MODE=zalo` và `AUTHENTIK_PROVISION_USERS=true`. Với nút đăng nhập trên web, bật `DISCOURSE_CONNECT_REQUIRE_AUTHENTIK=true` và hoàn tất cấu hình Provider Zalo Web ở phần trên.
2. Trong Admin Discourse, đặt `discourse_connect_url` thành `https://<laravel>/auth/discourse`, nhập cùng giá trị `discourse_connect_secret` và bật `enable_discourse_connect`. Cả đăng nhập web và đồng bộ hồ sơ dùng UUID tài khoản Laravel làm `external_id`.
3. Triển khai lại Laravel, chạy migration và xác nhận worker đang chạy trước khi đưa bản Testing mới lên Zalo. Trong Mini App, mở một bài viết, đăng nhập bằng Zalo nếu cần, gửi bình luận và thả tim. Kiểm tra kết quả trong **Nhật ký tương tác diễn đàn** và xác nhận trên Discourse rằng cả hai thao tác thuộc đúng tài khoản.

## Kết nối đăng nhập web GLPI

Để triển khai luồng SAML của GLPI, làm theo các bước sau.

1. Với GLPI 11 trong local-demo, cài và bật plugin samlSSO. Đặt URL công khai của ứng dụng GLPI theo domain HTTPS đang dùng, rồi lấy Entity ID, ACS URL và SLO URL từ tab Service provider của cấu hình SAML.
2. Tạo ứng dụng và SAML Provider GLPI trong Authentik với đúng các URL từ GLPI. Nhập metadata và chứng chỉ ký của Provider vào GLPI. Dùng NameID ổn định theo username Authentik zalo-<UUID> cho cư dân, dùng định dạng NameID tương thích ở hai phía và giới hạn người được cấp quyền bằng policy của ứng dụng. Nếu dùng JIT, gán profile cư dân và entity phù hợp trong GLPI.
3. Điền GLPI_SSO_URL trong env.docker bằng liên kết khởi động SAML của nút đăng nhập Authentik trên GLPI. ACS URL chỉ dùng để nhận phản hồi SAML, còn API token GLPI dùng cho các kết nối REST đã có. Khởi động lại Laravel để tải cấu hình.

[Hướng dẫn GLPI và Authentik](https://integrations.goauthentik.io/documentation/glpi/)

## Đóng gói bản Testing

```powershell
npm run deploy:testing
```

Lệnh đóng gói lại `www/` ở chế độ Testing trước khi đưa lên Zalo. Dùng tài khoản Zalo có quyền trên Mini App Diamond A6 và quét QR của bản Testing trên điện thoại. Dùng `npm run build` để đóng gói bản gửi duyệt. Các biến `VITE_*` chỉ chứa địa chỉ công khai.


## Mini CRM trong Zalo Mini App

Giao diện cư dân đã port sang React tại `src/minicrm/`, sử dụng API backend
`/api/v1/minicrm` trên VITE_API_BASE_URL. Không cần nhúng trang web /minicrm
hoặc cung cấp token thủ công; dùng SDK access token qua miniapp-api.js.

- Hồ sơ → chưa liên kết: “Liên kết căn hộ”, có xác minh và nhận mã mời.
- Hồ sơ → là thành viên: “Căn hộ của tôi”, chỉ xem theo quyền của từng căn.
- Hồ sơ → là chủ hộ/đồng sở hữu/khách thuê đại diện còn hiệu lực: “Quản lý căn hộ”,
  danh sách căn hộ và thao tác mời/gỡ cư dân, thẻ, xác minh và biểu quyết chỉ xem.
- Tài khoản có nhiều căn hộ: quyền lấy từ server riêng theo từng căn hộ.
- Mở lại Hồ sơ, quay lại từ nền hoặc bấm Làm mới để nhận cập nhật từ Admin.
- API giữ nguyên quyền server; token SDK chỉ ở memory và Authorization header.

Triển khai backend đã migrate Mini CRM trước, sau đó build bản testing và kiểm thử
với tài khoản Zalo thật đã được BQL liên kết căn hộ trong Admin CRM.


### Bản review Zalo (chuyên mục Dev/kiểm thử)

Chỉ sử dụng các bài và ảnh mẫu được phép chia sẻ cho người kiểm duyệt. Không mở quyền public cho chuyên mục Dev nội bộ.

- Chế độ tương thích (khách): đặt `DISCOURSE_DEMO_CATEGORY_ID=60` (giá trị cũ `54` cũng mở mục mẫu 60, không mở Dev nội bộ), giữ `DISCOURSE_INTERACTIONS_API_KEY` hiện tại cho chức năng tương tác. Không cần key Review nếu chuyên mục 60 có `everyone → See`; khách đọc bằng quyền công khai, không mượn quyền Staff. Nếu chuyên mục 60 private, tài khoản Zalo đã liên kết có quyền See (ví dụ nhóm `visitor`) được đọc bằng interactions key dưới chính tài khoản đó; khách chưa liên kết không thể đọc private. Xóa biến demo hoặc đặt `0` (và để trống đường dẫn Review nếu đã cấu hình) để tắt.
- Chế độ API riêng cho chuyên mục private: đặt `DISCOURSE_MINIAPP_REVIEW_CATEGORY_PATH=/c/miniapp-review/60`, `DISCOURSE_MINIAPP_REVIEW_API_USERNAME=miniapp-review-reader` và `DISCOURSE_MINIAPP_REVIEW_API_KEY` (khóa riêng). Không đưa khóa vào VITE ENV hoặc Mini App.
- Discourse: tạo nhóm riêng `miniapp-review-readers`, tài khoản thường `miniapp-review-reader` thuộc nhóm này, không cấp Staff/Admin. Chuyên mục 60: bỏ `everyone`, giữ `staff`, thêm nhóm riêng chỉ quyền See. Tạo API key riêng cho đúng user, quyền chỉ đọc Topics (list/detail); không dùng key All Users hoặc key quản trị.
- API Review chỉ lấy danh sách và bài chính thuộc category 60, không đọc bình luận hoặc cho phép ghi, không dùng tài khoản cư dân. Nội dung demo được phép chia sẻ với mọi người dùng Mini App (API không yêu cầu xác thực Zalo).
- Tải bản Mini App mới lên Zalo một lần; các build nhận trạng thái từ backend lúc mở/quay lại ứng dụng và định kỳ khi đang mở.
- Trong container backend, chạy `php artisan forum:check-review-api` để kiểm tra. Xóa biến đường dẫn hoặc API key rồi redeploy để tắt chức năng; thu hồi key sau kiểm duyệt nếu không dùng nữa.
- Kiểm tra bài mẫu, ảnh được phép đọc, trang chi tiết, popup đồng ý tên/ảnh đại diện
  cho tài khoản Zalo mới và bước chia sẻ số điện thoại tùy chọn. Chọn Để sau/Bỏ qua
  không gửi số điện thoại; có thể đồng bộ lại tại Cá nhân.
