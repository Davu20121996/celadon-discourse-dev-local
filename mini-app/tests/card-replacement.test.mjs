import test from 'node:test';
import assert from 'node:assert/strict';
import { cardReplacementLabel, cardReplacementPayload } from '../../backend/resources/MiniCrm/js/format.js';

test('replacement tag is independent of the physical card status and only marks completion after issuance',()=>{
  assert.equal(cardReplacementLabel({status:'lost'}),'');
  assert.equal(cardReplacementLabel({status:'lost',replaces_card_id:7,issued_at:'2026-12-28'}),'');
  assert.equal(cardReplacementLabel({status:'active',effective_status:'lost',replacement_state:'issued'}),'');
  assert.equal(cardReplacementLabel({status:'lost',replacement_state:'pending'}),'');
  assert.equal(cardReplacementLabel({status:'lost',replacement_state:'issued'}),'');
  assert.equal(cardReplacementLabel({status:'pending',replaces_card_id:7}),'Chờ cấp lại');
  assert.equal(cardReplacementLabel({status:'active',replaces_card_id:7,issued_at:'2026-12-28'}),'Đã cấp lại');
  assert.equal(cardReplacementLabel({status:'active',issued_at:'2026-12-28'}),'');
  assert.equal(cardReplacementLabel({status:'rejected',replaces_card_id:7}),'');
});

test('replacement uses the same recipient and vehicle without copying the lost card code or credentials',()=>{
  assert.deepEqual(cardReplacementPayload({id:7,type:'car',membership_id:3,plate:'51A-12345',parking_space_id:5,code:'OLD',face_revision:2}),{replaces_card_id:7,type:'car',motorcycle_integrated:false,membership_id:3,plate:'51A-12345',parking_space_id:5});
  assert.deepEqual(cardReplacementPayload({id:8,type:'motorcycle',household_member_id:4,motorcycle_type:'Vision',plate:'59A-12345'}),{replaces_card_id:8,type:'resident',motorcycle_integrated:true,household_member_id:4,motorcycle_type:'Vision',plate:'59A-12345'});
});
