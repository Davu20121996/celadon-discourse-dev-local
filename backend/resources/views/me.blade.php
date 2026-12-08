<!doctype html>
<html lang="vi">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Tài khoản Zalo</title></head>
<body>
    <main>
        <h1>{{ $user->name }}</h1>
        @if ($authentikWebVerified)
            <p>Đã xác nhận đăng nhập qua Authentik.</p>
            @if ($user->bridge_subject !== null)
                <p>Mã tài khoản diễn đàn <code>{{ $user->bridge_subject }}</code></p>
            @endif
        @else
            <p>Phiên này chưa được xác nhận qua Authentik.</p>
        @endif
        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif
        @if (! $miniAppLinked && config('bridge.zalo.web_app_scope') !== config('bridge.zalo.miniapp_app_scope') && session('bridge.live_zalo_user') === $user->bridge_subject)
            <form method="post" action="{{ route('miniapp.link') }}">
                @csrf
                <label for="link_code">Mã liên kết từ Mini App của bạn</label>
                <input id="link_code" name="link_code" autocomplete="off" required>
                <button type="submit">Liên kết Mini App với tài khoản này</button>
                @error('link_code')
                    <p role="alert">{{ $message }}</p>
                @enderror
            </form>
        @endif
        <form method="post" action="{{ route('logout') }}">
            @csrf
            <button type="submit">Đăng xuất</button>
        </form>
    </main>
</body>
</html>
