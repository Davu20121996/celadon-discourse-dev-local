// Always open a form when an eligible user's catalog has loaded. Prefer a
// configured service, but still allow the user to inspect an unconfigured one.
export function ticketType(types, selectedKind) {
  if (!Array.isArray(types)) return null;
  const available = types.filter(t => t?.id === 'incident' || t?.id === 'request');
  return available.find(t => t.id === selectedKind)
    ?? available.find(t => Array.isArray(t.categories) && t.categories.length > 0)
    ?? available[0] ?? null;
}

export function ticketCategories(type) {
  return Array.isArray(type?.categories) ? type.categories : [];
}

export function ticketCategoryValue(categories, selected) {
  if (categories.some(c => String(c.id) === selected)) return selected;
  return categories.length === 1 ? String(categories[0].id) : '';
}
