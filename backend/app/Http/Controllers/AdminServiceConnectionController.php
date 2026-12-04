<?php

namespace App\Http\Controllers;

use App\Models\ServiceConnection;
use App\Services\ServiceConnectionCheck;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AdminServiceConnectionController extends Controller
{
    public function update(Request $request, string $service, ServiceConnectionCheck $check): RedirectResponse
    {
        $current = ServiceConnection::settings($service);
        $required = match ($service) {
            'authentik' => ['api_token'],
            'discourse' => ['api_key'],
            'glpi' => ['user_token'],
        };
        $secretRules = ['nullable', 'string', 'max:4096', 'regex:/\A[\x21-\x7e]+\z/'];
        $rules = [
            'action' => ['required', 'in:save,test'],
            'base_url' => ['required', 'string', 'max:512', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ! ServiceConnection::validBaseUrl($value)) {
                    $fail('Nhập URL gốc HTTPS, hoặc HTTP nếu đang chạy local.');
                }
            }],
        ];
        foreach ($required as $field) {
            $rules[$field] = $secretRules;
        }
        if ($service === 'discourse') {
            $rules['api_username'] = ['required', 'string', 'max:100', 'regex:/\A[^\x00-\x20\x7f]+\z/'];
        }
        if ($service === 'glpi') {
            $rules['app_token'] = $secretRules;
            $rules['clear_app_token'] = ['nullable', 'boolean'];
        }

        $data = $request->validateWithBag($service, $rules);
        $baseUrl = rtrim($data['base_url'], '/');
        $credentials = $baseUrl === $current['base_url'] ? $current['credentials'] : [];
        foreach ($required as $field) {
            $credentials[$field] = $data[$field] ?? $credentials[$field] ?? '';
            if ($credentials[$field] === '') {
                throw ValidationException::withMessages([
                    $field => 'Nhập token của dịch vụ. Khi đổi URL, hãy nhập lại token.',
                ])->errorBag($service);
            }
        }
        if ($service === 'discourse') {
            $credentials['api_username'] = $data['api_username'];
        }
        if ($service === 'glpi') {
            $credentials['app_token'] = ! empty($data['clear_app_token'])
                ? '' : ($data['app_token'] ?? $credentials['app_token'] ?? '');
        }

        if ($data['action'] === 'save') {
            ServiceConnection::updateOrCreate(['service' => $service], [
                'base_url' => $baseUrl,
                'credentials' => $credentials,
            ]);

            return redirect()->route('admin.index')->with('connection_feedback', [
                'service' => $service,
                'message' => 'Đã lưu cấu hình kết nối.',
                'success' => true,
            ]);
        }

        $error = $check->run($service, $baseUrl, $credentials);

        return redirect()->route('admin.index')->with('connection_feedback', [
            'service' => $service,
            'base_url' => $baseUrl,
            'api_username' => $credentials['api_username'] ?? '',
            'message' => $error ?? 'Xác thực API thành công.',
            'success' => $error === null,
        ]);
    }
}
