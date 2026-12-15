// A fragment in srcdoc can resolve against the Mini App URL. Keep menu clicks in this report.
document.addEventListener('click', event => {
  const link = event.target.closest?.('a[href]');
  const href = link?.getAttribute('href')?.trim();
  if (!href?.startsWith('#')) return;
  event.preventDefault();
  let id;
  try {
    id = decodeURIComponent(href.slice(1));
  } catch {
    return;
  }
  requestAnimationFrame(() => {
    const target = document.getElementById(id) || document.getElementsByName(id)[0];
    if (!target && id && id.toLowerCase() !== 'top') return;
    // The report normally opens these on hashchange, which srcdoc must avoid.
    const details = target?.closest?.('details');
    if (details) details.open = true;
    target?.closest?.('.reveal')?.classList.add('is-visible');
    const top = target ? Math.max(0, Math.round(target.getBoundingClientRect().top + window.scrollY)) : 0;
    parent.postMessage({ type: 'celadon:document-anchor', top }, '*');
  });
}, true);

// Runs inside the isolated report. Measure the content, not the previous frame height.
document.addEventListener('DOMContentLoaded', () => {
  const style = document.createElement('style');
  style.textContent = `
    html, body { height: auto !important; min-height: 0 !important; max-height: none !important; }
    html { overflow: hidden !important; }
    body { overflow: visible !important; }
    .reveal { opacity: 1 !important; visibility: visible !important; transform: none !important; }
    img, svg, video { max-width: 100%; }
  `;
  document.head.append(style);

  const root = document.documentElement;
  let previous = 0;
  function measure() {
    const height = Math.ceil(root.getBoundingClientRect().height);
    if (height > 0 && height !== previous) {
      previous = height;
      parent.postMessage({ type: 'celadon:document-height', height }, '*');
    }
  }

  if (typeof ResizeObserver === 'function') {
    const observer = new ResizeObserver(measure);
    observer.observe(root);
    observer.observe(document.body);
  } else {
    new MutationObserver(measure).observe(document.body, { childList: true, subtree: true, attributes: true });
    window.addEventListener('resize', measure);
  }
  window.addEventListener('load', measure);
  measure();
});
