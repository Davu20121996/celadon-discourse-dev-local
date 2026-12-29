import test from 'node:test';
import assert from 'node:assert/strict';
import { shouldShowReviewCategory } from '../src/review-category.mjs';

test('all build modes show Dev only when enabled by backend', () => {
  for (const mode of ['testing', 'review', 'production', 'development']) {
    for (const flag of ['true', 'false', undefined]) {
      assert.equal(shouldShowReviewCategory({ mode, flag, serverEnabled: true }), true);
      assert.equal(shouldShowReviewCategory({ mode, flag, serverEnabled: false }), false);
      assert.equal(shouldShowReviewCategory({ mode, flag }), false);
    }
  }
});
