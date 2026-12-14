import assert from 'node:assert/strict';
import test from 'node:test';
import { documentUrl } from '../../backend/resources/js/document-embeds.mjs';
import { bindDocumentWebviews } from '../src/document-webview.mjs';

const backend = 'https://mini.example.test';
const path = '/documents/11ca9545-7426-4ff4-9c5c-35fb4ca3274f';

test('uses canonical document URLs from the configured backend only', () => {
  assert.equal(documentUrl(backend + path, backend), backend + path);
  assert.equal(documentUrl(backend + path + '?tracking=1#section', backend), backend + path);
  for (const href of [
    'https://mini.example.test.other.test' + path,
    'https://mini.example.test@other.test' + path,
    'https://mini.example.test:9000' + path,
    'http://mini.example.test' + path,
    backend + path + '/preview',
    backend + '/documents/not-a-uuid',
    backend + '/admin' + path,
    path,
  ]) {
    assert.equal(documentUrl(href, backend), null);
  }
});

test('permits plain HTTP for local previews only', () => {
  const local = 'http://127.0.0.1:8000';
  assert.equal(documentUrl(local + path, local), local + path);
  const remote = 'http://mini.example.test';
  assert.equal(documentUrl(remote + path, remote), null);
});

function mockPost(t, ...hrefs) {
  const original = globalThis.document;
  t.after(() => {
    if (original) globalThis.document = original;
    else delete globalThis.document;
  });
  globalThis.document = {
    createElement(tag) {
      return {
        tag,
        setAttribute(name, value) { this[name] = value; },
        append(...children) { this.children = children; },
        addEventListener(name, callback) { this[name] = callback; },
      };
    },
  };
  const links = hrefs.map(href => ({
    textContent: 'Xem tài liệu đính kèm',
    getAttribute: () => href,
    closest: () => null,
    replaceWith(node) { this.replacement = node; },
  }));
  return { links, querySelectorAll: () => links, contains: link => links.includes(link) };
}

test('Zalo opens only the canonical report on tap, in normal mode, once per pending request', async t => {
  const root = mockPost(t, backend + path + '?tracking=1#chart', backend + path,
    'https://unrelated.example.test' + path, backend + '/admin/documents');
  const calls = [];
  let finish;
  bindDocumentWebviews(root, backend, options => {
    calls.push(options);
    return new Promise(resolve => { finish = resolve; });
  });
  assert.equal(calls.length, 0);
  const [button, , fallback] = root.links[0].replacement.children;
  assert.equal(button.tag, 'button');
  assert.equal(fallback.hidden, true);
  assert.equal(root.links[1].replacement, '');
  assert.equal(root.links[2].replacement, undefined);
  assert.equal(root.links[3].replacement, undefined);
  const pending = button.click();
  await button.click();
  assert.deepEqual(calls, [{ url: backend + path, config: { style: 'normal' } }]);
  finish();
  await pending;
  assert.equal(button.disabled, false);
  assert.equal(fallback.hidden, true);
});

test('Zalo SDK rejection reveals the original report link and allows retry', async t => {
  const root = mockPost(t, backend + path);
  let attempts = 0;
  bindDocumentWebviews(root, backend, async () => {
    if (++attempts === 1) throw new Error('WebView unavailable');
  });
  const [button, status, link] = root.links[0].replacement.children;
  await button.click();
  assert.equal(link.hidden, false);
  assert.equal(link.href, backend + path);
  assert.equal(link.rel, 'noopener noreferrer');
  assert.ok(status.textContent);
  await button.click();
  assert.equal(link.hidden, true);
  assert.equal(status.textContent, '');
});
