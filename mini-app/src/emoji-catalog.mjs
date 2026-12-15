const pages = new Map();
const ttl = 5 * 60_000;

export async function emojiPage(url, signal, refresh = false) {
  if (!url) throw new Error('Missing forum URL');
  if (refresh) pages.clear();
  const cached = pages.get(url);
  if (cached && cached.expires > Date.now()) return cached.data;
  const response = await fetch(url, { signal, credentials: 'omit', redirect: 'error',
    cache: refresh ? 'reload' : 'default', headers: { Accept: 'application/json' } });
  if (!response.ok) throw new Error('Emoji unavailable');
  const data = await response.json();
  if (!Array.isArray(data.items) || !Array.isArray(data.groups) || !data.version || signal.aborted) {
    throw new Error('Invalid emoji page');
  }
  if (!new URL(url).searchParams.get('q')) {
    pages.set(url, { data, expires: Date.now() + ttl });
    if (pages.size > 48) pages.delete(pages.keys().next().value);
  }
  return data;
}

export const columns = 7;
export const rowHeight = 42;
export const visibleRows = 4;

// Keep the scroll extent while mounting just the viewport and two rows on each side.
export function emojiWindow(count, row) {
  const start = Math.max(0, row - 2) * columns;
  const end = Math.min(count, (row + visibleRows + 2) * columns);
  return { start, end, top: start / columns * rowHeight, height: Math.ceil(count / columns) * rowHeight };
}

export function emojiText(name, draft, start, end) {
  const before = start && !/\s/u.test(draft[start - 1]) ? ' ' : '';
  const after = end < draft.length && /\s/u.test(draft[end]) ? '' : ' ';
  return before + ':' + name + ':' + after;
}
