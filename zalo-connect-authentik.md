# Kết nối đăng nhập Zalo với Authentik

Hướng dẫn cho repo `discourse-via-zalo` và Authentik 2026.8.7. Luồng bắt đầu ở Authentik, qua Laravel bridge để xác thực với Zalo, rồi quay lại Authentik để đăng nhập hoặc liên kết tài khoản.

## Kết nối web bên thứ ba với Authentik đã chạy Zalo

**Web bên thứ ba chỉ kết nối OIDC với Authentik.** Khách bấm đăng nhập trên web đó, Authentik hiển thị **Continue with Zalo** nếu chưa có phiên, rồi trả về callback của web. Khi khách đã có phiên Authentik hợp lệ, Authentik có thể dùng lại phiên theo chính sách đăng nhập.

1. Lấy **callback OIDC chính xác** do web bên thứ ba cung cấp, ví dụ `https://web-khach.example/oidc/callback`. Vào **Authentik → Applications → Applications → New Application → OAuth2/OIDC**, tạo Application và Provider riêng cho web đó. Đăng ký callback theo kiểu **Strict**. Dùng **Confidential** nếu backend giữ được secret. Dùng **Public** với Authorization Code + PKCE S256 nếu web chỉ chạy phía trình duyệt.
2. Trong cấu hình OIDC của web bên thứ ba, điền **Discovery URL** `https://<authentik>/application/o/<slug-web>/.well-known/openid-configuration`, **Client ID**, và **Client Secret** nếu là Confidential. Dùng Authorization Code + PKCE S256, scope `openid profile` và thêm `email` nếu web cần. Lấy URL Discovery từ Provider để dùng đúng issuer. Nếu web không có sẵn OIDC hoặc chỉ hỗ trợ SAML, cần cấu hình theo giao thức mà web đó hỗ trợ.
3. Thử trong InPrivate. Bắt đầu trên web bên thứ ba, chọn Zalo ở Authentik, xác nhận quay về web và vào đúng tài khoản. Nếu web phải tạo hồ sơ nội bộ lần đầu, bật cơ chế tạo user tự động theo khả năng của web và xác nhận các trường bắt buộc. Nếu cần email, kiểm tra Authentik có email hợp lệ đã xác minh cho tài khoản test.

Source `zalo-bridge` hiện có được dùng chung. Web bên thứ ba không cần App ID/Secret Zalo, callback Zalo, ba URL `/oauth/*` của bridge, chứng chỉ pin trong `.env` hay Scope Mapping `zalo_bridge` dành riêng cho luồng bridge → `/me`. Để cấu hình thật cho web thứ ba, cần **tên hoặc nền tảng web, URL HTTPS và callback OIDC mà web cung cấp**.

**Trạng thái đối chiếu ngày 30/11/2026.** Luồng từ trang bridge đã được bật và trang `/me` thực tế hiển thị **Đã xác nhận đăng nhập qua Authentik**. Provider `Zalo Web` có callback Strict đúng domain bridge, đã chọn Scope Mapping Zalo và bật **Include claims in id_token**. Authentik hiển thị liên kết **Zalo** trong **Connected services**. Bộ test Laravel đạt **44 test, 295 assertion**. Việc mở ứng dụng B bằng tài khoản khách thường cần kiểm thử riêng.

## 1. Domain và callback

| Thành phần | URL hiện tại |
|---|---|
| Laravel bridge | `https://artwork-yesterday-take-landscapes.trycloudflare.com` |
| Authentik | `https://limit-progressive-collective-cgi.trycloudflare.com` |
| Zalo → bridge | `https://artwork-yesterday-take-landscapes.trycloudflare.com/auth/zalo/callback` |
| Bridge → Authentik | `https://limit-progressive-collective-cgi.trycloudflare.com/source/oauth/callback/zalo-bridge/` |
| Authentik → web bridge sau khi tạo phiên SSO | `https://artwork-yesterday-take-landscapes.trycloudflare.com/auth/authentik/callback` |

Nếu đổi tunnel, cập nhật mọi URL dùng domain đã đổi. Callback phải khớp chính xác, gồm dấu `/` cuối của callback Authentik. Hai domain cần truy cập được từ trình duyệt. Authentik server cũng cần gọi được bridge qua HTTPS để đổi mã và lấy hồ sơ.

## 2. Các file code và cách luồng chạy

| File | Vai trò |
|---|---|
| [routes/web.php](routes/web.php) | Đăng ký `GET /oauth/authorize` với phiên trình duyệt |
| [bootstrap/app.php](bootstrap/app.php) | Đăng ký `POST /oauth/token` và `GET /oauth/userinfo` cho Authentik gọi từ máy chủ |
| [AuthentikOAuthController.php](app/Http/Controllers/AuthentikOAuthController.php) | Kiểm tra client, callback, state và PKCE S256. Cấp mã, đổi access token và trả hồ sơ bằng bearer token. |
| [ZaloOAuthService.php](app/Services/ZaloOAuthService.php), [ZaloAuthController.php](app/Http/Controllers/ZaloAuthController.php) | Giữ giao dịch OAuth trong session qua lượt đăng nhập Zalo, rồi tiếp tục yêu cầu Authentik sau callback |
| [OAuthRepository.php](app/Auth/Authentik/OAuthRepository.php), [migration](database/migrations/2026_11_30_000001_create_authentik_oauth_tokens_table.php) | Lưu hash của mã định danh và hạn dùng. Đổi mã một lần trong transaction của cơ sở dữ liệu. |
| [composer.json](composer.json), [composer.lock](composer.lock), [Dockerfile](Dockerfile) | Dùng League OAuth2 Server và cài dependency bằng PHP 8.4 |
| [AuthentikOAuthTest.php](tests/Feature/AuthentikOAuthTest.php) | Kiểm thử callback, PKCE, đổi mã một lần và hồ sơ với Zalo HTTP fake |

`/oauth/userinfo` trả `sub` là UUID nội bộ, `name` và `preferred_username` dạng `zalo-<UUID>`. Nếu GLPI hoặc Discourse cần email đã xác minh, cần thu thập và xác minh email trong quy trình riêng. Authentik dùng ba endpoint thủ công, còn **Well-known URL** để trống.

## 3. Cấu hình bridge và Zalo Developer Console

1. Trong **Zalo Developer Console**, mở app Zalo đã cấp App ID và App Secret, bật **Web Login** và đăng ký callback sau:

   ```text
   https://artwork-yesterday-take-landscapes.trycloudflare.com/auth/zalo/callback
   ```

2. Nếu đổi tunnel bridge, sửa callback trong Zalo Developer Console cùng với `APP_URL` và `ZALO_REDIRECT_URI` trong `.env`. Cập nhật cả ba URL `/oauth/*` trong Source Authentik theo domain bridge mới.
3. Đặt các biến sau trong `.env` của bridge. Giữ `APP_KEY` và secret hiện có khi triển khai lại. Khi chuyển sang dự án mới, điền App ID và App Secret từ Zalo Developer Console.

```dotenv
APP_URL=https://artwork-yesterday-take-landscapes.trycloudflare.com
APP_DEBUG=false
BRIDGE_HTTP_BIND=127.0.0.1
BRIDGE_HTTP_PORT=8443
BRIDGE_MOCK_MODE=false
SESSION_SECURE_COOKIE=true
ZALO_APP_ID=<app-id-tu-zalo>
ZALO_APP_SECRET=<app-secret-tu-zalo>
ZALO_REDIRECT_URI=https://artwork-yesterday-take-landscapes.trycloudflare.com/auth/zalo/callback
AUTHENTIK_BASE_URL=https://limit-progressive-collective-cgi.trycloudflare.com
AUTHENTIK_OAUTH_CLIENT_ID=zalo-bridge
AUTHENTIK_OAUTH_CLIENT_SECRET=<secret-rieng-cho-authentik>
AUTHENTIK_OAUTH_REDIRECT_URI=https://limit-progressive-collective-cgi.trycloudflare.com/source/oauth/callback/zalo-bridge/
AUTHENTIK_OAUTH_PRIVATE_KEY=<base64-cua-khoa-rsa-pem>
```

Với bản cài mới, tạo client secret bằng `openssl rand -hex 32`. Tạo khóa RSA bằng `openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out oauth-private.pem` trong thư mục riêng được bảo vệ. Trên PowerShell, mã hóa PEM bằng `[Convert]::ToBase64String([IO.File]::ReadAllBytes((Resolve-Path oauth-private.pem).Path))`. Điền kết quả vào `AUTHENTIK_OAUTH_PRIVATE_KEY`. Authentik chỉ cần client ID và client secret. Giữ khóa riêng, App Secret và `.env` ngoài Git.

Chạy từ thư mục gốc `discourse-via-zalo` bằng PowerShell có quyền Docker:

```powershell
docker compose -f docker-compose.yml -f compose.override.yml config --services
docker compose -f docker-compose.yml -f compose.override.yml --progress plain build app nginx
docker compose -f docker-compose.yml -f compose.override.yml run --rm app php artisan migrate --force
docker compose -f docker-compose.yml -f compose.override.yml up -d --wait
```

Danh sách service phải có `app`, `nginx`, `postgres` và `redis`. Nếu cần mở Quick Tunnel cho bridge, chạy `cloudflared tunnel --url http://127.0.0.1:8443`. Cloudflare phục vụ HTTPS công khai, còn Nginx nhận HTTP trên loopback. Dùng URL tunnel đang hoạt động để điền cấu hình ở trên.

## 4. Cấu hình Authentik

1. Vào **System settings → Base URL**, nhập `https://limit-progressive-collective-cgi.trycloudflare.com` và bấm **Save changes**. Chỉ nhập domain HTTPS, bỏ phần đường dẫn như `/if/admin/`.
2. Vào **Directory → Federation and Social login**. Nếu danh sách chỉ có `authentik Built-in`, bấm nút xanh **New Source** cạnh ô tìm kiếm. Trên Authentik **2026.8.7**, chọn **OpenID Connect** để cấu hình Source OAuth tổng quát. Nếu đã có Source **Zalo**, mở Source đó và bấm **Edit**.

Điền các ô theo bảng sau. Giá trị **Scopes** gồm cả dấu `*`. **PKCE** là ô riêng, chọn `S256`.

| Ô | Giá trị |
|---|---|
| Name / Slug | `Zalo` / `zalo-bridge` |
| Authorization URL | `https://artwork-yesterday-take-landscapes.trycloudflare.com/oauth/authorize` |
| Access Token URL | `https://artwork-yesterday-take-landscapes.trycloudflare.com/oauth/token` |
| Profile URL | `https://artwork-yesterday-take-landscapes.trycloudflare.com/oauth/userinfo` |
| Consumer Key | `zalo-bridge` |
| Consumer Secret | `AUTHENTIK_OAUTH_CLIENT_SECRET` trong `.env` |
| Scopes | `*profile` |
| PKCE | `S256` |
| Well-known URL / Request Token URL | Để trống nếu form có các ô này |

3. Lưu Source và đối chiếu callback Authentik hiển thị với giá trị `AUTHENTIK_OAUTH_REDIRECT_URI` trong `.env`, gồm dấu `/` cuối. Với domain hiện tại và slug `zalo-bridge`, dùng:

   ```text
   https://limit-progressive-collective-cgi.trycloudflare.com/source/oauth/callback/zalo-bridge/
   ```

   Nếu đổi tunnel Authentik, cập nhật **System settings → Base URL**, `AUTHENTIK_BASE_URL` và `AUTHENTIK_OAUTH_REDIRECT_URI`. Sau khi sửa `.env`, chạy lại `docker compose up -d app` để container nhận cấu hình.

4. Bật Source sau khi bridge đã chạy với ba endpoint `/oauth/*`. Vào **Flows and Stages → Stages → `default-authentication-identification` → Edit**. Trong **Source settings**, chuyển **Zalo** sang cột **Selected Sources** và bấm **Update**. Có thể bật **Show sources' labels** để hiện tên Zalo bên cạnh biểu tượng.
5. Mở trang đăng nhập Authentik trong InPrivate. Nút **Continue with Zalo** phải xuất hiện. Tiếp tục kiểm thử theo mục 5.

## 5. Kiểm thử và chẩn đoán

```powershell
curl.exe -sS -o NUL -w "Health HTTP %{http_code}\n" http://127.0.0.1:8443/up
curl.exe -sS -o NUL -w "Authorize HTTP %{http_code}\n" http://127.0.0.1:8443/oauth/authorize
curl.exe -sS -o NUL -w "Userinfo HTTP %{http_code}\n" http://127.0.0.1:8443/oauth/userinfo
docker compose exec -T app php artisan test --filter AuthentikOAuthTest
```

Kết quả kiểm tra nhanh mong đợi là `200`, `400` (thiếu tham số OAuth) và `401` (thiếu bearer token).

Mở [trang đăng nhập Authentik](https://limit-progressive-collective-cgi.trycloudflare.com/if/flow/default-authentication-flow/?next=%2F) trong InPrivate, bấm **Continue with Zalo** và đăng nhập. Thành công khi quay về Authentik và **User Settings → User details** hiển thị đúng tài khoản. **Connected services** hiện **Disconnect** ở dòng Zalo khi đã liên kết. Khi test tạo user thường để vào GLPI hoặc Discourse, dùng Zalo test chưa liên kết với admin và kiểm tra quy trình enrollment của Source.

| Hiện tượng | Kiểm tra |
|---|---|
| `no such service: app` | Đứng ở thư mục repo bridge và dùng đúng hai file Compose ở mục 3. |
| HTTP 500 kèm `AccessTokenRepositoryInterface not found` | Build lại image `app` bằng Dockerfile hiện tại, tạo lại container rồi chạy migration. |
| `composer install` lỗi trong Docker | Dùng `docker compose --progress plain build app` và đọc lỗi Composer phía trên mã thoát. Dockerfile hiện cài dependency bằng PHP 8.4. |
| `invalid_request` từ `/oauth/authorize` sau khi bấm Zalo | So sánh Consumer Key, callback, scope và PKCE S256 trong Source. |
| Trình duyệt dừng ở `/me` | Bắt đầu lại từ nút **Continue with Zalo** trên Authentik. `/me` là hồ sơ trên bridge. |
| Không thấy user mới | Kiểm tra thư mục `users` và **Connected services** của tài khoản đăng nhập. Nếu Zalo đã liên kết với tài khoản hiện có, đăng nhập có thể trở về tài khoản đó. |

Đã quan sát thấy Source Zalo liên kết với `akadmin` qua nút **Disconnect** trong Connected services. Việc đăng nhập lại từ phiên sạch và quyền trên GLPI/Discourse cần được xác nhận riêng bằng tài khoản test.

[Tài liệu OAuth Source của Authentik](https://docs.goauthentik.io/users-sources/sources/protocols/oauth/) · [Hướng dẫn kỹ thuật trong repo](docs/authentik-setup.md)


## 6. Chuyển phần kết nối sang dự án Laravel khác

Các khối bên dưới là code hiện tại trong repo. Đường dẫn trên mỗi khối là vị trí tương đối từ thư mục gốc của dự án đích.

1. Dùng Laravel 13/PHP 8.4 có OpenSSL và Sodium. Cài các gói trực tiếp bằng `composer require "league/oauth2-server:^8.5.5" "nyholm/psr7:^1.8.2" "symfony/psr-http-message-bridge:^7.4.8"`. Giữ lockfile của dự án đích và chạy kiểm thử sau khi Composer giải dependency.
2. Tạo mới `app/Auth/Authentik/OAuthRepository.php`, `app/Http/Controllers/AuthentikOAuthController.php` và migration OAuth theo các khối bên dưới. Nếu tên timestamp trùng, đặt tên migration mới sao cho chạy sau các migration nền.
3. Nếu dự án đích đã có Zalo login, ghép các thay đổi trong `ZaloOAuthService::begin/complete` và `ZaloAuthController::callback`. Truyền tham số Authentik qua transaction đã xác thực bằng state và PKCE. Sau khi đăng nhập Zalo thật, đặt `bridge.live_zalo_user` thành ID người dùng và chuyển về route `oauth.authorize` khi giao dịch có thông tin Authentik. Giữ các đích redirect nội bộ hiện có.
4. Nếu dự án đích chưa có Zalo login, đưa theo các file trong `app/Auth/Zalo/`, các lớp `IdentityLinkService`, `AuditLogger`, model `ExternalIdentity`, `AuditEvent` và các lớp trợ giúp `Pkce`, `Redactor`. Ghép đăng ký provider và rate limit từ `AppServiceProvider`. Các action demo `me/logout` có thể giữ theo dự án đích. Nếu chép cả hai action demo, đưa theo view, model và helper mà chúng tham chiếu.
5. Kiểm tra schema trước khi migrate. Repo nguồn dùng ID người dùng dạng UUID và có `display_name`. Với dự án đã có bảng users, tạo migration bổ sung tương thích hoặc sửa mapping trong `IdentityLinkService` và `userinfo`. Dùng định danh ổn định cho `sub`, điều chỉnh kiểu khóa ngoại theo dự án đích và giữ unique index của danh tính Zalo theo provider, app scope và external subject. Với dự án chưa có bảng danh tính hoặc audit, dùng các migration tương ứng bên dưới.
6. Ghép ba route vào các file hiện có. Đặt authorize trong web middleware để có session. Đặt token và userinfo ngoài nhóm web để Authentik gọi trực tiếp. Giữ các nhóm route hiện có, cấu hình cache/rate limit theo dự án đích và áp dụng `no-store` cho `oauth/*`. Ghép các key Zalo và Authentik vào config, rồi điền biến môi trường mới theo mục 3.
7. Chạy `php artisan migrate`, `php artisan route:list --path=oauth` và kiểm thử theo mục 5. Nếu dùng Docker, build lại image sau khi thêm dependency. Cập nhật hai callback và cấu hình Authentik theo domain của dự án mới.

### Code để chép hoặc ghép


#### `app/Auth/Authentik/OAuthRepository.php`

```php
<?php

namespace App\Auth\Authentik;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\TokenInterface;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;
use League\OAuth2\Server\Entities\Traits\AuthCodeTrait;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

final class OAuthRepository implements AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, ClientRepositoryInterface, RefreshTokenRepositoryInterface, ScopeRepositoryInterface
{
    public function getClientEntity($clientIdentifier): ?ClientEntityInterface
    {
        if ($clientIdentifier !== config('bridge.authentik.client_id')) {
            return null;
        }

        return new class($clientIdentifier) implements ClientEntityInterface
        {
            use ClientTrait, EntityTrait;

            public function __construct(string $clientId)
            {
                $this->setIdentifier($clientId);
                $this->name = 'Authentik';
                $this->redirectUri = config('bridge.authentik.redirect_uri');
                $this->isConfidential = true;
            }
        };
    }

    public function validateClient($clientIdentifier, $clientSecret, $grantType): bool
    {
        return $grantType === 'authorization_code'
            && $this->getClientEntity($clientIdentifier) !== null
            && is_string($clientSecret)
            && hash_equals(config('bridge.authentik.client_secret'), $clientSecret);
    }

    public function getScopeEntityByIdentifier($identifier): ?ScopeEntityInterface
    {
        if ($identifier !== 'profile') {
            return null;
        }

        return new class implements ScopeEntityInterface
        {
            use EntityTrait, ScopeTrait;

            public function __construct()
            {
                $this->setIdentifier('profile');
            }
        };
    }

    public function finalizeScopes(array $scopes, $grantType, ClientEntityInterface $clientEntity, $userIdentifier = null): array
    {
        return $scopes;
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new class implements AuthCodeEntityInterface
        {
            use AuthCodeTrait, EntityTrait, TokenEntityTrait;
        };
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new class implements AccessTokenEntityInterface
        {
            use AccessTokenTrait, EntityTrait, TokenEntityTrait;
        };

        $token->setClient($clientEntity);
        $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }

        return $token;
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->persist('code', $authCodeEntity);
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->persist('access', $accessTokenEntity);
    }

    public function revokeAuthCode($codeId): void
    {
        $this->record('code', $codeId)->delete();
    }

    public function revokeAccessToken($tokenId): void
    {
        $this->record('access', $tokenId)->delete();
    }

    public function isAuthCodeRevoked($codeId): bool
    {
        // The token endpoint wraps the exchange in a transaction. Holding this
        // lock until deletion prevents concurrent use of the same code.
        return $this->record('code', $codeId)->lockForUpdate()->first() === null;
    }

    public function isAccessTokenRevoked($tokenId): bool
    {
        return ! $this->record('access', $tokenId)->exists();
    }

    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return null;
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void {}

    public function revokeRefreshToken($tokenId): void {}

    public function isRefreshTokenRevoked($tokenId): bool
    {
        return true;
    }

    private function persist(string $kind, TokenInterface $token): void
    {
        DB::table('authentik_oauth_tokens')->insert([
            'id_hash' => hash('sha256', $kind.':'.$token->getIdentifier()),
            'expires_at' => $token->getExpiryDateTime()->getTimestamp(),
        ]);
    }

    private function record(string $kind, string $id): Builder
    {
        return DB::table('authentik_oauth_tokens')
            ->where('id_hash', hash('sha256', $kind.':'.$id))
            ->where('expires_at', '>', now()->timestamp);
    }
}
```

#### `app/Http/Controllers/AuthentikOAuthController.php`

```php
<?php

namespace App\Http\Controllers;

use App\Auth\Authentik\OAuthRepository;
use App\Auth\Zalo\ZaloAuthException;
use App\Models\User;
use App\Services\ZaloOAuthService;
use DateInterval;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\ResourceServer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as PsrResponse;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

final class AuthentikOAuthController extends Controller
{
    public function __construct(private readonly OAuthRepository $repository) {}

    public function authorize(Request $request, ZaloOAuthService $zalo): Response
    {
        $privateKey = $this->privateKey();
        $query = Arr::only($request->query(), [
            'client_id', 'redirect_uri', 'response_type', 'scope', 'state', 'code_challenge', 'code_challenge_method',
        ]);

        if (($query['redirect_uri'] ?? null) !== config('bridge.authentik.redirect_uri')
            || ($query['client_id'] ?? null) !== config('bridge.authentik.client_id')
            || ($query['response_type'] ?? null) !== 'code'
            || ($query['code_challenge_method'] ?? null) !== 'S256'
            || ! is_string($query['code_challenge'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9_-]{43}\z/', $query['code_challenge'])
            || ! is_string($query['state'] ?? null)
            || $query['state'] === '' || strlen($query['state']) > 512
            || (array_key_exists('scope', $query) && ! is_string($query['scope']))) {
            return response()->json(['error' => 'invalid_request'], 400);
        }

        try {
            $server = $this->authorizationServer($privateKey);
            $authorization = $server->validateAuthorizationRequest($this->psrRequest($request)->withQueryParams($query));
            $user = $request->user();
            if (! $user instanceof User || $request->session()->get('bridge.live_zalo_user') !== $user->id) {
                return redirect()->away($zalo->begin($request, authentik: $query));
            }

            $authorization->setUser(new class($user->id) implements UserEntityInterface
            {
                public function __construct(private readonly string $id) {}

                public function getIdentifier(): string
                {
                    return $this->id;
                }
            });
            $authorization->setAuthorizationApproved(true);

            return (new HttpFoundationFactory)->createResponse($server->completeAuthorizationRequest($authorization, new PsrResponse));
        } catch (ZaloAuthException) {
            return response()->json(['error' => 'temporarily_unavailable'], 503);
        } catch (OAuthServerException $exception) {
            return $this->oauthError($exception);
        }
    }

    public function token(Request $request): Response
    {
        $privateKey = $this->privateKey();
        $psrRequest = $this->psrRequest($request);
        $body = (array) $psrRequest->getParsedBody();
        if (($body['redirect_uri'] ?? null) !== config('bridge.authentik.redirect_uri')
            || ! is_string($body['code_verifier'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $body['code_verifier'])
            || collect($body)->contains(fn ($value) => ! is_string($value))) {
            return response()->json(['error' => 'invalid_request'], 400);
        }

        try {
            $response = DB::transaction(fn () => $this->authorizationServer($privateKey)
                ->respondToAccessTokenRequest($psrRequest, new PsrResponse));

            return (new HttpFoundationFactory)->createResponse($response);
        } catch (OAuthServerException $exception) {
            return $this->oauthError($exception);
        }
    }

    public function userinfo(Request $request): Response
    {
        $privateKey = $this->privateKey();
        $key = openssl_pkey_get_private($privateKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        abort_unless(is_array($details) && $details['type'] === OPENSSL_KEYTYPE_RSA, 503);

        try {
            $server = new ResourceServer($this->repository, $details['key']);
            $token = $server->validateAuthenticatedRequest($this->psrRequest($request));
        } catch (OAuthServerException $exception) {
            return $this->oauthError($exception);
        }

        $user = User::find($token->getAttribute('oauth_user_id'));
        if ($token->getAttribute('oauth_client_id') !== config('bridge.authentik.client_id') || $user === null) {
            return response()->json(['error' => 'invalid_token'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        return response()->json([
            'sub' => $user->id,
            'name' => $user->display_name,
            'preferred_username' => 'zalo-'.$user->id,
        ]);
    }

    private function authorizationServer(string $privateKey): AuthorizationServer
    {
        $server = new AuthorizationServer(
            $this->repository,
            $this->repository,
            $this->repository,
            $privateKey,
            hash_hkdf('sha256', app('encrypter')->getKey(), 32, 'authentik-oauth-code'),
        );
        $server->setDefaultScope('profile');
        $server->enableGrantType(new AuthCodeGrant($this->repository, $this->repository, new DateInterval('PT90S')), new DateInterval('PT5M'));

        return $server;
    }

    private function privateKey(): string
    {
        abort_if(config('bridge.mock_mode'), 404);
        $privateKey = base64_decode((string) config('bridge.authentik.private_key'), true);
        $redirect = parse_url((string) config('bridge.authentik.redirect_uri'));
        abort_unless($privateKey && filled(config('bridge.authentik.client_id'))
            && strlen((string) config('bridge.authentik.client_secret')) >= 32
            && ($redirect['scheme'] ?? null) === 'https' && ! empty($redirect['host'])
            && ! isset($redirect['fragment']) && ! isset($redirect['user']), 503);

        return $privateKey;
    }

    private function psrRequest(Request $request): ServerRequestInterface
    {
        $factory = new Psr17Factory;

        return (new PsrHttpFactory($factory, $factory, $factory, $factory))->createRequest($request);
    }

    private function oauthError(OAuthServerException $exception): Response
    {
        return (new HttpFoundationFactory)->createResponse($exception->generateHttpResponse(new PsrResponse));
    }
}
```

#### `app/Services/ZaloOAuthService.php`

```php
<?php

namespace App\Services;

use App\Auth\Zalo\ZaloAuthException;
use App\Auth\Zalo\ZaloProvider;
use App\Models\User;
use App\Support\Pkce;
use Illuminate\Http\Request;

final readonly class OAuthCompletion
{
    public function __construct(
        public User $user,
        public string $returnTo,
        public bool $created,
        public ?array $authentik,
    ) {}
}

class ZaloOAuthService
{
    public function __construct(
        private readonly ZaloProvider $provider,
        private readonly IdentityLinkService $identities,
        private readonly AuditLogger $audit,
    ) {}

    public function isConfigured(): bool
    {
        if ($this->provider->isMock()) {
            return true;
        }

        return filled(config('services.zalo.app_id'))
            && filled(config('services.zalo.app_secret'))
            && filled(config('services.zalo.redirect_uri'));
    }

    /**
     * Start a login transaction: random state + PKCE verifier bound to the session.
     */
    public function begin(Request $request, ?string $returnTo = null, ?array $authentik = null): string
    {
        if (! $this->isConfigured()) {
            throw new ZaloAuthException('Chưa cấu hình ZALO_APP_ID / ZALO_APP_SECRET / ZALO_REDIRECT_URI.', 'not_configured');
        }

        $verifier = Pkce::verifier();
        $state = Pkce::token(32);

        $request->session()->put('bridge.oauth', [
            'state_hash' => Pkce::hash($state),
            'verifier' => $verifier,
            'return_to' => $returnTo ?? '/me',
            'authentik' => $authentik,
            'expires_at' => now()->addSeconds((int) config('bridge.oauth.transaction_ttl', 600))->getTimestamp(),
        ]);

        $this->audit->log('oauth.started', null, [
            'app_scope' => config('bridge.zalo.web_app_scope'),
        ], config('bridge.zalo.web_app_scope'));

        return $this->provider->authorizationUrl($state, Pkce::challenge($verifier));
    }

    /**
     * Validate the callback transaction and return the linked user.
     */
    public function complete(Request $request, string $code, string $state): OAuthCompletion
    {
        $transaction = $request->session()->pull('bridge.oauth');

        if (! is_array($transaction)) {
            throw new ZaloAuthException('Không tìm thấy phiên đăng nhập. Vui lòng bắt đầu lại.', 'missing_transaction');
        }

        if (($transaction['expires_at'] ?? 0) < now()->getTimestamp()) {
            throw new ZaloAuthException('Phiên đăng nhập đã hết hạn. Vui lòng bắt đầu lại.', 'expired_transaction');
        }

        $expected = (string) ($transaction['state_hash'] ?? '');

        if ($expected === '' || ! hash_equals($expected, Pkce::hash($state))) {
            throw new ZaloAuthException('State không hợp lệ. Yêu cầu đã bị từ chối.', 'invalid_state');
        }

        if ($code === '') {
            throw new ZaloAuthException('Thiếu mã uỷ quyền từ Zalo.', 'missing_code');
        }

        $tokens = $this->provider->exchangeCode($code, (string) $transaction['verifier']);
        $profile = $this->provider->fetchProfile($tokens->accessToken);

        $result = $this->identities->link(
            $profile,
            (string) config('bridge.zalo.web_app_scope'),
            phoneVerified: false,
        );

        $returnTo = $this->safeReturnTo((string) ($transaction['return_to'] ?? '/me'));

        return new OAuthCompletion($result->user, $returnTo, $result->created, $transaction['authentik'] ?? null);
    }

    public function safeReturnTo(string $candidate): string
    {
        $allowed = (array) config('bridge.oauth.allowed_redirects', ['/me']);

        return in_array($candidate, $allowed, true) ? $candidate : '/me';
    }
}
```

#### `app/Http/Controllers/ZaloAuthController.php`

```php
<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloAuthException;
use App\Auth\Zalo\ZaloUpstreamException;
use App\Models\AuditEvent;
use App\Services\AuditLogger;
use App\Services\AuthentikWebLogin;
use App\Services\ZaloOAuthService;
use App\Support\BrowserTransaction;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZaloAuthController extends Controller
{
    public function __construct(
        private readonly ZaloOAuthService $oauth,
        private readonly AuditLogger $audit,
        private readonly AuthentikWebLogin $authentikWeb,
    ) {}

    public function redirect(Request $request): RedirectResponse
    {
        $returnTo = $this->oauth->safeReturnTo((string) $request->query('redirect', '/me'));

        try {
            $url = $this->oauth->begin($request, $returnTo);
        } catch (ZaloAuthException $e) {
            return redirect('/')->with('error', $e->getMessage());
        }

        return redirect()->away($url);
    }

    public function callback(Request $request): RedirectResponse
    {
        if ($request->filled('error')) {
            $this->audit->log('oauth.denied', null, [
                'reason' => (string) $request->query('error'),
            ]);

            return redirect('/')->with('error', 'Bạn đã từ chối cấp quyền cho ứng dụng trên Zalo.');
        }

        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');

        try {
            $completion = $this->oauth->complete($request, $code, $state);
        } catch (ZaloUpstreamException $e) {
            $this->audit->log('oauth.failed', null, ['reason' => 'upstream']);

            return redirect('/')->with('error', $e->getMessage());
        } catch (ZaloAuthException $e) {
            $this->audit->log('oauth.failed', null, ['reason' => $e->reason]);

            return redirect('/')->with('error', $e->getMessage());
        }

        Auth::login($completion->user);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->forget('bridge.authentik_web_verified_user');

        if (! config('bridge.mock_mode')) {
            $request->session()->put('bridge.live_zalo_user', $completion->user->id);
        } else {
            $request->session()->forget('bridge.live_zalo_user');
        }

        $this->audit->log('oauth.login', $completion->user, [
            'created' => $completion->created,
        ], (string) config('bridge.zalo.web_app_scope'));

        if ($completion->authentik !== null && ! config('bridge.mock_mode')) {
            return redirect()->route('oauth.authorize', $completion->authentik);
        }

        if ($this->authentikWeb->enabled()) {
            if (! $this->authentikWeb->configured()) {
                return redirect('/')->with('error', 'Chưa cấu hình đủ thông tin đăng nhập Authentik.');
            }

            return redirect()->away($this->authentikWeb->begin($request, $completion->user->id));
        }

        return redirect($completion->returnTo)->with(
            'status',
            $completion->created
                ? 'Đã tạo tài khoản nội bộ từ danh tính Zalo đã xác minh.'
                : 'Đăng nhập Zalo thành công.',
        );
    }

    public function authentikCallback(Request $request): RedirectResponse
    {
        abort_unless($this->authentikWeb->enabled() && $this->authentikWeb->configured(), 404);

        try {
            $reason = $this->authentikWeb->complete($request);
            if ($reason === null) {
                $request->session()->regenerate();
                $request->session()->put('bridge.authentik_web_verified_user', $request->user()->getAuthIdentifier());

                return redirect()->route('me')->with('status', 'Đăng nhập Zalo và Authentik thành công.');
            }
            Log::warning('authentik.web.callback_failed', ['reason' => $reason]);
        } catch (Throwable $exception) {
            $reason = 'callback_exception';
            Log::warning('authentik.web.callback_failed', ['type' => $exception::class]);
        }

        $message = match ($reason) {
            'missing_zalo_bridge_sub' => 'Authentik chưa trả danh tính Zalo. Kiểm tra liên kết Zalo, Scope Mapping zalo_bridge và Include claims in id_token.',
            'zalo_account_mismatch' => 'Tài khoản Authentik hiện tại liên kết với một danh tính Zalo khác. Hãy thử trong cửa sổ riêng tư.',
            'invalid_signature' => 'Chữ ký Authentik không khớp chứng chỉ công khai đã cấu hình.',
            'issuer_or_audience' => 'ID token không khớp issuer hoặc Client ID của Provider Zalo Web.',
            default => 'Chưa xác nhận được đăng nhập qua Authentik.',
        };

        return redirect('/')->with('error', $message.' ('.$reason.')');
    }

    public function me(Request $request): View
    {
        $user = $request->user();

        return view('me', [
            'user' => $user,
            'authentikWebEnabled' => $this->authentikWeb->enabled(),
            'authentikWebConfigured' => $this->authentikWeb->configured(),
            'authentikWebVerified' => $request->session()->get('bridge.authentik_web_verified_user') === $user->getAuthIdentifier(),
            'identities' => $user->externalIdentities()->latest()->get(),
            'audits' => AuditEvent::query()->where('user_id', $user->id)->latest('created_at')->limit(15)->get(),
            'browserTransaction' => BrowserTransaction::for($request),
            'handoffTtl' => (int) config('bridge.handoff.ttl', 60),
            'handoffTargets' => (array) config('bridge.handoff.targets', []),
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('status', 'Đã đăng xuất và huỷ phiên làm việc.');
    }
}
```

#### `app/Services/IdentityLinkService.php`

```php
<?php

namespace App\Services;

use App\Auth\Zalo\ZaloProfile;
use App\Models\ExternalIdentity;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class IdentityLinkResult
{
    public function __construct(
        public User $user,
        public ExternalIdentity $identity,
        public bool $created,
    ) {}
}

/**
 * Links a verified Zalo identity to an internal UUID user.
 *
 * Subject is scoped by (provider, app_scope), so web login and Mini App
 * identities never collide. There is no auto-merge by phone number.
 */
class IdentityLinkService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function link(ZaloProfile $profile, string $appScope, bool $phoneVerified = false): IdentityLinkResult
    {
        return DB::transaction(function () use ($profile, $appScope, $phoneVerified) {
            $identity = ExternalIdentity::query()
                ->where('provider', 'zalo')
                ->where('app_scope', $appScope)
                ->where('external_subject', $profile->externalSubject)
                ->lockForUpdate()
                ->first();

            if ($identity !== null) {
                $this->syncPhone($identity, $profile->phone, $phoneVerified);

                if ($profile->displayName !== '' && $profile->displayName !== $identity->user->display_name) {
                    $identity->user->forceFill(['display_name' => $profile->displayName])->save();
                }

                $this->audit->log('identity.reused', $identity->user, [
                    'app_scope' => $appScope,
                    'subject_suffix' => substr($profile->externalSubject, -6),
                ]);

                return new IdentityLinkResult($identity->user, $identity, false);
            }

            $user = User::create([
                'display_name' => $profile->displayName !== '' ? $profile->displayName : 'Người dùng Zalo',
                'email' => null,
            ]);

            $identity = ExternalIdentity::create([
                'user_id' => $user->id,
                'provider' => 'zalo',
                'app_scope' => $appScope,
                'external_subject' => $profile->externalSubject,
            ]);

            $this->syncPhone($identity, $profile->phone, $phoneVerified);

            $this->audit->log('identity.linked', $user, [
                'app_scope' => $appScope,
                'subject_suffix' => substr($profile->externalSubject, -6),
            ]);

            return new IdentityLinkResult($user, $identity, true);
        });
    }

    /**
     * Store an optional phone encrypted, with a keyed lookup hash. Never log it.
     */
    private function syncPhone(ExternalIdentity $identity, ?string $phone, bool $verified): void
    {
        if ($phone === null || $phone === '') {
            return;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return;
        }

        $identity->forceFill([
            'phone_encrypted' => $digits,
            'phone_lookup_hash' => hash_hmac('sha256', $digits, (string) config('app.key')),
            'phone_verified_at' => $verified ? now() : $identity->phone_verified_at,
        ])->save();
    }
}
```

#### `app/Services/AuditLogger.php`

```php
<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Redactor;
use Illuminate\Support\Facades\Log;

/**
 * Minimal, redacted audit trail. No tokens, codes, raw phones or full IPs.
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function log(string $event, ?User $user = null, array $context = [], ?string $appScope = null): void
    {
        $context = Redactor::scrub($context);

        AuditEvent::create([
            'event' => $event,
            'user_id' => $user?->id,
            'provider' => 'zalo',
            'app_scope' => $appScope,
            'ip_hash' => Redactor::hashIp(request()->ip()),
            'context' => $context,
        ]);

        Log::info('bridge.'.$event, [
            'user_id' => $user?->id,
            'context' => $context,
        ]);
    }
}
```

#### `app/Models/ExternalIdentity.php`

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'provider',
    'app_scope',
    'external_subject',
    'phone_encrypted',
    'phone_lookup_hash',
    'phone_verified_at',
])]
class ExternalIdentity extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'phone_encrypted' => 'encrypted',
            'phone_verified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
```

#### `app/Models/AuditEvent.php`

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['event', 'user_id', 'provider', 'app_scope', 'ip_hash', 'context'])]
class AuditEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
```

#### `app/Support/Pkce.php`

```php
<?php

namespace App\Support;

use Illuminate\Support\Str;

final class Pkce
{
    /**
     * RFC 7636 code verifier: 64 URL-safe characters.
     */
    public static function verifier(): string
    {
        return self::base64Url(random_bytes(48));
    }

    /**
     * S256 code challenge. Zalo OAuth v4 uses the PKCE S256 flow.
     */
    public static function challenge(string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    /**
     * Opaque, cryptographically random state / handoff code.
     */
    public static function token(int $bytes = 32): string
    {
        return self::base64Url(random_bytes($bytes));
    }

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Best-effort check that a value is a well-formed opaque token.
     */
    public static function looksValid(string $value): bool
    {
        return Str::length($value) >= 16
            && Str::length($value) <= 256
            && preg_match('/^[A-Za-z0-9\-_]+$/', $value) === 1;
    }
}
```

#### `app/Support/Redactor.php`

```php
<?php

namespace App\Support;

use Illuminate\Support\Str;

final class Redactor
{
    public static function maskPhone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return $digits === '' ? null : '••••••'.substr($digits, -3);
    }

    /**
     * Keyed hash so IPs can be correlated for abuse detection without storing
     * personal data. Uses APP_KEY and is stable per deployment.
     */
    public static function hashIp(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }

    /**
     * Remove keys that must never reach logs.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public static function scrub(array $context): array
    {
        $blocked = [
            'access_token', 'refresh_token', 'code', 'code_verifier',
            'phone_token', 'secret_key', 'app_secret', 'authorization',
            'password', 'token', 'phone',
        ];

        foreach ($context as $key => $value) {
            if (in_array(Str::lower((string) $key), $blocked, true)) {
                $context[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $context[$key] = self::scrub($value);
            }
        }

        return $context;
    }
}
```

#### `app/Providers/AppServiceProvider.php`

```php
<?php

namespace App\Providers;

use App\Auth\Zalo\HttpZaloProvider;
use App\Auth\Zalo\MockZaloProvider;
use App\Auth\Zalo\ZaloProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ZaloProvider::class, function ($app): ZaloProvider {
            if (config('bridge.mock_mode')) {
                return new MockZaloProvider;
            }

            return new HttpZaloProvider($app->make(Repository::class));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('production') && config('bridge.mock_mode')) {
            throw new RuntimeException(
                'BRIDGE_MOCK_MODE must never be enabled in production: mock identities cannot back real SSO.',
            );
        }

        if (parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https') {
            URL::forceHttps();
        }

        RateLimiter::for('zalo-oauth', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });

        RateLimiter::for('miniapp', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('handoff', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?? $request->ip());
        });
    }
}
```

#### `routes/web.php`

```php
<?php

use App\Http\Controllers\AuthentikOAuthController;
use App\Http\Controllers\HandoffDemoController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MockZaloController;
use App\Http\Controllers\ZaloAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::get('/oauth/authorize', [AuthentikOAuthController::class, 'authorize'])
    ->middleware('throttle:60,1')->name('oauth.authorize');

// Zalo is the only login method; the auth middleware redirects here.
Route::get('/login', fn () => redirect('/'))->name('login');

Route::get('/auth/zalo/redirect', [ZaloAuthController::class, 'redirect'])
    ->middleware('throttle:zalo-oauth')
    ->name('auth.zalo.redirect');

Route::get('/auth/zalo/callback', [ZaloAuthController::class, 'callback'])
    ->middleware('throttle:zalo-oauth')
    ->name('auth.zalo.callback');

Route::get('/auth/authentik/callback', [ZaloAuthController::class, 'authentikCallback'])
    ->middleware('throttle:zalo-oauth')
    ->name('auth.authentik.callback');

// Mock consent screen: registered always, but 404 unless mock mode is on.
Route::get('/auth/zalo/mock/consent', [MockZaloController::class, 'consent'])
    ->name('auth.zalo.mock.consent');
Route::post('/auth/zalo/mock/approve', [MockZaloController::class, 'approve'])
    ->name('auth.zalo.mock.approve');

Route::middleware('auth')->group(function () {
    Route::get('/me', [ZaloAuthController::class, 'me'])->name('me');
    Route::post('/logout', [ZaloAuthController::class, 'logout'])->name('logout');

    Route::post('/demo/handoff/issue', [HandoffDemoController::class, 'issue'])
        ->middleware('throttle:handoff')
        ->name('demo.handoff.issue');
    Route::post('/demo/handoff/consume', [HandoffDemoController::class, 'consume'])
        ->middleware('throttle:handoff')
        ->name('demo.handoff.consume');
});
```

#### `bootstrap/app.php`

```php
<?php

use App\Http\Controllers\AuthentikOAuthController;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::prefix('oauth')->middleware('throttle:60,1')->group(function (): void {
                Route::post('token', [AuthentikOAuthController::class, 'token']);
                Route::get('userinfo', [AuthentikOAuthController::class, 'userinfo']);
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        $trustedProxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES', '')),
        )));

        if ($trustedProxies !== []) {
            $middleware->trustProxies(at: $trustedProxies);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
```

#### `config/bridge.php`

```php
<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Mock mode
    |--------------------------------------------------------------------------
    |
    | Mock mode lets the demo run without Zalo credentials. It is explicit,
    | disabled by default and refused in production (see AppServiceProvider).
    | Mock identities must never be used for real downstream SSO.
    |
    */

    'mock_mode' => (bool) env('BRIDGE_MOCK_MODE', false),

    'zalo' => [
        // App scope keeps web login and Mini App identities separate.
        'web_app_scope' => env('ZALO_WEB_APP_SCOPE', 'zalo-web'),
        'miniapp_app_scope' => env('ZALO_MINIAPP_APP_SCOPE', 'zalo-miniapp'),
    ],

    'oauth' => [
        // How long an in-flight authorization transaction stays valid.
        'transaction_ttl' => (int) env('OAUTH_TRANSACTION_TTL', 600),
        // Allowed return paths after login. Never accept arbitrary URLs.
        'allowed_redirects' => ['/me'],
    ],

    'handoff' => [
        'ttl' => (int) env('HANDOFF_TTL', 60),
        'targets' => ['forum', 'ticket', 'category'],
    ],

    'authentik' => [
        'client_id' => env('AUTHENTIK_OAUTH_CLIENT_ID'),
        'client_secret' => env('AUTHENTIK_OAUTH_CLIENT_SECRET'),
        'redirect_uri' => env('AUTHENTIK_OAUTH_REDIRECT_URI'),
        'private_key' => env('AUTHENTIK_OAUTH_PRIVATE_KEY'),
    ],

];
```

#### `config/services.php`

```php
<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Zalo Social API v4. Credentials must come from environment variables
    | and never be committed. Endpoints are overridable for contract tests.
    */
    'zalo' => [
        'app_id' => env('ZALO_APP_ID'),
        'app_secret' => env('ZALO_APP_SECRET'),
        'redirect_uri' => env('ZALO_REDIRECT_URI'),

        'auth_url' => env('ZALO_AUTH_URL', 'https://oauth.zaloapp.com/v4/permission'),
        'token_url' => env('ZALO_TOKEN_URL', 'https://oauth.zaloapp.com/v4/access_token'),
        'profile_url' => env('ZALO_PROFILE_URL', 'https://graph.zalo.me/v2.0/me'),
        'phone_url' => env('ZALO_PHONE_URL', 'https://graph.zalo.me/v2.0/me/info'),

        // Profile fields requested from graph.zalo.me. Phone is only returned
        // when the app has been approved for the phone permission.
        'fields' => env('ZALO_PROFILE_FIELDS', 'id,name,birthday,gender,picture,phone'),

        'timeout' => (int) env('ZALO_HTTP_TIMEOUT', 8),
        'connect_timeout' => (int) env('ZALO_HTTP_CONNECT_TIMEOUT', 4),
    ],

    'authentik' => [
        'base_url' => env('AUTHENTIK_BASE_URL'),
        'web' => [
            'enabled' => (bool) env('AUTHENTIK_WEB_ENABLED', false),
            'slug' => env('AUTHENTIK_WEB_SLUG', 'zalo-web'),
            'client_id' => env('AUTHENTIK_WEB_CLIENT_ID'),
            'client_secret' => env('AUTHENTIK_WEB_CLIENT_SECRET'),
            'signing_key' => env('AUTHENTIK_WEB_SIGNING_KEY'),
        ],
    ],

    'discourse' => [
        'base_url' => env('FORUM_BASE_URL'),
    ],

    'glpi' => [
        'base_url' => env('GLPI_BASE_URL'),
    ],

];
```

#### `app/Http/Middleware/SecurityHeaders.php`

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy());

        if ($this->isSensitive($request)) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');
        }

        return $response;
    }

    private function isSensitive(Request $request): bool
    {
        return $request->is('auth/*')
            || $request->is('oauth/*')
            || $request->is('me')
            || $request->is('api/*')
            || $request->is('demo/*');
    }

    private function contentSecurityPolicy(): string
    {
        $script = "'self'";
        $style = "'self' 'unsafe-inline'";
        $connect = "'self'";

        if (app()->environment('local')) {
            $script .= " 'unsafe-inline' 'unsafe-eval' http://localhost:5173 http://127.0.0.1:5173";
            $connect .= ' ws://localhost:5173 ws://127.0.0.1:5173';
        }

        return implode('; ', [
            "default-src 'self'",
            'img-src '."'self' data: https:",
            'font-src '."'self' data:",
            "style-src {$style}",
            "script-src {$script}",
            "connect-src {$connect}",
            "form-action 'self'",
            "base-uri 'none'",
            "frame-ancestors 'none'",
        ]);
    }
}
```

#### `database/migrations/2026_11_29_000001_create_external_identities_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('app_scope', 64);
            $table->string('external_subject', 191);

            // Optional, encrypted at rest via the model cast. The lookup hash
            // is a keyed HMAC so the raw phone is never searchable.
            $table->text('phone_encrypted')->nullable();
            $table->string('phone_lookup_hash', 64)->nullable()->index();
            $table->timestamp('phone_verified_at')->nullable();

            $table->timestamps();

            $table->unique(['provider', 'app_scope', 'external_subject'], 'external_identities_unique_subject');
            $table->index(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_identities');
    }
};
```

#### `database/migrations/2026_11_29_000002_create_audit_events_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('event', 64)->index();
            $table->uuid('user_id')->nullable()->index();
            $table->string('provider', 32)->nullable();
            $table->string('app_scope', 64)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
```

#### `database/migrations/2026_11_30_000001_create_authentik_oauth_tokens_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authentik_oauth_tokens', function (Blueprint $table): void {
            $table->char('id_hash', 64)->primary();
            $table->unsignedBigInteger('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('authentik_oauth_tokens');
    }
};
```

#### `tests/Feature/AuthentikOAuthTest.php`

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Pkce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Tests\TestCase;

class AuthentikOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://authentik.example.test/source/oauth/callback/zalo-bridge/';

    public function test_authentik_exchanges_a_single_use_code_for_the_verified_zalo_profile(): void
    {
        $this->configureSource();
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'test-zalo-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'zalo-test-subject', 'name' => 'Test User']),
        ]);
        $verifier = Pkce::verifier();
        $query = [
            'client_id' => 'authentik', 'redirect_uri' => self::CALLBACK, 'response_type' => 'code',
            'state' => 'authentik-state', 'scope' => 'profile', 'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
        ];

        $this->get('/oauth/authorize?'.http_build_query(array_replace($query, ['redirect_uri' => 'https://other.example.test/'])))
            ->assertBadRequest();
        $start = $this->get('/oauth/authorize?'.http_build_query($query))->assertRedirect();
        $zaloUrl = $start->headers->get('Location');
        $this->assertSame('oauth.zaloapp.com', parse_url($zaloUrl, PHP_URL_HOST));
        parse_str(parse_url($zaloUrl, PHP_URL_QUERY), $zaloQuery);

        $login = $this->get('/auth/zalo/callback?'.http_build_query(['code' => 'test-code', 'state' => $zaloQuery['state']]))
            ->assertRedirect();
        $finish = $this->get($login->headers->get('Location'))->assertRedirect();
        $callback = $finish->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK.'?', $callback);
        parse_str(parse_url($callback, PHP_URL_QUERY), $callbackQuery);
        $this->assertSame('authentik-state', $callbackQuery['state']);

        $body = [
            'grant_type' => 'authorization_code', 'client_id' => 'authentik',
            'client_secret' => str_repeat('s', 48), 'code' => $callbackQuery['code'],
            'redirect_uri' => self::CALLBACK, 'code_verifier' => $verifier,
        ];
        $this->post('/oauth/token', array_replace($body, ['code_verifier' => Pkce::verifier()]))->assertStatus(400);
        $token = $this->post('/oauth/token', $body)->assertOk()->assertJsonMissingPath('refresh_token')->json('access_token');
        $this->post('/oauth/token', $body)->assertBadRequest();
        $this->get('/oauth/userinfo')->assertUnauthorized();
        $this->get('/oauth/userinfo', ['Authorization' => 'Bearer '.$token])->assertOk()->assertExactJson([
            'sub' => User::sole()->id,
            'name' => 'Test User',
            'preferred_username' => 'zalo-'.User::sole()->id,
        ]);
    }

    public function test_oauth_endpoints_refuse_mock_mode(): void
    {
        $this->get('/oauth/authorize')->assertNotFound();
        $this->post('/oauth/token')->assertNotFound();
        $this->get('/oauth/userinfo')->assertNotFound();
    }

    public function test_bridge_login_returns_to_me_after_authentik_confirms_the_same_zalo_identity(): void
    {
        $pem = $this->configureSource();
        $baseUrl = 'https://authentik.example.test';
        $publicKey = openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];
        config([
            'services.authentik.base_url' => $baseUrl,
            'services.authentik.web.enabled' => true,
            'services.authentik.web.slug' => 'zalo-web',
            'services.authentik.web.client_id' => 'bridge-web',
            'services.authentik.web.client_secret' => 'bridge-web-test-secret',
            'services.authentik.web.signing_key' => base64_encode($publicKey),
        ]);
        $jwt = Configuration::forAsymmetricSigner(new Sha256, InMemory::plainText($pem), InMemory::plainText($publicKey));
        $nonce = null;
        $subject = null;
        Http::fake([
            'https://oauth.zaloapp.com/v4/access_token' => Http::response(['access_token' => 'zalo-web-test-token']),
            'https://graph.zalo.me/v2.0/me*' => Http::response(['id' => 'zalo-web-subject', 'name' => 'Zalo Web User']),
            $baseUrl.'/application/o/token/' => function () use ($jwt, $baseUrl, &$nonce, &$subject) {
                $token = $jwt->builder()->issuedBy($baseUrl.'/application/o/zalo-web/')->permittedFor('bridge-web')
                    ->relatedTo('authentik-sub')->issuedAt(now()->subSecond()->toDateTimeImmutable())
                    ->expiresAt(now()->addMinute()->toDateTimeImmutable())->withClaim('nonce', $nonce)
                    ->withClaim('zalo_bridge_sub', $subject)->getToken($jwt->signer(), $jwt->signingKey());

                return Http::response(['id_token' => $token->toString()]);
            },
        ]);

        foreach ([false, true] as $sameSubject) {
            $zalo = $this->get('/auth/zalo/redirect')->assertRedirect()->headers->get('Location');
            parse_str(parse_url($zalo, PHP_URL_QUERY), $zaloQuery);
            $authentik = $this->get('/auth/zalo/callback?'.http_build_query(['code' => 'zalo-code', 'state' => $zaloQuery['state']]))
                ->assertRedirect()->headers->get('Location');
            $this->assertStringStartsWith($baseUrl.'/application/o/authorize/?', $authentik);
            parse_str(parse_url($authentik, PHP_URL_QUERY), $query);
            $this->assertSame('S256', $query['code_challenge_method']);
            $nonce = $query['nonce'];
            $subject = $sameSubject ? User::sole()->id : 'other-user';

            $callback = '/auth/authentik/callback?'.http_build_query(['code' => 'oidc-code', 'state' => $query['state']]);
            $this->get($callback)->assertRedirect($sameSubject ? '/me' : '/');
            $this->get($callback)->assertRedirect('/');
        }
    }

    private function configureSource(): string
    {
        $opensslConfig = tempnam(sys_get_temp_dir(), 'authentik-test-');
        try {
            file_put_contents($opensslConfig, "[req]\ndistinguished_name=dn\n[dn]\n");
            $options = ['config' => $opensslConfig, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
            $key = openssl_pkey_new($options);
            $this->assertNotFalse($key);
            $this->assertTrue(openssl_pkey_export($key, $pem, null, $options));
        } finally {
            unlink($opensslConfig);
        }

        config([
            'bridge.mock_mode' => false,
            'bridge.authentik.client_id' => 'authentik',
            'bridge.authentik.client_secret' => str_repeat('s', 48),
            'bridge.authentik.redirect_uri' => self::CALLBACK,
            'bridge.authentik.private_key' => base64_encode($pem),
            'services.zalo.app_id' => 'zalo-test',
            'services.zalo.app_secret' => 'test-secret',
            'services.zalo.redirect_uri' => 'https://bridge.example.test/auth/zalo/callback',
        ]);

        return $pem;
    }
}
```

#### `app/Auth/Zalo/HttpZaloProvider.php`

```php
<?php

namespace App\Auth\Zalo;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Real Zalo Social API v4 client.
 *
 * Endpoints and parameters follow the published Zalo OAuth v4 contract:
 *   - permission: https://oauth.zaloapp.com/v4/permission
 *   - token:      https://oauth.zaloapp.com/v4/access_token (POST, secret_key header)
 *   - profile:    https://graph.zalo.me/v2.0/me (access_token header)
 *   - phone:      https://graph.zalo.me/v2.0/me/info (Mini App phone token)
 *
 * Re-verify against the app console and current docs before production use.
 */
final class HttpZaloProvider implements ZaloProvider
{
    public function __construct(private readonly Repository $config) {}

    public function authorizationUrl(string $state, string $codeChallenge): string
    {
        $query = http_build_query([
            'app_id' => $this->cfg('app_id'),
            'redirect_uri' => $this->cfg('redirect_uri'),
            'state' => $state,
            'code_challenge' => $codeChallenge,
        ], '', '&', PHP_QUERY_RFC3986);

        return rtrim((string) $this->cfg('auth_url'), '?').'?'.$query;
    }

    public function exchangeCode(string $code, string $codeVerifier): ZaloTokenSet
    {
        try {
            $response = Http::withHeaders(['secret_key' => (string) $this->cfg('app_secret')])
                ->asForm()
                ->timeout((int) $this->cfg('timeout', 8))
                ->connectTimeout((int) $this->cfg('connect_timeout', 4))
                ->post((string) $this->cfg('token_url'), [
                    'code' => $code,
                    'app_id' => $this->cfg('app_id'),
                    'grant_type' => 'authorization_code',
                    'code_verifier' => $codeVerifier,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('zalo.token.connection_failed', ['reason' => class_basename($e)]);

            throw new ZaloUpstreamException('Không kết nối được tới Zalo. Vui lòng thử lại.');
        }

        if ($response->failed()) {
            Log::warning('zalo.token.http_error', ['status' => $response->status()]);

            throw new ZaloUpstreamException('Zalo trả về lỗi khi đổi mã uỷ quyền.');
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];

        $this->assertNoError($data, 'Zalo từ chối mã uỷ quyền.');

        $accessToken = $data['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw new ZaloUpstreamException('Zalo không trả về access token.');
        }

        return new ZaloTokenSet(
            accessToken: $accessToken,
            refreshToken: is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
            expiresIn: isset($data['expires_in']) ? (int) $data['expires_in'] : null,
        );
    }

    public function fetchProfile(string $accessToken): ZaloProfile
    {
        try {
            $response = Http::withHeaders(['access_token' => $accessToken])
                ->timeout((int) $this->cfg('timeout', 8))
                ->connectTimeout((int) $this->cfg('connect_timeout', 4))
                ->get((string) $this->cfg('profile_url'), [
                    'fields' => (string) $this->cfg('fields', 'id,name,picture'),
                ]);
        } catch (ConnectionException $e) {
            Log::warning('zalo.profile.connection_failed', ['reason' => class_basename($e)]);

            throw new ZaloUpstreamException('Không kết nối được tới Zalo. Vui lòng thử lại.');
        }

        if ($response->failed()) {
            Log::warning('zalo.profile.http_error', ['status' => $response->status()]);

            throw new ZaloUpstreamException('Không lấy được hồ sơ Zalo.');
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];

        $this->assertNoError($data, 'Access token Zalo không hợp lệ hoặc đã hết hạn.');

        $id = $data['id'] ?? null;

        if (! is_string($id) || $id === '') {
            throw new ZaloUpstreamException('Hồ sơ Zalo thiếu định danh.');
        }

        $picture = $data['picture']['data']['url'] ?? $data['picture'] ?? null;

        $phone = $data['phone'] ?? null;
        if (is_array($phone)) {
            $phone = $phone['number'] ?? null;
        }

        return new ZaloProfile(
            externalSubject: $id,
            displayName: is_string($data['name'] ?? null) && $data['name'] !== ''
                ? $data['name']
                : 'Người dùng Zalo',
            pictureUrl: is_string($picture) && $picture !== '' ? $picture : null,
            phone: is_string($phone) && $phone !== '' ? $phone : null,
            raw: $data,
        );
    }

    public function exchangePhoneToken(string $accessToken, string $phoneToken): ?string
    {
        try {
            $response = Http::withHeaders(['access_token' => $accessToken])
                ->asForm()
                ->timeout((int) $this->cfg('timeout', 8))
                ->connectTimeout((int) $this->cfg('connect_timeout', 4))
                ->post((string) $this->cfg('phone_url'), ['code' => $phoneToken]);
        } catch (ConnectionException $e) {
            Log::warning('zalo.phone.connection_failed', ['reason' => class_basename($e)]);

            throw new ZaloUpstreamException('Không xác minh được số điện thoại với Zalo.');
        }

        if ($response->failed()) {
            throw new ZaloUpstreamException('Không xác minh được số điện thoại với Zalo.');
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];

        $this->assertNoError($data, 'Phone token không hợp lệ hoặc đã hết hạn.');

        $number = $data['data']['number'] ?? $data['number'] ?? null;

        return is_string($number) && $number !== '' ? $number : null;
    }

    public function isMock(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertNoError(array $data, string $fallback): void
    {
        $error = $data['error'] ?? 0;

        if ($error !== 0 && $error !== '0' && $error !== null) {
            Log::warning('zalo.api.error', [
                'code' => is_scalar($error) ? (string) $error : 'unknown',
                'message' => is_string($data['message'] ?? null) ? $data['message'] : null,
            ]);

            throw new ZaloUpstreamException(
                $fallback,
                is_scalar($error) ? (string) $error : null,
            );
        }
    }

    private function cfg(string $key, mixed $default = null): mixed
    {
        return $this->config->get('services.zalo.'.$key, $default);
    }
}
```

#### `app/Auth/Zalo/MockZaloProvider.php`

```php
<?php

namespace App\Auth\Zalo;

use App\Support\Pkce;

/**
 * Deterministic stand-in for Zalo used only by the local demo.
 *
 * The web flow renders a local consent screen (route auth.zalo.mock.consent)
 * so the whole redirect/callback/PKCE path is exercised without credentials.
 * The Mini App flow is driven by well-known mock tokens instead, because API
 * clients have no session to hold a scenario.
 */
final class MockZaloProvider implements ZaloProvider
{
    public const WEB_ACCESS_TOKEN = 'mock-access-token';

    public const MINIAPP_TOKEN = 'mock-miniapp-token';

    public const MINIAPP_TOKEN_INVALID = 'mock-miniapp-invalid';

    public const PHONE_TOKEN = 'mock-phone-token';

    public function authorizationUrl(string $state, string $codeChallenge): string
    {
        return route('auth.zalo.mock.consent', [
            'state' => $state,
            'code_challenge' => $codeChallenge,
        ]);
    }

    public function exchangeCode(string $code, string $codeVerifier): ZaloTokenSet
    {
        $scenario = (string) session('bridge.mock.scenario', 'success');

        if ($code === '' || $codeVerifier === '') {
            throw new ZaloUpstreamException('Thiếu mã uỷ quyền hoặc code verifier.');
        }

        if ($scenario === 'upstream_error') {
            throw new ZaloUpstreamException('Zalo đang gặp sự cố (giả lập). Vui lòng thử lại sau.');
        }

        return new ZaloTokenSet(
            accessToken: self::WEB_ACCESS_TOKEN,
            refreshToken: 'mock-refresh-token',
            expiresIn: 3600,
        );
    }

    public function fetchProfile(string $accessToken): ZaloProfile
    {
        if ($accessToken === self::MINIAPP_TOKEN_INVALID) {
            throw new ZaloUpstreamException('Access token Zalo không hợp lệ hoặc đã hết hạn.');
        }

        if (str_starts_with($accessToken, 'mock-miniapp')) {
            return new ZaloProfile(
                externalSubject: 'mock-miniapp-user-001',
                displayName: 'Minh Anh (Mini App)',
                pictureUrl: null,
                phone: null,
                raw: ['id' => 'mock-miniapp-user-001', 'source' => 'mock-miniapp'],
            );
        }

        $scenario = (string) session('bridge.mock.scenario', 'success');

        if ($scenario === 'invalid_token') {
            throw new ZaloUpstreamException('Access token Zalo không hợp lệ hoặc đã hết hạn.');
        }

        return new ZaloProfile(
            externalSubject: 'mock-zalo-user-001',
            displayName: (string) session('bridge.mock.name', 'Nguyễn Văn Demo'),
            pictureUrl: null,
            phone: $scenario === 'with_phone' ? '84901234567' : null,
            raw: ['id' => 'mock-zalo-user-001', 'source' => 'mock'],
        );
    }

    public function exchangePhoneToken(string $accessToken, string $phoneToken): ?string
    {
        if ($phoneToken === self::PHONE_TOKEN) {
            return '84901234567';
        }

        throw new ZaloUpstreamException('Phone token không hợp lệ hoặc đã hết hạn.');
    }

    public function isMock(): bool
    {
        return true;
    }

    /**
     * Create an opaque one-time code for the mock consent redirect.
     */
    public static function issueCode(): string
    {
        return Pkce::token(24);
    }
}
```

#### `app/Auth/Zalo/ZaloAuthException.php`

```php
<?php

namespace App\Auth\Zalo;

use RuntimeException;

class ZaloAuthException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'oauth_error')
    {
        parent::__construct($message);
    }
}
```

#### `app/Auth/Zalo/ZaloProfile.php`

```php
<?php

namespace App\Auth\Zalo;

/**
 * Normalized Zalo profile. The raw payload is kept for debugging but must
 * never be logged or rendered in full.
 */
final readonly class ZaloProfile
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $externalSubject,
        public string $displayName,
        public ?string $pictureUrl = null,
        public ?string $phone = null,
        public array $raw = [],
    ) {}

    public function maskedPhone(): ?string
    {
        if ($this->phone === null || $this->phone === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $this->phone) ?? '';
        $tail = substr($digits, -3);

        return $tail === '' ? null : '••••••'.$tail;
    }
}
```

#### `app/Auth/Zalo/ZaloProvider.php`

```php
<?php

namespace App\Auth\Zalo;

interface ZaloProvider
{
    /**
     * Build the browser authorization URL for the OAuth v4 permission screen.
     */
    public function authorizationUrl(string $state, string $codeChallenge): string;

    /**
     * Exchange an authorization code for tokens, server-side only.
     *
     * @throws ZaloUpstreamException
     */
    public function exchangeCode(string $code, string $codeVerifier): ZaloTokenSet;

    /**
     * Fetch the verified profile for an access token.
     *
     * @throws ZaloUpstreamException
     */
    public function fetchProfile(string $accessToken): ZaloProfile;

    /**
     * Exchange a Mini App phone token for a verified phone number.
     *
     * @throws ZaloUpstreamException
     */
    public function exchangePhoneToken(string $accessToken, string $phoneToken): ?string;

    public function isMock(): bool;
}
```

#### `app/Auth/Zalo/ZaloTokenSet.php`

```php
<?php

namespace App\Auth\Zalo;

final readonly class ZaloTokenSet
{
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken = null,
        public ?int $expiresIn = null,
    ) {}
}
```

#### `app/Auth/Zalo/ZaloUpstreamException.php`

```php
<?php

namespace App\Auth\Zalo;

use RuntimeException;

/**
 * Raised for network failures, invalid codes or non-zero Zalo error codes.
 * The message is safe to surface to the demo UI; details go to the log
 * through the redacting logger only.
 */
class ZaloUpstreamException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $upstreamCode = null,
    ) {
        parent::__construct($message);
    }
}
```

## 7. Đăng nhập từ trang bridge, tạo phiên Authentik, rồi quay về /me

### Thêm callback vào Application + Provider của bridge

1. Mở [Authentik Admin → Applications](https://limit-progressive-collective-cgi.trycloudflare.com/if/admin/#/core/applications). Chọn **New Application** hoặc **Create with provider** nếu giao diện hiển thị tên đó. Đặt **Name** là `Zalo Web`, **Slug** là `zalo-web`. Ở bước chọn Provider, chọn **OAuth2/OIDC**.
2. Trong **Configure Provider**, chọn **Confidential**, đặt **Issuer mode** theo từng Provider (issuer có đường dẫn `/application/o/zalo-web/`) và chọn **Signing Key** RSA để ký RS256. Trong ô **Redirect URIs/Origins**, thêm một dòng kiểu **Strict** với URL:

   ```text
   https://artwork-yesterday-take-landscapes.trycloudflare.com/auth/authentik/callback
   ```

   Đây là callback của **Provider**. Giữ callback Web Login trong Zalo Developer Console và callback của **Source Zalo** theo mục 1. Nếu Provider `Zalo Web` đã có, vào **Applications → Providers → Zalo Web → Edit** và sửa Redirect URIs/Origins ở đó.

### Tạo claim đối chiếu danh tính Zalo

Nếu tìm `Zalo bridge identity` trong **Available Scopes** mà danh sách trống, mở **Customization → Property Mappings → Create** và chọn **Scope Mapping** dành cho OAuth2/OIDC. Đặt **Name** là `Zalo bridge identity`, **Scope name** là `zalo_bridge`, dán đoạn sau vào **Expression** rồi lưu:

```python
from authentik.sources.oauth.models import UserOAuthSourceConnection

user = request.user
subject = user.attributes.get("zalo_bridge_sub")
identifiers = list(UserOAuthSourceConnection.objects.filter(
    user=user, source__slug="zalo-bridge"
).values_list("identifier", flat=True)[:2])

if len(identifiers) == 1 and (not subject or subject == identifiers[0]):
    return {"zalo_bridge_sub": identifiers[0]}
if not identifiers and isinstance(subject, str) and subject and user.username == f"zalo-{subject}":
    return {"zalo_bridge_sub": subject}
return {}
```

Quay lại **Applications → Providers → Zalo Web → Edit** và tải lại trang nếu danh sách chưa cập nhật. Trong **Scopes**, tìm `Zalo bridge identity` ở **Available Scopes**, chọn dòng đó và bấm **`>`** để đưa sang **Selected Scopes**. Giữ `openid`, thêm `profile` (bridge dùng `preferred_username` dự phòng khi claim `zalo_bridge_sub` rỗng), bật **Include claims in id_token** và lưu. Chỉ cấu hình claim này cho Provider của bridge.

Nếu bridge báo `missing_zalo_bridge_sub`, kiểm tra mapping đã nằm trong **Selected Scopes** và **Include claims in id_token** đã bật trên Provider có cùng **Client ID** với cấu hình Laravel. Với tài khoản đăng nhập bằng OAuth Source, kiểm tra liên kết **Zalo** trong **User Settings → Connected services**. Với tài khoản Laravel đã cấp qua API, kiểm tra thuộc tính `zalo_bridge_sub` trong **Directory → Users** của user `zalo-<UUID>`. Thuộc tính này do Laravel gán và chỉ quản trị viên được sửa. Sau khi lưu, thử một lượt đăng nhập mới từ trang bridge.

Trong **Sources → Zalo Bridge → Edit**, đặt **User matching mode** thành **Link to a user with identical username**. Nếu để chế độ mặc định theo identifier, lần đăng nhập đầu tiên sẽ tạo thêm một user Authentik mới thay vì dùng lại user `zalo-<UUID>` do Laravel cấp; user mới này không có thuộc tính `zalo_bridge_sub` và claim sẽ rỗng. Bridge hiện gửi thêm scope `profile` và, khi ID token thiếu claim, đọc `preferred_username` dạng `zalo-<UUID>` từ ID token hoặc `/application/o/userinfo/` để đối chiếu với phiên Zalo. Cơ chế dự phòng chỉ nhận UUID trùng với tài khoản Laravel đã xác minh, nhưng không thay thế việc đặt đúng matching mode: chỉ `username_link` mới giữ một user Authentik duy nhất cho mỗi tài khoản Zalo. Laravel cũng tự PATCH thuộc tính `zalo_bridge_sub` còn thiếu trên user Authentik đã tồn tại.

### Bật luồng trên bridge

Mở file **`.env` ở thư mục gốc `discourse-via-zalo`**. Các biến `AUTHENTIK_WEB_*` đã được thêm. Giữ `AUTHENTIK_WEB_SLUG=zalo-web` và để `AUTHENTIK_WEB_ENABLED=false` trong lúc điền ba giá trị còn trống:

| Biến trong `.env` | Nơi lấy giá trị |
|---|---|
| `AUTHENTIK_WEB_CLIENT_ID` | **Authentik → Applications → Providers → Zalo Web → Edit → Client ID** |
| `AUTHENTIK_WEB_CLIENT_SECRET` | Cùng màn hình, ô **Client Secret** của Provider **Zalo Web** |
| `AUTHENTIK_WEB_SIGNING_KEY` | Chứng chỉ hoặc khóa **công khai** dạng PEM của **Signing Key** đang chọn trong Provider, mã hóa Base64 trên một dòng |

Điền Client Secret trực tiếp trong `.env`. Để mã hóa chứng chỉ đã tải về, chạy trong PowerShell:

```powershell
[Convert]::ToBase64String([IO.File]::ReadAllBytes((Resolve-Path authentik-signing.pem).Path))
```

Sau khi điền đủ ba giá trị, đổi `AUTHENTIK_WEB_ENABLED` thành `true`. Cấu hình khi bật xong có dạng:

```dotenv
AUTHENTIK_BASE_URL=https://limit-progressive-collective-cgi.trycloudflare.com
AUTHENTIK_WEB_ENABLED=true
AUTHENTIK_WEB_SLUG=zalo-web
AUTHENTIK_WEB_CLIENT_ID=<client-id-cua-provider-zalo-web>
AUTHENTIK_WEB_CLIENT_SECRET=<client-secret-cua-provider-zalo-web>
AUTHENTIK_WEB_SIGNING_KEY=<base64-cua-chung-chi-cong-khai-authentik>
```

Trong thư mục bridge, chạy `docker compose up -d --build app` rồi thử trên trình duyệt InPrivate. Bắt đầu từ nút **Đăng nhập bằng Zalo** trên trang bridge. Nếu Authentik hiện màn hình đăng nhập, chọn **Continue with Zalo** để tiếp tục. Khi quay về `/me`, kiểm tra thông báo **Đăng nhập Zalo và Authentik thành công**. Bridge đối chiếu danh tính Zalo trong ID token đã ký trước khi đưa khách tới `/me`. Bài test Laravel đã mô phỏng lượt khứ hồi. Provider và mapping trên Authentik thật vẫn cần kiểm thử.

Nếu đổi domain bridge, cập nhật redirect Strict của Provider theo domain mới và kiểm tra lại các URL ở mục 1 đến 4. Khi đổi signing key, cập nhật chứng chỉ công khai trong `.env`.

[Tạo OAuth2/OIDC Provider](https://docs.goauthentik.io/add-secure-apps/providers/oauth2/create-oauth2-provider/) · [OAuth2/OIDC Scope Mapping](https://docs.goauthentik.io/add-secure-apps/providers/property-mappings/)

### Code bổ sung khi chuyển sang dự án khác

Chép service dưới đây và ghép lại các khối `ZaloAuthController.php`, `routes/web.php`, `config/services.php` đã cập nhật trong mục 6. Dùng callback mới và các biến môi trường ở mục này. Luồng này không cần thêm migration ngoài các migration đã liệt kê ở mục 6.

Để sao chép trạng thái SSO trên `/me`, ghép đoạn **Authentik SSO** trong `resources/views/me.blade.php`. Controller đặt `bridge.authentik_web_verified_user` sau khi kiểm tra ID token và xóa dấu xác nhận khi bắt đầu phiên đăng nhập Zalo mới.

#### `app/Services/AuthentikWebLogin.php`

```php
<?php

namespace App\Services;

use App\Support\Pkce;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;

final class AuthentikWebLogin
{
    private const SESSION_KEY = 'bridge.authentik_web';

    public function enabled(): bool
    {
        return ! config('bridge.mock_mode') && config('services.authentik.web.enabled');
    }

    public function configured(): bool
    {
        return str_starts_with($this->baseUrl(), 'https://')
            && filled(config('services.authentik.web.client_id'))
            && filled(config('services.authentik.web.client_secret'))
            && preg_match('/\A[a-zA-Z0-9_-]+\z/', (string) config('services.authentik.web.slug'))
            && $this->signingKey() !== false
            && $this->signingKey() !== '';
    }

    public function begin(Request $request, string $userId): string
    {
        $state = Pkce::token();
        $nonce = Pkce::token();
        $verifier = Pkce::verifier();
        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'user_id' => $userId,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return $this->baseUrl().'/application/o/authorize/?'.http_build_query([
            'client_id' => config('services.authentik.web.client_id'),
            'redirect_uri' => route('auth.authentik.callback'),
            'response_type' => 'code',
            'scope' => 'openid profile zalo_bridge',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Return a safe diagnostic code on failure, or null on success. */
    public function complete(Request $request): ?string
    {
        $transaction = $request->session()->pull(self::SESSION_KEY);
        $state = $request->query('state');
        $code = $request->query('code');
        if (! is_array($transaction) || $transaction['expires_at'] <= now()->timestamp
            || $transaction['user_id'] !== $request->user()?->getAuthIdentifier()
            || $transaction['user_id'] !== $request->session()->get('bridge.live_zalo_user')
            || ! is_string($state) || ! hash_equals($transaction['state'], $state)) {
            return 'session_or_state';
        }

        if ($request->query->has('error') || ! is_string($code) || $code === '') {
            return 'authorization_denied';
        }

        $clientId = (string) config('services.authentik.web.client_id');
        $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(8)
            ->withBasicAuth($clientId, (string) config('services.authentik.web.client_secret'))
            ->post($this->baseUrl().'/application/o/token/', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => route('auth.authentik.callback'),
                'code_verifier' => $transaction['verifier'],
            ]);
        $idToken = $response->json('id_token');
        if (! $response->successful()) {
            return 'token_http_'.$response->status();
        }
        if (! is_string($idToken)) {
            return 'missing_id_token';
        }

        $token = (new Parser(new JoseEncoder))->parse($idToken);
        $claims = $token->claims();
        $issuer = $this->baseUrl().'/application/o/'.config('services.authentik.web.slug').'/';
        $audience = $claims->get('aud', []);
        $authorizedParty = $claims->get('azp');

        $validator = new Validator;
        if (! $validator->validate($token, new SignedWith(new Sha256, InMemory::plainText($this->signingKey())))) {
            return 'invalid_signature';
        }
        if (! $validator->validate($token, new IssuedBy($issuer), new PermittedFor($clientId))
            || (count($audience) !== 1 && $authorizedParty !== $clientId)
            || ($authorizedParty !== null && $authorizedParty !== $clientId)) {
            return 'issuer_or_audience';
        }
        if (! $claims->has('exp') || ! $claims->has('iat') || ! filled($claims->get('sub'))
            || $claims->get('nonce') !== $transaction['nonce']
            || ! $validator->validate($token, new LooseValidAt(SystemClock::fromUTC()))) {
            return 'invalid_id_token_claims';
        }
        if (! $claims->has('zalo_bridge_sub')) {
            return 'missing_zalo_bridge_sub';
        }

        return $claims->get('zalo_bridge_sub') === $transaction['user_id'] ? null : 'zalo_account_mismatch';
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.authentik.base_url'), '/');
    }

    private function signingKey(): string|false
    {
        return base64_decode((string) config('services.authentik.web.signing_key'), true);
    }
}
```


## Đăng nhập Zalo và tạo tài khoản Authentik qua API

### Cách Web A đồng bộ tài khoản

Người dùng bấm **Đăng nhập Zalo** trên Web A. Sau khi Zalo xác thực, Web A gọi `GET /api/v3/core/users/` để tìm tài khoản `zalo-<ID nội bộ>`. Nếu chưa có, Web A gọi `POST /api/v3/core/users/` để tạo user loại `external` với thuộc tính `zalo_bridge_sub` bằng ID nội bộ. Ở lần đăng nhập sau, Web A dùng lại tài khoản nếu thuộc tính định danh khớp.

### Thiết lập trên Authentik

1. Vào **Directory → Users**, tạo hoặc mở service account `web-a-provisioner`.
2. Vào **Directory → Roles**, tạo hoặc mở role `web-a-provisioner`. Trong **Permissions → Assigned global permissions → Assign permission**, cấp **Can view User** để tra cứu và **Can add User** để tạo. Trong tab **Roles** của service account, gán role này và kiểm tra nó xuất hiện trong **Assigned Roles**.
3. Vào **Directory → Tokens and App passwords**, tạo hoặc chọn `web-a-provision-token` của service account với loại **API Token**. Dùng biểu tượng sao chép ở dòng token để lấy giá trị. Giữ giá trị trong cấu hình riêng của Web A.

### Cấu hình Web A

Điền các biến sau trong tệp `.env` ở thư mục gốc của Web A. Thay hai giá trị mẫu bằng URL HTTPS của Authentik đang chạy và giá trị API token vừa sao chép.

```dotenv
AUTHENTIK_BASE_URL=https://authentik-local.examdomain
AUTHENTIK_PROVISION_USERS=true
AUTHENTIK_PROVISION_TOKEN=<giá trị API token>
```

Nếu Web A chạy bằng Docker Compose, áp dụng thay đổi trong `.env` bằng các lệnh sau.

```powershell
docker compose up -d --force-recreate app
docker compose exec app php artisan config:clear
```

### Kiểm tra kết quả và xử lý lỗi

1. Đăng nhập Zalo trên Web A. Trong Authentik, mở **Directory → Users**, tìm user `zalo-<ID nội bộ>` và đối chiếu `zalo_bridge_sub`. Đăng nhập lại bằng cùng tài khoản Zalo để kiểm tra Web A dùng lại user.
2. Nếu Web A báo chưa đồng bộ, đọc log Docker ngay sau lần thử.

```powershell
docker compose logs --since 10m app 2>&1 |
    Select-String 'authentik\.provisioning'
```

- `lookup_failed` với HTTP 403. Kiểm tra token thuộc đúng service account, role đã được gán và có quyền global **Can view User**.
- `create_failed` với HTTP 403. Kiểm tra quyền global **Can add User**.
- `not_configured`. Kiểm tra URL bắt đầu bằng HTTPS và container đã nạp giá trị token. Với `connection_failed`, kiểm tra URL và kết nối từ container đến Authentik.

### Trạng thái phiên SSO

Đồng bộ API tạo bản ghi người dùng trong Authentik. Web A có thể hiển thị **Phiên này chưa xác nhận qua Authentik** sau khi user đã xuất hiện trong **Directory → Users**. Trạng thái phiên chuyển sang đã xác nhận khi trình duyệt hoàn tất luồng OIDC và Web A xác thực thành công tại `/auth/authentik/callback`. Khi nghiệm thu SSO giữa Web A và Web B, hãy kiểm tra cả hai website trong cùng trình duyệt sau khi đăng nhập qua Authentik.


## Đăng nhập Discourse bằng Zalo và đăng ký qua Mini App

Hướng dẫn kết nối và kiểm thử luồng hiện tại nằm trong [README của Mini App](mini-app/README.md).
