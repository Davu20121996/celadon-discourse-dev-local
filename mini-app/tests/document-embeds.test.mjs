import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';
import { documentUrl, embedDocuments } from '../../backend/resources/js/document-embeds.mjs';
import { bindDocumentWebviews, upgradeReportObserver } from '../src/document-webview.mjs';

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
        style: {},
        removeAttribute(name) { delete this[name]; },
        setAttribute(name, value) { this[name] = value; },
        append(...children) { this.children = [...(this.children ?? []), ...children]; },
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

test('Discourse embeds one isolated report and preserves a direct link across re-renders', t => {
  const root = mockPost(t, backend + path, backend + path + '?tracking=1', 'https://other.test' + path);
  embedDocuments(root, backend);
  const viewer = root.links[0].replacement;
  const [open, frame] = viewer.children;
  assert.equal(open.href, backend + path);
  assert.equal(open.target, '_blank');
  assert.equal(open.rel, 'noopener noreferrer');
  assert.equal(frame.tag, 'iframe');
  assert.equal(frame.src, backend + path);
  assert.equal(frame.sandbox, 'allow-scripts');
  assert.equal(frame.referrerPolicy, 'no-referrer');
  assert.equal(root.links[1].replacement, root.links[1].textContent);
  assert.equal(root.links[2].replacement, undefined);
  open.closest = selector => selector.includes('.celadon-document') ? viewer : null;
  root.links.splice(0, 2, open);
  embedDocuments(root, backend);
  assert.equal(viewer.children[1], frame);
});

function mockViewer(t, response = { ok: true, json: async () => ({ srcdoc: '<p>Report</p>' }) }) {
  const events = new EventTarget();
  const original = globalThis.window;
  globalThis.window = events;
  t.after(() => {
    if (original) globalThis.window = original;
    else delete globalThis.window;
  });
  const request = t.mock.method(globalThis, 'fetch', async () => response);
  return {
    request,
    resize(source, height, origin = 'null') {
      const data = { type: 'celadon:document-height', height };
      events.dispatchEvent(Object.assign(new Event('message'), { data, source, origin }));
    },
  };
}

test('Zalo displays cached CDN links and URL-only API responses inside a scrollable sandbox', async t => {
  const url = 'https://a6a-discourse-cdn.alnataplus.com/BCVH/report.html#sec-cases';
  mockViewer(t, { ok: true, json: async () => ({ url }) });
  const root = mockPost(t, url, backend + path, 'https://other.test/report.html');
  const dispose = bindDocumentWebviews(root, backend);
  await new Promise(resolve => setImmediate(resolve));
  for (const link of root.links.slice(0, 2)) {
    const [frame] = link.replacement.children;
    assert.equal(frame.src, url);
    assert.equal(frame.scrolling, 'auto');
    assert.equal(frame.sandbox, 'allow-scripts');
  }
  assert.equal(root.links[2].replacement, undefined);
  dispose();
});

test('Zalo embeds one report with no nested viewer, fullscreen button or separate scroll', async t => {
  const { request, resize } = mockViewer(t);
  const root = mockPost(t, backend + path + '?tracking=1#chart', backend + path,
    'https://unrelated.example.test' + path, backend + '/admin/documents');
  const dispose = bindDocumentWebviews(root, backend);
  await new Promise(resolve => setImmediate(resolve));
  const { children } = root.links[0].replacement;
  assert.equal(children.length, 1);
  const [frame] = children;
  assert.equal(frame.tag, 'iframe');
  assert.equal(request.mock.callCount(), 1);
  const [url, options] = request.mock.calls[0].arguments;
  assert.equal(url, backend + '/api/v1' + path + '?view=embed');
  assert.equal(frame.src, undefined);
  assert.equal(frame.srcdoc, '<p>Report</p>');
  assert.equal(frame.sandbox, 'allow-scripts');
  assert.equal(frame.scrolling, 'no');
  assert.equal(root.links[1].replacement, '');
  assert.equal(root.links[2].replacement, undefined);
  assert.equal(root.links[3].replacement, undefined);
  const source = frame.contentWindow = {};
  resize({}, 500);
  resize(source, 500, 'https://other.test');
  for (const bad of [0, -1, Infinity, '300', 300000]) resize(source, bad);
  assert.equal(frame.style.height, undefined);
  resize(source, 5100);
  assert.equal(frame.style.height, '5100px');
  resize(source, 1400);
  assert.equal(frame.style.height, '1400px');
  dispose();
  assert.equal(options.signal.aborted, true);
  resize(source, 5000);
  assert.equal(frame.style.height, '1400px');
});

test('Zalo keeps custom attachment titles above the embedded report', t => {
  mockViewer(t);
  const root = mockPost(t, backend + path);
  root.links[0].textContent = 'Báo cáo vận hành';
  const dispose = bindDocumentWebviews(root, backend);
  const { children } = root.links[0].replacement;
  assert.deepEqual(children.map(child => child.tag), ['strong', 'iframe']);
  assert.equal(children[0].textContent, root.links[0].textContent);
  assert.equal(children[1].title, root.links[0].textContent);
  dispose();
});

test('Zalo preserves a usable link if the embed API is unavailable', async t => {
  mockViewer(t, { ok: false });
  const root = mockPost(t, backend + path);
  const dispose = bindDocumentWebviews(root, backend);
  const [frame] = root.links[0].replacement.children;
  frame.replaceWith = link => { frame.fallback = link; };
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(frame.fallback.tag, 'a');
  assert.equal(frame.fallback.href, backend + path);
  dispose();
});

test('a blocked size observer falls back to the original link instead of a clipped report', async t => {
  mockViewer(t);
  let onTimeout;
  t.mock.method(globalThis, 'setTimeout', callback => { onTimeout = callback; });
  const root = mockPost(t, backend + path);
  const dispose = bindDocumentWebviews(root, backend);
  await new Promise(resolve => setImmediate(resolve));
  const [frame] = root.links[0].replacement.children;
  frame.replaceWith = link => { frame.fallback = link; };
  onTimeout();
  assert.equal(frame.fallback.href, backend + path);
  dispose();
});

test('report menu scrolls the Mini App below its header without navigating srcdoc', async t => {
  mockViewer(t);
  const root = mockPost(t, backend + path);
  const dispose = bindDocumentWebviews(root, backend);
  await new Promise(resolve => setImmediate(resolve));
  const [frame] = root.links[0].replacement.children;
  frame.contentWindow = {};
  frame.offsetHeight = 5000;
  frame.getBoundingClientRect = () => ({ top: -200 });
  frame.closest = () => ({ querySelector: () => ({ getBoundingClientRect: () => ({ bottom: 92 }) }) });
  const moves = [];
  window.scrollBy = (x, y) => moves.push(y);
  const send = (data, source = frame.contentWindow) =>
    window.dispatchEvent(Object.assign(new Event('message'), { data, source, origin: 'null' }));
  let click;
  const legacy = '<script nonce="abc">// celadon:document-height</script><script>selectMonth(1)</script>';
  const observer = readFileSync(new URL('../../backend/resources/js/document-size.js', import.meta.url), 'utf8');
  const upgraded = upgradeReportObserver(legacy, observer);
  assert.equal(upgraded, '<script nonce="abc">' + observer + '</script><script>selectMonth(1)</script>');
  runInNewContext(upgraded.split('</script>')[0].split('nonce="abc">')[1], {
    document: {
      addEventListener(name, fn) { if (name === 'click') click = fn; },
      getElementById: id => id === 'sec-cases' && { getBoundingClientRect: () => ({ top: 1500 }) },
      getElementsByName: () => [],
    },
    requestAnimationFrame: fn => fn(), window: { scrollY: 0 }, parent: { postMessage: data => send(data) },
  });
  const prevented = [];
  for (const href of ['#sec-cases', '#missing', '#bad%', 'https://other.test']) {
    click({ target: { closest: () => ({ getAttribute: () => href }) }, preventDefault: () => prevented.push(href) });
  }
  send({ type: 'celadon:document-anchor', top: 8000 });
  send({ type: 'celadon:document-anchor', top: 42 }, {});
  assert.deepEqual(prevented, ['#sec-cases', '#missing', '#bad%']);
  assert.deepEqual(moves, [1200]);
  dispose();
});

test('the report sends updated content height after layout changes without repeating unchanged sizes', () => {
  const script = readFileSync(new URL('../../backend/resources/js/document-size.js', import.meta.url), 'utf8');
  const sizes = [];
  let measure;
  let height = 2310.1;
  runInNewContext(script, {
    document: {
      addEventListener(name, fn) { if (name === 'DOMContentLoaded') fn(); },
      createElement: () => ({}),
      head: { append() {} },
      documentElement: { getBoundingClientRect: () => ({ height }) },
      body: {},
    },
    window: { addEventListener() {} },
    parent: { postMessage(message) {
      assert.equal(message.type, 'celadon:document-height');
      sizes.push(message.height);
    } },
    ResizeObserver: class {
      constructor(fn) { measure = fn; }
      observe() {}
    },
  });
  for (height of [2310.1, 2800, 2800, 1650, 0]) measure();
  assert.deepEqual(sizes, [2311, 2800, 1650]);
});
