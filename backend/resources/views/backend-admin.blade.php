<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $admin ? 'Bảng điều khiển · Celadon Admin' : 'Đăng nhập · Celadon Admin' }}</title>
    <link rel="stylesheet" href="/backend-admin.css">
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

                    <section class="hero-card" aria-label="Tổng quan cấu hình">
                        <div class="hero-copy">
                            <span class="hero-badge"><span class="status-dot" aria-hidden="true"></span> Trung tâm tích hợp</span>
                            <h2>Chào quản trị viên, mọi kết nối đang ở một nơi.</h2>
                            <p>Theo dõi trạng thái dịch vụ, cập nhật khóa truy cập và cấu hình nội dung Mini App trước khi xuất bản.</p>
                        </div>
                        <div class="hero-stats">
                            <div class="stat-tile">
                                <strong>{{ $connectedCount }}/{{ count($connections) }}</strong>
                                <span>Dịch vụ đã kết nối</span>
                            </div>
                            <div class="stat-tile">
                                <strong>{{ count($topicCatalog['categories'] ?? []) }}</strong>
                                <span>Chuyên mục Mini App</span>
                            </div>
                            <div class="stat-tile">
                                <strong>{{ count($topicCatalog['banners'] ?? []) }}</strong>
                                <span>Banner trang chủ</span>
                            </div>
                        </div>
                    </section>

                    <section class="section-block" id="connections" aria-labelledby="connections-heading">
                        <div class="section-heading">
                            <div>
                                <h2 id="connections-heading">Kết nối dịch vụ</h2>
                                <p>Nhập URL gốc mà backend có thể truy cập. Nút Kiểm tra sẽ thử thông tin đăng nhập mà chưa lưu.</p>
                            </div>
                        </div>

                        <div class="connections">
                            @foreach ($connections as $service => $connection)
                                @php
                                    $formErrors = $errors->getBag($service);
                                    $feedback = session('connection_feedback');
                                    $meta = $serviceMeta[$service] ?? ['description' => '', 'icon' => ''];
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
                                <section class="card service-card {{ $connection['has_token'] ? 'service-card--configured' : '' }}"
                                    aria-labelledby="title-{{ $service }}">
                                    <div class="service-card__head">
                                        <span class="service-icon">{!! $meta['icon'] !!}</span>
                                        <div class="service-card__title">
                                            <h2 id="title-{{ $service }}">{{ $connection['label'] }}</h2>
                                            <p class="service-desc">{{ $meta['description'] }}</p>
                                        </div>
                                        <span class="service-state {{ $connection['has_token'] ? 'service-state--on' : 'service-state--off' }}">
                                            {{ $connection['has_token'] ? 'Đã kết nối' : 'Chưa cấu hình' }}
                                        </span>
                                    </div>

                                    @if ($connection['configuration_url'])
                                        <a class="service-link" href="{{ $connection['configuration_url'] }}" target="_blank" rel="noopener noreferrer">
                                            {{ $connection['base_url'] === '' ? 'Mở cấu hình demo' : 'Mở cấu hình API' }}
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17 17 7M8 7h9v9"/></svg>
                                        </a>
                                    @endif

                                    <form class="form-stack" method="post" action="{{ route('admin.connections.update', $service, absolute: false) }}">
                                        @csrf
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
                                        @if ($service === 'glpi')
                                            <div class="field">
                                                <label for="glpi-app-token">App-Token <span class="optional">(tùy cấu hình)</span></label>
                                                <span class="secret-control">
                                                    <input id="glpi-app-token" type="password" name="app_token" autocomplete="new-password"
                                                        placeholder="{{ $connection['has_app_token'] ? 'Đã cấu hình · để trống để giữ lại' : '' }}">
                                                    @include('backend-admin-secret-toggle', ['secretToggleFor' => 'glpi-app-token'])
                                                </span>
                                                @if ($connection['has_app_token'])
                                                    @include('backend-admin-copy-credential', ['credentialService' => 'glpi', 'credentialField' => 'app_token', 'credentialLabel' => 'App-Token'])
                                                @endif
                                            </div>
                                            @if ($connection['has_app_token'])
                                                <label class="checkbox"><input type="checkbox" name="clear_app_token" value="1"> Bỏ App-Token</label>
                                            @endif
                                        @endif

                                        @foreach ($formErrors->all() as $error)
                                            <p class="feedback error" role="alert">{{ $error }}</p>
                                        @endforeach
                                        @if (($feedback['service'] ?? null) === $service)
                                            <p class="feedback {{ $feedback['success'] ? 'success' : 'error' }}" role="status">{{ $feedback['message'] }}</p>
                                            @if (isset($feedback['base_url']))
                                                <p class="optional">URL vừa kiểm tra: {{ $feedback['base_url'] }}</p>
                                            @endif
                                        @endif

                                        <div class="actions">
                                            <button type="submit" name="action" value="save">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"/><path d="M17 21v-8H7v8M7 3v5h8"/></svg>
                                                <span>Lưu</span>
                                            </button>
                                            <button class="secondary" type="submit" name="action" value="test">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/></svg>
                                                <span>Kiểm tra</span>
                                            </button>
                                        </div>
                                    </form>
                                </section>
                            @endforeach
                        </div>
                    </section>

                    <section class="section-block" id="miniapp" aria-labelledby="miniapp-heading">
                        <div class="section-heading">
                            <div>
                                <h2 id="miniapp-heading">Mini App</h2>
                                <p>Liên kết công khai, nội dung diễn đàn và đăng nhập dành cho Zalo Mini App.</p>
                            </div>
                            <a class="button secondary" href="{{ route('admin.miniapp-content.edit', absolute: false) }}">Chỉnh giao diện Mini App</a>
                        </div>

                        <div class="panel-stack">
                            @include('backend-admin-zalo-links')

                            @php
                                $textValue = static function (string $key, string $default): string {
                                    $value = old($key, $default);

                                    return is_string($value) ? $value : '';
                                };
                            @endphp
                            @include('backend-admin-miniapp')
                        </div>
                    </section>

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
