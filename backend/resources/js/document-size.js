// Runs inside the isolated report. Measure the content, not the previous frame height.
document.addEventListener('DOMContentLoaded', () => {
  const style = document.createElement('style');
  style.textContent = `
    html, body { height: auto !important; min-height: 0 !important; max-height: none !important; }
    html { overflow: hidden !important; }
    body { overflow: visible !important; }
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
