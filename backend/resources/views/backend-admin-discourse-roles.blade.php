<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quản trị viên Discourse</title>
    <link rel="stylesheet" href="/backend-admin.css?v={{ filemtime(public_path('backend-admin.css')) }}">
</head>
<body>
<main class="admin admin--discourse">
    <header class="page-header">
        <h1>Quản trị viên Discourse</h1>
        <a class="admin-return" href="{{ route('admin.index', absolute: false) }}">Về trang Admin</a>
    </header>
    @if (session('status'))
        <p class="feedback success" role="status">{{ session('status') }}</p>
    @endif
    @foreach ($errors->all() as $error)
        <p class="feedback error" role="alert">{{ $error }}</p>
    @endforeach
    @include('backend-admin-discourse-directory')
    @if ($callback === null)
        <p>Hãy cấu hình địa chỉ và khóa DiscourseConnect trong trang Admin.</p>
    @else
        <div class="discourse-role-tools">
            <section class="card settings-card" aria-labelledby="find-heading">
                <h2 id="find-heading">Tìm tài khoản Zalo</h2>
                <form method="post" action="{{ route('admin.discourse-admins.find', absolute: false) }}">
                    @csrf
                    <label for="discourse-role-lookup">Số điện thoại Zalo đã xác minh hoặc mã tài khoản diễn đàn</label>
                    <input id="discourse-role-lookup" name="discourse_role_lookup" required maxlength="80" autocomplete="off">
                    <p class="optional">Cư dân có thể lấy mã tài khoản ở trang hồ sơ Laravel sau khi đăng nhập qua Authentik.</p>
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
            </section>
            <section class="card settings-card" aria-labelledby="roles-heading">
                <h2 id="roles-heading">Tài khoản được cấp quyền qua Laravel</h2>
                <p class="optional">Discourse cập nhật quyền khi tài khoản đăng nhập lại.</p>
                @forelse ($roles as $role)
                    <form method="post" class="content-section" action="{{ route('admin.discourse-admins.update', absolute: false) }}">
                        @csrf
                        <input type="hidden" name="forum_callback" value="{{ $callback }}">
                        <input type="hidden" name="subject" value="{{ $role->user->bridge_subject }}">
                        <p><strong>{{ $role->user->name }}</strong> · <code>{{ $role->user->bridge_subject }}</code></p>
                        <button type="submit" class="secondary" name="enabled" value="0">Thu hồi quyền</button>
                    </form>
                @empty
                    <p>Chưa có tài khoản nào được cấp quyền ở đây.</p>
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
            </section>
        </div>
    @endif
</main>
</body>
</html>
