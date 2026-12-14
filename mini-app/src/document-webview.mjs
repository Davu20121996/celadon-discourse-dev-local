import { documentFrame, documentUrl } from '../../backend/resources/js/document-embeds.mjs';

async function openInZalo(options) {
  const { openWebview } = await import('zmp-sdk');
  await openWebview(options);
}

// Bind a local action only to published-document URLs on the configured backend.
// Never run the uploaded HTML in the Mini App's DOM.
export function bindDocumentWebviews(root, backend, open = openInZalo) {
  const seen = new Set();
  for (const link of root.querySelectorAll('a[href]')) {
    if (link.closest('.report-launch, blockquote, pre, code')) continue;
    const url = documentUrl(link.getAttribute('href'), backend);
    if (!url?.startsWith('https://') || !root.contains(link)) continue;
    const box = link.closest('aside.onebox') || link;
    if (seen.has(url)) {
      box.replaceWith('');
      continue;
    }
    seen.add(url);

    const wrap = document.createElement('span');
    wrap.className = 'report-launch';
    const button = document.createElement('button');
    button.type = 'button';
    const label = link.textContent.trim();
    const caption = 'Mở tài liệu toàn màn hình';
    if (label && !/^https?:|^Xem tài liệu đính kèm$/i.test(label)) {
      const heading = document.createElement('strong');
      heading.textContent = label;
      wrap.append(heading);
    }
    button.textContent = caption;

    const status = document.createElement('span');
    status.setAttribute('role', 'status');
    const direct = document.createElement('a');
    direct.href = url;
    direct.target = '_blank';
    direct.rel = 'noopener noreferrer';
    direct.textContent = 'Mở liên kết gốc';
    direct.hidden = true;
    // Keep the native WebView action above the preview even on clients that block frames.
    const frame = documentFrame(url, label);
    wrap.append(button, status, direct, frame);
    box.replaceWith(wrap);

    button.addEventListener('click', async () => {
      if (button.disabled) return;
      button.disabled = true;
      button.textContent = 'Đang mở tài liệu…';
      status.textContent = '';
      direct.hidden = true;
      let timer;
      try {
        await Promise.race([
          open({ url, config: { style: 'normal' } }),
          new Promise((_, reject) => { timer = setTimeout(reject, 10000); }),
        ]);
      } catch {
        status.textContent = 'Zalo chưa mở được tài liệu. Bạn có thể thử lại hoặc mở liên kết gốc.';
        direct.hidden = false;
      } finally {
        clearTimeout(timer);
        button.disabled = false;
        button.textContent = caption;
      }
    });
  }
}
