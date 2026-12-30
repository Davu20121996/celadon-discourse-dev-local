# QA Center — Manual test trên giao diện thật

## QA Automation (2026-12-30)

- `/admin/qa-center/automation`: chạy 16 kiểm tra tự động chỉ đọc bằng tài khoản backend admin hiện tại. 9 màn Admin render trong cửa sổ riêng cùng origin, 3 API kiểm tra JSON tối thiểu, 4 phép kiểm tra server (DB, xác thực GLPI, đọc một căn hộ, khả năng gắn asset theo API). Cho phép popup, giữ trang mở trong lúc chạy. Nếu ngắt, mở đợt cũ để tiếp tục các ca chưa chạy. Mỗi đợt mới có snapshot và kết quả riêng, không ghi vào bảng/manual cases. Không tự tạo ticket hoặc cập nhật dữ liệu thật. Pass của một check không đảm bảo toàn bộ nghiệp vụ qua màn hình đó.
- `node qa-local.mjs` (từ root project): chạy bộ regression Laravel chọn lọc trên SQLite in-memory với HTTP ngoài giả lập bị chặn, các test Node Mini App; yêu cầu PHP CLI có PDO SQLite, Composer dependencies dev và Node. Tạo `qa-local-report.json` chỉ chứa số test/assertion/trạng thái, không chứa exception/log/token. Import JSON trên QA Automation để lưu kết quả local. Không chạy script này trong container production. Không gửi báo cáo local lên staging nếu build không tương ứng.
- `node qa-android.mjs "Testing version"`: thử smoke điều hướng Diễn đàn, Quyền riêng tư, Yêu cầu của tôi trên một thiết bị Android QA thật. Cần Android platform tools (ADB), đúng một điện thoại được cấp quyền USB debugging, đã mở Zalo Mini App Testing, đã xử lý consent và popup; runner chỉ bấm khi thấy đủ thanh điều hướng và đúng một nút accessibility trong Zalo. Không lưu XML/raw ảnh, không nhập thông tin cư dân, không bấm theo tọa độ đoán. Nếu không có ADB, không có thiết bị hoặc WebView không expose accessibility, ghi Blocked. Import `qa-android-report.json`; chưa có kiểm thử iOS tự động. Không dùng smoke này thay cho test SDK/FaceID/GLPI nghiệp vụ.
- Deploy source mới và chạy migration bình thường (không reset DB); `QA_CENTER_ENABLED=true` hiện có là đủ. Các kiểm tra tự động được gắn nhãn theo nguồn (UI thật, API, server, báo cáo local/Android); báo cáo nhập không được xác minh lại trên server. Không bật fixtures trên DB chung. Chỉ test ghi dữ liệu trên database/GLPI QA cô lập và xác nhận kết quả thủ công trong run P0.

## Kế hoạch bàn giao UI (ưu tiên P0)

- Dashboard hiển thị tổng hợp Admin, Mini App và hệ thống tích hợp theo 55 màn hình/nhóm UI. Kho ca gồm 282 ca: 260 ca trước đó (đã cập nhật một số bước không còn đúng) và 22 ca P0 mới trong `Data/release.json`. Các run cũ giữ nguyên snapshot; không chuyển kết quả cũ thành Pass cho bản mới.
- Chọn **Test nhanh Admin + GLPI** (10 ca, dự kiến 99 phút) hoặc **Test nhanh Zalo thật** (12 ca, dự kiến 113 phút/thiết bị) trong form tạo đợt. Test Android và iOS bằng hai run riêng; thời gian không bao gồm setup/sửa lỗi/chờ đồng bộ. Nếu có ba tester chạy song song, dự kiến khoảng 2–3 giờ cho vòng đầu và ghi nhận lỗi, cộng thời gian retest/sửa lỗi. Nếu một tester chạy tuần tự, riêng các ca dự kiến 325 phút.
- Chuẩn bị tài khoản QA chưa liên kết, chủ hộ, đồng sở hữu, khách thuê ủy quyền và cư dân. Có thể dùng tài khoản QA khác nhau cho các vai trò trên căn cô lập; không nâng quyền người dùng thật. Chuẩn bị căn/thẻ/ticket/bài viết QA và phân chia đối tượng riêng giữa các tester để tránh ghi đè.
- Admin/GLPI: mở staging trên Edge/Chrome. Mini App: mở VS Code tại `mini-app`, dùng `npm run start` để xem UI trình duyệt; để kiểm tra Zalo SDK thật, dùng Zalo CLI với tài khoản có quyền deploy Testing và cấu hình staging, chạy `npm run deploy:testing` rồi quét QR bằng Zalo trên Android/iOS. Không dùng preview browser thay cho kết quả SDK, OTP/consent, nhận lời mời, camera hoặc FaceID. Không deploy production.
- Ghi lại build/phiên bản, thiết bị, vai trò, mã dữ liệu QA, kết quả Pass/Fail/Blocked/N/A và ảnh đã ẩn dữ liệu nhạy cảm. Cần đối chiếu ticket ID, status, asset và quyền đọc/bình luận ở hệ thống đích. Không đánh Pass nếu lỗi đồng bộ hay API không hỗ trợ route cần thiết. Sau khi sửa, retest luồng lỗi và luồng phụ thuộc trên build mới. Mọi P0 bắt buộc phải Pass, trường hợp N/A cần thống nhất phạm vi. Các ca còn lại vẫn cần regression theo rủi ro.

## Phạm vi hiện tại

- URL `/admin/qa-center` trong Admin Laravel, dùng session `backend_admin` và CSRF. Có feature flag mặc định tắt, không cấp quyền QA cho tài khoản cư dân. Người vận hành sử dụng tài khoản backend admin đang được phép; chưa có role Tester/QA Leader riêng.
- 260 ca trong `Data/cases.json`: 72 ca chi tiết MiniCRM, 60 ca bổ sung thẻ/FaceID/popup, 78 ca cũ (prefix `OLD-CRM-*` để không trùng ID), 50 ca UI bổ sung từ menu và màn hình hiện có. Scope chính 182, scope UI 50, legacy 78, all 260. Nguồn và ghi chú cũ được giữ, mọi ca nhập từ tài liệu cũ cần đối chiếu nghiệp vụ; không lấy kết quả o/x thành Pass hiện tại.
- Kho test case theo module, phiên kiểm thử có build, thiết bị, tester, dữ liệu QA, kết quả và lịch sử nhiều lần thực hiện. Danh mục JSON được snapshot vào DB cho từng run. Thêm ca mới bằng việc sửa `Data/cases.json` (key duy nhất), tạo đợt mới để kiểm thử phiên bản mới. Không có editor danh mục trong MVP.
- `Data/screens.json` khai báo 50 màn hình/nhóm UI từ route, chuyên mục và admin menu hiện tại. Báo cáo mỗi run liệt kê ca đã chọn, thiếu, chưa test, Pass/Fail/Blocked/N/A của từng màn hình; một ca có thể liên quan nhiều màn hình. Khi thêm màn hình, cập nhật manifest và map ID ca. Đây là inventory thủ công, không tự crawl giao diện để phát hiện màn hình mới.
- Mỗi ca có nút mở Admin thật, hoặc URL Mini App/GLPI/Discourse testing do người triển khai cấu hình. Với Zalo SDK phải mở bản testing trên điện thoại thật; không nhúng iframe, không simulate Zalo, không bypass đăng nhập. Tester thực hiện các thao tác ở cửa sổ/thiết bị đích và tích checklist tại QA Center. Pass/Fail bắt buộc xác nhận thực hiện UI thật; Pass bắt buộc hoàn thành từng bước. Ca cần kiểm tra API hoặc đồng bộ vẫn phải thực hiện thêm đối chiếu đó; UI không tự chứng minh quyền backend.
- Fail và Blocked lọc được để retest, ghi chú lỗi / mã ticket QA. Lưu ảnh dưới 2 MB (PNG/JPEG/WebP), che thông tin nhạy cảm trước upload, không công khai ảnh. Không tích hợp tạo GLPI ticket cho lỗi QA, không lưu video. Export CSV trạng thái mới nhất; lịch sử các lần xem tại từng ca.
- Dữ liệu nghiệp vụ QA: gợi ý tài khoản/căn hộ, và **tùy chọn** tạo 7 căn Inactive trống có prefix `QA-R<run>-` trong DB testing cô lập. Không tạo Zalo user giả, không gán quyền/Active tự động, không tạo thẻ/ticket/phiếu, không có chức năng xóa/reset dữ liệu vận hành. Gán tài khoản Zalo QA thật, điều kiện thẻ/parking/vote/lời mời qua Admin/QAs, ghi lại ID QA của đợt. Không được test thay đổi hệ thống toàn cục trên staging dùng chung.

## Bật trên staging

Thêm vào Environment của stack staging (không bật production):

```env
QA_CENTER_ENABLED=true
QA_CENTER_ISOLATED_FIXTURES=false
QA_CENTER_MINI_APP_URL=
QA_CENTER_GLPI_URL=
QA_CENTER_FORUM_URL=
```

Điền link HTTPS bản Testing chính xác từ Zalo, GLPI và Discourse **testing** (không gán mặc định URL production). Nếu chưa có link thì mở app thật qua Zalo bằng thiết bị QA, màn hình runner vẫn dùng được. Chỉ bật `QA_CENTER_ISOLATED_FIXTURES=true` trên database cô lập, không phục vụ cư dân; mỗi lần tạo căn yêu cầu xác nhận điều kiện cô lập. Khi triển khai source, chạy migration như thông lệ và làm mới config cache nếu bật (không chạy `migrate:fresh`). Không cần chỉnh DB kết nối hiện tại.

## HTTP routes

Tất cả dưới `/admin/qa-center`, server-rendered Blade + form (không REST API công khai):

| Method | Route | Ý nghĩa |
|---|---|---|
| GET | `/` | Dashboard và tạo đợt |
| GET | `/catalog` | Kho ca, lọc q/module |
| POST | `/runs` | Tạo đợt, snapshot ca |
| GET | `/runs/{run}` | Tiến độ và lọc trạng thái/module |
| POST | `/runs/{run}/fixtures` | Chỉ khi cho phép: 7 căn QA Inactive, idempotent |
| GET | `/runs/{run}/cases/{case}` | Runner, checklist và lịch sử |
| POST | `/runs/{run}/cases/{case}` | Thêm kết quả mới, kiểm tra revision và run/case, CSRF |
| GET | `/runs/{run}/export` | CSV trạng thái mới nhất |
| GET | `/evidence/{evidence}` | Ảnh riêng cho admin đang đăng nhập |

Tables: `qa_runs`, `qa_run_cases` (snapshot), `qa_results` (append-only), `qa_evidences`, `qa_fixtures`. Không sửa bảng CRM ngoài thao tác tạo fixture Inactive opt-in. Không thu thập token, mật khẩu, FaceID hay dữ liệu cư dân thật trong ghi chú/bằng chứng.

## Kiểm thử

`php artisan test --filter=QaCenterTest` (PHP CLI cần PDO SQLite nếu dùng phpunit.xml mặc định). Feature test kiểm tra import, auth, flag, HTML render, Pass không đủ bước, retest, snapshot, CSV, ảnh riêng, idempotency của fixture. Kiểm thử trực tiếp Mini App Zalo thật và GLPI trên staging cần tester/thiết bị/tài khoản QA; không tính feature test này là kết quả chạy 260 ca nghiệp vụ.

## Nghiệm thu thủ công

1. Bật staging, đăng nhập Admin, mở QA Center; tạo run theo build và thiết bị.
2. Chọn scope UI (50 ca) hoặc danh mục chính; chuẩn bị tài khoản/căn QA thật. Ca cũ không còn phù hợp cần chọn Không áp dụng và giải thích.
3. Mở runner và thao tác thực tế trên UI Admin hoặc điện thoại Zalo. Tích từng bước, ghi quan sát, chọn Pass/Fail/Blocked/Không áp dụng, lưu và test tiếp.
4. Lọc Fail/Blocked, developer đối chiếu lỗi và tester retest; kết quả cũ được giữ. Tạo run riêng cho build mới, iOS/Android hoặc Web.
5. Xuất báo cáo, kiểm tra số lượng chưa test theo module. Chỉ nghiệm thu sau khi đủ thiết bị/vai trò và mọi ca bắt buộc được đối chiếu; tiến độ không đồng nghĩa độ bao phủ tuyệt đối.
