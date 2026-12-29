# Triển khai Zalo Bridge trên Dockhand

Stack chạy Laravel, Nginx, PostgreSQL và Redis. Laravel tự chạy migration và đồng bộ tài khoản admin khi khởi động. Authentik, Discourse và GLPI được kết nối qua URL của các dịch vụ đã triển khai. Mini App tiếp tục phát hành qua Zalo, với `VITE_API_BASE_URL` trỏ đến domain HTTPS của Laravel.

## Tạo Git Stack

1. Đưa các thay đổi lên nhánh mà Dockhand sẽ theo dõi. Trong Dockhand, tạo **Git Stack**, chọn môi trường Docker, repository và nhánh. Dùng tên `zalo-connect-bridge` nếu tiếp quản stack Compose hiện có trên cùng máy chủ. Tên stack quyết định tên các volume PostgreSQL, Redis và Laravel.
2. Chọn **Compose file path** là `compose.yaml` nếu project ở gốc repository, hoặc `zalo-mini-discourse/compose.yaml` nếu project nằm trong thư mục đó. Để trống **Context directory** để Dockhand dùng thư mục chứa Compose và build từ `backend/`.
3. Bật **Build images on deploy**. Để trống **Additional env file** và điền biến ở mục **Environment**. Tham khảo [`env.docker.example`](env.docker.example) và đánh dấu các giá trị bí mật bằng **Secret**.

| Biến | Giá trị |
| --- | --- |
| `APP_KEY` | Khóa Laravel hiện có nếu chuyển dữ liệu. Với stack mới, tạo bằng `php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"`. |
| `DB_PASSWORD` | Mật khẩu PostgreSQL hiện có nếu dùng lại volume. Với stack mới, tạo bằng `php -r "echo bin2hex(random_bytes(32)).PHP_EOL;"`. |
| `APP_ENV`, `APP_URL` | Đặt `APP_ENV=production` và `APP_URL` là URL đầy đủ, ví dụ `https://bridge.example.com`. |
| `SESSION_SECURE_COOKIE` | Đặt `true` khi truy cập qua HTTPS. |
| `BRIDGE_HTTP_BIND`, `BRIDGE_HTTP_PORT` | Mặc định là `127.0.0.1` và `8443`. Nếu proxy nằm ngoài máy chủ Docker, chọn địa chỉ bind mà proxy truy cập được. |
| `BACKEND_ADMIN_ENABLED`, `BACKEND_ADMIN_EMAIL`, `BACKEND_ADMIN_PASSWORD` | Để mở `/admin`, đặt `BACKEND_ADMIN_ENABLED=true` cùng email và mật khẩu từ 16 đến 72 byte. |

Với stack đang chạy, giữ đúng `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` và `APP_KEY`. Giá trị DB trong Compose dùng để khởi tạo database mới và để Laravel kết nối. Việc sửa biến môi trường riêng lẻ sẽ không đổi thông tin đăng nhập bên trong database đã khởi tạo.

## Kiểm tra sau khi deploy

1. Chọn **Save and deploy**. Trong Dockhand, đợi cả `postgres`, `redis`, `app` và `web` báo `healthy`. Nếu `app` dừng hoặc khởi động lại liên tục, xem log `app` để kiểm tra migration, kết nối PostgreSQL và cấu hình admin.
2. Stack dùng mạng Docker có sẵn `diamonda6_net`. Reverse proxy hoặc container `cloudflared` trên cùng mạng dùng `http://mini-app-a6a-web:80` để trỏ đến service `web`. Docker Compose đặt tên container theo tên stack. Proxy chạy ngoài Docker dùng `BRIDGE_HTTP_BIND:BRIDGE_HTTP_PORT`. Giữ header `Host` của domain và kiểm tra `/up` qua HTTPS trả HTTP 200 trước khi mở `/admin`.
3. Điền các biến của luồng tích hợp đang dùng. URL callback phải khớp với domain công khai đã đăng ký. Với API server-to-server, dùng URL mà container Laravel truy cập được trên máy chủ mới. Sau khi cập nhật biến, deploy lại để tạo container với cấu hình mới.

### Bình luận và thả tim từ Mini App

### Kết nối nội bộ tới Discourse

Giữ URL công khai `https://forum.alnataplus.com` trong cả hai mục cấu hình Discourse. Các lệnh gọi API từ `app`, `forum-worker` và `scheduler` dùng `DISCOURSE_INTERNAL_URL` trên mạng `diamonda6_net`. Mặc định là `http://a6a_discourse_web:80`. Nếu khác, đặt lại tên dịch vụ và cổng HTTP nội bộ trong Dockhand rồi triển khai lại cả ba dịch vụ. Chỉ dùng tên Docker một nhãn. Backend không theo chuyển hướng hoặc thử lại qua tên miền công khai.

Quyền xem bài theo tài khoản Discourse liên kết với Zalo. Để hạn chế spam, chỉ duyệt người mới vào nhóm `DISCOURSE_RESIDENT_GROUP=cu-dan` sau khi xác minh. Thành viên `ban-quan-tri` và `chuyen-gia` có thể bình luận theo quyền Discourse mà không cần thêm vào nhóm cư dân. Người thuộc nhóm `visitor` có thể thử bình luận ở [Dev](https://forum.alnataplus.com/c/dev/54) khi `DISCOURSE_DEMO_CATEGORY_ID=54`. Đặt `0` để tắt ngoại lệ này. Trên Alnata, `DISCOURSE_DEMO_CATEGORY_ID=54` hoặc `60` cũng bật mục bài mẫu MiniApp Review (category 60); khách chỉ đọc bài công khai, không mượn quyền Staff. Đặt `0` và để trống đường dẫn Review riêng để ẩn mục này.

Mọi tài khoản đều cần quyền trả lời trên Discourse và bài còn mở. Nếu không đủ quyền, Mini App ẩn phần thảo luận và ô nhập. Worker kiểm tra lại trước khi tải ảnh và gửi bình luận. Triển khai đồng thời `app` và `forum-worker` với cùng cấu hình. Để hạn chế spam cả trên web, cấu hình quyền Trả lời trong mục Bảo mật của từng chuyên mục Discourse.

Nếu Mini App báo không tìm thấy nhóm, kiểm tra tên nhóm trong Dockhand. Nếu báo lỗi kiểm tra nhóm, xem nhật ký `discourse.api_failed` với `operation=lookup_resident_members` và mã HTTP. Backend kiểm tra danh sách thành viên khi hồ sơ Discourse chưa xác nhận được nhóm. Không cần cấp quyền quản trị cho cư dân.

Trước khi mở cho cư dân, kiểm tra tên container bằng `docker network inspect diamonda6_net`. Chạy lệnh sau trong terminal của cả app và worker để kiểm tra kết nối đọc công khai.

```sh
php -r '$ctx = stream_context_create(["http" => ["header" => "Host: forum.alnataplus.com\r\nX-Forwarded-Proto: https\r\n", "follow_location" => 0, "timeout" => 5]]); $data = file_get_contents(rtrim(getenv("DISCOURSE_INTERNAL_URL"), "/")."/site.json", false, $ctx); echo ($http_response_header[0] ?? "Connection failed"), PHP_EOL; exit(isset(json_decode((string) $data, true)["categories"]) ? 0 : 1);'
```

Kết quả cần có HTTP 200 và mã thoát 0. Nếu có 301 hoặc 302, kiểm tra cấu hình nhận HTTP và xử lý `X-Forwarded-Proto` từ mạng nội bộ ở đầu Discourse. Kiểm tra thêm nhật ký tương tác và access log của Discourse khi gửi bình luận thử trên staging.

### Nội dung Mini App

Các chuyên mục của Alnata dùng đường dẫn trong `backend/resources/community-topics.json` thay cho liên kết cũ đến khi quản trị viên lưu lại cấu hình Discourse Mini App. Mục Thông báo lấy bài công khai gắn tag Thông Báo. Trong **Sự kiện nổi bật**, nhập ảnh, chữ và link topic hoặc ID theo từng slide. Xóa link để dùng liên kết banner mặc định. Lời mời từ BQT luôn mở topic 93.

Laravel đọc bài viết và bình luận công khai qua API JSON của Discourse. Mini App tự tải lại bình luận khi đang xem chủ đề. Webhook Discourse chỉ cần cho các tích hợp nhận sự kiện chủ động.

Deploy cả `forum-worker` và `scheduler` cùng backend. Compose chạy hai bản sao của cùng dịch vụ `forum-worker` (scale: 2), cùng đọc hai hàng đợi PostgreSQL `forum-accounts` và `forum-interactions` và cùng dùng Redis để khóa job. Mini App theo dõi yêu cầu cấp tài khoản ở chế độ `api` và chỉ mở tương tác khi Discourse xác nhận tài khoản đang hoạt động. Scheduler dọn nhật ký đã xử lý xong sau 3 ngày. Xem nhật ký tại **Admin Laravel → Nhật ký tương tác diễn đàn**.

### Emoji trong bình luận Mini App

Triển khai `app` và `scheduler` cùng phiên bản, sau đó phát hành Mini App. Khi khởi động, `app` chạy migration tạo bảng `discourse_emojis`. Mỗi phút, `scheduler` kiểm tra thời điểm đồng bộ gần nhất. Khi chưa có dữ liệu hoặc sau 6 giờ, backend gọi `GET /emojis.json` qua HTTP nội bộ và thay danh mục trong một giao dịch. Nếu đồng bộ lỗi, danh mục cũ vẫn dùng được. Để cập nhật ngay sau khi thêm emoji, chạy `php artisan forum:sync-emojis` trong container `app`.

Kiểm tra `GET /api/v1/forum/emojis?page=1` trên backend. Mỗi trang có tối đa 56 mục trong `items`. Dùng `groups` để lọc theo `group`, `q` để tìm tên và `more` để biết còn trang tiếp theo hay không. Nếu nhận `emoji_sync_pending`, kiểm tra dịch vụ `scheduler`, kết nối nội bộ và kết quả lệnh đồng bộ. Mini App vẫn có các biểu cảm nhanh trong lúc chờ.

Khi DiscourseConnect tắt, đặt `DISCOURSE_MINIAPP_MODE=api`. Trong **Kết nối Discourse**, lưu API key **Chỉ đọc** cho tài khoản quản trị cùng **API Username**. Worker dùng khóa này để xác minh tài khoản theo ID và tra cứu liên kết cũ. Giữ cùng URL diễn đàn ở **Kết nối Discourse** và **Discourse Mini App**. Backend dùng lại `discourse_user_contacts` cho tài khoản đã liên kết.

Tạo thêm API key **Dạng hạt** cho cùng API Username. Chọn `users → create` để gọi `POST /users.json` và `groups → manage_groups` để thêm thành viên. Nếu giới hạn quyền theo tham số, điền `id` bằng ID của nhóm `visitor`. Lưu khóa mới vào **Dockhand → Environment → `DISCOURSE_PROVISION_API_KEY`** dưới dạng **Secret**, rồi deploy lại `app` và `forum-worker`. Khi biến này để trống, hai thao tác tiếp tục dùng khóa đã lưu trong **Kết nối Discourse**.

Để thêm cư dân, tạo khóa Dạng hạt riêng cho cùng API Username có quyền quản lý nhóm cu-dan. Chọn `groups → manage_groups`, giới hạn `id` bằng `group.id` tại `/groups/cu-dan.json`. Lưu Secret `DISCOURSE_RESIDENT_API_KEY` rồi deploy lại app. Nếu bỏ trống, app dùng khóa cấp tài khoản hoặc khóa Kết nối Discourse như trước. Khi bị từ chối, app không thử lại với khóa khác.

Sau khi cư dân đồng ý chia sẻ hồ sơ Zalo, worker cấp tài khoản để tương tác trong Mini App. Nếu hồ sơ chưa có email cá nhân đã xác minh, backend dùng địa chỉ hệ thống riêng thuộc `zalo.invalid` cho Discourse. Danh tính cư dân được xác minh bằng Zalo. Số điện thoại là quyền tùy chọn. Chính sách đăng ký và duyệt của Discourse vẫn áp dụng, bao gồm các giới hạn miền email nếu diễn đàn có cấu hình. Chế độ `zalo` tiếp tục dùng `POST /admin/users/sync_sso` khi DiscourseConnect được bật.

Tạo nhóm tùy chỉnh `visitor` trong **Discourse → Nhóm → Nhóm mới** nếu cần phân nhóm cư dân đăng ký từ Mini App. Worker dùng `GET /groups/visitor.json` để tìm nhóm và `PUT /groups/{id}/members.json` để thêm tài khoản mới theo ID. Nhật ký hiển thị ID đã xác nhận để quản trị viên phân biệt lỗi tạo tài khoản và lỗi gán nhóm. Nếu cần duyệt thủ công, dùng hàng đợi duyệt trong Discourse hoặc API `PUT /admin/users/{id}/approve.json` với quyền quản trị phù hợp.

### Liên kết tài khoản các hệ thống

Bảng `service_account_links` lưu ID tài khoản theo `user_id`, dịch vụ và máy chủ. Zalo tiếp tục dùng `external_identities` với cùng `user_id`. Migration nhập liên kết Discourse sẵn có từ `discourse_user_contacts`.

Để đồng bộ Authentik từ Mini App, bật `AUTHENTIK_PROVISION_USERS=true` và kiểm tra URL cùng API token ở **Admin Laravel → Kết nối Authentik**. Worker kiểm tra tài khoản khi cư dân đã đồng ý mở Mini App hoặc gửi lại yêu cầu đồng bộ hồ sơ. Khi Authentik xác nhận tài khoản cũ đã bị xóa, worker tạo lại tài khoản external rồi cập nhật ID, với cùng danh tính Zalo. Tài khoản Authentik bị vô hiệu hóa vẫn giữ nguyên trạng thái.

Để đăng bình luận và thả tim dưới tên cư dân bằng API mặc định của Discourse, tạo một khóa riêng với **Cấp độ người dùng → Tất cả người dùng (All Users)** và **Phạm vi → Toàn cầu (Global)**. Luồng này gọi `POST /posts.json` và `POST /post_actions.json` bằng tên từng cư dân. Đặt khóa vào **Dockhand → Environment → `DISCOURSE_INTERACTIONS_API_KEY`** dưới dạng **Secret** rồi triển khai lại `forum-worker` để container nhận biến mới. [Tài liệu API Discourse](https://docs.discourse.org/)

Nhật ký lỗi quyền `401/403` hiển thị phương thức, đường dẫn API và nguồn khóa. `interactions` là khóa trong `DISCOURSE_INTERACTIONS_API_KEY`. `connection` là khóa trong **Kết nối Discourse**, được dùng khi biến trên để trống.

Đặt `DISCOURSE_MIN_COMMENT_LENGTH` bằng giá trị **Min post length** của Discourse nếu diễn đàn dùng mức khác mặc định 20 ký tự. Mini App kiểm tra giới hạn này cho bình luận chỉ có chữ và emoji. Với ảnh, Discourse kiểm tra toàn bộ bài sau khi worker thêm Markdown.

### Cập nhật bình luận có ảnh

1. Để các tác vụ cũ hoàn tất. Triển khai backend và chờ migration `2026_12_13_000001_create_forum_comment_images` thành công. Cập nhật cả hai bản sao `forum-worker` cùng phiên bản trước khi phát hành Mini App. Worker cũ có thể bỏ qua ảnh.
2. Kiểm tra quyền trả lời của nhóm và quyền tải ảnh với API tương tác trên Discourse. Worker gọi `POST /uploads.json` với `upload_type=composer` dưới tài khoản cư dân. Mini App nhận tối đa 3 ảnh JPG, PNG, GIF hoặc WebP, mỗi ảnh tối đa 3 MB, chiều rộng và cao tối đa 8192 px. Giới hạn của diễn đàn có thể thấp hơn.
3. Thử bình luận chữ, ảnh không chú thích và trả lời có ảnh trên tài khoản cư dân. Đóng rồi mở lại bài, kiểm tra ảnh, avatar, số phản hồi và xem từ tài khoản khác. Bài chờ duyệt chỉ hiện công khai khi Discourse cho phép. Kiểm tra lỗi tại **Nhật ký tương tác diễn đàn**.

PostgreSQL giữ ảnh tạm đã mã hóa cùng yêu cầu trong hàng đợi. Khi tải ảnh thành công, worker xóa dữ liệu ảnh tạm và giữ đường dẫn ngắn để thử lại. Các bản ghi đi kèm được xóa theo nhật ký sau 3 ngày. Redis dùng chung giữa app và worker lưu các ID mới, dữ liệu công khai và phiên bản trang bình luận. Cần giữ cùng cấu hình Redis và APP_KEY.

### Lưu nội dung Mini App

Khi chưa cấu hình R2, **Admin Laravel → Chỉnh giao diện Mini App** lưu chữ, logo, ảnh nền và ảnh slide vào cơ sở dữ liệu. Bản triển khai chạy migration để tạo bảng lưu nội dung. Mini App đọc các thay đổi qua API khi tải trang chủ.

Khi dùng R2, tạo một bucket riêng tư và thông tin xác thực S3 có quyền **Object Read & Write** giới hạn ở bucket đó. Thêm các biến dưới đây trong **Environment** của stack Laravel. Đánh dấu hai biến chứa khóa là **Secret**.

| Biến | Giá trị |
| --- | --- |
| `R2_ENDPOINT` | S3 API endpoint hiển thị trong Cloudflare, ví dụ `https://<account-id>.r2.cloudflarestorage.com` |
| `R2_BUCKET` | Tên bucket |
| `R2_ACCESS_KEY_ID` | Access Key ID của bucket |
| `R2_SECRET_ACCESS_KEY` | Secret Access Key của bucket |

Bật **Build images on deploy** và triển khai lại stack. Laravel ghi các lần lưu mới vào `miniapp/v1/` trong bucket. Với bucket mới, cấu hình và ảnh đã lưu trong cơ sở dữ liệu vẫn hiển thị. Ảnh cũ tiếp tục được đọc từ cơ sở dữ liệu khi chưa có bản sao trong bucket.

Mini App dùng nội dung mặc định nếu chưa có bản lưu hoặc API không phản hồi. Tài khoản và cấu hình SSO dùng PostgreSQL. Phiên và vé đăng nhập dùng Redis.

[Tài liệu Dockhand về Git Stack](https://dockhand.pro/manual/#git-integration)

## Nếu build dừng ở bước Composer

Dockerfile giữ cache các gói đã tải và thử lại tối đa hai lần khi Composer trả mã `100`. Nếu lỗi lặp lại, tìm dòng lỗi đầu tiên trong log build, phía trên `exit code: 100`. Dòng đó cho biết URL tải gói và chi tiết lỗi như DNS, timeout, chứng chỉ TLS hoặc HTTP `403`/`429`.

Để lấy log đầy đủ khi build bằng CLI trên máy chủ Docker, chạy từ thư mục chứa Compose.

```sh
docker compose --env-file env.docker --progress plain build app
```

## Chạy bằng Docker Compose CLI

Dùng `env.docker` hiện có, hoặc tạo từ `env.docker.example` và điền các giá trị bắt buộc.

Kiểm tra `docker network inspect diamonda6_net` trên Docker host. Nếu chạy local và chưa có mạng này, tạo bằng `docker network create diamonda6_net` trước khi chạy stack.

```sh
docker compose --env-file env.docker config --quiet
docker compose --env-file env.docker up -d --build --remove-orphans --wait --wait-timeout 180
docker compose --env-file env.docker ps
```

Với cấu hình local mặc định, kiểm tra tại `http://127.0.0.1:8443/up`.

## Nút đăng nhập Zalo trên Discourse Web

Dùng nút OAuth2 Basic của Discourse, đặt nhãn Đăng nhập bằng Zalo. Discourse khởi tạo state và tự cấp cookie sau khi xác minh thông tin. Không gắn liên kết tĩnh tới /session/sso hoặc /auth/discourse/zalo. URL ủy quyền cần các tham số do diễn đàn sinh ra. Không đổi URL DiscourseConnect hay cấu hình OIDC hiện hành của quản trị viên.

### Backend

- Đặt DISCOURSE_ZALO_CLIENT_SECRET bằng secret ngẫu nhiên riêng tối thiểu 32 ký tự trong Dockhand và Discourse. Không dùng lại APP_KEY hoặc API key. Dùng cache dùng chung hỗ trợ khóa, ví dụ Redis. Deploy lại backend.
- Giữ ZALO_APP_ID, ZALO_APP_SECRET và callback ZALO_REDIRECT_URI tại https://HOST-LARAVEL/auth/zalo/callback. Bật AUTHENTIK_PROVISION_USERS và cấu hình API Authentik cho phép tìm, tạo tài khoản. Không yêu cầu giao diện Authentik.
- Kết nối Discourse phải trỏ đúng origin HTTPS của diễn đàn. Cần quyền tra cứu ID, email, thông tin tài khoản, cấp tài khoản, nhóm visitor nếu có, sửa tên và tải avatar. Dùng cùng cấu hình DISCOURSE_PROVISION_API_KEY và DISCOURSE_INTERACTIONS_API_KEY với Mini App.
- Quyền truy cập luồng này dựa trên Zalo OAuth và tài khoản Authentik hoạt động. Các chính sách đăng nhập tương tác của Authentik như MFA không chạy ở đây. Tài khoản quản trị, điều hành và liên kết xung đột bị từ chối.

### Discourse OAuth2 Basic

Thay HOST-LARAVEL bằng host backend của môi trường. Kiểm tra trước khi bật nếu OAuth2 Basic đang dùng cho một nhà cung cấp khác hoặc DiscourseConnect đang bắt buộc toàn diễn đàn. Giữ đường đăng nhập quản trị hiện tại.

| Cài đặt | Giá trị |
|---|---|
| oauth2_enabled | true |
| oauth2_button_title | bằng Zalo |
| oauth2_client_id | discourse-zalo |
| oauth2_client_secret | cùng giá trị DISCOURSE_ZALO_CLIENT_SECRET |
| oauth2_authorize_url | https://HOST-LARAVEL/auth/discourse/zalo |
| oauth2_token_url | https://HOST-LARAVEL/api/v1/discourse/zalo/token |
| oauth2_token_url_method | POST |
| oauth2_user_json_url | https://HOST-LARAVEL/api/v1/discourse/zalo/userinfo |
| oauth2_user_json_url_method | GET |
| oauth2_fetch_user_details, oauth2_send_auth_header | true |
| oauth2_json_user_id_path | id |
| oauth2_json_username_path | username |
| oauth2_json_name_path | name |
| oauth2_json_email_path | email |
| oauth2_json_avatar_path | avatar_url |
| oauth2_email_verified | true chỉ cho provider này sau khi kiểm tra ánh xạ email trên staging |
| oauth2_overrides_email, oauth2_allow_association_change, oauth2_debug_auth | false |

Callback cố định theo origin Discourse, ví dụ https://forum.alnataplus.com/auth/oauth2_basic/callback. Backend đối chiếu email đã xác minh hoặc bí danh nội bộ @zalo.invalid với đúng ID tài khoản qua API. Bí danh chỉ dùng liên kết danh tính, không phải hộp thư nhận email. Không nhận email do trình duyệt truyền vào. Không đặt token trong query string. Mã dùng một lần trong 90 giây, Bearer token cho userinfo có hiệu lực 120 giây.

### Nghiệm thu staging

1. Bấm nút OAuth2 của Discourse trong cửa sổ riêng tư. Chỉ thấy Zalo và diễn đàn. Kiểm tra cookie phiên bằng cách tải lại diễn đàn.
2. Đăng nhập lại cùng Zalo. Kiểm tra ID Authentik, ID Discourse, tên và ảnh. Thử cả tài khoản Mini App đã có. Nếu mất ảnh, kiểm tra quyền uploads và avatar của API Key tương tác.
3. Kiểm tra từ chối khi tài khoản bị khóa, quyền quản trị hoặc sai liên kết. Không đưa secret, mã OAuth, email thật hoặc token vào log.
4. Chạy php -d extension=pdo_sqlite vendor/bin/phpunit --filter test_forum_button trong backend. Test dùng HTTP giả lập. Khi cần hoàn tác, tắt riêng nút OAuth2 Zalo và giữ các đường đăng nhập cũ.

Tham khảo [Discourse OAuth2 Basic](https://meta.discourse.org/t/discourse-oauth2-basic/33879).

## Cố định IP nguồn GLPI sau mỗi lần deploy

Dockhand staging dùng mạng external `diamonda6_net` (`172.20.0.0/16`). Trước khi sửa, app ở 172.20.0.3 nhưng scheduler đổi sang 172.20.0.11 sau deploy; GLPI giới hạn dải cũ nên trả `ERROR_NOT_ALLOWED_IP`. Không đổi token hay URL GLPI, không mở toàn subnet cho API.

- Compose cố định IP của `app` và `scheduler` lần lượt bằng `BRIDGE_APP_FIXED_IP=172.20.0.250`, `BRIDGE_SCHEDULER_FIXED_IP=172.20.0.251`. Hai IP này chưa được sử dụng tại lần kiểm tra staging 24/12/2026; dành riêng cho stack này, kiểm tra lại trước khi triển khai. Worker diễn đàn chạy nhiều replica vẫn dùng IP động, không gán chung IP.
- GLPI API client "MiniApp Laravel": cập nhật một lần dải IP cho phép từ 172.20.0.250 đến 172.20.0.251, giữ nguyên App-Token, User Token và quyền. Cần BQL/IT có quyền sửa cấu hình GLPI. Không cho phép toàn dải 172.20.0.0/16.
- `diamonda6_net` phải là mạng bridge có subnet được cấu hình rõ ràng, chứa các IP đã chọn. Nếu chạy local với subnet khác, đặt IP phù hợp hoặc đặt rõ cả hai biến bằng chuỗi rỗng để Docker cấp IP động. Nếu mạng hiện tại không hỗ trợ IP tĩnh, không xóa/tạo lại mạng đang dùng chung; phối hợp IT để bố trí subnet/network có IPAM phù hợp.
- Triển khai stack backend sau khi lưu cấu hình. Kiểm tra địa chỉ hai container trong Dockhand rồi chạy `php artisan minicrm:check-glpi` trong mỗi container app/scheduler. Sau khi cả hai kết nối thành công, scheduler tự đồng bộ định kỳ các request đang queued; có thể chạy `php artisan minicrm:sync-glpi` để xử lý ngay. Không xóa request cũ, không retry mù với uncertain_create_ticket.

## GLPI REST API nội bộ

Stack a6a-glpi và backend mini-app-a6a cùng tham gia mạng diamonda6_net. Cấu hình môi trường Dockhand stack mini-app-a6a:

- GLPI_BASE_URL=http://glpi_web (HTTP nội bộ; nếu GLPI được cài tại /glpi thì thêm /glpi vào URL).
- GLPI_PUBLIC_BASE_URL=https://<domain-glpi> (tùy chọn, dùng cho nút mở cấu hình API bằng trình duyệt).
- GLPI_USER_TOKEN và GLPI_APP_TOKEN (App-Token nếu API client yêu cầu), nhập trong Environment của Dockhand (đánh dấu Secret) hoặc `.env`/`env.docker` khi chạy local. Không nhập token tại Admin.
- GLPI_SSO_URL, GLPI_ZALO_LOGIN_URL và GLPI_ZALO_HANDOFF_KEY dùng riêng cho đăng nhập, không thay bằng URL nội bộ.

GLPI: bật REST API V1, cho phép đăng nhập bằng External token, cấp tài khoản API quyền tối thiểu cần thiết và giới hạn API client theo mạng/IP của backend. Không cần publish cổng GLPI ra Internet. Backend chỉ chấp nhận URL HTTP production của GLPI khi trùng chính xác GLPI_BASE_URL; các dịch vụ khác giữ nguyên yêu cầu HTTPS.

GLPI REST API chỉ đọc biến môi trường; bản ghi GLPI cũ trong database được giữ nguyên nhưng không còn được sử dụng, kể cả khi biến môi trường để trống. Admin > Kết nối dịch vụ > GLPI chỉ xem URL và trạng thái cấu hình, kiểm tra kết nối; không được lưu hoặc xem token. Sau khi cập nhật Environment, recreate container Laravel (hoặc cập nhật `.env` và làm mới config cache nếu chạy Laravel trực tiếp). Nút Kiểm tra kết nối thực hiện initSession, sau đó killSession; không tạo ticket hoặc ghi dữ liệu GLPI. Thẻ GLPI phân biệt chưa cấu hình, chưa kiểm tra, kết nối thành công và kết nối lỗi; kết quả xác thực lần cuối được giữ trong cache 15 phút và tự hết hiệu lực khi URL hoặc token thay đổi. Cấu hình đăng nhập Mini App (SSO) độc lập, không thay đổi.

Laravel có App\Services\GlpiClient::configured() cho các chức năng server-side sau này: check(), getItem('Ticket', 123), getItems('Ticket', 0, 50). Client đóng session sau mỗi thao tác, sử dụng token chỉ trong header, không đi theo redirect và không đưa nội dung lỗi upstream/secret ra UI. Chưa cung cấp API public cho Mini App hoặc thao tác ghi dữ liệu GLPI.


### GLPI High-Level API (Legacy REST API tắt)

Nếu GLPI đã tắt **Enable Legacy REST API**, không gọi `apirest.php/initSession`. Trong GLPI Setup → OAuth Clients tạo một OAuth Client cho backend, bật Password Grant và scope `api`, cấp tài khoản dịch vụ quyền tối thiểu đọc Custom Assets và các tác vụ ticket thực sự được phép. Cấu hình tại Dockhand Environment (secret cho mật khẩu và client secret):

```dotenv
GLPI_API_VERSION=v2
GLPI_HL_VERSION=3.0
GLPI_HL_PROFILE_ID=
GLPI_BASE_URL=http://glpi_web
GLPI_OAUTH_CLIENT_ID=
GLPI_OAUTH_CLIENT_SECRET=
GLPI_OAUTH_USERNAME=
GLPI_OAUTH_PASSWORD=
```

Nếu tài khoản đã được gán profile riêng nhưng vẫn lỗi HTTP 403, đặt `GLPI_HL_PROFILE_ID` bằng ID profile đã được cấp hợp lệ (ví dụ `9`), và `MINICRM_GLPI_ENTITY_ID` đúng entity chứa căn hộ. Không cấp Super-Admin hoặc mở quyền recursive để thử lỗi. Sau khi triển khai, chạy `php artisan minicrm:check-glpi-apartments` trong container app để kiểm tra tối đa 1 bản ghi, không ghi dữ liệu. Thông báo 403 có mã lỗi GLPI đã lọc (nếu có), profile và entity; không hiển thị token, secret, mật khẩu hoặc nội dung căn hộ.

`GLPI_API_VERSION=v2` là chế độ High-Level/OAuth, `GLPI_HL_VERSION` là phiên bản endpoint thực tế từ Swagger của GLPI (ví dụ `3.0` hoặc `2.3`). Không tự fallback về legacy hoặc bật API legacy. Không điền secret vào code, Admin hay chat. Redeploy app, worker và scheduler để nhận ENV. Kiểm tra kết nối tại Backend Admin, sau đó Clone tất cả căn hộ trong MiniCRM.

API V2/V3 không phải mọi phiên bản đều có route `GET/POST /Assistance/Ticket/{id}/Item`. Nếu Swagger không công bố endpoint ghi liên kết, MiniCRM vẫn gửi ticket bằng tài khoản dịch vụ, danh mục ITIL đã cấu hình và mã căn hộ/tài sản trong nội dung. Cột Admin phân biệt rõ chưa gắn Asset qua API; không đánh dấu đã liên kết nếu GLPI chưa xác nhận. Khi endpoint có hỗ trợ, vẫn kiểm tra mapping và entity trước khi gắn. Xác minh căn hộ và cấp thẻ được BQL duyệt tại MiniCRM, đồng bộ trạng thái GLPI High-Level; không gọi TicketValidation không được GLPI hỗ trợ. Legacy V1 vẫn giữ quy trình riêng.

**Bàn giao MiniCRM/Helpdesk — một tài khoản GLPI dùng chung**

Dùng OAuth username hiện có của backend, không tạo tài khoản cho từng cư dân. Thiết lập trong Dockhand (không đưa mật khẩu vào chat hoặc repo):

```dotenv
GLPI_API_VERSION=v2
MINICRM_GLPI_ENABLED=true
HELPDESK_ENABLED=true
HELPDESK_REQUESTER_MODE=service
MINICRM_GLPI_APPROVER_ID=0
```

`MINICRM_GLPI_APPROVER_ID=0` dùng ID người dùng thực của OAuth đã xác thực. Có thể giữ ID người dùng chính xác đã cấu hình nếu muốn khóa chặt danh tính. Đây không phải ID profile 9. Giữ nguyên OAuth secrets, profile, entity, danh mục ITIL và cấu hình unlink của hệ thống. Sau khi redeploy app/worker/scheduler, chạy:

```sh
php artisan config:clear
php artisan minicrm:check-glpi
php artisan minicrm:sync-glpi
```

Ticket cũ lỗi đúng do thiếu endpoint Asset/Approval (chưa POST) được đưa lại vào hàng chờ tự động. Ticket đã có GLPI ID không tạo mới; trường hợp POST không rõ kết quả chỉ đối chiếu theo reference. Có thể bấm **Đồng bộ lại GLPI** tại Admin cho yêu cầu trả căn hoặc nghiệp vụ khác. Không cấp thêm quyền cư dân GLPI.
