<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="zalo-platform-site-verification" content="Oew2Sx2XDd9rihfHfyGmMqN7bt6fiaKlCp4o">
    <meta name="description" content="Giới thiệu Mini App dành cho cư dân Diamond Alnata Plus.">
    <title>Cộng đồng Diamond A6</title>
    <link rel="stylesheet" href="/diamond-welcome.css">
</head>
<body>
    <main class="welcome">
        <header class="welcome-header">
            <span class="brand-mark" aria-hidden="true"></span>
            <span>Diamond Alnata Plus</span>
        </header>

        <section class="welcome-hero" aria-labelledby="welcome-title">
            <div class="hero-photo">
                <img src="/diamond-residences.webp" width="1180" height="392" alt="" fetchpriority="high">
            </div>
            <div class="hero-copy">
                <h1 id="welcome-title">Cộng đồng <span>Diamond A6</span></h1>
                <p>Kênh thông tin và dịch vụ dành cho cư dân Diamond Alnata Plus.</p>
            </div>
        </section>

        <section class="resident-info" aria-labelledby="resident-title">
            <h2 id="resident-title">Dành cho cư dân</h2>
            <p>Mở Mini App Diamond A6 trong Zalo để xem thông báo từ Ban Quản trị, theo dõi hoạt động cộng đồng và gửi yêu cầu hỗ trợ.</p>
        </section>

        @if (request()->routeIs('login') && session('error'))
            <p class="welcome-feedback" role="alert">{{ session('error') }}</p>
        @endif
    </main>
</body>
</html>
