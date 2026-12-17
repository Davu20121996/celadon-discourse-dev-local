# Roadmap · Backend và Zalo Mini App

[Trang đầu](README.md) · [Bản đồ chức năng](#ban-do) · [Kiểm thử](#kiem-thu) · [Nhật ký](#nhat-ky)

**Mốc khảo sát 16/12/2026** · Nhánh main · HEAD 3bc69b3 và thay đổi local. Phân công dưới đây theo vai trò đề xuất. Người nhận việc điền tên khi bắt đầu. Chỉ đánh dấu đã phát hành khi có bằng chứng từ đúng môi trường.

## Đợt 1 · Xác nhận chức năng hiện có

Ưu tiên P0 theo phạm vi phát hành. Lỗi nhóm cư dân không chặn một bản chỉ thay nội dung trang chủ. Các việc độc lập có thể thực hiện song song.

| Mã | Ưu tiên · trạng thái | Phụ trách | Việc cần làm và điều kiện hoàn thành |
|---|---|---|---|
| SSO-01 | P1 · API đã thử local | Backend + Discourse | Dùng nút OAuth2 Basic của diễn đàn. Kiểm tra cấp tài khoản qua API, tên, ảnh, cookie và đăng nhập lặp trên staging theo DOCKHAND.md. |
| CD-01 | P0 · Chờ kiểm tra server | Vận hành Discourse + Backend | Xác minh API Username, ID nhóm cu-dan và quyền của DISCOURSE_RESIDENT_API_KEY trên staging. Thêm một tài khoản thử bằng @username và một bằng Excel. Kiểm tra thành viên trực tiếp trong nhóm, không còn 403, nhóm visitor giữ nguyên. |
| WEB-01 | P0 · Chờ kiểm tra Docker | Backend + Vận hành | Đóng gói đúng backend/public/diamond-alnata-plus, đối chiếu với homepage-diamond-alnata-plus. Mở / qua Nginx, kiểm tra hai dạng URL có và không có dấu / cuối, ảnh và CSS tải được. Kiểm tra /login và /admin/login riêng. |
| AD-01 | P1 · Đã thử local | Backend + QA | Tách thay đổi admin khỏi WEB-01. Kiểm tra bản build có backend-admin-tabs.js và view tabs. Trên staging thử tab, menu điện thoại, lỗi validation, lưu và tải lại từng biểu mẫu bằng dữ liệu thử. |
| MA-01 | P1 · Chờ thiết bị | Mini App + QA | Trên Zalo iOS và Android kiểm tra nút liên hệ có và không có bài đích. Mở báo cáo HTML cũ và mới, cuộn đến cuối, đóng và trở lại đúng bài. |
| QA-01 | P1 · Chờ kiểm tra liên thông | QA + Backend + Mini App | Dùng tài khoản thử đăng nhập qua Zalo Mini App và Authentik. Đối chiếu ID Discourse, xác nhận không tạo trùng. Kiểm tra từ chối và đồng ý chia sẻ số, đồng bộ ảnh, phiên hết hạn, bình luận theo quyền và xác định điểm mở GLPI trước khi kiểm tra chuyển phiên. |

## Đợt 2 · Giảm rủi ro khi thay đổi

| Mã | Ưu tiên · trạng thái | Phụ trách | Việc cần làm và điều kiện hoàn thành |
|---|---|---|---|
| CD-02 | P1 · Đề xuất | Backend | Bổ sung kiểm thử Excel có số trùng, 0 và +84, mất số 0, nhiều sheet, không khớp và quá 500 dòng. Hiện chỉ đọc sheet1.xml. Chốt cách báo lỗi khi file có nhiều sheet trước khi mở rộng. |
| QA-02 | P1 · Đề xuất | QA + Vận hành | Tự động chạy PHPUnit, Node và build testing khi có thay đổi. Ghi commit và kết quả riêng cho mỗi phần. Thử một lỗi có chủ đích trên nhánh thử để xác nhận có cảnh báo. |
| MA-02 | P2 · Cần đo | Mini App | Build testing có miniapp-diamond-icon.webp khoảng 2,03 MB. Đo thời gian mở trang và lượng tải thực tế trước khi nén. So sánh logo, độ nét và tốc độ trên cùng thiết bị. |
| DOC-01 | P2 · Đề xuất | Người phụ trách phát hành | Ghi phiên bản backend, phiên bản Zalo, ngày và người xác nhận cho mỗi lần phát hành. Gắn mã việc vào commit để thay các tiêu đề chỉ có dấu chấm. |

<a id="ban-do"></a>
## Bản đồ chức năng và phạm vi cần giữ ổn định

Đường dẫn backend tính từ [backend](backend/), controller nằm ở [app/Http/Controllers](backend/app/Http/Controllers/), service ở [app/Services](backend/app/Services/). Tệp giao diện cư dân tính từ [mini-app/src](mini-app/src/). Cột cuối là hành vi phải kiểm tra lại khi chạm vào phần tương ứng.

| Chức năng | Backend | Mini App | Hành vi cần giữ |
|---|---|---|---|
| Điều hướng admin | resources/views/backend-admin-*, public/backend-admin.css, backend-admin-tabs.js | Không liên quan | Chỉ admin vào được, liên kết cũ mở đúng tab, biểu mẫu lỗi vẫn thấy trường cần sửa |
| Nhập nhóm cư dân | AdminDiscourseRoleController, ResidentImport, DiscourseUserDirectory | Không cần đổi | Chỉ xem trước cho tới khi xác nhận, không chọn số mơ hồ, không tự cấp quyền admin |
| Đăng nhập và hồ sơ | MiniAppAuthController, AuthentikOAuthController, DiscourseConnectController | useResidentSession.js, Profile.jsx, miniapp-api.js | Cùng danh tính, tôn trọng lựa chọn chia sẻ, không tạo tài khoản thứ hai |
| Đăng ký và ghép tài khoản | MiniAppEnrollmentController, MiniAppIdentityLinkController | Profile.jsx, useResidentSession.js | Mã liên kết, xác minh email và trạng thái chờ đúng người |
| Trang chủ, logo, banner | MiniAppContentController, MiniAppDatabase, MiniAppR2 | CommunityHome.jsx, community.js, style.css | Giữ cấu hình ảnh cũ, liên kết và nội dung khi lưu. Đổi nội dung qua admin trước khi sửa mã |
| Chuyên mục và bài viết | PublicForumController, DiscourseMiniAppSettings | Forum.jsx, ForumDiscussion.jsx, community.js | Phân biệt link chuyên mục và bài, giữ phân trang và giới hạn quyền |
| Bình luận, tim, emoji, ảnh | MiniAppForumInteractionController, ForumEmojiController | ForumInteractions.jsx, CommentTools.jsx, EmojiPicker.jsx | Không gửi lặp, hiển thị lỗi đúng quyền, trạng thái gửi khớp nhật ký |
| Tài liệu HTML | HtmlDocumentController, HtmlDocumentPublisher | ForumHtml.jsx, document-webview.mjs | Bản nháp, công khai, liên kết ngoài và nhúng cũ hoạt động đúng |
| Lịch bảo trì | Nguồn bài diễn đàn | MaintenanceCalendar.jsx, calendar.mjs | Đúng ngày, chuyển tháng và mở đúng bài |
| Hỗ trợ GLPI | GlpiSsoController, MiniAppSso | Chưa thấy lời gọi GLPI trực tiếp trong src | Xác định điểm mở hỗ trợ trước khi thử chuyển phiên |
| Trang công khai | routes/web.php, docker/nginx.conf, public/diamond-alnata-plus | Không liên quan | Trang chủ web độc lập với trang chủ trong Zalo |

### Chọn phạm vi sửa

- **Chỉ chỉnh giao diện admin** — giới hạn trong Blade, CSS và JS của admin. Kiểm tra danh sách, quyền truy cập và lưu biểu mẫu. Không cần phát hành lại Mini App khi API giữ nguyên.
- **Chỉ chỉnh giao diện Mini App** — giữ cấu trúc dữ liệu trong [community.js](mini-app/src/community.js) và [miniapp-api.js](mini-app/src/miniapp-api.js). Thử dữ liệu trống, lỗi mạng và thiết bị thật.
- **Đổi API hoặc đăng nhập** — đối chiếu [routes/api.php](backend/routes/api.php) và [routes/web.php](backend/routes/web.php) với bên gọi. Thử Mini App đang phát hành với backend mới trước khi đưa bản Zalo mới lên. Giữ đường lui cho từng phần.
- **Đổi cấu hình** — kiểm tra [Dockhand](DOCKHAND.md) và ghi tên biến cần thay đổi. Tách thay đổi nhóm cư dân khỏi provisioning và tương tác. Không đổi APP_KEY để xử lý lỗi quyền API.

<a id="kiem-thu"></a>
## Kiểm thử trước khi bàn giao

Chạy ở thư mục gốc dự án sau khi đã cài phụ thuộc. Lệnh PHP dưới đây dành cho máy local đang cần bật pdo_sqlite. Nếu đã bật sẵn, bỏ tùy chọn -d.

~~~powershell
Push-Location backend
php -d extension=pdo_sqlite vendor/bin/phpunit
Pop-Location
Push-Location mini-app
node --test tests/*.test.mjs
npm.cmd run build:testing -- --outDir (Join-Path $env:TEMP ("mini-check-" + [guid]::NewGuid()))
Pop-Location
~~~

| Khi sửa | Kiểm thử trọng tâm |
|---|---|
| Admin, cư dân | BackendAdminTest, AdminServiceConnectionTest, DiscourseAdminRoleTest, DiscourseUserDirectoryTest |
| SSO, hồ sơ | AuthentikOAuthTest, AuthentikUserProvisioningTest, MiniAppEnrollmentTest, ZaloMiniAppWebhookTest |
| Trang chủ, tài liệu | ExampleTest, MiniAppContentTest, HtmlDocumentTest, document-embeds.test.mjs |
| Diễn đàn, lịch | PublicForumTest, MiniAppForumInteractionTest, ForumEmojiTest, calendar.test.mjs, comment-images.test.mjs, emoji-catalog.test.mjs |

Node kiểm tra các hàm xử lý dữ liệu. Đăng nhập Zalo, quyền nhóm thật, giao diện WebView và GLPI cần bằng chứng riêng. Nếu có lỗi, ghi tên bài test và so sánh với mốc trước khi sửa.

<a id="nhat-ky"></a>
## Nhật ký thay đổi

| Ngày | Phần · mốc Git | Thay đổi | Xác nhận tiếp theo |
|---|---|---|---|
| 17/12/2026 | SSO-01 · Backend | Zalo Web qua OAuth2 Basic. Cấp tài khoản bằng API Authentik và Discourse, giữ nguyên Mini App. | 120 kiểm thử local đạt. Chờ kiểm tra staging và gắn nút. |
| 16/12/2026 | WEB-01 · local | Viết lại nội dung trang Diamond, nền sáng và ảnh WebP. Chỉ sửa backend/public/diamond-alnata-plus. Giữ bản này khi đóng gói. | Chrome 320–1366 px, ExampleTest đạt. Chờ kiểm tra Docker |
| 16/12/2026 | Backend · local | Thu gọn admin, thêm tab, menu mobile. Trang chủ Diamond đang được chỉnh riêng | AD-01, WEB-01 |
| 16/12/2026 | Backend · 3e29546, ed1da77, 7f8ad53 | Import, khóa nhóm riêng, tách quản trị tài khoản thành ba mục | CD-01, CD-02 |
| 15/12/2026 | Mini App · 813f7be, e72c1ba | Nút liên hệ dạng biểu tượng và xử lý báo cáo nhúng cũ | MA-01 |

**Mốc kiểm thử 16/12/2026** — backend đạt 119/119 kiểm thử, Mini App đạt 17/17 kiểm thử và build testing thành công. Dữ liệu local không xác nhận trạng thái production.

### Mẫu cập nhật cho lần sau

Sao chép dòng dưới vào nhật ký sau mỗi thay đổi. Cập nhật cả trạng thái của mã việc ở đầu trang. Khi hoàn tác, ghi phiên bản đã khôi phục và kiểm tra lại hành vi liên quan.

~~~text
Ngày | Mã việc · người nhận · commit | Backend thay đổi gì | Mini App thay đổi gì | Test và môi trường | Việc còn lại · phiên bản có thể khôi phục
~~~
