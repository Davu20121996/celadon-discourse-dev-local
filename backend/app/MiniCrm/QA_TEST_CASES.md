# MiniCRM — Bộ test case kiểm thử Zalo Mini App

Ngày lập: 24/12/2026 (giờ Việt Nam). Phạm vi: Zalo Mini App, đối chiếu Admin MiniCRM và GLPI trên staging. Đây là kế hoạch kiểm thử thủ công, không phải báo cáo đã chạy test.

## 1. Chuẩn bị môi trường

- Dùng bản backend và Mini App testing cùng phiên bản source; ghi commit/build vào phiếu test. URL Admin: https://stg-miniapp.alnataplus.com/admin/minicrm .
- Chỉ dùng tài khoản QA, số điện thoại/SIM do QA kiểm soát, dữ liệu giả có tiền tố QA. Không dùng căn hộ, số điện thoại, thẻ hoặc thông tin cư dân thật.
- Tạo căn QA-A (2PN, Active, 7 chỗ ở), QA-B (3PN, Active, 10 chỗ ở), QA-C (Inactive); mỗi căn Active có đúng một chủ hộ chính. Chọn một chủ hộ không sinh sống tại căn. Tạo thêm căn QA-D không liên kết với tài khoản đang test.
- Tài khoản: SA (Super Admin), BQL (admin được cấp quyền tương ứng), CH (chủ hộ), DSH (đồng sở hữu), KT (khách thuê đại diện còn hiệu lực), CD (cư dân), VL (khách vãng lai xác thực Zalo), EX (liên kết hết hạn), NT (người nhận lời mời), AN (chưa xác thực). Một tài khoản quản lý nhiều căn; một hồ sơ con nhỏ không có Zalo.
- GLPI: kiểm tra tích hợp ở Admin; dùng entity/approver staging đúng quyền. Chụp ID ticket/approval của dữ liệu QA, không chụp token hoặc số điện thoại thật. Các ca giả lập lỗi kết nối/đồng thời chạy trong môi trường test cô lập, không thay cấu hình GLPI staging dùng chung.
- Trước mỗi ca cần trạng thái sạch theo điều kiện riêng; không giả định ca trước đã chạy. Không dùng script xóa dữ liệu hàng loạt hoặc migrate:fresh trên staging.
- Thứ tự smoke test: đăng nhập → căn hộ → thêm thành viên → xác minh → cấp thẻ → biểu quyết → trả căn; đối chiếu GLPI sau từng lần gửi/duyệt.
- P0: lỗi chặn nghiệp vụ, mất dữ liệu, vượt quyền. P1: chức năng chính/đồng bộ. P2: trải nghiệm. Trạng thái: Chưa chạy / Đạt / Không đạt / Bị chặn / Không áp dụng. Đánh dấu Bị chặn nếu thiếu cấu hình, thiết bị hoặc tính năng chưa có; không đánh dấu Đạt chỉ vì đọc code.

Các bảng có cột **Kết quả** mặc định Chưa chạy. Ghi kết quả thực tế, lỗi và bằng chứng ở mục 11.

## 2. Đăng nhập, phân quyền, điều hướng

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-001 | P0 | AN | Mini App | Mở CRM khi chưa xác thực Zalo; thử truy cập API resident không token/token lỗi | Yêu cầu xác thực; API từ chối; không lộ dữ liệu căn hộ | Chưa chạy |
| CRM-002 | P1 | CH/DSH/KT | Home, menu avatar | Đăng nhập lần lượt vào từng tài khoản quản lý căn Active | Có menu Thành viên và lối vào phù hợp; mở đúng căn được quản lý | Chưa chạy |
| CRM-003 | P0 | CD/VL/EX | Home, API | Mở menu, thử truy cập trực tiếp chức năng quản lý thành viên của căn không có quyền | Không cho thực hiện tác vụ quản lý; backend kiểm tra quyền, không chỉ ẩn nút | Chưa chạy |
| CRM-004 | P1 | CH | Thành viên | Có hai căn; chuyển qua lại bằng tab mã căn hộ | Hiển thị mã căn dạng tab/tag, đúng slot, thành viên và dữ liệu của căn được chọn | Chưa chạy |
| CRM-005 | P0 | CD | Căn hộ, API | Tài khoản liên kết hai căn; thử đổi apartment ID sang QA-D | Hai căn hợp lệ hiển thị; căn không liên quan bị từ chối, không lộ dữ liệu | Chưa chạy |
| CRM-006 | P0 | SA/BQL/CH | Admin + Mini App | SA chuyển MiniCRM sang Inactive trên môi trường cô lập; BQL thường thử chỉnh trạng thái; CH thử gửi tác vụ | Chỉ Super Admin được đổi trạng thái toàn hệ thống; cư dân không được cấp/thực thi quyền thật, không sinh ticket nghiệp vụ demo; admin vẫn quản lý dữ liệu demo | Chưa chạy |
| CRM-007 | P0 | SA/CH | Admin + Mini App | QA-C Inactive có hồ sơ liên kết; thử quản lý, cấp thẻ, gửi phiếu theo căn | Không thực thi quyền cư dân theo căn Inactive; không đồng bộ quyền Discourse; không ảnh hưởng căn Active khác | Chưa chạy |
| CRM-008 | P1 | BQL | Admin Người dùng | So danh sách với tài khoản đã liên kết user Active Discourse; mở chi tiết một user | Chỉ lấy user đáp ứng bộ lọc Active đã thống nhất; avatar Zalo nếu có; hiển thị các căn liên kết và vai trò đúng | Chưa chạy |

## 3. Căn hộ, slot và vai trò

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-009 | P1 | CH | Thành viên | Mở căn có 3 người/7 chỗ, có cả người chưa có Zalo | Có số lượng đang ở và slot còn trống chính xác; slot có người mở được chi tiết, slot trống có nút thêm | Chưa chạy |
| CRM-010 | P1 | CH/CD | Căn hộ | Mở căn có hai thành viên đang hiệu lực; kiểm tra tên tag trên card | Hiển thị đủ hai người theo quyền được phép; tag căn hộ không nhầm với tag vai trò Cư dân | Chưa chạy |
| CRM-011 | P0 | BQL | Admin Căn hộ | Thử kích hoạt QA-C khi chưa có chủ hộ, hoặc tạo thêm chủ hộ chính thứ hai | Không cho căn Active thiếu hoặc dư chủ hộ chính; giữ dữ liệu nhất quán | Chưa chạy |
| CRM-012 | P0 | BQL | Admin Căn hộ | Đổi chủ hộ thành KT; chọn người thay thế ngay trong popup | Căn có đúng một chủ hộ chính sau giao dịch; không mất Active; nếu thiếu người thay thế phải chặn | Chưa chạy |
| CRM-013 | P0 | CH/BQL | Thành viên + Admin | Căn 2PN có chủ hộ không ở và 7 người đang ở; thử thêm người thứ 8 đang ở | Tổng liên kết/hồ sơ 8, sức chứa 7/7; chủ hộ vẫn có quyền; không thêm vượt sức chứa | Chưa chạy |
| CRM-014 | P0 | CH/BQL | Thành viên + Admin | Căn 3PN có chủ hộ không ở và 10 người đang ở; thử thêm 1 người | Tổng 11, sức chứa 10/10; chặn vượt 10 người đang ở | Chưa chạy |
| CRM-015 | P0 | KT | Thành viên, API | Căn có CH/DSH và thành viên thường; mở slot CH/DSH, đọc API | Chỉ thấy số lượng/slot ẩn danh của CH/DSH, không lộ thông tin chi tiết các đối tượng này | Chưa chạy |
| CRM-016 | P0 | CH/DSH/KT | Thêm thành viên | Thử gửi payload chỉnh role thành owner/co_owner/tenant_representative | Cư dân quản lý chỉ được thêm role Thành viên; API không cấp role khác | Chưa chạy |
| CRM-017 | P1 | BQL/CH | Hồ sơ thành viên | Tạo hồ sơ con nhỏ không có Zalo; gắn quan hệ với chủ hộ theo màn hình hỗ trợ | Hồ sơ tính 1 slot, không tạo tài khoản Zalo giả, không được bỏ phiếu; có thể liên kết tài khoản sau | Chưa chạy |
| CRM-018 | P0 | KT/EX | Thành viên | Với KT hết hạn đại diện, tải lại và thử add/remove | Không quản lý được căn bằng liên kết hết hiệu lực; quyền hết hạn được kiểm tra phía backend | Chưa chạy |

## 4. Lời mời, thêm và nhận thành viên

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-019 | P1 | CH | Thành viên, slot trống | Bấm Thêm, nhập SĐT QA hợp lệ, để trống lời mời | Gửi được với SĐT và lời mời tùy chọn; không bắt buộc thông tin khác hoặc nhập lại SĐT | Chưa chạy |
| CRM-020 | P1 | DSH/KT | Thành viên | Từng vai trò tạo lời mời ở căn được quản lý | Tạo được lời mời role Thành viên; căn và người gửi chính xác | Chưa chạy |
| CRM-021 | P0 | CH | Popup thêm | Test SĐT 10 số bắt đầu 0 và 11 số bắt đầu 84; sau đó số quá dài, thiếu số, chữ, sai đầu số, +84 | Hai dạng số quy định hợp lệ được chuẩn hóa; đầu vào sai bị chặn ở UI/API; không tạo slot/ticket lỗi | Chưa chạy |
| CRM-022 | P1 | CH | Thành viên | Mở lại căn sau khi mời một người | Slot hiện trạng thái Chờ xác nhận, số slot còn trống giảm 1; chi tiết lời mời xem được | Chưa chạy |
| CRM-023 | P1 | NT | Yêu cầu / Lời mời | Tài khoản Zalo có SĐT xác thực khớp duy nhất; mở Mini App | Thấy lời mời đúng căn, có chấp nhận/từ chối theo luồng; chưa chấp nhận chưa trở thành thành viên | Chưa chạy |
| CRM-024 | P0 | NT/CH | Xác minh SĐT, Thành viên | SĐT chưa xác thực Zalo; NT nhập đúng số đã mời; CH kiểm tra yêu cầu rồi duyệt một lần | NT chỉ vào căn sau khi được CH duyệt; không tự cấp quyền chỉ vì biết số; không bắt buộc bật nút xác minh SĐT Zalo | Chưa chạy |
| CRM-025 | P0 | VL | Xác minh SĐT | Nhập số không có lời mời hoặc số không khớp | Không liên kết căn, không tiết lộ thông tin căn/người được mời; lỗi rõ ràng | Chưa chạy |
| CRM-026 | P0 | NT + tài khoản QA thứ hai | Xác nhận lời mời | Hai tài khoản cùng thử nhận một lời mời; gửi lặp đồng thời trên môi trường cô lập | Chỉ một liên kết hợp lệ; lời mời đã dùng không dùng lại, không tăng slot hai lần; không tự chuyển căn | Chưa chạy |
| CRM-027 | P0 | CH/NT | Thành viên, Yêu cầu | CH mời cùng số vào cùng căn nhiều lần; NT có sẵn liên kết căn đó | Không tạo liên kết/slot trùng; báo trạng thái phù hợp; không suy diễn cùng số là cùng người giữa các căn | Chưa chạy |
| CRM-028 | P1 | NT/CH | Lời mời | Test từ chối; test hủy lời mời chưa nhận; test hết hạn bằng fixture thời gian | Trạng thái đúng; trả slot, không phát sinh membership; không thể nhận lời mời đã hủy/hết hạn | Chưa chạy |
| CRM-029 | P0 | CH/NT | Mã liên kết | Với hồ sơ chưa có Zalo, cấp mã tại màn hình hỗ trợ; NT nhập mã hợp lệ; thử lại mã cũ/mã hết hạn | Liên kết đúng hồ sơ, không thêm slot thứ hai; mã dùng một lần, mã cũ bị vô hiệu; thẻ gắn hồ sơ vẫn tra được | Chưa chạy |
| CRM-030 | P0 | KT/CD | Thành viên, API | KT thử sửa/xóa lời mời do CH tạo hoặc đối tượng không thuộc phạm vi; CD thử duyệt | Chặn thao tác không đúng quyền; không đổi membership/slot; ghi nhận theo cơ chế hiện hành | Chưa chạy |
| CRM-031 | P0 | CH | Thành viên | Căn đầy hoặc chỉ còn 1 slot; gửi hai lời mời đồng thời trên môi trường cô lập | Chỉ cấp số slot còn trống; không vượt capacity dù nhiều request | Chưa chạy |

## 5. Xác minh căn hộ và xử lý BQL

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-032 | P0 | VL | Xác minh | Tài khoản chưa liên kết hoặc được cấp căn | Không có ô nhập mã căn tự do; không được chọn toàn bộ căn; hướng dẫn liên hệ BQL | Chưa chạy |
| CRM-033 | P0 | CH/NT | Xác minh | Có căn liên kết hoặc đã được cấp trước đúng điều kiện; chọn căn; sửa ID/mã bằng API sang QA-D | Select chỉ hiện căn hợp lệ; server từ chối căn trái phép, không tạo ticket | Chưa chạy |
| CRM-034 | P1 | NT | Xác minh | Chọn căn được phép, chọn vai trò KT, nhập ghi chú, gửi | Không cần tự chọn hạn hợp đồng khi gửi; lấy giờ tạo tự động, tạo yêu cầu chờ duyệt; hiện lịch sử | Chưa chạy |
| CRM-035 | P0 | NT/BQL | Xác minh + GLPI | Gửi yêu cầu lần đầu khi hệ thống Active và GLPI sẵn sàng; đợi đồng bộ | Có một Service Request GLPI và approval tương ứng; ID được đối chiếu trong Admin; chưa duyệt chưa cấp quyền | Chưa chạy |
| CRM-036 | P0 | NT | Xác minh | Gửi lại khi yêu cầu cùng căn đang chờ | Báo đã có yêu cầu, giữ ticket cũ; không sinh ticket mới | Chưa chạy |
| CRM-037 | P0 | BQL/NT | Admin Xác minh + Mini App | Mở popup duyệt, nhập ghi chú quyết định, duyệt yêu cầu hợp lệ; NT mở lại app | Popup chỉ yêu cầu ghi chú; GLPI quyết định thành công trước khi liên kết; vai trò/trạng thái cập nhật đúng | Chưa chạy |
| CRM-038 | P0 | BQL/NT | Admin + Mini App | Từ chối yêu cầu bằng ghi chú; NT tải lại | GLPI và MiniCRM ghi từ chối; không cấp quyền; người dùng xem kết quả và có thể gửi mới nếu đủ điều kiện | Chưa chạy |
| CRM-039 | P0 | BQL/CH | Admin Xác minh | CH hiện là chủ hộ chính, gửi xin KT; BQL duyệt; CH thử gửi lại; BQL chọn chủ hộ thay thế và xử lý liên kết | Ticket GLPI vẫn được duyệt; giữ role cũ nếu vướng quy tắc; hiển thị Đã duyệt/chờ xử lý liên kết; không tạo trùng; xử lý lại cùng ticket | Chưa chạy |

## 6. Thẻ cư dân, thẻ xe máy, ô xe ô tô

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-040 | P1 | CH | Thành viên → Thẻ cư dân | Chọn thành viên đã liên kết, gửi yêu cầu cấp thẻ cư dân | Có trường chọn người sử dụng, yêu cầu chờ duyệt; đúng căn và người nhận | Chưa chạy |
| CRM-041 | P1 | DSH | Thẻ cư dân | Tạo yêu cầu thẻ xe máy cho thành viên; nhập biển số QA | Ghi đúng loại thẻ, người sử dụng, biển số; vào danh sách phù hợp | Chưa chạy |
| CRM-042 | P1 | KT | Ô xe ô tô | Gửi yêu cầu ô xe/thẻ ô tô cho thành viên được phép | Yêu cầu đúng loại, biển số, căn và người nhận; có trạng thái chờ | Chưa chạy |
| CRM-043 | P0 | CH/KT | Tạo thẻ | Chọn hồ sơ con nhỏ hợp lệ; sau đó thử chọn thành viên căn khác, slot lời mời đang chờ, hoặc CH/DSH khi là KT | Hồ sơ hợp lệ được chọn; trường hợp trái quyền/chưa liên kết bị chặn cả API, không cấp thẻ | Chưa chạy |
| CRM-044 | P0 | CH | Tạo thẻ | Bỏ trống biển số khi gửi thẻ xe máy/ô tô; thử thiếu người nhận | Báo lỗi trường cần thiết; không tạo yêu cầu không đầy đủ | Chưa chạy |
| CRM-045 | P0 | CH/BQL | Mini App + GLPI | Gửi từng loại yêu cầu thẻ ở căn Active trong khi GLPI hoạt động | Mỗi yêu cầu sinh một Service Request và approval GLPI gắn card ID; chưa duyệt không có thẻ hoạt động | Chưa chạy |
| CRM-046 | P0 | BQL | Admin Thẻ + GLPI | Duyệt yêu cầu thẻ, nhập mã thẻ QA duy nhất; kiểm tra ngày cấp | GLPI xác nhận quyết định trước khi phát hành; thẻ Active đúng người/căn, ngày cấp mặc định hiện tại giờ VN; hạn không bắt buộc | Chưa chạy |
| CRM-047 | P0 | BQL | Admin Thẻ + GLPI | Từ chối yêu cầu thứ hai; thử duyệt thẻ với mã đã dùng hoặc phát hành lặp | Không phát hành thẻ bị từ chối, không mã trùng, không duyệt lặp sinh thẻ mới | Chưa chạy |
| CRM-048 | P0 | CD/CH | Thẻ, API | CD mở thẻ mình rồi thử thẻ người khác; CH mở thẻ các thành viên căn được quản lý | CD chỉ xem thẻ được cấp cho mình; CH đúng phạm vi căn; không đọc được thẻ căn khác | Chưa chạy |
| CRM-049 | P0 | CD/BQL | Thẻ / Admin | Báo mất thẻ đang hiệu lực của mình; thử thẻ người khác; BQL xử lý khóa/thu hồi | Trạng thái bảo mật cập nhật; chặn thao tác trái phép; không tự kích hoạt lại thẻ mất/thu hồi | Chưa chạy |

## 7. Biểu quyết

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-050 | P1 | BQL/CH | Admin Biểu quyết + Mini App | Lập đợt Đồng ý/Không đồng ý | Tạo đúng hai lựa chọn, mở ngay không cần nhập ngày mở/đóng; Mini App hiển thị cho người đủ điều kiện, không phải thêm danh sách thủ công | Chưa chạy |
| CRM-051 | P1 | BQL/CD | Admin Biểu quyết + Mini App | Lập đợt bầu tổ trưởng nhiều ứng viên; thử gửi nhiều lựa chọn trong cùng lá phiếu | Hiện đúng danh sách ứng viên; mỗi lá phiếu chọn một phương án, payload không hợp lệ bị chặn | Chưa chạy |
| CRM-052 | P0 | VL/CD/AN | Biểu quyết | Đợt tính theo tài khoản; VL có Zalo nhưng không có căn, CD có nhiều căn, AN chưa xác thực | VL/CD mỗi tài khoản được bỏ 1 phiếu; AN không được bỏ; nhiều căn không tăng số phiếu loại này | Chưa chạy |
| CRM-053 | P0 | CH/DSH/KT | Biểu quyết | Đợt tính theo căn hộ Active; CH không sống tại căn; CH bỏ trước, DSH/KT cùng căn thử bỏ tiếp | CH vẫn có quyền; người đủ quyền gửi đầu tiên dùng 1 phiếu của căn; các lượt sau không tạo phiếu mới | Chưa chạy |
| CRM-054 | P0 | CD/EX/CH | Biểu quyết | CD thường/KT hết hạn thử gửi phiếu theo căn; CH thử căn Inactive hoặc căn không liên kết | Từ chối gửi phiếu trái quyền; không tạo ballot, không nhầm quyền xem với quyền bỏ phiếu | Chưa chạy |
| CRM-055 | P0 | CH | Biểu quyết | CH quản lý hai căn Active, bỏ phiếu lần lượt theo từng căn | Mỗi căn tối đa 1 phiếu; khi gửi lại cùng căn không tăng thống kê; không hiển thị đợt trùng | Chưa chạy |
| CRM-056 | P0 | NT | Biểu quyết | Gửi cùng payload nhiều lần/retry sau mạng gián đoạn, hai lượt đồng thời | Server chỉ ghi một lá phiếu trên mỗi đơn vị biểu quyết; không sửa phiếu đã gửi | Chưa chạy |
| CRM-057 | P0 | BQL/CD | Admin + Mini App | BQL đóng đợt, thử gửi mới; sau đó công bố kết quả | Không nhận phiếu sau khi đóng; kết quả/lựa chọn được công bố đúng thời điểm, tổng phiếu khớp, không lộ danh tính gắn với phương án bỏ phiếu | Chưa chạy |
| CRM-058 | P0 | BQL | Admin Biểu quyết | Xóa đợt QA chưa có ballot; thử xóa đợt đã có ballot | Đợt chưa có phiếu và dữ liệu phụ được xóa đúng phạm vi; bảo vệ đợt đã có phiếu theo code hiện hành (cần xác nhận quy định lưu phiếu nếu muốn đổi) | Chưa chạy |

## 8. Trả căn và lịch sử

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-059 | P0 | CH/BQL | Thành viên, Admin Căn hộ | Gỡ CD có thẻ cư dân, thẻ xe, biển số và ballot đã gửi | Liên kết hết hiệu lực, slot trống; thu hồi/xóa dữ liệu cấp thẻ và lời mời liên quan theo quy trình; giữ tài khoản và ballot | Chưa chạy |
| CRM-060 | P0 | BQL | Admin Căn hộ → Lịch sử | Mở lịch sử trả căn sau CRM-059 | Có người thực hiện, thời điểm, căn cũ, hồ sơ và thông tin thẻ/xe trước trả căn; tra cứu được | Chưa chạy |
| CRM-061 | P0 | KT/CH | Thành viên, API | KT thử gỡ người không do mình thêm; CH thử gỡ CH/DSH hoặc người của căn khác | Chặn thao tác không đúng quyền; không xóa liên kết ngoài phạm vi | Chưa chạy |
| CRM-062 | P0 | BQL | Admin Căn hộ | Trả căn của người đồng thời là thành viên căn khác; có yêu cầu cấp thẻ chờ | Chỉ xử lý căn được chọn; căn còn lại và ballot giữ nguyên; yêu cầu thẻ chờ bị hủy/đồng bộ theo quy trình | Chưa chạy |

## 9. GLPI: service request, approval và lỗi đồng bộ

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-063 | P1 | BQL | Admin Tích hợp + GLPI | Kiểm tra kết nối và scheduler trên staging theo quyền | Hiển thị trạng thái kết nối thật; app và scheduler gọi được GLPI; không hiển thị giá trị token | Chưa chạy |
| CRM-064 | P0 | CH/NT/BQL | Mini App + Admin + GLPI | Tạo lời mời SĐT, chấp nhận/duyệt, gỡ thành viên QA, kiểm tra yêu cầu | Đối chiếu ticket Service Request và người thực hiện, căn, quyết định cùng ID; không sinh ticket trùng; kiểm tra độ phủ approval theo mục 10 | Chưa chạy |
| CRM-065 | P0 | BQL | Admin + GLPI test giả lập | Giả lập GLPI không truy cập được/trả lỗi khi tạo hoặc quyết định ticket | Hiển thị trạng thái lỗi/chờ đồng bộ; không phát sinh quyền thật trước quyết định xác nhận; dữ liệu có thể xử lý lại đúng quy trình | Chưa chạy |
| CRM-066 | P0 | BQL | Admin + GLPI test giả lập | GLPI tạo thành công nhưng backend mất phản hồi; chạy đồng bộ lại | Trạng thái uncertain_create_ticket; không tự tạo lại ticket; đối chiếu ID duy nhất theo khóa tương quan, chỉ retry sau xác minh | Chưa chạy |
| CRM-067 | P1 | BQL | Admin + GLPI test giả lập | GLPI bị từ chối IP nguồn hoặc approval lỗi; khắc phục trên môi trường cô lập và đồng bộ/đối chiếu theo trạng thái | Hiện lỗi có thể xử lý, không lộ token; ticket/approval cũ giữ nguyên, phục hồi mà không nhân bản hoặc cấp quyền sai | Chưa chạy |

## 10. UI, thiết bị, trải nghiệm và điểm cần đối chiếu yêu cầu

| ID | Ưu tiên | Ai | Ở đâu | Điều kiện & bước thực hiện | Kết quả mong đợi | Kết quả |
| --- | --- | --- | --- | --- | --- | --- |
| CRM-068 | P1 | CH | Thành viên / Biểu quyết | Chuyển tab liên tục, đổi căn nhanh, thu nhỏ app rồi quay lại trên iOS và Android | Không bị popup AbortError do hủy request nội bộ; dữ liệu không bị response cũ ghi đè; không bị đơ | Chưa chạy |
| CRM-069 | P1 | NT/CH | Mini App | Mất mạng khi tải và gửi tác vụ (fixture); kết nối lại, bấm thử lại | Báo lỗi dễ hiểu, phục hồi được; không sinh trùng thành viên, ticket, thẻ, phiếu | Chưa chạy |
| CRM-070 | P2 | QA | Mini App responsive | Test điện thoại 320–430px và các cỡ chữ thường; mở popup, cuộn tab, bàn phím | Không tràn ngang, nút thẳng hàng, không che nội dung; header/footer ổn định; mã căn, tab, slot đọc được | Chưa chạy |
| CRM-071 | P2 | QA | Mini App + Admin | So ngày tạo yêu cầu, liên kết, cấp thẻ và lịch sử với giờ VN | Hiển thị đúng giờ Việt Nam, định dạng ngày tiếng Việt nhất quán; ngày bắt đầu/ngày cấp mặc định hiện tại | Chưa chạy |
| CRM-072 | P1 | QA | Admin Căn hộ | Mở Thẻ của căn hộ và Lịch sử trả căn, lọc lịch sử, xem ở mobile/desktop | Card cách nhau, nút và ô tìm kiếm thẳng hàng; lịch sử đúng căn; không có lỗi SQL JSON/text PostgreSQL | Chưa chạy |

### Điểm cần xác nhận trước nghiệm thu (không tự coi đã hoàn thành)

| Yêu cầu | Phạm vi code/điểm kiểm tra |
| --- | --- |
| Tất cả xác minh, thêm/bớt thành viên, phê duyệt qua GLPI; không quản lý log nghiệp vụ riêng | Xác minh và cấp thẻ có luồng ticket + approval. Đối chiếu CRM-064 cho lời mời SĐT, gỡ thành viên và hồ sơ không Zalo: một số thao tác ghi Service Request đã được quyết định theo luồng MiniCRM, không có TicketValidation độc lập như xác minh/cấp thẻ; luồng mã cũ vẫn có audit cục bộ. Nếu yêu cầu mọi nghiệp vụ đều có approval GLPI riêng, ghi defect/gap và xác nhận với BQL. Lịch sử trả căn và bản ghi tương quan phục vụ dữ liệu/quyền không đồng nghĩa log nghiệp vụ độc lập. |
| Khách thuê đại diện không nhập ngày khi gửi, popup duyệt chỉ ghi chú | Kiểm tra CRM-034/037/039; nếu không có hạn thì quyền vẫn phải tuân theo chính sách đã chốt và trạng thái liên kết, không giả định ngày tạo là ngày hết hạn. Đối chiếu lại quy định hạn đại diện nếu cần BQL quản lý. |
| Xóa đợt biểu quyết | CRM-058 kiểm tra chính sách giữ phiếu hiện hành. Yêu cầu xóa toàn bộ đợt đã có phiếu cần xác nhận riêng vì ảnh hưởng tính toàn vẹn kết quả. |
| SMS/thông báo Zalo | CRM-023 kiểm tra yêu cầu xuất hiện trong Mini App. Không giả định đã triển khai SMS hoặc Zalo OA push cho số chưa đăng ký. |

## 11. Phiếu ghi kết quả thực tế

| ID testcase | Build/commit | Thiết bị / OS / môi trường | Tester | Ngày giờ VN | Kết quả thực tế | Trạng thái | Bug ID / ảnh / ID GLPI QA |
| --- | --- | --- | --- | --- | --- | --- | --- |
| CRM-___ | | | | | | Chưa chạy | |

Khi báo lỗi: ghi các bước tái hiện, expected/actual, mã HTTP hoặc trạng thái sync đã lọc dữ liệu nhạy cảm, ID ticket/approval QA nếu có. Không dán access token, phone token, App Token, User Token hoặc thông tin thật.

## 12. Kiểm thử tự động bổ trợ

Chạy ở local/test đã cấu hình DB test và GLPI giả lập, không chạy các lệnh làm mới DB trên staging. Từ thư mục gốc dự án:

~~~powershell
cd backend
php artisan test --filter=MiniCrm
cd ..
node --test mini-app/tests/*.test.mjs
npm --prefix mini-app run build:testing
~~~

Nếu được phép kiểm tra vận hành staging, chạy kiểm tra kết nối bằng lệnh artisan hiện có, xác minh cả backend app lẫn scheduler. Lệnh đồng bộ có thể ghi GLPI, chỉ chạy khi scope QA và trạng thái request đã được kiểm tra; không dùng retry cưỡng bức với yêu cầu uncertain. Xem UI_HANDOFF.md để biết API và quy trình reconcile theo phiên bản.

**Tiêu chí nghiệm thu:** toàn bộ P0 và P1 thuộc phạm vi phát hành phải đạt trên build tương ứng; các gap hoặc ca không áp dụng cần người phụ trách xác nhận, P2 còn lỗi phải được ghi nhận. Chưa có ca thủ công nào được thực thi khi lập tài liệu này.
