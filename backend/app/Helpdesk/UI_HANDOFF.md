# Helpdesk - UI handoff và vận hành (24/12/2026)

Module riêng cho Zalo Mini App, dùng DB Laravel hiện có. GLPI REST API V1 là nguồn chính của ticket, xử lý và trao đổi. Không sửa workflow hay bảng nghiệp vụ MiniCRM. Giao diện mobile mang style Mini App, không nhúng GLPI.

## Trạng thái

- Đã có catalog hai loại (Incident / Service Request), form danh mục, mức khẩn, vị trí chung hoặc căn hộ được cấp quyền, tiêu đề và mô tả.
- Đã có danh sách ticket do chính tài khoản tạo qua module, tìm kiếm/lọc/phân trang, số yêu cầu chưa xong (cache), chi tiết và phản hồi công khai. Tab tổng yêu cầu không dùng số hoặc dữ liệu demo.
- Backend kiểm tra Zalo Bearer, quyền sở hữu bản ghi, GLPI requester + entity trước khi đọc nội dung/ghi phản hồi; không nhận requester/GLPI ticket ID tùy ý từ client. Không trả về ghi chú riêng.
- Idempotency key UUID bắt buộc; chống tạo lại nếu timeout. Trạng thái uncertain/working được đối chiếu chỉ đọc qua tiêu đề có UUID. Không tự POST lại kết quả bất định. Nếu chắc chắn bị GLPI từ chối, trạng thái queued cho phép gửi lại cùng key và cùng payload. Phản hồi bất định đối chiếu bằng marker trong timeline công khai khi mở chi tiết.
- Mặc định `HELPDESK_REQUESTER_MODE=service`: ticket mới và ticket queued chưa pin requester dùng tài khoản API GLPI hiện tại (OAuth / legacy session đã xác thực). Nội dung ghi tên và ID MiniCRM của cư dân, căn hộ và vai trò; cư dân không cần tài khoản GLPI riêng. MiniCRM kiểm tra user_id gốc và marker UUID riêng trên tiêu đề GLPI trước khi hiển thị/ghi ticket. Ticket đã pin requester giữ mode cũ. Nếu đặt `HELPDESK_REQUESTER_MODE=resident`, tài khoản GLPI phải được provision với username chính xác `zalo-<bridge_subject>`, duy nhất, active. Migration `2026_12_28_000002_helpdesk_requester_mode` bắt buộc trước khi deploy.
- Sau migration `2026_12_28_000001_helpdesk_sync_error`, hàng đợi MiniCRM Admin hiển thị chẩn đoán GLPI đã lọc tại cột Đồng bộ. BQL/super admin có thể bấm Đồng bộ lại GLPI cho ticket `queued` chưa có GLPI ID; API dùng lại payload, request key và danh tính cư dân gốc, kiểm tra lại quyền căn hộ. Ticket `working`/`uncertain`/`checking` chỉ đối chiếu, không POST tạo lại. Lỗi kỹ thuật được lưu riêng cho admin, không đưa vào API danh sách cư dân.
- Lưu ý GLPI ghi tác giả phản hồi bằng API user; phần nội dung thêm marker MiniApp và requester ID để truy vết, không giả mạo tên tác giả.
- BQL/super admin có thể bấm Cập nhật từ GLPI ngay trên ticket có mã GLPI để đọc tiến độ và trạng thái phê duyệt (chờ duyệt/đã duyệt/từ chối), hoặc Đối chiếu GLPI nếu lần tạo có kết quả chưa chắc chắn. Scheduler tiếp tục cập nhật mỗi 5 phút. GLPI vẫn là nguồn chính; không sửa trạng thái local độc lập và không tạo lại ticket khi đối chiếu.
- Ticket hỗ trợ chung đã đồng bộ, trạng thái New (1), không chờ hoặc bị từ chối ITIL, có nút Duyệt / tiếp nhận trong MiniCRM Admin. API `POST /api/v1/minicrm/admin/helpdesk/tickets/{id}/accept` đối chiếu requester, entity và tiêu đề UUID, sau đó cập nhật chính ticket GLPI sang Processing (2) và đọc lại để xác nhận. High-Level API phải có PATCH Ticket với trường status ghi được; không tự bật Legacy API. Nếu lỗi hoặc phản hồi không chắc chắn, hiển thị lỗi, không tạo ticket mới. Nút này là tiếp nhận nghiệp vụ, không phải quyết định TicketValidation chính thức; các ticket đang chờ phê duyệt ITIL vẫn xử lý tại GLPI.
- High-Level API tra cứu User bằng `username` (không dùng `name` của REST V1), kiểm tra chính xác danh tính và trạng thái active trước khi gửi ticket.
- Với profile giới hạn quyền, nếu High-Level API trả riêng `GET /Administration/User/Me` HTTP 403 `ERROR_RIGHT_MISSING`, adapter dùng chính `GLPI_OAUTH_USERNAME` đã xác thực bằng Password Grant để tìm đúng một User active qua quyền Users Read hiện có. Không lấy ID từ frontend, không chọn user khác, không bỏ qua lỗi token hoặc sai approver đã cấu hình.
- Chưa triển khai upload/download tệp, thiết bị, observer, GLPI native Forms/ServiceCatalog động, giải pháp chấp nhận/từ chối, notification, import ticket tạo trực tiếp từ portal, hoặc tổng hợp ticket MiniCRM vào Helpdesk. Không hiển thị nút giả cho các chức năng này. Cần kiểm tra quyền và API thực tế trên staging trước khi mở rộng.
- Timeline tối đa 100 phản hồi GLPI trong lần đọc; danh sách theo trạng thái cache được scheduler làm mới, không phải dữ liệu realtime. Chưa triển khai giao diện quản trị Helpdesk riêng; BQL xử lý trong GLPI, cấu hình qua ENV.
- API mapping hiện dùng Ticket type 1 (incident) / 2 (request) và category ID được BQL chỉ định; không gọi native Form submit, chưa xác nhận routing/approval/SLA riêng của GLPI 11 Forms. Kiểm tra business rules GLPI staging.
- Kiểm thử bằng GLPI giả lập, chưa tạo ticket thật / deploy.

## ENV (backend + scheduler dùng cùng config)

```env
HELPDESK_ENABLED=false
HELPDESK_GLPI_ENTITY_ID=0
HELPDESK_REQUESTER_MODE=service
HELPDESK_INCIDENT_CATEGORIES='{}'
HELPDESK_REQUEST_CATEGORIES='{}'
GLPI_BASE_URL=http://glpi_web
GLPI_PUBLIC_BASE_URL=https://help.alnataplus.com
GLPI_USER_TOKEN=
GLPI_APP_TOKEN=
```

Hai biến category là JSON object: key = **ID GLPI thật**, value = tên hiển thị tiếng Việt được duyệt. Không tự gán ID. Entity 0 là Root Entity nếu đúng cấu hình thực tế. Token lấy từ ENV hiện hữu, không nhập trên Mini App. Cần quyền API tối thiểu đọc User/ITILCategory/Ticket/Ticket_User/ITILFollowup, tạo Ticket và phản hồi công khai trong entity được phép. Whitelist client phải tiếp tục cho phép IP backend/scheduler; code không bypass whitelist.

## API

Base: `/api/v1/helpdesk`. Header Authorization: Bearer Zalo access token; Accept: application/json. Tất cả response thành công bọc `data`; list có `meta.page, meta.last_page`.

| Method | Path | Ý nghĩa |
|---|---|---|
| GET | /catalog | types[{id,label,categories[{id,label}]}], apartments[{id,code}], urgencies[1..5] |
| GET | /tickets?q=&status=all&page=1 | 20 dòng/trang; status = all, open, submitted, received, processing, solved, closed, done (cả solved/closed), rejected |
| GET | /summary | open_count (cache, bao gồm đang chờ tạo và chờ cư dân xác nhận) |
| POST | /tickets | {request_key: UUID, kind: incident/request, category_id: int, urgency: 1..5, apartment_id: int/null, title: string <=140, description: string <=5000} |
| POST | /tickets/{id}/retry | Gửi lại chính yêu cầu queued, xác thực lại căn hộ |
| POST | /tickets/{id}/replies/{replyId}/retry | Gửi lại phản hồi queued |
| GET | /tickets/{id} | Ticket UUID local, chi tiết, timeline công khai, can_reply, can_close, live, pending_replies |
| POST | /tickets/{id}/close | Cư dân xác nhận đóng ticket đã Solved; body rỗng, kiểm tra lại requester/entity/trạng thái GLPI, đọc lại Closed trước khi trả thành công |
| POST | /tickets/{id}/replies | {request_key: UUID, body: string <=4000}; trả id và sync_state |

Ticket fields: id, ticket_number (chỉ trả khi requester verified), title, kind, location, urgency, status (GLPI 1..6), sync_state, checked_at, created_at ISO. Detail bổ sung description (text), timeline[{id,body,created_at}], can_reply, live, pending_replies.

Trạng thái sync: queued = bị từ chối chắc chắn, dùng cùng key để thử lại; working = đang tạo; uncertain = không rõ đã tạo hay chưa; checking = có ID nhưng đang xác nhận; blocked = requester/entity sai; synced = xác nhận có quyền. HTTP 201 đồng bộ thành công, 202 đã nhận nhưng cần kiểm tra, 200 đối với thao tác cùng key đã xử lý. Không tạo key mới khi network timeout; kiểm tra danh sách trước. 409 key conflict/identity chưa cấp/ticket đóng; 403 không có quyền căn hộ; 404 ticket không thuộc user; 503 module tắt/GLPI lỗi; 422 validation/danh mục sai.

## Chạy thử staging (chỉ sau khi được phép)

1. Deploy source vào staging, chạy `php artisan migrate --force` trên staging (không rollback/xóa dữ liệu MiniCRM).
2. Cấu hình category thật, GLPI entity, ENV hiện hữu; xác nhận cả backend và scheduler có whitelist.
3. `php artisan helpdesk:check-glpi --subject=<bridge_subject>` (chỉ đọc; account/cấu hình GLPI phải tồn tại). Kiểm tra ở cả backend và scheduler; không cung cấp token trong log/ticket.
4. Bật HELPDESK_ENABLED=true ở staging, refresh config/cache container theo quy trình dự án. Chạy cùng lệnh check lại.
5. Dùng hai tài khoản thử riêng biệt, tạo đúng 1 incident và 1 request có ghi TEST, xác nhận requester/entity/category/type/GLPI routing và public followup. Thử đổi ID local, private note, ticket closed và mô phỏng mất kết nối. Không test bằng dữ liệu cư dân thật.
6. Scheduler tự chạy `helpdesk:sync-glpi` mỗi 5 phút; có thể chạy tay. Lệnh này chỉ đọc, không sinh ticket mới. Nếu ticket chưa được tìm thấy, Helpdesk giữ uncertain; BQL đối chiếu UUID trong GLPI; không tự reset trạng thái hoặc tạo lại không kiểm tra. Nếu queued, dùng nút gửi lại cùng key trong form/chi tiết. Không có nút gửi lại khi uncertain.
7. Kiểm tra Zalo trên thiết bị thật trước khi public. Nếu cần tắt khẩn cấp, HELPDESK_ENABLED=false (không xóa dữ liệu).

## Test local đã chạy

- `php -d extension=pdo_sqlite vendor/bin/phpunit --filter 'HelpdeskTest|MiniCrmTest'`
- `node --test mini-app/tests/*.test.mjs`
- `npm --prefix mini-app run build:testing`

### Theo dõi tiến độ GLPI (25/12/2026)
- GLPI là nguồn trạng thái ticket hỗ trợ chung: New -> Chờ tiếp nhận; Planned -> Tiếp nhận; Processing/Pending -> Đang xử lý; Solved/Closed -> Hoàn thành. Chỉ khi `global_validation=4` mới hiển thị Từ chối, không suy diễn từ trạng thái Closed.
- Mini App có bộ lọc và tiến độ tại chi tiết ticket, cập nhật khi refresh hoặc scheduler đồng bộ. BQL thao tác ticket chung tại GLPI; ticket MiniCRM có nút tiến độ trong Admin MiniCRM. Mục Yêu cầu của tôi dẫn tới ticket căn hộ riêng.
- Migration `2026_12_25_000002_helpdesk_remote_validation.php` lưu quyết định GLPI cho việc lọc. Không thay đổi dữ liệu ticket cũ ngoài cột mới; cần đồng bộ để biết trạng thái từ chối thực tế.

### Cư dân xác nhận hoàn thành và đóng ticket (25/12/2026)
- Helpdesk hiển thị Solved (5) là Chờ xác nhận hoàn thành, Closed (6) là Đã đóng; trạng thái từ chối vẫn ưu tiên. Người tạo ticket hỗ trợ có thể xác nhận hoàn thành từ danh sách hoặc chi tiết khi GLPI đang xử lý (2, 4) hoặc đã Solved (5), không chờ/từ chối ITIL. Backend đọc lại và kiểm tra requester, entity, UUID và trạng thái trước khi đóng chính ticket hiện có; chỉ báo thành công khi GLPI xác nhận Closed (6). Các yêu cầu nghiệp vụ xác minh/cấp thẻ vẫn giữ điều kiện đóng riêng.
- Sau bước xác nhận trên Mini App, backend dùng REST V1 `Ticket` cập nhật status=6 và đọc lại kết quả. Token API cần quyền cập nhật ticket và chuyển Solved sang Closed trên GLPI. Endpoint không nhận status tùy ý; không cho cư dân mở lại hoặc đóng ticket đang xử lý. Không cần migration mới.
- Đây là thao tác đóng ticket qua API service account, chưa tích hợp đối tượng phê duyệt/từ chối giải pháp native `ITILSolution` hoặc khảo sát hài lòng. Kiểm tra quyền, lịch sử và business rules GLPI bằng ticket QA trên staging trước khi phát hành. Không thay đổi luồng duyệt xác minh/thẻ/thành viên MiniCRM.
