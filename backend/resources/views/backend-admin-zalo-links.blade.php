<section class="card panel zalo-links" id="zalo-links" aria-labelledby="zalo-links-title">
    <div class="panel-head">
        <span class="panel-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.07.07l2-2a5 5 0 0 0-7.07-7.07l-1.15 1.15"/><path d="M14 11a5 5 0 0 0-7.07-.07l-2 2a5 5 0 0 0 7.07 7.07l1.14-1.14"/></svg>
        </span>
        <div>
            <h2 id="zalo-links-title">URL công khai cho Zalo Mini App</h2>
            <p class="optional">Sao chép hai URL để điền vào trang quản lý Zalo Mini App.</p>
        </div>
    </div>

    <div class="panel-body">
        <div class="copy-grid">
            @foreach (['api.miniapp.webhook' => 'Webhook URL', 'miniapp.terms' => 'Điều khoản sử dụng'] as $route => $label)
                @php($publicUrl = rtrim(config('app.url'), '/').route($route, absolute: false))
                <div class="copy-field">
                    <label for="{{ $route }}">{{ $label }}</label>
                    <div class="copy-row">
                        <input id="{{ $route }}" type="url" readonly value="{{ $publicUrl }}">
                        <button type="button" class="secondary" data-copy-url="{{ $route }}">Sao chép</button>
                        @if ($route === 'miniapp.terms')
                            <a class="button secondary" href="{{ route($route, absolute: false) }}" target="_blank" rel="noopener">Xem</a>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
        <p class="feedback optional" id="zalo-links-feedback" role="status"></p>
        @if (! ctype_digit((string) config('services.zalo.miniapp_app_id')) || blank(config('services.zalo.miniapp_webhook_key')))
            <p class="optional">Để nhận sự kiện Zalo, cấu hình <code>ZALO_MINIAPP_APP_ID</code> và <code>ZALO_MINIAPP_WEBHOOK_KEY</code> trên máy chủ.</p>
        @endif
    </div>
</section>
<script>
    document.querySelectorAll('[data-copy-url]').forEach((button) => {
        button.addEventListener('click', async () => {
            const field = document.getElementById(button.dataset.copyUrl);
            const feedback = document.getElementById('zalo-links-feedback');

            try {
                await navigator.clipboard.writeText(field.value);
                feedback.textContent = `Đã sao chép ${field.labels[0].textContent}.`;
            } catch {
                field.focus();
                field.select();
                feedback.textContent = 'Đường dẫn đã được chọn. Nhấn Ctrl+C hoặc ⌘C để sao chép.';
            }
        });
    });
</script>
