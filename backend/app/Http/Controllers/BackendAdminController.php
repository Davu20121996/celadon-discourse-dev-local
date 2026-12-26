<?php

namespace App\Http\Controllers;

use App\Models\ServiceConnection;
use App\Services\AuthentikProviderSettings;
use App\Services\DiscourseCategoryDirectory;
use App\Services\DiscourseMiniAppSettings;
use App\Services\GlpiMiniAppSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final class BackendAdminController extends Controller
{
    public function form(): View|RedirectResponse
    {
        if (Auth::guard('backend_admin')->check()) {
            return redirect()->route('admin.index');
        }

        return view('backend-admin', ['admin' => null]);
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string'],
        ]);

        if (strlen($data['password']) > 72
            || ! Auth::guard('backend_admin')->attempt([
                'email' => Str::lower($data['email']),
                'password' => $data['password'],
            ])) {
            return back()->withErrors(['email' => 'Email hoặc mật khẩu không đúng.'])->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect()->route('admin.index');
    }

    public function index(Request $request, DiscourseCategoryDirectory $categoryDirectory): View
    {
        $connections = [];
        $feedback = $request->session()->get('connection_feedback');
        foreach (ServiceConnection::SERVICES as $service => $label) {
            $settings = ServiceConnection::settings($service);
            $credentials = $settings['credentials'];
            $tested = ($feedback['service'] ?? null) === $service ? $feedback : [];
            $baseUrl = $service === 'glpi' ? $settings['base_url'] : ($tested['base_url'] ?? $settings['base_url']);
            $username = $tested['api_username'] ?? $credentials['api_username'] ?? '';

            if ($service !== 'glpi' && $request->session()->get('errors')?->getBag($service)->any()) {
                $oldUrl = $request->old('base_url');
                $oldUsername = $request->old('api_username');
                $baseUrl = is_string($oldUrl) ? $oldUrl : $baseUrl;
                $username = is_string($oldUsername) ? $oldUsername : $username;
            }

            $usesSavedUrl = rtrim($baseUrl, '/') === $settings['base_url'];
            $connections[$service] = [
                'label' => $label,
                'base_url' => $baseUrl,
                'api_username' => $username,
                'configuration_url' => ServiceConnection::configurationUrl($service, $baseUrl),
                'has_token' => $usesSavedUrl && ($service !== 'glpi' || filled($baseUrl)) && filled($credentials['api_token'] ?? $credentials['api_key'] ?? $credentials['user_token'] ?? null),
                'has_app_token' => $usesSavedUrl && filled($credentials['app_token'] ?? null),
            ];
            if ($service === 'glpi') {
                $connections[$service]['glpi_status'] = \App\Services\GlpiConnectionStatus::current($settings);
                $connections[$service]['has_user_token'] = filled($credentials['user_token'] ?? null);
                $connections[$service]['api_version']=$credentials['api_version']??'v1';
                $connections[$service]['oauth_fields']=collect(\App\Services\GlpiHighLevelClient::requiredCredentials())->mapWithKeys(fn($env,$key)=>[$env=>filled($credentials[$key]??null)])->all();
                if($connections[$service]['api_version']==='v2')$connections[$service]['has_token']=filled($baseUrl)&&!in_array(false,$connections[$service]['oauth_fields'],true);
            }
        }

        $discourse = DiscourseMiniAppSettings::current();
        $provider = AuthentikProviderSettings::current();

        return view('backend-admin', [
            'admin' => Auth::guard('backend_admin')->user(),
            'connections' => $connections,
            'discourseApiKeys' => [
                'provisioning_api_key' => filled(config('services.discourse.provisioning_api_key')),
                'interactions_api_key' => filled(config('services.discourse.interactions_api_key')),
            ],
            'topicCatalog' => DiscourseMiniAppSettings::catalog(),
            'discourseCategoryDirectory' => $request->routeIs('admin.discourse-categories')
                ? $categoryDirectory->load($discourse['base_url']) : null,
            'glpiSsoUrl' => GlpiMiniAppSettings::ssoUrl(),
            'discourse' => Arr::except($discourse, ['secret']) + ['has_secret' => filled($discourse['secret'])],
            'provider' => Arr::except($provider, ['client_secret', 'signing_key']) + [
                'has_secret' => filled($provider['client_secret']),
                'has_signing_key' => filled($provider['signing_key']),
            ],
        ]);
    }

    public function revealApiCredential(string $service, string $field): Response
    {
        $allowed = match ($service) {
            'discourse' => ['api_key', 'provisioning_api_key', 'interactions_api_key'],
            'discourse_miniapp' => ['secret'],
            'authentik' => ['api_token'],
            'authentik_provider' => ['client_secret', 'signing_key'],
            default => [],
        };
        abort_unless(in_array($field, $allowed, true), 404);
        $key = match (true) {
            $service === 'authentik_provider' => AuthentikProviderSettings::current()[$field] ?? null,
            $service === 'discourse_miniapp' => DiscourseMiniAppSettings::current()['secret'] ?? null,
            in_array($field, ['provisioning_api_key', 'interactions_api_key'], true) => config('services.discourse.'.$field),
            default => ServiceConnection::settings($service)['credentials'][$field] ?? null,
        };
        abort_unless(is_string($key) && filled($key), 404);

        return response($key)->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Cache-Control', 'no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('backend_admin')->logoutCurrentDevice();
        $request->session()->forget('password_hash_backend_admin');
        $request->session()->regenerate(true);

        return redirect()->route('admin.login');
    }
}
