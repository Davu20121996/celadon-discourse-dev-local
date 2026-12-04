# Demo A6A trên máy local

Stack Docker Compose dành cho Authentik, Discourse và GLPI. Tên project `a6a-zalo-local-demo` tạo network và volume riêng. Các cổng web chỉ bind vào `127.0.0.1`.

## Khởi tạo

Mở Docker Desktop và chạy trong thư mục này:

```powershell
.\Start-Demo.ps1
```

Script tạo `env.docker` nếu chưa có, khởi động các service và thiết lập tài khoản quản trị local. Lần đầu có thể mất vài phút để tải image và khởi tạo dữ liệu. Đợi script hoàn tất trước khi dùng các tài khoản bên dưới.

| Web | Link mặc định | User | Mật khẩu trong `env.docker` |
| --- | --- | --- | --- |
| Authentik | [localhost:19000](http://localhost:19000/) | `akadmin` | `AUTHENTIK_ADMIN_PASSWORD` |
| Discourse | [localhost:18090/login](http://localhost:18090/login) | `admin@a6a-demo.test` | `DISCOURSE_ADMIN_PASSWORD` |
| GLPI | [localhost:18081](http://localhost:18081/) | `glpi` | `GLPI_ADMIN_PASSWORD` |

Có thể thay cổng host bằng các biến `DEMO_*_PORT`. Hãy giữ `env.docker` cùng bộ volume đã khởi tạo. Các mật khẩu trong database được thiết lập khi khởi tạo tài khoản. Việc sửa file env sau đó cần đi kèm thao tác đổi mật khẩu tương ứng trên dịch vụ.

## Chạy lại sau khi đã khởi tạo

```powershell
.\Start-Demo.ps1
```

Nếu lần đầu bị gián đoạn, chạy lại `.\Start-Demo.ps1` để tiếp tục tạo tài khoản. Xem lỗi bằng `docker compose --env-file env.docker logs --tail 100 authentik authentik_worker discourse glpi`.

Các tài khoản ở trên dùng để kiểm tra từng web. Phần Zalo → Laravel → Authentik và SSO tới Discourse/GLPI cần được cấu hình ở bước tích hợp.


## Đăng nhập GLPI trực tiếp từ Mini App Zalo

Luồng **Mở cổng hỗ trợ** xác minh người dùng bằng Zalo. Laravel tìm tài khoản `zalo-<UUID>` đang hoạt động trong Authentik và tạo tài khoản nếu chưa có. Laravel cấp mã dùng một lần cho GLPI. GLPI xác nhận mã với Laravel và mở phiên bằng xác thực ngoài.

1. Giữ tunnel HTTPS của Laravel và tạo tunnel HTTPS cho GLPI, trỏ tới `http://127.0.0.1:18081` hoặc cổng `DEMO_GLPI_PORT` đang dùng.
2. Trong `../env.docker`, đặt `APP_URL` bằng origin HTTPS của Laravel, `GLPI_ZALO_LOGIN_URL` bằng `https://<tunnel-glpi>/a6a-zalo.php` và `GLPI_ZALO_HANDOFF_KEY` bằng 64 ký tự hex ngẫu nhiên. Có thể tạo khóa bằng `[Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32)).ToLowerInvariant()` trong PowerShell 7. Giữ `AUTHENTIK_PROVISION_USERS=true` và kết nối API Authentik có quyền xem, tạo người dùng. Overlay bên dưới dùng cùng khóa từ `../env.docker`.
3. Từ `local-demo`, nạp overlay cho GLPI rồi cập nhật Laravel.

```powershell
.\Start-Demo.ps1 -GlpiZaloOnly
docker compose --project-directory .. --env-file ../env.docker -f ../compose.yaml up -d --build --wait --wait-timeout 180 app
```

4. Trong GLPI, mở **Setup → Authentication → Other authentication methods**, chọn trường đăng nhập **REMOTE_USER**. Trong **Setup → Authentication → Authentication configuration**, bật **Automatically add users**. Kiểm tra người dùng được tạo từ Zalo chỉ nhận profile **Self-Service** trên entity dành cho cư dân.
5. Trên điện thoại, mở **Mở cổng hỗ trợ** với một tài khoản Zalo mới. Kiểm tra vào được GLPI và thấy cùng username `zalo-<UUID>` trong cả hai hệ thống. Mở lần hai bằng cùng tài khoản để kiểm tra mỗi hệ thống vẫn chỉ có một hồ sơ.

`Start-Demo.ps1` tự nạp `compose.glpi-zalo.yaml` khi URL đăng nhập GLPI đã được cấu hình. Nếu WebView báo **Không tìm thấy mục này**, chạy lại `.\Start-Demo.ps1 -GlpiZaloOnly` để cập nhật riêng GLPI. Mở `http://127.0.0.1:18081/a6a-zalo.php` với cổng GLPI đang dùng. HTTP 405 cùng header `X-A6A-GLPI-Session-Binding: active` xác nhận GLPI đã nạp điểm đăng nhập và phần xác minh danh tính theo phiên. Mở lại từ Mini App để thử đăng nhập.

Khi tunnel đổi URL, cập nhật `APP_URL` hoặc `GLPI_ZALO_LOGIN_URL` tương ứng rồi chạy lại lệnh trên.

## Bật đăng nhập Zalo cho Discourse qua tunnel

Điền hostname HTTPS công khai của diễn đàn vào DEMO_DISCOURSE_PUBLIC_HOST trong env.docker của thư mục này. File env.docker ở thư mục cha cung cấp APP_URL và DISCOURSE_CONNECT_SECRET của Laravel. DISCOURSE_CONNECT_CALLBACK phía Laravel phải khớp với URL công khai của diễn đàn kèm /session/sso_login.

Chạy lại riêng Discourse từ thư mục local-demo.

```powershell
docker compose --env-file ../env.docker --env-file env.docker -f compose.yaml -f compose.discourse-connect.yaml up -d --no-deps --wait --wait-timeout 180 discourse
```

Giữ cả hai file Compose khi tạo lại container Discourse trong chế độ SSO. Cấu hình cho trình duyệt dùng HTTPS công khai; tunnel vẫn chuyển tiếp tới cổng local đang publish. Khi SSO đã bật, /session/sso chuyển hướng sang Laravel.
