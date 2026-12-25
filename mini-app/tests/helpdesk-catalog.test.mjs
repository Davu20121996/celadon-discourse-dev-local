import test from 'node:test';
import assert from 'node:assert/strict';
import { ticketType, ticketCategories, ticketCategoryValue } from '../src/helpdesk/catalog.mjs';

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
