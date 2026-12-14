<div class="credential-vault" data-credential="{{ route('admin.connections.reveal', [$credentialService, $credentialField], absolute: false) }}">
    <div class="credential-vault__row">
        <span class="credential-vault__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        </span>
        <span class="credential-vault__meta">
            <span class="credential-vault__label">{{ $credentialLabel }}</span>
            <span class="credential-vault__hint">Đã lưu · mã hóa</span>
        </span>
        <span class="credential-vault__mask" aria-hidden="true">••••••••••</span>
        <span class="credential-vault__actions">
            <button type="button" class="credential-btn" data-reveal aria-expanded="false">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                <span data-reveal-label>Hiện {{ $credentialLabel }}</span>
            </button>
            <button type="button" class="credential-btn" data-copy hidden>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                <span>Sao chép</span>
            </button>
        </span>
    </div>
    <div class="credential-vault__value" data-credential-value hidden>
        <textarea rows="{{ $credentialField === 'signing_key' ? 5 : 2 }}" readonly spellcheck="false" autocomplete="off"
            aria-label="{{ $credentialLabel }} đã lưu"></textarea>
        <small role="status"></small>
    </div>
</div>
