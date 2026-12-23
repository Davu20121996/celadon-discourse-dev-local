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
                    try {
                        (new GlpiClient($baseUrl, $credentials))->check();

                        return null;
                    } catch (GlpiApiException $error) {
                        return $error->getMessage();
                    }
            }
        } catch (ConnectionException) {
            return 'Không kết nối được từ backend. Kiểm tra URL, mạng và chứng chỉ HTTPS.';
        }

        return 'Dịch vụ chưa được hỗ trợ.';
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
