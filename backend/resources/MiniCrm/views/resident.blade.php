<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Mini CRM · Căn hộ của tôi</title>
    <link rel="stylesheet" href="/minicrm/ui-assets/resident.css?v={{ filemtime(resource_path('MiniCrm/css/resident.css')) }}">
</head>
<body>
    <div class="res-shell" data-resident-root data-dev-token="{{ app()->isProduction() ? '' : '1' }}">
        <header class="res-header">
            <button type="button" class="btn--ghost-light" data-back aria-label="Quay lại hồ sơ" hidden>
                <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
            </button>
            <h1 data-resident-title>Mini CRM</h1>
        </header>

        <main class="res-main" data-resident-content>
            <div class="state-block" aria-busy="true"><span class="spinner" aria-hidden="true"></span>Đang tải…</div>
        </main>

        <nav class="res-tabbar" aria-label="Điều hướng Mini CRM">
            <a href="#/profile" data-tab="profile">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                <span>Hồ sơ</span>
            </a>
            <a href="#/cards" data-tab="cards">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>
                <span>Thẻ của tôi</span>
            </a>
            <a href="#/verifications" data-tab="verifications">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-3.7 8-10V5l-8-3-8 3v7c0 6.3 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/></svg>
                <span>Xác minh</span>
            </a>
            <a href="#/voting" data-tab="voting">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 12 3 3L22 5"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                <span>Biểu quyết</span>
            </a>
        </nav>
    </div>
    <div class="toast-host" data-toast-host></div>
    <script type="module" src="/minicrm/ui-assets/resident.js?v={{ filemtime(resource_path('MiniCrm/js/resident.js')) }}"></script>
</body>
</html>
