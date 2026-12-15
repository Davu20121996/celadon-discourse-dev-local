import { documentUrl } from '../../backend/resources/js/document-embeds.mjs';

function showOriginal(frame, url) {
  const link = document.createElement('a');
  link.href = url;
  link.rel = 'noopener noreferrer';
  link.target = '_blank';
  link.textContent = 'Xem tài liệu đính kèm';
  frame.replaceWith(link);
}

function cdnReport(url) {
  return /^https:\/\/a6a-discourse-cdn\.alnataplus\.com\/[^?#]+\.html?(?:[?#]|$)/i.test(url);
}

function displayExternal(frame, url) {
  frame.removeAttribute('srcdoc');
  frame.setAttribute('scrolling', 'auto');
  frame.style.height = '80vh';
  frame.src = url;
}

// Older API responses include only the height observer. Keep the original CSP and nonce.
export function upgradeReportObserver(srcdoc, observer) {
  if (!observer) return srcdoc;
  return srcdoc.replace(/(<script nonce="[^"]+">)([\s\S]*?)<\/script>/i, (script, opening, body) =>
    body.includes('celadon:document-height') ? opening + observer + '</script>' : script);
}

async function loadDocument(frame, url, signal, observer) {
  if (cdnReport(url)) return displayExternal(frame, url);
  try {
    const { origin, pathname } = new URL(url);
    const response = await fetch(origin + '/api/v1' + pathname + '?view=embed', {
      signal, credentials: 'omit', redirect: 'error',
    });
    if (!response.ok) throw new Error('Document unavailable');
    const { srcdoc, url: external } = await response.json();
    if (signal.aborted) return;
    const fallback = () => {
      if (typeof external === 'string' && external.startsWith('https://')) displayExternal(frame, external);
      else showOriginal(frame, url);
    };
    if (typeof srcdoc !== 'string' || !srcdoc) return fallback();
    frame.srcdoc = upgradeReportObserver(srcdoc, observer);
    // If the host blocks srcdoc scripts, avoid leaving a clipped, unscrollable preview.
    const timer = setTimeout(() => {
      if (!frame.style.height) fallback();
    }, 8000);
    signal.addEventListener('abort', () => clearTimeout(timer), { once: true });
  } catch {
    if (!signal.aborted) showOriginal(frame, url);
  }
}

// Never run the uploaded HTML in the Mini App's DOM.
export function bindDocumentWebviews(root, backend, observer) {
  const frames = new Map();
  for (const link of root.querySelectorAll('a[href]')) {
    if (link.closest('.report-launch, blockquote, pre, code')) continue;
    const href = link.getAttribute('href');
    const url = documentUrl(href, backend) || (cdnReport(href) && href);
    if (!url || !root.contains(link)) continue;
    const box = link.closest('aside.onebox') || link;
    if (frames.has(url)) {
      box.replaceWith('');
      continue;
    }

    const wrap = document.createElement('span');
    wrap.className = 'report-launch';
    const label = link.textContent.trim();
    if (label && !/^https?:|^Xem tài liệu đính kèm$/i.test(label)) {
      const heading = document.createElement('strong');
      heading.textContent = label;
      wrap.append(heading);
    }
    const frame = document.createElement('iframe');
    frame.title = label && !/^https?:/i.test(label) ? label : 'Tài liệu đính kèm';
    frame.setAttribute('sandbox', 'allow-scripts');
    frame.setAttribute('scrolling', 'no');
    frame.referrerPolicy = 'no-referrer';
    frames.set(url, frame);
    wrap.append(frame);
    box.replaceWith(wrap);
  }

  if (!frames.size) return;
  // Sandboxed srcdoc has an opaque origin. Match the sending window to this post.
  function onReportMessage(event) {
    if (event.origin !== 'null' || !event.source || !event.data) return;
    const { type, height, top } = event.data;
    for (const frame of frames.values()) {
      if (event.source !== frame.contentWindow || !frame.srcdoc) continue;
      if (type === 'celadon:document-height' && Number.isSafeInteger(height) && height > 0 && height <= 200000) {
        frame.style.height = height + 'px';
      }
      if (type === 'celadon:document-anchor' && Number.isSafeInteger(top) && top >= 0 && top < frame.offsetHeight) {
        const header = frame.closest('.app-shell')?.querySelector('.inner-header');
        const inset = Math.max(0, header?.getBoundingClientRect().bottom || 0) + 8;
        window.scrollBy(0, frame.getBoundingClientRect().top + top - inset);
      }
      return;
    }
  }

  const controller = new AbortController();
  window.addEventListener('message', onReportMessage);
  for (const [url, frame] of frames) loadDocument(frame, url, controller.signal, observer);
  return () => {
    window.removeEventListener('message', onReportMessage);
    controller.abort();
  };
}
