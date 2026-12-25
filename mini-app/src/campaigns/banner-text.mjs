import limits from '../../../backend/resources/campaign-limits.json' with { type: 'json' };

// Legacy database content stays intact. Limit only the compact banner display.
export function bannerText(value, field) {
  const text = typeof value === 'string' ? value : '';
  const chars = Array.from(text.replace(/\s+/gu, ' ').trim());
  const max = limits.banner[field];
  return chars.length > max ? chars.slice(0, max - 1).join('').trimEnd() + '…' : chars.join('');
}
