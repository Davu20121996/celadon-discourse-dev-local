import test from 'node:test';
import assert from 'node:assert/strict';
import { ticketType, ticketCategories, ticketCategoryValue, ticketApartmentValue, withTicketApartment, ticketCategorySlots, ticketSlotChoice } from '../src/helpdesk/catalog.mjs';

const incident = {id:'incident',categories:[{id:7,label:'Electrical'}]};
const request = {id:'request',categories:[{id:8,label:'Service'},{id:9,label:'Other'}]};

test('form is open by default without having to tap a service', () => {
  assert.equal(ticketType([incident,request],''),incident);
  assert.equal(ticketType([{...incident,categories:[]},request],''),request);
});

test('choosing a service switches its form and does not reuse another category', () => {
  assert.equal(ticketType([incident,request],'request'),request);
  assert.equal(ticketCategoryValue(ticketCategories(request),'7'),'');
  assert.equal(ticketCategoryValue(ticketCategories(request),'9'),'9');
  assert.equal(ticketCategoryValue(ticketCategories(incident),''),'7');
});

test('unconfigured services remain visible with no invented category', () => {
  const unconfigured = {...request,categories:[]};
  assert.equal(ticketType([incident,unconfigured],'request'),unconfigured);
  assert.deepEqual(ticketCategories(unconfigured),[]);
  assert.equal(ticketCategoryValue([], '7'),'');
  assert.equal(ticketType([], ''),null);
});

test('opening ticket from apartment 1503 preserves the selected apartment, not the first apartment',()=>{
  const apartments=[{id:2,code:'1502',role:'owner'},{id:3,code:'1503',role:'co_owner'}];
  assert.equal(ticketApartmentValue(apartments,'3',null),'3');
  assert.equal(ticketApartmentValue(apartments,'3','common'),'common');
  assert.equal(ticketApartmentValue(apartments,null,null),'');
  assert.equal(ticketApartmentValue([apartments[1]],null,null),'3');
  assert.equal(withTicketApartment('requests',3),'requests?apartment_id=3');
  assert.equal(withTicketApartment('service-requests',3),'service-requests?apartment_id=3');
  assert.equal(withTicketApartment('service-requests?apartment_id=2',3),'service-requests?apartment_id=2');
  assert.equal(ticketApartmentValue(apartments,'999',null),'999'); // revoked context is blocked by the form, never silently replaced
});

 test('asset categories display once as tiles with distinct incident and request IDs',()=>{
  const types=[{id:'incident',categories:[{id:11,label:'Căn hộ',asset_kind:'apartment'},{id:12,label:'Ô xe ô tô',asset_kind:'parking'},{id:14,label:'Thẻ xe ô tô',asset_kind:'car_card'}]},{id:'request',categories:[{id:21,label:'Căn hộ',asset_kind:'apartment'},{id:22,label:'Ô xe ô tô',asset_kind:'parking'},{id:23,label:'Thẻ cư dân',asset_kind:'resident_card'},{id:24,label:'Thẻ xe ô tô',asset_kind:'car_card'}]}];
  const slots=ticketCategorySlots(types);
  assert.deepEqual(slots.map(s=>s.assetKind),['apartment','parking','resident_card','car_card']);
  assert.deepEqual(ticketSlotChoice(slots[0],'incident'),{kind:'incident',id:'11'});
  assert.deepEqual(ticketSlotChoice(slots[0],'request'),{kind:'request',id:'21'});
  assert.deepEqual(ticketSlotChoice(slots[2],'incident'),{kind:'request',id:'23'});
  assert.deepEqual(ticketCategorySlots([]),[]);
});
