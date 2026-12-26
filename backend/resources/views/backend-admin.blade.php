<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $admin ? 'Bảng điều khiển · Celadon Admin' : 'Đăng nhập · Celadon Admin' }}</title>
    <link rel="stylesheet" href="/backend-admin.css{{ $admin ? '?v='.filemtime(public_path('backend-admin.css')) : '' }}">
</head>
<body class="admin-body {{ $admin ? '' : 'login-body' }}">
    @if ($admin)
        <div class="admin-shell">
            @include('backend-admin-nav')

            <div class="admin-main">
                <header class="topbar">
                    <div class="topbar-heading">
                        <p class="eyebrow"><span class="eyebrow-dot"></span> Bảng điều khiển</p>
                        <h1>Kết nối dịch vụ</h1>
                        <p class="topbar-subtitle">Quản lý cấu hình tích hợp cho Zalo Mini App, diễn đàn và hệ thống hỗ trợ.</p>
                    </div>
                    <div class="topbar-actions">
                        <span class="status-chip"><span class="status-dot" aria-hidden="true"></span> Hệ thống hoạt động</span>
                    </div>
                </header>

                <main class="admin-content">
                    @php
                        $connectedCount = collect($connections)->filter(fn (array $connection): bool => $connection['has_token'])->count();
                        $serviceMeta = [
                            'authentik' => [
                                'description' => 'Xác thực OAuth2/OIDC và quản lý tài khoản người dùng.',
                                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-3.7 8-10V5l-8-3-8 3v7c0 6.3 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/></svg>',
                            ],
                            'discourse' => [
                                'description' => 'Kết nối API diễn đàn và đồng bộ tài khoản cư dân.',
                                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 8.8 8.8 0 0 1-3.9-.9L3 20l1-4.1A8.4 8.4 0 1 1 21 11.5Z"/><path d="M8 10h8M8 14h5"/></svg>',
                            ],
                            'glpi' => [
                                'description' => 'Tra cứu phiếu hỗ trợ và tài sản qua REST API.',
                                'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2"/><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 12h8M8 16h5"/></svg>',
                            ],
                        ];
                    @endphp

            @include('backend-admin-tabs', ['sectionLabel' => 'Kết nối dịch vụ', 'sections' => ['connections' => 'Dịch vụ', 'zalo-links' => 'Liên kết Zalo', 'discourse-miniapp' => 'Discourse Mini App', 'glpi-miniapp' => 'GLPI Mini App', 'authentik-provider' => 'Authentik OIDC']])
                    <section class="section-block" id="connections" aria-labelledby="connections-heading">
                        <div class="section-heading">
                            <div>
                                <h2 id="connections-heading">Đã cấu hình {{ $connectedCount }}/{{ count($connections) }} dịch vụ</h2>
                                <p>Kiểm tra kết nối các dịch vụ. GLPI sử dụng cấu hình môi trường của backend (.env); các dịch vụ khác có thể lưu cấu hình tại đây.</p>
                            </div>
                        </div>

                        <div class="connections">
                            @foreach ($connections as $service => $connection)
                                @php
                                    $formErrors = $errors->getBag($service);
                                    $feedback = session('connection_feedback');
                                    $meta = $serviceMeta[$service] ?? ['description' => '', 'icon' => ''];
                                    $glpiStatus = $connection['glpi_status'] ?? null;
                                    $isConnected = $glpiStatus ? $glpiStatus['state'] === 'connected' : $connection['has_token'];
                                    $tokenField = match ($service) {
                                        'authentik' => 'api_token',
                                        'discourse' => 'api_key',
                                        'glpi' => 'user_token',
                                    };
                                    $tokenLabel = match ($service) {
                                        'authentik' => 'API Token',
                                        'discourse' => 'API Key',
                                        'glpi' => 'User Token',
                                    };
                                @endphp
                                <section class="card service-card {{ $isConnected ? 'service-card--configured' : '' }}"
                                    aria-labelledby="title-{{ $service }}">
                                    <div class="service-card__head">
                                        <span class="service-icon">{!! $meta['icon'] !!}</span>
                                        <div class="service-card__title">
                                            <h2 id="title-{{ $service }}">{{ $connection['label'] }}</h2>
                                            <p class="service-desc">{{ $meta['description'] }}</p>
                                        </div>
                                        <span class="service-state {{ $isConnected ? 'service-state--on' : (($glpiStatus['state'] ?? '') === 'failed' ? 'service-state--error' : 'service-state--off') }}" @if ($glpiStatus) id="glpi-connection-status" data-state="{{ $glpiStatus['state'] }}" @endif>
                                            {{ $glpiStatus['label'] ?? ($connection['has_token'] ? 'Đã kết nối' : 'Chưa cấu hình') }}
                                        </span>
                                    </div>
                                    @if ($glpiStatus)
                                        <div class="glpi-status-summary {{ $isConnected ? 'glpi-status-summary--success' : ($glpiStatus['state'] === 'failed' ? 'glpi-status-summary--error' : '') }}" role="status">
                                            <p>{{ $glpiStatus['message'] }}</p>
                                            @if ($glpiStatus['checked_at'])
                                                <small>Kiểm tra lần cuối: {{ $glpiStatus['checked_at'] }} (giờ Việt Nam). Kết quả có hiệu lực 15 phút.</small>
                                            @endif
                                        </div>
                                    @endif
                                    <details class="admin-fold" @if ($formErrors->any() || ($feedback['service'] ?? null) === $service) open @endif>
                                        <summary>Cấu hình {{ $connection['label'] }}</summary>
                                    @if ($connection['configuration_url'])
                                        <a class="service-link" href="{{ $connection['configuration_url'] }}" target="_blank" rel="noopener noreferrer">
                                            {{ $connection['base_url'] === '' ? 'Mở cấu hình demo' : 'Mở cấu hình API' }}
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17 17 7M8 7h9v9"/></svg>
                                        </a>
                                    @endif

                                    <form class="form-stack" method="post" action="{{ route('admin.connections.update', $service, absolute: false) }}">
                                        @csrf
                                        @if ($service === 'glpi')
                                            <p class="field-hint">Đọc từ .env / Environment của Dockhand. Chỉ kiểm tra kết nối, không chỉnh sửa hoặc hiển thị giá trị token tại Admin.</p>
                                            <div class="field">
                                                <label for="glpi-url">GLPI_BASE_URL</label>
                                                <input id="glpi-url" type="text" readonly value="{{ $connection['base_url'] }}" placeholder="Chưa cấu hình">
                                            </div>
                                            <div class="field">
                                                <label for="glpi-public-url">GLPI_PUBLIC_BASE_URL (tùy chọn)</label>
                                                <input id="glpi-public-url" type="text" readonly value="{{ config('services.glpi.public_base_url') }}" placeholder="Chưa có domain public">
                                            </div>
                                            <div class="field"><label>GLPI_API_VERSION</label><span>{{ $connection['api_version']==='v2'?'High-Level API v'.config('services.glpi.hl_version'):'Legacy REST API' }}</span></div>
                                            @if($connection['api_version']==='v2')
                                                @foreach($connection['oauth_fields'] as $env=>$configured)
                                                    <div class="field"><label>{{ $env }}</label><span class="field-hint">{{ $configured?'Đã nhận cấu hình':'Chưa cấu hình (bắt buộc)' }}</span></div>
                                                @endforeach
                                            @else
                                            <div class="field">
                                                <label>GLPI_USER_TOKEN</label>
                                                <span class="field-hint">{{ $connection['has_user_token'] ? 'Backend đã nhận token' : 'Backend chưa nhận token (bắt buộc)' }}</span>
                                            </div>
                                            <div class="field">
                                                <label>GLPI_APP_TOKEN (tùy cấu hình)</label>
                                                <span class="field-hint">{{ $connection['has_app_token'] ? 'Backend đã nhận token' : 'Backend chưa nhận token' }}</span>
                                            </div>
                                            @endif
                                        @else
                                        <div class="field">
                                            <label for="{{ $service }}-url">URL gốc</label>
                                            <input id="{{ $service }}-url" type="url" name="base_url" required
                                                value="{{ $connection['base_url'] }}"
                                                placeholder="https://example.com">
                                        </div>
                                        @if ($service === 'discourse')
                                            <div class="field">
                                                <label for="{{ $service }}-username">API Username</label>
                                                <input id="{{ $service }}-username" name="api_username" required
                                                    value="{{ $connection['api_username'] }}">
                                            </div>
                                        @endif
                                        <div class="field">
                                            <label for="{{ $service }}-token">{{ $tokenLabel }}</label>
                                            <span class="secret-control">
                                                <input id="{{ $service }}-token" type="password" name="{{ $tokenField }}" autocomplete="new-password"
                                                    {{ $connection['has_token'] ? '' : 'required' }}
                                                    placeholder="{{ $connection['has_token'] ? 'Đã cấu hình · để trống để giữ lại' : '' }}">
                                                @include('backend-admin-secret-toggle', ['secretToggleFor' => $service.'-token'])
                                            </span>
                                            @if (! $connection['has_token'])
                                                <small class="field-hint">Dán token mới, kiểm tra kết nối rồi lưu cấu hình.</small>
                                            @endif
                                            @if ($connection['has_token'])
                                                @include('backend-admin-copy-credential', ['credentialService' => $service, 'credentialField' => $tokenField, 'credentialLabel' => $tokenLabel])
                                            @endif
                                        </div>
                                        @if ($service === 'discourse')
                                            @foreach (['provisioning_api_key' => 'API Key cấp tài khoản', 'interactions_api_key' => 'API Key tương tác'] as $field => $label)
                                                @if ($discourseApiKeys[$field])
                                                    @include('backend-admin-copy-credential', ['credentialService' => $service, 'credentialField' => $field, 'credentialLabel' => $label])
                                                @endif
                                            @endforeach
                                        @endif
                                        @endif

                                        @foreach ($formErrors->all() as $error)
                                            <p class="feedback error" role="alert">{{ $error }}</p>
                                        @endforeach
                                        @if ($service !== 'glpi' && ($feedback['service'] ?? null) === $service)
                                            <p class="feedback {{ $feedback['success'] ? 'success' : 'error' }}" role="status">{{ $feedback['message'] }}</p>
                                            @if (isset($feedback['base_url']))
                                                <p class="optional">URL vừa kiểm tra: {{ $feedback['base_url'] }}</p>
                                            @endif
                                        @endif

                                        <div class="actions">
                                            @if ($service !== 'glpi')
                                            <button type="submit" name="action" value="save">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"/><path d="M17 21v-8H7v8M7 3v5h8"/></svg>
                                                <span>Lưu</span>
                                            </button>
                                            @endif
                                            <button class="secondary" type="submit" name="action" value="test">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/></svg>
                                                <span>{{ $service === 'glpi' ? 'Kiểm tra kết nối' : 'Kiểm tra' }}</span>
                                            </button>
                                        </div>
                                    </form>
                                    </details>
                                </section>
                            @endforeach
                        </div>
                    </section>

                    <div id="miniapp">
                            @include('backend-admin-zalo-links')

                            @php
                                $textValue = static function (string $key, string $default): string {
                                    $value = old($key, $default);

                                    return is_string($value) ? $value : '';
                                };
                            @endphp
                            @include('backend-admin-miniapp')
                    </div>

                    <footer class="admin-footer">
                        <span>Celadon Admin Console · Zalo Authen Bridge</span>
                        <span>{{ $admin->email }}</span>
                    </footer>
                </main>
            </div>
        </div>
    @else
        <main class="login-card">
            <section class="login-brand" aria-label="Celadon Admin">
                <div class="brand-lockup">
                    <span class="brand-mark" aria-hidden="true">C</span>
                    <div>
                        <span class="brand-name">Celadon</span>
                        <span class="brand-sub">Admin Console</span>
                    </div>
                </div>

                <div class="login-brand__copy">
                    <p class="eyebrow eyebrow--light"><span class="eyebrow-dot"></span> Zalo Authen Bridge</p>
                    <h1>Trung tâm quản trị kết nối dịch vụ.</h1>
                    <p>Một nơi duy nhất để quản lý Authentik, Discourse, GLPI và nội dung Zalo Mini App.</p>
                    <ul class="login-features">
                        <li>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
                            Kiểm tra kết nối trước khi lưu cấu hình
                        </li>
                        <li>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
                            Quản lý quyền truy cập diễn đàn
                        </li>
                        <li>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
                            Cập nhật giao diện Mini App tức thời
                        </li>
                    </ul>
                </div>

                <p class="login-brand__foot">Celadon · Khu quản trị nội bộ</p>
            </section>

            <section class="login-form-panel">
                <div class="login-form-head">
                    <p class="eyebrow"><span class="eyebrow-dot"></span> Chào mừng trở lại</p>
                    <h2>Đăng nhập quản trị</h2>
                    <p class="optional">Dùng email và mật khẩu quản trị backend để tiếp tục.</p>
                </div>

                <form method="post" action="{{ route('admin.authenticate', absolute: false) }}">
                    @csrf
                    <div class="field">
                        <label for="email">Email</label>
                        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
                    </div>
                    <div class="field">
                        <label for="password">Mật khẩu</label>
                        <span class="secret-control">
                            <input id="password" name="password" type="password" autocomplete="current-password" required>
                            @include('backend-admin-secret-toggle', ['secretToggleFor' => 'password'])
                        </span>
                    </div>
                    @foreach ($errors->all() as $error)
                        <p class="feedback error" role="alert">{{ $error }}</p>
                    @endforeach
                    <div class="actions actions--full">
                        <button type="submit">Đăng nhập</button>
                    </div>
                </form>

                <p class="login-note"><strong>Lưu ý:</strong> phiên đăng nhập quản trị tách biệt với phiên Zalo của cư dân.</p>
            </section>
        </main>
    @endif
    <script defer src="/backend-admin-credentials.js?v={{ filemtime(public_path('backend-admin-credentials.js')) }}"></script>
</body>
</html>
