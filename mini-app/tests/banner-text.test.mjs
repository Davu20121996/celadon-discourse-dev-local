import test from 'node:test';
import assert from 'node:assert/strict';
import { bannerText } from '../src/campaigns/banner-text.mjs';

test('banner text keeps short content and normalizes whitespace', () => {
  assert.equal(bannerText('  Hello\n  residents  ', 'title'), 'Hello residents');
  assert.equal(bannerText(null, 'body'), '');
});

test('legacy banner limits preserve complete Unicode characters', () => {
  assert.equal(bannerText('\u0111'.repeat(40), 'title'), '\u0111'.repeat(40));
  assert.equal(bannerText('\u0111'.repeat(41), 'title'), '\u0111'.repeat(39)+'\u2026');
  assert.equal(Array.from(bannerText('\u{1f3e1}'.repeat(71), 'body')).length,70);
  assert.equal(bannerText('Thông báo BQL', 'badge'), 'Thông báo BQL');
  assert.equal(bannerText('\u0111'.repeat(33), 'badge'), '\u0111'.repeat(31)+'\u2026');
});
