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

const managerRoles=['owner','co_owner','tenant_representative'];
export function canRequestService(catalog,apartment) {
  if (apartment) return apartment.can_request_services ?? managerRoles.includes(apartment.role);
  return catalog?.can_request_services ?? (catalog?.apartments??[]).some(a=>a.can_request_services ?? managerRoles.includes(a.role));
}

// Service is the action the resident wants, not the asset used for GLPI routing.
// Never merge incident and request actions, even when they target the same asset.
export function ticketServiceSlots(catalog,apartment) {
  return (Array.isArray(catalog?.types)?catalog.types:[]).flatMap(type=>{
    if (!['incident','request'].includes(type?.id) || (type.id==='request'&&!canRequestService(catalog,apartment))) return [];
    return ticketCategories(type).map(category=>({key:`${type.id}:${category.id}`,kind:type.id,id:String(category.id),label:category.service_label??`${type.id==='incident'?'Báo sự cố':'Yêu cầu dịch vụ'}: ${category.label}`,assetKind:category.asset_kind??null}));
  });
}
