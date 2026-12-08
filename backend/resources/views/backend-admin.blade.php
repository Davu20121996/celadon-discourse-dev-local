<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản trị backend Zalo Authen</title>
    <link rel="stylesheet" href="/backend-admin.css">
</head>
<body>
    <main class="{{ $admin ? 'admin' : 'admin admin--login' }}">
        <header class="page-header">
            <div>
                <h1>{{ $admin ? 'Kết nối dịch vụ' : 'Đăng nhập quản trị bằng mật khẩu' }}</h1>
                @if ($admin)
                    <p>{{ $admin->email }}</p>
                @endif
            </div>
            @if ($admin)
                <form method="post" action="{{ route('admin.logout', absolute: false) }}">
                    @csrf
                    <button class="secondary" type="submit">Đăng xuất</button>
                </form>
            @endif
        </header>
        @if ($admin)
            @include('backend-admin-zalo-links')
            <p><a href="{{ route('admin.miniapp-content.edit', absolute: false) }}">Chỉnh giao diện Mini App</a></p>
            <p><a href="{{ route('admin.discourse-admins', absolute: false) }}">Quản trị viên Discourse</a></p>
            <p>Nhập URL gốc mà backend có thể truy cập. Nút Kiểm tra thử thông tin đang nhập mà chưa lưu.</p>
            <div class="connections">
                @foreach ($connections as $service => $connection)
                    @php
                        $formErrors = $errors->getBag($service);
                        $feedback = session('connection_feedback');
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
                    <section class="card" aria-labelledby="title-{{ $service }}">
                        <h2 id="title-{{ $service }}">{{ $connection['label'] }}</h2>
                        @if ($connection['configuration_url'])
                            <p class="optional">
                                <a href="{{ $connection['configuration_url'] }}" target="_blank" rel="noopener noreferrer">
                                    {{ $connection['base_url'] === '' ? 'Mở cấu hình demo' : 'Mở cấu hình API' }}
                                </a>
                            </p>
                        @endif
                        <form method="post" action="{{ route('admin.connections.update', $service, absolute: false) }}">
                            @csrf
                            <label for="{{ $service }}-url">URL gốc</label>
                            <input id="{{ $service }}-url" type="url" name="base_url" required
                                value="{{ $connection['base_url'] }}"
                                placeholder="https://example.com">
                            @if ($service === 'discourse')
                                <label for="{{ $service }}-username">API Username</label>
                                <input id="{{ $service }}-username" name="api_username" required
                                    value="{{ $connection['api_username'] }}">
                            @endif
                            <label for="{{ $service }}-token">{{ $tokenLabel }}</label>
                            <input id="{{ $service }}-token" type="password" name="{{ $tokenField }}" autocomplete="new-password"
                                {{ $connection['has_token'] ? '' : 'required' }}
                                placeholder="{{ $connection['has_token'] ? 'Đã cấu hình · để trống để giữ lại' : '' }}">
                            @if ($service === 'glpi')
                                <label for="glpi-app-token">App-Token <span class="optional">(tùy cấu hình)</span></label>
                                <input id="glpi-app-token" type="password" name="app_token" autocomplete="new-password"
                                    placeholder="{{ $connection['has_app_token'] ? 'Đã cấu hình · để trống để giữ lại' : '' }}">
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
                                <button type="submit" name="action" value="save">Lưu</button>
                                <button class="secondary" type="submit" name="action" value="test">Kiểm tra</button>
                            </div>
                        </form>
                    </section>
                @endforeach
            </div>
            @php
                $textValue = static function (string $key, string $default): string {
                    $value = old($key, $default);

                    return is_string($value) ? $value : '';
                };
            @endphp
            @include('backend-admin-miniapp')
        @else
            <section class="card">
                <form method="post" action="{{ route('admin.authenticate', absolute: false) }}">
                    @csrf
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
                    <label for="password">Mật khẩu</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                    @foreach ($errors->all() as $error)
                        <p class="feedback error" role="alert">{{ $error }}</p>
                    @endforeach
                    <div class="actions">
                        <button type="submit">Đăng nhập</button>
                    </div>
                </form>
            </section>
        @endif
    </main>
</body>
</html>
