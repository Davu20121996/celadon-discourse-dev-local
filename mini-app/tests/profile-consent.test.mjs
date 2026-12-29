import test from 'node:test';
import assert from 'node:assert/strict';
import {shouldPromptProfileConsent} from '../src/profile-consent.mjs';

test('new verified Mini App profile is prompted, but not existing, pending or unavailable profiles', () => {
  const fresh={status:'verified',forumProfileAvailable:true,member:null};
  assert.equal(shouldPromptProfileConsent(fresh),true);
  for (const session of [
    {...fresh,status:'preview'}, {...fresh,status:'loading'}, {...fresh,forumProfileAvailable:false},
    {...fresh,saving:true}, {...fresh,member:{forum_profile_synced:true}},
    {...fresh,member:{display_name:'Existing'}}, {...fresh,forumEnrollment:{status:'queued'}},
    {...fresh,forumEnrollment:{status:'processing'}},
  ]) assert.equal(shouldPromptProfileConsent(session),false);
});
