import test from 'node:test';
import assert from 'node:assert/strict';
import { shouldShowReviewCategory } from '../src/review-category.mjs';

test('testing and review builds show the Dev entry by default', () => {
  for (const mode of ['testing', 'review']) {
    assert.equal(shouldShowReviewCategory({ mode }), true);
    assert.equal(shouldShowReviewCategory({ mode, flag: 'false' }), false);
  }
});

test('ordinary builds do not show Dev unless explicitly enabled', () => {
  assert.equal(shouldShowReviewCategory({ mode: 'production' }), false);
  assert.equal(shouldShowReviewCategory({ mode: 'production', flag: 'true' }), true);
});

test('configured backend can enable Dev after Zalo session verification', () => {
  assert.equal(shouldShowReviewCategory({ mode: 'production', serverEnabled: true, flag: 'false' }), true);
  assert.equal(shouldShowReviewCategory({ mode: 'production', serverEnabled: false }), false);
});
