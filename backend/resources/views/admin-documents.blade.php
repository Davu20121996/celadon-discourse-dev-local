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
                <p class="topbar-subtitle">Tạo bài viết Discourse trong đúng chuyên mục hiển thị trên Zalo Mini App.</p>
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
            @include('backend-admin-tabs', ['sectionLabel' => 'Tài liệu HTML', 'sections' => ['doc-list' => 'Danh sách', 'doc-upload' => 'Tải file HTML', 'doc-link' => 'Thêm liên kết', 'doc-guide' => 'Hướng dẫn']])
            <form id="doc-upload" method="post" enctype="multipart/form-data" action="{{ route('admin.documents.save', absolute: false) }}">
                @if ($errors->any() && old('document_panel') === 'doc-upload')<span hidden data-tab-error></span>@endif
                <input type="hidden" name="document_panel" value="doc-upload">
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
                    <p class="optional">Chọn file UTF-8 có sẵn CSS, ảnh và phông chữ nhúng. Chế độ tĩnh loại bỏ JavaScript và các nút khi lưu.</p>
                    @include('document-interactive')
                    <div class="actions"><button type="submit">Lưu bản nháp</button></div>
                </fieldset>
            </form>
            <form id="doc-link" method="post" action="{{ route('admin.documents.external', absolute: false) }}">
                @if ($errors->any() && old('document_panel') === 'doc-link')<span hidden data-tab-error></span>@endif
                <input type="hidden" name="document_panel" value="doc-link">
                @csrf
                <fieldset class="content-section">
                    <legend>Thêm bằng link HTML có sẵn</legend>
                    <div class="settings-grid">
                        <label class="field">Tiêu đề
                            <input name="title" required maxlength="160" value="{{ old('title') }}" placeholder="Ví dụ: Báo cáo vận hành 2024">
                        </label>
                        <label class="field">Link file HTML · https
                            <input type="url" name="external_url" required maxlength="2048" value="{{ old('external_url') }}" placeholder="https://…/bao-cao-2024.html#sec-cases">
                        </label>
                    </div>
                    <p class="optional">Discourse nhúng trực tiếp trang HTML từ link này. Giữ phần sau dấu # để mở đúng mục trong báo cáo. Khi nội dung tại cùng link thay đổi, người đọc sẽ thấy bản mới sau khi tải lại. Kiểm tra địa chỉ nguồn trong <strong>Allowed iframes</strong> của Discourse.</p>
                    <div class="actions"><button type="submit">Lưu tài liệu theo link</button></div>
                </fieldset>
            </form>
            <section id="doc-guide" class="content-section doc-setup">
                <h2>Cách cài đặt và đăng bài</h2>
                <ol>
                    <li>Trong cài đặt Discourse, kiểm tra <strong>Allowed iframes</strong> đã cho phép <code>{{ rtrim(config('app.url'), '/') }}/documents/</code>.</li>
                    <li>Xem trước bản nháp và chọn chuyên mục Discourse. Tên mục tương ứng trên Mini App sẽ hiện bên cạnh nếu đã liên kết. Với tài liệu theo link, bài đăng nhúng trực tiếp link bằng iframe.</li>
                    <li>Chọn <strong>Đăng lên Discourse</strong> để tạo chủ đề mới có tài liệu nhúng rộng 100%, cao 1.000 px. Thay file sẽ giữ nguyên bài viết và các bình luận.</li>
                    <li>Với bài cũ chỉ có liên kết, chọn <strong>Sao chép mã nhúng</strong> rồi thay liên kết bằng mã này khi sửa bài trên Discourse. Gói Discourse ở đầu trang vẫn dùng được cho các bài chỉ có liên kết.</li>
                </ol>
            </section>
            <section id="doc-list">
            <h2>Tài liệu đã tải lên</h2>
            @if (isset($destinations['error']))
                <p class="feedback error" role="alert">{{ $destinations['error'] }}
                    <a href="{{ route('admin.index', absolute: false) }}#discourse-miniapp">Mở cấu hình Discourse</a>
                </p>
            @elseif (isset($destinations['options']))
                <p class="optional">Đăng bằng tài khoản <strong>{{ $destinations['username'] }}</strong> trên {{ $destinations['forum'] }}.
                    Hiển thị {{ count($destinations['options']) }} chuyên mục và mục con mà tài khoản này xem được. Có thể đăng vào mục chưa liên kết với Mini App.
                    <a href="{{ route('admin.index', absolute: false) }}#discourse-miniapp">Cấu hình chuyên mục</a>
                </p>
            @endif
            @forelse ($documents as $document)
                <article class="content-section">
                    <div class="doc-head">
                        <h2>{{ $document->title }}</h2>
                        <span class="doc-state {{ $document->published ? 'doc-live' : '' }}">{{ $document->published ? 'Đã công khai' : ($document->discourse_topic_url ? 'Đã ẩn tài liệu' : 'Bản nháp') }}</span>
                    </div>
                    <p class="optional">{{ $document->isExternal() ? 'HTML từ link ngoài' : ($document->interactive ? 'Tương tác' : 'Bản tĩnh') }} · Cập nhật {{ $document->updated_at->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</p>
                    <details class="admin-fold">
                        <summary>Quản lý tài liệu</summary>
                    @if ($document->external_url)
                        <p class="optional">Link nguồn: <a href="{{ $document->external_url }}" target="_blank" rel="noopener noreferrer">{{ $document->external_url }}</a></p>
                    @endif
                    @if ($document->discourse_topic_url)
                        <p class="editor-note"><strong>{{ $document->discourse_destination }}</strong>
                            <a href="{{ $document->discourse_topic_url }}" target="_blank" rel="noopener noreferrer">Mở bài Discourse</a>
                        </p>
                    @elseif (isset($destinations['options']))
                        <form class="actions" method="post" action="{{ route('admin.documents.publication', $document, false) }}">
                            @csrf
                            <input type="hidden" name="published" value="1">
                            <label class="field doc-link">Nơi đăng · Tất cả chuyên mục Discourse
                                <select name="category_id" required data-category>
                                    <option value="">Chọn chuyên mục hoặc chuyên mục con</option>
                                    @foreach ($destinations['options'] as $id => $label)
                                        <option value="{{ $id }}" @if (isset($destinations['restricted'][$id])) data-restricted @endif>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <button type="submit">{{ $document->published ? 'Tạo bài Discourse mới' : 'Đăng lên Discourse' }}</button>
                            <div data-public-warning hidden>
                                <p>Chuyên mục này giới hạn người xem và không hiện trong danh sách công khai của Mini App. Bất kỳ ai có link tài liệu vẫn đọc được nội dung.</p>
                                <label class="checkbox"><input type="checkbox" name="confirm_public_link" value="1"> Tôi xác nhận tài liệu này được phép chia sẻ công khai.</label>
                            </div>
                        </form>
                        @if ($document->published)
                            <p class="optional">Tài liệu đã có link công khai. Nếu đã đăng bài thủ công, không cần tạo thêm bài mới.</p>
                        @endif
                    @endif
                    @if ($document->published)
                        <div class="actions">
                            <input class="doc-link" readonly aria-label="Link tài liệu" value="{{ $document->publicUrl() }}">
                            <button type="button" data-copy aria-live="polite">Sao chép link</button>
                        </div>
                        <div class="actions">
                            <input class="doc-link" readonly aria-label="Mã nhúng Discourse" value="{{ $document->discourseEmbed() }}">
                            <button type="button" data-copy aria-live="polite">Sao chép mã nhúng</button>
                        </div>
                    @endif
                    <div class="actions">
                        <a class="button secondary" href="{{ route('admin.documents.preview', $document, false) }}" target="_blank" rel="noopener noreferrer">Xem trước</a>
                        @if ($document->published || $document->discourse_topic_url)
                        <form method="post" action="{{ route('admin.documents.publication', $document, false) }}">
                            @csrf
                            <input type="hidden" name="published" value="{{ $document->published ? 0 : 1 }}">
                            <button class="{{ $document->published ? 'danger' : '' }}" type="submit">
                                @if ($document->isExternal())
                                    {{ $document->published ? 'Ẩn link trong Mini App' : 'Hiện lại link trong Mini App' }}
                                @else
                                    {{ $document->published ? 'Gỡ công khai tài liệu' : 'Mở lại trong bài cũ' }}
                                @endif
                            </button>
                        </form>
                        @endif
                    </div>
                    @if ($document->isExternal() && $document->discourse_topic_url)
                        <p class="optional">Ẩn link trong Mini App vẫn giữ nguyên khung nhúng trên Discourse và tài liệu tại nguồn.</p>
                    @endif
                    <details class="doc-edit">
                        <summary>{{ $document->external_url ? 'Đổi link ngoài' : 'Thay file và giữ nguyên link' }}</summary>
                        @if ($document->external_url)
                            <form method="post" action="{{ route('admin.documents.external.update', $document, false) }}">
                                @csrf
                                <div class="settings-grid">
                                    <label class="field">Tiêu đề<input name="title" required maxlength="160" value="{{ $document->title }}"></label>
                                    <label class="field">Link HTML (https)<input type="url" name="external_url" required maxlength="2048" value="{{ $document->external_url }}"></label>
                                </div>
                                @if ($document->discourse_topic_url)
                                    <p class="optional">Bài trên Discourse vẫn giữ link cũ. Đổi link ở đây áp dụng cho các bài đăng mới và link sao chép.</p>
                                @endif
                                <div class="actions"><button type="submit">Cập nhật link</button></div>
                            </form>
                        @else
                        <form method="post" enctype="multipart/form-data" action="{{ route('admin.documents.save', $document, false) }}">
                            @csrf
                            <div class="settings-grid">
                                <label class="field">{{ $document->discourse_topic_url ? 'Tên tài liệu trong Admin (giữ nguyên tiêu đề bài Discourse)' : 'Tiêu đề' }}<input name="title" required maxlength="160" value="{{ $document->title }}"></label>
                                <label class="field">File thay thế<input type="file" name="file" accept=".htm,.html" required></label>
                            </div>
                            @include('document-interactive')
                            @if ($document->published)
                                <p class="optional">Thay đổi có hiệu lực ngay trên đường dẫn đang công khai. Gỡ công khai trước nếu muốn kiểm tra bản nháp.</p>
                            @endif
                            <div class="actions"><button type="submit">{{ $document->published ? 'Cập nhật bản công khai' : 'Cập nhật bản nháp' }}</button></div>
                        </form>
                        @endif
                    </details>
                    </details>
                </article>
            @empty
                <p class="optional">Chưa có tài liệu. Lưu bản nháp đầu tiên để xem trước tại đây.</p>
            @endforelse
            <nav class="actions" aria-label="Trang tài liệu">
                @if ($documents->previousPageUrl()) <a class="button secondary" href="{{ $documents->previousPageUrl() }}">Trang trước</a> @endif
                @if ($documents->nextPageUrl()) <a class="button secondary" href="{{ $documents->nextPageUrl() }}">Trang sau</a> @endif
            </nav>
            </section>
        </main>
    </div>
</div>
<script>
    document.querySelectorAll('[data-category]').forEach(select => {
        const warning = select.form.querySelector('[data-public-warning]');
        const checkbox = warning.querySelector('input');
        function updateWarning() {
            const restricted = select.selectedOptions[0]?.hasAttribute('data-restricted') === true;
            warning.hidden = !restricted;
            checkbox.checked = false;
            checkbox.required = restricted;
        }
        select.addEventListener('change', updateWarning);
        updateWarning();
    });
    document.querySelectorAll('[data-copy]').forEach(button => {
        const label = button.textContent;
        button.addEventListener('click', async () => {
            const input = button.previousElementSibling;
            try {
                await navigator.clipboard.writeText(input.value);
                button.textContent = 'Đã sao chép';
            } catch {
                input.select();
                button.textContent = 'Sao chép phần đã chọn';
            }
            setTimeout(() => button.textContent = label, 2500);
        });
    });
</script>
</body>
</html>
