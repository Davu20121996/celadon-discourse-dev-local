import test from 'node:test';
import assert from 'node:assert/strict';
import { ticketType, ticketCategories, ticketCategoryValue, ticketApartmentValue, withTicketApartment, ticketServiceSlots, ticketCatalogForms, canRequestService } from '../src/helpdesk/catalog.mjs';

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

test('service actions display distinct IDs and service labels rather than bare assets',()=>{
  const types=[{id:'incident',categories:[{id:11,label:'Căn hộ',service_label:'Báo sự cố trong căn hộ',asset_kind:'apartment'}]},{id:'request',categories:[{id:21,label:'Căn hộ',service_label:'Yêu cầu hỗ trợ căn hộ',asset_kind:'apartment'},{id:23,label:'Thẻ cư dân',service_label:'Yêu cầu cấp thẻ cư dân',asset_kind:'resident_card'}]}];
  const catalog={types,can_request_services:true};
  const slots=ticketServiceSlots(catalog,{role:'owner'});
  assert.deepEqual(slots.map(s=>s.key),['incident:11','request:21','request:23']);
  assert.equal(slots[2].label,'Yêu cầu cấp thẻ cư dân');
  assert.equal(slots[2].assetKind,'resident_card');
  assert.deepEqual(ticketServiceSlots(catalog,{role:'resident'}).map(s=>s.kind),['incident']);
  assert.deepEqual(ticketServiceSlots(null),[]);
  for(const role of ['owner','co_owner','tenant_representative'])assert.equal(canRequestService(catalog,{role}),true);
  assert.equal(canRequestService(catalog,{role:'visitor'}),false);
  assert.equal(canRequestService(catalog,{role:'owner',can_request_services:false}),false);
});

test('catalog exposes the two actual form types only for authorized memberships',()=>{
  const catalog={types:[incident,request,{id:'unknown'}],can_request_services:true};
  for(const role of ['owner','co_owner','tenant_representative']){
    assert.deepEqual(ticketCatalogForms(catalog,{role}).map(f=>f.id),['incident','request']);
  }
  assert.deepEqual(ticketCatalogForms(catalog,{role:'resident'}).map(f=>f.id),['incident']);
  assert.deepEqual(ticketCatalogForms(catalog,{role:'owner',can_request_services:false}).map(f=>f.id),['incident']);
  assert.deepEqual(ticketCatalogForms(null),[]);
});

test('service-first API catalog scopes eligible apartments without selecting one first', async()=>{
  const {catalogServiceItems,serviceApartments,serviceApartmentValue,catalogServiceRoute}=await import('../src/helpdesk/catalog.mjs');
  const apartments=[{id:1,role:'resident'},{id:2,role:'owner'}];
  const services=[{key:'request:9',kind:'request',workflow:'ticket',apartment_ids:[2],label:'Support'},{key:'card:resident',kind:'request',workflow:'card',apartment_ids:[1,2],label:'Card'}];
  const catalog={can_create_ticket:true,apartments,services};
  assert.deepEqual(catalogServiceItems(catalog),services);
  assert.deepEqual(serviceApartments(catalog,services[0]),[apartments[1]]);
  assert.equal(serviceApartmentValue(apartments,null,null),'');
  assert.equal(serviceApartmentValue([apartments[1]],'1',null),'');
  assert.equal(serviceApartmentValue([apartments[1]],null,null),'2');
  assert.equal(serviceApartmentValue(apartments,'2',null),'2');
  assert.equal(catalogServiceItems({...catalog,can_create_ticket:false}).length,0);
  assert.equal(catalogServiceRoute('request:9',null,'request'),'service-requests?new=1&service=request%3A9&tab=request');
});