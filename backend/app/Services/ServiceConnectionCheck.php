<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class ServiceConnectionCheck
{
    /** @param array<string, string> $credentials */
    public function run(string $service, string $baseUrl, array $credentials): ?string
    {
        $client = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5);

        try {
            switch ($service) {
                case 'authentik':
                    $response = $client->withToken($credentials['api_token'])->get($baseUrl.'/api/v3/core/users/me/');

                    if (in_array($response->status(), [401, 403], true)) {
                        return 'Authentik trả HTTP '.$response->status().'. Mở cấu hình và kiểm tra Intent là API Token, token còn hạn và tài khoản còn hoạt động.';
                    }

                    return $this->responseError($response)
                        ?? ((int) $response->json('user.pk') > 0 ? null : 'Authentik chưa xác nhận tài khoản API.');

                case 'discourse':
                    $response = DiscourseHttp::client($baseUrl)->acceptJson()->connectTimeout(3)->timeout(5)->withHeaders([
                        'Api-Key' => $credentials['api_key'],
                        'Api-Username' => $credentials['api_username'],
                    ])->get('/session/current.json');

                    return $this->responseError($response)
                        ?? (Str::lower((string) $response->json('current_user.username')) === Str::lower($credentials['api_username'])
                            ? null : 'Discourse chưa xác nhận đúng API Username.');

                case 'glpi':
                    if (filled($credentials['app_token'] ?? null)) {
                        $client->withHeaders(['App-Token' => $credentials['app_token']]);
                    }
                    $response = (clone $client)->withHeaders([
                        'Authorization' => 'user_token '.$credentials['user_token'],
                    ])->get($baseUrl.'/apirest.php/initSession');
                    $error = $this->glpiError($response);
                    if ($error !== null) {
                        return 'GLPI initSession · '.$error;
                    }

                    $session = $response->json('session_token');
                    if (! is_string($session) || ! preg_match('/\A[\x21-\x7e]{1,4096}\z/', $session)) {
                        return 'GLPI chưa trả phiên REST API V1 hợp lệ.';
                    }

                    $closed = $client->withHeaders(['Session-Token' => $session])->get($baseUrl.'/apirest.php/killSession');

                    $error = $this->glpiError($closed);

                    return $error === null ? null : 'GLPI đã mở phiên nhưng chưa đóng được phiên kiểm tra. '.$error;
            }
        } catch (ConnectionException) {
            return 'Không kết nối được từ backend. Kiểm tra URL, mạng và chứng chỉ HTTPS.';
        }

        return 'Dịch vụ chưa được hỗ trợ.';
    }

    private function glpiError(Response $response): ?string
    {
        $error = $this->responseError($response);
        if ($error === null) {
            return null;
        }

        $code = $response->json('0');
        $hint = match ($code) {
            'ERROR_NOT_ALLOWED_IP' => 'IP nguồn chưa được API client cho phép. Mở cấu hình GLPI và kiểm tra dải IP của client đang bật.',
            'ERROR_APP_TOKEN_PARAMETERS_MISSING' => 'Nhập App-Token của API client đang bật.',
            'ERROR_WRONG_APP_TOKEN_PARAMETER' => 'App-Token không khớp với API client của GLPI.',
            'ERROR_GLPI_LOGIN_USER_TOKEN' => 'User Token không hợp lệ. Sao chép lại API token trong tùy chọn tài khoản GLPI.',
            'ERROR_LOGIN_PARAMETERS_MISSING' => 'GLPI chưa nhận được User Token.',
            'ERROR_LOGIN_WITH_TOKEN_DISABLED' => 'Bật đăng nhập bằng External token trong cấu hình REST API V1 của GLPI.',
            default => null,
        };

        return $hint === null ? $error : 'GLPI trả HTTP '.$response->status().' ('.$code.'). '.$hint;
    }

    private function responseError(Response $response): ?string
    {
        if ($response->successful()) {
            return null;
        }

        if ($response->redirect()) {
            return 'Dịch vụ trả chuyển hướng. Kiểm tra URL API và lớp proxy.';
        }

        return 'Dịch vụ trả HTTP '.$response->status().'. Kiểm tra token, quyền API và URL.';
    }
}
