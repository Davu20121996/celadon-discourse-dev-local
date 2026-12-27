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

export function ticketApartmentValue(apartments, contextId, selected) {
  const items=Array.isArray(apartments)?apartments:[];
  if (selected!==null && selected!==undefined) return selected;
  if (/^[1-9]\d*$/.test(String(contextId??''))) return String(contextId);
  return items.length===1 ? String(items[0].id) : '';
}

// Carry a known apartment into the request list and the create form, including
// navigation from the bottom tab. Never override an explicit apartment URL.
export function withTicketApartment(path, apartmentId) {
  if (!/^(requests|service-requests)(\?|$)/.test(path) || !/^[1-9]\d*$/.test(String(apartmentId??''))) return path;
  const [name,query]=path.split('?',2);
  const params=new URLSearchParams(query);
  if (!params.has('apartment_id')) params.set('apartment_id',String(apartmentId));
  return name+'?'+params.toString();
}

// Show a single tile per category even when it is configured for both ticket types.
// Keep the actual category IDs distinct, and offer only types available for that tile.
export function ticketCategorySlots(types) {
  const slots=new Map();
  for(const type of Array.isArray(types)?types:[]) {
    if(!['incident','request'].includes(type?.id))continue;
    for(const category of ticketCategories(type)) {
      const key=JSON.stringify([category.asset_kind??null,category.label]);
      if(!slots.has(key))slots.set(key,{key,label:category.label,assetKind:category.asset_kind??null,choices:[]});
      slots.get(key).choices.push({kind:type.id,id:String(category.id)});
    }
  }
  const order=['apartment','parking','resident_card','car_card'];
  const rank=slot=>order.includes(slot.assetKind)?order.indexOf(slot.assetKind):order.length;
  return [...slots.values()].sort((a,b)=>rank(a)-rank(b));
}
export function ticketSlotChoice(slot,kind) {
  return slot?.choices.find(choice=>choice.kind===kind)??slot?.choices[0]??null;
}
