## **1. Đăng nhập và phân quyền**

| ID      | Người test          | Nội dung kiểm thử                   | Kết quả mong đợi                                        | Trạng thái |ký hiệu o:pass  x:faill
| ------- | ------------------- | ----------------------------------- | ------------------------------------------------------- | ---------- |
| CRM-001 | Khách vãng lai      | Truy cập CRM khi chưa xác thực Zalo | Yêu cầu xác thực, không lộ dữ liệu riêng tư             | Chưa test  |o
| CRM-002 | Chủ hộ              | Kiểm tra menu Thành viên            | Hiển thị menu quản lý thành viên                        | Chưa test  |o
| CRM-003 | Đồng sở hữu         | Kiểm tra menu Thành viên            | Hiển thị menu quản lý thành viên                        | Chưa test  |o
| CRM-004 | Khách thuê đại diện | Kiểm tra menu Thành viên            | Hiển thị menu quản lý thành viên                        | Chưa test  |o
| CRM-005 | Cư dân              | Kiểm tra quyền quản lý thành viên   | Không được thêm, xóa thành viên                         | Chưa test  |o
| CRM-006 | Khách vãng lai      | Kiểm tra quyền quản lý căn hộ       | Không được quản lý căn hộ                               | Chưa test  |o
| CRM-007 | Super Admin         | Chuyển MiniCRM sang Inactive        | Không cấp quyền thật cho cư dân                         | Chưa test  |o
| CRM-008 | Admin               | Kiểm tra danh sách người dùng       | Hiện tài khoản liên kết Discourse Active và avatar Zalo | Chưa test  |o

## **2. Quản lý căn hộ và thành viên**

| ID      | Người test          | Nội dung kiểm thử                       | Kết quả mong đợi                                        | Trạng thái |
| ------- | ------------------- | --------------------------------------- | ------------------------------------------------------- | ---------- |
| CRM-009 | Chủ hộ              | Xem danh sách căn hộ của mình           | Hiển thị đầy đủ các căn hộ liên kết                     | Chưa test  |o
| CRM-010 | Chủ hộ              | Chuyển tab giữa các căn hộ              | Hiển thị đúng thành viên, thẻ và yêu cầu từng căn       | Chưa test  |o
| CRM-011 | Admin               | Kích hoạt căn hộ chưa có chủ hộ         | Không cho chuyển Active                                 | Chưa test  |o
| CRM-012 | Admin               | Thêm chủ hộ chính thứ hai               | Không cho tồn tại hai chủ hộ chính                      | Chưa test  |
| CRM-013 | Admin               | Tạo căn hộ 2 phòng ngủ                  | Giới hạn 7 người đang ở                                 | Chưa test  |
| CRM-014 | Admin               | Tạo căn hộ 3 phòng ngủ                  | Giới hạn 10 người đang ở                                | Chưa test  |
| CRM-015 | Admin               | Bỏ tích chủ hộ đang sống tại căn hộ 2PN | Cho phép 7 người ở và 1 chủ hộ không ở                  | Chưa test  |
| CRM-016 | Admin               | Bỏ tích chủ hộ đang sống tại căn hộ 3PN | Cho phép 10 người ở và 1 chủ hộ không ở                 | Chưa test  |
| CRM-017 | Admin               | Đổi chủ hộ thành khách thuê đại diện    | Yêu cầu chọn chủ hộ mới nếu căn Active                  | Chưa test  |
| CRM-018 | Khách thuê đại diện | Xem thông tin chủ hộ và đồng sở hữu     | Chỉ thấy slot và số lượng, không thấy thông tin cá nhân | Chưa test  |
| CRM-019 | Chủ hộ              | Xem slot thành viên                     | Slot trống có nút thêm, slot có người xem được chi tiết | Chưa test  |
| CRM-020 | Admin               | Thêm hồ sơ con nhỏ chưa có Zalo         | Tạo được hồ sơ và tính vào sức chứa căn hộ              | Chưa test  |

## **3. Thêm thành viên bằng số điện thoại**

| ID      | Người test          | Nội dung kiểm thử                           | Kết quả mong đợi                        | Trạng thái |
| ------- | ------------------- | ------------------------------------------- | --------------------------------------- | ---------- |
| CRM-021 | Chủ hộ              | Thêm thành viên bằng SĐT                    | Tạo thành công lời mời                  | Chưa test  |
| CRM-022 | Đồng sở hữu         | Thêm thành viên bằng SĐT                    | Tạo thành công lời mời                  | Chưa test  |
| CRM-023 | Khách thuê đại diện | Thêm thành viên bằng SĐT                    | Tạo thành công lời mời                  | Chưa test  |
| CRM-024 | Cư dân              | Thử thêm thành viên                         | Không được phép                         | Chưa test  |
| CRM-025 | Chủ hộ              | Nhập SĐT 10 số bắt đầu bằng 0               | Chấp nhận SĐT hợp lệ                    | Chưa test  |
| CRM-026 | Chủ hộ              | Nhập SĐT 11 số bắt đầu bằng 84              | Chấp nhận SĐT hợp lệ                    | Chưa test  |
| CRM-027 | Chủ hộ              | Nhập SĐT quá 11 số                          | Báo không hợp lệ                        | Chưa test  |
| CRM-028 | Chủ hộ              | Nhập SĐT chứa chữ hoặc ký tự đặc biệt       | Báo không hợp lệ                        | Chưa test  |
| CRM-029 | Chủ hộ              | Thêm thành viên không nhập nội dung lời mời | Vẫn gửi được lời mời                    | Chưa test  |
| CRM-030 | Chủ hộ              | Thêm thành viên khi căn hộ đã đầy           | Không cho thêm                          | Chưa test  |
| CRM-031 | Chủ hộ              | Thêm trùng SĐT trong cùng căn hộ            | Không tạo trùng thành viên hoặc lời mời | Chưa test  |
| CRM-032 | Chủ hộ              | Kiểm tra slot sau khi gửi lời mời           | Slot hiển thị trạng thái Chờ xác nhận   | Chưa test  |
| CRM-033 | Chủ hộ              | Thử thêm thành viên với vai trò khác        | Chỉ cho phép thêm vai trò Thành viên    | Chưa test  |

## **4. Xác nhận lời mời và liên kết Zalo**

| ID      | Người test     | Nội dung kiểm thử                      | Kết quả mong đợi                             | Trạng thái |
| ------- | -------------- | -------------------------------------- | -------------------------------------------- | ---------- |
| CRM-034 | Người nhận     | Mở Mini App khi có lời mời phù hợp     | Hiển thị yêu cầu tham gia căn hộ             | Chưa test  |
| CRM-035 | Người nhận     | Nhập đúng SĐT đã được mời              | Tạo yêu cầu chờ chủ hộ xác nhận              | Chưa test  |
| CRM-036 | Người nhận     | Nhập sai SĐT                           | Không được liên kết căn hộ                   | Chưa test  |
| CRM-037 | Chủ hộ         | Duyệt yêu cầu tham gia                 | Người nhận trở thành thành viên              | Chưa test  |
| CRM-038 | Người nhận     | Từ chối lời mời                        | Cập nhật trạng thái và giải phóng slot       | Chưa test  |
| CRM-039 | Chủ hộ         | Hủy lời mời đang chờ                   | Hủy thành công và giải phóng slot            | Chưa test  |
| CRM-040 | Người nhận     | Sử dụng lại lời mời đã được xác nhận   | Không được liên kết lần thứ hai              | Chưa test  |
| CRM-041 | Hai người dùng | Cùng xác nhận một lời mời              | Chỉ một liên kết hợp lệ được tạo             | Chưa test  |
| CRM-042 | Chủ hộ         | Cấp mã liên kết cho hồ sơ chưa có Zalo | Sinh mã liên kết sử dụng được                | Chưa test  |
| CRM-043 | Thành viên     | Sử dụng mã liên kết hồ sơ có sẵn       | Gắn Zalo vào hồ sơ, không tăng số thành viên | Chưa test  |
| CRM-044 | Thành viên     | Sử dụng mã đã hết hạn hoặc đã dùng     | Không được liên kết                          | Chưa test  |

## **5. Xác minh căn hộ và GLPI Approval**

| ID      | Người test          | Nội dung kiểm thử                    | Kết quả mong đợi                                          | Trạng thái |
| ------- | ------------------- | ------------------------------------ | --------------------------------------------------------- | ---------- |
| CRM-045 | Cư dân              | Mở màn hình xác minh căn hộ          | Hiển thị danh sách chọn căn hộ, không nhập mã tự do       | Chưa test  |
| CRM-046 | Khách vãng lai      | Xác minh khi chưa được cấp căn hộ    | Hướng dẫn liên hệ BQL                                     | Chưa test  |
| CRM-047 | Cư dân              | Thử gửi yêu cầu xác minh căn hộ khác | Backend từ chối yêu cầu trái quyền                        | Chưa test  |
| CRM-048 | Khách thuê đại diện | Gửi yêu cầu xác minh                 | Không yêu cầu nhập ngày hết hạn khi gửi                   | Chưa test  |
| CRM-049 | Cư dân              | Gửi yêu cầu xác minh hợp lệ          | Sinh Service Request và Approval trên GLPI                | Chưa test  |
| CRM-050 | Cư dân              | Gửi lại yêu cầu đang chờ             | Không tạo ticket GLPI trùng                               | Chưa test  |
| CRM-051 | Admin               | Duyệt yêu cầu bằng ghi chú           | GLPI ghi nhận quyết định và liên kết nếu hợp lệ           | Chưa test  |
| CRM-052 | Admin               | Từ chối yêu cầu xác minh             | GLPI cập nhật từ chối, không cấp quyền                    | Chưa test  |
| CRM-053 | Admin               | Duyệt ticket bị vướng quy tắc chủ hộ | Ticket được duyệt, giữ quyền cũ và báo chờ xử lý liên kết | Chưa test  |
| CRM-054 | Cư dân              | Xem lịch sử xác minh                 | Hiện trạng thái, thời gian và kết quả chính xác           | Chưa test  |

## **6. Quản lý thẻ cư dân và phương tiện**

| ID      | Người test | Nội dung kiểm thử                      | Kết quả mong đợi                                | Trạng thái |
| ------- | ---------- | -------------------------------------- | ----------------------------------------------- | ---------- |
| CRM-055 | Chủ hộ     | Gửi yêu cầu cấp thẻ cư dân             | Sinh yêu cầu cấp thẻ GLPI                       | Chưa test  |
| CRM-056 | Chủ hộ     | Gửi yêu cầu cấp thẻ xe máy             | Sinh yêu cầu GLPI, lưu biển số                  | Chưa test  |
| CRM-057 | Chủ hộ     | Gửi yêu cầu cấp thẻ hoặc ô xe ô tô     | Sinh yêu cầu GLPI, lưu thông tin xe             | Chưa test  |
| CRM-058 | Chủ hộ     | Chọn thành viên sử dụng thẻ            | Hiển thị đúng thành viên trong căn hộ           | Chưa test  |
| CRM-059 | Chủ hộ     | Cấp thẻ cho người thuộc căn hộ khác    | Không được phép                                 | Chưa test  |
| CRM-060 | Chủ hộ     | Gửi yêu cầu thẻ xe nhưng thiếu biển số | Báo thiếu thông tin bắt buộc                    | Chưa test  |
| CRM-061 | Admin      | Duyệt yêu cầu cấp thẻ                  | GLPI ghi nhận Approval, thẻ được cấp đúng người | Chưa test  |
| CRM-062 | Admin      | Từ chối yêu cầu cấp thẻ                | Không phát hành thẻ                             | Chưa test  |
| CRM-063 | Cư dân     | Xem thẻ cá nhân và báo mất thẻ         | Chỉ thao tác được thẻ thuộc quyền của mình      | Chưa test  |

## **7. Biểu quyết và bỏ phiếu**

| ID      | Người test                               | Nội dung kiểm thử                                 | Kết quả mong đợi                                         | Trạng thái |
| ------- | ---------------------------------------- | ------------------------------------------------- | -------------------------------------------------------- | ---------- |
| CRM-064 | Admin                                    | Tạo biểu quyết Đồng ý/Không đồng ý                | Sinh đúng hai lựa chọn                                   | Chưa test  |
| CRM-065 | Admin                                    | Tạo biểu quyết bầu tổ trưởng                      | Tạo được nhiều ứng viên để lựa chọn                      | Chưa test  |
| CRM-066 | Người dùng Zalo                          | Bỏ phiếu theo tài khoản                           | Mỗi tài khoản được bỏ một phiếu                          | Chưa test  |
| CRM-067 | Chủ hộ, đồng sở hữu, khách thuê đại diện | Bỏ phiếu theo căn hộ                              | Mỗi căn hộ có tối đa một phiếu hợp lệ                    | Chưa test  |
| CRM-068 | Cư dân                                   | Bỏ phiếu lần thứ hai trong cùng đơn vị biểu quyết | Hệ thống từ chối, không tăng tổng phiếu                  | Chưa test  |
| CRM-069 | Người chưa xác thực Zalo                 | Bỏ phiếu                                          | Không được phép                                          | Chưa test  |
| CRM-070 | Admin                                    | Đóng và công bố kết quả biểu quyết                | Không nhận phiếu mới, kết quả thống kê chính xác         | Chưa test  |
| CRM-071 | Admin                                    | Xóa đợt biểu quyết chưa có phiếu                  | Xóa đợt và dữ liệu phụ liên quan; bảo vệ đợt đã có phiếu | Chưa test  |

## **8. Trả căn hộ, lịch sử và đồng bộ GLPI**

| ID      | Người test | Nội dung kiểm thử                                               | Kết quả mong đợi                                                                  | Trạng thái |
| ------- | ---------- | --------------------------------------------------------------- | --------------------------------------------------------------------------------- | ---------- |
| CRM-072 | Chủ hộ     | Xóa thành viên khỏi căn hộ                                      | Thu hồi quyền và giải phóng slot, ghi nhận yêu cầu nghiệp vụ                      | Chưa test  |
| CRM-073 | Admin      | Kiểm tra thẻ sau khi trả căn                                    | Thu hồi hoặc xóa các thẻ liên quan đúng căn                                       | Chưa test  |
| CRM-074 | Admin      | Kiểm tra dữ liệu biểu quyết sau khi trả căn                     | Không mất phiếu đã bỏ                                                             | Chưa test  |
| CRM-075 | Admin      | Xem lịch sử căn hộ                                              | Tra cứu được người cũ, xe, thời gian và người thực hiện                           | Chưa test  |
| CRM-076 | Admin      | Kiểm tra ticket GLPI của nghiệp vụ thêm, bớt, xác minh, cấp thẻ | Có Service Request đúng nghiệp vụ và đối chiếu Approval theo luồng                | Chưa test  |
| CRM-077 | Hệ thống   | Kiểm tra khi GLPI mất kết nối hoặc mất phản hồi                 | Báo lỗi đồng bộ, không tạo ticket trùng hoặc cấp quyền sai                        | Chưa test  |
| CRM-078 | Cư dân     | Chuyển tab, đổi căn hộ, mất mạng trên iOS/Android               | Không xuất hiện lỗi AbortError do hủy request nội bộ, không hiển thị nhầm dữ liệu | Chưa test  |

