<?php

namespace App\Http\Controllers;

use App\Models\ServiceConnection;
use App\Services\AuthentikProviderSettings;
use App\Services\DiscourseMiniAppSettings;
use App\Services\GlpiMiniAppSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class AdminMiniAppSettingsController extends Controller
{
    public function discourse(Request $request): RedirectResponse
    {
        $categoryKeys = DiscourseMiniAppSettings::categoryKeys();
        $bannerKeys = array_diff(DiscourseMiniAppSettings::topicKeys(), $categoryKeys);
        $data = $request->validateWithBag('discourse_miniapp', [
            'discourse_url' => ['nullable', 'string', 'max:400'],
            'discourse_secret' => ['nullable', 'string', 'max:4096', 'regex:/\A[\x21-\x7e]+\z/'],
            'categories' => ['sometimes', 'array:'.implode(',', $categoryKeys)],
            'categories.*' => ['nullable', 'string', 'max:512'],
            'topics' => ['sometimes', 'array:'.implode(',', $bannerKeys)],
            'topics.*' => ['nullable', 'string', 'max:512'],
        ]);

        $current = DiscourseMiniAppSettings::current();
        $url = rtrim($data['discourse_url'] ?? '', '/');
        $secret = $data['discourse_secret'] ?? ($url === $current['base_url'] ? $current['secret'] : '');

        if (($url !== '' && ! ServiceConnection::validHttpsOrigin($url)) || ($url === '' && $secret !== '')) {
            throw ValidationException::withMessages(['discourse_url' => 'Nhập URL HTTPS công khai của diễn đàn.'])
                ->errorBag('discourse_miniapp');
        }
        if (! config('bridge.discourse.provision_via_api') && ! config('bridge.discourse.use_native_oidc')
            && $url !== '' && $url !== $current['base_url'] && $secret === '') {
            throw ValidationException::withMessages(['discourse_secret' => 'Nhập khóa DiscourseConnect khi đổi URL diễn đàn.'])
                ->errorBag('discourse_miniapp');
        }

        $errors = [];
        $categories = $url === $current['base_url'] ? $current['categories'] : DiscourseMiniAppSettings::defaultCategories($url);
        foreach ($categoryKeys as $key) {
            if (! array_key_exists($key, $data['categories'] ?? [])) {
                continue;
            }
            $value = $data['categories'][$key] ?? null;
            if ($value === null) {
                if ($url === $current['base_url']) {
                    unset($categories[$key]);
                }
                continue;
            }

            $path = DiscourseMiniAppSettings::categoryPath($value, $url);
            if ($path === null) {
                $errors['categories.'.$key] = 'Nhập link chuyên mục Discourse dạng /c/ten-chuyen-muc/12 trên đúng diễn đàn đã khai báo.';
                continue;
            }
            $categories[$key] = $path;
        }

        $topics = $url === $current['base_url'] ? Arr::only($current['topics'], $categoryKeys) : [];
        foreach ($bannerKeys as $key) {
            $value = $data['topics'][$key] ?? null;
            if ($value === null) {
                continue;
            }

            $id = DiscourseMiniAppSettings::topicId($value, $url);
            if ($id === null) {
                $errors['topics.'.$key] = 'Nhập ID bài viết hoặc link topic trên đúng diễn đàn đã khai báo.';
                continue;
            }
            $topics[$key] = $id;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors)->errorBag('discourse_miniapp');
        }

        ServiceConnection::updateOrCreate(['service' => DiscourseMiniAppSettings::CONNECTION], [
            'base_url' => $url,
            'credentials' => ['secret' => $secret, 'topics' => $topics, 'categories' => $categories,
                'category_version' => DiscourseMiniAppSettings::CATEGORY_VERSION],
        ]);

        return redirect()->route('admin.index')->with('discourse_saved', 'Đã lưu cấu hình Discourse cho Mini App.');
    }

    public function glpi(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('glpi_miniapp', [
            'glpi_sso_url' => ['required', 'string', 'max:512'],
        ]);

        if (! GlpiMiniAppSettings::validSsoUrl($data['glpi_sso_url'])) {
            throw ValidationException::withMessages(['glpi_sso_url' => 'Nhập URL HTTPS của nút đăng nhập SAML trong GLPI.'])
                ->errorBag('glpi_miniapp');
        }

        ServiceConnection::updateOrCreate(['service' => GlpiMiniAppSettings::CONNECTION], [
            'base_url' => $data['glpi_sso_url'],
            'credentials' => [],
        ]);

        return redirect()->route('admin.index')->with('glpi_sso_saved', 'Đã lưu địa chỉ đăng nhập SAML của GLPI.');
    }

    public function authentik(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('authentik_provider', [
            'oidc_enabled' => ['required', 'boolean'],
            'oidc_url' => ['required', 'string', 'max:400'],
            'oidc_slug' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'oidc_client_id' => ['required', 'string', 'max:255', 'regex:/\A[\x21-\x7e]+\z/'],
            'oidc_client_secret' => ['nullable', 'string', 'max:4096', 'regex:/\A[\x21-\x7e]+\z/'],
            'oidc_signing_key' => ['nullable', 'string', 'max:16000'],
        ]);

        $current = AuthentikProviderSettings::current();
        $url = rtrim($data['oidc_url'], '/');
        if (! ServiceConnection::validHttpsOrigin($url)) {
            throw ValidationException::withMessages(['oidc_url' => 'Nhập URL HTTPS công khai của Authentik.'])
                ->errorBag('authentik_provider');
        }
        $sameProvider = $url === $current['base_url'] && $data['oidc_slug'] === $current['slug']
            && $data['oidc_client_id'] === $current['client_id'];
        $secret = $data['oidc_client_secret'] ?? ($sameProvider ? $current['client_secret'] : '');
        $key = isset($data['oidc_signing_key'])
            ? AuthentikProviderSettings::publicRsaKey($data['oidc_signing_key'])
            : ($sameProvider ? $current['signing_key'] : '');
        $enabled = $request->boolean('oidc_enabled');

        $errors = [];
        if ($enabled && $secret === '') {
            $errors['oidc_client_secret'] = 'Nhập Client Secret của Provider.';
        }
        if ($key === null || ($enabled && $key === '')) {
            $errors['oidc_signing_key'] = 'Dán chứng chỉ PEM hoặc khóa công khai RSA của Provider.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors)->errorBag('authentik_provider');
        }

        ServiceConnection::updateOrCreate(['service' => AuthentikProviderSettings::CONNECTION], [
            'base_url' => $url,
            'credentials' => [
                'enabled' => $enabled,
                'slug' => $data['oidc_slug'],
                'client_id' => $data['oidc_client_id'],
                'client_secret' => $secret,
                'signing_key' => $key,
            ],
        ]);

        return redirect()->route('admin.index')->with('authentik_saved', 'Đã lưu cấu hình Provider Authentik.');
    }
}
