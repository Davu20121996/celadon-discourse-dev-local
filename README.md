# Celadon · Diamond Alnata Plus

**[Roadmap và phân công](ROADMAP.md) · [Bản đồ chức năng](ROADMAP.md#ban-do) · [Triển khai Dockhand](DOCKHAND.md) · [Mini App](mini-app/README.md)**

## Bàn giao ngày 16/12/2026

| Khu vực | Thay đổi gần nhất | Việc cần kiểm tra trước phát hành |
|---|---|---|
| Backend · Admin | Chọn cư dân bằng Excel hoặc @username, tách khóa nhóm, chia tab quản trị | **CD-01** xác minh quyền cu-dan. **AD-01** kiểm tra lưu ở từng tab |
| Backend · Trang công khai | Trang Diamond nền sáng, chữ xanh, ảnh WebP theo màn hình | **WEB-01** kiểm tra bản đóng gói có đủ ảnh, CSS, JS và không ảnh hưởng /login |
| Mini App · Zalo | Thu gọn nút liên hệ, cập nhật hiển thị tài liệu nhúng | **MA-01** thử trên điện thoại. **MA-02** đo dung lượng ảnh |
| Liên thông | Đăng nhập, liên kết cư dân, tương tác diễn đàn, hỗ trợ GLPI | **QA-01** đối chiếu cùng tài khoản và quyền trước khi đổi API |

**Kết quả local** — backend đạt 119/119 kiểm thử, Mini App đạt 17/17 kiểm thử và build testing thành công. Chưa xác nhận phiên bản đang chạy trên Dockhand hoặc Zalo.

## Kiểm tra trước khi nhận việc

Chạy từ thư mục gốc bằng PowerShell. Lệnh chỉ đọc Git và danh sách nhiệm vụ, không gọi API hoặc triển khai.

~~~powershell
.\project-status.ps1
~~~

Bảng trên là mốc bàn giao thủ công. Lệnh trên cho biết nhánh hiện tại, tệp chưa commit và ba commit mới nhất của từng phần. Khi tách bản phát hành, kiểm tra cả tệp mới có dấu `??`. Đừng gộp trang chủ Diamond với giao diện admin chỉ vì cả hai nằm trong backend.

1. Chọn mã việc trong [roadmap](ROADMAP.md). Xem cột phạm vi và điều kiện nghiệm thu.
2. Kiểm tra các phần dùng chung trong [bản đồ](ROADMAP.md#ban-do). Nếu chỉ sửa admin, giữ nguyên API và mã Mini App.
3. Sau khi kiểm thử, cập nhật trạng thái và ghi rõ môi trường đã xác minh. Khi bàn giao, cập nhật bảng trên và ghi mã việc trong commit, ví dụ `[CD-01] Kiểm tra quyền thêm thành viên cu-dan`.

Không đưa khóa API, số điện thoại thật hoặc nội dung tệp môi trường vào nhật ký.
