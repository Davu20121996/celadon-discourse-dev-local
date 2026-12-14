import assert from 'node:assert/strict';
import test from 'node:test';
import { documentUrl } from '../../backend/resources/js/document-embeds.mjs';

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
