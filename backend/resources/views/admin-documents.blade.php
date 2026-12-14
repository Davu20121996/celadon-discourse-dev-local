<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tài liệu HTML · Celadon Admin</title>
    <link rel="stylesheet" href="/backend-admin.css?v={{ filemtime(public_path('backend-admin.css')) }}">
    <style>
        .documents h2 { font-size: 1.05rem; overflow-wrap: anywhere; margin: 0 }
        .documents summary { cursor: pointer; font-weight: 650; color: var(--brand-dark); font-size: .88rem }
        .documents details[open] summary { margin-bottom: 1rem }
        .documents .doc-head { display: flex; align-items: center; justify-content: space-between; gap: .75rem; flex-wrap: wrap }
        .documents .doc-state { background: var(--surface-muted); border-radius: 1rem; font-size: .78rem; padding: .25rem .7rem }
        .documents .doc-live { color: var(--brand-dark); background: var(--brand-softer) }
        .documents .doc-link { flex: 1 1 16rem; min-width: 0 }
        .documents .doc-edit { margin-top: 1rem; border-top: 1px solid var(--line); padding-top: 1rem }
        .documents .doc-setup { line-height: 1.65; font-size: .9rem; overflow-wrap: anywhere }
        .documents .doc-setup ol { padding-left: 1.2rem }
    </style>
</head>
<body class="admin-body">
<div class="admin-shell">
    @include('backend-admin-nav')
    <div class="admin-main">
        <header class="topbar">
            <div class="topbar-heading">
                <p class="eyebrow"><span class="eyebrow-dot"></span> Quản trị nội dung</p>
                <h1>Tài liệu HTML</h1>
                <p class="topbar-subtitle">Dùng chung một đường dẫn cho bài viết Discourse và Zalo Mini App.</p>
            </div>
            <a class="button secondary" href="{{ route('admin.documents.component', absolute: false) }}">Tải gói Discourse (.zip)</a>
        </header>
        <main class="admin-content documents">
            @if (session('status'))
                <p class="feedback success" role="status">{{ session('status') }}</p>
            @endif
            @if ($errors->any())
                <div class="feedback error" role="alert">{{ $errors->first() }}</div>
            @endif
            @if (! \App\Models\ServiceConnection::validHttpsOrigin(config('app.url')) || in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true))
                <p class="feedback error" role="alert">Địa chỉ {{ config('app.url') }} chỉ phù hợp để thử cục bộ. Trước khi chia sẻ, đặt APP_URL của backend và VITE_API_BASE_URL của Mini App cùng một tên miền HTTPS công khai, rồi tải lại gói Discourse.</p>
            @endif
            <div class="editor-note"><p><strong>Chỉ dùng cho tài liệu công khai.</strong> Sau khi công khai, bất kỳ ai có link đều đọc được, kể cả khi bài viết nằm trong chuyên mục riêng tư.</p></div>
            <form method="post" enctype="multipart/form-data" action="{{ route('admin.documents.save', absolute: false) }}">
                @csrf
                <fieldset class="content-section">
                    <legend>Thêm tài liệu</legend>
                    <div class="settings-grid">
                        <label class="field">Tiêu đề
                            <input name="title" required maxlength="160" value="{{ old('title') }}" placeholder="Ví dụ: Lịch bảo trì hồ bơi">
                        </label>
                        <label class="field">File HTML · tối đa 3 MB
                            <input type="file" name="file" accept=".htm,.html" required>
                        </label>
                    </div>
                    <p class="optional">Chọn một file UTF-8 có sẵn CSS, ảnh và phông chữ nhúng. Trình đọc chặn JavaScript, biểu mẫu và tài nguyên bên ngoài.</p>
                    <div class="actions"><button type="submit">Lưu bản nháp</button></div>
                </fieldset>
            </form>
            <details class="content-section doc-setup" @if ($documents->isEmpty()) open @endif>
                <summary>Cách cài đặt và đăng bài</summary>
                <ol>
                    <li>Tải gói Discourse ở đầu trang. Trong phần quản trị Discourse, nhập file ZIP vào mục Theme Components và bật cho các giao diện đang dùng. Chỉ cần cài một lần cho máy chủ <strong>{{ config('app.url') }}</strong>.</li>
                    <li>Xem trước bản nháp và kiểm tra nội dung, sau đó chọn <strong>Công khai</strong>.</li>
                    <li>Sao chép link, dán trên một dòng riêng trong bài viết công khai của Discourse. Mini App nhận link khi cư dân mở bài viết.</li>
                </ol>
            </details>
            <h2>Tài liệu đã tải lên</h2>
            @forelse ($documents as $document)
                <article class="content-section">
                    <div class="doc-head">
                        <h2>{{ $document->title }}</h2>
                        <span class="doc-state {{ $document->published ? 'doc-live' : '' }}">{{ $document->published ? 'Đã công khai' : 'Bản nháp' }}</span>
                    </div>
                    <p class="optional">Cập nhật {{ $document->updated_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</p>
                    @if ($document->published)
                        <div class="actions">
                            <input class="doc-link" readonly aria-label="Link tài liệu" value="{{ $document->publicUrl() }}">
                            <button type="button" data-copy aria-live="polite">Sao chép link</button>
                        </div>
                    @endif
                    <div class="actions">
                        <a class="button secondary" href="{{ route('admin.documents.preview', $document, false) }}" target="_blank" rel="noopener noreferrer">Xem trước</a>
                        <form method="post" action="{{ route('admin.documents.publication', $document, false) }}">
                            @csrf
                            <input type="hidden" name="published" value="{{ $document->published ? 0 : 1 }}">
                            <button class="{{ $document->published ? 'danger' : '' }}" type="submit">{{ $document->published ? 'Gỡ công khai' : 'Công khai' }}</button>
                        </form>
                    </div>
                    <details class="doc-edit">
                        <summary>Thay file và giữ nguyên link</summary>
                        <form method="post" enctype="multipart/form-data" action="{{ route('admin.documents.save', $document, false) }}">
                            @csrf
                            <div class="settings-grid">
                                <label class="field">Tiêu đề<input name="title" required maxlength="160" value="{{ $document->title }}"></label>
                                <label class="field">File thay thế<input type="file" name="file" accept=".htm,.html" required></label>
                            </div>
                            @if ($document->published)
                                <p class="optional">Thay đổi có hiệu lực ngay trên đường dẫn đang công khai. Gỡ công khai trước nếu muốn kiểm tra bản nháp.</p>
                            @endif
                            <div class="actions"><button type="submit">{{ $document->published ? 'Cập nhật bản công khai' : 'Cập nhật bản nháp' }}</button></div>
                        </form>
                    </details>
                </article>
            @empty
                <p class="optional">Chưa có tài liệu. Lưu bản nháp đầu tiên để xem trước tại đây.</p>
            @endforelse
            <nav class="actions" aria-label="Trang tài liệu">
                @if ($documents->previousPageUrl()) <a class="button secondary" href="{{ $documents->previousPageUrl() }}">Trang trước</a> @endif
                @if ($documents->nextPageUrl()) <a class="button secondary" href="{{ $documents->nextPageUrl() }}">Trang sau</a> @endif
            </nav>
        </main>
    </div>
</div>
<script>
    document.querySelectorAll('[data-copy]').forEach(button => {
        button.addEventListener('click', async () => {
            const input = button.previousElementSibling;
            try {
                await navigator.clipboard.writeText(input.value);
                button.textContent = 'Đã sao chép';
            } catch {
                input.select();
                button.textContent = 'Sao chép phần đã chọn';
            }
            setTimeout(() => button.textContent = 'Sao chép link', 2500);
        });
    });
</script>
</body>
</html>
