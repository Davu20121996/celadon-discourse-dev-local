import test from 'node:test';
import assert from 'node:assert/strict';
import { ticketType, ticketCategories, ticketCategoryValue, ticketApartmentValue, withTicketApartment } from '../src/helpdesk/catalog.mjs';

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
