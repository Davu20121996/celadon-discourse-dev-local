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
