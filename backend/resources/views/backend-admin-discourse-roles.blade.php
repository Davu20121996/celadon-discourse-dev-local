<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản trị viên Discourse · Celadon Admin</title>
    <link rel="stylesheet" href="/backend-admin.css?v={{ filemtime(public_path('backend-admin.css')) }}">
</head>
<body class="admin-body">
    <div class="admin-shell">
        @include('backend-admin-nav')

        <div class="admin-main">
            <header class="topbar">
                <div class="topbar-heading">
                    <p class="eyebrow"><span class="eyebrow-dot"></span> Quản trị</p>
                    <h1>Quản lý tài khoản Discourse</h1>
                </div>
                <div class="topbar-actions">
                    <a class="admin-return" href="{{ route('admin.index', absolute: false) }}">Về trang Admin</a>
                </div>
            </header>

            <main class="admin-content">
                @if (session('status'))
                    <p class="feedback success" role="status">{{ session('status') }}</p>
                @endif
                @foreach ($errors->all() as $error)
                    <p class="feedback error" role="alert">{{ $error }}</p>
                @endforeach

                <nav class="account-tabs" aria-label="Quản lý tài khoản">
                    @foreach (['accounts' => 'Tài khoản', 'residents' => 'Thêm cư dân', 'roles' => 'Phân quyền Zalo'] as $key => $label)
                        <a href="{{ route('admin.discourse-admins', ['tab' => $key], absolute: false) }}"
                           @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>

                @if ($tab === 'accounts')
                    @include('backend-admin-discourse-directory')
                @elseif ($tab === 'residents')
                    <section class="card directory-panel">
                        <div class="directory-panel__heading">
                            <h2>Thêm cư dân vào nhóm cu-dan</h2>
                        </div>
                        @if (isset($directoryAccounts['error']))
                            <p class="feedback error" role="alert">{{ $directoryAccounts['error'] }}</p>
                        @else
                            @include('backend-admin-residents')
                        @endif
                    </section>
                @elseif ($callback === null)
                    <p class="feedback error">Hãy cấu hình địa chỉ và khóa DiscourseConnect trong trang Admin.</p>
                @else
                    <div class="discourse-role-tools">
                        <section class="card settings-card" aria-labelledby="find-heading">
                            <div class="panel-head">
                                <span class="panel-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                                </span>
                                <div>
                                    <h2 id="find-heading">Tìm tài khoản Zalo</h2>
                                    <p class="optional">Tra cứu theo số điện thoại đã xác minh hoặc mã tài khoản.</p>
                                </div>
                            </div>
                            <div class="panel-body">
                                <form class="form-stack" method="post" action="{{ route('admin.discourse-admins.find', absolute: false) }}">
                                    @csrf
                                    <div class="field">
                                        <label for="discourse-role-lookup">Số điện thoại Zalo đã xác minh hoặc mã tài khoản diễn đàn</label>
                                        <input id="discourse-role-lookup" name="discourse_role_lookup" required maxlength="80" autocomplete="off">
                                        <p class="optional">Cư dân có thể lấy mã tài khoản ở trang hồ sơ Laravel sau khi đăng nhập qua Authentik.</p>
                                    </div>
                                    <div class="actions"><button type="submit">Tìm tài khoản</button></div>
                                </form>
                                @if ($candidate)
                                    <form method="post" class="content-section" action="{{ route('admin.discourse-admins.update', absolute: false) }}">
                                        @csrf
                                        <input type="hidden" name="forum_callback" value="{{ $callback }}">
                                        <input type="hidden" name="subject" value="{{ $candidate->bridge_subject }}">
                                        <p><strong>{{ $candidate->name }}</strong> · <code>{{ $candidate->bridge_subject }}</code></p>
                                        <button type="submit" name="enabled" value="1">Cấp quyền Quản trị viên</button>
                                    </form>
                                @endif
                            </div>
                        </section>

                        <section class="card settings-card" aria-labelledby="roles-heading">
                            <div class="panel-head">
                                <span class="panel-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                </span>
                                <div>
                                    <h2 id="roles-heading">Tài khoản được cấp quyền qua Laravel</h2>
                                    <p class="optional">Discourse cập nhật quyền khi tài khoản đăng nhập lại.</p>
                                </div>
                            </div>
                            <div class="panel-body">
                                @forelse ($roles as $role)
                                    <form method="post" class="content-section" action="{{ route('admin.discourse-admins.update', absolute: false) }}">
                                        @csrf
                                        <input type="hidden" name="forum_callback" value="{{ $callback }}">
                                        <input type="hidden" name="subject" value="{{ $role->user->bridge_subject }}">
                                        <p><strong>{{ $role->user->name }}</strong> · <code>{{ $role->user->bridge_subject }}</code></p>
                                        <button type="submit" class="secondary" name="enabled" value="0">Thu hồi quyền</button>
                                    </form>
                                @empty
                                    <p class="optional">Chưa có tài khoản nào được cấp quyền ở đây.</p>
                                @endforelse
                                @if ($roles->previousPageUrl() || $roles->nextPageUrl())
                                    <nav class="actions" aria-label="Trang danh sách quản trị viên">
                                        @if ($roles->previousPageUrl())
                                            <a href="{{ $roles->previousPageUrl() }}">Trang trước</a>
                                        @endif
                                        @if ($roles->nextPageUrl())
                                            <a href="{{ $roles->nextPageUrl() }}">Trang sau</a>
                                        @endif
                                    </nav>
                                @endif
                            </div>
                        </section>
                    </div>
                @endif

                <footer class="admin-footer">
                    <span>Celadon Admin Console · Quản trị Discourse</span>
                    <span>{{ auth('backend_admin')->user()?->email }}</span>
                </footer>
            </main>
        </div>
    </div>
</body>
</html>
