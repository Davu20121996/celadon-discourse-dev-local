<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Nhật ký tương tác diễn đàn · Celadon Admin</title>
    <link rel="stylesheet" href="/backend-admin.css?v={{ filemtime(public_path('backend-admin.css')) }}">
</head>
<body class="admin-body">
    @php($labels = ['queued' => 'Chờ gửi', 'processing' => 'Đang gửi', 'sent' => 'Đã gửi', 'moderation' => 'Chờ duyệt trên Discourse', 'failed' => 'Gửi lỗi'])
    <div class="admin-shell">
        @include('backend-admin-nav')
        <div class="admin-main">
            <header class="topbar">
                <div class="topbar-heading">
                    <h1>Nhật ký tương tác diễn đàn</h1>
                    <p class="topbar-subtitle">Cấp tài khoản, gửi bình luận và thả tim từ Mini App. Nhật ký được giữ 3 ngày sau khi xử lý xong.</p>
                </div>
            </header>
            <main class="admin-content">
            @include('backend-admin-tabs', ['sectionLabel' => 'Nhật ký diễn đàn', 'sections' => ['forum-log' => 'Tương tác', 'forum-account-log' => 'Cấp tài khoản']])
                <section id="forum-log" class="card settings-card" aria-label="Nhật ký gửi Discourse">
                    <div class="panel-body">
                        <details class="admin-fold"><summary>Hướng dẫn quyền bình luận</summary>
                        <p class="callout"><strong>Quyền bình luận</strong> được cấp theo nhóm trong mục <strong>Chỉnh sửa chuyên mục → Bảo mật</strong> của Discourse. Khi tài khoản Mini App chỉ thuộc nhóm <code>visitor</code>, hãy kiểm tra quyền <strong>Trả lời</strong> của nhóm này trong chuyên mục tương ứng. Quyền <strong>Xem</strong> cho phép đọc bài nhưng chưa cấp quyền bình luận.</p>
                        </details>
                        <form method="get" class="log-filters" action="{{ route('admin.forum-interactions', absolute: false) }}">
                            <div class="field">
                                <label for="forum-log-topic">ID chủ đề</label>
                                <input id="forum-log-topic" name="topic" value="{{ $filters['topic'] ?? '' }}" inputmode="numeric" pattern="[1-9][0-9]{0,18}">
                            </div>
                            <div class="field">
                                <label for="forum-log-status">Trạng thái</label>
                                <select id="forum-log-status" name="status">
                                    <option value="">Tất cả</option>
                                    @foreach ($labels as $value => $label)
                                        <option value="{{ $value }}" @selected(($filters['status'] ?? null) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field">
                                <label for="forum-log-receipt">Mã yêu cầu</label>
                                <input id="forum-log-receipt" name="receipt" value="{{ $filters['receipt'] ?? '' }}" maxlength="36">
                            </div>
                            <div class="actions"><button type="submit">Lọc nhật ký</button></div>
                        </form>
                        <div style="overflow-x: auto; margin-top: 1rem">
                            <table class="admin-log-table">
                                <thead><tr><th>Nhận lúc (VN)</th><th>Chủ đề</th><th>Tài khoản Discourse</th><th>Thao tác</th><th>Trạng thái</th><th>Chi tiết</th></tr></thead>
                                <tbody>
                                    @forelse ($entries as $entry)
                                        <tr>
                                            <td>{{ $entry->created_at->timezone('Asia/Ho_Chi_Minh')->format('d/m H:i:s') }}</td>
                                            <td>{{ $entry->topic_id }}</td>
                                            <td>{{ $entry->discourse_user_id }}</td>
                                            <td>
                                                {{ $entry->kind === 'heart' ? 'Thả tim' : ($entry->reply_to_post_id ? 'Trả lời' : 'Bình luận') }}
                                                @if ($entry->reply_to_post_id) <small> #{{ $entry->reply_to_post_id }}</small> @endif
                                                @if ($entry->image_count) <small> · {{ $entry->image_count }} ảnh</small> @endif
                                            </td>
                                            <td>{{ $labels[$entry->status] ?? $entry->status }}</td>
                                            <td>
                                                <details class="log-info">
                                                    <summary>{{ $entry->last_error ? 'Xem lỗi' : 'Xem thêm' }}</summary>
                                                    <div>Số lần thử · {{ $entry->attempts }}</div>
                                                    <div>Thời gian xử lý · {{ $entry->finished_at ? (int) $entry->created_at->diffInSeconds($entry->finished_at).' giây' : '-' }}</div>
                                                    <div>Mã yêu cầu · <code>{{ $entry->id }}</code></div>
                                                    @if ($entry->last_error)
                                                    {{ match ($entry->last_error) {
                                                'comment_reply_forbidden' => 'Tài khoản thiếu quyền Trả lời trong chuyên mục.',
                                                'image_upload_http_403' => 'Discourse từ chối tải ảnh. Kiểm tra quyền tải ảnh của tài khoản và API Key tương tác.',
                                                'image_upload_http_422', 'image_upload_http_413' => 'Kiểm tra định dạng, dung lượng và giới hạn tải ảnh của nhóm trên Discourse.',
                                                'comment_duplicate' => 'Discourse phát hiện nội dung quá giống bình luận đã gửi.',
                                                'comment_too_short' => 'Nội dung chưa đủ độ dài Discourse yêu cầu.',
                                                'comment_reply_limit' => 'Tài khoản đã đạt giới hạn trả lời trong chủ đề.',
                                                default => $entry->last_error ?? '—',
                                            } }}
                                                    @endif
                                                </details>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="6">Chưa có thao tác khớp bộ lọc.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <nav class="actions" aria-label="Phân trang nhật ký">
                            @if ($entries->previousPageUrl()) <a href="{{ $entries->previousPageUrl() }}">Trang trước</a> @endif
                            @if ($entries->nextPageUrl()) <a href="{{ $entries->nextPageUrl() }}">Trang sau</a> @endif
                        </nav>
                    </div>
                </section>
                <section id="forum-account-log" class="card settings-card" aria-labelledby="account-log-title">
                    <div class="panel-body">
                        <h2 id="account-log-title">Cấp tài khoản Discourse</h2>
                        @php($accountLabels = ['queued' => 'Đang chờ', 'processing' => 'Đang xử lý', 'ready' => 'Đã liên kết', 'failed' => 'Thất bại'])
                        <div style="overflow-x: auto">
                            <table class="admin-log-table">
                                <thead><tr><th>Nhận lúc (VN)</th><th>ID Discourse</th><th>Trạng thái</th><th>Kết quả xử lý</th><th>Chi tiết</th></tr></thead>
                                <tbody>
                                    @forelse ($accounts as $account)
                                        <tr>
                                            <td>{{ $account->created_at->timezone('Asia/Ho_Chi_Minh')->format('d/m H:i:s') }}</td>
                                            <td>{{ $account->discourse_user_id ?? '—' }}</td>
                                            <td>{{ $accountLabels[$account->status] }}</td>
                                            <td>{{ $account->last_error ?? '—' }}</td>
                                            <td>
                                                <details class="log-info">
                                                    <summary>Xem thêm</summary>
                                                    <div>Số lần thử · {{ $account->attempts }}</div>
                                                    <div>Mã yêu cầu · <code>{{ $account->id }}</code></div>
                                                </details>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5">Chưa có yêu cầu cấp tài khoản.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        <nav class="actions" aria-label="Phân trang cấp tài khoản">
                            @if ($accounts->previousPageUrl()) <a href="{{ $accounts->previousPageUrl() }}#forum-account-log">Trang trước</a> @endif
                            @if ($accounts->nextPageUrl()) <a href="{{ $accounts->nextPageUrl() }}#forum-account-log">Trang sau</a> @endif
                        </nav>
                    </div>
                </section>
            </main>
        </div>
    </div>
</body>
</html>
