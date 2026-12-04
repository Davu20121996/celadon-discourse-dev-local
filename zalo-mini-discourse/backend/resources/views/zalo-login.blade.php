<!doctype html>
<html lang="vi">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Đăng nhập Zalo</title></head>
<body>
    <main>
        <h1>Đăng nhập Zalo</h1>
        @if (session('error'))
            <p role="alert">{{ session('error') }}</p>
        @endif
        <p><a href="{{ route('auth.zalo.redirect') }}">Tiếp tục với Zalo</a></p>
        @if (config('auth.backend_admin.enabled'))
            <p><a href="{{ route('admin.login', absolute: false) }}">Quản trị viên · đăng nhập bằng mật khẩu</a></p>
        @endif
    </main>
</body>
</html>