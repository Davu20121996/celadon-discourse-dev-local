<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Mini CRM · Celadon Admin</title>
    <link rel="stylesheet" href="/minicrm/ui-assets/admin.css?v={{ filemtime(resource_path('MiniCrm/css/admin.css')) }}">
</head>
<body>
    <div class="crm-shell">
        <aside class="crm-sidebar">
            <div class="crm-brand">
                <span class="crm-brand-mark" aria-hidden="true">C</span>
                <div>
                    <strong>Celadon Mini CRM</strong>
                    <span>Quản lý cư dân · Căn hộ · Thẻ</span>
                </div>
            </div>
            <nav class="crm-nav" data-crm-nav aria-label="Điều hướng Mini CRM"></nav>
            <div class="crm-side-foot">
                <div data-crm-actor></div>
                <p style="margin-top:.6rem"><a href="/admin">← Bảng điều khiển Celadon Admin</a></p>
            </div>
        </aside>

        <div class="crm-main">
            <header class="crm-topbar">
                <div>
                    <p class="eyebrow">Mini CRM</p>
                    <h1 data-crm-title>Mini CRM</h1>
                </div>
                <button type="button" class="btn btn--secondary crm-help-button" data-crm-guide hidden aria-haspopup="dialog">
                    <span class="crm-help-icon" aria-hidden="true">?</span> Hướng dẫn &amp; quy trình
                </button>
            </header>
            <section class="crm-activation panel" data-crm-activation hidden aria-label="Trạng thái vận hành Mini CRM"></section>
            <main class="crm-content" data-crm-content>
                <div class="state-block" aria-busy="true"><span class="spinner" aria-hidden="true"></span>Đang tải Mini CRM…</div>
            </main>
        </div>
    </div>
    <dialog class="crm-dialog crm-guide" data-crm-guide-dialog aria-labelledby="crm-guide-title">
        <div class="guide-header">
            <div>
                <h2 id="crm-guide-title">Hướng dẫn sử dụng Mini CRM</h2>
                <p class="muted small">Ai thực hiện · Làm gì · Ở màn hình nào</p>
            </div>
            <button type="button" class="btn btn--secondary btn--sm guide-close" data-guide-close aria-label="Đóng hướng dẫn">×</button>
        </div>
        <div class="guide-content" data-guide-content></div>
        <footer class="guide-footer">
            <span class="small muted">Đây là thứ tự đề xuất, không phải tiến độ đã hoàn thành.</span>
            <button type="button" class="btn" data-guide-close>Đã hiểu</button>
        </footer>
    </dialog>
    <div class="toast-host" data-toast-host></div>
    <script type="module" src="/minicrm/ui-assets/admin.js?v={{ filemtime(resource_path('MiniCrm/js/admin.js')) }}"></script>
</body>
</html>
