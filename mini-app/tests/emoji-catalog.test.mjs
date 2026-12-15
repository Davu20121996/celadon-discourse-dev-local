import assert from 'node:assert/strict';
import test from 'node:test';
import { columns, emojiPage, emojiText, emojiWindow, rowHeight, visibleRows } from '../src/emoji-catalog.mjs';

test('virtual picker covers every row of a full catalog with at most 56 mounted cells', () => {
  const count = 1894;
  const rows = Math.ceil(count / columns);
  for (let row = 0; row <= rows - visibleRows; row++) {
    const { start, end, top, height } = emojiWindow(count, row);
    assert.ok(start >= 0 && start <= row * columns);
    assert.ok(end <= count && end >= Math.min(count, (row + visibleRows) * columns));
    assert.ok(end - start <= 56);
    assert.equal(height, rows * rowHeight);
    assert.equal(top, start / columns * rowHeight);
  }
  assert.equal(emojiWindow(1, 0).end, 1);
});

test('Discourse shortcodes preserve selection boundaries and support consecutive taps', () => {
  assert.equal(emojiText('smiley', 'hello', 5, 5), ' :smiley: ');
  assert.equal(emojiText('+1', 'hello :smiley: ', 15, 15), ':+1: ');
  assert.equal(emojiText('piñata', 'hello world', 0, 5), ':piñata:');
  assert.equal(emojiText('heart', 'ab', 1, 1), ' :heart: ');
});

test('reopening uses cached pages, reloading replaces them and failed loads remain retryable', async t => {
  const url = 'https://mini.example.test/api/v1/forum/emojis?page=1';
  let version = 'old';
  const request = t.mock.method(globalThis, 'fetch', async () => ({
    ok: Boolean(version), json: async () => ({ items: [], groups: ['flags'], version }),
  }));
  const { signal } = new AbortController();
  await emojiPage(url, signal);
  assert.equal((await emojiPage(url, signal)).version, 'old');
  assert.equal(request.mock.callCount(), 1);
  version = 'new';
  assert.equal((await emojiPage(url, signal, true)).version, 'new');
  assert.equal(request.mock.calls[1].arguments[1].cache, 'reload');
  version = null;
  await assert.rejects(emojiPage(url + '&page2', signal));
  version = 'recovered';
  assert.equal((await emojiPage(url + '&page2', signal)).version, 'recovered');
  assert.equal(request.mock.callCount(), 4);
});
