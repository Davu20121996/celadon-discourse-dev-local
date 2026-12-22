import test from 'node:test';
import assert from 'node:assert/strict';
import { createCrmClient, parseCrmRoute, apartmentRoute, crmEntry } from '../src/minicrm/client.mjs';

test('Mini CRM route is internal to the Zalo Mini App', () => {
  assert.deepEqual(parseCrmRoute('minicrm'), { section: 'apartments' });
  assert.deepEqual(parseCrmRoute(apartmentRoute(42)), { section: 'apartment', id: '42' });
  assert.deepEqual(parseCrmRoute('minicrm/cards'), { section: 'cards' });
  assert.equal(parseCrmRoute('minicrm/apartments/0'), null);
  assert.equal(parseCrmRoute('minicrm/apartments/abc'), null);
  assert.equal(parseCrmRoute('forum'), null);
});

test('assigned manager gets management entry, residents see apartments, visitor can link', () => {
  assert.deepEqual(crmEntry({ tags: ['visitor'], apartments: [] }), { count: 0, canManage: false, label: 'Liên kết căn hộ' });
  assert.deepEqual(crmEntry({ apartments: [{ can_manage_members: false }] }), { count: 1, canManage: false, label: 'Căn hộ của tôi' });
  assert.deepEqual(crmEntry({ apartments: [{ can_manage_members: false }, { can_manage_members: true }] }), { count: 2, canManage: true, label: 'Quản lý căn hộ' });
});

test('resident client uses SDK token only in Bearer header, no cookie or redirect', async () => {
  const calls = [];
  const request = createCrmClient({
    urlFor: p => 'https://backend.test/api/v1/minicrm/' + p,
    getToken: async () => 'zalo-sdk-test-token',
    fetchImpl: async (url, options) => {
      calls.push({ url, options });
      return new Response(JSON.stringify({ data: { id: 7 }, current_page: 1 }), { status: 200 });
    },
  });
  await request('me');
  await request('apartments/7/invitations?page=2');
  await request('apartments/7/cards', { method: 'POST', body: { membership_id: 2, type: 'resident' } });
  assert.equal(calls[0].options.headers.Authorization, 'Bearer zalo-sdk-test-token');
  assert.equal(calls[0].options.credentials, 'omit');
  assert.equal(calls[0].options.redirect, 'error');
  assert.equal(calls[1].url, 'https://backend.test/api/v1/minicrm/apartments/7/invitations?page=2');
  assert.deepEqual(JSON.parse(calls[2].options.body), { membership_id: 2, type: 'resident' });
  assert.ok(calls.every(call => !call.url.includes('zalo-sdk-test-token')));
});

test('401 invalidates SDK cache and a 409 preserves business error', async () => {
  let invalidated;
  let status = 401;
  const request = createCrmClient({
    urlFor: p => 'https://backend.test/' + p,
    getToken: async () => 'token',
    invalidateToken: token => { invalidated = token; },
    fetchImpl: async () => new Response(JSON.stringify({ message: 'apartment_capacity_reached' }), { status }),
  });
  await assert.rejects(request('me'), e => e.status === 401);
  assert.equal(invalidated, 'token');
  status = 409;
  await assert.rejects(request('apartments/1/invitations', { method: 'POST', body: {} }), e => e.status === 409 && e.message.includes('đủ số thành viên'));
});

test('client cannot fall back to demo content when token or API unavailable', async () => {
  const request = createCrmClient({ urlFor: () => null, getToken: async () => 'token', fetchImpl: () => assert.fail('No request expected') });
  await assert.rejects(request('me'));
  const missing = createCrmClient({ urlFor: p => 'https://backend.test/' + p, getToken: async () => '', fetchImpl: () => assert.fail('No request expected') });
  await assert.rejects(missing('me'), e => e.status === 401);
});
