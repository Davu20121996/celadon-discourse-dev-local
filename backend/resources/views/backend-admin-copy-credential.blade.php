<div class="credential-copy" data-credential="{{ route('admin.connections.reveal', [$credentialService, $credentialField], absolute: false) }}">
    <div class="actions">
        <button type="button" class="secondary" data-reveal>Hiện {{ $credentialLabel }}</button>
        <button type="button" class="secondary" data-copy hidden>Sao chép</button>
    </div>
    <textarea rows="{{ $credentialField === 'signing_key' ? 5 : 2 }}" readonly hidden spellcheck="false" autocomplete="off"
        aria-label="{{ $credentialLabel }} đã lưu"></textarea>
    <small role="status"></small>
</div>
