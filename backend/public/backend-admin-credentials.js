document.querySelectorAll('[data-credential]').forEach(panel => {
  const reveal = panel.querySelector('[data-reveal]');
  const copy = panel.querySelector('[data-copy]');
  const value = panel.querySelector('textarea');
  const status = panel.querySelector('[role="status"]');
  const initialLabel = reveal.textContent;

  reveal.addEventListener('click', async () => {
    status.textContent = '';
    if (!value.hidden) {
      value.value = '';
      value.hidden = copy.hidden = true;
      reveal.textContent = initialLabel;
      return;
    }

    reveal.disabled = true;
    try {
      const response = await fetch(panel.dataset.credential, {
        method: 'POST', cache: 'no-store', redirect: 'error',
        headers: { 'X-CSRF-TOKEN': reveal.form.elements._token.value, Accept: 'text/plain' },
      });
      if (!response.ok || !response.headers.get('Content-Type')?.startsWith('text/plain')) {
        throw new Error('Credential unavailable');
      }
      value.value = await response.text();
      value.hidden = copy.hidden = false;
      reveal.textContent = 'Ẩn';
    } catch {
      status.textContent = 'Chưa mở được dữ liệu đã lưu. Hãy tải lại trang rồi thử lại.';
    } finally {
      reveal.disabled = false;
    }
  });

  copy.addEventListener('click', async () => {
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
