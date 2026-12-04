# A6A · Đăng nhập và kiểm thử API bằng Postman

**Cập nhật backend ngày 02/12/2026.** Tài liệu dựa trên cấu hình trong repo và danh sách route Laravel. Docker daemon từ chối truy cập trong phiên rà soát, nên trạng thái container, tài khoản đã khởi tạo và thiết lập API trên các instance chưa được xác minh trực tiếp. Thông tin Prod về SSO được lấy từ cuộc trao đổi của dự án.

## 1. Link và tài khoản

| Hệ thống | Link hoặc địa chỉ | Tài khoản và cách lấy quyền |
| --- | --- | --- |
| **Discourse A6A** | [forum.alnataplus.com/login](https://forum.alnataplus.com/login) theo `DISCOURSE_HOSTNAME`. Compose publish HTTP qua cổng `8090`, đồng thời cấu hình ép HTTPS. Dùng domain qua proxy khi thử đăng nhập. | `admin@alnataplus.com` là email trong `DISCOURSE_DEVELOPER_EMAILS`. Repo chưa xác nhận tài khoản đã được tạo và không có mật khẩu web. Với instance đã bật SSO, dùng tài khoản Authentik được cấp quyền. |
| **GLPI A6A** | Repo chưa có domain GLPI hoặc cổng publish ra máy host. Service `glpi_web` nằm trong mạng Docker `diamonda6_net`. Xem cách mở local ở mục 4. | `glpi` / `glpi` là tài khoản mặc định của **bản cài mới**, nếu chưa đổi. Với dữ liệu đang dùng, lấy tài khoản từ quản trị viên GLPI. `GLPI_DB_USER=glpi` trong env là tài khoản MariaDB. |
| **Authentik** | [Đăng nhập local](http://localhost:9000/if/flow/default-authentication-flow/), [trang quản trị local](http://localhost:9000/if/admin/) và [thiết lập lần đầu](http://localhost:9000/if/flow/initial-setup/). Compose còn publish HTTPS ở cổng `9002`. Domain Prod chưa có trong repo. | User quản trị ban đầu là `akadmin`. Mật khẩu được đặt khi thiết lập lần đầu. Repo không khai báo `AUTHENTIK_BOOTSTRAP_PASSWORD` hay token bootstrap. |
| **Discourse Celadon** | Host cấu hình là `celadon-forum`. Compose không publish cổng web, nên cần domain hoặc reverse proxy của môi trường chạy. | `admin@celadoncity.org` là email trong `DISCOURSE_DEVELOPER_EMAILS`. Repo chưa xác nhận có tài khoản hoặc mật khẩu web tương ứng. |
| **Trang đăng ký A6A** | [diamonda6-dk.t-plus.vn](https://diamonda6-dk.t-plus.vn/) theo cuộc trao đổi. | Dùng tài khoản công ty được cấp quyền Cloudflare Access. Đây là bước truy cập trang đăng ký, khác với các tài khoản quản trị ở trên. |

`POSTGRES_PASSWORD`, `GLPI_DB_PASSWORD`, `PG_PASS` và `AUTHENTIK_SECRET_KEY` trong các file `env.docker` phục vụ cơ sở dữ liệu hoặc cấu hình ứng dụng. Mật khẩu web và API token hiện hành cần lấy từ người đang quản trị hệ thống.

### Thiết lập quản trị ở môi trường local

- **Authentik mới** · Mở link thiết lập lần đầu để đặt mật khẩu cho `akadmin`. Nếu đây là instance local đã khởi tạo, bạn có quyền quản trị và cần đổi mật khẩu, chạy trong thư mục `authentik`:

  ```powershell
  docker compose --env-file env.docker exec server ak changepassword akadmin
  ```

- **Discourse mới** · Hoàn tất bước đăng ký quản trị sau khi cài đặt. Nếu cần tạo quản trị bằng console trên instance local, tài liệu Discourse hướng dẫn chạy `rake admin:create` trong thư mục Rails của container `web` (`a6a_discourse_web` với A6A). Với Prod có dữ liệu, dùng tài khoản được cấp quyền qua Authentik.
- **GLPI mới** · Sau khi cài xong, đăng nhập bằng tài khoản mặc định nếu nó còn hiệu lực và đặt mật khẩu riêng ngay. Dùng tài khoản đã cấp cho hệ thống có dữ liệu.

## 2. API hiện có

| Thành phần | Có thể kiểm thử |
| --- | --- |
| **Laravel** | `GET /up` kiểm tra ứng dụng. `php artisan route:list` xác nhận có thêm API Zalo và bridge OAuth theo mục Backend Zalo và Authentik. |
| **Authentik** | REST API v3 có sẵn. Dùng API token để đọc hoặc tạo tài khoản theo quyền của token. Tạo user qua API chưa thiết lập phiên đăng nhập SSO cho người dùng. |
| **Discourse** | REST API có sẵn. Request cần quyền thì dùng `Api-Key` và `Api-Username`. Repo không có khóa API Discourse. |
| **GLPI** | Có REST API. Ví dụ bên dưới dùng REST V1, với điều kiện API đã bật trên instance. Image đang dùng tag `latest`, nên kiểm tra phiên bản và tài liệu API trên trang quản trị. |
| **Zalo Mini App** | Có SDK Zalo trong dependencies. Giao diện Mini App hiện hiển thị màn hình khởi tạo. Lấy token người dùng cần chạy Mini App trong Zalo trên thiết bị thật. |

## 3. Chạy từng request trong Postman

Tạo một Environment cho **A6A Local/Test**. Đặt `laravel_base` là `http://127.0.0.1:8000`, `authentik_base` là `http://localhost:9000`, `discourse_base` theo domain Discourse bạn được cấp quyền và `glpi_base` theo địa chỉ ở mục 4 hoặc domain do quản trị viên cung cấp. Giữ token trong Postman Vault hoặc giá trị local riêng; dùng giá trị mẫu khi export collection. Dùng Postman Desktop khi gọi `localhost`.

### Laravel · kiểm tra backend

Từ thư mục gốc repo, chạy:

```powershell
cd .\zalo-mini-discourse\backend
php artisan serve --host=127.0.0.1 --port=8000
```

Trong Postman, gửi **GET** `{{laravel_base}}/up`, chọn **No Auth**. Kỳ vọng `200` khi Laravel chạy. Route này có thể trả HTML. Nó chỉ kiểm tra backend khởi động.

### Authentik · đọc tài khoản và thử tạo user trên local/test

1. Trong Authentik, tạo hoặc chọn service account dành cho tích hợp. Vào **Directory → Tokens and App passwords → Create**, chọn **Intent: API Token** và cấp quyền đọc hoặc tạo user theo ca thử.
2. Gửi **GET** `{{authentik_base}}/api/v3/core/users/?page_size=1`. Ở **Authorization**, chọn **Bearer Token**, dùng giá trị `{{authentik_token}}`. Kỳ vọng `200` khi token có quyền đọc user.
3. Để kiểm thử việc cấp tài khoản, gửi **POST** `{{authentik_base}}/api/v3/core/users/` với cùng cách xác thực. Chọn **Body → raw → JSON**. Chỉ gửi ở instance local/test vì request này tạo tài khoản thật trong instance đó.

   ```json
   {
     "username": "a6a-postman-test",
     "name": "A6A Postman Test",
     "type": "internal",
     "is_active": true
   }
   ```

   Kỳ vọng `201`. Đổi `username` nếu trùng. Request xác nhận quyền cấp tài khoản, còn việc mở phiên SSO cần thử bằng luồng trình duyệt.

### Discourse · đọc danh mục và thông tin site

1. Mở **Admin → API → Keys**, tạo key dành cho tài khoản và phạm vi kiểm thử. Đặt `discourse_api_key` và `discourse_api_username` theo cấu hình key. `discourse_api_username` là username Discourse, có thể khác email đăng nhập.
2. Gửi **GET** `{{discourse_base}}/site.json`, chọn **No Auth** trong Postman và điền Headers:

   ```http
   Accept: application/json
   Api-Key: {{discourse_api_key}}
   Api-Username: {{discourse_api_username}}
   ```

   Kỳ vọng `200` với JSON thông tin site. Site công khai có thể cho đọc endpoint này ngay cả khi không gửi key. Nếu muốn xác nhận key có quyền quản trị, dùng **GET** `{{discourse_base}}/admin/users/list/active.json` trên môi trường test với key có quyền phù hợp.

### GLPI · khởi tạo phiên REST V1 và đọc ticket

1. Trong GLPI, bật REST API tại **Setup → General → API**. Tạo hoặc chọn API client để lấy `glpi_app_token`. Với user test đã được cấp quyền, lấy token API cá nhân trong phần tùy chọn tài khoản và đặt `glpi_user_token`.
2. Gửi **GET** `{{glpi_base}}/apirest.php/initSession`. Chọn **No Auth** trong Postman và nhập các header sau:

   ```http
   App-Token: {{glpi_app_token}}
   Authorization: user_token {{glpi_user_token}}
   ```

3. Kỳ vọng `200` có trường `session_token`. Lưu vào `glpi_session_token`, rồi gửi **GET** `{{glpi_base}}/apirest.php/Ticket?range=0-9` với các header sau:

   ```http
   App-Token: {{glpi_app_token}}
   Session-Token: {{glpi_session_token}}
   ```

4. Khi thử xong, gọi **GET** `{{glpi_base}}/apirest.php/killSession` với cùng các header của bước 3. Nếu API trả lỗi xác thực, kiểm tra `App-Token`, token user, phạm vi IP của API client và profile/entity của user. Nếu nhận HTML hoặc redirect đến Cloudflare, kiểm tra domain và quyền truy cập trước khi kiểm tra token.

## 4. Mở GLPI trên máy local khi chưa có domain

Nếu stack demo chạy trên máy bạn, có thể thêm tạm file `a6a-glpi/compose.local.yaml` để publish riêng cho loopback. Đây là cấu hình đề xuất, chưa được ghi vào repo.

```yaml
services:
  glpi_web:
    ports:
      - "127.0.0.1:8081:80"
```

Trong thư mục `a6a-glpi`, kiểm tra mạng ngoài và chạy riêng service web:

```powershell
docker network inspect diamonda6_net --format '{{.Name}}'
docker compose --env-file env.docker -f compose.yaml -f compose.local.yaml up -d glpi_web
```

Nếu chưa có mạng `diamonda6_net`, thiết lập mạng demo trước vì Compose khai báo mạng này là `external`. Sau khi container chạy, mở [http://127.0.0.1:8081/](http://127.0.0.1:8081/). Nếu instance phục vụ trong thư mục con `/glpi`, mở [http://127.0.0.1:8081/glpi/](http://127.0.0.1:8081/glpi/). Đặt `glpi_base` theo URL mở được, bỏ dấu `/` cuối.

## 5. Luồng triển khai đã thống nhất

1. **Zalo Mini App** lấy thông tin ủy quyền trên thiết bị thật sau khi khách cấp quyền.
2. **Laravel** xác minh danh tính với Zalo ở backend. Dùng App ID và ID người dùng Zalo đã xác minh để tra liên kết. Với tài khoản cũ, yêu cầu người dùng chứng minh quyền sở hữu trước khi liên kết.
3. **Authentik** tạo hoặc liên kết tài khoản. Hoàn tất phiên đăng nhập qua flow phù hợp để người dùng có thể chuyển sang từng ứng dụng.
4. **Discourse** dùng tích hợp SSO hiện có ở môi trường đã cấu hình. Kiểm tra tài khoản cũ vào đúng hồ sơ và giữ được dữ liệu. Kiểm chứng luồng cấp tài khoản từ Mini App trước khi tắt đăng ký trực tiếp trên diễn đàn.
5. **GLPI** đăng nhập qua Authentik sau khi tích hợp SSO cho GLPI, gán đúng profile/entity. Thử chuyển qua lại giữa Discourse và GLPI trên iOS và Android để xác nhận khả năng dùng lại phiên Authentik.

**Thứ tự demo:** test `/up` và API từng dịch vụ trong Postman, sau đó test Zalo → Authentik → Discourse trên thiết bị thật, rồi thêm GLPI. Postman xác nhận API và quyền; việc dùng chung phiên cần kiểm thử trên WebView.

## Tài liệu tham chiếu

- [Authentik · thiết lập lần đầu](https://docs.goauthentik.io/install-config/first-steps/) · [API token](https://docs.goauthentik.io/users-sources/user/account-types/service-accounts/) · [Xác thực API](https://api.goauthentik.io/authentication/) · [Tạo user qua API](https://api.goauthentik.io/reference/core-users-create/).
- [Discourse · API](https://docs.discourse.org/) · [Cấu hình API key](https://meta.discourse.org/t/create-and-configure-an-api-key/230124) · [Tạo admin từ console](https://meta.discourse.org/t/create-an-admin-account-from-the-console/17274).
- [GLPI · REST API V1](https://help.glpi-project.org/documentation/modules/configuration/general/api/api) · [REST API V2](https://help.glpi-project.org/documentation/modules/configuration/general/api/restful-api-v2) · [Tài khoản mặc định của image Diouxx](https://github.com/DiouxX/docker-glpi#default-accounts).
- [Zalo Mini App · kiểm thử trên thiết bị thật](https://docs.zaloplatforms.com/docs/MA/intro/getting-started/frequently-solved-issues).

## Backend Zalo và Authentik

Từ `zalo-mini-discourse/backend`, cài dependencies từ lockfile và chạy migration. Với PHP Laragon hiện tại, bật `pdo_sqlite` trong PHP CLI để chạy `php artisan migrate` và `php artisan serve`. Nếu chỉ muốn bật cho từng lệnh, chạy `php -d extension=pdo_sqlite artisan migrate`, rồi `php -d extension=pdo_sqlite -S 127.0.0.1:8000 -t public`.

Điền biến tích hợp trong `backend/.env` theo `.env.example`. Lấy App ID/secret Web Login Zalo từ app SMB và cấu hình callback HTTPS `/auth/zalo/callback`. Dùng đúng HTTPS hostname của mỗi dịch vụ đang chạy, vì URL tunnel trong hai tài liệu bàn giao thuộc môi trường cũ.

| Cấu hình | Giá trị cần dùng |
| --- | --- |
| Authentik OAuth Source | Slug `zalo-bridge`, Consumer Key và Secret khớp `AUTHENTIK_OAUTH_CLIENT_ID` và `AUTHENTIK_OAUTH_CLIENT_SECRET`. Callback Strict là `https://<authentik>/source/oauth/callback/zalo-bridge/`. |
| Endpoint của Source | `GET /oauth/authorize`, `POST /oauth/token`, `GET /oauth/userinfo` trên HTTPS hostname Laravel. Scope `*profile`, PKCE `S256`. |
| Khoá bridge | `AUTHENTIK_OAUTH_PRIVATE_KEY` là nội dung RSA private PEM ít nhất 2048 bit, mã hóa Base64. Tạo một khóa mới cho triển khai này và giữ trong `.env`. |
| Cấp tài khoản Authentik | Bật `AUTHENTIK_PROVISION_USERS` và cấp token service account với quyền xem và thêm user. Khi bật cả Source enrollment và cấp tài khoản qua API, ánh xạ `preferred_username` và cấu hình Source liên kết theo **username đúng bằng** `zalo-<UUID>` do bridge cấp. Kiểm tra quyền và liên kết bằng tài khoản test trước khi dùng chung hai luồng. |
| Xác nhận phiên quay về Laravel | Bật `AUTHENTIK_WEB_ENABLED` nếu dùng Provider riêng cho bridge. Callback Strict là `https://<bridge>/auth/authentik/callback`; điền Client ID, Secret, slug và Base64 của PEM **công khai** trong `AUTHENTIK_WEB_SIGNING_KEY`. Gán scope `zalo_bridge` và claim `zalo_bridge_sub` theo tài liệu bàn giao. |
| DiscourseConnect | Đặt DISCOURSE_CONNECT_SECRET và callback HTTPS chính xác tới /session/sso_login của diễn đàn. Xem cấu hình đầy đủ trong [README của Mini App](mini-app/README.md). |
| Discourse và GLPI qua Authentik | Khi dùng phương án SSO tập trung, cấu hình mỗi ứng dụng là một Provider Authentik riêng theo OIDC hoặc SAML mà ứng dụng hỗ trợ. Laravel cung cấp Source Zalo chung. Cấu hình nhóm/quyền của từng Provider ở Authentik và yêu cầu email đã xác minh ở ứng dụng cần email. |

### Chạy bridge bằng Docker

Từ thư mục `zalo-mini-discourse`, mở Docker Desktop rồi chạy:

```powershell
docker compose --env-file env.docker config --quiet
docker compose --env-file env.docker up -d --build --wait --wait-timeout 120
docker compose --env-file env.docker ps
curl.exe -fsS -o NUL -w "%{http_code}\n" http://localhost:8443/up
```

Compose chạy PHP-FPM, Nginx, PostgreSQL và Redis trong project `zalo-connect-bridge`. Laravel tự chạy migration trước khi PHP-FPM nhận request. PostgreSQL trong Docker dùng volume riêng và không có dữ liệu từ SQLite của Laragon. Với Postman, đặt `laravel_base=http://localhost:8443`. Cổng mặc định chỉ mở trên máy này.

`env.docker` chứa APP_KEY, mật khẩu DB, client secret của OAuth Source và khóa riêng RSA đã tạo ở máy này. `env.docker.example` liệt kê cấu hình để dựng một bản mới. Giữ nguyên các khóa và mật khẩu DB khi chạy lại cùng volume. Để thử đăng nhập thật, điền biến Zalo và Authentik trong **`env.docker`**. Khi gắn domain HTTPS, đặt `APP_URL` theo domain đó, bật `SESSION_SECURE_COOKIE=true` và khai báo callback trùng khớp ở Zalo Developer Console và Authentik. Chỉ share client ID và client secret với Authentik khi cấu hình Consumer của Source.

```powershell
docker compose --env-file env.docker up -d --wait
docker compose --env-file env.docker logs --tail 100 app nginx
```

Sau khi chỉnh `env.docker`, lệnh `up` tạo lại service có cấu hình thay đổi. Chế độ mail local ghi mã xác minh vào log `app`. Dùng SMTP khi gửi email đến người dùng thật.

### Build lại backend và đăng nhập quản trị

Sau khi đổi mã nguồn, chạy `bash ./backend/restart.sh` từ `zalo-mini-discourse`. Script dùng đúng `env.docker`, cập nhật image và đợi health check. PostgreSQL và Redis dùng lại volume hiện có.

Sau khi khởi động, mở [trang quản trị Laravel](http://localhost:8443/admin/login). Dùng `BACKEND_ADMIN_EMAIL` và `BACKEND_ADMIN_PASSWORD` trong `env.docker` của bridge. Container tạo tài khoản sau migration. Để đổi mật khẩu, cập nhật biến trong `env.docker` và chạy lại script. Tài khoản này dành cho Laravel, dùng phiên riêng với đăng nhập Zalo.

### Lưu và kiểm tra token trong admin

Mở `/admin` sau khi đăng nhập quản trị Laravel. Mỗi dịch vụ có nút **Lưu** để ghi cấu hình và **Kiểm tra** để thử thông tin đang nhập. Dùng URL gốc mà **container backend** truy cập được. Ví dụ, `localhost` trong container backend chỉ tới chính container đó. Khi GLPI được phục vụ dưới thư mục con, nhập cả đường dẫn `/glpi`, bỏ phần `/apirest.php`.

| Dịch vụ | Thông tin cần nhập |
| --- | --- |
| Authentik | URL gốc, API Token của service account. Sau khi lưu, backend dùng token này để cấp tài khoản khi `AUTHENTIK_PROVISION_USERS=true`. |
| Discourse | URL diễn đàn, API Key, API Username đúng với key. Phép thử gọi `/session/current.json` để xác nhận tài khoản nhận diện được. |
| GLPI | URL gốc, User Token và App-Token nếu API client yêu cầu. Bật REST API V1 để kiểm tra khởi tạo và đóng phiên. |

Để trống ô token nếu giữ token đã cấu hình cùng URL. Khi đổi URL, nhập lại token. Token lưu mã hóa trong PostgreSQL của bridge và cần đúng `APP_KEY` để đọc lại. Bước kiểm tra API chưa xác nhận cấu hình SSO hay quyền tạo tài khoản.

### Postman cho Mini App

Dùng token SDK thật từ Zalo Mini App trên thiết bị test. Gửi JSON với header `Accept: application/json` theo trình tự:

1. `POST /api/v1/auth/zalo/miniapp` với `access_token` để xác minh Zalo. Kết quả đạt trả `registration_complete=true`. Khi gửi thêm `phone_token`, dùng `ZALO_MINIAPP_APP_SECRET` nếu Mini App có secret riêng.
2. `POST /api/v1/auth/zalo/miniapp/discourse` với `access_token` và `return_path` như `/latest`. Mở `launch_url` trong WebView. Sau lần đầu, liên kết đó hết hiệu lực. Kiểm tra Discourse vào thẳng diễn đàn mà không yêu cầu kích hoạt email.
3. Nếu cư dân đã có tài khoản Zalo Web riêng, gọi `POST /api/v1/auth/zalo/miniapp/link-code`, mở `/me` sau khi đăng nhập Zalo Web và nhập mã dùng một lần. Liên kết trước lần đầu mở diễn đàn từ Mini App.
