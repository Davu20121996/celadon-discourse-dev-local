import test from 'node:test';
import assert from 'node:assert/strict';
import { createCrmClient, parseCrmRoute, apartmentRoute, verificationRoute, verificationApartment, crmEntry, crmApartments, buildMemberSlots, memberInvitationStatus, phoneInvitationRows, memberCapacitySummary, cardQuotaSummary, residentCardHasMotorcycle, apartmentCardGroups, apartmentCardsRoute, apartmentVisibleCards, cardServiceRoute } from '../src/minicrm/client.mjs';
import { toLocalInput, fromLocalInput, fmtDate, nextLocalMinute, verificationExpiry, verificationProgress, cardProgress } from '../../backend/resources/MiniCrm/js/format.js';


test('CRM date inputs and labels use Vietnam time, regardless of browser timezone', () => {
  assert.equal(toLocalInput('2026-12-21 18:15:00'), '2026-12-22T01:15');
  assert.equal(fromLocalInput('2026-12-22T01:15'), '2026-12-21T18:15:00.000Z');
  assert.equal(fmtDate('2026-12-21 18:15:00'), '22/12/2026');
  assert.equal(fromLocalInput(''), null);
});

test('representative expiry rejects past/equal and converts future Vietnam time', () => {
  const now = Date.parse('2026-12-23T08:33:00Z');
  assert.equal(nextLocalMinute(now), '2026-12-23T15:34');
  assert.equal(verificationExpiry('2026-12-23T15:32',now), null);
  assert.equal(verificationExpiry('2026-12-23T15:33',now), null);
  assert.equal(verificationExpiry('',now), null);
  assert.equal(verificationExpiry('2026-12-23T15:34',now), '2026-12-23T08:34:00.000Z');
});

test('activation rejection is presented as a business permission error', async () => {
  let message = 'minicrm_inactive';
  const request = createCrmClient({ urlFor: p => 'https://backend.test/' + p, getToken: async () => 'token',
    fetchImpl: async () => new Response(JSON.stringify({ message }), { status: 403 }) });
  await assert.rejects(request('cards'), e => e.status === 403 && /Mini CRM/.test(e.message));
  message = 'apartment_inactive';
  await assert.rejects(request('apartments/1'), e => e.status === 403 && /Inactive/.test(e.message));
});

test('Mini CRM route is internal to the Zalo Mini App', () => {
  assert.deepEqual(parseCrmRoute('minicrm'), { section: 'apartments' });
  assert.deepEqual(parseCrmRoute(apartmentRoute(42)), { section: 'apartment', id: '42' });
  assert.deepEqual(parseCrmRoute(apartmentRoute(42)+'/request-card'), { section: 'card-request', id: '42' });
  assert.deepEqual(parseCrmRoute(verificationRoute(42)), { section: 'verifications', id: '42' });
  assert.deepEqual(parseCrmRoute(apartmentCardsRoute(42)), { section: 'cards', id: '42' });
  assert.deepEqual(parseCrmRoute('minicrm/cards'), { section: 'cards' });
  assert.deepEqual(parseCrmRoute('minicrm/members'), { section: 'members' });
  assert.equal(parseCrmRoute('minicrm/apartments/0'), null);
  assert.equal(parseCrmRoute('minicrm/apartments/abc'), null);
  assert.equal(parseCrmRoute('forum'), null);
});

test('verification never switches to a different apartment and requires context when multiple exist', () => {
  const a={id:1,code:'A6-1501'},b={id:2,code:'A6-1502'};
  assert.equal(verificationApartment([a,b],2),b);
  assert.equal(verificationApartment([a,b]),null);
  assert.equal(verificationApartment([a],2),null);
  assert.equal(verificationApartment([a]),a);
});

test('ticket progress does not confuse approval with completed linking or a pending card with an issued card', () => {
  assert.equal(verificationProgress({status:'approved',link_status:'blocked'}),'processing');
  assert.equal(verificationProgress({status:'approved',link_status:'linked'}),'done');
  assert.equal(verificationProgress({status:'rejected'}),'rejected');
  assert.equal(cardProgress({status:'pending',workflow_stage:'processing'}),'processing');
  assert.equal(cardProgress({status:'active',issued_at:'2026-12-25'}),'done');
  assert.equal(cardProgress({status:'rejected'}),'rejected');
});

test('assigned manager gets management entry, residents see apartments, visitor can link', () => {
  assert.deepEqual(crmEntry({ tags: ['visitor'], apartments: [] }), { count: 0, canManage: false, label: 'Liên kết căn hộ' });
  assert.deepEqual(crmEntry({ apartments: [{ can_manage_members: false }] }), { count: 1, canManage: false, label: 'Căn hộ của tôi' });
  assert.deepEqual(crmEntry({ apartments: [{ can_manage_members: false }, { can_manage_members: true }] }), { count: 2, canManage: true, label: 'Quản lý căn hộ' });
});

test('profile lists every linked apartment; member management only lists authorized apartments', () => {
  const profile = { apartments: [
    { apartment: { id: 1, code: '1501' }, membership: { role: 'resident' }, can_manage_members: false },
    { apartment: { id: 2, code: '1502' }, membership: { role: 'owner' }, can_manage_members: true },
    { apartment: { id: 3, code: '1503' }, membership: { role: 'tenant_representative' }, can_manage_members: true },
  ] };
  assert.deepEqual(crmApartments(profile).map(a => a.apartment.code), ['1501','1502','1503']);
  assert.deepEqual(crmApartments(profile, true).map(a => a.apartment.code), ['1502','1503']);
  assert.equal(crmEntry(profile).count, 3);
  assert.deepEqual(crmApartments(null), []);
  assert.deepEqual(crmApartments({ apartments: [{ can_manage_members: 'false' }] }, true), []);
});

test('resident client uses SDK token only in Bearer header, no cookie or redirect', async () => {
  const calls = [];
  const request = createCrmClient({
    urlFor: p => 'https://backend.test/api/v1/minicrm/' + p,
    getToken: async () => 'zalo-sdk-test-token',
    fetchImpl: async (url, options) => {
      calls.push({ url, options });
      return new Response(JSON.stringify({ data: url.includes('/invitations?') ? [] : { id: 7 }, current_page: 1 }), { status: 200 });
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

test('voting list accepts an empty page and rejects malformed API data', async () => {
  let data = [];
  const request = createCrmClient({ urlFor: p => 'https://backend.test/' + p, getToken: async () => 'token',
    fetchImpl: async () => new Response(JSON.stringify({ data, current_page: 1, last_page: 1 }), { status: 200 }) });
  assert.deepEqual((await request('voting-sessions?page=1')).data, []);
  data = {};
  await assert.rejects(request('voting-sessions?page=1'), e => e.status === 502);
  data = null;
  await assert.rejects(request('voting-sessions?page=1'), e => e.status === 502);
  data = [null];
  await assert.rejects(request('voting-sessions?page=1'), e => e.status === 502);
  data = [{ id: 1, title: 'Meeting', description: null, opens_at: '2026-12-23 02:00:00', closes_at: '2026-12-24 02:00:00' }];
  assert.equal((await request('voting-sessions?page=1')).data[0].title, 'Meeting');
});

test('a cancelled token lookup never starts a CRM fetch', async () => {
  const controller = new AbortController();
  const request = createCrmClient({ urlFor: p => 'https://backend.test/' + p,
    getToken: async () => { controller.abort(); return 'token'; },
    fetchImpl: () => assert.fail('Aborted request must not fetch') });
  await assert.rejects(request('voting-sessions', { signal: controller.signal }), e => e.name === 'AbortError');
});

test('switching CRM tabs cancels the wait without aborting native fetch or consuming a stale response', async () => {
  const controller = new AbortController();
  let finishFetch, started;
  const dispatched = new Promise(resolve => { started = resolve; });
  let staleParsed = false, invalidated = false;
  const request = createCrmClient({
    urlFor: p => 'https://backend.test/' + p,
    getToken: async () => 'token',
    invalidateToken: () => { invalidated = true; },
    fetchImpl: async (_, options) => {
      assert.equal(options.signal, undefined);
      started();
      return new Promise(resolve => { finishFetch = resolve; });
    },
  });
  const pending = request('apartments/1', { signal: controller.signal });
  await dispatched;
  controller.abort();
  await assert.rejects(pending, e => e.name === 'AbortError');
  finishFetch({ status: 401, ok: false, json: async () => { staleParsed = true; return {}; } });
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(staleParsed, false);
  assert.equal(invalidated, false);
});

test('cancelling a slow response body settles immediately and ignores a late rejection', async () => {
  const controller = new AbortController();
  let failBody, started;
  const parsing = new Promise(resolve => { started = resolve; });
  const request = createCrmClient({
    urlFor: p => 'https://backend.test/' + p,
    getToken: async () => 'token',
    fetchImpl: async () => ({ok: true, status: 200, json: () => {
      started();
      return new Promise((_, reject) => { failBody = reject; });
    }}),
  });
  const pending = request('apartments/1', { signal: controller.signal });
  await parsing;
  controller.abort();
  await assert.rejects(pending, e => e.name === 'AbortError');
  failBody(new Error('late transport failure'));
  await new Promise(resolve => setImmediate(resolve));
});

test('a failed mutation is not retried and reports an unknown outcome', async () => {
  let calls = 0;
  const request = createCrmClient({
    urlFor: p => 'https://backend.test/' + p,
    getToken: async () => 'token',
    fetchImpl: async () => { calls++; throw new DOMException('Fetch is aborted', 'AbortError'); },
  });
  await assert.rejects(request('apartments/1/phone-invitations', { method: 'POST', body: {} }),
    e => e.status === 0 && /Chưa rõ kết quả/.test(e.message));
  assert.equal(calls, 1);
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

test('incoming phone invitations must be a list', async () => {
  let data = [];
  const request = createCrmClient({urlFor:p=>'https://backend.test/'+p,getToken:async()=>'token',fetchImpl:async()=>new Response(JSON.stringify({data}))});
  assert.deepEqual((await request('invitations/incoming')).data,[]);
  data={};
  await assert.rejects(request('invitations/incoming'),e=>e.status===502);
});

test('verification apartment selection accepts only valid scoped option records and reports blocked links distinctly', async () => {
  let data = [{id:2,code:'A6-1502',verification_state:'link_blocked'}];
  let status=200;
  const request=createCrmClient({urlFor:p=>'https://backend.test/'+p,getToken:async()=>'token',fetchImpl:async()=>new Response(JSON.stringify(status===409?{message:'verification_link_blocked'}:{data}),{status})});
  assert.deepEqual((await request('verification-apartments')).data,data);
  data=[{id:2,code:'A6-1502'}];
  await assert.rejects(request('verification-apartments'),e=>e.status===502);
  status=409;
  await assert.rejects(request('verifications',{method:'POST',body:{apartment_id:2,role:'tenant_representative'}}),e=>e.status===409 && /đã được duyệt/.test(e.message));
});


test('member slots include linked residents, offline profiles and available capacity', () => {
  const slots = buildMemberSlots({
    capacity:7,member_count:3,total_member_count:3,
    members:[{id:1,name:'Owner',role:'owner',is_residing:true},{id:2,name:'Resident',role:'resident'}],
    household_members:[{id:2,name:'Offline',phone_pending:true}],hidden_role_counts:{}
  });
  assert.equal(slots.length,7);
  assert.deepEqual(slots.map(s=>s.key),['member:1','member:2','household:2','empty:0','empty:1','empty:2','empty:3']);
  assert.equal(slots[2].member.phone_pending,true);
});

test('hidden roles occupy slots without disclosing identities; non-resident owner is extra', () => {
  const tenantSlots=buildMemberSlots({capacity:7,member_count:3,total_member_count:4,
    members:[{id:10,name:'Tenant',role:'tenant_representative'}],
    household_members:[{id:20,name:'Child'}],hidden_role_counts:{owner:1,co_owner:1}});
  assert.equal(tenantSlots.length,8);
  assert.equal(tenantSlots.filter(s=>s.kind==='empty').length,4);
  assert.deepEqual(tenantSlots.filter(s=>s.kind==='hidden'),[
    {key:'hidden:owner:0',kind:'hidden',role:'owner'},{key:'hidden:co_owner:0',kind:'hidden',role:'co_owner'}]);
  const full=buildMemberSlots({capacity:10,member_count:10,total_member_count:11,
    members:[{id:1,role:'owner',is_residing:false},...Array.from({length:10},(_,i)=>({id:i+2,role:'resident'}))]});
  assert.equal(full.length,11);
  assert.equal(full.some(s=>s.kind==='empty'),false);
});

test('member slot statuses reflect invitations and offline profiles', () => {
  assert.equal(memberInvitationStatus({phone_pending:true}).status,'waiting_phone');
  assert.equal(memberInvitationStatus({}).status,'offline');
  for (const status of ['waiting_approval','code_pending','expired','revoked']) {
    assert.equal(memberInvitationStatus({invitation_status:status,phone_pending:true}).status,status);
    assert.notEqual(memberInvitationStatus({invitation_status:status}).label,memberInvitationStatus({}).label);
  }
});
test('legacy motorcycle records stay visible with resident cards', () => {
  const resident={id:1,type:'resident'}, motorcycle={id:2,type:'motorcycle'}, car={id:3,type:'car',parking_position:'B1-03'};
  assert.deepEqual(apartmentCardGroups([resident,motorcycle,car]),{resident:[resident,motorcycle],car:[car]});
  assert.deepEqual(apartmentCardGroups(null),{resident:[],car:[]});
});

test('apartment card inventory uses the server scope for managers and own membership for residents', () => {
  const own={id:1,type:'resident',membership_id:7,is_own_card:true};
  const car={id:2,type:'car',membership_id:8,is_own_card:false};
  const other={id:3,type:'resident',household_member_id:9,is_own_card:false};
  const cards=[own,car,other];
  for (const role of ['owner','co_owner','tenant_representative']) {
    assert.deepEqual(apartmentVisibleCards({membership:{id:7,role},can_manage_cards:true,cards}),cards);
  }
  assert.deepEqual(apartmentVisibleCards({membership:{id:7,role:'resident'},can_manage_cards:false,cards}),[own]);
  assert.deepEqual(apartmentVisibleCards({membership:{id:7,role:'resident'},can_manage_cards:true,cards}),[own]);
  assert.deepEqual(apartmentVisibleCards({membership:{id:9,role:'resident'},cards}),[]);
});

test('card actions navigate to service requests with the exact apartment and card', () => {
  assert.equal(cardServiceRoute(42,'resident'),'service-requests?new=1&apartment_id=42&card_type=resident');
  assert.equal(cardServiceRoute(42,'car'),'service-requests?new=1&apartment_id=42&card_type=car');
  assert.equal(cardServiceRoute(42,'lost',8),'service-requests?new=1&apartment_id=42&card_action=lost&card_id=8');
  assert.equal(cardServiceRoute(42,'replacement',8),'service-requests?new=1&apartment_id=42&card_action=replacement&card_id=8');
  assert.equal(cardServiceRoute('abc','lost',8),'service-requests?new=1');
});

test('capacity distinguishes three real linked members from four reserved invitations', () => {
  const a = {capacity:7,member_count:7,total_member_count:7,linked_member_count:3,offline_member_count:0,pending_invitation_count:3,expired_invitation_count:1};
  assert.deepEqual(memberCapacitySummary(a), {capacity:7,used:7,actual:3,linked:3,offline:0,pending:3,expired:1,free:0});
  assert.equal(memberCapacitySummary({...a,member_count:3,pending_invitation_count:0,expired_invitation_count:0}).free,4);
});

test('phone invitation tab includes legacy reservations but respects manager scope', () => {
  const household_members = [
    {id:1,phone_pending:true,phone_offer:false,can_remove:true},
    {id:2,phone_offer:true,can_remove:true},
    {id:3,is_phone_invitation:true,can_remove:true},
    {id:4,phone_pending:true,can_remove:false},
    {id:5,can_remove:true},
  ];
  assert.deepEqual(phoneInvitationRows({household_members}).map(m=>m.id),[1,2,3]);
});

test('resident-card quota segments use backend limit and clamp over-capacity legacy data', () => {
  assert.deepEqual(cardQuotaSummary({used:0,limit:4}),{used:0,limit:4,available:4,filled:0});
  assert.deepEqual(cardQuotaSummary({used:3,limit:7}),{used:3,limit:7,available:4,filled:3});
  assert.deepEqual(cardQuotaSummary({used:5,limit:4}),{used:5,limit:4,available:0,filled:4});
  assert.equal(cardQuotaSummary(null),null);
});

test('motorcycle is optional resident-card metadata, not an issuance service', () => {
  assert.equal(residentCardHasMotorcycle({type:'resident',motorcycle_integrated:true}),true);
  assert.equal(residentCardHasMotorcycle({type:'resident',motorcycle_integrated:'0'}),false);
  assert.equal(residentCardHasMotorcycle({type:'motorcycle'}),true);
  assert.equal(residentCardHasMotorcycle({type:'car',motorcycle_integrated:true}),false);
  assert.equal(cardServiceRoute(42,'motorcycle'),'service-requests?new=1&apartment_id=42');
});
