import assert from 'node:assert/strict';
import test from 'node:test';
import { File } from 'node:buffer';
import { preparePhoto, uploadPhotos } from '../src/comment-images.mjs';

const photo = () => new File([new Uint8Array(800000)], 'photo.jpg', { type: 'image/jpeg' });
const portrait = { naturalWidth: 3000, naturalHeight: 4000 };

function mockCanvas(t, encode) {
  const original = globalThis.document;
  globalThis.document = { createElement: () => ({
    getContext: () => ({ drawImage() {} }),
    toBlob: encode,
  }) };
  t.after(() => {
    if (original) globalThis.document = original;
    else delete globalThis.document;
  });
}

test('prepares a smaller portrait once and preserves the order of attachments on retry', async t => {
  const jpeg = photo();
  const gif = new File([new Uint8Array(800000)], 'animated.gif', { type: 'image/gif' });
  const small = new File(['small'], 'small.jpg', { type: 'image/jpeg' });
  const draws = [];
  mockCanvas(t, function (done, type) {
    draws.push([this.width, this.height, type]);
    done(new Blob(['encoded'], { type }));
  });
  const files = [gif, jpeg, small];
  files.forEach(file => preparePhoto(file, portrait));
  preparePhoto(jpeg, portrait);
  const result = await uploadPhotos(files);
  assert.deepEqual(draws, [[1200, 1600, 'image/jpeg']]);
  assert.equal(result[0], gif);
  assert.equal(result[1].name, jpeg.name);
  assert.equal(await result[1].text(), 'encoded');
  assert.equal(result[2], small);
  assert.equal((await uploadPhotos(files))[1], result[1]);
});

test('keeps original files if encoding fails, saves too little or stalls', async t => {
  const files = [photo(), photo(), photo()];
  let count = 0;
  mockCanvas(t, (done, type) => {
    count++;
    if (count === 1) throw new Error('Canvas unavailable');
    if (count === 2) done(new Blob([new Uint8Array(790000)], { type }));
  });
  files.forEach(file => preparePhoto(file, portrait));
  const result = await uploadPhotos(files);
  result.forEach((file, i) => assert.equal(file, files[i]));
});
