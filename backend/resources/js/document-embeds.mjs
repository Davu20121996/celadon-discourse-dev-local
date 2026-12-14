// Also packaged in the Discourse theme component. Only embed our own document URLs.
export function documentUrl(href, backend) {
  if (!backend || !href || !href.startsWith(backend + "/documents/")) return null;
  try {
    const url = new URL(href);
    const local = ["localhost", "127.0.0.1", "[::1]"].includes(url.hostname);
    if (url.protocol !== "https:" && !(local && url.protocol === "http:")) return null;
    if (url.username || url.password || url.origin !== backend) return null;
    if (!/^\/documents\/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i.test(url.pathname)) return null;
    return url.origin + url.pathname;
  } catch {
    return null;
  }
}

/** Extract document UUID từ URL đã qua documentUrl(). */
export function documentId(src) {
  const match = /\/documents\/([0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12})$/i.exec(src);
  return match ? match[1] : null;
}

export function embedDocuments(root, backend) {
  const seen = new Set();
  for (const link of root.querySelectorAll("a[href]")) {
    const src = documentUrl(link.getAttribute("href"), backend);
    if (!src || !root.contains(link)) continue;
    const box = link.closest("aside.onebox") || link;
    if (seen.has(src)) {
      box.replaceWith(link.textContent === src ? "" : link.textContent);
      continue;
    }
    seen.add(src);
    const frame = document.createElement("iframe");
    frame.title = link.textContent && !link.textContent.startsWith("http")
      ? link.textContent : "Tài liệu đính kèm";
    // Each response enforces its own CSP. Never grant the document the host's origin.
    frame.setAttribute("sandbox", "allow-scripts");
    frame.referrerPolicy = "no-referrer";
    frame.loading = "lazy";
    frame.style.cssText = "display:block;width:100%;max-width:100%;height:72vh;max-height:900px;border:1px solid #d9e2e5;border-radius:10px;background:white;box-sizing:border-box;margin:12px 0";
    frame.src = src;
    box.replaceWith(frame);
  }
}

/**
 * Phiên bản inline cho Zalo Mini App — thay vì <iframe> bị WebView chặn,
 * fetch HTML document qua API JSON và render trực tiếp vào DOM.
 *
 * @param {DocumentFragment|Element} root   - Vùng DOM cần xử lý
 * @param {string} backend                  - Origin của backend (vd: https://api.example.com)
 * @param {function(string): string|null} apiUrlFn
 *   - Nhận UUID document, trả URL API JSON (GET trả { title, html })
 * @returns {Promise<void>}
 */
export async function embedDocumentsInline(root, backend, apiUrlFn) {
  const seen = new Set();
  const tasks = [];

  for (const link of root.querySelectorAll("a[href]")) {
    const src = documentUrl(link.getAttribute("href"), backend);
    if (!src || !root.contains(link)) continue;
    const box = link.closest("aside.onebox") || link;
    if (seen.has(src)) {
      box.replaceWith(link.textContent === src ? "" : link.textContent);
      continue;
    }
    seen.add(src);

    const id = documentId(src);
    const apiUrl = id ? apiUrlFn(id) : null;
    const label = link.textContent && !link.textContent.startsWith("http")
      ? link.textContent : "Tài liệu đính kèm";

    // Giữ placeholder trong khi fetch
    const placeholder = document.createElement("div");
    placeholder.className = "document-embed-loading";
    placeholder.setAttribute("aria-label", label);
    placeholder.setAttribute("aria-busy", "true");
    placeholder.style.cssText = "padding:12px;border:1px dashed #b0bec5;border-radius:10px;color:#607d8b;font-size:.9rem;margin:12px 0";
    placeholder.textContent = "Đang tải tài liệu…";
    box.replaceWith(placeholder);

    if (!apiUrl) {
      placeholder.textContent = "Không thể tải tài liệu.";
      placeholder.setAttribute("aria-busy", "false");
      continue;
    }

    tasks.push(
      fetch(apiUrl, { headers: { Accept: "application/json" }, credentials: "omit", cache: "no-store" })
        .then((res) => (res.ok ? res.json() : Promise.reject(res.status)))
        .then(({ html, title }) => {
          const wrap = document.createElement("div");
          wrap.className = "document-embed-inline";
          wrap.style.cssText = "border:1px solid #d9e2e5;border-radius:10px;background:white;padding:16px 20px;margin:12px 0;overflow-x:auto";
          if (title) {
            const heading = document.createElement("p");
            heading.className = "document-embed-title";
            heading.style.cssText = "font-weight:600;margin:0 0 12px;font-size:.95rem;color:#37474f";
            heading.textContent = title;
            wrap.appendChild(heading);
          }
          const content = document.createElement("div");
          content.className = "document-embed-content";
          // html đã được sanitize phía server (StaticHtml::prepare → không có script)
          content.innerHTML = html;
          wrap.appendChild(content);
          placeholder.replaceWith(wrap);
        })
        .catch(() => {
          placeholder.textContent = "Không thể hiển thị tài liệu.";
          placeholder.setAttribute("aria-busy", "false");
        })
    );
  }

  await Promise.allSettled(tasks);
}
