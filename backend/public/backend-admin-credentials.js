document.querySelectorAll('[data-credential]').forEach(panel => {
  const reveal = panel.querySelector('[data-reveal]');
  const copy = panel.querySelector('[data-copy]');
  const valuePanel = panel.querySelector('[data-credential-value]');
  const value = panel.querySelector('textarea');
  const status = panel.querySelector('[role="status"]');
  const label = reveal?.querySelector('[data-reveal-label]');
  const initialLabel = label?.textContent ?? reveal?.textContent ?? '';

  function setOpen(open) {
    if (valuePanel) valuePanel.hidden = !open;
    if (value) value.hidden = !open;
    if (copy) copy.hidden = !open;
    reveal?.setAttribute('aria-expanded', String(open));
    if (label) label.textContent = open ? 'Ẩn' : initialLabel;
  }

  reveal?.addEventListener('click', async () => {
    status.textContent = '';
    if (valuePanel && !valuePanel.hidden) {
      value.value = '';
      setOpen(false);
      if (label) label.textContent = initialLabel;

      return;
    }

    reveal.disabled = true;
    try {
      const token = reveal.form?.elements?._token?.value;
      const response = await fetch(panel.dataset.credential, {
        method: 'POST', cache: 'no-store', redirect: 'error',
        headers: { ...(token ? { 'X-CSRF-TOKEN': token } : {}), Accept: 'text/plain' },
      });
      if (!response.ok || !response.headers.get('Content-Type')?.startsWith('text/plain')) {
        throw new Error('Credential unavailable');
      }
      value.value = await response.text();
      setOpen(true);
    } catch {
      status.textContent = 'Chưa mở được dữ liệu đã lưu. Hãy tải lại trang rồi thử lại.';
      if (valuePanel) valuePanel.hidden = false;
    } finally {
      reveal.disabled = false;
    }
  });

  copy?.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(value.value);
      status.textContent = 'Đã sao chép.';
    } catch {
      value.focus();
      value.select();
      status.textContent = 'Đã chọn nội dung. Hãy dùng lệnh Sao chép của thiết bị.';
    }
  });
});

document.querySelectorAll('[data-secret-toggle]').forEach(button => {
  const input = document.getElementById(button.dataset.secretToggle);
  if (!input) return;

  button.addEventListener('click', () => {
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    button.setAttribute('aria-pressed', String(show));
    button.setAttribute('aria-label', show ? 'Ẩn giá trị' : 'Hiện giá trị');
    button.querySelector('[data-eye]')?.toggleAttribute('hidden', show);
    button.querySelector('[data-eye-off]')?.toggleAttribute('hidden', !show);
    input.focus();
  });
});
