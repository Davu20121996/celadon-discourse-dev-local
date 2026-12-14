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

// The caller supplies a canonical URL returned by documentUrl().
export function documentFrame(src, label) {
  const frame = document.createElement("iframe");
  frame.title = label && !label.startsWith("http") ? label : "Tài liệu đính kèm";
  // Reports can run scripts, but must never share the embedding page's origin.
  frame.setAttribute("sandbox", "allow-scripts");
  frame.referrerPolicy = "no-referrer";
  frame.loading = "lazy";
  frame.style.cssText = "display:block;width:100%;min-width:0;max-width:100%;height:72vh;height:72svh;max-height:900px;border:1px solid #d9e2e5;border-radius:10px;background:white;box-sizing:border-box";
  frame.src = src;
  return frame;
}

export function embedDocuments(root, backend) {
  const seen = new Set();
  for (const link of root.querySelectorAll("a[href]")) {
    if (link.closest(".celadon-document, blockquote, pre, code")) continue;
    const src = documentUrl(link.getAttribute("href"), backend);
    if (!src || !root.contains(link)) continue;
    const box = link.closest("aside.onebox") || link;
    if (seen.has(src)) {
      box.replaceWith(link.textContent === src ? "" : link.textContent);
      continue;
    }
    seen.add(src);
    const viewer = document.createElement("span");
    viewer.className = "celadon-document";
    viewer.style.cssText = "display:block;max-width:100%;margin:12px 0";
    const open = document.createElement("a");
    open.href = src;
    open.target = "_blank";
    open.rel = "noopener noreferrer";
    open.textContent = "Mở tài liệu ở tab mới ↗";
    open.style.cssText = "display:inline-block;padding:6px 0;margin-bottom:6px;font-weight:600";
    const frame = documentFrame(src, link.textContent.trim());
    viewer.append(open, frame);
    box.replaceWith(viewer);
  }
}
