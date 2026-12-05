<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Phiên đăng nhập Zalo</title>
    <style>
        html { color-scheme: light; background: #fbf8fc; color: #522447; }
        body { margin: 0; font: 16px/1.5 system-ui, sans-serif; }
        main { max-width: 360px; margin: 12vh auto 0; padding: 24px; }
        h1 { font-size: 1.4rem; line-height: 1.25; }
        button { border: 0; border-radius: 8px; padding: 12px 16px; background: #733465; color: white; font: inherit; cursor: pointer; }
    </style>
</head>
<body>
    <main>
        <h1>Đang dùng một tài khoản Zalo khác</h1>
        <p>Đăng xuất phiên hiện tại, đóng cửa sổ này rồi mở lại mục vừa chọn trong Mini App.</p>
        <form method="post" action="{{ route('logout', absolute: false) }}">
            @csrf
            <button type="submit">Đăng xuất phiên này</button>
        </form>
    </main>
</body>
</html>
