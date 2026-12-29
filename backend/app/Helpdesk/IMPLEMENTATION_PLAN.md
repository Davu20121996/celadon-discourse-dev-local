# Kế hoạch tích hợp GLPI Helpdesk vào Zalo Mini App

**Trạng thái:** Đề xuất để duyệt — chưa triển khai chức năng, chưa deploy.
**Portal:** https://help.alnataplus.com/ServiceCatalog
**Ngày khảo sát:** 24/12/2026.

## 1. Hiện trạng đã khảo sát

- Portal GLPI ở profile Self-Service, Root Entity. Service Catalog hiện có Form/Render/1 (Report an issue) và Form/Render/2 (Request a service), có tìm kiếm và sắp xếp.
- Hai form có Urgency, Category, User devices, Observers, Location, Title, Description (bắt buộc trên form), Attachments (giao diện hiện ghi tối đa 2 MB). Không giả định dropdown nào có dữ liệu hoặc quyền nếu chưa được API xác nhận.
- Màn Tickets có tìm kiếm, lọc/sắp xếp theo lần cập nhật; tài khoản khảo sát không có ticket, nên chưa kiểm tra màn chi tiết thật. Không gửi ticket thử trong khảo sát.
- mini-app/src/main.jsx: Yêu cầu dịch vụ đang Coming soon; Yêu cầu của tôi là 3 dòng mẫu, badge cố định.
- backend/app/Services/GlpiClient.php đã có REST V1 initSession/killSession, getItem/getItems, createItem/updateItem, xác định user API, tìm ticket theo khóa reference, kiểm tra approval. Chưa có API resident để gửi/đọc/phản hồi ticket Helpdesk.
- GlpiSsoController có luồng handoff Zalo/Authentik, username ổn định zalo-<bridge_subject> trong nhánh direct Zalo login. SSO không tự tạo quyền truy vấn ticket qua API service account.
- MiniCRM ServiceRequests đang dùng GLPI cho xác minh, thẻ và thay đổi thành viên: giữ workflow riêng. Không tạo ticket thứ hai qua module Helpdesk cho cùng nghiệp vụ.

## 2. Mục tiêu, phạm vi

Mini App là kênh self-service riêng cho cư dân, giao diện mobile theo style hiện hữu, không iframe/sao chép HTML GLPI. GLPI là hệ thống quản lý chính về ticket, người xử lý, SLA, trạng thái, trao đổi, giải pháp và tệp. Laravel là API trung gian; cùng DB Laravel để liên kết danh tính, cache, outbox/idempotency và mapping. Không tạo helpdesk song song, không sao chép DB GLPI, không query GLPI DB trực tiếp từ Laravel.

MVP: Báo sự cố (Incident), Yêu cầu dịch vụ (Service Request), form theo nhóm dịch vụ được phép, chọn căn hộ hợp lệ hoặc khu vực chung, gửi ticket, danh sách cá nhân + số đang xử lý, chi tiết timeline và phản hồi công khai, tệp an toàn, đồng bộ. Phase 2: giải pháp/chấp nhận hoặc từ chối nếu API/quyền cho phép, notification, catalog động đầy đủ, observer/thiết bị/reservation nếu nghiệp vụ cần.

## 3. Ai – làm gì – ở đâu

| Ai | Làm gì | Ở đâu |
| --- | --- | --- |
| Người dùng Zalo đã xác thực | Xem catalog, chọn loại sự cố/dịch vụ được cấp | Mini App Home > Yêu cầu dịch vụ |
| Người dùng | Nhập tiêu đề, mô tả, phân loại, mức khẩn, vị trí/căn hộ được cấp, tệp nếu cần | Mini App > Form yêu cầu |
| Người dùng | Xem ticket mình, lọc trạng thái, tìm theo mã/tên | Menu đáy Yêu cầu của tôi |
| Người dùng | Xem timeline công khai, gửi phản hồi và tệp | Mini App > Chi tiết ticket |
| Người dùng | Xem ticket thuộc workflow CRM mà mình được phép xem, không tạo lại | Yêu cầu của tôi > nhóm MiniCRM (giai đoạn hợp nhất) |
| Helpdesk/BQL | Tiếp nhận, phân công, thay trạng thái, giải pháp, trao đổi và SLA | GLPI |
| Super Admin | Quản lý quyền API, ánh xạ danh mục, bật/tắt module, xem lỗi sync và reconcile | Laravel Admin > Helpdesk / Kết nối dịch vụ |
| Laravel | Xác thực, kiểm tra ownership, chuyển API, cache/sync, chống trùng | Backend nội bộ |
| Scheduler | Refresh trạng thái/timeline, đồng bộ thay đổi và pending; không viết lại trạng thái GLPI | Laravel scheduler |

## 4. Luồng dữ liệu

Zalo SDK -> Laravel xác thực access token -> xác định users.id/bridge_subject -> resolve GLPI identity duy nhất -> kiểm tra catalog/căn hộ/quyền -> gửi GLPI -> lưu remote ticket id và local ref -> trả ticket về Mini App.

Cư dân gửi followup -> kiểm tra quyền đối với ticket và mục nhập -> GLPI -> đọc lại timeline. Helpdesk cập nhật trên GLPI -> Laravel đọc trên demand/cache hoặc đồng bộ nền -> Mini App hiển thị. Không gửi token GLPI đến frontend.

Identity: ưu tiên ánh xạ xác minh GLPI user thực theo bridge_subject/SSO username. Không dựa vào tên, SĐT người dùng nhập hoặc GLPI ID từ frontend. Chỉ tạo requester khi Helpdesk cung cấp chính sách provisioning có quyền tối thiểu; nếu thiếu identity, hiển thị hướng dẫn hoặc chờ liên kết, không mạo danh technician. API service account cần đọc/ghi đúng entity, đặt requester thật bằng API đã kiểm chứng. Ticket web chỉ nhập danh sách khi xác định requester đúng; ticket follower/observer không tự được cấp quyền trên Mini App. Phân quyền ticket-level không phải apartment-level: cư dân cùng căn không mặc nhiên đọc ticket của nhau; ngoại lệ MiniCRM theo chính sách CRM đã có.

Catalog: GLPI 11 có Forms native. Khảo sát API/version thực tế và quyền test, kiểm chứng đọc schema/submit form chính thức. Nếu có API phù hợp, dùng form ID/schema/destination trên server để các quy tắc phân luồng, approval, template, SLA của GLPI được giữ. Nếu REST V1 chỉ hỗ trợ Ticket CRUD, dùng mapping hai loại tới Ticket + category/entity/urgency/location, không giả định submit trực tiếp Ticket tương đương chạy toàn bộ form workflow; mapping được admin duyệt và xác minh rule routing/SLA. Không scrape web, không gọi endpoint nội bộ của trang Form/Render. Catalog cache không lộ danh mục nội bộ; danh mục bị tắt thì cấm submit kể cả cache cũ.

## 5. UI Mini App (đề xuất)

- Home shortcut Yêu cầu dịch vụ -> catalog 2 thẻ Báo sự cố / Yêu cầu dịch vụ, có mô tả và tìm kiếm khi nhiều dịch vụ.
- Form mobile: loại, category GLPI, vị trí/căn hộ từ danh sách có quyền hoặc khu vực chung, tiêu đề bắt buộc đề xuất, mô tả bắt buộc, mức khẩn tùy chọn, ảnh/file optional. Không nhập requester/technician/entity thủ công. Observer và User devices để giai đoạn sau, chỉ bật khi có permission-safe lookup. Không dùng giới hạn tệp hardcoded nếu Helpdesk chỉnh; giới hạn thực là min(chính sách browser/GLPI/backend), ban đầu <=2 MB/file như portal hiện tại.
- Sau gửi hiện mã ticket nếu GLPI xác nhận. Nếu mất phản hồi hiện Đang đồng bộ cùng reference; không hiển thị mã GLPI giả hoặc báo đã thành công.
- Tab Yêu cầu của tôi: số đang mở thực tế, bộ lọc Tất cả / Đang xử lý / Đã giải quyết / Đã đóng; trạng thái raw GLPI kèm label Việt; tìm kiếm, tải thêm, refresh, empty/error, badge từ server.
- Chi tiết: mã, loại, trạng thái, tiêu đề, mô tả, thời điểm, latest update, vị trí nếu được phép, timeline công khai, tệp người dùng được phép tải, input phản hồi. Ghi chú nội bộ và thông tin của người khác tuyệt đối không hiển thị. UI mobile khác với desktop GLPI nhưng nghiệp vụ tương đương.
- Giải pháp/chấp nhận/không đồng ý ở phase 2; không cho cư dân tự thay status tùy ý.
- Tái dùng session Zalo, xử lý lỗi AbortError,-loading và pagination như Diễn đàn; không bắt đăng nhập GLPI lại.

## 6. API Laravel đề xuất

Prefix /api/v1/helpdesk. Body/response và status codes ổn định; path id local opaque, backend map remote ID.

| Method | Path | Chức năng |
| --- | --- | --- |
| GET | /catalog | Danh mục khả dụng theo identity/entity |
| GET | /catalog/{key} | Form/schema/lookup khả dụng và giới hạn tệp |
| GET | /apartments | Căn hộ hợp lệ và tùy chọn vị trí chung |
| GET | /tickets?status=&q=&page= | Danh sách ticket chính chủ, phân trang |
| GET | /tickets/summary | Số đang mở badge, tổng từng status |
| POST | /tickets | Gửi form + idempotency_key, 201 nếu remote confirmed, 202 nếu chờ |
| GET | /tickets/{id} | Chi tiết ticket chính chủ |
| GET | /tickets/{id}/timeline | Followup/solution công khai phân trang |
| POST | /tickets/{id}/followups | Tạo phản hồi công khai, idempotency |
| POST | /tickets/{id}/attachments | Upload tệp qua Laravel, validate MIME/size, scope ticket |
| GET | /tickets/{id}/attachments/{fileId} | Download có kiểm tra ACL, không expose token |
| POST | /tickets/{id}/solution-decision | Phase 2, kiểm chứng API/permission trước |

GLPI REST V1 dự kiến Ticket, ITILCategory, Location, Ticket_User/requester, ITILFollowup, Document/Document_Item; confirm từng endpoint/schema/profile trên phiên bản cài đặt. Nếu form-native API không hỗ trợ ghi, mapping rõ ràng. Không dùng endpoint universal nhận arbitrary itemtype/payload để tránh privilege escalation.

## 7. Database chung & cấu trúc code

backend/app/Helpdesk/
  Http/HelpdeskController.php
  Services/HelpdeskCatalog.php
  Services/HelpdeskIdentity.php
  Services/HelpdeskTickets.php
  Services/HelpdeskSync.php
  Policies/HelpdeskTicketPolicy.php
  Migrations/
  api-routes.php
  UI_HANDOFF.md
  IMPLEMENTATION_PLAN.md
backend/app/Services/GlpiClient.php (mở rộng endpoint adapter có whitelist, không phá MiniCRM)
backend/resources/Helpdesk/ (Admin nếu cần)
mini-app/src/helpdesk/ (Catalog, TicketForm, MyTickets, TicketDetail, client/hooks, CSS)
backend/tests/Feature/HelpdeskTest.php
mini-app/tests/helpdesk.test.mjs

Bảng đề xuất: helpdesk_identities (user_id, glpi_user_id, entity, status; unique), helpdesk_ticket_links (owner_user_id, glpi_ticket_id, reference unique, source, apartment_id nullable, sync_state, last_synced_at), helpdesk_outbox (idempotency, operation, payload tối thiểu, retry state), helpdesk_catalog_mapping (nếu API forms không đáp ứng), cache tùy cần/TTL. Không lưu full ticket conversation làm bản chính; tránh log nội dung, tệp và token. Xóa cache không xóa ticket thực. Audit kỹ thuật chỉ để trace request/sync, GLPI giữ lịch sử nghiệp vụ.

## 8. Vận hành và bảo mật

- GLPI_BASE_URL=http://glpi_web (internal API), GLPI_PUBLIC_BASE_URL=https://help.alnataplus.com (browser). ServiceCatalog là trang UI, không đặt làm REST base. Giữ token .env/server-side. App 172.20.0.250 + scheduler 172.20.0.251 whitelist trước khi test; check-glpi cả hai. Public domain đã có không chứng minh REST/token/whitelist đã hoạt động.
- HELP_DESK_ENABLED mặc định false; phân biệt với MINICRM_GLPI_ENABLED. GLPI account service tối thiểu quyền; có thể tách credential Helpdesk ra nếu cần, không cấp quyền admin rộng. Không sửa token hoặc whitelist lúc triển khai nếu không được duyệt.
- Từng thao tác list/detail/reply/upload/download xác minh token và owner/entity, kiểm tra item GLPI tương ứng, không dùng ID remote làm authorization. Chống IDOR, cross-account/cross-apartment, private followup, MIME giả, dữ liệu HTML/XSS, rate limit. SĐT/tên cá nhân chỉ gửi nếu cần nghiệp vụ; không lưu vào title/log bừa bãi.
- POST timeout tạo ticket/followup uncertain => đối chiếu reference trước khi retry, giữ idempotency. Không auto retry thao tác có thể ghi trùng. Local outbox có trạng thái pending/syncing/uncertain/failed/synced; tách status nghiệp vụ GLPI. Scheduler chỉ refresh dữ liệu và retry thao tác an toàn; ưu tiên read-on-open + cache ngắn, webhook phase 2 nếu GLPI hỗ trợ và auth được.
- Không cancel/delete ticket thật khi người dùng đóng app hoặc chuyển tab; không cấp quyền CRM chỉ vì Helpdesk được bật. Các ticket CRM existing chỉ đọc theo quyền workflow, không cấp qua ticket Helpdesk tự do.
- Kiểm thử staging với tài khoản QA, entity/category riêng và ticket test rõ ràng; không dùng dữ liệu thật. Không deploy production.

## 9. Thứ tự thực hiện

| Task | Phụ thuộc | Bàn giao / tiêu chí |
| --- | --- | --- |
| HD-01 Khảo sát version/APIs/permission + identity | whitelist + test account | Ma trận endpoint và policy form, fixture user/ticket QA |
| HD-02 Backend Helpdesk module + migration/additive | HD-01 | API catalog/identity, auth và ownership; UI_HANDOFF.md contract |
| HD-03 Tạo Incident/Request + mapping chống trùng | HD-02 | 201/202 đúng; GLPI requester/category/route đúng, ticket duy nhất |
| HD-04 Danh sách, summary, detail, timeline + followup | HD-03 | Hai user QA chỉ xem ticket mình; private note không lộ; reply 2 chiều |
| HD-05 Tệp đính kèm | HD-04 | Tệp đúng ticket, MIME/size/ACL, download không token |
| HD-06 UI Mini App | HD-02 contract, song song HD-03/04 theo mock | Thay Coming soon/dữ liệu mẫu, catalog/form/list/detail/mobile badge thật |
| HD-07 Admin cấu hình, sync/reconcile | HD-03/04 | Health, mapping nếu cần, trạng thái lỗi/reconcile, không tạo trùng |
| HD-08 QA staging & regression | HD-05/06/07 | Feature test, JS test/build, iOS/Android, GLPI thực test scope QA; không phá MiniCRM/Discourse |
| HD-09 Phase 2 | MVP nghiệm thu | Notification, solution decision, dynamic forms/observer/assets nếu cần, hợp nhất hiển thị MiniCRM |

## 10. Quyết định cần duyệt

1. Người đã xác thực Zalo được gửi yêu cầu khu vực chung; chỉ chọn căn hữu hiệu thuộc mình khi liên quan căn. Khách vãng lai chỉ loại dịch vụ cho phép, không xem dữ liệu căn hộ.
2. Danh sách cá nhân gồm cả ticket web GLPI khi mapping requester xác minh được, và ticket Mini App; ticket nghiệp vụ MiniCRM hiện có chỉ hợp nhất hiển thị đúng quyền (không nhân bản).
3. MVP dùng hai form hiện tại và category động khi API cho phép, không đưa Observer/User devices vào mobile trước khi có scope rõ ràng. Không tự ý thêm phê duyệt bắt buộc cho mọi ticket chung: tự động theo workflow GLPI.
4. Helpdesk xử lý trên GLPI; Mini App chỉ self-service. Cư dân reply, xem giải pháp; nghiệm thu flow chấp nhận/từ chối ở phase 2.
5. Tạm thời chưa code, chưa tạo ticket, chưa chỉnh GLPI. Chờ duyệt plan và xác nhận API test/whitelist, identity, quyền đọc/ghi trước khi bắt đầu.

Tài liệu tham khảo chính thức: https://help.glpi-project.org/documentation/modules/administration/forms ; https://help.glpi-project.org/documentation/modules/assistance/service-catalog ; https://www.glpi-project.org/en/integration/api/
# Service Catalog mapping (29/12/2026)

Verified on the deployed GLPI Service Catalog:

- `/Form/Render/1` — Report an issue → incident, ticket type 1.
- `/Form/Render/2` — Request a service → request, ticket type 2.
- Both forms offer the same ITIL categories: apartment (1), parking (2),
  resident card (3), car card (4). These IDs were observed in MiniCRM staging
  and remain environment-specific Admin configuration, not client constants.

The deployed High-Level OpenAPI document exposes ticket creation, but no
Form/ServiceCatalog submission endpoint. Mini App therefore presents the two
form types natively, posts the authorized local category to MiniCRM, and creates
the corresponding typed and categorized ticket via the existing API account.
It does not submit a native GLPI form answer or emulate browser sessions. Form
destination rules, attachment fields and observer/device selectors are not
automatically inherited through this API path. Native asset associations still
depend on the advertised ticket-associated-item API capability.

Card issuance, loss and replacement keep their dedicated business flows and
use the same ITIL category mapping. General card support does not issue a card.
Resident screens use business-facing status messages; technical diagnostics
remain available to Admin.

